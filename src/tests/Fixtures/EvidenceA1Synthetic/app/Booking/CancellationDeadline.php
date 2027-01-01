<?php

declare(strict_types=1);

namespace Synthetic\App\Booking;

final class CancellationDeadline
{
    public function isPastDeadline(int $daysBefore): bool
    {
        $deadlineDays = config('booking.cancel_deadline_days');

        return $daysBefore < $deadlineDays;
    }
}
