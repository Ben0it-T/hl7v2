<?php
declare(strict_types=1);

namespace HL7v2\Validation\Value;

use HL7v2\Profile\Definition\TableDefinition;

/**
 * Membership of a value in an HL7 table: the value is one of its codes,
 * compared as written (codes are case-sensitive: "f" is not the code "F").
 *
 * Table 0396 (coding system) holds patterns besides its codes. Source:
 * HL7 v2.5 section 2.17.4 (table 0396) and section 2.A.6.3 (CE.3):
 * - "HL7nnnn", "where nnnn is the HL7 table number": HL7 and 4 digits;
 * - "ISOnnnn", "where nnnn is the ISO table number": ISO and at least one
 *   digit (ISO639 is the language table);
 * - "IBTnnnn", "the variable suffix (nnnn) identifies a specific table
 *   within ISBT 128": IBT and at least one digit;
 * - "99zzz", "where z is an alphanumeric character": 99 and at least one
 *   letter or digit;
 * - "99zzz or L": the code L, and the pattern 99zzz.
 * A pattern is not a code: "HL7nnnn" itself is not in the table.
 *
 * Tables 0359 (diagnosis priority) and 0418 (procedure priority) end with an
 * open rank: "2 …", "For ranked secondary diagnoses" (HL7 v2.4 and v2.5,
 * section 6.5.2.15 and 6.5.4.14), "2 and higher" (HL7 v2.3.1). The code "2 ...",
 * "2 …" or "2 and higher" stands for every whole number from 2; it is not
 * a code itself.
 *
 * Table 0203 (identifier type) holds the pattern "NNxxx", "National Person
 * Identifier where the xxx is the ISO table 3166 3-character (alphabetic)
 * country code" (HL7 v2.3.1 to v2.5): NN and 3 capital letters (NNFRA).
 *
 * Table 0335 (repeat pattern) holds patterns besides its codes. Source: HL7
 * v2.5 section 2.A.63.1 (the same codes in v2.3.1 and v2.4):
 * - "Q<integer>S", "Q<integer>M", "Q<integer>H", "Q<integer>D",
 *   "Q<integer>W", "Q<integer>L": every <integer> seconds, minutes, hours,
 *   days, weeks, months (Q6H);
 * - "Q<integer>J<day#>": on days of the week, 1 (Monday) to 7 (Sunday);
 *   "If <integer> is missing, the repeat rate is assumed to be 1" (Q2J2, QJ135);
 * - "xID": "X times per day", "where X is a numeral 5 or greater" (5ID);
 * - "Meal Related Timings": "<timing>C ("cum")<meal>", timing A, P or I,
 *   meal M, D or V (ACM);
 * - "PRNxxx", "where xxx is some frequency code": PRN followed by a value of
 *   the table (PRNQ6H);
 * - "U <spec>", "for future use": not read.
 * "The first component may repeat, with repeat values separated by a space":
 * each value of a repeat pattern separated by a space is checked (BID QOD).
 *
 * Table 0485 (extended priority, HL7 v2.5 section 4.5.4.9) holds
 * "TS<integer>", "TM<integer>", "TH<integer>", "TD<integer>", "TW<integer>",
 * "TL<integer>": "Timing critical within <integer>" seconds, minutes, hours,
 * days, weeks, months (TH2).
 *
 * In table 0335, the lines A, P, I (timing) and M, D, V (meal) that follow
 * "Meal Related Timings" are the parts of its pattern, not repeat patterns
 * of their own: ACM is valid, A alone is not.
 *
 * Entries that are not codes, in any table, are never compared:
 * - the entries that stand for an empty element: "null" (0078, "No range
 *   defined, or normal ranges don't apply"), "Not present" (0207, "the
 *   default, meaning current processing"), "<null>" (0356, "This is the
 *   default");
 * - the labels of a range of codes, "E1 ... E9" (0141), "10 … 19" (0112),
 *   whose codes are each in the table.
 *
 * Code 0070 "XXX" is a code ("To be specified in another part of the
 * message"), not a pattern.
 */
final readonly class TableMembership
{
    /**
     * Table whose patterns are read.
     */
    private const CODING_SYSTEM_TABLE = '0396';

    /**
     * Tables whose last code is an open rank.
     */
    private const RANK_TABLES = ['0359', '0418'];

    /**
     * Open rank: a whole number followed by "...", "…" or "and higher".
     */
    private const OPEN_RANK_PATTERN = '/^(\d+) ?(?:\.\.\.|\x{2026}|and higher)$/u';

    /**
     * Patterns of table 0396: the regular expression and the literal codes
     * that each entry stands for.
     *
     * @var array<string, array{pattern: string, codes: list<string>}>
     */
    private const CODING_SYSTEM_PATTERNS = [
        'HL7nnnn'    => ['pattern' => '/^HL7\d{4}$/', 'codes' => []],
        'ISOnnnn'    => ['pattern' => '/^ISO\d+$/', 'codes' => []],
        'IBTnnnn'    => ['pattern' => '/^IBT\d+$/', 'codes' => []],
        '99zzz'      => ['pattern' => '/^99[A-Za-z0-9]+$/', 'codes' => []],
        '99zzz or L' => ['pattern' => '/^99[A-Za-z0-9]+$/', 'codes' => ['L']],
    ];

    /**
     * Patterns of table 0203: the regular expression of each entry.
     *
     * @var array<string, string>
     */
    private const IDENTIFIER_TYPE_PATTERNS = [
        'NNxxx' => '/^NN[A-Z]{3}$/',
    ];

    /**
     * Patterns of table 0335: the regular expression of each entry; PRNxxx
     * and the separation of repeat values are read apart.
     *
     * @var array<string, string>
     */
    private const REPEAT_PATTERNS = [
        'Q<integer>S'          => '/^Q\d+S$/',
        'Q<integer>M'          => '/^Q\d+M$/',
        'Q<integer>H'          => '/^Q\d+H$/',
        'Q<integer>D'          => '/^Q\d+D$/',
        'Q<integer>W'          => '/^Q\d+W$/',
        'Q<integer>L'          => '/^Q\d+L$/',
        'Q<integer>J<day#>'    => '/^Q\d*J[1-7]+$/',
        'xID'                  => '/^(?:[5-9]|[1-9]\d+)ID$/',
        'Meal Related Timings' => '/^[API]C[MDV]$/',
    ];

    /**
     * Patterns of table 0485: the regular expression of each entry.
     *
     * @var array<string, string>
     */
    private const PRIORITY_PATTERNS = [
        'TS<integer>' => '/^TS\d+$/',
        'TM<integer>' => '/^TM\d+$/',
        'TH<integer>' => '/^TH\d+$/',
        'TD<integer>' => '/^TD\d+$/',
        'TW<integer>' => '/^TW\d+$/',
        'TL<integer>' => '/^TL\d+$/',
    ];

    /**
     * Entry of table 0335 whose pattern is <timing>C<meal>.
     */
    private const MEAL_TIMINGS = 'Meal Related Timings';

    /**
     * Lines of table 0335 that are the parts of the meal related timings.
     */
    private const MEAL_TIMING_PARTS = ['A', 'P', 'I', 'M', 'D', 'V'];

    /**
     * Entries that stand for an empty element, compared ignoring case.
     */
    private const EMPTY_ENTRIES = ['null', '<null>', 'not present'];

    /**
     * Label of a range of codes: two codes around "..." or "…" (E1 ... E9, 10 …19).
     */
    private const RANGE_LABEL_PATTERN = '/^\S+ ?(?:\.\.\.|\x{2026}) ?\S+$/u';

    /**
     * Entry of table 0335 for a repeat pattern given as needed: PRN followed by a frequency.
     */
    private const REPEAT_AS_NEEDED = 'PRNxxx';

    /**
     * Entry of table 0335 kept for future use, not read.
     */
    private const REPEAT_FUTURE = 'U <spec>';

    /**
     * Check whether a coding system is a local one (table 0396): L, or 99
     * followed by letters or digits (99zzz).
     *
     * @param string $codingSystem Coding system, as received.
     *
     * @return bool
     */
    public function isLocalCodingSystem(string $codingSystem): bool
    {
        return $codingSystem === 'L' || preg_match(self::CODING_SYSTEM_PATTERNS['99zzz']['pattern'], $codingSystem) === 1;
    }

    /**
     * Check whether a value belongs to a table.
     *
     * @param TableDefinition $table A table with codes.
     * @param string $value Decoded value.
     *
     * @return bool
     */
    public function contains(TableDefinition $table, string $value): bool
    {
        $codes = array_values(array_filter($table->codes, self::isCode(...)));

        if (in_array($table->id, self::RANK_TABLES, true)) {
            return $this->containsRank($codes, $value);
        }

        return match ($table->id) {
            '0203'                    => $this->matches($codes, self::IDENTIFIER_TYPE_PATTERNS, $value),
            '0335'                    => $this->containsRepeatPattern($codes, $value),
            '0485'                    => $this->matches($codes, self::PRIORITY_PATTERNS, $value),
            self::CODING_SYSTEM_TABLE => $this->containsCodingSystem($codes, $value),
            default                   => in_array($value, $codes, true),
        };
    }

    /**
     * Check whether an entry of a table is a code: not an entry that stands
     * for an empty element, nor the label of a range of codes.
     */
    private static function isCode(string $entry): bool
    {
        return !in_array(strtolower($entry), self::EMPTY_ENTRIES, true)
            && preg_match(self::RANGE_LABEL_PATTERN, $entry) !== 1;
    }

    /**
     * Check whether a value belongs to table 0396 (coding system): one of
     * its codes, or of the codes and patterns of one of its pattern entries.
     *
     * @param list<string> $codes Codes of the table.
     * @param string $value
     *
     * @return bool
     */
    private function containsCodingSystem(array $codes, string $value): bool
    {
        foreach ($codes as $code) {
            $entry = self::CODING_SYSTEM_PATTERNS[$code] ?? null;
            if ($entry === null) {
                if ($code === $value) {
                    return true;
                }
                continue;
            }
            if (in_array($value, $entry['codes'], true) || preg_match($entry['pattern'], $value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether a value is a code of a table, or matches one of its
     * pattern entries (a pattern entry is not a code itself).
     *
     * @param list<string> $codes Codes of the table.
     * @param array<string, string> $patterns Regular expression of each pattern entry.
     * @param string $value
     *
     * @return bool
     */
    private function matches(array $codes, array $patterns, string $value): bool
    {
        foreach ($codes as $code) {
            $pattern = $patterns[$code] ?? null;
            if ($pattern === null ? $code === $value : preg_match($pattern, $value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether a value belongs to table 0335 (repeat pattern): each of
     * its repeat values separated by a space is a code, matches a pattern, or
     * is PRN followed by such a value when the table has PRNxxx.
     *
     * @param list<string> $codes Codes of the table.
     * @param string $value Decoded value.
     *
     * @return bool
     */
    private function containsRepeatPattern(array $codes, string $value): bool
    {
        $asNeeded = in_array(self::REPEAT_AS_NEEDED, $codes, true);
        // The parts of the meal related timings are not repeat patterns of their own.
        $mealParts = in_array(self::MEAL_TIMINGS, $codes, true) ? self::MEAL_TIMING_PARTS : [];
        $codes = array_values(array_filter(
            $codes,
            static fn (string $code): bool => $code !== self::REPEAT_AS_NEEDED && $code !== self::REPEAT_FUTURE
                && !in_array($code, $mealParts, true)
        ));
        // After PRN, a frequency: any value of the table but PRN itself.
        $frequencies = array_values(array_filter($codes, static fn (string $code): bool => $code !== 'PRN'));

        foreach (explode(' ', $value) as $repeat) {
            $valid = $this->matches($codes, self::REPEAT_PATTERNS, $repeat)
                || ($asNeeded && strlen($repeat) > 3 && str_starts_with($repeat, 'PRN')
                    && $this->matches($frequencies, self::REPEAT_PATTERNS, substr($repeat, 3)));
            if (!$valid) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check whether a value belongs to a table whose codes may end with an
     * open rank: the value is one of its codes, or a whole number from the
     * first rank of an open rank (the open rank itself is not a code).
     *
     * @param list<string> $codes Codes of the table.
     * @param string $value Decoded value.
     *
     * @return bool
     */
    private function containsRank(array $codes, string $value): bool
    {
        foreach ($codes as $code) {
            if (preg_match(self::OPEN_RANK_PATTERN, $code, $matches) !== 1) {
                if ($code === $value) {
                    return true;
                }
                continue;
            }
            if (preg_match('/^\d+$/', $value) === 1 && (int) $value >= (int) $matches[1]) {
                return true;
            }
        }

        return false;
    }
}
