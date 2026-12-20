<?php
declare(strict_types=1);

namespace HL7v2\Validation;

use HL7v2\Validation\Finding;
use HL7v2\Validation\RecordedCheck;

class ValidationResult
{
    /**
     * @var list<RecordedCheck>
     */
    private array $checks = [];

    /**
     * @var list<Finding>
     */
    private array $findings = [];

    /**
     * Add a check, with the finding it gave (also added to the findings).
     *
     * @param RecordedCheck $recorded
     */
    public function addCheck(RecordedCheck $recorded): void
    {
        $this->checks[] = $recorded;
        if ($recorded->finding !== null) {
            $this->addFinding($recorded->finding);
        }
    }

    /**
     * Get every check done, passed or failed, in validation order, each
     * with the finding it gave.
     *
     * @return list<RecordedCheck>
     */
    public function getChecks(): array
    {
        return $this->checks;
    }

    /**
     * Add finding.
     *
     * @param Finding $finding
     */
    private function addFinding(Finding $finding): void
    {
        $this->findings[] = $finding;
    }

    /**
     * Get findings, in validation order.
     *
     * @return list<Finding>
     */
    public function getFindings(): array
    {
        return $this->findings;
    }

    /**
     * Get validation error count: the findings of severity Error.
     *
     * @return int
     */
    public function getErrorCount(): int
    {
        return count(array_filter(
            $this->findings,
            static fn (Finding $finding): bool => $finding->isError()
        ));
    }

    /**
     * Check if message has errors according to profile (findings of severity Error).
     *
     * @return bool
     */
    public function hasErrors(): bool
    {
        return $this->getErrorCount() > 0;
    }

    /**
     * Check if message is valid according to profile (no finding of severity Error;
     * Warnings and Infos keep the message valid).
     *
     * @return bool
     */
    public function isValid(): bool
    {
        return !$this->hasErrors();
    }

}
