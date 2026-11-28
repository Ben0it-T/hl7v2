<?php
declare(strict_types=1);

namespace HL7v2\Tests\Unit\Validation;

use HL7v2\Model\Location;
use HL7v2\Profile\ProfileDirectory;
use HL7v2\Validation\Check;
use HL7v2\Validation\CheckRecorder;
use HL7v2\Validation\FindingType;
use HL7v2\Validation\Severity;
use HL7v2\Validation\ValidationResult;
use PHPUnit\Framework\TestCase;

/**
 * Single recording method of the checks: each check in the result
 * (TestReport), with a Finding with the severity of rules.json for each
 * check that gives one.
 */
final class CheckRecorderTest extends TestCase
{
    private const PROFILES = __DIR__ . '/../../../profiles';

    public function testPassedCheckGivesOnlyATestReportEntry(): void
    {
        [$recorder, $result] = $this->recorder();

        $recorded = $recorder->record(new Check('Usage', true, "Segment 'PID' usage is R.", null, new Location('PID'), 'PID[1]', 3));

        $this->assertNull($recorded->finding);
        $this->assertSame([$recorded], $result->getChecks());
        $this->assertSame([], $result->getFindings());
        $this->assertSame([[
            'Location'    => 'PID',
            'Description' => "Segment 'PID' usage is R.",
            'Type'        => 'Usage',
            'Result'      => true,
        ]], $result->getTestReport());
    }

    public function testFailedCheckGivesAFindingWithTheSeverityOfTheRules(): void
    {
        [$recorder, $result] = $this->recorder();

        $finding = $recorder->record(new Check(
            'Structure', false, "Segment 'ZZA' is not defined in the message structure.",
            FindingType::ZSegmentNotDefined, new Location('ZZA', 2), null, 7
        ))->finding;

        $this->assertNotNull($finding);
        $this->assertSame([$finding], $result->getFindings());
        $this->assertSame([
            'severity'    => 'Warning',
            'type'        => 'zSegmentNotDefined',
            'location'    => 'ZZA[2]',
            'profilePath' => null,
            'segment'     => 7,
            'message'     => "Segment 'ZZA' is not defined in the message structure.",
        ], $finding->toArray());
        $this->assertSame('Warning', $result->getTestReport()[0]['Severity'] ?? null);
        $this->assertFalse($result->getTestReport()[0]['Result']);
        $this->assertTrue($result->isValid());
    }

    public function testPassedCheckMayGiveAnInfo(): void
    {
        [$recorder, $result] = $this->recorder();

        $finding = $recorder->record(new Check('Conditional', true, 'C present.', FindingType::ConditionalPresent))->finding;

        $this->assertSame(Severity::Info, $finding?->severity);
        $this->assertTrue($result->getTestReport()[0]['Result']);
        $this->assertSame('Info', $result->getTestReport()[0]['Severity'] ?? null);
    }

    public function testTestReportLocationFallsBackOnPathThenStructure(): void
    {
        [$recorder, $result] = $this->recorder();

        $recorder->record(new Check('Required element', false, 'PV1 required.', FindingType::RequiredAbsent, null, 'PV1'));
        $recorder->record(new Check('Usage', true, 'No position.'));

        $this->assertSame(['PV1', 'ADT_A01'], array_column($result->getTestReport(), 'Location'));
        $this->assertSame(1, $result->getErrorCount());
    }

    public function testEachCheckIsKeptWithItsFinding(): void
    {
        [$recorder, $result] = $this->recorder();

        $passed = $recorder->record(new Check('Usage', true, "Segment 'PID' usage is R.", null, new Location('PID'), 'PID[1]', 3));
        $info = $recorder->record(new Check('Conditional', true, 'C present.', FindingType::ConditionalPresent));
        $failed = $recorder->record(new Check('Required element', false, 'PV1 required.', FindingType::RequiredAbsent, null, 'PV1'));

        // The same objects, attached to the Profiled message.
        $this->assertSame([$passed, $info, $failed], $result->getChecks());
        $this->assertNull($passed->finding);
        $this->assertSame(Severity::Info, $info->finding?->severity);
        $this->assertSame(Severity::Error, $failed->finding?->severity);
        $this->assertSame([$info->finding, $failed->finding], $result->getFindings());
    }

    public function testTestReportIsDerivedFromTheChecks(): void
    {
        [$recorder, $result] = $this->recorder();

        $recorder->record(new Check('Usage', true, "Segment 'PID' usage is R.", null, new Location('PID'), 'PID[1]', 3));
        $recorder->record(new Check('Required element', false, 'PV1 required.', FindingType::RequiredAbsent, null, 'PV1'));

        $this->assertSame([
            ['Location' => 'PID', 'Description' => "Segment 'PID' usage is R.", 'Type' => 'Usage', 'Result' => true],
            ['Location' => 'PV1', 'Description' => 'PV1 required.', 'Type' => 'Required element', 'Result' => false, 'Severity' => 'Error'],
        ], $result->getTestReport());
    }

    public function testFailedCheckWithoutFindingIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Check('Usage', false, 'Failed without finding.');
    }

    /**
     * @return array{0: CheckRecorder, 1: ValidationResult}
     */
    private function recorder(): array
    {
        $result = new ValidationResult('ADT_A01');
        $rules = ProfileDirectory::open(self::PROFILES . '/json-2.5')->rules;

        return [new CheckRecorder($rules, $result), $result];
    }
}
