<?php

namespace Tests\Feature;

use App\Models\Consultation;
use App\Models\ExternalCalendarEvent;
use App\Services\Integrations\OutlookCalendarClient;
use App\Services\Integrations\ZoomClient;
use App\Services\QuestionnaireWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IntegrationToggleTest extends TestCase
{
    use RefreshDatabase;

    public function test_zoom_uses_local_placeholder_when_meetings_are_disabled(): void
    {
        $this->seed();
        config(['services.zoom.enabled' => false]);
        Http::fake();

        $consultation = Consultation::with('type')->where('booking_number', 'SAMPLE-04')->firstOrFail();
        $meeting = app(ZoomClient::class)->createMeeting($consultation);

        $this->assertStringStartsWith('local-', $meeting['id']);
        $this->assertStringContainsString('/j/', $meeting['join_url']);
        Http::assertNothingSent();
    }

    public function test_zoom_can_create_and_delete_real_meeting_when_enabled(): void
    {
        $this->seed();
        config([
            'services.zoom.enabled' => true,
            'services.zoom.account_id' => 'account-id',
            'services.zoom.client_id' => 'client-id',
            'services.zoom.client_secret' => 'client-secret',
            'services.zoom.oauth_base_url' => 'https://zoom.us',
            'services.zoom.base_url' => 'https://api.zoom.us/v2',
        ]);

        Http::fake([
            'zoom.us/oauth/token' => Http::response(['access_token' => 'zoom-token'], 200),
            'api.zoom.us/v2/users/me/meetings' => Http::response([
                'id' => 123456789,
                'join_url' => 'https://zoom.us/j/123456789',
                'start_url' => 'https://zoom.us/s/123456789',
            ], 201),
            'api.zoom.us/v2/meetings/123456789' => Http::response(null, 204),
        ]);

        $consultation = Consultation::with('type')->where('booking_number', 'SAMPLE-04')->firstOrFail();
        $zoom = app(ZoomClient::class);

        $meeting = $zoom->createMeeting($consultation);
        $zoom->deleteMeeting($meeting['id']);

        $this->assertSame('123456789', $meeting['id']);
        $this->assertSame('https://zoom.us/j/123456789', $meeting['join_url']);
        Http::assertSentCount(4);
    }

    public function test_outlook_sync_reports_disabled_when_toggle_is_off(): void
    {
        config(['services.outlook.enabled' => false]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Outlook sync is disabled.');

        app(OutlookCalendarClient::class)->syncCurrentWindow();
    }

    public function test_outlook_can_create_and_delete_smoke_test_event_when_enabled(): void
    {
        config([
            'services.outlook.enabled' => true,
            'services.outlook.tenant_id' => 'tenant-id',
            'services.outlook.client_id' => 'client-id',
            'services.outlook.client_secret' => 'client-secret',
            'services.outlook.login_base_url' => 'https://login.microsoftonline.com',
            'services.outlook.base_url' => 'https://graph.microsoft.com/v1.0',
            'services.outlook.user_id' => 'shared@example.com',
            'services.outlook.calendar_id' => 'shared-calendar',
        ]);

        Http::fake([
            'login.microsoftonline.com/tenant-id/oauth2/v2.0/token' => Http::response(['access_token' => 'graph-token'], 200),
            'graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/events' => Http::response([
                'id' => 'event-id',
                'webLink' => 'https://outlook.office.com/event',
            ], 201),
            'graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/events/event-id' => Http::response(null, 204),
        ]);

        $outlook = app(OutlookCalendarClient::class);
        $eventId = $outlook->createSmokeTestEvent('socal');
        $outlook->deleteEvent('socal', $eventId);

        $this->assertSame('event-id', $eventId);
        Http::assertSentCount(3);
    }

    public function test_outlook_requires_calendar_owner_user_id_when_enabled(): void
    {
        config([
            'services.outlook.enabled' => true,
            'services.outlook.user_id' => null,
        ]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Outlook user id is not configured.');

        app(OutlookCalendarClient::class)->createSmokeTestEvent('socal');
    }

    public function test_consultation_is_created_updated_and_deleted_in_shared_outlook_calendar(): void
    {
        $this->seed();
        config([
            'services.outlook.enabled' => true,
            'services.outlook.tenant_id' => 'tenant-id',
            'services.outlook.client_id' => 'client-id',
            'services.outlook.client_secret' => 'client-secret',
            'services.outlook.login_base_url' => 'https://login.microsoftonline.com',
            'services.outlook.base_url' => 'https://graph.microsoft.com/v1.0',
            'services.outlook.user_id' => 'shared@example.com',
            'services.outlook.calendar_id' => 'shared-calendar',
        ]);

        Http::fake([
            'login.microsoftonline.com/tenant-id/oauth2/v2.0/token' => Http::response(['access_token' => 'graph-token']),
            'graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/events' => Http::response([
                'id' => 'shared-event-id',
                'webLink' => 'https://outlook.office.com/shared-event',
            ], 201),
            'graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/events/shared-event-id' => Http::sequence()
                ->push(['id' => 'shared-event-id', 'webLink' => 'https://outlook.office.com/shared-event'], 200)
                ->push(null, 204),
        ]);

        $consultation = Consultation::with(['type', 'professional'])
            ->where('booking_number', 'SAMPLE-04')
            ->firstOrFail();
        $consultation->participants()->get()->each(function ($participant) use ($consultation) {
            app(QuestionnaireWorkflowService::class)
                ->ensureSubmission($consultation, $participant)
                ->update([
                    'status' => 'submitted',
                    'submitted_at' => now(),
                    'agreement_accepted' => true,
                    'agreement_accepted_at' => now(),
                ]);
        });
        $outlook = app(OutlookCalendarClient::class);

        $outlook->syncConsultation($consultation, 'shared_calendar_create');

        $this->assertDatabaseHas('external_calendar_events', [
            'provider' => 'outlook',
            'external_id' => 'consultation-'.$consultation->id,
            'application' => $consultation->application,
            'metadata->outlook_event_id' => 'shared-event-id',
            'metadata->calendar_application' => 'shared',
        ]);

        $consultation->update([
            'starts_at' => $consultation->starts_at->addDay(),
            'ends_at' => $consultation->ends_at->addDay(),
        ]);
        $outlook->recreateConsultationEvent($consultation->refresh()->load(['type', 'professional']), 'shared_calendar_reschedule');

        Http::assertSent(fn ($request) => $request->method() === 'PATCH'
            && str_ends_with($request->url(), '/calendars/shared-calendar/events/shared-event-id'));

        $outlook->deleteConsultationEvent($consultation);

        $this->assertSame(0, ExternalCalendarEvent::query()
            ->where('provider', 'outlook')
            ->where('metadata->consultation_uuid', $consultation->id)
            ->count());
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/calendars/shared-calendar/events/shared-event-id'));
    }

    public function test_outlook_sync_preserves_kolkata_wall_clock_time_for_consultations_and_participant_slots(): void
    {
        $this->seed();
        config([
            'app.timezone' => 'UTC',
            'app.booking_timezone' => 'Asia/Kolkata',
            'services.outlook.enabled' => true,
            'services.outlook.tenant_id' => 'tenant-id',
            'services.outlook.client_id' => 'client-id',
            'services.outlook.client_secret' => 'client-secret',
            'services.outlook.login_base_url' => 'https://login.microsoftonline.com',
            'services.outlook.base_url' => 'https://graph.microsoft.com/v1.0',
            'services.outlook.user_id' => 'shared@example.com',
            'services.outlook.calendar_id' => 'shared-calendar',
        ]);

        $eventPayloads = [];
        Http::fake(function ($request) use (&$eventPayloads) {
            if (str_contains($request->url(), 'login.microsoftonline.com')) {
                return Http::response(['access_token' => 'graph-token']);
            }

            if ($request->method() === 'POST' && str_ends_with($request->url(), '/events')) {
                $eventPayloads[] = json_decode($request->body(), true);

                return Http::response([
                    'id' => 'outlook-event-'.count($eventPayloads),
                    'webLink' => 'https://outlook.office.com/event',
                ], 201);
            }

            return Http::response(['value' => []]);
        });

        $consultation = Consultation::with(['type', 'professional', 'participants'])
            ->where('booking_number', 'SAMPLE-04')
            ->firstOrFail();
        $consultation->update([
            'status' => 'scheduled',
            'payment_status' => 'paid',
            'timezone' => 'Asia/Kolkata',
            'starts_at' => '2026-08-28 12:45:00',
            'ends_at' => '2026-08-28 13:00:00',
        ]);
        $consultation->participants()->get()->each(function ($participant) use ($consultation) {
            app(QuestionnaireWorkflowService::class)
                ->ensureSubmission($consultation, $participant)
                ->update([
                    'status' => 'submitted',
                    'submitted_at' => now(),
                    'agreement_accepted' => true,
                    'agreement_accepted_at' => now(),
                ]);
        });

        $participant = $consultation->participants()->where('is_primary', true)->firstOrFail();
        $participant->update([
            'scheduling_status' => 'scheduled',
            'scheduled_starts_at' => '2026-08-28 12:45:00',
            'scheduled_ends_at' => '2026-08-28 13:00:00',
            'scheduled_timezone' => 'Asia/Kolkata',
        ]);

        $outlook = app(OutlookCalendarClient::class);
        $outlook->syncConsultation($consultation->refresh()->load(['type', 'professional', 'questionnaireSubmissions']), 'timezone_consultation_sync');
        $outlook->syncParticipantSlot($participant->refresh()->load(['consultation.type', 'consultation.professional']), 'timezone_participant_sync');

        $this->assertNotEmpty($eventPayloads);
        foreach ($eventPayloads as $payload) {
            $this->assertSame('2026-08-28T12:45:00', $payload['start']['dateTime']);
            $this->assertSame('2026-08-28T13:00:00', $payload['end']['dateTime']);
            $this->assertSame('India Standard Time', $payload['start']['timeZone']);
            $this->assertSame('India Standard Time', $payload['end']['timeZone']);
            $this->assertStringNotContainsString('SMC-CONSULTATION', $payload['body']['content']);
            $this->assertSame(
                'String {66f5a359-4659-4f37-9155-f5af87172f73} Name SMCTrackingId',
                $payload['singleValueExtendedProperties'][0]['id']
            );
            $this->assertStringStartsWith('SMC-CONSULTATION', $payload['singleValueExtendedProperties'][0]['value']);
        }
    }

    public function test_outlook_event_payloads_include_the_correct_client_name_and_phone(): void
    {
        $this->seed();
        config([
            'services.outlook.enabled' => true,
            'services.outlook.tenant_id' => 'tenant-id',
            'services.outlook.client_id' => 'client-id',
            'services.outlook.client_secret' => 'client-secret',
            'services.outlook.login_base_url' => 'https://login.microsoftonline.com',
            'services.outlook.base_url' => 'https://graph.microsoft.com/v1.0',
            'services.outlook.user_id' => 'shared@example.com',
            'services.outlook.calendar_id' => 'shared-calendar',
        ]);
        $eventUrl = 'https://graph.microsoft.com/v1.0/users/shared%40example.com/calendars/shared-calendar/events';
        Http::fake([
            'https://login.microsoftonline.com/tenant-id/oauth2/v2.0/token' => Http::response(['access_token' => 'graph-token']),
            $eventUrl => Http::sequence()
                ->push(['id' => 'regular-event'], 201)
                ->push(['id' => 'intro-primary-event'], 201)
                ->push(['id' => 'intro-guest-event'], 201),
        ]);

        $outlook = app(OutlookCalendarClient::class);
        $consultation = Consultation::with('type')
            ->where('booking_number', 'SAMPLE-04')
            ->firstOrFail();
        $consultation->update([
            'primary_first_name' => 'Primary',
            'primary_last_name' => 'Client',
            'primary_phone_country' => '+1',
            'primary_phone' => '(555) 010-4400',
        ]);

        $outlook->syncBookingHold($consultation->refresh());

        $freeIntro = Consultation::with(['type', 'participants'])
            ->where('booking_number', 'SAMPLE-01')
            ->firstOrFail();
        $participant = $freeIntro->participants->firstOrFail();
        $participant->update([
            'first_name' => 'Intro',
            'last_name' => 'Caller',
            'phone_country' => '+1',
            'phone' => '(555) 010-1500',
            'scheduling_status' => 'scheduled',
            'scheduled_starts_at' => $freeIntro->starts_at,
            'scheduled_ends_at' => $freeIntro->ends_at,
            'scheduled_timezone' => $freeIntro->timezone,
        ]);

        $guest = $freeIntro->participants()->create([
            'first_name' => 'Guest',
            'last_name' => 'Caller',
            'email' => 'intro.guest@example.test',
            'phone_country' => '+1',
            'phone' => '(555) 010-1600',
            'scheduling_status' => 'scheduled',
            'scheduled_starts_at' => $freeIntro->starts_at->copy()->addHour(),
            'scheduled_ends_at' => $freeIntro->ends_at->copy()->addHour(),
            'scheduled_timezone' => $freeIntro->timezone,
        ]);

        $outlook->syncParticipantSlot($participant->refresh());
        $outlook->syncParticipantSlot($guest);

        $requests = Http::recorded(fn ($request) => $request->method() === 'POST' && $request->url() === $eventUrl);
        $this->assertCount(3, $requests);
        $subjects = $requests->map(fn ($pair) => $pair[0]['subject'])->values()->all();
        $this->assertSame([
            '[HOLD] '.$consultation->booking_number.' - '.$consultation->type->name.' - Primary Client',
            $freeIntro->booking_number.' - '.$freeIntro->type->name.' - Intro Caller',
            $freeIntro->booking_number.' - '.$freeIntro->type->name.' - Guest Caller',
        ], $subjects);
        [$regularBody, $primaryBody, $guestBody] = $requests
            ->map(fn ($pair) => $pair[0]['body']['content'])->values()->all();

        $this->assertStringContainsString('Primary Client: Primary Client', $regularBody);
        $this->assertStringContainsString('Phone: +1 (555) 010-4400', $regularBody);
        $this->assertStringContainsString('Client: Intro Caller', $primaryBody);
        $this->assertStringContainsString('Phone: +1 (555) 010-1500', $primaryBody);
        $this->assertStringNotContainsString('010-1600', $primaryBody);
        $this->assertStringContainsString('Client: Guest Caller', $guestBody);
        $this->assertStringContainsString('Phone: +1 (555) 010-1600', $guestBody);
        $this->assertStringNotContainsString('010-1500', $guestBody);
    }
}
