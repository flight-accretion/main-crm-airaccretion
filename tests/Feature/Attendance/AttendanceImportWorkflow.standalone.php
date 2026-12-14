<?php

// Attendance import checks.
//
// 1. Parser / compatibility checks run here, in-process, on an in-memory
//    SQLite database (AttendanceImportCompatibility.standalone.php).
// 2. Workflow checks (confirmation, duplicate protection, policy snapshots,
//    history and page rendering) need the real application container, the
//    real attendance migrations and an importer with an attendance import
//    role. Since T-057 they run, with their original assertions, as the
//    PHPUnit class Tests\Feature\Attendance\AttendanceImportWorkflowTest in a
//    separate process. The CRM .env is never loaded: an isolated PHPUnit
//    bootstrap must be given, otherwise the workflow checks are reported as
//    FAIL (not run) and nothing is bootstrapped.
//
// Usage (from anywhere):
//   ATTENDANCE_PHPUNIT_BOOTSTRAP=/path/to/isolated-bootstrap.php \
//     php tests/Feature/Attendance/AttendanceImportWorkflow.standalone.php

require __DIR__ . '/AttendanceImportCompatibility.standalone.php';

$root = dirname(__DIR__, 3);
$bootstrap = getenv('ATTENDANCE_PHPUNIT_BOOTSTRAP');
if (!$bootstrap || !is_file($bootstrap)) {
    $failed++;
    echo "FAIL workflow checks not run: set ATTENDANCE_PHPUNIT_BOOTSTRAP to an isolated PHPUnit bootstrap (the CRM .env is never loaded)\n";
    exit(1);
}

// Static rendering of the real import page for AttendanceImportBrowser.standalone.cjs.
$fixtureDir = sys_get_temp_dir() . '/attendance-import-' . bin2hex(random_bytes(6));
mkdir($fixtureDir, 0700, true);
putenv('ATTENDANCE_BROWSER_FIXTURE_DIR=' . $fixtureDir);

chdir($root);
passthru(implode(' ', array_map('escapeshellarg', [
    PHP_BINARY, $root . '/vendor/bin/phpunit', '--do-not-cache-result', '--testdox',
    '--bootstrap', $bootstrap, __DIR__ . '/AttendanceImportWorkflowTest.php',
])), $code);
echo ($code === 0 ? 'PASS' : 'FAIL') . " workflow checks (AttendanceImportWorkflowTest, isolated application)\n";
if ($code !== 0) {
    $failed++;
}

if (is_file($fixtureDir . '/page.html')) {
    echo 'BROWSER_FIXTURE=' . $fixtureDir . '/page.html' . PHP_EOL;
}
echo "Temporary test artifacts: {$fixtureDir}\n";
exit($failed ? 1 : 0);
