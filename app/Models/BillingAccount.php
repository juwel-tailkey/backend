<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Cashier\Billable;

class BillingAccount extends Model
{
    use Billable;

    protected $fillable = [
        'user_id',
    ];

    protected $casts = [
        'trial_ends_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function stripeName()
    {
        return $this->user?->name;
    }

    public function stripeEmail()
    {
        return $this->user?->email;
    }
}
