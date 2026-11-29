<?php
declare(strict_types=1);

namespace HL7v2\Validation;

use HL7v2\Profile\Rules;
use Psr\Log\LoggerInterface;
use HL7v2\Validation\Check;
use HL7v2\Validation\Finding;
use HL7v2\Validation\RecordedCheck;
use HL7v2\Validation\ValidationResult;

/**
 * Records every check of the validation through a single method:
 * each check in the result, with a Finding, with the severity of
 * rules.json, for each check that gives one; and one debug line for each
 * check in the log.
 */
final class CheckRecorder
{
    /**
     * @param LoggerInterface|null $logger Receives one debug line per check;
     *        null when the validation is not in debug mode.
     */
    public function __construct(
        private readonly Rules $rules,
        private readonly ValidationResult $result,
        private readonly ?LoggerInterface $logger = null
    ) {
        //
    }

    /**
     * Record a check.
     *
     * @return RecordedCheck The check with its finding, for the Profiled message.
     */
    public function record(Check $check): RecordedCheck
    {
        $finding = null;
        if ($check->finding !== null) {
            $finding = new Finding(
                $this->rules->severity($check->finding), $check->finding, $check->description,
                $check->location, $check->profilePath, $check->segment
            );
        }

        $recorded = new RecordedCheck($check, $finding);
        $this->result->addCheck($recorded);
        $this->log($recorded);

        return $recorded;
    }

    /**
     * Log a check: its type, its position, its result and finding, its description.
     *
     * @param RecordedCheck $recorded
     *
     * @return void
     */
    private function log(RecordedCheck $recorded): void
    {
        if ($this->logger === null) {
            return;
        }

        $check = $recorded->check;
        $finding = $recorded->finding;
        $position = $check->location?->toShortString() ?? $check->profilePath ?? 'message';

        $this->logger->debug(
            sprintf(
                'Check %s %s %s%s: %s',
                $check->type,
                $position,
                $check->result ? 'passed' : 'failed',
                $finding === null ? '' : " ({$finding->severity->value} {$finding->type->value})",
                $check->description
            ),
            [
                'type'     => $check->type,
                'position' => $position,
                'result'   => $check->result,
                'severity' => $finding?->severity->value,
                'finding'  => $finding?->type->value,
                'segment'  => $check->segment,
            ]
        );
    }
}
