<?php
declare(strict_types=1);

namespace HL7v2\Tests\Unit\Comparator;

use HL7v2\Comparator\SegmentAligner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SegmentAlignerTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, list<string>, array<int, int>, list<int>}>
     */
    public static function messages(): iterable
    {
        // left, right (name and values), right index by left index, left indexes moved
        yield 'empty'                     => [[], [], [], []];
        yield 'same order'                => [['A 1', 'B 1'], ['A 1', 'B 1'], [0 => 0, 1 => 1], []];
        yield 'nothing in common'         => [['A 1'], ['B 1'], [], []];
        yield 'one side only'             => [['A 1', 'X 1', 'B 1'], ['A 1', 'B 1', 'Y 1'], [0 => 0, 2 => 1], []];
        yield 'changed at its place'      => [['A 1', 'B 1', 'C 1'], ['A 1', 'B 2', 'C 1'], [0 => 0, 1 => 1, 2 => 2], []];
        yield 'moved down'                => [['A 1', 'B 1', 'C 1', 'D 1'], ['A 1', 'C 1', 'D 1', 'B 1'], [0 => 0, 1 => 3, 2 => 1, 3 => 2], [1]];
        yield 'moved up'                  => [['A 1', 'B 1', 'C 1', 'D 1'], ['A 1', 'D 1', 'B 1', 'C 1'], [0 => 0, 1 => 2, 2 => 3, 3 => 1], [3]];
        yield 'the most data in common'   => [['A 1 x y'], ['A 1 z z', 'A 2 x y'], [0 => 1], []];
        yield 'the lighter one is moved'  => [['A 1', 'B 1 2 3'], ['B 1 2 3', 'A 1'], [0 => 1, 1 => 0], [0]];
        yield 'the role is moved'         => [['ROL 1 2 3', 'PV1 1'], ['PV1 1', 'ROL 1 2 3'], [0 => 1, 1 => 0], [0]];
        yield 'the note is moved'         => [['OBR 1 2', 'NTE 1 2 3'], ['NTE 1 2 3', 'OBR 1 9'], [0 => 1, 1 => 0], [1]];
        yield 'changed heavier one stays' => [['A 1', 'B 1 2 3', 'B 4'], ['B 1 2 9', 'A 1', 'B 4'], [0 => 1, 1 => 0, 2 => 2], [0]];
        yield 'repeated, moved, changed'  => [['B 1', 'A 1 2', 'B 2'], ['A 1 2', 'B 3', 'B 4'], [1 => 0, 2 => 1], []];
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     * @param array<int, int> $pairs
     * @param list<int> $moved
     */
    #[DataProvider('messages')]
    public function testAlign(array $left, array $right, array $pairs, array $moved): void
    {
        $result = (new SegmentAligner())->align(self::segments($left), self::segments($right));

        $this->assertSame($pairs, $result['pairs']);
        $this->assertSame($moved, array_keys($result['moved']));
    }

    public function testLargeMessageIsSplitAtItsIdenticalSegments(): void
    {
        $left = $right = [];
        for ($i = 0; $i < 1000; $i++) {
            $left[] = "OBX $i value$i";
            $right[] = $i % 10 === 0 ? "OBX $i other$i" : "OBX $i value$i";
        }
        array_splice($right, 501, 0, ['OBX new new']);

        $result = (new SegmentAligner())->align(self::segments($left), self::segments($right));

        $this->assertSame([], $result['moved']);
        $this->assertCount(1000, $result['pairs']);
        $this->assertSame(500, $result['pairs'][500]);
        $this->assertSame(502, $result['pairs'][501]);
        $this->assertSame(1000, $result['pairs'][999]);
    }

    public function testLargeMessageWithRenumberedSegments(): void
    {
        $left = $right = [];
        for ($i = 1; $i <= 2000; $i++) {
            $left[] = "OBX $i value$i";
            $right[] = 'OBX ' . ($i + 1) . " value$i";
        }
        array_unshift($right, 'OBX 1 new');

        $result = (new SegmentAligner())->align(self::segments($left), self::segments($right));

        $this->assertSame(range(1, 2000), $result['pairs']);
        $this->assertSame([], $result['moved']);
    }

    public function testLargeMessageWithoutIdenticalSegmentIsAssociatedByRank(): void
    {
        $left = $right = [];
        for ($i = 0; $i < 1500; $i++) {
            $left[] = "OBX left$i";
            $right[] = "OBX right$i";
        }

        $result = (new SegmentAligner())->align(self::segments($left), self::segments($right));

        $this->assertSame(range(0, 1499), $result['pairs']);
        $this->assertSame([], $result['moved']);
    }

    public function testWorkIsLimitedForTheWholeMessage(): void
    {
        // Six series of 1200 changed segments, each one below the limit, between common segments.
        $left = $right = [];
        for ($series = 0; $series < 6; $series++) {
            for ($i = 0; $i < 1200; $i++) {
                $left[] = "OBX $i left$series-$i";
                $right[] = "OBX $i right$series-$i";
            }
            $left[] = $right[] = "ZZA 1 end$series";
        }

        $aligner = new SegmentAligner();
        $result = $aligner->align(self::segments($left), self::segments($right));

        $this->assertSame(range(0, count($left) - 1), $result['pairs']);
        $this->assertSame([], $result['moved']);

        // The limit is the one of a comparison: the next one starts again.
        $this->assertSame($result, $aligner->align(self::segments($left), self::segments($right)));
    }

    /**
     * @param list<string> $segments Name and values, separated by spaces.
     *
     * @return list<array{name: string, values: array<string, string>}>
     */
    private static function segments(array $segments): array
    {
        return array_map(static function (string $segment): array {
            $parts = explode(' ', $segment);
            $values = [];
            foreach (array_slice($parts, 1) as $i => $value) {
                $values['-' . ($i + 1) . '[1].1.1'] = $value;
            }

            return ['name' => $parts[0], 'values' => $values];
        }, $segments);
    }
}
