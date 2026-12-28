<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\ParkingProduct;
use Carbon\Carbon;

class PricingService
{
    public const VALET_SURCHARGE = 10.0;

    public function amountForReservation(Reservation $reservation): int
    {
        // returns cents
        return (int) round($reservation->price * 100);
    }

    public function decimalAmountForReservation(Reservation $reservation): string
    {
        return number_format($reservation->price, 2, '.', '');
    }

    public function billableCalendarDays(Carbon $startsAt, Carbon $endsAt): int
    {
        return max(
            1,
            $startsAt->copy()->startOfDay()
                ->diffInDays($endsAt->copy()->startOfDay()) + 1
        );
    }

    /** Applica soltanto la differenza di sosta. Il totale salvato include già eventuali sconti ed extra del portale. */
    public function extensionQuote(
        Reservation $reservation,
        ParkingProduct $product,
        Carbon $startsAt,
        Carbon $endsAt,
        int $spots
    ): ?array {
        $before = $this->billableCalendarDays($reservation->starts_at, $reservation->ends_at);
        $after = $this->billableCalendarDays($startsAt, $endsAt);
        if ($after <= $before) {
            return null;
        }

        $oldParking = $this->totalForProduct($product, $reservation->starts_at, $reservation->ends_at, $spots);
        $newParking = $this->totalForProduct($product, $startsAt, $endsAt, $spots);
        $extra = (int) round($newParking * 100) - (int) round($oldParking * 100);
        $total = $reservation->price === null ? null : $this->amountForReservation($reservation) + $extra;
        if ($total > 9999999999) {
            throw new \InvalidArgumentException('Il totale della prenotazione supera l’importo massimo consentito.');
        }

        return [
            'days_added' => $after - $before,
            'base' => $reservation->price,
            'supplement' => $extra / 100,
            'total' => $total === null ? null : $total / 100,
        ];
    }

    public function totalForProduct(
        ParkingProduct $product,
        Carbon $startsAt,
        Carbon $endsAt,
        int $spots = 1
    ): float {
        if ($spots < 1) {
            throw new \InvalidArgumentException('Il numero di posti deve essere almeno uno.');
        }
        $days = $this->billableCalendarDays($startsAt, $endsAt);
        if ($product->minimum_price !== null && $product->maximum_price !== null && (float) $product->minimum_price > (float) $product->maximum_price) {
            throw new \InvalidArgumentException('Il prezzo massimo della sosta deve essere almeno uguale al prezzo minimo.');
        }
        $perSpot = (int) round((float) $product->price * 100) * $days;
        if ($product->pricing_mode === 'tiered') {
            $tiers = $product->pricing_tiers ?? [];
            if (PricingRules::error($tiers) !== null) {
                throw new \InvalidArgumentException('Le fasce tariffarie della categoria non sono configurate correttamente.');
            }
            $perSpot = 0;
            foreach ($tiers as $tier) {
                $end = $tier['to_day'] ?? $days;
                $chargedDays = max(0, min($days, (int) $end) - (int) $tier['from_day'] + 1);
                $perSpot += $chargedDays * (int) round((float) $tier['price'] * 100);
            }
        } elseif ($product->pricing_mode !== 'fixed') {
            throw new \InvalidArgumentException('La modalità tariffaria della categoria non è valida.');
        }

        /** Minimo e massimo limitano la sosta di ciascun posto; i supplementi vengono aggiunti una volta dal servizio di assegnazione. */
        if ($product->minimum_price !== null) {
            $perSpot = max($perSpot, (int) round((float) $product->minimum_price * 100));
        }
        if ($product->maximum_price !== null) {
            $perSpot = min($perSpot, (int) round((float) $product->maximum_price * 100));
        }
        $total = $perSpot * $spots;
        if ($total > 9999999999) {
            throw new \InvalidArgumentException('Il totale della sosta supera l’importo massimo consentito.');
        }

        return $total / 100;
    }
}
