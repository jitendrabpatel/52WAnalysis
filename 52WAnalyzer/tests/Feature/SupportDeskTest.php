<?php

namespace Tests\Feature;

use App\Mail\SupportTicketMail;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\SupportDesk;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SupportDeskTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const REQUEST = [
        'name' => 'Asha Patel',
        'email' => 'Asha@Example.com',
        'phone' => '98765 43210',
        'category' => 'data_error',
        'subject' => 'Wrong P/E shown for ACME',
        'message' => 'The research report shows a P/E of 140 but the exchange shows 40.',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_anyone_can_send_a_request_and_gets_a_reference_and_confirmation(): void
    {
        app(SupportDesk::class)->setNotificationEmails(['support@investingiq.test']);

        $response = $this->post(route('contact.store'), self::REQUEST);

        $ticket = SupportTicket::sole();
        $this->assertMatchesRegularExpression('/^IQ-\d{4}-000001$/', $ticket->reference);
        $this->assertSame(['asha@example.com', '+919876543210', 'high', 'open'], [$ticket->email, $ticket->phone, $ticket->priority, $ticket->status]);
        $this->assertSame(self::REQUEST['message'], $ticket->messages()->value('body'));
        $response->assertRedirect(route('contact.show', $ticket));

        Mail::assertSent(SupportTicketMail::class, fn (SupportTicketMail $mail) => $mail->hasTo('asha@example.com') && $mail->kind === 'received');
        Mail::assertSent(SupportTicketMail::class, fn (SupportTicketMail $mail) => $mail->hasTo('support@investingiq.test') && $mail->kind === 'alert');

        $this->get(route('contact.show', $ticket))
            ->assertOk()
            ->assertSee($ticket->reference)
            ->assertSee('Open')
            ->assertSee('The research report shows a P/E of 140');
    }

    public function test_email_and_a_valid_mobile_are_required_and_bots_are_ignored(): void
    {
        $this->post(route('contact.store'), ['email' => '', 'phone' => ''] + self::REQUEST)->assertSessionHasErrors(['email', 'phone']);
        $this->post(route('contact.store'), ['phone' => '12'] + self::REQUEST)->assertSessionHasErrors('phone');
        $this->post(route('contact.store'), ['website' => 'http://spam.example'] + self::REQUEST)->assertRedirect(route('contact.create'));

        $this->assertSame(0, SupportTicket::count());
        Mail::assertNothingSent();
    }

    public function test_a_request_is_followed_with_its_reference_and_email_only(): void
    {
        $ticket = SupportTicket::factory()->create(['email' => 'asha@example.com']);
        $ticket->messages()->create(['author' => 'customer', 'body' => 'First message']);

        $this->get(route('contact.show', $ticket))->assertRedirect(route('contact.track', ['reference' => $ticket->reference]));
        $this->post(route('contact.lookup'), ['reference' => $ticket->reference, 'email' => 'someone@else.com'])->assertSessionHasErrors('reference');

        $this->post(route('contact.lookup'), ['reference' => strtolower($ticket->reference), 'email' => 'ASHA@example.com'])->assertRedirect(route('contact.show', $ticket));
        $this->get(route('contact.show', $ticket))->assertOk()->assertSee('First message');
    }

    public function test_the_admin_replies_changes_status_and_keeps_internal_notes_private(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'subscription_tier' => 'ELITE', 'subscription_status' => 'ACTIVE', 'subscription_ends_at' => now()->addYear()]);
        $ticket = SupportTicket::factory()->complaint()->create(['email' => 'asha@example.com']);
        $ticket->messages()->create(['author' => 'customer', 'body' => 'Refund please']);

        $this->actingAs($admin)->get(route('admin.support.index'))->assertOk()->assertSee($ticket->subject)->assertSee('High priority');

        $this->actingAs($admin)->put(route('admin.support.update', $ticket), ['message' => 'Checked the logs: suspicious login.', 'internal' => 1, 'status' => 'in_progress'])->assertRedirect();
        Mail::assertSent(SupportTicketMail::class, fn (SupportTicketMail $mail) => $mail->kind === 'update' && $mail->body === null);

        $this->actingAs($admin)->put(route('admin.support.update', $ticket), ['message' => 'Your refund has been processed.', 'status' => 'resolved'])->assertRedirect();
        Mail::assertSent(SupportTicketMail::class, fn (SupportTicketMail $mail) => $mail->hasTo('asha@example.com') && $mail->body === 'Your refund has been processed.');
        $this->assertNotNull($ticket->fresh()->resolved_at);

        auth()->forgetGuards();
        $this->post(route('contact.lookup'), ['reference' => $ticket->reference, 'email' => 'asha@example.com']);
        $this->get(route('contact.show', $ticket))
            ->assertSee('Your refund has been processed.')
            ->assertSee('Resolved')
            ->assertDontSee('suspicious login');
    }

    public function test_a_customer_follow_up_reopens_the_request_and_alerts_the_team(): void
    {
        app(SupportDesk::class)->setNotificationEmails(['support@investingiq.test']);
        $user = User::factory()->subscribed('PRO')->create(['email' => 'asha@example.com']);
        $ticket = SupportTicket::factory()->create(['email' => 'asha@example.com', 'user_id' => $user->id, 'status' => 'awaiting_customer']);

        $this->actingAs($user)->post(route('contact.reply', $ticket), ['message' => 'Here is the screenshot link.'])->assertRedirect(route('contact.show', $ticket));

        $this->assertSame('open', $ticket->fresh()->status);
        Mail::assertSent(SupportTicketMail::class, fn (SupportTicketMail $mail) => $mail->hasTo('support@investingiq.test') && $mail->body === 'Here is the screenshot link.');
        $this->actingAs($user)->get(route('contact.mine'))->assertOk()->assertSee($ticket->reference);
    }

    public function test_the_three_emails_render_with_the_reference_and_a_link(): void
    {
        $ticket = SupportTicket::factory()->complaint()->create(['subject' => 'Charged twice']);
        $ticket->messages()->create(['author' => 'customer', 'body' => 'I was charged twice for PRO.']);

        $received = (new SupportTicketMail($ticket, 'received'))->render();
        $this->assertStringContainsString($ticket->reference, $received);
        $this->assertStringContainsString(route('contact.track', ['reference' => $ticket->reference]), $received);

        $alert = new SupportTicketMail($ticket, 'alert');
        $this->assertStringStartsWith('[HIGH] New Complaint', $alert->envelope()->subject);
        $this->assertStringContainsString('I was charged twice for PRO.', $alert->render());
        $this->assertStringContainsString(route('admin.support.show', $ticket), $alert->render());

        $this->assertStringContainsString('We have refunded one charge.', (new SupportTicketMail($ticket, 'update', 'We have refunded one charge.'))->render());
    }

    public function test_only_the_admin_reaches_the_desk_and_sets_valid_notification_addresses(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'subscription_tier' => 'ELITE', 'subscription_status' => 'ACTIVE', 'subscription_ends_at' => now()->addYear()]);

        $this->actingAs(User::factory()->subscribed('ELITE')->create())->get(route('admin.support.index'))->assertRedirect();

        $this->actingAs($admin)->put(route('admin.support.settings'), ['notification_emails' => 'ops@investingiq.test, not-an-email'])->assertSessionHasErrors('notification_emails');
        $this->actingAs($admin)->put(route('admin.support.settings'), ['notification_emails' => 'Ops@InvestingIQ.test; owner@gmail.com'])->assertRedirect(route('admin.support.index'));

        $this->assertSame(['ops@investingiq.test', 'owner@gmail.com'], app(SupportDesk::class)->notificationEmails());
        $this->actingAs($admin)->get(route('admin.support.index'))->assertSee('ops@investingiq.test, owner@gmail.com');
    }
}
