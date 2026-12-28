<?php

namespace App\Enums;

enum CarWashType: string
{
    case Interior = 'interior';
    case Exterior = 'exterior';
    case Both = 'both';
    case Unspecified = 'unspecified';

    /** Solo il portale può comunicare un lavaggio senza indicarne il tipo. */
    public static function bookable(): array
    {
        return [self::Interior, self::Exterior, self::Both];
    }

    public function label(): string
    {
        return match ($this) {
            self::Interior => 'Lavaggio interno',
            self::Exterior => 'Lavaggio esterno',
            self::Both => 'Lavaggio interno + esterno',
            self::Unspecified => 'Lavaggio',
        };
    }

    public function priceAttribute(): string
    {
        return match ($this) {
            self::Interior => 'car_wash_interior_price',
            self::Exterior => 'car_wash_exterior_price',
            self::Both => 'car_wash_both_price',
            self::Unspecified => throw new \LogicException('Un lavaggio senza tipo non ha una tariffa pubblica.'),
        };
    }
}
