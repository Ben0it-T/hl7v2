<?php
declare(strict_types=1);

namespace HL7v2\Validation;

use HL7v2\Model\Component;
use HL7v2\Model\FieldRepeat;
use HL7v2\Model\Location;
use HL7v2\Model\Message;
use HL7v2\Model\SubComponent;
use HL7v2\Profile\Definition\ComponentDefinition;
use HL7v2\Profile\Definition\DataTypeDefinition;
use HL7v2\Profile\Definition\GroupNode;
use HL7v2\Profile\Definition\SegmentDefinition;
use HL7v2\Profile\Definition\SegmentField;
use HL7v2\Profile\Definition\SegmentNode;
use HL7v2\Profile\Definition\StructureNode;
use HL7v2\Profile\MessageProfile;
use HL7v2\Serializer\HL7StringSerializer;
use HL7v2\Validation\Check;
use HL7v2\Validation\Finding;
use HL7v2\Validation\ProfiledMessage;
use HL7v2\Validation\Severity;
use HL7v2\Validation\Structure\GroupOccurrence;
use HL7v2\Validation\Structure\SegmentOccurrence;
use HL7v2\Validation\Structure\UnplacedSegment;

/**
 * The array outputs of a validation, built from its Profiled message in one
 * walk of the tree: the ValidationReport (a flat list of the elements of the
 * profile, present or absent) and the Profiled message as an array (the
 * elements present in the message, read by HL7DatatypeXmlSerializer).
 *
 * Each element carries the checks attached to it (ProfiledMessage::checksOf()):
 * - a group or segment occurrence: its own checks, and the checks of its
 *   node recorded on the occurrence that holds it (cardinality);
 * - an absent node: the checks recorded on the occurrence that should hold it;
 * - a field repetition: the checks of its field, and its own;
 * - a component or a sub-component: its own checks.
 * Comments: the descriptions of these checks, in validation order. Severity:
 * the highest severity of their findings (Error or Warning; Infos are read
 * with the findings).
 *
 * Children of an element: those of its data type, named by the data type
 * (CX.1); beyond them, or when the data type is primitive or unknown and the
 * element has several children, each child is named UNKNOWN.n. The data type
 * of a varies field (OBX-5) is the one it takes in the validation.
 * The ValidationReport lists every child of the data type of a present
 * element; the Profiled message lists the children found in the message.
 */
final class ValidationArrays
{
    /**
     * @var list<array<string, mixed>>
     */
    private array $report = [];

    /**
     * @var array<string, mixed>
     */
    private array $tree;

    private HL7StringSerializer $serializer;

    /**
     * @param ProfiledMessage $profiled Profiled message of the validation.
     * @param Message $message The validated message.
     * @param MessageProfile $profile Message profile the message was validated against.
     */
    public function __construct(
        private readonly ProfiledMessage $profiled,
        private readonly Message $message,
        private readonly MessageProfile $profile
    ) {
        $this->serializer = new HL7StringSerializer();
        $this->tree = [
            'Type'     => 'group',
            'Name'     => $profile->structure,
            'LongName' => $profile->structure,
            'segments' => $this->groupItems($profiled->root),
        ];
    }

    /**
     * Get the ValidationReport: the elements of the profile, in profile order.
     *
     * @return list<array<string, mixed>>
     */
    public function validationReport(): array
    {
        return $this->report;
    }

    /**
     * Get the Profiled message as an array (HL7DatatypeXmlSerializer).
     *
     * @return array<string, mixed>
     */
    public function profiledMessage(): array
    {
        return $this->tree;
    }

    /**
     * Walk the items of a group occurrence in profile order, absent children
     * included, and add their ValidationReport entries.
     *
     * @param GroupOccurrence $occurrence
     *
     * @return list<array<string, mixed>> The Profiled message entries of its items.
     */
    private function groupItems(GroupOccurrence $occurrence): array
    {
        $children = $occurrence->node->children;
        $pathNames = $occurrence->node->childPathNames();
        $next = 0; // Children before $next are walked.
        $entries = [];

        foreach ($occurrence->items as $item) {
            if ($item instanceof UnplacedSegment) {
                $entries[] = $this->unplaced($item);
                continue;
            }

            $index = array_search($item->node, $children, true);
            if (!is_int($index)) {
                throw new \LogicException("Node {$item->node->name} is not a child of {$occurrence->node->name}.");
            }
            for (; $next < $index; $next++) {
                $this->absent($occurrence, $children[$next], $pathNames[$next]);
            }
            $next = max($next, $index + 1);

            $nodeChecks = $this->checksAt($occurrence, self::path($occurrence, $pathNames[$index]));
            $count = count($occurrence->occurrencesOf($item->node));
            $entries[] = $item instanceof GroupOccurrence
                ? $this->group($item, $nodeChecks, $count)
                : $this->segment($item, $nodeChecks, $count);
        }

        for (; $next < count($children); $next++) {
            $this->absent($occurrence, $children[$next], $pathNames[$next]);
        }

        return $entries;
    }

    /**
     * Add the ValidationReport entries of a node absent from a group occurrence.
     *
     * @param GroupOccurrence $parent Occurrence that should hold the node.
     * @param StructureNode $node
     * @param string $pathName Name of the node in the path (ROL, ROL2).
     *
     * @return void
     */
    private function absent(GroupOccurrence $parent, StructureNode $node, string $pathName): void
    {
        $checks = $this->checksAt($parent, self::path($parent, $pathName));

        if ($node instanceof GroupNode) {
            $this->report[] = $this->groupEntry($node, $node->name . ' begin', false, 0, $checks);
            $this->report[] = $this->groupEnd($node, false);

            return;
        }

        $this->report[] = [
            'type'            => 'Segment',
            'name'            => $node->name,
            'longName'        => $node instanceof SegmentNode ? $node->definition->longName : $node->name,
            'usage'           => $node->usage->value,
            'card'            => $node->cardinality->toString(),
            'elementExists'   => false,
            'elementError'    => $this->severity($checks) === Severity::Error,
            'elementSeverity' => self::severityValue($this->severity($checks)),
            'elementReps'     => 0,
            'elementComments' => self::comments($checks),
        ];
    }

    /**
     * Walk a group occurrence.
     *
     * @param GroupOccurrence $occurrence
     * @param list<array{check: Check, finding: Finding|null}> $nodeChecks Checks of its node,
     *        recorded on the occurrence that holds it.
     * @param int $count Number of occurrences of its node in that occurrence.
     *
     * @return array<string, mixed> Its Profiled message entry.
     */
    private function group(GroupOccurrence $occurrence, array $nodeChecks, int $count): array
    {
        $node = $occurrence->node;
        $own = array_values(array_filter(
            $this->profiled->checksOf($occurrence),
            static fn (array $entry): bool => $entry['check']->profilePath === $occurrence->path
        ));
        $repetition = $count > 1 ? " (Rep. {$occurrence->repetition}/$count)" : '';

        // Spread operator (...): puts the elements of each array one after the other, as array_merge() does for lists.
        $this->report[] = $this->groupEntry($node, $node->name . ' begin' . $repetition, true, $count, [...$own, ...$nodeChecks]);
        $items = $this->groupItems($occurrence);
        $this->report[] = $this->groupEnd($node, true);

        return [
            'Type'     => 'group',
            'Name'     => $node->name,
            'LongName' => $node->name,
            'segments' => $items,
        ];
    }

    /**
     * Walk a segment occurrence.
     *
     * @param SegmentOccurrence $occurrence
     * @param list<array{check: Check, finding: Finding|null}> $nodeChecks Checks of its node,
     *        recorded on the occurrence that holds it.
     * @param int $count Number of occurrences of its node in that occurrence.
     *
     * @return array<string, mixed> Its Profiled message entry.
     */
    private function segment(SegmentOccurrence $occurrence, array $nodeChecks, int $count): array
    {
        $node = $occurrence->node;
        // Spread operator (...): puts the elements of each array one after the other, as array_merge() does for lists.
        $checks = [...$this->segmentChecks($occurrence), ...$nodeChecks];

        $this->report[] = [
            'type'            => 'Segment',
            'name'            => $node->name,
            'longName'        => $node->definition->longName,
            'usage'           => $node->usage->value,
            'card'            => $node->cardinality->toString(),
            'elementExists'   => true,
            'elementError'    => $this->severity($checks) === Severity::Error,
            'elementSeverity' => self::severityValue($this->severity($checks)),
            'elementReps'     => $count,
            'elementComments' => self::comments($checks),
        ];

        return $this->segmentEntry($occurrence, $node->definition, $node->definition->longName, $checks, true);
    }

    /**
     * Walk a segment without place: a not expected segment with its nearest
     * definition, a not defined segment without definition.
     *
     * @param UnplacedSegment $item
     *
     * @return array<string, mixed> Its Profiled message entry.
     */
    private function unplaced(UnplacedSegment $item): array
    {
        $checks = $this->segmentChecks($item);
        $definition = $item->nearest?->definition;

        $this->report[] = [
            'type'            => 'Segment',
            'name'            => $item->segment->getName(),
            'longName'        => $definition->longName ?? 'Not defined segment',
            'usage'           => $item->nearest?->usage->value ?? '',
            'card'            => $item->nearest?->cardinality->toString() ?? '',
            'elementExists'   => true,
            'elementError'    => $this->severity($checks) === Severity::Error,
            'elementSeverity' => self::severityValue($this->severity($checks)),
            'elementReps'     => 1,
            'elementComments' => self::comments($checks),
        ];

        return $this->segmentEntry($item, $definition, $definition->longName ?? 'not defined segment', $checks, $definition !== null);
    }

    /**
     * Build the Profiled message entry of a segment element, and add the
     * ValidationReport entries of its fields.
     *
     * @param SegmentOccurrence|UnplacedSegment $item
     * @param SegmentDefinition|null $definition Null for a not defined segment.
     * @param string $longName
     * @param list<array{check: Check, finding: Finding|null}> $checks Checks of the segment.
     * @param bool $report Whether its fields go in the ValidationReport.
     *
     * @return array<string, mixed>
     */
    private function segmentEntry(
        SegmentOccurrence|UnplacedSegment $item,
        ?SegmentDefinition $definition,
        string $longName,
        array $checks,
        bool $report
    ): array {
        $elementChecks = $this->elementChecks($item);

        $defined = [];
        foreach ($definition->fields ?? [] as $field) {
            $defined[$field->position] = $field;
        }

        $fields = [];
        $found = $item->segment->countFields();
        $last = max($found, $report ? count($defined) : 0);
        for ($position = 1; $position <= $last; $position++) {
            $entries = $this->field($item, $position, $defined[$position] ?? null, $elementChecks, $report);
            if ($position <= $found) {
                $fields[$position] = $entries;
            }
        }

        return [
            'Type'     => 'segment',
            'Name'     => $item->segment->getName(),
            'LongName' => $longName,
            'hasError' => $this->severity($checks) === Severity::Error,
            'comments' => self::comments($checks),
            'fields'   => $fields,
        ];
    }

    /**
     * Walk one field of a segment element: one entry for each repetition, or
     * a single entry when the field is absent.
     *
     * @param SegmentOccurrence|UnplacedSegment $item
     * @param int $position Field position (1-based).
     * @param SegmentField|null $field Field of the definition; null beyond it, or without definition.
     * @param array<string, list<array{check: Check, finding: Finding|null}>> $elementChecks
     * @param bool $report Whether the field goes in the ValidationReport.
     *
     * @return list<array<string, mixed>> Its Profiled message entries.
     */
    private function field(
        SegmentOccurrence|UnplacedSegment $item,
        int $position,
        ?SegmentField $field,
        array $elementChecks,
        bool $report
    ): array {
        $segment = $item->segment->getName();
        $value = $item->segment->getField($position);
        $definition = $field?->definition;
        $type = $definition === null ? null
            : ($definition->dataType === 'varies'
                ? $this->profiled->variesTypeOf($item, $position)
                : $this->profile->directory->dataType($definition->dataType));
        $fieldChecks = $elementChecks[self::key($position)] ?? [];
        $location = new Location($segment, $this->profiled->rankOf($item->position), $position);

        $repeats = $value?->getRepeats() ?? [];
        if ($repeats === []) {
            $repeats = [null];
        }

        $entries = [];
        foreach ($repeats as $index => $repeat) {
            $repLocation = new Location($location->segment, $location->segmentRank, $position, $index + 1);
            // Spread operator (...): puts the elements of each array one after the other, as array_merge() does for lists.
            $checks = $repeat === null
                ? $fieldChecks
                : [...$fieldChecks, ...($elementChecks[self::key($position, $index + 1)] ?? [])];
            $raw = $repeat === null ? '' : $this->serializer->serializeFieldRepeat($repeat, $this->message);
            $name = $definition->id ?? "$segment.$position";
            $locName = ($repeat === null ? $location : $repLocation)->toShortString();

            if ($report && ($field !== null || $raw !== '')) {
                $this->report[] = [
                    'type'            => 'Field',
                    'location'        => $locName,
                    'name'            => $name,
                    'longName'        => $definition->longName ?? 'Not defined field',
                    'usage'           => $field?->usage->value ?? '',
                    'card'            => $field?->cardinality->toString() ?? '',
                    'datatype'        => $definition->dataType ?? 'UNKNOWN',
                    'length'          => (string) ($definition->maxLength ?? ''),
                    'itemNo'          => $definition->item ?? '',
                    'table'           => $definition->table ?? '',
                    'reference'       => $definition->chapter ?? '',
                    'impNote'         => '',
                    'elementValue'    => $raw,
                    'elementExists'   => $raw !== '',
                    'elementError'    => $this->severity($checks) === Severity::Error,
                    'elementSeverity' => self::severityValue($this->severity($checks)),
                    'elementComments' => self::comments($checks),
                ];
            }

            $entry = [
                'Type'     => 'field',
                'Name'     => $name,
                'LocName'  => $locName,
                'LongName' => $definition->longName ?? '',
                'Datatype' => $definition->dataType ?? 'UNKNOWN',
                'hasError' => $this->severity($checks) === Severity::Error,
                'comments' => self::comments($checks),
                'value'    => $raw,
            ];
            if ($repeat !== null && $raw !== '') {
                $components = $this->components($repeat, $type, $repLocation, $elementChecks, $report);
                if ($components !== []) {
                    $entry['components'] = $components;
                }
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * Walk the components of a field repetition with a value.
     *
     * @param FieldRepeat $repeat
     * @param DataTypeDefinition|null $type Data type of the field; null when unknown.
     * @param Location $location Location of the repetition.
     * @param array<string, list<array{check: Check, finding: Finding|null}>> $elementChecks
     * @param bool $report Whether the components go in the ValidationReport.
     *
     * @return array<int, array<string, mixed>> Its Profiled message entries,
     *         by position; empty for a primitive with a single component.
     */
    private function components(
        FieldRepeat $repeat,
        ?DataTypeDefinition $type,
        Location $location,
        array $elementChecks,
        bool $report
    ): array {
        $found = $repeat->countComponents();
        $defined = $type === null || $type->isPrimitive() ? [] : $type->components;
        if ($defined === [] && $found <= 1) {
            return [];
        }

        $entries = [];
        $last = max(count($defined), $found);
        for ($position = 1; $position <= $last; $position++) {
            $component = $repeat->getComponent($position);
            $definition = $defined[$position - 1] ?? null;
            $componentLocation = new Location(
                $location->segment, $location->segmentRank, $location->field, $location->repetition, $position
            );
            $checks = $elementChecks[self::key($location->field ?? 0, $location->repetition, $position)] ?? [];
            $raw = $component === null ? '' : $this->serializer->serializeComponent($component, $this->message);
            $componentType = $definition === null ? null : $this->profile->directory->dataType($definition->dataType);

            if ($report) {
                $this->report[] = $this->leafEntry('Component', $componentLocation, $definition, $raw, $checks);
            }
            if ($component === null) {
                continue;
            }

            $entry = $this->arrayEntry('component', $componentLocation, $definition, $raw, $checks);
            if ($raw !== '') {
                $subComponents = $this->subComponents($component, $componentType, $componentLocation, $elementChecks, $report);
                if ($subComponents !== []) {
                    $entry['subcomponents'] = $subComponents;
                }
            }
            $entries[$position] = $entry;
        }

        return $entries;
    }

    /**
     * Walk the sub-components of a component with a value.
     *
     * @param Component $component
     * @param DataTypeDefinition|null $type Data type of the component; null when unknown.
     * @param Location $location Location of the component.
     * @param array<string, list<array{check: Check, finding: Finding|null}>> $elementChecks
     * @param bool $report Whether the sub-components go in the ValidationReport.
     *
     * @return array<int, array<string, mixed>> Its Profiled message entries,
     *         by position; empty for a primitive with a single sub-component.
     */
    private function subComponents(
        Component $component,
        ?DataTypeDefinition $type,
        Location $location,
        array $elementChecks,
        bool $report
    ): array {
        $found = $component->countSubComponents();
        $defined = $type === null || $type->isPrimitive() ? [] : $type->components;
        if ($defined === [] && $found <= 1) {
            return [];
        }

        $entries = [];
        $last = max(count($defined), $found);
        for ($position = 1; $position <= $last; $position++) {
            $subComponent = $component->getSubComponent($position);
            $definition = $defined[$position - 1] ?? null;
            $subLocation = new Location(
                $location->segment, $location->segmentRank, $location->field, $location->repetition,
                $location->component, $position
            );
            $checks = $elementChecks[self::key($location->field ?? 0, $location->repetition, $location->component, $position)] ?? [];
            $raw = $subComponent instanceof SubComponent ? $subComponent->getRawValue() : '';

            if ($report) {
                $this->report[] = $this->leafEntry('SubComponent', $subLocation, $definition, $raw, $checks);
            }
            if ($subComponent !== null) {
                $entries[$position] = $this->arrayEntry('subcomponent', $subLocation, $definition, $raw, $checks);
            }
        }

        return $entries;
    }

    /**
     * Build the ValidationReport entry of a component or a sub-component.
     *
     * @param string $type Component or SubComponent.
     * @param Location $location
     * @param ComponentDefinition|null $definition Null beyond the data type.
     * @param string $raw Raw value.
     * @param list<array{check: Check, finding: Finding|null}> $checks
     *
     * @return array<string, mixed>
     */
    private function leafEntry(string $type, Location $location, ?ComponentDefinition $definition, string $raw, array $checks): array
    {
        $position = $location->subComponent ?? $location->component;
        $entry = [
            'type'     => $type,
            'location' => $location->toShortString(),
            'name'     => $definition->id ?? "UNKNOWN.$position",
            'longName' => $definition->longName ?? ($type === 'Component' ? 'Not defined component' : 'Not defined subcomponent'),
            'usage'    => $definition?->usage->value ?? '',
            'datatype' => $definition->dataType ?? 'UNKNOWN',
            'length'   => (string) ($definition->maxLength ?? ''),
        ];
        if ($type === 'SubComponent') {
            $entry['constantValue'] = '';
        }

        return array_merge($entry, [
            'table'           => $definition->table ?? '',
            'impNote'         => '',
            'elementValue'    => $raw,
            'elementExists'   => $raw !== '',
            'elementError'    => $this->severity($checks) === Severity::Error,
            'elementSeverity' => self::severityValue($this->severity($checks)),
            'elementComments' => self::comments($checks),
        ]);
    }

    /**
     * Build the Profiled message entry of a component or a sub-component.
     *
     * @param string $type component or subcomponent.
     * @param Location $location
     * @param ComponentDefinition|null $definition Null beyond the data type.
     * @param string $raw Raw value.
     * @param list<array{check: Check, finding: Finding|null}> $checks
     *
     * @return array<string, mixed>
     */
    private function arrayEntry(string $type, Location $location, ?ComponentDefinition $definition, string $raw, array $checks): array
    {
        $position = $location->subComponent ?? $location->component;

        return [
            'Type'     => $type,
            'Name'     => $definition->id ?? "UNKNOWN.$position",
            'LocName'  => $location->toShortString(),
            'LongName' => $definition->longName ?? '',
            'Datatype' => $definition->dataType ?? 'UNKNOWN',
            'hasError' => $this->severity($checks) === Severity::Error,
            'comments' => self::comments($checks),
            'value'    => $raw,
        ];
    }

    /**
     * Build the ValidationReport entry that opens a group.
     *
     * @param GroupNode $node
     * @param string $label Name, begin, repetition.
     * @param bool $exists
     * @param int $count Number of occurrences.
     * @param list<array{check: Check, finding: Finding|null}> $checks
     *
     * @return array<string, mixed>
     */
    private function groupEntry(GroupNode $node, string $label, bool $exists, int $count, array $checks): array
    {
        return [
            'type'            => 'Group',
            'name'            => '---',
            'longName'        => '--- ' . $label,
            'usage'           => $node->usage->value,
            'card'            => $node->cardinality->toString(),
            'elementExists'   => $exists,
            'elementError'    => $this->severity($checks) === Severity::Error,
            'elementSeverity' => self::severityValue($this->severity($checks)),
            'elementReps'     => $count,
            'elementComments' => self::comments($checks),
        ];
    }

    /**
     * Build the ValidationReport entry that closes a group.
     *
     * @param GroupNode $node
     * @param bool $exists
     *
     * @return array<string, mixed>
     */
    private function groupEnd(GroupNode $node, bool $exists): array
    {
        return [
            'type'            => 'Group',
            'name'            => '---',
            'longName'        => "--- {$node->name} end",
            'usage'           => '',
            'card'            => '',
            'elementExists'   => $exists,
            'elementError'    => false,
            'elementSeverity' => null,
            'elementReps'     => '',
            'elementComments' => '',
        ];
    }

    /**
     * Get the checks recorded on a group occurrence for one of its child nodes.
     *
     * @param GroupOccurrence $occurrence
     * @param string $path Path of the child node, without index.
     *
     * @return list<array{check: Check, finding: Finding|null}>
     */
    private function checksAt(GroupOccurrence $occurrence, string $path): array
    {
        return array_values(array_filter(
            $this->profiled->checksOf($occurrence),
            static fn (array $entry): bool => $entry['check']->profilePath === $path
        ));
    }

    /**
     * Get the checks of a segment element on the segment itself, not on one
     * of its fields.
     *
     * @param SegmentOccurrence|UnplacedSegment $item
     *
     * @return list<array{check: Check, finding: Finding|null}>
     */
    private function segmentChecks(SegmentOccurrence|UnplacedSegment $item): array
    {
        return array_values(array_filter(
            $this->profiled->checksOf($item),
            static fn (array $entry): bool => $entry['check']->location?->field === null
        ));
    }

    /**
     * Get the checks of a segment element on its fields, components and
     * sub-components, by element (self::key()).
     *
     * @param SegmentOccurrence|UnplacedSegment $item
     *
     * @return array<string, list<array{check: Check, finding: Finding|null}>>
     */
    private function elementChecks(SegmentOccurrence|UnplacedSegment $item): array
    {
        $checks = [];
        foreach ($this->profiled->checksOf($item) as $entry) {
            $location = $entry['check']->location;
            if ($location?->field === null) {
                continue;
            }
            $key = self::key($location->field, $location->repetition, $location->component, $location->subComponent);
            $checks[$key][] = $entry;
        }

        return $checks;
    }

    /**
     * Key of an element of a segment: field, repetition (none for the whole
     * field), component, sub-component.
     */
    private static function key(int $field, ?int $repetition = null, ?int $component = null, ?int $subComponent = null): string
    {
        return "$field/" . ($repetition ?? '') . '/' . ($component ?? '') . '/' . ($subComponent ?? '');
    }

    /**
     * Path of a child node in a group occurrence, without index.
     */
    private static function path(GroupOccurrence $occurrence, string $pathName): string
    {
        return ($occurrence->path === '' ? '' : "{$occurrence->path}/") . $pathName;
    }

    /**
     * Get the comments of an element: the descriptions of its checks.
     *
     * @param list<array{check: Check, finding: Finding|null}> $checks
     */
    private static function comments(array $checks): string
    {
        return implode(' ', array_map(
            static fn (array $entry): string => $entry['check']->description,
            $checks
        ));
    }

    /**
     * Get the highest severity of the findings of checks.
     *
     * @param list<array{check: Check, finding: Finding|null}> $checks
     */
    private function severity(array $checks): ?Severity
    {
        $rank = [Severity::Info->value => 1, Severity::Warning->value => 2, Severity::Error->value => 3];
        $highest = null;
        foreach ($checks as $entry) {
            $severity = $entry['finding']?->severity;
            if ($severity !== null && ($highest === null || $rank[$severity->value] > $rank[$highest->value])) {
                $highest = $severity;
            }
        }

        return $highest;
    }

    /**
     * Get the severity of a ValidationReport entry: Error or Warning; null
     * otherwise (Infos are read with the findings).
     */
    private static function severityValue(?Severity $severity): ?string
    {
        return $severity === Severity::Info ? null : $severity?->value;
    }
}
