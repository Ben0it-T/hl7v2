<?php
declare(strict_types=1);

namespace HL7v2\Comparator;

use HL7v2\Model\Location;
use HL7v2\Model\Segment;

/**
 * Flatten a segment into its elements and its values.
 *
 * Every element present is listed, empty or not, in message order: segment,
 * field, repetition, component, sub-component. Every index is counted from
 * 1. The keys give the position in the segment, without its name and rank,
 * so that they are the same in two messages. A field and its first
 * repetition have different keys.
 *
 * Element keys:
 *     (empty)     segment
 *     -3          field
 *     -3[2]       repetition
 *     -3[2].4     component
 *     -3[2].4.1   sub-component
 *
 * Example, for the segment PID|1||100001^^^HOSP
 *
 * elements (key: parent, empty):
 *     (empty)     null       no
 *     -1          (empty)    no
 *     -1[1]       -1         no
 *     -1[1].1     -1[1]      no
 *     -1[1].1.1   -1[1].1    no
 *     -2          (empty)    yes   (empty field)
 *     -2[1]       -2         yes
 *     ...
 *     -3[1].2.1   -3[1].2    yes   (empty component)
 *     ...
 *
 * values (Raw values of the non-empty sub-components):
 *     -1[1].1.1 => '1'
 *     -3[1].1.1 => '100001'
 *     -3[1].4.1 => 'HOSP'
 */
final class SegmentFlattener
{
    /**
     * Flatten a segment into its elements and its values.
     *
     * @param Segment $segment
     *
     * @return array{
     *     elements: array<string, array{parent: ?string, empty: bool}>,
     *     values: array<string, string>
     * } Elements by key; Raw values of the non-empty sub-components by key.
     */
    public function flatten(Segment $segment): array
    {
        $elements = ['' => ['parent' => null, 'empty' => true]];
        $values = [];

        foreach (array_values($segment->getFields()) as $f => $field) {
            $fieldKey = '-' . ($f + 1);
            $elements[$fieldKey] = ['parent' => '', 'empty' => true];

            foreach (array_values($field->getRepeats()) as $r => $repeat) {
                $repeatKey = $fieldKey . '[' . ($r + 1) . ']';
                $elements[$repeatKey] = ['parent' => $fieldKey, 'empty' => true];

                foreach (array_values($repeat->getComponents()) as $c => $component) {
                    $componentKey = $repeatKey . '.' . ($c + 1);
                    $elements[$componentKey] = ['parent' => $repeatKey, 'empty' => true];

                    foreach (array_values($component->getSubComponents()) as $s => $subComponent) {
                        $subComponentKey = $componentKey . '.' . ($s + 1);
                        $value = $subComponent->getRawValue();
                        $elements[$subComponentKey] = ['parent' => $componentKey, 'empty' => $value === ''];
                        if ($value !== '') {
                            $values[$subComponentKey] = $value;
                            // A value makes all the ancestors of the sub-component non-empty.
                            $elements[$componentKey] = ['parent' => $repeatKey, 'empty' => false];
                            $elements[$repeatKey] = ['parent' => $fieldKey, 'empty' => false];
                            $elements[$fieldKey] = ['parent' => '', 'empty' => false];
                            $elements[''] = ['parent' => null, 'empty' => false];
                        }
                    }
                }
            }
        }

        return ['elements' => $elements, 'values' => $values];
    }

    /**
     * Get the values of a segment only (same keys as flatten()).
     *
     * @param Segment $segment
     *
     * @return array<string, string> Raw values of the non-empty sub-components by key.
     */
    public function values(Segment $segment): array
    {
        $values = [];
        foreach (array_values($segment->getFields()) as $f => $field) {
            foreach (array_values($field->getRepeats()) as $r => $repeat) {
                foreach (array_values($repeat->getComponents()) as $c => $component) {
                    foreach (array_values($component->getSubComponents()) as $s => $subComponent) {
                        $value = $subComponent->getRawValue();
                        if ($value !== '') {
                            $values['-' . ($f + 1) . '[' . ($r + 1) . '].' . ($c + 1) . '.' . ($s + 1)] = $value;
                        }
                    }
                }
            }
        }

        return $values;
    }

    /**
     * Get the location of an element from its key.
     *
     * The levels absent from the key stay null: a field and its first
     * repetition have different locations.
     *
     * @param Location $segment Location of the segment.
     * @param string $key Key of the element (-3[2].4).
     *
     * @return Location
     */
    public function locate(Location $segment, string $key): Location
    {
        if ($key === '') {
            return $segment;
        }

        $indexes = array_map('intval', preg_split('/\D+/', $key, -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return new Location(
            $segment->segment,
            $segment->segmentRank,
            $indexes[0] ?? null,
            $indexes[1] ?? null,
            $indexes[2] ?? null,
            $indexes[3] ?? null
        );
    }
}
