<?php

namespace App\Services;

use App\Models\Consultation;
use App\Services\Integrations\OutlookCalendarClient;
use App\Services\Integrations\ZoomClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ConsultationRescheduleService
{
    private const FREE_INTRO_SLUG = 'socal-free-intro-call';

    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly ZoomClient $zoom,
        private readonly AdminZoomNotificationService $zoomNotifications,
        private readonly OutlookCalendarClient $outlook,
        private readonly QuestionnaireWorkflowService $questionnaires,
        private readonly BookingDateTimeService $bookingDateTimes,
        private readonly RescheduleNotificationService $rescheduleNotifications,
        private readonly AdminNewConsultationNotificationService $adminNotifications,
        private readonly BookingLockService $bookingLocks,
    ) {}

    public function reschedule(Consultation $consultation, array $data, string $source = 'api_reschedule'): Consultation
    {
        [$startsAt, $timezone] = $this->bookingDateTimes->startsAtFromRequest($data['starts_at']);
        $professionalId = $data['professional_id'] ?? $consultation->professional_id;
        $oldStartsAt = $consultation->starts_at?->toImmutable();
        $oldEndsAt = $consultation->ends_at?->toImmutable();

        $consultation = $this->reserveSlot(
            $consultation,
            $startsAt,
            ['draft', 'cancelled', 'completed'],
            'Only active bookings can be rescheduled.',
            ['professional_id' => $professionalId, 'timezone' => $timezone],
        );

        $consultation->integrationLogs()->create([
            'provider' => 'api',
            'action' => $source,
            'status' => 'rescheduled',
            'request_payload' => [
                'old_starts_at' => $oldStartsAt?->toIso8601String(),
                'old_ends_at' => $oldEndsAt?->toIso8601String(),
                'starts_at' => $startsAt->toIso8601String(),
                'timezone' => $timezone,
                'professional_id' => $professionalId,
            ],
            'message' => 'Consultation rescheduled.',
        ]);

        // The new time is saved from here on, so a failed email or calendar call must not report the reschedule as failed.
        $consultation->load(['type', 'participants', 'questionnaireSubmissions']);

        if ($this->questionnaires->isReadyForMeetingRelease($consultation)) {
            if ($consultation->consultation_mode === 'online') {
                $this->regenerateZoomLink($consultation, $source);
            } else {
                $this->rescheduleNotifications->sendReadyConfirmation($consultation, $source);
                $consultation->update(['status' => 'scheduled']);
            }

            $this->recreateOutlookEvent($consultation->refresh()->load(['type', 'professional']), $source);
        } else {
            $this->moveTrackedOutlookEvent($consultation, $source.'_outlook_sync');
            $this->clearZoomLink($consultation->refresh(), $source);
            $this->attemptNotification(
                $consultation,
                $source.'_next_steps',
                fn () => $this->rescheduleNotifications->sendPendingNextSteps($consultation->refresh(), $source)
            );

            $consultation->integrationLogs()->create([
                'provider' => 'zoom',
                'action' => $source.'_zoom_link',
                'status' => 'skipped',
                'message' => 'Zoom link regeneration was skipped because required questionnaire steps are not complete.',
            ]);
        }

        $this->attemptNotification(
            $consultation,
            'admin_consultation_rescheduled',
            fn () => $this->adminNotifications->sendForReschedule($consultation->refresh(), $oldStartsAt, $startsAt)
        );

        return $consultation->refresh()->load(['type', 'professional', 'participants', 'paymentRequests', 'questionnaireSubmissions']);
    }

    /**
     * Moves a booking to a new time. The availability check and the save happen under the same
     * lock, so no other booking can take the slot in between.
     */
    public function reserveSlot(
        Consultation $consultation,
        CarbonImmutable $startsAt,
        array $lockedStatuses,
        string $lockedMessage,
        array $attributes = [],
    ): Consultation {
        $this->assertCanMove($consultation, $lockedStatuses, $lockedMessage);
        $type = $consultation->type;
        $previousStart = $consultation->getRawOriginal('starts_at');

        return $this->bookingLocks->forDay($startsAt, function () use ($consultation, $startsAt, $type, $previousStart, $lockedStatuses, $lockedMessage, $attributes) {
            $this->availability->assertAvailable(
                $type,
                $startsAt,
                $attributes['professional_id'] ?? $consultation->professional_id,
                $consultation->id,
                checkLiveOutlook: true,
            );

            return DB::transaction(function () use ($consultation, $startsAt, $type, $previousStart, $lockedStatuses, $lockedMessage, $attributes) {
                $consultation = Consultation::query()->lockForUpdate()->findOrFail($consultation->id);
                $this->assertCanMove($consultation, $lockedStatuses, $lockedMessage);

                if ($consultation->getRawOriginal('starts_at') !== $previousStart) {
                    throw new \DomainException('This booking was changed by another request. Please refresh and try again.');
                }

                $endsAt = $startsAt->addMinutes($type->duration_minutes);

                $consultation->update($attributes + [
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'status' => $this->statusAfterReschedule($consultation),
                ]);

                if ($type->slug === self::FREE_INTRO_SLUG) {
                    // The primary client's own call slot is stored separately and also blocks the calendar.
                    $consultation->participants()
                        ->where('is_primary', true)
                        ->where('scheduling_status', 'scheduled')
                        ->first()
                        ?->update([
                            'scheduled_starts_at' => $startsAt,
                            'scheduled_ends_at' => $endsAt,
                        ]);
                }

                return $consultation->refresh();
            });
        });
    }

    /**
     * Makes a cancelled, completed or draft booking active again, only if its slot is still free.
     */
    public function reclaimSlot(Consultation $consultation, string $status): void
    {
        $startsAt = $this->storedDateTime($consultation, 'starts_at');
        $endsAt = $this->storedDateTime($consultation, 'ends_at');

        if ($startsAt === null || $endsAt === null || $endsAt->isPast()) {
            return;
        }

        $this->bookingLocks->forDay($startsAt, function () use ($consultation, $status, $startsAt, $endsAt) {
            $this->availability->assertNoOverlap(
                $startsAt,
                $endsAt,
                $consultation->professional_id,
                $consultation->id,
                checkLiveOutlook: true,
            );

            $consultation->update(['status' => $status]);
        });
    }

    /** Moves the hold already in Outlook to the booking's new time. Failures are logged; the scheduled sync retries. */
    public function moveTrackedOutlookEvent(Consultation $consultation, string $action): void
    {
        $log = [
            'provider' => 'outlook',
            'action' => $action,
            'status' => 'skipped',
            'message' => 'Outlook sync was skipped because required questionnaire steps are not complete.',
        ];

        if (config('services.outlook.enabled')) {
            try {
                if ($this->outlook->refreshTrackedConsultationEvent($consultation->refresh(), $action) !== null) {
                    $log = ['status' => 'synced', 'message' => 'Outlook hold moved to the new booking time.'] + $log;
                }
            } catch (\Throwable $exception) {
                $log = ['status' => 'failed', 'message' => $exception->getMessage()] + $log;
            }
        }

        $consultation->integrationLogs()->create($log);
    }

    private function assertCanMove(Consultation $consultation, array $lockedStatuses, string $message): void
    {
        if (in_array($consultation->status, $lockedStatuses, true)) {
            throw new \DomainException($message);
        }
    }

    private function storedDateTime(Consultation $consultation, string $attribute): ?CarbonImmutable
    {
        $value = $consultation->getRawOriginal($attribute);

        return filled($value) ? CarbonImmutable::parse($value, config('app.booking_timezone')) : null;
    }

    private function attemptNotification(Consultation $consultation, string $action, \Closure $send): void
    {
        try {
            $send();
        } catch (\Throwable $exception) {
            $consultation->integrationLogs()->create([
                'provider' => 'mail',
                'action' => $action,
                'status' => 'failed',
                'message' => 'Reschedule email failed: '.$exception->getMessage(),
            ]);
        }
    }

    private function regenerateZoomLink(Consultation $consultation, string $source): void
    {
        if ($consultation->consultation_mode !== 'online') {
            $consultation->integrationLogs()->create([
                'provider' => 'zoom',
                'action' => $source.'_zoom_link',
                'status' => 'skipped',
                'message' => 'Zoom link is only regenerated for online consultations.',
            ]);

            return;
        }

        try {
            $oldMeetingId = $consultation->zoom_meeting_id;
            $meeting = $this->zoom->createMeeting($consultation);

            $consultation->update([
                'zoom_meeting_id' => $meeting['id'],
                'zoom_join_url' => $meeting['join_url'],
                'status' => 'scheduled',
            ]);

            $consultation->integrationLogs()->create([
                'provider' => 'zoom',
                'action' => $source.'_meeting',
                'status' => 'generated',
                'response_payload' => $meeting,
                'message' => 'Zoom meeting link regenerated after reschedule.',
            ]);

            $this->zoomNotifications->sendZoomLink($consultation->refresh(), $source.'_zoom_link');

            if (filled($oldMeetingId) && $oldMeetingId !== (string) $meeting['id']) {
                try {
                    $this->zoom->deleteMeeting($oldMeetingId);
                } catch (\Throwable $exception) {
                    $consultation->integrationLogs()->create([
                        'provider' => 'zoom',
                        'action' => $source.'_delete_old_meeting',
                        'status' => 'failed',
                        'message' => $exception->getMessage(),
                    ]);
                }
            }
        } catch (\Throwable $exception) {
            $consultation->integrationLogs()->create([
                'provider' => 'zoom',
                'action' => $source.'_zoom_link',
                'status' => 'failed',
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function clearZoomLink(Consultation $consultation, string $source): void
    {
        if ($consultation->consultation_mode !== 'online') {
            return;
        }

        if (filled($consultation->zoom_meeting_id)) {
            try {
                $this->zoom->deleteMeeting($consultation->zoom_meeting_id);
            } catch (\Throwable $exception) {
                $consultation->integrationLogs()->create([
                    'provider' => 'zoom',
                    'action' => $source.'_delete_pending_meeting',
                    'status' => 'failed',
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        $consultation->update([
            'zoom_meeting_id' => null,
            'zoom_join_url' => null,
        ]);
    }

    private function recreateOutlookEvent(Consultation $consultation, string $source): void
    {
        if (! config('services.outlook.enabled')) {
            $consultation->integrationLogs()->create([
                'provider' => 'outlook',
                'action' => $source.'_outlook_sync',
                'status' => 'skipped',
                'message' => 'Outlook sync is disabled.',
            ]);

            return;
        }

        try {
            if ($consultation->type->slug === self::FREE_INTRO_SLUG) {
                $primary = $consultation->participants()->where('is_primary', true)->first();
                $outlookEvent = $primary ? $this->outlook->syncParticipantSlot($primary, $source.'_outlook_sync') : null;
                $this->outlook->refreshTrackedConsultationEvent($consultation, $source.'_outlook_sync');
            } else {
                $outlookEvent = $this->outlook->recreateConsultationEvent($consultation, $source.'_outlook_sync');
            }

            $consultation->integrationLogs()->create([
                'provider' => 'outlook',
                'action' => $source.'_outlook_sync',
                'status' => 'synced',
                'request_payload' => $this->outlook->consultationEventPayload($consultation),
                'response_payload' => $outlookEvent?->metadata['outlook_response'] ?? $outlookEvent?->metadata,
                'message' => 'Outlook event recreated after reschedule.',
            ]);
        } catch (\Throwable $exception) {
            $consultation->integrationLogs()->create([
                'provider' => 'outlook',
                'action' => $source.'_outlook_sync',
                'status' => 'failed',
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function statusAfterReschedule(Consultation $consultation): string
    {
        if (($consultation->status === 'scheduled' || filled($consultation->zoom_join_url))
            && $this->questionnaires->isReadyForMeetingRelease($consultation)) {
            return 'scheduled';
        }

        if ($consultation->payment_status === 'paid') {
            return 'paid';
        }

        return 'payment_pending';
    }
}
