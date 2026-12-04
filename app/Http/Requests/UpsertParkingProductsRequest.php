<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use App\Models\ParkingProduct;
use App\Models\Reservation;
use App\Services\PricingRules;

class UpsertParkingProductsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('manage-parkings');
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'products' => ['array'],
            'products.*' => ['array'],
            'products.*.id' => ['nullable', 'integer', 'distinct', \Illuminate\Validation\Rule::exists('parking_products', 'id')->where('parking_id', app(\App\Tenancy\ParkingContext::class)->parking?->id ?? 0)],
            'products.*.delete' => ['boolean'],
            'products.*.name' => ['required_if:products.*.delete,false', 'string', 'max:255', 'distinct:strict'],
            'products.*.code' => ['required_if:products.*.delete,false', 'string', 'max:255', 'distinct:strict', 'regex:/^[a-z0-9_]+$/'],
            'products.*.capacity' => ['required_if:products.*.delete,false', 'integer', 'min:0'],
            'products.*.price' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'products.*.pricing_mode' => ['sometimes', 'required', 'in:fixed,tiered'],
            'products.*.pricing_tiers' => ['sometimes', 'nullable', 'array', 'max:50'],
            'products.*.pricing_tiers.*' => ['array:from_day,to_day,price'],
            'products.*.pricing_tiers.*.from_day' => ['required', 'integer', 'min:1', 'max:365000'],
            'products.*.pricing_tiers.*.to_day' => ['nullable', 'integer', 'min:1', 'max:365000'],
            'products.*.pricing_tiers.*.price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'products.*.minimum_price' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'products.*.maximum_price' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'products.*.is_active' => ['boolean'],
            'products.*.sort_order' => ['nullable', 'integer'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                // Ignore if basic validation fails
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $products = $this->input('products', []);
                $activeCapacitySum = 0;

                $parking = $this->route('parking');

                foreach ($products as $index => $prod) {
                    $isDelete = $prod['delete'] ?? false;
                    $isActive = $prod['is_active'] ?? false;
                    $cap = (int) ($prod['capacity'] ?? 0);
                    $id = $prod['id'] ?? null;

                    if (! $isDelete) {
                        $existing = $id ? ParkingProduct::findOrFail($id) : null;
                        $mode = $prod['pricing_mode'] ?? $existing?->pricing_mode ?? 'fixed';
                        $price = array_key_exists('price', $prod) ? $prod['price'] : $existing?->price;
                        if ($mode === 'fixed' && blank($price)) {
                            $validator->errors()->add("products.{$index}.price", 'Inserisci il prezzo giornaliero della categoria.');
                        }
                        if ($mode === 'tiered') {
                            $tiers = array_key_exists('pricing_tiers', $prod) ? ($prod['pricing_tiers'] ?? []) : ($existing?->pricing_tiers ?? []);
                            if ($error = PricingRules::error($tiers)) {
                                $validator->errors()->add("products.{$index}.pricing_tiers", $error);
                            }
                        }
                        $minimum = array_key_exists('minimum_price', $prod) ? $prod['minimum_price'] : $existing?->minimum_price;
                        $maximum = array_key_exists('maximum_price', $prod) ? $prod['maximum_price'] : $existing?->maximum_price;
                        if ($minimum !== null && $maximum !== null && (float) $minimum > (float) $maximum) {
                            $validator->errors()->add("products.{$index}.maximum_price", 'Il prezzo massimo deve essere almeno uguale al prezzo minimo.');
                        }
                    }

                    // Regola: prodotto attivo non può avere capienza zero
                    if (!$isDelete && $isActive && $cap <= 0) {
                        $validator->errors()->add(
                            "products.{$index}.capacity", 
                            "Un prodotto attivo deve avere capacità maggiore di zero. Se intendi bloccare le vendite, spegni l'interruttore 'Attivo'."
                        );
                    }

                    // Regola di Sicurezza: Protezione contro Cancellazione Storica
                    if ($isDelete && $id) {
                        $reservationCount = Reservation::where('parking_product_id', $id)->count();
                        if ($reservationCount > 0) {
                            $validator->errors()->add(
                                "products.{$index}.delete",
                                "Il prodotto '{$prod['name']}' è associato a {$reservationCount} prenotazioni storiche. Non può essere eliminato dal DB. Per interrompere le vendite, togli la spunta da 'Attivo' invece di premere elimina."
                            );
                        }
                    }

                    // Validazione riduzione capienza rischiosa
                    if (!$isDelete && $id && $cap > 0) {
                        $maxOccupied = 0;
                        for ($i = 0; $i < 30; $i++) {
                            $day = \Carbon\Carbon::today()->addDays($i);
                            $dayOccupied = Reservation::where('parking_product_id', $id)
                                ->active()
                                ->overlapping($day, $day->copy()->addDay())
                                ->sum('spots');
                            if ($dayOccupied > $maxOccupied) {
                                $maxOccupied = $dayOccupied;
                            }
                        }

                        if ($cap < $maxOccupied) {
                            $validator->errors()->add(
                                "products.{$index}.capacity",
                                "Impossibile abbassare la capacità a {$cap}. Ci sono giornate future con già {$maxOccupied} veicoli prenotati per questa tipologia."
                            );
                        }
                    }

                    // Se è attivo e non marcato delete, fa volume
                    if (!$isDelete && $isActive) {
                        $activeCapacitySum += $cap;
                    }
                }

                // REGOLA PRINCIPALE: Prevenzione doppia verità e overbooking
                if ($activeCapacitySum > $parking->total_spots) {
                    $validator->errors()->add(
                        'general', 
                        "La somma delle capacità dei prodotti attivi ({$activeCapacitySum}) eccede i posti fisici totali configurati ({$parking->total_spots}). Riduci le quantità o alza la capienza fisica per poter salvare."
                    );
                }
            }
        ];
    }

    public function attributes(): array
    {
        return [
            'products.*.price' => 'tariffa giornaliera',
            'products.*.pricing_mode' => 'modalità tariffaria',
            'products.*.pricing_tiers' => 'fasce tariffarie',
            'products.*.pricing_tiers.*.from_day' => 'giorno iniziale della fascia',
            'products.*.pricing_tiers.*.to_day' => 'giorno finale della fascia',
            'products.*.pricing_tiers.*.price' => 'prezzo giornaliero della fascia',
            'products.*.minimum_price' => 'prezzo minimo della sosta',
            'products.*.maximum_price' => 'prezzo massimo della sosta',
        ];
    }
}
