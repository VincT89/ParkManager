<?php

namespace Tests\Feature;

use App\Models\ParkingProduct;
use App\Models\Reservation;
use App\Services\PricingService;
use App\Services\ReservationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ManagementFixtures;
use Tests\TestCase;

class TieredPricingTest extends TestCase
{
    use RefreshDatabase;

    protected bool $legacyFixtures = false;

    private array $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        $this->fixtures = ManagementFixtures::create();
    }

    private function tiers(): array
    {
        return [
            ['from_day' => 1, 'to_day' => 2, 'price' => '15.00'],
            ['from_day' => 3, 'to_day' => null, 'price' => '5.00'],
        ];
    }

    private function productData(array $changes = []): array
    {
        return array_replace($this->fixtures['parks']['B']['product']->only(['id', 'name', 'code', 'capacity', 'price', 'is_active', 'sort_order']), $changes);
    }

    private function saveRules(array $changes = []): void
    {
        $parking = $this->fixtures['parks']['B']['parking'];
        $this->actingAs($this->fixtures['partner'])->withHeader('X-Parking-Context', (string) $parking->id)
            ->put(route('parkings.products.upsert', $parking), ['products' => [$this->productData(array_replace([
                'pricing_mode' => 'tiered', 'pricing_tiers' => $this->tiers(), 'minimum_price' => null, 'maximum_price' => null,
            ], $changes))]])->assertSessionHasNoErrors()->assertRedirect(route('parkings.edit', $parking));
    }

    private function bookingData(array $changes = []): array
    {
        return array_replace([
            'parking' => $this->fixtures['parks']['B']['parking']->public_booking_key,
            'product_code' => 'auto_open',
            'arrival_date' => now()->addDays(30)->toDateString(), 'arrival_time' => '10:00',
            'departure_date' => now()->addDays(36)->toDateString(), 'departure_time' => '19:00',
            'spots' => 2, 'passengers_count' => 4, 'is_valet' => 1, 'car_wash' => 'both',
            'customer_name' => 'Cliente fasce (demo)', 'customer_email' => 'fasce@example.test',
            'customer_phone' => '0000000000', 'license_plate' => 'DEMO-TIERS',
        ], $changes);
    }

    public function test_admin_saves_independent_rules_and_omitting_them_preserves_the_configuration(): void
    {
        $this->saveRules(['minimum_price' => '20.00', 'maximum_price' => '45.00']);
        $product = $this->fixtures['parks']['B']['product']->fresh();
        $this->assertSame('tiered', $product->pricing_mode);
        $this->assertSame($this->tiers(), $product->pricing_tiers);
        $this->assertSame('20.00', $product->minimum_price);
        $this->assertSame('45.00', $product->maximum_price);
        $other = $this->fixtures['parks']['A']['product']->fresh();
        $this->assertSame('fixed', $other->pricing_mode);
        $this->assertNull($other->pricing_tiers);
        $this->assertSame('10.00', $other->price);
        $parking = $this->fixtures['parks']['B']['parking'];
        $this->put(route('parkings.products.upsert', $parking), ['products' => [$this->productData(['name' => 'Categoria rinominata (demo)'])]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $saved = $product->fresh();
        $this->assertSame($this->tiers(), $saved->pricing_tiers);
        $this->assertSame('20.00', $saved->minimum_price);
        $this->assertSame('45.00', $saved->maximum_price);
        $this->get(route('parkings.edit', $parking))->assertOk()->assertSeeText('Categorie e tariffe');
        $this->get(route('public.booking.form', ['parking' => $parking->public_booking_key]))->assertOk()
            ->assertSeeText('Prezzo per durata')->assertSee('Primi 2 giorni: 15,00 € al giorno.', false)
            ->assertSee('Massimo sosta: 45,00 € per posto auto.', false);
    }

    public function test_fixed_pricing_can_be_restored_and_limits_can_be_cleared(): void
    {
        $this->saveRules(['minimum_price' => 20, 'maximum_price' => 45]);
        $this->saveRules(['pricing_mode' => 'fixed', 'price' => '7.25', 'minimum_price' => null, 'maximum_price' => null]);
        $product = $this->fixtures['parks']['B']['product']->fresh();
        $this->assertSame('fixed', $product->pricing_mode);
        $this->assertNull($product->minimum_price);
        $this->assertNull($product->maximum_price);
        $start = Carbon::parse('2027-01-15 18:00', 'Europe/Rome');
        $this->assertSame(21.75, app(PricingService::class)->totalForProduct($product, $start, $start->copy()->addDays(2)));
    }

    public function test_new_tiered_category_does_not_require_a_separate_fixed_price(): void
    {
        $parking = $this->fixtures['parks']['B']['parking'];
        $data = $this->productData(['name' => 'Categoria a fasce (demo)', 'code' => 'tiered_demo', 'capacity' => 0, 'is_active' => false, 'pricing_mode' => 'tiered', 'pricing_tiers' => $this->tiers()]);
        unset($data['id'], $data['price']);
        $this->actingAs($this->fixtures['partner'])->withHeader('X-Parking-Context', (string) $parking->id)
            ->put(route('parkings.products.upsert', $parking), ['products' => [$data]])->assertSessionHasNoErrors()->assertRedirect();
        $product = ParkingProduct::where('code', 'tiered_demo')->sole();
        $this->assertSame('15.00', $product->price);
        $this->assertSame($this->tiers(), $product->pricing_tiers);
    }

    public static function invalidRules(): array
    {
        $good = [['from_day' => 1, 'to_day' => 2, 'price' => 15], ['from_day' => 3, 'to_day' => null, 'price' => 5]];
        return [
            'nessuna fascia' => [['pricing_tiers' => []], 'products.0.pricing_tiers'],
            'fasce nulle' => [['pricing_tiers' => null], 'products.0.pricing_tiers'],
            'primo giorno mancante' => [['pricing_tiers' => [['from_day' => 2, 'to_day' => null, 'price' => 5]]], 'products.0.pricing_tiers'],
            'sovrapposizione' => [['pricing_tiers' => [$good[0], ['from_day' => 2, 'to_day' => null, 'price' => 5]]], 'products.0.pricing_tiers'],
            'buco' => [['pricing_tiers' => [$good[0], ['from_day' => 4, 'to_day' => null, 'price' => 5]]], 'products.0.pricing_tiers'],
            'ultima chiusa' => [['pricing_tiers' => [['from_day' => 1, 'to_day' => 2, 'price' => 15]]], 'products.0.pricing_tiers'],
            'fascia intermedia aperta' => [['pricing_tiers' => [['from_day' => 1, 'to_day' => null, 'price' => 15], $good[1]]], 'products.0.pricing_tiers'],
            'giorni invertiti' => [['pricing_tiers' => [$good[0], ['from_day' => 3, 'to_day' => 2, 'price' => 5], ['from_day' => 4, 'to_day' => null, 'price' => 5]]], 'products.0.pricing_tiers'],
            'giorno frazionario' => [['pricing_tiers' => [['from_day' => 1.5, 'to_day' => null, 'price' => 5]]], 'products.0.pricing_tiers.0.from_day'],
            'prezzo negativo' => [['pricing_tiers' => [['from_day' => 1, 'to_day' => null, 'price' => -5]]], 'products.0.pricing_tiers.0.price'],
            'tre decimali' => [['pricing_tiers' => [['from_day' => 1, 'to_day' => null, 'price' => '5.001']]], 'products.0.pricing_tiers.0.price'],
            'campi non ammessi' => [['pricing_tiers' => [['from_day' => 1, 'to_day' => null, 'price' => 5, 'override' => true]]], 'products.0.pricing_tiers.0'],
            'oltre cinquanta fasce' => [['pricing_tiers' => array_fill(0, 51, $good[0])], 'products.0.pricing_tiers'],
            'modalità sconosciuta' => [['pricing_mode' => 'unknown'], 'products.0.pricing_mode'],
            'minimo negativo' => [['minimum_price' => -1], 'products.0.minimum_price'],
            'massimo inferiore al minimo' => [['minimum_price' => 50, 'maximum_price' => 40], 'products.0.maximum_price'],
            'massimo oltre il limite' => [['maximum_price' => 100000000], 'products.0.maximum_price'],
            'prezzo fisso mancante' => [['pricing_mode' => 'fixed', 'price' => null], 'products.0.price'],
        ];
    }

    #[DataProvider('invalidRules')]
    public function test_invalid_rules_are_rejected_without_changing_the_category(array $changes, string $field): void
    {
        $product = $this->fixtures['parks']['B']['product']->fresh();
        $before = $product->getAttributes();
        $parking = $this->fixtures['parks']['B']['parking'];
        $data = $this->productData(array_replace(['pricing_mode' => 'tiered', 'pricing_tiers' => $this->tiers()], $changes));
        $this->actingAs($this->fixtures['partner'])->withHeader('X-Parking-Context', (string) $parking->id)
            ->put(route('parkings.products.upsert', $parking), ['products' => [$data]])->assertSessionHasErrors($field);
        $this->assertSame($before, $product->fresh()->getAttributes());
    }

    public function test_only_admins_of_the_current_parking_can_save_rules(): void
    {
        $parking = $this->fixtures['parks']['B']['parking'];
        $payload = ['products' => [$this->productData(['pricing_mode' => 'tiered', 'pricing_tiers' => $this->tiers()])]];
        $this->actingAs($this->fixtures['staff'])->withHeader('X-Parking-Context', (string) $parking->id)
            ->put(route('parkings.products.upsert', $parking), $payload)->assertForbidden();
        $this->actingAs($this->fixtures['partner'])->put(route('parkings.products.upsert', $this->fixtures['parks']['A']['parking']), $payload)->assertNotFound();
        $payload['products'][0]['id'] = $this->fixtures['parks']['A']['product']->id;
        $this->put(route('parkings.products.upsert', $parking), $payload)->assertSessionHasErrors('products.0.id');
        $this->assertSame('fixed', $this->fixtures['parks']['A']['product']->fresh()->pricing_mode);
    }

    public function test_duplicate_ids_and_non_array_categories_are_rejected(): void
    {
        $parking = $this->fixtures['parks']['B']['parking'];
        $this->actingAs($this->fixtures['partner'])->withHeader('X-Parking-Context', (string) $parking->id);
        $this->put(route('parkings.products.upsert', $parking), ['products' => [
            $this->productData(), $this->productData(['name' => 'Duplicato (demo)', 'code' => 'duplicate_demo', 'capacity' => 0, 'is_active' => false]),
        ]])->assertSessionHasErrors('products.0.id');
        $this->put(route('parkings.products.upsert', $parking), ['products' => ['invalid']])->assertSessionHasErrors('products.0');
        $this->assertSame('Posto B (test)', $this->fixtures['parks']['B']['product']->fresh()->name);
    }

    public function test_fixed_prices_use_the_same_minimum_and_maximum_per_spot(): void
    {
        $product = $this->fixtures['parks']['B']['product'];
        $product->update(['price' => 5, 'minimum_price' => 20, 'maximum_price' => 30]);
        $start = Carbon::parse('2027-01-15 10:00', 'Europe/Rome');
        $service = app(PricingService::class);
        $this->assertSame(20.0, $service->totalForProduct($product, $start, $start->copy()->setTime(19, 0)));
        $this->assertSame(60.0, $service->totalForProduct($product, $start, $start->copy()->addDays(6), 2));
    }

    public function test_a_total_above_the_storage_limit_is_rejected(): void
    {
        $this->fixtures['parks']['B']['product']->update(['price' => '99999999.99']);
        $this->postJson(route('public.booking.check'), $this->bookingData())->assertOk()->assertJson(['available' => false]);
        $this->post(route('public.booking.store'), $this->bookingData())->assertSessionHas('error');
        $this->assertDatabaseMissing('reservations', ['customer_email' => 'fasce@example.test']);
    }

    public static function amounts(): array
    {
        return [
            'giorno uno' => [1, 1, null, null, 15.0],
            'giorno due' => [2, 1, null, null, 30.0],
            'soglia terzo giorno' => [3, 1, null, null, 35.0],
            'giorno quattro' => [4, 1, null, null, 40.0],
            'giorno sette' => [7, 1, null, null, 55.0],
            'minimo' => [1, 1, 20, null, 20.0],
            'massimo' => [7, 1, null, 45, 45.0],
            'dentro i limiti' => [4, 1, 20, 45, 40.0],
            'due posti con minimo' => [1, 2, 20, 45, 40.0],
            'due posti con massimo' => [7, 2, 20, 45, 90.0],
            'massimo zero' => [7, 2, 0, 0, 0.0],
        ];
    }

    #[DataProvider('amounts')]
    public function test_tiers_and_limits_are_applied_per_spot(int $days, int $spots, ?int $minimum, ?int $maximum, float $expected): void
    {
        $product = $this->fixtures['parks']['B']['product'];
        $product->update(['pricing_mode' => 'tiered', 'pricing_tiers' => $this->tiers(), 'minimum_price' => $minimum, 'maximum_price' => $maximum]);
        $start = Carbon::parse('2027-01-15 10:00', 'Europe/Rome');
        $end = $start->copy()->addDays($days - 1)->setTime(19, 0);
        $this->assertSame($expected, app(PricingService::class)->totalForProduct($product, $start, $end, $spots));
    }

    public function test_calendar_days_fixed_prices_and_cent_values_keep_their_expected_totals(): void
    {
        $product = $this->fixtures['parks']['B']['product'];
        $product->update(['price' => 5]);
        $start = Carbon::parse('2027-01-15 18:00', 'Europe/Rome');
        $end = $start->copy()->addDay()->setTime(10, 0);
        $service = app(PricingService::class);
        $this->assertSame(10.0, $service->totalForProduct($product, $start, $end));
        $product->update(['pricing_mode' => 'tiered', 'pricing_tiers' => [
            ['from_day' => 1, 'to_day' => 2, 'price' => '0.10'],
            ['from_day' => 3, 'to_day' => null, 'price' => '0.20'],
        ]]);
        $this->assertSame(0.8, $service->totalForProduct($product, $start, $start->copy()->addDays(2), 2));
        $product->update(['pricing_tiers' => [
            ['from_day' => 1, 'to_day' => 2, 'price' => 15], ['from_day' => 3, 'to_day' => 4, 'price' => 5], ['from_day' => 5, 'to_day' => null, 'price' => 2],
        ]]);
        $this->assertSame(46.0, $service->totalForProduct($product, $start, $start->copy()->addDays(6)));
    }

    public function test_corrupt_tiers_fail_closed_instead_of_charging_a_partial_price(): void
    {
        $product = $this->fixtures['parks']['B']['product'];
        $product->update(['pricing_mode' => 'tiered', 'pricing_tiers' => [['from_day' => 3, 'to_day' => null, 'price' => 5]]]);
        $this->postJson(route('public.booking.check'), $this->bookingData())->assertOk()->assertJson(['available' => false]);
        $this->post(route('public.booking.store'), $this->bookingData())->assertSessionHas('error');
        $this->assertDatabaseMissing('reservations', ['customer_email' => 'fasce@example.test']);
    }

    public function test_public_totals_extras_and_payments_keep_the_saved_price_after_rule_changes(): void
    {
        $this->saveRules(['minimum_price' => 20, 'maximum_price' => 45]);
        foreach (['confirmed', 'pending'] as $status) {
            $data = $this->bookingData(['customer_email' => $status.'-tiers@example.test']);
            $this->postJson(route('public.booking.check'), $data)->assertOk()->assertJson(['available' => true, 'total_price' => 120, 'parking_price' => 90, 'valet_surcharge' => 10, 'car_wash_surcharge' => 20]);
            $this->post(route('public.booking.store'), [...$data, 'price' => 1, 'minimum_price' => 0, 'maximum_price' => 1])
                ->assertSessionHasNoErrors()->assertRedirect();
            $reservation = Reservation::where('customer_email', $data['customer_email'])->sole();
            if ($status === 'confirmed') {
                $this->post(route('public.booking.onsite.confirm', $reservation->external_id))->assertRedirect();
            }
        }
        $reservations = DB::table('reservations')->orderBy('id')->get()->toJson();
        $payments = DB::table('payments')->orderBy('id')->get()->toJson();
        $this->saveRules(['pricing_tiers' => [['from_day' => 1, 'to_day' => 2, 'price' => 20], ['from_day' => 3, 'to_day' => null, 'price' => 10]], 'minimum_price' => 30, 'maximum_price' => 60]);
        $this->assertSame($reservations, DB::table('reservations')->orderBy('id')->get()->toJson());
        $this->assertSame($payments, DB::table('payments')->orderBy('id')->get()->toJson());
        $pending = Reservation::where('customer_email', 'pending-tiers@example.test')->sole();
        $this->get(route('public.booking.payment', $pending->external_id))->assertOk()->assertSeeText('€ 120,00');
        $this->get(route('public.booking.payment', $pending->external_id))->assertOk()->assertSeeText('Sosta per 2 auto: 90,00 €')
            ->assertSeeText('Massimo sosta: 45,00 € per posto auto.')->assertDontSeeText('Massimo sosta: 60,00 € per posto auto.');
        $this->post(route('public.booking.onsite.confirm', $pending->external_id))->assertRedirect();
        foreach (['confirmed', 'pending'] as $email) {
            $saved = Reservation::where('customer_email', $email.'-tiers@example.test')->sole();
            $this->assertSame('120.00', $saved->price);
            $this->assertSame('20.00', $saved->car_wash_surcharge);
            $this->assertEquals(120, $saved->payments()->sole()->amount);
            $this->get(route('public.booking.success', $saved->external_id))->assertOk()->assertSeeText('€ 120,00')
                ->assertSeeText('Sosta per 2 auto: 90,00 €')->assertSeeText('Massimo sosta: 45,00 € per posto auto.');
        }
        $this->postJson(route('public.booking.check'), $this->bookingData())->assertOk()->assertJson(['total_price' => 150]);
        $this->post(route('public.booking.store'), $this->bookingData())->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('150.00', Reservation::where('customer_email', 'fasce@example.test')->sole()->price);
        $fixture = $this->fixtures['parks']['B'];
        $result = app(ReservationService::class)->importFromExternal($fixture['apiListing'], [
            'external_id' => 'DEMO-TIERED-IMPORT', 'parking_product_id' => $fixture['product']->id,
            'customer_name' => 'Importazione fasce (demo)', 'starts_at' => now()->addDays(10), 'ends_at' => now()->addDays(12), 'spots' => 1, 'price' => 55,
        ]);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('55.00', $result->reservation->price);
    }

    public function test_migration_preserves_existing_prices_bookings_and_payments(): void
    {
        $migration = require database_path('migrations/2026_12_04_000001_add_pricing_rules_to_parking_products.php');
        $reservations = DB::table('reservations')->orderBy('id')->get()->toJson();
        $payments = DB::table('payments')->orderBy('id')->get()->toJson();
        $migration->down();
        $products = DB::table('parking_products')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $migration->up();
        foreach ($products as $before) {
            $after = DB::table('parking_products')->find($before['id']);
            $this->assertSame('fixed', $after->pricing_mode);
            $this->assertNull($after->pricing_tiers);
            $this->assertNull($after->minimum_price);
            $this->assertNull($after->maximum_price);
            foreach ($before as $field => $value) {
                $this->assertSame($value, $after->$field);
            }
        }
        $this->assertSame($reservations, DB::table('reservations')->orderBy('id')->get()->toJson());
        $this->assertSame($payments, DB::table('payments')->orderBy('id')->get()->toJson());
    }

    public function test_manual_price_change_does_not_show_an_outdated_tariff_explanation(): void
    {
        $reservation = $this->fixtures['parks']['B']['reservation'];
        $reservation->update(['raw_data' => ['parking_price' => 30, 'parking_pricing_description' => 'Tariffa della prenotazione (demo).', 'valet_surcharge' => 0]]);
        $this->get(route('public.booking.success', $reservation->external_id))->assertOk()->assertSeeText('Tariffa della prenotazione (demo).');
        $reservation->update(['price' => 31]);
        $this->get(route('public.booking.success', $reservation->external_id))->assertOk()->assertSeeText('€ 31,00')->assertDontSeeText('Tariffa della prenotazione (demo).');
    }

    public function test_quote_returns_the_current_label_and_rules_for_a_page_opened_before_a_price_change(): void
    {
        $parking = $this->fixtures['parks']['B']['parking'];
        $this->get(route('public.booking.form', ['parking' => $parking->public_booking_key]))->assertOk()->assertSeeText('10,00 € / giorno');
        $this->saveRules();
        $product = $this->fixtures['parks']['B']['product']->fresh();
        $this->postJson(route('public.booking.check'), $this->bookingData(['spots' => 1, 'is_valet' => 0, 'car_wash' => null]))->assertOk()->assertJson([
            'total_price' => 55, 'product_label' => $product->bookingLabel(), 'pricing_description' => $product->pricingDescription(),
        ]);
    }
}
