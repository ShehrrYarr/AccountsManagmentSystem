<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use Auditable, HasApiTokens, HasFactory, Notifiable;

    protected static function booted(): void
    {
        // Deactivating someone (or taking their AMS role away) signs out every app device they use.
        static::updated(function (User $user) {
            if ($user->wasChanged(['is_active', 'role']) && (! $user->is_active || ! $user->hasAccess())) {
                $user->tokens()->delete();
            }
        });
    }

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'role',
        'department_id',
        'is_active',
        'last_login_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected array $auditExclude = ['last_login_at'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'is_active' => 'boolean',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    public function isAgent(): bool
    {
        return $this->role === UserRole::Agent;
    }

    /** A department's own login: sees only that department's ledger (read only). */
    public function isDepartment(): bool
    {
        return $this->role === UserRole::Department;
    }

    /** Has a role in AMS (a department login also needs its department). */
    public function hasAccess(): bool
    {
        return $this->isAdmin() || $this->isAgent() || ($this->isDepartment() && $this->department_id !== null);
    }

    /** The department a department login belongs to. */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** An agent's own cash in hand and bank accounts. */
    public function agentAccounts(): HasMany
    {
        return $this->hasMany(Account::class, 'agent_id');
    }

    /** Cheques this user entered (received from the govt). */
    public function cheques(): HasMany
    {
        return $this->hasMany(Cheque::class, 'created_by');
    }

    public function initials(): string
    {
        return collect(explode(' ', trim($this->name)))
            ->filter()
            ->take(2)
            ->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))
            ->implode('');
    }
}
