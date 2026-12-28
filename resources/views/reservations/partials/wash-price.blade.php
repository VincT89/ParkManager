<p class="pm-form-note">
    @if ($reservation->isPortalBooking())
        @if ($showTypeNote ?? false)
            <span style="display:block">Tipologia non indicata dal portale</span>
        @elseif ((float) $reservation->car_wash_surcharge <= 0)
            Segnalato dal portale
        @endif
        @if ((float) $reservation->car_wash_surcharge > 0)
            Prezzo sul portale <span style="white-space:nowrap">{{ number_format($reservation->car_wash_surcharge, 2, ',', '.') }} €</span>
        @endif
    @else
        Supplemento di {{ number_format($reservation->car_wash_surcharge, 2, ',', '.') }} € incluso nel totale.
    @endif
</p>
