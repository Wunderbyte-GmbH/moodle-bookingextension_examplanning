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

/**
 * The admin page that distributes and books all planned exams: asks before booking and before overwriting changes,
 * looks again while a run works.
 *
 * @module     bookingextension_examplanning/batch_page
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** @var {number} Seconds between two looks. */
const INTERVAL = 5;

/**
 * Starts the questions before booking and before distributing anew, and the reload while a run is waiting or working.
 */
export const init = () => {
    const page = document.querySelector('[data-region="batch-page"]');
    if (!page) {
        return;
    }
    // Booking all exams, and distributing again over changes of the trainers, can not be undone with one click.
    // The question sits on the button when one form has several buttons, else on the form.
    page.querySelectorAll('form').forEach((form) => {
        form.addEventListener('submit', (event) => {
            const question = event.submitter?.dataset.question ?? form.dataset.question;
            if (question && !window.confirm(question)) {
                event.preventDefault();
            }
        });
    });
    if (page.dataset.busy) {
        window.setTimeout(() => window.location.reload(), INTERVAL * 1000);
    }
};
