<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Phase 2B static check: the Docker build context (Dockerfile `COPY . .`)
 * must contain runtime files only. Evaluates .dockerignore rules (ordered,
 * last match wins, a match on a parent directory applies to its children)
 * against every Git-tracked file.
 */
class DockerBuildContextTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @return array<int, array{0: bool, 1: string}> [negated, pattern] */
    private static function rules(): array
    {
        $rules = [];
        foreach (file(self::root() . '/.dockerignore', FILE_IGNORE_NEW_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) continue;
            $negated = str_starts_with($line, '!');
            $pattern = trim(ltrim($line, '!'), '/');
            $rules[] = [$negated, $pattern];
        }
        return $rules;
    }

    private static function patternMatches(string $pattern, string $path): bool
    {
        $candidates = [$path];
        $parts = explode('/', $path);
        for ($i = count($parts) - 1; $i > 0; $i--) {
            $candidates[] = implode('/', array_slice($parts, 0, $i));
        }
        if (str_starts_with($pattern, "**/")) {
            $rest = substr($pattern, 3);
            for ($i = 0; $i < count($parts); $i++) {
                if (fnmatch($rest, implode("/", array_slice($parts, $i)), FNM_PATHNAME)) return true;
            }
        }
        foreach ($candidates as $candidate) {
            if (str_ends_with($pattern, '/**') && str_starts_with($candidate . '/', substr($pattern, 0, -2))) return true;
            if (fnmatch(str_replace('**', '*', $pattern), $candidate, FNM_PATHNAME)) return true;
        }
        return false;
    }

    private static function excluded(string $path): bool
    {
        $excluded = false;
        foreach (self::rules() as [$negated, $pattern]) {
            if (self::patternMatches($pattern, $path)) $excluded = !$negated;
        }
        return $excluded;
    }

    private static function trackedFiles(): array
    {
        $output = [];
        exec('git -C ' . escapeshellarg(self::root()) . ' ls-files -z', $output);
        return array_values(array_filter(explode("\0", implode("\n", $output))));
    }

    public function test_sensitive_and_diagnostic_files_are_not_in_the_build_context(): void
    {
        foreach ([
            'booking_reminder_log_extract.txt', 'local-packages.txt', 'admin_report_diff.txt', 'wave1-local.patch',
            'group1-wave1-review.diff', 'qa-failures.xml', 'skipped-tests.log', 'tmp_set_ride.php', 'test-imap.php',
            'wave1-financial-audit.csv', 'docs/qa/phase-2a/05-historical-financial-exception-register.md',
            'tests/Unit/DockerBuildContextTest.php', '.env', '.env.production', 'storage/logs/laravel.log',
            'storage/app/private/crm-backups/db.zip', 'storage/app/public/followups/receipt.jpg', '.git/config',
            '.claude/settings.json', '.codex/x', 'tools/blade_directive_checker.php', 'phpunit.xml',
            'database/backup.sql', 'export.dump',
        ] as $path) {
            $this->assertTrue(self::excluded($path), "{$path} must not be copied into the production image.");
        }
    }

    public function test_runtime_files_remain_in_the_build_context(): void
    {
        foreach ([
            'artisan', 'composer.json', 'composer.lock', 'server.php', 'app/Http/Kernel.php', 'app/Helpers/helper.php',
            'bootstrap/app.php', 'config/app.php', 'routes/web.php', 'routes/api.php', 'public/index.php',
            'resources/views/admin/pages/dashboards/owner-dashboard.blade.php',
            'database/migrations/2026_11_21_143358_create_invoice_versions_table.php',
            'storage/app/.gitignore', 'storage/app/public/.gitignore',
        ] as $path) {
            $this->assertFalse(self::excluded($path), "{$path} is required at runtime.");
        }
    }

    public function test_every_tracked_runtime_file_is_kept_and_nothing_else_at_the_root(): void
    {
        $runtimeDirs = ['app/', 'bootstrap/', 'config/', 'database/', 'public/', 'resources/', 'routes/'];
        $rootAllow = ['artisan', 'composer.json', 'composer.lock', 'server.php'];
        $files = self::trackedFiles();
        if ($files === []) $this->markTestSkipped('git is not available.');

        foreach ($files as $path) {
            $isRuntime = in_array($path, $rootAllow, true);
            foreach ($runtimeDirs as $dir) $isRuntime = $isRuntime || str_starts_with($path, $dir);
            // Generated caches and the public storage link are rebuilt in the container.
            if (str_starts_with($path, 'bootstrap/cache/') && str_ends_with($path, '.php')) $isRuntime = false;

            if ($isRuntime) {
                $this->assertFalse(self::excluded($path), "Runtime file {$path} would be missing from the image.");
            } elseif (!str_starts_with($path, 'storage/')) {
                $this->assertTrue(self::excluded($path), "Non-runtime tracked file {$path} would be copied into the image.");
            }
        }
    }
}
