<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NoticeSend extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function notification()
    {
        return $this->belongsTo(Notification::class);
    }
}
