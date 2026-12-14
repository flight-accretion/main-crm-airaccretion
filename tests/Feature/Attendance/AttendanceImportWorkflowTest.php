<?php

namespace Tests\Feature\Attendance;

use App\Http\Controllers\AttendanceImportController;
use App\Models\AttendanceImport;
use App\Models\AttendanceRecord;
use App\Models\AttendanceShiftPolicy;
use App\Models\User;
use App\Models\UserType;
use App\Services\Attendance\AttendanceCorrectionService;
use App\Services\Attendance\AttendanceImportParser;
use App\Services\Attendance\AttendanceShiftResolver;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * T-057: the workflow checks of AttendanceImportWorkflow.standalone.php, run in
 * a properly initialised, isolated environment: the real Laravel container,
 * an in-memory SQLite database built from the real attendance migrations, a
 * temporary local disk, and an importer with an attendance import role (HR).
 *
 * Each check keeps the original intent and assertions. The only fixture
 * changes follow the current, approved correction workflow (2026-11-15):
 * an import that changes an existing record carries the preview's version
 * snapshot and a correction reason, exactly as the import page sends them.
 */
class AttendanceImportWorkflowTest extends AttendanceFeatureTestCase
{
    private string $temporary;

    private User $actor;

    private AttendanceShiftResolver $policyResolver;

    private AttendanceImportController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        // The checks import September 2026; run after that month (the original ran on the real, later clock).
        Carbon::setTestNow(Carbon::create(2026, 10, 5, 10, 0, 0));

        $this->temporary = sys_get_temp_dir() . '/attendance-import-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->temporary);
        config(['filesystems.default' => 'local', 'filesystems.disks.local' => ['driver' => 'local', 'root' => $this->temporary]]);
        Storage::forgetDisk('local');

        foreach ([
            '2026_09_18_193505_create_attendance_import_tables.php',
            '2026_09_19_115449_change_attendance_import_date_to_range.php',
            '2026_09_19_122050_change_selected_date_to_attendance_date_range.php',
            '2026_09_23_190000_add_current_assignment_and_policy_snapshot_to_attendance.php',
            '2026_10_15_120000_add_attendance_calendars_and_import_hash.php',
            '2026_11_15_120000_create_attendance_corrections.php',
            '2026_11_15_121000_add_attendance_correction_void_state.php',
        ] as $file) {
            $this->runMigration(database_path('migrations/' . $file));
        }

        $this->actor = $this->createUserWithRole('Charul Garg', UserType::HR);
        $this->policyResolver = new class extends AttendanceShiftResolver {
            public int $batchCalls = 0;
            public int $singleCalls = 0;

            public function __construct()
            {
            }

            public function resolveForDate(User $user, Carbon $date): AttendanceShiftPolicy
            {
                $this->singleCalls++;

                return new AttendanceShiftPolicy(['name' => 'Test office', 'start_time' => '10:30:00', 'end_time' => '19:30:00', 'grace_minutes' => 0]);
            }

            public function resolveForDates(User $user, Collection $dates): Collection
            {
                $this->batchCalls++;

                return $dates->mapWithKeys(fn ($date) => [Carbon::parse($date)->toDateString() => new AttendanceShiftPolicy(['name' => 'Test office', 'start_time' => '10:30:00', 'end_time' => '19:30:00', 'grace_minutes' => 0])]);
            }
        };
        $this->controller = new AttendanceImportController();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->temporary);
        parent::tearDown();
    }

    private function runMigration(string $path): void
    {
        if (str_contains(file_get_contents($path), 'return new class')) {
            $migration = require $path; // anonymous migration: a fresh instance each time
        } else {
            $class = Str::studly(preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename($path, '.php')));
            if (!class_exists($class, false)) {
                require_once $path;
            }
            $migration = new $class();
        }
        $migration->up();
    }

    private function request(array $input = []): Request
    {
        $request = Request::create('http://attendance.test/admin/attendance/import', 'POST', $input);
        $request->setUserResolver(fn () => $this->actor);

        return $request;
    }

    private function invoke(object $target, string $method, ...$arguments)
    {
        return (new \ReflectionMethod($target, $method))->invoke($target, ...$arguments);
    }

    private function makeImport(string $path, ?string $hash = null): AttendanceImport
    {
        return AttendanceImport::create([
            'from_date' => '2026-09-01', 'to_date' => '2026-09-30', 'original_filename' => 'renamed.csv',
            'stored_path' => $path, 'file_hash' => $hash, 'file_type' => 'csv', 'status' => 'previewed', 'uploaded_by' => $this->actor->id,
        ]);
    }

    /** The version snapshot the preview step stores (AttendanceImportController::preview). */
    private function storePreviewSnapshot(AttendanceImport $import): void
    {
        $service = app(AttendanceCorrectionService::class);
        $snapshot = AttendanceRecord::withoutGlobalScope('effective-attendance')->whereBetween('attendance_date', ['2026-09-01', '2026-09-30'])
            ->get()->mapWithKeys(fn ($row) => [$row->user_id . '|' . $row->attendance_date->toDateString() => [
                'version' => $service->version($row), 'values' => $service->values($row),
            ]])->all();
        $import->forceFill(['correction_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)])->save();
    }

    private function confirmAttendance(AttendanceImport $import)
    {
        $parsed = (new AttendanceImportParser())->parse(Storage::disk('local')->path($import->stored_path), Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'));
        $request = $this->request([
            'import_id' => $import->id,
            'mappings' => array_fill_keys(array_column($parsed['employees'], 'mapping_key'), $this->actor->id),
            'correction_reason' => 'Machine re-export for September', // required when an import changes existing attendance
        ]);

        return $this->controller->confirm($request, new AttendanceImportParser(), $this->policyResolver);
    }

    // ------------------------------------------------------------------
    // Shared steps, in the original order
    // ------------------------------------------------------------------

    private function writeSamples(): void
    {
        foreach (['csv', 'xlsx'] as $format) {
            $response = $this->controller->downloadSample(Request::create('/sample?format=' . $format));
            ob_start();
            $response->sendContent();
            $bytes = ob_get_clean();
            file_put_contents($this->temporary . '/sample.' . $format, $bytes);
        }
    }

    /** Original check 2's arrange + act: a legacy (null-hash) preview confirmed, a second identical preview left. */
    private function confirmLegacyImport(): AttendanceImport
    {
        $this->writeSamples();
        DB::table('attendance_records')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->actor->id, 'attendance_date' => '2026-09-01', 'paycode' => 'REAL-1', 'source_import_id' => (string) Str::uuid()]);
        $import = $this->makeImport('sample.csv');
        $this->makeImport('sample.csv');
        $this->storePreviewSnapshot($import);
        $this->confirmAttendance($import);

        return $import;
    }

    // ------------------------------------------------------------------
    // Checks (original names and assertions)
    // ------------------------------------------------------------------

    public function test_csv_and_xlsx_download_responses_round_trip_through_real_parser(): void
    {
        $this->writeSamples();
        foreach (['csv', 'xlsx'] as $format) {
            $path = $this->temporary . '/sample.' . $format;
            $sheet = IOFactory::load($path)->getActiveSheet();
            $this->assertSame(['Date', 'Day', 'Name', 'In', 'Out', 'Status'], array_slice($sheet->toArray()[0], 0, 6));
            $this->assertSame(6, count($sheet->toArray()[0]));
            $parsed = (new AttendanceImportParser())->parse($path, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'));
            $this->assertSame(3, count($parsed['rows']));
            $this->assertSame(['P', 'MIS', 'A'], array_column($parsed['rows'], 'raw_status'));
        }
    }

    public function test_legacy_null_hash_confirmation_preserves_real_paycode_and_never_saves_name_mapping(): void
    {
        $import = $this->confirmLegacyImport();

        $this->assertSame('completed', $import->fresh()->status);
        $this->assertSame(64, strlen($import->fresh()->file_hash));
        $this->assertSame('REAL-1', AttendanceRecord::whereDate('attendance_date', '2026-09-01')->value('paycode'));
        $this->assertSame(0, DB::table('attendance_user_mappings')->count());
        $this->assertSame(3, AttendanceRecord::count());
        $this->assertSame('MIS', AttendanceRecord::whereDate('attendance_date', '2026-09-02')->value('raw_status'));
    }

    public function test_two_previews_of_same_bytes_and_range_cannot_both_complete(): void
    {
        $this->confirmLegacyImport();
        $import = AttendanceImport::where('status', 'previewed')->firstOrFail();
        try {
            $this->confirmAttendance($import);
        } catch (ValidationException $e) {
            $this->assertSame('previewed', $import->fresh()->status);
            $this->assertSame(3, AttendanceRecord::count());

            return;
        }
        $this->fail('Duplicate preview was confirmed');
    }

    public function test_confirmation_resolves_policy_batch_once_per_employee_and_keeps_snapshots(): void
    {
        $this->confirmLegacyImport();
        try {
            $this->confirmAttendance(AttendanceImport::where('status', 'previewed')->firstOrFail());
        } catch (ValidationException $e) {
            // the duplicate preview is rejected before any policy lookup (original check order)
        }

        $this->assertSame(1, $this->policyResolver->batchCalls);
        $this->assertSame(0, $this->policyResolver->singleCalls);
        $this->assertSame('Test office', AttendanceRecord::whereDate('attendance_date', '2026-09-01')->value('resolved_shift_policy_name'));
        $this->assertSame('10:30:00', AttendanceRecord::whereDate('attendance_date', '2026-09-01')->value('resolved_shift_start_time'));
    }

    public function test_hash_duplicate_scope_includes_selected_range_and_completed_status_only(): void
    {
        $this->confirmLegacyImport();
        $hash = AttendanceImport::where('status', 'completed')->value('file_hash');
        $this->invoke($this->controller, 'rejectCompletedDuplicate', $hash, '2026-09-02', '2026-09-30');
        $this->invoke($this->controller, 'rejectCompletedDuplicate', str_repeat('a', 64), '2026-09-01', '2026-09-30');
        try {
            $this->invoke($this->controller, 'rejectCompletedDuplicate', $hash, '2026-09-01', '2026-09-30');
        } catch (ValidationException $e) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Completed identical hash/range accepted');
    }

    public function test_preview_rejects_renamed_identical_content_before_storing_another_upload(): void
    {
        $this->confirmLegacyImport();
        $before = AttendanceImport::count();
        $request = $this->request(['from_date' => '2026-09-01', 'to_date' => '2026-09-30']);
        $request->files->set('excel_file', new UploadedFile($this->temporary . '/sample.csv', 'different-name.csv', 'text/csv', null, true));
        try {
            $this->controller->preview($request, new AttendanceImportParser());
        } catch (ValidationException $e) {
            $this->assertSame(true, strpos(implode(' ', array_merge(...array_values($e->errors()))), 'already been imported') !== false);
            $this->assertSame($before, AttendanceImport::count());

            return;
        }
        $this->fail('Duplicate preview accepted');
    }

    public function test_legacy_completed_uploads_without_hashes_still_block_identical_readable_files(): void
    {
        $this->writeSamples();
        $source = file_get_contents($this->temporary . '/sample.csv');
        Storage::disk('local')->put('legacy.csv', $source);
        $legacy = AttendanceImport::create(['from_date' => '2026-08-01', 'to_date' => '2026-08-31',
            'original_filename' => 'legacy.csv', 'stored_path' => 'legacy.csv', 'status' => 'completed',
            'uploaded_by' => $this->actor->id]);
        try {
            $this->invoke($this->controller, 'rejectCompletedDuplicate', hash('sha256', $source), '2026-08-01', '2026-08-31');
        } catch (ValidationException $error) {
            $this->assertSame(hash('sha256', $source), $legacy->fresh()->file_hash);

            return;
        }
        $this->fail('Legacy duplicate without a hash was accepted');
    }

    public function test_postgresql_advisory_lock_uses_shared_hash_range_identity_and_signed_integer_keys(): void
    {
        $manager = app('db');
        $probe = new class {
            public array $calls = [];
            public function connection() { return $this; }
            public function getDriverName() { return 'pgsql'; }
            public function select($sql, $bindings) { $this->calls[] = [$sql, $bindings]; return []; }
        };
        DB::swap($probe);
        try {
            $this->invoke($this->controller, 'lockImportFileRange', str_repeat('f', 64), '2026-09-01', '2026-09-30');
            $this->invoke($this->controller, 'lockImportFileRange', str_repeat('f', 64), '2026-09-01', '2026-09-30');
            $this->invoke($this->controller, 'lockImportFileRange', str_repeat('f', 64), '2026-09-02', '2026-09-30');
            $this->assertSame($probe->calls[0], $probe->calls[1]);
            $this->assertSame(false, $probe->calls[0][1] === $probe->calls[2][1]);
            $this->assertSame('SELECT pg_advisory_xact_lock(?, ?)', $probe->calls[0][0]);
            foreach ($probe->calls[0][1] as $key) {
                $this->assertSame(true, is_int($key) && $key >= -2147483648 && $key <= 2147483647);
            }
        } finally {
            DB::swap($manager);
        }
    }

    public function test_history_detail_is_read_only_and_selects_only_source_import_records(): void
    {
        $this->confirmLegacyImport();
        $import = AttendanceImport::where('status', 'completed')->whereDate('from_date', '2026-09-01')->firstOrFail();
        $before = AttendanceRecord::count();
        $view = $this->controller->show($this->request(), $import);
        $this->assertSame($import->id, $view->getData()['selectedImport']->id);
        $this->assertSame(3, $view->getData()['selectedRecords']->total());
        $this->assertSame($before, AttendanceRecord::count());
    }

    public function test_blade_content_renders_for_history_and_read_only_detail(): void
    {
        $this->confirmLegacyImport();
        $import = AttendanceImport::where('status', 'completed')->whereDate('from_date', '2026-09-01')->firstOrFail();
        $data = $this->controller->show($this->request(), $import)->getData();
        $data['errors'] = new ViewErrorBag();
        $data['__env'] = app('view');
        $source = file_get_contents(resource_path('views/admin/pages/attendance/import.blade.php'));
        $source = str_replace("@extends('admin.layouts.header')", '', $source);
        $source = str_replace(["@section('content')", '@endsection', "@push('scripts')", '@endpush'], '', $source);
        $this->actingAs($this->actor);
        $html = (function (array $__data, string $__compiled) {
            extract($__data);
            ob_start();
            try {
                eval('?>' . $__compiled);

                return ob_get_contents();
            } finally {
                ob_end_clean();
            }
        })($data, app('blade.compiler')->compileString($source));
        $this->assertSame(true, strpos($html, 'Miss punch') !== false);

        // Static page for AttendanceImportBrowser.standalone.cjs (set by AttendanceImportWorkflow.standalone.php).
        $fixtureDir = getenv('ATTENDANCE_BROWSER_FIXTURE_DIR');
        if ($fixtureDir && is_dir($fixtureDir)) {
            file_put_contents($fixtureDir . '/page.html', '<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body>' . $html . '</body></html>');
        }
    }
}
