<?php
declare(strict_types=1);

namespace HL7v2\Tests\Unit\Parser;

use HL7v2\Exception\HL7Exception;
use HL7v2\Parser\HL7Parser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An empty message, and a short one that is not empty.
 */
final class HL7ParserEmptyMessageTest extends TestCase
{
    #[DataProvider('emptyMessages')]
    public function testEmptyMessageIsRefused(string $raw): void
    {
        $this->expectException(HL7Exception::class);
        $this->expectExceptionMessage('Message is empty.');

        (new HL7Parser())->parse($raw);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function emptyMessages(): array
    {
        return [
            'empty string' => [''],
            'whitespace only' => [" \r\n\t"],
        ];
    }

    /**
     * "0" is not empty: it must be refused as a message without a valid MSH
     * segment, not as an empty message.
     */
    #[DataProvider('nonEmptyMessages')]
    public function testNonEmptyMessageIsJudgedOnItsHeader(string $raw): void
    {
        $this->expectException(HL7Exception::class);
        $this->expectExceptionMessage('This is not a valid message. Please check MSH segment.');

        (new HL7Parser())->parse($raw);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonEmptyMessages(): array
    {
        return [
            'zero' => ['0'],
            'zero after leading whitespace' => ["\r\n0"],
        ];
    }
}
