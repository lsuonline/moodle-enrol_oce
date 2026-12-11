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
 * Defines the upgrade steps for the OCE enrollment plugin.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrades the plugin.
 *
 * @param int $oldversion The installed version.
 * @return bool Always true.
 */
function xmldb_enrol_oce_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026121000) {

        // Replace the due date rule JSON and the text updated_at value with one typed column per value.
        $table = new xmldb_table('enrol_oce_sections');
        $newfields = [
            new xmldb_field('due_days_after_enroll', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'due_rule_type'),
            new xmldb_field('due_days_per_concurrent', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'due_days_after_enroll'),
            new xmldb_field('due_grace_period_days', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'due_days_per_concurrent'),
            new xmldb_field('due_fixed_date', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'due_grace_period_days'),
            new xmldb_field('due_rule_updated_at', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'due_fixed_date'),
            new xmldb_field('api_updated_ts', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'due_rule_updated_at'),
        ];
        foreach ($newfields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // Copy the existing values into the new columns, using the server timezone for times without an offset.
        $tz = core_date::get_server_timezone_object();
        $tots = function($value) use ($tz): ?int {
            if (!is_string($value) || trim($value) === '') {
                return null;
            }
            try {
                return (new DateTimeImmutable(trim($value), $tz))->getTimestamp();
            } catch (Exception $e) {
                return null;
            }
        };
        $toint = fn($value): ?int => is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', trim($value)))
            ? (int) $value : null;

        $rs = $DB->get_recordset('enrol_oce_sections', null, '', 'id, due_date_rule, api_updated_at');
        foreach ($rs as $row) {
            $rule = $row->due_date_rule ? json_decode($row->due_date_rule) : null;
            $rule = is_object($rule) ? $rule : new stdClass();
            $DB->update_record('enrol_oce_sections', (object) [
                'id' => $row->id,
                'due_days_after_enroll' => $toint($rule->days_after_enroll ?? null),
                'due_days_per_concurrent' => $toint($rule->days_per_concurrent_enroll ?? null),
                'due_grace_period_days' => $toint($rule->grace_period_days ?? null),
                'due_fixed_date' => $tots($rule->fixed_due_date ?? null),
                'due_rule_updated_at' => $tots($rule->updated_at ?? null),
                'api_updated_ts' => $tots($row->api_updated_at),
            ]);
        }
        $rs->close();

        // Drop the JSON column and the text updated_at column.
        foreach (['due_date_rule', 'api_updated_at'] as $name) {
            $field = new xmldb_field($name);
            if ($dbman->field_exists($table, $field)) {
                $dbman->drop_field($table, $field);
            }
        }

        // Give the new timestamp column the old column's name.
        $field = new xmldb_field('api_updated_ts', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'due_rule_updated_at');
        $dbman->rename_field($table, $field, 'api_updated_at');

        upgrade_plugin_savepoint(true, 2026121000, 'enrol', 'oce');
    }

    if ($oldversion < 2026121005) {

        // Add the column that keeps a learner's previous UUID, so one record per person survives a new UUID.
        $table = new xmldb_table('enrol_oce_learners');
        $field = new xmldb_field('previous_learnerid', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'learnerid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $index = new xmldb_index('previous_learnerid', XMLDB_INDEX_NOTUNIQUE, ['previous_learnerid']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        // Fold each merged record from version 0.4.4 into the active record linked to the same user.
        $merged = $DB->get_records('enrol_oce_learners', ['matchstatus' => 'merged'], 'id');
        foreach ($merged as $old) {
            $active = $DB->get_records_select('enrol_oce_learners',
                "userid = :userid AND userid > 0 AND matchstatus <> 'merged'",
                ['userid' => $old->userid], 'timemodified DESC, id DESC', '*', 0, 1);
            $active = reset($active);

            // A merged record with nothing to fold into is simply a matched record again.
            if (!$active) {
                $DB->set_field('enrol_oce_learners', 'matchstatus', 'matched', ['id' => $old->id]);
                continue;
            }

            // Move the old record's roster rows to the active learner, dropping any that the active learner already has.
            foreach ($DB->get_records('enrol_oce_enrollments', ['learnerid' => $old->learnerid]) as $row) {
                $taken = ['sectionid' => $row->sectionid, 'learnerid' => $active->learnerid];
                if ($DB->record_exists('enrol_oce_enrollments', $taken)) {
                    $DB->delete_records('enrol_oce_enrollments', ['id' => $row->id]);
                } else {
                    $DB->set_field('enrol_oce_enrollments', 'learnerid', $active->learnerid, ['id' => $row->id]);
                }
            }

            // Keep the old UUID and the earliest creation time on the active record, then remove the old record.
            $DB->update_record('enrol_oce_learners', (object) [
                'id' => $active->id,
                'previous_learnerid' => $old->learnerid,
                'timecreated' => min((int) $old->timecreated, (int) $active->timecreated),
            ]);
            $DB->delete_records('enrol_oce_learners', ['id' => $old->id]);
        }

        upgrade_plugin_savepoint(true, 2026121005, 'enrol', 'oce');
    }

    if ($oldversion < 2026121007) {

        // Add the department columns, which the next sync fills from the API.
        $table = new xmldb_table('enrol_oce_sections');
        $fields = [
            new xmldb_field('department_code', XMLDB_TYPE_CHAR, '100', null, null, null, null, 'grading_scheme'),
            new xmldb_field('department_name', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'department_code'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // Add the table that maps course code prefixes to course categories.
        $table = new xmldb_table('enrol_oce_prefixes');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('prefix', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('categoryid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('prefix', XMLDB_INDEX_UNIQUE, ['prefix']);
        $table->add_index('categoryid', XMLDB_INDEX_NOTUNIQUE, ['categoryid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026121007, 'enrol', 'oce');
    }

    if ($oldversion < 2026121100) {

        // Add the table that maps roster statuses to enrolling or unenrolling.
        $table = new xmldb_table('enrol_oce_statuses');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '30', null, XMLDB_NOTNULL, null, null);
        $table->add_field('action', XMLDB_TYPE_CHAR, '10', null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('status', XMLDB_INDEX_UNIQUE, ['status']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Store the known statuses, then any other status already on stored roster rows, unmapped, for an admin to map.
        $now = time();
        $defaults = [
            'enrolled' => 'enroll', 'completed' => 'enroll', 'unenrolled' => 'unenroll', 'suspended' => 'unenroll',
            'dropped' => 'unenroll', 'no_show' => 'unenroll', 'waitlisted' => 'unenroll',
        ];
        foreach ($defaults as $status => $action) {
            if (!$DB->record_exists('enrol_oce_statuses', ['status' => $status])) {
                $DB->insert_record('enrol_oce_statuses', (object) [
                    'status' => $status, 'action' => $action, 'timecreated' => $now, 'timemodified' => $now,
                ]);
            }
        }
        $sql = 'SELECT DISTINCT status FROM {enrol_oce_enrollments} WHERE status <> :missing AND status <> :empty';
        foreach ($DB->get_fieldset_sql($sql, ['missing' => 'missing', 'empty' => '']) as $status) {
            if (!$DB->record_exists('enrol_oce_statuses', ['status' => $status])) {
                $DB->insert_record('enrol_oce_statuses', (object) [
                    'status' => $status, 'action' => null, 'timecreated' => $now, 'timemodified' => $now,
                ]);
            }
        }

        upgrade_plugin_savepoint(true, 2026121100, 'enrol', 'oce');
    }

    return true;
}
