<?php
declare(strict_types=1);

namespace HL7v2\Validation\Element;

use HL7v2\Model\Component;
use HL7v2\Model\FieldRepeat;
use HL7v2\Model\Location;
use HL7v2\Model\Message;
use HL7v2\Profile\Definition\DataTypeDefinition;
use HL7v2\Profile\Definition\SegmentDefinition;
use HL7v2\Profile\Definition\SegmentField;
use HL7v2\Profile\ProfileDirectory;
use HL7v2\Serializer\HL7StringSerializer;
use HL7v2\Validation\Element\ComponentElement;
use HL7v2\Validation\Element\FieldElement;
use HL7v2\Validation\Element\RepetitionElement;
use HL7v2\Validation\Element\SubComponentElement;
use HL7v2\Validation\Element\VariesType;
use HL7v2\Validation\ProfiledMessage;
use HL7v2\Validation\Structure\SegmentOccurrence;
use HL7v2\Validation\Structure\UnplacedSegment;
use HL7v2\Validation\Value\Presence;

/**
 * Builds the elements of a segment element, before any check: its fields,
 * their repetitions, components and sub-components, each with its
 * definition and its value. Judges nothing.
 *
 * - Fields: those of the segment definition, present or not, then those of
 *   the message beyond them; a not defined segment has only those of the message.
 * - Repetitions: those of the message.
 * - Children of a repetition with a value (components), or of a component
 *   with a value (sub-components): those of its data type, present or not,
 *   then those of the message beyond them, named by no definition; none for
 *   a primitive or unknown data type with a single child in the message.
 * The data type of a varies field (OBX-5) is the one it takes when one of
 * its repetitions has a value (VariesType).
 */
final class SegmentElementBuilder
{
    private HL7StringSerializer $serializer;

    /**
     * @param ProfileDirectory $directory Data types of the profile.
     * @param Message $message The message: its separators, for the Raw values.
     */
    public function __construct(
        private readonly ProfileDirectory $directory,
        private readonly Message $message
    ) {
        $this->serializer = new HL7StringSerializer();
    }

    /**
     * Build the fields of each segment element of a Profiled message, a not
     * defined segment included, and keep them in it.
     *
     * @param ProfiledMessage $profiled
     *
     * @return void
     */
    public function build(ProfiledMessage $profiled): void
    {
        foreach ($profiled->root->segments() as $item) {
            $node = $item instanceof SegmentOccurrence ? $item->node : $item->nearest;
            $profiled->attachFields($item, $this->fields($item, $node?->definition, $profiled->rankOf($item->position)));
        }
    }

    /**
     * Build the fields of a segment element.
     *
     * @param SegmentOccurrence|UnplacedSegment $item
     * @param SegmentDefinition|null $definition Definition of its node, or
     *        nearest definition; null for a not defined segment.
     * @param int $rank Rank of the segment among those of the same name.
     *
     * @return list<FieldElement> By position, from field 1.
     */
    private function fields(SegmentOccurrence|UnplacedSegment $item, ?SegmentDefinition $definition, int $rank): array
    {
        $defined = [];
        foreach ($definition->fields ?? [] as $field) {
            $defined[$field->position] = $field;
        }

        $fields = [];
        $last = max($item->segment->countFields(), count($defined));
        for ($position = 1; $position <= $last; $position++) {
            $fields[] = $this->field($item, $position, $defined[$position] ?? null, $rank);
        }

        return $fields;
    }

    /**
     * Build one field and its repetitions.
     */
    private function field(SegmentOccurrence|UnplacedSegment $item, int $position, ?SegmentField $field, int $rank): FieldElement
    {
        $segment = $item->segment;
        $value = $segment->getField($position);
        $location = new Location($segment->getName(), $rank, $position);

        $varies = null;
        $type = null;
        if ($field !== null) {
            if ($field->definition->dataType === 'varies') {
                $varies = VariesType::of($segment, $position, $this->directory);
                $valued = array_filter(
                    $value?->getRepeats() ?? [],
                    static fn (FieldRepeat $repeat): bool => Presence::ofRepeat($repeat) === Presence::Valued
                );
                $type = $valued === [] ? null : $varies->type;
            } else {
                $type = $this->directory->dataType($field->definition->dataType);
            }
        }

        $repetitions = [];
        foreach ($value?->getRepeats() ?? [] as $index => $repeat) {
            $repLocation = new Location($location->segment, $rank, $position, $index + 1);
            $raw = $this->serializer->serializeFieldRepeat($repeat, $this->message);
            $repetitions[] = new RepetitionElement(
                $item, $repLocation, $repeat, $raw,
                $raw === '' ? [] : $this->components($item, $repeat, $type, $repLocation)
            );
        }

        return new FieldElement($item, $location, $position, $field, $type, $varies, $value, $repetitions);
    }

    /**
     * Build the components of a repetition with a value.
     *
     * @return list<ComponentElement>
     */
    private function components(
        SegmentOccurrence|UnplacedSegment $item,
        FieldRepeat $repeat,
        ?DataTypeDefinition $type,
        Location $location
    ): array {
        $found = $repeat->countComponents();
        $defined = $type === null || $type->isPrimitive() ? [] : $type->components;
        if ($defined === [] && $found <= 1) {
            return [];
        }

        $components = [];
        $last = max(count($defined), $found);
        for ($position = 1; $position <= $last; $position++) {
            $component = $repeat->getComponent($position);
            $definition = $defined[$position - 1] ?? null;
            $componentLocation = new Location(
                $location->segment, $location->segmentRank, $location->field, $location->repetition, $position
            );
            $raw = $component === null ? '' : $this->serializer->serializeComponent($component, $this->message);
            $componentType = $definition === null ? null : $this->directory->dataType($definition->dataType);

            $components[] = new ComponentElement(
                $item, $componentLocation, $position, $definition, $componentType, $component, $raw,
                $component === null || $raw === '' ? [] : $this->subComponents($item, $component, $componentType, $componentLocation)
            );
        }

        return $components;
    }

    /**
     * Build the sub-components of a component with a value.
     *
     * @return list<SubComponentElement>
     */
    private function subComponents(
        SegmentOccurrence|UnplacedSegment $item,
        Component $component,
        ?DataTypeDefinition $type,
        Location $location
    ): array {
        $found = $component->countSubComponents();
        $defined = $type === null || $type->isPrimitive() ? [] : $type->components;
        if ($defined === [] && $found <= 1) {
            return [];
        }

        $subComponents = [];
        $last = max(count($defined), $found);
        for ($position = 1; $position <= $last; $position++) {
            $subComponent = $component->getSubComponent($position);
            $subComponents[] = new SubComponentElement(
                $item,
                new Location(
                    $location->segment, $location->segmentRank, $location->field, $location->repetition,
                    $location->component, $position
                ),
                $position,
                $defined[$position - 1] ?? null,
                $subComponent,
                $subComponent?->getRawValue() ?? ''
            );
        }

        return $subComponents;
    }
}
