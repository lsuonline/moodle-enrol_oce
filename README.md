# OCE Enrollment (enrol_oce)

Moodle enrollment plugin for the LSU Online & Continuing Education Moodle web service.
It creates courses from sections, creates or matches users from learners, enrolls
them with the roster's start and end dates, and keeps the API data as metadata.

- Moodle 4.5 – 5.3
- PHP 8.3 – 8.5

## Install

Everything is done in the browser; nothing needs the command line.

1. Copy this folder to `enrol/oce` (Moodle 5.1+: `public/enrol/oce`).
2. Visit Site administration > Notifications to install it.
3. Enable **OCE enrollment** in Site administration > Plugins > Enrolments >
   Manage enrol plugins.
4. Fill in the base URL and bearer token in the plugin's settings.

Syncing runs only from the scheduled task **OCE enrollment: full sync**
(enabled, every 2 hours at :17; change it under Site administration > Server >
Scheduled tasks). Until the plugin is enabled and has a base URL and token, the
task does nothing. The settings page shows when the last full sync ran and its
summary. There is no web page or CLI script that runs a sync; the only other
way in is the faculty **Reprocess** button for a single course.

## Endpoints

All paths are relative to the base URL and editable in settings.

| Setting | Default | Notes |
| --- | --- | --- |
| Sections | `sections/` | Paginated (`next`) list of sections |
| Roster | `sections/{sectionid}/roster/` | Paginated list; each entry's `id` is the learner id |
| Learner | `learners/{learnerid}/` | One learner |
| Learner list | `learners/` | Paginated list of every learner, read once per full sync |

Every request sends `Authorization: Bearer <token>`. `next` links are followed
whether absolute or relative, but never to a host other than the base URL's.
Requests go through Moodle's HTTP client, so the site's proxy settings and
blocked hosts apply, and connections are reused between requests.
Network errors, HTTP 429 and 5xx are retried twice.

## How a run works

1. **Sections** are stored in `enrol_oce_sections`, one typed column per value
   (including `grading_scheme` and each due date rule field), so they can be
   reported on directly. Only sections whose status is in *Section statuses to
   enroll* (default `active`) go further.
2. **Course mapping**: an existing mapping, else a course with the templated
   ID number (default `oce-{id}`), else the templated short name (default
   `{course_code}-{section_number}`), else a new course with the section's
   start/end dates, in the category chosen as described under
   [Course categories](#course-categories). Templates that give several
   sections the same short name put them in one course; turn on
   *Create a group per section* to keep them apart.
3. **Learners and rosters are fetched up front.** A full sync reads the whole
   learner list once, then fetches every roster, *Parallel roster requests*
   (default 5) at a time. A roster that fails to fetch only affects its own
   section. Each entry is stored in `enrol_oce_enrollments`.
4. **Learners** take their details from the learner list. A learner is looked
   up on their own only when they are new and missing from the list, or during
   a course reprocess. A known learner missing from the list keeps their stored
   details, with a warning. If the list can't be fetched, the run looks each
   learner up instead. With *Refresh learner details* on (default), the details
   update the learner and their Moodle user; with it off, a learner already
   linked to a live user keeps their stored details. The Moodle user is chosen
   in this order:
   1. `universal_id` changed since last run **and** username and email both
      match one user: that user (the id was corrected);
   2. exactly one user with `idnumber = universal_id` (or `student_number`, if
      *ID number source* says so; it applies to every step here): that user, even if
      email/username point elsewhere;
   3. the user the learner is already linked to;
   4. exactly one user with `username = email` or `email = email`
      (case-insensitive);
   5. no match: a user is created (username and email = email, idnumber =
      universal_id, auth from settings). A user is never created when one
      already matches.

   A user matches a learner **exactly** when its idnumber is the universal id
   and its username and email are the learner's email.

   **Duplicates** are always emailed, each with its resolution:
   - Several users hold the universal id: if exactly one matches exactly, the
     learner is linked to it (resolved); otherwise the learner is skipped.
   - Several users match the email: the learner is skipped. Each user's match
     score is listed.
   - The chosen user is already linked to another learner record: the two are
     treated as one person if the user matches the learner exactly, or if the
     two learner records score at or above the *Same-person match threshold*
     (default 80%) with the universal id or LSU id matching exactly. The
     existing record is then updated in place: it takes the new learner id,
     keeps the old one in `previous_learnerid`, and its roster rows move to the
     new id, so each person has one record (resolved). Otherwise the learner
     is skipped. A roster that still lists the old id resolves to the same
     record.

   The score weighs universal id 30, LSU id 25, student number 15, email 15,
   first name 8 and last name 7. Ids only count when exact; email and names
   also count when nearly identical. Fields missing on either side are left
   out. An unresolved duplicate counts as an error, and its email says what to
   do. If a learner moves to a different user, the old user gets the unenrol
   action for that learner's sections and the move is emailed.
5. **User updates**: a learner linked to a user for the first time brings the
   user's names, email and username in line with the learner, and fills an
   empty idnumber (an existing different idnumber is kept and emailed). After
   that, first name, last name, email and universal id (idnumber) that changed
   in the API since the last run are pushed to the user. Username
   follows email only for accounts whose username currently equals their
   email. A change is skipped (and emailed every run until resolved) if the new
   email, username or idnumber belongs to another user; the old value stays in
   metadata so it is retried.
6. **Enrollment** per user per course, using what each roster status is
   mapped to (see [Roster statuses](#roster-statuses)):
   - a status mapped to *Enroll* on any of the course's sections: active, with
     `timestart` = earliest `enrollment_start_date` (00:00) and `timeend` =
     latest `enrollment_end_date` (23:59:59), server timezone; no end date = no
     end;
   - otherwise *Unenroll*: the configured action (suspend, suspend and
     remove roles, unenrol, or keep);
   - an unmapped status changes nothing in Moodle for that entry;
   - optional: learners who vanish from a roster are treated as unenrolled.
     An entirely empty roster is never treated this way.
   Each roster row records what happened in `moodlestatus` (`unmapped` for an
   unmapped status).
7. **Aligning users** (full sync only, *Align users after each full sync*, on
   by default): every Moodle user linked to a learner gets the learner's
   email as both email and username, the learner's first and last name, and
   the field chosen by *ID number source* as ID number. Only fields that
   differ are written, through Moodle's user API, and an empty learner value
   never blanks a field. A change that would clash with another user (a taken
   username, ID number, or email when the site doesn't allow shared emails) is
   skipped and reported as an error. The user's other changes still go ahead.
   A user linked to more than one learner is reported and left alone.
8. After every scheduled full sync, the report recipients (or all site admins)
   get one email: a summary, then any duplicates, skipped updates, moved
   learners and errors, then the full run log. A faculty reprocess sends the
   same email only when it had any of those problems.

## Untrusted input

Nothing from the web service is trusted. Every query uses placeholders or Moodle's
record methods, so API values never become SQL. On top of that, `classes/clean.php`
checks every value before it is stored or used:

- Text (titles, codes, names, emails) loses HTML tags, control characters and
  Unicode direction overrides, and is cut to its column's length. Names are cut to
  Moodle's 100 characters.
- Identifiers (learner ids, universal id, LSU id, student number) must be letters,
  digits, `.`, `_` and `-`. They are never altered. A roster entry with a bad learner
  id is skipped, and a learner with a bad identifier is rejected (or keeps its
  stored details), with an error in the report.
- Section ids must be positive whole numbers, day counts must be 0 to 36500, dates
  must be real calendar dates, and timestamps must be ISO 8601. Words such as
  `tomorrow` are not accepted.
- A learner id is checked again before it goes into a request URL. Responses must
  be JSON objects or lists of objects, nested at most 32 levels, and at most 50 MB.
- Log lines can't contain line breaks, so a value can't forge a line in the log.
  The emailed report's HTML part is escaped, because Moodle's own conversion
  doesn't escape.

## Course categories

A new course goes in the first of these that applies:

1. **The section's department.** If a category inside the *Base category* has
   the department code as its ID number (at any depth), it's used. Otherwise, a
   category directly under the base category with the department's name is
   used (case doesn't matter). If neither exists and *Create department
   categories* is on (the default), one is created under the base category,
   with the department name and the code as its ID number. A category outside
   the base category is never used. If one of those already has the code as
   its ID number, the new category gets no ID number and is found by name
   later, and the run log carries a warning.
2. **The course code prefix mapping.** The prefix is the letters before the
   first digit (`ACCT` in `ACCT1001`, `D` in `D1-PREVIEW`). Site admins map
   prefixes to any category under *Site administration > Plugins > Enrolments
   > OCE enrollment > Course code prefix categories*. The page lists prefixes
   seen in synced sections that aren't mapped yet, each with a *Map* link.
3. **The base category.**

With *Move courses out of the base category* on (the default), an existing
course is moved to its department or prefix category, but only while it's
still in the base category. A course an admin has put anywhere else stays put.
Deleting a category removes the prefix mappings that point at it.

## Roster statuses

Each roster status maps to *Enroll* or *Unenroll*. Site admins change the
mappings under *Site administration > Plugins > Enrolments > OCE enrollment >
Roster statuses*. Changes apply on the next full sync or reprocess.

| Status | Default |
| --- | --- |
| `enrolled`, `completed` | Enroll |
| `unenrolled`, `suspended`, `dropped`, `no_show`, `waitlisted` | Unenroll |

A status the sync hasn't seen before is added to the list instead of failing.
It gets the *New roster statuses* setting, which by default leaves it unmapped,
so it changes nothing in Moodle until an admin maps it. New and unmapped
statuses get their own *ROSTER STATUSES TO REVIEW* section in the emailed
report, and that also makes a reprocess send its email. The page shows how many
roster entries use each status, and a status no entry uses can be deleted. You
can also add a status before the API first sends it. `missing` is reserved for
learners who left the roster, and an empty status is reported as an error.

## Speed

Nearly all of a full sync's time is waiting on the API, so the sync makes as
few requests as it can and runs roster requests in parallel. In a test with
150 ms per request and 1,500 sections, 1,900 learners and 6,000 enrollments, a
full sync with nothing to change took about 40 seconds at 10 parallel roster
requests and 28 seconds at 20. The run log shows how long the learner list and
the rosters took. If the API starts answering with HTTP 429, lower *Parallel
roster requests*.

## Faculty reprocess

Users with `enrol/oce:reprocess` (editing teachers and managers by default) see
**Reprocess OCE enrollment** under the course's Participants menu, and a reprocess
icon on the plugin's row under Enrolment methods, when the course has sections
mapped to it. The page lists the sections; the button
pulls fresh rosters for just that course and shows the log and a summary.

## Tables

| Table | Key | Holds |
| --- | --- | --- |
| `enrol_oce_sections` | `sectionid` | Section fields, `department_code`, `department_name`, due date rule fields, `courseid`, `groupid` |
| `enrol_oce_learners` | `learnerid` | Learner fields, `userid`, `matchstatus` |
| `enrol_oce_enrollments` | `sectionid, learnerid` | Roster status and dates, `userid`, `courseid`, `moodlestatus` |
| `enrol_oce_prefixes` | `prefix` | Course code prefix and the `categoryid` it maps to |
| `enrol_oce_statuses` | `status` | Roster status and its `action` (`enroll`, `unenroll`, or null when unmapped) |

Dates come from the API (`start_date`, `end_date`, `enrollment_start_date`,
`enrollment_end_date`) are kept as `YYYY-MM-DD` text, the enrolment window
is also kept as Moodle timestamps (`timestart`, `timeend`), and API date-times
 (`due_fixed_date`, `due_rule_updated_at`, `api_updated_at`) are Unix timestamps.

Deleting a Moodle course clears its section mappings and roster rows; deleting a
Moodle user removes their learner and roster rows. Each faculty reprocess is
logged as the **OCE enrollment reprocessed** event.

## Tests

PHPUnit tests are in `tests/` (`api_test.php` and `sync_test.php`) and run
against a fake API, so they need no network access or token.
