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

defined('MOODLE_INTERNAL') || die();

/**
 * Scores how likely it is that two learner records describe the same person.
 *
 * Each field has a weight, and the weights add up to 100. Identifiers only score on an exact match,
 * because student numbers or ids that differ by one character usually belong to different people.
 * Email addresses and names also score when they are nearly identical, in proportion to how similar
 * they are. A field that is empty on either side is left out, and the score is the share of the
 * remaining weight that was earned. Two records are only treated as the same person when the score
 * reaches the configured threshold and the universal id or the LSU id matches exactly.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class matcher {

    /** @var array<string,int> The weight of each learner field, which add up to 100. */
    public const WEIGHTS = [
        'universal_id' => 30,
        'lsu_id' => 25,
        'student_number' => 15,
        'email' => 15,
        'first_name' => 8,
        'last_name' => 7,
    ];

    /** @var string[] The fields that only score on an exact match. */
    private const EXACT_ONLY = ['universal_id', 'lsu_id', 'student_number'];

    /** @var string[] The fields of which at least one must match exactly before two records count as one person. */
    private const STRONG = ['universal_id', 'lsu_id'];

    /** @var float The similarity below which a near match earns nothing. */
    private const MIN_SIMILARITY = 0.85;

    /**
     * Compares two records and returns the score and how each field compared.
     *
     * Both records use the learner field names. Missing fields count as empty.
     *
     * @param \stdClass $a The first record.
     * @param \stdClass $b The second record.
     * @return \stdClass The result, with score (0 to 100), strong (true when an id in self::STRONG matches exactly)
     *                   and fields (each field's outcome: same, similar, different or missing).
     */
    public static function compare(\stdClass $a, \stdClass $b): \stdClass {
        $earned = 0.0;
        $possible = 0;
        $strong = false;
        $fields = [];

        foreach (self::WEIGHTS as $field => $weight) {
            $x = self::normalize($a->$field ?? '');
            $y = self::normalize($b->$field ?? '');

            // Leave out a field that one side does not have.
            if ($x === '' || $y === '') {
                $fields[$field] = 'missing';
                continue;
            }
            $possible += $weight;

            if ($x === $y) {
                $earned += $weight;
                $fields[$field] = 'same';
                $strong = $strong || in_array($field, self::STRONG, true);
                continue;
            }

            // Give partial credit for a near match, except on identifiers.
            $similarity = in_array($field, self::EXACT_ONLY, true) ? 0.0 : self::similarity($x, $y);
            if ($similarity >= self::MIN_SIMILARITY) {
                $earned += $weight * $similarity;
                $fields[$field] = 'similar (' . round($similarity * 100) . '%)';
            } else {
                $fields[$field] = 'different';
            }
        }

        return (object) [
            'score' => $possible ? (int) floor($earned / $possible * 100) : 0,
            'strong' => $strong,
            'fields' => $fields,
        ];
    }

    /**
     * Checks whether a comparison is strong enough to treat the two records as one person.
     *
     * @param \stdClass $result The result of compare().
     * @param int $threshold The threshold from 1 to 100, where 0 turns automatic matching off.
     * @return bool True when the records should be treated as the same person.
     */
    public static function is_same_person(\stdClass $result, int $threshold): bool {
        return $threshold > 0 && $result->strong && $result->score >= $threshold;
    }

    /**
     * Describes a comparison in one line for the report.
     *
     * @param \stdClass $result The result of compare().
     * @return string The description, such as "84% (universal_id same, lsu_id same, student_number different, ...)".
     */
    public static function describe(\stdClass $result): string {
        $parts = [];
        foreach ($result->fields as $field => $outcome) {
            $parts[] = "$field $outcome";
        }
        return "{$result->score}% (" . implode(', ', $parts) . ')';
    }

    /**
     * Builds a learner-shaped record from a Moodle user, so it can be compared with a learner.
     *
     * The user's ID number stands for the learner field the idnumberfield setting chooses. The other
     * identifiers are not on a Moodle user, so they are left out of the comparison.
     *
     * @param \stdClass $user The user, with idnumber, email, firstname and lastname.
     * @param string $idfield The learner field the user's ID number holds, which is universal_id or student_number.
     * @return \stdClass The learner-shaped record.
     */
    public static function from_user(\stdClass $user, string $idfield = 'universal_id'): \stdClass {
        return (object) [
            $idfield => $user->idnumber ?? '',
            'email' => $user->email ?? '',
            'first_name' => $user->firstname ?? '',
            'last_name' => $user->lastname ?? '',
        ];
    }

    /**
     * Returns how similar two strings are, from 0 for nothing in common to 1 for identical.
     *
     * @param string $a The first string.
     * @param string $b The second string.
     * @return float The similarity.
     */
    public static function similarity(string $a, string $b): float {
        $longest = max(\core_text::strlen($a), \core_text::strlen($b));
        if ($longest === 0) {
            return 1.0;
        }
        return 1 - levenshtein($a, $b) / $longest;
    }

    /**
     * Trims and lowercases a value for comparison.
     *
     * @param mixed $value The value.
     * @return string The normalized value.
     */
    private static function normalize(mixed $value): string {
        return is_scalar($value) ? \core_text::strtolower(trim((string) $value)) : '';
    }
}
