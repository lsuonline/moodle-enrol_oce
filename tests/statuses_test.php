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
 * Tests the roster status mappings.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \enrol_oce\statuses
 */
#[\PHPUnit\Framework\Attributes\CoversClass(statuses::class)]
final class statuses_test extends \advanced_testcase {

    /**
     * Checks that installing the plugin stores the default statuses and what they mean.
     */
    public function test_install_stores_the_defaults(): void {
        $this->resetAfterTest();

        $this->assertSame([
            'completed' => 'enroll',
            'dropped' => 'unenroll',
            'enrolled' => 'enroll',
            'no_show' => 'unenroll',
            'suspended' => 'unenroll',
            'unenrolled' => 'unenroll',
            'waitlisted' => 'unenroll',
        ], array_column(statuses::all(), 'action', 'status'));
    }

    /**
     * Checks that seeding again keeps an admin's change and puts back a deleted default.
     */
    public function test_seed_keeps_admin_changes(): void {
        global $DB;

        $this->resetAfterTest();
        $id = (int) $DB->get_field(statuses::TABLE, 'id', ['status' => 'waitlisted']);
        statuses::set_action($id, statuses::ENROLL);
        $DB->delete_records(statuses::TABLE, ['status' => 'no_show']);

        statuses::seed();

        $actions = statuses::actions();
        $this->assertSame(statuses::ENROLL, $actions['waitlisted']);
        $this->assertSame(statuses::UNENROLL, $actions['no_show']);
        $this->assertCount(7, $actions);
    }

    /**
     * Checks that a status is added once, and that a second add returns the stored action.
     */
    public function test_add_is_idempotent(): void {
        $this->resetAfterTest();

        $this->assertSame('', statuses::add('deferred'));
        $this->assertSame('', statuses::add('deferred', statuses::ENROLL));
        $this->assertSame('', statuses::actions()['deferred']);
        $this->assertSame(statuses::UNENROLL, statuses::add('waitlisted', statuses::ENROLL));
    }

    /**
     * Checks which statuses and actions are accepted.
     */
    public function test_validation(): void {
        $this->assertSame('no_show', statuses::normalise('  NO_SHOW '));
        $this->assertSame('withdrawn', statuses::normalise("<b>Withdrawn</b>"));
        $this->assertTrue(statuses::valid('withdrawn'));
        $this->assertFalse(statuses::valid(''));
        $this->assertFalse(statuses::valid('missing'));
        $this->assertTrue(statuses::valid_action(''));
        $this->assertTrue(statuses::valid_action('enroll'));
        $this->assertFalse(statuses::valid_action('delete'));
    }

    /**
     * Checks that an invalid action is refused.
     */
    public function test_invalid_action_is_refused(): void {
        $this->resetAfterTest();

        $this->expectException(\coding_exception::class);
        statuses::add('deferred', 'maybe');
    }

    /**
     * Checks that all() counts roster rows per status and that only unused statuses can be deleted.
     */
    public function test_counts_and_delete(): void {
        global $DB;

        $this->resetAfterTest();
        statuses::add('deferred');
        foreach (['l1', 'l2'] as $learnerid) {
            $DB->insert_record('enrol_oce_enrollments', (object) [
                'sectionid' => 79, 'learnerid' => $learnerid, 'status' => 'waitlisted', 'userid' => 0, 'courseid' => 0,
                'timestart' => 0, 'timeend' => 0, 'moodlestatus' => '', 'timeprocessed' => 0,
                'timecreated' => 0, 'timemodified' => 0,
            ]);
        }

        $all = array_column(statuses::all(), null, 'status');
        $this->assertEquals(2, $all['waitlisted']->entries);
        $this->assertEquals(0, $all['deferred']->entries);
        $this->assertNull($all['deferred']->action);

        $this->assertFalse(statuses::delete((int) $all['waitlisted']->id));
        $this->assertTrue(statuses::delete((int) $all['deferred']->id));
        $this->assertArrayNotHasKey('deferred', statuses::actions());
    }
}
