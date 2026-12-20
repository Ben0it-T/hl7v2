<?php
declare(strict_types=1);

namespace HL7v2\Validation\Element;

use HL7v2\Model\Location;
use HL7v2\Model\SubComponent;
use HL7v2\Profile\Definition\ComponentDefinition;
use HL7v2\Validation\Element\Element;
use HL7v2\Validation\Structure\SegmentOccurrence;
use HL7v2\Validation\Structure\UnplacedSegment;

/**
 * A sub-component of a component: a component of the data type of the
 * component (present or not), or a sub-component of the message beyond it.
 */
final class SubComponentElement extends Element
{
    /**
     * @param SegmentOccurrence|UnplacedSegment $segment
     * @param Location $location Location of the sub-component (PID[1]-3[2].4.1).
     * @param int $position Sub-component position (1-based).
     * @param ComponentDefinition|null $definition Null beyond the data type.
     * @param SubComponent|null $value Null when the component stops before it.
     * @param string $raw Raw value; empty when absent.
     */
    public function __construct(
        SegmentOccurrence|UnplacedSegment $segment,
        Location $location,
        public readonly int $position,
        public readonly ?ComponentDefinition $definition,
        public readonly ?SubComponent $value,
        public readonly string $raw
    ) {
        parent::__construct($segment, $location);
    }
}
