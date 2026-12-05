<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RepAdvance extends Model
{
    use HasFactory;

    protected $fillable = [
        'referrer_id',
        'branch_id',
        'advance_date',
        'amount',
        'recovered_amount',
        'status',
        'description',
        'issued_by',
    ];

    protected $appends = ['remaining_amount'];

    protected function casts(): array
    {
        return [
            'advance_date' => 'date',
            'amount' => 'decimal:2',
            'recovered_amount' => 'decimal:2',
        ];
    }

    public function getRemainingAmountAttribute(): float
    {
        return round(max(0, (float) $this->amount - (float) $this->recovered_amount), 2);
    }

    public function referrer()
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function issuer()
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function recoveries()
    {
        return $this->hasMany(RepAdvanceRecovery::class, 'rep_advance_id');
    }
}
