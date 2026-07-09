<?php

namespace JarirAhmed\BdMnp\Tests;

use JarirAhmed\BdMnp\MnpLookup;
use PHPUnit\Framework\TestCase;

class MnpLookupTest extends TestCase
{
    private string $fixturesDir;

    protected function setUp(): void
    {
        $this->fixturesDir = __DIR__ . '/fixtures';
    }

    // ---- Import CSV ----

    public function test_import_csv_returns_count(): void
    {
        $mnp = new MnpLookup();
        $count = $mnp->importCsv("{$this->fixturesDir}/mnp_sample.csv");
        $this->assertEquals(9, $count);
    }

    public function test_import_csv_missing_file_throws(): void
    {
        $this->expectException(\RuntimeException::class);
        $mnp = new MnpLookup();
        $mnp->importCsv('/nonexistent/file.csv');
    }

    // ---- Lookup ----

    public function test_lookup_ported_number(): void
    {
        $mnp = new MnpLookup();
        $mnp->importCsv("{$this->fixturesDir}/mnp_sample.csv");

        $result = $mnp->lookup('01710000001');

        $this->assertNotNull($result);
        $this->assertTrue($result['ported']);
        $this->assertEquals(17, $result['recipientRC']);
        $this->assertEquals(19, $result['donerRC']);
        $this->assertNotNull($result['currentOperator']);
        $this->assertNotNull($result['originalOperator']);
    }

    public function test_lookup_non_ported_number(): void
    {
        $mnp = new MnpLookup();
        $mnp->importCsv("{$this->fixturesDir}/mnp_sample.csv");

        // 0192000000 has same recipientRC and donerRC → not ported
        $result = $mnp->lookup('01920000001');

        $this->assertNotNull($result);
        $this->assertFalse($result['ported']);
    }

    public function test_lookup_unknown_number_returns_null(): void
    {
        $mnp = new MnpLookup();
        $mnp->importCsv("{$this->fixturesDir}/mnp_sample.csv");

        $result = $mnp->lookup('01100000001');
        $this->assertNull($result);
    }

    // ---- Import Array ----

    public function test_import_array(): void
    {
        $mnp = new MnpLookup();
        $count = $mnp->importArray([
            ['number' => '0171000000', 'portedDate' => '2024-01-15', 'recipientRC' => 17, 'donerRC' => 19],
            ['number' => '0181000000', 'portedDate' => '2024-03-20', 'recipientRC' => 18, 'donerRC' => 18],
        ]);

        $this->assertEquals(2, $count);
        $this->assertTrue($mnp->hasEntries());
    }

    // ---- Longest prefix match ----

    public function test_longest_prefix_match_wins(): void
    {
        $mnp = new MnpLookup();
        $mnp->importArray([
            ['number' => '017', 'recipientRC' => 17, 'donerRC' => 18],
            ['number' => '0171', 'recipientRC' => 17, 'donerRC' => 19],
        ]);

        // 0171 is longer prefix → should match
        $result = $mnp->lookup('01712345678');
        $this->assertEquals(19, $result['donerRC']);
    }

    // ---- Operator names ----

    public function test_get_operator_name(): void
    {
        $this->assertEquals('Grameenphone', MnpLookup::getOperatorName(17));
        $this->assertEquals('Robi', MnpLookup::getOperatorName(18));
        $this->assertEquals('Banglalink', MnpLookup::getOperatorName(19));
        $this->assertEquals('Teletalk', MnpLookup::getOperatorName(15));
    }

    public function test_get_operator_name_unknown(): void
    {
        $this->assertNull(MnpLookup::getOperatorName(99));
    }

    public function test_get_default_operators(): void
    {
        $operators = MnpLookup::getDefaultOperators();
        $this->assertIsArray($operators);
        $this->assertArrayHasKey(17, $operators);
        $this->assertEquals('Grameenphone', $operators[17]);
    }

    // ---- Edge cases ----

    public function test_clear_entries(): void
    {
        $mnp = new MnpLookup();
        $mnp->importCsv("{$this->fixturesDir}/mnp_sample.csv");
        $this->assertGreaterThan(0, $mnp->count());

        $mnp->clear();
        $this->assertEquals(0, $mnp->count());
        $this->assertFalse($mnp->hasEntries());
    }

    public function test_lookup_empty_string_returns_null(): void
    {
        $mnp = new MnpLookup();
        $this->assertNull($mnp->lookup(''));
    }

    public function test_lookup_with_formatting_chars(): void
    {
        $mnp = new MnpLookup();
        $mnp->importCsv("{$this->fixturesDir}/mnp_sample.csv");

        $result = $mnp->lookup('01710-000 001');
        $this->assertNotNull($result);
        $this->assertTrue($result['ported']);
    }

    public function test_ported_action_explicit(): void
    {
        $mnp = new MnpLookup();
        $mnp->importArray([
            ['number' => '0193000000', 'portedDate' => '2024-05-01', 'recipientRC' => 19, 'donerRC' => 19, 'portedAction' => 'ported'],
        ]);

        $result = $mnp->lookup('01930000001');
        $this->assertTrue($result['ported']);
    }

    public function test_ported_date_returned(): void
    {
        $mnp = new MnpLookup();
        $mnp->importCsv("{$this->fixturesDir}/mnp_sample.csv");

        $result = $mnp->lookup('01710000001');
        $this->assertEquals('2024-01-15', $result['portedDate']);
    }

    public function test_lookup_returns_current_operator_name(): void
    {
        $mnp = new MnpLookup();
        $mnp->importCsv("{$this->fixturesDir}/mnp_sample.csv");

        $result = $mnp->lookup('01710000001');
        $this->assertEquals('Grameenphone', $result['currentOperator']);
        $this->assertEquals('Banglalink', $result['originalOperator']);
    }
}
