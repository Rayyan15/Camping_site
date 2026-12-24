<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Models\Booking;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Lets the developer account set a booking's total by hand for cases the pricing rules do not cover,
 * so one-off fixes no longer need a database script. Every change is written to the activity log.
 */
class BookingPriceService
{
    private const EDITABLE = [BookingStatus::PendingPayment, BookingStatus::Paid, BookingStatus::CheckedIn, BookingStatus::CheckedOut, BookingStatus::NeedsReview];

    public function __construct(private readonly BookingAuditTrail $audit) {}

    public function setTotal(Booking $booking, int $total, string $reason, ?int $actorId): Booking
    {
        if ($total < 0) {
            throw new InvalidArgumentException('Total tidak boleh negatif.');
        }

        if (trim($reason) === '') {
            throw new InvalidArgumentException('Alasan wajib diisi.');
        }

        return DB::transaction(function () use ($booking, $total, $reason, $actorId) {
            $locked = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, self::EDITABLE, true)) {
                throw new InvalidArgumentException('Harga booking dengan status ini tidak bisa diubah.');
            }

            $old = $locked->total;

            // Subtotal moves by the same amount so the food share derived from it stays put.
            $locked->update([
                'subtotal' => max(0, $locked->subtotal + $total - $old),
                'total' => $total,
                'reschedule_credit' => max(0, $locked->paid_amount - $total),
            ]);

            $this->audit->record($locked, BookingAuditTrail::ACTION_PRICE_SET, $actorId, [
                'from_total' => $old,
                'to_total' => $total,
                'reason' => trim($reason),
            ]);

            return $locked;
        });
    }
}
