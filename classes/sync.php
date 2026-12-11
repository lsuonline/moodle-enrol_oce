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
 * Synchronizes sections, learners and enrollments from the OCE web service into Moodle.
 *
 * Sections from the sections endpoint are stored in enrol_oce_sections and mapped to
 * Moodle courses, which are found or created. Roster entries from the roster endpoint
 * are stored in enrol_oce_enrollments and applied as user enrolments. Learners from the
 * learner endpoint are stored in enrol_oce_learners and mapped to Moodle users, which
 * are found or created.
 *
 * Rosters are applied one course at a time, so a learner who is in two sections of the
 * same course stays enrolled if either section lists them as enrolled.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sync {

    /** @var string A roster status that enrolls by default. What each status means is stored in enrol_oce_statuses. */
    public const STATUS_ENROLLED = 'enrolled';

    /** @var string A roster status that unenrolls by default. What each status means is stored in enrol_oce_statuses. */
    public const STATUS_UNENROLLED = 'unenrolled';

    /** @var string The status this plugin records for a learner who is no longer on the roster. */
    public const STATUS_MISSING = 'missing';

    /** @var string The name of the sections table. */
    private const T_SECTIONS = 'enrol_oce_sections';

    /** @var string The name of the learners table. */
    private const T_LEARNERS = 'enrol_oce_learners';

    /** @var string The name of the enrollments table. */
    private const T_ENROLLMENTS = 'enrol_oce_enrollments';

    /** @var int The largest number of roster requests allowed open at once. */
    public const MAX_CONCURRENCY = 50;

    /** @var int The largest number of days accepted in a due date rule, which is about 100 years. */
    private const MAX_DAYS = 36500;

    /** @var int The length of the learner id columns. */
    private const LEARNERID_LENGTH = 64;

    /** @var int The length of the universal id, LSU id and student number columns. */
    private const ID_LENGTH = 100;

    /** @var int The longest first or last name, which is the length of Moodle's user name columns. */
    private const NAME_LENGTH = 100;

    /** @var \stdClass The plugin configuration. */
    private \stdClass $config;

    /** @var api|null The API client, which is created on first use. */
    private ?api $api;

    /** @var array<string,\stdClass>|null The learner list keyed by learner id, or null to look learners up one at a time. */
    private ?array $learnerlist = null;

    /** @var array<string,bool> The learner ids already counted in this run's summary. */
    private array $counted = [];

    /** @var array<int,array|\Throwable> Rosters fetched ahead of processing, keyed by section id, each removed once used. */
    private array $rosters = [];

    /** @var array<string,string>|null The action for each roster status, read on first use. */
    private ?array $statusactions = null;

    /** @var categories|null The category resolver, created on first use. */
    private ?categories $categories = null;

    /** @var report The report for this run. */
    private report $report;

    /** @var \enrol_oce_plugin The enrol plugin instance. */
    private \enrol_oce_plugin $plugin;

    /** @var array<string,int> Moodle user ids keyed by learner id for this run, where 0 means the learner could not be resolved. */
    private array $usercache = [];

    /** @var string[] The section statuses whose rosters are processed. */
    private array $activestatuses;

    /**
     * Sets up a run.
     *
     * @param report $report The report that receives progress, counts and problems.
     * @param api|null $api The API client, or null to build one from the configuration on first use.
     * @param \stdClass|null $config The plugin configuration, or null to load it.
     */
    public function __construct(report $report, ?api $api = null, ?\stdClass $config = null) {
        global $CFG;
        require_once($CFG->dirroot . '/enrol/oce/lib.php');
        require_once($CFG->dirroot . '/user/lib.php');
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/group/lib.php');

        $this->report = $report;
        $this->api = $api;
        $this->config = $config ?? get_config('enrol_oce');
        $this->plugin = enrol_get_plugin('oce');

        $statuses = (string) ($this->config->activestatuses ?? 'active');
        $this->activestatuses = array_filter(array_map(
            fn($s) => \core_text::strtolower(trim($s)),
            explode(',', $statuses)
        ));

        if (!enrol_is_enabled('oce')) {
            $this->report->log('WARNING: the OCE enrolment plugin is not enabled; its enrolments will not grant access.');
        }
    }

    /**
     * Returns the API client, building it on first use so that configuration errors are reported instead of being fatal.
     *
     * @return api The API client.
     */
    private function api(): api {
        return $this->api ??= new api($this->config);
    }

    /**
     * Returns the category resolver for this run, creating it on first use.
     *
     * @return categories The category resolver.
     */
    private function categories(): categories {
        return $this->categories ??= new categories($this->config, $this->report);
    }

    /**
     * Runs a full sync of every section and every roster.
     */
    public function run_full(): void {
        $this->report->log('Fetching sections.');

        try {
            $sections = $this->api()->get_sections();
        } catch (\Throwable $e) {
            $this->report->error('Could not fetch sections: ' . $e->getMessage());
            return;
        }

        $this->report->log('Fetched ' . count($sections) . ' sections.');

        // Map each section to a course and group the sections by course.
        $bycourse = [];
        foreach ($sections as $section) {
            try {
                $rec = $this->upsert_section($section);
                $this->report->inc('sections');

                // Only active sections get courses and enrolments.
                if (!$this->is_active($rec)) {
                    $this->report->log("Section {$rec->sectionid} is '{$rec->status}', skipping rosters.");
                    continue;
                }

                $courseid = $this->ensure_course($rec);
                if ($courseid) {
                    $this->ensure_group($rec);
                    $bycourse[$courseid][$rec->sectionid] = $rec;
                }
            } catch (\Throwable $e) {
                $id = clean::text($section->id ?? '?', 80);
                $this->report->error("Section $id: " . $e->getMessage());
            }
        }

        // Fetch every learner in one paginated list, so learners are not looked up one request at a time.
        $this->prefetch_learners();

        // Fetch the roster of every section that will be processed, several at a time.
        $this->prefetch_rosters(array_merge(...array_map('array_keys', array_values($bycourse))), true);

        // Apply the rosters one course at a time.
        foreach ($bycourse as $courseid => $recs) {
            $this->process_course($courseid, $recs);
        }

        // Finish by bringing every linked Moodle user in line with their learner record.
        $this->align_users();
    }

    /**
     * Brings every Moodle user linked to a learner in line with the learner record.
     *
     * Each user gets the learner's email as both email and username, the learner's first and last name,
     * and the learner field chosen by the ID number source setting as ID number. Only the fields that
     * differ are written, and an empty learner value never blanks a user field. A change that would
     * clash with another user, or that Moodle refuses, is reported as an error and the other changes
     * for that user still go ahead. This runs at the end of every full sync unless the alignusers
     * setting is off.
     */
    private function align_users(): void {
        global $DB, $CFG;

        if (!($this->config->alignusers ?? 1)) {
            return;
        }

        $this->report->log('Aligning Moodle users with their learner records.');
        $idfield = $this->idfield();
        $sql = "SELECT l.id AS learnerrowid, l.learnerid, l.email AS learneremail, l.first_name, l.last_name,
                       l.$idfield AS learneridnumber, u.id, u.username, u.email, u.firstname, u.lastname, u.idnumber
                  FROM {" . self::T_LEARNERS . "} l
                  JOIN {user} u ON u.id = l.userid AND u.deleted = 0
              ORDER BY u.id, l.id";
        $rows = $DB->get_records_sql($sql);

        // A user linked to two learners would be pulled two ways, so such users are reported and left alone.
        $learners = [];
        foreach ($rows as $row) {
            $learners[$row->id][] = $row->learnerid;
        }

        $base = 'deleted = 0 AND mnethostid = :mnethostid AND id <> :id';
        $checked = 0;
        foreach ($rows as $row) {
            $who = "User {$row->id} ({$row->username}), learner {$row->learnerid}";
            if (count($learners[$row->id]) > 1) {
                if ($row->learnerid === $learners[$row->id][0]) {
                    $this->report->error("User {$row->id} ({$row->username}) is linked to learners "
                        . implode(', ', $learners[$row->id]) . '; not aligned.');
                }
                continue;
            }
            $checked++;

            // Work out the values the user should have, skipping any the learner record leaves empty.
            $want = [];
            $email = trim((string) $row->learneremail);
            if ($email !== '') {
                if (clean::valid_email($email)) {
                    $want['email'] = $email;
                    $want['username'] = \core_text::strtolower($email);
                } else {
                    $this->report->error("$who: learner email '$email' is not valid; email and username not aligned.");
                }
            }
            $names = ['firstname' => $row->first_name, 'lastname' => $row->last_name, 'idnumber' => $row->learneridnumber];
            foreach ($names as $f => $v) {
                if (trim((string) $v) !== '') {
                    $want[$f] = trim((string) $v);
                }
            }

            $changes = array_filter($want, fn($value, $field) => (string) $row->$field !== $value, ARRAY_FILTER_USE_BOTH);
            if (!$changes) {
                continue;
            }

            // Drop any change that would clash with another user, reporting each one.
            $params = ['mnethostid' => $CFG->mnet_localhost_id, 'id' => $row->id];
            if (isset($changes['username'])) {
                if (\core_user::clean_field($changes['username'], 'username') !== $changes['username']) {
                    $this->report->error("$who: '{$changes['username']}' is not a valid username; username not aligned.");
                    unset($changes['username']);
                } else if ($DB->record_exists_select('user', "$base AND username = :username",
                        $params + ['username' => $changes['username']])) {
                    $this->report->error("$who: username '{$changes['username']}' belongs to another user; username not aligned.");
                    unset($changes['username']);
                }
            }
            if (isset($changes['email']) && empty($CFG->allowaccountssameemail) && $DB->record_exists_select('user',
                    "$base AND " . $DB->sql_equal('email', ':email', false), $params + ['email' => $changes['email']])) {
                $this->report->error("$who: email '{$changes['email']}' belongs to another user; email not aligned.");
                unset($changes['email']);
            }
            if (isset($changes['idnumber']) && $DB->record_exists_select('user', "$base AND idnumber = :idnumber",
                    $params + ['idnumber' => $changes['idnumber']])) {
                $this->report->error("$who: ID number '{$changes['idnumber']}' belongs to another user; ID number not aligned.");
                unset($changes['idnumber']);
            }
            if (!$changes) {
                continue;
            }

            $error = self::write_user((object) (['id' => $row->id] + $changes));
            if ($error !== null) {
                $this->report->error("$who: could not align " . implode(', ', array_keys($changes)) . ": $error");
                continue;
            }

            $list = implode(', ', array_map(fn($f) => "$f '{$row->$f}' -> '{$changes[$f]}'", array_keys($changes)));
            $this->report->log("  Aligned $who: $list.");
            $this->report->inc('usersaligned');
        }

        $this->report->log("Checked $checked linked users; aligned {$this->report->counts['usersaligned']}.");
    }

    /**
     * Writes changes to a Moodle user through Moodle's user API, so events fire and caches are cleared.
     *
     * @param \stdClass $update The user id and the fields to change.
     * @return string|null The error message, or null when the user was updated.
     */
    private static function write_user(\stdClass $update): ?string {
        try {
            // Moodle 5.3 moved user_update_user() to \core\user::update_user().
            if (method_exists(\core\user::class, 'update_user')) {
                \core\user::update_user($update, false, true);
            } else {
                user_update_user($update, false, true);
            }
        } catch (\Throwable $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * Fetches every learner from the learner list endpoint for this run.
     *
     * When the list cannot be fetched, the run carries on and looks learners up one at a time, as a
     * course reprocess does.
     */
    private function prefetch_learners(): void {
        $start = microtime(true);
        try {
            $rows = $this->api()->get_learners();
        } catch (\Throwable $e) {
            $this->report->warning('Could not fetch the learner list, so learners will be looked up one at a time: '
                . $e->getMessage());
            return;
        }

        // Key the learners by their cleaned id, skipping any without a valid one.
        $list = [];
        $invalid = 0;
        foreach ($rows as $row) {
            $id = clean::id($row->id ?? null, self::LEARNERID_LENGTH);
            if ($id === null || $id === '') {
                $invalid++;
                continue;
            }
            $list[$id] = $row;
        }
        $this->learnerlist = $list;

        $this->report->log('Fetched ' . count($list) . ' learners in ' . round(microtime(true) - $start, 2) . ' seconds.');
        if ($invalid) {
            $this->report->warning("Skipped $invalid learner(s) in the learner list without a valid id.");
        }
    }

    /**
     * Fetches the rosters of the given sections, with up to the configured number of requests at a time.
     *
     * @param int[] $sectionids The API section ids.
     * @param bool $log True to log how many rosters were fetched and how long it took.
     */
    private function prefetch_rosters(array $sectionids, bool $log): void {
        if (!$sectionids) {
            return;
        }

        $concurrency = max(1, min(self::MAX_CONCURRENCY, (int) ($this->config->rosterconcurrency ?? 5)));
        $start = microtime(true);
        $fetched = $this->api()->get_rosters($sectionids, $concurrency);
        $this->rosters = array_replace($this->rosters, $fetched);

        if ($log) {
            $entries = array_sum(array_map(fn($r) => is_array($r) ? count($r) : 0, $fetched));
            $this->report->log('Fetched ' . count($fetched) . " rosters with $entries entries in "
                . round(microtime(true) - $start, 2) . " seconds, up to $concurrency at a time.");
        }
    }

    /**
     * Reprocesses one Moodle course from the rosters of the sections mapped to it.
     *
     * @param int $courseid The Moodle course id.
     * @return bool False when the course has no mapped sections, otherwise true.
     */
    public function run_course(int $courseid): bool {
        global $DB;

        $recs = $DB->get_records(self::T_SECTIONS, ['courseid' => $courseid], 'sectionid');

        if (!$recs) {
            $this->report->log("Course $courseid has no OCE sections mapped to it.");
            return false;
        }

        // Key the active sections by their API section id.
        $active = [];
        foreach ($recs as $rec) {
            if ($this->is_active($rec)) {
                $this->ensure_group($rec);
                $active[$rec->sectionid] = $rec;
            } else {
                $this->report->log("Section {$rec->sectionid} is '{$rec->status}', skipping.");
            }
        }

        if ($active) {
            $this->process_course($courseid, $active);
        }

        return true;
    }

    /**
     * Checks whether a section's status is one whose roster is processed.
     *
     * @param \stdClass $rec The section record.
     * @return bool True when the section is active.
     */
    private function is_active(\stdClass $rec): bool {
        return in_array(\core_text::strtolower((string) $rec->status), $this->activestatuses, true);
    }

    /**
     * Inserts or updates the stored metadata for a section from the API.
     *
     * @param \stdClass $s The section from the API.
     * @return \stdClass The stored section record.
     */
    private function upsert_section(\stdClass $s): \stdClass {
        global $DB;

        $sectionid = clean::positive_int($s->id ?? null);
        if ($sectionid === null) {
            throw new \moodle_exception('apibadresponse', 'enrol_oce', '', 'section without a valid id');
        }

        // Read the due date rule, which every field below treats as empty when it is missing or not an object.
        $rule = (isset($s->due_date_rule) && is_object($s->due_date_rule)) ? $s->due_date_rule : new \stdClass();

        // Read the department, which may be missing or null. A code that is not a valid identifier is dropped with a warning.
        $dept = (isset($s->department) && is_object($s->department)) ? $s->department : new \stdClass();
        $deptcode = clean::id($dept->code ?? null, 100);
        if ($deptcode === null) {
            $this->report->warning("Section $sectionid: ignored the invalid department code '"
                . clean::text($dept->code ?? '', 80) . "'.");
        }

        $data = (object) [
            'sectionid' => $sectionid,
            'course_code' => clean::text($s->course_code ?? '', 100),
            'code' => clean::text($s->code ?? '', 100),
            'section_number' => clean::text($s->section_number ?? '', 100),
            'title' => clean::text($s->title ?? '', 255),
            'status' => clean::text($s->status ?? '', 50),
            'start_date' => clean::date($s->start_date ?? null),
            'end_date' => clean::date($s->end_date ?? null),
            'grading_scheme' => clean::text($s->grading_scheme ?? '', 50),
            'department_code' => $deptcode ?: null,
            'department_name' => clean::text_or_null($dept->name ?? null, 255),
            'due_rule_type' => clean::text_or_null($rule->rule_type ?? null, 50),
            'due_days_after_enroll' => clean::int_in_range($rule->days_after_enroll ?? null, 0, self::MAX_DAYS),
            'due_days_per_concurrent' => clean::int_in_range($rule->days_per_concurrent_enroll ?? null, 0, self::MAX_DAYS),
            'due_grace_period_days' => clean::int_in_range($rule->grace_period_days ?? null, 0, self::MAX_DAYS),
            'due_fixed_date' => clean::datetime($rule->fixed_due_date ?? null),
            'due_rule_updated_at' => clean::datetime($rule->updated_at ?? null),
            'api_updated_at' => clean::datetime($s->updated_at ?? null),
            'timemodified' => time(),
        ];

        $existing = $DB->get_record(self::T_SECTIONS, ['sectionid' => $data->sectionid]);

        if ($existing) {
            $data->id = $existing->id;
            $data->courseid = $existing->courseid;
            $data->groupid = $existing->groupid;
            $DB->update_record(self::T_SECTIONS, $data);
        } else {
            $data->courseid = 0;
            $data->groupid = 0;
            $data->timecreated = $data->timemodified;
            $data->id = $DB->insert_record(self::T_SECTIONS, $data);
        }

        return $data;
    }

    /**
     * Replaces the placeholders in a naming template with values from a section record.
     *
     * The result is cleaned like any API value and cut to the given length, so it fits the Moodle field
     * it is used for.
     *
     * @param string $template The template, such as "{course_code}-{section_number}".
     * @param \stdClass $rec The section record.
     * @param int $len The maximum length of the result.
     * @return string The rendered and cleaned text.
     */
    public static function render(string $template, \stdClass $rec, int $len = 255): string {
        $vars = [
            '{id}' => (string) $rec->sectionid,
            '{course_code}' => (string) $rec->course_code,
            '{code}' => (string) $rec->code,
            '{section_number}' => (string) $rec->section_number,
            '{title}' => (string) $rec->title,
            '{status}' => (string) $rec->status,
            '{start_date}' => (string) $rec->start_date,
            '{end_date}' => (string) $rec->end_date,
            '{grading_scheme}' => (string) $rec->grading_scheme,
        ];

        return clean::text(strtr($template, $vars), $len);
    }

    /**
     * Finds or creates the Moodle course for a section and stores the mapping.
     *
     * The existing mapping is used first, then a course with the templated ID number, and then a
     * course with the templated short name. Several sections can map to one course when the
     * templates give them the same short name. A new course goes in the category chosen by
     * categories::resolve(), and an existing course that is still in the base category is moved there.
     *
     * @param \stdClass $rec The section record, which is updated in place.
     * @return int The course id, or 0 when there is no course.
     */
    private function ensure_course(\stdClass $rec): int {
        global $DB;

        // Use the existing mapping if it still points at a course that exists.
        if ($rec->courseid && $DB->record_exists('course', ['id' => $rec->courseid])) {
            $this->move_from_base((int) $rec->courseid, $rec);
            return (int) $rec->courseid;
        }

        // Course ID numbers hold 100 characters, short names 255 and full names 254.
        $idnumber = self::render((string) ($this->config->idnumbertemplate ?? 'oce-{id}'), $rec, 100);
        $shortname = self::render((string) ($this->config->shortnametemplate ?? '{course_code}-{section_number}'), $rec, 255);
        $fullname = self::render((string) ($this->config->fullnametemplate ?? '{title}'), $rec, 254);

        $course = false;
        if ($idnumber !== '') {
            $course = $DB->get_record('course', ['idnumber' => $idnumber], 'id, shortname');
        }
        if (!$course && $shortname !== '') {
            $course = $DB->get_record('course', ['shortname' => $shortname], 'id, shortname');
        }

        if ($course) {
            $this->report->log("Section {$rec->sectionid} mapped to existing course {$course->id} ({$course->shortname}).");
            $this->report->inc('coursesmapped');
            $this->move_from_base((int) $course->id, $rec);
        } else if (!empty($this->config->createcourses)) {
            if ($shortname === '') {
                throw new \moodle_exception('emptyshortname', 'enrol_oce', '', $rec->sectionid);
            }

            $category = $this->categories()->resolve($rec);

            $new = (object) [
                'category' => $category->id,
                'fullname' => $fullname !== '' ? $fullname : $shortname,
                'shortname' => $shortname,
                'idnumber' => $idnumber,
                'visible' => empty($this->config->coursevisible) ? 0 : 1,
                'summary' => '',
                'summaryformat' => FORMAT_HTML,
            ];
            if ($rec->start_date) {
                $new->startdate = self::date_to_ts($rec->start_date, false);
            }
            if ($rec->end_date) {
                $new->enddate = self::date_to_ts($rec->end_date, true);
            }

            $course = create_course($new);
            $this->report->log("Section {$rec->sectionid}: created course {$course->id} ({$course->shortname}) in "
                . categories::describe($category->id) . " from its {$category->source}.");
            $this->report->inc('coursescreated');
        } else {
            $this->report->log("Section {$rec->sectionid}: no course '$shortname' and course creation is off.");
            return 0;
        }

        // Store the mapping.
        $rec->courseid = (int) $course->id;
        $DB->set_field(self::T_SECTIONS, 'courseid', $rec->courseid, ['id' => $rec->id]);

        return $rec->courseid;
    }

    /**
     * Moves an existing course out of the base category when the section belongs somewhere else.
     *
     * Only a course that is still in the base category moves, so a course an admin has placed by hand
     * stays where it is. Moving can be turned off with the movecourses setting.
     *
     * @param int $courseid The course id.
     * @param \stdClass $rec The section record.
     */
    private function move_from_base(int $courseid, \stdClass $rec): void {
        global $DB;

        // The setting is on unless an admin has turned it off.
        if (!($this->config->movecourses ?? 1)) {
            return;
        }

        $course = $DB->get_record('course', ['id' => $courseid], 'id, category, shortname');
        $base = $this->categories()->base();
        if (!$course || (int) $course->category !== $base) {
            return;
        }

        $target = $this->categories()->resolve($rec);
        if ($target->id === $base) {
            return;
        }

        move_courses([$courseid], $target->id);
        $this->report->log("Section {$rec->sectionid}: moved course {$course->id} ({$course->shortname}) from "
            . categories::describe($base) . ' to ' . categories::describe($target->id) . " from its {$target->source}.");
        $this->report->inc('coursesmoved');
    }

    /**
     * Finds or creates the group for a section when groups per section are turned on.
     *
     * @param \stdClass $rec The section record, which is updated in place.
     * @return int The group id, or 0 when there is no group.
     */
    private function ensure_group(\stdClass $rec): int {
        global $DB;

        if (empty($this->config->creategroups) || !$rec->courseid) {
            return 0;
        }

        // Use the existing group if it is still in the same course.
        if ($rec->groupid && $DB->record_exists('groups', ['id' => $rec->groupid, 'courseid' => $rec->courseid])) {
            return (int) $rec->groupid;
        }

        $idnumber = 'oce-section-' . $rec->sectionid;
        $name = self::render((string) ($this->config->grouptemplate ?? '{course_code}-{section_number}'), $rec, 254);
        $name = $name !== '' ? $name : $idnumber;

        $groupid = $DB->get_field('groups', 'id', ['courseid' => $rec->courseid, 'idnumber' => $idnumber]);
        if (!$groupid) {
            $groupid = groups_get_group_by_name($rec->courseid, $name);
        }
        if (!$groupid) {
            $groupid = groups_create_group((object) [
                'courseid' => $rec->courseid,
                'name' => $name,
                'idnumber' => $idnumber,
            ]);
            $this->report->log("Section {$rec->sectionid}: created group '$name'.");
        }

        $rec->groupid = (int) $groupid;
        $DB->set_field(self::T_SECTIONS, 'groupid', $rec->groupid, ['id' => $rec->id]);

        return $rec->groupid;
    }

    /**
     * Fetches the roster of every section mapped to a course and applies them.
     *
     * @param int $courseid The Moodle course id.
     * @param \stdClass[] $sections The section records, keyed by API section id.
     */
    private function process_course(int $courseid, array $sections): void {
        global $DB;

        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course) {
            $this->report->error("Course $courseid no longer exists.");
            return;
        }

        // Process each course only once at a time, so the scheduled task and a faculty reprocess cannot overlap.
        $factory = \core\lock\lock_config::get_lock_factory('enrol_oce');
        $lock = $factory->get_lock('course_' . $courseid, 60);
        if (!$lock) {
            $this->report->error("Course $courseid ({$course->shortname}) is already being processed; skipped.");
            return;
        }

        try {
            $this->report->log("Course {$course->id} ({$course->shortname}): " . count($sections) . ' section(s).');

            $instance = $this->plugin->get_or_create_instance($course);

            // Collect what each user's enrolment in this course should look like, keyed by user id.
            $wanted = [];

            // Fetch the rosters a full sync did not already fetch, such as for a reprocess.
            $this->prefetch_rosters(array_keys(array_diff_key($sections, $this->rosters)), false);

            foreach ($sections as $sectionid => $rec) {
                $this->collect_section($rec, $course, $wanted);
            }

            $this->apply($instance, $wanted);
        } catch (\Throwable $e) {
            $this->report->error("Course $courseid: " . $e->getMessage());
        } finally {
            $lock->release();
        }
    }

    /**
     * Fetches one section's roster, stores its metadata, and adds each entry to the plan.
     *
     * @param \stdClass $rec The section record.
     * @param \stdClass $course The Moodle course.
     * @param array $wanted The plan for the course, as built by want().
     */
    private function collect_section(\stdClass $rec, \stdClass $course, array &$wanted): void {
        global $DB;

        $courseid = (int) $course->id;
        $sectionid = (int) $rec->sectionid;
        $groupid = (int) $rec->groupid;

        // Take the roster fetched in advance, fetching it now if it is somehow missing.
        if (!array_key_exists($sectionid, $this->rosters)) {
            $this->prefetch_rosters([$sectionid], false);
        }
        $roster = $this->rosters[$sectionid];
        unset($this->rosters[$sectionid]);
        if ($roster instanceof \Throwable) {
            $this->report->error("Section $sectionid roster: " . $roster->getMessage());
            return;
        }

        $entries = count($roster) === 1 ? '1 roster entry' : count($roster) . ' roster entries';
        $this->report->log("  Section $sectionid: $entries.");
        $this->report->inc('sectionsprocessed');

        $seen = [];
        $now = time();

        foreach ($roster as $entry) {
            $learnerid = clean::id($entry->id ?? null, self::LEARNERID_LENGTH);
            if ($learnerid === null) {
                $this->report->error("Section $sectionid: roster entry with an invalid learner id '"
                    . clean::text($entry->id ?? '', 80) . "'; skipped.");
                continue;
            }
            if ($learnerid === '') {
                $this->report->error("Section $sectionid: roster entry without a learner id.");
                continue;
            }
            $seen[$learnerid] = true;

            $status = statuses::normalise($entry->status ?? '');
            $action = $this->status_action($status, $sectionid);
            $start = clean::date($entry->enrollment_start_date ?? null);
            $end = clean::date($entry->enrollment_end_date ?? null);
            $timestart = $start ? self::date_to_ts($start, false) : 0;
            $timeend = $end ? self::date_to_ts($end, true) : 0;

            // Resolve the Moodle user for this learner, which can move roster rows to a learner's new id.
            $userid = $this->resolve_user($learnerid, $sectionid);

            // Count the entry by what its status asks for, unless it is skipped, and each learner once per run.
            $this->report->inc('entries');
            if ($userid && ($action === statuses::ENROLL || $action === statuses::UNENROLL)) {
                $this->report->inc($action === statuses::ENROLL ? 'entriesenroll' : 'entriesunenroll');
            }
            if (!isset($this->counted[$learnerid])) {
                $this->counted[$learnerid] = true;
                $this->report->inc('learners');
                if ($userid) {
                    $this->report->inc('learnerslinked');
                }
            }

            // Read the roster row after resolving, and remember which user it pointed at on the last run.
            $stored = $DB->get_record(self::T_ENROLLMENTS, ['sectionid' => $sectionid, 'learnerid' => $learnerid]) ?: null;
            $prevuserid = $stored ? (int) $stored->userid : 0;

            // Store the roster metadata.
            $row = $stored ?? (object) [
                'sectionid' => $sectionid,
                'learnerid' => $learnerid,
                'timecreated' => $now,
            ];
            $row->status = $status;
            $row->enrollment_start_date = $start;
            $row->enrollment_end_date = $end;
            $row->userid = $userid;
            $row->courseid = $courseid;
            $row->timestart = $timestart;
            $row->timeend = $timeend;
            $row->timemodified = $now;

            if (!$userid) {
                $row->moodlestatus = 'skipped';
                $row->timeprocessed = $now;
                $this->report->inc('skipped');
            } else if ($action === null) {
                $row->moodlestatus = 'skipped';
                $row->timeprocessed = $now;
                $this->report->error("Section $sectionid learner $learnerid: " . ($status === ''
                    ? 'roster entry without a status.' : "roster status '$status' is reserved by this plugin."));
                $this->report->inc('skipped');
            } else if ($action === '') {
                // An unmapped status leaves the learner's Moodle enrolment exactly as it is until an admin maps it.
                $row->moodlestatus = 'unmapped';
                $row->timeprocessed = $now;
                $this->report->unmapped_status($status);
                $this->report->inc('unmapped');
            }

            $row->moodlestatus = $row->moodlestatus ?? '';
            $row->timeprocessed = $row->timeprocessed ?? 0;
            $row = $this->save_enrollment($row);

            if ($userid && ($action === statuses::ENROLL || $action === statuses::UNENROLL)) {
                $this->want($wanted, $userid, $action === statuses::ENROLL, $timestart, $timeend, $groupid, (int) $row->id);
            }

            // When the learner now belongs to a different Moodle user, the old user no longer has a claim on this section.
            if ($userid && $prevuserid && $prevuserid !== $userid) {
                $this->report->log("  Learner $learnerid moved from user $prevuserid to $userid; removing $prevuserid from section $sectionid.");
                $this->want($wanted, $prevuserid, false, 0, 0, $groupid, 0);
            }
        }

        // Handle learners who are no longer on the roster at all.
        if (!empty($this->config->missingasunenrolled)) {
            $bylearner = [];
            foreach ($DB->get_records(self::T_ENROLLMENTS, ['sectionid' => $sectionid]) as $row) {
                $bylearner[$row->learnerid] = $row;
            }
            $gone = array_diff_key($bylearner, $seen);

            // An empty roster with stored rows looks like an API problem rather than a mass drop, so leave it alone.
            if (!$roster && $gone) {
                $this->report->error("Section $sectionid returned an empty roster; not treating "
                    . count($gone) . ' previous learners as missing.');
                return;
            }

            foreach ($gone as $row) {
                if ($row->status === self::STATUS_MISSING) {
                    continue;
                }
                $row->status = self::STATUS_MISSING;
                $row->timemodified = $now;
                $DB->update_record(self::T_ENROLLMENTS, $row);
                $this->report->log("  Learner {$row->learnerid} no longer on section $sectionid roster.");

                if ($row->userid) {
                    $this->want($wanted, (int) $row->userid, false, 0, 0, $groupid, (int) $row->id);
                }
            }
        }
    }

    /**
     * Returns what a roster status means, recording a status the sync has not seen before.
     *
     * The mappings are read once per run. A new status is stored with the action from the
     * newstatusaction setting, which by default leaves it unmapped, and is listed in the report.
     *
     * @param string $status The normalised roster status.
     * @param int $sectionid The section the status came from, for the report.
     * @return string|null The action, an empty string when the status is not mapped, or null when it cannot be used.
     */
    private function status_action(string $status, int $sectionid): ?string {
        if (!statuses::valid($status)) {
            return null;
        }

        $this->statusactions ??= statuses::actions();
        if (!array_key_exists($status, $this->statusactions)) {
            $default = (string) ($this->config->newstatusaction ?? '');
            $action = statuses::add($status, statuses::valid_action($default) ? $default : '');
            $this->statusactions[$status] = $action;
            $this->report->new_status($status, $action, $sectionid);
        }

        return $this->statusactions[$status];
    }

    /**
     * Inserts or updates an enrollment metadata row.
     *
     * @param \stdClass $row The row to save.
     * @return \stdClass The saved row, including its id.
     */
    private function save_enrollment(\stdClass $row): \stdClass {
        global $DB;

        if (!empty($row->id)) {
            $DB->update_record(self::T_ENROLLMENTS, $row);
        } else {
            $row->id = $DB->insert_record(self::T_ENROLLMENTS, $row);
        }

        return $row;
    }

    /**
     * Adds one roster row to the per-user plan for a course.
     *
     * An enrolled row takes priority over unenrolled rows. The dates widen to the earliest start
     * and the latest end, where an end of 0 means the enrolment does not end.
     *
     * @param array $wanted The plan for the course, keyed by user id.
     * @param int $userid The Moodle user id.
     * @param bool $active True when the row says the learner is enrolled.
     * @param int $timestart The row's start time.
     * @param int $timeend The row's end time, or 0 for no end.
     * @param int $groupid The section's group id, or 0 when there is no group.
     * @param int $rowid The enrollment row id, or 0 when no row should be updated.
     */
    private function want(array &$wanted, int $userid, bool $active, int $timestart, int $timeend, int $groupid, int $rowid): void {
        $w = $wanted[$userid] ?? [
            'active' => false,
            'start' => null,
            'end' => null,
            'groupsin' => [],
            'groupsout' => [],
            'rows' => [],
        ];

        if ($rowid) {
            $w['rows'][] = $rowid;
        }

        if ($active) {
            $w['active'] = true;
            $w['start'] = $w['start'] === null ? $timestart : min($w['start'], $timestart);
            if ($w['end'] === null) {
                $w['end'] = $timeend;
            } else if ($w['end'] === 0 || $timeend === 0) {
                $w['end'] = 0;
            } else {
                $w['end'] = max($w['end'], $timeend);
            }
            if ($groupid) {
                $w['groupsin'][$groupid] = $groupid;
            }
        } else if ($groupid) {
            $w['groupsout'][$groupid] = $groupid;
        }

        $wanted[$userid] = $w;
    }

    /**
     * Updates Moodle enrolments and group memberships to match the plan.
     *
     * @param \stdClass $instance The enrol instance.
     * @param array $wanted The plan for the course, as built by want().
     */
    private function apply(\stdClass $instance, array $wanted): void {
        global $DB;

        $roleid = (int) ($this->config->roleid ?? 0);
        $action = (int) ($this->config->unenrolaction ?? ENROL_EXT_REMOVED_SUSPEND);
        $context = \context_course::instance($instance->courseid);
        $now = time();

        foreach ($wanted as $userid => $w) {
            $outcome = '';

            try {
                $ue = $DB->get_record('user_enrolments', ['enrolid' => $instance->id, 'userid' => $userid]);

                $this->report->inc($w['active'] ? 'activeusers' : 'inactiveusers');
                if ($w['active']) {
                    $start = (int) ($w['start'] ?? 0);
                    $end = (int) ($w['end'] ?? 0);

                    // Only change the enrolment when something is different.
                    $unchanged = $ue
                        && (int) $ue->status === ENROL_USER_ACTIVE
                        && (int) $ue->timestart === $start
                        && (int) $ue->timeend === $end
                        && (!$roleid || user_has_role_assignment($userid, $roleid, $context->id));

                    if (!$unchanged) {
                        $this->plugin->enrol_user($instance, $userid, $roleid ?: null, $start, $end, ENROL_USER_ACTIVE);
                        $this->report->inc('enrolled');
                    }

                    foreach ($w['groupsin'] as $groupid) {
                        if (!groups_is_member($groupid, $userid)) {
                            groups_add_member($groupid, $userid, 'enrol_oce', $instance->id);
                        }
                    }
                    foreach (array_diff_key($w['groupsout'], $w['groupsin']) as $groupid) {
                        $this->remove_from_group($groupid, $userid, $action);
                    }

                    $outcome = 'enrolled';
                } else if (!$ue) {
                    // There is no enrolment to remove.
                    $outcome = 'unenrolled';
                } else {
                    $outcome = $this->remove($instance, $ue, $action, $context);
                    foreach ($w['groupsout'] as $groupid) {
                        $this->remove_from_group($groupid, $userid, $action);
                    }
                }
            } catch (\Throwable $e) {
                $this->report->error("User $userid in course {$instance->courseid}: " . $e->getMessage());
                $outcome = 'error';
            }

            // Record the outcome on every roster row for this user.
            if (!$w['rows']) {
                continue;
            }
            [$insql, $params] = $DB->get_in_or_equal($w['rows'], SQL_PARAMS_NAMED);
            $DB->execute("UPDATE {" . self::T_ENROLLMENTS . "}
                             SET moodlestatus = :outcome, timeprocessed = :now
                           WHERE id $insql",
                $params + ['outcome' => $outcome, 'now' => $now]);
        }
    }

    /**
     * Applies the configured unenrol action to one user enrolment.
     *
     * @param \stdClass $instance The enrol instance.
     * @param \stdClass $ue The user enrolment.
     * @param int $action One of the ENROL_EXT_REMOVED_* constants.
     * @param \context_course $context The course context.
     * @return string The outcome to record in the metadata.
     */
    private function remove(\stdClass $instance, \stdClass $ue, int $action, \context_course $context): string {
        $userid = (int) $ue->userid;

        switch ($action) {
            case ENROL_EXT_REMOVED_UNENROL:
                $this->plugin->unenrol_user($instance, $userid);
                $this->report->inc('unenrolled');
                return 'unenrolled';

            case ENROL_EXT_REMOVED_SUSPENDNOROLES:
                if ((int) $ue->status !== ENROL_USER_SUSPENDED) {
                    $this->plugin->update_user_enrol($instance, $userid, ENROL_USER_SUSPENDED);
                    $this->report->inc('suspended');
                }
                role_unassign_all([
                    'userid' => $userid,
                    'contextid' => $context->id,
                    'component' => 'enrol_oce',
                    'itemid' => $instance->id,
                ]);
                return 'suspended';

            case ENROL_EXT_REMOVED_KEEP:
                $this->report->inc('kept');
                return 'kept';

            case ENROL_EXT_REMOVED_SUSPEND:
            default:
                if ((int) $ue->status !== ENROL_USER_SUSPENDED) {
                    $this->plugin->update_user_enrol($instance, $userid, ENROL_USER_SUSPENDED);
                    $this->report->inc('suspended');
                }
                return 'suspended';
        }
    }

    /**
     * Removes a user from a section group unless the unenrol action is set to keep.
     *
     * @param int $groupid The group id.
     * @param int $userid The user id.
     * @param int $action One of the ENROL_EXT_REMOVED_* constants.
     */
    private function remove_from_group(int $groupid, int $userid, int $action): void {
        if ($action === ENROL_EXT_REMOVED_KEEP) {
            return;
        }
        if (groups_is_member($groupid, $userid)) {
            groups_remove_member($groupid, $userid);
        }
    }

    /** @var string[] The learner fields that can be the source of a Moodle user's ID number. */
    public const IDNUMBER_FIELDS = ['universal_id', 'student_number'];

    /**
     * Returns the learner field stored in a Moodle user's ID number, from the idnumberfield setting.
     *
     * @return string The learner field, which is universal_id unless the setting chooses student_number.
     */
    private function idfield(): string {
        $field = (string) ($this->config->idnumberfield ?? 'universal_id');
        return in_array($field, self::IDNUMBER_FIELDS, true) ? $field : 'universal_id';
    }

    /**
     * Returns the name of the ID number source for the report.
     *
     * @return string The name, such as "universal id".
     */
    private function idlabel(): string {
        return str_replace('_', ' ', $this->idfield());
    }

    /**
     * Returns the Moodle user fields kept in step with learner fields.
     *
     * @return array<string,string> The user fields keyed by learner field.
     */
    private function synced_fields(): array {
        return [
            'first_name' => 'firstname',
            'last_name' => 'lastname',
            'email' => 'email',
            $this->idfield() => 'idnumber',
        ];
    }

    /**
     * Finds the Moodle user for a learner and pushes any changed details to that user.
     *
     * In a full sync, learner details come from the learner list fetched at the start, and only a new
     * learner who is missing from that list is fetched on its own. A reprocess, or a full sync whose
     * list could not be fetched, fetches each learner on its own. When "Refresh learner details" is off,
     * a learner who is already linked to a live user keeps their stored details.
     *
     * @param string $learnerid The learner UUID.
     * @param int $sectionid The section that needs the learner, which is used in the report.
     * @return int The Moodle user id, or 0 when the learner cannot be resolved.
     */
    private function resolve_user(string $learnerid, int $sectionid): int {
        global $DB;

        if (array_key_exists($learnerid, $this->usercache)) {
            return $this->usercache[$learnerid];
        }

        $rec = $DB->get_record(self::T_LEARNERS, ['learnerid' => $learnerid]) ?: null;

        // An id kept as another record's previous id resolves through that record, so an old id still on a roster changes nothing.
        if (!$rec) {
            $current = $DB->get_record(self::T_LEARNERS, ['previous_learnerid' => $learnerid], '*', IGNORE_MULTIPLE);
            if ($current) {
                return $this->usercache[$learnerid] = $this->resolve_user($current->learnerid, $sectionid);
            }
        }

        $refresh = !empty($this->config->refreshlearners);
        $linkedlive = $rec && $rec->userid && $DB->record_exists('user', ['id' => $rec->userid, 'deleted' => 0]);

        // When refreshing is off, a known and linked learner skips the API entirely.
        if (!$refresh && $linkedlive) {
            return $this->usercache[$learnerid] = (int) $rec->userid;
        }

        // Fetch new learners always and known learners only when refreshing, otherwise re-match from the stored details.
        $fresh = null;
        $listed = $this->learnerlist !== null && isset($this->learnerlist[$learnerid]);
        if ($listed && (!$rec || $refresh)) {
            $fresh = $this->learnerlist[$learnerid];
            $this->report->inc('learnerslisted');
        } else if ($this->learnerlist !== null && $rec && $refresh) {

            // A known learner missing from the list keeps their stored details, without a request of their own.
            $this->report->warning("Learner $learnerid is not in the learner list; using stored details.");
        } else if (!$rec || $refresh) {
            $fetchfailed = false;
            try {
                $fresh = $this->api()->get_learner($learnerid);
                $this->report->inc('learnerslookedup');
            } catch (\Throwable $e) {
                $fetchfailed = true;
                $this->report->error("Learner $learnerid lookup failed: " . $e->getMessage());

                // There is nothing stored to fall back on, so skip caching and let a later section retry.
                if (!$rec) {
                    return 0;
                }
            }

            if (!$fresh && !$fetchfailed) {
                if (!$rec) {
                    $this->report->error("Learner $learnerid not found at the learner endpoint (section $sectionid).");
                    return $this->usercache[$learnerid] = 0;
                }
                $this->report->error("Learner $learnerid no longer found at the learner endpoint; using stored details.");
            }
        }

        // Clean the fetched values, and ignore them entirely when an identifier is not valid.
        $values = null;
        if ($fresh) {
            $values = self::learner_values($fresh);
            if (is_string($values)) {
                $this->report->error("Learner $learnerid: the learner endpoint returned $values; "
                    . ($rec ? 'using stored details.' : "skipped (section $sectionid)."));
                if (!$rec) {
                    return $this->usercache[$learnerid] = 0;
                }
                $values = null;
            }
        }

        // Store and match a new learner, who has no earlier values to compare against.
        if (!$rec) {
            $rec = $this->insert_learner($learnerid, $values);
            return $this->usercache[$learnerid] = $this->match_or_create($rec, null, $sectionid);
        }

        // Keep the values from the last run for a known learner, then apply the fresh values.
        $old = clone $rec;
        if ($values) {
            foreach ($values as $field => $value) {
                $rec->$field = $value;
            }
        }

        $userid = $this->match_or_create($rec, $old, $sectionid);

        return $this->usercache[$learnerid] = $userid;
    }

    /**
     * Cleans a learner from the API into the values stored on a learner record.
     *
     * Names and the email are cleaned like any text, and names are cut to the length of Moodle's name
     * columns. The universal id, LSU id and student number decide which Moodle user the learner matches,
     * so they are never altered: when one is not a valid identifier, the whole learner is rejected.
     *
     * @param \stdClass $l The learner from the API.
     * @return array|string The values keyed by learner field, or a description of the first invalid value.
     */
    public static function learner_values(\stdClass $l): array|string {
        $values = [];
        foreach (['universal_id', 'lsu_id', 'student_number'] as $field) {
            $id = clean::id($l->$field ?? null, self::ID_LENGTH);
            if ($id === null) {
                return "an invalid $field '" . clean::text($l->$field ?? '', 80) . "'";
            }
            $values[$field] = $id;
        }

        $values['email'] = clean::text($l->email ?? '', 255);
        $values['first_name'] = clean::text($l->first_name ?? '', self::NAME_LENGTH);
        $values['last_name'] = clean::text($l->last_name ?? '', self::NAME_LENGTH);

        return $values;
    }

    /**
     * Stores a new learner from the API.
     *
     * @param string $learnerid The learner UUID.
     * @param array $values The cleaned values from learner_values().
     * @return \stdClass The stored learner record.
     */
    private function insert_learner(string $learnerid, array $values): \stdClass {
        global $DB;

        $now = time();
        $rec = (object) ([
            'learnerid' => $learnerid,
            'userid' => 0,
            'matchstatus' => '',
            'timecreated' => $now,
            'timemodified' => $now,
        ] + $values);

        try {
            $rec->id = $DB->insert_record(self::T_LEARNERS, $rec);
        } catch (\dml_write_exception $e) {
            // Another process stored this learner first, so use that record.
            $rec = $DB->get_record(self::T_LEARNERS, ['learnerid' => $learnerid], '*', MUST_EXIST);
        }

        return $rec;
    }

    /**
     * Chooses the Moodle user for a learner, creates one, or reports a duplicate.
     *
     * Below, the universal id means the learner field the ID number source setting chooses, which is the
     * universal id by default and can be the student number.
     *
     * The user is chosen with the learner's current values, in this order:
     *  1. If the universal id changed since the last run and both the username and the email match one
     *     user, that user is chosen because the id was corrected.
     *  2. If exactly one user has the universal id as their ID number, that user is chosen, even when
     *     the email or username matches someone else.
     *  3. If the learner is already linked to a live user, that user is chosen.
     *  4. If exactly one user has the email as their username or email, that user is chosen.
     *  5. If nothing matches, a new user is created. A user is never created when one already matches.
     *
     * A user matches a learner exactly when the user's ID number is the universal id and both the username
     * and the email are the learner's email. When several users hold the universal id at step 2 and only one
     * of them matches exactly, that user is chosen; otherwise, as at step 4, the learner is skipped and
     * reported as a duplicate, with a match score for each user. When the chosen user is already linked to
     * another learner, the two are treated as one person if the user matches this learner exactly, or if
     * matcher::compare() scores the two learner records at or above the configured threshold with the
     * universal id or LSU id matching exactly. The existing record then takes this learner's id and values and
     * keeps its old id as previous_learnerid, so each person has one record; otherwise this learner is skipped.
     * Every duplicate is reported with its resolution.
     *
     * A learner linked to a user for the first time brings the user's details in line with the learner's,
     * apart from an ID number the user already has. After that, only values that changed since the last run
     * are pushed to the user.
     *
     * @param \stdClass $rec The learner record with its current values, which is saved here.
     * @param \stdClass|null $old The learner record as last stored, or null for a new learner.
     * @param int $sectionid The section that needs the learner, which is used in the report.
     * @return int The user id, or 0 when no user was chosen.
     */
    private function match_or_create(\stdClass $rec, ?\stdClass $old, int $sectionid): int {
        global $DB, $CFG;

        $email = trim((string) $rec->email);
        $username = \core_text::strtolower($email);
        $idfield = $this->idfield();
        $idlabel = $this->idlabel();
        $universalid = trim((string) $rec->$idfield);
        $oldid = $old ? trim((string) $old->$idfield) : '';
        $idchanged = $oldid !== '' && $universalid !== '' && $oldid !== $universalid;

        if ($email === '' && $universalid === '') {
            $this->fail_learner($rec, $old, 'invalid');
            $this->report->error("Learner {$rec->learnerid} has no email or $idlabel.");
            return 0;
        }

        $fields = 'id, username, email, idnumber, firstname, lastname, auth, suspended';
        $base = 'deleted = 0 AND mnethostid = :mnethostid';
        $params = ['mnethostid' => $CFG->mnet_localhost_id];

        // Find the users whose ID number is the learner's universal id, or student number when the setting says so.
        $byid = [];
        if ($universalid !== '') {
            $byid = $DB->get_records_select('user', "$base AND idnumber = :idnumber",
                $params + ['idnumber' => $universalid], 'id', $fields);
        }

        // Find the users matching on username or email, and note those that match on both.
        $byother = [];
        $strong = [];
        if ($email !== '') {
            $byother = $DB->get_records_select('user',
                "$base AND (username = :username OR " . $DB->sql_equal('email', ':email', false) . ')',
                $params + ['username' => $username, 'email' => $email], 'id', $fields);
            foreach ($byother as $u) {
                if ($u->username === $username && \core_text::strtolower($u->email) === $username) {
                    $strong[$u->id] = $u;
                }
            }
        }

        // Find the user this learner is already linked to, if that user still exists.
        $linked = null;
        if (!empty($rec->userid)) {
            $linked = $DB->get_record('user', ['id' => $rec->userid, 'deleted' => 0], $fields) ?: null;
        }

        // Choose a user using steps 1 to 4.
        $target = null;
        $how = '';
        if ($idchanged && count($strong) === 1) {
            $target = reset($strong);
            $how = "$idlabel changed ($oldid -> $universalid) and username and email match";
        } else if (count($byid) > 1) {
            $target = $this->pick_exact($rec, $old, $byid, $sectionid,
                "$idlabel $universalid is on " . count($byid) . ' Moodle users');
            if (!$target) {
                return 0;
            }
            $how = 'exact ID number, email and username';
        } else if (count($byid) === 1) {
            $target = reset($byid);
            $how = 'idnumber';
        } else if ($linked) {
            $target = $linked;
            $how = 'existing link';
        } else if (count($byother) > 1) {
            return $this->report_ambiguous($rec, $old, $byother, $sectionid,
                'email ' . $email . ' matches ' . count($byother) . ' Moodle users');
        } else if (count($byother) === 1) {
            $target = reset($byother);
            $how = 'username/email';
        }

        // Create a user when nothing matched, which is step 5.
        if (!$target) {
            return $this->create_user($rec, $old, $sectionid);
        }

        // A user may only belong to one learner, unless the two learner records describe the same person.
        $other = $DB->get_record_select(self::T_LEARNERS, 'userid = :userid AND learnerid <> :learnerid',
            ['userid' => $target->id, 'learnerid' => $rec->learnerid], '*', IGNORE_MULTIPLE);
        if ($other) {
            $merged = $this->merge_if_same_person($rec, $old, $other, $target, $how, $sectionid);
            if (!$merged) {
                return 0;
            }

            // Carry on with the existing record, which was already linked to this user, so only changed values are pushed.
            $rec = $merged;
            $old = $other;
            $linked = $target;
        }

        // Report a change of user.
        $relinked = $linked && (int) $linked->id !== (int) $target->id;
        if ($relinked) {
            $this->report->warning("Learner {$rec->learnerid} moved from Moodle user {$linked->id} "
                . "({$linked->username}) to user {$target->id} ({$target->username}): $how.");
        }

        // Bring a newly linked user in line with the learner, and otherwise push only values that changed since the last run.
        $firstlink = !$linked || $relinked;
        $before = $firstlink ? matcher::from_user($target, $this->idfield()) : $old;
        $skipped = $this->update_user($target, $rec, $before, $firstlink);

        $status = (!$relinked && $linked && $rec->matchstatus) ? $rec->matchstatus : 'matched';
        if (!$linked || $relinked) {
            $this->report->inc('usersmatched');
        }

        // Keep the old value of any change that was not applied, so it is retried and reported on the next run.
        $save = clone $rec;
        foreach ($skipped as $field) {
            $save->$field = $before->$field;
        }
        $this->set_learner($save, (int) $target->id, $status);
        $rec->userid = $save->userid;
        $rec->matchstatus = $status;

        return (int) $target->id;
    }

    /**
     * Decides whether a learner and the other learner record already linked to its user are the same person.
     *
     * When they are, the existing record takes this learner's id and keeps its old id as previous_learnerid,
     * this learner's own record is removed, the existing record's roster rows move to the new id, and the
     * duplicate is reported as resolved. When they are not, this learner is skipped and the duplicate is
     * reported as unresolved, with what to do.
     *
     * @param \stdClass $rec The learner record with its current values.
     * @param \stdClass|null $old The learner record as last stored, or null for a new learner.
     * @param \stdClass $other The other learner record linked to the user.
     * @param \stdClass $target The Moodle user.
     * @param string $how How the user was matched, which is used in the report.
     * @param int $sectionid The section that needs the learner, which is used in the report.
     * @return \stdClass|null The existing record carrying this learner's id and values, or null when they were not merged.
     */
    private function merge_if_same_person(\stdClass $rec, ?\stdClass $old, \stdClass $other, \stdClass $target,
            string $how, int $sectionid): ?\stdClass {
        global $DB;

        $threshold = (int) ($this->config->mergethreshold ?? 80);
        $result = matcher::compare($rec, $other);
        $score = matcher::describe($result) . ", threshold $threshold%";
        $exact = self::is_exact_match($rec, $target, $this->idfield());
        $reason = "Moodle user {$target->id} ({$target->username}, matched by $how) is already linked to "
            . "learner {$other->learnerid}";

        // Update the existing record when the user matches exactly, or the score and an exact id make them one person.
        if ($exact || matcher::is_same_person($result, $threshold)) {
            $why = $exact
                ? 'This learner matches the Moodle user exactly on ID number, email and username'
                : 'The two learner records describe the same person';

            // Remove this learner's own record first, because the learner id must stay unique.
            if (!empty($rec->id) && (int) $rec->id !== (int) $other->id) {
                $DB->delete_records(self::T_LEARNERS, ['id' => $rec->id]);
            }
            $DB->update_record(self::T_LEARNERS, (object) [
                'id' => $other->id,
                'learnerid' => $rec->learnerid,
                'previous_learnerid' => $other->learnerid,
                'timemodified' => time(),
            ]);
            $this->rekey_enrollments($other->learnerid, $rec->learnerid);

            $this->report->duplicate($rec, [$target], $sectionid, $reason, true,
                "Resolved automatically. $why, so the existing learner record was updated to learner id {$rec->learnerid}, "
                . "keeps {$other->learnerid} as its previous id, and stays linked to Moodle user {$target->id}.", $score);

            // Return the existing record with this learner's current values, ready to be saved.
            $survivor = clone $rec;
            $survivor->id = $other->id;
            $survivor->previous_learnerid = $other->learnerid;
            $survivor->userid = $other->userid;
            $survivor->matchstatus = $other->matchstatus;
            $survivor->timecreated = $other->timecreated;
            return $survivor;
        }

        // Say why the records were not merged and what an administrator can do.
        if ($threshold <= 0) {
            $why = 'Automatic merging is turned off.';
        } else if (!$result->strong) {
            $why = 'Neither the universal id nor the LSU id matches exactly.';
        } else {
            $why = "The match score is below the $threshold% threshold.";
        }
        $this->fail_learner($rec, $old, 'duplicate');
        $this->report->duplicate($rec, [$target], $sectionid, $reason, false,
            "Not resolved, and the learner was skipped. $why If they are the same person, delete the record for "
            . "learner {$other->learnerid} from enrol_oce_learners and the next sync links this learner to the user. "
            . "If they are different people, correct the email or ID number of Moodle user {$target->id}.", $score);
        return null;
    }

    /**
     * Moves roster rows from a learner's old id to its new id, keeping one row per section.
     *
     * Where the new id already has a row in a section, that row is removed and the old one takes its place,
     * so the row with the enrolment history survives.
     *
     * @param string $oldid The learner's previous id.
     * @param string $newid The learner's new id.
     */
    private function rekey_enrollments(string $oldid, string $newid): void {
        global $DB;

        foreach ($DB->get_records(self::T_ENROLLMENTS, ['learnerid' => $oldid]) as $row) {
            $DB->delete_records(self::T_ENROLLMENTS, ['sectionid' => $row->sectionid, 'learnerid' => $newid]);
            $DB->set_field(self::T_ENROLLMENTS, 'learnerid', $newid, ['id' => $row->id]);
        }
    }

    /**
     * Chooses the one user, out of several holding the universal id, that matches the learner exactly.
     *
     * When exactly one user matches exactly, the learner is linked to it and the duplicate is reported as
     * resolved. Otherwise the learner is skipped and reported with a match score for each user.
     *
     * @param \stdClass $rec The learner record with its current values.
     * @param \stdClass|null $old The learner record as last stored, or null for a new learner.
     * @param array $users The users holding the universal id.
     * @param int $sectionid The section that needs the learner, which is used in the report.
     * @param string $reason Why the learner is ambiguous.
     * @return \stdClass|null The chosen user, or null when no single user matches exactly.
     */
    private function pick_exact(\stdClass $rec, ?\stdClass $old, array $users, int $sectionid, string $reason): ?\stdClass {
        $exact = array_filter($users, fn($user) => self::is_exact_match($rec, $user, $this->idfield()));
        if (count($exact) !== 1) {
            $this->report_ambiguous($rec, $old, $users, $sectionid, $reason);
            return null;
        }

        $target = reset($exact);
        $others = implode(', ', array_map(fn($user) => $user->id, array_diff_key($users, $exact)));
        $this->report->duplicate($rec, $users, $sectionid, $reason, true,
            "Resolved automatically. Only Moodle user {$target->id} matches this learner exactly on ID number, email "
            . "and username, so the learner is linked to it. Correct the ID number of Moodle user(s) $others so this "
            . 'is not reported again.');
        return $target;
    }

    /**
     * Checks whether a Moodle user matches a learner exactly on ID number, email and username.
     *
     * @param \stdClass $rec The learner record.
     * @param \stdClass $user The user, with idnumber, email and username.
     * @param string $idfield The learner field stored in the user's ID number.
     * @return bool True when the user's ID number is that field and its username and email are the learner's email.
     */
    private static function is_exact_match(\stdClass $rec, \stdClass $user, string $idfield): bool {
        $universalid = trim((string) $rec->$idfield);
        $email = \core_text::strtolower(trim((string) $rec->email));

        return $universalid !== '' && $email !== ''
            && (string) $user->idnumber === $universalid
            && (string) $user->username === $email
            && \core_text::strtolower((string) $user->email) === $email;
    }

    /**
     * Skips a learner who matches several Moodle users and reports it with a match score for each user.
     *
     * @param \stdClass $rec The learner record with its current values.
     * @param \stdClass|null $old The learner record as last stored, or null for a new learner.
     * @param array $users The matching users.
     * @param int $sectionid The section that needs the learner, which is used in the report.
     * @param string $reason Why the learner is ambiguous.
     * @return int Always 0, because no user was chosen.
     */
    private function report_ambiguous(\stdClass $rec, ?\stdClass $old, array $users, int $sectionid, string $reason): int {
        foreach ($users as $user) {
            $user->score = matcher::describe(matcher::compare($rec, matcher::from_user($user, $this->idfield())));
        }

        $this->fail_learner($rec, $old, 'duplicate');
        $this->report->duplicate($rec, $users, $sectionid, $reason, false,
            'Not resolved, and the learner was skipped. Merge these Moodle accounts, or correct the email or ID number '
            . 'of the ones that do not belong to this learner, and the next sync links the learner.');
        return 0;
    }

    /**
     * Pushes learner fields that changed since the last run onto a Moodle user, or every differing field on a first link.
     *
     * The first name and last name are updated whenever they change. The email is updated when it
     * changes and is valid, unless another user already has it. The username follows the email only
     * when it currently equals the user's email and no other user has the new username. The ID number
     * is updated when the universal id changes, unless another user already has it. Any change that
     * is skipped is listed in the report email.
     *
     * @param \stdClass $user The target user, with id, username, email, idnumber, firstname and lastname.
     * @param \stdClass $rec The learner record with its current values.
     * @param \stdClass $old The learner record as last stored, or the user's current details on a first link.
     * @param bool $firstlink True when the learner is being linked to this user for the first time.
     * @return string[] The learner fields whose changes could not be applied.
     */
    private function update_user(\stdClass $user, \stdClass $rec, \stdClass $old, bool $firstlink = false): array {
        global $DB, $CFG;

        $changes = [];
        $skipped = [];
        $who = "user {$user->id} ({$user->username}), learner {$rec->learnerid}";
        $base = 'deleted = 0 AND mnethostid = :mnethostid AND id <> :id';
        $params = ['mnethostid' => $CFG->mnet_localhost_id, 'id' => $user->id];

        foreach ($this->synced_fields() as $lfield => $ufield) {
            $new = trim((string) $rec->$lfield);
            $was = trim((string) $old->$lfield);

            // Only push fields that changed at the source, and never set a field to blank.
            if ($new === $was || $new === '' || $new === (string) $user->$ufield) {
                continue;
            }

            if ($ufield === 'email') {
                if (!clean::valid_email($new)) {
                    $this->report->warning("$who: new email '$new' is not valid; not updated.");
                    $skipped[] = $lfield;
                    continue;
                }
                if ($DB->record_exists_select('user', "$base AND " . $DB->sql_equal('email', ':email', false),
                        $params + ['email' => $new])) {
                    $this->report->warning("$who: new email '$new' already belongs to another user; not updated.");
                    $skipped[] = $lfield;
                    continue;
                }

                // The username only follows the email for accounts whose username is their email.
                $newusername = \core_text::strtolower($new);
                if ($user->username === \core_text::strtolower((string) $user->email) && $user->username !== $newusername) {
                    if (\core_user::clean_field($newusername, 'username') !== $newusername) {
                        $this->report->warning("$who: '$newusername' is not a valid username; username not updated.");
                    } else if ($DB->record_exists_select('user', "$base AND username = :username",
                            $params + ['username' => $newusername])) {
                        $this->report->warning("$who: username '$newusername' already exists; username not updated.");
                    } else {
                        $changes['username'] = $newusername;
                    }
                }
            }

            // On a first link, keep an existing ID number another system may rely on, unless the final pass will set it anyway.
            $aligning = (bool) ($this->config->alignusers ?? 1);
            if ($firstlink && !$aligning && $ufield === 'idnumber' && trim((string) $user->idnumber) !== '') {
                $this->report->warning("$who: has ID number '{$user->idnumber}', but the learner's {$this->idlabel()} is '$new'; "
                    . 'not changed.');
                continue;
            }

            if ($ufield === 'idnumber' && $DB->record_exists_select('user', "$base AND idnumber = :idnumber",
                    $params + ['idnumber' => $new])) {
                $this->report->warning("$who: idnumber '$new' already belongs to another user; not updated.");
                $skipped[] = $lfield;
                continue;
            }

            $changes[$ufield] = $new;
        }

        if (!$changes) {
            return $skipped;
        }

        $error = self::write_user((object) (['id' => $user->id] + $changes));
        if ($error !== null) {
            $this->report->error("$who: update failed: $error");
            return array_keys($this->synced_fields());
        }

        foreach ($changes as $field => $value) {
            $user->$field = $value;
        }

        $list = implode(', ', array_map(fn($f, $v) => "$f=$v", array_keys($changes), $changes));
        $this->report->log("  Updated $who: $list.");
        $this->report->inc('usersupdated');

        return $skipped;
    }

    /**
     * Creates a Moodle user for a learner.
     *
     * @param \stdClass $rec The learner record.
     * @param \stdClass|null $old The learner record as last stored, or null for a new learner.
     * @param int $sectionid The section that needs the learner, which is used in the report.
     * @return int The new user id, or 0 when the user could not be created.
     */
    private function create_user(\stdClass $rec, ?\stdClass $old, int $sectionid): int {
        global $CFG;

        $email = trim((string) $rec->email);
        $username = \core_text::strtolower($email);

        if (!clean::valid_email($email)) {
            $this->fail_learner($rec, $old, 'invalid');
            $this->report->error("Learner {$rec->learnerid}: cannot create a user without a valid email ('$email').");
            return 0;
        }

        if (\core_user::clean_field($username, 'username') !== $username) {
            $this->fail_learner($rec, $old, 'invalid');
            $this->report->error("Learner {$rec->learnerid}: '$username' is not a valid Moodle username.");
            return 0;
        }

        $auth = (string) ($this->config->auth ?? 'manual');
        if (!is_enabled_auth($auth)) {
            $auth = 'manual';
        }

        $user = (object) [
            'auth' => $auth,
            'confirmed' => 1,
            'mnethostid' => $CFG->mnet_localhost_id,
            'username' => $username,
            'email' => $email,
            'firstname' => (string) $rec->first_name,
            'lastname' => (string) $rec->last_name,
            'idnumber' => trim((string) $rec->{$this->idfield()}),
            'lang' => $CFG->lang,
        ];

        try {
            // Moodle 5.3 moved user_create_user() to \core\user::create_user().
            $userid = method_exists(\core\user::class, 'create_user')
                ? (int) \core\user::create_user($user, false, true)
                : (int) user_create_user($user, false, true);
        } catch (\Throwable $e) {
            $this->fail_learner($rec, $old, 'invalid');
            $this->report->error("Learner {$rec->learnerid}: could not create user '$username': " . $e->getMessage());
            return 0;
        }

        $this->set_learner($rec, $userid, 'created');
        $this->report->inc('userscreated');
        $this->report->log("  Created user $userid ($username) for learner {$rec->learnerid}.");

        return $userid;
    }

    /**
     * Saves a learner's user mapping and current values.
     *
     * @param \stdClass $rec The learner record.
     * @param int $userid The user id, or 0 when the learner has no user.
     * @param string $status The match status.
     */
    private function set_learner(\stdClass $rec, int $userid, string $status): void {
        global $DB;

        $rec->userid = $userid;
        $rec->matchstatus = $status;
        $rec->timemodified = time();
        $DB->update_record(self::T_LEARNERS, $rec);
    }

    /**
     * Records that a learner could not be resolved.
     *
     * The previously stored user details are kept, so the change is still detected and pushed on the
     * run that resolves the learner.
     *
     * @param \stdClass $rec The learner record with its current values.
     * @param \stdClass|null $old The learner record as last stored, or null for a new learner.
     * @param string $status The match status.
     */
    private function fail_learner(\stdClass $rec, ?\stdClass $old, string $status): void {
        $save = clone $rec;
        if ($old) {
            foreach (array_keys($this->synced_fields()) as $field) {
                $save->$field = $old->$field;
            }
        }
        $this->set_learner($save, 0, $status);
        $rec->userid = 0;
        $rec->matchstatus = $status;
    }

    /**
     * Converts a YYYY-MM-DD date into a timestamp in the server timezone.
     *
     * @param string $date The date.
     * @param bool $endofday True for 23:59:59 on that day, or false for 00:00:00.
     * @return int The timestamp, or 0 when the date is not valid.
     */
    public static function date_to_ts(string $date, bool $endofday): int {
        $tz = \core_date::get_server_timezone_object();
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);
        if (!$dt) {
            return 0;
        }
        if ($endofday) {
            $dt = $dt->setTime(23, 59, 59);
        }
        return $dt->getTimestamp();
    }
}
