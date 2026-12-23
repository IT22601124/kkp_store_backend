<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class SalePayment extends Model
{
    use HasFactory;

    protected $table = 'sale_payments';

    protected $fillable = [
        'sale_id',
        'daily_settlement_id',
        'request_key',
        'collected_by',
        'bank_account_id',
        'payment_type',
        'amount',
        'reference_number',
        'payment_date',
        'notes',
        'slip_image',
        'status',
        'ledger_status',
        'posted_at',
        'verified_by',
        'verified_at',
        'rejection_reason',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'payment_date' => 'datetime',
        'posted_at' => 'datetime',
        'verified_at' => 'datetime',
    ];

    protected $appends = [
        'slip_url',
        'bank_slip_url',
    ];

    public function getSlipUrlAttribute(): ?string
    {
        if (!$this->slip_image) {
            return null;
        }

        $trimmed = trim(str_replace('\\', '/', $this->slip_image));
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

    public function getBankSlipUrlAttribute(): ?string
    {
        return $this->getSlipUrlAttribute();
    }

    public function sale()
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function verifiedBy()
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}

