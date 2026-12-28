<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AiKnowledgeRevision extends Model
{
    protected $table = 'ai_knowledge_revisions';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'knowledge_item_id',
        'version',
        'snapshot',
        'change_reason',
    ];

    protected $casts = [
        'version' => 'integer',
        'snapshot' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted()
    {
        static::creating(function ($model) {
            if (empty($model->id)) {
                $model->id = (string) Str::uuid();
            }
        });
    }

    public function knowledgeItem()
    {
        return $this->belongsTo(
            AiKnowledgeItem::class,
            'knowledge_item_id'
        );
    }
}