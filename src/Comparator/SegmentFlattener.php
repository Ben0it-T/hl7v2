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
     * @param Location $location Location of the segment.
     *
     * @return array{
     *     elements: array<string, array{location: Location, parent: ?string, empty: bool}>,
     *     values: array<string, string>
     * } Elements by key; Raw values of the non-empty sub-components by key.
     */
    public function flatten(Segment $segment, Location $location): array
    {
        $name = $location->segment;
        $rank = $location->segmentRank;

        /** @var array<string, Location> $locations */
        $locations = ['' => $location];
        /** @var array<string, ?string> $parents */
        $parents = ['' => null];
        $nonEmpty = [];
        $values = [];

        foreach (array_values($segment->getFields()) as $f => $field) {
            $fieldNumber = $f + 1;
            $fieldKey = "-{$fieldNumber}";
            $locations[$fieldKey] = new Location($name, $rank, $fieldNumber);
            $parents[$fieldKey] = '';

            foreach (array_values($field->getRepeats()) as $r => $repeat) {
                $repetition = $r + 1;
                $repeatKey = "{$fieldKey}[{$repetition}]";
                $locations[$repeatKey] = new Location($name, $rank, $fieldNumber, $repetition);
                $parents[$repeatKey] = $fieldKey;

                foreach (array_values($repeat->getComponents()) as $c => $component) {
                    $componentNumber = $c + 1;
                    $componentKey = "{$repeatKey}.{$componentNumber}";
                    $locations[$componentKey] = new Location($name, $rank, $fieldNumber, $repetition, $componentNumber);
                    $parents[$componentKey] = $repeatKey;

                    foreach (array_values($component->getSubComponents()) as $s => $subComponent) {
                        $subComponentNumber = $s + 1;
                        $subComponentKey = "{$componentKey}.{$subComponentNumber}";
                        $locations[$subComponentKey] = new Location(
                            $name,
                            $rank,
                            $fieldNumber,
                            $repetition,
                            $componentNumber,
                            $subComponentNumber
                        );
                        $parents[$subComponentKey] = $componentKey;

                        $value = $subComponent->getRawValue();
                        if ($value !== '') {
                            $values[$subComponentKey] = $value;
                            // A value makes the sub-component and all its ancestors non-empty.
                            for ($key = $subComponentKey; $key !== null; $key = $parents[$key]) {
                                $nonEmpty[$key] = true;
                            }
                        }
                    }
                }
            }
        }

        $elements = [];
        foreach ($locations as $key => $elementLocation) {
            $elements[$key] = [
                'location' => $elementLocation,
                'parent'   => $parents[$key],
                'empty'    => !isset($nonEmpty[$key]),
            ];
        }

        return ['elements' => $elements, 'values' => $values];
    }
}
