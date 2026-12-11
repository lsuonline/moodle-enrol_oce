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
 * Stores and reads the mappings from course code prefixes to Moodle course categories.
 *
 * A mapping is used for sections that have no department, or whose department has no category.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class prefixes {

    /** @var string The table that holds the mappings. */
    public const TABLE = 'enrol_oce_prefixes';

    /**
     * Normalises a prefix typed by an admin.
     *
     * @param string $prefix The prefix.
     * @return string The trimmed, upper-case prefix.
     */
    public static function normalise(string $prefix): string {
        return strtoupper(trim($prefix));
    }

    /**
     * Checks that a prefix is one to twenty letters, which is what prefix_of() can produce.
     *
     * @param string $prefix The normalised prefix.
     * @return bool True when the prefix is valid.
     */
    public static function valid(string $prefix): bool {
        return (bool) preg_match('/^[A-Z]{1,20}$/', $prefix);
    }

    /**
     * Returns every mapping with its category's name, ordered by prefix.
     *
     * @return \stdClass[] The mappings keyed by id, each with categoryname, which is null when the category no longer exists.
     */
    public static function all(): array {
        global $DB;

        $sql = 'SELECT p.*, c.name AS categoryname
                  FROM {' . self::TABLE . '} p
             LEFT JOIN {course_categories} c ON c.id = p.categoryid
              ORDER BY p.prefix';

        return $DB->get_records_sql($sql);
    }

    /**
     * Adds a mapping, or updates one when an id is given.
     *
     * @param string $prefix The prefix.
     * @param int $categoryid The course category id.
     * @param int $id The id of the mapping to update, or 0 to add one.
     * @return int The mapping id.
     * @throws \coding_exception When the prefix is not valid or the category does not exist.
     */
    public static function save(string $prefix, int $categoryid, int $id = 0): int {
        global $DB;

        $prefix = self::normalise($prefix);
        if (!self::valid($prefix)) {
            throw new \coding_exception("Invalid prefix '$prefix'.");
        }
        if (!$DB->record_exists('course_categories', ['id' => $categoryid])) {
            throw new \coding_exception("Course category $categoryid does not exist.");
        }

        $now = time();
        $rec = (object) ['prefix' => $prefix, 'categoryid' => $categoryid, 'timemodified' => $now];
        if ($id) {
            $rec->id = $id;
            $DB->update_record(self::TABLE, $rec);
            return $id;
        }

        $rec->timecreated = $now;
        return (int) $DB->insert_record(self::TABLE, $rec);
    }

    /**
     * Deletes a mapping.
     *
     * @param int $id The mapping id.
     */
    public static function delete(int $id): void {
        global $DB;

        $DB->delete_records(self::TABLE, ['id' => $id]);
    }

    /**
     * Returns the category mapped to a prefix, if the category still exists.
     *
     * @param string $prefix The prefix.
     * @return int The category id, or 0 when the prefix is not mapped or its category is gone.
     */
    public static function category_for(string $prefix): int {
        global $DB;

        $sql = 'SELECT c.id
                  FROM {' . self::TABLE . '} p
                  JOIN {course_categories} c ON c.id = p.categoryid
                 WHERE p.prefix = :prefix';

        return (int) $DB->get_field_sql($sql, ['prefix' => self::normalise($prefix)]);
    }

    /**
     * Counts the synced sections for each course code prefix.
     *
     * A section with a department is counted under withdepartment, because its department decides its
     * category first. Prefixes are returned in alphabetical order.
     *
     * @return array<string,\stdClass> Objects with sections and withdepartment counts, keyed by prefix.
     */
    public static function usage(): array {
        global $DB;

        $usage = [];
        $rs = $DB->get_recordset('enrol_oce_sections', null, '', 'id, course_code, department_code, department_name');
        foreach ($rs as $rec) {
            $prefix = categories::prefix_of((string) $rec->course_code);
            if ($prefix === '') {
                continue;
            }
            $usage[$prefix] ??= (object) ['sections' => 0, 'withdepartment' => 0];
            $usage[$prefix]->sections++;
            if ((string) $rec->department_code !== '' || (string) $rec->department_name !== '') {
                $usage[$prefix]->withdepartment++;
            }
        }
        $rs->close();
        ksort($usage);

        return $usage;
    }
}
