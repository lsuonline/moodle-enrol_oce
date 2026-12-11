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
 * Lets site admins map course code prefixes to Moodle course categories.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use enrol_oce\categories;
use enrol_oce\form\prefix_form;
use enrol_oce\prefixes;

// Only users with moodle/site:config reach this page, because admin_externalpage_setup() checks the page's capability.
admin_externalpage_setup('enrol_oce_prefixes');

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);
$prefill = prefixes::normalise(optional_param('prefix', '', PARAM_ALPHA));

$pageurl = new moodle_url('/enrol/oce/prefixes.php');
$mapping = $id ? $DB->get_record(prefixes::TABLE, ['id' => $id], '*', MUST_EXIST) : null;

// Delete a mapping after the admin confirms.
if ($action === 'delete' && $mapping) {
    if (optional_param('confirm', 0, PARAM_BOOL) && confirm_sesskey()) {
        prefixes::delete($mapping->id);
        redirect($pageurl, get_string('prefixdeleted', 'enrol_oce', $mapping->prefix), null,
            \core\output\notification::NOTIFY_SUCCESS);
    }

    echo $OUTPUT->header();
    echo $OUTPUT->confirm(get_string('prefixdeleteconfirm', 'enrol_oce', s($mapping->prefix)),
        new moodle_url($pageurl, ['action' => 'delete', 'id' => $mapping->id, 'confirm' => 1, 'sesskey' => sesskey()]),
        $pageurl);
    echo $OUTPUT->footer();
    die();
}

// Add or edit a mapping.
$formurl = $mapping ? new moodle_url($pageurl, ['action' => 'edit', 'id' => $mapping->id]) : $pageurl;
$form = new prefix_form($formurl, ['editing' => (bool) $mapping]);
if ($mapping) {
    $form->set_data($mapping);
} else if (prefixes::valid($prefill)) {
    $form->set_data(['prefix' => $prefill]);
}

if ($form->is_cancelled()) {
    redirect($pageurl);
}
if ($data = $form->get_data()) {
    $prefix = prefixes::normalise($data->prefix);
    prefixes::save($prefix, (int) $data->categoryid, $mapping ? (int) $mapping->id : 0);
    redirect($pageurl, get_string('prefixsaved', 'enrol_oce', $prefix), null, \core\output\notification::NOTIFY_SUCCESS);
}

$mappings = prefixes::all();
$usage = prefixes::usage();
$base = categories::base_id(get_config('enrol_oce'));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('prefixes', 'enrol_oce'));
echo html_writer::tag('p', get_string('prefixes_intro', 'enrol_oce', s(categories::describe($base))));

// List the existing mappings.
if ($mappings) {
    $table = new html_table();
    $table->head = [
        get_string('prefix', 'enrol_oce'),
        get_string('prefixcategory', 'enrol_oce'),
        get_string('prefixsections', 'enrol_oce'),
        get_string('actions'),
    ];
    foreach ($mappings as $rec) {
        if ($rec->categoryname === null) {
            $category = html_writer::span(get_string('prefixmissingcategory', 'enrol_oce', $rec->categoryid), 'text-danger');
        } else {
            $category = html_writer::link(new moodle_url('/course/management.php', ['categoryid' => $rec->categoryid]),
                format_string($rec->categoryname));
        }
        $count = isset($usage[$rec->prefix]) ? get_string('prefixsectionsdept', 'enrol_oce', $usage[$rec->prefix]) : '0';
        $actions = $OUTPUT->action_icon(new moodle_url($pageurl, ['action' => 'edit', 'id' => $rec->id]),
                new pix_icon('t/edit', get_string('edit')))
            . $OUTPUT->action_icon(new moodle_url($pageurl, ['action' => 'delete', 'id' => $rec->id]),
                new pix_icon('t/delete', get_string('delete')));
        $table->data[] = [s($rec->prefix), $category, $count, $actions];
    }
    echo html_writer::table($table);
} else {
    echo $OUTPUT->notification(get_string('prefixnone', 'enrol_oce'), \core\output\notification::NOTIFY_INFO);
}

// Show the form to add or edit a mapping.
$formheading = $mapping ? get_string('prefixedit', 'enrol_oce', s($mapping->prefix)) : get_string('prefixadd', 'enrol_oce');
echo $OUTPUT->heading($formheading, 3);
$form->display();

// List the prefixes from synced sections that have no mapping yet, each with a link that fills in the form.
$mapped = array_column($mappings, 'prefix');
$unmapped = array_diff_key($usage, array_flip($mapped));
echo $OUTPUT->heading(get_string('prefixunmapped', 'enrol_oce'), 3);
if ($unmapped) {
    echo html_writer::tag('p', get_string('prefixunmapped_desc', 'enrol_oce'));
    $table = new html_table();
    $table->head = [get_string('prefix', 'enrol_oce'), get_string('prefixsections', 'enrol_oce'), get_string('actions')];
    foreach ($unmapped as $prefix => $counts) {
        $table->data[] = [
            s($prefix),
            get_string('prefixsectionsdept', 'enrol_oce', $counts),
            html_writer::link(new moodle_url($pageurl, ['prefix' => $prefix]), get_string('prefixmap', 'enrol_oce')),
        ];
    }
    echo html_writer::table($table);
} else {
    echo $OUTPUT->notification(get_string('prefixnounmapped', 'enrol_oce'), \core\output\notification::NOTIFY_INFO);
}

echo $OUTPUT->footer();
