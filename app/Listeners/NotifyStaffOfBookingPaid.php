<?php

namespace App\Listeners;

use App\Events\BookingPaid;
use App\Models\User;
use App\Notifications\BookingPaidNotification;
use Illuminate\Support\Facades\Notification;

/**
 * Synchronous like the other staff alerts: the front desk must hear about a new booking without a queue worker.
 */
class NotifyStaffOfBookingPaid
{
    public function handle(BookingPaid $event): void
    {
        $staff = User::whereHas('roles', fn ($roles) => $roles->whereIn('name', [User::ROLE_OWNER, User::ROLE_FRONT_OFFICE]))
            ->where('is_active', true)
            ->get();

        Notification::send($staff, new BookingPaidNotification($event->booking));
    }
}
