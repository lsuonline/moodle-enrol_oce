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
 * Tests when the run report is emailed and what the email contains.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \enrol_oce\report
 */
#[\PHPUnit\Framework\Attributes\CoversClass(report::class)]
final class report_test extends \advanced_testcase {

    /**
     * Builds a quiet report with a few progress lines.
     *
     * @return report The report.
     */
    private function report(): report {
        $report = new report('Full sync', false);
        $report->log('Starting OCE enrollment.');
        $report->log('Fetched 4 sections.');
        return $report;
    }

    /**
     * Checks that progress lines are kept for the email even when nothing is printed.
     */
    public function test_lines_are_kept_when_quiet(): void {
        $this->expectOutputString('');

        $report = $this->report();

        $this->assertSame(['Starting OCE enrollment.', 'Fetched 4 sections.'], $report->lines);
    }

    /**
     * Checks that a run without problems sends nothing by default but sends the full log when asked.
     */
    public function test_clean_run_emails_the_log_only_when_asked(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $sink = $this->redirectEmails();

        $report = $this->report();
        $this->assertSame(0, $report->send());
        $this->assertCount(0, $sink->get_messages());

        $this->assertSame(1, $report->send(true));
        $messages = $sink->get_messages();
        $sink->close();

        $this->assertCount(1, $messages);
        $this->assertStringContainsString('OCE enrollment (Full sync): No errors', $messages[0]->subject);
        $this->assertStringContainsString('RUN LOG', $messages[0]->body);
        $this->assertStringContainsString('Fetched 4 sections.', $messages[0]->body);
    }

    /**
     * Checks that a run with an error lists the error first and still includes the log.
     */
    public function test_problem_run_lists_problems_then_the_log(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $sink = $this->redirectEmails();

        $report = $this->report();
        $report->error('Section 79 roster: HTTP 500');
        $report->send();
        $messages = $sink->get_messages();
        $sink->close();

        $this->assertCount(1, $messages);
        $this->assertStringContainsString('OCE enrollment (Full sync): 1 error', $messages[0]->subject);
        $body = $messages[0]->body;
        $this->assertStringContainsString('ERRORS', $body);
        $this->assertLessThan(strpos($body, 'RUN LOG'), strpos($body, 'ERRORS'));
        $this->assertStringContainsString('ERROR: Section 79 roster: HTTP 500', $body);
    }

    /**
     * Checks that a clean run's email has the short header and then the complete log, summary included.
     */
    public function test_clean_email_has_header_then_full_log(): void {
        $report = $this->report();
        $report->inc('sections', 4);
        $report->log_summary();

        $lines = explode("\n", $report->email_body());

        $this->assertStringStartsWith('Site: ', $lines[0]);
        $this->assertStringStartsWith('Started: ', $lines[1]);
        $this->assertMatchesRegularExpression('/^Full sync finished in [\d.]+ seconds with no errors\.$/', $lines[2]);
        $this->assertSame(['', str_repeat('-', 60), 'RUN LOG', str_repeat('-', 60), ''], array_slice($lines, 3, 5));
        $this->assertSame('Starting OCE enrollment.', $lines[8]);
        $this->assertContains('  Sections:    4 fetched, 0 processed.', $lines);
        $this->assertContains('  Problems:    0 duplicates, 0 warnings, 0 errors.', $lines);
    }

    /**
     * Checks that the header names each kind of problem with the right plural.
     */
    public function test_header_names_the_problems(): void {
        $report = $this->report();
        $report->error('Section 79 roster: HTTP 500');
        $report->warning('First warning.');
        $report->warning('Second warning.');

        $this->assertStringContainsString('finished in', $report->email_body());
        $this->assertStringContainsString(' seconds with 1 error and 2 warnings.', $report->email_body());
    }

    /**
     * Checks that an unresolved duplicate counts as an error and a resolved one is named on its own, both with resolutions.
     */
    public function test_duplicates_are_always_reported_with_their_resolution(): void {
        $learner = (object) ['learnerid' => 'L1', 'email' => 'a@example.com', 'first_name' => 'A', 'last_name' => 'B',
            'universal_id' => 'WD-1', 'lsu_id' => '89-1', 'student_number' => 'X-1'];
        $user = (object) ['id' => 6, 'username' => 'a@example.com', 'email' => 'a@example.com', 'idnumber' => 'WD-1'];

        $unresolved = $this->report();
        $unresolved->duplicate($learner, [$user], 79, 'Moodle user 6 is already linked to learner L0', false,
            'Not resolved, and the learner was skipped.', '60% (...), threshold 80%');
        $unresolved->log_summary();
        $body = $unresolved->email_body();
        $this->assertStringContainsString('seconds with 1 error.', $body);
        $this->assertStringContainsString('  Resolution: Not resolved, and the learner was skipped.', $body);
        $this->assertStringContainsString('  Match score: 60% (...), threshold 80%', $body);
        $this->assertContains('  Problems:    1 duplicate, 0 warnings, 1 error.', explode("\n", $body));

        $resolved = $this->report();
        $resolved->duplicate($learner, [$user], 79, 'Moodle user 6 is already linked to learner L0', true,
            'Resolved automatically.', '84% (...), threshold 80%');
        $this->assertSame(0, $resolved->error_count());
        $this->assertStringContainsString('seconds with 1 duplicate user resolved automatically.', $resolved->email_body());
    }

    /**
     * Checks that a value from the API cannot add markup to the HTML email or forge a line in the log.
     */
    public function test_api_values_are_escaped_in_the_email_and_log(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $sink = $this->redirectEmails();

        $report = $this->report();
        $report->error("Learner <img src=x onerror=alert(1)>\nFull sync finished with no errors.");
        $this->assertSame('  ERROR: Learner <img src=x onerror=alert(1)> Full sync finished with no errors.', end($report->lines));

        $report->send();
        $messages = $sink->get_messages();
        $sink->close();

        $this->assertCount(1, $messages);
        $body = quoted_printable_decode($messages[0]->body);
        $this->assertStringContainsString('<pre>', $body);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $body);
        $this->assertStringNotContainsString('<img', $body);
    }

    /**
     * Checks that statuses to review make even a reprocess email, and appear in the header and their own section.
     */
    public function test_statuses_to_review_are_emailed(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $sink = $this->redirectEmails();

        $report = $this->report();
        $report->new_status('deferred', '', 79);
        $report->unmapped_status('deferred');
        $report->unmapped_status('deferred');

        $this->assertSame(1, count($report->newstatuses));
        $this->assertGreaterThan(0, $report->send());
        $sink->close();

        $body = $report->email_body();
        $this->assertStringContainsString('with 1 roster status to review.', $body);
        $this->assertStringContainsString("New status 'deferred' was recorded as unmapped.", $body);
        $this->assertStringContainsString("'deferred' is not mapped, so 2 roster entries were left as they are in Moodle.", $body);
        $this->assertStringContainsString('/enrol/oce/statuses.php', $body);
    }

    /**
     * Checks that the email goes to the configured contacts instead of the site administrators.
     */
    public function test_email_goes_to_configured_contacts(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $contact = $this->getDataGenerator()->create_user(['username' => 'oceops']);
        set_config('contacts', 'oceops', 'enrol_oce');
        $sink = $this->redirectEmails();

        $this->report()->send(true);
        $messages = $sink->get_messages();
        $sink->close();

        $this->assertCount(1, $messages);
        $this->assertSame($contact->email, $messages[0]->to);
    }
}
