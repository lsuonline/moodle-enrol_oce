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
 * Tests the scoring that decides whether two learner records describe the same person.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \enrol_oce\matcher
 */
#[\PHPUnit\Framework\Attributes\CoversClass(matcher::class)]
final class matcher_test extends \basic_testcase {

    /**
     * Builds a learner record.
     *
     * @param array $values The values that differ from the default learner.
     * @return \stdClass The learner record.
     */
    private function learner(array $values = []): \stdClass {
        return (object) ($values + [
            'universal_id' => 'WD3-PREVIEW',
            'lsu_id' => '89-PREVIEW',
            'student_number' => 'X-PREVIEW-1',
            'email' => 'moodle.preview@example.com',
            'first_name' => 'Preview',
            'last_name' => 'Learner',
        ]);
    }

    /**
     * Checks that identical records score 100 and count as the same person.
     */
    public function test_identical_records(): void {
        $result = matcher::compare($this->learner(), $this->learner());

        $this->assertSame(100, $result->score);
        $this->assertTrue($result->strong);
        $this->assertTrue(matcher::is_same_person($result, 80));
    }

    /**
     * Checks the case from the live site: a record whose id, student number and email each lost their last character.
     */
    public function test_truncated_record_scores_84_and_merges_at_80(): void {
        $old = $this->learner(['student_number' => 'X-PREVIEW-', 'email' => 'moodle.preview@example.co']);

        $result = matcher::compare($this->learner(), $old);

        $this->assertSame(84, $result->score);
        $this->assertSame('different', $result->fields['student_number']);
        $this->assertSame('similar (96%)', $result->fields['email']);
        $this->assertTrue(matcher::is_same_person($result, 80));
        $this->assertFalse(matcher::is_same_person($result, 90));
    }

    /**
     * Checks that ids differing by one character earn nothing, because they usually belong to different people.
     */
    public function test_ids_only_count_when_exact(): void {
        $result = matcher::compare($this->learner(), $this->learner(['lsu_id' => '89-PREVIEX']));

        $this->assertSame('different', $result->fields['lsu_id']);
        $this->assertSame(75, $result->score);
    }

    /**
     * Checks that matching names and email without an exact universal id or LSU id is never the same person.
     */
    public function test_no_exact_strong_id_is_never_the_same_person(): void {
        $other = $this->learner(['universal_id' => '', 'lsu_id' => '', 'student_number' => '']);

        $result = matcher::compare($this->learner(), $other);

        $this->assertSame(100, $result->score);
        $this->assertFalse($result->strong);
        $this->assertFalse(matcher::is_same_person($result, 80));
    }

    /**
     * Checks that a field missing on one side is left out of the score instead of counting against it.
     */
    public function test_missing_fields_are_left_out(): void {
        $result = matcher::compare($this->learner(), $this->learner(['student_number' => '']));

        $this->assertSame('missing', $result->fields['student_number']);
        $this->assertSame(100, $result->score);
    }

    /**
     * Checks that a threshold of 0 turns automatic merging off.
     */
    public function test_zero_threshold_never_merges(): void {
        $this->assertFalse(matcher::is_same_person(matcher::compare($this->learner(), $this->learner()), 0));
    }

    /**
     * Checks that a Moodle user can be compared with a learner on the fields a user has.
     */
    public function test_compare_with_moodle_user(): void {
        $user = (object) ['idnumber' => 'WD3-PREVIEW', 'email' => 'Moodle.Preview@example.com',
            'firstname' => 'Preview', 'lastname' => 'Learner'];

        $result = matcher::compare($this->learner(), matcher::from_user($user));

        $this->assertSame('missing', $result->fields['lsu_id']);
        $this->assertSame('same', $result->fields['email']);
        $this->assertSame(100, $result->score);
    }
}
