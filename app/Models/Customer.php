<?php

namespace App\Models;

use App\Concerns\RecordsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    use RecordsActivity;

    /** اسم السجل في سجل النشاط */
    protected $activityLog = 'customer';

    /** الحقول اللي بيتسجّل تغيّرها — مش كل الأعمدة */
    protected $activityFields = ['name', 'phone', 'city', 'address', 'price_tier', 'credit_limit', 'sales_rep_id', 'is_active'];

    /** شرائح السعر المتاحة للتاجر */
    public const TIERS = ['sale', 'wholesale'];

    protected $fillable = [
        'name', 'phone', 'city', 'address', 'tax_number', 'price_tier', 'sales_rep_id',
        'credit_limit', 'opening_balance', 'notes', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'credit_limit' => 'decimal:2',
            'opening_balance' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<SalesRep, $this> */
    public function salesRep(): BelongsTo
    {
        return $this->belongsTo(SalesRep::class);
    }

    /**
     * الأسماء البديلة اللي اتعلّمها النظام من الفواتير الممسوحة.
     *
     * @return HasMany<CustomerAlias, $this>
     */
    public function aliases(): HasMany
    {
        return $this->hasMany(CustomerAlias::class)->latest();
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** مديونية التاجر = افتتاحي + مبيعات - مرتجعات - تحصيلات */
    public function balance(): float
    {
        $confirmed = $this->invoices()->where('status', Invoice::STATUS_CONFIRMED);

        $sales = (clone $confirmed)->where('type', Invoice::TYPE_SALE)->sum('total');
        $returns = (clone $confirmed)->where('type', Invoice::TYPE_SALE_RETURN)->sum('total');
        $paid = $this->payments()->sum('amount');

        return (float) $this->opening_balance + $sales - $returns - $paid;
    }
}
