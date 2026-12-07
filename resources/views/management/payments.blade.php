<x-app-layout>
    <x-slot name="header">
        <div>
            <div class="pm-page-title">Pagamenti</div>
            <div class="pm-page-subtitle">{{ $management->name }}</div>
        </div>
    </x-slot>

    <div class="pm-settings-form pm-settings-page">
        <x-flash-message />
        <form class="pm-card pm-form" method="POST" action="{{ route('management.payments.update') }}" autocomplete="off">
            @csrf
            @parkingContext
            @method('PUT')
            <h2 class="pm-card-title">Collega Stripe</h2>
            <p class="pm-form-note">Queste impostazioni valgono per tutti i parcheggi della gestione {{ $management->name }}. La modalità prova non sposta denaro.</p>
            <p class="pm-form-note">Il sito continua a confermare le prenotazioni con pagamento all’arrivo. Il pulsante per pagare online sarà attivato separatamente.</p>

            <div class="pm-form-group">
                <label for="stripe-mode" class="pm-label">Modalità</label>
                <select id="stripe-mode" name="mode" class="pm-select">
                    <option value="test" @selected(old('mode', $mode) === 'test')>Prova — senza incassi reali</option>
                    <option value="live" @selected(old('mode', $mode) === 'live')>Reale — incassi sul conto Stripe</option>
                </select>
                @error('mode') <p class="pm-form-note" role="alert">{{ $message }}</p> @enderror
            </div>

            <div class="pm-form-group">
                <label for="stripe-public-key" class="pm-label">Chiave pubblica</label>
                @php($keyValue = old('public_key', $publicKey))
                <input id="stripe-public-key" class="pm-input" name="public_key" type="text" maxlength="255" spellcheck="false"
                       value="{{ is_string($keyValue) ? $keyValue : '' }}" placeholder="pk_test_… oppure pk_live_…">
                @error('public_key') <p class="pm-form-note" role="alert">{{ $message }}</p> @enderror
            </div>

            @foreach (['secret_key' => ['Chiave segreta', $hasSecret], 'webhook_secret' => ['Segreto di firma delle notifiche', $hasWebhookSecret]] as $field => [$label, $saved])
                <div class="pm-form-group">
                    <label for="stripe-{{ $field }}" class="pm-label">{{ $label }}</label>
                    <input id="stripe-{{ $field }}" class="pm-input" name="credentials[{{ $field }}]" type="password"
                           maxlength="255" autocomplete="new-password" aria-describedby="stripe-{{ $field }}-help">
                    <p id="stripe-{{ $field }}-help" class="pm-form-note">{{ $saved ? 'Dato salvato. Lascia vuoto per conservarlo.' : 'Dato non ancora inserito.' }}</p>
                    @error('credentials.'.$field) <p class="pm-form-note" role="alert">{{ $message }}</p> @enderror
                </div>
            @endforeach

            <fieldset class="pm-settings-section">
                <legend>Notifiche da Stripe</legend>
                <div class="pm-form-group">
                    <label for="stripe-webhook-url" class="pm-label">Indirizzo da inserire su Stripe</label>
                    <input id="stripe-webhook-url" class="pm-input" readonly value="{{ $webhookUrl }}" onclick="this.select()">
                </div>
                <p class="pm-form-note">Nella Dashboard Stripe apri Webhooks, aggiungi questo indirizzo e seleziona gli eventi qui sotto. Copia poi il segreto di firma nel campo precedente. Usa l’indirizzo HTTPS del sito pubblicato.</p>
                <ul>
                    <li>checkout.session.completed</li>
                    <li>checkout.session.async_payment_succeeded</li>
                    <li>checkout.session.async_payment_failed</li>
                    <li>checkout.session.expired</li>
                    <li>payment_intent.succeeded</li>
                </ul>
                <p class="pm-form-note">Le chiavi si trovano nella sezione API keys dello stesso account e della stessa modalità. I dati sono salvati in modo cifrato. Il loro inserimento non verifica il collegamento: occorre completare una prenotazione di prova.</p>
            </fieldset>

            <div class="pm-form-group">
                <input type="hidden" name="enabled" value="0">
                <div class="pm-checkbox-group">
                    <input id="stripe-enabled" class="pm-checkbox" type="checkbox" name="enabled" value="1" @checked(in_array(old('enabled', $enabled), [true, 1, '1'], true))>
                    <label class="pm-checkbox-label" for="stripe-enabled">Abilita il collegamento Stripe</label>
                </div>
                <p class="pm-form-note">Disattivandolo blocchi i nuovi tentativi. I pagamenti già avviati continuano a ricevere le conferme.</p>
            </div>
            <div class="pm-form-actions"><button class="pm-btn pm-btn-primary" type="submit">Salva configurazione</button></div>
        </form>

        @if($reviewPayments->isNotEmpty())
            <div class="pm-card pm-form">
                <h2 class="pm-card-title">Pagamenti da verificare — {{ $activeParking?->name }}</h2>
                <p class="pm-form-note">Questi incassi richiedono un controllo su Stripe. La prenotazione non viene confermata automaticamente quando è già scaduta, annullata o saldata con un altro pagamento.</p>
                <div class="pm-table-wrapper">
                    <table class="pm-table">
                        <thead><tr><th>Prenotazione</th><th>Totale previsto</th><th>Ricevuto</th><th>Motivo</th><th></th></tr></thead>
                        <tbody>
                            @foreach($reviewPayments as $payment)
                                <tr>
                                    <td>{{ $payment->reservation->external_id }}</td>
                                    <td>{{ number_format($payment->amount, 2, ',', '.') }} {{ $payment->currency }}</td>
                                    <td>
                                        @if(isset($payment->raw_data['actual_amount_cents']))
                                            {{ number_format($payment->raw_data['actual_amount_cents'] / 100, 2, ',', '.') }} {{ $payment->raw_data['actual_currency'] ?? '' }}
                                        @else
                                            {{ number_format($payment->amount, 2, ',', '.') }} {{ $payment->currency }}
                                        @endif
                                    </td>
                                    <td>{{ $payment->raw_data['review_reason'] ?? 'Verifica richiesta' }}</td>
                                    <td><a class="pm-btn pm-btn-secondary pm-btn-sm" href="{{ route('reservations.show', $payment->reservation) }}">Apri prenotazione</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                {{ $reviewPayments->links() }}
            </div>
        @endif
    </div>
</x-app-layout>
