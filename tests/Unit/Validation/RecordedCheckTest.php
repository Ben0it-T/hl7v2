<?php
declare(strict_types=1);

namespace HL7v2\Tests\Unit\Validation;

use HL7v2\Validation\Check;
use HL7v2\Validation\Finding;
use HL7v2\Validation\FindingType;
use HL7v2\Validation\RecordedCheck;
use HL7v2\Validation\Severity;
use PHPUnit\Framework\TestCase;

/**
 * A recorded check holds the finding its check gives, and only that one.
 */
final class RecordedCheckTest extends TestCase
{
    public function testCheckWithoutFindingIsRecordedWithout(): void
    {
        $check = new Check('Usage', true, 'R present.');

        $this->assertNull((new RecordedCheck($check))->finding);
    }

    public function testCheckIsRecordedWithItsFinding(): void
    {
        $check = new Check('Required element', false, 'PV1 required.', FindingType::RequiredAbsent, null, 'PV1');
        $finding = new Finding(Severity::Error, FindingType::RequiredAbsent, 'PV1 required.', null, 'PV1');

        $this->assertSame($finding, (new RecordedCheck($check, $finding))->finding);
    }

    public function testCheckGivingAFindingIsRefusedWithout(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RecordedCheck(new Check('Required element', false, 'PV1 required.', FindingType::RequiredAbsent));
    }

    public function testFindingOfAnotherTypeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RecordedCheck(
            new Check('Required element', false, 'PV1 required.', FindingType::RequiredAbsent),
            new Finding(Severity::Error, FindingType::Cardinality, 'PV1 required.')
        );
    }

    public function testCheckWithoutFindingIsRefusedWithOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RecordedCheck(
            new Check('Usage', true, 'R present.'),
            new Finding(Severity::Info, FindingType::ConditionalPresent, 'R present.')
        );
    }
}
