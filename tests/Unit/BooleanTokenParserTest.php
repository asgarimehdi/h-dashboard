<?php

namespace Tests\Unit;

use App\Support\BooleanTokenParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

covers(BooleanTokenParser::class);

/**
 * #2175: one tri-state parser, two per-column token tables.
 *
 * The table rows are the contract: an unknown token must surface as `unknown`
 * (the importers reject the row), a blank/`\N` cell is "not stated", and every
 * token/value is folded so Persian digits and ZWNJ labels still match.
 */
class BooleanTokenParserTest extends TestCase
{
    private function hardwareParser(): BooleanTokenParser
    {
        return new BooleanTokenParser(
            trueTokens: ['1', 'true', 'yes', 'on', 'بله', 'تایید', 'خاموش', 'علامت‌دار', 'علامت', 'دارد'],
            falseTokens: ['0', 'false', 'no', 'off', 'خیر', 'روشن', 'فعال', '-', 'بدون علامت'],
            notStatedTokens: ['', '\\N'],
        );
    }

    private function unitsParser(): BooleanTokenParser
    {
        return new BooleanTokenParser(
            trueTokens: ['1', 'true', 'yes', 'بله', 'فعال', 'دارد'],
            falseTokens: ['0', 'false', 'no', 'خیر', 'غیرفعال', 'ندارد'],
            notStatedTokens: ['', '-'],
        );
    }

    /**
     * @return array<string, array{0: mixed, 1: bool|null, 2: string|null}>
     */
    public static function hardwareCases(): array
    {
        return [
            'latin true' => ['1', true, null],
            'latin false' => ['0', false, null],
            'persian digit true' => ['۱', true, null],
            'persian digit false' => ['۰', false, null],
            'exporter shutdown true' => ['خاموش', true, null],
            'exporter shutdown false' => ['روشن', false, null],
            'exporter mark zwnj' => ["علامت\u{200C}دار", true, null],
            'exporter mark folded space' => ['علامت دار', true, null],
            'mark dash is explicit false' => ['-', false, null],
            'فعال is false for hardware' => ['فعال', false, null],
            'blank is not stated' => ['', null, null],
            'csv null is not stated' => ['\\N', null, null],
            'padded token is trimmed' => ['  خاموش  ', true, null],
            'unknown is surfaced' => ['شاید', null, 'شاید'],
        ];
    }

    /**
     * @return array<string, array{0: mixed, 1: bool|null, 2: string|null}>
     */
    public static function unitsCases(): array
    {
        return [
            'فعال is true for units' => ['فعال', true, null],
            'غیرفعال is false for units' => ['غیرفعال', false, null],
            'واحد دارد is true' => ['دارد', true, null],
            'واحد ندارد is false' => ['ندارد', false, null],
            'dash is not stated for units' => ['-', null, null],
            'blank is not stated' => ['', null, null],
            'unknown is surfaced' => ['maybe', null, 'maybe'],
        ];
    }

    #[DataProvider('hardwareCases')]
    public function test_hardware_tokens_are_tri_state_and_folded(mixed $value, ?bool $expected, ?string $unknown): void
    {
        $this->assertSame(
            ['value' => $expected, 'unknown' => $unknown],
            $this->hardwareParser()->parse($value),
        );
    }

    #[DataProvider('unitsCases')]
    public function test_units_tokens_keep_their_per_column_sentinels(mixed $value, ?bool $expected, ?string $unknown): void
    {
        $this->assertSame(
            ['value' => $expected, 'unknown' => $unknown],
            $this->unitsParser()->parse($value),
        );
    }
}
