<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Synchronized read-only reference of one Meta Catalog item, identified by
 * (catalog_id, retailer_id). Never edited in the CRM; the website feed that
 * populates Meta stays the single editable source.
 */
class MetaCatalogProduct extends Model
{
    protected $table = 'meta_catalog_products';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'price_minor' => 'integer',
        'sale_price_minor' => 'integer',
        'custom_labels' => 'array',
        'mapping_notes' => 'array',
        'is_present' => 'boolean',
        'price_conflict' => 'boolean',
        'website_service_type_id' => 'integer',
        'website_service_product_id' => 'integer',
        'website_location_id' => 'integer',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'mapped_at' => 'datetime',
    ];

    public const MAPPING_MAPPED = 'mapped';

    public const MAPPING_UNMAPPED = 'unmapped';

    public const MAPPING_AMBIGUOUS = 'ambiguous';

    public const MAPPING_CONFLICT = 'conflict';

    protected static function booted()
    {
        static::creating(function ($model) {
            if (empty($model->id)) {
                $model->id = (string) Str::uuid();
            }
        });
    }
}
