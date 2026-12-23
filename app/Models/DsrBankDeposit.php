<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class DsrBankDeposit extends Model
{
    use HasFactory;

    protected $table = 'dsr_bank_deposits';

    protected $fillable = [
        'bank_account_id',
        'branch_id',
        'request_key',
        'verified_by',
        'verified_at',
        'rep_id',
        'dsr_trip_id',
        'daily_settlement_id',
        'deposit_date',
        'amount',
        'slip_reference',
        'deposit_slip_image',
        'status',
        'ledger_status',
        'posted_at',
        'notes',
    ];

    protected $casts = [
        'verified_at' => 'datetime',
        'posted_at' => 'datetime',
        'deposit_date' => 'date',
        'amount' => 'decimal:2',
    ];

    protected $appends = [
        'deposit_slip_url',
        'slip_url',
    ];

    public function getDepositSlipUrlAttribute(): ?string
    {
        if (!$this->deposit_slip_image) {
            return null;
        }

        $trimmed = trim(str_replace('\\', '/', $this->deposit_slip_image));
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^data:image\//i', $trimmed)) {
            return $trimmed;
        }

        if (preg_match_all('/(https?)(?::\/\/|\/\/|:\/(?!\/))(?=[a-z0-9.-]+)/i', $trimmed, $matches, PREG_OFFSET_CAPTURE) && !empty($matches[0])) {
            $lastFull = end($matches[0]);
            $lastScheme = end($matches[1]);
            $rest = substr($trimmed, (int) $lastFull[1] + strlen($lastFull[0]));
            return strtolower($lastScheme[0]) . '://' . $rest;
        }

        $path = ltrim($trimmed, '/');
        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }

        return Storage::disk('public')->url($path);
    }

    public function getSlipUrlAttribute(): ?string
    {
        return $this->getDepositSlipUrlAttribute();
    }


    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function rep()
    {
        return $this->belongsTo(User::class, 'rep_id');
    }

    public function dsrTrip()
    {
        return $this->belongsTo(DsrTrip::class, 'dsr_trip_id');
    }

    public function dailySettlement()
    {
        return $this->belongsTo(DailySettlement::class, 'daily_settlement_id');
    }
}
