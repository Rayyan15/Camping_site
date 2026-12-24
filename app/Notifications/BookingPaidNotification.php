<?php

namespace App\Notifications;

use App\Filament\Resources\Bookings\BookingResource;
use App\Models\Booking;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\Notification;

class BookingPaidNotification extends Notification
{
    public function __construct(private readonly Booking $booking) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $this->booking->loadMissing('customer');
        $dates = $this->booking->check_in->format('d M Y').' sampai '.$this->booking->check_out->format('d M Y');

        return FilamentNotification::make()
            ->title("Booking baru {$this->booking->code}")
            ->body("{$this->booking->customer?->name}, {$dates}, Rp ".number_format($this->booking->total, 0, ',', '.').' lunas.')
            ->success()
            ->actions([
                Action::make('open')
                    ->label('Buka booking')
                    ->url(BookingResource::getUrl('edit', ['record' => $this->booking])),
            ])
            ->getDatabaseMessage();
    }
}
