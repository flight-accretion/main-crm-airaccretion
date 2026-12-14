<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RideCompletionWork extends Model
{
    protected $table = 'ride_completion_work';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = ['id', 'lead_id', 'ride_id', 'actor_id', 'voucher_id', 'total_amount'];

    protected $casts = ['airpoints_result' => 'array'];
}
