<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingPrice extends Model
{
    protected $fillable = [
        'billing_product_id',
        'key',
        'stripe_price_id',
        'unit_amount',
        'currency',
        'interval',
        'interval_count',
        'active',
    ];

    protected $casts = [
        'unit_amount' => 'integer',
        'interval_count' => 'integer',
        'active' => 'boolean',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(BillingProduct::class, 'billing_product_id');
    }
}
