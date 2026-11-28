<?php
declare(strict_types=1);

namespace HL7v2\Validation;

use HL7v2\Model\Location;
use HL7v2\Profile\Definition\DataTypeDefinition;
use HL7v2\Validation\Check;
use HL7v2\Validation\Element\Element;
use HL7v2\Validation\Element\FieldElement;
use HL7v2\Validation\Finding;
use HL7v2\Validation\Severity;
use HL7v2\Validation\Structure\GroupOccurrence;
use HL7v2\Validation\Structure\SegmentOccurrence;
use HL7v2\Validation\Structure\UnplacedSegment;

/**
 * The message rearranged into the group tree of its message profile, each
 * element attached to a node of the profile (StructureMatcher), with the
 * findings of each element.
 *
 * A finding is attached to the element it is about:
 * - an occurrence (group or segment), or a segment without place;
 * - for an absent child, or a child under its minimum, the group
 *   occurrence that should hold it (the root for MSH, EVN, PV1...).
 * The findings of an element are its own, not those of its children.
 *
 * Each check is attached in the same way, with its finding if it gave one:
 * a check on a field, a component or a sub-component is attached to its
 * segment element, its Location gives the element. The data type that a
 * varies field (OBX-5) takes is kept on its segment element.
 *
 * Each segment element holds its fields (FieldElement), down to the
 * sub-components, each with the checks made on it.
 */
final class ProfiledMessage
{
    /**
     * Findings of each element, in validation order. Keyed by the element
     * itself (identity): two occurrences of the same node stay apart.
     *
     * @var \WeakMap<GroupOccurrence|SegmentOccurrence|UnplacedSegment, list<Finding>>
     */
    private \WeakMap $findings;

    /**
     * Checks of each element, in validation order, each with its finding
     * (null when the check gave none).
     *
     * @var \WeakMap<GroupOccurrence|SegmentOccurrence|UnplacedSegment, list<array{check: Check, finding: Finding|null}>>
     */
    private \WeakMap $checks;

    /**
     * Data type of the varies fields of each segment element, by field position.
     *
     * @var \WeakMap<SegmentOccurrence|UnplacedSegment, array<int, DataTypeDefinition>>
     */
    private \WeakMap $variesTypes;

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
        $this->findings = new \WeakMap();
        $this->checks = new \WeakMap();
        $this->variesTypes = new \WeakMap();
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
     * Attach a finding to an element of the tree.
     *
     * @internal Used by the passes of the validation.
     *
     * @param GroupOccurrence|SegmentOccurrence|UnplacedSegment $element
     * @param Finding $finding
     *
     * @return void
     */
    public function attach(GroupOccurrence|SegmentOccurrence|UnplacedSegment $element, Finding $finding): void
    {
        // Spread operator (...): puts the elements of the array one after the other, followed by the new finding.
        $this->findings[$element] = [...($this->findings[$element] ?? []), $finding];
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
        return $this->findings[$element] ?? [];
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
     * @param Check $check
     * @param Finding|null $finding Finding given by the check; null when it gave none.
     *
     * @return void
     */
    public function attachCheck(GroupOccurrence|SegmentOccurrence|UnplacedSegment $element, Check $check, ?Finding $finding): void
    {
        // Spread operator (...): puts the elements of the array one after the other, followed by the new check.
        $this->checks[$element] = [...($this->checks[$element] ?? []), ['check' => $check, 'finding' => $finding]];
    }

    /**
     * Get the checks of an element, in validation order, each with its finding.
     *
     * @param GroupOccurrence|SegmentOccurrence|UnplacedSegment $element
     *
     * @return list<array{check: Check, finding: Finding|null}>
     */
    public function checksOf(GroupOccurrence|SegmentOccurrence|UnplacedSegment $element): array
    {
        return $this->checks[$element] ?? [];
    }

    /**
     * Keep the data type that a varies field of a segment element takes.
     *
     * @internal Used by the passes of the validation.
     *
     * @param SegmentOccurrence|UnplacedSegment $element
     * @param int $field Position of the varies field (1-based).
     * @param DataTypeDefinition $type
     *
     * @return void
     */
    public function attachVariesType(SegmentOccurrence|UnplacedSegment $element, int $field, DataTypeDefinition $type): void
    {
        $types = $this->variesTypes[$element] ?? [];
        $types[$field] = $type;
        $this->variesTypes[$element] = $types;
    }

    /**
     * Get the data type that a varies field of a segment element takes.
     *
     * @param SegmentOccurrence|UnplacedSegment $element
     * @param int $field Position of the varies field (1-based).
     *
     * @return DataTypeDefinition|null Null when the field is not a varies
     *                                 field, or when its data type is undetermined.
     */
    public function variesTypeOf(SegmentOccurrence|UnplacedSegment $element, int $field): ?DataTypeDefinition
    {
        return ($this->variesTypes[$element] ?? [])[$field] ?? null;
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
