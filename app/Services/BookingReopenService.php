<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Exceptions\UnitUnavailableException;
use App\Models\Booking;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Developer-only repair: puts a cancelled, expired or refunded booking back to Paid on its own units.
 * Food orders that were released with it stay released; staff re-add them if needed.
 */
class BookingReopenService
{
    private const REOPENABLE = [BookingStatus::Cancelled, BookingStatus::Expired, BookingStatus::Refunded];

    public function __construct(
        private readonly UnitNightLedger $ledger,
        private readonly BookingAuditTrail $audit,
    ) {}

    /**
     * @throws UnitUnavailableException when another booking already holds one of the nights
     */
    public function reopen(Booking $booking, string $reason, ?int $actorId): Booking
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Alasan wajib diisi.');
        }

        return DB::transaction(function () use ($booking, $reason, $actorId) {
            $locked = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, self::REOPENABLE, true)) {
                throw new InvalidArgumentException('Hanya booking batal, kedaluwarsa, atau refund yang bisa dibuka lagi.');
            }

            $from = $locked->status->value;
            $this->ledger->claim($locked->bookingUnits()->get());
            $locked->update(['status' => BookingStatus::Paid, 'hold_expires_at' => null]);

            $this->audit->record($locked, BookingAuditTrail::ACTION_REOPENED, $actorId, [
                'from_status' => $from,
                'reason' => trim($reason),
            ]);

            return $locked;
        });
    }
}
