<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class DisplaySettingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const CHOICES = [
        'theme' => 'dark',
        'text_size' => 'large',
        'font' => 'readable',
        'weight' => 'bold',
        'contrast' => 'high',
        'density' => 'compact',
        'phone_tables' => 'scroll',
        'motion' => 'reduced',
    ];

    public function test_new_users_get_the_light_defaults(): void
    {
        $this->assertSame([
            'theme' => 'light',
            'text_size' => 'auto',
            'font' => 'default',
            'weight' => 'normal',
            'contrast' => 'standard',
            'density' => 'comfortable',
            'phone_tables' => 'cards',
            'motion' => 'full',
        ], User::factory()->create()->displaySettings());
    }

    public function test_settings_are_saved_on_the_account_and_applied_to_every_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('settings.display'))
            ->assertOk()
            ->assertSee('Text size')
            ->assertSee('Extra readable')
            ->assertSee('Tables on phones');

        $this->actingAs($user)->put(route('settings.display.update'), self::CHOICES)
            ->assertRedirect(route('settings.display'))
            ->assertSessionHas('status');

        $this->assertSame(self::CHOICES, $user->fresh()->displaySettings());
        $this->actingAs($user->fresh())->get(route('profile'))
            ->assertOk()
            ->assertSee('"text_size":"large"', false)
            ->assertSee('"phone_tables":"scroll"', false)
            ->assertSee(route('settings.display'));
    }

    public function test_unknown_choices_are_rejected_and_reset_restores_the_defaults(): void
    {
        $user = User::factory()->create(['display_preferences' => self::CHOICES]);

        $this->actingAs($user)->put(route('settings.display.update'), ['text_size' => 'gigantic'] + self::CHOICES)
            ->assertSessionHasErrors('text_size');
        $this->assertSame('large', $user->fresh()->displaySettings()['text_size']);

        $this->actingAs($user)->put(route('settings.display.update'), ['reset' => 1])->assertRedirect(route('settings.display'));
        $this->assertNull($user->fresh()->display_preferences);
        $this->assertSame('light', $user->fresh()->displaySettings()['theme']);
    }

    public function test_the_header_toggle_saves_the_theme_and_keeps_other_settings(): void
    {
        $user = User::factory()->create(['display_preferences' => ['text_size' => 'xlarge']]);

        $this->actingAs($user)->postJson(route('settings.display.theme'), ['theme' => 'dark'])
            ->assertOk()
            ->assertJsonPath('data.theme', 'dark');

        $settings = $user->fresh()->displaySettings();
        $this->assertSame(['dark', 'xlarge'], [$settings['theme'], $settings['text_size']]);
        $this->actingAs($user)->postJson(route('settings.display.theme'), ['theme' => 'neon'])->assertUnprocessable();
    }

    public function test_guests_cannot_reach_account_settings_but_pages_still_default_to_light(): void
    {
        $this->get(route('settings.display'))->assertRedirect(route('login'));
        $this->postJson(route('settings.display.theme'), ['theme' => 'dark'])->assertUnauthorized();

        $this->get('/')->assertOk()->assertSee('const saved = null;', false);
    }
}
