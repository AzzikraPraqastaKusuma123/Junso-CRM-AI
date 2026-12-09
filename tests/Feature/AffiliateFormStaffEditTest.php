<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\AffiliateForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AffiliateFormStaffEditTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role, string $email): User
    {
        return User::query()->create([
            'name' => 'User '.$role->value,
            'email' => $email,
            'role' => $role,
            'password' => 'Rahasia1234',
            'is_active' => true,
        ]);
    }

    private function form(): AffiliateForm
    {
        return AffiliateForm::query()->create([
            'slug' => 'affiliate-junso',
            'title' => 'Form Affiliate JUNSO',
            'is_active' => true,
            'fields' => [],
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(string $title): array
    {
        return [
            'title' => $title,
            'slug' => 'affiliate-junso',
            'is_active' => true,
            'require_access_code' => false,
            'fields' => [['key' => 'full_name', 'label' => 'Nama Lengkap', 'type' => 'text', 'required' => true]],
        ];
    }

    public function test_staff_with_permission_can_edit_and_toggle_but_not_delete(): void
    {
        $form = $this->form();
        $staff = $this->user(UserRole::Karyawan, 'staf-form@junso.id');
        $staff->syncPermissions([Permission::AffiliateFormsEdit]);

        $this->actingAs($staff)->get('/affiliates/forms')
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('canManage', true)->where('canDelete', false));

        $this->actingAs($staff)->put("/affiliates/forms/{$form->id}", $this->payload('Form Affiliate Baru'))
            ->assertSessionHasNoErrors();
        $this->assertSame('Form Affiliate Baru', $form->fresh()->title);

        $this->actingAs($staff)->patch("/affiliates/forms/{$form->id}/toggle");
        $this->assertFalse((bool) $form->fresh()->is_active);

        // Hapus formulir tetap khusus Owner & Administrator.
        $this->actingAs($staff)->delete("/affiliates/forms/{$form->id}")->assertForbidden();
        $this->assertNotNull($form->fresh());
    }

    public function test_staff_without_permission_cannot_edit(): void
    {
        $form = $this->form();
        $staff = $this->user(UserRole::Karyawan, 'staf-tanpa-izin@junso.id');

        $this->actingAs($staff)->get('/affiliates/forms')
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('canManage', false));

        $this->actingAs($staff)->put("/affiliates/forms/{$form->id}", $this->payload('Diubah Diam-diam'))
            ->assertSessionHas('access_required', 'affiliate_forms.edit');
        $this->assertSame('Form Affiliate JUNSO', $form->fresh()->title);
    }

    public function test_owner_keeps_editing_without_extra_permission(): void
    {
        $form = $this->form();
        $owner = $this->user(UserRole::Owner, 'owner-form@junso.id');

        $this->actingAs($owner)->put("/affiliates/forms/{$form->id}", $this->payload('Judul Owner'))
            ->assertSessionHasNoErrors();
        $this->assertSame('Judul Owner', $form->fresh()->title);
    }
}
