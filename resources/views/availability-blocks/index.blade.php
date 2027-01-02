<x-app-layout>
    <x-slot name="header">
        <div>
            <div class="pm-page-title">Blocchi disponibilità</div>
            <div class="pm-page-subtitle">Periodi e posti bloccati</div>
        </div>
        <a href="{{ route('availability-blocks.create') }}" class="pm-btn pm-btn-primary">
            Nuovo blocco
        </a>
    </x-slot>

    <x-flash-message />

    <div class="pm-card pm-animate pm-block-list">
        <div class="pm-table-wrapper" tabindex="0" role="region" aria-label="Blocchi di disponibilità">
            <table class="pm-table">
                <thead>
                    <tr>
                        <th>Tipo di blocco</th>
                        <th>Inizio</th>
                        <th>Fine</th>
                        <th>Posti</th>
                        <th>Motivo</th>
                        <th>Creato da</th>
                        <th>Azioni</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($blocks as $block)
                        @php
                            $full = $block->type === \App\Enums\BlockType::SoldOut;
                            $partial = $block->type === \App\Enums\BlockType::Partial;
                            $ended = $block->ends_at->isPast();
                            $color = $ended ? 'gray' : ($full ? 'red' : ($partial ? 'amber' : 'gray'));
                        @endphp
                        <tr>
                            <td>
                                <span class="pm-badge {{ $color }}">{{ $block->type->label() }}</span>
                                <div class="pm-block-detail">
                                    {{ $full || $partial ? 'Sito web' : ($block->parkingListing?->platform?->name ?? 'Tutti i canali') }}
                                    @if ($ended) · Terminato @endif
                                </div>
                            </td>
                            @foreach (['Inizio' => $block->starts_at, 'Fine' => $block->ends_at] as $label => $date)
                                <td data-label="{{ $label }}">
                                    {{ $date->format('d/m/Y') }}
                                    <div class="pm-block-detail">{{ $date->format('H:i') }}</div>
                                </td>
                            @endforeach
                            <td class="pm-block-spots" data-label="Posti">
                                <strong>{{ $full ? 'Tutti' : number_format($block->spots, 0, ',', '.') }}</strong>
                                @if ($block->parkingProduct)
                                    <div class="pm-block-detail">{{ $block->parkingProduct->name }}</div>
                                @endif
                            </td>
                            <td class="pm-block-reason" data-label="Motivo">{{ $block->reason ?? '—' }}</td>
                            <td data-label="Creato da">{{ $block->createdBy?->name ?? '—' }}</td>
                            <td>
                                <form method="POST"
                                      action="{{ route('availability-blocks.destroy', $block) }}"
                                      onsubmit="return confirm('Rimuovere il blocco e aggiornare la disponibilità?')">
                                    @csrf
                                    @parkingContext
                                    @method('DELETE')
                                    <button type="submit" class="pm-btn pm-btn-danger pm-btn-sm">
                                        Rimuovi
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" style="text-align:center;padding:32px 0;color:var(--pm-text-muted)">
                                Nessun blocco presente.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($blocks->hasPages())
            <div class="pm-pagination">
                {{ $blocks->links() }}
            </div>
        @endif
    </div>

</x-app-layout>
