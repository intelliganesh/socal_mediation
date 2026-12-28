<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Consultation;
use App\Models\PaymentRequest;
use App\Services\OutlookSyncStatus;

class DashboardController extends Controller
{
    public function __invoke(OutlookSyncStatus $syncStatus)
    {
        $user = auth()->user();
        $consultations = $user->applyApplicationScope(Consultation::query());
        $paymentRequests = PaymentRequest::query()
            ->where('status', 'paid')
            ->whereHas('consultation', fn ($query) => $user->applyApplicationScope($query));
        $paymentStatuses = ['paid', 'pending', 'partially_paid'];
        $paymentStatusCounts = (clone $consultations)
            ->whereIn('payment_status', $paymentStatuses)
            ->selectRaw('payment_status, count(*) as aggregate')
            ->groupBy('payment_status')
            ->pluck('aggregate', 'payment_status');
        $unpaidHours = max(1, (int) config('app.unpaid_booking_report_hours', 24));
        $unpaidBookings = $user->applyApplicationScope(Consultation::with('type'))
            ->whereIn('status', ['pending', 'payment_pending', 'overdue'])
            ->where('payment_status', 'pending')
            ->where('created_at', '<=', now()->subHours($unpaidHours))
            ->where('starts_at', '>', now(config('app.booking_timezone'))->format('Y-m-d H:i:s'))
            ->orderBy('starts_at')
            ->limit(25)
            ->get();
        $paymentMixTotal = collect($paymentStatuses)->sum(fn ($status) => (int) ($paymentStatusCounts[$status] ?? 0));

        return view('admin.dashboard', [
            'totals' => [
                'consultations' => (clone $consultations)->count(),
                'drafts' => (clone $consultations)->where('status', 'draft')->count(),
                'scheduled' => (clone $consultations)->where('status', 'scheduled')->count(),
                'revenue_cents' => (clone $paymentRequests)->sum('amount_cents'),
            ],
            'applications' => $user->allowedApplications(),
            'applicationCounts' => collect($user->allowedApplications())
                ->mapWithKeys(fn ($application) => [
                    $application => Consultation::where('application', $application)->count(),
                ])
                ->all(),
            'applicationRevenue' => collect($user->allowedApplications())
                ->mapWithKeys(fn ($application) => [
                    $application => PaymentRequest::where('status', 'paid')
                        ->whereHas('consultation', fn ($query) => $query->where('application', $application))
                        ->sum('amount_cents'),
                ])
                ->all(),
            'recent' => $user->applyApplicationScope(Consultation::with(['type', 'paymentRequests']))
                ->latest()
                ->limit(8)
                ->get(),
            'paymentMix' => collect($paymentStatuses)
                ->mapWithKeys(fn ($status) => [
                    $status => [
                        'count' => (int) ($paymentStatusCounts[$status] ?? 0),
                        'percent' => $paymentMixTotal > 0 ? round(((int) ($paymentStatusCounts[$status] ?? 0) / $paymentMixTotal) * 100) : 0,
                    ],
                ])
                ->all(),
            'paymentMixTotal' => $paymentMixTotal,
            'unpaidBookings' => $unpaidBookings,
            'outlookSync' => $syncStatus->summary(),
            'unpaidHours' => $unpaidHours,
        ]);
    }
}
