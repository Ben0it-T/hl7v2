<?php
declare(strict_types=1);

namespace HL7v2\Validation\Element;

use HL7v2\Model\Field;
use HL7v2\Model\Location;
use HL7v2\Profile\Definition\DataTypeDefinition;
use HL7v2\Profile\Definition\SegmentField;
use HL7v2\Validation\Element\Element;
use HL7v2\Validation\Element\RepetitionElement;
use HL7v2\Validation\Element\VariesType;
use HL7v2\Validation\Structure\SegmentOccurrence;
use HL7v2\Validation\Structure\UnplacedSegment;

/**
 * A field of a segment element: a field of the segment definition (present
 * or not), or a field of the message beyond it. Its checks are those on the
 * whole field (usage, count of repetitions, data type of a varies field).
 */
final class FieldElement extends Element
{
    /**
     * @param SegmentOccurrence|UnplacedSegment $segment
     * @param Location $location Location of the field (PID[1]-3).
     * @param int $position Field position (1-based).
     * @param SegmentField|null $field Field of the segment definition; null
     *        beyond it, or for a not defined segment.
     * @param DataTypeDefinition|null $dataType Data type of the field: for a
     *        varies field (OBX-5), the one it takes when it has a value;
     *        null when undetermined or without definition.
     * @param VariesType|null $varies How a varies field takes its data type;
     *        null for any other field.
     * @param Field|null $value Field of the message; null when the segment stops before it.
     * @param list<RepetitionElement> $repetitions Repetitions of the message.
     */
    public function __construct(
        SegmentOccurrence|UnplacedSegment $segment,
        Location $location,
        public readonly int $position,
        public readonly ?SegmentField $field,
        public readonly ?DataTypeDefinition $dataType,
        public readonly ?VariesType $varies,
        public readonly ?Field $value,
        public readonly array $repetitions
    ) {
        parent::__construct($segment, $location);
    }
}
