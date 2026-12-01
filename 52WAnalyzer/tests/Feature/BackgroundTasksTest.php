<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BackgroundTasks;
use Illuminate\Foundation\Console\QueuedCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BackgroundTasksTest extends TestCase
{
    use RefreshDatabase;

    public function test_without_a_cron_a_page_visit_runs_the_schedule_and_the_queue_once_a_minute(): void
    {
        config(['services.scheduler.web_fallback' => true]);
        Artisan::shouldReceive('call')->once()->with('schedule:run');
        Artisan::shouldReceive('call')->once()->with('queue:work', ['--stop-when-empty' => true, '--max-time' => 50]);

        $this->get(route('terms.show'))->assertOk();
        // A second visit within the minute does not start another run.
        $this->get(route('terms.show'))->assertOk();

        $this->assertNotNull(app(BackgroundTasks::class)->lastWebRun());
    }

    public function test_a_running_cron_or_a_switched_off_fallback_leaves_page_visits_alone(): void
    {
        Artisan::shouldReceive('call')->never();

        config(['services.scheduler.web_fallback' => false]);
        $this->assertFalse(app(BackgroundTasks::class)->runFromWebIfDue());

        config(['services.scheduler.web_fallback' => true]);
        app(BackgroundTasks::class)->recordHeartbeat();
        $this->assertTrue(app(BackgroundTasks::class)->cronIsRunning());
        $this->assertFalse(app(BackgroundTasks::class)->runFromWebIfDue());
    }

    public function test_a_heartbeat_written_during_a_web_run_does_not_count_as_a_cron(): void
    {
        BackgroundTasks::$runningFromWeb = true;
        app(BackgroundTasks::class)->recordHeartbeat();
        BackgroundTasks::$runningFromWeb = false;

        $this->assertFalse(app(BackgroundTasks::class)->cronIsRunning());
    }

    public function test_admin_sees_system_health_and_can_prepare_mf_trends_and_retry_failed_jobs(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        DB::table('failed_jobs')->insert([
            'uuid' => 'abc-123', 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\ReadResearchDocuments']),
            'exception' => "RuntimeException: Groq is rate limited\n#0 trace", 'failed_at' => now(),
        ]);

        $this->actingAs($admin)->get(route('admin.system.index'))
            ->assertOk()
            ->assertSeeText('Not running')
            ->assertSeeText('ReadResearchDocuments')
            ->assertSeeText('Groq is rate limited')
            ->assertSeeText('mutual-funds:warm-cache')
            ->assertSeeText('Debug pages are off');

        Queue::fake();
        $this->actingAs($admin)->post(route('admin.system.warm-mutual-funds'))->assertRedirect()->assertSessionHas('success');
        Queue::assertPushed(QueuedCommand::class);

        $this->actingAs($admin)->post(route('admin.system.retry-failed-jobs'))->assertRedirect();
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_system_health_is_for_the_admin_only(): void
    {
        $this->actingAs(User::factory()->subscribed('ELITE')->create())
            ->get(route('admin.system.index'))
            ->assertRedirect(route('dashboard'));
    }
}
