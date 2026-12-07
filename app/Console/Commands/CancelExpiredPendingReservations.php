<?php

namespace App\Console\Commands;

use App\Enums\PaymentStatus;
use App\Enums\ReservationStatus;
use App\Models\Reservation;
use App\Services\StripeCheckoutService;
use App\Tenancy\ParkingContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CancelExpiredPendingReservations extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:cancel-expired-pending-reservations';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Annulla le prenotazioni in stato pending che sono scadute.';

    /**
     * Execute the console command.
     */
    public function handle(StripeCheckoutService $checkout)
    {
        $expired = Reservation::where('status', ReservationStatus::Pending->value)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->get();

        $count = 0;
        foreach ($expired as $reservation) {
            app(ParkingContext::class)->run($reservation->parking, function () use ($reservation, $checkout, &$count): void {
                try {
                    foreach ($reservation->payments()->where('provider', 'stripe')->where('status', 'pending')->get() as $payment) {
                        $checkout->closeExpired($payment);
                    }
                } catch (\Throwable $exception) {
                    Log::warning('Stripe: chiusura del tentativo da riprovare.', ['reservation_id' => $reservation->id, 'exception_type' => get_class($exception)]);

                    return;
                }
                DB::transaction(function () use ($reservation, &$count): void {
                    $current = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
                    if ($current->status !== ReservationStatus::Pending || ! $current->expires_at?->isPast()) {
                        return;
                    }
                    $current->update(['status' => ReservationStatus::Cancelled]);
                    $current->payments()->where('status', PaymentStatus::Pending->value)->update(['status' => PaymentStatus::Expired->value]);
                    $count++;
                });
            });
        }

        $this->info("Annullate {$count} prenotazioni pending scadute (e relativi pagamenti).");
    }
}
