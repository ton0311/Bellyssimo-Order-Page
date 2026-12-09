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

    public const BALANCE_DUE = 'Balance due';

    public const BARKADAHAN_NAME = 'Bellyssimo Barkadahan';

    public static function packageDisplayName(string $storedName): string
    {
        return $storedName === 'The Bellyssimo Barkadahan' ? self::BARKADAHAN_NAME : $storedName;
    }

    public function audits(): HasMany
    {
        return $this->hasMany(OrderAudit::class);
    }

    public function emailDeliveries(): HasMany
    {
        return $this->hasMany(OrderEmailDelivery::class);
    }

    public function paymentAudits(): HasMany
    {
        return $this->audits()
            ->select(['id', 'order_id', 'event', 'before_values', 'after_values', 'created_at'])
            ->whereIn('event', ['payment_recorded', 'payment_edited', 'payment_updated', 'status_updated'])
            ->orderBy('id');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function paymentHistory(): array
    {
        $entries = [];
        $receiptPositions = [];
        $openingReceived = $this->amountReceived();
        $openingDiscount = null;
        foreach ($this->paymentAudits as $audit) {
            $values = $audit->after_values;
            if ($audit->event === 'payment_recorded') {
                $receiptPositions[$audit->id] = count($entries);
                $entries[] = [
                    'kind' => 'payment',
                    'receipt_id' => $audit->id,
                    'revision' => $audit->id,
                    'is_down_payment' => ($values['source'] ?? null) === 'booking',
                    'edits' => [],
                    ...OrderAudit::receiptDetails($values),
                ];
                $openingReceived -= (int) $values['amount'];

                continue;
            }
            $date = $audit->created_at->setTimezone('Asia/Manila')->toDateString();
            if ($audit->event === 'payment_edited') {
                $position = $receiptPositions[$values['receipt_id']];
                $before = OrderAudit::receiptDetails($audit->before_values);
                $after = OrderAudit::receiptDetails($values);
                $entries[$position] = array_replace($entries[$position], $after, ['revision' => $audit->id]);
                $entries[$position]['edits'][] = ['changed_on' => $date, 'before' => $before, 'after' => $after];
                $openingReceived -= $after['amount'] - $before['amount'];

                continue;
            }
            if (isset($values['receipt_adjustment'])) {
                $amount = (int) $values['receipt_adjustment'];
                $entries[] = ['kind' => 'adjustment', 'amount' => $amount, 'paid_on' => $date, 'payment_method' => null];
                $openingReceived -= $amount;
            }
            if (isset($values['previous_discount'])) {
                $openingDiscount ??= (int) $values['previous_discount'];
                $entries[] = ['kind' => 'discount', 'amount' => (int) $values['discount_amount'], 'paid_on' => $date, 'payment_method' => null];
            }
        }
        $openingDiscount ??= (int) $this->discount_amount;
        $opening = [];
        if ($openingReceived !== 0) {
            $opening[] = ['kind' => 'opening', 'amount' => $openingReceived, 'paid_on' => null, 'payment_method' => null];
        }
        if ($openingDiscount > 0) {
            $opening[] = ['kind' => 'opening_discount', 'amount' => $openingDiscount, 'paid_on' => null, 'payment_method' => null];
        }

        return [...$opening, ...$entries];
    }

    public function amountReceived(): int
    {
        // Older completed orders were settled in full, even when amount_paid still held a deposit.
        return $this->status === 'Completed' && $this->payment_status !== self::BALANCE_DUE
            ? $this->order_total - (int) $this->discount_amount
            : (int) $this->amount_paid;
    }

    public function paymentLabel(): string
    {
        if ($this->status !== 'Completed') {
            return $this->payment_status;
        }

        if ($this->payment_status === self::BALANCE_DUE) {
            return $this->amount_paid > 0 ? 'Deposit received' : 'Unpaid';
        }

        return 'Paid';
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
