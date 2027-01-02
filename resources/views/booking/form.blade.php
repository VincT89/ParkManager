@extends('layouts.public')

@section('content')
    @if(session('error'))
        <div id="booking-error" class="pm-avail-no" role="alert">
            {{ session('error') }}
        </div>
    @endif

    @error('whatsapp_review_opt_in')
        <div class="pm-flash-error" role="alert">{{ $message }}</div>
    @enderror

    @error('car_wash')
        <div class="pm-flash-error" role="alert">Seleziona un’opzione di lavaggio valida.</div>
    @enderror

    @if($bookingManagement?->is_initial)
    <div style="background: #fffbeb; border-left: 4px solid #f59e0b; color: #b45309; padding: 16px; border-radius: 8px; margin-bottom: 24px; display: flex; align-items: flex-start; gap: 12px; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink: 0; margin-top: 2px;"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"></path><path d="M12 9v4"></path><path d="M12 17h.01"></path></svg>
        <div style="font-size: 15px; line-height: 1.5; width: 100%;">
            <div style="font-size: 16px; font-weight: 700; margin-bottom: 6px;">Avviso alla Clientela:</div>
            <div>Ricordiamo che è necessario presentarsi in struttura con almeno <strong style="text-decoration: underline;">2 ore di anticipo</strong> rispetto all'orario di partenza del proprio volo.</div>
            <div style="margin-top: 12px;">
                Invitiamo inoltre a leggere attentamente i nostri <a href="/termini-e-condizioni.pdf" target="_blank" style="color: #92400e; text-decoration: underline; font-weight: 600;">Termini e Condizioni</a>.
            </div>
        </div>
    </div>

    @endif

    <div class="pm-card">
        <div class="pm-card-header">
            <h2 class="pm-card-title">Inserisci i Dati della Prenotazione</h2>
        </div>

        <div class="pm-booking-form-body">
            <form id="booking-form" action="{{ route('public.booking.store') }}" method="POST">
                @csrf
            <input type="hidden" name="parking" value="{{ $publicParkingKey }}">
                
                <div class="pm-booking-dates">
                    <div class="pm-form-group pm-booking-date-time">
                        <div>
                            <label class="pm-label" for="arrival_date">Data arrivo</label>
                            <input type="date" name="arrival_date" id="arrival_date" class="pm-input" value="{{ old('arrival_date') }}" required>
                            @error('arrival_date') <span style="color: #991b1b; font-size: 12px; margin-top: 4px; display: block;">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="pm-label" for="arrival_time">Ora arrivo</label>
                            <input type="time" name="arrival_time" id="arrival_time" class="pm-input" value="{{ old('arrival_time') }}" required>
                            @error('arrival_time') <span style="color: #991b1b; font-size: 12px; margin-top: 4px; display: block;">{{ $message }}</span> @enderror
                        </div>
                    </div>
                    <div class="pm-form-group pm-booking-date-time">
                        <div>
                            <label class="pm-label" for="departure_date">Data partenza</label>
                            <input type="date" name="departure_date" id="departure_date" class="pm-input" value="{{ old('departure_date') }}" required>
                            @error('departure_date') <span style="color: #991b1b; font-size: 12px; margin-top: 4px; display: block;">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="pm-label" for="departure_time">Ora partenza</label>
                            <input type="time" name="departure_time" id="departure_time" class="pm-input" value="{{ old('departure_time') }}" required>
                            @error('departure_time') <span style="color: #991b1b; font-size: 12px; margin-top: 4px; display: block;">{{ $message }}</span> @enderror
                        </div>
                    </div>
                </div>


                    <div class="pm-booking-options">
                    <div class="pm-form-group" style="margin-bottom: 0;">
                        <label class="pm-label" for="product_code">Prodotto / Tipo Veicolo</label>
                        <select name="product_code" id="product_code" class="pm-select" aria-describedby="product-pricing-help" required>
                            @foreach($products as $prod)
                                <option value="{{ $prod->code }}" data-pricing-description="{{ $prod->pricingDescription() }}" {{ old('product_code') == $prod->code ? 'selected' : '' }}>
                                    {{ $prod->bookingLabel() }}
                                </option>
                            @endforeach
                        </select>
                        @error('product_code') <span style="color: #991b1b; font-size: 12px; margin-top: 4px; display: block;">{{ $message }}</span> @enderror
                        <p id="product-pricing-help" class="pm-form-note pm-pricing-description"></p>
                        <p class="pm-form-note">Prezzi per auto. Contiamo anche il giorno di arrivo e quello di partenza.</p>
                    </div>
                        <div class="pm-form-group" style="margin-bottom: 0;">
                            <label class="pm-label" for="spots">Numero Posti Auto</label>
                            <input type="number" name="spots" id="spots" class="pm-input" min="1" max="10" value="{{ old('spots', 1) }}" required>
                            @error('spots') <span style="color: #991b1b; font-size: 12px; margin-top: 4px; display: block;">{{ $message }}</span> @enderror
                        </div>
                        <div class="pm-form-group" style="margin-bottom: 0;">
                            <label for="passengers_count" class="pm-label">Numero persone</label>
                            <input type="number" name="passengers_count" id="passengers_count" class="pm-input" min="1" max="9" value="{{ old('passengers_count', 1) }}" required>
                            @error('passengers_count') <span style="color: #991b1b; font-size: 12px; margin-top: 4px; display: block;">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    <div class="pm-form-group" style="margin-bottom: 24px;">
                        <label class="pm-label" for="is_valet">Tipo di servizio</label>
                        <select name="is_valet" id="is_valet" class="pm-select" required>
                            <option value="0" @selected(in_array(old('is_valet', 0), [0, '0', false], true))>Parcheggio standard</option>
                            <option value="1" @selected(in_array(old('is_valet', 0), [1, '1', true], true))>Car valet (+{{ number_format($valetSurcharge, 2, ',', '.') }} € per prenotazione)</option>
                        </select>
                        @error('is_valet') <span class="pm-form-error">{{ $message }}</span> @enderror
                    </div>

                    <div class="pm-form-group" style="margin-bottom: 24px;">
                        <label class="pm-label" for="car_wash">Lavaggio facoltativo</label>
                        <select name="car_wash" id="car_wash" class="pm-select" aria-describedby="car-wash-pricing">
                            <option value="" @selected(old('car_wash') === null || old('car_wash') === '')>Nessun lavaggio</option>
                            @foreach ($carWashTypes as $carWash)
                                <option value="{{ $carWash->value }}" @selected(old('car_wash') === $carWash->value)>
                                    {{ match ($carWash) {
                                        \App\Enums\CarWashType::Interior => 'Interno',
                                        \App\Enums\CarWashType::Exterior => 'Esterno',
                                        \App\Enums\CarWashType::Both => 'Entrambi',
                                    } }} (+{{ number_format($bookingParking->carWashPrice($carWash), 2, ',', '.') }} €)
                                </option>
                            @endforeach
                        </select>
                        <p id="car-wash-pricing" class="pm-form-note">Il supplemento viene applicato una sola volta per prenotazione.</p>
                    </div>

                    <div style="margin-bottom: 24px; display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; padding: 16px; background: #f8fafc; border: 1px solid var(--pm-border); border-radius: 8px;">
                        <div>
                            <div style="font-weight: 500; margin-bottom: 4px;">Verifica Disponibilità</div>
                            <div style="font-size: 13px; color: var(--pm-text-muted);">Controlla se c'è posto per le date selezionate.</div>
                        </div>
                        <button type="button" id="btn-check" class="pm-btn pm-btn-secondary">Controlla</button>
                    </div>

                    <div id="availability-result" role="status" aria-live="polite" style="display: none;"></div>

                    <div id="customer-details" style="display: none; border-top: 1px solid var(--pm-border); padding-top: 24px;">
                        <h3 style="font-size: 16px; font-weight: 600; margin-top: 0; margin-bottom: 16px;">I tuoi dati</h3>
                        
                        <div class="pm-form-group">
                            <label class="pm-label">Nome Completo</label>
                            <input type="text" name="customer_name" class="pm-input" value="{{ old('customer_name') }}" required>
                            @error('customer_name') <span style="color: #991b1b; font-size: 12px; margin-top: 4px; display: block;">{{ $message }}</span> @enderror
                        </div>

                        <div class="pm-booking-customer-fields">
                            <div class="pm-form-group">
                                <label class="pm-label">Email</label>
                                <input type="email" name="customer_email" class="pm-input" value="{{ old('customer_email') }}" required>
                                @error('customer_email') <span style="color: #991b1b; font-size: 12px; margin-top: 4px; display: block;">{{ $message }}</span> @enderror
                            </div>
                            <div class="pm-form-group">
                                <label for="booking-customer-phone" class="pm-label">Telefono</label>
                                <input id="booking-customer-phone" type="tel" name="customer_phone" class="pm-input" value="{{ old('customer_phone') }}" autocomplete="tel" required>
                                @error('customer_phone') <span style="color: #991b1b; font-size: 12px; margin-top: 4px; display: block;">{{ $message }}</span> @enderror
                            </div>
                        </div>

                        @if ($bookingParking?->whatsappReviewsEnabled())
                            <div class="pm-form-group" style="margin: 12px 0 16px;">
                                <div class="pm-checkbox-group" style="align-items: flex-start;">
                                    <input id="whatsapp-review-opt-in" class="pm-checkbox" type="checkbox" name="whatsapp_review_opt_in" value="1"
                                           style="margin-top: 3px; flex-shrink: 0;" aria-describedby="whatsapp-review-opt-in-help"
                                           @checked(in_array(old('whatsapp_review_opt_in'), [true, 1, '1'], true))>
                                    <label for="whatsapp-review-opt-in" class="pm-checkbox-label">Acconsento a ricevere da {{ $bookingParking->name }} un invito su WhatsApp a lasciare una recensione Google, 24 ore dopo l’uscita.</label>
                                </div>
                                <p id="whatsapp-review-opt-in-help" class="pm-form-note">Facoltativo. Per ricevere l’invito, aggiungi il prefisso internazionale al telefono. Puoi revocare il consenso contattando il parcheggio.</p>
                            </div>
                        @endif

                        <div class="pm-booking-customer-fields">
                            <div class="pm-form-group">
                                <label class="pm-label">Targa Veicolo</label>
                                <input type="text" name="license_plate" class="pm-input" value="{{ old('license_plate') }}" required style="text-transform: uppercase;">
                                @error('license_plate') <span style="color: #991b1b; font-size: 12px; margin-top: 4px; display: block;">{{ $message }}</span> @enderror
                            </div>
                            <div class="pm-form-group">
                                <label for="flight_reference" class="pm-label">Riferimento Volo</label>
                                <input type="text" id="flight_reference" name="flight_reference" class="pm-input" value="{{ old('flight_reference') }}" placeholder="Es. AZ1602" maxlength="20" style="text-transform: uppercase;">
                                @error('flight_reference') <span style="color: #991b1b; font-size: 12px; margin-top: 4px; display: block;">{{ $message }}</span> @enderror
                            </div>
                        </div>

                        <div style="text-align: right; margin-top: 24px;">
                            <button type="submit" class="pm-btn pm-btn-primary" style="padding: 12px 24px; font-size: 16px;">Conferma Prenotazione</button>
                        </div>
                    </div>
            </form>
        </div>
    </div>

    <script>
        const quoteFields = ['arrival_date', 'arrival_time', 'departure_date', 'departure_time', 'product_code', 'spots', 'is_valet', 'car_wash'];
        const updateProductPricing = () => {
            const option = document.getElementById('product_code').selectedOptions[0];
            document.getElementById('product-pricing-help').textContent = option?.dataset.pricingDescription ?? '';
        };
        document.getElementById('product_code').addEventListener('change', updateProductPricing);
        updateProductPricing();
        const quoteValues = () => Object.fromEntries(quoteFields.map(id => [id, document.getElementById(id).value]));

        const showBookingNotice = (message, changeDates = false) => {
            const result = document.getElementById('availability-result');
            result.className = 'pm-avail-no';
            result.style.display = 'block';
            result.innerHTML = `
                <div class="pm-booking-notice">
                    <svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round">
                        <circle cx="12" cy="12" r="9"/><path d="M12 7v6m0 4h.01"/>
                    </svg>
                    <p></p>
                </div>
            `;
            result.querySelector('p').textContent = message;
            if (changeDates) {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = 'Cambia date';
                button.addEventListener('click', () => {
                    document.getElementById('arrival_date').focus();
                    document.querySelector('.pm-booking-dates').scrollIntoView({ block: 'center' });
                });
                result.firstElementChild.append(button);
            }
            document.getElementById('customer-details').style.display = 'none';
            result.scrollIntoView({ block: 'nearest' });
        };

        document.getElementById('btn-check').addEventListener('click', async function() {
            document.getElementById('booking-error')?.remove();
            const btn = this;
            const resultBox = document.getElementById('availability-result');
            const customerForm = document.getElementById('customer-details');
            
            btn.disabled = true;
            btn.textContent = 'Controllo in corso...';
            const requestedValues = quoteValues();
            
            try {
                const response = await fetch('{{ route('public.booking.check', ['parking' => $publicParkingKey]) }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify(requestedValues)
                });
                
                const data = await response.json();

                /** Il preventivo vale soltanto per i dati inviati nella richiesta. */
                if (JSON.stringify(requestedValues) !== JSON.stringify(quoteValues())) {
                    return;
                }
                
                resultBox.style.display = 'block';

                if (!response.ok) {
                    let errMsg = data.message || 'Si è verificato un errore.';
                    if (response.status === 422 && data.errors) {
                        errMsg = Object.values(data.errors).flat().join('\n');
                    }
                    showBookingNotice(errMsg);
                    return;
                }
                
                if (data.available) {
                    /** Rinnova anche la spiegazione: il listino potrebbe essere cambiato dopo l’apertura della pagina. */
                    const selectedProduct = document.getElementById('product_code').selectedOptions[0];
                    selectedProduct.textContent = data.product_label;
                    selectedProduct.dataset.pricingDescription = data.pricing_description;
                    updateProductPricing();
                    resultBox.className = 'pm-avail-ok';
                    const money = value => new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR' }).format(Number(value));
                    const cars = Number(requestedValues.spots);
                    resultBox.innerHTML = `
                        <div style="font-weight: 600; margin-bottom: 4px;">✓ Disponibile!</div>
                        <dl class="pm-booking-price-breakdown">
                            <dt>Sosta${cars > 1 ? ` per ${cars} auto` : ''}</dt><dd>${money(data.parking_price)}</dd>
                            ${Number(data.valet_surcharge) > 0 ? `<dt>Car valet</dt><dd>${money(data.valet_surcharge)}</dd>` : ''}
                            ${requestedValues.car_wash ? `<dt>Lavaggio</dt><dd>${money(data.car_wash_surcharge)}</dd>` : ''}
                            <dt class="pm-booking-price-total">Totale</dt><dd class="pm-booking-price-total">${money(data.total_price)}</dd>
                        </dl>
                        <p style="font-size: 14px;">Procedi con i tuoi dati per confermare.</p>
                    `;
                    customerForm.style.display = 'block';
                } else {
                    showBookingNotice(data.reason || 'I posti richiesti non sono disponibili.', true);
                }
            } catch (error) {
                showBookingNotice('Errore di connessione. Riprova più tardi.');
            } finally {
                btn.disabled = false;
                btn.textContent = 'Controlla';
            }
        });

        quoteFields.forEach(id => {
            document.getElementById(id)?.addEventListener('change', () => {
                document.getElementById('booking-error')?.remove();
                document.getElementById('availability-result').style.display = 'none';
                document.getElementById('customer-details').style.display = 'none';
            });
        });
    </script>
@endsection
