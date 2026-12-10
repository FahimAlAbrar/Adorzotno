<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OnlinePaymentTransaction extends Model
{
    protected $fillable = [
        'sales_order_id',
        'provider',
        'tran_id',
        'val_id',
        'amount',
        'currency',
        'status',
        'gateway_payment_id',
        'gateway_response',
        'paid_at',
    ];

    protected $casts = [
        'sales_order_id' => 'integer',
        'amount' => 'decimal:2',
        'gateway_response' => 'array',
        'paid_at' => 'datetime',
    ];

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }
}
