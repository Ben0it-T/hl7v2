<?php
declare(strict_types=1);

namespace HL7v2\Validation\Structure;

use HL7v2\Profile\Definition\StructureNode;
use HL7v2\Validation\Finding;
use HL7v2\Validation\RecordedCheck;
use HL7v2\Validation\Structure\GroupOccurrence;
use HL7v2\Validation\Structure\SegmentOccurrence;

/**
 * A child node of the profile in a group occurrence, present in the message
 * or not (ProfiledMessage::childrenOf()), with the checks made on the node
 * as a whole: usage of an absent node, required node absent, count of its
 * occurrences. The checks of each occurrence are read on the occurrence.
 */
final readonly class ChildNode
{
    /**
     * @param StructureNode $node The node of the profile.
     * @param string $path Its path in the profile, without index
     *        (PATIENT_RESULT[1]/ORDER_OBSERVATION; ROL2 for the second ROL of a group).
     * @param list<GroupOccurrence|SegmentOccurrence> $occurrences Its occurrences
     *        in the group occurrence, in message order; empty when absent.
     * @param list<RecordedCheck> $checks Checks on the node, in validation order.
     */
    public function __construct(
        public StructureNode $node,
        public string $path,
        public array $occurrences,
        private array $checks
    ) {
        //
    }

    /**
     * Check whether the message holds the node in the group occurrence.
     *
     * @return bool
     */
    public function isPresent(): bool
    {
        return $this->occurrences !== [];
    }

    /**
     * Get the checks made on the node, in validation order.
     *
     * @return list<RecordedCheck>
     */
    public function checks(): array
    {
        return $this->checks;
    }

    /**
     * Get the findings of the node, in validation order.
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
