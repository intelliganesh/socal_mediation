<?php

namespace App\Services;

use App\Exceptions\ConsultationAlreadyCompletedException;
use App\Exceptions\OutlookAvailabilityUnavailableException;
use App\Models\Consultation;
use App\Services\Integrations\OutlookCalendarClient;
use Illuminate\Support\Facades\DB;

class ConsultationCompletionService
{
    public function __construct(
        private readonly ConsultationDraftService $drafts,
        private readonly AvailabilityService $availability,
        private readonly PaymentLinkService $payments,
        private readonly AdminPaymentNotificationService $notifications,
        private readonly AdminNewConsultationNotificationService $newRequestNotifications,
        private readonly PaymentSimulationService $simulation,
        private readonly OutlookCalendarClient $outlook,
        private readonly FreeIntroCallWorkflowService $freeIntroCalls,
        private readonly BookingDateTimeService $bookingDateTimes,
        private readonly BookingLockService $bookingLocks,
    ) {}

    public function complete(Consultation $consultation, array $data): Consultation
    {
        [$requestedStartsAt] = $this->bookingDateTimes->startsAtFromRequest($data['starts_at']);

        try {
            $consultation = $this->bookingLocks->forDay(
                $requestedStartsAt,
                fn () => $this->completeWithBookingLock($consultation, $data)
            );
        } catch (OutlookAvailabilityUnavailableException $exception) {
            $consultation->integrationLogs()->create([
                'provider' => 'outlook',
                'action' => 'automatic_booking_hold',
                'status' => 'failed',
                'message' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $freeIntroHandled = $this->freeIntroCalls->afterCompletion($consultation);

        if (! $freeIntroHandled && $this->simulation->isActive()) {
            $consultation->integrationLogs()->create([
                'provider' => 'simulation',
                'action' => 'automatic_payment_link',
                'status' => 'skipped',
                'message' => 'Payment-link email skipped because payment simulation is enabled.',
            ]);
        } elseif (! $freeIntroHandled) {
            $this->notifications->sendPaymentLinks($consultation, 'automatic_payment_link');
        }

        $this->newRequestNotifications->sendForNewRequest($consultation);

        return $consultation->refresh()->load(['type', 'professional', 'participants', 'paymentRequests']);
    }

    /**
     * Runs under the day lock. Everything that can fail is checked first; the Outlook hold is then
     * created before the database transaction, so the transaction never waits on Outlook.
     */
    private function completeWithBookingLock(Consultation $consultation, array $data): Consultation
    {
        $consultation = Consultation::query()->with(['type', 'participants'])->findOrFail($consultation->id);
        $this->assertStillDraft($consultation);

        $data = $this->mergeDraftDetails($consultation, $data);
        $this->assertRequiredDetailsPresent($data);
        [$startsAt, $timezone] = $this->bookingDateTimes->startsAtFromRequest($data['starts_at']);
        $type = $consultation->type;
        $professionalId = $data['professional_id'] ?? $consultation->professional_id;

        if ($type->price_cents > 0 && blank($data['payment_mode'] ?? null)) {
            throw new \DomainException('Payment mode is required before completing a paid consultation.');
        }

        $this->availability->assertAvailable($type, $startsAt, $professionalId, checkLiveOutlook: true);

        $needsHold = $type->slug !== 'socal-free-intro-call' && config('services.outlook.enabled');
        if ($needsHold) {
            $this->createOutlookHold($this->holdPreview($consultation, $data, $startsAt, $timezone, $professionalId));
        }

        try {
            return DB::transaction(function () use ($consultation, $data, $startsAt, $timezone, $type, $professionalId) {
                $consultation = Consultation::query()->lockForUpdate()->findOrFail($consultation->id);
                $this->assertStillDraft($consultation);

                $consultation = $this->drafts->updateDetails($consultation, $data);
                $consultation->update([
                    'professional_id' => $professionalId,
                    'timezone' => $timezone,
                    'starts_at' => $startsAt,
                    'ends_at' => $startsAt->addMinutes($type->duration_minutes),
                    'status' => 'payment_pending',
                ]);

                $paymentMode = $data['payment_mode'] ?? 'full';
                $participantIds = $this->participantIdsForPayment(
                    $consultation->refresh()->load(['type', 'participants']),
                    $paymentMode,
                    $data['payment_participant_emails'] ?? []
                );

                return $this->payments->createRequests(
                    $consultation,
                    $paymentMode,
                    $participantIds,
                    $data['payment_method'] ?? null
                )->load(['type', 'professional', 'participants', 'paymentRequests']);
            });
        } catch (\Throwable $exception) {
            if ($needsHold) {
                $this->removeOutlookHold($consultation);
            }

            throw $exception;
        }
    }

    private function assertStillDraft(Consultation $consultation): void
    {
        if ($consultation->status !== 'draft' || $consultation->paymentRequests()->exists()) {
            throw new ConsultationAlreadyCompletedException;
        }
    }

    /** The booking as it will be saved, used to write the Outlook hold before the save. */
    private function holdPreview(Consultation $consultation, array $data, $startsAt, string $timezone, ?int $professionalId): Consultation
    {
        $primary = $data['primary_client'];
        $preview = clone $consultation;
        $preview->forceFill([
            'description' => $data['description'] ?? null,
            'primary_first_name' => $primary['first_name'],
            'primary_last_name' => $primary['last_name'] ?? null,
            'primary_email' => $primary['email'],
            'primary_phone_country' => $primary['phone_country'] ?? null,
            'primary_phone' => $primary['phone'] ?? null,
            'professional_id' => $professionalId,
            'timezone' => $timezone,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->addMinutes($consultation->type->duration_minutes),
        ])->syncOriginal();

        return $preview->unsetRelation('professional');
    }

    private function createOutlookHold(Consultation $consultation): void
    {
        $outlookEvent = $this->outlook->syncBookingHold($consultation);

        $consultation->integrationLogs()->create([
            'provider' => 'outlook',
            'action' => 'automatic_booking_hold',
            'status' => 'synced',
            'request_payload' => $this->outlook->consultationEventPayload($consultation, true),
            'response_payload' => $outlookEvent->metadata['outlook_response'] ?? $outlookEvent->metadata,
            'message' => 'Busy Outlook hold created while the consultation awaits completion.',
        ]);
    }

    /** The booking was not saved: take its hold back out of Outlook. If that fails, the next sync removes it. */
    private function removeOutlookHold(Consultation $consultation): void
    {
        try {
            $this->outlook->deleteConsultationEvent($consultation);
            $status = 'deleted';
            $message = 'Outlook hold removed because the booking could not be saved.';
        } catch (\Throwable $exception) {
            $status = 'failed';
            $message = 'Outlook hold could not be removed after a failed booking; the next sync removes it: '.$exception->getMessage();
        }

        $consultation->integrationLogs()->create([
            'provider' => 'outlook',
            'action' => 'automatic_booking_hold',
            'status' => $status,
            'message' => $message,
        ]);
    }

    private function mergeDraftDetails(Consultation $consultation, array $data): array
    {
        $primary = $consultation->participants->firstWhere('is_primary', true);

        return array_replace_recursive([
            'legal_service_name' => $consultation->legal_service_name,
            'consultation_mode' => $consultation->consultation_mode,
            'description' => $consultation->description,
            'referral_source' => $consultation->referral_source,
            'referral_source_others' => $consultation->referral_source_others,
            'primary_client' => [
                'first_name' => $consultation->primary_first_name ?? $primary?->first_name,
                'last_name' => $consultation->primary_last_name ?? $primary?->last_name,
                'email' => $consultation->primary_email ?? $primary?->email,
                'phone_country' => $consultation->primary_phone_country ?? $primary?->phone_country,
                'phone' => $consultation->primary_phone ?? $primary?->phone,
            ],
            'participants' => $consultation->participants
                ->where('is_primary', false)
                ->map(fn ($participant) => [
                    'first_name' => $participant->first_name,
                    'last_name' => $participant->last_name,
                    'email' => $participant->email,
                    'phone_country' => $participant->phone_country,
                    'phone' => $participant->phone,
                ])
                ->values()
                ->all(),
        ], $data);
    }

    private function assertRequiredDetailsPresent(array $data): void
    {
        if (blank($data['consultation_mode'] ?? null)) {
            throw new \DomainException('Consultation mode is required before completing the consultation.');
        }

        if (blank($data['primary_client']['first_name'] ?? null)) {
            throw new \DomainException('Primary client first name is required before completing the consultation.');
        }

        if (blank($data['primary_client']['email'] ?? null)) {
            throw new \DomainException('Primary client email is required before completing the consultation.');
        }
    }

    private function participantIdsForPayment(Consultation $consultation, string $mode, array $emails): array
    {
        if ($mode === 'full') {
            return [];
        }

        if ($emails === []) {
            throw new \DomainException('Select at least one participant to make the split payment.');
        }

        $normalizedEmails = collect($emails)->map(fn (string $email) => strtolower($email))->all();
        $participantIds = $consultation->participants
            ->filter(fn ($participant) => $participant->email !== null && in_array(strtolower($participant->email), $normalizedEmails, true))
            ->pluck('id')
            ->all();

        if (count($participantIds) !== count(array_unique($normalizedEmails))) {
            throw new \DomainException('One or more payment participant emails do not match this consultation.');
        }

        return $participantIds;
    }
}
