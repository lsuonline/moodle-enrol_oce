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

namespace enrol_oce;

defined('MOODLE_INTERNAL') || die();

/**
 * Keeps the plugin's metadata tables clean when Moodle courses and users are deleted.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {

    /**
     * Clears the course mapping and roster metadata of a deleted course.
     *
     * The section metadata is kept with no course, so the next full sync maps the section again
     * or creates a new course for it.
     *
     * @param \core\event\course_deleted $event The course deleted event.
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;

        $courseid = (int) $event->objectid;

        $DB->delete_records('enrol_oce_enrollments', ['courseid' => $courseid]);
        $DB->execute('UPDATE {enrol_oce_sections} SET courseid = 0, groupid = 0, timemodified = :now
                       WHERE courseid = :courseid', ['now' => time(), 'courseid' => $courseid]);
    }

    /**
     * Removes the prefix mappings to a deleted course category.
     *
     * Sections with those prefixes fall back to the base category until the prefix is mapped again.
     *
     * @param \core\event\course_category_deleted $event The course category deleted event.
     */
    public static function course_category_deleted(\core\event\course_category_deleted $event): void {
        global $DB;

        $DB->delete_records(prefixes::TABLE, ['categoryid' => (int) $event->objectid]);
    }

    /**
     * Removes the learner and roster metadata of a deleted user.
     *
     * The next sync looks the learner up again and links them to another user or creates one.
     *
     * @param \core\event\user_deleted $event The user deleted event.
     */
    public static function user_deleted(\core\event\user_deleted $event): void {
        global $DB;

        $userid = (int) $event->objectid;

        $DB->delete_records('enrol_oce_enrollments', ['userid' => $userid]);
        $DB->delete_records('enrol_oce_learners', ['userid' => $userid]);
    }
}
