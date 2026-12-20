<?php
declare(strict_types=1);

namespace HL7v2\Tests\Unit\Validation;

use HL7v2\HL7Message;
use HL7v2\Model\Location;
use HL7v2\Profile\Definition\Cardinality;
use HL7v2\Profile\Definition\GroupNode;
use HL7v2\Profile\Definition\SegmentDefinition;
use HL7v2\Profile\Definition\SegmentNode;
use HL7v2\Profile\Definition\Usage;
use HL7v2\Validation\Check;
use HL7v2\Validation\Finding;
use HL7v2\Validation\FindingType;
use HL7v2\Validation\ProfiledMessage;
use HL7v2\Validation\RecordedCheck;
use HL7v2\Validation\Severity;
use HL7v2\Validation\Structure\GroupOccurrence;
use HL7v2\Validation\Structure\SegmentOccurrence;
use HL7v2\Validation\Structure\StructureMatcher;
use HL7v2\Validation\Structure\UnplacedSegment;
use PHPUnit\Framework\TestCase;

/**
 * Checks, with their findings, attached to the occurrences of the Profiled
 * message: each element holds its own.
 */
final class ProfiledMessageTest extends TestCase
{
    public function testFindingsOfEachElementInOrder(): void
    {
        [$root, $msh, $pid] = $this->tree();
        $profiled = new ProfiledMessage($root);

        $first = self::recorded(Severity::Warning, FindingType::WithdrawnPresent);
        $second = self::recorded(Severity::Error, FindingType::Cardinality);
        $other = self::recorded(Severity::Error, FindingType::RequiredAbsent);
        $profiled->attachCheck($pid, $first);
        $profiled->attachCheck($root, $other);
        $profiled->attachCheck($pid, new RecordedCheck(new Check('Usage', true, "Segment 'PID' usage is R.")));
        $profiled->attachCheck($pid, $second);

        $this->assertSame($root, $profiled->root);
        $this->assertSame([$first->finding, $second->finding], $profiled->findingsOf($pid));
        $this->assertSame([$other->finding], $profiled->findingsOf($root));
        $this->assertSame([], $profiled->findingsOf($msh));
    }

    public function testHasErrorReadsOnlyTheElementItsOwnFindings(): void
    {
        [$root, $msh, $pid] = $this->tree();
        $profiled = new ProfiledMessage($root);

        $profiled->attachCheck($msh, self::recorded(Severity::Warning, FindingType::ZSegmentNotDefined));
        $profiled->attachCheck($msh, self::recorded(Severity::Info, FindingType::BackwardPresent));
        $profiled->attachCheck($pid, self::recorded(Severity::Error, FindingType::NotAllowedPresent));

        $this->assertFalse($profiled->hasError($msh));
        $this->assertTrue($profiled->hasError($pid));
        // An Error of a child is not an Error of its parent.
        $this->assertFalse($profiled->hasError($root));
    }

    public function testRankAndSegmentOfALocation(): void
    {
        // MSH, NK1, NK1, PID, then NK1 without place (after PID).
        $structure = new GroupNode('ROOT', Usage::Required, new Cardinality(1, 1), [
            new SegmentNode(Usage::Required, new Cardinality(1, 1), new SegmentDefinition('MSH', 'MSH', '', [])),
            new SegmentNode(Usage::Optional, new Cardinality(0, null), new SegmentDefinition('NK1', 'NK1', '', [])),
            new SegmentNode(Usage::Required, new Cardinality(1, 1), new SegmentDefinition('PID', 'PID', '', [])),
        ]);
        $hl7 = new HL7Message();
        $hl7->parse("MSH|^~\\&|APP|FAC|APP|FAC|20260101120000||ADT^A01|1|P|2.5\rNK1|1\rNK1|2\rPID|1\rNK1|3");
        $message = $hl7->getMessage();
        $this->assertNotNull($message);
        $profiled = new ProfiledMessage((new StructureMatcher())->match($structure, $message));
        $segments = $profiled->root->segments();

        $this->assertSame([1, 1, 2, 1, 3], array_map($profiled->rankOf(...), [1, 2, 3, 4, 5]));

        $this->assertSame($segments[2], $profiled->segmentOf(Location::parse('NK1[2]-1')));
        $this->assertSame($segments[3], $profiled->segmentOf(Location::parse('PID-3.1')));
        $unplaced = $profiled->segmentOf(Location::parse('NK1[3]'));
        $this->assertInstanceOf(UnplacedSegment::class, $unplaced);
        $this->assertSame(5, $unplaced->position);
        $this->assertNull($profiled->segmentOf(Location::parse('NK1[4]')));
        $this->assertNull($profiled->segmentOf(Location::parse('PV1')));

        $this->expectException(\OutOfRangeException::class);
        $profiled->rankOf(6);
    }
    public function testChecksOfEachElementInOrderWithTheirFinding(): void
    {
        [$root, $msh, $pid] = $this->tree();
        $profiled = new ProfiledMessage($root);

        $usage = new RecordedCheck(new Check('Usage', true, "Segment 'PID' usage is R."));
        $length = self::recorded(Severity::Error, FindingType::Length);
        $profiled->attachCheck($pid, $usage);
        $profiled->attachCheck($pid, $length);

        $this->assertSame([$usage, $length], $profiled->checksOf($pid));
        $this->assertSame([], $profiled->checksOf($msh));
        $this->assertSame([], $profiled->fieldsOf($pid));
    }

    /**
     * A tree MSH, PID with its two segment occurrences.
     *
     * @return array{0: GroupOccurrence, 1: SegmentOccurrence, 2: SegmentOccurrence}
     */
    private function tree(): array
    {
        $structure = new GroupNode('ROOT', Usage::Required, new Cardinality(1, 1), [
            new SegmentNode(Usage::Required, new Cardinality(1, 1), new SegmentDefinition('MSH', 'MSH', '', [])),
            new SegmentNode(Usage::Required, new Cardinality(1, 1), new SegmentDefinition('PID', 'PID', '', [])),
        ]);

        $hl7 = new HL7Message();
        $hl7->parse("MSH|^~\\&|APP|FAC|APP|FAC|20260101120000||ADT^A01|1|P|2.5\rPID|1");
        $message = $hl7->getMessage();
        $this->assertNotNull($message);

        $root = (new StructureMatcher())->match($structure, $message);
        [$msh, $pid] = $root->items;
        $this->assertInstanceOf(SegmentOccurrence::class, $msh);
        $this->assertInstanceOf(SegmentOccurrence::class, $pid);

        return [$root, $msh, $pid];
    }

    /**
     * A check that gives a finding of a type, with a severity.
     */
    private static function recorded(Severity $severity, FindingType $type): RecordedCheck
    {
        return new RecordedCheck(
            new Check($type->value, false, $type->value, $type),
            new Finding($severity, $type, $type->value)
        );
    }
}
