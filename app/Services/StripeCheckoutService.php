<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\ReservationStatus;
use App\Models\Management;
use App\Models\Payment;
use App\Models\Reservation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Stripe\Checkout\Session;

class StripeCheckoutService
{
    public function __construct(private StripeGateway $gateway, private PaymentConfiguration $configuration, private PaymentConfirmationService $confirmation) {}

    public function start(Reservation $reservation): Session
    {
        $payment = DB::transaction(function () use ($reservation): Payment {
            /** Il blocco condiviso protegge il tentativo da cambi di credenziali senza confliggere con le chiavi esterne dei registri attività. */
            $management = Management::sharedLock()->findOrFail($reservation->parking->management_id);
            /** Stesso ordine dei blocchi usato dall'assegnazione dei posti quando prolunghiamo la disponibilità riservata. */
            \App\Models\Parking::whereKey($reservation->parking_id)->lockForUpdate()->firstOrFail();
            \App\Models\ParkingProduct::whereKey($reservation->parking_product_id)->lockForUpdate()->firstOrFail();
            $reservation = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            abort_unless($reservation->status === ReservationStatus::Pending, 409, 'Prenotazione già confermata o annullata.');
            abort_if(! $reservation->expires_at || $reservation->expires_at->isPast(), 410, 'Prenotazione scaduta.');
            abort_if((float) $reservation->price <= 0, 422, 'Questa prenotazione non richiede un pagamento online.');
            $payment = $reservation->payments()->where('provider', 'stripe')->where('status', 'pending')->lockForUpdate()->first();
            if ($payment) {
                abort_if((int) round((float) $payment->amount * 100) !== (int) round((float) $reservation->price * 100), 409, 'Importo modificato mentre il pagamento era in corso. Contatta il parcheggio.');

                return $payment;
            }
            $settings = $this->configuration->requireProvider('stripe', $management);
            abort_if($reservation->payments()->where('status', 'paid')->exists(), 409, 'Prenotazione già pagata.');
            abort_if($reservation->payments()->where('provider', '!=', 'stripe')->where('status', 'pending')->exists(), 409, 'È già presente un altro pagamento in corso.');
            abort_if($reservation->payments()->where('provider', 'stripe')->whereNotNull('raw_data->checkout_request')->exists(), 409, 'Il tentativo di pagamento è concluso. Contatta il parcheggio prima di riprovare.');

            /** Stripe richiede almeno 30 minuti; un minuto aggiuntivo copre il tempo della richiesta. Il posto resta riservato per altri 5 minuti per le notifiche. */
            $checkoutExpires = now()->addMinutes(31)->startOfSecond();
            $reservation->update(['expires_at' => $checkoutExpires->copy()->addMinutes(5)]);
            $payment = $reservation->payments()->create(['provider' => 'stripe', 'status' => 'pending', 'amount' => $reservation->price, 'currency' => 'EUR']);
            $parameters = [
                'mode' => 'payment', 'payment_method_types' => ['card'], 'locale' => 'it', 'expires_at' => $checkoutExpires->timestamp,
                'client_reference_id' => $reservation->external_id, 'customer_email' => $reservation->customer_email,
                'metadata' => ['reservation_id' => (string) $reservation->id, 'payment_id' => (string) $payment->id],
                'payment_intent_data' => ['metadata' => ['reservation_id' => (string) $reservation->id, 'payment_id' => (string) $payment->id]],
                'line_items' => [['quantity' => 1, 'price_data' => [
                    'currency' => 'eur', 'unit_amount' => (int) round((float) $payment->amount * 100),
                    'product_data' => ['name' => 'Prenotazione parcheggio #'.$reservation->external_id],
                ]]],
                'success_url' => route('public.booking.stripe.return', $reservation->external_id).'?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => route('public.booking.payment', $reservation->external_id),
            ];
            $payment->update(['raw_data' => [
                'checkout_request' => $parameters, 'idempotency_key' => (string) Str::uuid(),
                'credential_fingerprint' => hash('sha256', $settings['stripe']['secret_key']),
                'livemode' => str_contains($settings['stripe']['secret_key'], '_live_'),
            ]]);

            return $payment;
        });
        $settings = $this->configuration->forManagement($reservation->parking->management->fresh());
        $secret = $settings['stripe']['secret_key'];
        $raw = $payment->raw_data ?? [];
        if (isset($raw['credential_fingerprint'])) {
            abort_unless(hash_equals($raw['credential_fingerprint'], hash('sha256', $secret)), 409, 'Configurazione cambiata durante il pagamento. Contatta il parcheggio.');
        }
        if ($payment->provider_session_id) {
            $session = $this->gateway->retrieveSession($secret, $payment->provider_session_id);
        } else {
            abort_if(($raw['checkout_request']['expires_at'] ?? 0) <= now()->timestamp, 410, 'Tempo per il pagamento scaduto.');
            /** Il tentativo e i parametri sono già persistiti: anche dopo un timeout riusiamo la stessa operazione Stripe. */
            $session = $this->gateway->createSession($secret, $raw['checkout_request'], $raw['idempotency_key']);
        }
        $this->syncSession($payment, $session);

        return $session;
    }

    public function refresh(Payment $payment): Session
    {
        $settings = $this->configuration->forManagement($payment->reservation->parking->management);
        abort_if(blank($settings['stripe']['secret_key'] ?? null), 503, 'Configurazione Stripe non disponibile.');
        $session = $this->gateway->retrieveSession($settings['stripe']['secret_key'], $payment->provider_session_id);
        $this->syncSession($payment, $session);

        return $session;
    }

    public function syncSession(Payment $payment, Session $session): void
    {
        $payment = DB::transaction(function () use ($payment, $session): Payment {
            $payment->reservation()->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $raw = $payment->raw_data ?? [];
            if ($payment->provider_session_id && $payment->provider_session_id !== $session->id) {
                throw new LogicException('Stripe session mismatch.');
            }
            if (isset($raw['checkout_request']) || ! $payment->provider_session_id) {
                if ((string) ($session->metadata->payment_id ?? '') !== (string) $payment->id
                    || (string) ($session->metadata->reservation_id ?? '') !== (string) $payment->reservation_id
                    || ! is_bool($session->livemode) || $session->livemode !== ($raw['livemode'] ?? false)) {
                    throw new LogicException('Stripe payment metadata mismatch.');
                }
            }
            $intentId = $session->payment_intent ?? null;
            if ($payment->provider_payment_id && is_string($intentId) && $payment->provider_payment_id !== $intentId) {
                throw new LogicException('Stripe intent mismatch.');
            }
            $payment->update(['provider_session_id' => $session->id,
                'provider_payment_id' => is_string($intentId) ? $intentId : $payment->provider_payment_id]);
            if ($session->status === 'expired' && $payment->status === PaymentStatus::Pending->value) {
                $payment->update(['status' => PaymentStatus::Expired->value]);
            }

            return $payment;
        });
        if ($session->status === 'complete' && $session->payment_status === 'paid') {
            $this->confirmation->confirm($payment, (int) ($session->amount_total ?? 0), $session->currency ?? '', $this->evidence($session), true);
        }
    }

    public function closeExpired(Payment $payment): void
    {
        if (! $payment->provider_session_id) {
            return;
        }
        $session = $this->refresh($payment);
        if ($session->status === 'open') {
            $settings = $this->configuration->forManagement($payment->reservation->parking->management);
            $session = $this->gateway->expireSession($settings['stripe']['secret_key'], $session->id);
            $this->syncSession($payment->fresh(), $session);
        }
    }

    public function evidence(Session $session): array
    {
        return array_intersect_key($session->toArray(), array_flip(['id', 'status', 'payment_status', 'payment_intent', 'amount_total', 'currency', 'livemode']));
    }
}
