<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Issue #1978 — the guard against silent staleness of hand-vendored JS.
 *
 * `public/js/` is not a package manager tree: Dependabot never sees these files and
 * `npm audit` / `composer audit` never read them, so a vendored library could sit on a
 * known-bad version indefinitely. This manifest pins every file's version header,
 * sha256 and a `min_safe` floor, and fails when:
 *
 * 1. a file appears under `public/js/` without a manifest entry (or vice versa),
 * 2. the version header or the bytes drift from the pin,
 * 3. the version drops below the safe floor (downgrade / advisory range),
 * 4. a page loads `js/…` that is not a recorded vendored file,
 * 5. the `highcharts` canary in `package.json` and the vendored Highcharts disagree —
 *    that canary is what keeps the advisory feed (Dependabot + `npm audit` in the
 *    js-lint job) pointed at the library we actually ship. Since #2081 FullCalendar
 *    is consumed from npm (v7 is ESM-only), its canary is checked against the
 *    7.x floor rather than against a vendored hash.
 * 6. a pinned file carries an advisory the project formally accepted but cannot
 *    patch — the acceptance lives in `accepted_advisories`, scoped to the exact
 *    pinned `version`, so any bump invalidates it and forces re-review (#2125).
 * 7. the `leaflet` canary in `package.json` and the vendored Leaflet disagree —
 *    the same contract as `highcharts`. The canary is a future-advisory tripwire,
 *    not the detector for CVE-2025-69993: that GHSA has no package mapping, so
 *    `npm audit` cannot match it. The `accepted_advisories` entry is the record.
 *
 * Issue #2125 — Leaflet 1.9.4 (CVE-2025-69993 / GHSA-h5cx-hfj5-x8v3) renders
 * `bindPopup()` / `bindTooltip()` input as raw HTML. The owner chose option A:
 * app-side `escapeHtml()` is the control, recorded here machine-readably; a plain
 * 2.0-beta migration is NOT a fix (it still assigns `innerHTML`). The static
 * call-site guard lives in `MapPopupEscapingTest`, and the acceptance below is
 * version-scoped to 1.9.4.
 *
 * Files without a version header (Leaflet Routing Machine, jalalidatepicker) are pinned
 * by sha256 only: `version` and `min_safe` are `null` and `pattern` is `null`.
 *
 * Static file scan — no database, no Vite, no Node.
 */
final class VendoredAssetsVersionTest extends TestCase
{
    /**
     * @var array<string, array{
     *     lib: string,
     *     version: string|null,
     *     min_safe: string|null,
     *     sha256: string,
     *     pattern: string|null,
     *     accepted_advisories: list<array{advisory: string, cve: string|null, accepted_version: string, issue: string, reason: string}>
     * }>
     */
    private const MANIFEST = [
        'public/js/chart/highcharts.js' => [
            'lib' => 'highcharts',
            'version' => '12.6.2',
            'min_safe' => '12.6.2',
            'sha256' => '5cd17583a100a7755aaa4363f5d612eaa7e180e2bde4b8c943705f8fd6c01533',
            'pattern' => '/Highcharts JS v(\d+\.\d+\.\d+)/',
            'accepted_advisories' => [],
        ],
        'public/js/chart/accessibility.js' => [
            'lib' => 'highcharts',
            'version' => '12.6.2',
            'min_safe' => '12.6.2',
            'sha256' => '67e1c41d0215d19fcacd3f2397df816647ae5a934250ac10d953a856ae65804b',
            'pattern' => '/Highcharts JS v(\d+\.\d+\.\d+)/',
            'accepted_advisories' => [],
        ],
        'public/js/leaflet/leaflet.js' => [
            'lib' => 'leaflet',
            'version' => '1.9.4',
            'min_safe' => '1.9.4',
            'sha256' => '72cfc4e9ae6ac2a90ace8724b93d88818938cfb3d8e6edbcbec556247dce47da',
            'pattern' => '/Leaflet (\d+\.\d+\.\d+), a JS library/',
            // #2125, owner decision A: Leaflet documents bindPopup/bindTooltip
            // as HTML sinks and upstream disputed this advisory (Leaflet#10214);
            // no 1.x patch exists. The app-side escapeHtml() calls are the
            // accepted control, enforced by MapPopupEscapingTest. This record is
            // scoped to the exact pinned version — a bump fails the test below
            // until the decision is re-reviewed.
            'accepted_advisories' => [
                [
                    'advisory' => 'GHSA-h5cx-hfj5-x8v3',
                    'cve' => 'CVE-2025-69993',
                    'accepted_version' => '1.9.4',
                    'issue' => '#2125',
                    'reason' => 'bindPopup()/bindTooltip() render raw HTML by design; every app call site escapes with escapeHtml() (CVE disputed upstream, no 1.x patch).',
                ],
            ],
        ],
        'public/js/leaflet/leaflet.draw.js' => [
            'lib' => 'leaflet-draw',
            'version' => '1.0.4',
            'min_safe' => '1.0.4',
            'sha256' => 'b22a1f7385308e5adadd85a4c2d84e9fc523ebd70d37868cba0fe2387362460b',
            'pattern' => '/Leaflet\.draw (\d+\.\d+\.\d+)/',
            'accepted_advisories' => [],
        ],
        'public/js/leaflet/leaflet-routing-machine.min.js' => [
            'lib' => 'leaflet-routing-machine',
            'version' => '3.2.12',
            'min_safe' => '3.2.12',
            'sha256' => '3aa7ec4170067f2cf49e3cc911ea6e05c430c57467bf6237456ef45e4a6c21b9',
            'pattern' => null,
            'accepted_advisories' => [],
        ],
        // Provenance unknown (issue #1978, Q2): matches no public release and
        // resources/js/page-scripts.js passes `time`/`hasSecond`, which 0.6.0 lacks.
        // Pinned by hash only; do not replace without an owner decision.
        'public/js/other/jalalidatepicker.min.js' => [
            'lib' => 'jalalidatepicker',
            'version' => null,
            'min_safe' => null,
            'sha256' => '57913da90e25749b6ccea33d269171a356bc5f85b7da8b7f92ba5e5ad2f33224',
            'pattern' => null,
            'accepted_advisories' => [],
        ],
    ];

    private const VENDOR_ROOT = 'public/js';

    public function test_every_vendored_file_has_a_manifest_entry(): void
    {
        $onDisk = [];

        foreach (File::allFiles(base_path(self::VENDOR_ROOT)) as $file) {
            $onDisk[] = str_replace('\\', '/', $this->relativePath($file->getPathname()));
        }

        sort($onDisk);

        $unrecorded = array_values(array_diff($onDisk, array_keys(self::MANIFEST)));
        $missing = array_values(array_diff(array_keys(self::MANIFEST), $onDisk));

        expect($unrecorded)->toBe([], implode("\n", array_merge(
            ['فایل وندورشدهٔ ثبت‌نشده در MANIFEST — نسخه‌اش دیگر رصد نمی‌شود:'],
            $unrecorded,
            ['مدخلش را با نسخه/هش به tests/Feature/VendoredAssetsVersionTest.php اضافه کنید.'],
        )));

        expect($missing)->toBe([], "مدخل MANIFEST بدون فایل:\n".implode("\n", $missing));
    }

    public function test_vendored_files_match_their_pinned_version_and_hash(): void
    {
        $problems = [];

        foreach (self::MANIFEST as $path => $entry) {
            $absolute = base_path($path);

            if (! File::exists($absolute)) {
                $problems[] = "{$path} → فایل وجود ندارد";

                continue;
            }

            $hash = hash_file('sha256', $absolute);

            if ($hash !== $entry['sha256']) {
                $problems[] = "{$path} → sha256 {$hash} ≠ پین {$entry['sha256']}";
            }

            if ($entry['pattern'] === null) {
                continue;
            }

            $code = File::get($absolute);

            if (preg_match($entry['pattern'], $code, $matches) !== 1) {
                $problems[] = "{$path} → هدر نسخه با الگوی {$entry['pattern']} خوانده نشد";

                continue;
            }

            $found = $matches[1];

            if ($found !== $entry['version']) {
                $problems[] = "{$path} → نسخهٔ هدر {$found} ≠ پین {$entry['version']}";
            }

            if ($entry['min_safe'] !== null && version_compare($found, $entry['min_safe'], '<')) {
                $problems[] = "{$path} → نسخهٔ {$found} زیر کف امن {$entry['min_safe']} است";
            }
        }

        expect($problems)->toBe([], implode("\n", array_merge(
            ['فایل وندورشده با پین manifest نمی‌خواند (bump/جایگزینی بدون ثبت):'],
            $problems,
        )));
    }

    public function test_every_js_load_site_resolves_to_a_manifest_entry(): void
    {
        $unresolved = [];
        $loads = 0;

        foreach (File::allFiles(base_path('resources/views')) as $file) {
            $code = File::get($file->getPathname());

            if (preg_match_all("/asset\('js\/([^']+)'\)/", $code, $matches, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }

            foreach ($matches[1] as [$relative, $offset]) {
                $loads++;
                $path = self::VENDOR_ROOT.'/'.$relative;

                if (! array_key_exists($path, self::MANIFEST)) {
                    $line = substr_count(substr($code, 0, $offset), "\n") + 1;
                    $unresolved[] = "{$this->relativePath($file->getPathname())}:{$line} → {$path}";
                }
            }
        }

        // A zero here means the regex or the view tree moved, not that nothing loads.
        expect($loads)->toBeGreaterThanOrEqual(25, 'هیچ بارگذاری js/ در resources/views پیدا نشد — اسکن بی‌اثر شده.');

        expect($unresolved)->toBe([], implode("\n", array_merge(
            ['صفحه‌ای فایل js/ را لود می‌کند که در MANIFEST ثبت نشده:'],
            $unresolved,
        )));
    }

    public function test_highcharts_canary_matches_the_vendored_version(): void
    {
        $package = json_decode(File::get(base_path('package.json')), true, 512, JSON_THROW_ON_ERROR);
        $devDependencies = is_array($package) && is_array($package['devDependencies'] ?? null)
            ? $package['devDependencies']
            : [];

        $canary = $devDependencies['highcharts'] ?? null;

        if (! is_string($canary)) {
            $canary = null;
        }

        expect($canary)->not->toBeNull(
            'canary «highcharts» در package.json devDependencies حذف شده — بدون آن npm audit/Dependabot دوباره فایل وندورشده را نمی‌بیند.',
        );

        expect($canary)->toMatch('/^\d+\.\d+\.\d+$/', 'canary باید پین دقیق باشد (بدون ^/~)، وگرنه audit نسخهٔ واقعاً وندورشده را نمی‌سنجد.');

        expect($canary)->toBe(
            self::MANIFEST['public/js/chart/highcharts.js']['version'],
            'نسخهٔ canary در package.json با نسخهٔ وندورشدهٔ public/js/chart/highcharts.js یکی نیست.',
        );
    }

    /**
     * #2125: the Leaflet canary keeps future Leaflet advisories visible to
     * Dependabot/`npm audit`, exactly like `highcharts`. It cannot discover
     * CVE-2025-69993 itself (that GHSA has no package mapping), so the
     * `accepted_advisories` record is what pins the decision.
     */
    public function test_leaflet_canary_matches_the_vendored_version(): void
    {
        $package = json_decode(File::get(base_path('package.json')), true, 512, JSON_THROW_ON_ERROR);
        $devDependencies = is_array($package) && is_array($package['devDependencies'] ?? null)
            ? $package['devDependencies']
            : [];

        $canary = $devDependencies['leaflet'] ?? null;

        if (! is_string($canary)) {
            $canary = null;
        }

        expect($canary)->not->toBeNull(
            'canary «leaflet» در package.json devDependencies حذف شده — بدون آن npm audit/Dependabot دوباره فایل وندورشده را نمی‌بیند.',
        );

        expect($canary)->toMatch('/^\d+\.\d+\.\d+$/', 'canary باید پین دقیق باشد (بدون ^/~)، وگرنه audit نسخهٔ واقعاً وندورشده را نمی‌سنجد.');

        expect($canary)->toBe(
            self::MANIFEST['public/js/leaflet/leaflet.js']['version'],
            'نسخهٔ canary در package.json با نسخهٔ وندورشدهٔ public/js/leaflet/leaflet.js یکی نیست.',
        );
    }

    /**
     * #2125 — `min_safe` only says "not below the floor"; it has no vocabulary
     * for "vulnerable but formally accepted". `accepted_advisories` is that
     * vocabulary, and it must stay version-scoped: when Leaflet is bumped the
     * pinned `version` changes and this test goes red, forcing the owner to
     * re-review the acceptance instead of silently inheriting it.
     */
    public function test_accepted_advisories_are_version_scoped_and_documented(): void
    {
        $problems = [];
        $accepted = 0;

        foreach (self::MANIFEST as $path => $entry) {
            foreach ($entry['accepted_advisories'] as $advisory) {
                $accepted++;

                if (preg_match('/^GHSA-[a-z0-9-]+$/', $advisory['advisory']) !== 1) {
                    $problems[] = "{$path} → شناسهٔ advisory نامعتبر: {$advisory['advisory']}";
                }

                if (! preg_match('/^#\d+$/', $advisory['issue'])) {
                    $problems[] = "{$path} → ارجاع ایشو نامعتبر: {$advisory['issue']}";
                }

                if (trim($advisory['reason']) === '') {
                    $problems[] = "{$path} → دلیل پذیرش خالی است";
                }

                if ($advisory['accepted_version'] !== $entry['version']) {
                    $problems[] = "{$path} → پذیرش {$advisory['advisory']} برای نسخهٔ {$advisory['accepted_version']} است ولی نسخهٔ پین‌شده {$entry['version']} است — تصمیم #2125 را بازبینی کنید";
                }
            }
        }

        expect($accepted)->toBeGreaterThanOrEqual(1, 'هیچ advisory پذیرفته‌شده‌ای ثبت نشده — #2125 باید Leaflet 1.9.4 را صریح ثبت کند.');

        $leaflet = self::MANIFEST['public/js/leaflet/leaflet.js']['accepted_advisories'];

        expect(in_array('GHSA-h5cx-hfj5-x8v3', array_column($leaflet, 'advisory'), true))->toBeTrue(
            'مدخل پذیرش Leaflet برای GHSA-h5cx-hfj5-x8v3 ثبت نشده — گارد دوباره نسخهٔ CVEدار را بی‌قید «امن» می‌خواند.',
        );

        expect(array_column($leaflet, 'cve'))->toContain('CVE-2025-69993');

        expect($problems)->toBe([], implode("\n", array_merge(
            ['مدخل accepted_advisories نامعتبر است (نسخه‌محور و مستند باشد):'],
            $problems,
        )));
    }

    /**
     * #2081: FullCalendar 7.x is ESM-only, so it left `public/js/` and is now a
     * real npm dependency consumed by Vite. There is no vendored file left to
     * hash-pin, but the exact `devDependencies.fullcalendar` entry is still the
     * surface Dependabot/`npm audit` watch — and a `^`/`~` range could quietly
     * slide the calendar back onto (or below) the maintenance 6.x line. Pin the
     * major exactly as #2065 did for the old 6.1.22 bundle: full 1.2.3, >= 7.
     */
    public function test_fullcalendar_canary_pins_the_v7_line(): void
    {
        $package = json_decode(File::get(base_path('package.json')), true, 512, JSON_THROW_ON_ERROR);
        $devDependencies = is_array($package) && is_array($package['devDependencies'] ?? null)
            ? $package['devDependencies']
            : [];

        $canary = $devDependencies['fullcalendar'] ?? null;

        if (! is_string($canary)) {
            $canary = null;
        }

        expect($canary)->not->toBeNull(
            'canary «fullcalendar» در package.json devDependencies حذف شده — بدون آن npm audit/Dependabot دوباره مهاجرت ۷.x را نمی‌بیند.',
        );

        expect($canary)->toMatch('/^\d+\.\d+\.\d+$/', 'canary باید پین دقیق باشد (بدون ^/~)، وگرنه audit نسخهٔ واقعاً مصرف‌شده را نمی‌سنجد.');

        expect(version_compare($canary, '7.0.0', '>='))->toBeTrue(
            "نسخهٔ canary ({$canary}) زیر خط ۷.x است — خط ۶.x فقط maintenance است و نباید دوباره انتخاب شود.",
        );
    }

    private function relativePath(string $path): string
    {
        return ltrim(str_replace(base_path(), '', $path), DIRECTORY_SEPARATOR);
    }
}
