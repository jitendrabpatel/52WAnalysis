<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TermsConsentTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_every_new_visit_is_asked_to_accept_and_the_acceptance_is_logged(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('id="terms-consent"', false)
            ->assertSee('Terms of use &amp; disclaimer', false)
            ->assertSee('not registered with SEBI');

        $this->post(route('terms.accept'), ['return' => '/pricing'])->assertSessionHasErrors('agree');
        $this->assertSame(0, DB::table('consent_logs')->count());

        $this->withHeader('User-Agent', 'TestBrowser/1.0')
            ->post(route('terms.accept'), ['agree' => '1', 'return' => '/pricing'])
            ->assertRedirect('/pricing');

        $log = DB::table('consent_logs')->first();
        $this->assertSame([null, config('terms.version'), 'accepted', 'TestBrowser/1.0'], [$log->user_id, $log->terms_version, $log->decision, $log->user_agent]);
        $this->assertNotNull($log->ip_address);

        $this->get('/')->assertOk()->assertDontSee('id="terms-consent"', false);
    }

    public function test_signing_in_asks_again_and_logs_the_user(): void
    {
        $this->post(route('terms.accept'), ['agree' => '1']);
        $user = User::factory()->subscribed('PRO')->create();

        $this->actingAs($user)->get(route('profile'))->assertOk()->assertSee('id="terms-consent"', false);
        $this->actingAs($user)->post(route('terms.accept'), ['agree' => '1', 'return' => '/profile'])->assertRedirect('/profile');

        $this->assertSame(1, DB::table('consent_logs')->where('user_id', $user->id)->where('decision', 'accepted')->count());
        $this->actingAs($user)->get(route('profile'))->assertOk()->assertDontSee('id="terms-consent"', false);
    }

    public function test_declining_is_logged_and_signs_the_user_out(): void
    {
        $user = User::factory()->subscribed('PRO')->create();

        $this->actingAs($user)->post(route('terms.decline'))->assertRedirect(route('home'));

        $this->assertGuest();
        $this->assertSame('declined', DB::table('consent_logs')->where('user_id', $user->id)->value('decision'));
        $this->get('/')->assertSee('id="terms-consent"', false)->assertSee('You need to accept the terms');
    }

    public function test_new_terms_are_asked_again_and_the_return_address_stays_on_this_site(): void
    {
        $this->post(route('terms.accept'), ['agree' => '1', 'return' => 'https://evil.example.com/phish'])->assertRedirect(route('home'));
        $this->post(route('terms.accept'), ['agree' => '1', 'return' => '//evil.example.com'])->assertRedirect(route('home'));
        $this->get('/')->assertDontSee('id="terms-consent"', false);

        config(['terms.version' => '2099-01-01']);
        $this->get('/')->assertSee('id="terms-consent"', false)->assertSee('Version 2099-01-01');
    }

    public function test_every_page_shows_the_disclaimer_and_the_full_terms_are_public(): void
    {
        $this->get('/')->assertSee('not a SEBI-registered Investment Adviser or Research Analyst')->assertDontSee('NSE India Real-Time');

        $this->get(route('terms.show'))
            ->assertOk()
            ->assertSee('Limitation of liability')
            ->assertSee('AI-generated and automated content')
            ->assertDontSee('id="terms-consent"', false);
    }
}
