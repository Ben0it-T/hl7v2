<?php
declare(strict_types=1);

namespace HL7v2\Validation\Element;

use HL7v2\Model\Component;
use HL7v2\Model\Location;
use HL7v2\Profile\Definition\ComponentDefinition;
use HL7v2\Profile\Definition\DataTypeDefinition;
use HL7v2\Validation\Element\Element;
use HL7v2\Validation\Element\SubComponentElement;
use HL7v2\Validation\Structure\SegmentOccurrence;
use HL7v2\Validation\Structure\UnplacedSegment;

/**
 * A component of a field repetition: a component of the data type (present
 * or not), or a component of the message beyond it.
 */
final class ComponentElement extends Element
{
    /**
     * @param SegmentOccurrence|UnplacedSegment $segment
     * @param Location $location Location of the component (PID[1]-3[2].5).
     * @param int $position Component position (1-based).
     * @param ComponentDefinition|null $definition Null beyond the data type.
     * @param DataTypeDefinition|null $dataType Data type of the component; null without definition.
     * @param Component|null $value Null when the repetition stops before it.
     * @param string $raw Raw value; empty when absent.
     * @param list<SubComponentElement> $subComponents Sub-components of its
     *        data type, then those of the message beyond them; empty without
     *        a value, or for a primitive (or unknown) data type with a single
     *        sub-component.
     */
    public function __construct(
        SegmentOccurrence|UnplacedSegment $segment,
        Location $location,
        public readonly int $position,
        public readonly ?ComponentDefinition $definition,
        public readonly ?DataTypeDefinition $dataType,
        public readonly ?Component $value,
        public readonly string $raw,
        public readonly array $subComponents
    ) {
        parent::__construct($segment, $location);
    }
}
