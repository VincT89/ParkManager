<?php

namespace Tests\Unit;

use App\Enums\CarWashType;
use App\Integrations\Support\PortalCarWash;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PortalCarWashTest extends TestCase
{
    public static function services(): array
    {
        return [
            'complete Italian' => ['parking-my-car', ['add_services' => [
                ['description' => 'Lavaggio completo', 'value' => '', 'price' => 20],
            ]], CarWashType::Both, 2000],
            'separate items' => ['parkos', ['products' => [
                ['name' => 'LAVAGGIO INTERNO', 'price' => '7,50'],
                ['name' => 'Lavaggio Esterno', 'price' => '9.00'], ['name' => 'Navetta', 'price' => 5],
            ]], CarWashType::Both, 1650],
            'combined' => ['parkos', ['products' => [['name' => 'Lavaggio interno + esterno']]], CarWashType::Both, 0],
            'generic' => ['vologio', ['options' => [['name' => 'Car wash']]], CarWashType::Unspecified, 0],
            'structured' => ['vologio', ['options' => ['car_wash' => 'interior']], CarWashType::Interior, 0],
            'negative' => ['vologio', ['options' => ['car_wash' => false]], null, 0],
            'declined' => ['vologio', ['options' => ['car_wash' => 'No car wash']], null, 0],
            'other service' => ['parkos', ['products' => [['name' => 'Car valet']], 'notes' => 'Lavaggio interno'], null, 0],
            'not selected' => ['parking-my-car', ['add_services' => [
                ['description' => 'Lavaggio esterno', 'value' => 'no', 'price' => 12],
                ['description' => 'Lavaggio completo', 'selected' => false],
                ['description' => 'Nessun lavaggio'], ['description' => 'Senza lavaggio'],
            ]], null, 0],
            'external' => ['vologio', ['options' => [['type' => 'CAR_WASH', 'value' => 'exterior']]], CarWashType::Exterior, 0],
            'no services' => ['parkos', ['products' => []], null, 0],
        ];
    }

    #[DataProvider('services')]
    public function test_interprets_structured_services(string $platform, array $raw, ?CarWashType $type, int $cents): void
    {
        $wash = PortalCarWash::fromPayload($platform, $raw);
        $this->assertNotNull($wash);
        $this->assertSame($type, $wash->type);
        $this->assertSame($cents, $wash->cents);
        $this->assertArrayNotHasKey('price', $wash->attributes());
    }

    public function test_unreadable_or_missing_lists_do_not_clear_the_saved_choice(): void
    {
        foreach ([['options' => null], ['options' => ['car_wash' => null]], ['options' => 'unrecognized'], ['options' => [['id' => 5]]], ['remarks' => 'car wash']] as $payload) {
            $this->assertNull(PortalCarWash::fromPayload('vologio', $payload));
        }
        $this->assertNull(PortalCarWash::fromPayload('website', ['products' => [['name' => 'car wash']]]));
    }
}
