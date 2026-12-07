<?php

namespace App\Http\Controllers;

use App\Enums\PaymentStatus;
use App\Enums\ReservationStatus;
use App\Models\Reservation;
use App\Services\PaymentConfiguration;
use Illuminate\Support\Facades\DB;

class PublicPaymentController extends Controller
{
    public function show(string $externalId)
    {
        $reservation = Reservation::where('external_id', $externalId)->firstOrFail();

        abort_if($reservation->status !== ReservationStatus::Pending, 404);
        abort_if($reservation->expires_at && $reservation->expires_at->isPast(), 410);

        $settings = app(PaymentConfiguration::class)->forManagement();
        if ($reservation->payments()->where('provider', 'stripe')->where('status', 'pending')->exists()) {
            return response()->view('booking.stripe-status', ['reservation' => $reservation, 'state' => 'pending'])->header('Cache-Control', 'no-store');
        }

        return view('booking.payment', [
            'reservation' => $reservation,
            'stripePublicKey' => ($settings['stripe']['public_key'] ?? null),
            'paypalClientId' => ($settings['paypal']['client_id'] ?? null),
            'paypalCurrency' => ($settings['paypal']['currency'] ?? 'EUR'),
        ]);
    }

    public function confirmOnsite(string $externalId)
    {
        $reservation = Reservation::where('external_id', $externalId)->firstOrFail();

        DB::transaction(function () use ($reservation) {
            $reservation = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            abort_unless($reservation->status === ReservationStatus::Pending, 404);
            abort_if($reservation->expires_at && $reservation->expires_at->isPast(), 410);
            abort_if($reservation->payments()->where(function ($query) {
                $query->where('status', PaymentStatus::Paid->value)
                    ->orWhere('raw_data->requires_review', true)
                    ->orWhere(fn ($query) => $query->where('provider', 'stripe')->where('status', PaymentStatus::Pending->value));
            })->exists(), 409, 'È già presente un pagamento online da verificare. Non avviare un altro pagamento.');
            $reservation->payments()->firstOrCreate(
                [
                    'provider' => 'onsite',
                    'status' => PaymentStatus::Pending->value,
                ],
                [
                    'amount' => $reservation->price,
                    'currency' => 'EUR',
                    'raw_data' => [
                        'source' => 'temporary_onsite_payment',
                    ],
                ]
            );

            $reservation->update([
                'status' => ReservationStatus::Confirmed->value,
                'expires_at' => null,
            ]);
        });

        return redirect()->route('public.booking.success', $reservation->external_id);
    }
}
