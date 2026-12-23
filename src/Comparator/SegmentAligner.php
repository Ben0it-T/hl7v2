<?php
declare(strict_types=1);

namespace HL7v2\Comparator;

/**
 * Associate the segments of two messages, in message order.
 *
 * The messages are aligned as a whole, like the lines of a diff: among the
 * associations of segments of the same name that keep the order of both
 * messages, the one with the most data in common is chosen. A segment
 * identical on both sides weighs all its values; a segment changed weighs
 * less, in proportion of what is left unchanged.
 *
 * Two kinds of segments left without counterpart are then associated, as
 * moved:
 * - a segment alone of its name in both messages (PID, PV1), even changed,
 *   except a note, a role or a contact: with other values at another place,
 *   it is another one;
 * - a segment with the same values on both sides.
 *
 * Example:
 *     left:  PID, ROL a, PV1, ROL b
 *     right: PID, PV1, ROL b, ROL a
 *     PID, PV1 and ROL b are associated in order, ROL a is moved.
 *
 * Large messages: a cell is a left segment against a right one. Above
 * SPLIT_CELLS cells, a block is first split at the segments
 * unique and identical on both sides, field 1 excepted (the Set ID, which an
 * insertion changes in all the following segments).
 *
 * The work is limited for the whole comparison, not for each block: a block
 * that would exceed what is left of MAX_WORK is associated by name and rank.
 */
final class SegmentAligner
{
    /**
     * Notes, roles and contacts, about the segments before them: they weigh
     * little, to be the ones moved when they change place with them.
     */
    private const ATTACHED = ['NTE' => true, 'ROL' => true, 'CTD' => true];

    private const SPLIT_CELLS = 250_000;

    /**
     * Work allowed for one comparison, in operations, not in time, so that
     * the result is the same on every machine: 1 for each value in common
     * counted, CELL_WORK for each cell (a cell costs about 5 times more).
     */
    private const MAX_WORK  = 25_000_000;
    private const CELL_WORK = 5;

    /** @var list<string> */
    private array $leftNames = [];

    /** @var list<string> */
    private array $rightNames = [];

    /** @var list<array<int, true>> Values of each segment, as numbers. */
    private array $leftValues = [];

    /** @var list<array<int, true>> */
    private array $rightValues = [];

    /** @var list<string> Same signature: same name and same values. */
    private array $leftSignatures = [];

    /** @var list<string> */
    private array $rightSignatures = [];

    /** @var list<string> Same landmark: same name and same values, field 1 excepted. */
    private array $leftLandmarks = [];

    /** @var list<string> */
    private array $rightLandmarks = [];

    /** @var array<int, int> Right index by left index. */
    private array $pairs = [];

    /** What is left of MAX_WORK. */
    private int $work = self::MAX_WORK;

    /**
     * Associate the segments of two messages.
     *
     * @param list<array{name: string, values: array<string, string>}> $left Segments, with their values by position in the segment.
     * @param list<array{name: string, values: array<string, string>}> $right
     *
     * @return array{pairs: array<int, int>, moved: array<int, true>} Right
     *         index by left index, moved segments included; left indexes of the
     *         moved segments.
     */
    public function align(array $left, array $right): array
    {
        $numbers = [];
        [$this->leftNames, $this->leftValues, $this->leftSignatures, $this->leftLandmarks] = $this->index($left, $numbers);
        [$this->rightNames, $this->rightValues, $this->rightSignatures, $this->rightLandmarks] = $this->index($right, $numbers);
        $this->pairs = [];
        $this->work = self::MAX_WORK;

        $this->alignBlock(0, count($left), 0, count($right));
        $moved = $this->associateMoved();

        ksort($this->pairs);

        return ['pairs' => $this->pairs, 'moved' => $moved];
    }

    /**
     * Number the values, so that two segments are compared by integers.
     *
     * @param list<array{name: string, values: array<string, string>}> $segments
     * @param array<string, int> $numbers Number of each value, shared by both messages.
     *
     * @return array{list<string>, list<array<int, true>>, list<string>, list<string>} Names, values, signatures, landmarks.
     */
    private function index(array $segments, array &$numbers): array
    {
        $names = [];
        $values = [];
        $signatures = [];
        $landmarks = [];
        foreach ($segments as $segment) {
            $set = [];
            $landmark = [];
            foreach ($segment['values'] as $position => $value) {
                $number = $numbers["{$segment['name']}$position=$value"] ??= count($numbers);
                $set[$number] = true;
                if (!str_starts_with($position, '-1[')) {
                    $landmark[] = $number;
                }
            }
            $names[] = $segment['name'];
            $values[] = $set;
            $signatures[] = $segment['name'] . ':' . implode(',', array_keys($set));
            $landmarks[] = $segment['name'] . ':' . implode(',', $landmark);
        }

        return [$names, $values, $signatures, $landmarks];
    }

    /**
     * Align a block of both messages (ends excluded).
     */
    private function alignBlock(int $leftStart, int $leftEnd, int $rightStart, int $rightEnd): void
    {
        // Identical segments at both ends.
        while (
            $leftStart < $leftEnd && $rightStart < $rightEnd
            && $this->leftSignatures[$leftStart] === $this->rightSignatures[$rightStart]
        ) {
            $this->pairs[$leftStart++] = $rightStart++;
        }
        while (
            $leftStart < $leftEnd && $rightStart < $rightEnd
            && $this->leftSignatures[$leftEnd - 1] === $this->rightSignatures[$rightEnd - 1]
        ) {
            $this->pairs[--$leftEnd] = --$rightEnd;
        }

        $cells = ($leftEnd - $leftStart) * ($rightEnd - $rightStart);
        if ($cells === 0) {
            return;
        }

        if ($cells > self::SPLIT_CELLS) {
            // Reading the block has a cost too, when it is split again and again.
            $this->work -= ($leftEnd - $leftStart) + ($rightEnd - $rightStart);
            $anchors = $this->work > 0 ? $this->anchors($leftStart, $leftEnd, $rightStart, $rightEnd) : [];
            if ($anchors !== []) {
                foreach ($anchors as $left => $right) {
                    $this->alignBlock($leftStart, $left, $rightStart, $right);
                    $this->pairs[$left] = $right;
                    $leftStart = $left + 1;
                    $rightStart = $right + 1;
                }
                $this->alignBlock($leftStart, $leftEnd, $rightStart, $rightEnd);
                return;
            }
        }

        if ($cells * self::CELL_WORK <= $this->work) {
            $holders = $this->holders($rightStart, $rightEnd);
            $work = $cells * self::CELL_WORK + $this->countingWork($leftStart, $leftEnd, $holders);
            if ($work <= $this->work) {
                $this->work -= $work;
                $this->alignBySimilarity($leftStart, $leftEnd, $rightStart, $rightEnd, $holders);
                return;
            }
        }

        $this->pairs += $this->inOrder(
            $this->ranks($this->leftNames, $leftStart, $leftEnd),
            $this->ranks($this->rightNames, $rightStart, $rightEnd)
        );
    }

    /**
     * Get the segments of the right block that hold each value.
     *
     * @return array<int, list<int>> Positions in the block, by value number.
     */
    private function holders(int $rightStart, int $rightEnd): array
    {
        $holders = [];
        for ($right = $rightStart; $right < $rightEnd; $right++) {
            foreach ($this->rightValues[$right] as $number => $_) {
                $holders[$number][] = $right - $rightStart;
            }
        }

        return $holders;
    }

    /**
     * Count the operations needed to count the values in common of a block.
     *
     * @param array<int, list<int>> $holders
     */
    private function countingWork(int $leftStart, int $leftEnd, array $holders): int
    {
        $sizes = array_map('count', $holders);
        $work = 0;
        for ($left = $leftStart; $left < $leftEnd; $left++) {
            foreach ($this->leftValues[$left] as $number => $_) {
                $work += $sizes[$number] ?? 0;
            }
        }

        return $work;
    }

    /**
     * Align a block on the most data in common.
     *
     * $best[j]: score of the best alignment of the left segments seen so far
     * with the first j right segments. The score of a pair is the number of
     * values in common, reduced by the share of values that differ. Never 0:
     * two segments of the same name at the same place are associated, even
     * without any value in common. $steps keeps the choice of each cell:
     * P (pair), L (left segment alone), R (right segment alone).
     *
     * @param array<int, list<int>> $holders Right segments of the block that hold each value.
     */
    private function alignBySimilarity(int $leftStart, int $leftEnd, int $rightStart, int $rightEnd, array $holders): void
    {
        $width = $rightEnd - $rightStart;
        $names = array_slice($this->rightNames, $rightStart, $width);
        $sizes = array_map('count', array_slice($this->rightValues, $rightStart, $width));
        $none = array_fill(0, $width, 0);
        $alone = str_repeat('L', $width);
        $best = array_fill(0, $width + 1, 0);
        $steps = [];

        for ($left = $leftStart; $left < $leftEnd; $left++) {
            $name = $this->leftNames[$left];
            $size = count($this->leftValues[$left]);
            $weight = isset(self::ATTACHED[$name]) ? 20 : 2000;

            // Values in common with each right segment.
            $common = $none;
            foreach ($this->leftValues[$left] as $number => $_) {
                foreach ($holders[$number] ?? [] as $j) {
                    $common[$j]++;
                }
            }

            // $best is updated in place: $diagonal is its value before the update.
            $line = $alone;
            $diagonal = 0;
            $score = 0;
            foreach ($common as $j => $shared) {
                $above = $best[$j + 1];
                if ($above >= $score) {
                    $score = $above;
                } else {
                    $line[$j] = 'R';
                }
                if ($names[$j] === $name) {
                    $paired = $diagonal + 1
                        + ($shared === 0 ? 0 : intdiv($weight * $shared * $shared, $size + $sizes[$j]));
                    if ($paired > $score) {
                        $score = $paired;
                        $line[$j] = 'P';
                    }
                }
                $diagonal = $above;
                $best[$j + 1] = $score;
            }
            $steps[] = $line;
        }

        $i = $leftEnd - $leftStart;
        $j = $width;
        while ($i > 0 && $j > 0) {
            $step = substr($steps[$i - 1], $j - 1, 1);
            if ($step === 'P') {
                $this->pairs[$leftStart + --$i] = $rightStart + --$j;
            } elseif ($step === 'L') {
                $i--;
            } else {
                $j--;
            }
        }
    }

    /**
     * Get the landmarks unique on both sides of a block, in order.
     *
     * @return array<int, int> Right index by left index.
     */
    private function anchors(int $leftStart, int $leftEnd, int $rightStart, int $rightEnd): array
    {
        return $this->inOrder(
            $this->uniqueLandmarks($this->leftLandmarks, $leftStart, $leftEnd),
            $this->uniqueLandmarks($this->rightLandmarks, $rightStart, $rightEnd)
        );
    }

    /**
     * @param list<string> $landmarks
     *
     * @return array<string, int> Index by landmark, for those present once in the block.
     */
    private function uniqueLandmarks(array $landmarks, int $start, int $end): array
    {
        $indexes = [];
        $repeated = [];
        for ($index = $start; $index < $end; $index++) {
            $landmark = $landmarks[$index];
            if (isset($indexes[$landmark])) {
                $repeated[$landmark] = true;
            }
            $indexes[$landmark] = $index;
        }

        return array_diff_key($indexes, $repeated);
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, int> Index by name and rank in the block (OBX[2]).
     */
    private function ranks(array $names, int $start, int $end): array
    {
        $indexes = [];
        $ranks = [];
        for ($index = $start; $index < $end; $index++) {
            $name = $names[$index];
            $ranks[$name] = ($ranks[$name] ?? 0) + 1;
            $indexes["{$name}[{$ranks[$name]}]"] = $index;
        }

        return $indexes;
    }

    /**
     * Associate the same keys of both sides, keeping the longest series that
     * is in order on both sides.
     *
     * @param array<string, int> $left Indexes by key, in increasing order.
     * @param array<string, int> $right
     *
     * @return array<int, int> Right index by left index.
     */
    private function inOrder(array $left, array $right): array
    {
        $lefts = [];
        $rights = [];
        foreach ($left as $key => $index) {
            if (isset($right[$key])) {
                $lefts[] = $index;
                $rights[] = $right[$key];
            }
        }

        // $ends[n]: position of the smallest right index that ends a series of n + 1.
        $ends = [];
        // Position before each one in its series.
        $previous = [];
        foreach ($rights as $position => $index) {
            $low = 0;
            $high = count($ends);
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                if ($rights[$ends[$middle]] < $index) {
                    $low = $middle + 1;
                } else {
                    $high = $middle;
                }
            }
            $previous[$position] = $low > 0 ? $ends[$low - 1] : null;
            $ends[$low] = $position;
        }

        $pairs = [];
        for ($position = $ends === [] ? null : $ends[count($ends) - 1]; $position !== null; $position = $previous[$position]) {
            $pairs[$lefts[$position]] = $rights[$position];
        }

        return array_reverse($pairs, true);
    }

    /**
     * Associate the segments present on both sides at different places.
     *
     * @return array<int, true> Left indexes of the moved segments.
     */
    private function associateMoved(): array
    {
        $leftCounts = array_count_values($this->leftNames);
        $rightCounts = array_count_values($this->rightNames);
        $key = static fn (string $name, string $signature): string
            => !isset(self::ATTACHED[$name]) && $leftCounts[$name] === 1 && ($rightCounts[$name] ?? 0) === 1
                ? $name
                : $signature;

        // Right segments without counterpart, by what identifies them.
        $candidates = [];
        $paired = array_flip($this->pairs);
        foreach ($this->rightNames as $right => $name) {
            if (!isset($paired[$right]) && isset($leftCounts[$name])) {
                $candidates[$key($name, $this->rightSignatures[$right])][] = $right;
            }
        }

        $moved = [];
        // Pairs in order: both lists are increasing.
        ksort($this->pairs);
        $lefts = array_keys($this->pairs);
        $rights = array_values($this->pairs);
        foreach ($this->leftNames as $left => $name) {
            if (isset($this->pairs[$left])) {
                continue;
            }
            $identity = $key($name, $this->leftSignatures[$left]);
            if (!isset($candidates[$identity]) || $candidates[$identity] === []) {
                continue;
            }

            $right = array_shift($candidates[$identity]);
            $this->pairs[$left] = $right;
            $place = $this->placeOf($left, $lefts);
            if (($rights[$place - 1] ?? -1) < $right && $right < ($rights[$place] ?? PHP_INT_MAX)) {
                array_splice($lefts, $place, 0, [$left]);
                array_splice($rights, $place, 0, [$right]);
            } else {
                $moved[$left] = true;
            }
        }

        return $moved;
    }

    /**
     * Get the number of values lower than a value in an increasing list.
     *
     * @param list<int> $values
     */
    private function placeOf(int $value, array $values): int
    {
        $low = 0;
        $high = count($values);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($values[$middle] < $value) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }
}
