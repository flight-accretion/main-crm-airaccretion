<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AiKnowledgeItem extends Model
{
    protected $table = 'ai_knowledge_items';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'source_id',
        'product_id',
        'website_service_type_id',
        'website_service_product_id',
        'website_location_id',
        'item_key',
        'knowledge_type',
        'title',
        'city',
        'language',
        'content',
        'metadata',
        'source_url',
        'content_hash',
        'verified_at',
        'expires_at',
    ];

    protected $casts = [
        'metadata' => 'array',
        'is_active' => 'boolean',
        'version' => 'integer',
        'website_service_type_id' => 'integer',
        'website_service_product_id' => 'integer',
        'website_location_id' => 'integer',
        'verified_at' => 'datetime',
        'expires_at' => 'datetime',
        'approved_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public const STATUS_APPROVED = 'approved';

    public const STATUS_PENDING_REVIEW = 'pending_review';

    public const STATUS_PENDING_MAPPING = 'pending_mapping';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_RETIRED = 'retired';

    public const MAPPING_MAPPED = 'mapped';

    public const MAPPING_GLOBAL = 'global';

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

    public function source()
    {
        return $this->belongsTo(
            AiKnowledgeSource::class,
            'source_id'
        );
    }

    public function product()
    {
        return $this->belongsTo(
            Product::class,
            'product_id'
        );
    }

    public function revisions()
    {
        return $this->hasMany(
            AiKnowledgeRevision::class,
            'knowledge_item_id'
        );
    }

    public function scopePublished($query)
    {
        return $query
            ->where('approval_status', 'approved')
            ->where('is_active', true)
            ->whereNotNull('approved_at')
            ->where(function ($query) {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->whereHas('source', function ($query) {
                $query->where('is_active', true);
            });
    }
}