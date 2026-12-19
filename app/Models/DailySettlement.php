<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DailySettlement extends Model
{
    use HasFactory;

    protected $fillable = [
        'settlement_code',
        'cash_counted',
        'total_credit_collected',
        'audited_by',
        'audited_at',
        'rep_id',
        'dsr_trip_id',
        'settlement_date',
        'shops_visited_count',
        'total_sales_value',
        'total_cash_collected',
        'total_cheques_collected',
        'total_online_collected',
        'total_credit_issued',
        'ending_shop_credit',
        'status',
        'entry_source',
        'notes',
        'submitted_at',
    ];

    protected $appends = ['audited_by_name', 'audited_by_role'];

    protected $casts = [
        'settlement_date' => 'date',
        'submitted_at' => 'datetime',
        'audited_at' => 'datetime',
        'total_sales_value' => 'decimal:2',
        'total_cash_collected' => 'decimal:2',
        'total_cheques_collected' => 'decimal:2',
        'total_online_collected' => 'decimal:2',
        'total_credit_issued' => 'decimal:2',
        'ending_shop_credit' => 'decimal:2',
    ];

    public function getAuditedByNameAttribute(): ?string
    {
        return $this->relationLoaded('auditor') ? $this->auditor?->name : null;
    }

    public function getAuditedByRoleAttribute(): ?string
    {
        return $this->relationLoaded('auditor') ? $this->auditor?->role : null;
    }

    public function rep()
    {
        return $this->belongsTo(User::class, 'rep_id');
    }

    public function auditor()
    {
        return $this->belongsTo(User::class, 'audited_by');
    }

    public function dsrTrip()
    {
        return $this->belongsTo(DsrTrip::class, 'dsr_trip_id');
    }

    public function items()
    {
        return $this->hasMany(DailySettlementItem::class, 'daily_settlement_id');
    }

    public function bankDeposits()
    {
        return $this->hasMany(DsrBankDeposit::class, 'daily_settlement_id');
    }
}
