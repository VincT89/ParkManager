<?php

namespace Tests\Feature;

use App\Actions\SyncListingAction;
use App\Enums\CarWashType;
use App\Enums\ReservationStatus;
use App\Integrations\AdapterRegistry;
use App\Integrations\Adapters\ParkingMyCarAdapter;
use App\Integrations\Adapters\ParkosAdapter;
use App\Integrations\Adapters\VologioAdapter;
use App\Integrations\Support\FixturePayloadReader;
use App\Integrations\Support\ParkingMyCarClient;
use App\Integrations\Support\ParkosClient;
use App\Integrations\Support\RooshProviderClient;
use App\Models\Reservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ManagementFixtures;
use Tests\TestCase;

class PortalReservationSyncTest extends TestCase
{
    use RefreshDatabase;

    protected bool $legacyFixtures = false;

    private array $fixtures;
    private array $park;
    private array $record;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        $this->fixtures = ManagementFixtures::create();
        $this->park = $this->fixtures['parks']['B'];
        $this->actingAs($this->fixtures['staff'])->withHeader('X-Parking-Context', (string) $this->park['parking']->id);
    }

    public static function portals(): array
    {
        return [
            'Parkos' => ['parkos', 'products', ['name' => 'Lavaggio interno', 'price' => '12.50'], CarWashType::Interior],
            'ParkingMyCar' => ['parking-my-car', 'add_services', ['description' => 'Lavaggio completo', 'value' => '', 'price' => 15], CarWashType::Both],
            'Vologio' => ['vologio', 'options', ['name' => 'Exterior car wash', 'price' => ['amount' => 8]], CarWashType::Exterior],
        ];
    }

    private function preparePortal(string $slug): void
    {
        $this->park['apiPlatform']->update(['slug' => $slug]);
        $this->park['product']->update(['pricing_mode' => 'tiered', 'pricing_tiers' => [
            ['from_day' => 1, 'to_day' => 2, 'price' => 15],
            ['from_day' => 3, 'to_day' => null, 'price' => 5],
        ]]);
        $start = now()->addDays(10)->setTime(8, 0);
        $end = $start->copy()->addDay()->setTime(17, 0);
        $merchant = $this->park['apiListing']->external_id;
        if ($slug === 'parkos') {
            $this->park['mapping']->update(['external_ref' => $merchant.':shuttle:outdoor']);
            $this->record = [
                'code' => 'SIM', 'merchant_id' => $merchant, 'parking_type' => 'shuttle', 'location_type' => 'outdoor',
                'arrival_date' => $start->toDateString(), 'arrival_time' => '08:00',
                'departure_date' => $end->toDateString(), 'departure_time' => '17:00', 'total_price' => 30,
            ];
            $client = $this->createStub(ParkosClient::class);
            $client->method('findBookingsByPeriodType')->willReturnCallback(fn () => [$this->record]);
            $adapter = new ParkosAdapter($client, new FixturePayloadReader());
        } elseif ($slug === 'parking-my-car') {
            $this->record = [
                'id' => 'SIM', 'parking_id' => $merchant, 'parking_model_id' => 'same-product-code',
                'in_dttm' => $start->toDateTimeString(), 'out_dttm' => $end->toDateTimeString(), 'price' => 30,
            ];
            $client = $this->createStub(ParkingMyCarClient::class);
            $client->method('findBookingsByPeriod')->willReturnCallback(fn () => [$this->record]);
            $adapter = new ParkingMyCarAdapter($client);
        } else {
            $this->record = [
                'id' => 'SIM', 'service_location_id' => $merchant, 'service_id' => 'same-product-code',
                'start' => $start->toDateTimeString(), 'end' => $end->toDateTimeString(), 'price' => ['amount' => 30],
            ];
            $client = $this->createStub(RooshProviderClient::class);
            $client->method('getServiceLocations')->willReturn(['serviceLocations' => []]);
            $client->method('findBookingsByServiceLocationId')->willReturnCallback(fn () => [$this->record]);
            $adapter = new VologioAdapter($client);
        }
        $client->method('findBookingsByModification')->willReturnCallback(fn () => [$this->record]);
        $registry = $this->createStub(AdapterRegistry::class);
        $registry->method('forPlatform')->willReturn($adapter->configure([]));
        $this->app->instance(AdapterRegistry::class, $registry);
    }

    private function sync(string $mode = 'modified'): Reservation
    {
        $stats = app(SyncListingAction::class)->execute($this->park['apiListing'], now(), now()->addMonth(), mode: $mode);
        $this->assertSame([], $stats['errors']);
        $this->assertSame(1, $stats['created'] + $stats['updated']);

        return Reservation::where('external_id', 'SIM')->sole();
    }

    private function form(Reservation $reservation, array $changes = []): array
    {
        return array_replace([
            ...$reservation->only(['parking_product_id', 'customer_name', 'spots', 'passengers_count', 'price', 'flight_reference']),
            'starts_at' => $reservation->starts_at->format('Y-m-d\TH:i'),
            'ends_at' => $reservation->ends_at->format('Y-m-d\TH:i'),
            'status' => $reservation->status->value,
            'stay_version' => $reservation->stayVersion(),
        ], $changes);
    }

    #[DataProvider('portals')]
    public function test_both_sync_modes_keep_the_confirmed_extension_and_import_services_without_double_charging(
        string $slug, string $key, array $extra, CarWashType $type
    ): void {
        $this->preparePortal($slug);
        $this->record[$key] = [$extra];
        $booking = $this->sync();
        $this->assertSame($type, $booking->car_wash);
        $this->assertSame('30.00', $booking->price);
        $this->assertSame(match ($slug) {
            'parkos' => '12.50', 'parking-my-car' => '15.00', 'vologio' => '8.00',
        }, $booking->car_wash_surcharge);
        $this->get(route('reservations.index', ['with_car_wash' => 1]))->assertOk()->assertSeeText($type->label());
        $this->get(route('calendar.day', ['type' => 'exits', 'date' => $booking->ends_at->toDateString()]))
            ->assertOk()->assertSeeText($type->label());

        $extended = $booking->ends_at->copy()->addDay()->setTime(19, 30);
        $form = $this->form($booking, ['ends_at' => $extended->format('Y-m-d\TH:i'), 'flight_reference' => 'AZ123']);
        $this->postJson(route('reservations.extension-quote', $booking), $form)
            ->assertOk()->assertJson(['quote' => ['days_added' => 1, 'supplement' => 5, 'total' => 35]]);
        $this->assertSame('30.00', $booking->fresh()->price);
        $this->put(route('reservations.update', $booking), ['use_extension_price' => 1, 'price' => '35.00'] + $form)
            ->assertSessionHasNoErrors();

        foreach (['modified', 'stay_period'] as $mode) {
            $synced = $this->sync($mode);
            $this->assertSame($booking->id, $synced->id);
            $this->assertSame('35.00', $synced->price);
            $this->assertTrue($synced->ends_at->eq($extended));
            $this->assertSame($type, $synced->car_wash);
            $this->assertEqualsCanonicalizing(['flight_reference', 'ends_at', 'price'], $synced->manually_edited_fields);
        }
        $this->get(route('reservations.edit', $synced))->assertOk()->assertSeeText('Modificata manualmente')
            ->assertSeeText('Ripristina dati portale')->assertSee('extension-quote');

        unset($this->record[$key]);
        $this->assertSame($type, $this->sync()->car_wash);
        $this->record[$key] = [];
        $this->assertNull($this->sync()->car_wash);
        $this->record[$key] = [['description' => 'Lavaggio esterno', 'price' => '8,50']];
        $updated = $this->sync();
        $this->assertSame(CarWashType::Exterior, $updated->car_wash);
        $this->assertSame('8.50', $updated->car_wash_surcharge);
        $this->assertSame('35.00', $updated->price);

        $this->record['status'] = 'cancelled';
        $this->record['cancelled_at'] = now()->toDateTimeString();
        $cancelled = $this->sync();
        $this->assertSame(ReservationStatus::Cancelled, $cancelled->status);
        $this->assertTrue($cancelled->ends_at->eq($extended));
        $this->assertSame('35.00', $cancelled->price);
        Http::assertNothingSent();
    }

    #[DataProvider('portals')]
    public function test_generic_wash_is_explained_only_in_the_booking_details(
        string $slug, string $key, array $extra, CarWashType $type
    ): void {
        $this->preparePortal($slug);
        $this->record[$key] = [['name' => 'Lavaggio']];
        $booking = $this->sync();
        $note = 'Tipologia non indicata dal portale';
        foreach ([
            route('reservations.index', ['with_car_wash' => 1]),
            route('calendar.day', ['type' => 'exits', 'date' => $booking->ends_at->toDateString()]),
            route('reservations.edit', $booking),
        ] as $page) {
            $this->get($page)->assertOk()->assertSee('>Lavaggio</span>', false)->assertDontSeeText($note);
        }
        $details = route('reservations.show', $booking);
        $this->get($details)->assertOk()->assertSeeText($note)->assertDontSeeText('Segnalato dal portale');
        $this->record[$key][0]['price'] = 12;
        $this->sync();
        $this->get($details)->assertOk()->assertSeeText($note)->assertSeeText('12,00 €');
        $this->record[$key] = [$extra];
        $this->sync();
        $this->get($details)->assertOk()->assertSeeText($type->label())->assertDontSeeText($note);
    }

    public function test_restore_uses_the_latest_portal_values_and_leaves_other_manual_corrections_intact(): void
    {
        $this->preparePortal('parkos');
        $booking = $this->sync();
        $form = $this->form($booking, [
            'ends_at' => $booking->ends_at->copy()->addDays(2)->format('Y-m-d\TH:i'),
            'price' => '39.50', 'flight_reference' => 'FR123',
        ]);
        $this->put(route('reservations.update', $booking), $form)->assertSessionHasNoErrors();
        $previous = $booking->fresh()->stayVersion();
        $this->record['arrival_time'] = '09:30';
        $this->record['departure_time'] = '20:20';
        $this->record['total_price'] = 32;
        $saved = $this->sync();
        $this->assertSame('09:30', $saved->starts_at->format('H:i'));
        $this->assertSame('39.50', $saved->price);
        $this->assertSame('17:00', $saved->ends_at->format('H:i'));
        $url = route('reservations.restore-portal-stay', $booking);
        $this->put($url, ['stay_version' => $previous])->assertSessionHasErrors('availability');
        $this->put($url, ['stay_version' => $saved->stayVersion(), 'price' => 2])->assertSessionHasNoErrors();
        $restored = $booking->fresh();
        $this->assertSame('32.00', $restored->price);
        $this->assertSame('20:20', $restored->ends_at->format('H:i'));
        $this->assertSame('FR123', $restored->flight_reference);
        $this->assertSame(['flight_reference'], $restored->manually_edited_fields);
        $this->assertNull($restored->portal_stay);
        $this->record['total_price'] = 41;
        $this->assertSame('41.00', $this->sync()->price);
    }

    public function test_correction_of_start_only_and_conflicting_end_never_create_an_invalid_period(): void
    {
        $this->preparePortal('parkos');
        $booking = $this->sync();
        $this->put(route('reservations.update', $booking), $this->form($booking, [
            'starts_at' => $booking->ends_at->copy()->subHour()->format('Y-m-d\TH:i'),
        ]))->assertSessionHasNoErrors();
        $this->record['departure_time'] = '15:00';
        $this->record['total_price'] = 40;
        $saved = $this->sync();
        $this->assertSame('16:00', $saved->starts_at->format('H:i'));
        $this->assertSame('17:00', $saved->ends_at->format('H:i'));
        $this->assertSame('40.00', $saved->price);
        $this->assertSame(['starts_at'], $saved->manually_edited_fields);
    }

    public function test_a_busy_parking_rejects_an_extension_and_a_restore_atomically(): void
    {
        $this->preparePortal('parkos');
        $booking = $this->sync();
        $this->park['parking']->update(['total_spots' => 1]);
        $other = $booking->replicate();
        $other->external_id = 'SIM-OTHER';
        $other->starts_at = $booking->ends_at->copy()->addHour();
        $other->ends_at = $booking->ends_at->copy()->addDay();
        $other->save();
        $this->put(route('reservations.update', $booking), $this->form($booking, [
            'price' => 35, 'ends_at' => $other->ends_at->format('Y-m-d\TH:i'),
        ]))->assertSessionHasErrors('availability');
        $this->assertNull($booking->fresh()->portal_stay);

        $this->put(route('reservations.update', $booking), $this->form($booking, [
            'ends_at' => $booking->ends_at->copy()->subHour()->format('Y-m-d\TH:i'),
        ]))->assertSessionHasNoErrors();
        $this->record['departure_time'] = '19:00';
        $shorter = $this->sync();
        $this->put(route('reservations.restore-portal-stay', $booking), ['stay_version' => $shorter->stayVersion()])
            ->assertSessionHasErrors('availability');
        $this->assertSame('16:00', $booking->fresh()->ends_at->format('H:i'));
        $this->assertNotNull($booking->fresh()->portal_stay);
    }

    public function test_supplement_accounts_for_caps_spots_discount_and_changed_tariffs_but_allows_a_manual_total(): void
    {
        $this->preparePortal('parkos');
        $this->record['total_price'] = 27.50;
        $this->record['spots'] = 2;
        $booking = $this->sync();
        $this->park['product']->update(['maximum_price' => 33]);
        $form = $this->form($booking, ['ends_at' => $booking->ends_at->copy()->addDay()->format('Y-m-d\TH:i')]);
        $url = route('reservations.extension-quote', $booking);
        $this->postJson($url, $form)->assertOk()->assertJson(['quote' => ['supplement' => 6, 'total' => 33.50]]);
        $this->postJson($url, $this->form($booking))->assertOk()->assertJson(['quote' => null]);
        $this->park['product']->update(['pricing_mode' => 'fixed', 'price' => 8.25, 'maximum_price' => null, 'minimum_price' => 20]);
        $this->postJson($url, $form)->assertOk()->assertJson(['quote' => ['supplement' => 9.50, 'total' => 37]]);
        $this->put(route('reservations.update', $booking), ['price' => 33.50, 'use_extension_price' => 1] + $form)
            ->assertSessionHasErrors('availability');
        $this->put(route('reservations.update', $booking), ['price' => 36] + $form)->assertSessionHasNoErrors();
        $this->assertSame('36.00', $this->sync()->price);
        $this->postJson($url, $form)->assertStatus(409);
    }

    public function test_a_second_extension_only_charges_the_additional_day_and_keeps_the_first_portal_snapshot(): void
    {
        $this->preparePortal('parking-my-car');
        $booking = $this->sync();
        $latest = $booking;
        foreach ([35, 40] as $expected) {
            $form = $this->form($latest, ['ends_at' => $latest->ends_at->copy()->addDay()->format('Y-m-d\TH:i')]);
            $this->postJson(route('reservations.extension-quote', $booking), $form)
                ->assertOk()->assertJson(['quote' => ['days_added' => 1, 'supplement' => 5, 'total' => $expected]]);
            $this->put(route('reservations.update', $booking), ['use_extension_price' => 1, 'price' => $expected] + $form)
                ->assertSessionHasNoErrors();
            $latest = $booking->fresh();
        }
        $this->assertSame('40.00', $latest->price);
        $this->assertSame('30.00', $latest->portal_stay['price']);
        $this->assertSame($booking->ends_at->toDateTimeString(), $latest->portal_stay['ends_at']);
        $this->assertSame('40.00', $this->sync()->price);
    }

    public function test_an_unknown_total_is_never_replaced_by_the_supplement_and_a_stale_form_cannot_overwrite_a_new_price(): void
    {
        $this->preparePortal('vologio');
        unset($this->record['price']);
        $booking = $this->sync();
        $form = $this->form($booking, ['ends_at' => $booking->ends_at->copy()->addDay()->format('Y-m-d\TH:i')]);
        $this->postJson(route('reservations.extension-quote', $booking), $form)
            ->assertOk()->assertJson(['quote' => ['supplement' => 5, 'total' => null]]);
        $this->put(route('reservations.update', $booking), ['price' => 5, 'use_extension_price' => 1] + $form)
            ->assertSessionHasErrors('availability');
        $this->record['price'] = ['amount' => 28];
        $this->sync();
        $this->put(route('reservations.update', $booking), $form)->assertSessionHasErrors('availability');
        $this->assertSame('28.00', $booking->fresh()->price);
        $this->assertNull($booking->fresh()->portal_stay);
    }

    public function test_quotes_and_restores_are_isolated_and_public_reservations_cannot_request_them(): void
    {
        $this->preparePortal('parkos');
        $booking = $this->sync();
        $other = $this->fixtures['parks']['A'];
        $form = $this->form($booking);
        $this->postJson(route('reservations.extension-quote', $booking), ['parking_product_id' => $other['product']->id] + $form)
            ->assertNotFound();
        foreach ([$this->park['reservation'], $other['reservation']] as $excluded) {
            $this->postJson(route('reservations.extension-quote', $excluded), $form)->assertNotFound();
            $this->put(route('reservations.restore-portal-stay', $excluded), $form)->assertNotFound();
        }
    }

    public function test_recovery_only_fills_unclassified_records_for_one_parking_and_can_be_repeated(): void
    {
        $this->preparePortal('parking-my-car');
        $this->record['add_services'] = [['description' => 'Lavaggio completo', 'price' => 20, 'value' => '']];
        $booking = $this->sync();
        $booking->update(['car_wash' => null, 'car_wash_surcharge' => 0]);
        $stamp = $booking->getRawOriginal('updated_at');
        $foreign = $this->fixtures['parks']['A'];
        $foreign['reservation']->update(['parking_listing_id' => $foreign['apiListing']->id, 'raw_data' => [
            'products' => [['name' => 'Lavaggio esterno']],
        ]]);
        $this->travel(2)->minutes();
        $params = ['parking' => $this->park['parking']->id];
        $this->artisan('reservations:backfill-car-wash', $params + ['--dry-run' => true])
            ->expectsOutput('Lavaggi riconosciuti 1. Prenotazioni aggiornate 0.')->assertSuccessful();
        $this->assertNull($booking->fresh()->car_wash);
        $this->artisan('reservations:backfill-car-wash', $params)->assertSuccessful();
        $recovered = $booking->fresh();
        $this->assertSame(CarWashType::Both, $recovered->car_wash);
        $this->assertSame('20.00', $recovered->car_wash_surcharge);
        $this->assertSame('30.00', $recovered->price);
        $this->assertSame($stamp, $recovered->getRawOriginal('updated_at'));
        $this->assertNull($foreign['reservation']->fresh()->car_wash);
        $this->artisan('reservations:backfill-car-wash', $params)
            ->expectsOutput('Lavaggi riconosciuti 0. Prenotazioni aggiornate 0.')->assertSuccessful();
        Http::assertNothingSent();
    }
}
