<?php
// T-064: concurrent Delete Payment / Reverse Payment HTTP worker for
// CustomerPaymentDeletionPostgresTest. Runs only against a disposable schema in
// the isolated QA database (identity asserted before any request).
require __DIR__.'/../../vendor/autoload.php';

class FinancialDeletionWorker extends \Tests\TestCase
{
    public function createApplication()
    {
        $app = require __DIR__.'/wave1_qa_bootstrap.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        return $app;
    }

    public function execute(string $schema, string $payment, string $actor, string $action): void
    {
        if (!preg_match('/^financial_reversal_qa_[a-f0-9]{12}$/', $schema)) throw new RuntimeException('Invalid disposable schema.');
        if (!in_array($action, ['delete', 'reverse'], true)) throw new RuntimeException('Invalid action.');
        $this->setUp();
        try {
            config(['database.connections.pgsql.schema' => $schema, 'session.driver' => 'array']);
            \Illuminate\Support\Facades\DB::purge('pgsql');
            $db = \Illuminate\Support\Facades\DB::connection('pgsql');
            $identity = $db->selectOne('select current_database() db, current_user as role, current_schema() as schema');
            if ($identity->db !== 'accretion_wave1_qa' || $identity->role !== 'accretion_wave1_qa_role' || $identity->schema !== $schema) throw new RuntimeException('Isolation failed.');
            $db->statement("SET application_name = 'financial-deletion-worker'");
            $this->actingAs(\App\Models\User::findOrFail($actor));
            $token = 'synthetic-financial-race';
            $this->withSession(['_token' => $token]);
            $response = $this->postJson('/admin/payments/'.$payment.'/'.$action, [
                '_token' => $token, 'reason' => 'Simultaneous synthetic payment correction',
                'reference' => (string) \Illuminate\Support\Str::uuid(),
            ]);
            echo json_encode(['pid' => getmypid(), 'action' => $action, 'http' => $response->status(),
                'effective_approved' => $response->json('effective_approved')]).PHP_EOL;
        } finally { $this->tearDown(); }
    }
}
(new FinancialDeletionWorker())->execute($argv[1], $argv[2], $argv[3], $argv[4]);
