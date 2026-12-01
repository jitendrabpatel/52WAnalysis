<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class AppShellTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_sees_the_responsive_shell_without_private_modules(): void
    {
        $response = $this->get(route('risk-calculator.index'));

        $response->assertOk()
            ->assertSee('id="app-sidebar"', false)
            ->assertSee('id="mobile-nav-drawer"', false)
            ->assertSee('data-global-search-input', false)
            ->assertSee('aria-keyshortcuts="Control+K Meta+K"', false)
            ->assertSee('action="'.route('search').'"', false)
            ->assertSee('aria-label="Quick navigation"', false)
            ->assertSee('Risk Calculator')
            ->assertDontSee(route('watchlists.index'), false)
            ->assertDontSee(route('admin.dashboard'), false);
    }

    public function test_authenticated_user_sees_watchlists_as_an_independent_active_module(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('watchlists.index'));

        $response->assertOk()
            ->assertSee(route('watchlists.index'), false)
            ->assertSee('aria-current="page"', false)
            ->assertDontSee(route('admin.dashboard'), false);
    }

    public function test_admin_sees_the_admin_module_in_navigation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($admin)->get(route('risk-calculator.index'));

        $response->assertOk()
            ->assertSee(route('admin.dashboard'), false)
            ->assertSee('Admin Panel');
    }
}
