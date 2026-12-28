@php($stay = $reservation->portal_stay)
<div class="pm-card" style="max-width:720px;margin-bottom:16px">
    <div class="pm-card-header" style="margin-bottom:8px">
        <span class="pm-badge amber">Modificata manualmente</span>
        <span class="pm-form-note">Le correzioni a date e prezzo restano dopo la sincronizzazione.</span>
    </div>
    <details>
        <summary style="cursor:pointer;font-size:14px;font-weight:600">Ripristina dati portale</summary>
        <form method="POST" action="{{ route('reservations.restore-portal-stay', $reservation) }}" style="margin-top:12px">
            @csrf
            @parkingContext
            @method('PUT')
            <input type="hidden" name="stay_version" value="{{ $reservation->stayVersion() }}">
            <p class="pm-form-note">Ultimi dati del portale</p>
            <p style="font-size:14px;margin:6px 0">
                {{ \Carbon\Carbon::parse($stay['starts_at'])->format('d/m/Y H:i') }} –
                {{ \Carbon\Carbon::parse($stay['ends_at'])->format('d/m/Y H:i') }}
                · {{ $stay['price'] === null ? 'Prezzo non indicato' : number_format((float) $stay['price'], 2, ',', '.').' €' }}
            </p>
            <p class="pm-form-note" style="margin-bottom:12px">
                Solo date e prezzo torneranno a seguire il portale. Le altre correzioni salvate resteranno invariate.
            </p>
            <button type="submit" class="pm-btn pm-btn-secondary pm-btn-sm">Conferma ripristino</button>
        </form>
    </details>
</div>
