<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AiKnowledgeSource extends Model
{
    protected $table = 'ai_knowledge_sources';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'source_key',
        'source_type',
        'name',
        'source_url',
        'is_active',
        'last_synced_at',
        'last_success_at',
        'next_sync_at',
        'sync_status',
        'last_error',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'last_synced_at' => 'datetime',
        'last_success_at' => 'datetime',
        'next_sync_at' => 'datetime',
        'external_modified_at' => 'datetime',
        'collector_fetched_at' => 'datetime',
        'collector_verified_at' => 'datetime',
        'schema_version' => 'integer',
        'diagnostics' => 'array',
    ];

    public const PROVIDER_WEBSITE_API = 'website_api';

    public const PROVIDER_GOOGLE_DRIVE = 'google_drive';

    protected static function booted()
    {
        static::creating(function ($model) {
            if (empty($model->id)) {
                $model->id = (string) Str::uuid();
            }
        });
    }

    public function items()
    {
        return $this->hasMany(
            AiKnowledgeItem::class,
            'source_id'
        );
    }
}