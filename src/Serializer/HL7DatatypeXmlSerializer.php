<?php
declare(strict_types=1);

namespace HL7v2\Serializer;

use HL7v2\Validation\Element\ComponentElement;
use HL7v2\Validation\Element\FieldElement;
use HL7v2\Validation\ProfiledMessage;
use HL7v2\Validation\Structure\GroupOccurrence;
use HL7v2\Validation\Structure\SegmentOccurrence;
use HL7v2\Validation\Structure\UnplacedSegment;

/**
 * HL7 datatype-aware XML of a Profiled message, in the structure of the
 * profile used for validation, even when the XML does not conform to the
 * HL7 XSD:
 * - a group of the profile is exported (ADT_A30.PATIENT in IHE PAM FR), a
 *   group the profile does not have is not;
 * - a segment without place (not expected, not defined) is exported where
 *   the message has it;
 * - an element beyond its definition is named after its position: a field
 *   PID.40, a component or sub-component UNKNOWN.n; the fields of a not
 *   defined segment ZZA.n.
 * Empty values are not exported; an element with children is.
 */
class HL7DatatypeXmlSerializer
{
    /**
     * Convert a Profiled message to HL7 datatype-aware XML.
     *
     * @param ProfiledMessage $profiled Profiled message of a validation
     *        (HL7Message::getProfiledTree()).
     * @param bool $includeNamespace Export HL7 XML namespace.
     *
     * @return string
     */
    public function serializeTree(ProfiledMessage $profiled, bool $includeNamespace = true): string
    {
        $rootName = $profiled->root->node->name;
        [$dom, $root] = $this->document($rootName, $includeNamespace);

        $this->appendGroupOccurrence($dom, $root, $profiled, $profiled->root, $rootName);

        return $this->xml($dom);
    }

    /**
     * Convert profiled message to HL7 datatype-aware XML representation.
     *
     * @deprecated Use serializeTree(): the same XML, from the typed
     *             Profiled message (HL7Message::getProfiledTree()).
     *
     * @param array<string, mixed> $profiledMessage Root profiled message group.
     * @param bool $includeNamespace Export HL7 XML namespace.
     *
     * @return string
     */
    public function serialize(array $profiledMessage, bool $includeNamespace = true): string
    {
        $rootName = $profiledMessage['Name'];
        [$dom, $root] = $this->document($rootName, $includeNamespace);

        $this->appendGroup($dom, $root, $profiledMessage, $rootName);

        return $this->xml($dom);
    }

    /**
     * Create the document and its root element.
     *
     * @return array{\DOMDocument, \DOMElement}
     */
    private function document(string $rootName, bool $includeNamespace): array
    {
        $dom = new \DOMDocument(version: '1.0', encoding: 'UTF-8');

        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = true;
        $dom->xmlStandalone = false;

        $root = $includeNamespace
            ? $dom->createElementNS('urn:hl7-org:v2xml', $rootName)
            : $dom->createElement($rootName);
        $dom->appendChild($root);

        return [$dom, $root];
    }

    /**
     * Get the XML of a document.
     */
    private function xml(\DOMDocument $dom): string
    {
        $xml = $dom->saveXML();

        if ($xml === false) {
            throw new \LogicException(
                'Unable to generate XML.'
            );
        }

        return $xml;
    }

    /**
     * Append the items of a group occurrence, in message order.
     *
     * @param \DOMDocument $dom
     * @param \DOMElement $parent
     * @param ProfiledMessage $profiled
     * @param GroupOccurrence $occurrence
     * @param string $rootName Name of the message structure: prefix of the group elements.
     *
     * @return void
     */
    private function appendGroupOccurrence(
        \DOMDocument $dom,
        \DOMElement $parent,
        ProfiledMessage $profiled,
        GroupOccurrence $occurrence,
        string $rootName
    ): void {
        foreach ($occurrence->items as $item) {
            if ($item instanceof GroupOccurrence) {
                $groupElement = $dom->createElement($rootName . '.' . $item->node->name);
                $parent->appendChild($groupElement);
                $this->appendGroupOccurrence($dom, $groupElement, $profiled, $item, $rootName);
                continue;
            }
            $this->appendSegmentElement($dom, $parent, $profiled, $item);
        }
    }

    /**
     * Append a segment element and its fields present in the message.
     *
     * @param \DOMDocument $dom
     * @param \DOMElement $parent
     * @param ProfiledMessage $profiled
     * @param SegmentOccurrence|UnplacedSegment $item
     *
     * @return void
     */
    private function appendSegmentElement(
        \DOMDocument $dom,
        \DOMElement $parent,
        ProfiledMessage $profiled,
        SegmentOccurrence|UnplacedSegment $item
    ): void {
        $segmentElement = $dom->createElement($item->segment->getName());
        $parent->appendChild($segmentElement);

        $found = $item->segment->countFields();
        foreach ($profiled->fieldsOf($item) as $field) {
            if ($field->position <= $found) {
                $this->appendFieldElement($dom, $segmentElement, $item, $field);
            }
        }
    }

    /**
     * Append one XML element for each repetition of a field: with its
     * components when it has some in the message, otherwise its value.
     *
     * @param \DOMDocument $dom
     * @param \DOMElement $parent
     * @param SegmentOccurrence|UnplacedSegment $item
     * @param FieldElement $field
     *
     * @return void
     */
    private function appendFieldElement(
        \DOMDocument $dom,
        \DOMElement $parent,
        SegmentOccurrence|UnplacedSegment $item,
        FieldElement $field
    ): void {
        $name = $field->field->definition->id ?? "{$item->segment->getName()}.{$field->position}";

        foreach ($field->repetitions as $repetition) {
            $components = array_values(array_filter(
                $repetition->components,
                static fn (ComponentElement $component): bool => $component->value !== null
            ));
            if ($components === []) {
                $this->appendValue($dom, $parent, $name, $repetition->raw);
                continue;
            }

            $fieldElement = $dom->createElement($name);
            $parent->appendChild($fieldElement);
            foreach ($components as $component) {
                $this->appendComponentElement($dom, $fieldElement, $component);
            }
        }
    }

    /**
     * Append a component: with its sub-components when it has some in the
     * message, otherwise its value.
     *
     * @param \DOMDocument $dom
     * @param \DOMElement $parent
     * @param ComponentElement $component A component present in the message.
     *
     * @return void
     */
    private function appendComponentElement(\DOMDocument $dom, \DOMElement $parent, ComponentElement $component): void
    {
        $name = $component->definition->id ?? "UNKNOWN.{$component->position}";
        $subComponents = [];
        foreach ($component->subComponents as $subComponent) {
            if ($subComponent->value !== null) {
                $subComponents[] = $subComponent;
            }
        }
        if ($subComponents === []) {
            $this->appendValue($dom, $parent, $name, $component->raw);

            return;
        }

        $componentElement = $dom->createElement($name);
        $parent->appendChild($componentElement);
        foreach ($subComponents as $subComponent) {
            $this->appendValue(
                $dom,
                $componentElement,
                $subComponent->definition->id ?? "UNKNOWN.{$subComponent->position}",
                $subComponent->raw
            );
        }
    }

    /**
     * Append an element with a value; an empty value is not exported.
     */
    private function appendValue(\DOMDocument $dom, \DOMElement $parent, string $name, string $value): void
    {
        if ($value === '') {
            return;
        }

        $element = $dom->createElement($name);
        $element->appendChild($dom->createTextNode($value));
        $parent->appendChild($element);
    }

    /**
     * Append group XML node.
     *
     * @param \DOMDocument $dom
     * @param \DOMElement $parent
     * @param array<string, mixed> $group
     * @param string $rootName
     *
     * @return void
     */
    private function appendGroup(\DOMDocument $dom, \DOMElement $parent, array $group, string $rootName): void
    {
        foreach ($group['segments'] as $element) {

            if ($element['Type'] === 'segment') {
                $this->appendSegment($dom, $parent, $element);
                continue;
            }

            if ($element['Type'] === 'group') {
                $groupElement = $dom->createElement($rootName . '.' . $element['Name']);
                $parent->appendChild($groupElement);

                $this->appendGroup($dom, $groupElement, $element, $rootName);
            }
        }
    }

    /**
     * Append segment XML node.
     *
     * @param \DOMDocument $dom
     * @param \DOMElement $parent
     * @param array<string, mixed> $segment
     *
     * @return void
     */
    private function appendSegment(\DOMDocument $dom, \DOMElement $parent, array $segment): void
    {
        $segmentElement = $dom->createElement($segment['Name']);
        $parent->appendChild($segmentElement);

        foreach ($segment['fields'] as $field) {
            $this->appendField($dom, $segmentElement, $field);
        }
    }

    /**
     * Append field XML node(s).
     *
     * One XML field element is generated for each HL7 field repetition.
     *
     * @param \DOMDocument $dom
     * @param \DOMElement $parent
     * @param array<int, array<string, mixed>> $field
     *
     * @return void
     */
    private function appendField(\DOMDocument $dom, \DOMElement $parent, array $field): void
    {
        foreach ($field as $fieldRepeat) {
            $this->appendFieldRepeat($dom, $parent, $fieldRepeat);
        }
    }

    /**
     * Append field repetition XML node.
     *
     * @param \DOMDocument $dom
     * @param \DOMElement $parent
     * @param array<string, mixed> $fieldRepeat
     *
     * @return void
     */
    private function appendFieldRepeat(\DOMDocument $dom, \DOMElement $parent, array $fieldRepeat): void
    {
        // Composite datatype
        if (isset($fieldRepeat['components'])) {
            $fieldElement = $dom->createElement($fieldRepeat['Name']);
            $parent->appendChild($fieldElement);

            foreach ($fieldRepeat['components'] as $component) {
                $this->appendComponent($dom, $fieldElement, $component);
            }

            return;
        }

        // Simple datatype
        $value = $fieldRepeat['value'] ?? '';

        if ($value === '') {
            return;
        }

        $fieldElement = $dom->createElement($fieldRepeat['Name']);
        $fieldElement->appendChild($dom->createTextNode($value));
        $parent->appendChild($fieldElement);
    }

    /**
     * Append component XML node.
     *
     * Simple empty components are not exported.
     *
     * @param \DOMDocument $dom
     * @param \DOMElement $parent
     * @param array<string, mixed> $component
     *
     * @return void
     */
    private function appendComponent(\DOMDocument $dom, \DOMElement $parent, array $component): void
    {
        // Composite component
        if (isset($component['subcomponents'])) {
            $componentElement = $dom->createElement($component['Name']);
            $parent->appendChild($componentElement);

            foreach ($component['subcomponents'] as $subComponent) {
                $this->appendSubComponent($dom, $componentElement, $subComponent);
            }

            return;
        }

        // Simple component
        $value = $component['value'] ?? '';

        if ($value === '') {
            return;
        }

        $componentElement = $dom->createElement($component['Name']);
        $componentElement->appendChild($dom->createTextNode($value));
        $parent->appendChild($componentElement);
    }

    /**
     * Append sub-component XML node.
     *
     * Empty sub-components are not exported.
     *
     * @param \DOMDocument $dom
     * @param \DOMElement $parent
     * @param array<string, mixed> $subComponent
     *
     * @return void
     */
    private function appendSubComponent(\DOMDocument $dom, \DOMElement $parent, array $subComponent): void
    {
        $value = $subComponent['value'] ?? '';

        if ($value === '') {
            return;
        }

        $subComponentElement = $dom->createElement($subComponent['Name']);
        $subComponentElement->appendChild($dom->createTextNode($value));
        $parent->appendChild($subComponentElement);
    }

}
