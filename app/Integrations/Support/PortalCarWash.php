<?php

namespace App\Integrations\Support;

use App\Enums\CarWashType;

final readonly class PortalCarWash
{
    private const EXTRAS = [
        'parkos' => 'products',
        'parking-my-car' => 'add_services',
        'vologio' => 'options',
    ];

    private function __construct(public ?CarWashType $type, public int $cents = 0) {}

    /** Un elenco assente o illeggibile non deve cancellare un lavaggio già riconosciuto. */
    public static function fromPayload(string $platform, array $payload): ?self
    {
        $key = self::EXTRAS[$platform] ?? null;
        $extras = $key ? ($payload[$key] ?? null) : null;
        if (! is_array($extras)) {
            return null;
        }

        if (isset($extras['name']) || isset($extras['description']) || isset($extras['type'])) {
            $extras = [$extras];
        }

        $prices = [];
        $complete = true;
        foreach ($extras as $key => $entry) {
            if (in_array($key, ['car_wash', 'carWash', 'carwash'], true)) {
                if ($entry === null || $entry === '' || $entry === []) {
                    $complete = false;
                    continue;
                }
                $entry = ['label' => 'car wash'] + (is_array($entry) ? $entry : ['value' => $entry]);
            }
            if (is_string($entry)) {
                $entry = ['name' => $entry];
            }
            if (! is_array($entry)) {
                $complete = false;
                continue;
            }

            $label = self::words($entry, ['name', 'description', 'label', 'title', 'type', 'code']);
            if ($label === '') {
                $complete = false;
                continue;
            }
            /** Non interpretare note libere o risposte ad altre domande come servizi acquistati. */
            if (! preg_match('/\b(?:autolavaggio|lavaggio|car ?wash(?:ing)?|wash|car cleaning|lavage|pulizia (?:auto|interna|esterna))\b/u', $label)) {
                continue;
            }
            $description = $label.' '.self::words($entry, ['value', 'variant', 'service_type']);
            if (self::excluded($entry) || preg_match('/\b(?:senza|nessun|no|non|without|esclus[oa]|annullat[oa]|cancelled|canceled)\b/u', $description)) {
                continue;
            }

            $inside = preg_match('/\b(?:intern[oaie]|interior|inside|abitacolo|intérieur)\b/u', $description);
            $outside = preg_match('/\b(?:estern[oaie]|exterior|outside|carrozzeria|extérieur)\b/u', $description);
            $type = match (true) {
                ($inside && $outside) || (bool) preg_match('/\b(?:complet[oa]|complete|full|both|entrambi|total[ei])\b/u', $description) => CarWashType::Both,
                (bool) $inside => CarWashType::Interior,
                (bool) $outside => CarWashType::Exterior,
                default => CarWashType::Unspecified,
            };
            $prices[$type->value] = self::cents($entry['price'] ?? null);
        }

        if (! $prices) {
            return $complete ? new self(null) : null;
        }
        /** Il prezzo è informativo. Il totale della prenotazione arriva sempre dal portale. */
        if (isset($prices['both'])) {
            return new self(CarWashType::Both, $prices['both']);
        }
        if (isset($prices['interior'], $prices['exterior'])) {
            $sum = $prices['interior'] + $prices['exterior'];

            return new self(CarWashType::Both, $sum <= 9999999999 ? $sum : 0);
        }
        $type = isset($prices['interior']) ? CarWashType::Interior
            : (isset($prices['exterior']) ? CarWashType::Exterior : CarWashType::Unspecified);

        return new self($type, $prices[$type->value]);
    }

    private static function words(array $entry, array $fields): string
    {
        $words = [];
        foreach ($fields as $field) {
            $value = $entry[$field] ?? null;
            if (is_array($value)) {
                $value = $value['it'] ?? $value['en'] ?? $value['name'] ?? null;
            }
            if (is_string($value)) {
                $words[] = $value;
            }
        }

        return trim(preg_replace('/[\s_-]+/u', ' ', mb_strtolower(implode(' ', $words))) ?? '');
    }

    private static function excluded(array $entry): bool
    {
        foreach (['selected', 'enabled', 'quantity', 'value', 'status'] as $field) {
            $value = $entry[$field] ?? null;
            if ($value === false || (is_scalar($value) && in_array(strtolower(trim((string) $value)), [
                '0', 'false', 'no', 'off', 'none', 'without', 'nessuno', 'nessun lavaggio', 'cancelled', 'canceled', 'removed',
            ], true))) {
                return true;
            }
        }

        return false;
    }

    private static function cents(mixed $price): int
    {
        if (is_array($price)) {
            $price = $price['amount'] ?? null;
        }
        if (! is_scalar($price) || ! preg_match('/\A\d{1,8}(?:[.,]\d{1,2})?\z/', (string) $price)) {
            return 0;
        }

        return (int) round((float) str_replace(',', '.', (string) $price) * 100);
    }

    public function attributes(): array
    {
        return ['car_wash' => $this->type?->value, 'car_wash_surcharge' => $this->cents / 100];
    }
}
