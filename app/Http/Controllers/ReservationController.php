<?php

namespace App\Http\Controllers;

use App\Models\Reservation;
use App\Models\ParkingListing;
use App\Models\Platform;
use App\Services\ReservationService;
use App\Services\PricingService;
use App\Models\ParkingProduct;
use Carbon\Carbon;
use App\Services\AvailabilityService;
use App\Services\WhatsAppReviewService;
use App\Enums\ReservationStatus;
use App\Enums\PaymentStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Exports\ReservationsExport;
use Maatwebsite\Excel\Facades\Excel;

class ReservationController extends Controller
{
    public function __construct(
        private ReservationService $reservationService,
        private AvailabilityService $availabilityService,
    ) {}

    public function index(Request $request)
    {
        if ($request->get('quick_filter') === 'arrivals_today') {
            $request->merge([
                'date_filter_type' => 'starts_at',
                'date_from' => now()->toDateString(),
                'date_to' => now()->toDateString(),
            ]);
        }

        if ($request->get('quick_filter') === 'departures_today') {
            $request->merge([
                'date_filter_type' => 'ends_at',
                'date_from' => now()->toDateString(),
                'date_to' => now()->toDateString(),
            ]);
        }

        $query = Reservation::query()
            ->with(['parkingListing.platform', 'parkingListing.parking', 'latestPayment']);

        if ($request->boolean('only_valet')) {
            $query->where('is_valet', true);
        }

        if ($request->boolean('with_car_wash')) {
            $query->withCarWash();
        }

        match ($request->sort_by) {
            'starts_at_asc'   => $query->orderBy('starts_at', 'asc'),
            'starts_at_desc'  => $query->orderBy('starts_at', 'desc'),
            'created_at_asc'  => $query->orderBy('created_at', 'asc'),
            default           => $query->orderBy('created_at', 'desc'), // Default: dalle più recenti inserite
        };

        // Filtro per piattaforma
        if ($request->filled('platform_id')) {
            $query->whereHas('parkingListing', function ($q) use ($request) {
                $q->where('platform_id', $request->platform_id);
            });
        }

        // Filtro per stato
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Filtro per data
        $dateColumn = $request->input('date_filter_type', 'starts_at');

        if (! in_array($dateColumn, ['starts_at', 'ends_at'], true)) {
            $dateColumn = 'starts_at';
        }

        if ($request->filled('date_from')) {
            $query->whereDate($dateColumn, '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate($dateColumn, '<=', $request->date_to);
        }

        // Filtro di ricerca globale (nome in AND, altri campi in OR)
        if ($request->filled('search')) {
            $search = trim(preg_replace('/\s+/', ' ', $request->search));
            $terms = collect(explode(' ', $search))->filter()->values();

            $query->where(function ($q) use ($search, $terms) {
                // AND sui termini del nome
                $q->where(function ($nameQuery) use ($terms) {
                    foreach ($terms as $term) {
                        $nameQuery->where('customer_name', 'like', '%' . $term . '%');
                    }
                })
                // OR sugli altri campi esatti
                ->orWhere('customer_email', 'like', '%' . $search . '%')
                ->orWhere('customer_phone', 'like', '%' . $search . '%')
                ->orWhere('license_plate', 'like', '%' . $search . '%')
                ->orWhere('flight_reference', 'like', '%' . $search . '%')
                ->orWhere('external_id', 'like', '%' . $search . '%');
            });
        }

        $reservations = $query->paginate(20)->withQueryString();
        $platforms    = Platform::active()->get();
        $statuses     = ReservationStatus::cases();

        return view('reservations.index', compact(
            'reservations',
            'platforms',
            'statuses'
        ));
    }

    public function create()
    {
        $listings  = ParkingListing::with('platform')
            ->active()
            ->get();
        $statuses  = ReservationStatus::cases();
        $products  = \App\Models\ParkingProduct::active()
            ->get();

        return view('reservations.create', compact('listings', 'statuses', 'products'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'parking_listing_id' => ['required', \Illuminate\Validation\Rule::exists('parking_listings', 'id')->where('parking_id', app(\App\Tenancy\ParkingContext::class)->parking?->id ?? 0)],
            'parking_product_id' => ['required', \Illuminate\Validation\Rule::exists('parking_products', 'id')->where('parking_id', app(\App\Tenancy\ParkingContext::class)->parking?->id ?? 0)],
            'customer_name'      => ['required', 'string', 'max:255'],
            'customer_email'     => ['nullable', 'email', 'max:255'],
            'customer_phone'     => ['nullable', 'string', 'max:50'],
            'license_plate'      => ['nullable', 'string', 'max:20'],
            'flight_reference'   => ['nullable', 'string', 'max:20'],
            'starts_at'          => ['required', 'date', 'before:ends_at'],
            'ends_at'            => ['required', 'date', 'after:starts_at'],
            'spots'              => ['required', 'integer', 'min:1'],
            'passengers_count'   => ['required', 'integer', 'min:1', 'max:9'],
            'price'              => ['nullable', 'numeric', 'min:0'],
            'notes'              => ['nullable', 'string'],
            'is_valet'           => ['sometimes', 'boolean'],
        ], ['is_valet.boolean' => 'Seleziona Parcheggio standard oppure Car valet.']);

        $validated['is_valet'] ??= false;

        if (!empty($validated['flight_reference'])) {
            $validated['flight_reference'] = strtoupper(trim($validated['flight_reference']));
        }

        $listing = ParkingListing::findOrFail($validated['parking_listing_id']);
        $result  = $this->reservationService->create($listing, $validated);

        if (! $result->success) {
            return back()
                ->withInput()
                ->withErrors(['availability' => $result->error]);
        }

        return redirect()
            ->route('reservations.index')
            ->with('success', 'Prenotazione creata con successo.');
    }

    public function show(Reservation $reservation)
    {
        $reservation->load(['parkingListing.platform', 'parkingListing.parking', 'parkingProduct', 'latestPayment']);

        return view('reservations.show', [
            'reservation' => $reservation,
            'reviewConsent' => WhatsAppReviewService::consentedNumber($reservation) !== null,
            'reviewPhone' => WhatsAppReviewService::internationalNumber($reservation->customer_phone),
        ]);
    }

    public function edit(Reservation $reservation)
    {
        $reservation->load('parkingListing.platform');
        $statuses = ReservationStatus::cases();
        $products = ParkingProduct::active()->get();

        return view('reservations.edit', compact('reservation', 'statuses', 'products'));
    }

    public function extensionQuote(Request $request, Reservation $reservation, PricingService $pricing)
    {
        abort_unless($reservation->isPortalBooking(), 404);
        $data = $request->validate([
            'parking_product_id' => ['required', 'integer'],
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i', 'before:ends_at'],
            'ends_at' => ['required', 'date_format:Y-m-d\TH:i', 'after:starts_at'],
            'spots' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'stay_version' => ['required', 'string', 'size:64'],
        ]);
        if ($data['stay_version'] !== $reservation->stayVersion()) {
            return response()->json(['message' => 'La prenotazione è cambiata. Ricarica la pagina.'], 409);
        }
        $product = ParkingProduct::active()->where('parking_id', $reservation->parking_id)
            ->findOrFail($data['parking_product_id']);

        try {
            $quote = $pricing->extensionQuote(
                $reservation, $product, Carbon::parse($data['starts_at']), Carbon::parse($data['ends_at']), $data['spots']
            );
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['quote' => $quote]);
    }

    public function restorePortalStay(Request $request, Reservation $reservation)
    {
        abort_unless($reservation->isPortalBooking(), 404);
        $data = $request->validate(['stay_version' => ['required', 'string', 'size:64']]);
        $result = $this->reservationService->update($reservation, $data, restorePortalStay: true);
        if (! $result->success) {
            return back()->withErrors(['availability' => $result->error]);
        }

        return redirect()->route('reservations.edit', $reservation)
            ->with('success', 'Date e prezzo ripristinati. Seguiranno di nuovo gli aggiornamenti del portale.');
    }

    public function update(Request $request, Reservation $reservation)
    {
        $validated = $request->validate([
            'parking_product_id' => ['required', \Illuminate\Validation\Rule::exists('parking_products', 'id')->where('parking_id', app(\App\Tenancy\ParkingContext::class)->parking?->id ?? 0)],
            'customer_name'  => ['required', 'string', 'max:255'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:50'],
            'license_plate'  => ['nullable', 'string', 'max:20'],
            'flight_reference' => ['nullable', 'string', 'max:20'],
            'starts_at'      => ['required', 'date', 'before:ends_at'],
            'ends_at'        => ['required', 'date', 'after:starts_at'],
            'spots'          => ['required', 'integer', 'min:1'],
            'passengers_count' => ['required', 'integer', 'min:1', 'max:9'],
            'status'         => ['required', \Illuminate\Validation\Rule::enum(ReservationStatus::class)],
            'price'          => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'stay_version'   => ['sometimes', 'string', 'size:64'],
            'use_extension_price' => ['sometimes', 'boolean'],
            'notes'          => ['nullable', 'string'],
            'is_valet'       => ['sometimes', 'nullable', 'boolean'],
        ], ['is_valet.boolean' => 'Seleziona Parcheggio standard oppure Car valet.']);

        /** Conserva i secondi importati quando il modulo invia gli stessi minuti visualizzati. */
        foreach (['starts_at', 'ends_at'] as $field) {
            if ($validated[$field] === $reservation->{$field}->format('Y-m-d\TH:i')) {
                $validated[$field] = $reservation->{$field}->toDateTimeString();
            }
        }

        if (!empty($validated['flight_reference'])) {
            $validated['flight_reference'] = strtoupper(trim($validated['flight_reference']));
        }

        $result = $this->reservationService->update($reservation, $validated);

        if (! $result->success) {
            return back()
                ->withInput()
                ->withErrors(['availability' => $result->error]);
        }

        return redirect()
            ->route('reservations.index')
            ->with('success', 'Prenotazione aggiornata con successo.');
    }

    public function destroy(Reservation $reservation)
    {
        $result = $this->reservationService->cancel($reservation);

        if (! $result->success) {
            return back()->withErrors(['error' => $result->error]);
        }

        return redirect()
            ->route('reservations.index')
            ->with('success', 'Prenotazione cancellata con successo.');
    }

    public function export(Request $request)
    {
        $filename = 'prenotazioni_' . now()->format('Y-m-d_His') . '.xlsx';

        return Excel::download(
            new ReservationsExport(
                parkingId: app(\App\Tenancy\ParkingContext::class)->parking?->id,
                platformId: $request->input('platform_id'),
                status:     $request->input('status'),
                dateFrom:   $request->input('date_from'),
                dateTo:     $request->input('date_to'),
                dateFilterType: $request->input('date_filter_type', 'starts_at'),
                onlyValet: $request->boolean('only_valet'),
                withCarWash: $request->boolean('with_car_wash'),
            ),
            $filename
        );
    }

    public function toggleMovement(Request $request, Reservation $reservation)
    {
        $validated = $request->validate([
            'type' => ['required', 'in:entered,exited'],
            'value' => ['required', 'boolean'],
        ]);

        if ($validated['type'] === 'entered') {
            $reservation->update(['has_entered' => $validated['value']]);
        } else {
            DB::transaction(function () use ($reservation, $validated): void {
                $current = Reservation::lockForUpdate()->findOrFail($reservation->id);
                $hasExited = (bool) $validated['value'];

                /** Una ripetizione della richiesta non riavvia il conteggio delle 24 ore. */
                if ($current->has_exited !== $hasExited) {
                    $current->has_exited = $hasExited;
                    $current->exited_at = $hasExited ? now()->timestamp : null;
                    $current->save();
                }
            }, 3);
        }

        return response()->json(['success' => true]);
    }

    public function markPaid(Reservation $reservation)
    {
        if ($reservation->parkingListing?->platform?->slug !== 'website') {
            return back()->with('error', 'Pagamento manuale disponibile solo per prenotazioni dal sito.');
        }

        $blocked = DB::transaction(function () use ($reservation): bool {
            $reservation = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            $payment = $reservation->payments()->latest('id')->lockForUpdate()->first();
            if (($payment && $payment->provider !== 'onsite') || $reservation->payments()->where(function ($query) {
                $query->where('raw_data->requires_review', true)
                    ->orWhere(fn ($query) => $query->where('provider', 'stripe')->where('status', 'pending'));
            })->exists()) {
                return true;
            }
            if (! $payment) {
                $payment = $reservation->payments()->create([
                    'provider' => 'onsite', 'status' => PaymentStatus::Pending->value,
                    'amount' => $reservation->price, 'currency' => 'EUR', 'raw_data' => ['source' => 'admin_manual_payment'],
                ]);
            }
            if ($payment->status !== PaymentStatus::Paid->value) {
                $payment->update(['status' => PaymentStatus::Paid->value, 'paid_at' => now()]);
            }
            return false;
        });
        if ($blocked) {
            return back()->with('error', 'Questo pagamento online deve essere verificato dal fornitore. Il saldo manuale è disponibile solo per i pagamenti in struttura.');
        }

        return back()->with('success', 'Pagamento segnato come pagato.');
    }
}
