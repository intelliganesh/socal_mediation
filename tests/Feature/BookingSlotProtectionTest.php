<?php

namespace Tests\Feature;

use App\Jobs\ProcessConsultationCancellation;
use App\Mail\ConsultationCancellationMail;
use App\Models\Consultation;
use App\Models\ConsultationParticipant;
use App\Models\ConsultationType;
use App\Models\User;
use App\Services\AdminNewConsultationNotificationService;
use App\Services\AvailabilityService;
use App\Services\Integrations\OutlookCalendarClient;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A slot must never be given to two bookings, and must be released once its booking moves away.
 * Microsoft Graph is replaced by a small in-memory calendar.
 */
class BookingSlotProtectionTest extends TestCase
{
    use RefreshDatabase;

    private const LEGAL = 'legal-professional-consultation';

    private const INTRO = 'socal-free-intro-call';

    private const SLOT_TAKEN = 'This time slot is no longer available. Please choose another slot.';

    private const BEING_CHECKED = 'This booking time is currently being checked. Please try again.';

    private const CHANGED = 'This booking was changed by another request. Please refresh and try again.';

    private array $outlook = [];

    private array $writes = [];

    /** Responses to return for the next calendar reads, as [status, headers]. */
    private array $viewResponses = [];

    private int $sequence = 0;

    private ?\Closure $duringLiveCheck = null;

    private ?int $graphReadFailure = null;

    private bool $graphWritesFail = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.booking_timezone' => 'America/Los_Angeles',
            'app.booking_day_start' => '07:00',
            'app.booking_day_end' => '22:00',
            'services.zoom.enabled' => false,
            'services.converge.enabled' => false,
            'services.converge.payment_sync_enabled' => false,
            'services.outlook.enabled' => true,
            'services.outlook.tenant_id' => 'tenant-id',
            'services.outlook.client_id' => 'client-id',
            'services.outlook.client_secret' => 'client-secret',
            'services.outlook.user_id' => 'shared@example.com',
            'services.outlook.calendar_id' => 'shared-calendar',
            'services.outlook.base_url' => 'https://graph.microsoft.com/v1.0',
            'services.outlook.login_base_url' => 'https://login.microsoftonline.com',
            'services.outlook.sync_owner' => 'this-site',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-07-01 08:00:00', 'America/Los_Angeles'));
        $this->seed();
        Consultation::query()->forceDelete();
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->graph($request));
    }

    // ------------------------------------------------------------ double booking

    public function test_admin_reschedule_is_refused_when_outlook_has_a_new_event_not_synced_locally(): void
    {
        $booking = $this->book('2026-09-08T09:00:00');
        $this->outlookEvent('2026-09-10 10:00', '2026-09-10 11:00');

        $this->adminReschedule($booking, '2026-09-10T10:00')->assertSessionHas('error', self::SLOT_TAKEN);

        $this->assertStartsAt('2026-09-08 09:00:00', $booking);
    }

    public function test_admin_reschedule_fails_closed_when_outlook_cannot_be_checked(): void
    {
        $booking = $this->book('2026-09-08T09:00:00');
        $this->graphReadFailure = 503;

        $this->adminReschedule($booking, '2026-09-10T10:00')
            ->assertRedirect()
            ->assertSessionHas('error', 'Calendar availability could not be verified. Please try again.');

        $this->assertStartsAt('2026-09-08 09:00:00', $booking);
    }

    public function test_only_one_of_two_simultaneous_reschedules_gets_the_slot(): void
    {
        $first = $this->book('2026-09-08T09:00:00');
        $second = $this->book('2026-09-08T14:00:00');
        $this->letClockRun();
        $secondResponse = null;
        $this->duringLiveCheck = function () use ($second, &$secondResponse) {
            $secondResponse = $this->apiReschedule($second, '2026-09-10T10:00:00');
        };

        $this->apiReschedule($first, '2026-09-10T10:00:00')->assertOk();

        $secondResponse->assertUnprocessable()->assertJsonPath('message', self::BEING_CHECKED);
        $this->assertStartsAt('2026-09-10 10:00:00', $first);
        $this->assertStartsAt('2026-09-08 14:00:00', $second);
        $this->apiReschedule($second, '2026-09-10T10:00:00')->assertUnprocessable();
    }

    public function test_free_intro_participant_and_admin_reschedule_wait_for_the_same_lock(): void
    {
        $booking = $this->book('2026-09-08T09:00:00');
        $intro = $this->book('2026-09-08T12:00:00', self::INTRO, ['participants' => [['first_name' => 'Two', 'email' => 'two@example.com']]]);
        $guest = $intro->participants()->where('is_primary', false)->firstOrFail();
        $this->letClockRun();
        $otherRequest = Cache::lock('consultation-booking:2026-09-10', 60);
        $this->assertTrue($otherRequest->get());

        $this->postJson('/api/v1/free-intro-slots/'.$guest->scheduling_token, ['starts_at' => '2026-09-10T15:00:00'])
            ->assertUnprocessable()->assertJsonPath('message', self::BEING_CHECKED);
        $this->adminReschedule($booking, '2026-09-10T17:00')->assertSessionHas('error', self::BEING_CHECKED);

        $this->assertSame('pending', $guest->fresh()->scheduling_status);
        $this->assertStartsAt('2026-09-08 09:00:00', $booking);

        $otherRequest->release();
        $this->postJson('/api/v1/free-intro-slots/'.$guest->scheduling_token, ['starts_at' => '2026-09-10T15:00:00'])->assertOk();
        $this->adminReschedule($booking, '2026-09-10T17:00')->assertSessionHas('status');
    }

    public function test_active_manual_statuses_keep_the_slot_and_the_outlook_event(): void
    {
        foreach (['scheduled', 'rescheduled', 'in_progress', 'overdue'] as $index => $status) {
            $day = '2026-09-'.(14 + $index);
            $booking = $this->released($day.'T10:00:00');
            $this->setStatus($booking, $status, 'paid');

            $this->assertSame($status, $booking->fresh()->status);
            $this->assertCount($index + 1, $this->outlook, "Outlook event removed for {$status}");
            $this->assertFalse($this->slotIsFree($day.' 10:00'), "{$status} booking released its slot");
        }
    }

    public function test_unpaid_bookings_keep_their_hold_in_every_active_status(): void
    {
        foreach (['payment_pending', 'pending', 'overdue', 'in_progress', 'rescheduled'] as $index => $status) {
            $day = '2026-09-'.(21 + $index);
            $this->setStatus($this->book($day.'T10:00:00'), $status, 'pending');

            $this->assertCount($index + 1, $this->outlook, "Outlook hold removed for {$status}");
            $this->assertFalse($this->slotIsFree($day.' 10:00'), "{$status} booking released its slot");
        }
    }

    public function test_cancelled_and_completed_bookings_release_the_slot(): void
    {
        foreach (['cancelled', 'completed'] as $index => $status) {
            $day = '2026-09-'.(14 + $index);
            $this->setStatus($this->released($day.'T10:00:00'), $status, 'paid');

            $this->assertCount(0, $this->outlook, "Outlook event kept for {$status}");
            $this->assertTrue($this->slotIsFree($day.' 10:00'), "{$status} booking still blocks its slot");
        }
    }

    public function test_cancelled_booking_cannot_be_reactivated_into_a_slot_taken_since(): void
    {
        $cancelled = $this->released('2026-09-14T10:00:00');
        $this->setStatus($cancelled, 'cancelled', 'paid');
        $replacement = $this->book('2026-09-14T10:00:00');

        $this->setStatus($cancelled, 'scheduled', 'paid')
            ->assertSessionHas('error', 'Statuses were not updated. '.self::SLOT_TAKEN);
        $this->assertSame('cancelled', $cancelled->fresh()->status);

        $this->setStatus($replacement, 'cancelled', 'pending');
        $this->setStatus($cancelled, 'scheduled', 'paid')->assertSessionHas('status');
        $this->assertSame('scheduled', $cancelled->fresh()->status);
        $this->assertFalse($this->slotIsFree('2026-09-14 10:00'));
    }

    public function test_one_booking_cannot_be_moved_to_two_dates_at_once(): void
    {
        $booking = $this->book('2026-09-08T09:00:00');
        $this->duringLiveCheck = fn () => $this->apiReschedule($booking, '2026-09-11T10:00:00')->assertOk();

        $this->apiReschedule($booking, '2026-09-10T10:00:00')
            ->assertUnprocessable()->assertJsonPath('message', self::CHANGED);

        $this->assertStartsAt('2026-09-11 10:00:00', $booking);
        $this->assertSame('2026-09-11T10:00:00', array_values($this->outlook)[0]['start']['dateTime']);
    }

    public function test_one_guest_link_cannot_take_two_slots_at_once(): void
    {
        $guest = $this->introGuest();
        $this->duringLiveCheck = fn () => $this->guestPicks($guest, '2026-09-11T10:00:00')->assertOk();

        $this->guestPicks($guest, '2026-09-10T10:00:00')
            ->assertUnprocessable()->assertJsonPath('message', self::CHANGED);

        $this->assertSame('2026-09-11 10:00:00', $guest->fresh()->getRawOriginal('scheduled_starts_at'));
    }

    public function test_free_intro_cancelled_while_a_guest_picks_a_slot_stays_cancelled(): void
    {
        $guest = $this->introGuest();
        $this->duringLiveCheck = fn () => $guest->consultation->update(['status' => 'cancelled']);

        $this->guestPicks($guest, '2026-09-10T10:00:00')->assertUnprocessable();

        $this->assertSame('cancelled', $guest->consultation->fresh()->status);
        $this->assertSame('pending', $guest->fresh()->scheduling_status);
        $this->assertTrue($this->slotIsFree('2026-09-10 10:00', self::INTRO));
    }

    // ------------------------------------------------------------ stale holds

    public function test_rescheduling_an_unpaid_booking_moves_its_outlook_hold(): void
    {
        foreach (['api', 'admin'] as $index => $path) {
            $oldDay = '2026-09-'.(14 + $index);
            $newDay = '2026-09-'.(21 + $index);
            $this->outlook = [];
            $booking = $this->book($oldDay.'T09:00:00');

            $path === 'api'
                ? $this->apiReschedule($booking, $newDay.'T14:00:00')->assertOk()
                : $this->adminReschedule($booking, $newDay.'T14:00')->assertSessionHas('status');

            $hold = array_values($this->outlook)[0];
            $this->assertCount(1, $this->outlook);
            $this->assertStringStartsWith('[HOLD] ', $hold['subject']);
            $this->assertSame($newDay.'T14:00:00', $hold['start']['dateTime']);
            $this->assertTrue($this->slotIsFree($oldDay.' 09:00'), "{$path}: old slot still blocked");
            $this->assertFalse($this->slotIsFree($newDay.' 14:00'), "{$path}: new slot not blocked");
        }
    }

    public function test_reschedule_survives_an_outlook_failure_and_the_next_sync_moves_the_hold(): void
    {
        $booking = $this->book('2026-09-08T09:00:00');
        $this->graphWritesFail = true;

        $this->apiReschedule($booking, '2026-09-10T14:00:00')->assertOk();
        $this->assertStartsAt('2026-09-10 14:00:00', $booking);
        $this->assertDatabaseHas('integration_logs', ['action' => 'api_reschedule_outlook_sync', 'status' => 'failed']);

        $this->graphWritesFail = false;
        app(OutlookCalendarClient::class)->syncAllConsultations();

        $this->assertSame('2026-09-10T14:00:00', array_values($this->outlook)[0]['start']['dateTime']);
        $this->assertTrue($this->slotIsFree('2026-09-08 09:00'));
    }

    public function test_rescheduling_a_free_intro_moves_the_client_slot_and_its_single_event(): void
    {
        $intro = $this->book('2026-09-08T09:00:00', self::INTRO);
        app(OutlookCalendarClient::class)->syncAllConsultations();

        $this->apiReschedule($intro, '2026-09-10T14:00:00')->assertOk();
        app(OutlookCalendarClient::class)->syncAllConsultations();

        $slot = $intro->participants()->firstOrFail();
        $this->assertSame('2026-09-10 14:00:00', $slot->getRawOriginal('scheduled_starts_at'));
        $this->assertSame('2026-09-10 14:15:00', $slot->getRawOriginal('scheduled_ends_at'));
        $this->assertCount(1, $this->outlook);
        $this->assertSame('2026-09-10T14:00:00', array_values($this->outlook)[0]['start']['dateTime']);
        $this->assertTrue($this->slotIsFree('2026-09-08 09:00', self::INTRO));
        $this->assertFalse($this->slotIsFree('2026-09-10 14:00', self::INTRO));
    }

    public function test_cancelling_a_free_intro_releases_its_slot(): void
    {
        $intro = $this->book('2026-09-08T09:00:00', self::INTRO);
        $this->assertFalse($this->slotIsFree('2026-09-08 09:00', self::INTRO));

        $this->actingAs($this->admin())->post(route('admin.consultations.cancel', $intro))->assertRedirect();

        $this->assertTrue($this->slotIsFree('2026-09-08 09:00', self::INTRO));
        $this->assertSame([], $this->outlook);
    }

    public function test_failed_reschedule_email_does_not_undo_or_fail_a_saved_reschedule(): void
    {
        $booking = $this->book('2026-09-08T09:00:00');
        app(AdminNewConsultationNotificationService::class)->save(true, ['office@example.com']);
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('Mail server unavailable'));

        $this->apiReschedule($booking, '2026-09-10T14:00:00')->assertOk();

        $this->assertStartsAt('2026-09-10 14:00:00', $booking);
        $this->assertDatabaseHas('integration_logs', ['action' => 'admin_consultation_rescheduled', 'status' => 'failed']);
    }

    // ------------------------------------------------------------ shared calendar

    public function test_events_from_another_environment_are_kept_and_block_their_slot(): void
    {
        $this->outlookEvent('2026-09-10 10:00', '2026-09-10 11:00');
        $this->outlook['manual']['singleValueExtendedProperties'] = [[
            'id' => 'String {66f5a359-4659-4f37-9155-f5af87172f73} Name SMCTrackingId',
            'value' => 'SMC-CONSULTATION:11111111-1111-4111-8111-111111111111|owner=other-site',
        ]];

        app(OutlookCalendarClient::class)->syncAllConsultations();

        $this->assertArrayHasKey('manual', $this->outlook);
        $this->assertFalse($this->slotIsFree('2026-09-10 10:00'));
    }

    public function test_own_event_for_a_booking_that_no_longer_exists_is_removed(): void
    {
        $this->outlookEvent('2026-09-10 10:00', '2026-09-10 11:00');
        $this->outlook['manual']['singleValueExtendedProperties'] = [[
            'id' => 'String {66f5a359-4659-4f37-9155-f5af87172f73} Name SMCTrackingId',
            'value' => 'SMC-CONSULTATION:11111111-1111-4111-8111-111111111111|owner=this-site',
        ]];

        app(OutlookCalendarClient::class)->syncAllConsultations();

        $this->assertSame([], $this->outlook);
    }

    public function test_a_sync_with_no_changes_sends_no_updates_but_fixes_events_moved_by_hand(): void
    {
        $this->released('2026-09-14T10:00:00');
        $this->released('2026-09-15T10:00:00');
        app(OutlookCalendarClient::class)->syncAllConsultations();
        $this->writes = [];

        app(OutlookCalendarClient::class)->syncAllConsultations();
        $this->assertSame([], $this->writes);

        $moved = array_key_first($this->outlook);
        $this->outlook[$moved]['start']['dateTime'] = '2026-09-14T15:00:00';
        $this->outlook[$moved]['end']['dateTime'] = '2026-09-14T16:00:00';
        app(OutlookCalendarClient::class)->syncAllConsultations();

        $this->assertSame(['PATCH'], $this->writes);
        $this->assertSame('2026-09-14T10:00:00', $this->outlook[$moved]['start']['dateTime']);
    }

    public function test_cancelling_returns_at_once_and_the_scheduler_finishes_the_cleanup(): void
    {
        $booking = $this->released('2026-09-14T10:00:00');
        Queue::fake();

        $this->setStatus($booking, 'cancelled', 'paid')->assertSessionHas('status');

        // The admin's request did not wait for Outlook or email, but the slot is already free.
        $this->assertTrue($this->slotIsFree('2026-09-14 10:00'));
        $this->assertCount(1, $this->outlook);
        Mail::assertNothingSent();
        Queue::assertPushed(ProcessConsultationCancellation::class, fn ($job) => $job->consultationId === $booking->id);

        // What the scheduled queue run then does.
        app()->call([new ProcessConsultationCancellation($booking->id), 'handle']);
        $this->assertSame([], $this->outlook);
        Mail::assertSent(ConsultationCancellationMail::class);

        $queueRun = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'queue:work --stop-when-empty'));
        $this->assertSame('* * * * *', $queueRun?->expression);
    }

    // ------------------------------------------------------------ next-slot suggestions

    public function test_suggestion_skips_every_unsynced_outlook_event_on_the_day(): void
    {
        $this->outlookEvent('2026-09-10 09:00', '2026-09-10 09:30', 'first');
        $this->outlookEvent('2026-09-10 10:00', '2026-09-10 11:00', 'second');

        $message = $this->confirm('2026-09-10T09:00:00')->assertUnprocessable()->json('message');

        $this->assertStringStartsWith('Another appointment from 9:00 AM to 9:30 AM conflicts', $message);
        $this->assertStringEndsWith('The next available start time is Sep 10, 2026 at 11:00 AM.', $message);
        $this->confirm('2026-09-10T11:00:00')->assertOk();
    }

    public function test_suggestion_moves_to_the_next_day_when_outlook_blocks_the_rest_of_the_day(): void
    {
        $this->outlookEvent('2026-09-10 09:00', '2026-09-10 22:00', 'all-day');

        $this->confirm('2026-09-10T09:00:00')->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message) => str_ends_with($message, 'The next available start time is Sep 11, 2026 at 7:00 AM.'));
    }

    public function test_suggestion_is_left_out_when_outlook_cannot_confirm_it(): void
    {
        $this->outlookEvent('2026-09-10 09:00', '2026-09-10 09:30', 'first');
        $this->duringLiveCheck = fn () => $this->graphReadFailure = 503;

        $message = $this->confirm('2026-09-10T09:00:00')->assertUnprocessable()->json('message');

        $this->assertStringStartsWith('Another appointment from 9:00 AM to 9:30 AM conflicts', $message);
        $this->assertStringNotContainsString('next available', $message);
    }

    public function test_reschedule_suggestion_ignores_the_clients_own_outlook_event(): void
    {
        $mine = $this->book('2026-09-10T11:00:00');
        $this->outlookEvent('2026-09-10 09:00', '2026-09-10 10:00', 'first');
        $this->outlookEvent('2026-09-10 10:00', '2026-09-10 10:30', 'second');

        $this->apiReschedule($mine, '2026-09-10T09:00:00')->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message) => str_ends_with($message, 'The next available start time is Sep 10, 2026 at 10:30 AM.'));
    }

    public function test_calendar_reads_request_only_the_fields_the_sync_uses(): void
    {
        $booking = $this->released('2026-09-14T10:00:00');
        $this->outlook[array_key_first($this->outlook)]['body'] = ['contentType' => 'html', 'content' => str_repeat('x', 5000)];

        app(OutlookCalendarClient::class)->syncAllConsultations();
        $this->confirm('2026-09-10T09:00:00')->assertOk();

        $reads = collect(Http::recorded())->map(fn ($pair) => urldecode($pair[0]->url()))->filter(fn ($url) => str_contains($url, '/calendarView'));
        $this->assertCount(3, $reads, 'booking, sync and slot check each read the calendar');
        foreach ($reads as $url) {
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            $fields = 'id,subject,start,end,showAs,isCancelled,webLink,createdDateTime,lastModifiedDateTime,changeKey';
            $this->assertSame($fields, $query['$select']);
            $this->assertStringContainsString('$expand=singleValueExtendedProperties', $url);
        }
        $this->assertCount(1, $this->outlook, 'the booking event must still be recognised as the app\'s own');
        $this->assertFalse($this->slotIsFree('2026-09-14 10:00'));
        $this->assertSame('scheduled', $booking->fresh()->status);
    }

    // ------------------------------------------------------------ payments kept separate

    public function test_outlook_syncs_never_check_payments_even_when_converge_is_down(): void
    {
        $booking = $this->book('2026-09-14T10:00:00');
        $booking->paymentRequests()->update(['provider' => 'converge', 'provider_reference' => 'CONVTEST', 'payment_url' => 'https://pay.example.test']);
        config([
            'services.converge.enabled' => true,
            'services.converge.payment_sync_enabled' => true,
            'services.converge.mode' => 'sandbox',
            'services.converge.sandbox_base_url' => 'https://api.demo.convergepay.com',
            'services.converge.account_id' => 'account',
            'services.converge.user_id' => 'user',
            'services.converge.pin' => 'pin',
        ]);

        $this->artisan('outlook:sync-consultations')->assertSuccessful();
        $this->actingAs($this->admin())->post(route('admin.calendar.sync'))->assertSessionHas('status');
        $this->actingAs($this->admin())->post(route('admin.consultations.sync-outlook', $booking))->assertRedirect();

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'convergepay.com'));
    }

    public function test_payment_checks_run_on_their_own_fifteen_minute_schedule(): void
    {
        $events = collect(app(Schedule::class)->events());
        $payments = $events->first(fn ($event) => str_contains((string) $event->command, 'payments:sync-converge'));

        $this->assertSame('*/15 * * * *', $payments->expression);
        $this->assertFalse($events->contains(fn ($event) => str_contains((string) $event->command, 'outlook:sync-consultations')
            && str_contains((string) $event->command, 'payments')));
    }

    // ------------------------------------------------------------ one-booking sync

    public function test_status_change_updates_only_that_booking_without_reading_the_calendar(): void
    {
        $booking = $this->released('2026-09-14T10:00:00');
        $other = $this->released('2026-09-15T10:00:00');
        $otherEvent = array_key_last($this->outlook);
        $this->outlook[$otherEvent]['start']['dateTime'] = '2026-09-15T18:00:00';
        $reads = $this->calendarReads();
        $this->writes = [];

        $this->setStatus($booking, 'completed', 'paid')->assertSessionHas('status', 'Consultation statuses updated.');

        $this->assertSame($reads, $this->calendarReads(), 'a status change must not read the calendar');
        $this->assertSame(['DELETE'], $this->writes);
        $this->assertSame([$otherEvent], array_keys($this->outlook));
        $this->assertSame('2026-09-15T18:00:00', $this->outlook[$otherEvent]['start']['dateTime'], 'other bookings are left to the scheduled sync');
        $this->assertDatabaseHas('integration_logs', ['action' => 'automatic_status_change_sync', 'status' => 'synced']);
        $this->assertSame('scheduled', $other->fresh()->status);
    }

    public function test_status_change_on_a_free_intro_updates_its_guest_events(): void
    {
        $intro = $this->book('2026-09-08T09:00:00', self::INTRO);
        $this->assertCount(1, $this->outlook);

        $this->setStatus($intro, 'completed', 'paid');

        $this->assertSame([], $this->outlook);
        $this->assertTrue($this->slotIsFree('2026-09-08 09:00', self::INTRO));
    }

    public function test_sync_to_outlook_button_updates_only_that_booking(): void
    {
        $booking = $this->released('2026-09-14T10:00:00');
        $event = array_key_first($this->outlook);
        $this->outlook[$event]['start']['dateTime'] = '2026-09-14T18:00:00';
        $reads = $this->calendarReads();

        $this->actingAs($this->admin())->post(route('admin.consultations.sync-outlook', $booking))
            ->assertSessionHas('status', 'This booking was synced to Outlook.');

        $this->assertSame($reads, $this->calendarReads());
        $this->assertSame('2026-09-14T10:00:00', $this->outlook[$event]['start']['dateTime']);
    }

    // ------------------------------------------------------------ retries, holds, monitoring

    public function test_scheduled_sync_retries_throttling_and_honours_retry_after(): void
    {
        Sleep::fake();
        $this->viewResponses = [[429, ['Retry-After' => '7']], [503, []]];

        $this->artisan('outlook:sync-consultations')->assertSuccessful();

        $this->assertSame(3, $this->calendarReads());
        Sleep::assertSequence([Sleep::for(7)->seconds(), Sleep::for(2)->seconds()]);
    }

    public function test_scheduled_sync_gives_up_after_three_attempts_and_records_the_failure(): void
    {
        Sleep::fake();
        $this->viewResponses = [[503, []], [503, []], [503, []]];

        $this->artisan('outlook:sync-consultations')->assertFailed();

        $this->assertSame(3, $this->calendarReads());
        $this->actingAs($this->admin())->get(route('admin.dashboard'))
            ->assertSee('Outlook sync has never succeeded.');
    }

    public function test_live_booking_checks_never_retry(): void
    {
        Sleep::fake();
        $this->viewResponses = [[503, []]];

        $this->confirm('2026-09-10T09:00:00')->assertStatus(503);

        $this->assertSame(1, $this->calendarReads());
        Sleep::assertNeverSlept();
    }

    public function test_new_outlook_events_carry_a_transaction_id_so_retries_cannot_duplicate_them(): void
    {
        $this->book('2026-09-14T10:00:00');

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/events')
            && Str::isUuid($request->data()['transactionId'] ?? ''));
    }

    public function test_hold_is_removed_when_the_booking_cannot_be_saved(): void
    {
        $type = ConsultationType::where('slug', 'socal-half-day-mediation')->firstOrFail();
        $id = $this->postJson('/api/v1/consultations/draft', [
            'consultation_type_id' => $type->id,
            'consultation_mode' => 'offline',
            'primary_client' => ['first_name' => 'Split', 'email' => 'payer@example.com'],
        ])->assertCreated()->json('data.uuid');

        $this->postJson("/api/v1/consultations/{$id}/complete", [
            'starts_at' => '2026-09-14T09:00:00',
            'payment_mode' => 'split',
            'payment_method' => 'card',
            'payment_participant_emails' => ['someone-else@example.com'],
        ])->assertUnprocessable();

        $this->assertSame([], $this->outlook);
        $this->assertSame('draft', Consultation::findOrFail($id)->status);
        $this->assertTrue($this->slotIsFree('2026-09-14 09:00'));
    }

    public function test_hold_is_written_with_the_details_being_saved(): void
    {
        $booking = $this->book('2026-09-14T10:00:00');

        $hold = array_values($this->outlook)[0];
        $this->assertSame('[HOLD] '.$booking->booking_number.' - Professional Consultation - Slot Client', $hold['subject']);
        $this->assertSame('2026-09-14T10:00:00', $hold['start']['dateTime']);
        $this->assertStringContainsString('Primary Client: Slot Client', $hold['body']['content']);
        $this->assertStringContainsString('Email: '.$booking->primary_email, $hold['body']['content']);
    }

    public function test_sync_health_is_recorded_and_shown(): void
    {
        $this->artisan('outlook:sync-consultations')->assertSuccessful();

        $this->actingAs($this->admin())->get(route('admin.calendar.index'))->assertSee('Outlook last synced');
        $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertDontSee('Outlook sync has');

        $this->travel(2)->hours();
        $this->actingAs($this->admin())->get(route('admin.dashboard'))
            ->assertSee('Outlook sync has not succeeded since 2 hours ago. Check that the scheduler is running.');
    }

    // ------------------------------------------------------------ admin follow-up

    public function test_dashboard_lists_bookings_unpaid_for_more_than_a_day(): void
    {
        $old = $this->book('2026-09-14T10:00:00');
        $paid = $this->book('2026-09-15T10:00:00');
        $paid->update(['payment_status' => 'paid', 'status' => 'paid']);
        Consultation::query()->update(['created_at' => now()->subHours(30)]);
        $fresh = $this->book('2026-09-16T10:00:00');

        $this->actingAs($this->admin())->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Unpaid for more than 24 hours (1)')
            ->assertSee($old->booking_number)
            ->assertDontSee($fresh->booking_number)
            ->assertDontSee($paid->booking_number);
    }

    public function test_reschedule_conflict_names_the_other_booking_not_the_clients_own(): void
    {
        $mine = $this->book('2026-09-08T09:00:00', 'socal-half-day-mediation', ['consultation_mode' => 'offline']);
        $this->book('2026-09-08T13:30:00');

        $this->apiReschedule($mine, '2026-09-08T10:00:00')
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message) => str_starts_with($message, 'Another appointment from 1:30 PM to 2:30 PM conflicts'));
    }

    // ------------------------------------------------------------ helpers

    private function graph(Request $request)
    {
        $url = $request->url();

        if (str_contains($url, '/oauth2/v2.0/token')) {
            return Http::response(['access_token' => 'graph-token', 'expires_in' => 3600]);
        }

        if (str_contains($url, '/calendarView')) {
            if ($this->graphReadFailure !== null) {
                return Http::response('Unavailable', $this->graphReadFailure);
            }

            if ($this->viewResponses !== []) {
                [$status, $headers] = array_shift($this->viewResponses);

                if ($status !== 200) {
                    return Http::response('Temporary failure', $status, $headers);
                }
            }

            if ($callback = $this->duringLiveCheck) {
                $this->duringLiveCheck = null;
                $callback();
            }

            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $from = CarbonImmutable::parse($query['startDateTime']);
            $until = CarbonImmutable::parse($query['endDateTime']);

            return Http::response(['value' => array_values(array_filter(
                array_map(fn (array $event) => $this->onlySelectedFields($this->inUtc($event), $query), $this->outlook),
                fn (array $event) => CarbonImmutable::parse($event['start']['dateTime'], 'UTC')->lessThan($until)
                    && CarbonImmutable::parse($event['end']['dateTime'], 'UTC')->greaterThan($from)
            ))]);
        }

        if ($this->graphWritesFail) {
            return Http::response('Unavailable', 503);
        }

        $this->writes[] = $request->method();
        $id = $request->method() === 'POST' ? 'event-'.(++$this->sequence) : basename((string) parse_url($url, PHP_URL_PATH));

        if ($request->method() === 'DELETE') {
            unset($this->outlook[$id]);

            return Http::response(null, 204);
        }

        $this->outlook[$id] = array_replace($this->outlook[$id] ?? [], $request->data(), ['id' => $id]);

        return Http::response($this->outlook[$id]);
    }

    /** Like Graph, return only the fields named in $select (plus the expanded hidden tag). */
    private function onlySelectedFields(array $event, array $query): array
    {
        if (! isset($query['$select'])) {
            return $event;
        }

        $keep = explode(',', $query['$select']);
        if (isset($query['$expand'])) {
            $keep[] = 'singleValueExtendedProperties';
        }

        return array_intersect_key($event, array_flip($keep));
    }

    /** Graph returns calendar times in UTC, whatever timezone an event was created in. */
    private function inUtc(array $event): array
    {
        foreach (['start', 'end'] as $edge) {
            $timezone = $event[$edge]['timeZone'] === 'Pacific Standard Time' ? 'America/Los_Angeles' : $event[$edge]['timeZone'];
            $event[$edge] = [
                'dateTime' => CarbonImmutable::parse($event[$edge]['dateTime'], $timezone)->utc()->format('Y-m-d\TH:i:s'),
                'timeZone' => 'UTC',
            ];
        }

        return $event;
    }

    private function outlookEvent(string $startsAt, string $endsAt, string $id = 'manual'): void
    {
        $this->outlook[$id] = [
            'id' => $id, 'subject' => 'Client meeting', 'showAs' => 'busy',
            'start' => ['dateTime' => str_replace(' ', 'T', $startsAt), 'timeZone' => 'Pacific Standard Time'],
            'end' => ['dateTime' => str_replace(' ', 'T', $endsAt), 'timeZone' => 'Pacific Standard Time'],
        ];
    }

    /** Lock timeouts never elapse while the test clock is frozen. */
    private function letClockRun(): void
    {
        $base = CarbonImmutable::now();
        $started = microtime(true);
        Carbon::setTestNow(fn () => Carbon::instance($base)->addMicroseconds((int) ((microtime(true) - $started) * 1_000_000)));
        CarbonImmutable::setTestNow(fn () => $base->addMicroseconds((int) ((microtime(true) - $started) * 1_000_000)));
    }

    private function book(string $startsAt, string $type = self::LEGAL, array $details = []): Consultation
    {
        $id = $this->postJson('/api/v1/consultations/draft', $details + [
            'consultation_type_id' => ConsultationType::where('slug', $type)->firstOrFail()->id,
            'consultation_mode' => 'phone',
            'primary_client' => ['first_name' => 'Slot', 'last_name' => 'Client', 'email' => 'client'.(++$this->sequence).'@example.com'],
        ])->assertCreated()->json('data.uuid');

        $this->postJson("/api/v1/consultations/{$id}/complete", [
            'starts_at' => $startsAt,
            'payment_mode' => 'full',
            'payment_method' => 'card',
        ])->assertOk();

        return Consultation::findOrFail($id);
    }

    /** A paid booking with its intake finished and its final Outlook event in place. */
    private function released(string $startsAt): Consultation
    {
        $booking = $this->book($startsAt);
        $booking->update(['status' => 'scheduled', 'payment_status' => 'paid']);
        $booking->questionnaireSubmissions()->create([
            'participant_id' => $booking->participants()->firstOrFail()->id,
            'template_key' => 'legal_initial_intake',
            'token' => Str::random(64),
            'status' => 'submitted',
            'answers' => ['question' => 'answer'],
            'agreement_accepted' => true,
            'submitted_at' => now(),
        ]);
        app(OutlookCalendarClient::class)->syncConsultation($booking->fresh());

        return $booking->fresh();
    }

    private function introGuest(): ConsultationParticipant
    {
        return $this->book('2026-09-08T12:00:00', self::INTRO, ['participants' => [['first_name' => 'Two', 'email' => 'two@example.com']]])
            ->participants()->where('is_primary', false)->firstOrFail();
    }

    private function guestPicks(ConsultationParticipant $guest, string $startsAt)
    {
        return $this->postJson('/api/v1/free-intro-slots/'.$guest->scheduling_token, ['starts_at' => $startsAt]);
    }

    private function calendarReads(): int
    {
        return collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/calendarView'))->count();
    }

    private function confirm(string $startsAt)
    {
        return $this->postJson('/api/v1/availability/confirm', [
            'consultation_type_id' => ConsultationType::where('slug', self::LEGAL)->firstOrFail()->id,
            'starts_at' => $startsAt,
        ]);
    }

    private function apiReschedule(Consultation $booking, string $startsAt)
    {
        return $this->postJson("/api/v1/consultations/{$booking->id}/reschedule", ['starts_at' => $startsAt]);
    }

    private function adminReschedule(Consultation $booking, string $startsAt)
    {
        return $this->actingAs($this->admin())->post(route('admin.consultations.reschedule', $booking), ['starts_at' => $startsAt]);
    }

    private function setStatus(Consultation $booking, string $status, string $paymentStatus)
    {
        return $this->actingAs($this->admin())->post(route('admin.consultations.statuses', $booking), [
            'status' => $status,
            'payment_status' => $paymentStatus,
        ]);
    }

    private function slotIsFree(string $startsAt, string $type = self::LEGAL): bool
    {
        try {
            app(AvailabilityService::class)->assertAvailable(
                ConsultationType::where('slug', $type)->firstOrFail(),
                CarbonImmutable::parse($startsAt, 'America/Los_Angeles'),
            );

            return true;
        } catch (\DomainException) {
            return false;
        }
    }

    private function assertStartsAt(string $expected, Consultation $booking): void
    {
        $this->assertSame($expected, $booking->fresh()->getRawOriginal('starts_at'));
    }

    private function admin(): User
    {
        return User::where('email', 'admin@socal.test')->firstOrFail();
    }
}
