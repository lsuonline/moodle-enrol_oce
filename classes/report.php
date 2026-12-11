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
 * Collects the counts, duplicate users, warnings and errors from one run.
 *
 * Every progress line is kept, so the email can include the full run log. The scheduled full sync
 * emails the configured contacts after every run, and a faculty reprocess emails them only when
 * there are duplicates, warnings or errors.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report {

    /** @var array<string,int> The counters, keyed by name. */
    public array $counts = [
        'sections' => 0,
        'sectionsprocessed' => 0,
        'coursescreated' => 0,
        'coursesmapped' => 0,
        'coursesmoved' => 0,
        'categoriescreated' => 0,
        'entries' => 0,
        'entriesenroll' => 0,
        'entriesunenroll' => 0,
        'unmapped' => 0,
        'skipped' => 0,
        'learners' => 0,
        'learnerslinked' => 0,
        'learnerslisted' => 0,
        'learnerslookedup' => 0,
        'userscreated' => 0,
        'usersmatched' => 0,
        'usersupdated' => 0,
        'usersaligned' => 0,
        'activeusers' => 0,
        'inactiveusers' => 0,
        'enrolled' => 0,
        'suspended' => 0,
        'unenrolled' => 0,
        'kept' => 0,
    ];

    /** @var array The duplicate user matches, keyed by learner id. */
    public array $duplicates = [];

    /** @var string[] Every progress line from the run, which the email includes as the run log. */
    public array $lines = [];

    /** @var string[] The error messages. */
    public array $errors = [];

    /** @var string[] The warnings an administrator should see, which did not stop the run. */
    public array $warnings = [];

    /** @var array<string,string> Roster statuses seen for the first time in this run, with the action they were given. */
    public array $newstatuses = [];

    /** @var array<string,int> Roster entries left unchanged because their status is not mapped, counted by status. */
    public array $unmappedstatuses = [];

    /** @var bool True when the run did not start because another run was in progress. */
    public bool $busy = false;

    /** @var float The start time. */
    public float $starttime;

    /** @var bool True to print progress lines. */
    private bool $verbose;

    /** @var string A short label for the run, which is used in the email subject. */
    private string $label;

    /** @var callable|null A custom line printer, which the reprocess page uses to escape output. */
    private $printer;

    /**
     * Starts a report.
     *
     * @param string $label A label such as "Full sync" or "Reprocess COURSE".
     * @param bool $verbose True to print progress lines.
     * @param callable|null $printer The line printer, or null to use mtrace.
     */
    public function __construct(string $label, bool $verbose = true, ?callable $printer = null) {
        $this->label = $label;
        $this->verbose = $verbose;
        $this->printer = $printer;
        $this->starttime = microtime(true);
    }

    /**
     * Keeps a progress line for the email and prints it when the report is verbose.
     *
     * @param string $msg The message.
     */
    public function log(string $msg): void {
        // Messages can hold values from the API, so a line break or control character in one cannot forge another line.
        $msg = clean::log_line($msg);
        $this->lines[] = $msg;
        if (!$this->verbose) {
            return;
        }
        if ($this->printer) {
            ($this->printer)($msg);
        } else {
            mtrace($msg);
        }
    }

    /**
     * Increases a counter.
     *
     * @param string $key The counter name.
     * @param int $by The amount to add.
     */
    public function inc(string $key, int $by = 1): void {
        $this->counts[$key] = ($this->counts[$key] ?? 0) + $by;
    }

    /**
     * Records and logs an error so that the run can carry on.
     *
     * @param string $msg The message.
     */
    public function error(string $msg): void {
        $msg = clean::log_line($msg);
        $this->errors[] = $msg;
        $this->log('  ERROR: ' . $msg);
    }

    /**
     * Records and logs a warning, such as a user field that could not be updated, so that the run can carry on.
     *
     * @param string $msg The message.
     */
    public function warning(string $msg): void {
        $msg = clean::log_line($msg);
        $this->warnings[] = $msg;
        $this->log('  WARNING: ' . $msg);
    }

    /**
     * Records a duplicate learner and how it was resolved.
     *
     * A duplicate is a learner who matches more than one Moodle user, or whose Moodle user is already linked
     * to another learner record. Every duplicate is emailed with its resolution, and an unresolved one also
     * counts as an error.
     *
     * @param \stdClass $learner The learner metadata.
     * @param array $users The matching user records, with id, username, email and idnumber, and optionally a score.
     * @param int $sectionid The section that needed this learner.
     * @param string $reason Why the learner is a duplicate.
     * @param bool $resolved True when the plugin resolved the duplicate and linked the learner.
     * @param string $resolution What was done, or what an administrator needs to do.
     * @param string $score The match score between the two learner records, or an empty string when there is none.
     */
    public function duplicate(\stdClass $learner, array $users, int $sectionid, string $reason, bool $resolved,
            string $resolution, string $score = ''): void {
        $key = $learner->learnerid;

        // List each learner only once, but remember every section the learner appeared in.
        if (!isset($this->duplicates[$key])) {
            $this->duplicates[$key] = (object) [
                'learner' => $learner,
                'users' => $users,
                'reason' => $reason,
                'resolved' => $resolved,
                'resolution' => $resolution,
                'score' => $score,
                'sections' => [],
            ];
            $outcome = $resolved ? 'resolved automatically' : 'not resolved, skipped';
            $this->log("  DUPLICATE: learner {$learner->learnerid} ({$learner->email}), $outcome: $reason.");
        }
        $this->duplicates[$key]->sections[$sectionid] = $sectionid;
    }

    /**
     * Records a roster status seen for the first time.
     *
     * @param string $status The status.
     * @param string $action The action it was given, or an empty string when it was left unmapped.
     * @param int $sectionid The section it came from.
     */
    public function new_status(string $status, string $action, int $sectionid): void {
        $this->newstatuses[$status] = $action;
        $this->log("  New roster status '$status' in section $sectionid, recorded as "
            . ($action === '' ? 'unmapped' : "'$action'") . '.');
    }

    /**
     * Counts a roster entry left unchanged in Moodle because its status is not mapped.
     *
     * @param string $status The status.
     */
    public function unmapped_status(string $status): void {
        $this->unmappedstatuses[$status] = ($this->unmappedstatuses[$status] ?? 0) + 1;
    }

    /**
     * Counts the duplicates that were not resolved.
     *
     * @return int The number of unresolved duplicates.
     */
    public function unresolved(): int {
        return count(array_filter($this->duplicates, fn($dup) => !$dup->resolved));
    }

    /**
     * Counts the errors, including unresolved duplicates.
     *
     * @return int The number of errors.
     */
    public function error_count(): int {
        return count($this->errors) + $this->unresolved();
    }

    /**
     * Returns the elapsed time.
     *
     * @return float The elapsed time in seconds.
     */
    public function elapsed(): float {
        return round(microtime(true) - $this->starttime, 2);
    }

    /**
     * Adds the summary of the run to the log, one line at a time.
     */
    public function log_summary(): void {
        foreach (explode("\n", $this->summary()) as $line) {
            $this->log($line);
        }
    }

    /**
     * Builds a plain-text summary of the run.
     *
     * Each line says how much was checked and then what changed, so a run that finds everything already
     * correct still shows what it looked at. The lines about fetched sections, courses and aligned users
     * only appear for a full sync, because a reprocess does none of those.
     *
     * @return string The summary.
     */
    public function summary(): string {
        $c = $this->counts;
        $row = fn(string $label, string $text): string => sprintf('  %-12s %s', $label . ':', $text);
        $n = fn(int $count, string $one, string $many): string => $count . ' ' . ($count === 1 ? $one : $many);
        $full = $c['sections'] > 0;

        $lines = ["{$this->label} finished in {$this->elapsed()} seconds."];
        $lines[] = $row('Sections', ($full ? "{$c['sections']} fetched, " : '') . "{$c['sectionsprocessed']} processed.");
        if ($full) {
            $lines[] = $row('Courses', "{$c['coursescreated']} created, {$c['coursesmapped']} mapped to existing courses, "
                . "{$c['coursesmoved']} moved; " . $n($c['categoriescreated'], 'category', 'categories') . ' created.');
        }
        $lines[] = $row('Roster', $n($c['entries'], 'entry', 'entries') . ": {$c['entriesenroll']} to enroll, {$c['entriesunenroll']} to unenroll, "
            . "{$c['unmapped']} with an unmapped status, {$c['skipped']} skipped.");
        $lines[] = $row('Learners', "{$c['learners']} on rosters, {$c['learnerslinked']} linked to Moodle users; "
            . "{$c['learnerslisted']} from the learner list, {$c['learnerslookedup']} looked up on their own.");
        $lines[] = $row('Users', "{$c['userscreated']} created, {$c['usersmatched']} newly matched, {$c['usersupdated']} updated"
            . ($full ? ", {$c['usersaligned']} aligned." : '.'));
        $lines[] = $row('Enrolments', "{$c['activeusers']} active, {$c['inactiveusers']} not active. Changed: "
            . "{$c['enrolled']} enrolled or dates updated, {$c['suspended']} suspended, {$c['unenrolled']} unenrolled"
            . ($c['kept'] ? "; {$c['kept']} left enrolled by the keep setting." : '.'));
        $lines[] = $row('Problems', $n(count($this->duplicates), 'duplicate', 'duplicates') . ', '
            . $n(count($this->warnings), 'warning', 'warnings') . ', ' . $n($this->error_count(), 'error', 'errors') . '.');

        return implode("\n", $lines);
    }

    /**
     * Builds the full plain-text body of the administrator email.
     *
     * The email starts with a short header that says how the run went, then lists any duplicates,
     * warnings and errors in full, and ends with the complete run log, which includes the summary.
     *
     * @return string The email body.
     */
    public function email_body(): string {
        global $CFG;

        $out = [];
        $out[] = "Site: {$CFG->wwwroot}";
        $out[] = 'Started: ' . userdate((int) $this->starttime, get_string('strftimedatetimeaccurate', 'langconfig'));
        $out[] = "{$this->label} finished in {$this->elapsed()} seconds with {$this->outcome()}.";
        $out[] = '';

        if ($this->duplicates) {
            array_push($out, ...self::banner('DUPLICATE LEARNERS'));
            foreach ($this->duplicates as $dup) {
                $l = $dup->learner;
                $out[] = "Learner {$l->learnerid}";
                $out[] = "  Name: {$l->first_name} {$l->last_name}";
                $out[] = "  Email: {$l->email}";
                $out[] = "  Universal ID: {$l->universal_id}";
                $out[] = "  LSU ID: {$l->lsu_id}";
                $out[] = "  Student number: {$l->student_number}";
                $out[] = "  Reason: {$dup->reason}";
                $out[] = '  Sections: ' . implode(', ', $dup->sections);
                if ($dup->score !== '') {
                    $out[] = "  Match score: {$dup->score}";
                }
                $out[] = '  Moodle users:';
                foreach ($dup->users as $u) {
                    $out[] = "    id {$u->id}: username={$u->username} email={$u->email} idnumber={$u->idnumber}";
                    if (!empty($u->score)) {
                        $out[] = "      match score: {$u->score}";
                    }
                }
                $out[] = "  Resolution: {$dup->resolution}";
                $out[] = '';
            }
        }

        if ($this->newstatuses || $this->unmappedstatuses) {
            array_push($out, ...self::banner('ROSTER STATUSES TO REVIEW'));
            foreach ($this->newstatuses as $status => $action) {
                $out[] = "  - New status '$status' was recorded as " . ($action === '' ? 'unmapped.' : "'$action'.");
            }
            foreach ($this->unmappedstatuses as $status => $n) {
                $out[] = "  - '$status' is not mapped, so " . ($n === 1 ? '1 roster entry was' : "$n roster entries were")
                    . ' left as they are in Moodle.';
            }
            $out[] = "  Map statuses at {$CFG->wwwroot}/enrol/oce/statuses.php";
            $out[] = '';
        }

        if ($this->warnings) {
            array_push($out, ...self::banner('USER UPDATES AND RELINKS TO CHECK'));
            foreach ($this->warnings as $w) {
                $out[] = "  - $w";
            }
            $out[] = '';
        }

        if ($this->errors) {
            array_push($out, ...self::banner('ERRORS'));
            foreach ($this->errors as $e) {
                $out[] = "  - $e";
            }
            $out[] = '';
        }

        // Add the complete run log under its own banner.
        array_push($out, ...self::banner('RUN LOG'));
        array_push($out, ...$this->lines);

        return implode("\n", $out);
    }

    /**
     * Builds the lines of a section banner for the email, with a rule above and below the title and a blank line after.
     *
     * @param string $title The section title.
     * @return string[] The banner lines.
     */
    private static function banner(string $title): array {
        $rule = str_repeat('-', 60);
        return [$rule, $title, $rule, ''];
    }

    /**
     * Describes the run's problems for the email header, such as "no errors" or "1 error and 2 warnings".
     *
     * @return string The description.
     */
    private function outcome(): string {
        $parts = [];
        foreach (['error' => $this->error_count(), 'warning' => count($this->warnings)] as $noun => $n) {
            if ($n) {
                $parts[] = $n . ' ' . $noun . ($n === 1 ? '' : 's');
            }
        }

        // Name the statuses an admin needs to look at.
        $statuses = count($this->newstatuses + $this->unmappedstatuses);
        if ($statuses) {
            $parts[] = $statuses . ' roster status' . ($statuses === 1 ? '' : 'es') . ' to review';
        }

        // Unresolved duplicates are already counted as errors, so only name the resolved ones.
        $resolved = count($this->duplicates) - $this->unresolved();
        if ($resolved) {
            $parts[] = $resolved . ' duplicate user' . ($resolved === 1 ? '' : 's') . ' resolved automatically';
        }

        if (!$parts) {
            return 'no errors';
        }

        $last = array_pop($parts);
        return $parts ? implode(', ', $parts) . ' and ' . $last : $last;
    }

    /**
     * Emails the report, with any duplicates, warnings and errors and the full run log, to the configured contacts.
     *
     * @param bool $always True to email even when the run had no duplicates, warnings or errors.
     * @return int The number of recipients emailed.
     */
    public function send(bool $always = false): int {
        global $DB, $CFG;

        $problems = $this->duplicates || $this->errors || $this->warnings || $this->newstatuses || $this->unmappedstatuses;

        // Stop when there is nothing worth emailing and an email was not requested anyway.
        if (!$always && !$problems) {
            return 0;
        }

        // Email the configured contacts, or every site administrator when none are configured.
        $recipients = [];
        $contacts = trim((string) get_config('enrol_oce', 'contacts'));
        if ($contacts !== '') {
            foreach (preg_split('/[\s,;]+/', $contacts, -1, PREG_SPLIT_NO_EMPTY) as $username) {
                $user = $DB->get_record('user', [
                    'username' => \core_text::strtolower($username),
                    'mnethostid' => $CFG->mnet_localhost_id,
                    'deleted' => 0,
                ]);
                if ($user) {
                    $recipients[$user->id] = $user;
                } else {
                    $this->log("  Contact '$username' not found.");
                }
            }
        }
        if (!$recipients) {
            $recipients = get_admins();
        }

        $site = format_string(get_site()->shortname);
        $subject = sprintf('[%s] OCE enrollment (%s): %s', $site, $this->label, ucfirst($this->outcome()));
        $body = $this->email_body();
        $from = \core_user::get_noreply_user();

        // Moodle builds the HTML part with text_to_html(), which does not escape, so send an escaped copy instead.
        $html = \html_writer::tag('pre', s($body));

        $sent = 0;
        foreach ($recipients as $user) {
            if (email_to_user($user, $from, $subject, $body, $html)) {
                $sent++;
            }
        }

        $this->log("Emailed report to $sent recipient(s).");

        return $sent;
    }
}
