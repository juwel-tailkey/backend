<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BigQueryConnection extends Model
{
    protected $fillable = [
        'project_id',
        'gcp_project_id',
        'dataset_id',
        'location',
        'service_account_path',
        'service_account_filename',
        'service_account_json',
        'is_connected',
        'selected_report',
        'connected_at',
    ];

    protected $hidden = [
        'service_account_json',
        'service_account_path',
    ];

    protected $casts = [
        'is_connected' => 'boolean',
        'connected_at' => 'datetime',
        'service_account_json' => 'array',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
