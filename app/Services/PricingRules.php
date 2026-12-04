<?php

namespace App\Services;

class PricingRules
{
    public static function error(array $tiers): ?string
    {
        if ($tiers === [] || count($tiers) > 50) {
            return 'Inserisci da una a 50 fasce tariffarie.';
        }

        $tiers = array_values($tiers);
        $expectedStart = 1;
        foreach ($tiers as $index => $tier) {
            if (! is_array($tier) || ! isset($tier['from_day'], $tier['price'])
                || filter_var($tier['from_day'], FILTER_VALIDATE_INT) === false
                || (int) $tier['from_day'] > 365000
                || ! is_scalar($tier['price'])
                || ! preg_match('/\A[0-9]{1,8}(?:\.[0-9]{1,2})?\z/', (string) $tier['price'])) {
                return 'Ogni fascia deve indicare un giorno iniziale e un prezzo valido con al massimo due decimali.';
            }
            if ((int) $tier['from_day'] !== $expectedStart) {
                return 'Le fasce devono partire dal giorno 1 ed essere consecutive, senza sovrapposizioni o giorni scoperti.';
            }
            $end = $tier['to_day'] ?? null;
            $last = $index === count($tiers) - 1;
            if ($end === null || $end === '') {
                if (! $last) {
                    return 'Solo l’ultima fascia può avere il giorno finale vuoto.';
                }
            } else {
                if (filter_var($end, FILTER_VALIDATE_INT) === false || (int) $end < $expectedStart || (int) $end > 365000) {
                    return 'Il giorno finale deve essere almeno uguale al giorno iniziale e non superiore a 365000.';
                }
                if ($last) {
                    return 'Lascia vuoto il giorno finale dell’ultima fascia: la sua tariffa vale per tutti i giorni successivi.';
                }
                $expectedStart = (int) $end + 1;
            }
        }

        return null;
    }

    public static function normalize(array $tiers): array
    {
        return array_values(array_map(fn (array $tier): array => [
            'from_day' => (int) $tier['from_day'],
            'to_day' => filled($tier['to_day'] ?? null) ? (int) $tier['to_day'] : null,
            'price' => number_format((float) $tier['price'], 2, '.', ''),
        ], $tiers));
    }
}
