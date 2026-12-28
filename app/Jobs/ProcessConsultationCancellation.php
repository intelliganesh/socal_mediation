<?php

namespace App\Jobs;

use App\Models\Consultation;
use App\Services\AdminCancellationNotificationService;
use App\Services\Integrations\OutlookCalendarClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessConsultationCancellation implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public bool $notifyParticipants = true;

    public function __construct(public string $consultationId, bool $notifyParticipants = true)
    {
        $this->notifyParticipants = $notifyParticipants;
    }

    public function handle(
        OutlookCalendarClient $outlook,
        AdminCancellationNotificationService $cancellations,
    ): void {
        $consultation = Consultation::withTrashed()->find($this->consultationId);

        if ($consultation === null || $consultation->status !== 'cancelled') {
            return;
        }

        if (config('services.outlook.enabled')) {
            try {
                $outlook->deleteConsultationEvent($consultation);
                $consultation->integrationLogs()->create([
                    'provider' => 'outlook',
                    'action' => 'automatic_cancel_delete',
                    'status' => 'deleted',
                    'message' => 'Outlook event deleted after consultation cancellation.',
                ]);
            } catch (\Throwable $exception) {
                $consultation->integrationLogs()->create([
                    'provider' => 'outlook',
                    'action' => 'automatic_cancel_delete',
                    'status' => 'failed',
                    'message' => 'Outlook event deletion failed after cancellation: '.$exception->getMessage(),
                ]);
            }
        }

        if ($this->notifyParticipants) {
            $cancellations->sendCancellation($consultation->refresh());
        }
    }
}
