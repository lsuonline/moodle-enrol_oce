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
 * Defines the administration settings for the OCE enrollment plugin.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($ADMIN->fulltree) {

    // Use a short name for the component.
    $c = 'enrol_oce';

    // Show the read-only status, because syncs only run from the scheduled task.
    $last = (int) get_config($c, 'lastfullsync');
    $status = $last
        ? get_string('laststatus', $c, userdate($last))
            . html_writer::tag('pre', s((string) get_config($c, 'lastfullsyncsummary')), ['class' => 'mt-2'])
        : get_string('laststatusnever', $c);
    $tasklink = html_writer::link(
        new moodle_url('/admin/tool/task/scheduledtasks.php', ['action' => 'edit', 'task' => 'enrol_oce\\task\\full_sync']),
        get_string('task_fullsync', $c));
    $settings->add(new admin_setting_heading("$c/statusheading",
        get_string('statusheading', $c), $status . get_string('statusheading_desc', $c, $tasklink)));

    // Add the web service settings.
    $settings->add(new admin_setting_heading("$c/apiheading",
        get_string('apiheading', $c), get_string('apiheading_desc', $c)));

    // Set the base URL for all endpoints.
    $settings->add(new admin_setting_configtext("$c/baseurl",
        get_string('baseurl', $c), get_string('baseurl_desc', $c),
        'https://lsuoce-api-test.fly.dev/api/moodle/v1/', PARAM_URL, 60));

    // Set the bearer token.
    $settings->add(new admin_setting_configpasswordunmask("$c/token",
        get_string('token', $c), get_string('token_desc', $c), ''));

    // Set the sections endpoint.
    $settings->add(new admin_setting_configtext("$c/sectionsendpoint",
        get_string('sectionsendpoint', $c), get_string('sectionsendpoint_desc', $c),
        'sections/', PARAM_RAW_TRIMMED, 60));

    // Set the roster endpoint.
    $settings->add(new admin_setting_configtext("$c/rosterendpoint",
        get_string('rosterendpoint', $c), get_string('rosterendpoint_desc', $c),
        'sections/{sectionid}/roster/', PARAM_RAW_TRIMMED, 60));

    // Set the learner endpoint.
    $settings->add(new admin_setting_configtext("$c/learnerendpoint",
        get_string('learnerendpoint', $c), get_string('learnerendpoint_desc', $c),
        'learners/{learnerid}/', PARAM_RAW_TRIMMED, 60));

    // Set the learner list endpoint, which a full sync reads once instead of looking learners up one at a time.
    $settings->add(new admin_setting_configtext("$c/learnerlistendpoint",
        get_string('learnerlistendpoint', $c), get_string('learnerlistendpoint_desc', $c),
        'learners/', PARAM_RAW_TRIMMED, 60));

    // Choose how many roster requests a sync may have open at once, from 1 to 20 and then in larger steps.
    $choices = [];
    foreach (array_merge(range(1, 20), [25, 30, 40, \enrol_oce\sync::MAX_CONCURRENCY]) as $n) {
        $choices[$n] = $n;
    }
    $settings->add(new admin_setting_configselect("$c/rosterconcurrency",
        get_string('rosterconcurrency', $c), get_string('rosterconcurrency_desc', $c), 5, $choices));

    // Set the request timeout.
    $settings->add(new admin_setting_configtext("$c/timeout",
        get_string('timeout', $c), get_string('timeout_desc', $c), 30, PARAM_INT, 5));

    // Add the course settings.
    $settings->add(new admin_setting_heading("$c/courseheading",
        get_string('courseheading', $c), get_string('courseheading_desc', $c)));

    // Choose whether missing courses are created.
    $settings->add(new admin_setting_configcheckbox("$c/createcourses",
        get_string('createcourses', $c), get_string('createcourses_desc', $c), 1));

    // Choose the base category, and how departments and prefixes choose a category inside or beside it.
    $prefixlink = html_writer::link(new moodle_url('/enrol/oce/prefixes.php'), get_string('prefixes', $c));
    $settings->add(new admin_settings_coursecat_select("$c/category",
        get_string('category', $c), get_string('category_desc', $c, $prefixlink), 1));
    $settings->add(new admin_setting_configcheckbox("$c/createcategories",
        get_string('createcategories', $c), get_string('createcategories_desc', $c), 1));
    $settings->add(new admin_setting_configcheckbox("$c/movecourses",
        get_string('movecourses', $c), get_string('movecourses_desc', $c), 1));

    // Set the course naming templates.
    $settings->add(new admin_setting_configtext("$c/shortnametemplate",
        get_string('shortnametemplate', $c), get_string('template_desc', $c),
        '{course_code}-{section_number}', PARAM_RAW_TRIMMED, 60));
    $settings->add(new admin_setting_configtext("$c/fullnametemplate",
        get_string('fullnametemplate', $c), get_string('template_desc', $c),
        '{title} ({course_code}-{section_number})', PARAM_RAW_TRIMMED, 60));
    $settings->add(new admin_setting_configtext("$c/idnumbertemplate",
        get_string('idnumbertemplate', $c), get_string('idnumbertemplate_desc', $c),
        'oce-{id}', PARAM_RAW_TRIMMED, 60));

    // Choose whether new courses are visible.
    $settings->add(new admin_setting_configcheckbox("$c/coursevisible",
        get_string('coursevisible', $c), get_string('coursevisible_desc', $c), 0));

    // Choose which section statuses have their rosters processed.
    $settings->add(new admin_setting_configtext("$c/activestatuses",
        get_string('activestatuses', $c), get_string('activestatuses_desc', $c),
        'active', PARAM_RAW_TRIMMED, 40));

    // Choose whether each section gets a group.
    $settings->add(new admin_setting_configcheckbox("$c/creategroups",
        get_string('creategroups', $c), get_string('creategroups_desc', $c), 0));
    $settings->add(new admin_setting_configtext("$c/grouptemplate",
        get_string('grouptemplate', $c), get_string('template_desc', $c),
        '{course_code}-{section_number}', PARAM_RAW_TRIMMED, 60));

    // Add the enrollment settings.
    $settings->add(new admin_setting_heading("$c/enrolheading",
        get_string('enrolheading', $c), ''));

    // Choose the role for learners.
    if (!during_initial_install()) {
        $options = get_default_enrol_roles(context_system::instance());
        $student = get_archetype_roles('student');
        $student = reset($student);
        $settings->add(new admin_setting_configselect("$c/roleid",
            get_string('roleid', $c), get_string('roleid_desc', $c),
            $student ? $student->id : null, $options));
    }

    // Choose what new roster statuses mean until an admin maps them, with a link to the mapping page.
    $statuslink = html_writer::link(new moodle_url('/enrol/oce/statuses.php'), get_string('statuses', $c));
    $settings->add(new admin_setting_configselect("$c/newstatusaction",
        get_string('newstatusaction', $c), get_string('newstatusaction_desc', $c, $statuslink), '', [
            '' => get_string('statusaction_none', $c),
            \enrol_oce\statuses::ENROLL => get_string('statusaction_enroll', $c),
            \enrol_oce\statuses::UNENROLL => get_string('statusaction_unenroll', $c),
        ]));

    // Choose what happens to unenrolled learners.
    $settings->add(new admin_setting_configselect("$c/unenrolaction",
        get_string('unenrolaction', $c), get_string('unenrolaction_desc', $c),
        ENROL_EXT_REMOVED_SUSPEND, [
            ENROL_EXT_REMOVED_SUSPEND => get_string('extremovedsuspend', 'enrol'),
            ENROL_EXT_REMOVED_SUSPENDNOROLES => get_string('extremovedsuspendnoroles', 'enrol'),
            ENROL_EXT_REMOVED_UNENROL => get_string('extremovedunenrol', 'enrol'),
            ENROL_EXT_REMOVED_KEEP => get_string('extremovedkeep', 'enrol'),
        ]));

    // Choose whether learners missing from the roster are treated as unenrolled.
    $settings->add(new admin_setting_configcheckbox("$c/missingasunenrolled",
        get_string('missingasunenrolled', $c), get_string('missingasunenrolled_desc', $c), 0));

    // Add the user settings.
    $settings->add(new admin_setting_heading("$c/userheading",
        get_string('userheading', $c), ''));

    // Choose which learner field is stored in, and matched against, a Moodle user's ID number.
    $settings->add(new admin_setting_configselect("$c/idnumberfield",
        get_string('idnumberfield', $c), get_string('idnumberfield_desc', $c), 'universal_id', [
            'universal_id' => get_string('idnumberfield_universal_id', $c),
            'student_number' => get_string('idnumberfield_student_number', $c),
        ]));

    // Choose whether known learners are fetched again so changed details reach Moodle.
    $settings->add(new admin_setting_configcheckbox("$c/refreshlearners",
        get_string('refreshlearners', $c), get_string('refreshlearners_desc', $c), 1));

    // Choose whether a full sync ends by bringing every linked user in line with their learner record.
    $settings->add(new admin_setting_configcheckbox("$c/alignusers",
        get_string('alignusers', $c), get_string('alignusers_desc', $c), 1));

    // Set how sure the plugin must be before it treats two learner records as one person.
    $settings->add(new admin_setting_configtext("$c/mergethreshold",
        get_string('mergethreshold', $c), get_string('mergethreshold_desc', $c), 80, PARAM_INT, 5));

    // Choose the authentication method for new users.
    $authoptions = [];
    foreach (get_enabled_auth_plugins() as $auth) {
        $authoptions[$auth] = get_string('pluginname', "auth_{$auth}");
    }
    $settings->add(new admin_setting_configselect("$c/auth",
        get_string('auth', $c), get_string('auth_desc', $c), 'manual', $authoptions));

    // Add the notification settings.
    $settings->add(new admin_setting_heading("$c/notifyheading",
        get_string('notifyheading', $c), ''));
    $settings->add(new admin_setting_configtext("$c/contacts",
        get_string('contacts', $c), get_string('contacts_desc', $c), '', PARAM_RAW_TRIMMED, 60));
}

// Put the settings and the mapping pages together in a folder of their own.
$ADMIN->add('enrolments', new admin_category('enrol_oce_folder',
    new lang_string('pluginname', 'enrol_oce'), $this->is_enabled() === false));
$ADMIN->add('enrol_oce_folder', $settings);
$ADMIN->add('enrol_oce_folder', new admin_externalpage('enrol_oce_prefixes',
    new lang_string('prefixes', 'enrol_oce'), new moodle_url('/enrol/oce/prefixes.php'),
    'moodle/site:config', $this->is_enabled() === false));
$ADMIN->add('enrol_oce_folder', new admin_externalpage('enrol_oce_statuses',
    new lang_string('statuses', 'enrol_oce'), new moodle_url('/enrol/oce/statuses.php'),
    'moodle/site:config', $this->is_enabled() === false));
$settings = null;
