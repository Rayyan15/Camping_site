<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Events\BookingRescheduled;
use App\Exceptions\BookingRescheduleException;
use App\Exceptions\UnitUnavailableException;
use App\Models\Booking;
use App\Models\BookingUnit;
use App\Models\BookingUnitNight;
use App\Models\Order;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Moves a paid booking to new dates, once. Availability is claimed in the unit-night ledger and the price
 * is recomputed here, never taken from the browser.
 */
class BookingRescheduleService
{
    public function __construct(
        private readonly PricingService $pricing,
        private readonly UnitNightLedger $ledger,
        private readonly BookingAuditTrail $audit,
        private readonly RefundService $refunds,
    ) {}

    /**
     * Why this booking cannot be rescheduled right now, or null when it can.
     */
    public function blockedReason(Booking $booking, ?User $actor = null): ?string
    {
        try {
            $this->assertEligible($booking, $actor);
        } catch (BookingRescheduleException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * @param  bool  $allowPriceIncrease  staff may accept a higher price and collect the difference afterwards
     *
     * @throws BookingRescheduleException
     */
    public function reschedule(Booking $booking, string $checkIn, string $checkOut, bool $allowPriceIncrease = false, ?int $actorId = null): RescheduleResult
    {
        $checkIn = CarbonImmutable::parse($checkIn)->toDateString();
        $checkOut = CarbonImmutable::parse($checkOut)->toDateString();

        return DB::transaction(function () use ($booking, $checkIn, $checkOut, $allowPriceIncrease, $actorId) {
            $locked = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            $this->assertEligible($locked, $actorId !== null ? User::find($actorId) : null);

            if ($locked->check_in->toDateString() === $checkIn && $locked->check_out->toDateString() === $checkOut) {
                throw BookingRescheduleException::sameDates();
            }

            $lines = $locked->bookingUnits()->with('unit.unitType')->get();
            $unitIds = $this->lockAndChooseUnits($locked, $lines, $checkIn, $checkOut);

            $nights = $this->pricing->nightsBetween($checkIn, $checkOut);
            // The owner keeps the higher price when a move lands on cheaper dates (24 Dec 2026): no credit, no refund.
            $newSubtotal = max($locked->subtotal, $this->repriceLines($locked, $lines, $unitIds, $checkIn, $checkOut, $nights));
            $newTotal = max($locked->total, $newSubtotal);
            $difference = $newTotal - $locked->total;

            if ($difference > 0 && ! $allowPriceIncrease) {
                throw BookingRescheduleException::priceIncreased($difference);
            }

            $this->claimNights($locked->bookingUnits()->get());
            $this->shiftPreorders($locked, $checkIn, $checkOut);

            $old = [
                'check_in' => $locked->check_in->toDateString(),
                'check_out' => $locked->check_out->toDateString(),
                'total' => $locked->total,
            ];

            $locked->update([
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'subtotal' => $newSubtotal,
                'total' => $newTotal,
                'reschedule_count' => $locked->reschedule_count + 1,
                'reschedule_credit' => max(0, $locked->paid_amount - $newTotal),
                'rescheduled_at' => now(),
            ]);

            $this->audit->record($locked, BookingAuditTrail::ACTION_RESCHEDULED, $actorId, [
                'from' => $old,
                'to' => ['check_in' => $checkIn, 'check_out' => $checkOut, 'total' => $newTotal],
                'price_difference' => $difference,
            ]);

            BookingRescheduled::dispatch($locked, $difference);

            return new RescheduleResult($locked, $difference);
        });
    }

    /**
     * Moves every unit line to a free unit of another type on the same dates. Not counted against the
     * reschedule limit and no H-7 rule: the stay itself does not move, only the tent.
     *
     * @throws BookingRescheduleException
     */
    public function changeUnitType(Booking $booking, int $unitTypeId, bool $allowPriceIncrease = false, ?int $actorId = null, ?int $unitCount = null): RescheduleResult
    {
        return DB::transaction(function () use ($booking, $unitTypeId, $allowPriceIncrease, $actorId, $unitCount) {
            $locked = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== BookingStatus::Paid) {
                throw BookingRescheduleException::notEligibleStatus();
            }

            if ($this->refunds->hasOpenRequest($locked)) {
                throw BookingRescheduleException::refundPending();
            }

            $lines = $locked->bookingUnits()->with('unit.unitType')->get();
            $type = UnitType::findOrFail($unitTypeId);
            $unitCount ??= $lines->count();
            $fromUnitIds = $lines->pluck('unit_id')->all();

            if ($unitCount < 1 || $unitCount > (int) config('booking.max_units_per_booking')) {
                throw BookingRescheduleException::invalidUnitCount((int) config('booking.max_units_per_booking'));
            }

            if ($unitCount === $lines->count() && $lines->every(fn (BookingUnit $line) => $line->unit->unit_type_id === $type->id)) {
                throw BookingRescheduleException::sameUnitType();
            }

            if ($locked->guests > $unitCount * ($type->capacity + $type->max_extra_guests)) {
                throw BookingRescheduleException::tooManyGuests();
            }

            // Food is what the subtotal holds beyond units and add-ons, so measure it before lines are added or dropped.
            $foodTotal = $this->foodTotal($locked, $lines);
            $lines = $this->resizeLines($lines, $unitCount);

            $checkIn = $locked->check_in->toDateString();
            $checkOut = $locked->check_out->toDateString();
            $unitIds = $this->lockAndChooseUnits($locked, $lines, $checkIn, $checkOut, $type->id);
            $newTotal = $this->repriceLines($locked, $lines, $unitIds, $checkIn, $checkOut, $this->pricing->nightsBetween($checkIn, $checkOut), $foodTotal);
            $difference = $newTotal - $locked->total;

            if ($difference > 0 && ! $allowPriceIncrease) {
                throw BookingRescheduleException::priceIncreased($difference);
            }

            $this->claimNights($locked->bookingUnits()->get());

            $oldTotal = $locked->total;
            $locked->update([
                'subtotal' => $newTotal,
                'total' => $newTotal,
                'reschedule_credit' => max(0, $locked->paid_amount - $newTotal),
            ]);

            $this->audit->record($locked, BookingAuditTrail::ACTION_CHANGED_UNIT_TYPE, $actorId, [
                'from_unit_ids' => $fromUnitIds,
                'to_unit_ids' => array_values($unitIds),
                'from_total' => $oldTotal,
                'to_total' => $newTotal,
            ]);

            return new RescheduleResult($locked, $difference);
        });
    }

    /**
     * Drops lines beyond the wanted count, releasing their nights, or adds copies of the first line. A copy
     * starts on the first line's unit; lockAndChooseUnits then gives it a unit of its own.
     *
     * @param  Collection<int, BookingUnit>  $lines
     * @return Collection<int, BookingUnit>
     */
    private function resizeLines(Collection $lines, int $unitCount): Collection
    {
        foreach ($lines->slice($unitCount) as $extra) {
            BookingUnitNight::where('booking_unit_id', $extra->id)->delete();
            $extra->delete();
        }

        $lines = $lines->take($unitCount)->values();
        $template = $lines->first();

        while ($lines->count() < $unitCount) {
            $copy = $template->replicate();
            $copy->save();
            $lines->push($copy->load('unit.unitType'));
        }

        return $lines;
    }

    /**
     * @throws BookingRescheduleException
     */
    private function assertEligible(Booking $booking, ?User $actor = null): void
    {
        if ($booking->status !== BookingStatus::Paid) {
            throw BookingRescheduleException::notEligibleStatus();
        }

        // The developer account repairs cases the one-move rule cannot, such as a second move the owner approved.
        if ($booking->reschedule_count >= (int) config('booking.reschedule.max_times') && ! $actor?->isDeveloper()) {
            throw BookingRescheduleException::alreadyUsed();
        }

        $minDays = (int) config('booking.reschedule.min_days_before_check_in');
        $daysLeft = (int) now()->startOfDay()->diffInDays($booking->check_in->copy()->startOfDay(), false);

        // The owner asked to move late bookings himself (23 Dec 2026); guests and other staff keep the H-7 rule.
        if ($daysLeft < $minDays && ! $actor?->hasRole(User::ROLE_OWNER)) {
            throw BookingRescheduleException::tooLate($minDays);
        }

        if ($this->refunds->hasOpenRequest($booking)) {
            throw BookingRescheduleException::refundPending();
        }
    }

    /**
     * Keeps each line on its own unit when that unit is free on the new dates, otherwise takes the lowest
     * free unit of the same type. Unit rows are locked so a concurrent checkout waits and then sees them taken.
     *
     * @param  Collection<int, BookingUnit>  $lines
     * @return array<int, int> line id => unit id
     *
     * @throws BookingRescheduleException
     */
    private function lockAndChooseUnits(Booking $booking, Collection $lines, string $checkIn, string $checkOut, ?int $unitTypeId = null): array
    {
        Unit::whereIn('id', $lines->pluck('unit_id'))->lockForUpdate()->get();

        $chosen = [];

        foreach ($lines as $line) {
            $own = $line->unit;
            $ownIsFree = ! in_array($own->id, $chosen, true)
                && ($unitTypeId === null || $own->unit_type_id === $unitTypeId)
                && $own->status === Unit::STATUS_ACTIVE && $own->isFreeBetween($checkIn, $checkOut, $booking->id);

            $chosen[$line->id] = $ownIsFree
                ? $own->id
                : $this->findReplacement($booking, $line, $lines, $chosen, $checkIn, $checkOut, $unitTypeId)->id;
        }

        return $chosen;
    }

    /**
     * @param  Collection<int, BookingUnit>  $lines
     * @param  array<int, int>  $chosen
     *
     * @throws BookingRescheduleException
     */
    private function findReplacement(Booking $booking, BookingUnit $line, Collection $lines, array $chosen, string $checkIn, string $checkOut, ?int $unitTypeId = null): Unit
    {
        $otherLinesUnits = $lines->where('id', '!=', $line->id)->pluck('unit_id')->all();

        return Unit::where('unit_type_id', $unitTypeId ?? $line->unit->unit_type_id)
            ->where('status', Unit::STATUS_ACTIVE)
            ->whereNotIn('id', array_merge($chosen, $otherLinesUnits))
            ->freeBetween($checkIn, $checkOut, $booking->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->first() ?? throw BookingRescheduleException::datesUnavailable();
    }

    /**
     * Rewrites unit and add-on lines for the new stay and returns the new subtotal. Food ordered in advance
     * keeps its price (its serve times move in shiftPreorders): it is whatever the old subtotal held beyond units and add-ons.
     *
     * @param  Collection<int, BookingUnit>  $lines
     * @param  array<int, int>  $unitIds  line id => unit id
     */
    private function repriceLines(Booking $booking, Collection $lines, array $unitIds, string $checkIn, string $checkOut, int $nights, ?int $foodTotal = null): int
    {
        $addons = $booking->addons()->with('addon')->get();
        $foodTotal ??= $this->foodTotal($booking, $lines);

        $unitTotal = 0;

        foreach ($lines as $line) {
            $unit = Unit::with('unitType')->findOrFail($unitIds[$line->id]);
            $subtotal = $this->pricing->stayTotal($unit->unitType, $checkIn, $checkOut);
            $unitTotal += $subtotal;

            $line->update([
                'unit_id' => $unit->id,
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'nights' => $nights,
                'price_per_night' => intdiv($subtotal, max($nights, 1)),
                'subtotal' => $subtotal,
            ]);
        }

        $addonTotal = 0;

        foreach ($addons as $bookingAddon) {
            $multiplier = $bookingAddon->addon->isPerNight() ? max($nights, 1) : 1;
            $subtotal = $bookingAddon->price * $bookingAddon->qty * $multiplier;
            $bookingAddon->update(['subtotal' => $subtotal]);
            $addonTotal += $subtotal;
        }

        return $unitTotal + $addonTotal + $foodTotal;
    }

    /**
     * @param  Collection<int, BookingUnit>  $lines
     */
    private function foodTotal(Booking $booking, Collection $lines): int
    {
        return max(0, $booking->subtotal - (int) $lines->sum('subtotal') - (int) $booking->addons()->sum('subtotal'));
    }

    /**
     * Pre-ordered meals move with the stay by the same number of days, so the kitchen serves them on the
     * new dates. A meal that would land outside a shortened stay blocks the move instead of being billed
     * for a day the guest is not there.
     *
     * @throws BookingRescheduleException
     */
    private function shiftPreorders(Booking $booking, string $checkIn, string $checkOut): void
    {
        $offsetDays = (int) $booking->check_in->copy()->startOfDay()->diffInDays(CarbonImmutable::parse($checkIn), false);

        $preorders = $booking->orders()->where('source', Order::SOURCE_PREORDER)->whereNotNull('scheduled_at')->get();

        foreach ($preorders as $order) {
            $moved = $order->scheduled_at->copy()->addDays($offsetDays);

            if ($moved->toDateString() < $checkIn || $moved->toDateString() > $checkOut) {
                throw BookingRescheduleException::preordersOutsideStay();
            }

            $order->update(['scheduled_at' => $moved]);
        }
    }

    /**
     * Savepoint, so a conflict on a later line cannot leave the earlier lines' nights claimed.
     *
     * @param  Collection<int, BookingUnit>  $lines
     *
     * @throws BookingRescheduleException
     */
    private function claimNights(Collection $lines): void
    {
        try {
            DB::transaction(fn () => $this->ledger->claim($lines));
        } catch (UnitUnavailableException) {
            throw BookingRescheduleException::datesUnavailable();
        }
    }
}
