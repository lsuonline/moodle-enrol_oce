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

namespace enrol_oce\task;

defined('MOODLE_INTERNAL') || die();

/**
 * Syncs every section, course and roster as a scheduled task.
 *
 * This task is the only way a full sync runs.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class full_sync extends \core\task\scheduled_task {

    /**
     * Returns the task name shown to administrators.
     *
     * @return string The task name.
     */
    public function get_name() {
        return get_string('task_fullsync', 'enrol_oce');
    }

    /**
     * Runs the full sync when the plugin is enabled and configured.
     */
    public function execute() {
        global $CFG;
        require_once($CFG->dirroot . '/enrol/oce/lib.php');

        // Do nothing until an administrator has enabled and configured the plugin.
        if (!enrol_is_enabled('oce')) {
            mtrace('OCE enrolment plugin is disabled; skipping.');
            return;
        }
        if (!\enrol_oce_plugin::is_configured()) {
            mtrace('OCE enrolment plugin has no base URL or token yet; skipping.');
            return;
        }

        \enrol_oce_plugin::run_full_sync(true);
    }
}
