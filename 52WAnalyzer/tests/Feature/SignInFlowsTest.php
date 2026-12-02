<?php

namespace Tests\Feature;

use App\Mail\OtpCodeMail;
use App\Models\LoginCode;
use App\Models\User;
use App\Services\Auth\AccountService;
use App\Services\Auth\Phone;
use App\Services\Auth\SingleDeviceSession;
use App\Services\Sms\SmsGateway;
use App\Services\SystemSyncService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

class SignInFlowsTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @var list<array{0: string, 1: string}> */
    private array $texts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(SystemSyncService::class)->shouldReceive('needsDailySyncToday')->andReturn(false);
        $this->texts = [];
        $this->app->instance(SmsGateway::class, new class($this->texts) implements SmsGateway
        {
            public function __construct(private array &$texts) {}

            public function send(string $phone, string $message): void
            {
                $this->texts[] = [$phone, $message];
            }
        });
    }

    private function codeFrom(string $text): string
    {
        preg_match('/\b(\d{6})\b/', $text, $match);

        return $match[1] ?? '';
    }

    private function lastSmsCode(): string
    {
        return $this->codeFrom(end($this->texts)[1] ?? '');
    }

    private function member(array $attributes = []): User
    {
        return User::factory()->subscribed('PRO')->create(array_merge(['password' => 'secret-pass', 'email' => 'asha@example.test'], $attributes));
    }

    // ---- phone numbers --------------------------------------------------------------------

    public function test_mobile_numbers_are_normalised_to_e164(): void
    {
        $this->assertSame('+919876543210', Phone::normalize('98765 43210'));
        $this->assertSame('+919876543210', Phone::normalize('09876543210'));
        $this->assertSame('+919876543210', Phone::normalize('+91-98765-43210'));
        $this->assertSame('+14155550123', Phone::normalize('+1 415 555 0123'));
        $this->assertNull(Phone::normalize('12345'));
        $this->assertNull(Phone::normalize('not a number'));
    }

    // ---- password -------------------------------------------------------------------------

    public function test_password_sign_in_works_and_is_recorded(): void
    {
        $user = $this->member();

        $this->post(route('login.post'), ['email' => 'asha@example.test', 'password' => 'secret-pass'])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('login_events', ['user_id' => $user->id, 'method' => 'password', 'successful' => true]);
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_repeated_wrong_passwords_are_slowed_down(): void
    {
        $this->member();
        RateLimiter::clear('asha@example.test|127.0.0.1');

        foreach (range(1, 5) as $ignored) {
            $this->post(route('login.post'), ['email' => 'asha@example.test', 'password' => 'wrong'])->assertSessionHasErrors('email');
        }
        $this->post(route('login.post'), ['email' => 'asha@example.test', 'password' => 'secret-pass'])->assertSessionHasErrors('email');
        $this->assertStringContainsString('Too many sign-in attempts', session('errors')->first('email'));
        $this->assertGuest();
    }

    // ---- email code -----------------------------------------------------------------------

    public function test_email_code_signs_in_once_and_cannot_be_replayed(): void
    {
        Mail::fake();
        $user = $this->member();

        $this->post(route('login.code.send'), ['channel' => 'email', 'destination' => 'ASHA@example.test'])->assertRedirect(route('login.code'));

        $code = '';
        Mail::assertSent(OtpCodeMail::class, function (OtpCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return $mail->hasTo('asha@example.test');
        });

        $this->post(route('login.code.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();

        $this->post(route('login.code.verify'), ['code' => $code])->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('login_events', ['user_id' => $user->id, 'method' => 'email_code']);

        auth()->logout();
        $this->withSession(['login_code' => ['channel' => 'email', 'destination' => 'asha@example.test']])
            ->post(route('login.code.verify'), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_asking_for_a_code_does_not_reveal_whether_an_account_exists(): void
    {
        Mail::fake();
        $this->member();

        $known = $this->post(route('login.code.send'), ['channel' => 'email', 'destination' => 'asha@example.test']);
        $unknown = $this->post(route('login.code.send'), ['channel' => 'email', 'destination' => 'nobody@example.test']);

        $this->assertSame($known->getSession()->get('success'), $unknown->getSession()->get('success'));
        $this->assertSame($known->headers->get('Location'), $unknown->headers->get('Location'));
        Mail::assertSentCount(1);
    }

    public function test_a_code_is_burned_after_too_many_wrong_guesses(): void
    {
        Mail::fake();
        $this->member();
        $code = '';
        $this->post(route('login.code.send'), ['channel' => 'email', 'destination' => 'asha@example.test']);
        Mail::assertSent(OtpCodeMail::class, function (OtpCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        foreach (range(1, 5) as $ignored) {
            $this->post(route('login.code.verify'), ['code' => $code === '111111' ? '222222' : '111111'])->assertSessionHasErrors('code');
        }
        $this->post(route('login.code.verify'), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_codes_are_stored_hashed_and_new_requests_are_paced(): void
    {
        Mail::fake();
        $this->member();

        $this->post(route('login.code.send'), ['channel' => 'email', 'destination' => 'asha@example.test']);
        $this->post(route('login.code.send'), ['channel' => 'email', 'destination' => 'asha@example.test'])->assertSessionHas('warning');

        $this->assertSame(1, LoginCode::query()->count());
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', LoginCode::query()->value('code_hash'));
        Mail::assertSentCount(1);
    }

    // ---- SMS code -------------------------------------------------------------------------

    public function test_sms_code_signs_in_only_numbers_that_were_verified(): void
    {
        $verified = $this->member(['phone' => '+919876543210', 'phone_verified_at' => now()]);
        $unverified = User::factory()->subscribed('PRO')->create(['email' => 'ravi@example.test', 'phone' => '+919000000001', 'phone_verified_at' => null]);

        $this->post(route('login.code.send'), ['channel' => 'sms', 'destination' => '9000000001'])->assertRedirect(route('login.code'));
        $this->assertSame([], $this->texts, 'An unverified number never receives a sign-in code.');

        $this->post(route('login.code.send'), ['channel' => 'sms', 'destination' => '98765 43210'])->assertRedirect(route('login.code'));
        $this->assertSame('+919876543210', $this->texts[0][0]);

        $this->post(route('login.code.verify'), ['code' => $this->lastSmsCode()])->assertRedirect();
        $this->assertAuthenticatedAs($verified);
        $this->assertDatabaseHas('login_events', ['user_id' => $verified->id, 'method' => 'sms_code']);
        $this->assertNotSame($unverified->id, auth()->id());
    }

    // ---- registration ---------------------------------------------------------------------

    private function startRegistration(array $overrides = []): void
    {
        Mail::fake();
        $this->post(route('register.post'), $overrides + ['method' => 'email', 'name' => 'Meera Shah', 'email' => 'Meera@Example.test', 'phone' => '98111 22233'])->assertRedirect(route('register.verify'));
    }

    private function sentEmailCode(): string
    {
        $code = '';
        Mail::assertSent(OtpCodeMail::class, function (OtpCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        return $code;
    }

    public function test_the_sign_up_page_offers_three_ways_and_the_sms_one_waits_for_an_sms_service(): void
    {
        $this->get(route('register'))->assertOk()
            ->assertSeeText('How do you want to sign in?')
            ->assertSeeText('Email code')->assertSeeText('Password')->assertSeeText('SMS code')
            ->assertSee('SMS codes are coming soon')
            ->assertSeeText('Mobile number')->assertSeeText('optional');

        config(['sms.available' => true]);
        $this->get(route('register'))->assertOk()->assertDontSee('SMS codes are coming soon');
    }

    public function test_email_code_sign_up_creates_the_account_when_the_code_is_entered(): void
    {
        $this->startRegistration();
        $this->assertSame([], $this->texts, 'No SMS is sent for an email sign-up.');
        $this->assertDatabaseCount('users', 0);
        $this->get(route('register.verify'))->assertOk()->assertSeeText('Check your email')->assertSee('meera@example.test');

        $this->post(route('register.verify.post'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertDatabaseCount('users', 0);
        $this->assertGuest();

        $this->post(route('register.verify.post'), ['code' => $this->sentEmailCode()])->assertRedirect(route('dashboard'));

        $user = User::query()->where('email', 'meera@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->isTrialActive());
        // The mobile number was kept but never verified.
        $this->assertSame(['+919811122233', null], [$user->phone, $user->phone_verified_at]);
    }

    public function test_the_mobile_number_is_optional_and_checked_when_given(): void
    {
        $this->startRegistration(['phone' => '']);
        $this->post(route('register.verify.post'), ['code' => $this->sentEmailCode()])->assertRedirect(route('dashboard'));
        $this->assertNull(User::query()->where('email', 'meera@example.test')->value('phone'));
        auth()->logout();

        $this->post(route('register.post'), ['method' => 'email', 'name' => 'Bad Phone', 'email' => 'bad@example.test', 'phone' => '12'])
            ->assertSessionHasErrors('phone');
    }

    public function test_a_mobile_number_can_only_start_one_trial(): void
    {
        $this->member(['phone' => '+919811122233', 'trial_ends_at' => now()->addDays(3)]);

        $this->post(route('register.post'), ['method' => 'email', 'name' => 'Copycat', 'email' => 'copy@example.test', 'phone' => '98111 22233'])
            ->assertSessionHasErrors('phone');
        $this->assertDatabaseMissing('users', ['email' => 'copy@example.test']);
    }

    public function test_password_sign_up_creates_the_account_at_once_and_the_email_code_starts_the_trial(): void
    {
        Mail::fake();
        // A guest who clicked a plan is sent to sign up and should land on checkout afterwards.
        $this->get(route('pricing.checkout', ['tier' => 'PRO']))->assertRedirect(route('register'));

        $signUp = $this->post(route('register.post'), ['method' => 'password', 'name' => 'Ravi Nair', 'email' => 'ravi@example.test', 'password' => 'long-enough-pass', 'password_confirmation' => 'long-enough-pass'])
            ->assertRedirect(route('email.verify'));
        // Like a browser, keep the device cookie the sign-up set (one device per subscriber).
        $this->withCookie(SingleDeviceSession::COOKIE, (string) $signUp->getCookie(SingleDeviceSession::COOKIE)?->getValue());

        $user = User::query()->where('email', 'ravi@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->email_verified_at);
        $this->assertFalse($user->isTrialActive(), 'The trial waits for the email check.');
        $code = $this->sentEmailCode();

        $this->get(route('email.verify'))->assertOk()->assertSeeText('Confirm your email')->assertSee(route('pricing.checkout', ['tier' => 'PRO']), false);
        $this->post(route('email.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertFalse($user->fresh()->isTrialActive());

        $this->post(route('email.confirm'), ['code' => $code])->assertRedirect(route('pricing.checkout', ['tier' => 'PRO']));
        $user->refresh();
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->isTrialActive());

        // The same password works for signing in later.
        auth()->logout();
        $this->defaultCookies = [];
        $this->post(route('login.post'), ['email' => 'ravi@example.test', 'password' => 'long-enough-pass'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_an_unconfirmed_password_account_keeps_working_and_is_reminded(): void
    {
        $user = app(AccountService::class)->register(['name' => 'Ravi', 'email' => 'ravi@example.test', 'password' => 'long-enough-pass']);
        $this->assertFalse($user->isTrialActive());

        $this->actingAs($user)->get(route('profile'))->assertOk()->assertSeeText('Confirm your email address to start your 7-day free trial')->assertSee(route('email.verify'), false);
        $this->actingAs($user)->get(route('email.verify'))->assertOk()->assertDontSeeText('Confirm your email address to start');

        $this->actingAs(User::factory()->create(['role' => 'admin', 'email_verified_at' => null]))->get(route('profile'))->assertDontSeeText('Confirm your email address');
    }

    public function test_password_sign_up_needs_a_matching_password_and_a_new_email(): void
    {
        $this->post(route('register.post'), ['method' => 'password', 'name' => 'Short', 'email' => 'short@example.test', 'password' => 'abc', 'password_confirmation' => 'abc'])
            ->assertSessionHasErrors('password');
        $this->post(route('register.post'), ['method' => 'password', 'name' => 'Mismatch', 'email' => 'mismatch@example.test', 'password' => 'long-enough-pass', 'password_confirmation' => 'different-pass'])
            ->assertSessionHasErrors('password');
        $this->member(['email' => 'taken@example.test']);
        $this->post(route('register.post'), ['method' => 'email', 'name' => 'Taken', 'email' => 'taken@example.test'])
            ->assertSessionHasErrors(['email' => 'An account with this email already exists. Try signing in instead.']);
        $this->assertDatabaseMissing('users', ['email' => 'short@example.test']);
    }

    public function test_sms_code_sign_up_appears_only_when_sms_works_and_needs_the_mobile_number(): void
    {
        // Not available yet: refused.
        $this->post(route('register.post'), ['method' => 'sms', 'name' => 'Sana', 'email' => 'sana@example.test', 'phone' => '98000 11122'])->assertSessionHasErrors('method');

        config(['sms.available' => true]);
        $this->post(route('register.post'), ['method' => 'sms', 'name' => 'Sana', 'email' => 'sana@example.test', 'phone' => ''])->assertSessionHasErrors('phone');

        Mail::fake();
        $this->post(route('register.post'), ['method' => 'sms', 'name' => 'Sana', 'email' => 'sana@example.test', 'phone' => '98000 11122'])->assertRedirect(route('register.verify'));
        Mail::assertNothingSent();
        $this->get(route('register.verify'))->assertOk()->assertSeeText('Check your phone');

        $this->post(route('register.verify.post'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post(route('register.verify.post'), ['code' => $this->lastSmsCode()])->assertRedirect(route('dashboard'));

        $user = User::query()->where('email', 'sana@example.test')->firstOrFail();
        $this->assertNotNull($user->phone_verified_at);
        $this->assertNull($user->email_verified_at);
        $this->assertTrue($user->isTrialActive());
    }

    public function test_a_new_code_can_be_requested_and_the_sign_up_session_expires(): void
    {
        $this->startRegistration();
        $this->post(route('register.resend'))->assertRedirect(route('register.verify'))->assertSessionHas('warning');

        $this->travel(31)->minutes();
        $this->get(route('register.verify'))->assertRedirect(route('register'));
        $this->post(route('register.verify.post'), ['code' => '123456'])->assertRedirect(route('register'));
    }

    // ---- Google ---------------------------------------------------------------------------

    private function googleUser(string $email = 'gita@example.test', bool $verified = true): void
    {
        config(['services.google.client_id' => 'id', 'services.google.client_secret' => 'secret']);
        Socialite::fake('google', SocialiteUser::fake([
            'id' => 'g-123', 'name' => 'Gita Rao', 'email' => $email, 'user' => ['email_verified' => $verified],
        ]));
    }

    public function test_google_creates_an_account_and_starts_the_trial_at_once(): void
    {
        $this->googleUser();

        $this->get(route('auth.google.callback'))->assertRedirect(route('dashboard'));

        $user = User::query()->where('email', 'gita@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('g-123', $user->google_id);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->isTrialActive(), 'Google has verified the email, so the trial starts now.');
    }

    public function test_google_links_to_an_existing_account_with_the_same_verified_email(): void
    {
        $user = $this->member(['email' => 'gita@example.test']);
        $this->googleUser();

        $this->get(route('auth.google.callback'))->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertSame('g-123', $user->fresh()->google_id);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_google_is_refused_when_it_has_not_confirmed_the_email(): void
    {
        $this->googleUser(verified: false);

        $this->get(route('auth.google.callback'))->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_the_google_button_only_shows_once_google_is_configured(): void
    {
        config(['services.google.client_id' => null, 'services.google.client_secret' => null]);
        $this->get(route('login'))->assertOk()->assertDontSee('Continue with Google');

        config(['services.google.client_id' => 'id', 'services.google.client_secret' => 'secret']);
        $this->get(route('login'))->assertOk()->assertSee('Continue with Google');
    }

    // ---- mobile verification --------------------------------------------------------------

    public function test_verifying_a_mobile_starts_the_trial_for_an_account_that_has_not_confirmed_anything(): void
    {
        // An account that has not proved any contact yet: verifying the mobile starts its trial.
        $user = app(AccountService::class)->register(['name' => 'Gita', 'email' => 'gita@example.test']);
        $this->assertFalse($user->isTrialActive());
        $this->actingAs($user);

        $this->post(route('phone.send'), ['phone' => '98000 11122'])->assertSessionHas('success');
        $this->post(route('phone.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post(route('phone.confirm'), ['code' => $this->lastSmsCode()])->assertRedirect(route('dashboard'));

        $user->refresh();
        $this->assertSame('+919800011122', $user->phone);
        $this->assertTrue($user->isTrialActive());
    }

    public function test_a_number_verified_on_another_account_cannot_be_claimed(): void
    {
        $this->member(['phone' => '+919800011122', 'phone_verified_at' => now()]);
        $user = app(AccountService::class)->register(['name' => 'Gita', 'email' => 'gita@example.test'], emailVerified: true, phoneVerified: false);

        $this->actingAs($user)->post(route('phone.send'), ['phone' => '9800011122'])->assertSessionHasErrors('phone');
        $this->assertSame([], $this->texts);
    }

    // ---- password reset -------------------------------------------------------------------

    public function test_password_reset_by_email_link(): void
    {
        Notification::fake();
        $user = $this->member();

        $this->post(route('password.email'), ['email' => 'asha@example.test'])->assertSessionHas('success');
        $this->post(route('password.email'), ['email' => 'nobody@example.test'])->assertSessionHas('success');

        $token = '';
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });
        Notification::assertCount(1);

        $this->post(route('password.update'), ['token' => $token, 'email' => 'asha@example.test', 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'])
            ->assertRedirect(route('login'));
        $this->post(route('login.post'), ['email' => 'asha@example.test', 'password' => 'brand-new-pass'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_bad_reset_link_is_refused(): void
    {
        $this->member();

        $this->post(route('password.update'), ['token' => 'nope', 'email' => 'asha@example.test', 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'])
            ->assertSessionHasErrors('email');
    }

    // ---- passkeys and screens -------------------------------------------------------------

    public function test_passkey_sign_in_offers_options_to_guests_and_management_needs_a_session(): void
    {
        $this->getJson('/passkeys/login/options')->assertOk()->assertJsonStructure(['options']);
        $this->getJson('/user/passkeys/options')->assertUnauthorized();
        $this->postJson('/user/passkeys', ['name' => 'x'])->assertUnauthorized();
    }

    public function test_the_security_section_lists_passkeys_and_recent_sign_ins(): void
    {
        $user = $this->member(['phone' => '+919876543210', 'phone_verified_at' => now()]);
        $signIn = $this->post(route('login.post'), ['email' => 'asha@example.test', 'password' => 'secret-pass']);

        // Like a browser, send back the device cookie the sign-in set (one device per subscriber).
        $this->withCookie(SingleDeviceSession::COOKIE, (string) $signIn->getCookie(SingleDeviceSession::COOKIE)?->getValue())
            ->get(route('profile'))
            ->assertOk()
            ->assertSee('Sign-in &amp; security', false)
            ->assertSee('Add this device')
            ->assertSee('Recent sign-ins')
            ->assertSee('Password');
        $this->assertSame($user->id, auth()->id());
    }

    public function test_demo_logins_with_a_published_password_are_never_shown_by_default(): void
    {
        $this->get(route('login'))->assertOk()->assertDontSee('admin@123')->assertDontSee('admin@algodhara.com');
    }
}
