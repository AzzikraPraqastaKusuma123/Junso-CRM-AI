<?php

namespace Tests;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Pengguna yang dibuat di tes mendapat izin ubah data bawaan (sama dengan
     * migrasi untuk akun lama). Tes izin mengatur ulang izinnya sendiri.
     */
    protected bool $grantLegacyPermissions = true;

    protected function setUp(): void
    {
        parent::setUp();

        User::created(function (User $user): void {
            if ($this->grantLegacyPermissions) {
                $user->syncPermissions(Permission::legacyDefaults($user->userRole()));
            }
        });
    }
}
