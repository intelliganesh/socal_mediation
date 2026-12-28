<?php

namespace App\Services;

use App\Models\AppSetting;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Records every full Outlook sync so a failing or stalled sync is visible in the admin panel.
 */
class OutlookSyncStatus
{
    private const KEY = 'outlook_sync_status';

    /** A sync is "stale" after missing this many scheduled runs. */
    private const MISSED_RUNS_BEFORE_STALE = 4;

    /**
     * @param  Closure(): array{busy: int, synced: int, deleted: int}  $sync
     * @return array{busy: int, synced: int, deleted: int}
     */
    public function record(string $trigger, Closure $sync): array
    {
        $startedAt = microtime(true);
        $previous = $this->current();

        try {
            $result = $sync();
        } catch (\Throwable $exception) {
            $failures = ($previous['consecutive_failures'] ?? 0) + 1;
            $this->save($previous, [
                'last_run_at' => now()->toIso8601String(),
                'last_trigger' => $trigger,
                'last_status' => 'failed',
                'last_duration_ms' => $this->elapsed($startedAt),
                'last_error' => Str::limit($exception->getMessage(), 500),
                'consecutive_failures' => $failures,
            ]);
            Log::error('Outlook sync failed.', ['trigger' => $trigger, 'consecutive_failures' => $failures, 'error' => $exception->getMessage()]);

            throw $exception;
        }

        $this->save($previous, [
            'last_run_at' => now()->toIso8601String(),
            'last_success_at' => now()->toIso8601String(),
            'last_trigger' => $trigger,
            'last_status' => 'ok',
            'last_duration_ms' => $this->elapsed($startedAt),
            'last_counts' => $result,
            'last_error' => null,
            'consecutive_failures' => 0,
        ]);
        Log::info('Outlook sync completed.', ['trigger' => $trigger, 'duration_ms' => $this->elapsed($startedAt)] + $result);

        return $result;
    }

    public function current(): array
    {
        return AppSetting::query()->where('key', self::KEY)->value('value') ?? [];
    }

    /**
     * A plain summary for the admin panel, or null when Outlook sync is off.
     *
     * @return array{healthy: bool, message: string, last_success_at: ?CarbonImmutable, status: array}|null
     */
    public function summary(): ?array
    {
        if (! config('services.outlook.enabled')) {
            return null;
        }

        $status = $this->current();
        $lastSuccess = isset($status['last_success_at']) ? CarbonImmutable::parse($status['last_success_at']) : null;
        $staleAfterMinutes = self::MISSED_RUNS_BEFORE_STALE * max(1, (int) config('services.outlook.sync_interval_minutes', 15));
        $failing = ($status['last_status'] ?? null) === 'failed';
        $stale = $lastSuccess === null || $lastSuccess->lessThan(now()->subMinutes($staleAfterMinutes));

        $message = match (true) {
            $lastSuccess === null && $failing => 'Outlook sync has never succeeded. Last error: '.$status['last_error'],
            $lastSuccess === null => 'Outlook sync has not run yet. Check that the scheduler is running.',
            $failing => 'Outlook sync is failing ('.$status['consecutive_failures'].' in a row). Last success '.$lastSuccess->diffForHumans().'. Last error: '.$status['last_error'],
            $stale => 'Outlook sync has not succeeded since '.$lastSuccess->diffForHumans().'. Check that the scheduler is running.',
            default => 'Outlook last synced '.$lastSuccess->diffForHumans().'.',
        };

        return [
            'healthy' => ! $failing && ! $stale,
            'message' => $message,
            'last_success_at' => $lastSuccess,
            'status' => $status,
        ];
    }

    private function save(array $previous, array $changes): void
    {
        AppSetting::query()->updateOrCreate(['key' => self::KEY], ['value' => array_replace($previous, $changes)]);
    }

    private function elapsed(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }
}
