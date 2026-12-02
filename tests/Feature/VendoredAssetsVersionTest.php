<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Issues #1978 and #2051 — the guard against silent staleness of hand-vendored files.
 *
 * `public/js/` and the vendored OPcache GUI at `resources/views/op/index.php` are not a
 * package manager tree: Dependabot never sees these files and `npm audit` / `composer
 * audit` never read them, so a vendored library could sit on a known-bad version
 * indefinitely. This manifest pins every file's version header(s), sha256 and a
 * `min_safe` floor, and fails when:
 *
 * 1. a file appears under `public/js/` or `resources/views/op/` without a manifest
 *    entry (or vice versa),
 * 2. the version header or the bytes drift from the pin,
 * 3. the version drops below the safe floor (downgrade / advisory range),
 * 4. a page loads `js/…` that is not a recorded vendored file,
 * 5. the `highcharts` canary in `package.json` and the vendored Highcharts disagree —
 *    that canary is what keeps the advisory feed (Dependabot + `npm audit` in the
 *    js-lint job) pointed at the library we actually ship.
 *
 * Files without a version header (Leaflet Routing Machine, jalalidatepicker) are pinned
 * by sha256 only: `version` and `min_safe` are `null` and `pattern` is `null`.
 *
 * The OPcache GUI carries a second version string (`Service::VERSION`); `const_pattern`
 * pins it too, so a bump that updates only one of the two strings fails.
 *
 * Static file scan — no database, no Vite, no Node.
 */
final class VendoredAssetsVersionTest extends TestCase
{
    /**
     * @var array<string, array{lib: string, version: string|null, min_safe: string|null, sha256: string, pattern: string|null, const_pattern?: string|null}>
     */
    private const MANIFEST = [
        'public/js/chart/highcharts.js' => [
            'lib' => 'highcharts',
            'version' => '12.6.2',
            'min_safe' => '12.6.2',
            'sha256' => '5cd17583a100a7755aaa4363f5d612eaa7e180e2bde4b8c943705f8fd6c01533',
            'pattern' => '/Highcharts JS v(\d+\.\d+\.\d+)/',
        ],
        'public/js/chart/accessibility.js' => [
            'lib' => 'highcharts',
            'version' => '12.6.2',
            'min_safe' => '12.6.2',
            'sha256' => '67e1c41d0215d19fcacd3f2397df816647ae5a934250ac10d953a856ae65804b',
            'pattern' => '/Highcharts JS v(\d+\.\d+\.\d+)/',
        ],
        'public/js/leaflet/leaflet.js' => [
            'lib' => 'leaflet',
            'version' => '1.9.4',
            'min_safe' => '1.9.4',
            'sha256' => '72cfc4e9ae6ac2a90ace8724b93d88818938cfb3d8e6edbcbec556247dce47da',
            'pattern' => '/Leaflet (\d+\.\d+\.\d+), a JS library/',
        ],
        'public/js/leaflet/leaflet.draw.js' => [
            'lib' => 'leaflet-draw',
            'version' => '1.0.4',
            'min_safe' => '1.0.4',
            'sha256' => 'b22a1f7385308e5adadd85a4c2d84e9fc523ebd70d37868cba0fe2387362460b',
            'pattern' => '/Leaflet\.draw (\d+\.\d+\.\d+)/',
        ],
        'public/js/leaflet/leaflet-routing-machine.min.js' => [
            'lib' => 'leaflet-routing-machine',
            'version' => '3.2.12',
            'min_safe' => '3.2.12',
            'sha256' => '3aa7ec4170067f2cf49e3cc911ea6e05c430c57467bf6237456ef45e4a6c21b9',
            'pattern' => null,
        ],
        'public/js/other/full-calendar.min.js' => [
            'lib' => 'fullcalendar',
            'version' => '6.1.10',
            'min_safe' => '6.1.10',
            'sha256' => '277ed9b63130f78a1604d67dc3f5c2ef7ada19713db75d3ffd71c97cacf64023',
            'pattern' => '/FullCalendar Standard Bundle v(\d+\.\d+\.\d+)/',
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
        ],
        // #2051 — vendored verbatim from amnuts/opcache-gui tag 3.6.1 so the sha256 is
        // the upstream artifact hash. `resources/views/op` is excluded from Pint
        // (pint.json) to keep the bytes identical; 3.6.0 was below min_safe (the 3.6.1
        // release fixed a file-traversal issue in resetCache()).
        'resources/views/op/index.php' => [
            'lib' => 'opcache-gui',
            'version' => '3.6.1',
            'min_safe' => '3.6.1',
            'sha256' => '00e1104778913c7cf449ad1beae51c5c94998f31d84e20cae4b6a76f16e39a0b',
            'pattern' => '/@version (\d+\.\d+\.\d+)/',
            'const_pattern' => "/public const VERSION = '(\d+\.\d+\.\d+)'/",
        ],
    ];

    /**
     * Directories whose files are all vendored and must be in the manifest.
     *
     * @var array<int, string>
     */
    private const VENDOR_ROOTS = ['public/js', 'resources/views/op'];

    /** The root that `asset('js/…')` load sites resolve against. */
    private const VENDOR_ROOT = 'public/js';

    public function test_every_vendored_file_has_a_manifest_entry(): void
    {
        $onDisk = [];

        foreach (self::VENDOR_ROOTS as $root) {
            foreach (File::allFiles(base_path($root)) as $file) {
                $onDisk[] = str_replace('\\', '/', $this->relativePath($file->getPathname()));
            }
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

            if ($entry['pattern'] === null && ($entry['const_pattern'] ?? null) === null) {
                continue;
            }

            $code = File::get($absolute);

            $patterns = [];

            if ($entry['pattern'] !== null) {
                $patterns[] = $entry['pattern'];
            }

            if (($entry['const_pattern'] ?? null) !== null) {
                $patterns[] = $entry['const_pattern'];
            }

            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $code, $matches) !== 1) {
                    $problems[] = "{$path} → نسخه با الگوی {$pattern} خوانده نشد";

                    continue;
                }

                $found = $matches[1];

                if ($found !== $entry['version']) {
                    $problems[] = "{$path} → نسخهٔ {$found} ≠ پین {$entry['version']}";
                }

                if ($entry['min_safe'] !== null && version_compare($found, $entry['min_safe'], '<')) {
                    $problems[] = "{$path} → نسخهٔ {$found} زیر کف امن {$entry['min_safe']} است";
                }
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

    private function relativePath(string $path): string
    {
        return ltrim(str_replace(base_path(), '', $path), DIRECTORY_SEPARATOR);
    }
}
