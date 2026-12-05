<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RepAdvanceRecovery extends Model
{
    use HasFactory;

    protected $fillable = [
        'rep_advance_id',
        'payroll_id',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    public function advance()
    {
        return $this->belongsTo(RepAdvance::class, 'rep_advance_id');
    }

    public function payroll()
    {
        return $this->belongsTo(SalaryPayroll::class, 'payroll_id');
    }
}
