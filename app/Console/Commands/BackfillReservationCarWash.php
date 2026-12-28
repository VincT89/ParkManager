<?php

namespace App\Console\Commands;

use App\Integrations\Support\PortalCarWash;
use App\Models\Parking;
use App\Models\ParkingListing;
use App\Models\Reservation;
use App\Tenancy\ParkingContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillReservationCarWash extends Command
{
    protected $signature = 'reservations:backfill-car-wash {parking : ID del parcheggio} {--dry-run : Mostra solo i conteggi}';

    protected $description = 'Recupera i lavaggi dagli extra già ricevuti dai portali, senza modificare i totali';

    public function handle(ParkingContext $context): int
    {
        $id = (string) $this->argument('parking');
        $parking = ctype_digit($id) ? Parking::find($id) : null;
        if (! $parking) {
            $this->error('Indica un parcheggio esistente.');

            return self::FAILURE;
        }

        return $context->run($parking, function () use ($parking) {
            $found = $updated = 0;
            $listings = ParkingListing::with('platform')->where('parking_id', $parking->id)
                ->whereHas('platform', fn ($query) => $query->whereIn('slug', ['parkos', 'parking-my-car', 'vologio']))->get();

            foreach ($listings as $listing) {
                $rows = Reservation::where('parking_listing_id', $listing->id)
                    ->whereNull('car_wash')->where('car_wash_surcharge', 0)->whereNotNull('raw_data')
                    ->select(['id', 'raw_data'])->lazyById(200);

                foreach ($rows as $row) {
                    $payload = $row->raw_data;
                    $wash = is_array($payload) ? PortalCarWash::fromPayload($listing->platform->slug, $payload) : null;
                    if (! $wash?->type) {
                        continue;
                    }
                    $found++;
                    if ($this->option('dry-run')) {
                        continue;
                    }

                    /** Non sovrascrivere una sincronizzazione concorrente e non modificare le date operative. */
                    $updated += DB::transaction(function () use ($parking, $listing, $row, $payload, $wash) {
                        $query = DB::table('reservations')->where('id', $row->id)->where('parking_id', $parking->id)
                            ->where('parking_listing_id', $listing->id)->whereNull('car_wash')->where('car_wash_surcharge', 0);
                        $current = (clone $query)->lockForUpdate()->first(['raw_data']);
                        if (! $current || json_decode($current->raw_data, true) !== $payload) {
                            return 0;
                        }

                        return $query->update($wash->attributes());
                    });
                }
            }

            $this->info("Lavaggi riconosciuti $found. Prenotazioni aggiornate $updated.");

            return self::SUCCESS;
        });
    }
}
