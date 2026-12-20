<?php
declare(strict_types=1);

namespace HL7v2\Tests\Unit;

use HL7v2\Exception\HL7Exception;
use HL7v2\HL7Message;
use HL7v2\Model\Location;
use HL7v2\Profile\ProfileDirectory;
use HL7v2\Validation\Element\ComponentElement;
use HL7v2\Validation\Element\FieldElement;
use HL7v2\Validation\Element\RepetitionElement;
use HL7v2\Validation\Finding;
use HL7v2\Validation\ProfiledMessage;
use HL7v2\Validation\Structure\GroupOccurrence;
use PHPUnit\Framework\TestCase;

final class HL7MessageTest extends TestCase
{
    private const PROFILES = __DIR__ . '/../../profiles';

    private const ADT_A01 = "MSH|^~\\&|APP|FAC|APP|FAC|20260101120000||ADT^A01^ADT_A01|1|P|2.5\r"
        . "EVN|A01|20260101120000\r"
        . "PID|1||1^^^AUTH^PI||DOE^JOHN\r"
        . "PV1|1|I";

    private const ADT_A03 = "MSH|^~\\&|APP|FAC|APP|FAC|20260101120000||ADT^A03^ADT_A03|2|P|2.5\r"
        . "EVN|A03|20260101120000\r"
        . "PID|1||1^^^AUTH^PI||DOE^JOHN\r"
        . "PV1|1|I";

    public function testParseHasNoValidationResult(): void
    {
        $hl7 = new HL7Message();
        $hl7->parse(self::ADT_A01);

        $this->assertNull($hl7->getValidationResult());
    }

    public function testParseResetsValidationState(): void
    {
        $hl7 = new HL7Message();
        $hl7->parse(self::ADT_A01);
        $hl7->validate(self::PROFILES);
        $this->assertNotNull($hl7->getValidationResult());

        $hl7->parse(self::ADT_A03);

        // The profiled message is reset too (getProfiledTree(), toDatatypeXml()).
        $this->assertNull($hl7->getValidationResult());
    }

    public function testFailedParseResetsState(): void
    {
        $hl7 = new HL7Message();
        $hl7->parse(self::ADT_A01);
        $hl7->validate(self::PROFILES);

        try {
            $hl7->parse('');
            $this->fail('An empty message must be refused.');
        } catch (HL7Exception) {
            // Expected: the previous message and its validation are discarded anyway.
        }

        $this->assertNull($hl7->getMessage());
        $this->assertNull($hl7->getValidationResult());
        $this->expectException(HL7Exception::class);
        $this->expectExceptionMessage('No profiled message available');
        $hl7->getProfiledTree();
    }

    public function testDatatypeXmlRequiresValidationAfterNewParse(): void
    {
        $hl7 = new HL7Message();
        $hl7->parse(self::ADT_A01);
        $hl7->validate(self::PROFILES);
        $hl7->parse(self::ADT_A03);

        $this->expectException(HL7Exception::class);
        $this->expectExceptionMessage('No profiled message available');

        $hl7->toDatatypeXml();
    }

    public function testFindingsRequireValidation(): void
    {
        $hl7 = new HL7Message();
        $hl7->parse(self::ADT_A01);

        $this->expectException(HL7Exception::class);
        $this->expectExceptionMessage('No validation result available');

        $hl7->getFindings();
    }

    public function testFindingsRequireValidationAfterNewParse(): void
    {
        $hl7 = new HL7Message();
        $hl7->parse(self::ADT_A01);
        $hl7->validate(self::PROFILES);
        $hl7->parse(self::ADT_A03);

        $this->expectException(HL7Exception::class);
        $this->expectExceptionMessage('No validation result available');

        $hl7->getFindings();
    }

    public function testFindingsAreTheOnesOfTheValidationResult(): void
    {
        $hl7 = new HL7Message();
        $hl7->parse(self::ADT_A01 . "\rZZA|1");
        $result = $hl7->validate(self::PROFILES);

        $this->assertSame($result->getFindings(), $hl7->getFindings());
        $this->assertContains(
            ['Warning', 'zSegmentNotDefined', 'ZZA'],
            array_map(
                static fn (Finding $finding): array => [
                    $finding->severity->value,
                    $finding->type->value,
                    $finding->location?->toShortString(),
                ],
                $hl7->getFindings()
            )
        );
    }

    public function testProfiledTreeRequiresValidation(): void
    {
        $hl7 = new HL7Message();
        $hl7->parse(self::ADT_A01);

        $this->expectException(HL7Exception::class);
        $this->expectExceptionMessage('No profiled message available. Validate the message first.');

        $hl7->getProfiledTree();
    }

    public function testProfiledTreeRequiresValidationAfterNewParse(): void
    {
        $hl7 = new HL7Message();
        $hl7->parse(self::ADT_A01);
        $hl7->validate(self::PROFILES);
        $hl7->getProfiledTree();
        $hl7->parse(self::ADT_A03);

        $this->expectException(HL7Exception::class);

        $hl7->getProfiledTree();
    }

    public function testProfiledTreeOfTheValidation(): void
    {
        // The message of the README.
        $hl7 = new HL7Message();
        $hl7->parse("MSH|^~\\&|APP|FAC|APP|FAC|20260101120000||ADT^A01^ADT_A01|1|P|2.5\r"
            . "EVN|A01|20260101120000\r"
            . "PID|1||1^^^AUTH^PI~2^^^AUTH^QQ|||||Z\r"
            . "ZZA|1");
        $result = $hl7->validate(self::PROFILES);
        $tree = $hl7->getProfiledTree();

        $this->assertSame('ADT_A01', $tree->root->node->name);
        $component = $tree->elementAt(Location::parse('PID-3[2].5'));
        $this->assertInstanceOf(ComponentElement::class, $component);
        $this->assertSame('Identifier Type Code', $component->definition?->longName);
        $this->assertSame('QQ', $component->raw);
        $this->assertSame(['tableHL7'], array_map(static fn (Finding $finding): string => $finding->type->value, $component->findings()));

        // The value of PID-8 is judged on its repetition, the field holds its usage.
        $pid8 = $tree->elementAt(Location::parse('PID-8'));
        $this->assertInstanceOf(RepetitionElement::class, $pid8);
        $this->assertSame(['tableUser'], array_map(static fn (Finding $finding): string => $finding->type->value, $pid8->findings()));
        $field = $tree->elementAt(new Location('PID', 1, 8));
        $this->assertInstanceOf(FieldElement::class, $field);
        $this->assertSame([], $field->findings());

        // Each finding of the result is on one element or one occurrence of the tree, once.
        $this->assertSame([], $tree->findingsOf($tree->root->segments()[2]));
        $inTree = self::findingsInTree($tree, $tree->root);
        $this->assertCount(12, $result->getFindings());
        $this->assertCount(12, $inTree);
        foreach ($result->getFindings() as $finding) {
            $this->assertContains($finding, $inTree);
        }
    }

    /**
     * Findings of a group occurrence and of everything it holds.
     *
     * @return list<Finding>
     */
    private static function findingsInTree(ProfiledMessage $tree, GroupOccurrence $occurrence): array
    {
        $findings = $tree->findingsOf($occurrence);
        foreach ($occurrence->items as $item) {
            if ($item instanceof GroupOccurrence) {
                // Spread operator (...): puts the elements of each array one after the other, as array_merge() does for lists.
                $findings = [...$findings, ...self::findingsInTree($tree, $item)];
                continue;
            }
            $findings = [...$findings, ...$tree->findingsOf($item)];
            foreach ($tree->fieldsOf($item) as $field) {
                $findings = [...$findings, ...$field->findings()];
                foreach ($field->repetitions as $repetition) {
                    $findings = [...$findings, ...$repetition->findings()];
                    foreach ($repetition->components as $component) {
                        $findings = [...$findings, ...$component->findings()];
                        foreach ($component->subComponents as $subComponent) {
                            $findings = [...$findings, ...$subComponent->findings()];
                        }
                    }
                }
            }
        }

        return $findings;
    }

    public function testValidateChoosesTheProfileOfTheVersion(): void
    {
        $hl7 = new HL7Message();
        $hl7->parse(self::ADT_A01);
        $result = $hl7->validate(self::PROFILES);

        $this->assertTrue($result->isValid());
        $this->assertSame('ADT_A01', $hl7->getProfiledTree()->root->node->name);
        $this->assertStringContainsString('<ADT_A01 xmlns="urn:hl7-org:v2xml">', $hl7->toDatatypeXml());
    }

    public function testValidateAgainstAProfileDirectory(): void
    {
        // MSH-21 is required in IHE PAM FR, optional in HL7 2.5.
        $hl7 = new HL7Message();
        $hl7->parse(self::ADT_A01);

        $this->assertTrue($hl7->validate(self::PROFILES . '/json-2.5')->isValid());
        $this->assertContains(
            ['Error', 'requiredAbsent', 'MSH-21'],
            array_map(
                static fn (Finding $finding): array => [
                    $finding->severity->value,
                    $finding->type->value,
                    $finding->location?->toShortString(),
                ],
                $hl7->validate(self::PROFILES . '/json-2.5-IHEPAMFR/')->getFindings()
            )
        );
    }

    public function testValidateRefusesAVersionWithoutProfile(): void
    {
        $hl7 = new HL7Message();
        $hl7->parse(str_replace('|P|2.5', '|P|9.9', self::ADT_A01));

        $this->expectException(HL7Exception::class);
        $this->expectExceptionMessage('HL7 version 9.9 is not supported.');

        $hl7->validate(self::PROFILES);
    }

    public function testValidateWithProfileReusesAnOpenedProfile(): void
    {
        $profile = ProfileDirectory::open(self::PROFILES . '/json-2.5');
        $hl7 = new HL7Message();

        $hl7->parse(self::ADT_A01);
        $this->assertTrue($hl7->validateWithProfile($profile)->isValid());
        $this->assertSame('ADT_A01', $hl7->getProfiledTree()->root->node->name);

        $hl7->parse(self::ADT_A03);
        $this->assertTrue($hl7->validateWithProfile($profile)->isValid());
        $this->assertSame('ADT_A03', $hl7->getProfiledTree()->root->node->name);
    }

    public function testValidateWithProfileRequiresAParsedMessage(): void
    {
        $this->expectException(HL7Exception::class);
        $this->expectExceptionMessage('No message parsed.');

        (new HL7Message())->validateWithProfile(ProfileDirectory::open(self::PROFILES . '/json-2.5'));
    }
}
