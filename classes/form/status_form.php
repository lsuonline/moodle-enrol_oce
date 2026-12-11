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

namespace enrol_oce\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

use enrol_oce\statuses;

/**
 * Maps every known roster status to enroll or unenroll, and adds new statuses ahead of time.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class status_form extends \moodleform {

    /**
     * Defines one action menu per status, followed by the fields to add a status.
     */
    protected function definition(): void {
        global $OUTPUT;

        $mform = $this->_form;
        $options = self::options();
        $pageurl = new \moodle_url('/enrol/oce/statuses.php');

        foreach ($this->_customdata['statuses'] as $rec) {
            $label = s($rec->status);
            if ($rec->action === null) {
                $label .= ' ' . \html_writer::span(get_string('statusunmapped', 'enrol_oce'),
                    'badge badge-warning bg-warning text-dark');
            }

            // Show how many roster entries use the status, and offer to delete it when none do.
            $entries = (int) $rec->entries;
            $info = $entries === 1 ? get_string('statusentry', 'enrol_oce') : get_string('statusentries', 'enrol_oce', $entries);
            if (!$entries) {
                $info .= ' ' . $OUTPUT->action_icon(new \moodle_url($pageurl, ['action' => 'delete', 'id' => $rec->id]),
                    new \pix_icon('t/delete', get_string('statusdelete', 'enrol_oce', $rec->status)));
            }

            $mform->addGroup([
                $mform->createElement('select', "map[{$rec->id}]", '', $options),
                $mform->createElement('static', "info{$rec->id}", '', $info),
            ], "status{$rec->id}", $label, ' ', false);
            $mform->setType("map[{$rec->id}]", PARAM_ALPHA);
            $mform->setDefault("map[{$rec->id}]", (string) $rec->action);
        }

        $mform->addElement('header', 'addheader', get_string('statusadd', 'enrol_oce'));
        $mform->addElement('text', 'newstatus', get_string('statusname', 'enrol_oce'), ['size' => 30, 'maxlength' => 30]);
        $mform->setType('newstatus', PARAM_TEXT);
        $mform->addHelpButton('newstatus', 'statusadd', 'enrol_oce');
        $mform->addElement('select', 'newaction', get_string('statusactionlabel', 'enrol_oce'), $options);
        $mform->setType('newaction', PARAM_ALPHA);
        $mform->setDefault('newaction', '');

        $this->add_action_buttons(false, get_string('statussave', 'enrol_oce'));
    }

    /**
     * Returns the choices for a status's action.
     *
     * @return array<string,string> The action labels keyed by action, where an empty key leaves the status unmapped.
     */
    public static function options(): array {
        return [
            statuses::ENROLL => get_string('statusaction_enroll', 'enrol_oce'),
            statuses::UNENROLL => get_string('statusaction_unenroll', 'enrol_oce'),
            '' => get_string('statusaction_none', 'enrol_oce'),
        ];
    }

    /**
     * Checks that a status being added is valid and not already listed.
     *
     * @param array $data The submitted data.
     * @param array $files The submitted files.
     * @return array The errors keyed by field name.
     */
    public function validation($data, $files): array {
        global $DB;

        $errors = parent::validation($data, $files);

        $raw = trim((string) ($data['newstatus'] ?? ''));
        if ($raw !== '') {
            $status = statuses::normalise($raw);
            $changed = $status !== \core_text::strtolower($raw);
            if (\core_text::strlen($raw) > statuses::LENGTH || $changed || !statuses::valid($status)) {
                $errors['newstatus'] = get_string('statusinvalid', 'enrol_oce');
            } else if ($DB->record_exists(statuses::TABLE, ['status' => $status])) {
                $errors['newstatus'] = get_string('statusexists', 'enrol_oce', $status);
            }
        }

        return $errors;
    }
}
