<?php
declare(strict_types=1);

namespace HL7v2\Validation;

use HL7v2\Profile\Rules;
use HL7v2\Validation\Check;
use HL7v2\Validation\Finding;
use HL7v2\Validation\ValidationResult;

/**
 * Records every check of the validation through a single method:
 * each check in the result, with a Finding, with the severity of
 * rules.json, for each check that gives one.
 */
final class CheckRecorder
{
    public function __construct(
        private readonly Rules $rules,
        private readonly ValidationResult $result
    ) {
        //
    }

    /**
     * Record a check.
     *
     * @return Finding|null The finding added, for the Profiled message.
     */
    public function record(Check $check): ?Finding
    {
        $finding = null;
        if ($check->finding !== null) {
            $finding = new Finding(
                $this->rules->severity($check->finding), $check->finding, $check->description,
                $check->location, $check->profilePath, $check->segment
            );
        }

        $this->result->addCheck($check, $finding);

        return $finding;
    }
}
