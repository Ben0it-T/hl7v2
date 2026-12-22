<?php
declare(strict_types=1);

namespace HL7v2\Validation\Content;

use HL7v2\Model\Component;
use HL7v2\Model\Field;
use HL7v2\Model\FieldRepeat;
use HL7v2\Model\Message;
use HL7v2\Model\SubComponent;
use HL7v2\Profile\Definition\ComponentDefinition;
use HL7v2\Profile\Definition\DataTypeDefinition;
use HL7v2\Profile\Definition\SegmentDefinition;
use HL7v2\Profile\Definition\SegmentField;
use HL7v2\Profile\Definition\TableType;
use HL7v2\Profile\Definition\Usage;
use HL7v2\Profile\ProfileDirectory;
use HL7v2\Serializer\HL7StringSerializer;
use HL7v2\Validation\Check;
use HL7v2\Validation\CheckRecorder;
use HL7v2\Validation\Content\LeafTable;
use HL7v2\Validation\Element\ComponentElement;
use HL7v2\Validation\Element\Element;
use HL7v2\Validation\Element\FieldElement;
use HL7v2\Validation\Element\RepetitionElement;
use HL7v2\Validation\Element\SubComponentElement;
use HL7v2\Validation\Element\VariesType;
use HL7v2\Validation\FindingType;
use HL7v2\Validation\ProfiledMessage;
use HL7v2\Validation\Structure\SegmentOccurrence;
use HL7v2\Validation\Value\DisplayableText;
use HL7v2\Validation\Value\EscapePolicy;
use HL7v2\Validation\Value\Presence;
use HL7v2\Validation\Value\PrimitiveValidators;
use HL7v2\Validation\Value\TableMembership;

/**
 * Judges the content of the segments of a Profiled message, in message
 * order, against the definition of each segment:
 * - a placed segment against the definition of its node (with the field
 *   overrides of the message);
 * - a not expected segment against its nearest definition;
 * - a not defined segment is not judged: it has no definition.
 *
 * Usage, at every level (field, component, sub-component):
 * - not present: requiredAbsent if R (no second finding for its minimum);
 *   otherwise no finding, the minimum of C and CE depending on a condition
 *   that is not evaluated;
 * - present (an Explicit null included): notAllowedPresent if X, and
 *   nothing more on that element; W, B, C or CE: one finding.
 *
 * For each field of the definition: its usage; the count of repetitions,
 * as received up to the last one present (an empty repetition in the middle
 * counts, an empty one at the end does not: HL7 v2.5 section 2.6.1.1, a
 * sender writes a repetition separator after each occurrence but the last
 * populated one): beyond the maximum, or under the minimum of an R field; then
 * each repetition with a value: its HL7 length, counted on its Raw value
 * without its elements in excess (they have their own finding), and
 * its content according to the data type of the field.
 *
 * Content of a value, according to its data type (dataTypes.json):
 * - composite: each component of the type, its usage and HL7 length; a
 *   component with a value and of a composite type: each sub-component, its
 *   usage and HL7 length;
 * - a composite type at the sub-component level cannot be split further
 *   (no separator is left): the value of the sub-component is the first
 *   component of its type, judged by the rules of that component (usage,
 *   HL7 length); the other components cannot be sent and are not judged.
 *   A TS in a DR stays a TS, its value is its TS.1;
 * - primitive (the leaf): the escape sequences of its Raw value, well formed
 *   and allowed by its data type; then its data type: the text types (ST,
 *   TX, FT, GTS, ID, IS, TN) by the characters written outside the escape
 *   sequences (displayable only), any other type by the validator of the
 *   type on the Decoded value (a type without validator gives
 *   noDatatypeValidator); then its table, on the Decoded value.
 *   The leaf of a primitive field or component is its first sub-component;
 *   what follows it is in excess.
 * An Explicit null, or an element without value, has nothing below it to judge.
 *
 * Elements in excess (elementInExcess, one finding per element, its content
 * not judged): an element present (an Explicit null included) at a position
 * the definition does not have: a field beyond the last field of the
 * segment; a component beyond the components of a composite, or after the
 * first one of a primitive field; a sub-component beyond the components of a
 * composite component, or after the first one of a primitive component. HL7
 * asks a receiving application to ignore them (HL7 v2.5 section 2.6.2); a
 * profile does not allow them, as an X element (section 2.12). A composite at
 * the sub-component level has no separator left: nothing is in excess there.
 *
 * A varies field takes the data type named by another field of its segment:
 * OBX-5 the data type of OBX-2 (HL7 v2.5 section 7.4.2.5, "An observation
 * value is always represented as the data type specified in OBX-2"; the same
 * in v2.3 to v2.4). With a value, it is judged as a field of that type. The
 * data type is undetermined (variesUndetermined, and nothing judged below the
 * repetitions, their length aside) when that field is empty, when its value
 * is not a data type of the profile directory, or when no field gives the
 * data type. A value of OBX-2 outside table 0125 is judged by the table check
 * of OBX-2 itself; a data type of the profile directory is used even then.
 *
 * Table of a leaf: the table of its element in the profile, else the table
 * passed down by its parent; the table of a composite is not checked, except
 * for a coded element, CE, CNE or CWE (HL7 v2.5 sections 2.A.6, 2.A.8,
 * 2.A.13; HL7 v2.4 sections 2.9.3, 2.9.8, 2.9.11):
 * - component 1 against the table its coding system (component 3)
 *   designates: HL7nnnn is table nnnn, a table id of the profile is that
 *   table, any other coding system (an external terminology, LN, I10, SCT;
 *   or a local code set, L, 99zzz) is not a table of the profile and
 *   component 1 is not checked (tableUnavailable, as a table absent from the
 *   profile); component 3 empty means the HL7 coding system: the table of
 *   the element;
 * - component 4 against the table its coding system (component 6)
 *   designates, in the same way; component 6 empty: not checked;
 * - a coded element at the sub-component level has no component 3: the
 *   table of the element.
 * Outcome, value not in the table:
 * - CNE, "coded with no exceptions" (the table "may not be extended with
 *   local values"): tableClosed, whatever the type of the table; no local
 *   code (Z...); a local coding system (L, 99zzz) in component 3 is not
 *   allowed either (tableClosed);
 * - otherwise, a table closed by the profile (rules.json): tableClosed;
 * - CWE, "coded with exceptions" (the table "may be extended with local
 *   values"): tableUser, whatever the type of the table;
 * - otherwise according to the type of the table: tableHL7, tableUser.
 * A local code (Z...) is accepted in the tables of localCodeTables, except
 * for a CNE; a table absent from the profile, or without codes, gives
 * tableUnavailable. An empty component 1 of a CWE (text only) is not
 * checked: the leaf has no value.
 *
 * Each check is attached, with its finding, to the element it is made on
 * (FieldElement, RepetitionElement, ComponentElement, SubComponentElement),
 * and only to it; its Location gives the element (PID[1]-3, PID[1]-3[2],
 * PID[1]-5.10, PID[1]-5.10.1).
 */
final class ContentChecker
{
    /**
     * Recorder of the checks of the current call to check().
     */
    private CheckRecorder $recorder;

    /**
     * Descriptions of the checks of the current call to check(), each kept
     * once: a few hundred texts are shared by tens of thousands of checks.
     *
     * @var array<string, string>
     */
    private array $descriptions = [];

    /**
     * Message of the current call to check(): separators and escape sequences.
     */
    private Message $message;

    private HL7StringSerializer $serializer;

    private EscapePolicy $escapePolicy;

    private PrimitiveValidators $validators;

    private TableMembership $tables;

    private DisplayableText $displayable;

    /**
     * Coded data types: their component 1 and 4 are checked against the table
     * their coding system designates.
     */
    private const CODED_TYPES = ['CE', 'CNE', 'CWE'];

    /**
     * Symbolic maximum length of a field whose data type varies (HL7 v2.4 2.7.2,
     * v2.5 2.5.3.2: "the symbolic number 99999"): not a maximum, the length is
     * that of the data type the field takes.
     */
    private const VARIABLE_LENGTH = 99999;

    /**
     * @param ProfileDirectory $directory Profile directory of the message
     *        profile: definitions of the data types, tables and rules.
     */
    public function __construct(
        private readonly ProfileDirectory $directory
    ) {
        $this->serializer = new HL7StringSerializer();
        $this->escapePolicy = new EscapePolicy();
        $this->validators = PrimitiveValidators::standard();
        $this->tables = new TableMembership();
        $this->displayable = new DisplayableText();
    }

    /**
     * Check the content of each segment of a Profiled message, and attach
     * each check to the element it is made on, each finding to its segment
     * element.
     *
     * @param ProfiledMessage $profiled Profiled message given by
     *        StructureChecker::check(), with the elements of each segment
     *        (SegmentElementBuilder::build()).
     * @param Message $message The message the tree was built from.
     * @param CheckRecorder $recorder Records each check (TestReport entry, Finding).
     *
     * @return void
     */
    public function check(ProfiledMessage $profiled, Message $message, CheckRecorder $recorder): void
    {
        $this->message = $message;
        $this->recorder = $recorder;
        $this->descriptions = [];

        foreach ($profiled->root->segments() as $item) {
            $node = $item instanceof SegmentOccurrence ? $item->node : $item->nearest;
            if ($node === null) {
                continue; // Not defined segment: no definition to judge it against.
            }
            $this->checkSegment($node->definition, $profiled->fieldsOf($item));
        }
    }

    /**
     * Record a check, and attach it, with its finding, to the element it is made on.
     *
     * @param Element $element
     * @param Check $check
     *
     * @return void
     */
    private function record(Element $element, Check $check): void
    {
        $element->attachCheck($this->recorder->record($check));
    }

    /**
     * Check the fields of a segment against a segment definition.
     *
     * @param SegmentDefinition $definition Definition of its node, or nearest definition.
     * @param list<FieldElement> $fields Fields of the segment element.
     *
     * @return void
     */
    private function checkSegment(SegmentDefinition $definition, array $fields): void
    {
        foreach ($fields as $field) {
            if ($field->field !== null) {
                $this->checkField($field, $field->field);
            }
        }

        $defined = count($definition->fields);
        foreach ($fields as $field) {
            if ($field->position > $defined
                && $field->value !== null
                && Presence::ofField($field->value) !== Presence::NotPresent
            ) {
                $this->recordExcess($field, 'Field', "segment {$definition->name} has $defined field(s)");
            }
        }
    }

    /**
     * Check one field: usage, count of repetitions, then the length and the
     * content of each repetition with a value.
     *
     * @param FieldElement $element
     * @param SegmentField $field Field at its position in the segment definition.
     *
     * @return void
     */
    private function checkField(FieldElement $element, SegmentField $field): void
    {
        $definition = $field->definition;
        $label = "Field '{$definition->longName}' ({$definition->id})";
        $value = $element->value;

        $presence = $value === null ? Presence::NotPresent : Presence::ofField($value);
        if (!$this->checkUsage($element, $field->usage, $presence, $label) || $value === null) {
            return;
        }

        $this->checkRepetitionCount($element, $field, self::countRepetitions($value), $label);

        if ($element->varies !== null) {
            $this->checkVariesType($element, $element->varies, $label);
        }
        $type = $element->dataType;
        // MSH-1 (field separator) and MSH-2 (encoding characters) hold the
        // separators and the escape character themselves: their Raw value is
        // not an escaped value (MSH-2 "^~\&" would read as a malformed "\&").
        $escapes = !($element->segment->segment->getName() === 'MSH' && $field->position <= 2);

        foreach ($element->repetitions as $index => $repetition) {
            $repeat = $repetition->value;
            if (Presence::ofRepeat($repeat) !== Presence::Valued) {
                continue;
            }
            $repLabel = $label . ($value->countRepeats() > 1 ? ' (Rep. ' . ($index + 1) . ')' : '');

            if ($definition->maxLength !== null) {
                $this->checkLength(
                    $repetition,
                    $this->definedRepeatRaw($repeat, $type),
                    $definition->maxLength,
                    $repLabel
                );
            }

            if ($type === null) {
                continue;
            }
            if ($type->isPrimitive()) {
                if ($escapes) {
                    $this->checkLeaf(
                        $repetition,
                        $type->name,
                        $repeat->getComponent(1)?->getSubComponent(1),
                        new LeafTable($definition->table),
                        $repLabel
                    );
                    $this->checkExcessComponents($repetition, 1, $type->name);
                }
                continue;
            }
            $this->checkComponents($repetition, $type, $definition->table);
        }
    }

    /**
     * Record the data type of a varies field with a value, given by another
     * field of its segment (OBX-5 by OBX-2).
     *
     * @param FieldElement $element The varies field.
     * @param VariesType $varies How it takes its data type.
     * @param string $label
     *
     * @return void
     */
    private function checkVariesType(FieldElement $element, VariesType $varies, string $label): void
    {
        $valued = array_filter(
            $element->value?->getRepeats() ?? [],
            static fn (FieldRepeat $repeat): bool => Presence::ofRepeat($repeat) === Presence::Valued
        );
        if ($valued === []) {
            return;
        }

        $segment = $element->segment->segment->getName();
        $typePosition = $varies->typeField;
        $name = $varies->name;
        $this->record($element, match (true) {
            $typePosition === null => $this->newCheck($element, 'Datatype', false,
                "$label data type is undetermined: no field gives the data type of a varies field in $segment.",
                FindingType::VariesUndetermined),
            $name === '' => $this->newCheck($element, 'Datatype', false,
                "$label data type is undetermined: $segment-$typePosition is empty.",
                FindingType::VariesUndetermined),
            $varies->type === null => $this->newCheck($element, 'Datatype', false,
                "$label data type is undetermined: $segment-$typePosition value ($name) is not a data type of the profile.",
                FindingType::VariesUndetermined),
            default => $this->newCheck($element, 'Datatype', true,
                "$label data type is $name, given by $segment-$typePosition.", null),
        });

    }

    /**
     * Check the components of a field repetition of a composite type.
     *
     * @param RepetitionElement $repetition Repetition with a value.
     * @param DataTypeDefinition $type Composite type of the field.
     * @param string|null $table Table of the field.
     *
     * @return void
     */
    private function checkComponents(RepetitionElement $repetition, DataTypeDefinition $type, ?string $table): void
    {
        $repeat = $repetition->value;
        $valueAt = static function (int $position) use ($repeat): string {
            $component = $repeat->getComponent($position);

            return $component !== null && Presence::ofComponent($component) === Presence::Valued
                ? $component->getSubComponent(1)?->getDecodedValue() ?? ''
                : '';
        };

        foreach ($repetition->components as $component) {
            if ($component->definition !== null) {
                $this->checkComponent(
                    $component,
                    $component->definition,
                    $this->codedTable($type, $table, $component->position, $valueAt)
                );
            }
        }

        $this->checkExcessComponents($repetition, count($type->components), $type->name);
    }

    /**
     * Check one component: usage, then, with a value, its length and its
     * content (sub-components of a composite, or the leaf of a primitive).
     *
     * @param ComponentElement $element
     * @param ComponentDefinition $definition
     * @param LeafTable $table Table passed down by the field (a CE).
     *
     * @return void
     */
    private function checkComponent(ComponentElement $element, ComponentDefinition $definition, LeafTable $table): void
    {
        $component = $element->value;
        $label = "Component '{$definition->longName}' ({$definition->id})";
        $presence = $component === null ? Presence::NotPresent : Presence::ofComponent($component);
        if (!$this->checkUsage($element, $definition->usage, $presence, $label)
            || $component === null
            || $presence !== Presence::Valued
        ) {
            return;
        }

        $type = $this->dataType($definition->dataType);
        if ($definition->maxLength !== null) {
            $this->checkLength($element, $this->definedComponentRaw($component, $type), $definition->maxLength, $label);
        }

        if ($type->isPrimitive()) {
            $this->checkLeaf(
                $element,
                $type->name,
                $component->getSubComponent(1),
                $definition->table !== null ? new LeafTable($definition->table) : $table,
                $label
            );
            $this->checkExcessSubComponents($element, 1, $type->name);

            return;
        }

        $valueAt = static function (int $position) use ($component): string {
            $subComponent = $component->getSubComponent($position);

            return $subComponent !== null && Presence::ofSubComponent($subComponent) === Presence::Valued
                ? $subComponent->getDecodedValue()
                : '';
        };

        foreach ($element->subComponents as $subComponent) {
            if ($subComponent->definition !== null) {
                $this->checkSubComponent(
                    $subComponent,
                    $subComponent->definition,
                    $this->codedTable($type, $definition->table, $subComponent->position, $valueAt)
                );
            }
        }

        $this->checkExcessSubComponents($element, count($type->components), $type->name);
    }

    /**
     * Check one sub-component: usage, then, with a value, its length and its
     * leaf. A sub-component of a composite type is judged as that type: its
     * value is the first component of the type, judged by the rules of that
     * component; the other components cannot be sent and are not judged.
     *
     * @param SubComponentElement $element
     * @param ComponentDefinition $definition
     * @param LeafTable $table Table passed down by the component (a CE).
     *
     * @return void
     */
    private function checkSubComponent(SubComponentElement $element, ComponentDefinition $definition, LeafTable $table): void
    {
        $subComponent = $element->value;
        $label = "SubComponent '{$definition->longName}' ({$definition->id})";
        $presence = $subComponent === null ? Presence::NotPresent : Presence::ofSubComponent($subComponent);
        if (!$this->checkUsage($element, $definition->usage, $presence, $label)
            || $subComponent === null
            || $presence !== Presence::Valued
        ) {
            return;
        }

        $raw = $subComponent->getRawValue();
        if ($definition->maxLength !== null) {
            $this->checkLength($element, $raw, $definition->maxLength, $label);
        }

        if ($definition->table !== null) {
            $table = new LeafTable($definition->table, null, self::codedType($definition->dataType));
        }
        $type = $this->dataType($definition->dataType);
        while (!$type->isPrimitive()) {
            $first = $type->component(1)
                ?? throw new \LogicException("Data type {$type->name} has no component.");
            $label = "Component '{$first->longName}' ({$first->id}) of $label";
            if (!$this->checkUsage($element, $first->usage, Presence::Valued, $label)) {
                return;
            }
            if ($first->maxLength !== null) {
                $this->checkLength($element, $raw, $first->maxLength, $label);
            }
            if ($first->table !== null) {
                $table = new LeafTable($first->table, null, self::codedType($first->dataType));
            }
            $type = $this->dataType($first->dataType);
        }

        $this->checkLeaf($element, $type->name, $subComponent, $table, $label);
    }

    /**
     * Raw value of a repetition without its elements in excess: the
     * components of its data type, each with the sub-components of its own
     * type (one for a primitive). Elements in excess have their own finding:
     * they do not count in the length too.
     *
     * @param FieldRepeat $repeat
     * @param DataTypeDefinition|null $type Data type of the repetition; null
     *        when undetermined (varies): the whole Raw value.
     *
     * @return string
     */
    private function definedRepeatRaw(FieldRepeat $repeat, ?DataTypeDefinition $type): string
    {
        if ($type === null) {
            return $this->serializer->serializeFieldRepeat($repeat, $this->message);
        }

        $parts = [];
        foreach ($repeat->getComponents() as $index => $component) {
            if ($type->isPrimitive() ? $index > 0 : $index >= count($type->components)) {
                break;
            }
            $componentType = $type->isPrimitive() ? $type : $this->dataType($type->components[$index]->dataType);
            $parts[] = $this->definedComponentRaw($component, $componentType);
        }

        return implode($this->message->getComponentSeparator(), $parts);
    }

    /**
     * Raw value of a component without its sub-components in excess: the
     * components of its data type (one for a primitive).
     *
     * @param Component $component
     * @param DataTypeDefinition $type Data type of the component.
     *
     * @return string
     */
    private function definedComponentRaw(Component $component, DataTypeDefinition $type): string
    {
        $defined = $type->isPrimitive() ? 1 : count($type->components);

        return implode($this->message->getSubComponentSeparator(), array_map(
            static fn (SubComponent $subComponent): string => $subComponent->getRawValue(),
            array_slice($component->getSubComponents(), 0, $defined)
        ));
    }

    /**
     * Record each component of a repetition beyond those of its data type.
     *
     * @param RepetitionElement $repetition
     * @param int $defined Number of components of the data type (1 for a primitive).
     * @param string $dataType Data type of the repetition.
     *
     * @return void
     */
    private function checkExcessComponents(RepetitionElement $repetition, int $defined, string $dataType): void
    {
        foreach ($repetition->components as $component) {
            if ($component->position > $defined
                && $component->value !== null
                && Presence::ofComponent($component->value) !== Presence::NotPresent
            ) {
                $this->recordExcess($component, 'Component', "data type $dataType has $defined component(s)");
            }
        }
    }

    /**
     * Record each sub-component of a component beyond those of its data type.
     *
     * @param ComponentElement $component
     * @param int $defined Number of components of the data type (1 for a primitive).
     * @param string $dataType Data type of the component.
     *
     * @return void
     */
    private function checkExcessSubComponents(ComponentElement $component, int $defined, string $dataType): void
    {
        foreach ($component->subComponents as $subComponent) {
            if ($subComponent->position > $defined
                && $subComponent->value !== null
                && Presence::ofSubComponent($subComponent->value) !== Presence::NotPresent
            ) {
                $this->recordExcess($subComponent, 'SubComponent', "data type $dataType has $defined component(s)");
            }
        }
    }

    /**
     * Record an element in excess.
     *
     * @param Element $element The element in excess.
     * @param string $kind Field, Component or SubComponent.
     * @param string $reason What the definition has.
     *
     * @return void
     */
    private function recordExcess(Element $element, string $kind, string $reason): void
    {
        $this->record($element, $this->newCheck($element, 'Element in excess', false,
            "$kind {$element->location->toShortString()} is in excess: $reason.",
            FindingType::ElementInExcess));
    }

    /**
     * Check the usage of an element against its presence.
     *
     * @param Element $element The element checked.
     * @param Usage $usage
     * @param Presence $presence
     * @param string $label
     *
     * @return bool True when the element is present and allowed: its content
     *              is to be judged.
     */
    private function checkUsage(
        Element $element,
        Usage $usage,
        Presence $presence,
        string $label
    ): bool {
        if ($presence === Presence::NotPresent) {
            $this->record($element, $usage === Usage::Required
                ? $this->newCheck($element, 'Required element', false, "$label is required.", FindingType::RequiredAbsent)
                : $this->newCheck($element, 'Usage', true, "$label usage is {$usage->value}; absent.", null));

            return false;
        }

        if ($usage === Usage::NotSupported) {
            $this->record($element, $this->newCheck($element, 'Element not allowed', false, "$label is not allowed.", FindingType::NotAllowedPresent));

            return false;
        }

        [$type, $finding, $description] = match ($usage) {
            Usage::Withdrawn => ['Element not allowed', FindingType::WithdrawnPresent, "$label is withdrawn and should not be used."],
            Usage::Backward => ['Usage', FindingType::BackwardPresent, "$label is retained for backward compatibility."],
            Usage::Conditional, Usage::ConditionalOrEmpty => ['Conditional', FindingType::ConditionalPresent,
                "$label usage is {$usage->value}: the condition is not evaluated."],
            default => ['Usage', null, "$label usage is {$usage->value}."],
        };
        $this->record($element, $this->newCheck($element, $type, $finding !== FindingType::WithdrawnPresent, $description, $finding));

        return true;
    }

    /**
     * Count of repetitions of a field, as received up to the last one present:
     * the empty repetitions at the end are not counted.
     *
     * @param Field $value
     *
     * @return int
     */
    private static function countRepetitions(Field $value): int
    {
        $count = 0;
        foreach ($value->getRepeats() as $index => $repeat) {
            if (Presence::ofRepeat($repeat) !== Presence::NotPresent) {
                $count = $index + 1;
            }
        }

        return $count;
    }

    /**
     * Check the count of repetitions of a present field, as received up to
     * the last one present.
     * The minimum is judged for an R field only: for C and CE it depends on
     * a condition that is not evaluated, and O, RE, B, W have a minimum of 0.
     *
     * @param Element $element The element checked.
     * @param SegmentField $field
     * @param int $count Repetitions received (at least 1).
     * @param string $label
     *
     * @return void
     */
    private function checkRepetitionCount(
        Element $element,
        SegmentField $field,
        int $count,
        string $label
    ): void {
        $cardinality = $field->cardinality;
        $written = $cardinality->toString();

        $description = match (true) {
            $cardinality->max !== null && $count > $cardinality->max =>
                "$label cardinality is $written. Must have no more than {$cardinality->max} repetition(s) (found $count).",
            $field->usage === Usage::Required && $count < $cardinality->min =>
                "$label cardinality is $written. Must have at least {$cardinality->min} repetition(s) (found $count).",
            default => null,
        };

        $this->record($element, $description === null
            ? $this->newCheck($element, 'Cardinality', true, "$label cardinality is $written. Found $count time(s).", null)
            : $this->newCheck($element, 'Cardinality', false, $description, FindingType::Cardinality));
    }

    /**
     * Check the HL7 length of a Raw value against a maximum length.
     * The symbolic length 99999 is not checked.
     *
     * @param Element $element The element checked.
     * @param string $raw Raw value of the element.
     * @param int $maxLength
     * @param string $label
     *
     * @return void
     */
    private function checkLength(
        Element $element,
        string $raw,
        int $maxLength,
        string $label
    ): void {
        if ($maxLength === self::VARIABLE_LENGTH) {
            return;
        }

        $length = $this->message->getEscapeSequences()->length($raw);
        $result = $length <= $maxLength;

        $this->record($element, $this->newCheck(
            $element,
            'Length',
            $result,
            $result
                ? "$label length ($length) does not exceed the length defined in the message profile ($maxLength)."
                : "$label length ($length) exceeds the length defined in the message profile ($maxLength).",
            $result ? null : FindingType::Length
        ));
    }

    /**
     * Check a leaf (a primitive value): its escape sequences, then its data
     * type and its table.
     *
     * @param Element $element The element checked.
     * @param string $dataType Primitive data type of the leaf.
     * @param SubComponent|null $leaf
     * @param LeafTable $table Table to check the leaf against.
     * @param string $label
     *
     * @return void
     */
    private function checkLeaf(
        Element $element,
        string $dataType,
        ?SubComponent $leaf,
        LeafTable $table,
        string $label
    ): void {
        // The data type of a varies value (OBX-5) is given by another field:
        // it cannot be judged against "varies".
        if ($leaf === null || $dataType === 'varies') {
            return;
        }

        $raw = $leaf->getRawValue();
        $this->checkEscapes($element, $dataType, $raw, $label);
        if ($raw === '') {
            return;
        }

        $value = $leaf->getDecodedValue();
        $this->checkDataType($element, $dataType, $raw, $value, $label);
        $this->checkTable($element, $table, $value, $label);
    }

    /**
     * Check the escape sequences of a leaf: well formed, and allowed by its
     * data type. Recorded only when the Raw value holds the escape character:
     * a value without it has no sequence to judge.
     *
     * @param Element $element The element checked.
     * @param string $dataType Primitive data type of the leaf.
     * @param string $raw Raw value of the leaf.
     * @param string $label
     *
     * @return void
     */
    private function checkEscapes(
        Element $element,
        string $dataType,
        string $raw,
        string $label
    ): void {
        $escapeChar = $this->message->getEscapeChar();
        if ($escapeChar === '' || !str_contains($raw, $escapeChar)) {
            return;
        }

        $scan = $this->message->getEscapeSequences()->scan($raw);

        $malformed = $scan->malformed;
        $this->record($element, $malformed === []
            ? $this->newCheck($element, 'Escape', true, "$label escape sequences are well formed.", null)
            : $this->newCheck($element, 'Escape', false,
                "$label has malformed escape sequence(s): " . implode(', ', $malformed) . '.',
                FindingType::EscapeMalformed));

        $notAllowed = $this->escapePolicy->notAllowed($scan, $dataType);
        $this->record($element, $notAllowed === []
            ? $this->newCheck($element, 'Escape', true, "$label escape sequences are allowed in data type $dataType.", null)
            : $this->newCheck($element, 'Escape', false,
                "$label has escape sequence(s) not allowed in data type $dataType: " . implode(', ', $notAllowed) . '.',
                FindingType::EscapeNotAllowed));
    }

    /**
     * Check a leaf against its data type: a text type by its written
     * characters (an ID or an IS is also checked against its table), any
     * other type by the validator of the type on its Decoded value.
     *
     * @param Element $element The element checked.
     * @param string $dataType Primitive data type of the leaf.
     * @param string $raw Raw value, not empty.
     * @param string $value Decoded value.
     * @param string $label
     *
     * @return void
     */
    private function checkDataType(
        Element $element,
        string $dataType,
        string $raw,
        string $value,
        string $label
    ): void {
        if (in_array($dataType, DisplayableText::DATA_TYPES, true)) {
            $controls = $this->displayable->controlCharacters($this->message->getEscapeSequences()->text($raw));
            $this->record($element, $controls === []
                ? $this->newCheck($element, 'Datatype', true, "$label value has displayable characters only ($dataType).", null)
                : $this->newCheck($element, 'Datatype', false,
                    "$label value has control character(s) " . implode(', ', $controls) . ", not allowed in data type $dataType.",
                    FindingType::Datatype));

            return;
        }

        $validator = $this->validators->get($dataType);
        if ($validator === null) {
            $this->record($element, $this->newCheck($element, 'Datatype', true,
                "$label data type is $dataType: no validator, value not checked.",
                FindingType::NoDatatypeValidator));

            return;
        }

        $reason = $validator->check($value);
        $this->record($element, $reason === null
            ? $this->newCheck($element, 'Datatype', true, "$label value is a valid $dataType.", null)
            : $this->newCheck($element, 'Datatype', false, "$label value is not a valid $dataType: $reason",
                FindingType::Datatype));
    }

    /**
     * Check the Decoded value of a leaf against its table.
     *
     * @param Element $element The element checked.
     * @param LeafTable $table
     * @param string $value Decoded value, not empty.
     * @param string $label
     *
     * @return void
     */
    private function checkTable(
        Element $element,
        LeafTable $table,
        string $value,
        string $label
    ): void {
        if ($table->id === null) {
            if ($table->codingSystem === null) {
                return;
            }
            $this->record($element, $table->codedType === 'CNE' && $this->tables->isLocalCodingSystem($table->codingSystem)
                ? $this->newCheck($element, 'Table', false,
                    "$label value ($value) has the local coding system '{$table->codingSystem}': a CNE allows no local value.",
                    FindingType::TableClosed)
                : $this->newCheck($element, 'Table', true,
                    "$label value ($value) not checked: coding system '{$table->codingSystem}' is not a table of the profile.",
                    FindingType::TableUnavailable));

            return;
        }

        $id = $table->id;
        $source = $table->codingSystem === null ? '' : " (coding system '{$table->codingSystem}')";
        $definition = $this->directory->table($id);
        if ($definition === null || $definition->codes === []) {
            $this->record($element, $this->newCheck($element, 'Table', true,
                "$label value ($value) not checked: table $id$source "
                    . ($definition === null ? 'is not in the profile.' : 'has no codes in the profile.'),
                FindingType::TableUnavailable));

            return;
        }

        $kind = $definition->type->value . ' table';
        $rules = $this->directory->rules;

        if ($this->tables->contains($definition, $value)) {
            $this->record($element, $this->newCheck($element, 'Table', true,
                "$label value ($value) exists in table $id$source ($kind).", null));

            return;
        }

        $cne = $table->codedType === 'CNE';
        $cwe = $table->codedType === 'CWE';

        if (!$cne && $rules->acceptsLocalCodes($id) && preg_match('/^Z[A-Z0-9_]*$/', $value) === 1) {
            $this->record($element, $this->newCheck($element, 'Table', true,
                "$label value ($value) accepted as a local code of table $id$source ($kind).", null));

            return;
        }

        $closed = $rules->isClosedTable($id);
        $this->record($element, $this->newCheck($element, 'Table', false,
            "$label value ($value) not in table $id$source ($kind" . match (true) {
                $cne    => ', closed by the CNE data type',
                $closed => ', closed by the profile',
                $cwe    => '; the CWE data type allows local values',
                default => '',
            } . ').',
            match (true) {
                $cne || $closed                       => FindingType::TableClosed,
                $cwe                                  => FindingType::TableUser,
                $definition->type === TableType::HL7  => FindingType::TableHL7,
                default                               => FindingType::TableUser,
            }));
    }

    /**
     * Table passed down by a composite to one of its components: for a coded
     * element (CE, CNE, CWE), components 1 and 4 against the table their
     * coding system designates (components 3, 6); component 1 against the
     * table of the element when component 3 is empty. Nothing for any other
     * composite, or any other component.
     *
     * @param DataTypeDefinition $type Composite type.
     * @param string|null $table Table of the composite element.
     * @param int $position Position of the component (1-based).
     * @param callable(int): string $valueAt Decoded value of a component of
     *        the composite element, empty when it has no value.
     *
     * @return LeafTable
     */
    private function codedTable(DataTypeDefinition $type, ?string $table, int $position, callable $valueAt): LeafTable
    {
        if (!in_array($type->name, self::CODED_TYPES, true) || ($position !== 1 && $position !== 4)) {
            return LeafTable::none();
        }

        $codedType = self::codedType($type->name);
        $codingSystem = $valueAt($position + 2);
        if ($codingSystem === '') {
            return $position === 1 ? new LeafTable($table, null, $codedType) : LeafTable::none();
        }

        // The alternate components (4 to 6) of a CNE may hold a local code.
        if ($position === 4 && $this->tables->isLocalCodingSystem($codingSystem)) {
            $codedType = null;
        }

        return new LeafTable($this->tableDesignatedBy($codingSystem), $codingSystem, $codedType);
    }

    /**
     * The coded type whose rules judge a value outside its table.
     *
     * @param string $dataType
     *
     * @return string|null CNE or CWE; null for any other data type (a CE included).
     */
    private static function codedType(string $dataType): ?string
    {
        return in_array($dataType, ['CNE', 'CWE'], true) ? $dataType : null;
    }

    /**
     * Table designated by a coding system (table 0396): HL7nnnn is table
     * nnnn; a table id of the profile is that table.
     *
     * @param string $codingSystem Coding system, as received.
     *
     * @return string|null Null when the coding system is not a table of the profile.
     */
    private function tableDesignatedBy(string $codingSystem): ?string
    {
        if (preg_match('/^HL7(\d{4})$/', $codingSystem, $matches) === 1) {
            return $matches[1];
        }

        return $this->directory->table($codingSystem) !== null ? $codingSystem : null;
    }

    /**
     * Get a data type definition of the profile directory.
     *
     * @param string $name
     *
     * @return DataTypeDefinition
     *
     * @throws \LogicException When the profile directory does not define it
     *                         (the loader checks every reference).
     */
    private function dataType(string $name): DataTypeDefinition
    {
        return $this->directory->dataType($name)
            ?? throw new \LogicException("Data type $name is not defined in the profile directory.");
    }

    /**
     * Build a check on an element of a segment, with the positions of the
     * element and of its segment.
     *
     * @param Element $element
     * @param string $type TestReport type.
     * @param bool $result
     * @param string $description
     * @param FindingType|null $finding
     *
     * @return Check
     */
    private function newCheck(
        Element $element,
        string $type,
        bool $result,
        string $description,
        ?FindingType $finding
    ): Check {
        $item = $element->segment;

        return new Check(
            $type, $result, $this->descriptions[$description] ??= $description, $finding, $element->location,
            $item->path === '' ? null : $item->path, $item->position
        );
    }
}
