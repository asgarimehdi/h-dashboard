<?php

namespace Tests\Unit;

use App\Rules\StrictInteger;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #2218: `integer` is `filter_var($value, FILTER_VALIDATE_INT) !== false`, and
 * `filter_var(true, FILTER_VALIDATE_INT)` returns `1` because the filter casts
 * the value to a string first. `StrictInteger` closes that hole: only real
 * integers and integer strings pass.
 */
class StrictIntegerTest extends TestCase
{
    /**
     * @return array<string, array{mixed}>
     */
    public static function acceptedProvider(): array
    {
        return [
            'zero int' => [0],
            'positive int' => [1],
            'negative int' => [-1],
            'zero string' => ['0'],
            'positive string' => ['1'],
            'negative string' => ['-7'],
        ];
    }

    #[DataProvider('acceptedProvider')]
    public function test_it_accepts_integers_and_integer_strings(mixed $value): void
    {
        $validator = Validator::make(['id' => $value], ['id' => [new StrictInteger]]);

        $this->assertFalse($validator->fails());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function rejectedProvider(): array
    {
        return [
            'true' => [true],
            'false' => [false],
            'float' => [1.0],
            'decimal string' => ['12.5'],
            'non-numeric string' => ['abc'],
            'exponent string' => ['1e3'],
            'overflowing string' => ['9999999999999999999'],
            'null' => [null],
            'array' => [[1]],
        ];
    }

    #[DataProvider('rejectedProvider')]
    public function test_it_rejects_booleans_floats_and_other_types(mixed $value): void
    {
        $validator = Validator::make(['id' => $value], ['id' => [new StrictInteger]]);

        $this->assertTrue($validator->fails());
    }

    public function test_it_keeps_the_standard_integer_message(): void
    {
        $validator = Validator::make(['id' => true], ['id' => [new StrictInteger]]);

        // Same message the framework's own `integer` rule emits in the active
        // locale (the app runs in Persian), so API error text is unchanged.
        $expected = Validator::make(['id' => 'abc'], ['id' => 'integer'])
            ->errors()->first('id');

        $this->assertSame($expected, $validator->errors()->first('id'));
    }
}
