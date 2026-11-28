<?php
declare(strict_types=1);

namespace HL7v2\Validation\Element;

use HL7v2\Model\FieldRepeat;
use HL7v2\Model\Location;
use HL7v2\Validation\Element\ComponentElement;
use HL7v2\Validation\Element\Element;
use HL7v2\Validation\Structure\SegmentOccurrence;
use HL7v2\Validation\Structure\UnplacedSegment;

/**
 * A repetition of a field in the message. Its checks are those on its value
 * (length, and the leaf of a primitive field).
 */
final class RepetitionElement extends Element
{
    /**
     * @param SegmentOccurrence|UnplacedSegment $segment
     * @param Location $location Location of the repetition (PID[1]-3[2]).
     * @param FieldRepeat $value
     * @param string $raw Raw value of the repetition.
     * @param list<ComponentElement> $components Components of its data type,
     *        then those of the message beyond them; empty without a value, or
     *        for a primitive (or unknown) data type with a single component.
     */
    public function __construct(
        SegmentOccurrence|UnplacedSegment $segment,
        Location $location,
        public readonly FieldRepeat $value,
        public readonly string $raw,
        public readonly array $components
    ) {
        parent::__construct($segment, $location);
    }
}
