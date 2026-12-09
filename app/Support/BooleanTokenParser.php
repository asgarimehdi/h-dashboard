<?php

namespace App\Support;

use App\Traits\PersianNormalizer;

/**
 * #2175: the one tri-state boolean token parser shared by sheet importers.
 *
 * The importers used to carry two parsers with opposite failure modes:
 * HardwareImport turned an unknown token into `null` (then `?? false`), while
 * UnitsImport rejected the row. This class makes the three outcomes explicit —
 * true, false, or "not stated" — and leaves "unknown" to the caller, which must
 * reject the row.
 *
 * Token tables are per column/import, never one global set: the exporter writes
 * `-` as an explicit `false` for hardware `mark`, while the units importer has
 * always treated `-` as "not stated".
 *
 * The value AND every token are folded with PersianNormalizer, so Persian
 * digits (`۱`) and ZWNJ spellings (`علامت‌دار`) still match the exported labels.
 */
final class BooleanTokenParser
{
    use PersianNormalizer;

    /** @var list<string> */
    private array $trueTokens;

    /** @var list<string> */
    private array $falseTokens;

    /** @var list<string> */
    private array $notStatedTokens;

    /**
     * @param  list<string>  $trueTokens
     * @param  list<string>  $falseTokens
     * @param  list<string>  $notStatedTokens
     */
    public function __construct(array $trueTokens, array $falseTokens, array $notStatedTokens = ['', '\\N'])
    {
        $this->trueTokens = $this->foldTokens($trueTokens);
        $this->falseTokens = $this->foldTokens($falseTokens);
        $this->notStatedTokens = $this->foldTokens($notStatedTokens);
    }

    /**
     * A blank/absent cell is "not stated"; an unrecognised token is "unknown"
     * and must be surfaced so the importer can reject the row.
     *
     * @return array{value: bool|null, unknown: string|null}
     */
    public function parse(mixed $value): array
    {
        if ($value === null) {
            return ['value' => null, 'unknown' => null];
        }

        if (is_bool($value)) {
            return ['value' => $value, 'unknown' => null];
        }

        $raw = trim((string) $value);
        $folded = $this->fold($raw);

        if (in_array($folded, $this->notStatedTokens, true)) {
            return ['value' => null, 'unknown' => null];
        }

        if (in_array($folded, $this->trueTokens, true)) {
            return ['value' => true, 'unknown' => null];
        }

        if (in_array($folded, $this->falseTokens, true)) {
            return ['value' => false, 'unknown' => null];
        }

        return ['value' => null, 'unknown' => $raw];
    }

    /**
     * @param  list<string>  $tokens
     * @return list<string>
     */
    private function foldTokens(array $tokens): array
    {
        return array_map(fn (string $token): string => $this->fold($token), $tokens);
    }

    private function fold(string $value): string
    {
        return mb_strtolower(self::normalizeForSearch(trim($value)));
    }
}
