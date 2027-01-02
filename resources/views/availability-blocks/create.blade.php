<x-app-layout>
    <x-slot name="header">
        <div>
            <div class="pm-page-title">Nuovo blocco disponibilità</div>
            <div class="pm-page-subtitle">Solo per le nuove prenotazioni sul sito</div>
        </div>
        <a href="{{ route('availability-blocks.index') }}" class="pm-btn pm-btn-secondary">Torna alla lista</a>
    </x-slot>

    <x-flash-message />

    @php($partial = old('type') === 'partial')
    <div class="pm-card pm-animate pm-block-editor">
        <form method="POST" action="{{ route('availability-blocks.store') }}" class="pm-form" id="block-form">
            @csrf
            @parkingContext
            <input type="hidden" name="parking_id" value="{{ $parking->id }}">

            <fieldset>
                <legend class="pm-card-title">Cosa vuoi bloccare sul sito?</legend>
                <div class="pm-form-grid-2 pm-block-choices">
                    <label class="pm-block-choice pm-block-full">
                        <input type="radio" name="type" value="sold_out" @checked(! $partial) required>
                        <span>
                            <strong>Parcheggio esaurito</strong>
                            <span>Ferma le prenotazioni per tutte le categorie nel periodo scelto.</span>
                        </span>
                    </label>
                    <label class="pm-block-choice pm-block-partial">
                        <input type="radio" name="type" value="partial" @checked($partial) required>
                        <span>
                            <strong>Blocco parziale</strong>
                            <span>Scegli quanti posti bloccare. Gli altri restano prenotabili.</span>
                        </span>
                    </label>
                </div>
            </fieldset>

            <fieldset id="partial-fields" @disabled(! $partial) @if(! $partial) hidden @endif>
                <div class="pm-form-grid-2">
                    @if ($parking->capacity_mode === 'per_product')
                        <div class="pm-form-group">
                            <label for="parking_product_id" class="pm-label pm-label-required">Categoria</label>
                            <select class="pm-select" name="parking_product_id" id="parking_product_id" required>
                                <option value="">Seleziona la categoria</option>
                                @foreach ($products as $product)
                                    <option value="{{ $product->id }}" data-capacity="{{ $product->capacity }}"
                                            @selected(old('parking_product_id') == $product->id)>
                                        {{ $product->name }} ({{ $product->capacity }} posti)
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <div class="pm-form-group">
                        <label for="spots" class="pm-label pm-label-required">Posti da bloccare</label>
                        <input type="number" id="spots" name="spots" class="pm-input" required min="1"
                               @if ($parking->capacity_mode !== 'per_product') max="{{ $parking->total_spots }}" @endif
                               value="{{ old('spots') }}" placeholder="Es. 50">
                    </div>
                    @if ($parking->capacity_mode !== 'per_product')
                        <p class="pm-form-note pm-block-capacity">
                            Capienza totale di {{ number_format($parking->total_spots, 0, ',', '.') }} posti condivisi tra le categorie.
                        </p>
                    @endif
                </div>
            </fieldset>

            <div class="pm-form-grid-2">
                <div class="pm-form-group">
                    <label for="starts_at" class="pm-label pm-label-required">Inizio blocco</label>
                    <input type="datetime-local" id="starts_at" name="starts_at" class="pm-input" value="{{ old('starts_at') }}" required>
                </div>
                <div class="pm-form-group">
                    <label for="ends_at" class="pm-label pm-label-required">Fine blocco</label>
                    <input type="datetime-local" id="ends_at" name="ends_at" class="pm-input" value="{{ old('ends_at') }}" required>
                </div>
            </div>

            <div class="pm-form-group">
                <label for="reason" class="pm-label">Motivo (facoltativo)</label>
                <input type="text" name="reason" id="reason" class="pm-input" maxlength="255"
                       placeholder="Nota visibile solo nel gestionale" value="{{ old('reason') }}">
            </div>

            <p class="pm-form-note pm-block-info">
                Il blocco vale anche se solo una parte della sosta rientra nel periodo scelto.
                Le prenotazioni già registrate restano valide.
            </p>
            <div class="pm-form-actions">
                <button type="submit" class="pm-btn pm-btn-primary">Crea blocco</button>
                <a href="{{ route('availability-blocks.index') }}" class="pm-btn pm-btn-secondary">Annulla</a>
            </div>
        </form>
    </div>

    <script>
        const blockForm = document.getElementById('block-form');
        const partialFields = document.getElementById('partial-fields');
        const category = document.getElementById('parking_product_id');
        function updateBlockFields() {
            const partial = blockForm.elements.type.value === 'partial';
            partialFields.hidden = partialFields.disabled = !partial;
            if (category) {
                blockForm.elements.spots.max = category.selectedOptions[0]?.dataset.capacity ?? '';
            }
        }
        blockForm.addEventListener('change', updateBlockFields);
        window.addEventListener('pageshow', updateBlockFields);
        updateBlockFields();
    </script>
</x-app-layout>
