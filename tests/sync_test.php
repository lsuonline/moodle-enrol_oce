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
 * Tests the sync engine end to end against a fake OCE API.
 *
 * Each test builds the API's data in a state array, runs a full sync or a course reprocess
 * through the real sync class, and checks the Moodle courses, users, enrolments and metadata.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \enrol_oce\sync
 * @covers     \enrol_oce\report
 * @covers     \enrol_oce\observer
 * @covers     \enrol_oce\event\course_reprocessed
 */
#[\PHPUnit\Framework\Attributes\CoversClass(sync::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(report::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(observer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\enrol_oce\event\course_reprocessed::class)]
final class sync_test extends \advanced_testcase {

    /** @var string The base URL of the fake API. */
    private const BASE = 'https://api.example.com/api/moodle/v1/';

    /** @var string The learner id used by most tests. */
    private const LEARNER = 'b7651859-4f14-410e-9a62-2a95501155b5';

    /** @var array The fake API's data, which tests change between runs. */
    private array $state;

    /**
     * Enables and configures the plugin, and loads the fake API with one section, roster and learner.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $enabled = array_keys(enrol_get_plugins(true));
        $enabled[] = 'oce';
        set_config('enrol_plugins_enabled', implode(',', array_unique($enabled)));
        set_config('baseurl', self::BASE, 'enrol_oce');
        set_config('token', 'secret-token', 'enrol_oce');
        set_config('unenrolaction', ENROL_EXT_REMOVED_SUSPEND, 'enrol_oce');
        set_config('refreshlearners', 1, 'enrol_oce');
        set_config('missingasunenrolled', 0, 'enrol_oce');
        set_config('mergethreshold', 80, 'enrol_oce');

        $this->state = [
            'sections' => [79 => $this->section(79, '001')],
            'rosters' => [79 => [$this->entry(self::LEARNER, 'enrolled', '2026-09-01', '2026-11-30')]],
            'learners' => [self::LEARNER => $this->learner(self::LEARNER, 'moodle.preview@example.com', 'WD3-PREVIEW')],
            'calls' => [],
        ];
    }

    /**
     * Builds a section as the sections endpoint returns it.
     *
     * @param int $id The section id.
     * @param string $number The section number.
     * @return array The section.
     */
    private function section(int $id, string $number): array {
        return [
            'id' => $id,
            'course_code' => 'D1-PREVIEW',
            'code' => $number,
            'section_number' => $number,
            'title' => 'D1 preview course',
            'status' => 'active',
            'start_date' => '2026-09-01',
            'end_date' => '2026-12-15',
            'grading_scheme' => 'pass_fail',
            'due_date_rule' => [
                'rule_type' => 'DaysAfterEnrollment',
                'days_after_enroll' => 90,
                'days_per_concurrent_enroll' => null,
                'grace_period_days' => 3,
                'fixed_due_date' => null,
                'updated_at' => '2026-10-13T19:43:02.506595Z',
            ],
            'updated_at' => '2026-11-06T14:42:13.252106Z',
        ];
    }

    /**
     * Builds a roster entry as the roster endpoint returns it.
     *
     * @param string $learnerid The learner id.
     * @param string $status The roster status.
     * @param string|null $start The enrollment start date.
     * @param string|null $end The enrollment end date.
     * @return array The roster entry.
     */
    private function entry(string $learnerid, string $status, ?string $start, ?string $end): array {
        return ['id' => $learnerid, 'status' => $status, 'enrollment_start_date' => $start, 'enrollment_end_date' => $end];
    }

    /**
     * Builds a learner as the learner endpoint returns it.
     *
     * @param string $id The learner id.
     * @param string $email The email address.
     * @param string $universalid The universal id.
     * @return array The learner.
     */
    private function learner(string $id, string $email, string $universalid): array {
        return [
            'id' => $id,
            'student_number' => 'X-1',
            'universal_id' => $universalid,
            'lsu_id' => '89-1',
            'email' => $email,
            'first_name' => 'Preview',
            'last_name' => 'Learner',
        ];
    }

    /**
     * Builds a client whose requests are answered from the state array.
     *
     * @return api The client.
     */
    private function api(): api {
        $transport = function(string $url): array {
            $this->state['calls'][] = $url;
            $path = substr($url, strlen(self::BASE));
            $page = fn(array $rows): array => ['status' => 200, 'error' => '',
                'body' => json_encode(['next' => null, 'previous' => null, 'results' => array_values($rows)])];

            if ($path === 'sections/') {
                return $page($this->state['sections']);
            }
            if ($path === 'learners/') {
                if (!empty($this->state['nolearnerlist'])) {
                    return ['status' => 503, 'error' => '', 'body' => '{"detail":"Unavailable."}'];
                }
                $listed = array_diff_key($this->state['learners'], array_flip($this->state['unlisted'] ?? []));
                return $page($listed);
            }
            if (preg_match('#^sections/(\d+)/roster/$#', $path, $m)) {
                if (($this->state['failroster'] ?? 0) == $m[1]) {
                    return ['status' => 500, 'error' => '', 'body' => '{"detail":"Server error."}'];
                }
                return $page($this->state['rosters'][$m[1]] ?? []);
            }
            if (preg_match('#^learners/([^/]+)/$#', $path, $m) && isset($this->state['learners'][urldecode($m[1])])) {
                return ['status' => 200, 'error' => '', 'body' => json_encode($this->state['learners'][urldecode($m[1])])];
            }
            return ['status' => 404, 'error' => '', 'body' => '{"detail":"Not found."}'];
        };

        return new api(get_config('enrol_oce'), $transport, 0);
    }

    /**
     * Runs a full sync against the fake API.
     *
     * @return report The report for the run.
     */
    private function run_full(): report {
        $report = new report('Test', false);
        (new sync($report, $this->api()))->run_full();
        return $report;
    }

    /**
     * Reprocesses one course against the fake API.
     *
     * @param int $courseid The course id.
     * @return report The report for the run.
     */
    private function run_course(int $courseid): report {
        $report = new report('Test', false);
        (new sync($report, $this->api()))->run_course($courseid);
        return $report;
    }

    /**
     * Counts the calls the fake API received for a learner.
     *
     * @param string $learnerid The learner id.
     * @return int The number of calls.
     */
    private function learner_calls(string $learnerid): int {
        return count(array_filter($this->state['calls'], fn($url) => str_ends_with($url, "learners/$learnerid/")));
    }

    /**
     * Returns a user's enrolment in a course through this plugin.
     *
     * @param int $courseid The course id.
     * @param int $userid The user id.
     * @return \stdClass|false The user enrolment, or false when there is none.
     */
    private function ue(int $courseid, int $userid): \stdClass|false {
        global $DB;
        return $DB->get_record_sql('SELECT ue.* FROM {user_enrolments} ue
                                      JOIN {enrol} e ON e.id = ue.enrolid
                                     WHERE e.courseid = :courseid AND e.enrol = :enrol AND ue.userid = :userid',
            ['courseid' => $courseid, 'enrol' => 'oce', 'userid' => $userid]);
    }

    /**
     * Returns the Moodle user linked to a learner.
     *
     * @param string $learnerid The learner id.
     * @return int The user id, or 0 when the learner is not linked.
     */
    private function linked_user(string $learnerid): int {
        global $DB;
        return (int) $DB->get_field('enrol_oce_learners', 'userid', ['learnerid' => $learnerid]);
    }

    /**
     * Checks that a full sync creates the course and user, enrols with the roster's dates, and stores typed metadata.
     */
    public function test_full_sync_creates_course_user_enrolment_and_typed_metadata(): void {
        global $DB;

        $report = $this->run_full();

        $this->assertSame([], $report->errors);
        $this->assertSame(1, $report->counts['coursescreated']);
        $this->assertSame(1, $report->counts['userscreated']);
        $this->assertSame(1, $report->counts['enrolled']);

        // The course gets its names and dates from the section and the templates.
        $section = $DB->get_record('enrol_oce_sections', ['sectionid' => 79], '*', MUST_EXIST);
        $course = $DB->get_record('course', ['id' => $section->courseid], '*', MUST_EXIST);
        $this->assertSame('D1-PREVIEW-001', $course->shortname);
        $this->assertSame('oce-79', $course->idnumber);
        $this->assertEquals(sync::date_to_ts('2026-09-01', false), $course->startdate);

        // Each due date rule value has its own typed column.
        $this->assertSame('DaysAfterEnrollment', $section->due_rule_type);
        $this->assertEquals(90, $section->due_days_after_enroll);
        $this->assertNull($section->due_days_per_concurrent);
        $this->assertEquals(3, $section->due_grace_period_days);
        $this->assertNull($section->due_fixed_date);
        $this->assertEquals(strtotime('2026-10-13T19:43:02Z'), $section->due_rule_updated_at);
        $this->assertEquals(strtotime('2026-11-06T14:42:13Z'), $section->api_updated_at);
        $this->assertFalse(property_exists($section, 'due_date_rule'));

        // The new user follows the username and email convention, with the universal id as the ID number.
        $user = $DB->get_record('user', ['id' => $this->linked_user(self::LEARNER)], '*', MUST_EXIST);
        $this->assertSame('moodle.preview@example.com', $user->username);
        $this->assertSame('moodle.preview@example.com', $user->email);
        $this->assertSame('WD3-PREVIEW', $user->idnumber);

        // The enrolment runs from the start of the first day to the end of the last day.
        $ue = $this->ue((int) $course->id, (int) $user->id);
        $this->assertEquals(ENROL_USER_ACTIVE, $ue->status);
        $this->assertEquals(sync::date_to_ts('2026-09-01', false), $ue->timestart);
        $this->assertEquals(sync::date_to_ts('2026-11-30', true), $ue->timeend);
        $this->assertTrue(user_has_role_assignment($user->id, $DB->get_field('role', 'id', ['shortname' => 'student']),
            \context_course::instance($course->id)->id));

        // The roster row records what was done.
        $row = $DB->get_record('enrol_oce_enrollments', ['sectionid' => 79, 'learnerid' => self::LEARNER], '*', MUST_EXIST);
        $this->assertSame('enrolled', $row->status);
        $this->assertSame('2026-11-30', $row->enrollment_end_date);
        $this->assertSame('enrolled', $row->moodlestatus);
    }

    /**
     * Checks that a second run with nothing changed changes nothing in Moodle.
     */
    public function test_unchanged_run_changes_nothing(): void {
        $this->run_full();
        $report = $this->run_full();

        $this->assertSame(0, $report->counts['enrolled']);
        $this->assertSame(0, $report->counts['userscreated']);
        $this->assertSame(0, $report->counts['usersupdated']);
    }

    /**
     * Returns how many times the learner list was requested.
     *
     * @return int The number of requests.
     */
    private function list_calls(): int {
        return count(array_filter($this->state['calls'], fn($url) => $url === self::BASE . 'learners/'));
    }

    /**
     * Checks that a full sync reads learners from the list once, and never looks a listed learner up on its own.
     */
    public function test_full_sync_reads_learners_from_the_list(): void {
        $this->run_full();
        $report = $this->run_full();

        $this->assertSame(2, $this->list_calls());
        $this->assertSame(0, $this->learner_calls(self::LEARNER));
        $this->assertSame(0, $report->counts['learnerslookedup']);
        $this->assertNotEmpty($this->linked_user(self::LEARNER));
    }

    /**
     * Checks that a new learner missing from the list is looked up on their own.
     */
    public function test_new_learner_missing_from_list_is_fetched_inline(): void {
        $this->state['unlisted'] = [self::LEARNER];

        $report = $this->run_full();

        $this->assertSame(1, $this->learner_calls(self::LEARNER));
        $this->assertSame(1, $report->counts['learnerslookedup']);
        $this->assertSame([], $report->errors);
        $this->assertNotEmpty($this->linked_user(self::LEARNER));
    }

    /**
     * Checks that a known learner missing from the list keeps their stored details without a request of their own.
     */
    public function test_known_learner_missing_from_list_keeps_stored_details(): void {
        global $DB;

        $this->run_full();
        $userid = $this->linked_user(self::LEARNER);

        $this->state['unlisted'] = [self::LEARNER];
        $this->state['learners'][self::LEARNER]['first_name'] = 'Renamed';
        $report = $this->run_full();

        $this->assertSame(0, $this->learner_calls(self::LEARNER));
        $this->assertCount(1, $report->warnings);
        $this->assertStringContainsString('not in the learner list', $report->warnings[0]);
        $this->assertSame('Preview', $DB->get_field('user', 'firstname', ['id' => $userid]));
        $this->assertSame($userid, $this->linked_user(self::LEARNER));
    }

    /**
     * Checks that with refreshing off, the list does not update a learner who is already linked.
     */
    public function test_refresh_off_keeps_stored_details_from_the_list(): void {
        global $DB;

        $this->run_full();
        $userid = $this->linked_user(self::LEARNER);

        set_config('refreshlearners', 0, 'enrol_oce');
        $this->state['learners'][self::LEARNER]['first_name'] = 'Renamed';
        $this->run_full();

        $this->assertSame('Preview', $DB->get_field('user', 'firstname', ['id' => $userid]));
    }

    /**
     * Checks that when the list cannot be fetched, learners are looked up one at a time, following the refresh setting.
     */
    public function test_failed_learner_list_falls_back_to_lookups(): void {
        $this->state['nolearnerlist'] = true;
        set_config('refreshlearners', 0, 'enrol_oce');

        $report = $this->run_full();
        $this->run_full();
        $this->assertSame(1, $this->learner_calls(self::LEARNER));
        $this->assertCount(1, $report->warnings);
        $this->assertStringContainsString('Could not fetch the learner list', $report->warnings[0]);

        set_config('refreshlearners', 1, 'enrol_oce');
        $this->run_full();
        $this->assertSame(2, $this->learner_calls(self::LEARNER));
    }

    /**
     * Checks that a course reprocess looks its learners up on their own, without fetching the whole list.
     */
    public function test_reprocess_looks_learners_up_individually(): void {
        global $DB;

        $this->run_full();
        $courseid = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);
        $this->state['calls'] = [];

        $this->run_course($courseid);

        $this->assertSame(0, $this->list_calls());
        $this->assertSame(1, $this->learner_calls(self::LEARNER));
    }

    /**
     * Checks that rosters are fetched before any course is processed, and that one failed roster only affects its section.
     */
    public function test_rosters_are_prefetched_and_failures_stay_with_their_section(): void {
        global $DB;

        set_config('rosterconcurrency', 3, 'enrol_oce');
        $this->state['sections'][80] = $this->section(80, '002');
        $this->state['rosters'][80] = [$this->entry(self::LEARNER, 'enrolled', null, null)];
        $this->state['sections'][81] = $this->section(81, '003');
        unset($this->state['rosters'][81]);
        $this->state['failroster'] = 81;

        $report = $this->run_full();

        // The sections page comes first, then each roster, with the failing one retried before it gives up.
        $calls = array_values(array_unique(array_filter($this->state['calls'], fn($url) => !str_contains($url, '/learners/'))));
        $this->assertSame([self::BASE . 'sections/', self::BASE . 'sections/79/roster/', self::BASE . 'sections/80/roster/',
            self::BASE . 'sections/81/roster/'], $calls);
        $this->assertSame(3, count(array_keys($this->state['calls'], self::BASE . 'sections/81/roster/')));
        $this->assertCount(1, $report->errors);
        $this->assertStringContainsString('Section 81 roster', $report->errors[0]);
        $this->assertTrue($DB->record_exists('enrol_oce_enrollments', ['sectionid' => 80]));
        $this->assertStringContainsString('Fetched 3 rosters with 2 entries', implode("\n", $report->lines));
        $this->assertStringContainsString('up to 3 at a time', implode("\n", $report->lines));
    }

    /**
     * Checks that changed learner details reach the Moodle user, with the username following the email.
     */
    public function test_changed_details_update_the_user(): void {
        global $DB;

        $this->run_full();
        $userid = $this->linked_user(self::LEARNER);

        $this->state['learners'][self::LEARNER]['first_name'] = 'Renamed';
        $this->state['learners'][self::LEARNER]['email'] = 'new.address@example.com';
        $report = $this->run_full();

        $user = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);
        $this->assertSame('Renamed', $user->firstname);
        $this->assertSame('new.address@example.com', $user->email);
        $this->assertSame('new.address@example.com', $user->username);
        $this->assertSame(1, $report->counts['usersupdated']);
    }

    /**
     * Checks that a change is skipped and retried when the new email already belongs to another user.
     */
    public function test_conflicting_email_change_is_skipped_and_retried(): void {
        global $DB;

        $this->run_full();
        $userid = $this->linked_user(self::LEARNER);
        $this->getDataGenerator()->create_user(['username' => 'taken@example.com', 'email' => 'taken@example.com']);

        $this->state['learners'][self::LEARNER]['email'] = 'taken@example.com';
        $first = $this->run_full();
        $second = $this->run_full();

        $this->assertSame('moodle.preview@example.com', $DB->get_field('user', 'email', ['id' => $userid]));
        $this->assertCount(1, $first->warnings);
        $this->assertCount(1, $second->warnings);
        $this->assertSame($userid, $this->linked_user(self::LEARNER));
    }

    /**
     * Checks that a user with the universal id as their ID number wins over a different user with the email.
     */
    public function test_universal_id_takes_precedence_over_email(): void {
        $byid = $this->getDataGenerator()->create_user(['username' => 'someone', 'idnumber' => 'WD3-PREVIEW']);
        $this->getDataGenerator()->create_user([
            'username' => 'moodle.preview@example.com', 'email' => 'moodle.preview@example.com',
        ]);

        $report = $this->run_full();

        $this->assertSame([], $report->duplicates);
        $this->assertSame((int) $byid->id, $this->linked_user(self::LEARNER));
    }

    /**
     * Checks that a changed universal id keeps the user whose username and email both still match.
     */
    public function test_changed_universal_id_keeps_the_user_matching_username_and_email(): void {
        global $DB;

        $this->run_full();
        $userid = $this->linked_user(self::LEARNER);
        $this->getDataGenerator()->create_user(['username' => 'other', 'idnumber' => 'WD3-CORRECTED']);

        $this->state['learners'][self::LEARNER]['universal_id'] = 'WD3-CORRECTED';
        $report = $this->run_full();

        // The user stays linked, and the ID number update is skipped because another user holds it.
        $this->assertSame($userid, $this->linked_user(self::LEARNER));
        $this->assertSame('WD3-PREVIEW', $DB->get_field('user', 'idnumber', ['id' => $userid]));
        $this->assertCount(1, $report->warnings);
    }

    /**
     * Checks that a learner matching two users only by email and username is reported and skipped, and admins are emailed.
     */
    public function test_ambiguous_learner_is_reported_and_skipped(): void {
        global $DB;

        $this->getDataGenerator()->create_user(['username' => 'moodle.preview@example.com', 'email' => 'a@example.com']);
        $this->getDataGenerator()->create_user(['username' => 'second', 'email' => 'moodle.preview@example.com']);
        $sink = $this->redirectEmails();

        $report = new report('Test', false);
        (new sync($report, $this->api()))->run_full();
        $report->send();

        $this->assertCount(1, $report->duplicates);
        $this->assertSame(1, $report->error_count());
        foreach ($report->duplicates[self::LEARNER]->users as $user) {
            $this->assertMatchesRegularExpression('/^\d+% \(/', $user->score);
        }
        $this->assertSame(0, $this->linked_user(self::LEARNER));
        $this->assertSame('duplicate', $DB->get_field('enrol_oce_learners', 'matchstatus', ['learnerid' => self::LEARNER]));
        $this->assertSame(0, $report->counts['enrolled']);
        $this->assertCount(1, $sink->get_messages());
        $sink->close();
    }

    /**
     * Checks that two different people cannot be linked to the same Moodle user, and that this counts as an error.
     */
    public function test_two_learners_cannot_share_a_user(): void {
        $second = $this->learner('second-learner', 'moodle.preview@example.com', '');
        $second['lsu_id'] = '89-2';
        $second['student_number'] = 'X-2';
        $second['first_name'] = 'Someone';
        $second['last_name'] = 'Else';
        $this->state['learners']['second-learner'] = $second;
        $this->state['rosters'][79][] = $this->entry('second-learner', 'enrolled', '2026-09-01', '2026-11-30');

        $report = $this->run_full();

        $this->assertNotSame(0, $this->linked_user(self::LEARNER));
        $this->assertSame(0, $this->linked_user('second-learner'));
        $this->assertCount(1, $report->duplicates);
        $this->assertSame(1, $report->unresolved());
        $this->assertSame(1, $report->error_count());
        $this->assertStringStartsWith('Not resolved', $report->duplicates['second-learner']->resolution);
    }

    /**
     * Checks that a new learner id for the same person updates the existing record instead of adding one.
     */
    public function test_same_person_with_new_learner_id_updates_existing_record(): void {
        global $DB;

        $this->run_full();
        $userid = $this->linked_user(self::LEARNER);
        $courseid = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);
        $original = $DB->get_record('enrol_oce_learners', ['learnerid' => self::LEARNER], '*', MUST_EXIST);

        // Store the learner the way the live site had it: id, student number and email each missing their last character.
        $oldid = substr(self::LEARNER, 0, -1);
        $DB->set_field('enrol_oce_learners', 'learnerid', $oldid, ['learnerid' => self::LEARNER]);
        $DB->set_field('enrol_oce_learners', 'student_number', 'X-', ['learnerid' => $oldid]);
        $DB->set_field('enrol_oce_learners', 'email', 'moodle.preview@example.co', ['learnerid' => $oldid]);
        $DB->set_field('enrol_oce_enrollments', 'learnerid', $oldid, ['learnerid' => self::LEARNER]);

        $report = $this->run_full();

        // One record remains: the original one, now with the new id, the old id kept, and fresh values.
        $records = $DB->get_records('enrol_oce_learners', ['userid' => $userid]);
        $this->assertCount(1, $records);
        $record = reset($records);
        $this->assertEquals($original->id, $record->id);
        $this->assertSame(self::LEARNER, $record->learnerid);
        $this->assertSame($oldid, $record->previous_learnerid);
        $this->assertSame('moodle.preview@example.com', $record->email);
        $this->assertSame('X-1', $record->student_number);
        $this->assertEquals($original->timecreated, $record->timecreated);

        // The roster rows moved to the new id, one per section.
        $this->assertSame(0, $DB->count_records('enrol_oce_enrollments', ['learnerid' => $oldid]));
        $this->assertSame(1, $DB->count_records('enrol_oce_enrollments', ['sectionid' => 79, 'learnerid' => self::LEARNER]));

        $this->assertCount(1, $report->duplicates);
        $this->assertSame(0, $report->unresolved());
        $this->assertSame(0, $report->error_count());
        $this->assertStringStartsWith('Resolved automatically', $report->duplicates[self::LEARNER]->resolution);
        $this->assertEquals(ENROL_USER_ACTIVE, $this->ue($courseid, $userid)->status);

        // The next run finds nothing left to resolve.
        $this->assertCount(0, $this->run_full()->duplicates);

        // A roster that still lists the old id resolves to the same record without adding one or calling the API for it.
        $this->state['rosters'][79][] = $this->entry($oldid, 'enrolled', '2026-09-01', '2026-11-30');
        $again = $this->run_full();
        $this->assertSame([], $again->errors);
        $this->assertCount(0, $again->duplicates);
        $this->assertSame(1, $DB->count_records('enrol_oce_learners', ['userid' => $userid]));
        $this->assertSame(0, $this->learner_calls($oldid));
    }

    /**
     * Checks that a user matching the new learner exactly settles the duplicate even when the score is below the threshold.
     */
    public function test_exact_user_match_merges_below_threshold(): void {
        global $DB;

        set_config('mergethreshold', 95, 'enrol_oce');
        $this->run_full();
        $userid = $this->linked_user(self::LEARNER);
        $oldid = substr(self::LEARNER, 0, -1);
        $DB->set_field('enrol_oce_learners', 'learnerid', $oldid, ['learnerid' => self::LEARNER]);
        $DB->set_field('enrol_oce_learners', 'student_number', 'X-', ['learnerid' => $oldid]);
        $DB->set_field('enrol_oce_learners', 'email', 'moodle.preview@example.co', ['learnerid' => $oldid]);

        $report = $this->run_full();

        $this->assertSame($userid, $this->linked_user(self::LEARNER));
        $this->assertSame(0, $report->error_count());
        $resolution = $report->duplicates[self::LEARNER]->resolution;
        $this->assertStringContainsString('exactly on ID number, email and username', $resolution);
    }

    /**
     * Checks that the same case below the threshold, without an exact user match, is skipped, counted as an error, and explained.
     */
    public function test_same_person_below_threshold_is_reported_as_error(): void {
        global $DB;

        set_config('mergethreshold', 95, 'enrol_oce');
        $this->run_full();
        $userid = $this->linked_user(self::LEARNER);
        $oldid = substr(self::LEARNER, 0, -1);
        $DB->set_field('enrol_oce_learners', 'learnerid', $oldid, ['learnerid' => self::LEARNER]);
        $DB->set_field('enrol_oce_learners', 'student_number', 'X-', ['learnerid' => $oldid]);
        $DB->set_field('enrol_oce_learners', 'email', 'moodle.preview@example.co', ['learnerid' => $oldid]);

        // The Moodle user still holds the universal id but no longer has the learner's username and email.
        $DB->update_record('user', (object) ['id' => $userid, 'username' => 'changed', 'email' => 'changed@example.com']);

        $report = $this->run_full();

        $this->assertSame(0, $this->linked_user(self::LEARNER));
        $this->assertSame(1, $report->error_count());
        $this->assertStringContainsString('below the 95% threshold', $report->duplicates[self::LEARNER]->resolution);
        $this->assertStringContainsString('threshold 95%', $report->duplicates[self::LEARNER]->score);
    }

    /**
     * Checks that a learner matching an existing user exactly is linked to it, not created, and updates its details.
     */
    public function test_exact_match_links_existing_user_and_updates_it(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user(['username' => 'moodle.preview@example.com',
            'email' => 'moodle.preview@example.com', 'idnumber' => 'WD3-PREVIEW', 'firstname' => 'Old', 'lastname' => 'Name']);

        $report = $this->run_full();

        $this->assertSame(0, $report->counts['userscreated']);
        $this->assertSame((int) $user->id, $this->linked_user(self::LEARNER));
        $this->assertSame('Preview', $DB->get_field('user', 'firstname', ['id' => $user->id]));
        $this->assertSame('Learner', $DB->get_field('user', 'lastname', ['id' => $user->id]));
        $this->assertSame(1, $report->counts['usersupdated']);
    }

    /**
     * Checks that a first link by email fills an empty ID number but keeps one the user already has, when the
     * final pass that aligns users is off. With it on, the final pass sets every ID number to the learner's.
     */
    public function test_first_link_fills_empty_idnumber_but_keeps_existing_one(): void {
        global $DB;

        set_config('alignusers', 0, 'enrol_oce');

        $empty = $this->getDataGenerator()->create_user(['username' => 'moodle.preview@example.com',
            'email' => 'moodle.preview@example.com', 'idnumber' => '']);
        $this->run_full();
        $this->assertSame('WD3-PREVIEW', $DB->get_field('user', 'idnumber', ['id' => $empty->id]));

        $this->state['learners']['other'] = $this->learner('other', 'other@example.com', 'WD-OTHER');
        $this->state['rosters'][79][] = $this->entry('other', 'enrolled', '2026-09-01', '2026-11-30');
        $kept = $this->getDataGenerator()->create_user(['username' => 'other@example.com', 'email' => 'other@example.com',
            'idnumber' => 'SOMETHING-ELSE', 'firstname' => 'Someone', 'lastname' => 'Else']);
        $report = $this->run_full();

        $this->assertSame((int) $kept->id, $this->linked_user('other'));
        $this->assertSame('SOMETHING-ELSE', $DB->get_field('user', 'idnumber', ['id' => $kept->id]));
        $this->assertCount(1, $report->warnings);

        set_config('alignusers', 1, 'enrol_oce');
        $this->run_full();
        $this->assertSame('WD-OTHER', $DB->get_field('user', 'idnumber', ['id' => $kept->id]));
    }

    /**
     * Checks that when several users hold the universal id, the one matching exactly is chosen and the duplicate is reported.
     */
    public function test_one_exact_user_among_several_with_the_universal_id(): void {
        $exact = $this->getDataGenerator()->create_user(['username' => 'moodle.preview@example.com',
            'email' => 'moodle.preview@example.com', 'idnumber' => 'WD3-PREVIEW']);
        $this->getDataGenerator()->create_user(['username' => 'stale', 'idnumber' => 'WD3-PREVIEW']);

        $report = $this->run_full();

        $this->assertSame((int) $exact->id, $this->linked_user(self::LEARNER));
        $this->assertSame(0, $report->counts['userscreated']);
        $this->assertCount(1, $report->duplicates);
        $this->assertSame(0, $report->error_count());
    }

    /**
     * Checks that an unenrolled learner is suspended, and re-enrolled when the roster says so again.
     */
    public function test_unenrolled_learner_is_suspended_then_restored(): void {
        global $DB;

        $this->run_full();
        $courseid = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);
        $userid = $this->linked_user(self::LEARNER);

        $this->state['rosters'][79][0]['status'] = 'unenrolled';
        $this->run_course($courseid);
        $this->assertEquals(ENROL_USER_SUSPENDED, $this->ue($courseid, $userid)->status);

        $this->state['rosters'][79][0]['status'] = 'enrolled';
        $this->run_course($courseid);
        $this->assertEquals(ENROL_USER_ACTIVE, $this->ue($courseid, $userid)->status);
    }

    /**
     * Checks that the unenrol option removes the enrolment entirely.
     */
    public function test_unenrol_action_removes_the_enrolment(): void {
        global $DB;

        $this->run_full();
        $courseid = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);
        set_config('unenrolaction', ENROL_EXT_REMOVED_UNENROL, 'enrol_oce');

        $this->state['rosters'][79][0]['status'] = 'unenrolled';
        $this->run_full();

        $this->assertFalse($this->ue($courseid, $this->linked_user(self::LEARNER)));
    }

    /**
     * Checks that an empty roster never removes the learners already enrolled.
     */
    public function test_empty_roster_does_not_remove_learners(): void {
        global $DB;

        set_config('missingasunenrolled', 1, 'enrol_oce');
        $this->run_full();
        $courseid = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);

        $this->state['rosters'][79] = [];
        $report = $this->run_full();

        $this->assertEquals(ENROL_USER_ACTIVE, $this->ue($courseid, $this->linked_user(self::LEARNER))->status);
        $this->assertCount(1, $report->errors);
    }

    /**
     * Checks that a learner missing from a roster that still lists others is treated as unenrolled when that is on.
     */
    public function test_missing_learner_is_suspended_when_enabled(): void {
        global $DB;

        set_config('missingasunenrolled', 1, 'enrol_oce');
        $this->state['learners']['other'] = $this->learner('other', 'other@example.com', 'WD-OTHER');
        $this->state['rosters'][79][] = $this->entry('other', 'enrolled', '2026-09-01', null);
        $this->run_full();
        $courseid = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);

        $this->state['rosters'][79] = [$this->state['rosters'][79][1]];
        $this->run_full();

        $this->assertEquals(ENROL_USER_SUSPENDED, $this->ue($courseid, $this->linked_user(self::LEARNER))->status);
        $this->assertEquals(ENROL_USER_ACTIVE, $this->ue($courseid, $this->linked_user('other'))->status);
    }

    /**
     * Checks that an existing course with the templated short name is used instead of a new one.
     */
    public function test_existing_course_is_mapped_not_duplicated(): void {
        global $DB;

        $existing = $this->getDataGenerator()->create_course(['shortname' => 'D1-PREVIEW-001']);
        $report = $this->run_full();

        $this->assertSame(0, $report->counts['coursescreated']);
        $this->assertEquals($existing->id, $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]));
    }

    /**
     * Checks that reprocessing a course only fetches the rosters of the sections mapped to it.
     */
    public function test_reprocess_only_fetches_its_own_sections(): void {
        global $DB;

        $this->state['sections'][99] = $this->section(99, '002');
        $this->run_full();
        $courseid = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);

        $this->state['calls'] = [];
        $this->run_course($courseid);

        $this->assertSame([self::BASE . 'sections/79/roster/', self::BASE . 'learners/' . self::LEARNER . '/'],
            $this->state['calls']);
    }

    /**
     * Checks that deleting a course clears its mapping and roster metadata but keeps the section.
     */
    public function test_course_deletion_clears_its_metadata(): void {
        global $DB;

        $this->run_full();
        $courseid = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);

        delete_course($courseid, false);

        $this->assertEquals(0, $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]));
        $this->assertFalse($DB->record_exists('enrol_oce_enrollments', ['courseid' => $courseid]));
    }

    /**
     * Checks that deleting a user removes their learner and roster metadata, and the next sync links a new user.
     */
    public function test_user_deletion_removes_their_metadata(): void {
        global $DB;

        $this->run_full();
        $userid = $this->linked_user(self::LEARNER);

        delete_user($DB->get_record('user', ['id' => $userid]));

        $this->assertFalse($DB->record_exists('enrol_oce_learners', ['userid' => $userid]));
        $this->assertFalse($DB->record_exists('enrol_oce_enrollments', ['userid' => $userid]));

        $this->run_full();
        $this->assertNotSame(0, $this->linked_user(self::LEARNER));
        $this->assertNotSame($userid, $this->linked_user(self::LEARNER));
    }

    /**
     * Checks that hostile section values are cleaned before they reach the metadata, the course and the group.
     */
    public function test_hostile_section_values_are_cleaned(): void {
        global $DB;

        set_config('creategroups', 1, 'enrol_oce');
        $section = $this->section(79, '001');
        $section['title'] = '<script>alert(1)</script>Intro to <b>Testing</b>';
        $section['course_code'] = "D1\nPREVIEW";
        $section['start_date'] = '2026-02-30';
        $section['end_date'] = 'tomorrow';
        $section['updated_at'] = '+1 year';
        $section['due_date_rule']['days_after_enroll'] = '99999999999';
        $section['due_date_rule']['grace_period_days'] = -5;
        $section['due_date_rule']['rule_type'] = ['nested' => 'list'];
        $this->state['sections'] = [79 => $section];

        $this->run_full();

        $rec = $DB->get_record('enrol_oce_sections', ['sectionid' => 79], '*', MUST_EXIST);
        $this->assertSame('alert(1)Intro to Testing', $rec->title);
        $this->assertSame('D1 PREVIEW', $rec->course_code);
        $this->assertNull($rec->start_date);
        $this->assertNull($rec->end_date);
        $this->assertNull($rec->api_updated_at);
        $this->assertNull($rec->due_days_after_enroll);
        $this->assertNull($rec->due_grace_period_days);
        $this->assertNull($rec->due_rule_type);

        $course = $DB->get_record('course', ['id' => $rec->courseid], '*', MUST_EXIST);
        $this->assertSame('alert(1)Intro to Testing (D1 PREVIEW-001)', $course->fullname);
        $this->assertSame('D1 PREVIEW-001', $course->shortname);
        $this->assertSame('D1 PREVIEW-001', $DB->get_field('groups', 'name', ['id' => $rec->groupid]));
    }

    /**
     * Checks that a section without a valid numeric id is reported and never used in a request.
     */
    public function test_section_with_invalid_id_is_skipped(): void {
        global $DB;

        $bad = $this->section(80, '002');
        $bad['id'] = '80/../../learners';
        $this->state['sections'][] = $bad;

        $report = $this->run_full();

        $this->assertCount(1, $report->errors);
        $this->assertSame(1, $DB->count_records('enrol_oce_sections'));
        $this->assertSame([], array_filter($this->state['calls'], fn($url) => str_contains($url, '..')));
    }

    /**
     * Checks that roster entries with unsafe learner ids are reported and skipped, and are never sent to the API.
     */
    public function test_invalid_learner_ids_are_skipped_and_never_requested(): void {
        global $DB;

        $this->state['rosters'][79][] = $this->entry('../../admin', 'enrolled', null, null);
        $this->state['rosters'][79][] = $this->entry("x' OR '1'='1", 'enrolled', null, null);
        $this->state['rosters'][79][] = ['id' => ['nested'], 'status' => 'enrolled'];

        $report = $this->run_full();

        $this->assertCount(3, $report->errors);
        $this->assertSame(1, $DB->count_records('enrol_oce_enrollments'));
        $this->assertSame(1, $DB->count_records('enrol_oce_learners'));
        $this->assertSame(1, count(array_filter($this->state['calls'], fn($url) => str_contains($url, '/learners/'))));
        $this->assertSame(1, $report->counts['enrolled']);
    }

    /**
     * Checks that a new learner with an unsafe identifier is rejected rather than stored or given an account.
     */
    public function test_new_learner_with_invalid_identifier_is_rejected(): void {
        global $DB;

        $this->state['learners'][self::LEARNER]['universal_id'] = 'WD3<script>';

        $report = $this->run_full();

        $this->assertCount(1, $report->errors);
        $this->assertStringContainsString("invalid universal_id 'WD3'", $report->errors[0]);
        $this->assertSame(0, $report->counts['userscreated']);
        $this->assertFalse($DB->record_exists('enrol_oce_learners', ['learnerid' => self::LEARNER]));
        $this->assertFalse($DB->record_exists('user', ['username' => 'moodle.preview@example.com']));
    }

    /**
     * Checks that a known learner whose refreshed identifier is unsafe keeps the stored details and user.
     */
    public function test_known_learner_with_invalid_identifier_keeps_stored_details(): void {
        global $DB;

        $this->run_full();
        $userid = $this->linked_user(self::LEARNER);

        $this->state['learners'][self::LEARNER]['lsu_id'] = "89-1\nforged";
        $this->state['learners'][self::LEARNER]['first_name'] = 'Changed';
        $report = $this->run_full();

        $this->assertCount(1, $report->errors);
        $this->assertStringContainsString('using stored details', $report->errors[0]);
        $this->assertSame($userid, $this->linked_user(self::LEARNER));
        $this->assertSame('89-1', $DB->get_field('enrol_oce_learners', 'lsu_id', ['learnerid' => self::LEARNER]));
        $this->assertSame('Preview', $DB->get_field('user', 'firstname', ['id' => $userid]));
        $this->assertEquals(ENROL_USER_ACTIVE, $this->ue((int) $DB->get_field('enrol_oce_sections', 'courseid',
            ['sectionid' => 79]), $userid)->status);
    }

    /**
     * Checks that names lose markup and line breaks before they reach the Moodle user.
     */
    public function test_learner_names_are_cleaned_for_the_user(): void {
        global $DB;

        $this->state['learners'][self::LEARNER]['first_name'] = "<img src=x onerror=alert(1)>Ann\r\nMarie";
        $this->state['learners'][self::LEARNER]['last_name'] = str_repeat('L', 300);

        $this->assertSame([], $this->run_full()->errors);

        $user = $DB->get_record('user', ['id' => $this->linked_user(self::LEARNER)], '*', MUST_EXIST);
        $this->assertSame('Ann Marie', $user->firstname);
        $this->assertSame(str_repeat('L', 100), $user->lastname);
    }

    /**
     * Checks that an email that does not fit Moodle's email column is not used to create a user.
     */
    public function test_overlong_email_does_not_create_a_user(): void {
        $this->state['learners'][self::LEARNER]['email'] = str_repeat('a', 95) . '@example.com';

        $report = $this->run_full();

        $this->assertCount(1, $report->errors);
        $this->assertStringContainsString('valid email', $report->errors[0]);
        $this->assertSame(0, $report->counts['userscreated']);
    }

    /**
     * Checks that a section's department is stored and puts its new course in a department category under the base.
     */
    public function test_department_puts_new_course_in_department_category(): void {
        global $DB;

        $base = $this->getDataGenerator()->create_category(['name' => 'OCE']);
        set_config('category', $base->id, 'enrol_oce');
        $this->state['sections'][79]['course_code'] = 'ACCT1001';
        $this->state['sections'][79]['department'] = ['code' => 'ACCT', 'name' => 'Accounting'];

        $report = $this->run_full();

        $rec = $DB->get_record('enrol_oce_sections', ['sectionid' => 79], '*', MUST_EXIST);
        $this->assertSame('ACCT', $rec->department_code);
        $this->assertSame('Accounting', $rec->department_name);
        $category = $DB->get_record('course_categories', ['idnumber' => 'ACCT'], '*', MUST_EXIST);
        $this->assertEquals($base->id, $category->parent);
        $this->assertEquals($category->id, $DB->get_field('course', 'category', ['id' => $rec->courseid]));
        $this->assertSame(1, $report->counts['categoriescreated']);
    }

    /**
     * Checks that a null department is stored as empty and an invalid department code is dropped with a warning.
     */
    public function test_missing_or_invalid_department_is_stored_empty(): void {
        global $DB;

        $this->state['sections'][79]['department'] = null;
        $this->state['sections'][80] = $this->section(80, '002');
        $this->state['sections'][80]['department'] = ['code' => '../ACCT', 'name' => 'Accounting'];
        $this->state['rosters'][80] = [];

        $report = $this->run_full();

        $this->assertNull($DB->get_field('enrol_oce_sections', 'department_code', ['sectionid' => 79]));
        $this->assertNull($DB->get_field('enrol_oce_sections', 'department_name', ['sectionid' => 79]));
        $this->assertNull($DB->get_field('enrol_oce_sections', 'department_code', ['sectionid' => 80]));
        $this->assertSame('Accounting', $DB->get_field('enrol_oce_sections', 'department_name', ['sectionid' => 80]));
        $this->assertCount(1, $report->warnings);
    }

    /**
     * Checks that an existing course still in the base category moves to its department category, and one placed
     * elsewhere by hand stays put.
     */
    public function test_existing_course_moves_only_out_of_base(): void {
        global $DB;

        $base = $this->getDataGenerator()->create_category(['name' => 'OCE']);
        $manual = $this->getDataGenerator()->create_category(['name' => 'Placed by hand']);
        set_config('category', $base->id, 'enrol_oce');

        $this->state['sections'][80] = $this->section(80, '002');
        $this->state['rosters'][80] = [];
        $this->run_full();
        $course79 = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);
        $course80 = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 80]);
        move_courses([$course80], $manual->id);

        $this->state['sections'][79]['department'] = ['code' => 'PD', 'name' => 'Professional Development'];
        $this->state['sections'][80]['department'] = ['code' => 'PD', 'name' => 'Professional Development'];
        $report = $this->run_full();

        $pd = (int) $DB->get_field('course_categories', 'id', ['idnumber' => 'PD']);
        $this->assertEquals($pd, $DB->get_field('course', 'category', ['id' => $course79]));
        $this->assertEquals($manual->id, $DB->get_field('course', 'category', ['id' => $course80]));
        $this->assertSame(1, $report->counts['coursesmoved']);
    }

    /**
     * Checks that courses stay in the base category when moving is turned off.
     */
    public function test_existing_course_stays_when_moving_is_off(): void {
        global $DB;

        $this->run_full();
        $courseid = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);
        $before = $DB->get_field('course', 'category', ['id' => $courseid]);

        set_config('movecourses', 0, 'enrol_oce');
        $mapped = $this->getDataGenerator()->create_category(['name' => 'Preview']);
        prefixes::save('D', (int) $mapped->id);
        $report = $this->run_full();

        $this->assertEquals($before, $DB->get_field('course', 'category', ['id' => $courseid]));
        $this->assertSame(0, $report->counts['coursesmoved']);
    }

    /**
     * Checks that a section without a department uses its prefix mapping for a new course.
     */
    public function test_prefix_mapping_places_new_course(): void {
        global $DB;

        $mapped = $this->getDataGenerator()->create_category(['name' => 'Preview']);
        prefixes::save('D', (int) $mapped->id);

        $this->run_full();

        $courseid = $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);
        $this->assertEquals($mapped->id, $DB->get_field('course', 'category', ['id' => $courseid]));
    }

    /**
     * Provides roster statuses and whether each leaves the learner active in Moodle by default.
     *
     * @return array The test cases.
     */
    public static function default_status_provider(): array {
        return [
            'enrolled' => ['enrolled', true],
            'completed' => ['completed', true],
            'unenrolled' => ['unenrolled', false],
            'suspended' => ['suspended', false],
            'dropped' => ['dropped', false],
            'no_show' => ['no_show', false],
            'waitlisted' => ['waitlisted', false],
            'upper case from the API' => ['Completed', true],
        ];
    }

    /**
     * Checks what each default roster status does to an enrolled learner.
     *
     * @dataProvider default_status_provider
     * @param string $status The roster status.
     * @param bool $active True when the learner should stay active.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('default_status_provider')]
    public function test_default_statuses(string $status, bool $active): void {
        global $DB;

        $this->run_full();
        $courseid = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);
        $userid = $this->linked_user(self::LEARNER);

        $this->state['rosters'][79][0]['status'] = $status;
        $report = $this->run_full();

        $this->assertSame([], $report->errors);
        $this->assertSame([], $report->newstatuses);
        $this->assertEquals($active ? ENROL_USER_ACTIVE : ENROL_USER_SUSPENDED, $this->ue($courseid, $userid)->status);
    }

    /**
     * Checks that a new status is recorded as unmapped, reported, and leaves the Moodle enrolment as it is.
     */
    public function test_new_status_is_recorded_and_leaves_enrolment_alone(): void {
        global $DB;

        $this->run_full();
        $courseid = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);
        $userid = $this->linked_user(self::LEARNER);

        $this->state['rosters'][79][0]['status'] = 'Deferred';
        $report = $this->run_full();

        $this->assertSame([], $report->errors);
        $this->assertSame(['deferred' => ''], $report->newstatuses);
        $this->assertSame(['deferred' => 1], $report->unmappedstatuses);
        $this->assertSame(1, $report->counts['unmapped']);
        $this->assertTrue($DB->record_exists(statuses::TABLE, ['status' => 'deferred', 'action' => null]));
        $this->assertEquals(ENROL_USER_ACTIVE, $this->ue($courseid, $userid)->status);
        $row = $DB->get_record('enrol_oce_enrollments', ['sectionid' => 79, 'learnerid' => self::LEARNER]);
        $this->assertSame('deferred', $row->status);
        $this->assertSame('unmapped', $row->moodlestatus);
        $this->assertStringContainsString('ROSTER STATUSES TO REVIEW', $report->email_body());
        $this->assertStringContainsString('1 roster status to review', $report->email_body());

        // The next run no longer calls it new, but still reports it until it is mapped.
        $again = $this->run_full();
        $this->assertSame([], $again->newstatuses);
        $this->assertSame(['deferred' => 1], $again->unmappedstatuses);

        // Once an admin maps it to unenroll, the next run applies it.
        $id = (int) $DB->get_field(statuses::TABLE, 'id', ['status' => 'deferred']);
        statuses::set_action($id, statuses::UNENROLL);
        $mapped = $this->run_full();
        $this->assertSame([], $mapped->unmappedstatuses);
        $this->assertEquals(ENROL_USER_SUSPENDED, $this->ue($courseid, $userid)->status);
    }

    /**
     * Checks that a new status takes the action from the new status setting when one is chosen.
     */
    public function test_new_status_uses_the_new_status_setting(): void {
        global $DB;

        set_config('newstatusaction', statuses::ENROLL, 'enrol_oce');
        $this->state['rosters'][79][0]['status'] = 'audit';

        $report = $this->run_full();

        $courseid = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);
        $this->assertSame(['audit' => statuses::ENROLL], $report->newstatuses);
        $this->assertSame([], $report->unmappedstatuses);
        $this->assertEquals(ENROL_USER_ACTIVE, $this->ue($courseid, $this->linked_user(self::LEARNER))->status);
    }

    /**
     * Checks that an admin's mapping overrides a default, such as letting waitlisted learners in.
     */
    public function test_admin_can_override_a_default_status(): void {
        global $DB;

        $id = (int) $DB->get_field(statuses::TABLE, 'id', ['status' => 'waitlisted']);
        statuses::set_action($id, statuses::ENROLL);
        $this->state['rosters'][79][0]['status'] = 'waitlisted';

        $this->run_full();

        $courseid = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);
        $this->assertEquals(ENROL_USER_ACTIVE, $this->ue($courseid, $this->linked_user(self::LEARNER))->status);
    }

    /**
     * Checks that an empty status, and the reserved missing status, are errors that change nothing.
     */
    public function test_empty_and_reserved_statuses_are_errors(): void {
        global $DB;

        $this->state['rosters'][79][0]['status'] = '';
        $this->state['learners']['aaaa0002'] = $this->learner('aaaa0002', 'second@example.com', 'WD3-SECOND');
        $this->state['rosters'][79][] = $this->entry('aaaa0002', 'missing', null, null);

        $report = $this->run_full();

        $this->assertCount(2, $report->errors);
        $this->assertStringContainsString('without a status', $report->errors[0]);
        $this->assertStringContainsString('reserved', $report->errors[1]);
        $this->assertFalse($DB->record_exists(statuses::TABLE, ['status' => 'missing']));
    }

    /**
     * Checks that the final pass puts back a linked user's email, username, names and ID number when they drift.
     */
    public function test_align_users_fixes_drifted_users(): void {
        global $DB;

        $this->run_full();
        $userid = $this->linked_user(self::LEARNER);
        $DB->update_record('user', (object) ['id' => $userid, 'email' => 'Changed@Example.com', 'username' => 'someone.else',
            'firstname' => 'Typo', 'lastname' => 'Learner', 'idnumber' => 'OLD-ID']);

        $report = $this->run_full();

        $user = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);
        $this->assertSame('moodle.preview@example.com', $user->email);
        $this->assertSame('moodle.preview@example.com', $user->username);
        $this->assertSame('Preview', $user->firstname);
        $this->assertSame('WD3-PREVIEW', $user->idnumber);
        $this->assertSame(1, $report->counts['usersaligned']);
        $this->assertSame([], $report->errors);
        $this->assertStringContainsString("idnumber 'OLD-ID' -> 'WD3-PREVIEW'", implode("\n", $report->lines));

        // A second run finds nothing to change.
        $this->assertSame(0, $this->run_full()->counts['usersaligned']);
    }

    /**
     * Checks that changes clashing with another user are reported as errors in the run and its email.
     */
    public function test_align_users_reports_clashes(): void {
        global $DB;

        $this->run_full();
        $userid = $this->linked_user(self::LEARNER);
        $this->getDataGenerator()->create_user(['username' => 'taken@example.com', 'email' => 'taken@example.com',
            'idnumber' => 'TAKEN-ID']);
        $DB->update_record('user', (object) ['id' => $userid, 'firstname' => 'Typo']);
        $DB->set_field('enrol_oce_learners', 'email', 'taken@example.com', ['learnerid' => self::LEARNER]);
        $DB->set_field('enrol_oce_learners', 'universal_id', 'TAKEN-ID', ['learnerid' => self::LEARNER]);
        set_config('refreshlearners', 0, 'enrol_oce');

        $report = $this->run_full();

        $this->assertCount(3, $report->errors);
        $this->assertStringContainsString("username 'taken@example.com' belongs to another user", $report->errors[0]);
        $this->assertStringContainsString("email 'taken@example.com' belongs to another user", $report->errors[1]);
        $this->assertStringContainsString("ID number 'TAKEN-ID' belongs to another user", $report->errors[2]);
        $this->assertStringContainsString('belongs to another user', $report->email_body());

        // The change that does not clash still goes ahead.
        $this->assertSame('Preview', $DB->get_field('user', 'firstname', ['id' => $userid]));
        $this->assertSame('moodle.preview@example.com', $DB->get_field('user', 'email', ['id' => $userid]));
    }

    /**
     * Checks that empty learner values never blank a user field, and that the pass can be turned off.
     */
    public function test_align_users_skips_empty_values_and_can_be_off(): void {
        global $DB;

        $this->run_full();
        $userid = $this->linked_user(self::LEARNER);
        $DB->set_field('enrol_oce_learners', 'last_name', '', ['learnerid' => self::LEARNER]);
        set_config('refreshlearners', 0, 'enrol_oce');

        $this->run_full();
        $this->assertSame('Learner', $DB->get_field('user', 'lastname', ['id' => $userid]));

        set_config('alignusers', 0, 'enrol_oce');
        $DB->set_field('user', 'firstname', 'Typo', ['id' => $userid]);
        $report = $this->run_full();
        $this->assertSame('Typo', $DB->get_field('user', 'firstname', ['id' => $userid]));
        $this->assertStringNotContainsString('Aligning Moodle users', implode("\n", $report->lines));
    }

    /**
     * Checks that switching the ID number source to student number rewrites ID numbers and keeps matching working.
     */
    public function test_student_number_as_id_number_source(): void {
        global $DB;

        $this->run_full();
        $userid = $this->linked_user(self::LEARNER);

        set_config('idnumberfield', 'student_number', 'enrol_oce');
        $report = $this->run_full();

        $this->assertSame('X-1', $DB->get_field('user', 'idnumber', ['id' => $userid]));
        $this->assertSame([], $report->errors);
        $this->assertSame($userid, $this->linked_user(self::LEARNER));

        // A new record for the same person matches the user through the student number in the ID number.
        $DB->delete_records('enrol_oce_learners', ['learnerid' => self::LEARNER]);
        $again = $this->run_full();
        $this->assertSame($userid, $this->linked_user(self::LEARNER));
        $this->assertSame(0, $again->counts['userscreated']);
        $this->assertSame([], $again->errors);
    }

    /**
     * Checks that a new user gets the student number as ID number when the setting says so.
     */
    public function test_new_user_gets_student_number_as_id_number(): void {
        global $DB;

        set_config('idnumberfield', 'student_number', 'enrol_oce');
        $this->run_full();

        $this->assertSame('X-1', $DB->get_field('user', 'idnumber', ['id' => $this->linked_user(self::LEARNER)]));
    }

    /**
     * Checks that a user linked to two learner records is reported once and left alone.
     */
    public function test_align_users_leaves_a_user_linked_twice(): void {
        global $DB;

        $this->run_full();
        $userid = $this->linked_user(self::LEARNER);
        $rec = $DB->get_record('enrol_oce_learners', ['learnerid' => self::LEARNER]);
        unset($rec->id);
        $rec->learnerid = 'other-learner';
        $rec->first_name = 'Someone';
        $rec->last_name = 'Different';
        $rec->email = 'someone.different@example.com';
        $rec->universal_id = 'WD-DIFFERENT';
        $rec->lsu_id = '89-2';
        $rec->student_number = 'X-2';
        $DB->insert_record('enrol_oce_learners', $rec);
        $DB->set_field('user', 'firstname', 'Typo', ['id' => $userid]);

        // Take the learner off the roster, so only the final pass sees the second link.
        $this->state['rosters'][79] = [];

        $report = $this->run_full();

        $this->assertCount(1, array_filter($report->errors, fn($e) => str_contains($e, 'is linked to learners')));
        $this->assertSame('Typo', $DB->get_field('user', 'firstname', ['id' => $userid]));
    }

    /**
     * Checks that a reprocess with nothing to change still says what it checked, and leaves out full sync lines.
     */
    public function test_reprocess_summary_says_what_was_checked(): void {
        global $DB;

        $this->state['learners']['aaaa0002'] = $this->learner('aaaa0002', 'second@example.com', 'WD3-SECOND');
        $this->state['rosters'][79][] = $this->entry('aaaa0002', 'dropped', null, null);
        $first = $this->run_full();
        $courseid = (int) $DB->get_field('enrol_oce_sections', 'courseid', ['sectionid' => 79]);

        $report = $this->run_course($courseid);
        $lines = explode("\n", $report->summary());

        $this->assertSame('  Sections:    1 processed.', $lines[1]);
        $this->assertSame('  Roster:      2 entries: 1 to enroll, 1 to unenroll, 0 with an unmapped status, 0 skipped.', $lines[2]);
        $this->assertSame('  Learners:    2 on rosters, 2 linked to Moodle users; 0 from the learner list, 2 looked up on their own.',
            $lines[3]);
        $this->assertSame('  Users:       0 created, 0 newly matched, 0 updated.', $lines[4]);
        $this->assertSame('  Enrolments:  1 active, 1 not active. Changed: 0 enrolled or dates updated, 0 suspended, 0 unenrolled.',
            $lines[5]);
        $this->assertSame('  Problems:    0 duplicates, 0 warnings, 0 errors.', $lines[6]);
        $this->assertCount(7, $lines);

        // The full sync that set things up shows the full sync lines too.
        $full = $first->summary();
        $this->assertStringContainsString('  Sections:    1 fetched, 1 processed.', $full);
        $this->assertStringContainsString('  Courses:     1 created, 0 mapped to existing courses, 0 moved; 0 categories created.', $full);
        $this->assertStringContainsString('2 from the learner list, 0 looked up on their own.', $full);
        $this->assertStringContainsString('2 created, 0 newly matched, 0 updated, 0 aligned.', $full);
    }

    /**
     * Checks that the reprocess event is logged in the course with its counts.
     */
    public function test_reprocess_event(): void {
        $course = $this->getDataGenerator()->create_course();
        $sink = $this->redirectEvents();

        \enrol_oce\event\course_reprocessed::create([
            'context' => \context_course::instance($course->id),
            'other' => ['enrolled' => 2, 'removed' => 1, 'userscreated' => 0, 'duplicates' => 0, 'errors' => 0],
        ])->trigger();

        $events = $sink->get_events();
        $sink->close();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(\enrol_oce\event\course_reprocessed::class, $events[0]);
        $this->assertEquals($course->id, $events[0]->courseid);
        $this->assertStringContainsString('Enrolled or updated: 2', $events[0]->get_description());
    }
}
