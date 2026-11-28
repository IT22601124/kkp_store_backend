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
        'status',
        'fcm_token',
        'avatar_path',
    ];

    protected $appends = ['avatar_url'];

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

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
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
