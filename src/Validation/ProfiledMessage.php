<?php
declare(strict_types=1);

namespace HL7v2\Validation;

use HL7v2\Model\Location;
use HL7v2\Validation\Element\Element;
use HL7v2\Validation\Element\FieldElement;
use HL7v2\Validation\Finding;
use HL7v2\Validation\RecordedCheck;
use HL7v2\Validation\Severity;
use HL7v2\Validation\Structure\ChildNode;
use HL7v2\Validation\Structure\GroupOccurrence;
use HL7v2\Validation\Structure\SegmentOccurrence;
use HL7v2\Validation\Structure\UnplacedSegment;

/**
 * The message rearranged into the group tree of its message profile, each
 * element attached to a node of the profile (StructureMatcher), with the
 * checks and findings of each element.
 *
 * A check, with its finding, is attached to the element it is about, and
 * only to it: each level holds its own checks and findings, not those of
 * its children.
 * - An occurrence (group or segment), or a segment without place: the
 *   checks on it (attachCheck(), checksOf(), findingsOf()).
 * - A child node of a group occurrence, present or not: the checks on the
 *   node as a whole (usage of an absent node, required node absent, count
 *   of its occurrences), recorded on the group occurrence that holds, or
 *   should hold, it (the root for MSH, EVN, PV1...) and read by node with
 *   childrenOf().
 * - Each segment element holds its fields (fieldsOf()), down to the
 *   sub-components (FieldElement, RepetitionElement, ComponentElement,
 *   SubComponentElement), each with the checks made on it (Element::checks()).
 */
final class ProfiledMessage
{
    /**
     * Checks of each element, in validation order, each with its finding.
     * Keyed by the element itself (identity): two occurrences of the same
     * node stay apart.
     *
     * @var \WeakMap<GroupOccurrence|SegmentOccurrence|UnplacedSegment, list<RecordedCheck>>
     */
    private \WeakMap $checks;

    /**
     * Fields of each segment element.
     *
     * @var \WeakMap<SegmentOccurrence|UnplacedSegment, list<FieldElement>>
     */
    private \WeakMap $fields;

    /**
     * Segment elements by position in the message (1-based).
     *
     * @var array<int, SegmentOccurrence|UnplacedSegment>
     */
    private array $segments = [];

    /**
     * Rank of each segment among the segments of the same name, by position.
     *
     * @var array<int, int>
     */
    private array $ranks = [];

    /**
     * @param GroupOccurrence $root Root occurrence given by StructureMatcher::match().
     */
    public function __construct(
        public readonly GroupOccurrence $root
    ) {
        $this->checks = new \WeakMap();
        $this->fields = new \WeakMap();

        $counts = [];
        foreach ($root->segments() as $item) {
            $name = $item->segment->getName();
            $counts[$name] = ($counts[$name] ?? 0) + 1;
            $this->segments[$item->position] = $item;
            $this->ranks[$item->position] = $counts[$name];
        }
    }

    /**
     * Get the rank of a segment among the segments of the same name in the
     * message (the second NK1 is NK1[2]).
     *
     * @param int $position Position of the segment in the message (1-based).
     *
     * @return int
     *
     * @throws \OutOfRangeException When no segment is at that position.
     */
    public function rankOf(int $position): int
    {
        return $this->ranks[$position]
            ?? throw new \OutOfRangeException("No segment at position $position.");
    }

    /**
     * Get the segment element of a location: the segment of that name and
     * rank, placed or without place.
     *
     * @param Location $location Location of the segment or of one of its elements.
     *
     * @return SegmentOccurrence|UnplacedSegment|null Null when the message has no such segment.
     */
    public function segmentOf(Location $location): SegmentOccurrence|UnplacedSegment|null
    {
        foreach ($this->segments as $position => $item) {
            if ($item->segment->getName() === $location->segment
                && $this->ranks[$position] === $location->segmentRank
            ) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Get the findings of an element, in validation order.
     *
     * @param GroupOccurrence|SegmentOccurrence|UnplacedSegment $element
     *
     * @return list<Finding>
     */
    public function findingsOf(GroupOccurrence|SegmentOccurrence|UnplacedSegment $element): array
    {
        $findings = [];
        foreach ($this->checksOf($element) as $check) {
            if ($check->finding !== null) {
                $findings[] = $check->finding;
            }
        }

        return $findings;
    }

    /**
     * Check whether an element has a finding of severity Error (its own
     * findings only, not those of its children).
     *
     * @param GroupOccurrence|SegmentOccurrence|UnplacedSegment $element
     *
     * @return bool
     */
    public function hasError(GroupOccurrence|SegmentOccurrence|UnplacedSegment $element): bool
    {
        foreach ($this->findingsOf($element) as $finding) {
            if ($finding->severity === Severity::Error) {
                return true;
            }
        }

        return false;
    }

    /**
     * Attach a check to an element of the tree, with its finding.
     *
     * @internal Used by the passes of the validation.
     *
     * @param GroupOccurrence|SegmentOccurrence|UnplacedSegment $element
     * @param RecordedCheck $check
     *
     * @return void
     */
    public function attachCheck(GroupOccurrence|SegmentOccurrence|UnplacedSegment $element, RecordedCheck $check): void
    {
        // Spread operator (...): puts the elements of the array one after the other, followed by the new check.
        $this->checks[$element] = [...($this->checks[$element] ?? []), $check];
    }

    /**
     * Get the checks of an element, in validation order, each with its finding.
     *
     * @param GroupOccurrence|SegmentOccurrence|UnplacedSegment $element
     *
     * @return list<RecordedCheck>
     */
    public function checksOf(GroupOccurrence|SegmentOccurrence|UnplacedSegment $element): array
    {
        return $this->checks[$element] ?? [];
    }

    /**
     * Get the child nodes of a group occurrence, in profile order, present
     * in the message or not, each with its occurrences and the checks made
     * on it. The segments without place are read in the items of the group
     * occurrence, at their place in the message.
     *
     * @param GroupOccurrence $group
     *
     * @return list<ChildNode>
     */
    public function childrenOf(GroupOccurrence $group): array
    {
        $checks = $this->checksOf($group);
        $pathNames = $group->node->childPathNames();

        $children = [];
        foreach ($group->node->children as $index => $node) {
            $path = ($group->path === '' ? '' : "{$group->path}/") . $pathNames[$index];
            $children[] = new ChildNode(
                $node,
                $path,
                $group->occurrencesOf($node),
                array_values(array_filter(
                    $checks,
                    static fn (RecordedCheck $check): bool => $check->check->profilePath === $path
                ))
            );
        }

        return $children;
    }

    /**
     * Keep the fields of a segment element.
     *
     * @internal Used by the passes of the validation.
     *
     * @param SegmentOccurrence|UnplacedSegment $element
     * @param list<FieldElement> $fields By position, from field 1.
     *
     * @return void
     */
    public function attachFields(SegmentOccurrence|UnplacedSegment $element, array $fields): void
    {
        $this->fields[$element] = $fields;
    }

    /**
     * Get the fields of a segment element: those of its definition, present
     * or not, then those of the message beyond them.
     *
     * @param SegmentOccurrence|UnplacedSegment $element
     *
     * @return list<FieldElement> By position, from field 1.
     */
    public function fieldsOf(SegmentOccurrence|UnplacedSegment $element): array
    {
        return $this->fields[$element] ?? [];
    }

    /**
     * Get the element a location gives: a field (no repetition), a
     * repetition, a component or a sub-component of a segment element.
     * Location::parse() gives the first repetition of a field (PID-8 is
     * PID[1]-8[1]): the field itself is new Location('PID', 1, 8).
     *
     * @param Location $location
     *
     * @return Element|null Null when the location is on a segment, or when
     *                      the tree has no such element.
     */
    public function elementAt(Location $location): ?Element
    {
        $segment = $this->segmentOf($location);
        if ($segment === null || $location->field === null) {
            return null;
        }

        $field = $this->fieldsOf($segment)[$location->field - 1] ?? null;
        if ($field === null || $location->repetition === null) {
            return $field;
        }
        $repetition = $field->repetitions[$location->repetition - 1] ?? null;
        if ($repetition === null || $location->component === null) {
            return $repetition;
        }
        $component = $repetition->components[$location->component - 1] ?? null;
        if ($component === null || $location->subComponent === null) {
            return $component;
        }

        return $component->subComponents[$location->subComponent - 1] ?? null;
    }
}
