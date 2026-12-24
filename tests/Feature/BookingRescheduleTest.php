<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Events\BookingRescheduled;
use App\Exceptions\BookingRescheduleException;
use App\Filament\Resources\Bookings\Pages\EditBooking;
use App\Filament\Resources\Bookings\Pages\ListBookings;
use App\Filament\Resources\MenuItems\Pages\EditMenuItem;
use App\Mail\RescheduleConfirmed;
use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\BookingUnitNight;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use App\Services\BookingPriceService;
use App\Services\BookingReopenService;
use App\Services\BookingRescheduleService;
use App\Services\BookingService;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class BookingRescheduleTest extends TestCase
{
    use RefreshDatabase;

    private UnitType $type;

    private Customer $customer;

    /** A Monday far enough ahead, so Monday to Wednesday nights are all weekday priced. */
    private CarbonImmutable $monday;

    protected function setUp(): void
    {
        parent::setUp();

        // The guest email view is owned by the frontend task; mail is asserted, not rendered.
        Mail::fake();

        $this->type = UnitType::create([
            'name' => 'Dome', 'slug' => 'dome', 'capacity' => 4,
            'base_price_weekday' => 500000, 'base_price_weekend' => 700000,
        ]);
        $this->customer = Customer::create(['name' => 'Budi', 'email' => 'budi@example.com', 'phone' => '0812']);
        $this->monday = CarbonImmutable::today()->addDays(20)->next('Monday');
    }

    private function unit(string $code): Unit
    {
        return Unit::create(['unit_type_id' => $this->type->id, 'code' => $code, 'status' => Unit::STATUS_ACTIVE]);
    }

    private function paidBooking(Unit $unit, ?CarbonImmutable $checkIn = null, int $nights = 2): Booking
    {
        $checkIn ??= $this->monday;
        $booking = app(BookingService::class)->createBooking(
            $this->customer->id,
            $checkIn->toDateString(),
            $checkIn->addDays($nights)->toDateString(),
            2,
            [$unit->id],
        );
        $booking->update(['status' => BookingStatus::Paid, 'paid_amount' => $booking->total]);

        return $booking->refresh();
    }

    private function service(): BookingRescheduleService
    {
        return app(BookingRescheduleService::class);
    }

    private function nextWeekStay(int $nights = 2): array
    {
        $in = $this->monday->addWeek();

        return [$in->toDateString(), $in->addDays($nights)->toDateString()];
    }

    public function test_guest_moves_a_paid_booking_and_the_price_is_recomputed_by_the_server(): void
    {
        Event::fake([BookingRescheduled::class]);
        $booking = $this->paidBooking($this->unit('DOM-01'));
        $this->assertSame(1000000, $booking->total);
        [$newIn, $newOut] = $this->nextWeekStay(1);

        $this->post(route('booking.reschedule', $booking->access_token), [
            'check_in' => $newIn,
            'check_out' => $newOut,
            'total' => 1,
        ])->assertRedirect(route('booking.status', $booking->access_token))->assertSessionHas('success');

        $booking->refresh();
        $this->assertSame($newIn, $booking->check_in->toDateString());
        $this->assertSame(1000000, $booking->total);
        $this->assertSame(1, $booking->reschedule_count);
        $this->assertSame(500000, (int) $booking->bookingUnits()->sum('subtotal'));
        $this->assertSame(0, $booking->reschedule_credit);
        Event::assertDispatched(BookingRescheduled::class);
    }

    public function test_guest_is_refused_when_the_new_dates_cost_more(): void
    {
        $booking = $this->paidBooking($this->unit('DOM-01'));
        $friday = $this->monday->next('Friday');

        $this->post(route('booking.reschedule', $booking->access_token), [
            'check_in' => $friday->toDateString(),
            'check_out' => $friday->addDays(2)->toDateString(),
        ])->assertSessionHas('error');

        $booking->refresh();
        $this->assertSame($this->monday->toDateString(), $booking->check_in->toDateString());
        $this->assertSame(0, $booking->reschedule_count);
        $this->assertSame(1000000, $booking->total);
    }

    public function test_staff_can_accept_a_higher_price_and_the_balance_stays_open(): void
    {
        $booking = $this->paidBooking($this->unit('DOM-01'));
        $friday = $this->monday->next('Friday');

        $result = $this->service()->reschedule($booking, $friday->toDateString(), $friday->addDays(2)->toDateString(), true);

        $this->assertSame(400000, $result->priceDifference);
        $booking->refresh();
        $this->assertSame(1400000, $booking->total);
        $this->assertSame(1000000, $booking->paid_amount);
        $this->assertSame(BookingStatus::Paid, $booking->status);
    }

    public function test_cheaper_dates_keep_the_original_price(): void
    {
        $friday = $this->monday->next('Friday');
        $booking = $this->paidBooking($this->unit('DOM-01'), $friday);
        $this->assertSame(1400000, $booking->total);
        [$newIn, $newOut] = $this->nextWeekStay();

        $result = $this->service()->reschedule($booking, $newIn, $newOut);

        $this->assertSame(0, $result->priceDifference);
        $booking->refresh();
        $this->assertSame(1400000, $booking->total);
        $this->assertSame(0, $booking->reschedule_credit);
    }

    public function test_second_reschedule_is_refused(): void
    {
        $booking = $this->paidBooking($this->unit('DOM-01'));
        [$newIn, $newOut] = $this->nextWeekStay();
        $this->service()->reschedule($booking, $newIn, $newOut);

        $later = $this->monday->addWeeks(2);

        $this->expectException(BookingRescheduleException::class);
        $this->expectExceptionMessage('satu kali');

        $this->service()->reschedule($booking->refresh(), $later->toDateString(), $later->addDays(2)->toDateString());
    }

    public function test_less_than_seven_days_before_check_in_is_refused(): void
    {
        $booking = $this->paidBooking($this->unit('DOM-01'), CarbonImmutable::today()->addDays(6));
        [$newIn, $newOut] = $this->nextWeekStay();

        $this->assertNotNull($this->service()->blockedReason($booking));
        $this->expectException(BookingRescheduleException::class);

        $this->service()->reschedule($booking, $newIn, $newOut);
    }

    public function test_owner_may_reschedule_inside_seven_days_but_front_office_may_not(): void
    {
        $this->seed(RoleSeeder::class);
        $owner = User::factory()->create();
        $owner->assignRole(User::ROLE_OWNER);
        $frontOffice = User::factory()->create();
        $frontOffice->assignRole(User::ROLE_FRONT_OFFICE);
        $booking = $this->paidBooking($this->unit('DOM-01'), CarbonImmutable::today()->addDays(2));
        $newIn = CarbonImmutable::today()->addDays(3);

        $this->assertNotNull($this->service()->blockedReason($booking, $frontOffice));
        $this->assertNull($this->service()->blockedReason($booking, $owner));

        try {
            $this->service()->reschedule($booking, $newIn->toDateString(), $newIn->addDays(2)->toDateString(), true, $frontOffice->id);
            $this->fail('Front office must keep the H-7 rule.');
        } catch (BookingRescheduleException) {
        }

        $this->service()->reschedule($booking, $newIn->toDateString(), $newIn->addDays(2)->toDateString(), true, $owner->id);
        $this->assertSame($newIn->toDateString(), $booking->refresh()->check_in->toDateString());
    }

    public function test_only_the_developer_sets_a_price_by_hand_and_it_is_logged(): void
    {
        $this->seed(RoleSeeder::class);
        $owner = User::factory()->create();
        $owner->assignRole(User::ROLE_OWNER);
        $developer = User::factory()->create();
        $developer->assignRole([User::ROLE_OWNER, User::ROLE_DEVELOPER]);
        $booking = $this->paidBooking($this->unit('DOM-01'));

        $this->assertFalse($owner->isDeveloper());
        $this->assertTrue($developer->isDeveloper() && $developer->isOwner());

        app(BookingPriceService::class)->setTotal($booking, 700000, 'harga khusus', $developer->id);

        $booking->refresh();
        $this->assertSame(700000, $booking->total);
        $this->assertSame(300000, $booking->reschedule_credit);
        $this->assertSame(1, ActivityLog::where('action', 'price_set')->where('subject_id', $booking->id)->count());

        $this->expectException(\InvalidArgumentException::class);
        app(BookingPriceService::class)->setTotal($booking, 900000, ' ', $developer->id);
    }

    public function test_developer_moves_twice_reopens_and_archives_sold_menus(): void
    {
        $this->seed(RoleSeeder::class);
        $developer = User::factory()->create();
        $developer->assignRole([User::ROLE_OWNER, User::ROLE_DEVELOPER]);
        $booking = $this->paidBooking($this->unit('DOM-01'));
        $booking->update(['reschedule_count' => 1]);

        $this->assertNotNull($this->service()->blockedReason($booking));
        $this->assertNull($this->service()->blockedReason($booking, $developer));

        $booking->update(['status' => BookingStatus::Cancelled]);
        BookingUnitNight::query()->delete();
        app(BookingReopenService::class)->reopen($booking, 'salah batal', $developer->id);
        $this->assertSame(BookingStatus::Paid, $booking->refresh()->status);
        $this->assertSame(2, BookingUnitNight::count());

        $category = MenuCategory::create(['name' => 'Arsip']);
        $menu = MenuItem::create(['category_id' => $category->id, 'name' => 'Kopi', 'price' => 10000, 'is_available' => true]);
        $menu->delete();
        $this->assertNull(MenuItem::find($menu->id));
        $this->assertNotNull(MenuItem::withTrashed()->find($menu->id));
    }

    public function test_developer_buttons_work_in_the_panel_and_stay_hidden_from_the_owner(): void
    {
        $this->seed(RoleSeeder::class);
        $owner = User::create(['name' => 'Own', 'email' => 'own@example.test', 'password' => 'secret-pass-123', 'is_active' => true]);
        $owner->assignRole(User::ROLE_OWNER);
        $developer = User::create(['name' => 'Dev', 'email' => 'dev@example.test', 'password' => 'secret-pass-123', 'is_active' => true]);
        $developer->assignRole([User::ROLE_OWNER, User::ROLE_DEVELOPER]);
        $booking = $this->paidBooking($this->unit('DOM-01'));

        Livewire::actingAs($owner)->test(ListBookings::class)
            ->assertTableActionHidden('setPrice', $booking);

        Livewire::actingAs($developer)->test(ListBookings::class)
            ->callTableAction('setPrice', $booking, ['total' => 1050000, 'reason' => 'harga awal'])
            ->assertHasNoTableActionErrors();
        $this->assertSame(1050000, $booking->refresh()->total);

        $booking->update(['reschedule_count' => 1]);
        [$newIn, $newOut] = $this->nextWeekStay();
        Livewire::actingAs($developer)->test(ListBookings::class)
            ->callTableAction('reschedule', $booking, ['check_in' => $newIn, 'check_out' => $newOut])
            ->assertHasNoTableActionErrors();
        $this->assertSame($newIn, $booking->refresh()->check_in->toDateString());

        $booking->update(['status' => BookingStatus::Cancelled]);
        BookingUnitNight::query()->delete();
        $edit = EditBooking::class;
        Livewire::actingAs($owner)->test($edit, ['record' => $booking->id])
            ->assertActionHidden('reopen');
        Livewire::actingAs($developer)->test($edit, ['record' => $booking->id])
            ->callAction('reopen', ['reason' => 'salah batal'])
            ->assertHasNoActionErrors();
        $this->assertSame(BookingStatus::Paid, $booking->refresh()->status);

        $category = MenuCategory::create(['name' => 'Arsip']);
        $menu = MenuItem::create(['category_id' => $category->id, 'name' => 'Kopi', 'price' => 10000, 'is_available' => true]);
        Livewire::actingAs($developer)->test(EditMenuItem::class, ['record' => $menu->id])
            ->callAction('delete');
        $this->assertSoftDeleted($menu);
    }

    public function test_exactly_seven_days_before_check_in_is_still_allowed(): void
    {
        $booking = $this->paidBooking($this->unit('DOM-01'), CarbonImmutable::today()->addDays(7));

        $this->assertNull($this->service()->blockedReason($booking));
    }

    public function test_full_dates_are_refused_and_nothing_changes(): void
    {
        $mine = $this->paidBooking($this->unit('DOM-01'));
        $first = $mine->bookingUnits()->first()->unit;
        $other = $this->paidBooking($this->unit('DOM-02'), $this->monday->addWeek());
        $third = $this->paidBooking($first, $this->monday->addWeek());
        [$newIn, $newOut] = $this->nextWeekStay();

        try {
            $this->service()->reschedule($mine, $newIn, $newOut);
            $this->fail('Expected the full dates to be refused.');
        } catch (BookingRescheduleException $e) {
            $this->assertStringContainsString('tidak tersedia', $e->getMessage());
        }

        $this->assertSame(0, $mine->refresh()->reschedule_count);
        $this->assertSame($this->monday->toDateString(), $mine->check_in->toDateString());
        $this->assertSame(2, BookingUnitNight::whereIn('booking_unit_id', $mine->bookingUnits()->select('id'))->count());
        $this->assertSame(2, BookingUnitNight::whereIn('booking_unit_id', $other->bookingUnits()->select('id'))->count());
        $this->assertSame(2, BookingUnitNight::whereIn('booking_unit_id', $third->bookingUnits()->select('id'))->count());
    }

    public function test_booking_moves_to_another_unit_of_the_same_type_when_its_own_is_taken(): void
    {
        $first = $this->unit('DOM-01');
        $second = $this->unit('DOM-02');
        $mine = $this->paidBooking($first);
        $this->paidBooking($first, $this->monday->addWeek());
        [$newIn, $newOut] = $this->nextWeekStay();

        $this->service()->reschedule($mine, $newIn, $newOut);

        $this->assertSame($second->id, $mine->bookingUnits()->first()->unit_id);
        $this->assertSame(2, BookingUnitNight::where('unit_id', $second->id)->count());
    }

    public function test_old_nights_are_released_and_new_ones_claimed_without_overlap(): void
    {
        $unit = $this->unit('DOM-01');
        $booking = $this->paidBooking($unit);
        [$newIn, $newOut] = $this->nextWeekStay();

        $this->service()->reschedule($booking, $newIn, $newOut);

        $nights = BookingUnitNight::where('unit_id', $unit->id)->orderBy('night')->get()
            ->map(fn ($row) => substr((string) $row->getRawOriginal('night'), 0, 10))->all();
        $this->assertSame([$newIn, CarbonImmutable::parse($newIn)->addDay()->toDateString()], $nights);

        $this->paidBooking($unit);
        $this->assertSame(4, BookingUnitNight::where('unit_id', $unit->id)->count());
    }

    private function bellType(int $weekday): Unit
    {
        $bell = UnitType::create(['name' => 'Bell', 'slug' => 'bell', 'capacity' => 4, 'base_price_weekday' => $weekday, 'base_price_weekend' => $weekday]);

        return Unit::create(['unit_type_id' => $bell->id, 'code' => 'BEL-01', 'status' => Unit::STATUS_ACTIVE]);
    }

    public function test_unit_type_changes_on_the_same_dates_and_leaves_other_bookings_alone(): void
    {
        $dome = $this->unit('DOM-01');
        $other = $this->paidBooking($this->unit('DOM-02'));
        $bell = $this->bellType(400000);
        $booking = $this->paidBooking($dome);

        $result = $this->service()->changeUnitType($booking, $bell->unit_type_id);

        $booking->refresh();
        $this->assertSame(-200000, $result->priceDifference);
        $this->assertSame($bell->id, $booking->bookingUnits()->first()->unit_id);
        $this->assertSame($this->monday->toDateString(), $booking->check_in->toDateString());
        $this->assertSame(800000, $booking->total);
        $this->assertSame(200000, $booking->reschedule_credit);
        $this->assertSame(0, $booking->reschedule_count);
        $this->assertSame(0, BookingUnitNight::where('unit_id', $dome->id)->count());
        $this->assertSame(2, BookingUnitNight::where('unit_id', $bell->id)->count());
        $this->assertSame(1000000, $other->refresh()->total);
    }

    public function test_unit_type_change_is_refused_when_pricier_or_full(): void
    {
        $booking = $this->paidBooking($this->unit('DOM-01'));
        $bell = $this->bellType(900000);

        try {
            $this->service()->changeUnitType($booking, $bell->unit_type_id);
            $this->fail('A pricier type must need staff approval.');
        } catch (BookingRescheduleException) {
        }

        $this->paidBooking($bell);
        $this->expectException(BookingRescheduleException::class);
        $this->service()->changeUnitType($booking, $bell->unit_type_id, true);
    }

    public function test_tent_count_grows_onto_distinct_free_units_and_shrinks_back(): void
    {
        $dome = $this->unit('DOM-01');
        $bell = $this->bellType(400000);
        $secondBell = Unit::create(['unit_type_id' => $bell->unit_type_id, 'code' => 'BEL-02', 'status' => Unit::STATUS_ACTIVE]);
        $booking = $this->paidBooking($dome);
        $booking->update(['subtotal' => 1050000, 'total' => 1050000, 'paid_amount' => 1050000]);

        $result = $this->service()->changeUnitType($booking, $bell->unit_type_id, true, null, 2);

        $units = $booking->bookingUnits()->pluck('unit_id')->sort()->values()->all();
        $this->assertSame([$bell->id, $secondBell->id], $units);
        $this->assertSame(1650000, $booking->refresh()->total);
        $this->assertSame(600000, $result->priceDifference);
        $this->assertSame(0, BookingUnitNight::where('unit_id', $dome->id)->count());
        $this->assertSame(4, BookingUnitNight::whereIn('unit_id', $units)->count());

        $this->service()->changeUnitType($booking, $bell->unit_type_id, false, null, 1);

        $this->assertSame(1, $booking->bookingUnits()->count());
        $this->assertSame(850000, $booking->refresh()->total);
        $this->assertSame(2, BookingUnitNight::count());
    }

    public function test_tent_count_beyond_free_units_changes_nothing(): void
    {
        $dome = $this->unit('DOM-01');
        $booking = $this->paidBooking($dome);

        try {
            $this->service()->changeUnitType($booking, $this->type->id, true, null, 2);
            $this->fail('Only one Dome exists.');
        } catch (BookingRescheduleException) {
        }

        $this->assertSame(1, $booking->bookingUnits()->count());
        $this->assertSame(1000000, $booking->refresh()->total);
        $this->assertSame(2, BookingUnitNight::count());
    }

    public function test_pending_booking_cannot_be_rescheduled(): void
    {
        $booking = $this->paidBooking($this->unit('DOM-01'));
        $booking->update(['status' => BookingStatus::PendingPayment]);
        [$newIn, $newOut] = $this->nextWeekStay();

        $this->expectException(BookingRescheduleException::class);

        $this->service()->reschedule($booking, $newIn, $newOut);
    }

    public function test_the_move_is_written_to_the_activity_log(): void
    {
        $booking = $this->paidBooking($this->unit('DOM-01'));
        [$newIn, $newOut] = $this->nextWeekStay();

        $this->service()->reschedule($booking, $newIn, $newOut);

        $this->assertTrue(ActivityLog::where('action', 'rescheduled')->where('subject_id', $booking->id)->exists());
    }

    public function test_status_page_shows_the_form_then_the_used_message(): void
    {
        $booking = $this->paidBooking($this->unit('DOM-01'));
        [$newIn, $newOut] = $this->nextWeekStay();

        $this->get(route('booking.status', $booking->access_token))
            ->assertOk()
            ->assertSee('Pilih tanggal baru');

        $this->service()->reschedule($booking, $newIn, $newOut);

        $this->get(route('booking.status', $booking->access_token))
            ->assertOk()
            ->assertDontSee('Pilih tanggal baru')
            ->assertSee('sudah pernah diubah');
    }

    public function test_request_validates_dates(): void
    {
        $booking = $this->paidBooking($this->unit('DOM-01'));

        $this->post(route('booking.reschedule', $booking->access_token), [
            'check_in' => $this->monday->addWeek()->toDateString(),
            'check_out' => $this->monday->toDateString(),
        ])->assertSessionHasErrors('check_out');
    }

    public function test_front_office_can_reschedule_from_the_admin_panel(): void
    {
        $this->seed(RoleSeeder::class);
        $user = User::create(['name' => 'FO', 'email' => 'fo@example.test', 'password' => 'secret-pass-123', 'is_active' => true]);
        $user->assignRole('operator_fo');
        $booking = $this->paidBooking($this->unit('DOM-01'));
        [$newIn, $newOut] = $this->nextWeekStay();

        Livewire::actingAs($user)->test(ListBookings::class)
            ->callTableAction('reschedule', $booking, ['check_in' => $newIn, 'check_out' => $newOut])
            ->assertHasNoTableActionErrors();

        $this->assertSame($newIn, $booking->refresh()->check_in->toDateString());
        $this->assertSame(1, $booking->reschedule_count);
    }

    public function test_accepted_price_increase_emails_the_guest_the_remaining_balance(): void
    {
        $booking = $this->paidBooking($this->unit('DOM-01'));
        $friday = $this->monday->next('Friday');

        $this->service()->reschedule($booking, $friday->toDateString(), $friday->addDays(2)->toDateString(), true);

        Mail::assertQueued(RescheduleConfirmed::class, fn (RescheduleConfirmed $mail): bool => $mail->hasTo('budi@example.com')
            && $mail->outstanding === 400000
            && $mail->credit === 0);
    }

    public function test_status_page_receives_the_remaining_balance_after_a_price_increase(): void
    {
        $booking = $this->paidBooking($this->unit('DOM-01'));
        $friday = $this->monday->next('Friday');
        $this->service()->reschedule($booking, $friday->toDateString(), $friday->addDays(2)->toDateString(), true);

        $this->get(route('booking.status', $booking->access_token))
            ->assertOk()
            ->assertViewHas('outstanding', 400000);
    }

    public function test_no_reschedule_email_when_the_guest_has_no_email(): void
    {
        $this->customer->update(['email' => null]);
        $booking = $this->paidBooking($this->unit('DOM-01'));

        $this->service()->reschedule($booking, ...$this->nextWeekStay());

        Mail::assertNothingQueued();
    }
}
