<?php

namespace App\Services;

use App\Models\Parking;
use App\Enums\CarWashType;
use Carbon\Carbon;
use Exception;

class ParkingAssignmentService
{
    protected AvailabilityService $availabilityService;
    protected PricingService $pricingService;

    public function __construct(AvailabilityService $availabilityService, PricingService $pricingService)
    {
        $this->availabilityService = $availabilityService;
        $this->pricingService = $pricingService;
    }

    /** Restituisce il parcheggio disponibile, il totale e i supplementi applicati ai servizi scelti. */
    public function findFirstAvailable(
        string $productCode,
        Carbon $startsAt,
        Carbon $endsAt,
        int $spots = 1,
        bool $isValet = false,
        ?CarWashType $carWash = null
    ): array {
        // Recupera i parcheggi attivi ordinati (deterministico per id)
        $parkings = Parking::active()->orderBy('id', 'asc')->get();
        $reason = 'Nessun parcheggio disponibile per le date e il prodotto richiesti.';

        foreach ($parkings as $parking) {
            // Cerca il prodotto logico corrispondente in questo parcheggio
            $product = $parking->products()->where('is_active', true)->where('code', $productCode)->first();

            if (!$product) {
                continue; // Questo parcheggio non offre questo prodotto o è inattivo
            }

            $product->setRelation('parking', $parking);
            $availability = $this->availabilityService->checkProductCapacity(
                $product,
                $startsAt,
                $endsAt,
                $spots
            );

            if (! $availability->available && $parkings->count() === 1) {
                $reason = $availability->reason;
            }

            if ($availability->available) {
                // Calcola il prezzo base usando PricingService
                $totalPrice = $this->pricingService->totalForProduct(
                    $product,
                    $startsAt,
                    $endsAt,
                    $spots
                );
                $valetSurcharge = $isValet ? PricingService::VALET_SURCHARGE : 0.0;
                $carWashSurcharge = $carWash ? $parking->carWashPrice($carWash) : 0.0;
                $price = round($totalPrice + $valetSurcharge + $carWashSurcharge, 2);
                if ($price > 99999999.99) {
                    throw new \InvalidArgumentException('Il totale della prenotazione supera l’importo massimo consentito.');
                }

                return [
                    'parking' => $parking,
                    'product' => $product,
                    'price'   => $price,
                    'parking_price' => $totalPrice,
                    'valet_surcharge' => $valetSurcharge,
                    'car_wash_surcharge' => $carWashSurcharge,
                ];
            }
        }

        throw new Exception($reason);
    }
}
