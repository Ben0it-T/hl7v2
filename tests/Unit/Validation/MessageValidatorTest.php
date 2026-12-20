<?php
declare(strict_types=1);

namespace HL7v2\Tests\Unit\Validation;

use HL7v2\HL7Message;
use HL7v2\Model\Message;
use HL7v2\Profile\ProfileDirectory;
use HL7v2\Validation\Finding;
use HL7v2\Validation\MessageValidator;
use HL7v2\Validation\RecordedCheck;
use HL7v2\Validation\ValidationOutcome;
use PHPUnit\Framework\TestCase;

/**
 * The validator on the profile format of profiles/: the structure pass,
 * the problems met while parsing, then the content pass.
 */
final class MessageValidatorTest extends TestCase
{
    private const PROFILES = __DIR__ . '/../../../profiles';

    public function testValidMessage(): void
    {
        // MSH-3 to MSH-6 absent: their HD.1 has a table without codes (0300, 0362), an Info.
        $outcome = $this->validate("MSH|^~\\&|||||20260101120000||ADT^A01^ADT_A01|1|P|2.5\rEVN||20260101120000\rPID|1||123||DOE^JOHN\rPV1|1|I");

        $this->assertTrue($outcome->result->isValid());
        $this->assertSame([], $outcome->result->getFindings());
        $this->assertNotSame([], $outcome->result->getChecks());
        $this->assertSame('', $outcome->profiledMessage->root->path);
        $this->assertCount(4, $outcome->profiledMessage->root->segments());
    }

    public function testPassesInOrder(): void
    {
        // PV1 absent (structure), unknown character set in MSH-18 (parsing,
        // then content: not in table 0211), PID-5 absent (content).
        $outcome = $this->validate("MSH|^~\\&|||||20260101120000||ADT^A01^ADT_A01|1|P|2.5||||||FOO-CHARSET\rEVN||20260101120000\rPID|1||123");

        $this->assertSame([
            'Error requiredAbsent - segment=-',
            'Error parseIssue MSH-18 segment=1',
            'Error tableHL7 MSH-18 segment=1',
            'Error requiredAbsent PID-5 segment=3',
        ], self::summary($outcome));
    }

    public function testParseIssueIsAttachedToItsElement(): void
    {
        $outcome = $this->validate("MSH|^~\\&|||||20260101120000||ADT^A01^ADT_A01|1|P|2.5||||||FOO-CHARSET\rEVN||20260101120000\rPID|1||123||DOE^JOHN\rPV1|1|I");

        $this->assertSame(['Error parseIssue MSH-18 segment=1', 'Error tableHL7 MSH-18 segment=1'], self::summary($outcome));

        // The parse issue on the field MSH-18, the table check on its value
        // (the repetition), none on MSH itself: each level holds its own findings.
        $msh = $outcome->profiledMessage->root->segments()[0];
        $msh18 = $outcome->profiledMessage->fieldsOf($msh)[17];
        [$parseIssue, $table] = $outcome->result->getFindings();
        $this->assertSame([$parseIssue], $msh18->findings());
        $this->assertSame([$table], $msh18->repetitions[0]->findings());
        $this->assertSame([], $outcome->profiledMessage->findingsOf($msh));

        $checks = self::parseChecks($outcome);
        $this->assertCount(1, $checks);
        $this->assertSame('MSH-18', $checks[0]->check->location?->toShortString());
        $this->assertFalse($checks[0]->check->result);
        $this->assertSame($parseIssue, $checks[0]->finding);
    }

    public function testParseIssueWithoutLocation(): void
    {
        // Invalid UTF-8 bytes, no MSH-18: the whole message, attached to no element.
        $outcome = $this->validate("MSH|^~\\&|||||20260101120000||ADT^A01^ADT_A01|1|P|2.5\rEVN||20260101120000\rPID|1||123||DUPR\xC9\rPV1|1|I");

        $this->assertSame(['Error parseIssue - segment=-'], self::summary($outcome));

        $checks = self::parseChecks($outcome);
        $this->assertCount(1, $checks);
        $this->assertNull($checks[0]->check->location);
        $this->assertNull($checks[0]->check->segment);
        foreach ($outcome->profiledMessage->root->segments() as $segment) {
            $this->assertSame([], $outcome->profiledMessage->findingsOf($segment));
        }
    }

    public function testValuesOfAnExternalTerminologyAreNotChecked(): void
    {
        // MO.2 (ISO 4217) in IN1-37.1, RPT.6 and RPT.10 (UCUM) in TQ1-3:
        // the standard names a terminology, no table of the profile.
        $outcome = $this->validate("MSH|^~\\&|||||20260101120000||ADT^A01^ADT_A01|1|P|2.5\rEVN||20260101120000\rPID|1||123||DOE^JOHN\rPV1|1|I\r"
            . 'IN1|1|PLAN01^Plan one^L|INS01^^^HOSP^NII|ACME INSURANCE' . str_repeat('|', 33) . '500.00&EUR');
        $this->assertTrue($outcome->result->isValid());
        $this->assertContains('Info tableUnavailable IN1-37.1.2 segment=5', self::summary($outcome));

        $outcome = $this->validate("MSH|^~\\&|||||20260101120000||ORU^R01^ORU_R01|1|P|2.5\rPID|1||123||DOE^JOHN\rORC|RE|ORD1\r"
            . "OBR|1|ORD1||GLU^Glucose^L\rTQ1|1||Q6H^^^^6^h^^HS^30^min\rOBX|1|NM|GLU^Glucose^L||5.4|mmol/L|||||F");
        $this->assertTrue($outcome->result->isValid());
        $summary = self::summary($outcome);
        $this->assertContains('Info tableUnavailable TQ1-3.6 segment=5', $summary);
        $this->assertContains('Info tableUnavailable TQ1-3.10 segment=5', $summary);
    }

    public function testTableOfTheFirstComponentOfACompositeField(): void
    {
        // HL7 v2.4: the table of PV1-37 (0113, no codes) is that of its first
        // component, DLD.1; MO.2 (ISO 4217) in IN1-37.1.
        $outcome = $this->validate("MSH|^~\\&|||||20260101120000||ADT^A01^ADT_A01|1|P|2.4\rEVN||20260101120000\rPID|1||123||DOE^JOHN\r"
            . 'PV1|1|I' . str_repeat('|', 35) . "ISH^20260101\r"
            . 'IN1|1|PLAN01^Plan one^L|INS01^^^HOSP^NII|ACME INSURANCE' . str_repeat('|', 33) . '500.00&EUR', 'json-2.4');

        $this->assertTrue($outcome->result->isValid());
        $summary = self::summary($outcome);
        $this->assertContains('Info tableUnavailable PV1-37.1 segment=4', $summary);
        $this->assertContains('Info tableUnavailable IN1-37.1.2 segment=5', $summary);
    }

    public function testCountryCodesOfIso3166AreNotChecked(): void
    {
        // HL7 v2.3.1: MSH-17 (3 letters) and XAD.6 (PID-11.6) take the codes of ISO 3166,
        // no table of the profile.
        $outcome = $this->validate("MSH|^~\\&|||||20260101120000||ADT^A01|1|P|2.3.1|||||USA\rEVN|A01|20260101120000\r"
            . "PID|1||123||DOE^JOHN||||||1 MAIN ST^^LIMA^OH^45801^USA\rPV1|1|I", 'json-2.3.1');

        $this->assertTrue($outcome->result->isValid());
        $summary = self::summary($outcome);
        $this->assertContains('Info tableUnavailable MSH-17 segment=1', $summary);
        $this->assertContains('Info tableUnavailable PID-11.6 segment=3', $summary);
    }

    public function testComponentsOfTheMessageTypeAgainstTheirTables(): void
    {
        // HL7 v2.3: MSH-9.1 against table 0076, MSH-9.2 against table 0003
        // (Z99 is a local code of table 0003, A99 is not in it).
        $outcome = $this->validate("MSH|^~\\&|||||20260101120000||ACK^Z99|1|P|2.3\rMSA|AA|1", 'json-2.3');
        $this->assertTrue($outcome->result->isValid());

        $outcome = $this->validate("MSH|^~\\&|||||20260101120000||ACK^A99|1|P|2.3\rMSA|AA|1", 'json-2.3');
        $this->assertSame(['Error tableHL7 MSH-9.2 segment=1'], self::summary($outcome));
    }

    /**
     * The checks of the problems met while parsing.
     *
     * @return list<RecordedCheck>
     */
    private static function parseChecks(ValidationOutcome $outcome): array
    {
        return array_values(array_filter(
            $outcome->result->getChecks(),
            static fn (RecordedCheck $recorded): bool => $recorded->check->type === 'Parse'
        ));
    }

    private function validate(string $hl7, string $profileDirectory = 'json-2.5'): ValidationOutcome
    {
        $message = $this->parse($hl7);
        $profile = ProfileDirectory::open(self::PROFILES . '/' . $profileDirectory)
            ->messageProfile($message->getMessageCode(), $message->getTriggerEvent(), $message->getStructure());

        return (new MessageValidator())->validate($message, $profile);
    }

    private function parse(string $hl7): Message
    {
        $parser = new HL7Message();
        $parser->parse($hl7);
        $message = $parser->getMessage();
        $this->assertNotNull($message);

        return $message;
    }

    /**
     * @return list<string>
     */
    private static function summary(ValidationOutcome $outcome): array
    {
        return array_map(
            static fn (Finding $finding): string => sprintf(
                '%s %s %s segment=%s',
                $finding->severity->value,
                $finding->type->value,
                $finding->location?->toShortString() ?? '-',
                $finding->segment ?? '-'
            ),
            $outcome->result->getFindings()
        );
    }
}
