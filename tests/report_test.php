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
        $this->assertStringContainsString('completed with no problems (Full sync)', $messages[0]->subject);
        $this->assertStringContainsString('RUN LOG:', $messages[0]->body);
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
        $this->assertStringContainsString('0 duplicate users, 0 warnings, 1 errors', $messages[0]->subject);
        $body = $messages[0]->body;
        $this->assertStringContainsString('ERRORS:', $body);
        $this->assertLessThan(strpos($body, 'RUN LOG:'), strpos($body, 'ERRORS:'));
        $this->assertSame(1, substr_count($report->email_body(), 'Section 79 roster: HTTP 500'));
    }

    /**
     * Checks that the email shows each fact once, with no zero counts and no repeated summary.
     */
    public function test_email_has_no_repeated_information(): void {
        $report = $this->report();
        $report->inc('sections', 4);
        $report->warning('user 43: idnumber already belongs to another user; not updated.');
        $report->log($report->summary(), false);

        $body = $report->email_body();

        $this->assertStringContainsString('sections:', $body);
        $this->assertStringNotContainsString('coursescreated:', $body);
        $this->assertStringNotContainsString('finished in', $body);
        $this->assertSame(1, substr_count($body, 'idnumber already belongs to another user'));
        $this->assertStringContainsString('Fetched 4 sections.', $body);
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
