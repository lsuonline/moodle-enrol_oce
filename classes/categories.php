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
 * Chooses the Moodle course category for a section's course.
 *
 * The section's department comes first. A category inside the base category whose ID number is the
 * department code is used, then a category directly under the base category with the department's
 * name. When neither exists and category creation is on, the category is created under the base
 * category with the department's name and code. A section without a usable department falls back to
 * the category mapped to its course code prefix, and then to the base category.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class categories {

    /** @var string The category came from the section's department. */
    public const DEPARTMENT = 'department';

    /** @var string The category came from the mapping for the course code prefix. */
    public const PREFIX = 'prefix';

    /** @var string The category is the base category. */
    public const BASE = 'base';

    /** @var \stdClass The plugin configuration. */
    private \stdClass $config;

    /** @var report The report for this run. */
    private report $report;

    /** @var int|null The base category id, worked out once per run. */
    private ?int $base = null;

    /** @var array<string,int> Resolved department category ids keyed by department, where 0 means none. */
    private array $departments = [];

    /** @var array<string,int> Resolved prefix category ids keyed by prefix, where 0 means none. */
    private array $prefixes = [];

    /**
     * Creates the resolver for one run.
     *
     * @param \stdClass $config The plugin configuration.
     * @param report $report The report for this run.
     */
    public function __construct(\stdClass $config, report $report) {
        $this->config = $config;
        $this->report = $report;
    }

    /**
     * Returns the upper-case letters before the first digit of a course code.
     *
     * For example, ACCT1001 gives ACCT and D1-PREVIEW gives D. A code that does not start with a
     * letter has no prefix.
     *
     * @param string $coursecode The course code.
     * @return string The prefix, or an empty string when there is none.
     */
    public static function prefix_of(string $coursecode): string {
        if (!preg_match('/^([A-Za-z]{1,20})/', trim($coursecode), $m)) {
            return '';
        }

        return strtoupper($m[1]);
    }

    /**
     * Returns the base category for this run.
     *
     * @return int The base category id.
     */
    public function base(): int {
        return $this->base ??= self::base_id($this->config);
    }

    /**
     * Returns the base category, which is the configured category or Moodle's default category.
     *
     * @param \stdClass $config The plugin configuration.
     * @return int The base category id.
     */
    public static function base_id(\stdClass $config): int {
        global $DB;

        $id = (int) ($config->category ?? 0);
        if (!$id || !$DB->record_exists('course_categories', ['id' => $id])) {
            $id = (int) \core_course_category::get_default()->id;
        }

        return $id;
    }

    /**
     * Chooses the category for a section's course.
     *
     * @param \stdClass $rec The section record.
     * @return \stdClass The category id in id, and where it came from in source.
     */
    public function resolve(\stdClass $rec): \stdClass {
        $id = $this->department((string) ($rec->department_code ?? ''), (string) ($rec->department_name ?? ''));
        if ($id) {
            return (object) ['id' => $id, 'source' => self::DEPARTMENT];
        }

        $id = $this->prefix(self::prefix_of((string) $rec->course_code));
        if ($id) {
            return (object) ['id' => $id, 'source' => self::PREFIX];
        }

        return (object) ['id' => $this->base(), 'source' => self::BASE];
    }

    /**
     * Returns the name of a category for the log.
     *
     * @param int $id The category id.
     * @return string The category name and id.
     */
    public static function describe(int $id): string {
        global $DB;

        $name = $DB->get_field('course_categories', 'name', ['id' => $id]);
        return $name === false ? "category $id" : "'$name' (category $id)";
    }

    /**
     * Finds or creates the category for a department.
     *
     * @param string $code The cleaned department code, which may be empty.
     * @param string $name The cleaned department name, which may be empty.
     * @return int The category id, or 0 when the department has no category.
     */
    private function department(string $code, string $name): int {
        if ($code === '' && $name === '') {
            return 0;
        }

        $key = \core_text::strtolower($code) . '|' . \core_text::strtolower($name);
        if (!array_key_exists($key, $this->departments)) {
            $this->departments[$key] = $this->find_department($code, $name) ?: $this->create_department($code, $name);
        }

        return $this->departments[$key];
    }

    /**
     * Finds an existing category for a department inside the base category.
     *
     * @param string $code The department code, which may be empty.
     * @param string $name The department name, which may be empty.
     * @return int The category id, or 0 when there is none.
     */
    private function find_department(string $code, string $name): int {
        global $DB;

        $base = $this->base();

        // Category ID numbers are unique, so the code can match a category at any depth inside the base category.
        if ($code !== '') {
            $cat = $DB->get_record('course_categories', ['idnumber' => $code], 'id, path');
            if ($cat && ((int) $cat->id === $base || str_contains($cat->path . '/', "/$base/"))) {
                return (int) $cat->id;
            }
        }

        // Names are not unique, so only a category directly under the base category matches by name.
        if ($name !== '') {
            $sql = 'SELECT id FROM {course_categories} WHERE parent = :parent AND '
                . $DB->sql_equal('name', ':name', false) . ' ORDER BY sortorder, id';
            $id = $DB->get_field_sql($sql, ['parent' => $base, 'name' => $name], IGNORE_MULTIPLE);
            if ($id) {
                return (int) $id;
            }
        }

        return 0;
    }

    /**
     * Creates the category for a department under the base category, when category creation is on.
     *
     * The category takes the department's name, or its code when the name is missing, and the code as
     * its ID number. When another category outside the base category already has that ID number, the new
     * category has no ID number and is matched by name on later runs.
     *
     * @param string $code The department code, which may be empty.
     * @param string $name The department name, which may be empty.
     * @return int The new category id, or 0 when none was created.
     */
    private function create_department(string $code, string $name): int {
        global $DB;

        // The setting is on unless an admin has turned it off.
        if (!($this->config->createcategories ?? 1)) {
            return 0;
        }

        // Create categories one at a time, so the scheduled task and a reprocess cannot create the same one twice.
        $factory = \core\lock\lock_config::get_lock_factory('enrol_oce');
        $lock = $factory->get_lock('categories', 60);
        if (!$lock) {
            $this->report->warning("Could not create the category for department '$code $name' "
                . 'because another process held the lock.');
            return 0;
        }

        try {
            // Check again, because another process may have created it while this one waited for the lock.
            $id = $this->find_department($code, $name);
            if ($id) {
                return $id;
            }

            $idnumber = $code;
            if ($code !== '' && $DB->record_exists('course_categories', ['idnumber' => $code])) {
                $other = (int) $DB->get_field('course_categories', 'id', ['idnumber' => $code]);
                $this->report->warning("Department '$code': category $other outside the base category already has that ID number, "
                    . 'so the new category has none.');
                $idnumber = '';
            }

            $category = \core_course_category::create((object) [
                'name' => $name !== '' ? $name : $code,
                'idnumber' => $idnumber,
                'parent' => $this->base(),
            ]);
            $this->report->log("Created category " . self::describe((int) $category->id) . " for department '"
                . ($code !== '' ? $code : $name) . "' under " . self::describe($this->base()) . '.');
            $this->report->inc('categoriescreated');

            return (int) $category->id;
        } catch (\Throwable $e) {
            $this->report->warning("Could not create the category for department '$code $name': " . $e->getMessage());
            return 0;
        } finally {
            $lock->release();
        }
    }

    /**
     * Returns the category mapped to a course code prefix, if the category still exists.
     *
     * @param string $prefix The prefix, which may be empty.
     * @return int The category id, or 0 when the prefix is not mapped.
     */
    private function prefix(string $prefix): int {
        if ($prefix === '') {
            return 0;
        }

        if (!array_key_exists($prefix, $this->prefixes)) {
            $this->prefixes[$prefix] = prefixes::category_for($prefix);
        }

        return $this->prefixes[$prefix];
    }
}
