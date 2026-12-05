<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SalaryPayroll extends Model
{
    use HasFactory;

    protected $table = 'payrolls';

    protected $fillable = [
        'referrer_id',
        'pay_period',
        'basic_salary',
        'bike_allowance',
        'fuel_allowance',
        'earned_commission',
        'additional_additions',
        'total_deductions',
        'net_payable',
        'fuel_advances',
        'advance_recovery',
        'epf_etf_deduction',
        'additional_deductions',
        'adjustments',
        'commission_breakdown',
        'payment_date',
        'payment_status'
    ];

    protected $casts = [
        'adjustments' => 'array',
        'commission_breakdown' => 'array',
        'payment_date' => 'date',
    ];

    public function referrer()
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    public function advanceRecoveries()
    {
        return $this->hasMany(RepAdvanceRecovery::class, 'payroll_id');
    }
}
