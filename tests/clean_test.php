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
 * Tests the cleaning and validation of values from the OCE web service.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \enrol_oce\clean
 */
#[\PHPUnit\Framework\Attributes\CoversClass(clean::class)]
final class clean_test extends \basic_testcase {

    /**
     * Provides text values and their cleaned form.
     *
     * @return array The test cases.
     */
    public static function text_provider(): array {
        return [
            'plain text' => ['D1 preview course', 255, 'D1 preview course'],
            'script tag' => ['<script>alert(1)</script>Intro', 255, 'alert(1)Intro'],
            'markup in a name' => ['<b onmouseover="x()">Ann</b>', 255, 'Ann'],
            'line breaks' => ["Line one\r\nERROR: forged", 255, 'Line one ERROR: forged'],
            'null byte and tab' => ["a\0b\tc", 255, 'ab c'],
            'direction override' => ["admin\u{202E}fdp.exe", 255, 'admin fdp.exe'],
            'zero width space' => ["Ro\u{200B}bert", 255, 'Ro bert'],
            'invalid UTF-8' => ["Caf\xC3 au lait", 255, 'Caf? au lait'],
            'SQL stays plain text' => ["Robert'); DROP TABLE mdl_user;--", 255, "Robert'); DROP TABLE mdl_user;--"],
            'cut to length' => ['Ünïcödé name', 3, 'Ünï'],
            'list' => [['a', 'b'], 255, ''],
            'object' => [(object) ['a' => 1], 255, ''],
            'number' => [42, 255, '42'],
            'true' => [true, 255, '1'],
            'null' => [null, 255, ''],
        ];
    }

    /**
     * Checks that text loses tags and unsafe characters and fits its column.
     *
     * @dataProvider text_provider
     * @param mixed $value The value from the API.
     * @param int $len The maximum length.
     * @param string $expected The cleaned text.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('text_provider')]
    public function test_text(mixed $value, int $len, string $expected): void {
        $this->assertSame($expected, clean::text($value, $len));
    }

    /**
     * Provides identifiers and whether each is accepted.
     *
     * @return array The test cases, with the expected result or null when the value is rejected.
     */
    public static function id_provider(): array {
        return [
            'uuid' => ['b7651859-4f14-410e-9a62-2a95501155b5', 'b7651859-4f14-410e-9a62-2a95501155b5'],
            'universal id' => ['WD3-PREVIEW', 'WD3-PREVIEW'],
            'single character' => ['L', 'L'],
            'surrounding spaces are trimmed' => ['  89-1 ', '89-1'],
            'integer' => [12345, '12345'],
            'empty' => ['', ''],
            'null' => [null, ''],
            'path traversal' => ['../../admin', null],
            'slash' => ['abc/def', null],
            'encoded slash' => ['abc%2Fdef', null],
            'query string' => ['abc?x=1', null],
            'inner space' => ['abc def', null],
            'line break' => ["abc\ndef", null],
            'SQL' => ["1' OR '1'='1", null],
            'markup' => ['<b>x</b>', null],
            'leading hyphen' => ['-abc', null],
            'trailing dot' => ['abc.', null],
            'too long' => [str_repeat('a', 65), null],
            'float' => [1.5, null],
            'list' => [['abc'], null],
        ];
    }

    /**
     * Checks that identifiers are accepted unchanged or rejected, and never altered.
     *
     * @dataProvider id_provider
     * @param mixed $value The value from the API.
     * @param string|null $expected The accepted identifier, or null when it is rejected.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('id_provider')]
    public function test_id(mixed $value, ?string $expected): void {
        $this->assertSame($expected, clean::id($value, 64));
    }

    /**
     * Checks that only positive whole numbers in range are accepted as ids.
     */
    public function test_positive_int(): void {
        $this->assertSame(79, clean::positive_int(79));
        $this->assertSame(79, clean::positive_int('79'));
        $this->assertSame(clean::MAX_ID, clean::positive_int((string) clean::MAX_ID));
        foreach ([0, -1, '0', '-1', '079', '1e3', '79abc', '79 OR 1=1', 1.5, '1.5', clean::MAX_ID + 1, '99999999999', null, [79]] as $bad) {
            $this->assertNull(clean::positive_int($bad), var_export($bad, true));
        }
    }

    /**
     * Checks that a whole number must be within its range.
     */
    public function test_int_in_range(): void {
        $this->assertSame(90, clean::int_in_range(90, 0, 36500));
        $this->assertSame(3, clean::int_in_range('3', 0, 36500));
        $this->assertSame(0, clean::int_in_range(0, 0, 36500));
        foreach ([-1, 36501, '99999999999', '3 days', 3.5, true, null] as $bad) {
            $this->assertNull(clean::int_in_range($bad, 0, 36500), var_export($bad, true));
        }
    }

    /**
     * Checks that only real calendar dates are accepted.
     */
    public function test_date(): void {
        $this->assertSame('2026-09-01', clean::date('2026-09-01'));
        $this->assertSame('2026-09-01', clean::date('2026-09-01T05:00:00Z'));
        $this->assertSame('2028-02-29', clean::date('2028-02-29'));
        foreach (['2026-02-30', '2026-13-01', '1900-01-01', '9999-01-01', '2026-09-01x', 'tomorrow', '', null, 20260901] as $bad) {
            $this->assertNull(clean::date($bad), var_export($bad, true));
        }
    }

    /**
     * Checks that only ISO 8601 dates and times are accepted, so relative words cannot set a time.
     */
    public function test_datetime(): void {
        $this->assertSame(1791920582, clean::datetime('2026-10-13T19:43:02.506595Z'));
        $this->assertSame(1791920582, clean::datetime('2026-10-13T14:43:02-05:00'));
        $this->assertNotNull(clean::datetime('2026-10-13'));
        foreach (['tomorrow', '+1 year', 'now', '2026-10-13T25:00:00Z', '2026-02-30T00:00:00Z', '@1791920582', '', null] as $bad) {
            $this->assertNull(clean::datetime($bad), var_export($bad, true));
        }
    }

    /**
     * Checks that an email must be valid, have no whitespace and fit Moodle's email column.
     */
    public function test_valid_email(): void {
        $this->assertTrue(clean::valid_email('moodle.preview@example.com'));
        $this->assertFalse(clean::valid_email(''));
        $this->assertFalse(clean::valid_email('not an email'));
        $this->assertFalse(clean::valid_email("a@example.com\nBcc: x@example.com"));
        $this->assertFalse(clean::valid_email(str_repeat('a', 90) . '@example.com'));
    }

    /**
     * Checks that a log line cannot be split into a forged second line, and keeps its indentation.
     */
    public function test_log_line(): void {
        $this->assertSame('  Learner x ERROR: forged', clean::log_line("  Learner x\nERROR: forged"));
        $this->assertSame('  Section 79: 1 roster entry.', clean::log_line('  Section 79: 1 roster entry.'));
    }
}
