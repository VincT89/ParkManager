<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Services\PaymentConfiguration;
use App\Services\PaymentConfirmationService;
use App\Services\StripeCheckoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Stripe\Checkout\Session;
use Stripe\Webhook;
use Throwable;

class StripeWebhookController extends Controller
{
    public function handle(Request $request, PaymentConfirmationService $confirmation, StripeCheckoutService $checkout, ?string $managementKey = null)
    {
        $configuration = app(PaymentConfiguration::class);
        $management = $configuration->webhookManagement($managementKey);
        $settings = $configuration->forManagement($management);
        if (blank($settings['stripe']['webhook_secret'] ?? null)) {
            return response()->json(['error' => 'Webhook non configurato.'], 503);
        }
        try {
            $event = Webhook::constructEvent($request->getContent(), $request->header('Stripe-Signature', ''), $settings['stripe']['webhook_secret']);
        } catch (\Exception $exception) {
            return response()->json(['error' => 'Notifica Stripe non valida.'], 400);
        }
        $object = $event->data->object ?? null;
        $query = fn () => Payment::where('provider', 'stripe')
            ->whereHas('reservation.parking', fn ($query) => $query->where('management_id', $management->id));
        try {
            if (in_array($event->type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed', 'checkout.session.expired'], true)) {
                $payment = $query()->where('provider_session_id', $object->id)->first();
                if (! $payment && isset($object->metadata->payment_id, $object->metadata->reservation_id)) {
                    $payment = $query()->whereKey($object->metadata->payment_id)
                        ->where('reservation_id', $object->metadata->reservation_id)->whereNull('provider_session_id')->first();
                }
                if ($payment) {
                    $checkout->syncSession($payment, Session::constructFrom($object->toArray()));
                    if ($event->type === 'checkout.session.async_payment_failed') {
                        DB::transaction(function () use ($payment): void {
                            $payment->reservation()->lockForUpdate()->firstOrFail();
                            $current = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
                            if ($current->status === 'pending') {
                                $current->update(['status' => 'failed']);
                            }
                        });
                    }
                }
            } elseif ($event->type === 'payment_intent.succeeded' && ($object->status ?? null) === 'succeeded') {
                $payment = $query()->where('provider_payment_id', $object->id)->first();
                if (! $payment && isset($object->metadata->payment_id, $object->metadata->reservation_id)) {
                    $payment = $query()->whereKey($object->metadata->payment_id)->where('reservation_id', $object->metadata->reservation_id)->first();
                }
                if ($payment) {
                    $payment = DB::transaction(function () use ($payment, $object): Payment {
                        $payment->reservation()->lockForUpdate()->firstOrFail();
                        $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
                        $raw = $payment->raw_data ?? [];
                        if (isset($raw['checkout_request']) && (
                            (string) ($object->metadata->payment_id ?? '') !== (string) $payment->id
                            || (string) ($object->metadata->reservation_id ?? '') !== (string) $payment->reservation_id
                            || ! is_bool($object->livemode) || $object->livemode !== $raw['livemode']
                        )) {
                            throw new LogicException('Stripe payment metadata mismatch.');
                        }
                        if ($payment->provider_payment_id && $payment->provider_payment_id !== $object->id) {
                            throw new LogicException('Stripe intent mismatch.');
                        }
                        $payment->update(['provider_payment_id' => $object->id]);

                        return $payment;
                    });
                    $confirmation->confirm($payment, (int) ($object->amount_received ?? 0), $object->currency ?? '',
                        array_intersect_key($object->toArray(), array_flip(['id', 'status', 'amount_received', 'currency', 'livemode'])), true);
                }
            }
        } catch (LogicException $exception) {
            Log::warning('Stripe: pagamento da verificare.', ['event_id' => $event->id, 'reason' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            Log::error('Stripe: elaborazione temporaneamente non disponibile.', ['event_id' => $event->id, 'exception_type' => get_class($exception)]);

            return response()->json(['error' => 'Elaborazione non disponibile.'], 500);
        }

        return response()->json(['received' => true]);
    }
}
