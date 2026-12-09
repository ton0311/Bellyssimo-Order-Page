<?php

namespace App\Models;

use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    public function audits(): HasMany
    {
        return $this->hasMany(OrderAudit::class);
    }

    public function emailDeliveries(): HasMany
    {
        return $this->hasMany(OrderEmailDelivery::class);
    }

    public function amountReceived(): int
    {
        // Older completed orders were settled in full, even when amount_paid still held a deposit.
        return $this->status === 'Completed'
            ? $this->order_total - (int) $this->discount_amount
            : (int) $this->amount_paid;
    }

    /** @var list<string> */
    protected $fillable = [
        'reference',
        'items',
        'quantity',
        'package_subtotal',
        'spicy_subtotal',
        'order_total',
        'amount_paid',
        'discount_amount',
        'fulfillment',
        'delivery_location',
        'customer_name',
        'contact_number',
        'email',
        'preferred_date',
        'preferred_time',
        'notes',
        'status',
        'payment_status',
        'payment_method',
        'submitted_at',
        'completed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'items' => 'array',
            'amount_paid' => 'integer',
            'discount_amount' => 'integer',
            'preferred_date' => 'date',
            'submitted_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
