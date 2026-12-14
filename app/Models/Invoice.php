<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Invoice extends Model
{
    use HasFactory;

    protected $table = 'invoices';
    public $incrementing = false; // since we're using UUID
    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'invoice_id',
        'company_name',
        'voucher_id',
        'gst_number',
        'billing_address',
        'status',
        'finalized_date',
    ];

    protected $casts = ['finalized_date' => 'date'];

    public static function nextInvoiceNumber(bool $yearWide = false): string
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException(
                'Invoice number must be generated inside a transaction.'
            );
        }

        $issuedAt = now();
        $yearPrefix = 'INV-' . $issuedAt->format('Y') . '-';
        $prefix = $yearPrefix . $issuedAt->format('m') . '-';

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['invoice-number:' . $yearPrefix]);
        }

        $lastNumber = DB::table('invoices')
            ->where('invoice_id', 'like', ($yearWide ? $yearPrefix : $prefix) . '%')
            ->selectRaw(
                'MAX(CAST(SUBSTR(invoice_id, ?) AS INTEGER)) AS last_number',
                [strlen($prefix) + 1]
            )
            ->value('last_number');

        $nextNumber = ((int) $lastNumber) + 1;

        return $prefix . str_pad(
            (string) $nextNumber,
            4,
            '0',
            STR_PAD_LEFT
        );
    }

    /**
     * Relationships
     */

    // Each invoice belongs to a voucher
    public function voucher()
    {
        return $this->belongsTo(Voucher::class);
    }

    public function versions()
{
    return $this->hasMany(InvoiceVersion::class)
        ->orderBy('version_number', 'desc');
}
}
