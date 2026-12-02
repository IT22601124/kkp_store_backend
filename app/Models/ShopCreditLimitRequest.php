<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ShopCreditLimitRequest extends Model
{
    use HasFactory;

    protected $table = 'shop_credit_limit_requests';

    protected $fillable = [
        'shop_id',
        'branch_id',
        'requested_by',
        'current_credit_limit',
        'requested_credit_limit',
        'approved_credit_limit',
        'reason',
        'status',
        'reviewed_by',
        'reviewed_at',
        'review_notes',
    ];

    protected $casts = [
        'current_credit_limit' => 'float',
        'requested_credit_limit' => 'float',
        'approved_credit_limit' => 'float',
        'reviewed_at' => 'datetime',
    ];

    public function shop()
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
