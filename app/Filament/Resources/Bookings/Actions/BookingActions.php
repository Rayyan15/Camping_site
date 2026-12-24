<?php

namespace App\Filament\Resources\Bookings\Actions;

use App\Enums\BookingStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\BookingAddonChangeException;
use App\Exceptions\BookingRescheduleException;
use App\Exceptions\BookingReviewException;
use App\Exceptions\InvalidBookingTransitionException;
use App\Exceptions\PaymentException;
use App\Exceptions\RefundException;
use App\Exceptions\UnitUnavailableException;
use App\Filament\Resources\Payments\Actions\TransferProofActions;
use App\Models\Addon;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\UnitType;
use App\Models\User;
use App\Services\BookingAddonService;
use App\Services\BookingBilling;
use App\Services\BookingPriceService;
use App\Services\BookingReopenService;
use App\Services\BookingRescheduleService;
use App\Services\BookingReviewService;
use App\Services\BookingStatusTransition;
use App\Services\Payment\PaymentService;
use App\Services\RefundService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Component;

/**
 * Row and header actions shared by the booking table and the edit page.
 * Rules live in BookingStatusTransition and PaymentService; this class only wires the UI to them.
 */
class BookingActions
{
    private const PROOF_DISK = 'local';

    private const PROOF_DIRECTORY = 'payment-proofs';

    private const PROOF_MAX_KILOBYTES = 10240;

    private const PROOF_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    private const REVIEW_MOVE = 'move';

    private const REVIEW_REFUND = 'refund';

    // Checked out stays payable: food billed to the stay is often settled on the way out.
    private const PAYABLE_STATUSES = [BookingStatus::PendingPayment, BookingStatus::Paid, BookingStatus::CheckedIn, BookingStatus::CheckedOut];

    public static function remainingBalance(Booking $booking): int
    {
        // Includes food the guest billed to the stay after booking; booking.total holds pre-orders only.
        return app(BookingBilling::class)->outstanding($booking);
    }

    public static function checkIn(): Action
    {
        return self::statusAction('check_in', 'Check-in', 'heroicon-o-arrow-right-end-on-rectangle', BookingStatus::CheckedIn, 'checkIn')
            // Shown from the check-in date only; BookingStatusTransition refuses an earlier move anyway.
            ->visible(fn (Booking $record): bool => app(BookingStatusTransition::class)->canMove($record->status, BookingStatus::CheckedIn)
                && ! $record->check_in->isAfter(today()))
            ->modalHeading('Check-in tamu')
            ->modalDescription(fn (Booking $record): string => "Konfirmasi tamu booking {$record->code} sudah tiba dan menempati unit.");
    }

    public static function checkOut(): Action
    {
        return self::statusAction('check_out', 'Check-out', 'heroicon-o-arrow-left-start-on-rectangle', BookingStatus::CheckedOut, 'checkOut')
            ->modalHeading('Check-out tamu')
            ->modalDescription(fn (Booking $record): string => "Konfirmasi tamu booking {$record->code} sudah meninggalkan unit. Status tidak bisa dikembalikan.");
    }

    /** For a guest whose hold lapsed although they paid: put the same tents back on hold, then record the payment. */
    public static function reactivate(): Action
    {
        return Action::make('reactivate')
            ->label('Aktifkan lagi')
            ->icon('heroicon-o-arrow-path')
            ->color('warning')
            ->authorize('recordPayment')
            ->visible(fn (Booking $record): bool => $record->status === BookingStatus::Expired && $record->check_out->isAfter(today()))
            ->requiresConfirmation()
            ->modalHeading('Aktifkan lagi booking')
            ->modalDescription(fn (Booking $record): string => "Booking {$record->code} dipegang lagi di unit yang sama selama 24 jam, bila unitnya masih kosong. Setelah itu catat pembayarannya dengan tombol Catat pembayaran.")
            ->modalSubmitActionLabel('Ya, aktifkan')
            ->action(function (Booking $record, Component $livewire): void {
                $revived = DB::transaction(function () use ($record) {
                    $locked = Booking::whereKey($record->getKey())->lockForUpdate()->firstOrFail();

                    return app(PaymentService::class)->reviveLapsed($locked, now()->addHours((int) config('booking.proof_review_hours')));
                });

                if (! $revived) {
                    Notification::make()->title('Unit sudah dipakai booking lain')->body('Buat booking baru di unit lain, atau hubungi tamu untuk refund.')->danger()->send();

                    return;
                }

                Notification::make()->title('Booking aktif lagi, silakan catat pembayarannya')->success()->send();

                if (method_exists($livewire, 'refreshFormData')) {
                    $livewire->refreshFormData(['status', 'hold_expires_at']);
                }
            });
    }

    public static function recordPayment(): Action
    {
        return Action::make('record_payment')
            ->label('Catat pembayaran')
            ->icon('heroicon-o-banknotes')
            ->color('gray')
            ->authorize('recordPayment')
            ->visible(fn (Booking $record): bool => in_array($record->status, self::PAYABLE_STATUSES, true)
                && self::remainingBalance($record) > 0)
            ->modalHeading('Catat pembayaran di luar gateway')
            ->modalSubmitActionLabel('Simpan pembayaran')
            ->fillForm(fn (Booking $record): array => ['amount' => self::remainingBalance($record)])
            ->schema(fn (Booking $record): array => [
                Select::make('method')
                    ->label('Metode')
                    ->options([
                        PaymentMethod::Cash->value => 'Tunai',
                        PaymentMethod::Transfer->value => 'Transfer bank',
                        PaymentMethod::Manual->value => 'Lainnya',
                    ])
                    ->required()
                    ->live(),
                TextInput::make('amount')
                    ->label('Nominal')
                    ->prefix('Rp')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(self::remainingBalance($record))
                    ->helperText('Sisa tagihan Rp '.number_format(self::remainingBalance($record), 0, ',', '.'))
                    ->required(),
                FileUpload::make('proof_path')
                    ->label('Bukti pembayaran')
                    ->helperText('Gambar JPG, PNG, WebP atau PDF, maksimal 10 MB. Wajib untuk transfer bank.')
                    ->disk(self::PROOF_DISK)
                    ->directory(self::PROOF_DIRECTORY)
                    ->visibility('private')
                    ->acceptedFileTypes(self::PROOF_MIME_TYPES)
                    ->maxSize(self::PROOF_MAX_KILOBYTES)
                    ->getUploadedFileNameForStorageUsing(
                        fn ($file): string => Str::random(40).'.'.$file->guessExtension(),
                    )
                    ->required(fn ($get): bool => $get('method') === PaymentMethod::Transfer->value),
                Textarea::make('note')
                    ->label('Catatan')
                    ->rows(2)
                    ->maxLength(500),
            ])
            ->action(function (array $data, Booking $record, Component $livewire): void {
                try {
                    app(PaymentService::class)->recordManual(
                        $record,
                        (int) $data['amount'],
                        $data['method'],
                        $data['proof_path'] ?? null,
                        Auth::id(),
                    );
                } catch (PaymentException|InvalidArgumentException $e) {
                    report($e);
                    Notification::make()->title('Pembayaran tidak tersimpan')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Pembayaran tercatat')->success()->send();
                self::refreshPage($livewire);
            });
    }

    public static function reschedule(): Action
    {
        return Action::make('reschedule')
            ->label('Jadwal ulang')
            ->icon('heroicon-o-calendar-days')
            ->color('gray')
            ->authorize('reschedule')
            ->visible(fn (Booking $record): bool => $record->status === BookingStatus::Paid)
            ->modalHeading('Jadwal ulang booking')
            ->modalDescription(fn (Booking $record): string => app(BookingRescheduleService::class)->blockedReason($record, Auth::user())
                ?? (Auth::user()?->isDeveloper() ? 'Akun developer: tanpa batas jumlah pindah dan tanpa aturan H-7. Harga dihitung ulang oleh sistem.' : null)
                ?? (Auth::user()?->hasRole(User::ROLE_OWNER)
                    ? 'Satu kali per booking. Sebagai owner, Anda bisa memindah kapan saja sebelum check-in. Harga dihitung ulang oleh sistem.'
                    : 'Satu kali per booking, paling lambat '.config('booking.reschedule.min_days_before_check_in').' hari sebelum check-in. Harga dihitung ulang oleh sistem.'))
            ->modalSubmitActionLabel('Pindahkan jadwal')
            ->schema([
                DatePicker::make('check_in')->label('Check-in baru')->native(false)->minDate(today())->required(),
                DatePicker::make('check_out')->label('Check-out baru')->native(false)->after('check_in')->required(),
                Toggle::make('accept_price_increase')
                    ->label('Terima selisih harga bila lebih mahal')
                    ->helperText('Booking tetap Lunas, selisih ditagih lewat Catat pembayaran. Bila harga turun, kelebihan bayar dicatat untuk refund manual.'),
            ])
            ->action(function (array $data, Booking $record, Component $livewire): void {
                try {
                    $result = app(BookingRescheduleService::class)->reschedule(
                        $record,
                        $data['check_in'],
                        $data['check_out'],
                        (bool) ($data['accept_price_increase'] ?? false),
                        Auth::id(),
                    );
                } catch (BookingRescheduleException $e) {
                    Notification::make()->title('Jadwal tidak diubah')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Jadwal booking diubah')->body(self::rescheduleSummary($result->priceDifference))->success()->send();
                self::refreshPage($livewire);
            });
    }

    public static function changeUnitType(): Action
    {
        return Action::make('changeUnitType')
            ->label('Ganti tipe tenda')
            ->icon('heroicon-o-arrows-right-left')
            ->color('gray')
            ->authorize('reschedule')
            ->visible(fn (Booking $record): bool => $record->status === BookingStatus::Paid)
            ->modalHeading('Ganti tipe atau jumlah tenda')
            ->modalDescription('Tanggal tetap. Semua tenda di booking ini pindah ke tipe baru, jumlahnya bisa ditambah atau dikurangi, dan harga dihitung ulang oleh sistem. Tidak memakai jatah jadwal ulang.')
            ->modalSubmitActionLabel('Ganti tipe')
            ->schema([
                Select::make('unit_type_id')
                    ->label('Tipe tenda baru')
                    ->options(fn (): array => UnitType::orderBy('name')->pluck('name', 'id')->all())
                    ->required(),
                TextInput::make('unit_count')
                    ->label('Jumlah tenda')
                    ->integer()
                    ->minValue(1)
                    ->maxValue((int) config('booking.max_units_per_booking'))
                    ->default(fn (Booking $record): int => $record->bookingUnits()->count())
                    ->required(),
                Toggle::make('accept_price_increase')
                    ->label('Terima selisih harga bila lebih mahal')
                    ->helperText('Booking tetap Lunas, selisih ditagih lewat Catat pembayaran. Bila harga turun, kelebihan bayar dicatat untuk refund manual.'),
            ])
            ->action(function (array $data, Booking $record, Component $livewire): void {
                try {
                    $result = app(BookingRescheduleService::class)->changeUnitType(
                        $record,
                        (int) $data['unit_type_id'],
                        (bool) ($data['accept_price_increase'] ?? false),
                        Auth::id(),
                        (int) $data['unit_count'],
                    );
                } catch (BookingRescheduleException $e) {
                    Notification::make()->title('Tipe tenda tidak diganti')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Tipe tenda diganti')->body(self::rescheduleSummary($result->priceDifference))->success()->send();
                self::refreshPage($livewire);
            });
    }

    public static function setPrice(): Action
    {
        return Action::make('setPrice')
            ->label('Atur harga')
            ->icon('heroicon-o-currency-dollar')
            ->color('gray')
            ->visible(fn (Booking $record): bool => (bool) Auth::user()?->isDeveloper()
                && in_array($record->status, [BookingStatus::PendingPayment, BookingStatus::Paid, BookingStatus::CheckedIn, BookingStatus::CheckedOut, BookingStatus::NeedsReview], true))
            ->modalHeading('Atur total booking')
            ->modalDescription(fn (Booking $record): string => 'Total sekarang Rp '.number_format($record->total, 0, ',', '.').', sudah dibayar Rp '.number_format($record->paid_amount, 0, ',', '.').'. Sisa tagihan dan kelebihan bayar dihitung ulang dari total baru. Perubahan tercatat di riwayat.')
            ->modalSubmitActionLabel('Simpan harga')
            ->fillForm(fn (Booking $record): array => ['total' => $record->total])
            ->schema([
                TextInput::make('total')
                    ->label('Total baru (Rp)')
                    ->integer()
                    ->minValue(0)
                    ->required(),
                Textarea::make('reason')
                    ->label('Alasan')
                    ->placeholder('Contoh: owner minta harga tetap seperti awal')
                    ->required(),
            ])
            ->action(function (array $data, Booking $record, Component $livewire): void {
                try {
                    app(BookingPriceService::class)->setTotal($record, (int) $data['total'], (string) $data['reason'], Auth::id());
                } catch (InvalidArgumentException $e) {
                    Notification::make()->title('Harga tidak diubah')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Harga booking diubah')->success()->send();
                self::refreshPage($livewire);
            });
    }

    public static function reopen(): Action
    {
        return Action::make('reopen')
            ->label('Buka lagi booking')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->visible(fn (Booking $record): bool => (bool) Auth::user()?->isDeveloper()
                && in_array($record->status, [BookingStatus::Cancelled, BookingStatus::Expired, BookingStatus::Refunded], true))
            ->modalHeading('Buka lagi booking')
            ->modalDescription('Booking kembali Lunas di tenda dan tanggal yang sama, bila tenda masih kosong. Cek total dan sisa tagihan sesudahnya, lalu atur harga bila perlu. Pesanan makanan yang sudah dilepas tidak ikut kembali.')
            ->modalSubmitActionLabel('Buka lagi')
            ->schema([
                Textarea::make('reason')->label('Alasan')->required(),
            ])
            ->action(function (array $data, Booking $record, Component $livewire): void {
                try {
                    app(BookingReopenService::class)->reopen($record, (string) $data['reason'], Auth::id());
                } catch (InvalidArgumentException|UnitUnavailableException $e) {
                    Notification::make()->title('Booking tidak dibuka')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Booking dibuka lagi')->success()->send();
                self::refreshPage($livewire);
            });
    }

    public static function changeAddons(): Action
    {
        return Action::make('changeAddons')
            ->label('Ubah tambahan')
            ->icon('heroicon-o-plus-circle')
            ->color('gray')
            ->authorize('update')
            ->visible(fn (Booking $record): bool => in_array($record->status, [BookingStatus::PendingPayment, BookingStatus::Paid, BookingStatus::CheckedIn, BookingStatus::NeedsReview], true))
            ->modalHeading('Ubah tambahan booking')
            ->modalDescription('Isi jumlah tiap tambahan, 0 untuk menghapus. Total dan sisa tagihan dihitung ulang oleh sistem.')
            ->modalSubmitActionLabel('Simpan tambahan')
            ->fillForm(fn (Booking $record): array => ['qty' => $record->addons->pluck('qty', 'addon_id')->all()])
            ->schema(fn (): array => Addon::where('is_active', true)->orderBy('name')->get()
                ->map(fn (Addon $addon) => TextInput::make('qty.'.$addon->id)
                    ->label($addon->name)
                    ->helperText('Rp '.number_format($addon->price, 0, ',', '.').($addon->isPerNight() ? ' per malam' : ''))
                    ->integer()
                    ->minValue(0)
                    ->maxValue(20)
                    ->placeholder('0'))
                ->all())
            ->action(function (array $data, Booking $record, Component $livewire): void {
                try {
                    $difference = app(BookingAddonService::class)->replace($record, array_map('intval', array_filter($data['qty'] ?? [], 'filled')));
                } catch (BookingAddonChangeException $e) {
                    Notification::make()->title('Tambahan tidak diubah')->body($e->getMessage())->danger()->send();

                    return;
                }

                $amount = number_format(abs($difference), 0, ',', '.');
                Notification::make()->title('Tambahan disimpan')->body(match (true) {
                    $difference > 0 => "Total naik Rp {$amount}. Tagih lewat Catat pembayaran.",
                    $difference < 0 => "Total turun Rp {$amount}. Bila sudah dibayar, kembalikan selisihnya ke tamu.",
                    default => 'Total tidak berubah.',
                })->success()->send();
                self::refreshPage($livewire);
            });
    }

    private static function rescheduleSummary(int $difference): string
    {
        $amount = number_format(abs($difference), 0, ',', '.');

        return match (true) {
            $difference > 0 => "Tamu masih harus membayar selisih Rp {$amount}.",
            $difference < 0 => "Kelebihan bayar Rp {$amount} dicatat untuk refund manual.",
            default => 'Harga tidak berubah.',
        };
    }

    public static function confirmTransfer(): Action
    {
        return TransferProofActions::confirm(self::pendingProof(...), 'recordPayment', 'confirm_transfer');
    }

    public static function rejectTransferProof(): Action
    {
        return TransferProofActions::reject(self::pendingProof(...), 'recordPayment', 'reject_proof');
    }

    private static function pendingProof(Booking $booking): ?Payment
    {
        return $booking->payments()->awaitingProofReview()->latest('id')->first();
    }

    public static function resolveReview(): Action
    {
        return Action::make('resolve_review')
            ->label('Selesaikan review')
            ->icon('heroicon-o-clipboard-document-check')
            ->color('warning')
            ->authorize('resolveReview')
            ->visible(fn (Booking $record): bool => $record->status === BookingStatus::NeedsReview)
            ->disabled(fn (Booking $record): bool => app(BookingReviewService::class)->blockedReason($record) !== null)
            ->tooltip(fn (Booking $record): ?string => app(BookingReviewService::class)->blockedReason($record))
            ->modalHeading('Selesaikan review booking')
            ->modalDescription(fn (Booking $record): string => "Booking {$record->code} sudah dibayar Rp ".number_format($record->paid_amount, 0, ',', '.').' tetapi unitnya sudah diambil tamu lain. Pilih satu hasil.')
            ->modalSubmitActionLabel('Selesaikan')
            ->schema([
                Radio::make('outcome')
                    ->label('Hasil')
                    ->options([
                        self::REVIEW_MOVE => 'Pindahkan ke unit lain bertipe sama yang kosong',
                        self::REVIEW_REFUND => 'Batalkan dan kembalikan seluruh pembayaran',
                    ])
                    ->descriptions([
                        self::REVIEW_MOVE => 'Booking menjadi Lunas. Ditolak bila tidak ada unit kosong pada tanggal menginap.',
                        self::REVIEW_REFUND => 'Refund penuh tanpa tabel kebijakan, karena kesalahan ada di pihak kami.',
                    ])
                    ->required()
                    ->live(),
                Textarea::make('reason')
                    ->label('Alasan pembatalan')
                    ->helperText('Tersimpan pada refund dan riwayat aktivitas.')
                    ->rows(3)
                    ->maxLength(500)
                    ->visible(fn ($get): bool => $get('outcome') === self::REVIEW_REFUND)
                    ->required(fn ($get): bool => $get('outcome') === self::REVIEW_REFUND),
            ])
            ->action(function (array $data, Booking $record, Component $livewire): void {
                $actor = Auth::user();

                try {
                    if ($data['outcome'] === self::REVIEW_MOVE) {
                        app(BookingReviewService::class)->moveToFreeUnit($record, $actor);
                        $title = 'Booking dipindahkan ke unit lain dan berstatus Lunas';
                    } else {
                        app(RefundService::class)->cancelForPropertyFault($record, $data['reason'], $actor);
                        $title = 'Booking dibatalkan dan refund penuh disetujui';
                    }
                } catch (BookingReviewException|RefundException $e) {
                    report($e);
                    Notification::make()->title('Review belum selesai')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title($title)->success()->send();
                self::refreshPage($livewire);
            });
    }

    private static function statusAction(string $name, string $label, string $icon, BookingStatus $target, string $ability): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color('success')
            ->authorize($ability)
            ->visible(fn (Booking $record): bool => app(BookingStatusTransition::class)->canMove($record->status, $target))
            ->requiresConfirmation()
            ->action(function (Booking $record, Component $livewire) use ($target): void {
                try {
                    app(BookingStatusTransition::class)->apply($record, $target);
                } catch (InvalidBookingTransitionException $e) {
                    Notification::make()->title('Status tidak berubah')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Status booking diperbarui')->success()->send();
                self::refreshPage($livewire);
            });
    }

    private static function refreshPage(Component $livewire): void
    {
        if (method_exists($livewire, 'refreshFormData')) {
            $livewire->refreshFormData(['status', 'paid_amount']);
        }
    }
}
