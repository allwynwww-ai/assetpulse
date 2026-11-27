<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Log of daily background job runs (not tenant-scoped; company_id 0 = platform-wide run). */
class JobRun extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['run_date' => 'date', 'summary' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
