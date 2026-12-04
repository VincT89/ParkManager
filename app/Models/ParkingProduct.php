<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ParkingProduct extends Model
{
    use \App\Models\Concerns\BelongsToParkingContext;

    protected $fillable = [
        'parking_id',
        'code',
        'name',
        'capacity',
        'price',
        'pricing_mode',
        'pricing_tiers',
        'minimum_price',
        'maximum_price',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'capacity' => 'integer',
        'price' => 'decimal:2',
        'pricing_tiers' => 'array',
        'minimum_price' => 'decimal:2',
        'maximum_price' => 'decimal:2',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected $attributes = ['pricing_mode' => 'fixed'];

    public function bookingLabel(): string
    {
        return $this->name.' - '.($this->pricing_mode === 'tiered' ? 'Prezzo per durata' : number_format((float) $this->price, 2, ',', '.').' € / giorno');
    }

    public function pricingDescription(): string
    {
        if ($this->pricing_mode === 'tiered' && \App\Services\PricingRules::error($this->pricing_tiers ?? []) !== null) {
            return 'Tariffa per fasce. Verifica la disponibilità per ottenere il preventivo.';
        }
        $description = $this->pricing_mode === 'tiered'
            ? implode("\n", array_map(function (array $tier): string {
                $days = $tier['to_day'] === null
                    ? 'Dal giorno '.$tier['from_day'].' in poi'
                    : ($tier['from_day'] === 1 && $tier['to_day'] > 1 ? 'Primi '.$tier['to_day'].' giorni' : ($tier['from_day'] === $tier['to_day'] ? 'Giorno '.$tier['from_day'] : 'Dal giorno '.$tier['from_day'].' al '.$tier['to_day']));

                return $days.': '.number_format((float) $tier['price'], 2, ',', '.').' € al giorno.';
            }, $this->pricing_tiers ?? []))
            : number_format((float) $this->price, 2, ',', '.').' € al giorno.';
        foreach (['minimum_price' => 'Minimo', 'maximum_price' => 'Massimo'] as $field => $label) {
            if ($this->$field !== null) {
                $description .= "\n".$label.' sosta: '.number_format((float) $this->$field, 2, ',', '.').' € per posto auto.';
            }
        }

        return $description;
    }

    public function parking(): BelongsTo
    {
        return $this->belongsTo(Parking::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(PlatformProductMapping::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
