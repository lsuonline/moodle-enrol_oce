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

namespace enrol_oce\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

defined('MOODLE_INTERNAL') || die();

/**
 * Describes, exports and deletes the personal data this plugin stores.
 *
 * Learner metadata belongs to the user context. Roster metadata belongs to the course context
 * it was applied to.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\core_userlist_provider,
        \core_privacy\local\request\plugin\provider {

    /**
     * Describes the stored data.
     *
     * @param collection $collection The metadata collection.
     * @return collection The updated collection.
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('enrol_oce_learners', [
            'learnerid' => 'privacy:metadata:enrol_oce_learners:learnerid',
            'previous_learnerid' => 'privacy:metadata:enrol_oce_learners:previous_learnerid',
            'userid' => 'privacy:metadata:enrol_oce_learners:userid',
            'student_number' => 'privacy:metadata:enrol_oce_learners:student_number',
            'universal_id' => 'privacy:metadata:enrol_oce_learners:universal_id',
            'lsu_id' => 'privacy:metadata:enrol_oce_learners:lsu_id',
            'email' => 'privacy:metadata:enrol_oce_learners:email',
            'first_name' => 'privacy:metadata:enrol_oce_learners:first_name',
            'last_name' => 'privacy:metadata:enrol_oce_learners:last_name',
        ], 'privacy:metadata:enrol_oce_learners');

        $collection->add_database_table('enrol_oce_enrollments', [
            'sectionid' => 'privacy:metadata:enrol_oce_enrollments:sectionid',
            'learnerid' => 'privacy:metadata:enrol_oce_enrollments:learnerid',
            'userid' => 'privacy:metadata:enrol_oce_enrollments:userid',
            'status' => 'privacy:metadata:enrol_oce_enrollments:status',
            'enrollment_start_date' => 'privacy:metadata:enrol_oce_enrollments:enrollment_start_date',
            'enrollment_end_date' => 'privacy:metadata:enrol_oce_enrollments:enrollment_end_date',
        ], 'privacy:metadata:enrol_oce_enrollments');

        $collection->add_external_location_link('oceapi', [
            'learnerid' => 'privacy:metadata:oceapi:learnerid',
        ], 'privacy:metadata:oceapi');

        return $collection;
    }

    /**
     * Finds the contexts that hold data for a user.
     *
     * @param int $userid The user id.
     * @return contextlist The contexts.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $list = new contextlist();

        $list->add_from_sql("SELECT ctx.id
                               FROM {context} ctx
                               JOIN {enrol_oce_learners} l ON l.userid = ctx.instanceid
                              WHERE ctx.contextlevel = :lvl AND l.userid = :userid",
            ['lvl' => CONTEXT_USER, 'userid' => $userid]);

        $list->add_from_sql("SELECT ctx.id
                               FROM {context} ctx
                               JOIN {enrol_oce_enrollments} e ON e.courseid = ctx.instanceid
                              WHERE ctx.contextlevel = :lvl AND e.userid = :userid",
            ['lvl' => CONTEXT_COURSE, 'userid' => $userid]);

        return $list;
    }

    /**
     * Finds the users who have data in a context.
     *
     * @param userlist $userlist The list of users, which is filled in here.
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();

        if ($context->contextlevel == CONTEXT_USER) {
            $userlist->add_from_sql('userid', 'SELECT userid FROM {enrol_oce_learners} WHERE userid = :userid',
                ['userid' => $context->instanceid]);
        } else if ($context->contextlevel == CONTEXT_COURSE) {
            $userlist->add_from_sql('userid', 'SELECT userid FROM {enrol_oce_enrollments} WHERE courseid = :courseid',
                ['courseid' => $context->instanceid]);
        }
    }

    /**
     * Exports a user's data.
     *
     * @param approved_contextlist $contextlist The approved contexts.
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        $userid = $contextlist->get_user()->id;
        $sub = [get_string('pluginname', 'enrol_oce')];

        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel == CONTEXT_USER) {
                $rows = $DB->get_records('enrol_oce_learners', ['userid' => $userid],
                    '', 'learnerid, previous_learnerid, student_number, universal_id, lsu_id, email, first_name, last_name');
                writer::with_context($context)->export_data($sub, (object) ['learners' => array_values($rows)]);
            } else if ($context->contextlevel == CONTEXT_COURSE) {
                $rows = $DB->get_records('enrol_oce_enrollments',
                    ['userid' => $userid, 'courseid' => $context->instanceid],
                    '', 'id, sectionid, learnerid, status, enrollment_start_date, enrollment_end_date');
                writer::with_context($context)->export_data($sub, (object) ['enrollments' => array_values($rows)]);
            }
        }
    }

    /**
     * Deletes all data in a context.
     *
     * @param \context $context The context.
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;

        if ($context->contextlevel == CONTEXT_USER) {
            $DB->delete_records('enrol_oce_learners', ['userid' => $context->instanceid]);
        } else if ($context->contextlevel == CONTEXT_COURSE) {
            $DB->delete_records('enrol_oce_enrollments', ['courseid' => $context->instanceid]);
        }
    }

    /**
     * Deletes one user's data.
     *
     * @param approved_contextlist $contextlist The approved contexts.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;

        $userid = $contextlist->get_user()->id;

        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel == CONTEXT_USER) {
                $DB->delete_records('enrol_oce_learners', ['userid' => $userid]);
            } else if ($context->contextlevel == CONTEXT_COURSE) {
                $DB->delete_records('enrol_oce_enrollments', ['userid' => $userid, 'courseid' => $context->instanceid]);
            }
        }
    }

    /**
     * Deletes several users' data in one context.
     *
     * @param approved_userlist $userlist The approved users.
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;

        $context = $userlist->get_context();
        $userids = $userlist->get_userids();
        if (!$userids) {
            return;
        }

        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);

        if ($context->contextlevel == CONTEXT_USER) {
            $DB->delete_records_select('enrol_oce_learners', "userid $insql", $params);
        } else if ($context->contextlevel == CONTEXT_COURSE) {
            $params['courseid'] = $context->instanceid;
            $DB->delete_records_select('enrol_oce_enrollments', "courseid = :courseid AND userid $insql", $params);
        }
    }
}
