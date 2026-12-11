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
 * Defines the English strings for the OCE enrollment plugin.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'OCE enrollment';
$string['pluginname_desc'] = 'Creates courses and users and enrolls learners from the LSU Online & Continuing Education Moodle web service.';

// These strings name the capabilities.
$string['oce:reprocess'] = 'Reprocess OCE enrollment for a course';
$string['oce:config'] = 'Configure OCE enrol instances';
$string['oce:manage'] = 'Manage OCE user enrolments';
$string['oce:unenrol'] = 'Unenrol users from OCE enrolment';

// These strings are for the web service settings.
$string['apiheading'] = 'Web service';
$string['apiheading_desc'] = 'Endpoint paths are relative to the base URL. Use {sectionid} and {learnerid} as placeholders.';
$string['baseurl'] = 'Base URL';
$string['baseurl_desc'] = 'For example https://lsuoce-api-test.fly.dev/api/moodle/v1/';
$string['token'] = 'Bearer token';
$string['token_desc'] = 'Sent as "Authorization: Bearer &lt;token&gt;" with every request.';
$string['sectionsendpoint'] = 'Sections endpoint';
$string['sectionsendpoint_desc'] = 'Lists every section.';
$string['rosterendpoint'] = 'Roster endpoint';
$string['rosterendpoint_desc'] = 'Lists a section\'s enrollments. {sectionid} is the section\'s id.';
$string['learnerendpoint'] = 'Learner endpoint';
$string['learnerendpoint_desc'] = 'Returns one learner. {learnerid} is the roster entry\'s id.';
$string['learnerlistendpoint'] = 'Learner list endpoint';
$string['learnerlistendpoint_desc'] = 'Lists every learner, across pages. A full sync reads it once at the start. A learner is looked up on their own only when they are new and missing from this list, or during a course reprocess.';
$string['rosterconcurrency'] = 'Parallel roster requests';
$string['rosterconcurrency_desc'] = 'How many roster requests a sync may have open at once. 1 fetches one roster at a time. Higher is faster, but lower it if the API answers with HTTP 429 (too many requests).';
$string['timeout'] = 'Request timeout (seconds)';
$string['timeout_desc'] = 'Per request. Failed requests (network, HTTP 429 or 5xx) are retried twice.';

// These strings are for the prefix mapping page.
$string['prefixes'] = 'Course code prefix categories';
$string['prefixes_intro'] = 'A prefix is the letters before the first digit of a course code, such as ACCT in ACCT1001. A section without a department, or whose department has no category, puts its new course in the category mapped to its prefix. Unmapped prefixes use the base category, {$a}.';
$string['prefix'] = 'Prefix';
$string['prefix_help'] = 'One to twenty letters, such as ACCT. Letters are stored in upper case.';
$string['prefixcategory'] = 'Category';
$string['prefixsections'] = 'Synced sections';
$string['prefixsectionsdept'] = '{$a->sections} ({$a->withdepartment} with a department)';
$string['prefixmissingcategory'] = 'Category {$a} no longer exists. Sections fall back to the base category.';
$string['prefixnone'] = 'No prefixes are mapped yet.';
$string['prefixadd'] = 'Add a mapping';
$string['prefixedit'] = 'Edit the mapping for {$a}';
$string['prefixsave'] = 'Save mapping';
$string['prefixsaved'] = 'The mapping for {$a} was saved.';
$string['prefixdeleted'] = 'The mapping for {$a} was deleted.';
$string['prefixdeleteconfirm'] = 'Delete the mapping for {$a}? New courses with this prefix and no department will go in the base category.';
$string['prefixinvalid'] = 'Use one to twenty letters, such as ACCT.';
$string['prefixexists'] = 'The prefix {$a} is already mapped.';
$string['prefixunmapped'] = 'Unmapped prefixes from synced sections';
$string['prefixunmapped_desc'] = 'These prefixes appear in synced sections but have no mapping. A mapping is only used for sections without a department, so a prefix whose sections all have one can wait.';
$string['prefixmap'] = 'Map';
$string['prefixnounmapped'] = 'Every prefix in the synced sections is mapped.';

// These strings are for the roster status mapping page.
$string['statuses'] = 'Roster statuses';
$string['statuses_intro'] = 'Each roster status from the API either enrolls the learner, using the roster\'s start and end dates, or unenrolls them, using the "When a learner is unenrolled" setting. A status left as "Leave unchanged" does nothing in Moodle until it is mapped. Changes take effect on the next full sync or reprocess.';
$string['statusaction_none'] = 'Leave unchanged until mapped';
$string['statusaction_enroll'] = 'Enroll';
$string['statusaction_unenroll'] = 'Unenroll';
$string['statusentries'] = '{$a} roster entries';
$string['statusentry'] = '1 roster entry';
$string['statusunmapped'] = 'Not mapped';
$string['statusadd'] = 'Add a status';
$string['statusname'] = 'Status';
$string['statusactionlabel'] = 'Action';
$string['statusadd_help'] = 'Map a status before the API first sends it. Statuses are stored in lower case.';
$string['statusinvalid'] = 'Enter a status of up to 30 characters other than "missing", which this plugin uses for learners who left the roster.';
$string['statusexists'] = 'The status {$a} is already listed.';
$string['statussave'] = 'Save statuses';
$string['statussaved'] = 'The roster statuses were saved.';
$string['statusdelete'] = 'Delete {$a}';
$string['statusdeleted'] = 'The status {$a} was deleted.';
$string['statusdeleteconfirm'] = 'Delete the roster status {$a}? No roster entries use it. If the API sends it again, it will be added back as a new status.';
$string['statusinuse'] = 'The status {$a} is used by roster entries, so it cannot be deleted.';

// These strings are for the course settings.
$string['courseheading'] = 'Courses';
$string['courseheading_desc'] = 'Each section is mapped to a Moodle course with the templated idnumber or, failing that, shortname. If neither exists the course is created. Sections whose templates produce the same shortname share one course.';
$string['createcourses'] = 'Create missing courses';
$string['createcourses_desc'] = 'If off, sections without a matching course are skipped.';
$string['category'] = 'Base category';
$string['category_desc'] = 'New courses go in a category chosen in this order: the section\'s department (a category inside this one whose ID number is the department code, or one directly under this one with the department\'s name), then the category mapped to the course code prefix on the {$a} page, then this category.';
$string['createcategories'] = 'Create department categories';
$string['createcategories_desc'] = 'If a section\'s department has no category yet, create one under the base category with the department\'s name and the code as its ID number. If off, such sections fall back to their prefix mapping.';
$string['movecourses'] = 'Move courses out of the base category';
$string['movecourses_desc'] = 'Move an existing course to its department or prefix category, but only while it is still in the base category. Courses placed anywhere else by hand are never moved.';
$string['shortnametemplate'] = 'Course short name';
$string['fullnametemplate'] = 'Course full name';
$string['idnumbertemplate'] = 'Course ID number';
$string['idnumbertemplate_desc'] = 'Checked first when looking for a course. Placeholders: {id}, {course_code}, {code}, {section_number}, {title}, {status}, {start_date}, {end_date}, {grading_scheme}.';
$string['template_desc'] = 'Placeholders: {id}, {course_code}, {code}, {section_number}, {title}, {status}, {start_date}, {end_date}, {grading_scheme}.';
$string['coursevisible'] = 'New courses visible';
$string['coursevisible_desc'] = 'If off, new courses are hidden from students until faculty show them.';
$string['activestatuses'] = 'Section statuses to enroll';
$string['activestatuses_desc'] = 'Comma-separated. Rosters are only fetched for sections with one of these statuses.';
$string['creategroups'] = 'Create a group per section';
$string['creategroups_desc'] = 'Useful when several sections share a course.';
$string['grouptemplate'] = 'Group name';

// These strings are for the enrollment settings.
$string['enrolheading'] = 'Enrollment';
$string['roleid'] = 'Learner role';
$string['roleid_desc'] = 'Role given to enrolled learners.';
$string['newstatusaction'] = 'New roster statuses';
$string['newstatusaction_desc'] = 'What a roster status the sync has not seen before means until an admin maps it on the {$a} page. Every new status is listed in the emailed report.';
$string['unenrolaction'] = 'When a learner is unenrolled';
$string['unenrolaction_desc'] = 'What happens in Moodle when a roster status is mapped to Unenroll. Enrollment start and end dates from the roster are always applied to active enrollments.';
$string['missingasunenrolled'] = 'Treat learners missing from the roster as unenrolled';
$string['missingasunenrolled_desc'] = 'If a learner previously on a roster no longer appears, apply the unenrol action above. An entirely empty roster is never treated this way.';

// These strings are for the user settings.
$string['userheading'] = 'Users';
$string['mergethreshold'] = 'Same-person match threshold (%)';
$string['mergethreshold_desc'] = 'When a learner\'s Moodle user is already linked to another learner record, the two records are scored out of 100: universal id 30, LSU id 25, student number 15, email 15, first name 8 and last name 7. Ids only count when they match exactly; email and names also count when nearly identical. Fields missing on either side are left out. At or above this score, and with the universal id or LSU id matching exactly, the records are treated as the same person: the existing record takes the new learner id, keeps the old id as its previous id, and stays linked to the user, so each person has one record. Below it, the learner is skipped and reported as an error. Every duplicate is emailed with its score and resolution. 0 turns automatic merging off.';
$string['auth'] = 'Authentication for new users';
$string['auth_desc'] = 'New users get username and email set to the learner\'s email and ID number set to the universal id.';
$string['idnumberfield'] = 'ID number source';
$string['idnumberfield_desc'] = 'The learner field stored in a Moodle user\'s ID number. Matching uses it too: a learner matches the user whose ID number holds this field. Changing it on a site with existing users rewrites their ID numbers on the next full sync if "Align users after each full sync" is on.';
$string['idnumberfield_universal_id'] = 'Universal id';
$string['idnumberfield_student_number'] = 'Student number';
$string['alignusers'] = 'Align users after each full sync';
$string['alignusers_desc'] = 'At the end of every full sync, set each linked Moodle user\'s email and username to the learner\'s email, their first and last name to the learner\'s, and their ID number to the field chosen above. Only fields that differ are written, empty learner values are never copied, and a change that would clash with another user is reported as an error.';
$string['refreshlearners'] = 'Refresh learner details';
$string['refreshlearners_desc'] = 'Update every learner from the API on each run and push changed first name, last name, email (and username, for accounts whose username is their email) and universal id (ID number) to the Moodle user. A full sync takes the details from the learner list, and a reprocess looks each learner up. If off, learners already linked to a Moodle user keep their stored details.';

// These strings are for the notification settings.
$string['notifyheading'] = 'Notifications';
$string['contacts'] = 'Report recipients';
$string['contacts_desc'] = 'Comma-separated usernames emailed the full log after every scheduled full sync, with any duplicate users, skipped user updates, relinked learners and errors listed first. A faculty reprocess emails them only when it has any of those. Empty means all site admins.';

// These strings are for the scheduled task and the status section.
$string['task_fullsync'] = 'OCE enrollment: full sync';
$string['statusheading'] = 'Status';
$string['statusheading_desc'] = '<p>Syncing runs only from the scheduled task {$a} (every 2 hours by default; change the schedule there). It does nothing until this plugin is enabled under Manage enrol plugins and the base URL and token below are filled in. Faculty can reprocess a single course from its Participants page.</p>';
$string['laststatus'] = 'Last full sync: {$a}';
$string['laststatusnever'] = '<p>No full sync has run yet.</p>';

// These strings are for the reprocess page and its event.
$string['eventcoursereprocessed'] = 'OCE enrollment reprocessed';
$string['reprocess'] = 'Reprocess OCE enrollment';
$string['reprocess_desc'] = 'Fetch the current roster for each section above and update enrollments in this course. This can take a minute for large sections.';
$string['reprocessnow'] = 'Reprocess enrollment';
$string['reprocessdone'] = 'Done in {$a->elapsed}s: {$a->enrolled} enrolled or updated, {$a->removed} removed or suspended, {$a->created} new users.';
$string['reprocessduplicates'] = '{$a} duplicate learner(s) could not be resolved and were skipped. Site administrators have been emailed the details and what to do.';
$string['reprocessduplicatesresolved'] = '{$a} duplicate learner(s) were matched to an existing Moodle account automatically. Site administrators have been emailed the details.';
$string['reprocesserrors'] = '{$a} error(s) occurred. Site administrators have been emailed the details.';
$string['nosections'] = 'No OCE sections are mapped to this course.';
$string['section'] = 'Section';
$string['sectiontitle'] = 'Title';
$string['dates'] = 'Dates';
$string['rosteractive'] = 'Enrolled on roster';

// These strings are for errors.
$string['notconfigured'] = 'The OCE enrollment plugin needs a base URL and bearer token.';
$string['apirequestfailed'] = 'Request to {$a->url} failed: {$a->detail}';
$string['apibadlearnerid'] = 'Refusing to look up an invalid learner id: {$a}';
$string['apibadjson'] = 'Invalid JSON from {$a}';
$string['apibadresponse'] = 'Unexpected response: {$a}';
$string['apitoomanypages'] = 'Too many pages following {$a}';
$string['apipaginationloop'] = 'Stopped paging because a "next" link pointed back to a page already fetched: {$a}';
$string['apiforeignnext'] = 'Refusing to follow a "next" link to another scheme, host or port: {$a}';
$string['emptyshortname'] = 'Section {$a}: the short name template produced an empty short name.';

// These strings describe the stored data for the privacy API.
$string['privacy:metadata:enrol_oce_learners'] = 'Learner details received from the OCE web service and the Moodle user they map to.';
$string['privacy:metadata:enrol_oce_learners:learnerid'] = 'The learner\'s id in the OCE system.';
$string['privacy:metadata:enrol_oce_learners:previous_learnerid'] = 'The learner\'s previous id in the OCE system, when it changed.';
$string['privacy:metadata:enrol_oce_learners:userid'] = 'The Moodle user.';
$string['privacy:metadata:enrol_oce_learners:student_number'] = 'Student number.';
$string['privacy:metadata:enrol_oce_learners:universal_id'] = 'Universal id.';
$string['privacy:metadata:enrol_oce_learners:lsu_id'] = 'LSU id.';
$string['privacy:metadata:enrol_oce_learners:email'] = 'Email address.';
$string['privacy:metadata:enrol_oce_learners:first_name'] = 'First name.';
$string['privacy:metadata:enrol_oce_learners:last_name'] = 'Last name.';
$string['privacy:metadata:enrol_oce_enrollments'] = 'Roster entries received from the OCE web service.';
$string['privacy:metadata:enrol_oce_enrollments:sectionid'] = 'The section in the OCE system.';
$string['privacy:metadata:enrol_oce_enrollments:learnerid'] = 'The learner\'s id in the OCE system.';
$string['privacy:metadata:enrol_oce_enrollments:userid'] = 'The Moodle user.';
$string['privacy:metadata:enrol_oce_enrollments:status'] = 'Roster status.';
$string['privacy:metadata:enrol_oce_enrollments:enrollment_start_date'] = 'Enrollment start date.';
$string['privacy:metadata:enrol_oce_enrollments:enrollment_end_date'] = 'Enrollment end date.';
$string['privacy:metadata:oceapi'] = 'Learner ids are sent to the OCE web service to look up learner details.';
$string['privacy:metadata:oceapi:learnerid'] = 'The learner\'s id in the OCE system.';
