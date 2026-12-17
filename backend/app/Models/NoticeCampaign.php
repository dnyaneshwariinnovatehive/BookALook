<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class NoticeCampaign extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = ['config' => 'array', 'due_at' => 'datetime', 'expires_at' => 'datetime', 'last_run' => 'datetime'];

    public function sends()
    {
        return $this->hasMany(NoticeSend::class, 'campaign_id');
    }
}
