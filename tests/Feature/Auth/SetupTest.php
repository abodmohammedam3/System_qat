<?php

namespace Tests\Feature\Auth;

use App\Models\Role;
use App\Models\Screen;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SetupTest extends TestCase
{
    use RefreshDatabase;

    protected bool $autoAuthenticate = false;

    public function test_empty_users_table_redirects_guest_to_setup(): void
    {
        $this->assertSame(0, User::count());

        $this->get('/dashboard')->assertRedirect(route('setup.show'));
        $this->get('/login')->assertRedirect(route('setup.show'));
        $this->get('/setup')
            ->assertOk()
            ->assertSee('الإعداد الأولي للنظام');
    }

    public function test_setup_validates_input(): void
    {
        $this->post('/setup', [
            'name'                  => '',
            'email'                 => 'not-an-email',
            'password'              => '123',
            'password_confirmation' => '456',
        ])->assertSessionHasErrors(['name', 'email', 'password']);

        $this->assertSame(0, User::count());
    }

    public function test_setup_creates_first_admin_syncs_screens_and_logs_in(): void
    {
        DB::table('role_screen')->delete();
        DB::table('screens')->delete();
        DB::table('roles')->delete();

        $response = $this->post('/setup', [
            'name'                  => 'أحمد المدير',
            'email'                 => 'owner@company.com',
            'password'              => 'StrongPass@2026',
            'password_confirmation' => 'StrongPass@2026',
        ]);

        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();

        $user = User::where('email', 'owner@company.com')->first();
        $this->assertNotNull($user);
        $this->assertSame(User::ROLE_ADMIN, $user->role);
        $this->assertNotNull($user->role_id);
        $this->assertTrue($user->isAdmin());
        $this->assertFalse((bool) $user->must_change_password);

        // التأكد من مزامنة الأدوار والشاشات تلقائياً
        $this->assertGreaterThan(0, Role::count());
        $this->assertCount(count(config('screens', [])), Screen::all());

        // المدير يرى مصفوفة الصلاحيات مباشرة بعد الإعداد
        $this->getJson('/settings/users/roles')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_setup_is_locked_once_a_user_exists(): void
    {
        User::create([
            'name'      => 'Existing Admin',
            'email'     => 'existing@company.com',
            'password'  => 'StrongPass@2026',
            'role'      => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->get('/setup')->assertRedirect(route('login'));

        $this->post('/setup', [
            'name'                  => 'Attacker',
            'email'                 => 'attacker@company.com',
            'password'              => 'StrongPass@2026',
            'password_confirmation' => 'StrongPass@2026',
        ])->assertRedirect(route('login'));

        $this->assertNull(User::where('email', 'attacker@company.com')->first());
    }

    public function test_database_seeder_leaves_users_empty_so_setup_screen_opens(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $this->assertSame(0, User::count());
        $this->assertGreaterThan(0, Role::count());
        $this->assertCount(count(config('screens', [])), Screen::all());

        $this->get('/')->assertRedirect(route('setup.show'));
        $this->get('/login')->assertRedirect(route('setup.show'));
    }
}

