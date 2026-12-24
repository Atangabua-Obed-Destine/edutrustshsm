<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Someone the school buys from on credit. What is owed is worked out from the bills (SupplierPayables). */
class Supplier extends Model
{
    protected $fillable = [
        'name', 'phone', 'email', 'address', 'tax_number', 'payment_terms_days', 'bank_details', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'payment_terms_days' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function bills()
    {
        return $this->hasMany(SupplierBill::class);
    }

    public function payments()
    {
        return $this->hasMany(SupplierPayment::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
