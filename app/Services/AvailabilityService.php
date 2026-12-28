<?php

namespace App\Services;

use App\Exceptions\OutlookAvailabilityUnavailableException;
use App\Exceptions\TimeSlotUnavailableException;
use App\Models\Consultation;
use App\Models\ConsultationParticipant;
use App\Models\ConsultationType;
use App\Models\ExternalCalendarEvent;
use App\Services\Integrations\OutlookCalendarClient;
use Carbon\CarbonImmutable;

class AvailabilityService
{
    /** Days checked live in Outlook before a suggestion is left out. */
    private const LIVE_SUGGESTION_DAYS = 3;

    public function __construct(private readonly OutlookCalendarClient $outlook) {}

    public function monthAvailability(ConsultationType $type, string $month, ?int $professionalId = null): array
    {
        $timezone = config('app.booking_timezone');
        $start = CarbonImmutable::parse($month.'-01', $timezone)->startOfMonth();
        $end = $start->endOfMonth();

        return collect(range(0, $start->diffInDays($end)))
            ->map(fn (int $offset) => $this->daySlots($type, $start->addDays($offset), $professionalId))
            ->values()
            ->all();
    }

    public function dateAvailability(ConsultationType $type, string $date, ?int $professionalId = null): array
    {
        $timezone = config('app.booking_timezone');
        $day = CarbonImmutable::parse($date, $timezone);

        return $this->daySlots($type, $day, $professionalId);
    }

    public function assertAvailable(
        ConsultationType $type,
        CarbonImmutable $startsAt,
        ?int $professionalId = null,
        ?string $ignoreConsultationId = null,
        ?int $ignoreParticipantId = null,
        bool $checkLiveOutlook = false,
    ): void {
        $endsAt = $startsAt->addMinutes($type->duration_minutes);

        if (! $this->isConfiguredSlot($type, $startsAt, $endsAt)) {
            throw new \DomainException('Selected slot is outside the configured booking hours.');
        }

        if ($startsAt->lessThanOrEqualTo(CarbonImmutable::now($startsAt->timezone))) {
            throw new \DomainException('Selected slot has already started.');
        }

        $this->assertNoOverlap($startsAt, $endsAt, $professionalId, $ignoreConsultationId, $ignoreParticipantId, $checkLiveOutlook);
    }

    /** Checks only for conflicts, not booking hours. */
    public function assertNoOverlap(
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
        ?int $professionalId = null,
        ?string $ignoreConsultationId = null,
        ?int $ignoreParticipantId = null,
        bool $checkLiveOutlook = false,
    ): void {
        if ($this->hasOverlap($startsAt, $endsAt, $professionalId, $ignoreConsultationId, $ignoreParticipantId)) {
            throw new TimeSlotUnavailableException($this->earliestOverlap($startsAt, $endsAt, $ignoreConsultationId, $ignoreParticipantId));
        }

        if ($checkLiveOutlook) {
            $outlookOverlap = $this->outlook->firstBusyOverlap($startsAt, $endsAt, $ignoreConsultationId);

            if ($outlookOverlap !== null) {
                throw new TimeSlotUnavailableException($outlookOverlap, true);
            }
        }
    }

    public function earliestOverlap(
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
        ?string $ignoreConsultationId = null,
        ?int $ignoreParticipantId = null,
    ): ?array {
        return collect($this->busyIntervalsForDay($startsAt, $ignoreConsultationId, $ignoreParticipantId))
            ->filter(fn (array $interval) => $interval['starts_at']->lessThan($endsAt)
                && $interval['ends_at']->greaterThan($startsAt))
            ->sortBy(fn (array $interval) => $interval['starts_at']->timestamp)
            ->first();
    }

    public function nextAvailableStart(
        ConsultationType $type,
        CarbonImmutable $after,
        ?int $professionalId = null,
        array $additionalBusyIntervals = [],
        ?string $ignoreConsultationId = null,
        ?int $ignoreParticipantId = null,
        bool $checkLiveOutlook = false,
    ): ?CarbonImmutable
    {
        $now = CarbonImmutable::now($after->timezone);
        $searchEnd = $now->startOfDay()->addMonths(4)->endOfDay();

        if ($after->greaterThanOrEqualTo($searchEnd)) {
            return null;
        }

        $searchStart = $after->greaterThan($now) ? $after : $now;
        $busyIntervals = array_merge(
            $this->busyIntervalsForRange(
                $searchStart->startOfDay(),
                $searchEnd,
                $ignoreConsultationId,
                $ignoreParticipantId,
            ),
            $additionalBusyIntervals,
        );

        $liveDaysChecked = 0;

        for ($day = $searchStart->startOfDay(); $day->lessThanOrEqualTo($searchEnd); $day = $day->addDay()) {
            if ($day->isSunday()) {
                continue;
            }

            $liveIntervals = null;

            foreach ($this->configuredSlotStarts($type) as $time) {
                $startsAt = CarbonImmutable::parse($day->toDateString().' '.$time, $day->timezone);
                $endsAt = $startsAt->addMinutes($type->duration_minutes);

                if ($startsAt->lessThanOrEqualTo($searchStart)
                    || ! $this->isConfiguredSlot($type, $startsAt, $endsAt)) {
                    continue;
                }

                $hasOverlap = collect($busyIntervals)->contains(
                    fn (array $interval) => $interval['starts_at']->lessThan($endsAt)
                        && $interval['ends_at']->greaterThan($startsAt)
                );

                if ($hasOverlap) {
                    continue;
                }

                if (! $checkLiveOutlook) {
                    return $startsAt;
                }

                // Outlook may hold events the local copy has not synced yet, so confirm the day live.
                if ($liveIntervals === null) {
                    if ($liveDaysChecked++ >= self::LIVE_SUGGESTION_DAYS) {
                        return null;
                    }

                    try {
                        $liveIntervals = $this->outlook->liveBusyIntervals(
                            $this->dayBoundary($day, 'app.booking_day_start', '09:00'),
                            $this->dayBoundary($day, 'app.booking_day_end', '17:00'),
                            $ignoreConsultationId,
                        );
                    } catch (OutlookAvailabilityUnavailableException) {
                        return null;
                    }
                }

                $hasLiveOverlap = collect($liveIntervals)->contains(
                    fn (array $interval) => $interval['starts_at']->lessThan($endsAt)
                        && $interval['ends_at']->greaterThan($startsAt)
                );

                if (! $hasLiveOverlap) {
                    return $startsAt;
                }
            }
        }

        return null;
    }

    private function dayBoundary(CarbonImmutable $day, string $configKey, string $default): CarbonImmutable
    {
        return CarbonImmutable::parse($day->toDateString().' '.config($configKey, $default), $day->timezone);
    }

    private function daySlots(ConsultationType $type, CarbonImmutable $day, ?int $professionalId): array
    {
        if ($day->isSunday()) {
            return ['date' => $day->toDateString(), 'slots' => []];
        }

        $busyIntervals = $this->busyIntervalsForDay($day);
        $slots = collect($this->configuredSlotStarts($type))
            ->map(function (string $time) use ($day, $busyIntervals) {
                $startsAt = CarbonImmutable::parse($day->toDateString().' '.$time, $day->timezone);
                $now = CarbonImmutable::now($day->timezone);

                if ($startsAt->lessThanOrEqualTo($now)) {
                    return null;
                }

                foreach ($busyIntervals as $busyInterval) {
                    if ($startsAt->greaterThanOrEqualTo($busyInterval['starts_at'])
                        && $startsAt->lessThan($busyInterval['ends_at'])) {
                        return null;
                    }
                }

                return [
                    'time' => $startsAt->format('H:i'),
                    'starts_at' => $startsAt->toIso8601String(),
                    'available' => true,
                ];
            })
            ->filter()
            ->values();

        return ['date' => $day->toDateString(), 'slots' => $slots->all()];
    }

    private function configuredSlotStarts(ConsultationType $type): array
    {
        $start = CarbonImmutable::parse(config('app.booking_day_start', '09:00'));
        $end = CarbonImmutable::parse(config('app.booking_day_end', '17:00'));
        $interval = $type->slug === 'socal-free-intro-call' && (int) $type->duration_minutes === 15 ? 15 : 30;
        $slots = [];

        for ($slot = $start; $slot->lessThan($end); $slot = $slot->addMinutes($interval)) {
            $slots[] = $slot->format('H:i');
        }

        return $slots;
    }

    private function isConfiguredSlot(ConsultationType $type, CarbonImmutable $startsAt, CarbonImmutable $endsAt): bool
    {
        $workdayEnd = CarbonImmutable::parse(
            $startsAt->toDateString().' '.config('app.booking_day_end', '17:00'),
            $startsAt->timezone
        );

        return ! $startsAt->isSunday()
        && $startsAt->second === 0 && $startsAt->micro === 0
        && $endsAt->lessThanOrEqualTo($workdayEnd)
        && in_array($startsAt->format('H:i'), $this->configuredSlotStarts($type), true);
    }

    private function hasOverlap(CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?int $professionalId, ?string $ignoreConsultationId = null, ?int $ignoreParticipantId = null): bool
    {
        $startsAtDatabase = $this->databaseDateTime($startsAt);
        $endsAtDatabase = $this->databaseDateTime($endsAt);

        $booked = Consultation::query()
            ->whereIn('status', Consultation::BLOCKING_STATUSES)
            ->when($ignoreConsultationId, fn ($query) => $query->whereKeyNot($ignoreConsultationId))
            ->where('starts_at', '<', $endsAtDatabase)
            ->where('ends_at', '>', $startsAtDatabase)
            ->exists();

        if ($booked) {
            return true;
        }

        $participantBooked = ConsultationParticipant::query()
            ->where('scheduling_status', 'scheduled')
            ->whereHas('consultation', fn ($query) => $query->whereIn('status', Consultation::BLOCKING_STATUSES))
            ->when($ignoreParticipantId, fn ($query) => $query->whereKeyNot($ignoreParticipantId))
            ->where('scheduled_starts_at', '<', $endsAtDatabase)
            ->where('scheduled_ends_at', '>', $startsAtDatabase)
            ->exists();

        if ($participantBooked) {
            return true;
        }

        $result = ExternalCalendarEvent::query()
            ->where('is_busy', true)
            ->when($ignoreConsultationId, fn ($query) => $query->where(function ($query) use ($ignoreConsultationId) {
                $query->whereNull('metadata->consultation_uuid')
                    ->orWhere('metadata->consultation_uuid', '!=', $ignoreConsultationId);
            }))
            ->when($ignoreParticipantId, fn ($query) => $query->where(function ($query) use ($ignoreParticipantId) {
                $query->whereNull('metadata->participant_id')
                    ->orWhere('metadata->participant_id', '!=', $ignoreParticipantId);
            }))
            ->where('starts_at', '<', $endsAtDatabase)
            ->where('ends_at', '>', $startsAtDatabase)
            ->exists();

        return $result;
    }

    private function busyIntervalsForDay(CarbonImmutable $day, ?string $ignoreConsultationId = null, ?int $ignoreParticipantId = null): array
    {
        $rangeStart = CarbonImmutable::parse($day->toDateString().' '.config('app.booking_day_start', '09:00'), $day->timezone);
        $rangeEnd = CarbonImmutable::parse($day->toDateString().' '.config('app.booking_day_end', '17:00'), $day->timezone);

        return $this->busyIntervalsForRange($rangeStart, $rangeEnd, $ignoreConsultationId, $ignoreParticipantId);
    }

    private function busyIntervalsForRange(
        CarbonImmutable $rangeStart,
        CarbonImmutable $rangeEnd,
        ?string $ignoreConsultationId = null,
        ?int $ignoreParticipantId = null,
    ): array
    {
        $rangeStartDatabase = $this->databaseDateTime($rangeStart);
        $rangeEndDatabase = $this->databaseDateTime($rangeEnd);

        $consultations = Consultation::query()
            ->whereIn('status', Consultation::BLOCKING_STATUSES)
            ->when($ignoreConsultationId, fn ($query) => $query->whereKeyNot($ignoreConsultationId))
            ->where('starts_at', '<', $rangeEndDatabase)
            ->where('ends_at', '>', $rangeStartDatabase)
            ->get(['starts_at', 'ends_at']);

        $participantSlots = ConsultationParticipant::query()
            ->where('scheduling_status', 'scheduled')
            ->whereHas('consultation', fn ($query) => $query->whereIn('status', Consultation::BLOCKING_STATUSES))
            ->when($ignoreParticipantId, fn ($query) => $query->whereKeyNot($ignoreParticipantId))
            ->where('scheduled_starts_at', '<', $rangeEndDatabase)
            ->where('scheduled_ends_at', '>', $rangeStartDatabase)
            ->get(['scheduled_starts_at', 'scheduled_ends_at']);

        $outlookEvents = ExternalCalendarEvent::query()
            ->where('is_busy', true)
            ->when($ignoreConsultationId, fn ($query) => $query->where(function ($query) use ($ignoreConsultationId) {
                $query->whereNull('metadata->consultation_uuid')
                    ->orWhere('metadata->consultation_uuid', '!=', $ignoreConsultationId);
            }))
            ->when($ignoreParticipantId, fn ($query) => $query->where(function ($query) use ($ignoreParticipantId) {
                $query->whereNull('metadata->participant_id')
                    ->orWhere('metadata->participant_id', '!=', $ignoreParticipantId);
            }))
            ->where('starts_at', '<', $rangeEndDatabase)
            ->where('ends_at', '>', $rangeStartDatabase)
            ->get(['starts_at', 'ends_at']);

        return $consultations
            ->concat($participantSlots)
            ->concat($outlookEvents)
            ->map(fn ($event) => $this->busyIntervalFromRow($event))
            ->all();
    }

    private function busyIntervalFromRow(Consultation|ConsultationParticipant|ExternalCalendarEvent $event): array
    {
        $startKey = $event instanceof ConsultationParticipant ? 'scheduled_starts_at' : 'starts_at';
        $endKey = $event instanceof ConsultationParticipant ? 'scheduled_ends_at' : 'ends_at';

        return [
            'starts_at' => CarbonImmutable::parse($event->getRawOriginal($startKey), config('app.booking_timezone')),
            'ends_at' => CarbonImmutable::parse($event->getRawOriginal($endKey), config('app.booking_timezone')),
        ];
    }

    private function databaseDateTime(CarbonImmutable $dateTime): string
    {
        return $dateTime->timezone(config('app.booking_timezone'))->format('Y-m-d H:i:s');
    }
}
