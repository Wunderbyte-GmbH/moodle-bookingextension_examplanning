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

namespace bookingextension_examplanning\placeholders;

use bookingextension_examplanning\examplanning;
use bookingextension_examplanning\local\occupations;
use local_entities\entities;
use mod_booking\placeholders\placeholder_base;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/booking/lib.php');

/**
 * Placeholder {examclerk}: the name of the clerk of the exam of a participant.
 *
 * In a mail of a booking rule that reacts on an event, the participant is the person the event is about, whoever gets
 * the mail. So the examiner reads the clerk of the same exam as the participant. Without an event, the participant is
 * the user the text is rendered for.
 *
 * @package     bookingextension_examplanning
 * @copyright   2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class examclerk extends placeholder_base {
    /**
     * The name of the clerk, empty if the participant has no exam with a clerk in the option.
     *
     * @param int $cmid
     * @param int $optionid
     * @param int $userid
     * @param int $installmentnr
     * @param int $duedate
     * @param float $price
     * @param string $text
     * @param array $params
     * @param int $descriptionparam
     * @param string|null $rulejson json of the rule with the data of the event, null outside of rules
     * @return string
     */
    public static function return_value(
        int $cmid = 0,
        int $optionid = 0,
        int $userid = 0,
        int $installmentnr = 0,
        int $duedate = 0,
        float $price = 0,
        string &$text = '',
        array &$params = [],
        int $descriptionparam = MOD_BOOKING_DESCRIPTION_WEBSITE,
        ?string $rulejson = null
    ): string {
        global $DB;

        $event = json_decode($rulejson ?? '')->datafromevent ?? null;
        $participantid = (int)($event->relateduserid ?? 0) ?: $userid;
        $entityid = occupations::clerk_of_participant($optionid, $participantid);
        $entity = $entityid ? $DB->get_record('local_entities', ['id' => $entityid]) : false;
        return $entity ? entities::get_display_name($entity) : '';
    }

    /**
     * Only offered while the exam planning is switched on.
     *
     * @return bool
     */
    public static function is_applicable(): bool {
        return examplanning::is_globally_enabled();
    }
}
