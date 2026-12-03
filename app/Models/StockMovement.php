<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class StockMovement extends Model
{
    public const TYPE_IN = 'in';

    public const TYPE_OUT = 'out';

    public const TYPE_ADJUST = 'adjust';

    public const TYPE_TRANSFER = 'transfer';

    protected $fillable = [
        'product_id', 'warehouse_id', 'type', 'quantity', 'unit_cost',
        'average_cost_after', 'reference_type', 'reference_id', 'user_id',
        'date', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            // تكلفة الحركة نفسها — رقم فلوس على مستند، فبالقرشين
            'unit_cost' => 'decimal:2',
            /*
             * متوسط تكلفة الصنف بعد الحركة دي.
             *
             * من غير العمود ده المتوسط رقم واحد في جدول الأصناف،
             * ومحدش يقدر يراجع إزاي وصل لكده. وبأربع خانات مش اتنين
             * لأنه بيتحسب على نفسه حركة ورا حركة.
             */
            'average_cost_after' => 'decimal:4',
            'date' => 'date',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** الفاتورة (أو أي مستند) اللي عمل الحركة */
    public function reference(): MorphTo
    {
        return $this->morphTo();
    }
}
