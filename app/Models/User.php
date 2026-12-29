<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\Permission;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;

#[Fillable(['name', 'email', 'password', 'role', 'avatar_path', 'avatar_preset', 'is_active', 'last_login_at', 'last_login_ip', 'password_changed_at', 'activity_seen_id'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    use RecordsHistory;

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'role' => UserRole::Karyawan->value,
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
            'guide_welcome_at' => 'datetime',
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

    public function permissions(): HasMany
    {
        return $this->hasMany(UserPermission::class);
    }

    /** @var list<string>|null */
    private ?array $permissionCache = null;

    /**
     * Izin ubah data yang aktif. Izin yang tidak cocok dengan peran saat ini
     * (mis. setelah peran diganti) diabaikan.
     *
     * @return list<Permission>
     */
    public function grantedPermissions(): array
    {
        $this->permissionCache ??= $this->exists
            ? $this->permissions()->pluck('permission')->all()
            : [];

        return array_values(array_filter(
            array_map(fn (string $p): ?Permission => Permission::tryFrom($p), $this->permissionCache),
            fn (?Permission $p): bool => $p !== null && $p->eligibleFor($this->userRole()),
        ));
    }

    public function hasPermission(Permission $permission): bool
    {
        return in_array($permission, $this->grantedPermissions(), true);
    }

    /** @param  list<Permission>  $permissions */
    public function syncPermissions(array $permissions, ?User $grantedBy = null): void
    {
        $keep = array_map(fn (Permission $p): string => $p->value, array_filter(
            $permissions,
            fn (Permission $p): bool => $p->eligibleFor($this->userRole()),
        ));

        $this->permissions()->whereNotIn('permission', $keep)->delete();
        foreach ($keep as $value) {
            $this->permissions()->firstOrCreate(['permission' => $value], ['granted_by' => $grantedBy?->id]);
        }
        $this->permissionCache = null;
    }

    public function grantPermission(Permission $permission, ?User $grantedBy = null): void
    {
        if ($permission->eligibleFor($this->userRole())) {
            $this->permissions()->firstOrCreate(['permission' => $permission->value], ['granted_by' => $grantedBy?->id]);
            $this->permissionCache = null;
        }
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

        if (! Storage::disk('local')->exists($this->avatar_path)) {
            return null;
        }

        return route('users.avatar.show', [
            'user' => $this->id,
            'v' => $this->updated_at?->timestamp ?? 1,
        ]);
    }
}
