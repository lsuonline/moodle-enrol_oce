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

/**
 * Stores and reads what each roster status from the API means in Moodle.
 *
 * A status maps to enroll or unenroll. A status the sync has not seen before is recorded with the
 * action set by the newstatusaction setting, which by default is no action: roster entries with an
 * unmapped status leave the learner's Moodle enrolment as it is until an admin maps the status.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class statuses {

    /** @var string The table that holds the mappings. */
    public const TABLE = 'enrol_oce_statuses';

    /** @var string The status enrolls the learner, using the roster's dates. */
    public const ENROLL = 'enroll';

    /** @var string The status unenrolls the learner, using the unenroll action setting. */
    public const UNENROLL = 'unenroll';

    /** @var int The length of the status column. */
    public const LENGTH = 30;

    /** @var array<string,string> The statuses known when the plugin is installed, and what they mean. */
    public const DEFAULTS = [
        'enrolled' => self::ENROLL,
        'completed' => self::ENROLL,
        'unenrolled' => self::UNENROLL,
        'suspended' => self::UNENROLL,
        'dropped' => self::UNENROLL,
        'no_show' => self::UNENROLL,
        'waitlisted' => self::UNENROLL,
    ];

    /**
     * Normalises a status from the API or from an admin.
     *
     * @param mixed $status The status.
     * @return string The cleaned, lower-case status, which may be empty.
     */
    public static function normalise(mixed $status): string {
        return \core_text::strtolower(clean::text($status, self::LENGTH));
    }

    /**
     * Checks that a status can be mapped.
     *
     * The missing status is the plugin's own marker for a learner who left the roster, so it cannot be mapped.
     *
     * @param string $status The normalised status.
     * @return bool True when the status can be stored.
     */
    public static function valid(string $status): bool {
        return $status !== '' && $status !== sync::STATUS_MISSING;
    }

    /**
     * Checks that an action is enroll, unenroll, or empty for no action.
     *
     * @param string $action The action.
     * @return bool True when the action is valid.
     */
    public static function valid_action(string $action): bool {
        return in_array($action, ['', self::ENROLL, self::UNENROLL], true);
    }

    /**
     * Adds the default statuses that are not stored yet, keeping any mapping an admin has changed.
     */
    public static function seed(): void {
        global $DB;

        $now = time();
        foreach (self::DEFAULTS as $status => $action) {
            if (!$DB->record_exists(self::TABLE, ['status' => $status])) {
                $DB->insert_record(self::TABLE, (object) [
                    'status' => $status, 'action' => $action, 'timecreated' => $now, 'timemodified' => $now,
                ]);
            }
        }
    }

    /**
     * Returns every mapping, with the number of roster rows that have each status, ordered by status.
     *
     * @return \stdClass[] The mappings keyed by id, each with an entries count.
     */
    public static function all(): array {
        global $DB;

        $sql = 'SELECT s.id, s.status, s.action, s.timecreated, s.timemodified, COUNT(e.id) AS entries
                  FROM {' . self::TABLE . '} s
             LEFT JOIN {enrol_oce_enrollments} e ON e.status = s.status
              GROUP BY s.id, s.status, s.action, s.timecreated, s.timemodified
              ORDER BY s.status';

        return $DB->get_records_sql($sql);
    }

    /**
     * Returns the action for every stored status.
     *
     * @return array<string,string> The actions keyed by status, where an empty action means the status is not mapped.
     */
    public static function actions(): array {
        global $DB;

        return array_map('strval', $DB->get_records_menu(self::TABLE, null, '', 'status, action'));
    }

    /**
     * Records a status the sync has not seen before, with the action from the newstatusaction setting.
     *
     * @param string $status The normalised status.
     * @param string $action The action for new statuses, or an empty string to leave the status unmapped.
     * @return string The action stored, which may be empty.
     */
    public static function add(string $status, string $action = ''): string {
        global $DB;

        if (!self::valid($status) || !self::valid_action($action)) {
            throw new \coding_exception("Invalid roster status '$status' or action '$action'.");
        }

        // Another process may have added the same status a moment ago, so use its action when it did.
        $existing = $DB->get_field(self::TABLE, 'action', ['status' => $status]);
        if ($existing !== false) {
            return (string) $existing;
        }

        $now = time();
        try {
            $DB->insert_record(self::TABLE, (object) [
                'status' => $status, 'action' => $action === '' ? null : $action, 'timecreated' => $now, 'timemodified' => $now,
            ]);
        } catch (\dml_write_exception $e) {
            return (string) $DB->get_field(self::TABLE, 'action', ['status' => $status]);
        }

        return $action;
    }

    /**
     * Changes the action of a stored status.
     *
     * @param int $id The mapping id.
     * @param string $action The action, or an empty string to leave the status unmapped.
     */
    public static function set_action(int $id, string $action): void {
        global $DB;

        if (!self::valid_action($action)) {
            throw new \coding_exception("Invalid action '$action'.");
        }

        $current = $DB->get_field(self::TABLE, 'action', ['id' => $id], MUST_EXIST);
        if ((string) $current === $action) {
            return;
        }

        $DB->update_record(self::TABLE, (object) [
            'id' => $id, 'action' => $action === '' ? null : $action, 'timemodified' => time(),
        ]);
    }

    /**
     * Deletes a status that no roster row uses.
     *
     * @param int $id The mapping id.
     * @return bool True when the status was deleted, or false when roster rows still use it.
     */
    public static function delete(int $id): bool {
        global $DB;

        $status = $DB->get_field(self::TABLE, 'status', ['id' => $id], MUST_EXIST);
        if ($DB->record_exists('enrol_oce_enrollments', ['status' => $status])) {
            return false;
        }

        $DB->delete_records(self::TABLE, ['id' => $id]);
        return true;
    }
}
