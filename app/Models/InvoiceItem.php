<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    protected $fillable = ['invoice_id', 'product_id', 'quantity', 'unit_price', 'discount', 'total'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'discount' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    /**
     * القيمة اللي **المفروض** تكون في `total`.
     *
     * كمية × سعر − خصم. البند اللي مابيحقّقش المعادلة دي بيكذب على
     * اللي بيقرا الفاتورة: الأرقام الظاهرة مابتجمّعش للإجمالي الظاهر،
     * والتاجر بيحسبها بإيده وبيلاقيها غلط.
     */
    public function expectedTotal(): float
    {
        return round(
            ((float) $this->quantity * (float) $this->unit_price) - (float) $this->discount,
            2,
        );
    }

    /**
     * البند متسق؟
     *
     * هامش قرش واحد عشان التقريب: الكمية بتتخزّن بتلات خانات عشرية،
     * فـ 0.333 × 3 مابيديش 1 بالظبط.
     */
    public function isConsistent(): bool
    {
        return abs((float) $this->total - $this->expectedTotal()) <= 0.01;
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
