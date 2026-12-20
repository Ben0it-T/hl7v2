<?php
declare(strict_types=1);

namespace HL7v2\Tests\Unit\Serializer;

use HL7v2\HL7Message;
use HL7v2\Serializer\HL7DatatypeXmlSerializer;
use PHPUnit\Framework\TestCase;

/**
 * Datatype-aware XML of the Profiled message: in the structure of the
 * profile used for validation, even when it does not conform to the HL7 XSD.
 */
final class HL7DatatypeXmlSerializerTest extends TestCase
{
    private const PROFILES = __DIR__ . '/../../../profiles';

    private const A47 = __DIR__ . '/../../Corpus/messages/json-2.5-IHEPAMFR/ADT_A30/a47-patient-group.hl7';

    public function testGroupsOfTheProfileUsed(): void
    {
        // IHE PAM FR has a PATIENT group in ADT_A30 (IHE ITI TF-2 3.30.6.5.2), HL7 2.5 has none.
        $raw = (string) file_get_contents(self::A47);

        $ihe = $this->xpath($this->export($raw, 'json-2.5-IHEPAMFR'));
        $this->assertSame(['MSH', 'EVN', 'ADT_A30.PATIENT'], $this->names($ihe, '/ADT_A30/*'));
        $this->assertSame(['PID', 'MRG'], $this->names($ihe, '/ADT_A30/ADT_A30.PATIENT/*'));

        $hl7 = $this->xpath($this->export($raw, 'json-2.5'));
        $this->assertSame(['MSH', 'EVN', 'PID', 'MRG'], $this->names($hl7, '/ADT_A30/*'));
    }

    public function testSegmentsWithoutPlaceWhereTheMessageHasThem(): void
    {
        // ZZA: not defined Z segment; MRG: not in the structure of ADT_A01.
        $xpath = $this->xpath($this->export(
            "MSH|^~\\&|||||20260101120000||ADT^A01^ADT_A01|1|P|2.5\rEVN|A01|20260101120000\rPID|1||123||DOE^JOHN\rZZA|1|X^Y\rPV1|1|I\rMRG|1",
            'json-2.5'
        ));

        $this->assertSame(['MSH', 'EVN', 'PID', 'ZZA', 'PV1', 'MRG'], $this->names($xpath, '/ADT_A01/*'));
        // The fields of a not defined segment, and their components, have no definition.
        $this->assertSame(['ZZA.1', 'ZZA.2'], $this->names($xpath, '/ADT_A01/ZZA/*'));
        $this->assertSame(['UNKNOWN.1', 'UNKNOWN.2'], $this->names($xpath, '/ADT_A01/ZZA/ZZA.2/*'));
        $this->assertSame(['MRG.1'], $this->names($xpath, '/ADT_A01/MRG/*'));
    }

    public function testElementsBeyondTheirDefinitionAreNamedByPosition(): void
    {
        // PID has 39 fields in 2.5, CX 10 components.
        $xpath = $this->xpath($this->export(
            "MSH|^~\\&|||||20260101120000||ADT^A01^ADT_A01|1|P|2.5\rEVN|A01|20260101120000\r"
                . 'PID|1||123^^^HOSP^MR^^^^^^EXTRA||DOE^JOHN' . str_repeat('|', 35) . "F40\rPV1|1|I",
            'json-2.5'
        ));

        $this->assertSame('F40', $xpath->evaluate('string(/ADT_A01/PID/PID.40)'));
        $this->assertSame('EXTRA', $xpath->evaluate('string(/ADT_A01/PID/PID.3/UNKNOWN.11)'));
        $this->assertSame(['CX.1', 'CX.4', 'CX.5', 'UNKNOWN.11'], $this->names($xpath, '/ADT_A01/PID/PID.3/*'));
    }

    public function testWithoutNamespace(): void
    {
        $hl7 = new HL7Message();
        $hl7->parse((string) file_get_contents(self::A47));
        $hl7->validate(self::PROFILES . '/json-2.5-IHEPAMFR');

        $xml = (new HL7DatatypeXmlSerializer())->serializeTree($hl7->getProfiledTree(), false);

        $this->assertStringContainsString("<ADT_A30>\n", $xml);
        $this->assertSame($hl7->toDatatypeXml(false), $xml);
    }

    private function export(string $raw, string $profile): string
    {
        $hl7 = new HL7Message();
        $hl7->parse($raw);
        $hl7->validate(self::PROFILES . '/' . $profile);

        return $hl7->toDatatypeXml(false);
    }

    private function xpath(string $xml): \DOMXPath
    {
        $dom = new \DOMDocument();
        $this->assertTrue($dom->loadXML($xml));

        return new \DOMXPath($dom);
    }

    /**
     * Names of the elements a path selects, in document order.
     *
     * @return list<string>
     */
    private function names(\DOMXPath $xpath, string $path): array
    {
        $names = [];
        $nodes = $xpath->query($path);
        $this->assertNotFalse($nodes);
        foreach ($nodes as $node) {
            $names[] = $node->nodeName;
        }

        return $names;
    }
}
