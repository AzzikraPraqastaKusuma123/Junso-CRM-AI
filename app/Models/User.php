<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'role', 'avatar_path', 'avatar_preset', 'is_active', 'last_login_at', 'last_login_ip', 'password_changed_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'role' => UserRole::Administrator->value,
        'is_active' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
        ];
    }

    public function userRole(): UserRole
    {
        return $this->role instanceof UserRole ? $this->role : UserRole::Karyawan;
    }

    public function hasAnyRole(UserRole ...$roles): bool
    {
        $current = $this->userRole();

        foreach ($roles as $role) {
            if ($current === $role) {
                return true;
            }
        }

        return false;
    }

    public function canViewFinancialReports(): bool
    {
        return $this->userRole()->canViewFinancialReports();
    }

    public function resolvedAvatarPreset(): string
    {
        $preset = (string) ($this->avatar_preset ?? '');
        if ($preset !== '') {
            return $preset;
        }

        return match ($this->userRole()) {
            UserRole::Owner => 'owner_female',
            UserRole::Karyawan => 'staff_casual',
            UserRole::Administrator => 'admin_ops',
        };
    }

    public function avatarUrl(): ?string
    {
        if (! is_string($this->avatar_path) || $this->avatar_path === '') {
            return null;
        }

        return route('users.avatar.show', [
            'user' => $this->id,
            'v' => $this->updated_at?->timestamp ?? 1,
        ]);
    }
}
