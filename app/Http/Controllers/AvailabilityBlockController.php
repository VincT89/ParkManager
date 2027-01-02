<?php

namespace App\Http\Controllers;

use App\Enums\BlockType;
use App\Models\AvailabilityBlock;
use App\Models\Parking;
use App\Tenancy\ParkingContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AvailabilityBlockController extends Controller
{
    public function index()
    {
        $blocks = AvailabilityBlock::active()
            ->with(['parkingProduct', 'parkingListing.platform', 'createdBy'])
            ->orderByDesc('starts_at')
            ->paginate(20);

        return view('availability-blocks.index', compact('blocks'));
    }

    public function create(ParkingContext $context)
    {
        $parking = Parking::active()->findOrFail($context->parking?->id);
        $products = $parking->capacity_mode === 'per_product'
            ? $parking->products()->where('is_active', true)->orderBy('name')->get()
            : collect();

        return view('availability-blocks.create', compact('parking', 'products'));
    }

    public function store(Request $request, ParkingContext $context)
    {
        $partial = $request->input('type') === BlockType::Partial->value;
        $validated = $request->validate([
            'parking_id' => ['required', 'integer', Rule::in([$context->parking?->id])],
            'parking_listing_id' => ['prohibited'],
            'type' => ['required', Rule::enum(BlockType::class)->only([BlockType::SoldOut, BlockType::Partial])],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'spots' => [Rule::excludeIf(! $partial), 'required', 'integer', 'min:1'],
            'parking_product_id' => [Rule::excludeIf(! $partial), 'nullable', 'integer'],
            'reason' => ['nullable', 'string', 'max:255'],
        ], [
            'ends_at.after' => 'La fine del blocco deve essere successiva all’inizio.',
            'spots.required' => 'Indica quanti posti vuoi bloccare.',
            'spots.min' => 'Blocca almeno un posto.',
        ]);

        DB::transaction(function () use ($validated, $partial) {
            /** Stesso ordine di blocco della prenotazione online, anche per le categorie separate. */
            $parking = Parking::active()->lockForUpdate()->findOrFail($validated['parking_id']);
            $product = null;

            if ($partial) {
                if ($parking->capacity_mode === 'per_product') {
                    $product = $parking->products()->where('is_active', true)
                        ->lockForUpdate()->find($validated['parking_product_id'] ?? null);
                    if (! $product) {
                        throw ValidationException::withMessages(['parking_product_id' => 'Seleziona una categoria attiva del parcheggio.']);
                    }
                } elseif (isset($validated['parking_product_id'])) {
                    throw ValidationException::withMessages(['parking_product_id' => 'La capienza è condivisa. Riapri il modulo per aggiornare i dati.']);
                }

                $capacity = $product?->capacity ?? $parking->total_spots;
                if ($validated['spots'] > $capacity) {
                    throw ValidationException::withMessages(['spots' => "Puoi bloccare al massimo {$capacity} posti."]);
                }
            }

            $parking->blocks()->create([
                'type' => $validated['type'],
                'parking_product_id' => $product?->id,
                'starts_at' => $validated['starts_at'],
                'ends_at' => $validated['ends_at'],
                'spots' => $partial ? $validated['spots'] : 0,
                'reason' => $validated['reason'] ?? null,
                'created_by' => auth()->id(),
            ]);
        });

        return redirect()->route('availability-blocks.index')
            ->with('success', 'Blocco creato. La disponibilità sul sito è aggiornata.');
    }

    public function destroy(AvailabilityBlock $availabilityBlock)
    {
        $availabilityBlock->update(['is_active' => false]);

        return redirect()->route('availability-blocks.index')
            ->with('success', 'Blocco rimosso. La disponibilità sul sito è aggiornata.');
    }
}
