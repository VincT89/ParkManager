@props(['reservation'])
@php
    $snapshot = $reservation->raw_data ?? [];
    $parkingPrice = $snapshot['parking_price'] ?? null;
    $description = $snapshot['parking_pricing_description'] ?? null;
    $extras = (float) ($snapshot['valet_surcharge'] ?? 0) + (float) $reservation->car_wash_surcharge;
    /** Un prezzo modificato manualmente non deve essere spiegato con le regole del preventivo originale. */
    $matches = is_numeric($parkingPrice) && round(((float) $parkingPrice + $extras) * 100) === round((float) $reservation->price * 100);
@endphp
@if($matches && is_string($description))
    <div style="margin-bottom:16px">
        <div><strong>Sosta{{ $reservation->spots > 1 ? ' per '.$reservation->spots.' auto' : '' }}: {{ number_format((float) $parkingPrice, 2, ',', '.') }} €</strong></div>
        <p class="pm-form-note pm-pricing-description">{{ $description }}</p>
    </div>
@endif
