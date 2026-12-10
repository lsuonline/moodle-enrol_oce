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
 * Duplicates, warnings and errors are emailed to the configured contacts at the end of the run.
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
        'coursescreated' => 0,
        'coursesmapped' => 0,
        'learnerslookedup' => 0,
        'userscreated' => 0,
        'usersmatched' => 0,
        'usersupdated' => 0,
        'enrolled' => 0,
        'suspended' => 0,
        'unenrolled' => 0,
        'kept' => 0,
        'skipped' => 0,
    ];

    /** @var array The duplicate user matches, keyed by learner id. */
    public array $duplicates = [];

    /** @var string[] The error messages. */
    public array $errors = [];

    /** @var string[] The warnings an administrator should see, which did not stop the run. */
    public array $warnings = [];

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
     * Prints a progress line.
     *
     * @param string $msg The message.
     */
    public function log(string $msg): void {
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
        $this->errors[] = $msg;
        $this->log('  ERROR: ' . $msg);
    }

    /**
     * Records and logs a warning, such as a user field that could not be updated, so that the run can carry on.
     *
     * @param string $msg The message.
     */
    public function warning(string $msg): void {
        $this->warnings[] = $msg;
        $this->log('  WARNING: ' . $msg);
    }

    /**
     * Records a learner who matched more than one Moodle user.
     *
     * @param \stdClass $learner The learner metadata.
     * @param array $users The matching user records, with id, username, email and idnumber.
     * @param int $sectionid The section that needed this learner.
     * @param string $reason A short reason.
     */
    public function duplicate(\stdClass $learner, array $users, int $sectionid, string $reason): void {
        $key = $learner->learnerid;

        // List each learner only once, but remember every section the learner blocked.
        if (!isset($this->duplicates[$key])) {
            $this->duplicates[$key] = (object) [
                'learner' => $learner,
                'users' => $users,
                'reason' => $reason,
                'sections' => [],
            ];
            $this->log("  DUPLICATE: learner {$learner->learnerid} ({$learner->email}) - $reason");
        }
        $this->duplicates[$key]->sections[$sectionid] = $sectionid;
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
     * Builds a plain-text summary of the run.
     *
     * @return string The summary.
     */
    public function summary(): string {
        $lines = [];
        $lines[] = "{$this->label} finished in {$this->elapsed()} seconds.";
        foreach ($this->counts as $key => $value) {
            $lines[] = sprintf('  %-18s %d', $key . ':', $value);
        }
        $lines[] = sprintf('  %-18s %d', 'duplicates:', count($this->duplicates));
        $lines[] = sprintf('  %-18s %d', 'warnings:', count($this->warnings));
        $lines[] = sprintf('  %-18s %d', 'errors:', count($this->errors));

        return implode("\n", $lines);
    }

    /**
     * Builds the full plain-text body of the administrator email.
     *
     * @return string The email body.
     */
    public function email_body(): string {
        global $CFG;

        $out = [];
        $out[] = "Site: {$CFG->wwwroot}";
        $out[] = $this->summary();
        $out[] = '';

        if ($this->duplicates) {
            $out[] = 'LEARNERS MATCHING MORE THAN ONE MOODLE USER (skipped):';
            $out[] = str_repeat('-', 60);
            foreach ($this->duplicates as $dup) {
                $l = $dup->learner;
                $out[] = "Learner {$l->learnerid}";
                $out[] = "  Name: {$l->first_name} {$l->last_name}";
                $out[] = "  Email: {$l->email}";
                $out[] = "  Universal ID: {$l->universal_id}";
                $out[] = "  Reason: {$dup->reason}";
                $out[] = '  Sections: ' . implode(', ', $dup->sections);
                $out[] = '  Moodle users:';
                foreach ($dup->users as $u) {
                    $out[] = "    id {$u->id}: username={$u->username} email={$u->email} idnumber={$u->idnumber}";
                }
                $out[] = '';
            }
        }

        if ($this->warnings) {
            $out[] = 'USER UPDATES AND RELINKS TO CHECK:';
            $out[] = str_repeat('-', 60);
            foreach ($this->warnings as $w) {
                $out[] = "  - $w";
            }
            $out[] = '';
        }

        if ($this->errors) {
            $out[] = 'ERRORS:';
            $out[] = str_repeat('-', 60);
            foreach ($this->errors as $e) {
                $out[] = "  - $e";
            }
        }

        return implode("\n", $out);
    }

    /**
     * Emails any duplicates, warnings and errors to the configured contacts.
     *
     * @return int The number of recipients emailed.
     */
    public function send(): int {
        global $DB, $CFG;

        // Stop when there is nothing worth emailing.
        if (empty($this->duplicates) && empty($this->errors) && empty($this->warnings)) {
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

        $subject = sprintf('[%s] OCE enrollment: %d duplicate users, %d warnings, %d errors (%s)',
            format_string(get_site()->shortname), count($this->duplicates), count($this->warnings),
            count($this->errors), $this->label);
        $body = $this->email_body();
        $from = \core_user::get_noreply_user();

        $sent = 0;
        foreach ($recipients as $user) {
            if (email_to_user($user, $from, $subject, $body)) {
                $sent++;
            }
        }

        $this->log("Emailed report to $sent recipient(s).");

        return $sent;
    }
}
