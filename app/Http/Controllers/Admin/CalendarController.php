<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Consultation;
use App\Models\ConsultationType;
use App\Models\ExternalCalendarEvent;
use App\Services\Integrations\OutlookCalendarClient;
use App\Services\OutlookSyncStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class CalendarController extends Controller
{
    public function index(Request $request, OutlookSyncStatus $syncStatus)
    {
        $user = $request->user();
        $month = $request->query('month', now()->format('Y-m'));
        $start = CarbonImmutable::parse($month.'-01')->startOfMonth();
        $allowedUntil = CarbonImmutable::now()->startOfMonth()->addMonths(3);
        $applicationFilter = $request->query('application');
        $canShowOffline = config('services.outlook.show_offline_events') && $user->isAdmin();
        $offlineOnly = $canShowOffline && $applicationFilter === 'offline';
        $selectedApplication = $offlineOnly ? 'offline' : ($user->hasAllApplicationAccess()
            ? (in_array($applicationFilter, ['socal', 'legal'], true) ? $applicationFilter : null)
            : $user->application);

        abort_if($start->greaterThan($allowedUntil), 422, 'Calendar can only show up to the next 3 months.');

        $showOffline = $offlineOnly || ($canShowOffline
            && blank($applicationFilter)
            && ! $request->filled('status')
            && ! $request->filled('consultation_type_id'));

        $consultations = $offlineOnly ? collect() : Consultation::with('type')
            ->whereBetween('starts_at', [$start, $start->endOfMonth()])
            ->when($selectedApplication, fn ($query, $application) => $query->where('application', $application))
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->query('consultation_type_id'), fn ($query, $typeId) => $query->where('consultation_type_id', $typeId))
            ->orderBy('starts_at')
            ->get();

        $entries = $consultations->map(fn (Consultation $consultation) => [
            'consultation' => $consultation,
            'date' => $consultation->starts_at->toDateString(),
            'start' => $consultation->starts_at,
            'end' => null,
            'title' => $consultation->type->name,
        ]);

        if ($showOffline) {
            $end = $start->addMonth();
            $events = ExternalCalendarEvent::query()
                ->where('provider', 'outlook')
                ->where('is_busy', true)
                ->where('external_id', 'not like', 'consultation-%')
                ->where('external_id', 'not like', 'free-intro-participant-%')
                ->whereNull('metadata->consultation_uuid')
                ->whereNull('metadata->participant_id')
                ->where('starts_at', '<', $end)
                ->where('ends_at', '>', $start)
                ->get();

            foreach ($events as $event) {
                for ($day = max($start, $event->starts_at->toImmutable()->startOfDay()); $day < $end && $day < $event->ends_at; $day = $day->addDay()) {
                    $entries->push([
                        'consultation' => null,
                        'date' => $day->toDateString(),
                        'start' => max($day, $event->starts_at),
                        'end' => min($day->addDay(), $event->ends_at),
                        'event_start' => $event->starts_at,
                        'event_end' => $event->ends_at,
                        'title' => $event->title ?: 'Outlook busy event',
                    ]);
                }
            }
        }

        return view('admin.calendar.index', [
            'outlookSync' => $syncStatus->summary(),
            'calendarDays' => $entries->sortBy('start')->groupBy('date')->sortKeys(),
            'offlineOnly' => $offlineOnly,
            'canShowOffline' => $canShowOffline,
            'selectedMonth' => $start,
            'selectedApplication' => $selectedApplication,
            'selectedStatus' => $request->query('status'),
            'selectedConsultationTypeId' => $request->query('consultation_type_id'),
            'consultationTypes' => $offlineOnly ? collect() : ConsultationType::query()
                ->when($selectedApplication, fn ($query, $application) => $query->where('application', $application))
                ->orderBy('application')
                ->orderBy('name')
                ->get(),
            'months' => collect(range(0, 3))->map(fn ($offset) => now()->startOfMonth()->addMonths($offset)),
        ]);
    }

    public function sync(OutlookCalendarClient $outlook, OutlookSyncStatus $status)
    {
        try {
            $sync = $status->record('manual', fn () => $outlook->syncAllConsultations());
        } catch (\DomainException|\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with(
            'status',
            "Outlook sync completed. {$sync['busy']} busy event(s) refreshed, {$sync['synced']} future consultation(s) synced, {$sync['deleted']} stale consultation event(s) deleted."
        );
    }
}
