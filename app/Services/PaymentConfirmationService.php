<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\ReservationStatus;
use App\Models\Payment;
use App\Models\Reservation;
use App\Tenancy\ParkingContext;
use Illuminate\Support\Facades\DB;
use LogicException;

class PaymentConfirmationService
{
    public function confirm(Payment $payment, int $actualPaidAmountInCents, string $actualCurrency, array $rawData = [], bool $recordStripeReceipt = false): Reservation
    {
        $parking = $payment->reservation->parking;
        $result = app(ParkingContext::class)->run($parking, fn () => DB::transaction(function () use ($payment, $actualPaidAmountInCents, $actualCurrency, $rawData, $recordStripeReceipt) {
            /** Tutti i percorsi bloccano prima la prenotazione, poi il pagamento, evitando conferme concorrenti e deadlock. */
            $reservation = Reservation::whereKey($payment->reservation_id)->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->status === PaymentStatus::Paid->value) {
                return $reservation;
            }
            $evidence = array_replace($payment->raw_data ?? [], ['last_confirmation' => $rawData]);
            $expectedCents = (int) round((float) $payment->amount * 100);
            $reason = strtoupper($payment->currency) !== strtoupper($actualCurrency) ? 'Currency mismatch'
                : ($expectedCents !== $actualPaidAmountInCents ? 'Amount mismatch' : null);
            if ($reason) {
                $payment->update(['status' => PaymentStatus::Failed->value, 'raw_data' => array_replace($evidence, [
                    'error' => $reason, 'requires_review' => $recordStripeReceipt,
                    'review_reason' => 'Importo o valuta ricevuti diversi dal previsto.',
                    'actual_amount_cents' => $actualPaidAmountInCents, 'actual_currency' => strtoupper($actualCurrency),
                ])]);

                return new LogicException($reason === 'Currency mismatch' ? 'Payment currency does not match reservation currency.' : 'Payment amount does not match reservation amount.');
            }
            $expired = $reservation->expires_at && $reservation->expires_at->isPast();
            $anotherPayment = $reservation->payments()->whereKeyNot($payment->id)->where('status', PaymentStatus::Paid->value)->exists();
            $priceChanged = $expectedCents !== (int) round((float) $reservation->price * 100);
            if ($reservation->status !== ReservationStatus::Pending || $expired || $anotherPayment || $priceChanged) {
                if ($recordStripeReceipt) {
                    /** Un incasso reale resta registrato; non rioccupiamo posti già liberati o confermiamo due volte la prenotazione. */
                    $payment->update(['status' => PaymentStatus::Paid->value, 'paid_at' => now(), 'raw_data' => array_replace($evidence, [
                        'requires_review' => true,
                        'review_reason' => $priceChanged ? 'Totale della prenotazione modificato durante il pagamento.' : ($anotherPayment ? 'È già presente un altro pagamento.' : 'Prenotazione già scaduta, annullata o confermata con un altro metodo.'),
                    ])]);
                    if ($reservation->status === ReservationStatus::Pending && $expired) {
                        $reservation->update(['status' => ReservationStatus::Cancelled]);
                    }

                    return $reservation;
                }
                if ($expired) {
                    $payment->update(['status' => PaymentStatus::Expired->value, 'raw_data' => $evidence]);
                }

                return new LogicException($expired ? 'Reservation payment window expired.' : 'Reservation is not pending.');
            }
            $payment->update(['status' => PaymentStatus::Paid->value, 'raw_data' => $evidence, 'paid_at' => now()]);
            $reservation->update(['status' => ReservationStatus::Confirmed, 'expires_at' => null]);

            return $reservation;
        }));
        /** L'errore viene sollevato dopo il commit: il motivo del rifiuto non deve andare perso nel rollback. */
        if ($result instanceof LogicException) {
            throw $result;
        }

        return $result;
    }
}
