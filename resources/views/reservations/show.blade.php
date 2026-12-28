<x-app-layout>
    <x-slot name="header">
        <div>
            <div class="pm-page-title">Dettaglio prenotazione</div>
            <div class="pm-page-subtitle">{{ $reservation->external_id }}</div>
        </div>
        <div style="display:flex;gap:8px;align-items:center">
            <a href="{{ route('reservations.index') }}" class="pm-btn pm-btn-secondary">
                Torna alla lista
            </a>
            <a href="{{ route('reservations.edit', $reservation) }}" class="pm-btn pm-btn-primary">
                Modifica
            </a>
        </div>
    </x-slot>

    <x-flash-message />
    <div class="pm-card pm-animate pm-reservation-details">
        
        <div class="pm-reservation-heading">
            <div>
                <h2 style="font-size: 20px; font-weight: 600; color: var(--pm-text); margin-bottom: 8px;">{{ $reservation->customer_name }}</h2>
                @if ($reservation->customer_email)
                    <div style="color: var(--pm-text-muted); font-size: 14px;">{{ $reservation->customer_email }}</div>
                @endif
                @if ($reservation->customer_phone)
                    <div style="color: var(--pm-text-muted); font-size: 14px;">{{ $reservation->customer_phone }}</div>
                @endif
            </div>
            <div style="text-align: right;">
                @php
                    $statusColor = match ($reservation->status) {
                        \App\Enums\ReservationStatus::Confirmed => 'green',
                        \App\Enums\ReservationStatus::Cancelled => 'red',
                        \App\Enums\ReservationStatus::Pending => 'amber',
                        default => 'gray',
                    };
                @endphp
                <span class="pm-badge {{ $statusColor }}" style="font-size: 14px; padding: 6px 12px; margin-bottom: 12px; display: inline-block;">
                    {{ $reservation->status->label() }}
                </span>
                <div style="font-family: var(--pm-mono); font-size: 13px; color: var(--pm-text-muted);">
                    Inserita il {{ $reservation->created_at->format('d/m/Y H:i') }}
                </div>
            </div>
        </div>

        <div class="pm-form-grid-2" style="margin-bottom: 32px;">
            <div>
                <div class="pm-label">Canale di vendita</div>
                <div style="font-weight: 500; font-size: 15px; color: var(--pm-text);">
                    <div class="pm-platform" style="display: inline-flex;">
                        <div class="pm-dot blue"></div>
                        {{ $reservation->parkingListing?->platform?->name ?? 'N/A' }}
                    </div>
                    @if ($reservation->portal_stay)
                        <span class="pm-badge amber">Modificata manualmente</span>
                    @endif
                </div>
            </div>
            <div>
                <div class="pm-label">Categoria / Tipologia Posto</div>
                <div style="font-weight: 500; font-size: 15px; color: var(--pm-text);">
                    {{ $reservation->parkingProduct?->name ?? 'Nessuna categoria' }}
                </div>
            </div>
            <div>
                <div class="pm-label">Tipo di servizio</div>
                <div style="font-weight: 500; font-size: 15px; color: var(--pm-text);">
                    {{ $reservation->is_valet === null ? 'Non specificato' : ($reservation->is_valet ? 'Car valet' : 'Parcheggio standard') }}
                </div>
            </div>
        </div>

        <div class="pm-form-grid-2" style="margin-bottom: 32px; background: var(--pm-bg); padding: 16px; border-radius: 8px; border: 1px solid var(--pm-border);">
            <div>
                <div class="pm-label">Arrivo previsto</div>
                <div style="font-weight: 600; font-size: 16px; color: var(--pm-text);">
                    {{ $reservation->starts_at->format('d/m/Y') }} <span style="color: var(--pm-text-muted);">alle</span> {{ $reservation->starts_at->format('H:i') }}
                </div>
            </div>
            <div>
                <div class="pm-label">Partenza prevista</div>
                <div style="font-weight: 600; font-size: 16px; color: var(--pm-text);">
                    {{ $reservation->ends_at->format('d/m/Y') }} <span style="color: var(--pm-text-muted);">alle</span> {{ $reservation->ends_at->format('H:i') }}
                </div>
            </div>
        </div>

        <div class="pm-reservation-facts">
            <div>
                <div class="pm-label">Veicolo / Targa</div>
                @if($reservation->license_plate)
                    <div style="font-family: var(--pm-mono); font-weight: 600; font-size: 15px; color: var(--pm-text); background: var(--pm-bg); padding: 4px 8px; border-radius: 4px; border: 1px solid var(--pm-border); display: inline-block;">
                        {{ $reservation->license_plate }}
                    </div>
                @else
                    <span class="pm-text-muted">-</span>
                @endif
            </div>
            <div>
                <div class="pm-label">Riferimento Volo</div>
                @if($reservation->flight_reference)
                    <a href="https://www.flightradar24.com/data/flights/{{ strtolower($reservation->flight_reference) }}" target="_blank" style="font-family: var(--pm-mono); font-size: 15px; font-weight: 600; color: var(--pm-accent); text-decoration: none; background: rgba(249, 96, 32, 0.1); padding: 4px 8px; border-radius: 4px; border: 1px solid rgba(249, 96, 32, 0.2); display: inline-block;">
                        {{ $reservation->flight_reference }}
                    </a>
                @else
                    <span class="pm-text-muted">-</span>
                @endif
            </div>
            <div>
                <div class="pm-label">Posti occupati</div>
                <div style="font-weight: 600; font-size: 18px; color: var(--pm-text);">
                    {{ $reservation->spots }}
                </div>
            </div>
            <div>
                <div class="pm-label">Numero persone</div>
                <div style="font-weight: 600; font-size: 18px; color: var(--pm-text);">
                    {{ $reservation->passengers_count ?? 1 }}
                </div>
            </div>
        </div>

        <div class="pm-form-grid-2" style="margin-bottom: 32px;">
            <div>
                <div class="pm-label">Totale Pratica</div>
                <div style="font-weight: 700; font-size: 20px; color: var(--pm-green);">
                    {{ $reservation->price !== null ? number_format((float) $reservation->price, 2, ',', '.').' €' : '—' }}
                </div>
                @if ($reservation->car_wash)
                    <x-car-wash-label :type="$reservation->car_wash" />
                    @include('reservations.partials.wash-price', ['showTypeNote' => $reservation->car_wash === \App\Enums\CarWashType::Unspecified])
                @endif
            </div>
        </div>

        @php
            $platformSlug = $reservation->parkingListing?->platform?->slug;
            $payment = $reservation->latestPayment;
            $reviewPayment = $reservation->payments()->where('raw_data->requires_review', true)->latest('id')->first();
        @endphp

        @if($platformSlug === 'website')
            <div style="margin-top: 32px; padding-top: 24px; border-top: 1px solid var(--pm-border);">
                <div class="pm-label" style="font-size: 16px; font-weight: 600; color: var(--pm-text); margin-bottom: 16px;">Stato Pagamento</div>
                
                @if($reviewPayment)
                    <span class="pm-badge amber" style="padding: 6px 12px; font-size: 14px;">Pagamento da verificare</span>
                    <p class="pm-form-note">{{ $reviewPayment->raw_data['review_reason'] ?? 'È richiesto un controllo del pagamento online.' }}</p>
                    @can('manage-parkings')
                        <a class="pm-btn pm-btn-secondary pm-btn-sm" href="{{ route('management.payments.edit') }}">Apri Pagamenti</a>
                    @else
                        <p class="pm-form-note">Chiedi all’amministratore di verificare l’incasso prima di richiedere un altro pagamento.</p>
                    @endcan
                @elseif($payment?->status === \App\Enums\PaymentStatus::Paid->value)
                    <span class="pm-badge green" style="padding: 6px 12px; font-size: 14px;">Pagato</span>

                    @if($payment->paid_at)
                        <div style="margin-top: 8px; font-size: 14px; color: var(--pm-text-muted);">
                            Pagato il: {{ \Carbon\Carbon::parse($payment->paid_at)->format('d/m/Y H:i') }}
                        </div>
                    @endif
                @else
                    <span class="pm-badge amber" style="padding: 6px 12px; font-size: 14px;">Pagamento in attesa</span>

                    @if(! $payment || $payment->provider === 'onsite')
                    <form method="POST" action="{{ route('reservations.mark-paid', $reservation) }}" style="margin-top: 16px;">
                        @csrf
            @parkingContext
                        <button type="submit" class="pm-btn pm-btn-primary" style="background-color: var(--pm-green); border-color: var(--pm-green);"
                                onclick="return confirm('Confermi che il cliente ha pagato in struttura?')">
                            Segna come pagato
                        </button>
                    </form>
                    @else
                        <p class="pm-form-note">La conferma del pagamento online arriva dal fornitore.</p>
                    @endif
                @endif

                <div style="margin-top: 16px; font-size: 14px; color: var(--pm-text-muted);">
                    Metodo: <strong style="color: var(--pm-text);">{{ ['onsite' => 'In struttura', 'stripe' => 'Carta', 'paypal' => 'PayPal'][$payment?->provider ?? 'onsite'] ?? $payment?->provider }}</strong><br>
                    Importo: <strong style="color: var(--pm-text);">€ {{ number_format($payment?->amount ?? $reservation->price, 2, ',', '.') }}</strong>
                </div>
            </div>
        @endif

        @if ($activeParking?->whatsappReviewsEnabled() || $reservation->whatsapp_review_consent || $reservation->whatsapp_review_status)
            <div class="pm-settings-section pm-settings-page">
                <h2 class="pm-card-title">Invito a recensire su Google</h2>
                <p class="pm-form-note">{{ $reviewConsent ? 'Consenso WhatsApp registrato per il numero attuale.' : 'Consenso WhatsApp assente per il numero attuale.' }}</p>

                @if ($reservation->whatsapp_review_status)
                    <p class="pm-form-note">{{ match ($reservation->whatsapp_review_status) {
                        'accepted' => 'Invito affidato a Twilio.',
                        'failed' => 'Invio fallito. Verifica il registro messaggi di Twilio.',
                        default => 'Invio da verificare nel registro messaggi di Twilio.',
                    } }}</p>
                @endif

                @if ($reservation->whatsapp_review_consent || ($activeParking?->whatsappReviewsEnabled() && $reviewPhone))
                    <form method="POST" action="{{ route('reservations.whatsapp-review-consent', $reservation) }}" class="pm-form">
                        @csrf
                        @parkingContext
                        @method('PUT')
                        @if (! $reviewConsent && $activeParking?->whatsappReviewsEnabled() && $reviewPhone)
                            <p class="pm-form-note">Registra il consenso solo dopo che il cliente ha accettato l’invito per il numero {{ $reviewPhone }}.</p>
                        @endif
                        <div class="pm-form-actions">
                            @if (! $reviewConsent && $activeParking?->whatsappReviewsEnabled() && $reviewPhone)
                                <button type="submit" name="consent" value="1" class="pm-btn pm-btn-secondary pm-btn-sm">Registra consenso</button>
                            @endif
                            @if ($reservation->whatsapp_review_consent)
                                <button type="submit" name="consent" value="0" class="pm-btn pm-btn-secondary pm-btn-sm">Revoca consenso</button>
                            @endif
                        </div>
                    </form>
                @elseif ($activeParking?->whatsappReviewsEnabled())
                    <p class="pm-form-note">Inserisci un numero con prefisso internazionale per registrare il consenso.</p>
                @endif
            </div>
        @endif

        @if ($reservation->notes)
            <div style="margin-top: 32px; padding-top: 24px; border-top: 1px solid var(--pm-border);">
                <div class="pm-label">Note Operative</div>
                <div style="background: #fffbea; border: 1px solid #fef08a; padding: 16px; border-radius: 8px; color: #854d0e; font-size: 14px; line-height: 1.5; white-space: pre-wrap;">{{ $reservation->notes }}</div>
            </div>
        @endif

    </div>

</x-app-layout>
