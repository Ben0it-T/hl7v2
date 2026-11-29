<?php
declare(strict_types=1);

namespace HL7v2\Tests\Corpus;

use HL7v2\HL7Message;
use HL7v2\Profile\ProfileDirectory;
use HL7v2\Validation\Finding;
use HL7v2\Validation\RecordedCheck;
use HL7v2\Validation\Severity;
use HL7v2\Validation\ValidationResult;
use PHPUnit\Framework\TestCase;

/**
 * Validates corpus cases with the validator, by the facade, against the
 * profiles in profiles/, and compares the result with what the
 * specification requires (expected and knownBug in the case files).
 */
abstract class CorpusTestCase extends TestCase
{
    protected const PROFILES = __DIR__ . '/../../profiles';

    /**
     * Profile directories of profiles/ already opened, by profile id.
     *
     * @var array<string, ProfileDirectory>
     */
    private static array $directories = [];

    protected function validate(CorpusCase $case): ValidationResult
    {
        $result = $this->validateMessage($case)->getValidationResult();
        $this->assertNotNull($result);

        return $result;
    }

    /**
     * Parse and validate the message of a case through the facade, against
     * profiles/json-<profile>.
     */
    protected function validateMessage(CorpusCase $case): HL7Message
    {
        $hl7 = new HL7Message();
        $hl7->parse($case->message);
        $hl7->validateWithProfile($this->directory($case));

        return $hl7;
    }

    /**
     * Get the profile directory of a case, opened once.
     */
    private function directory(CorpusCase $case): ProfileDirectory
    {
        return self::$directories[$case->profileId]
            ??= ProfileDirectory::open(self::PROFILES . '/json-' . $case->profileId);
    }

    /**
     * Compare the validity with the expected one. When they differ and the
     * case documents a known bug, the test is marked incomplete instead of
     * failing, so the bug is never frozen as expected.
     */
    protected function assertExpectedValidity(CorpusCase $case, ValidationResult $result): void
    {
        if ($result->isValid() !== $case->expectedValid && $case->knownBug !== null) {
            $this->markTestIncomplete('Known bug: ' . $case->knownBug);
        }

        $this->assertSame(
            $case->expectedValid,
            $result->isValid(),
            $case->title . "\n" . $this->describe($result->getChecks())
        );
    }

    /**
     * Compare the findings with the expected ones, Errors and Warnings only
     * (Infos describe the tool, not the specification). Each expected finding
     * must match one actual finding of the same severity, on the positions it
     * gives: location, and segment when given; an expected finding with only
     * a path matches a finding without location; the path is compared when
     * the case gives it. An unexpected Error or Warning
     * fails the test. When the findings differ and the case documents a known
     * bug, the test is marked incomplete instead of failing.
     */
    protected function assertExpectedFindings(CorpusCase $case, ValidationResult $result): void
    {
        $unexpected = array_values(array_filter(
            $result->getFindings(),
            static fn (Finding $finding): bool => $finding->severity !== Severity::Info
        ));

        $missing = [];
        foreach ($case->expectedFindings as $expected) {
            foreach ($unexpected as $i => $finding) {
                if ($this->findingMatches($expected, $finding)
                    && (!array_key_exists('path', $expected) || $expected['path'] === $finding->profilePath)
                ) {
                    unset($unexpected[$i]);
                    continue 2;
                }
            }
            $missing[] = $expected;
        }

        if (($missing !== [] || $unexpected !== []) && $case->knownBug !== null) {
            $this->markTestIncomplete('Known bug: ' . $case->knownBug);
        }

        $this->assertTrue(
            $missing === [] && $unexpected === [],
            sprintf(
                "%s\nMissing findings:\n%s\nUnexpected findings:\n%s",
                $case->title,
                implode("\n", array_map(
                    static fn (array $expected): string => '- ' . json_encode($expected, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    $missing
                )),
                implode("\n", array_map(
                    static fn (Finding $finding): string => sprintf(
                        '- %s %s %s %s (segment %s): %s',
                        $finding->severity->value,
                        $finding->type->value,
                        $finding->profilePath ?? '-',
                        $finding->location?->toShortString() ?? '-',
                        $finding->segment ?? '-',
                        $finding->message
                    ),
                    $unexpected
                ))
            )
        );
    }

    /**
     * @param array<string, mixed> $expected
     */
    private function findingMatches(array $expected, Finding $finding): bool
    {
        $location = $finding->location?->toShortString();

        if (($expected['severity'] ?? null) !== $finding->severity->value) {
            return false;
        }
        if (array_key_exists('location', $expected) && $expected['location'] !== $location) {
            return false;
        }
        if (array_key_exists('segment', $expected) && $expected['segment'] !== $finding->segment) {
            return false;
        }
        if (!array_key_exists('location', $expected) && !array_key_exists('segment', $expected)) {
            return $location === null;
        }

        return true;
    }

    /**
     * The failed checks, one per line.
     *
     * @param list<RecordedCheck> $checks
     */
    private function describe(array $checks): string
    {
        $lines = [];
        foreach ($checks as $recorded) {
            if (!$recorded->check->result) {
                $lines[] = sprintf(
                    '- %s: %s',
                    $recorded->check->location?->toShortString() ?? $recorded->check->profilePath ?? '',
                    $recorded->check->description
                );
            }
        }

        return implode("\n", $lines);
    }
}
