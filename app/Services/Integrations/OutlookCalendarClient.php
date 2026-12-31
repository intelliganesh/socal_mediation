<?php

namespace App\Services\Integrations;

use App\Exceptions\OutlookAvailabilityUnavailableException;
use App\Models\Consultation;
use App\Models\ConsultationParticipant;
use App\Models\ExternalCalendarEvent;
use App\Models\QuestionnaireSubmission;
use App\Services\QuestionnaireTemplateService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class OutlookCalendarClient
{
    private const SYNC_WINDOW_MONTHS = 4;

    private const CONSULTATION_MARKER = 'SMC-CONSULTATION:';

    private const PARTICIPANT_MARKER = 'SMC-CONSULTATION-PARTICIPANT:';

    private const TRACKING_PROPERTY_ID = 'String {66f5a359-4659-4f37-9155-f5af87172f73} Name SMCTrackingId';

    /** Only the event fields the sync uses; descriptions and attendees are not downloaded. */
    private const CALENDAR_VIEW_FIELDS = 'id,subject,start,end,showAs,isCancelled,webLink,createdDateTime,lastModifiedDateTime,changeKey';

    private const ACTIVE_CONSULTATION_STATUSES = ['scheduled', 'rescheduled', 'in_progress'];

    private const OUTLOOK_TIMEZONES = [
        'UTC' => 'UTC',
        'Asia/Kolkata' => 'India Standard Time',
        'America/Los_Angeles' => 'Pacific Standard Time',
        'America/New_York' => 'Eastern Standard Time',
        'America/Chicago' => 'Central Standard Time',
        'America/Denver' => 'Mountain Standard Time',
        'America/Phoenix' => 'US Mountain Standard Time',
    ];

    /** Events read from Outlook during the current sync, by event id. */
    private array $outlookSnapshot = [];

    /** Set while the scheduled sync runs: only then are temporary Outlook errors retried. */
    private bool $retryTransientErrors = false;

    private const SYNC_ATTEMPTS = 3;

    private const MAX_RETRY_WAIT_SECONDS = 30;

    public function __construct(
        private readonly QuestionnaireTemplateService $questionnaireTemplates,
        private readonly MicrosoftGraphTokenProvider $tokenProvider,
    ) {}

    public function syncAllConsultations(): array
    {
        $this->retryTransientErrors = true;

        try {
            $busy = $this->syncCurrentWindow();
            $future = $this->syncFutureConsultations();
        } finally {
            $this->outlookSnapshot = [];
            $this->retryTransientErrors = false;
        }

        return [
            'busy' => $busy,
            'synced' => $future['synced'],
            'deleted' => $future['deleted'],
        ];
    }

    public function syncCurrentWindow(): int
    {
        $this->assertEnabled();

        [$start, $end] = $this->rollingSyncWindow();

        return $this->syncWindow($start, $end);
    }

    public function firstBusyOverlap(
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
        ?string $ignoreConsultationId = null,
    ): ?array {
        return $this->liveBusyIntervals($startsAt, $endsAt, $ignoreConsultationId)[0] ?? null;
    }

    /**
     * Every busy Outlook interval overlapping the window, read live, earliest first.
     * Returns [] when Outlook sync is disabled.
     */
    public function liveBusyIntervals(
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
        ?string $ignoreConsultationId = null,
    ): array {
        if (! config('services.outlook.enabled')) {
            return [];
        }

        try {
            $overlaps = collect($this->calendarView($startsAt, $endsAt, true))
                ->reject(fn (array $event) => ($event['isCancelled'] ?? false)
                    || ($event['showAs'] ?? 'busy') === 'free'
                    || ($ignoreConsultationId !== null
                        && $this->consultationIdFromOutlookEvent($event) === $ignoreConsultationId))
                ->map(function (array $event) {
                    return [
                        'starts_at' => $this->graphDateTime(
                            data_get($event, 'start.dateTime'),
                            data_get($event, 'start.timeZone')
                        ),
                        'ends_at' => $this->graphDateTime(
                            data_get($event, 'end.dateTime'),
                            data_get($event, 'end.timeZone')
                        ),
                    ];
                })
                ->filter(fn (array $interval) => $interval['starts_at']->lessThan($endsAt)
                    && $interval['ends_at']->greaterThan($startsAt))
                ->sortBy(fn (array $interval) => $interval['starts_at']->timestamp)
                ->values();

            return $overlaps->all();
        } catch (OutlookAvailabilityUnavailableException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new OutlookAvailabilityUnavailableException($exception);
        }
    }

    public function syncFutureConsultations(?CarbonImmutable $from = null, ?CarbonImmutable $until = null): array
    {
        $this->assertEnabled();

        [$windowStart, $windowEnd] = $this->rollingSyncWindow();
        $deleted = $this->deleteOldDualTrackedEvents();
        $from ??= $windowStart;
        $until ??= $windowEnd;
        $fromDatabase = $from->timezone(config('app.booking_timezone'))->format('Y-m-d H:i:s');
        $untilDatabase = $until->timezone(config('app.booking_timezone'))->format('Y-m-d H:i:s');
        $consultations = Consultation::query()
            ->with(['type', 'professional', 'questionnaireSubmissions'])
            ->whereNotNull('starts_at')
            ->whereIn('status', self::ACTIVE_CONSULTATION_STATUSES)
            ->where('payment_status', 'paid')
            ->where('starts_at', '>=', $fromDatabase)
            ->where('starts_at', '<=', $untilDatabase)
            ->orderBy('starts_at')
            ->get()
            ->filter(fn (Consultation $consultation) => $this->isReadyForOutlook($consultation)
                && ! $this->isRepresentedByParticipantEvents($consultation));

        $synced = 0;
        foreach ($consultations as $consultation) {
            $this->syncConsultation($consultation, 'future_consultation_sync');
            $synced++;
        }

        $participants = ConsultationParticipant::query()
            ->with(['consultation.type', 'consultation.professional'])
            ->where('scheduling_status', 'scheduled')
            ->whereNotNull('scheduled_starts_at')
            ->where('scheduled_starts_at', '>=', $fromDatabase)
            ->where('scheduled_starts_at', '<=', $untilDatabase)
            ->whereHas('consultation', fn ($query) => $query
                ->whereIn('status', Consultation::BLOCKING_STATUSES)
                ->where('payment_status', 'paid'))
            ->whereHas('consultation.type', fn ($query) => $query->where('slug', 'socal-free-intro-call'))
            ->get();

        foreach ($participants as $participant) {
            $this->syncParticipantSlot($participant, 'future_free_intro_participant_sync');
            $synced++;
        }

        ExternalCalendarEvent::query()
            ->where('provider', 'outlook')
            ->where(function ($query) {
                $query->where('external_id', 'like', 'consultation-%')
                    ->orWhere('external_id', 'like', 'free-intro-participant-%');
            })
            ->get()
            ->each(function (ExternalCalendarEvent $event) use (&$deleted) {
                $stillExists = str_starts_with($event->external_id, 'free-intro-participant-')
                    ? $this->trackedParticipantSlotStillExists($event)
                    : $this->trackedConsultationStillExists($event);

                if ($stillExists) {
                    $this->repairMovedConsultationEvent($event);

                    return;
                }

                $this->deleteConsultationEvent($event);
                $deleted++;
            });

        return ['synced' => $synced, 'deleted' => $deleted];
    }

    /**
     * Brings Outlook up to date for one booking and its Free Intro guests, without reading
     * the whole calendar. Creates, moves or removes only that booking's events.
     *
     * @return array{event: ?ExternalCalendarEvent, synced: int, deleted: int}
     */
    public function syncBooking(Consultation $consultation, string $source = 'booking_sync'): array
    {
        $this->assertEnabled();
        $consultation->loadMissing(['type', 'professional', 'participants', 'questionnaireSubmissions']);
        $event = null;
        $deleted = 0;

        if ($this->isRepresentedByParticipantEvents($consultation) && $this->consultationStillExists($consultation->id)) {
            // Free intro calls are shown through their guests' events; only move an older booking-level event.
            $event = $this->refreshTrackedConsultationEvent($consultation, $source);
        } else {
            $hadEvent = $this->trackedConsultationEvent($consultation) !== null;
            $event = $this->syncConsultation($consultation, $source);
            $deleted += $hadEvent && $event === null ? 1 : 0;
        }

        $participantEvents = 0;
        foreach ($consultation->participants as $participant) {
            $hadEvent = ExternalCalendarEvent::query()
                ->where('provider', 'outlook')
                ->where('external_id', $this->trackedParticipantSlotExternalId($participant))
                ->exists();

            if ($this->syncParticipantSlot($participant, $source) !== null) {
                $participantEvents++;
            } elseif ($hadEvent) {
                $deleted++;
            }
        }

        return [
            'event' => $event,
            'synced' => ($event !== null ? 1 : 0) + $participantEvents,
            'deleted' => $deleted,
        ];
    }

    public function syncMonth(string $month): int
    {
        $this->assertEnabled();

        $start = CarbonImmutable::parse($month.'-01', config('app.booking_timezone'))->startOfMonth();
        $end = $start->endOfMonth();

        return $this->syncWindow($start, $end);
    }

    private function syncWindow(CarbonImmutable $start, CarbonImmutable $end): int
    {
        $count = 0;
        $activeExternalIds = [];
        $trackedEvents = ExternalCalendarEvent::query()
            ->where('provider', 'outlook')
            ->where(function ($query) {
                $query->where('external_id', 'like', 'consultation-%')
                    ->orWhere('external_id', 'like', 'free-intro-participant-%');
            })
            ->get()
            ->filter(fn (ExternalCalendarEvent $event) => filled($event->metadata['outlook_event_id'] ?? null))
            ->keyBy(fn (ExternalCalendarEvent $event) => $event->metadata['outlook_event_id']);

        $this->outlookSnapshot = [];

        foreach ($this->calendarView($start, $end) as $event) {
            if (($event['isCancelled'] ?? false) || ! ($event['showAs'] ?? null) || ($event['showAs'] ?? 'busy') === 'free') {
                continue;
            }

            $trackedEvent = $trackedEvents->get($event['id'] ?? '');
            $consultationId = $this->consultationIdFromOutlookEvent($event)
                ?? ($trackedEvent?->metadata['consultation_uuid'] ?? null);
            $participantId = $this->participantIdFromOutlookEvent($event)
                ?? ($trackedEvent?->metadata['participant_id'] ?? null);

            // Events created by another environment sharing this calendar are only busy time here.
            if (($consultationId !== null || $participantId !== null) && ! $this->isOwnedHere($event, $trackedEvent)) {
                $consultationId = $participantId = null;
            }

            if ($consultationId !== null || $participantId !== null) {
                $this->outlookSnapshot[$event['id']] = $event;
            }

            if ($consultationId !== null) {
                $stillExists = $this->consultationStillExists($consultationId);

                if (! $stillExists) {
                    $this->deleteEvent('shared', $event['id']);
                    $trackedEvent?->delete();
                }

                continue;
            }

            if ($participantId !== null) {
                $stillExists = $this->participantSlotStillExists($participantId);

                if (! $stillExists) {
                    $this->deleteEvent('shared', $event['id']);
                    $trackedEvent?->delete();
                }

                continue;
            }

            $activeExternalIds[] = $event['id'];

            ExternalCalendarEvent::updateOrCreate([
                'provider' => 'outlook',
                'external_id' => $event['id'],
            ], [
                'application' => null,
                'title' => $event['subject'] ?? 'Outlook busy event',
                'starts_at' => $this->graphDateTime(data_get($event, 'start.dateTime'), data_get($event, 'start.timeZone')),
                'ends_at' => $this->graphDateTime(data_get($event, 'end.dateTime'), data_get($event, 'end.timeZone')),
                'is_busy' => true,
                'metadata' => [
                    'outlook_web_link' => $event['webLink'] ?? null,
                    'synced_window_start' => $start->toDateString(),
                    'synced_window_end' => $end->toDateString(),
                ],
            ]);

            $count++;
        }

        ExternalCalendarEvent::query()
            ->where('provider', 'outlook')
            ->where('external_id', 'not like', 'consultation-%')
            ->where('external_id', 'not like', 'free-intro-participant-%')
            ->where('starts_at', '<', $end->format('Y-m-d H:i:s'))
            ->where('ends_at', '>', $start->format('Y-m-d H:i:s'))
            ->when($activeExternalIds !== [], fn ($query) => $query->whereNotIn('external_id', $activeExternalIds))
            ->delete();

        $this->deleteOutlookBusyRowsOutsideWindow($start, $end);

        return $count;
    }

    private function rollingSyncWindow(): array
    {
        $start = CarbonImmutable::now(config('app.booking_timezone'))->startOfDay();

        return [$start, $start->addMonths(self::SYNC_WINDOW_MONTHS)->endOfDay()];
    }

    private function deleteOutlookBusyRowsOutsideWindow(CarbonImmutable $start, CarbonImmutable $end): void
    {
        ExternalCalendarEvent::query()
            ->where('provider', 'outlook')
            ->where('external_id', 'not like', 'consultation-%')
            ->where('external_id', 'not like', 'free-intro-participant-%')
            ->where(function ($query) use ($start, $end) {
                $query->where('ends_at', '<=', $start->format('Y-m-d H:i:s'))
                    ->orWhere('starts_at', '>', $end->format('Y-m-d H:i:s'));
            })
            ->delete();
    }

    public function syncConsultation(Consultation $consultation, string $source = 'admin_manual_sync'): ?ExternalCalendarEvent
    {
        $this->assertEnabled();

        $consultation->loadMissing('questionnaireSubmissions');

        if (! $this->isReadyForOutlook($consultation)) {
            if ($this->consultationStillExists($consultation->id)) {
                return $this->refreshTrackedConsultationEvent($consultation, $source);
            }

            $this->deleteConsultationEvent($consultation);

            return null;
        }

        if ($consultation->starts_at === null || $consultation->ends_at === null) {
            throw new \DomainException('Consultation must be scheduled before syncing to Outlook.');
        }

        try {
            return $this->syncConsultationToCalendar($consultation, $source);
        } catch (\Throwable $exception) {
            throw new \RuntimeException('Outlook consultation sync failed: '.$exception->getMessage(), previous: $exception);
        }
    }

    public function syncBookingHold(Consultation $consultation, string $source = 'automatic_booking_hold'): ExternalCalendarEvent
    {
        $this->assertEnabled();
        $consultation->loadMissing(['type', 'professional']);

        if ($consultation->starts_at === null || $consultation->ends_at === null) {
            throw new \DomainException('Consultation must have a selected time before creating an Outlook hold.');
        }

        try {
            return $this->syncConsultationToCalendar($consultation, $source, true);
        } catch (\Throwable $exception) {
            throw new OutlookAvailabilityUnavailableException($exception);
        }
    }

    public function removeBookingHoldPrefix(
        Consultation $consultation,
        string $source = 'payment_completed_hold_update',
    ): ?ExternalCalendarEvent {
        $this->assertEnabled();
        $consultation->loadMissing(['type', 'professional']);

        if ($consultation->payment_status !== 'paid') {
            throw new \DomainException('Consultation payment must be complete before removing the Outlook hold prefix.');
        }

        $existing = $this->trackedConsultationEvent($consultation);

        if (! ($existing?->metadata['is_hold'] ?? false)
            || ! str_starts_with((string) $existing->title, '[HOLD] ')) {
            return null;
        }

        try {
            return $this->syncConsultationToCalendar($consultation, $source, true, false);
        } catch (\Throwable $exception) {
            throw new \RuntimeException('Outlook booking hold update failed: '.$exception->getMessage(), previous: $exception);
        }
    }

    /**
     * Updates the title and timing of the event already tracked for a booking (including a [HOLD]).
     * Never creates an event; returns null when the booking has none.
     */
    public function refreshTrackedConsultationEvent(Consultation $consultation, string $source): ?ExternalCalendarEvent
    {
        $this->assertEnabled();
        $existing = $this->trackedConsultationEvent($consultation);

        if ($existing === null
            || $consultation->starts_at === null
            || $consultation->ends_at === null) {
            return $existing;
        }

        $consultation->loadMissing(['type', 'professional']);
        $isHold = (bool) ($existing->metadata['is_hold'] ?? false);
        $showHoldPrefix = (bool) ($existing->metadata['hold_prefix_visible'] ?? $isHold);

        if ($this->hasSameTimes($existing, $consultation)
            && $existing->title === $this->consultationEventSubject($consultation, $showHoldPrefix)) {
            return $existing;
        }

        try {
            return $this->syncConsultationToCalendar(
                $consultation,
                $source,
                $isHold,
                $showHoldPrefix,
            );
        } catch (\Throwable $exception) {
            throw new \RuntimeException('Outlook event could not be moved: '.$exception->getMessage(), previous: $exception);
        }
    }

    private function repairMovedConsultationEvent(ExternalCalendarEvent $event): void
    {
        if (str_starts_with((string) $event->external_id, 'free-intro-participant-')) {
            return;
        }

        $consultation = Consultation::find($event->metadata['consultation_uuid']
            ?? $this->consultationIdFromTrackedExternalId((string) $event->external_id));

        if ($consultation !== null) {
            $this->refreshTrackedConsultationEvent($consultation, 'moved_booking_repair');
        }
    }

    private function hasSameTimes(ExternalCalendarEvent $event, Consultation $consultation): bool
    {
        foreach (['starts_at', 'ends_at'] as $attribute) {
            if (! CarbonImmutable::parse($event->getRawOriginal($attribute))
                ->equalTo(CarbonImmutable::parse($consultation->getRawOriginal($attribute)))) {
                return false;
            }
        }

        return true;
    }

    /** Free intro calls have one Outlook event per participant, so the booking needs no event of its own. */
    private function isRepresentedByParticipantEvents(Consultation $consultation): bool
    {
        return $consultation->type?->slug === 'socal-free-intro-call'
            && $consultation->participants()->where('scheduling_status', 'scheduled')->exists();
    }

    public function recreateConsultationEvent(Consultation $consultation, string $source = 'reschedule_sync'): ?ExternalCalendarEvent
    {
        $this->assertEnabled();

        return $this->syncConsultation($consultation, $source);
    }

    public function syncParticipantSlot(ConsultationParticipant $participant, string $source = 'free_intro_participant_sync'): ?ExternalCalendarEvent
    {
        $this->assertEnabled();
        $participant->loadMissing(['consultation.type', 'consultation.professional']);
        $consultation = $participant->consultation;

        if (! $this->isReadyForParticipantOutlook($participant)) {
            $this->deleteParticipantSlotEvent($participant);

            return null;
        }

        try {
            return $this->syncParticipantSlotToCalendar($participant, $source);
        } catch (\Throwable $exception) {
            throw new \RuntimeException('Outlook participant slot sync failed: '.$exception->getMessage(), previous: $exception);
        }
    }

    private function isReadyForOutlook(Consultation $consultation): bool
    {
        if (! in_array($consultation->status, self::ACTIVE_CONSULTATION_STATUSES, true)) {
            return false;
        }

        if ($consultation->payment_status !== 'paid') {
            return false;
        }

        if ($consultation->starts_at === null || $consultation->ends_at === null) {
            return false;
        }

        if (! $this->questionnaireTemplates->requiresQuestionnaire($consultation)) {
            return true;
        }

        $submissions = $consultation->relationLoaded('questionnaireSubmissions')
            ? $consultation->questionnaireSubmissions
            : $consultation->questionnaireSubmissions()->get();

        return $submissions->isNotEmpty()
            && ! $submissions->contains(function (QuestionnaireSubmission $submission) {
                return $submission->status !== 'submitted'
                    || ($this->questionnaireTemplates->requiresAgreement($submission->template_key) && ! $submission->agreement_accepted);
            });
    }

    public function createSmokeTestEvent(string $application = 'socal'): string
    {
        $this->assertEnabled();

        $start = CarbonImmutable::now(config('app.booking_timezone'))->addDays(7)->setTime(8, 0);
        $event = $this->createEvent([
            'subject' => 'Codex Outlook Sync Smoke Test',
            'body' => [
                'contentType' => 'Text',
                'content' => 'Temporary event created by Codex to verify Outlook sync credentials. Delete immediately.',
            ],
            'start' => [
                'dateTime' => $start->format('Y-m-d\TH:i:s'),
                'timeZone' => $this->outlookTimezone(config('app.booking_timezone')),
            ],
            'end' => [
                'dateTime' => $start->addMinutes(15)->format('Y-m-d\TH:i:s'),
                'timeZone' => $this->outlookTimezone(config('app.booking_timezone')),
            ],
            'showAs' => 'busy',
        ]);

        return $event['id'];
    }

    public function deleteEvent(string $application, string $eventId): void
    {
        $this->assertEnabled();
        $calendarUrl = $this->calendarUrl();

        $response = $this->graphRequest(! $this->retryTransientErrors)
            ->delete($calendarUrl.'/events/'.$eventId);

        if ($response->failed() && $response->status() !== 404) {
            throw new \RuntimeException('Outlook event deletion failed: '.$response->body());
        }
    }

    public function deleteConsultationEvent(Consultation|ExternalCalendarEvent $consultationOrEvent): void
    {
        $this->assertEnabled();

        $events = $consultationOrEvent instanceof Consultation
            ? ExternalCalendarEvent::query()
                ->where('provider', 'outlook')
                ->where(function ($query) use ($consultationOrEvent) {
                    $legacyExternalId = 'consultation-'.$consultationOrEvent->id;

                    $query->where('external_id', $legacyExternalId)
                        ->orWhere('external_id', 'like', $legacyExternalId.'-%')
                        ->orWhere('metadata->consultation_uuid', $consultationOrEvent->id);
                })
                ->get()
            : collect([$consultationOrEvent]);

        $errors = [];
        foreach ($events as $event) {
            try {
                $this->deleteTrackedConsultationEvent($event);
            } catch (\Throwable $exception) {
                $errors[] = Str::headline((string) $event->application).': '.$exception->getMessage();
            }
        }

        if ($errors !== []) {
            throw new \RuntimeException('Outlook consultation deletion failed for '.implode(' | ', $errors));
        }
    }

    private function syncConsultationToCalendar(
        Consultation $consultation,
        string $source,
        bool $isHold = false,
        ?bool $showHoldPrefix = null,
    ): ExternalCalendarEvent {
        $showHoldPrefix ??= $isHold;
        $payload = $this->consultationEventPayload($consultation, $showHoldPrefix);
        $externalId = $this->trackedConsultationExternalId($consultation);
        $existing = $this->trackedConsultationEvent($consultation);

        if ($existing && $existing->external_id !== $externalId) {
            $existing->update(['external_id' => $externalId]);
        }

        $event = $this->upsertEvent($existing, $payload);

        return ExternalCalendarEvent::updateOrCreate([
            'provider' => 'outlook',
            'external_id' => $externalId,
        ], [
            'professional_id' => $consultation->professional_id,
            'application' => $consultation->application,
            'title' => $payload['subject'],
            'starts_at' => $consultation->starts_at,
            'ends_at' => $consultation->ends_at,
            'is_busy' => true,
            'metadata' => [
                'consultation_uuid' => $consultation->id,
                'consultation_application' => $consultation->application,
                'calendar_application' => 'shared',
                'outlook_event_id' => $event['id'] ?? null,
                'outlook_web_link' => $event['webLink'] ?? null,
                'outlook_response' => $this->eventResponsePayload($event),
                'source' => $source,
                'is_hold' => $isHold,
                'hold_prefix_visible' => $showHoldPrefix,
                'payload_hash' => $this->payloadHash($payload),
                'synced_at' => now()->toIso8601String(),
            ],
        ]);
    }

    private function trackedConsultationEvent(Consultation $consultation): ?ExternalCalendarEvent
    {
        $externalId = $this->trackedConsultationExternalId($consultation);
        $existing = ExternalCalendarEvent::query()
            ->where('provider', 'outlook')
            ->where('external_id', $externalId)
            ->first();

        if ($existing) {
            return $existing;
        }

        return ExternalCalendarEvent::query()
            ->where('provider', 'outlook')
            ->where('metadata->consultation_uuid', $consultation->id)
            ->whereNull('metadata->participant_id')
            ->whereNotNull('metadata->outlook_event_id')
            ->first();
    }

    private function syncParticipantSlotToCalendar(ConsultationParticipant $participant, string $source): ExternalCalendarEvent
    {
        $payload = $this->participantSlotEventPayload($participant);
        $externalId = $this->trackedParticipantSlotExternalId($participant);
        $existing = ExternalCalendarEvent::query()
            ->where('provider', 'outlook')
            ->where('external_id', $externalId)
            ->first();

        $event = $this->upsertEvent($existing, $payload);

        $consultation = $participant->consultation;

        return ExternalCalendarEvent::updateOrCreate([
            'provider' => 'outlook',
            'external_id' => $externalId,
        ], [
            'professional_id' => $consultation->professional_id,
            'application' => $consultation->application,
            'title' => $payload['subject'],
            'starts_at' => $participant->scheduled_starts_at,
            'ends_at' => $participant->scheduled_ends_at,
            'is_busy' => true,
            'metadata' => [
                'consultation_uuid' => $consultation->id,
                'participant_id' => $participant->id,
                'payload_hash' => $this->payloadHash($payload),
                'consultation_application' => $consultation->application,
                'calendar_application' => 'shared',
                'outlook_event_id' => $event['id'] ?? null,
                'outlook_web_link' => $event['webLink'] ?? null,
                'outlook_response' => $this->eventResponsePayload($event),
                'source' => $source,
                'synced_at' => now()->toIso8601String(),
            ],
        ]);
    }

    private function deleteTrackedConsultationEvent(ExternalCalendarEvent $event): void
    {
        $outlookEventId = $event->metadata['outlook_event_id'] ?? null;
        if ($outlookEventId) {
            $this->deleteEvent((string) ($event->application ?? 'shared'), $outlookEventId);
        }

        $event->delete();
    }

    private function trackedConsultationExternalId(Consultation $consultation): string
    {
        return 'consultation-'.$consultation->id;
    }

    private function trackedParticipantSlotExternalId(ConsultationParticipant $participant): string
    {
        return 'free-intro-participant-'.$participant->id;
    }

    private function calendarView(CarbonImmutable $start, CarbonImmutable $end, bool $liveCheck = false): array
    {
        $calendarUrl = $this->calendarUrl();
        $events = [];
        $windowQuery = [
            'startDateTime' => $start->toIso8601String(),
            'endDateTime' => $end->toIso8601String(),
            '$select' => self::CALENDAR_VIEW_FIELDS,
            '$expand' => "singleValueExtendedProperties(\$filter=id eq '".self::TRACKING_PROPERTY_ID."')",
        ];
        $nextUrl = $this->calendarViewUrl($calendarUrl.'/calendarView', $windowQuery + ['$top' => 100]);

        do {
            $response = $this->graphRequest($liveCheck)
                ->get($nextUrl);

            if ($response->failed()) {
                throw new \RuntimeException('Outlook calendar view sync failed: '.$response->body());
            }

            $payload = $response->json();
            $events = array_merge($events, $payload['value'] ?? []);
            $nextUrl = isset($payload['@odata.nextLink'])
                ? $this->calendarViewUrl($payload['@odata.nextLink'], $windowQuery)
                : null;
        } while (filled($nextUrl));

        return $events;
    }

    private function calendarViewUrl(string $url, array $query): string
    {
        $parts = parse_url($url);
        parse_str($parts['query'] ?? '', $existingQuery);

        foreach ($query as $key => $value) {
            $existingQuery[$key] ??= $value;
        }

        $scheme = isset($parts['scheme']) ? $parts['scheme'].'://' : '';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = $parts['path'] ?? '';
        $fragment = isset($parts['fragment']) ? '#'.$parts['fragment'] : '';

        return $scheme.$host.$port.$path.'?'.http_build_query($existingQuery, '', '&', PHP_QUERY_RFC3986).$fragment;
    }

    private function graphRequest(bool $liveCheck = true): PendingRequest
    {
        $connectTimeout = $liveCheck
            ? (int) config('services.outlook.live_connect_timeout_seconds', 2)
            : (int) config('services.outlook.sync_connect_timeout_seconds', 10);
        $timeout = $liveCheck
            ? (int) config('services.outlook.live_timeout_seconds', 5)
            : (int) config('services.outlook.sync_timeout_seconds', 120);

        $request = Http::withToken($this->tokenProvider->accessToken())
            ->acceptJson()
            ->connectTimeout($connectTimeout)
            ->timeout($timeout);

        // Live booking checks never retry: clients are waiting and the booking fails closed instead.
        if (! $liveCheck && $this->retryTransientErrors) {
            $request = $request->retry(
                self::SYNC_ATTEMPTS,
                fn (int $attempt, \Throwable $exception) => $this->retryWaitMilliseconds($attempt, $exception),
                fn (\Throwable $exception) => $this->isTransientGraphError($exception),
                throw: false,
            );
        }

        return $request;
    }

    private function isTransientGraphError(\Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        if (! $exception instanceof RequestException) {
            return false;
        }

        $status = $exception->response->status();

        return $status === 429 || in_array($status, [500, 502, 503, 504], true);
    }

    /** Honours Graph's Retry-After (capped), otherwise waits 1 then 2 seconds. */
    private function retryWaitMilliseconds(int $attempt, \Throwable $exception): int
    {
        $retryAfter = $exception instanceof RequestException ? $exception->response->header('Retry-After') : '';

        if (is_numeric($retryAfter)) {
            return (int) min(self::MAX_RETRY_WAIT_SECONDS, max(0, (int) $retryAfter)) * 1000;
        }

        return 1000 * (2 ** ($attempt - 1));
    }

    private function createEvent(array $payload): array
    {
        $calendarUrl = $this->calendarUrl();

        // A stable id per create lets Outlook drop a duplicate if a retried request already succeeded.
        $response = $this->graphRequest(! $this->retryTransientErrors)
            ->post($calendarUrl.'/events', $payload + ['transactionId' => (string) Str::uuid()]);

        if ($response->failed()) {
            throw new \RuntimeException('Outlook event creation failed: '.$response->body());
        }

        return $response->json();
    }

    private function patchEvent(string $eventId, array $payload): array
    {
        $calendarUrl = $this->calendarUrl();

        $response = $this->graphRequest(! $this->retryTransientErrors)
            ->patch($calendarUrl.'/events/'.$eventId, $payload);

        if ($response->failed()) {
            throw new \RuntimeException('Outlook event update failed: '.$response->body());
        }

        return $response->json();
    }

    public function consultationEventPayload(Consultation $consultation, bool $isHold = false): array
    {
        $timezone = $consultation->timezone ?: config('app.booking_timezone');
        $isFreeIntro = $consultation->type->slug === 'socal-free-intro-call';
        $body = $this->contactBody(
            $consultation->description ?: 'Consultation booking',
            $isFreeIntro ? 'Client' : 'Primary Client',
            trim($consultation->primary_first_name.' '.$consultation->primary_last_name),
            $consultation->primary_email,
            $consultation->primary_phone_country,
            $consultation->primary_phone,
        );
        $outlookTimezone = $this->outlookTimezone($timezone);

        return [
            'subject' => $this->consultationEventSubject($consultation, $isHold),
            'body' => [
                'contentType' => 'Text',
                'content' => $body,
            ],
            'start' => [
                'dateTime' => $this->storedLocalDateTime($consultation, 'starts_at', $timezone),
                'timeZone' => $outlookTimezone,
            ],
            'end' => [
                'dateTime' => $this->storedLocalDateTime($consultation, 'ends_at', $timezone),
                'timeZone' => $outlookTimezone,
            ],
            'showAs' => 'busy',
            'singleValueExtendedProperties' => [[
                'id' => self::TRACKING_PROPERTY_ID,
                'value' => $this->trackingValue(self::CONSULTATION_MARKER.$consultation->id),
            ]],
        ];
    }

    private function consultationEventSubject(Consultation $consultation, bool $isHold): string
    {
        $clientName = trim($consultation->primary_first_name.' '.$consultation->primary_last_name) ?: 'Client';

        return ($isHold ? '[HOLD] ' : '').$this->bookingEventSubject($consultation, $clientName);
    }

    private function bookingEventSubject(Consultation $consultation, string $participantName): string
    {
        return $consultation->booking_number.' - '.$consultation->type->name.' - '.$participantName;
    }

    public function participantSlotEventPayload(ConsultationParticipant $participant): array
    {
        $participant->loadMissing(['consultation.type']);
        $consultation = $participant->consultation;
        $timezone = $participant->scheduled_timezone ?: $consultation->timezone ?: config('app.booking_timezone');
        $participantName = trim($participant->first_name.' '.$participant->last_name) ?: 'Participant';
        $body = $this->contactBody(
            $consultation->description ?: 'Free intro call',
            'Client',
            $participantName,
            $participant->email,
            $participant->phone_country,
            $participant->phone,
        );
        $outlookTimezone = $this->outlookTimezone($timezone);

        return [
            'subject' => $this->bookingEventSubject($consultation, $participantName),
            'body' => [
                'contentType' => 'Text',
                'content' => $body,
            ],
            'start' => [
                'dateTime' => $this->storedLocalDateTime($participant, 'scheduled_starts_at', $timezone),
                'timeZone' => $outlookTimezone,
            ],
            'end' => [
                'dateTime' => $this->storedLocalDateTime($participant, 'scheduled_ends_at', $timezone),
                'timeZone' => $outlookTimezone,
            ],
            'showAs' => 'busy',
            'singleValueExtendedProperties' => [[
                'id' => self::TRACKING_PROPERTY_ID,
                'value' => $this->trackingValue(self::PARTICIPANT_MARKER.$participant->id),
            ]],
        ];
    }

    private function contactBody(
        string $description,
        string $clientLabel,
        ?string $clientName,
        ?string $email,
        ?string $phoneCountry,
        ?string $phone,
    ): string {
        $lines = [trim($description)];
        $clientName = trim((string) $clientName);
        $phoneNumber = trim(implode(' ', array_filter([
            trim((string) $phoneCountry),
            trim((string) $phone),
        ])));

        if ($clientName !== '') {
            $lines[] = $clientLabel.': '.$clientName;
        }

        if (filled($email)) {
            $lines[] = 'Email: '.trim((string) $email);
        }

        if ($phoneNumber !== '') {
            $lines[] = 'Phone: '.$phoneNumber;
        }

        return implode(PHP_EOL, $lines);
    }

    private function storedLocalDateTime(Model $model, string $attribute, string $timezone): string
    {
        $rawValue = $model->getRawOriginal($attribute);

        if (filled($rawValue)) {
            return CarbonImmutable::parse($rawValue, config('app.booking_timezone'))->format('Y-m-d\TH:i:s');
        }

        return CarbonImmutable::parse($model->getAttribute($attribute), $timezone)->format('Y-m-d\TH:i:s');
    }

    private function outlookTimezone(string $timezone): string
    {
        return self::OUTLOOK_TIMEZONES[$timezone] ?? $timezone;
    }

    private function deleteParticipantSlotEvent(ConsultationParticipant $participant): void
    {
        ExternalCalendarEvent::query()
            ->where('provider', 'outlook')
            ->where(function ($query) use ($participant) {
                $query->where('external_id', 'free-intro-participant-'.$participant->id)
                    ->orWhere('external_id', 'like', 'free-intro-participant-'.$participant->id.'-%')
                    ->orWhere('metadata->participant_id', $participant->id);
            })
            ->get()
            ->each(fn (ExternalCalendarEvent $event) => $this->deleteTrackedConsultationEvent($event));
    }

    private function trackedConsultationStillExists(ExternalCalendarEvent $event): bool
    {
        $consultationId = $event->metadata['consultation_uuid']
            ?? $this->consultationIdFromTrackedExternalId((string) $event->external_id);

        return $this->consultationStillExists($consultationId);
    }

    /** An event stays in Outlook for as long as its booking blocks the calendar. */
    private function consultationStillExists(?string $consultationId): bool
    {
        if (blank($consultationId)) {
            return false;
        }

        return Consultation::query()
            ->whereKey($consultationId)
            ->whereNotNull('starts_at')
            ->whereNotNull('ends_at')
            ->whereIn('status', Consultation::BLOCKING_STATUSES)
            ->exists();
    }

    private function trackedParticipantSlotStillExists(ExternalCalendarEvent $event): bool
    {
        $participantId = $event->metadata['participant_id']
            ?? $this->participantIdFromTrackedExternalId((string) $event->external_id);

        return $this->participantSlotStillExists($participantId);
    }

    private function consultationIdFromTrackedExternalId(string $externalId): ?string
    {
        if (preg_match('/^consultation-([0-9a-f-]{36})(?:-(?:socal|legal))?$/i', $externalId, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    private function participantIdFromTrackedExternalId(string $externalId): ?int
    {
        if (preg_match('/^free-intro-participant-([0-9]+)(?:-(?:socal|legal))?$/', $externalId, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    private function participantSlotStillExists(null|int|string $participantId): bool
    {
        if (blank($participantId)) {
            return false;
        }

        return ConsultationParticipant::query()
            ->with(['consultation.type'])
            ->whereKey($participantId)
            ->where('scheduling_status', 'scheduled')
            ->whereNotNull('scheduled_starts_at')
            ->whereNotNull('scheduled_ends_at')
            ->get()
            ->contains(fn (ConsultationParticipant $participant) => $this->isReadyForParticipantOutlook($participant));
    }

    private function isReadyForParticipantOutlook(ConsultationParticipant $participant): bool
    {
        $consultation = $participant->consultation;

        return $consultation?->type?->slug === 'socal-free-intro-call'
            && in_array($consultation->status, Consultation::BLOCKING_STATUSES, true)
            && $consultation->payment_status === 'paid'
            && $participant->scheduling_status === 'scheduled'
            && $participant->scheduled_starts_at !== null
            && $participant->scheduled_ends_at !== null;
    }

    private function consultationIdFromOutlookEvent(array $event): ?string
    {
        $trackingValue = (string) $this->trackingValueFromOutlookEvent($event);

        if (! preg_match('/'.preg_quote(self::CONSULTATION_MARKER, '/').'([0-9a-f-]{36})/i', $trackingValue, $matches)) {
            return null;
        }

        return $matches[1];
    }

    private function participantIdFromOutlookEvent(array $event): ?int
    {
        $trackingValue = (string) $this->trackingValueFromOutlookEvent($event);

        if (! preg_match('/'.preg_quote(self::PARTICIPANT_MARKER, '/').'([0-9]+)/', $trackingValue, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    private function syncOwner(): string
    {
        return (string) (config('services.outlook.sync_owner')
            ?: parse_url((string) config('app.url'), PHP_URL_HOST)
            ?: 'default');
    }

    private function trackingValue(string $marker): string
    {
        return $marker.'|owner='.$this->syncOwner();
    }

    /** Older events carry no owner: treat them as ours only if this database tracks them. */
    private function isOwnedHere(array $event, ?ExternalCalendarEvent $trackedEvent): bool
    {
        if (preg_match('/\|owner=(.+)$/', (string) $this->trackingValueFromOutlookEvent($event), $matches) === 1) {
            return $matches[1] === $this->syncOwner();
        }

        return $trackedEvent !== null;
    }

    /** Creates or updates an event, skipping the update when Outlook already matches. */
    private function upsertEvent(?ExternalCalendarEvent $existing, array $payload): array
    {
        $eventId = $existing?->metadata['outlook_event_id'] ?? null;

        if (! $eventId) {
            return $this->createEvent($payload);
        }

        if ($this->isUnchanged($eventId, $existing, $payload)) {
            return $this->outlookSnapshot[$eventId];
        }

        try {
            return $this->patchEvent($eventId, $payload);
        } catch (\RuntimeException $exception) {
            if (! str_contains($exception->getMessage(), '"ErrorItemNotFound"')) {
                throw $exception;
            }

            return $this->createEvent($payload);
        }
    }

    private function isUnchanged(string $eventId, ExternalCalendarEvent $existing, array $payload): bool
    {
        $current = $this->outlookSnapshot[$eventId] ?? null;

        if ($current === null || ($existing->metadata['payload_hash'] ?? null) !== $this->payloadHash($payload)) {
            return false;
        }

        foreach (['start', 'end'] as $edge) {
            $inOutlook = $this->graphDateTime(data_get($current, $edge.'.dateTime'), data_get($current, $edge.'.timeZone'));
            $wanted = CarbonImmutable::parse(
                $payload[$edge]['dateTime'],
                array_search($payload[$edge]['timeZone'], self::OUTLOOK_TIMEZONES, true) ?: $payload[$edge]['timeZone']
            );

            if (! $inOutlook->equalTo($wanted)) {
                return false;
            }
        }

        return ($current['subject'] ?? null) === $payload['subject']
            && ($current['showAs'] ?? null) === $payload['showAs']
            && $this->trackingValueFromOutlookEvent($current) === $payload['singleValueExtendedProperties'][0]['value'];
    }

    private function payloadHash(array $payload): string
    {
        return hash('sha256', json_encode($payload));
    }

    private function trackingValueFromOutlookEvent(array $event): ?string
    {
        $properties = data_get($event, 'singleValueExtendedProperties', []);

        foreach ($properties as $property) {
            if (($property['id'] ?? null) === self::TRACKING_PROPERTY_ID && filled($property['value'] ?? null)) {
                return (string) $property['value'];
            }
        }

        return null;
    }

    private function eventResponsePayload(array $event): array
    {
        return [
            'id' => $event['id'] ?? null,
            'webLink' => $event['webLink'] ?? null,
            'subject' => $event['subject'] ?? null,
            'showAs' => $event['showAs'] ?? null,
            'start' => $event['start'] ?? null,
            'end' => $event['end'] ?? null,
            'createdDateTime' => $event['createdDateTime'] ?? null,
            'lastModifiedDateTime' => $event['lastModifiedDateTime'] ?? null,
            'changeKey' => $event['changeKey'] ?? null,
            'singleValueExtendedProperties' => $event['singleValueExtendedProperties'] ?? null,
        ];
    }

    private function calendarUrl(): string
    {
        $userId = config('services.outlook.user_id');
        $calendarId = config('services.outlook.calendar_id');

        if (blank($userId)) {
            throw new \DomainException('Outlook user id is not configured.');
        }

        $baseUrl = rtrim(config('services.outlook.base_url'), '/');
        $userPath = $baseUrl.'/users/'.rawurlencode($userId);

        if (blank($calendarId)) {
            return $userPath.'/calendar';
        }

        return $userPath.'/calendars/'.rawurlencode($calendarId);
    }

    private function deleteOldDualTrackedEvents(): int
    {
        $deleted = 0;

        ExternalCalendarEvent::query()
            ->where('provider', 'outlook')
            ->where(function ($query) {
                $query->where('external_id', 'like', 'consultation-%-socal')
                    ->orWhere('external_id', 'like', 'consultation-%-legal')
                    ->orWhere('external_id', 'like', 'free-intro-participant-%-socal')
                    ->orWhere('external_id', 'like', 'free-intro-participant-%-legal');
            })
            ->get()
            ->filter(fn (ExternalCalendarEvent $event) => $this->isOldDualTrackedEvent($event))
            ->each(function (ExternalCalendarEvent $event) use (&$deleted) {
                $this->deleteTrackedConsultationEvent($event);
                $deleted++;
            });

        return $deleted;
    }

    private function isOldDualTrackedEvent(ExternalCalendarEvent $event): bool
    {
        return preg_match('/^consultation-[0-9a-f-]{36}-(socal|legal)$/i', (string) $event->external_id) === 1
            || preg_match('/^free-intro-participant-[0-9]+-(socal|legal)$/', (string) $event->external_id) === 1;
    }

    private function graphDateTime(?string $dateTime, ?string $timezone): CarbonImmutable
    {
        try {
            return CarbonImmutable::parse($dateTime, $timezone ?: config('app.booking_timezone'))
                ->timezone(config('app.booking_timezone'));
        } catch (\Throwable) {
            return CarbonImmutable::parse($dateTime, config('app.booking_timezone'));
        }
    }

    private function assertEnabled(): void
    {
        if (! config('services.outlook.enabled')) {
            throw new \DomainException('Outlook sync is disabled.');
        }
    }
}
