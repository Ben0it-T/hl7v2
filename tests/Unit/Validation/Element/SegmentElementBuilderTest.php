<?php
declare(strict_types=1);

namespace HL7v2\Tests\Unit\Validation\Element;

use HL7v2\Model\Location;
use HL7v2\Parser\HL7Parser;
use HL7v2\Profile\ProfileDirectory;
use HL7v2\Validation\Element\FieldElement;
use HL7v2\Validation\FindingType;
use HL7v2\Validation\MessageValidator;
use HL7v2\Validation\ProfiledMessage;
use HL7v2\Validation\RecordedCheck;
use HL7v2\Validation\Structure\SegmentOccurrence;
use HL7v2\Validation\Structure\UnplacedSegment;
use PHPUnit\Framework\TestCase;

/**
 * The elements of each segment of the Profiled message (fields down to
 * sub-components), built before the checks, and the checks attached to them.
 */
final class SegmentElementBuilderTest extends TestCase
{
    private const PROFILES = __DIR__ . '/../../../../profiles';

    private const MESSAGE = "MSH|^~\\&|||||20260101120000||ADT^A01^ADT_A01|1|P|2.5\r"
        . "EVN||20260101120000\r"
        . "PID|1||123^^^HOSP&1.2&ISO^MR~456||DOE^JOHN|||||||||||||||||||||||||||||||||||EXTRA\r"
        . "ZZA|1|X^Y\r"
        . "PV1|1|I\r"
        . "OBX|1|CE|CODE||A^Alpha^HL70136";

    public function testFieldsOfTheDefinitionThenThoseOfTheMessage(): void
    {
        $fields = $this->fields($this->validate(), 'PID');

        // PID has 39 fields in 2.5; the message has a 40th.
        $this->assertCount(40, $fields);
        $this->assertSame(range(1, 40), array_map(static fn (FieldElement $field): int => $field->position, $fields));
        $this->assertSame('PID.3', $fields[2]->field?->definition->id);
        $this->assertSame('CX', $fields[2]->dataType?->name);
        $this->assertNull($fields[39]->field);
        $this->assertSame('PID-40', $fields[39]->location->toShortString());

        // PID-4 empty: a value without content.
        $this->assertSame('', $fields[3]->repetitions[0]->raw);
        $this->assertSame([], $fields[3]->repetitions[0]->components);

        // PV1-3, after the last field of the segment: no value, no repetition.
        $pv1 = $this->fields($this->validate(), 'PV1');
        $this->assertCount(52, $pv1);
        $this->assertNull($pv1[2]->value);
        $this->assertSame([], $pv1[2]->repetitions);
    }

    public function testRepetitionsComponentsAndSubComponents(): void
    {
        $pid3 = $this->fields($this->validate(), 'PID')[2];

        $this->assertCount(2, $pid3->repetitions);
        $first = $pid3->repetitions[0];
        $this->assertSame('PID-3', $first->location->toShortString());
        $this->assertSame(1, $first->location->repetition);
        $this->assertSame('123^^^HOSP&1.2&ISO^MR', $first->raw);

        // Every component of CX, present or not.
        $this->assertCount(10, $first->components);
        $this->assertSame('', $first->components[1]->raw);
        $this->assertNull($first->components[5]->value);
        $this->assertSame('', $first->components[5]->raw);
        $this->assertCount(10, $pid3->repetitions[1]->components);
        $this->assertNull($pid3->repetitions[1]->components[1]->value);
        $hd = $first->components[3];
        $this->assertSame('CX.4', $hd->definition?->id);
        $this->assertSame('HD', $hd->dataType?->name);
        $this->assertSame(['HOSP', '1.2', 'ISO'], array_map(static fn ($sub): string => $sub->raw, $hd->subComponents));
        $this->assertSame('PID-3.4.2', $hd->subComponents[1]->location->toShortString());

        // A primitive component with a single sub-component has no children.
        $this->assertSame([], $first->components[0]->subComponents);
    }

    public function testNotDefinedSegmentHasTheFieldsOfTheMessageOnly(): void
    {
        $fields = $this->fields($this->validate(), 'ZZA');

        $this->assertCount(2, $fields);
        $this->assertNull($fields[0]->field);
        $this->assertNull($fields[1]->dataType);
        // Unknown data type with two components: both, without definition.
        $this->assertSame(['X', 'Y'], array_map(static fn ($component): string => $component->raw, $fields[1]->repetitions[0]->components));
        $this->assertNull($fields[1]->repetitions[0]->components[0]->definition);
        $this->assertSame([], $fields[0]->checks());
    }

    public function testVariesFieldTakesTheDataTypeOfItsTypeField(): void
    {
        $obx5 = $this->fields($this->validate(), 'OBX')[4];

        $this->assertSame(2, $obx5->varies?->typeField);
        $this->assertSame('CE', $obx5->varies->name);
        $this->assertSame('CE', $obx5->dataType?->name);
        $this->assertCount(6, $obx5->repetitions[0]->components);
        $this->assertSame(
            ["Field 'Observation Value' (OBX.5) data type is CE, given by OBX-2."],
            array_values(array_filter(
                array_map(static fn (RecordedCheck $recorded): string => $recorded->check->description, $obx5->checks()),
                static fn (string $description): bool => str_contains($description, 'data type is')
            ))
        );
    }

    public function testVariesFieldWithoutValueHasNoDataType(): void
    {
        $profiled = $this->validate(str_replace('OBX|1|CE|CODE||A^Alpha^HL70136', 'OBX|1|CE|CODE', self::MESSAGE));
        $obx5 = $this->fields($profiled, 'OBX')[4];

        $this->assertSame('CE', $obx5->varies?->type?->name);
        $this->assertNull($obx5->dataType);
    }

    public function testEachCheckIsOnItsElement(): void
    {
        $profiled = $this->validate();
        $pid = $this->fields($profiled, 'PID');

        $this->assertSame(['Usage', 'Cardinality'], $this->types($pid[2]->checks()));
        $this->assertContains('Length', $this->types($pid[2]->repetitions[0]->checks()));
        $this->assertSame(['Element in excess'], $this->types($pid[39]->checks()));
        $this->assertSame([FindingType::ElementInExcess], array_map(static fn ($finding) => $finding->type, $pid[39]->findings()));
        $this->assertSame($pid[39]->findings()[0], $pid[39]->checks()[0]->finding);
    }

    public function testElementAtALocation(): void
    {
        $profiled = $this->validate();
        $pid = $this->fields($profiled, 'PID');

        $this->assertSame($pid[2], $profiled->elementAt(new Location('PID', 1, 3)));
        $this->assertSame($pid[2]->repetitions[1], $profiled->elementAt(new Location('PID', 1, 3, 2)));
        $this->assertSame($pid[2]->repetitions[0]->components[3], $profiled->elementAt(new Location('PID', 1, 3, 1, 4)));
        $this->assertSame(
            $pid[2]->repetitions[0]->components[3]->subComponents[2],
            $profiled->elementAt(new Location('PID', 1, 3, 1, 4, 3))
        );
        $this->assertNull($profiled->elementAt(new Location('PID')));
        $this->assertNull($profiled->elementAt(new Location('PID', 1, 3, 3)));
        $this->assertNull($profiled->elementAt(new Location('PID', 2, 3)));
    }

    public function testParseIssueIsOnItsElement(): void
    {
        $profiled = $this->validate(str_replace('P|2.5', 'P|2.5||||||FOO-CHARSET', self::MESSAGE));
        $msh18 = $this->fields($profiled, 'MSH')[17];

        $this->assertSame('Parse', $msh18->checks()[0]->check->type);
        $this->assertSame(FindingType::ParseIssue, $msh18->checks()[0]->finding?->type);
    }

    private function validate(string $hl7 = self::MESSAGE): ProfiledMessage
    {
        $message = (new HL7Parser())->parse($hl7);
        $profile = ProfileDirectory::open(self::PROFILES . '/json-2.5')
            ->messageProfile($message->getMessageCode(), $message->getTriggerEvent(), $message->getStructure());

        return (new MessageValidator())->validate($message, $profile)->profiledMessage;
    }

    /**
     * Fields of the first segment of a name.
     *
     * @return list<FieldElement>
     */
    private function fields(ProfiledMessage $profiled, string $name): array
    {
        foreach ($profiled->root->segments() as $item) {
            if ($item->segment->getName() === $name) {
                $this->assertInstanceOf($name === 'ZZA' ? UnplacedSegment::class : SegmentOccurrence::class, $item);

                return $profiled->fieldsOf($item);
            }
        }
        $this->fail("No segment $name.");
    }

    /**
     * @param list<RecordedCheck> $checks
     *
     * @return list<string>
     */
    private function types(array $checks): array
    {
        return array_map(static fn (RecordedCheck $recorded): string => $recorded->check->type, $checks);
    }
}
