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

use enrol_oce\prefixes;

/**
 * Adds or edits the mapping from one course code prefix to a course category.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class prefix_form extends \moodleform {

    /**
     * Defines the prefix and category fields.
     */
    protected function definition(): void {
        $mform = $this->_form;

        $mform->addElement('hidden', 'id', 0);
        $mform->setType('id', PARAM_INT);

        $mform->addElement('text', 'prefix', get_string('prefix', 'enrol_oce'), ['size' => 20, 'maxlength' => 20]);
        $mform->setType('prefix', PARAM_TEXT);
        $mform->addRule('prefix', null, 'required', null, 'client');
        $mform->addHelpButton('prefix', 'prefix', 'enrol_oce');

        // Start with no category chosen, so a mapping is never saved to the first category by accident.
        $mform->addElement('autocomplete', 'categoryid', get_string('prefixcategory', 'enrol_oce'),
            [0 => get_string('choosedots')] + \core_course_category::make_categories_list());
        $mform->setType('categoryid', PARAM_INT);
        $mform->addRule('categoryid', null, 'required', null, 'client');

        $this->add_action_buttons(!empty($this->_customdata['editing']), get_string('prefixsave', 'enrol_oce'));
    }

    /**
     * Checks that the prefix is valid and not already mapped, and that the category exists.
     *
     * @param array $data The submitted data.
     * @param array $files The submitted files.
     * @return array The errors keyed by field name.
     */
    public function validation($data, $files): array {
        global $DB;

        $errors = parent::validation($data, $files);

        $prefix = prefixes::normalise((string) $data['prefix']);
        if (!prefixes::valid($prefix)) {
            $errors['prefix'] = get_string('prefixinvalid', 'enrol_oce');
        } else {
            $other = $DB->get_field(prefixes::TABLE, 'id', ['prefix' => $prefix]);
            if ($other && (int) $other !== (int) $data['id']) {
                $errors['prefix'] = get_string('prefixexists', 'enrol_oce', $prefix);
            }
        }

        if (empty($data['categoryid']) || !$DB->record_exists('course_categories', ['id' => (int) $data['categoryid']])) {
            $errors['categoryid'] = get_string('required');
        }

        return $errors;
    }
}
