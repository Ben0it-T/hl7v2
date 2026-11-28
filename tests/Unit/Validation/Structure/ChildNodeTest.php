<?php
declare(strict_types=1);

namespace HL7v2\Tests\Unit\Validation\Structure;

use HL7v2\Parser\HL7Parser;
use HL7v2\Profile\Definition\GroupNode;
use HL7v2\Profile\ProfileDirectory;
use HL7v2\Validation\Finding;
use HL7v2\Validation\MessageValidator;
use HL7v2\Validation\ProfiledMessage;
use HL7v2\Validation\RecordedCheck;
use HL7v2\Validation\Structure\ChildNode;
use HL7v2\Validation\Structure\GroupOccurrence;
use HL7v2\Validation\Structure\UnplacedSegment;
use PHPUnit\Framework\TestCase;

/**
 * The child nodes of a group occurrence, present or not, with the checks
 * made on each node (ProfiledMessage::childrenOf()).
 */
final class ChildNodeTest extends TestCase
{
    private const PROFILES = __DIR__ . '/../../../../profiles';

    /**
     * ADT^A01 without PV1, with two PD1 (one beyond the maximum), a not
     * defined segment ZZA and a PROCEDURE group.
     */
    private const MESSAGE = "MSH|^~\\&|||||20260101120000||ADT^A01^ADT_A01|1|P|2.5\r"
        . "EVN|A01|20260101120000\r"
        . "PID|1||1^^^AUTH^PI||DOE^JOHN\r"
        . "PD1|\r"
        . "PD1|\r"
        . "ZZA|1\r"
        . "PR1|1||1^PROC";

    public function testEveryChildOfTheProfileInProfileOrder(): void
    {
        $tree = $this->validate();
        $children = $tree->childrenOf($tree->root);

        $this->assertSame($tree->root->node->children, array_map(static fn (ChildNode $child) => $child->node, $children));
        $this->assertSame(
            ['MSH', 'SFT', 'EVN', 'PID', 'PD1', 'ROL', 'NK1', 'PV1', 'PV2', 'ROL2'],
            array_slice(array_map(static fn (ChildNode $child): string => $child->path, $children), 0, 10)
        );
    }

    public function testPresentNodeWithItsOccurrencesAndItsCount(): void
    {
        $tree = $this->validate();
        $children = $this->byPath($tree->childrenOf($tree->root));

        $this->assertTrue($children['MSH']->isPresent());
        $this->assertCount(1, $children['MSH']->occurrences);
        $this->assertSame(["Segment 'MSH' cardinality is [1..1]. Found 1 time(s)."], self::descriptions($children['MSH']));

        // Beyond its maximum: reported on the occurrence in excess, not on the node.
        $this->assertCount(2, $children['PD1']->occurrences);
        $this->assertSame([], $children['PD1']->checks());
        $this->assertSame(['cardinality'], self::types($tree->findingsOf($children['PD1']->occurrences[1])));
    }

    public function testAbsentNodeWithItsChecks(): void
    {
        $tree = $this->validate();
        $children = $this->byPath($tree->childrenOf($tree->root));

        $this->assertFalse($children['PV1']->isPresent());
        $this->assertSame([], $children['PV1']->occurrences);
        $this->assertSame(['requiredAbsent'], self::types($children['PV1']->findings()));

        $this->assertSame(["Segment 'SFT' usage is O; absent."], self::descriptions($children['SFT']));
        $this->assertSame([], $children['SFT']->findings());
        $this->assertSame(["Segment 'ROL' usage is O; absent."], self::descriptions($children['ROL2']));

        $this->assertInstanceOf(GroupNode::class, $children['INSURANCE']->node);
        $this->assertSame(["Group 'INSURANCE' usage is O; absent."], self::descriptions($children['INSURANCE']));
    }

    public function testChildrenOfANestedGroupOccurrence(): void
    {
        $tree = $this->validate();
        $procedure = $this->byPath($tree->childrenOf($tree->root))['PROCEDURE']->occurrences[0];
        $this->assertInstanceOf(GroupOccurrence::class, $procedure);

        $children = $this->byPath($tree->childrenOf($procedure));

        $this->assertSame(['PROCEDURE[1]/PR1', 'PROCEDURE[1]/ROL'], array_keys($children));
        $this->assertTrue($children['PROCEDURE[1]/PR1']->isPresent());
        $this->assertSame(["Segment 'ROL' usage is O; absent."], self::descriptions($children['PROCEDURE[1]/ROL']));
    }

    public function testTheChecksOfAGroupOccurrenceAreThoseOfItsChildNodes(): void
    {
        $tree = $this->validate();

        // The root has no check of its own: each check is on one child node, in order.
        // Spread operator (...): passes the lists of checks to array_merge() as separate arguments.
        $this->assertSame(
            $tree->checksOf($tree->root),
            array_merge(...array_map(static fn (ChildNode $child): array => $child->checks(), $tree->childrenOf($tree->root)))
        );

        // A segment without place is not a child node: it is read in the items.
        $this->assertInstanceOf(UnplacedSegment::class, $tree->root->items[5]);
    }

    private function validate(): ProfiledMessage
    {
        $message = (new HL7Parser())->parse(self::MESSAGE);
        $profile = ProfileDirectory::open(self::PROFILES . '/json-2.5')
            ->messageProfile($message->getMessageCode(), $message->getTriggerEvent(), $message->getStructure());

        return (new MessageValidator())->validate($message, $profile)->profiledMessage;
    }

    /**
     * @param list<ChildNode> $children
     *
     * @return array<string, ChildNode>
     */
    private function byPath(array $children): array
    {
        $byPath = [];
        foreach ($children as $child) {
            $byPath[$child->path] = $child;
        }

        return $byPath;
    }

    /**
     * @return list<string>
     */
    private static function descriptions(ChildNode $child): array
    {
        return array_map(static fn (RecordedCheck $recorded): string => $recorded->check->description, $child->checks());
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<string>
     */
    private static function types(array $findings): array
    {
        return array_map(static fn (Finding $finding): string => $finding->type->value, $findings);
    }
}
