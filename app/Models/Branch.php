<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Branch extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'code',
        'address',
        'total_warehouse_stock_value',
        'opening_cash_in_hand',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_warehouse_stock_value' => 'decimal:2',
            'opening_cash_in_hand' => 'decimal:2',
        ];
    }

    /**
     * Get the stocks associated with the branch.
     */
    public function stocks()
    {
        return $this->hasMany(Stock::class, 'branch_id');
    }

    /**
     * Get the agency bank accounts assigned to the branch.
     */
    public function bankAccounts()
    {
        return $this->hasMany(BankAccount::class, 'branch_id');
    }

    /**
     * Get the branch admin users assigned to the branch.
     */
    public function branchAdmins()
    {
        return $this->belongsToMany(User::class, 'branch_user')
            ->where('users.role', 'BRANCH_ADMIN')
            ->withTimestamps();
    }
}
