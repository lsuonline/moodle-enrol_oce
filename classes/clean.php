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
 * Cleans and validates every value that comes from the OCE web service.
 *
 * Nothing from the API is trusted. Text loses HTML tags, control characters and direction overrides,
 * has any invalid UTF-8 replaced, and is cut to the length of the column it goes into. Identifiers are
 * never altered: one that does not match the allowed pattern is rejected, because a changed identifier
 * would match the wrong person. Numbers and dates must have the expected form and range, or they are
 * treated as missing.
 *
 * The database layer already keeps API values out of SQL, because every query uses placeholders or
 * Moodle's record methods. These checks keep hostile values out of course names, user records,
 * request URLs, the run log and the emailed report.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class clean {

    /** @var string The characters an identifier may contain, which never include a slash, dot-only path or space. */
    private const ID_PATTERN = '/^[A-Za-z0-9](?:[A-Za-z0-9._-]*[A-Za-z0-9])?$/';

    /** @var string Control characters, plus the Unicode direction overrides, isolates and zero-width marks used to disguise text. */
    private const UNSAFE_CHARS = '/[\x00-\x1F\x7F\x{0080}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u';

    /** @var int The largest whole number accepted for an id, which fits a Moodle int(10) column. */
    public const MAX_ID = 9999999999;

    /** @var int The earliest year accepted in a date. */
    private const MIN_YEAR = 1970;

    /** @var int The latest year accepted in a date. */
    private const MAX_YEAR = 2200;

    /**
     * Cleans a text value for storage and display.
     *
     * A list or object is not a single value, so it becomes an empty string. Tags are removed, unsafe
     * characters become spaces, runs of whitespace become one space, and the result is cut to the
     * column's length.
     *
     * @param mixed $value The value from the API.
     * @param int $len The maximum length in characters.
     * @return string The cleaned text, which may be empty.
     */
    public static function text(mixed $value, int $len): string {
        if (!is_scalar($value)) {
            return '';
        }
        if (is_bool($value)) {
            $value = $value ? '1' : '0';
        }

        $text = mb_scrub((string) $value, 'UTF-8');
        $text = strip_tags($text);
        $text = preg_replace(self::UNSAFE_CHARS, ' ', $text) ?? '';
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';

        return \core_text::substr(trim($text), 0, $len);
    }

    /**
     * Cleans a text value and returns null when it is empty.
     *
     * @param mixed $value The value from the API.
     * @param int $len The maximum length in characters.
     * @return string|null The cleaned text, or null when it is empty.
     */
    public static function text_or_null(mixed $value, int $len): ?string {
        $text = self::text($value, $len);
        return $text === '' ? null : $text;
    }

    /**
     * Validates an identifier, such as a learner UUID or a universal id.
     *
     * An identifier may hold letters, digits, dots, underscores and hyphens, and must start and end with
     * a letter or digit. It is never shortened or changed, because that could match a different person.
     *
     * @param mixed $value The value from the API.
     * @param int $len The maximum length in characters.
     * @return string|null The identifier, an empty string when the value is empty, or null when it is not valid.
     */
    public static function id(mixed $value, int $len): ?string {
        if ($value === null) {
            return '';
        }
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            return null;
        }

        $id = trim($value);
        if ($id === '') {
            return '';
        }
        if (strlen($id) > $len || !preg_match(self::ID_PATTERN, $id)) {
            return null;
        }

        return $id;
    }

    /**
     * Validates a positive whole-number id, such as a section id.
     *
     * @param mixed $value The value from the API.
     * @return int|null The id, or null when the value is not a positive whole number in range.
     */
    public static function positive_int(mixed $value): ?int {
        if (is_int($value)) {
            return ($value > 0 && $value <= self::MAX_ID) ? $value : null;
        }
        if (is_string($value) && preg_match('/^[1-9]\d{0,9}$/', trim($value))) {
            $int = (int) trim($value);
            return $int <= self::MAX_ID ? $int : null;
        }

        return null;
    }

    /**
     * Validates a whole number within a range, such as a number of days.
     *
     * @param mixed $value The value from the API.
     * @param int $min The smallest accepted value.
     * @param int $max The largest accepted value.
     * @return int|null The number, or null when it is missing, not a whole number, or out of range.
     */
    public static function int_in_range(mixed $value, int $min, int $max): ?int {
        if (is_string($value) && preg_match('/^-?\d{1,10}$/', trim($value))) {
            $value = (int) trim($value);
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            return null;
        }

        return $value;
    }

    /**
     * Extracts a real calendar date in the form YYYY-MM-DD.
     *
     * A date and time such as "2026-09-01T00:00:00Z" gives its date. A day that does not exist, such as
     * 2026-02-30, or a year outside 1970 to 2200 is rejected.
     *
     * @param mixed $value The value from the API.
     * @return string|null The date, or null when the value is not a valid date.
     */
    public static function date(mixed $value): ?string {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:$|[T ])/', trim($value), $m)) {
            return null;
        }
        if (!self::valid_ymd((int) $m[1], (int) $m[2], (int) $m[3])) {
            return null;
        }

        return "$m[1]-$m[2]-$m[3]";
    }

    /**
     * Converts an ISO 8601 date and time into a Unix timestamp.
     *
     * Only the ISO 8601 form is accepted, so words such as "tomorrow" or "+1 year", which PHP would
     * otherwise read relative to now, are rejected. A value without its own offset is read in the
     * server timezone.
     *
     * @param mixed $value The value from the API, such as "2026-10-13T19:43:02.506595Z".
     * @return int|null The timestamp, or null when the value is empty or not a valid date and time.
     */
    public static function datetime(mixed $value): ?int {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        $pattern = '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,9})?)?)?(?:Z|[+-]\d{2}:?\d{2})?$/i';
        if (!preg_match($pattern, $value, $m)) {
            return null;
        }
        if (!self::valid_ymd((int) $m[1], (int) $m[2], (int) $m[3])) {
            return null;
        }
        if ((int) ($m[4] ?? 0) > 23 || (int) ($m[5] ?? 0) > 59 || (int) ($m[6] ?? 0) > 59) {
            return null;
        }

        try {
            $dt = new \DateTimeImmutable($value, \core_date::get_server_timezone_object());
        } catch (\Exception $e) {
            return null;
        }

        return $dt->getTimestamp();
    }

    /**
     * Checks whether an email address is valid and fits Moodle's user email column.
     *
     * @param string $email The email address.
     * @return bool True when the address can be stored on a Moodle user.
     */
    public static function valid_email(string $email): bool {
        return $email !== '' && \core_text::strlen($email) <= 100 && !preg_match('/\s/', $email) && validate_email($email);
    }

    /**
     * Makes one line of the run log safe, so a value cannot start a new line or hide text.
     *
     * Leading spaces are kept, because the log uses them for indentation.
     *
     * @param string $line The line.
     * @return string The cleaned line.
     */
    public static function log_line(string $line): string {
        $line = mb_scrub($line, 'UTF-8');
        return rtrim(preg_replace(self::UNSAFE_CHARS, ' ', $line) ?? '');
    }

    /**
     * Checks that a year, month and day form a real date in the accepted range.
     *
     * @param int $year The year.
     * @param int $month The month.
     * @param int $day The day.
     * @return bool True when the date is valid.
     */
    private static function valid_ymd(int $year, int $month, int $day): bool {
        return $year >= self::MIN_YEAR && $year <= self::MAX_YEAR && checkdate($month, $day, $year);
    }
}
