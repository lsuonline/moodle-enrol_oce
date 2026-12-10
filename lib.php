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
 * Defines the OCE enrollment plugin and its course navigation callback.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Provides the OCE enrol plugin, which enrolls learners from the OCE web service.
 */
class enrol_oce_plugin extends enrol_plugin {

    /**
     * Runs a full sync of every section.
     *
     * @param bool $verbose True to print progress lines.
     * @param callable|null $printer The line printer, or null to use mtrace.
     * @return \enrol_oce\report The report for the run.
     */
    public static function run_full_sync(bool $verbose = true, ?callable $printer = null): \enrol_oce\report {
        $report = new \enrol_oce\report('Full sync', $verbose, $printer);

        // Allow only one full sync at a time.
        $factory = \core\lock\lock_config::get_lock_factory('enrol_oce');
        $lock = $factory->get_lock('fullsync', 10);
        if (!$lock) {
            $report->log('Another OCE full sync is already running; not starting another.');
            $report->busy = true;
            return $report;
        }

        try {
            try {
                (new \enrol_oce\sync($report))->run_full();
            } catch (\Throwable $e) {
                $report->error($e->getMessage());
            }

            // Print the summary for the task log, which the email shows in its own form instead.
            $report->log($report->summary(), false);

            // Email the run log after every full sync, whether or not anything went wrong.
            $report->send(true);

            // Store the time and summary of this run for the settings page.
            set_config('lastfullsync', time(), 'enrol_oce');
            set_config('lastfullsyncsummary', $report->summary(), 'enrol_oce');
        } finally {
            $lock->release();
        }

        return $report;
    }

    /**
     * Checks whether the base URL and token are filled in.
     *
     * @return bool True when both are set.
     */
    public static function is_configured(): bool {
        $config = get_config('enrol_oce');
        return !empty($config->baseurl) && !empty($config->token);
    }

    /**
     * Reprocesses one course.
     *
     * @param int $courseid The course id.
     * @param bool $verbose True to print progress lines.
     * @param callable|null $printer The line printer, or null to use mtrace.
     * @return \enrol_oce\report The report for the run.
     */
    public static function run_course_reprocess(int $courseid, bool $verbose = true,
            ?callable $printer = null): \enrol_oce\report {
        global $DB;

        $shortname = $DB->get_field('course', 'shortname', ['id' => $courseid]);
        $report = new \enrol_oce\report("Reprocess $shortname", $verbose, $printer);
        $report->log("Reprocessing OCE enrollment for course $courseid ($shortname).");

        try {
            (new \enrol_oce\sync($report))->run_course($courseid);
        } catch (\Throwable $e) {
            $report->error($e->getMessage());
        }

        // Print the summary for the page, which the email shows in its own form instead.
        $report->log($report->summary(), false);
        $report->send();

        return $report;
    }

    /**
     * Returns the course's OCE enrol instance, creating it if it is missing.
     *
     * @param stdClass $course The course.
     * @return stdClass The enrol instance.
     */
    public function get_or_create_instance(stdClass $course): stdClass {
        global $DB;

        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'oce'], '*', IGNORE_MULTIPLE);
        if ($instance) {
            return $instance;
        }

        $id = $this->add_instance($course, ['roleid' => (int) $this->get_config('roleid')]);

        return $DB->get_record('enrol', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Checks whether a course has OCE sections mapped to it.
     *
     * @param int $courseid The course id.
     * @return bool True when at least one section is mapped to the course.
     */
    public static function course_has_sections(int $courseid): bool {
        global $DB;
        return $DB->record_exists('enrol_oce_sections', ['courseid' => $courseid]);
    }

    /**
     * Prevents adding instances by hand, because the sync creates them.
     *
     * @param int $courseid The course id.
     * @return bool Always false.
     */
    public function can_add_instance($courseid) {
        return false;
    }

    /**
     * Checks whether the instance can be deleted in the user interface.
     *
     * @param stdClass $instance The enrol instance.
     * @return bool True when the user has enrol/oce:config.
     */
    public function can_delete_instance($instance) {
        return has_capability('enrol/oce:config', context_course::instance($instance->courseid));
    }

    /**
     * Checks whether the instance can be hidden or shown in the user interface.
     *
     * @param stdClass $instance The enrol instance.
     * @return bool True when the user has enrol/oce:config.
     */
    public function can_hide_show_instance($instance) {
        return has_capability('enrol/oce:config', context_course::instance($instance->courseid));
    }

    /**
     * Allows manual unenrolment by users who have enrol/oce:unenrol.
     *
     * @param stdClass $instance The enrol instance.
     * @return bool Always true.
     */
    public function allow_unenrol(stdClass $instance) {
        return true;
    }

    /**
     * Allows manual editing of enrolment dates and status by users who have enrol/oce:manage.
     *
     * @param stdClass $instance The enrol instance.
     * @return bool Always true.
     */
    public function allow_manage(stdClass $instance) {
        return true;
    }

    /**
     * Adds a reprocess icon to the instance's row on the Enrolment methods page.
     *
     * @param stdClass $instance The enrol instance.
     * @return array The action icons.
     */
    public function get_action_icons(stdClass $instance) {
        global $OUTPUT;

        $icons = parent::get_action_icons($instance);
        $context = context_course::instance($instance->courseid);

        // Only offer reprocessing to users who may run it, in courses that have OCE sections.
        if (has_capability('enrol/oce:reprocess', $context) && self::course_has_sections((int) $instance->courseid)) {
            $icons[] = $OUTPUT->action_icon(
                new moodle_url('/enrol/oce/reprocess.php', ['courseid' => $instance->courseid]),
                new pix_icon('i/reload', get_string('reprocess', 'enrol_oce'), 'core', ['class' => 'iconsmall'])
            );
        }

        return $icons;
    }

    /**
     * Restores an enrol instance from a backup.
     *
     * @param restore_enrolments_structure_step $step The restore step.
     * @param stdClass $data The instance data.
     * @param stdClass $course The target course.
     * @param int $oldid The old instance id.
     */
    public function restore_instance(restore_enrolments_structure_step $step, stdClass $data, $course, $oldid) {
        global $DB;

        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'oce'], '*', IGNORE_MULTIPLE);
        $instanceid = $instance ? $instance->id : $this->add_instance($course, (array) $data);

        $step->set_mapping('enrol', $oldid, $instanceid);
    }

    /**
     * Restores a user enrolment from a backup.
     *
     * @param restore_enrolments_structure_step $step The restore step.
     * @param stdClass $data The user enrolment data.
     * @param stdClass $instance The enrol instance.
     * @param int $userid The user id.
     * @param int $oldinstancestatus The old instance status.
     */
    public function restore_user_enrolment(restore_enrolments_structure_step $step, $data, $instance, $userid, $oldinstancestatus) {
        $this->enrol_user($instance, $userid, null, $data->timestart, $data->timeend, $data->status);
    }

    /**
     * Restores a role assignment from a backup.
     *
     * @param stdClass $instance The enrol instance.
     * @param int $roleid The role id.
     * @param int $userid The user id.
     * @param int $contextid The context id.
     */
    public function restore_role_assignment($instance, $roleid, $userid, $contextid) {
        role_assign($roleid, $userid, $contextid, 'enrol_oce', $instance->id);
    }
}

/**
 * Adds a "Reprocess OCE enrollment" link to the course's Participants menu.
 *
 * @param navigation_node $navigation The course administration node.
 * @param stdClass $course The course.
 * @param context $context The course context.
 */
function enrol_oce_extend_navigation_course($navigation, $course, $context) {

    if (!has_capability('enrol/oce:reprocess', $context)) {
        return;
    }

    // Only show the link in courses that have OCE sections.
    if (!enrol_oce_plugin::course_has_sections((int) $course->id)) {
        return;
    }

    $node = navigation_node::create(
        get_string('reprocess', 'enrol_oce'),
        new moodle_url('/enrol/oce/reprocess.php', ['courseid' => $course->id]),
        navigation_node::TYPE_SETTING,
        null,
        'enrol_oce_reprocess',
        new pix_icon('t/enrolusers', '')
    );

    $usersnode = $navigation->get('users');
    if ($usersnode) {
        $usersnode->add_node($node);
    } else {
        $navigation->add_node($node);
    }
}
