<?php
declare(strict_types=1);

namespace HL7v2\Validation;

use HL7v2\Model\Location;
use HL7v2\Profile\Definition\ComponentDefinition;
use HL7v2\Profile\Definition\GroupNode;
use HL7v2\Profile\Definition\SegmentDefinition;
use HL7v2\Profile\Definition\SegmentNode;
use HL7v2\Profile\Definition\StructureNode;
use HL7v2\Profile\MessageProfile;
use HL7v2\Validation\Element\ComponentElement;
use HL7v2\Validation\Element\FieldElement;
use HL7v2\Validation\Element\RepetitionElement;
use HL7v2\Validation\ProfiledMessage;
use HL7v2\Validation\RecordedCheck;
use HL7v2\Validation\Severity;
use HL7v2\Validation\Structure\ChildNode;
use HL7v2\Validation\Structure\GroupOccurrence;
use HL7v2\Validation\Structure\SegmentOccurrence;
use HL7v2\Validation\Structure\UnplacedSegment;

/**
 * The array outputs of a validation: the TestReport, built from its checks
 * (testReport()); the ValidationReport (a flat list of the elements of the
 * profile, present or absent) and the Profiled message as an array (the
 * elements present in the message, read by HL7DatatypeXmlSerializer), built
 * from its Profiled message in one walk of the tree.
 *
 * The arrays are a conversion of the tree: they read its elements, their
 * definitions, values and checks, and judge nothing. Each element carries
 * the checks attached to it:
 * - a group or segment occurrence: its own checks (ProfiledMessage::checksOf()),
 *   and the checks of its node (ProfiledMessage::childrenOf(): cardinality);
 * - an absent node: the checks of its node (usage, required node absent);
 * - a field repetition: the checks of its field, and its own (Element::checks());
 * - a component or a sub-component: its own checks.
 * Comments: the descriptions of these checks, in validation order. Severity:
 * the highest severity of their findings (Error or Warning; Infos are read
 * with the findings).
 *
 * Children of an element: those of the tree (SegmentElementBuilder), named
 * by their definition (CX.1); a child without definition is named UNKNOWN.n.
 * The ValidationReport lists every child of the tree, present or not; the
 * Profiled message lists the children found in the message.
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

    /**
     * @param ProfiledMessage $profiled Profiled message of the validation.
     * @param MessageProfile $profile Message profile the message was validated against.
     */
    public function __construct(
        private readonly ProfiledMessage $profiled,
        MessageProfile $profile
    ) {
        $this->tree = [
            'Type'     => 'group',
            'Name'     => $profile->structure,
            'LongName' => $profile->structure,
            'segments' => $this->groupItems($profiled->root),
        ];
    }

    /**
     * Build the TestReport: every check done, as an array, in validation order.
     *
     * Location: HL7 location of the check (short form), otherwise its path
     * in the profile, otherwise the message structure.
     * Severity: only on an entry that gives a finding.
     *
     * @param list<RecordedCheck> $checks Checks of the validation (ValidationResult::getChecks()).
     * @param string $structure Message structure (ADT_A01): location of a
     *                          check that has no other position.
     *
     * @return list<array{
     *     Location: string,
     *     Description: string,
     *     Type: string,
     *     Result: bool,
     *     Severity?: string
     * }>
     */
    public static function testReport(array $checks, string $structure): array
    {
        $testReport = [];
        foreach ($checks as $recorded) {
            $check = $recorded->check;
            $entry = [
                'Location'    => $check->location?->toShortString() ?? $check->profilePath ?? $structure,
                'Description' => $check->description,
                'Type'        => $check->type,
                'Result'      => $check->result,
            ];
            if ($recorded->finding !== null) {
                $entry['Severity'] = $recorded->finding->severity->value;
            }
            $testReport[] = $entry;
        }

        return $testReport;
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
        $children = $this->profiled->childrenOf($occurrence);
        $nodes = array_map(static fn (ChildNode $child): StructureNode => $child->node, $children);
        $next = 0; // Children before $next are walked.
        $entries = [];

        foreach ($occurrence->items as $item) {
            if ($item instanceof UnplacedSegment) {
                $entries[] = $this->unplaced($item);
                continue;
            }

            $index = array_search($item->node, $nodes, true);
            if (!is_int($index)) {
                throw new \LogicException("Node {$item->node->name} is not a child of {$occurrence->node->name}.");
            }
            for (; $next < $index; $next++) {
                $this->absent($children[$next]);
            }
            $next = max($next, $index + 1);

            $child = $children[$index];
            $entries[] = $item instanceof GroupOccurrence
                ? $this->group($item, $child->checks(), count($child->occurrences))
                : $this->segment($item, $child->checks(), count($child->occurrences));
        }

        for (; $next < count($children); $next++) {
            $this->absent($children[$next]);
        }

        return $entries;
    }

    /**
     * Add the ValidationReport entries of a child node absent from a group occurrence.
     *
     * @param ChildNode $child
     *
     * @return void
     */
    private function absent(ChildNode $child): void
    {
        $node = $child->node;
        $checks = $child->checks();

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
     * @param list<RecordedCheck> $nodeChecks Checks of its node,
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
            static fn (RecordedCheck $entry): bool => $entry->check->profilePath === $occurrence->path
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
     * @param list<RecordedCheck> $nodeChecks Checks of its node,
     *        recorded on the occurrence that holds it.
     * @param int $count Number of occurrences of its node in that occurrence.
     *
     * @return array<string, mixed> Its Profiled message entry.
     */
    private function segment(SegmentOccurrence $occurrence, array $nodeChecks, int $count): array
    {
        $node = $occurrence->node;
        // Spread operator (...): puts the elements of each array one after the other, as array_merge() does for lists.
        $checks = [...$this->profiled->checksOf($occurrence), ...$nodeChecks];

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
        $checks = $this->profiled->checksOf($item);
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
     * @param list<RecordedCheck> $checks Checks of the segment.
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
        $fields = [];
        $found = $item->segment->countFields();
        foreach ($this->profiled->fieldsOf($item) as $field) {
            $entries = $this->field($item, $field, $report);
            if ($field->position <= $found) {
                $fields[$field->position] = $entries;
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
     * @param FieldElement $field
     * @param bool $report Whether the field goes in the ValidationReport.
     *
     * @return list<array<string, mixed>> Its Profiled message entries.
     */
    private function field(SegmentOccurrence|UnplacedSegment $item, FieldElement $field, bool $report): array
    {
        $segment = $item->segment->getName();
        $position = $field->position;
        $definition = $field->field?->definition;

        $repetitions = $field->repetitions;
        if ($repetitions === []) {
            $repetitions = [null];
        }

        $entries = [];
        foreach ($repetitions as $repetition) {
            // Spread operator (...): puts the elements of each array one after the other, as array_merge() does for lists.
            $checks = $repetition === null
                ? $field->checks()
                : [...$field->checks(), ...$repetition->checks()];
            $raw = $repetition->raw ?? '';
            $name = $definition->id ?? "$segment.$position";
            $locName = ($repetition ?? $field)->location->toShortString();

            if ($report && ($field->field !== null || $raw !== '')) {
                $this->report[] = [
                    'type'            => 'Field',
                    'location'        => $locName,
                    'name'            => $name,
                    'longName'        => $definition->longName ?? 'Not defined field',
                    'usage'           => $field->field?->usage->value ?? '',
                    'card'            => $field->field?->cardinality->toString() ?? '',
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
            if ($repetition !== null) {
                $components = $this->components($repetition, $report);
                if ($components !== []) {
                    $entry['components'] = $components;
                }
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * Walk the components of a field repetition.
     *
     * @param RepetitionElement $repetition
     * @param bool $report Whether the components go in the ValidationReport.
     *
     * @return array<int, array<string, mixed>> Its Profiled message entries,
     *         by position; empty when the repetition has no components in the tree.
     */
    private function components(RepetitionElement $repetition, bool $report): array
    {
        $entries = [];
        foreach ($repetition->components as $component) {
            $checks = $component->checks();
            if ($report) {
                $this->report[] = $this->leafEntry('Component', $component->location, $component->definition, $component->raw, $checks);
            }
            if ($component->value === null) {
                continue;
            }

            $entry = $this->arrayEntry('component', $component->location, $component->definition, $component->raw, $checks);
            $subComponents = $this->subComponents($component, $report);
            if ($subComponents !== []) {
                $entry['subcomponents'] = $subComponents;
            }
            $entries[$component->position] = $entry;
        }

        return $entries;
    }

    /**
     * Walk the sub-components of a component.
     *
     * @param ComponentElement $component
     * @param bool $report Whether the sub-components go in the ValidationReport.
     *
     * @return array<int, array<string, mixed>> Its Profiled message entries,
     *         by position; empty when the component has no sub-components in the tree.
     */
    private function subComponents(ComponentElement $component, bool $report): array
    {
        $entries = [];
        foreach ($component->subComponents as $subComponent) {
            $checks = $subComponent->checks();
            if ($report) {
                $this->report[] = $this->leafEntry('SubComponent', $subComponent->location, $subComponent->definition, $subComponent->raw, $checks);
            }
            if ($subComponent->value !== null) {
                $entries[$subComponent->position] = $this->arrayEntry('subcomponent', $subComponent->location, $subComponent->definition, $subComponent->raw, $checks);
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
     * @param list<RecordedCheck> $checks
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
     * @param list<RecordedCheck> $checks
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
     * @param list<RecordedCheck> $checks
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
     * Get the comments of an element: the descriptions of its checks.
     *
     * @param list<RecordedCheck> $checks
     */
    private static function comments(array $checks): string
    {
        return implode(' ', array_map(
            static fn (RecordedCheck $entry): string => $entry->check->description,
            $checks
        ));
    }

    /**
     * Get the highest severity of the findings of checks.
     *
     * @param list<RecordedCheck> $checks
     */
    private function severity(array $checks): ?Severity
    {
        $rank = [Severity::Info->value => 1, Severity::Warning->value => 2, Severity::Error->value => 3];
        $highest = null;
        foreach ($checks as $entry) {
            $severity = $entry->finding?->severity;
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
