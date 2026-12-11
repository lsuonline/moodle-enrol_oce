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

/**
 * Lets site admins map each roster status from the API to enrolling or unenrolling the learner.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use enrol_oce\form\status_form;
use enrol_oce\statuses;

// Only users with moodle/site:config reach this page, because admin_externalpage_setup() checks the page's capability.
admin_externalpage_setup('enrol_oce_statuses');

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);
$pageurl = new moodle_url('/enrol/oce/statuses.php');

// Delete an unused status after the admin confirms.
if ($action === 'delete' && $id) {
    $status = $DB->get_field(statuses::TABLE, 'status', ['id' => $id], MUST_EXIST);
    if (optional_param('confirm', 0, PARAM_BOOL) && confirm_sesskey()) {
        if (statuses::delete($id)) {
            redirect($pageurl, get_string('statusdeleted', 'enrol_oce', $status), null, \core\output\notification::NOTIFY_SUCCESS);
        }
        redirect($pageurl, get_string('statusinuse', 'enrol_oce', $status), null, \core\output\notification::NOTIFY_ERROR);
    }

    echo $OUTPUT->header();
    echo $OUTPUT->confirm(get_string('statusdeleteconfirm', 'enrol_oce', s($status)),
        new moodle_url($pageurl, ['action' => 'delete', 'id' => $id, 'confirm' => 1, 'sesskey' => sesskey()]),
        $pageurl);
    echo $OUTPUT->footer();
    die();
}

$all = statuses::all();
$form = new status_form($pageurl, ['statuses' => $all]);

if ($data = $form->get_data()) {
    // Save the action of every listed status, ignoring any id that is not a stored status.
    foreach ((array) ($data->map ?? []) as $statusid => $value) {
        if (isset($all[$statusid]) && statuses::valid_action((string) $value)) {
            statuses::set_action((int) $statusid, (string) $value);
        }
    }

    // Add a status ahead of time when one was entered.
    $new = statuses::normalise($data->newstatus ?? '');
    if ($new !== '' && statuses::valid_action((string) $data->newaction)) {
        statuses::add($new, (string) $data->newaction);
    }

    redirect($pageurl, get_string('statussaved', 'enrol_oce'), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('statuses', 'enrol_oce'));
echo html_writer::tag('p', get_string('statuses_intro', 'enrol_oce'));
$form->display();
echo $OUTPUT->footer();
