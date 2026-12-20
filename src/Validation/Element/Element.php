<?php
declare(strict_types=1);

namespace HL7v2\Validation\Element;

use HL7v2\Model\Location;
use HL7v2\Validation\Finding;
use HL7v2\Validation\RecordedCheck;
use HL7v2\Validation\Structure\SegmentOccurrence;
use HL7v2\Validation\Structure\UnplacedSegment;

/**
 * An element under a segment of the Profiled message (field, repetition,
 * component, sub-component), with the checks made on it, each with its
 * finding. The checks of an element are its own, not those of its children.
 */
abstract class Element
{
    /**
     * @var list<RecordedCheck>
     */
    private array $checks = [];

    /**
     * @param SegmentOccurrence|UnplacedSegment $segment Segment element that holds it.
     * @param Location $location Its HL7 location (PID[1]-3[2].5).
     */
    public function __construct(
        public readonly SegmentOccurrence|UnplacedSegment $segment,
        public readonly Location $location
    ) {
        //
    }

    /**
     * Attach a check made on the element, with its finding.
     *
     * @internal Used by the passes of the validation.
     *
     * @param RecordedCheck $check
     *
     * @return void
     */
    public function attachCheck(RecordedCheck $check): void
    {
        $this->checks[] = $check;
    }

    /**
     * Get the checks made on the element, in validation order.
     *
     * @return list<RecordedCheck>
     */
    public function checks(): array
    {
        return $this->checks;
    }

    /**
     * Get the findings of the element, in validation order.
     *
     * @return list<Finding>
     */
    public function findings(): array
    {
        $findings = [];
        foreach ($this->checks as $check) {
            if ($check->finding !== null) {
                $findings[] = $check->finding;
            }
        }

        return $findings;
    }
}
