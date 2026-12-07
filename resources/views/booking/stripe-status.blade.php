@extends('layouts.public')

@section('content')
    <div class="pm-card" style="max-width:560px;margin:0 auto;padding:32px">
        <h1 class="pm-card-title">Verifica del pagamento</h1>
        <p style="margin-top:16px">Prenotazione <strong class="pm-reference-inline">{{ $reservation->external_id }}</strong></p>
        <p id="stripe-status-message" role="status" aria-live="polite" style="margin-top:16px">
            @if($state === 'unavailable')
                Non riusciamo a contattare il servizio di pagamento. Riprova tra poco dalla stessa prenotazione: il tentativo già avviato verrà recuperato.
            @elseif($state === 'review')
                Abbiamo ricevuto una notifica di pagamento, ma la prenotazione richiede un controllo del parcheggio. Contattaci indicando il riferimento qui sopra. Non effettuare un altro pagamento.
            @elseif(in_array($state, ['failed', 'expired', 'cancelled']))
                Il tentativo di pagamento non è stato completato. Contatta il parcheggio indicando il riferimento qui sopra prima di riprovare.
            @else
                Stiamo verificando la conferma del pagamento. Non effettuare un altro pagamento: questa pagina si aggiornerà automaticamente.
            @endif
        </p>
        @if(in_array($state, ['pending', 'unavailable']))
            <form method="POST" action="{{ route('public.booking.stripe.checkout', $reservation->external_id) }}" style="margin-top:20px">
                @csrf
                <button class="pm-btn pm-btn-secondary" type="submit">Riprendi lo stesso pagamento</button>
            </form>
        @endif
        @if($state === 'pending')
            <script>
                (() => {
                    let attempts = 0;
                    const poll = async () => {
                        try {
                            const response = await fetch(@json(route('public.booking.stripe.status', $reservation->external_id)), {headers: {'Accept': 'application/json'}, cache: 'no-store'});
                            if (response.ok) {
                                const result = await response.json();
                                if (result.redirect_url) { window.location.replace(result.redirect_url); return; }
                                if (['review', 'failed', 'expired', 'cancelled'].includes(result.state)) { window.location.reload(); return; }
                            }
                        } catch (_) {}
                        if (++attempts < 30) { window.setTimeout(poll, 2000); }
                        else { document.getElementById('stripe-status-message').textContent = 'La conferma sta impiegando più tempo del previsto. Contatta il parcheggio con il riferimento della prenotazione. Non effettuare un altro pagamento.'; }
                    };
                    window.setTimeout(poll, 2000);
                })();
            </script>
        @endif
    </div>
@endsection
