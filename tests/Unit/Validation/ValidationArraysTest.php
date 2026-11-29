<?php
declare(strict_types=1);

namespace HL7v2\Tests\Unit\Validation;

use HL7v2\HL7Message;
use HL7v2\Model\Location;
use HL7v2\Profile\ProfileDirectory;
use HL7v2\Validation\Check;
use HL7v2\Validation\Finding;
use HL7v2\Validation\FindingType;
use HL7v2\Validation\MessageValidator;
use HL7v2\Validation\RecordedCheck;
use HL7v2\Validation\Severity;
use HL7v2\Validation\ValidationArrays;
use PHPUnit\Framework\TestCase;

/**
 * The array outputs of a validation: ValidationReport and Profiled message
 * as an array, built from the Profiled message.
 */
final class ValidationArraysTest extends TestCase
{
    private const PROFILES = __DIR__ . '/../../../profiles';

    private const ADT_A01 = "MSH|^~\\&|APP|FAC|APP|FAC|20260101120000||ADT^A01^ADT_A01|1|P|2.5\r"
        . "EVN|A01|20260101120000\r"
        . "PID|1||1^^^AUTH^PI~2^^^AUTH^QQ||DOE^JANE||19800214|Z\r"
        . "PV1|1|I\r"
        . "ZZA|1|A^B";

    private const ORU_R01 = "MSH|^~\\&|APP|FAC|APP|FAC|20260101120000||ORU^R01^ORU_R01|1|P|2.5\r"
        . "PID|1||1^^^AUTH^PI||DOE^JANE\r"
        . "OBR|1|ORD1^APP||GLU^Glucose^L\r"
        . "OBX|1|CE|GLU^Glucose^L||Y^Yes^HL70136||||||F\r"
        . "PV1|1|O\r"
        . "OBR|2|ORD2^APP||GLU^Glucose^L";

    public function testStructureEntriesInProfileOrder(): void
    {
        $report = $this->arrays(self::ORU_R01)->validationReport();

        $structure = array_values(array_map(
            static fn (array $entry): string => $entry['type'] === 'Group'
                ? $entry['longName']
                : $entry['name'] . ($entry['elementExists'] ? '' : ' (absent)'),
            array_filter($report, static fn (array $entry): bool => in_array($entry['type'], ['Group', 'Segment'], true))
        ));

        // Two ORDER_OBSERVATION occurrences; PV1, not expected, at its place
        // in the message; absent nodes listed, absent groups without children.
        $this->assertSame([
            'MSH', 'SFT (absent)',
            '--- PATIENT_RESULT begin',
            '--- PATIENT begin', 'PID', 'PD1 (absent)', 'NTE (absent)', 'NK1 (absent)',
            '--- VISIT begin', '--- VISIT end', '--- PATIENT end',
            '--- ORDER_OBSERVATION begin (Rep. 1/2)', 'ORC (absent)', 'OBR', 'NTE (absent)',
            '--- TIMING_QTY begin', '--- TIMING_QTY end', 'CTD (absent)',
            '--- OBSERVATION begin', 'OBX', 'PV1', 'NTE (absent)', '--- OBSERVATION end',
            'FT1 (absent)', 'CTI (absent)', '--- SPECIMEN begin', '--- SPECIMEN end',
            '--- ORDER_OBSERVATION end',
            '--- ORDER_OBSERVATION begin (Rep. 2/2)', 'ORC (absent)', 'OBR', 'NTE (absent)',
            '--- TIMING_QTY begin', '--- TIMING_QTY end', 'CTD (absent)',
            '--- OBSERVATION begin', '--- OBSERVATION end',
            'FT1 (absent)', 'CTI (absent)', '--- SPECIMEN begin', '--- SPECIMEN end',
            '--- ORDER_OBSERVATION end',
            '--- PATIENT_RESULT end',
            'DSC (absent)',
        ], $structure);

        $pv1 = $this->entry($report, 'Segment', 'PV1');
        $this->assertSame('Error', $pv1['elementSeverity']);
        $this->assertSame("Segment 'PV1' is not expected at this position.", $pv1['elementComments']);
    }

    public function testCommentsAreTheDescriptionsOfTheChecksOfTheElement(): void
    {
        $report = $this->arrays(self::ADT_A01)->validationReport();

        $pid = $this->entry($report, 'Segment', 'PID');
        $this->assertSame(
            "Segment 'PID' usage is R. Segment 'PID' cardinality is [1..1]. Found 1 time(s).",
            $pid['elementComments']
        );
        $this->assertSame(1, $pid['elementReps']);

        // Each repetition carries the checks of its field, then its own.
        $first = $this->entry($report, 'Field', 'PID-3');
        $second = $this->entry($report, 'Field', 'PID-3[2]');
        $fieldChecks = "Field 'Patient Identifier List' (PID.3) usage is R."
            . " Field 'Patient Identifier List' (PID.3) cardinality is [1..*]. Found 2 time(s).";
        $this->assertStringStartsWith($fieldChecks . " Field 'Patient Identifier List' (PID.3) (Rep. 1) length", $first['elementComments']);
        $this->assertStringStartsWith($fieldChecks . " Field 'Patient Identifier List' (PID.3) (Rep. 2) length", $second['elementComments']);
        $this->assertSame('2^^^AUTH^QQ', $second['elementValue']);
    }

    public function testSeverityIsTheOneOfTheFindingsOfTheElement(): void
    {
        $report = $this->arrays(self::ADT_A01)->validationReport();

        // A component error is not carried by its repetition.
        $this->assertSame([true, 'Error'], $this->flags($this->entry($report, 'Component', 'PID-3[2].5')));
        $this->assertSame([false, null], $this->flags($this->entry($report, 'Field', 'PID-3[2]')));
        $this->assertSame([false, 'Warning'], $this->flags($this->entry($report, 'Field', 'PID-8')));
        // An Info (table without codes) gives no severity.
        $this->assertSame([false, null], $this->flags($this->entry($report, 'SubComponent', 'PID-3.4.1')));
    }

    public function testEveryElementOfTheProfileIsInTheReport(): void
    {
        $report = $this->arrays(self::ADT_A01)->validationReport();

        // An absent field; every component of the data type of a present repetition.
        $pid2 = $this->entry($report, 'Field', 'PID-2');
        $this->assertFalse($pid2['elementExists']);
        $this->assertSame('CX', $pid2['datatype']);
        $this->assertSame('3.4.2.2', $pid2['reference']);
        $this->assertSame('00105', $pid2['itemNo']);
        $cx10 = $this->entry($report, 'Component', 'PID-3.10');
        $this->assertFalse($cx10['elementExists']);
        $this->assertSame('CX.10', $cx10['name']);
    }

    public function testNotDefinedSegment(): void
    {
        $arrays = $this->arrays(self::ADT_A01);

        $zza = $this->entry($arrays->validationReport(), 'Segment', 'ZZA');
        $this->assertSame('Not defined segment', $zza['longName']);
        $this->assertSame('Warning', $zza['elementSeverity']);
        $this->assertSame([], array_values(array_filter(
            $arrays->validationReport(),
            static fn (array $entry): bool => str_starts_with($entry['location'] ?? '', 'ZZA')
        )));

        // In the Profiled message, its fields with an unknown data type.
        $segments = $arrays->profiledMessage()['segments'];
        $zzaEntry = $segments[array_key_last($segments)];
        $this->assertSame('ZZA', $zzaEntry['Name']);
        $field = $zzaEntry['fields'][2][0];
        $this->assertSame(['ZZA.2', 'UNKNOWN', 'A^B'], [$field['Name'], $field['Datatype'], $field['value']]);
        $this->assertSame(['UNKNOWN.1', 'UNKNOWN.2'], array_column($field['components'], 'Name'));
    }

    public function testVariesFieldTakesTheDataTypeOfTheValidation(): void
    {
        $arrays = $this->arrays(self::ORU_R01);

        $obx5 = $this->entry($arrays->validationReport(), 'Field', 'OBX-5');
        $this->assertSame('varies', $obx5['datatype']);
        $this->assertSame('CE.1', $this->entry($arrays->validationReport(), 'Component', 'OBX-5.1')['name']);

        $xml = $this->validateWithFacade(self::ORU_R01)->toDatatypeXml();
        $this->assertStringContainsString("<OBX.5>\n", $xml);
        $this->assertStringContainsString('<CE.1>Y</CE.1>', $xml);
    }

    public function testProfiledMessageHoldsTheElementsOfTheMessage(): void
    {
        $tree = $this->arrays(self::ADT_A01)->profiledMessage();

        $this->assertSame(['group', 'ADT_A01'], [$tree['Type'], $tree['Name']]);
        $this->assertSame(['MSH', 'EVN', 'PID', 'PV1', 'ZZA'], array_column($tree['segments'], 'Name'));

        $pid = $tree['segments'][2];
        // Fields up to the last one of the segment; components up to the last one of the value.
        $this->assertSame(range(1, 8), array_keys($pid['fields']));
        $this->assertCount(2, $pid['fields'][3]);
        $this->assertSame(['PID-3', 'PID-3[2]'], array_column($pid['fields'][3], 'LocName'));
        $this->assertSame([1, 2, 3, 4, 5], array_keys($pid['fields'][3][0]['components']));
        $this->assertSame(['HD.1'], array_column($pid['fields'][3][0]['components'][4]['subcomponents'], 'Name'));
        $this->assertSame('', $pid['fields'][2][0]['value']);
        $this->assertArrayNotHasKey('components', $pid['fields'][2][0]);
        $this->assertArrayNotHasKey('components', $pid['fields'][8][0]);
    }

    private function arrays(string $raw): ValidationArrays
    {
        $hl7 = new HL7Message();
        $hl7->parse($raw);
        $message = $hl7->getMessage();
        $this->assertNotNull($message);

        $profile = ProfileDirectory::open(self::PROFILES . '/json-2.5')->messageProfile(
            $message->getMessageCode(),
            $message->getTriggerEvent(),
            $message->getStructure()
        );
        $outcome = (new MessageValidator())->validate($message, $profile);

        return new ValidationArrays($outcome->profiledMessage, $profile);
    }

    private function validateWithFacade(string $raw): HL7Message
    {
        $hl7 = new HL7Message();
        $hl7->parse($raw);
        $hl7->validate(self::PROFILES);

        return $hl7;
    }

    /**
     * Get the ValidationReport entry of an element: a segment by name, any
     * other element by location.
     *
     * @param list<array<string, mixed>> $report
     *
     * @return array<string, mixed>
     */
    private function entry(array $report, string $type, string $key): array
    {
        foreach ($report as $entry) {
            if ($entry['type'] === $type && ($type === 'Segment' ? $entry['name'] : $entry['location'] ?? null) === $key) {
                return $entry;
            }
        }
        $this->fail("No $type entry $key in the ValidationReport.");
    }

    public function testTestReportEntryOfEachCheck(): void
    {
        $checks = [
            new RecordedCheck(new Check('Usage', true, "Segment 'PID' usage is R.", null, new Location('PID'), 'PID[1]', 3)),
            new RecordedCheck(
                new Check('Required element', false, 'PV1 required.', FindingType::RequiredAbsent, null, 'PV1'),
                new Finding(Severity::Error, FindingType::RequiredAbsent, 'PV1 required.', null, 'PV1')
            ),
            new RecordedCheck(
                new Check('Conditional', true, 'C present.', FindingType::ConditionalPresent),
                new Finding(Severity::Info, FindingType::ConditionalPresent, 'C present.')
            ),
        ];

        // Location: HL7 location, otherwise the path, otherwise the structure;
        // Severity only on an entry that gives a finding, an Info included.
        $this->assertSame([
            ['Location' => 'PID', 'Description' => "Segment 'PID' usage is R.", 'Type' => 'Usage', 'Result' => true],
            ['Location' => 'PV1', 'Description' => 'PV1 required.', 'Type' => 'Required element', 'Result' => false, 'Severity' => 'Error'],
            ['Location' => 'ADT_A01', 'Description' => 'C present.', 'Type' => 'Conditional', 'Result' => true, 'Severity' => 'Info'],
        ], ValidationArrays::testReport($checks, 'ADT_A01'));
    }

    public function testTestReportOfAValidation(): void
    {
        $hl7 = new HL7Message();
        $hl7->parse(self::ADT_A01);
        $result = $hl7->validate(self::PROFILES);

        $testReport = ValidationArrays::testReport($result->getChecks(), 'ADT_A01');

        $this->assertCount(count($result->getChecks()), $testReport);
        $this->assertSame(
            count(array_filter($result->getChecks(), static fn (RecordedCheck $recorded): bool => $recorded->finding !== null)),
            count(array_filter($testReport, static fn (array $entry): bool => isset($entry['Severity'])))
        );
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array{mixed, mixed}
     */
    private function flags(array $entry): array
    {
        return [$entry['elementError'], $entry['elementSeverity']];
    }
}
