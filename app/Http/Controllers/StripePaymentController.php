<?php

namespace App\Http\Controllers;

use App\Enums\ReservationStatus;
use App\Models\Payment;
use App\Models\Reservation;
use App\Services\StripeCheckoutService;
use Illuminate\Http\Request;
use Stripe\Exception\ApiErrorException;

class StripePaymentController extends Controller
{
    public function checkout(string $externalId, StripeCheckoutService $checkout)
    {
        $reservation = Reservation::where('external_id', $externalId)->firstOrFail();
        try {
            $session = $checkout->start($reservation);
        } catch (ApiErrorException $exception) {
            return response()->view('booking.stripe-status', ['reservation' => $reservation, 'state' => 'unavailable'], 503)->header('Cache-Control', 'no-store');
        }
        if ($session->status !== 'open') {
            return redirect()->route('public.booking.stripe.return', ['externalId' => $externalId, 'session_id' => $session->id]);
        }
        abort_unless(is_string($session->url) && parse_url($session->url, PHP_URL_SCHEME) === 'https'
            && parse_url($session->url, PHP_URL_HOST) === 'checkout.stripe.com', 502, 'Indirizzo Stripe non valido.');

        return redirect()->away($session->url);
    }

    public function returned(Request $request, string $externalId, StripeCheckoutService $checkout)
    {
        $reservation = Reservation::where('external_id', $externalId)->firstOrFail();
        $data = $request->validate(['session_id' => ['required', 'string', 'max:255', 'regex:/\Acs_[a-zA-Z0-9_]+\z/']]);
        $payment = $reservation->payments()->where('provider', 'stripe')->where('provider_session_id', $data['session_id'])->firstOrFail();
        if ($payment->status === 'pending') {
            try {
                $checkout->refresh($payment);
            } catch (ApiErrorException|\LogicException $exception) {
                /** Il webhook può ancora completare l'operazione; non invitiamo il cliente a pagare una seconda volta. */
            }
        }
        $reservation->refresh();
        $payment->refresh();
        if ($payment->status === 'paid' && ! ($payment->raw_data['requires_review'] ?? false)
            && $reservation->status === ReservationStatus::Confirmed) {
            return redirect()->route('public.booking.success', $externalId);
        }

        return response()->view('booking.stripe-status', ['reservation' => $reservation, 'state' => $this->paymentState($payment)])->header('Cache-Control', 'no-store');
    }

    public function status(string $externalId)
    {
        $reservation = Reservation::where('external_id', $externalId)->firstOrFail();
        $payment = $reservation->payments()->where('provider', 'stripe')->latest()->firstOrFail();
        $state = $this->paymentState($payment);
        $confirmed = $state === 'paid' && $reservation->status === ReservationStatus::Confirmed;

        return response()->json(['state' => $state, 'redirect_url' => $confirmed ? route('public.booking.success', $externalId) : null])->header('Cache-Control', 'no-store');
    }

    private function paymentState(Payment $payment): string
    {
        return ($payment->raw_data['requires_review'] ?? false) ? 'review' : $payment->status;
    }
}
