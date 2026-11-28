<?php
declare(strict_types=1);

namespace HL7v2\Validation;

use HL7v2\Validation\Check;
use HL7v2\Validation\Finding;
use HL7v2\Validation\RecordedCheck;

class ValidationResult
{
    /**
     * @param string $structure Message structure (ADT_A01): TestReport location
     *                          of a check that has no other position.
     */
    public function __construct(
        private readonly string $structure
    ) {
        //
    }

    /**
     * @var list<RecordedCheck>
     */
    private array $checks = [];

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $validationReport = [];

    /**
     * @var list<Finding>
     */
    private array $findings = [];

    /**
     * Add a check, with the finding it gave (also added to the findings).
     *
     * @param Check $check
     * @param Finding|null $finding Finding given by the check, with its severity.
     */
    public function addCheck(Check $check, ?Finding $finding = null): void
    {
        $this->checks[] = new RecordedCheck($check, $finding);
        if ($finding !== null) {
            $this->addFinding($finding);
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
     * Add validation report entry.
     *
     * elementError: the element has a finding of severity Error.
     * elementSeverity: highest severity of the findings of the element, Error
     * or Warning; null otherwise (Infos are read with the findings).
     *
     * @param array<string, mixed> $entry
     *
     * @return int Index of the inserted entry.
     */
    public function addValidationReport(array $entry): int
    {
        $index = count($this->validationReport);
        $this->validationReport[$index] = $entry;

        return $index;
    }

    /**
     * Update validation report entry.
     *
     * @param int $reportIndex
     * @param array<string,mixed> $elements
     */
    public function updateValidationReport(int $reportIndex, array $elements): void
    {
        if (!isset($this->validationReport[$reportIndex])) {
            throw new \OutOfBoundsException("Validation report entry {$reportIndex} does not exist.");
        }

        $this->validationReport[$reportIndex] = array_merge(
            $this->validationReport[$reportIndex],
            $elements
        );
    }

    /**
     * Get test report: every check done, as an array.
     *
     * Location: HL7 location of the check (short form), otherwise its path
     * in the profile, otherwise the message structure.
     * Severity: only on an entry that gives a finding.
     *
     * @return list<array{
     *     Location: string,
     *     Description: string,
     *     Type: string,
     *     Result: bool,
     *     Severity?: string
     * }>
     */
    public function getTestReport(): array
    {
        $testReport = [];
        foreach ($this->checks as $recorded) {
            $check = $recorded->check;
            $entry = [
                'Location'    => $check->location?->toShortString() ?? $check->profilePath ?? $this->structure,
                'Description' => $check->description,
                'Type'        => $check->type,
                'Result'      => $check->result,
            ];
            if ($recorded->finding !== null) {
                $entry['Severity'] = $recorded->finding->severity->value;
            }
            $testReport[] = $entry;
        }

        return $testReport;
    }

    /**
     * Get validation report.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getValidationReport(): array
    {
        return $this->validationReport;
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
