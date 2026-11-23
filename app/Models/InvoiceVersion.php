<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceVersion extends Model
{
    protected $table = 'invoice_versions';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'invoice_id',
        'version_number',
        'invoice_number',
        'customer_amount',
        'pdf_path',
        'pdf_sha256',
        'generated_by',
        'generated_at',
    ];

    protected $casts = [
        'version_number' => 'integer',
        'customer_amount' => 'decimal:2',
        'generated_at' => 'datetime',
    ];

    public function invoice()
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    public function generatedBy()
    {
        return $this->belongsTo(User::class, 'generated_by');
    }
}
