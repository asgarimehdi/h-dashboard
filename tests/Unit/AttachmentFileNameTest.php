<?php

namespace Tests\Unit;

use App\Models\Attachment;
use Tests\TestCase;

covers(Attachment::class);

uses(TestCase::class);

/**
 * Issue #2200 — `attachments.file_name` is `varchar(255)` on Postgres, but the
 * three upload paths stored `getClientOriginalName()` verbatim. A real Persian
 * scan name longer than 255 characters made the INSERT fail (22001) and the
 * endpoint returned 500. Names are folded into one shared normaliser before
 * they reach the column or a Content-Disposition header.
 */
test('a long Persian name is capped at 255 characters and keeps its extension', function () {
    $normalized = Attachment::normalizeFileName(str_repeat('ن', 300).'.pdf');

    expect(mb_strlen($normalized))->toBe(255)
        ->and($normalized)->toBe(str_repeat('ن', 251).'.pdf')
        ->and($normalized)->toEndWith('.pdf');
});

test('a long name without an extension is capped at 255 characters', function () {
    $normalized = Attachment::normalizeFileName(str_repeat('ب', 300));

    expect(mb_strlen($normalized))->toBe(255)
        ->and($normalized)->toBe(str_repeat('ب', 255));
});

test('both path separators are reduced to the basename', function (string $input, string $expected) {
    expect(Attachment::normalizeFileName($input))->toBe($expected);
})->with([
    'forward slash' => ['a/b.pdf', 'b.pdf'],
    'backslash' => ['a\\b.pdf', 'b.pdf'],
    'nested' => ['dir/sub/name.pdf', 'name.pdf'],
    'windows path' => ['C:\\dir\\name.pdf', 'name.pdf'],
]);

test('an empty or dot-only name falls back to attachment and keeps the extension', function () {
    expect(Attachment::normalizeFileName(''))->toBe('attachment')
        ->and(Attachment::normalizeFileName('   '))->toBe('attachment')
        ->and(Attachment::normalizeFileName('...'))->toBe('attachment')
        ->and(Attachment::normalizeFileName('.pdf'))->toBe('attachment.pdf');
});

test('control characters and quotes are removed', function () {
    expect(Attachment::normalizeFileName("re\"port\x01.pdf"))->toBe('report.pdf')
        ->and(Attachment::normalizeFileName("a'b.pdf"))->toBe('ab.pdf')
        ->and(Attachment::normalizeFileName("line\nbreak.pdf"))->toBe('linebreak.pdf');
});

test('a healthy Persian name with spaces and ZWNJ is unchanged', function () {
    $name = 'گزارش‌ نهایی ۱۴۰۳.pdf';

    expect(Attachment::normalizeFileName($name))->toBe($name);
});
