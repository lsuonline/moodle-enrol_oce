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

namespace enrol_oce\event;

defined('MOODLE_INTERNAL') || die();

/**
 * Records that someone reprocessed OCE enrollment for a course from the reprocess page.
 *
 * The other data holds the counts from the run: enrolled, removed, userscreated, duplicates and errors.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_reprocessed extends \core\event\base {

    /**
     * Sets the event's basic properties.
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * Returns the event name shown in the logs.
     *
     * @return string The event name.
     */
    public static function get_name() {
        return get_string('eventcoursereprocessed', 'enrol_oce');
    }

    /**
     * Returns a description of what happened.
     *
     * @return string The description.
     */
    public function get_description() {
        $o = $this->other;
        return "The user with id '{$this->userid}' reprocessed OCE enrollment for the course with id '{$this->courseid}'. "
            . 'Enrolled or updated: ' . (int) ($o['enrolled'] ?? 0)
            . ', removed or suspended: ' . (int) ($o['removed'] ?? 0)
            . ', new users: ' . (int) ($o['userscreated'] ?? 0)
            . ', duplicates: ' . (int) ($o['duplicates'] ?? 0)
            . ', errors: ' . (int) ($o['errors'] ?? 0) . '.';
    }

    /**
     * Returns the URL of the reprocess page for the course.
     *
     * @return \moodle_url The URL.
     */
    public function get_url() {
        return new \moodle_url('/enrol/oce/reprocess.php', ['courseid' => $this->courseid]);
    }

    /**
     * Declares that the counts in the other data need no mapping when a backup is restored.
     *
     * @return array An empty list, because the other data holds no ids.
     */
    public static function get_other_mapping() {
        return [];
    }

    /**
     * Checks that the event was created in a course context.
     *
     * @throws \coding_exception When the context is not a course context.
     */
    protected function validate_data() {
        parent::validate_data();
        if ($this->contextlevel != CONTEXT_COURSE) {
            throw new \coding_exception('The course_reprocessed event must be triggered in a course context.');
        }
    }
}
