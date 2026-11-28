<?php
declare(strict_types=1);

namespace HL7v2\Tests\Unit\Profile;

use HL7v2\Exception\HL7Exception;
use HL7v2\HL7Message;
use HL7v2\Profile\ProfileDirectory;
use HL7v2\Profile\Rules;
use HL7v2\Validation\FindingType;
use HL7v2\Validation\Severity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RulesTest extends TestCase
{
    private const PROFILES = __DIR__ . '/../../../profiles';

    /**
     * Copies of profile directories made by the current test.
     *
     * @var list<string>
     */
    private array $copies = [];

    private const ADT_A01 = "MSH|^~\\&|APP|FAC|APP|FAC|20260101120000||ADT^A01^ADT_A01|1|P|2.5\r"
        . "EVN|Z01|20260101120000\r"
        . "PID|1||1^^^AUTH^PI||DOE^JANE\r"
        . "PV1|1|I";

    /**
     * @return iterable<string, array{string}>
     */
    public static function profiles(): iterable
    {
        foreach (['2.3', '2.3.1', '2.4', '2.5', '2.5-IHEPAMFR'] as $profileId) {
            yield $profileId => [$profileId];
        }
    }

    #[DataProvider('profiles')]
    public function testEveryProfileHasValidRules(string $profileId): void
    {
        $rules = $this->rules($profileId);

        $this->assertSame(Severity::Error, $rules->severity(FindingType::RequiredAbsent));
        $this->assertSame(Severity::Warning, $rules->severity(FindingType::TableUser));
        $this->assertTrue($rules->acceptsLocalCodes('0003'));
        $this->assertNotSame('', $rules->getSource());
    }

    public function testClosedTablesOfIhePamFr(): void
    {
        $rules = $this->rules('2.5-IHEPAMFR');

        $this->assertTrue($rules->isClosedTable('0001'));
        $this->assertTrue($rules->isClosedTable('IHE-FRANCE-ZBE-4'));
        // Declared non-limitative by PAM FR.
        $this->assertFalse($rules->isClosedTable('0063'));
        $this->assertFalse($rules->isClosedTable('IHE-FRANCE-ZFS-6'));
        // HL7 profiles close no table.
        $this->assertFalse($this->rules('2.5')->isClosedTable('0001'));
    }

    public function testLocalCodeAcceptedByTheRules(): void
    {
        $report = $this->validate($this->rulesData('2.5'));

        $this->assertContains(
            "Field 'Event Type Code' (EVN.1) value (Z01) accepted as a local code of table 0003 (HL7 table).",
            $report
        );
    }

    public function testLocalCodeRefusedWithoutTheRule(): void
    {
        $data = $this->rulesData('2.5');
        $data['localCodeTables'] = [];

        $report = $this->validate($data);

        $this->assertContains(
            "Field 'Event Type Code' (EVN.1) value (Z01) not in table 0003 (HL7 table).",
            $report
        );
    }

    public function testMissingRulesFileIsRefused(): void
    {
        $path = $this->copyProfile('2.5');
        unlink("$path/rules.json");

        $this->expectException(HL7Exception::class);
        $this->expectExceptionMessage("File not found: $path/rules.json");

        ProfileDirectory::open($path);
    }

    /**
     * @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>, string}>
     */
    public static function invalidRules(): iterable
    {
        yield 'unknown key' => [
            static fn (array $d): array => $d + ['severity' => []],
            "unknown key(s) severity",
        ];
        yield 'severities missing' => [
            static function (array $d): array { unset($d['severities']); return $d; },
            "'severities' is required",
        ];
        yield 'severity missing' => [
            static function (array $d): array { unset($d['severities']['parseIssue']); return $d; },
            "severity missing for 'parseIssue'",
        ];
        yield 'unknown severity' => [
            static function (array $d): array { $d['severities']['length'] = 'Fatal'; return $d; },
            "unknown severity for 'length'",
        ];
        yield 'unknown finding type' => [
            static function (array $d): array { $d['severities']['spelling'] = 'Error'; return $d; },
            "unknown finding type(s) spelling",
        ];
        yield 'table list not a list' => [
            static function (array $d): array { $d['closedTables'] = ['a' => '0001']; return $d; },
            "'closedTables' must be a list of table ids",
        ];
        yield 'table list missing' => [
            static function (array $d): array { unset($d['localCodeTables']); return $d; },
            "'localCodeTables' must be a list of table ids",
        ];
        yield 'empty table id' => [
            static function (array $d): array { $d['localCodeTables'] = ['']; return $d; },
            "'localCodeTables' must be a list of table ids",
        ];
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $change
     */
    #[DataProvider('invalidRules')]
    public function testInvalidRulesAreRefused(callable $change, string $message): void
    {
        $this->expectException(HL7Exception::class);
        $this->expectExceptionMessage("rules.json: $message");

        Rules::fromArray($change($this->rulesData('2.5')), 'rules.json');
    }

    private function rules(string $profileId): Rules
    {
        return ProfileDirectory::open(self::PROFILES . "/json-$profileId")->rules;
    }

    /**
     * @return array<string, mixed>
     */
    private function rulesData(string $profileId): array
    {
        $data = json_decode((string) file_get_contents(self::PROFILES . "/json-$profileId/rules.json"), true);
        $this->assertIsArray($data);

        return $data;
    }

    /**
     * Validate the ADT^A01 (EVN-1 = Z01) against a copy of the 2.5 profile
     * with the given rules.
     *
     * @param array<string, mixed> $rules Content of rules.json.
     *
     * @return list<string> Descriptions of the TestReport.
     */
    private function validate(array $rules): array
    {
        $path = $this->copyProfile('2.5');
        file_put_contents("$path/rules.json", json_encode($rules, JSON_THROW_ON_ERROR));

        $hl7 = new HL7Message();
        $hl7->parse(self::ADT_A01);
        $result = $hl7->validate($path);

        return array_values(array_map(
            static fn (array $entry): string => (string) $entry['Description'],
            $result->getTestReport()
        ));
    }

    /**
     * Copy a profile directory to a temporary directory, removed after the test.
     */
    private function copyProfile(string $profileId): string
    {
        $path = sys_get_temp_dir() . '/hl7v2-rules-' . bin2hex(random_bytes(6));
        $this->copies[] = $path;
        $source = self::PROFILES . "/json-$profileId";
        mkdir("$path/structures", 0777, true);
        foreach (glob("$source/*.json") ?: [] as $file) {
            copy($file, "$path/" . basename($file));
        }
        foreach (glob("$source/structures/*.json") ?: [] as $file) {
            copy($file, "$path/structures/" . basename($file));
        }

        return $path;
    }

    protected function tearDown(): void
    {
        foreach ($this->copies as $path) {
            array_map('unlink', glob("$path/structures/*") ?: []);
            rmdir("$path/structures");
            array_map('unlink', glob("$path/*") ?: []);
            rmdir($path);
        }
        $this->copies = [];
    }
}
