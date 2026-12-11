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
 * Tests how a section's course category is chosen, and the prefix mappings.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \enrol_oce\categories
 * @covers     \enrol_oce\prefixes
 * @covers     \enrol_oce\observer
 */
#[\PHPUnit\Framework\Attributes\CoversClass(categories::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(prefixes::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(observer::class)]
final class categories_test extends \advanced_testcase {

    /** @var \core_course_category The base category. */
    private \core_course_category $base;

    /** @var report The report the resolver writes to. */
    private report $report;

    /**
     * Creates a base category and turns category creation on.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $this->base = $this->getDataGenerator()->create_category(['name' => 'OCE']);
        set_config('category', $this->base->id, 'enrol_oce');
        set_config('createcategories', 1, 'enrol_oce');
        $this->report = new report('Test', false);
    }

    /**
     * Returns a resolver that reads the current configuration, as a new run would.
     *
     * @return categories The resolver.
     */
    private function resolver(): categories {
        return new categories(get_config('enrol_oce'), $this->report);
    }

    /**
     * Builds a section record with a course code and an optional department.
     *
     * @param string $coursecode The course code.
     * @param string|null $code The department code.
     * @param string|null $name The department name.
     * @return \stdClass The section record.
     */
    private function rec(string $coursecode, ?string $code = null, ?string $name = null): \stdClass {
        return (object) ['course_code' => $coursecode, 'department_code' => $code, 'department_name' => $name];
    }

    /**
     * Provides course codes and their prefixes.
     *
     * @return array The test cases.
     */
    public static function prefix_provider(): array {
        return [
            'letters then digits' => ['ACCT1001', 'ACCT'],
            'five letters' => ['POFLA1004', 'POFLA'],
            'letter then digit' => ['D1-PREVIEW', 'D'],
            'lower case' => ['xq1006', 'XQ'],
            'leading space' => ['  LAW1005', 'LAW'],
            'starts with a digit' => ['1001ACCT', ''],
            'empty' => ['', ''],
        ];
    }

    /**
     * Checks that a prefix is the letters before the first digit, in upper case.
     *
     * @dataProvider prefix_provider
     * @param string $coursecode The course code.
     * @param string $expected The prefix.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('prefix_provider')]
    public function test_prefix_of(string $coursecode, string $expected): void {
        $this->assertSame($expected, categories::prefix_of($coursecode));
    }

    /**
     * Checks that a department matches a category at any depth inside the base category by its ID number.
     */
    public function test_department_matches_idnumber_inside_base(): void {
        $parent = $this->getDataGenerator()->create_category(['name' => 'Business', 'parent' => $this->base->id]);
        $acct = $this->getDataGenerator()->create_category(['name' => 'Acct', 'idnumber' => 'ACCT', 'parent' => $parent->id]);

        $result = $this->resolver()->resolve($this->rec('ACCT1001', 'ACCT', 'Accounting'));

        $this->assertSame((int) $acct->id, $result->id);
        $this->assertSame(categories::DEPARTMENT, $result->source);
        $this->assertSame(0, $this->report->counts['categoriescreated']);
    }

    /**
     * Checks that a department matches a category directly under the base category by name, ignoring case.
     */
    public function test_department_matches_name_under_base(): void {
        $cat = $this->getDataGenerator()->create_category(['name' => 'ACCOUNTING', 'parent' => $this->base->id]);

        $result = $this->resolver()->resolve($this->rec('ACCT1001', 'ACCT', 'Accounting'));

        $this->assertSame((int) $cat->id, $result->id);
    }

    /**
     * Checks that a missing department category is created once under the base category with the name and code.
     */
    public function test_missing_department_category_is_created_once(): void {
        global $DB;

        $resolver = $this->resolver();
        $first = $resolver->resolve($this->rec('ACCT1001', 'ACCT', 'Accounting'));
        $second = $resolver->resolve($this->rec('ACCT1101', 'ACCT', 'Accounting'));
        $nextrun = $this->resolver()->resolve($this->rec('ACCT1201', 'ACCT', 'Accounting'));

        $cat = $DB->get_record('course_categories', ['id' => $first->id], '*', MUST_EXIST);
        $this->assertSame('Accounting', $cat->name);
        $this->assertSame('ACCT', $cat->idnumber);
        $this->assertEquals($this->base->id, $cat->parent);
        $this->assertSame($first->id, $second->id);
        $this->assertSame($first->id, $nextrun->id);
        $this->assertSame(1, $this->report->counts['categoriescreated']);
    }

    /**
     * Checks that a department with only a code gets a category named after the code.
     */
    public function test_department_with_code_only_uses_the_code_as_name(): void {
        global $DB;

        $result = $this->resolver()->resolve($this->rec('LEAD1005', 'LEAD', null));

        $this->assertSame('LEAD', $DB->get_field('course_categories', 'name', ['id' => $result->id]));
    }

    /**
     * Checks that a category outside the base category is never used, and its ID number is not reused.
     */
    public function test_idnumber_outside_base_is_not_used(): void {
        global $DB;

        $outside = $this->getDataGenerator()->create_category(['name' => 'Old accounting', 'idnumber' => 'ACCT']);

        $result = $this->resolver()->resolve($this->rec('ACCT1001', 'ACCT', 'Accounting'));
        $again = $this->resolver()->resolve($this->rec('ACCT1101', 'ACCT', 'Accounting'));

        $this->assertNotEquals($outside->id, $result->id);
        $this->assertEquals($this->base->id, $DB->get_field('course_categories', 'parent', ['id' => $result->id]));
        $this->assertSame('', $DB->get_field('course_categories', 'idnumber', ['id' => $result->id]));
        $this->assertSame($result->id, $again->id);
        $this->assertCount(1, $this->report->warnings);
    }

    /**
     * Checks that with category creation off, an unmatched department falls back to the prefix and then the base.
     */
    public function test_without_creation_department_falls_back_to_prefix_then_base(): void {
        set_config('createcategories', 0, 'enrol_oce');
        $mapped = $this->getDataGenerator()->create_category(['name' => 'Accounting courses']);
        prefixes::save('acct', (int) $mapped->id);

        $byprefix = $this->resolver()->resolve($this->rec('ACCT1001', 'ACCT', 'Accounting'));
        $bybase = $this->resolver()->resolve($this->rec('BUSN1002', 'BUSN', 'Business Administration'));

        $this->assertSame((int) $mapped->id, $byprefix->id);
        $this->assertSame(categories::PREFIX, $byprefix->source);
        $this->assertSame((int) $this->base->id, $bybase->id);
        $this->assertSame(categories::BASE, $bybase->source);
        $this->assertSame(0, $this->report->counts['categoriescreated']);
    }

    /**
     * Checks that a section without a department uses its prefix mapping, even when the category is outside the base.
     */
    public function test_no_department_uses_prefix_mapping(): void {
        $mapped = $this->getDataGenerator()->create_category(['name' => 'Preview']);
        prefixes::save('D', (int) $mapped->id);

        $result = $this->resolver()->resolve($this->rec('D1-PREVIEW'));

        $this->assertSame((int) $mapped->id, $result->id);
        $this->assertSame(categories::PREFIX, $result->source);
    }

    /**
     * Checks that deleting a mapped category removes its mappings, so those sections use the base category.
     */
    public function test_deleted_mapped_category_falls_back_to_base(): void {
        global $DB;

        $mapped = $this->getDataGenerator()->create_category(['name' => 'Preview']);
        prefixes::save('D', (int) $mapped->id);
        \core_course_category::get($mapped->id, MUST_EXIST, true)->delete_full(false);

        $this->assertFalse($DB->record_exists(prefixes::TABLE, ['prefix' => 'D']));
        $this->assertSame((int) $this->base->id, $this->resolver()->resolve($this->rec('D1-PREVIEW'))->id);
    }

    /**
     * Checks that a missing base category falls back to Moodle's default category.
     */
    public function test_missing_base_category_uses_default(): void {
        set_config('category', 999999, 'enrol_oce');

        $this->assertSame((int) \core_course_category::get_default()->id, $this->resolver()->base());
    }

    /**
     * Checks that mappings are validated, saved in upper case, updated and deleted.
     */
    public function test_prefix_mappings_are_saved_updated_and_deleted(): void {
        global $DB;

        $one = $this->getDataGenerator()->create_category();
        $two = $this->getDataGenerator()->create_category();

        $this->assertTrue(prefixes::valid(prefixes::normalise(' acct ')));
        $this->assertFalse(prefixes::valid('ACCT1'));
        $this->assertFalse(prefixes::valid(''));
        $this->assertFalse(prefixes::valid(str_repeat('A', 21)));

        $id = prefixes::save(' acct ', (int) $one->id);
        $this->assertSame('ACCT', $DB->get_field(prefixes::TABLE, 'prefix', ['id' => $id]));
        $this->assertSame((int) $one->id, prefixes::category_for('acct'));

        prefixes::save('ACCT', (int) $two->id, $id);
        $this->assertSame((int) $two->id, prefixes::category_for('ACCT'));
        $this->assertCount(1, prefixes::all());

        prefixes::delete($id);
        $this->assertSame(0, prefixes::category_for('ACCT'));
    }

    /**
     * Checks that bad mappings are refused.
     */
    public function test_invalid_mapping_is_refused(): void {
        $this->expectException(\coding_exception::class);
        prefixes::save('AC CT', (int) $this->base->id);
    }

    /**
     * Checks that usage counts synced sections per prefix, and how many of them have a department.
     */
    public function test_usage_counts_sections_per_prefix(): void {
        global $DB;

        $rows = [
            ['ACCT1001', 'ACCT', 'Accounting'],
            ['ACCT1101', null, null],
            ['D1-PREVIEW', null, null],
            ['1001', null, null],
        ];
        foreach ($rows as $i => [$coursecode, $code, $name]) {
            $DB->insert_record('enrol_oce_sections', (object) [
                'sectionid' => $i + 1, 'course_code' => $coursecode, 'code' => '001', 'section_number' => '001',
                'title' => 'T', 'status' => 'active', 'department_code' => $code, 'department_name' => $name,
            ]);
        }

        $usage = prefixes::usage();

        $this->assertSame(['ACCT', 'D'], array_keys($usage));
        $this->assertSame(2, $usage['ACCT']->sections);
        $this->assertSame(1, $usage['ACCT']->withdepartment);
        $this->assertSame(1, $usage['D']->sections);
    }
}
