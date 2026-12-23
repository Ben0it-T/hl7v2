<?php
declare(strict_types=1);

namespace HL7v2\Comparator;

use HL7v2\Comparator\ComparisonResult;
use HL7v2\Comparator\Difference;
use HL7v2\Comparator\DifferenceType;
use HL7v2\Comparator\IgnoreRule;
use HL7v2\Comparator\IgnoreRuleMatcher;
use HL7v2\Comparator\IgnoreRuleParser;
use HL7v2\Comparator\SegmentAligner;
use HL7v2\Comparator\SegmentFlattener;
use HL7v2\Model\Location;
use HL7v2\Model\Message;
use HL7v2\Model\Segment;

use InvalidArgumentException;

/**
 * Compare two HL7 messages.
 *
 * Segments: associated in message order (see SegmentAligner). A segment
 * without counterpart is added or removed; a segment associated at another
 * place is reported as MOVED.
 *
 * Data: the Raw values of the sub-components are compared; an empty element
 * and an absent one are equal (HL7: not present), the explicit null "" is a
 * value. Differences ADDED, REMOVED, CHANGED, located on the sub-component.
 *
 * Form: an empty element present on one side only, whose parent is present
 * on both sides, is reported as EMPTY_ADDED or EMPTY_REMOVED (for example
 * trailing empty fields).
 *
 * Ignore rules: a rule without segment rank is applied before the segments
 * are associated, so that an ignored value has no effect on it. A rule with
 * a rank (NK1[2]) is applied to the location of each difference
 * (Difference::getLocation()).
 *
 * Differences are listed in message order: the elements of the right message
 * only are inserted after the element that precedes them in the right message.
 *
 * @phpstan-type FlatSegment array{
 *     elements: array<string, array{parent: ?string, empty: bool}>,
 *     values: array<string, string>
 * }
 * @phpstan-type RankedSegment array{segment: Segment, location: Location, previous: ?Location}
 */
final class HL7Comparator
{
    /** A segment absent, flattened. */
    private const ABSENT = ['elements' => [], 'values' => []];

    private SegmentFlattener $flattener;
    private IgnoreRuleMatcher $matcher;

    /** @var list<IgnoreRule> */
    private array $rules = [];

    public function __construct()
    {
        $this->flattener = new SegmentFlattener();
        $this->matcher = new IgnoreRuleMatcher();
    }

    /**
     * Compare two HL7 messages.
     *
     * @param Message $left
     * @param Message $right
     * @param string[] $ignoreRules Ignore rules (see IgnoreRule).
     *
     * @return ComparisonResult
     *
     * @throws InvalidArgumentException On an invalid ignore rule.
     */
    public function compare(Message $left, Message $right, array $ignoreRules = []): ComparisonResult
    {
        $parser = new IgnoreRuleParser();
        $this->rules = array_values(array_map(
            static fn (string $rule): IgnoreRule => $parser->parse($rule),
            $ignoreRules
        ));
        $everyRank = array_values(array_filter(
            $this->rules,
            static fn (IgnoreRule $rule): bool => $rule->segmentRank === null
        ));

        $leftSegments  = $this->comparedSegments($left, $everyRank);
        $rightSegments = $this->comparedSegments($right, $everyRank);
        ['pairs' => $pairs, 'moved' => $moved] = (new SegmentAligner())->align(
            $this->alignedValues($leftSegments, $everyRank),
            $this->alignedValues($rightSegments, $everyRank)
        );

        $comparedPaths = 0;
        $differences = [];
        foreach ($this->mergedSegments($leftSegments, $rightSegments, $pairs, $moved) as [$leftIndex, $rightIndex]) {
            $leftSegment  = $leftIndex === null ? null : $leftSegments[$leftIndex];
            $rightSegment = $rightIndex === null ? null : $rightSegments[$rightIndex];

            if ($leftSegment !== null && $rightSegment !== null && isset($moved[$leftIndex])) {
                $differences[] = new Difference(
                    $leftSegment['location'],
                    $rightSegment['location'],
                    null,
                    null,
                    DifferenceType::MOVED,
                    $leftSegment['previous'],
                    $rightSegment['previous']
                );
            }

            $leftFlat  = $leftSegment === null ? self::ABSENT : $this->flattener->flatten($leftSegment['segment']);
            $rightFlat = $rightSegment === null ? self::ABSENT : $this->flattener->flatten($rightSegment['segment']);
            $comparedPaths += count($leftFlat['values'] + $rightFlat['values']);
            foreach ($this->segmentDifferences(
                $leftFlat,
                $rightFlat,
                $leftSegment['location'] ?? null,
                $rightSegment['location'] ?? null
            ) as $difference) {
                $differences[] = $difference;
            }
        }

        $result = new ComparisonResult($comparedPaths);
        foreach ($differences as $difference) {
            if (!$this->isIgnored($difference->getLocation(), $this->rules)) {
                $result->addDifference($difference);
            }
        }

        return $result;
    }

    /**
     * Get the segments of a message with their location and the location of the
     * segment just before, without those that a rule ignores as a whole,
     * whatever their rank.
     *
     * @param Message $message
     * @param list<IgnoreRule> $everyRank Rules without segment rank.
     *
     * @return list<RankedSegment>
     */
    private function comparedSegments(Message $message, array $everyRank): array
    {
        $segments = [];
        $ranks = [];
        $previous = null;
        foreach ($message->getSegments() as $segment) {
            $name = $segment->getName();
            $ranks[$name] = ($ranks[$name] ?? 0) + 1;
            $location = new Location($name, $ranks[$name]);
            if (!$this->isIgnored($location, $everyRank)) {
                $segments[] = ['segment' => $segment, 'location' => $location, 'previous' => $previous];
            }
            $previous = $location;
        }

        return $segments;
    }

    /**
     * Get the name and the values of each segment, without the values that a
     * rule ignores whatever the rank of the segment.
     *
     * @param list<RankedSegment> $segments
     * @param list<IgnoreRule> $everyRank Rules without segment rank.
     *
     * @return list<array{name: string, values: array<string, string>}>
     */
    private function alignedValues(array $segments, array $everyRank): array
    {
        $aligned = [];
        foreach ($segments as $segment) {
            $location = $segment['location'];
            $values = $this->flattener->values($segment['segment']);
            $rules = array_values(array_filter(
                $everyRank,
                static fn (IgnoreRule $rule): bool => $rule->segment === $location->segment
            ));
            if ($rules !== []) {
                $values = array_filter(
                    $values,
                    fn (string $key): bool => !$this->isIgnored($this->flattener->locate($location, $key), $rules),
                    ARRAY_FILTER_USE_KEY
                );
            }
            $aligned[] = ['name' => $location->segment, 'values' => $values];
        }

        return $aligned;
    }

    /**
     * Get the segments of both messages, in message order.
     *
     * The segments of the left message keep their order. Each segment of the
     * right message only is inserted after the last segment before it that is
     * associated in order.
     *
     * @param list<RankedSegment> $left
     * @param list<RankedSegment> $right
     * @param array<int, int> $pairs Right index by left index.
     * @param array<int, true> $moved Left indexes of the moved segments.
     *
     * @return list<array{?int, ?int}> Left and right indexes; null for a segment absent.
     */
    private function mergedSegments(array $left, array $right, array $pairs, array $moved): array
    {
        $lefts = array_flip($pairs);
        $inserted = [];
        $anchor = -1;
        foreach (array_keys($right) as $rightIndex) {
            $leftIndex = $lefts[$rightIndex] ?? null;
            if ($leftIndex === null) {
                $inserted[$anchor][] = $rightIndex;
            } elseif (!isset($moved[$leftIndex])) {
                $anchor = $leftIndex;
            }
        }

        $merged = [];
        for ($leftIndex = -1; $leftIndex < count($left); $leftIndex++) {
            if ($leftIndex >= 0) {
                $merged[] = [$leftIndex, $pairs[$leftIndex] ?? null];
            }
            foreach ($inserted[$leftIndex] ?? [] as $rightIndex) {
                $merged[] = [null, $rightIndex];
            }
        }

        return $merged;
    }

    /**
     * Get the differences between two segments associated, or of a segment
     * present on one side only.
     *
     * @param FlatSegment $left
     * @param FlatSegment $right
     * @param Location|null $leftSegment Location of the left segment; null when absent.
     * @param Location|null $rightSegment Location of the right segment; null when absent.
     *
     * @return list<Difference>
     */
    private function segmentDifferences(array $left, array $right, ?Location $leftSegment, ?Location $rightSegment): array
    {
        if ($left === $right) {
            return [];
        }

        $differences = [];
        foreach ($this->mergedKeys($left['elements'], $right['elements']) as $key) {
            $leftElement  = $left['elements'][$key] ?? null;
            $rightElement = $right['elements'][$key] ?? null;

            // Data: a non-empty value on at least one side.
            $leftValue  = $left['values'][$key] ?? null;
            $rightValue = $right['values'][$key] ?? null;
            if ($leftValue !== null || $rightValue !== null) {
                $type = match (true) {
                    $leftValue === null        => DifferenceType::ADDED,
                    $rightValue === null       => DifferenceType::REMOVED,
                    $leftValue !== $rightValue => DifferenceType::CHANGED,
                    default                    => null,
                };
                if ($type !== null) {
                    $differences[] = new Difference(
                        $leftElement === null ? null : $this->locate($leftSegment, $key),
                        $rightElement === null ? null : $this->locate($rightSegment, $key),
                        $leftValue,
                        $rightValue,
                        $type
                    );
                }
                continue;
            }

            // Form: an empty element present on one side only.
            $element = $leftElement ?? $rightElement;
            if ($element === null || ($leftElement !== null && $rightElement !== null) || !$element['empty']) {
                continue;
            }

            // Report only the highest empty element: its parent is on both sides.
            $other = $leftElement !== null ? $right : $left;
            if ($element['parent'] !== null && !isset($other['elements'][$element['parent']])) {
                continue;
            }

            $differences[] = new Difference(
                $leftElement === null ? null : $this->locate($leftSegment, $key),
                $rightElement === null ? null : $this->locate($rightSegment, $key),
                null,
                null,
                $leftElement !== null ? DifferenceType::EMPTY_REMOVED : DifferenceType::EMPTY_ADDED
            );
        }

        return $differences;
    }

    /**
     * @param Location|null $segment Location of the segment; null when absent.
     * @param string $key Key of the element in the segment.
     *
     * @return Location|null
     */
    private function locate(?Location $segment, string $key): ?Location
    {
        return $segment === null ? null : $this->flattener->locate($segment, $key);
    }

    /**
     * Check whether a location matches one of the rules.
     *
     * @param Location $location
     * @param list<IgnoreRule> $rules
     *
     * @return bool
     */
    private function isIgnored(Location $location, array $rules): bool
    {
        foreach ($rules as $rule) {
            if ($this->matcher->matches($rule, $location)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the keys of the elements of both segments, in message order.
     *
     * The elements of the left segment keep their order. Each element of
     * the right segment only is inserted after its anchor: the last element
     * present in both segments that precedes it in the right segment.
     *
     * Example:
     *     left:   -8[1].1.1, -10
     *     right:  -8[1].1.1, -9, -10
     *     merged: -8[1].1.1, -9, -10
     *
     * @param array<string, mixed> $left Elements of the left segment, by key.
     * @param array<string, mixed> $right Elements of the right segment, by key.
     *
     * @return list<string>
     */
    private function mergedKeys(array $left, array $right): array
    {
        // A segment present on one side only.
        if ($left === [] || $right === []) {
            return array_map('strval', array_keys($left + $right));
        }

        // Elements of the right segment only, by anchor (the segment itself is common).
        $inserted = [];
        $anchor = '';
        foreach (array_keys($right) as $key) {
            if (isset($left[$key])) {
                $anchor = $key;
            } else {
                $inserted[$anchor][] = (string) $key;
            }
        }

        $keys = [];
        foreach (array_keys($left) as $key) {
            $keys[] = (string) $key;
            foreach ($inserted[$key] ?? [] as $rightKey) {
                $keys[] = $rightKey;
            }
        }

        return $keys;
    }
}
