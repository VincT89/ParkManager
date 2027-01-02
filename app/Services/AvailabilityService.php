<?php

namespace App\Services;

use App\Enums\BlockType;
use App\Models\AvailabilityBlock;
use App\Models\Parking;
use App\Models\ParkingCapacityAllocation;
use App\Models\ParkingListing;
use App\Models\ParkingProduct;
use App\Models\Reservation;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AvailabilityService
{
    /**
     * Controlla la disponibilità su tutto il parcheggio.
     */
    public function checkParking(
        Parking $parking,
        Carbon $startsAt,
        Carbon $endsAt,
        int $spotsRequested = 1,
        ?ParkingListing $listing = null
    ): AvailabilityResult {
        throw new \LogicException('Global parking availability is deprecated. Use product-based checks only.');
    }

    /**
     * Controlla disponibilità su tutto il parcheggio escludendo un record (update).
     */
    public function checkParkingExcluding(
        Parking $parking,
        Carbon $startsAt,
        Carbon $endsAt,
        int $spotsRequested = 1,
        int $excludeReservationId = 0,
        ?ParkingListing $listing = null
    ): AvailabilityResult {
        throw new \LogicException('Global parking availability is deprecated. Use product-based checks only.');
    }

    /** Senza un canale interno si verifica la disponibilità per una nuova prenotazione sul sito. */
    public function checkProductCapacity(
        ParkingProduct $product,
        Carbon $startsAt,
        Carbon $endsAt,
        int $spotsRequested = 1,
        ?int $internalListingId = null,
    ): AvailabilityResult {
        return $this->checkProductCapacityExcluding($product, $startsAt, $endsAt, $spotsRequested, 0, $internalListingId);
    }

    public function checkProductCapacityExcluding(
        ParkingProduct $product,
        Carbon $startsAt,
        Carbon $endsAt,
        int $spotsRequested = 1,
        int $excludeReservationId = 0,
        ?int $internalListingId = null,
    ): AvailabilityResult {
        if (! $product->is_active) {
            return AvailabilityResult::unavailable('Prodotto non attivo');
        }

        $parking = $product->parking;
        $blocks = $this->overlappingBlocks($product, $startsAt, $endsAt, $internalListingId);
        if ($blocks->contains('type', BlockType::SoldOut->value)) {
            return AvailabilityResult::unavailable(
                'Parcheggio al completo per il periodo selezionato. Ti invitiamo a scegliere altre date.'
            );
        }

        $categoryBlocks = $blocks->where('parking_product_id', $product->id);
        $availableSpots = $product->capacity - $this->occupiedSpots(
            $parking->id, $product->id, $startsAt, $endsAt, $excludeReservationId, $categoryBlocks
        );

        $globalBlocks = $blocks->whereNull('parking_product_id');
        /** Un blocco condiviso già programmato conserva il suo limite anche se cambia la modalità. */
        if ($parking->capacity_mode !== 'per_product' || $globalBlocks->isNotEmpty()) {
            $total = $parking->total_spots > 0 ? $parking->total_spots : 999999;
            $globalAvailable = $total - $this->occupiedSpots(
                $parking->id, null, $startsAt, $endsAt, $excludeReservationId, $globalBlocks
            );
            $availableSpots = min($availableSpots, $globalAvailable);
        }

        $availableSpots = max(0, $availableSpots);
        if ($availableSpots < $spotsRequested) {
            if ($internalListingId === null) {
                $message = match ($availableSpots) {
                    0 => 'Non ci sono posti disponibili per questa categoria nelle date selezionate.',
                    1 => 'Per le date selezionate resta un solo posto in questa categoria.',
                    default => "Per le date selezionate restano solo {$availableSpots} posti in questa categoria.",
                };

                return AvailabilityResult::unavailable($message, $availableSpots);
            }

            return AvailabilityResult::unavailable(
                "Posti insufficienti per la categoria {$product->name}: {$availableSpots} disponibili, {$spotsRequested} richiesti",
                $availableSpots
            );
        }

        return AvailabilityResult::available($availableSpots);
    }

    private function overlappingBlocks(
        ParkingProduct $product, Carbon $startsAt, Carbon $endsAt, ?int $internalListingId,
    ): Collection {
        if ($internalListingId !== null && $product->parking->capacity_mode === 'per_product') {
            return collect();
        }

        $siteTypes = [BlockType::SoldOut->value, BlockType::Partial->value];

        return AvailabilityBlock::active()
            ->where('parking_id', $product->parking_id)
            ->overlapping($startsAt, $endsAt)
            ->where(fn ($query) => $query->whereNull('parking_product_id')->orWhere('parking_product_id', $product->id))
            ->where(function ($query) use ($internalListingId) {
                $query->whereNull('parking_listing_id');
                if ($internalListingId !== null) {
                    $query->orWhere('parking_listing_id', $internalListingId);
                } else {
                    $query->orWhereHas('parkingListing.platform', fn ($platform) => $platform->where('slug', 'website'));
                }
            })
            ->when($internalListingId !== null, fn ($query) => $query->whereNotIn('type', $siteTypes))
            ->when($product->parking->capacity_mode === 'per_product', fn ($query) => $query->whereIn('type', $siteTypes))
            ->lockForUpdate()->toBase()->get(['type', 'parking_product_id', 'starts_at', 'ends_at', 'spots']);
    }

    private function occupiedSpots(
        int $parkingId, ?int $productId, Carbon $startsAt, Carbon $endsAt,
        int $excludeId, Collection $blocks,
    ): int {
        $reservations = Reservation::active()
            ->where('parking_id', $parkingId)
            ->when($productId, fn ($query) => $query->where('parking_product_id', $productId))
            ->when($excludeId, fn ($query) => $query->where('id', '!=', $excludeId))
            ->overlapping($startsAt, $endsAt)->lockForUpdate();
        $allocations = ParkingCapacityAllocation::active()
            ->where('parking_id', $parkingId)
            ->where('parking_product_id', $productId)
            ->overlapping($startsAt, $endsAt)->lockForUpdate();

        if (! $blocks->contains('type', BlockType::Partial->value)) {
            return (int) ($reservations->sum('spots') + $allocations->sum('spots') + $blocks->sum('spots'));
        }

        /** Un posto può essere riutilizzato quando finisce un blocco o una sosta. A parità di orario sommiamo prima tutte le variazioni. */
        $columns = ['starts_at', 'ends_at', 'spots'];
        $changes = [];
        $previousOccupation = 0;
        foreach ([$blocks, $reservations->toBase()->get($columns), $allocations->toBase()->get($columns)] as $rows) {
            foreach ($rows as $row) {
                if (($row->type ?? null) !== BlockType::Partial->value) {
                    $previousOccupation += $row->spots;
                }
                $changes[$row->starts_at] = ($changes[$row->starts_at] ?? 0) + $row->spots;
                $changes[$row->ends_at] = ($changes[$row->ends_at] ?? 0) - $row->spots;
            }
        }
        ksort($changes);
        $occupied = $peak = 0;
        foreach ($changes as $delta) {
            $occupied += $delta;
            $peak = max($peak, $occupied);
        }

        /** Un blocco parziale non deve mai riaprire posti già esclusi dal calcolo ordinario. */
        return max($peak, $previousOccupation);
    }

    public function checkAll(
        int $parkingId,
        Carbon $startsAt,
        Carbon $endsAt,
        int $spotsRequested = 1
    ): array {
        // Obsoleto/da ridisegnare, utile semmai per reportistica
        return [];
    }
}
