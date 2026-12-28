<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Serialises every change that takes a calendar slot, so two requests cannot both pass
 * the availability check for the same day before either one has saved.
 */
class BookingLockService
{
    /** Longer than the slowest live Outlook check plus hold creation, so the lock cannot expire mid-booking. */
    private const LOCK_SECONDS = 60;

    private const WAIT_SECONDS = 5;

    /**
     * Keep slow work (emails, Zoom) outside the callback: other bookings for the day wait for it.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function forDay(CarbonImmutable $startsAt, Closure $callback): mixed
    {
        $day = $startsAt->timezone(config('app.booking_timezone'))->format('Y-m-d');

        try {
            return Cache::lock('consultation-booking:'.$day, self::LOCK_SECONDS)
                ->block(self::WAIT_SECONDS, $callback);
        } catch (LockTimeoutException $exception) {
            throw new \DomainException('This booking time is currently being checked. Please try again.', previous: $exception);
        }
    }
}
