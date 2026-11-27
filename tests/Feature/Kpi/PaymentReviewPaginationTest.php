<?php
namespace Tests\Feature\Kpi;

use App\Models\UserType;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

class PaymentReviewPaginationTest extends KpiFeatureTestCase
{
    private $actor;
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default'=>'array','session.driver'=>'array']);
        $this->actor=$this->createUserWithRole('Payment reviewer',UserType::ACCOUNTS_EXECUTIVE);
        $this->actingAs($this->actor);
        Schema::table('lead_followups',function(Blueprint $t){$t->text('service_ids')->nullable();$t->text('extra_service_ids')->nullable();$t->boolean('pricing_revision')->nullable();});
        Schema::create('lead_rides',function(Blueprint $t){$t->uuid('id')->primary();$t->uuid('lead_id');$t->dateTime('from_date')->nullable();$t->dateTime('to_date')->nullable();});
        Schema::create('services',function(Blueprint $t){$t->uuid('id')->primary();$t->string('service');});
        foreach(['countries','cities'] as $table) Schema::create($table,function(Blueprint $t){$t->uuid('id')->primary();$t->string('name');});
        view()->getFinder()->prependLocation(base_path('tests/Fixtures/kpi-tools/views'));
    }
    private function payment(bool $reviewed, int $age=0, ?string $lead=null): string
    {
        $lead=$lead ?? $this->createLeadFor($this->actor,'Payment customer');
        $followup=(string)Str::uuid();
        DB::table('lead_followups')->insert(['id'=>$followup,'lead_id'=>$lead,'status'=>3,'total_amount'=>1000,'received_amount'=>100,'created_at'=>now()->subDays($age),'updated_at'=>now()->subDays($age)]);
        if($reviewed) DB::table('payment_audit_trail')->insert(['id'=>(string)Str::uuid(),'lead_followup_id'=>$followup,'paid_amount'=>100,'payment_status'=>1,'created_at'=>now(),'updated_at'=>now()]);
        return $lead;
    }
    public function test_only_visible_leads_contribute_to_pagination_totals(): void
    {
        for($i=0;$i<35;$i++) $this->payment(true,1);
        $this->payment(false);$this->payment(false);
        $response=$this->get(route('admin.account.payment-review'))->assertOk()
            ->assertViewHas('payments',fn($rows)=>$rows->count()===2)
            ->assertViewHas('paymentsPaginator',fn($p)=>$p->total()===2 && $p->lastPage()===1);
        $response->assertDontSee('aria-label="Pagination Navigation"',false);
        if($dir=getenv('CRM_PAYMENT_PREVIEW_DIR')) file_put_contents($dir.'/index.html',$response->getContent());
    }
    public function test_reviewed_newest_records_do_not_create_empty_first_pages(): void
    {
        $old=$this->payment(false,50);
        for($i=0;$i<25;$i++) $this->payment(true);
        $this->get(route('admin.account.payment-review',['per_page'=>10]))->assertOk()
            ->assertViewHas('payments',fn($rows)=>$rows->count()===1 && $rows->first()->lead_id===$old)
            ->assertViewHas('paymentsPaginator',fn($p)=>$p->total()===1);
    }
    public function test_grouped_leads_and_explicit_all_status_keep_existing_rules(): void
    {
        $lead=$this->payment(false);$this->payment(false,1,$lead);
        $this->payment(true);
        $this->get(route('admin.account.payment-review'))->assertOk()
            ->assertViewHas('paymentsPaginator',fn($p)=>$p->total()===1)
            ->assertViewHas('payments',fn($rows)=>$rows->first()->received_amount===200.0);
        $this->get(route('admin.account.payment-review',['status'=>'']))->assertOk()
            ->assertViewHas('paymentsPaginator',fn($p)=>$p->total()===2)
            ->assertViewHas('payments',fn($rows)=>$rows->count()===2);
        $this->get(route('admin.account.payment-review',['payment_status'=>'pending']))->assertOk()
            ->assertViewHas('paymentsPaginator',fn($p)=>$p->total()===1);
    }
    public function test_reviewed_only_dataset_has_no_rows_or_pagination(): void
    {
        for($i=0;$i<25;$i++) $this->payment(true);
        $this->get(route('admin.account.payment-review'))->assertOk()
            ->assertViewHas('payments',fn($rows)=>$rows->isEmpty())
            ->assertViewHas('paymentsPaginator',fn($p)=>$p->total()===0)
            ->assertDontSee('aria-label="Pagination Navigation"',false);
    }

    public function test_payment_review_keeps_existing_bookings_visible_before_reference_migration(): void
    {
        $lead = $this->payment(true);
        DB::table('payment_audit_trail')->update(['narration' => 'UTR: 123456789012']);
        $this->removePaymentReferenceColumn();

        $this->get(route('admin.account.payment-review', ['status' => '']))
            ->assertOk()
            ->assertViewHas('payments', fn ($rows) => $rows->count() === 1
                && $rows->first()->lead_id === $lead
                && $rows->first()->payment_references === ['123456789012']);

        $this->assertSame(
            [$lead],
            \App\Http\Controllers\PaymentReviewController::paymentReferenceLeadIds('123456789012')
        );
    }

    public function test_approval_rejects_an_explicit_reference_before_the_column_exists(): void
    {
        $lead = $this->payment(false);
        $followup = DB::table('lead_followups')->where('lead_id', $lead)->value('id');
        $this->removePaymentReferenceColumn();

        foreach (['admin.account.payment-review.approve', 'admin.account.payment-history.approve'] as $route) {
            $this->postJson(route($route, $followup), [
                'payment_method' => 'Bank Transfer',
                'received_date' => now()->toDateString(),
                'payment_reference' => 'UTR123456789012',
            ])->assertUnprocessable()->assertJsonValidationErrors('payment_reference');
        }

        $this->assertDatabaseCount('payment_audit_trail', 0);
    }

    public static function excelReferenceCases(): array
    {
        return [
            'legacy schema' => [null, '123456789012'],
            'reference column' => ['123E5', '123E5'],
        ];
    }

    /** @dataProvider excelReferenceCases */
    public function test_filtered_excel_download_keeps_reference_text_and_all_approved_installments(
        ?string $storedReference,
        string $expectedReference
    ): void
    {
        config(['excel.temporary_files.local_path' => sys_get_temp_dir()]);
        $lead = $this->payment(true);
        $this->payment(true, 1, $lead);
        if ($storedReference === null) {
            DB::table('payment_audit_trail')->update(['narration' => 'UTR: 123456789012']);
            $this->removePaymentReferenceColumn();
        } else {
            DB::table('payment_audit_trail')->update(['payment_reference' => $storedReference]);
        }

        $response = $this->get(route('admin.account.payment-review.export', [
            'status' => '',
            'from_date' => now()->toDateString(),
            'to_date' => now()->toDateString(),
        ]))->assertOk()->assertDownload();

        $file = $response->baseResponse->getFile()->getPathname();
        try {
            $workbook = IOFactory::load($file);
            $sheet = $workbook->getActiveSheet();
            $this->assertSame('Payment Reference', $sheet->getCell('F1')->getValue());
            $referenceCell = $sheet->getCell('F2');
            $this->assertSame($expectedReference, $referenceCell->getValue());
            $this->assertSame(DataType::TYPE_STRING, $referenceCell->getDataType());
            $this->assertSame('₹200.00', $sheet->getCell('G2')->getValue());
        } finally {
            unlink($file);
        }
    }

    private function removePaymentReferenceColumn(): void
    {
        DB::statement('DROP INDEX payment_audit_trail_payment_reference_index');
        DB::statement('ALTER TABLE payment_audit_trail DROP COLUMN payment_reference');
    }
}
