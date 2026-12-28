<input type="hidden" name="stay_version" value="{{ old('stay_version', $reservation->stayVersion()) }}">
<input type="hidden" name="use_extension_price" value="0">
<div id="extension-quote" hidden aria-live="polite" data-url="{{ route('reservations.extension-quote', $reservation) }}">
    <div class="pm-card-header" style="border:1px solid var(--pm-border);border-radius:8px;padding:14px;background:var(--pm-bg);margin:0">
        <div>
            <strong class="pm-card-title" id="extension-title"></strong>
            <p class="pm-form-note" id="extension-detail"></p>
        </div>
        <div id="extension-action" hidden>
            <button type="button" class="pm-btn pm-btn-primary pm-btn-sm" id="extension-apply"></button>
        </div>
    </div>
</div>

<script>
    (() => {
        const panel = document.getElementById('extension-quote');
        const form = panel.closest('form');
        const fields = form.elements;
        const title = document.getElementById('extension-title');
        const detail = document.getElementById('extension-detail');
        const action = document.getElementById('extension-action');
        const apply = document.getElementById('extension-apply');
        const formatter = new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR' });
        const money = value => formatter.format(value);
        const watched = ['starts_at', 'ends_at', 'spots', 'parking_product_id'];
        const initialStart = @js($reservation->starts_at->format('Y-m-d\TH:i'));
        const initialEnd = @js($reservation->ends_at->format('Y-m-d\TH:i'));
        let timer, request, quote, previousPrice;
        const message = 'Puoi usare il totale proposto o inserire il prezzo concordato.';

        function refresh() {
            clearTimeout(timer);
            request?.abort();
            quote = null;
            panel.hidden = action.hidden = true;
            if (fields.use_extension_price.value === '1') {
                fields.price.value = previousPrice;
                fields.use_extension_price.value = '0';
            }
            if (watched.some(key => !fields[key].value || !fields[key].validity.valid)
                || fields.ends_at.value <= fields.starts_at.value
                || (fields.starts_at.value === initialStart && fields.ends_at.value === initialEnd)) return;

            title.textContent = 'Calcolo del supplemento…';
            detail.textContent = '';
            panel.hidden = false;
            timer = setTimeout(loadQuote, 250);
        }

        async function loadQuote() {
            const controller = new AbortController();
            request = controller;
            const keys = [...watched, '_token', '_parking_context', 'stay_version'];
            try {
                const response = await fetch(panel.dataset.url, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify(Object.fromEntries(keys.map(key => [key, fields[key].value]))),
                    signal: controller.signal,
                });
                const data = await response.json();
                if (controller.signal.aborted) return;
                if (!response.ok) {
                    title.textContent = 'Proposta non disponibile';
                    detail.textContent = response.status === 409 ? 'Ricarica la pagina per verificare la prenotazione.'
                        : 'Verifica le date e la tariffa oppure inserisci il prezzo a mano.';
                    return;
                }
                quote = data.quote;
                if (!quote) {
                    panel.hidden = true;
                    return;
                }
                const days = quote.days_added === 1 ? '1 giorno' : quote.days_added + ' giorni';
                title.textContent = days + ' in più · ' + money(quote.supplement) + ' di supplemento';
                if (quote.total === null) {
                    detail.textContent = 'Il portale non ha indicato il prezzo iniziale. Inserisci il totale concordato.';
                    return;
                }
                title.textContent = days + ' in più · ' + money(quote.base) + ' + ' + money(quote.supplement) + ' = ' + money(quote.total);
                detail.textContent = message;
                apply.textContent = 'Usa ' + money(quote.total);
                action.hidden = false;
            } catch (error) {
                if (controller.signal.aborted) return;
                title.textContent = 'Calcolo non disponibile';
                detail.textContent = 'Controlla la connessione o inserisci il prezzo a mano.';
            }
        }

        apply.addEventListener('click', () => {
            if (quote?.total == null) return;
            previousPrice = fields.price.value;
            fields.price.value = quote.total.toFixed(2);
            fields.use_extension_price.value = '1';
            detail.textContent = 'Prezzo aggiornato nel modulo. Premi “Salva modifiche” per confermare.';
            action.hidden = true;
        });
        fields.price.addEventListener('input', () => {
            fields.use_extension_price.value = '0';
            if (quote?.total != null) {
                detail.textContent = message;
                action.hidden = false;
            }
        });
        watched.forEach(key => fields[key].addEventListener('input', refresh));
        refresh();
    })();
</script>
