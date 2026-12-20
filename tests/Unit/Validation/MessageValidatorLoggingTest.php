<?php
declare(strict_types=1);

namespace HL7v2\Tests\Unit\Validation;

use HL7v2\HL7Message;
use HL7v2\Parser\HL7Parser;
use HL7v2\Profile\ProfileDirectory;
use HL7v2\Tests\Support\RecordingLogger;
use HL7v2\Validation\MessageValidator;
use HL7v2\Validation\RecordedCheck;
use HL7v2\Validation\ValidationOutcome;
use PHPUnit\Framework\TestCase;

/**
 * The log of a validation: its beginning and its outcome (info); in debug
 * mode, the place of each segment and each check (debug).
 */
final class MessageValidatorLoggingTest extends TestCase
{
    private const PROFILES = __DIR__ . '/../../../profiles';

    private const NOT_EXPECTED_PV1 = __DIR__ . '/../../Corpus/messages/json-2.5/ORU_R01/not-expected-pv1.hl7';

    /**
     * The message of the README: PV1 absent, PID-3[2].5 outside table 0203,
     * PID-5 absent, PID-8 outside table 0001, ZZA not defined.
     */
    private const MESSAGE = "MSH|^~\\&|APP|FAC|APP|FAC|20260101120000||ADT^A01^ADT_A01|1|P|2.5\r"
        . "EVN|A01|20260101120000\r"
        . "PID|1||1^^^AUTH^PI~2^^^AUTH^QQ|||||Z\r"
        . "ZZA|1";

    public function testBeginningAndOutcomeAtTheInfoLevel(): void
    {
        $logger = new RecordingLogger();
        $outcome = $this->validate(self::MESSAGE, $logger, false);

        $this->assertSame([], $logger->messages('debug'));
        $info = $logger->messages('info');
        $this->assertCount(2, $info);
        $this->assertMatchesRegularExpression(
            '#^Validation of ADT\^A01 \(HL7 2\.5\) against .*/json-2\.5, message profile ADT-A01-ADT_A01$#',
            $info[0]
        );
        $this->assertMatchesRegularExpression(
            '#^Validation done in \d+\.\d ms: ' . count($outcome->result->getChecks()) . ' checks, 3 Errors, 2 Warnings, \d+ Infos: invalid$#',
            $info[1]
        );

        $context = $logger->records[1]['context'];
        $this->assertSame(3, $context['errors']);
        $this->assertSame(2, $context['warnings']);
        $this->assertFalse($context['valid']);
        $this->assertSame('ADT_A01', $logger->records[0]['context']['structure']);
    }

    public function testPlaceOfEachSegmentAndEachCheckInDebugMode(): void
    {
        $logger = new RecordingLogger();
        $outcome = $this->validate(self::MESSAGE, $logger, true);

        // Beginning first, outcome last.
        $this->assertSame('info', $logger->records[0]['level']);
        $this->assertSame('info', $logger->records[count($logger->records) - 1]['level']);

        $debug = $logger->messages('debug');
        $this->assertSame([
            'Segment 1 MSH placed at MSH[1]',
            'Segment 2 EVN placed at EVN[1]',
            'Segment 3 PID placed at PID[1]',
            'Segment 4 ZZA not placed: not defined in the message structure, met in the root',
        ], array_slice($debug, 0, 4));

        // Then one line per check, in validation order.
        $checks = array_slice($debug, 4);
        $this->assertCount(count($outcome->result->getChecks()), $checks);
        $this->assertSame("Check Usage MSH passed: Segment 'MSH' usage is R.", $checks[0]);
        $this->assertContains("Check Required element PV1 failed (Error requiredAbsent): Segment 'PV1' is required (R, [1..1]).", $checks);
        $this->assertContains(
            "Check Table PID-3[2].5 failed (Error tableHL7): Component 'Identifier Type Code' (CX.5) value (QQ) not in table 0203 (HL7 table).",
            $checks
        );
        $this->assertSame(
            array_map(static fn (RecordedCheck $recorded): string => $recorded->check->description, $outcome->result->getChecks()),
            array_map(static fn (string $line): string => substr($line, strpos($line, ': ') + 2), $checks)
        );
    }

    public function testNotExpectedSegmentWithItsNearestDefinition(): void
    {
        // A PV1 after the OBX of an ORU_R01: not expected there, judged against the PV1 of the structure.
        $logger = new RecordingLogger();
        $this->validate((string) file_get_contents(self::NOT_EXPECTED_PV1), $logger, true);

        $this->assertContains(
            'Segment 6 PV1 not placed: not expected, met in PATIENT_RESULT[1]/ORDER_OBSERVATION[1]/OBSERVATION[1],'
                . ' judged against the definition of PV1',
            $logger->messages('debug')
        );
    }

    public function testTheLogChangesNothingInTheResult(): void
    {
        $silent = $this->validate(self::MESSAGE, null, false);
        $logged = $this->validate(self::MESSAGE, new RecordingLogger(), true);

        $this->assertEquals($silent->result->getFindings(), $logged->result->getFindings());
        $this->assertEquals(
            array_map(static fn (RecordedCheck $recorded) => $recorded->check, $silent->result->getChecks()),
            array_map(static fn (RecordedCheck $recorded) => $recorded->check, $logged->result->getChecks())
        );
    }

    public function testFacadePassesItsLoggerAndDebugMode(): void
    {
        $logger = new RecordingLogger();
        $hl7 = new HL7Message($logger);
        $hl7->parse(self::MESSAGE);

        $hl7->validate(self::PROFILES);
        $this->assertCount(2, $logger->records);

        $hl7->setDebug(true);
        $hl7->validate(self::PROFILES);
        $this->assertGreaterThan(6, count($logger->messages('debug')));

        $hl7->setDebug(false);
        $before = count($logger->records);
        $hl7->validate(self::PROFILES);
        $this->assertCount($before + 2, $logger->records);
    }

    private function validate(string $hl7, ?RecordingLogger $logger, bool $debug): ValidationOutcome
    {
        $message = (new HL7Parser())->parse($hl7);
        $profile = ProfileDirectory::open(self::PROFILES . '/json-2.5')
            ->messageProfile($message->getMessageCode(), $message->getTriggerEvent(), $message->getStructure());

        $validator = $logger === null ? new MessageValidator() : new MessageValidator($logger, $debug);

        return $validator->validate($message, $profile);
    }
}
