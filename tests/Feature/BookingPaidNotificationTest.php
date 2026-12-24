<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use App\Notifications\BookingPaidNotification;
use App\Services\BookingService;
use App\Services\Payment\PaymentService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookingPaidNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    public function test_full_payment_notifies_owner_and_front_office_once_and_the_pulse_returns_it(): void
    {
        $this->seed(RoleSeeder::class);
        $owner = $this->userWithRole(User::ROLE_OWNER);
        $frontOffice = $this->userWithRole(User::ROLE_FRONT_OFFICE);
        $kitchen = $this->userWithRole(User::ROLE_KITCHEN);

        $type = UnitType::create(['name' => 'Dome', 'slug' => 'dome', 'capacity' => 4, 'base_price_weekday' => 500000, 'base_price_weekend' => 500000]);
        $unit = Unit::create(['unit_type_id' => $type->id, 'code' => 'D-01', 'status' => Unit::STATUS_ACTIVE]);
        $customer = Customer::create(['name' => 'Budi', 'email' => 'budi@example.com', 'phone' => '0812']);
        $booking = app(BookingService::class)->createBooking($customer->id, now()->addDays(10)->toDateString(), now()->addDays(11)->toDateString(), 2, [$unit->id]);

        $payments = app(PaymentService::class);
        $payments->recordManual($booking, 200000, 'cash', null, $owner->id);
        $this->assertSame(0, $owner->notifications()->count());

        $payments->recordManual($booking->fresh(), $booking->total - 200000, 'cash', null, $owner->id);

        $this->assertSame(1, $owner->notifications()->where('type', BookingPaidNotification::class)->count());
        $this->assertSame(1, $frontOffice->notifications()->where('type', BookingPaidNotification::class)->count());
        $this->assertSame(0, $kitchen->notifications()->count());

        $this->actingAs($frontOffice)->getJson(route('admin.notifications.pulse'))
            ->assertOk()
            ->assertJsonPath('title', "Booking baru {$booking->code}");
        $this->actingAs($kitchen)->getJson(route('admin.notifications.pulse'))->assertOk()->assertExactJson([]);
    }

    public function test_pulse_needs_a_signed_in_user(): void
    {
        $this->getJson(route('admin.notifications.pulse'))->assertUnauthorized();
    }
}
