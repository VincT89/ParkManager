<?php

namespace App\Http\Controllers;

use App\Models\Parking;
use App\Models\ParkingProduct;
use App\Http\Requests\UpsertParkingProductsRequest;
use App\Services\PricingRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ParkingProductController extends Controller
{
    /**
     * Upsert all products for the specified parking.
     */
    public function upsertForParking(UpsertParkingProductsRequest $request, Parking $parking)
    {
        DB::transaction(function () use ($request, $parking) {
            $payloadProducts = $request->validated('products', []);

            foreach ($payloadProducts as $index => $prodData) {
                $isDelete = !empty($prodData['delete']) && $prodData['delete'] == true;
                $id = $prodData['id'] ?? null;

                if ($isDelete) {
                    if ($id) {
                        ParkingProduct::findOrFail($id)->update(['is_active' => false]);
                    }
                    continue;
                }

                $product = $id ? ParkingProduct::lockForUpdate()->findOrFail($id) : new ParkingProduct;
                $tiers = array_values(array_key_exists('pricing_tiers', $prodData) ? ($prodData['pricing_tiers'] ?? []) : ($product->pricing_tiers ?? []));
                $mappedData = [
                    'parking_id' => $parking->id,
                    'name' => $prodData['name'],
                    'code' => $prodData['code'],
                    'capacity' => $prodData['capacity'],
                    'price' => $prodData['price'] ?? $product->price ?? $tiers[0]['price'],
                    'is_active' => $prodData['is_active'] ?? false,
                    'sort_order' => $prodData['sort_order'] ?? 0,
                ];

                foreach (['pricing_mode', 'minimum_price', 'maximum_price'] as $field) {
                    if (array_key_exists($field, $prodData)) {
                        $mappedData[$field] = $prodData[$field];
                    }
                }
                if (array_key_exists('pricing_tiers', $prodData)) {
                    $mappedData['pricing_tiers'] = $tiers === [] ? null : PricingRules::normalize($tiers);
                }

                $product->fill($mappedData);
                /** Ricontrolla i valori effettivi sotto lock: un aggiornamento parziale deve rispettare anche le impostazioni salvate da un altro amministratore. */
                if ($product->pricing_mode === 'tiered' && ($error = PricingRules::error($product->pricing_tiers ?? []))) {
                    throw ValidationException::withMessages(["products.{$index}.pricing_tiers" => $error]);
                }
                if ($product->minimum_price !== null && $product->maximum_price !== null && (float) $product->minimum_price > (float) $product->maximum_price) {
                    throw ValidationException::withMessages(["products.{$index}.maximum_price" => 'Il prezzo massimo deve essere almeno uguale al prezzo minimo.']);
                }
                $product->save();
            }
        });

        // Trigger Cache clear nel caso in cui i prodotti siano mutati e l'AlertCount debba refresharsi
        if (auth()->check()) {
            cache()->forget('alert_count_' . auth()->id() . '_parking_' . $parking->id);
        }

        return redirect()->route('parkings.edit', $parking)->with('success', 'Prodotti del parcheggio aggiornati correttamente.');
    }
}
