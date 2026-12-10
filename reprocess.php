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
 * Shows the faculty "Reprocess enrollment" page for one course.
 *
 * A GET request shows the mapped sections and a button. A POST request with a valid sesskey
 * fetches the current rosters and applies them.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

$courseid = required_param('courseid', PARAM_INT);
$confirm = optional_param('confirm', 0, PARAM_BOOL);

$course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
$context = context_course::instance($course->id);

require_login($course);
require_capability('enrol/oce:reprocess', $context);

$url = new moodle_url('/enrol/oce/reprocess.php', ['courseid' => $course->id]);
$title = get_string('reprocess', 'enrol_oce');

$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title($title . ': ' . format_string($course->shortname));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->navbar->add($title, $url);

$sections = $DB->get_records('enrol_oce_sections', ['courseid' => $course->id], 'course_code, section_number');

echo $OUTPUT->header();
echo $OUTPUT->heading($title);

// Show the sections mapped to this course.
if (!$sections) {
    echo $OUTPUT->notification(get_string('nosections', 'enrol_oce'), 'warning');
    echo $OUTPUT->continue_button(new moodle_url('/course/view.php', ['id' => $course->id]));
    echo $OUTPUT->footer();
    exit;
}

$table = new html_table();
$table->head = [
    get_string('section', 'enrol_oce'),
    get_string('sectiontitle', 'enrol_oce'),
    get_string('status'),
    get_string('dates', 'enrol_oce'),
    get_string('rosteractive', 'enrol_oce'),
];
foreach ($sections as $s) {
    $active = $DB->count_records('enrol_oce_enrollments', ['sectionid' => $s->sectionid, 'status' => 'enrolled']);
    $table->data[] = [
        s("{$s->course_code}-{$s->section_number}") . ' <small class="text-muted">#' . (int) $s->sectionid . '</small>',
        s($s->title),
        s($s->status),
        s(trim("{$s->start_date} – {$s->end_date}", ' –')),
        $active,
    ];
}
echo html_writer::table($table);

// Show the button until the reprocess has been confirmed.
if (!$confirm || !confirm_sesskey()) {
    echo html_writer::tag('p', get_string('reprocess_desc', 'enrol_oce'));
    echo $OUTPUT->single_button(
        new moodle_url($url, ['confirm' => 1, 'sesskey' => sesskey()]),
        get_string('reprocessnow', 'enrol_oce'),
        'post',
        ['type' => single_button::BUTTON_PRIMARY]
    );
    echo $OUTPUT->footer();
    exit;
}

// Run the reprocess and stream escaped progress lines to the page.
core_php_time_limit::raise();
raise_memory_limit(MEMORY_EXTRA);

echo html_writer::start_tag('pre', ['class' => 'enrol-oce-log border p-2 bg-light', 'style' => 'max-height: 30em; overflow: auto;']);
$printer = function(string $line): void {
    echo s($line) . "\n";
    @flush();
};
$report = enrol_oce_plugin::run_course_reprocess($course->id, true, $printer);
echo html_writer::end_tag('pre');

// Log who reprocessed the course and what changed.
$c = $report->counts;
\enrol_oce\event\course_reprocessed::create([
    'context' => $context,
    'other' => [
        'enrolled' => $c['enrolled'],
        'removed' => $c['suspended'] + $c['unenrolled'],
        'userscreated' => $c['userscreated'],
        'duplicates' => count($report->duplicates),
        'errors' => $report->error_count(),
    ],
])->trigger();

// Show a summary of the run.
$summary = get_string('reprocessdone', 'enrol_oce', (object) [
    'enrolled' => $c['enrolled'],
    'removed' => $c['suspended'] + $c['unenrolled'],
    'created' => $c['userscreated'],
    'elapsed' => $report->elapsed(),
]);
$type = ($report->errors || $report->duplicates) ? 'warning' : 'success';
echo $OUTPUT->notification($summary, $type);

// Report unresolved duplicates as skipped and resolved ones as linked, since both were emailed to administrators.
$unresolved = $report->unresolved();
$resolved = count($report->duplicates) - $unresolved;
if ($unresolved) {
    echo $OUTPUT->notification(get_string('reprocessduplicates', 'enrol_oce', $unresolved), 'error');
}
if ($resolved) {
    echo $OUTPUT->notification(get_string('reprocessduplicatesresolved', 'enrol_oce', $resolved), 'info');
}

if ($report->errors) {
    echo $OUTPUT->notification(get_string('reprocesserrors', 'enrol_oce', count($report->errors)), 'error');

    // Show the error details to site administrators only.
    if (has_capability('moodle/site:config', context_system::instance())) {
        echo html_writer::alist(array_map('s', $report->errors));
    }
}

echo $OUTPUT->continue_button(new moodle_url('/user/index.php', ['id' => $course->id]));
echo $OUTPUT->footer();
