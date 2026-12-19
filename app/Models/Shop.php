<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Shop extends Model
{
    use HasFactory;

    protected $table = 'shops';

    protected $fillable = [
        'route_id',
        'shop_code',
        'shop_name',
        'owner_name',
        'phone',
        'address',
        'latitude',
        'longitude',
        'credit_limit',
        'current_credit_balance',
        'status',
        'created_by'
    ];

    protected $appends = ['name'];

    public function getNameAttribute(): ?string
    {
        return $this->attributes['shop_name'] ?? null;
    }


    public function route()
    {
        return $this->belongsTo(Route::class, 'route_id');
    }

    public function gpsLocation()
    {
        return $this->hasOne(ShopGpsLocation::class, 'shop_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function sales()
    {
        return $this->hasMany(Sale::class, 'shop_id');
    }

    public function unpaidCreditSales()
    {
        return $this->hasMany(Sale::class, 'shop_id')
            ->where('status', 'COMPLETED')
            ->where('due_amount', '>', 0);
    }

    public function creditLimitRequests()
    {
        return $this->hasMany(ShopCreditLimitRequest::class, 'shop_id');
    }

    public function pendingCreditLimitRequest()
    {
        return $this->hasOne(ShopCreditLimitRequest::class, 'shop_id')
            ->where('status', 'PENDING')
            ->orderByDesc('id');
    }
}
