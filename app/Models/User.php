<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Support\Facades\Storage;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public const PORTAL_SECTIONS = [
        'dashboard',
        'notifications',
        'branches',
        'referrers',
        'items',
        'stock-transfers',
        'dsr-audit',
        'cash-sheet',
        'grn',
        'routes',
        'shops-routes',
        'cash-bank',
        'expenses',
        'targets',
        'payroll',
        'reports',
        'activity-logs',
        'settings',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'secondary_phone',
        'password',
        'role',
        'branch_id',
        'permissions',
        'status',
        'fcm_token',
        'avatar_path',
    ];

    protected $appends = ['avatar_url', 'branch_ids'];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'branch_id' => 'integer',
            'permissions' => 'array',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function isBranchAdmin(): bool
    {
        return $this->role === 'BRANCH_ADMIN';
    }

    public function isGlobalAdmin(): bool
    {
        return in_array($this->role, ['AGENT', 'SYSTEM_ADMIN'], true);
    }

    /** Check whether a BRANCH_ADMIN can access at least one of the given portal sections. */
    public function hasSectionPermission(string|array $sections): bool
    {
        if (!$this->isBranchAdmin()) {
            return $this->isGlobalAdmin();
        }

        if ($this->permissions === null) {
            return true;
        }

        $required = (array) $sections;
        return count(array_intersect($required, $this->permissions)) > 0;
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function branches()
    {
        return $this->belongsToMany(Branch::class, 'branch_user')->withTimestamps()->orderBy('branches.id');
    }

    /** @return list<int> */
    public function assignedBranchIds(): array
    {
        if (!$this->isBranchAdmin()) {
            return $this->branch_id ? [(int) $this->branch_id] : [];
        }

        $ids = $this->relationLoaded('branches')
            ? $this->branches->pluck('id')->all()
            : $this->branches()->pluck('branches.id')->all();

        $normalized = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            fn (int $id): bool => $id > 0
        )));

        if ($normalized === [] && $this->branch_id) {
            return [(int) $this->branch_id];
        }

        return $normalized;
    }

    /** @param array<int, int|string> $branchIds */
    public function syncBranches(array $branchIds): void
    {
        $normalized = array_values(array_unique(array_filter(
            array_map('intval', $branchIds),
            fn (int $id): bool => $id > 0
        )));

        $this->branch_id = $normalized[0] ?? null;
        $this->save();
        $this->branches()->sync($normalized);
        $this->unsetRelation('branches');
        $this->unsetRelation('branch');
    }

    /** @return list<int> */
    public function getBranchIdsAttribute(): array
    {
        return $this->assignedBranchIds();
    }

    public function getAvatarUrlAttribute(): ?string
    {
        return $this->avatar_path
            ? Storage::disk('public')->url($this->avatar_path)
            : null;
    }

    /**
     * Get the DSR profile associated with the user.
     */
    public function dsrProfile()
    {
        return $this->hasOne(DsrProfile::class);
    }

    /**
     * Get the sales associated with the rep/user.
     */
    public function sales()
    {
        return $this->hasMany(Sale::class, 'rep_id');
    }

    /**
     * Get the bank accounts associated with the user/agent.
     */
    public function bankAccounts()
    {
        return $this->hasMany(BankAccount::class, 'user_id');
    }
}
