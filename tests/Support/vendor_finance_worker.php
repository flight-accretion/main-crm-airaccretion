<?php

require __DIR__.'/../../vendor/autoload.php';

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class VendorFinanceWorker extends \Tests\TestCase
{
    public function createApplication()
    {
        $app = require __DIR__.'/wave1_qa_bootstrap.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public function execute(string $schema, string $actor, string $action, string $parent, string $ride): void
    {
        if (!preg_match('/^vendor_finance_qa_[a-f0-9]{12}$/', $schema)) {
            throw new RuntimeException('A disposable vendor finance schema is required.');
        }
        $this->setUp();
        $disk = null;
        try {
            config(['database.connections.pgsql.schema' => $schema, 'session.driver' => 'array']);
            DB::purge('pgsql');
            $identity = DB::selectOne('select current_database() as db, current_user as role, current_schema() as schema');
            if ($identity->db !== 'accretion_wave1_qa' || $identity->role !== 'accretion_wave1_qa_role'
                || $identity->schema !== $schema) {
                throw new RuntimeException('Vendor finance worker isolation failed.');
            }
            DB::selectOne("select set_config('application_name', ?, false)", [$schema]);

            config(['filesystems.disks.public.root' => storage_path('app/'.$schema.'/'.getmypid())]);
            $disk = Storage::disk('public');
            $this->actingAs(User::findOrFail($actor));
            $token = 'synthetic-vendor-finance-race';
            $this->withSession(['_token' => $token]);
            $data = ['lead_vendor_payment_id' => $parent, '_token' => $token];
            if ($action === 'pay') {
                $response = $this->postJson(route('admin.account.vendor-payments.store'), $data + [
                    'payment_method' => 'Bank Transfer', 'paid_amount' => 6000,
                    'paid_date' => now()->toDateString(),
                    'receipt' => UploadedFile::fake()->create('qa-receipt.pdf', 1, 'application/pdf'),
                ]);
            } elseif ($action === 'settle') {
                $response = $this->postJson(route('admin.rides.ride-status.save-vendor-refund', $ride), $data + [
                    'stage' => 'cancellation', 'cancellation_amount' => 3000,
                    'refund_amount' => 0, 'refund_reason' => 'QA concurrent assessment',
                ]);
            } else {
                throw new RuntimeException('Unknown vendor finance action.');
            }
            echo json_encode([
                'status' => $response->status(),
                'code' => $response->json('code'),
            ], JSON_THROW_ON_ERROR).PHP_EOL;
        } finally {
            $disk?->deleteDirectory('vendor-payment-receipts');
            $this->tearDown();
        }
    }
}

(new VendorFinanceWorker())->execute($argv[1], $argv[2], $argv[3], $argv[4], $argv[5]);
