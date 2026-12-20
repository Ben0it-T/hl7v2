<?php
declare(strict_types=1);

namespace HL7v2\Tests\Unit\Validation\Value;

use HL7v2\Profile\Definition\TableDefinition;
use HL7v2\Profile\Definition\TableType;
use HL7v2\Validation\Value\TableMembership;
use PHPUnit\Framework\TestCase;

/**
 * Membership of a value in a table: codes compared as written; the patterns
 * of table 0396 (HL7 v2.5 section 2.17.4); the open rank of tables 0359 and
 * 0418 (HL7 v2.5 section 6.5.2.15 and 6.5.4.14).
 */
final class TableMembershipTest extends TestCase
{
    public function testCodesAreCaseSensitive(): void
    {
        $table = new TableDefinition('0001', 'Administrative Sex', TableType::User, ['F', 'M', 'U']);
        $membership = new TableMembership();

        $this->assertTrue($membership->contains($table, 'F'));
        $this->assertFalse($membership->contains($table, 'f'));
        $this->assertFalse($membership->contains($table, 'X'));
    }

    public function testPatternsOfTheCodingSystemTable(): void
    {
        $table = new TableDefinition('0396', 'Coding system', TableType::HL7, [
            '99zzz or L', '99zzz', 'HL7nnnn', 'IBTnnnn', 'ISOnnnn', 'ISO+', 'LN',
        ]);
        $membership = new TableMembership();

        foreach (['HL70001', 'HL70396', 'ISO639', 'ISO3166', 'IBT0001', '99ABC', '99Z', '99zzz', 'L', 'ISO+', 'LN'] as $value) {
            $this->assertTrue($membership->contains($table, $value), $value);
        }
        foreach (['HL7001', 'HL700001', 'HL7nnnn', 'ISOnnnn', 'ISO', 'ISO 3166', 'IBT', '99', '99-A', '99zzz or L', 'l', 'SNM'] as $value) {
            $this->assertFalse($membership->contains($table, $value), $value);
        }
    }

    public function testLocalCodingSystems(): void
    {
        $membership = new TableMembership();

        foreach (['L', '99LOC', '99Z', '99zzz'] as $codingSystem) {
            $this->assertTrue($membership->isLocalCodingSystem($codingSystem), $codingSystem);
        }
        foreach (['l', '99', 'LN', 'HL70001', '99-A', 'L1'] as $codingSystem) {
            $this->assertFalse($membership->isLocalCodingSystem($codingSystem), $codingSystem);
        }
    }

    public function testPatternOfTheIdentifierTypeTable(): void
    {
        // "NNxxx": NN and an ISO 3166 3-letter country code; the pattern is not
        // a code. A pattern of table 0396 is a code in another table.
        $table = new TableDefinition('0203', 'Identifier type', TableType::User, ['MR', 'NNxxx', 'HL7nnnn']);
        $membership = new TableMembership();

        $this->assertTrue($membership->contains($table, 'MR'));
        $this->assertTrue($membership->contains($table, 'NNFRA'));
        $this->assertTrue($membership->contains($table, 'NNBEL'));
        $this->assertFalse($membership->contains($table, 'NNxxx'));
        $this->assertFalse($membership->contains($table, 'NNFR'));
        $this->assertFalse($membership->contains($table, 'NNfra'));
        $this->assertTrue($membership->contains($table, 'HL7nnnn'));
        $this->assertFalse($membership->contains($table, 'HL70001'));
    }

    public function testPatternsOfTheRepeatPatternTable(): void
    {
        $table = new TableDefinition('0335', 'Repeat pattern', TableType::User, [
            'A', 'BID', 'C', 'D', 'I', 'M', 'Meal Related Timings', 'Once', 'P', 'PRN', 'PRNxxx',
            'Q<integer>D', 'Q<integer>H', 'Q<integer>J<day#>', 'Q<integer>L', 'Q<integer>M', 'Q<integer>S',
            'Q<integer>W', 'QAM', 'QHS', 'QID', 'QOD', 'QPM', 'QSHIFT', 'TID', 'U <spec>', 'V', 'xID',
        ]);
        $membership = new TableMembership();

        foreach (['BID', 'PRN', 'Q6H', 'Q30M', 'Q2D', 'Q1W', 'Q15S', 'Q3L', 'Q2J2', 'Q1J6', 'QJ135',
            '5ID', '12ID', 'ACM', 'PCV', 'ICD', 'PRNQ6H', 'PRNBID', 'BID QOD', 'TID QJ135'] as $value) {
            $this->assertTrue($membership->contains($table, $value), $value);
        }

        // Patterns are not codes; X of xID is 5 or greater; days are 1 to 7;
        // PRN followed by a frequency only; each repeat value must be valid.
        foreach (['Q<integer>H', 'xID', 'Meal Related Timings', 'PRNxxx', 'U <spec>', 'QH', 'Q6X',
            '4ID', 'QJ8', 'ACX', 'PRNX', 'PRNPRN', 'BID Q6X', 'bid'] as $value) {
            $this->assertFalse($membership->contains($table, $value), $value);
        }
    }

    public function testRepeatPatternsAreReadOnlyWhenTheTableHasThem(): void
    {
        // Without its pattern entries, table 0335 holds its codes only.
        $table = new TableDefinition('0335', 'Repeat pattern', TableType::User, ['BID', 'PRN']);
        $membership = new TableMembership();

        $this->assertTrue($membership->contains($table, 'BID PRN'));
        $this->assertFalse($membership->contains($table, 'Q6H'));
        $this->assertFalse($membership->contains($table, 'PRNBID'));
    }

    public function testCodeLWithoutTheLocalPatternEntry(): void
    {
        // HL7 2.4: "99zzz or L" without a separate L.
        $table = new TableDefinition('0396', 'Coding system', TableType::User, ['99zzz or L', 'HL7nnnn']);
        $membership = new TableMembership();

        $this->assertTrue($membership->contains($table, 'L'));
        $this->assertTrue($membership->contains($table, '99LOC'));
    }

    public function testOpenRankOfThePriorityTables(): void
    {
        $membership = new TableMembership();

        foreach (['0359' => '2 ...', '0418' => "2 \u{2026}"] as $id => $openRank) {
            $table = new TableDefinition($id, 'Priority', TableType::HL7, ['0', '1', $openRank]);

            foreach (['0', '1', '2', '3', '10', '99', '02'] as $value) {
                $this->assertTrue($membership->contains($table, $value), "$id $value");
            }
            foreach (['', '-1', '2.5', 'A', '2 ...', ' 3', '3 '] as $value) {
                $this->assertFalse($membership->contains($table, $value), "$id $value");
            }
        }
    }

    public function testOpenRankWrittenAndHigher(): void
    {
        // HL7 2.3.1: "2 and higher".
        $table = new TableDefinition('0359', 'Diagnosis priority', TableType::HL7, ['0', '1', '2 and higher']);
        $membership = new TableMembership();

        $this->assertTrue($membership->contains($table, '1'));
        $this->assertTrue($membership->contains($table, '7'));
        $this->assertFalse($membership->contains($table, '2 and higher'));
    }

    public function testRangeLabelIsNotACode(): void
    {
        // The codes of a range are each in the table; its label is not a code.
        // An open rank is read in the priority tables only.
        $table = new TableDefinition('0112', 'Discharge disposition', TableType::User, ['01', '10', '15', '10 ... 19', "21 \u{2026} 29", '2 ...']);
        $membership = new TableMembership();

        $this->assertTrue($membership->contains($table, '15'));
        $this->assertFalse($membership->contains($table, '10 ... 19'));
        $this->assertFalse($membership->contains($table, "21 \u{2026} 29"));
        $this->assertFalse($membership->contains($table, '16'));
        $this->assertTrue($membership->contains($table, '2 ...'));
        $this->assertFalse($membership->contains($table, '3'));
    }

    public function testEntriesOfAnEmptyElementAreNotCodes(): void
    {
        $membership = new TableMembership();

        foreach (['0078' => 'null', '0207' => 'Not present', '0356' => '<null>'] as $id => $entry) {
            $table = new TableDefinition($id, 'Table', TableType::HL7, ['A', $entry]);
            $this->assertTrue($membership->contains($table, 'A'), $id);
            $this->assertFalse($membership->contains($table, $entry), $id);
        }
    }

    public function testPatternsOfTheExtendedPriorityTable(): void
    {
        $table = new TableDefinition('0485', 'Extended priority codes', TableType::User, [
            'A', 'C', 'P', 'PRN', 'R', 'S', 'T', 'TD<integer>', 'TH<integer>', 'TL<integer>', 'TM<integer>', 'TS<integer>', 'TW<integer>',
        ]);
        $membership = new TableMembership();

        foreach (['S', 'T', 'TS30', 'TM15', 'TH2', 'TD1', 'TW3', 'TL6'] as $value) {
            $this->assertTrue($membership->contains($table, $value), $value);
        }
        foreach (['TH<integer>', 'TH', 'TX2', 'TH2.5', 'th2'] as $value) {
            $this->assertFalse($membership->contains($table, $value), $value);
        }
    }

    public function testPartsOfTheMealRelatedTimings(): void
    {
        // A, P, I, M, D, V are the parts of <timing>C<meal>, not repeat patterns
        // of their own; C ("continuously") is a code.
        $table = new TableDefinition('0335', 'Repeat pattern', TableType::User, ['A', 'C', 'D', 'I', 'M', 'Meal Related Timings', 'P', 'V', 'BID']);
        $membership = new TableMembership();

        foreach (['ACM', 'PCD', 'ICV', 'C', 'BID'] as $value) {
            $this->assertTrue($membership->contains($table, $value), $value);
        }
        foreach (['A', 'P', 'I', 'M', 'D', 'V', 'AC', 'CM'] as $value) {
            $this->assertFalse($membership->contains($table, $value), $value);
        }

        // Without the entry "Meal Related Timings", the lines are codes.
        $table = new TableDefinition('0335', 'Repeat pattern', TableType::User, ['A', 'M']);
        $this->assertTrue($membership->contains($table, 'A'));
    }
}
