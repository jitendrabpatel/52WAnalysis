<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceSingleDevice;
use App\Models\User;
use App\Services\Auth\SingleDeviceSession;
use App\Services\SystemSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class SingleDeviceLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Signing in must not start the live NSE sync during tests.
        $this->mock(SystemSyncService::class)->shouldReceive('needsDailySyncToday')->andReturn(false);
    }

    public function test_signing_in_on_a_second_device_signs_the_first_one_out(): void
    {
        $user = User::factory()->subscribed('PRO')->create(['password' => bcrypt('secret-pass')]);

        $firstDevice = $this->signIn($user);
        $secondDevice = $this->signIn($user);
        $this->assertNotSame($firstDevice, $secondDevice);

        // The first device is signed out on its next click, and told why.
        $this->actingAs($user->fresh())->withCookie(SingleDeviceSession::COOKIE, $firstDevice)
            ->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error', EnforceSingleDevice::MESSAGE);
        $this->assertGuest();

        // The latest device carries on.
        $this->actingAs($user->fresh())->withCookie(SingleDeviceSession::COOKIE, $secondDevice)
            ->get(route('dashboard'))
            ->assertOk();

        // A browser with no device cookie (e.g. one signed in through an old remember-me cookie) is signed out too.
        $this->defaultCookies = [];
        $this->actingAs($user->fresh())->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_admins_may_use_several_devices(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => bcrypt('secret-pass')]);

        $this->signIn($admin);
        $this->assertNull($admin->fresh()->current_device_token);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk();
    }

    public function test_accounts_that_have_not_signed_in_since_the_rule_began_are_left_alone(): void
    {
        $user = User::factory()->subscribed('PRO')->create();

        $this->actingAs($user)->get(route('dashboard'))->assertOk();
    }

    private function signIn(User $user): ?string
    {
        Auth::logout();
        $response = $this->post(route('login.post'), ['email' => $user->email, 'password' => 'secret-pass']);
        $response->assertRedirect();

        return $response->getCookie(SingleDeviceSession::COOKIE)?->getValue();
    }
}
