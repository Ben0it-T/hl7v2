<?php
declare(strict_types=1);

namespace HL7v2\Validation;

use HL7v2\Validation\Check;
use HL7v2\Validation\Finding;

/**
 * A check of the validation, as recorded: the check and the finding it
 * gave, with the severity of rules.json. One entry of the TestReport.
 */
final readonly class RecordedCheck
{
    /**
     * @param Check $check
     * @param Finding|null $finding Finding given by the check; null when it gives none.
     */
    public function __construct(
        public Check $check,
        public ?Finding $finding = null
    ) {
        if (($check->finding === null) !== ($finding === null)
            || ($finding !== null && $finding->type !== $check->finding)
        ) {
            throw new \InvalidArgumentException('The finding of a recorded check is the one its check gives.');
        }
    }
}
