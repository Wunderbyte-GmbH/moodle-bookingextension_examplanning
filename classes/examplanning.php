<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace bookingextension_examplanning;

use admin_setting_configcheckbox;
use admin_setting_heading;
use admin_settingpage;
use mod_booking\plugininfo\bookingextension;
use mod_booking\plugininfo\bookingextension_interface;
use bookingextension_examplanning\local\my_protocols;
use bookingextension_examplanning\local\planned_options;
use bookingextension_examplanning\local\planning_access;
use bookingextension_examplanning\local\occupations;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/booking/bookingextension/examplanning/lib.php');

/**
 * Exam planning by the trainer: the trainer assigns clerks to the participants, plans the slots and books them.
 *
 * @package     bookingextension_examplanning
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class examplanning extends bookingextension implements bookingextension_interface {
    /** @var string Setting that switches the extension on. Booking reads it as <name without _>enabled. */
    public const CONFIG_ENABLED = 'examplanningenabled';

    /**
     * Is the extension switched on in the settings?
     *
     * @return bool
     */
    public static function is_globally_enabled(): bool {
        return !empty(get_config('bookingextension_examplanning', self::CONFIG_ENABLED));
    }

    /**
     * Name of the plugin.
     *
     * @return string
     */
    public function get_plugin_name(): string {
        return get_string('pluginname', 'bookingextension_examplanning');
    }

    /**
     * The extension adds a field to the option form when it is switched on.
     *
     * @return bool
     */
    public function contains_option_fields(): bool {
        return self::is_globally_enabled();
    }

    /**
     * The field of the option form.
     *
     * @return array
     */
    public function get_option_fields_info_array(): array {
        return [
            'examplanning' => [
                'name' => 'examplanning',
                'class' => 'bookingextension_examplanning\\option\\fields\\examplanning',
                'id' => MOD_BOOKING_OPTION_FIELD_EXAMPLANNING,
            ],
        ];
    }

    /**
     * The settings page in the folder of Booking.
     *
     * @param \part_of_admin_tree $adminroot
     * @param string $parentnodename
     * @param bool $hassiteconfig
     * @return void
     */
    public function load_settings(\part_of_admin_tree $adminroot, $parentnodename, $hassiteconfig): void {
        $page = new admin_settingpage(
            'bookingextension_examplanning_settings',
            get_string('pluginname', 'bookingextension_examplanning'),
            'moodle/site:config'
        );

        // The navigation tree needs the page only; its settings are built for the full tree alone.
        if ($adminroot->fulltree) {
            $page->add(new admin_setting_heading(
                'bookingextension_examplanning/heading',
                get_string('settings_heading', 'bookingextension_examplanning'),
                get_string('settings_heading_desc', 'bookingextension_examplanning')
            ));
            $page->add(new admin_setting_configcheckbox(
                'bookingextension_examplanning/' . self::CONFIG_ENABLED,
                get_string('settings_enabled', 'bookingextension_examplanning'),
                get_string('settings_enabled_desc', 'bookingextension_examplanning'),
                0
            ));
        }

        $adminroot->add('modbookingfolder', $page);

        // The page that distributes and books the exams of all planned options at once. In the administration
        // tree its name carries the prefix of the booking extensions, the page itself keeps the short title.
        $adminroot->add('modbookingfolder', new \admin_externalpage(
            'bookingextension_examplanning_batch',
            get_string('batch_title_admin', 'bookingextension_examplanning'),
            new \moodle_url('/mod/booking/bookingextension/examplanning/batch.php'),
            'bookingextension/examplanning:planall'
        ));
    }

    /**
     * Nothing is added to the settings of an option yet.
     *
     * @param int $optionid
     * @return object
     */
    public static function load_data_for_settings_singleton(int $optionid): object {
        return (object)[];
    }

    /**
     * Nothing is shown on the option page yet.
     *
     * @param object $settings
     * @return array
     */
    public static function set_template_data_for_optionview(object $settings): array {
        global $DB, $USER;

        $optionid = (int)($settings->id ?? 0);
        if (!self::is_globally_enabled() || !planned_options::is_planned($optionid) || empty($USER->id)) {
            return [];
        }
        // Only a booked exam is shown, a draft plan is not (IQ18).
        $staff = $DB->get_records_select(
            occupations::TABLE,
            'optionid = :optionid AND userid = :userid AND answerid IS NOT NULL AND timecancelled IS NULL',
            ['optionid' => $optionid, 'userid' => (int)$USER->id]
        );
        if (!$staff) {
            return [];
        }

        $names = ['examiner' => '', 'clerk' => ''];
        foreach ($staff as $row) {
            $entity = $DB->get_record('local_entities', ['id' => $row->entityid]);
            $names[$row->role] = $entity ? \local_entities\entities::get_display_name($entity) : '';
        }
        $row = reset($staff);
        $time = userdate((int)$row->slotstart, get_string('strftimedatetimeshort', 'langconfig')) . '–'
            . userdate((int)$row->slotend, get_string('strftimetime', 'langconfig'));

        return [[
            'key' => 'examplanning-myexam',
            'label' => 'examplanning',
            'description' => get_string('myexam', 'bookingextension_examplanning'),
            'value' => s(get_string('myexam_text', 'bookingextension_examplanning', (object)[
                'time' => $time,
                'examiner' => $names['examiner'],
                'clerk' => $names['clerk'],
            ])),
        ]];
    }

    /**
     * Link to the assignment page in the menu of a planned option: for whoever may plan its exams, and as "My protocols"
     * for a clerk of its exams.
     *
     * @param object $settings
     * @param mixed $context
     * @return string
     */
    public static function add_options_to_col_actions(object $settings, mixed $context): string {
        global $OUTPUT, $USER;

        $optionid = (int)($settings->id ?? 0);
        if (!self::is_globally_enabled() || !planned_options::is_planned($optionid)) {
            return '';
        }
        if (planning_access::can_plan($optionid)) {
            [$icon, $label] = ['i/users', 'assign_link'];
        } else if (isloggedin() && !isguestuser() && my_protocols::for_user($optionid, (int)$USER->id)) {
            [$icon, $label] = ['i/calendar', 'myprotocols'];
        } else {
            return '';
        }
        $url = new \moodle_url('/mod/booking/bookingextension/examplanning/assign.php', [
            'id' => (int)$settings->cmid,
            'optionid' => $optionid,
        ]);
        return '<div class="dropdown-item">' . \html_writer::link(
            $url,
            $OUTPUT->pix_icon($icon, '') . get_string($label, 'bookingextension_examplanning')
        ) . '</div>';
    }
}
