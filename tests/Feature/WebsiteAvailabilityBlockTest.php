<?php

namespace Tests\Feature;

use App\Enums\BlockType;
use App\Models\AvailabilityBlock;
use App\Models\Reservation;
use App\Services\ReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\ManagementFixtures;
use Tests\TestCase;

class WebsiteAvailabilityBlockTest extends TestCase
{
    use RefreshDatabase;

    protected bool $legacyFixtures = false;

    private array $fixtures;
    private array $park;
    private array $period;
    private array $booking;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        $this->fixtures = ManagementFixtures::create();
        $this->park = $this->fixtures['parks']['B'];
        $day = today()->addDays(10)->toDateString();
        $this->period = [
            '_parking_context' => $this->park['parking']->id,
            'parking_id' => $this->park['parking']->id,
            'starts_at' => $day.'T10:00', 'ends_at' => $day.'T18:00',
        ];
        $this->booking = [
            'parking' => $this->park['parking']->public_booking_key,
            'product_code' => 'auto_open', 'spots' => 1, 'passengers_count' => 2,
            'arrival_date' => $day, 'arrival_time' => '09:00',
            'departure_date' => $day, 'departure_time' => '11:00',
            'customer_name' => 'Cliente di prova', 'customer_email' => 'prova@example.test',
            'customer_phone' => '0000000000', 'license_plate' => 'TEST123',
        ];
    }

    private function block(array $options): AvailabilityBlock
    {
        $this->actingAs($this->fixtures['staff'])
            ->post(route('availability-blocks.store'), $options + $this->period)
            ->assertSessionHasNoErrors()->assertRedirect(route('availability-blocks.index'));

        return AvailabilityBlock::latest('id')->firstOrFail();
    }

    private function check(bool $available, array $changes = []): void
    {
        $this->actingAsGuest()->postJson(route('public.booking.check'), $changes + $this->booking)
            ->assertOk()->assertJson(['available' => $available]);
    }

    public function test_sold_out_stops_all_categories_including_after_a_quote_until_removed(): void
    {
        $this->park['parking']->products()->create([
            'name' => 'Camion', 'code' => 'truck', 'capacity' => 5, 'price' => 14, 'is_active' => true,
        ]);
        $this->actingAs($this->fixtures['staff'])->get(route('availability-blocks.create'))
            ->assertOk()->assertSeeText('Parcheggio esaurito')->assertSeeText('Blocco parziale');
        $this->check(true);
        $block = $this->block(['type' => 'sold_out', 'reason' => 'Nota riservata']);
        $this->assertSame(BlockType::SoldOut, $block->type);
        $this->assertSame(0, $block->spots);
        $this->park['parking']->update(['total_spots' => 5000]);

        $message = 'Parcheggio al completo per il periodo selezionato. Ti invitiamo a scegliere altre date.';
        $this->postJson(route('public.booking.check'), $this->booking)
            ->assertOk()->assertJson(['available' => false, 'reason' => $message])->assertDontSee('Nota riservata');
        $this->check(false, ['product_code' => 'truck', 'arrival_time' => '10:00', 'departure_time' => '18:00']);
        $this->check(false, ['arrival_time' => '17:59', 'departure_time' => '18:30']);
        $this->check(false, ['arrival_time' => '08:00', 'departure_time' => '19:00']);
        $this->check(true, ['departure_time' => '10:00']);
        $this->check(true, ['arrival_time' => '18:00', 'departure_time' => '19:00']);
        $this->check(true, ['parking' => $this->fixtures['parks']['A']['parking']->public_booking_key]);

        $form = route('public.booking.form', ['parking' => $this->booking['parking']]);
        $this->from($form)->post(route('public.booking.store'), $this->booking)
            ->assertRedirect($form)->assertSessionHas('error', $message);
        $this->get($form)->assertOk()->assertSeeText($message);
        $this->assertDatabaseMissing('reservations', ['customer_email' => $this->booking['customer_email']]);

        $this->actingAs($this->fixtures['staff'])->get(route('availability-blocks.index'))
            ->assertOk()->assertSeeText('Tutti')->assertSeeText('Nota riservata');
        $this->delete(route('availability-blocks.destroy', $block), ['_parking_context' => $block->parking_id])
            ->assertRedirect(route('availability-blocks.index'));
        $this->assertFalse($block->fresh()->is_active);
        $this->get(route('availability-blocks.index'))->assertOk()->assertDontSeeText('Nota riservata');
        $this->check(true);
    }

    public function test_shared_pool_accepts_the_last_spots_and_rejects_larger_requests_at_save_too(): void
    {
        $this->block(['type' => 'partial', 'spots' => 18]);
        $this->check(true, ['spots' => 2]);
        $this->actingAsGuest()->postJson(route('public.booking.check'), ['spots' => 3] + $this->booking)
            ->assertOk()->assertJson(['available' => false, 'reason' => 'Per le date selezionate restano solo 2 posti in questa categoria.']);
        $this->post(route('public.booking.store'), ['spots' => 3] + $this->booking)->assertSessionHas('error');
        $this->assertDatabaseMissing('reservations', ['customer_email' => $this->booking['customer_email']]);
        $this->post(route('public.booking.store'), ['spots' => 2] + $this->booking)->assertRedirect();
        $this->assertDatabaseHas('reservations', ['customer_email' => $this->booking['customer_email'], 'spots' => 2]);
        $this->check(false);
        $this->check(true, ['arrival_time' => '18:00', 'departure_time' => '19:00']);
    }

    public function test_only_simultaneous_blocks_and_stays_consume_the_same_spots(): void
    {
        $day = $this->booking['arrival_date'];
        $this->block(['type' => 'partial', 'spots' => 18, 'ends_at' => $day.'T12:00']);
        $this->block(['type' => 'partial', 'spots' => 18, 'starts_at' => $day.'T12:00']);
        $this->park['reservation']->update(['starts_at' => $day.' 08:00', 'ends_at' => $day.' 10:00', 'spots' => 4]);
        $this->check(true, ['spots' => 2, 'departure_time' => '15:00']);
        $this->block(['type' => 'partial', 'spots' => 1, 'starts_at' => $day.'T11:00', 'ends_at' => $day.'T12:30']);
        $this->check(false, ['spots' => 2, 'departure_time' => '15:00']);
        $this->check(true, ['spots' => 1, 'departure_time' => '15:00']);
    }

    public function test_separate_pools_require_the_current_parking_category_for_partial_blocks_only(): void
    {
        $this->park['parking']->update(['capacity_mode' => 'per_product']);
        $other = $this->park['parking']->products()->create([
            'name' => 'Coperto', 'code' => 'covered', 'capacity' => 4, 'price' => 12, 'is_active' => true,
        ]);
        $this->actingAs($this->fixtures['staff'])->get(route('availability-blocks.create'))
            ->assertOk()->assertSeeText('Coperto')->assertDontSeeText('Posto A (test)');
        foreach ([null, $this->fixtures['parks']['A']['product']->id] as $foreign) {
            $this->post(route('availability-blocks.store'), [
                'type' => 'partial', 'spots' => 2, 'parking_product_id' => $foreign,
            ] + $this->period)->assertSessionHasErrors('parking_product_id');
        }
        $this->post(route('availability-blocks.store'), [
            'type' => 'partial', 'spots' => 5, 'parking_product_id' => $other->id,
        ] + $this->period)->assertSessionHasErrors('spots');
        $this->block(['type' => 'partial', 'spots' => 3, 'parking_product_id' => $other->id]);
        $this->check(true, ['product_code' => 'covered']);
        $this->check(false, ['product_code' => 'covered', 'spots' => 2]);
        $this->check(true, ['spots' => 2]);
        $full = $this->block(['type' => 'sold_out', 'spots' => 1, 'parking_product_id' => $other->id]);
        $this->assertNull($full->parking_product_id);
        $this->assertSame(0, $full->spots);
        $this->check(false, ['product_code' => 'covered']);
        $this->check(false);
    }

    public function test_partial_block_preserves_capacity_already_reserved_by_existing_rules(): void
    {
        $day = $this->booking['arrival_date'];
        $this->park['reservation']->update(['starts_at' => $day.' 08:00', 'ends_at' => $day.' 10:00', 'spots' => 10]);
        $this->park['parking']->allocations()->create([
            'allocation_type' => 'rentcar', 'spots' => 10, 'is_active' => true,
            'starts_at' => $day.' 10:00', 'ends_at' => $day.' 12:00',
        ]);
        $this->check(false);
        $this->block(['type' => 'partial', 'spots' => 1]);
        $this->check(false);
        $this->check(true, ['arrival_time' => '10:00', 'spots' => 9]);
        $this->check(false, ['arrival_time' => '10:00', 'spots' => 10]);
    }

    public function test_invalid_parameters_and_foreign_parking_are_rejected(): void
    {
        $this->actingAs($this->fixtures['staff']);
        foreach ([
            ['spots', null], ['spots', 0], ['spots', 21], ['spots', 1.5], ['type', 'closure'],
            ['type', 'unknown'], ['ends_at', $this->period['starts_at']], ['reason', str_repeat('x', 256)],
            ['parking_id', $this->fixtures['parks']['A']['parking']->id],
            ['parking_listing_id', $this->park['apiListing']->id],
            ['parking_product_id', $this->park['product']->id],
        ] as [$field, $value]) {
            $this->post(route('availability-blocks.store'), [$field => $value] + ['type' => 'partial', 'spots' => 1] + $this->period)
                ->assertSessionHasErrors($field);
        }
        $this->assertDatabaseCount('availability_blocks', 0);
    }

    public function test_legacy_closures_keep_their_quantity_and_respect_the_original_channel(): void
    {
        $this->park['parking']->blocks()->create([
            'type' => 'closure', 'spots' => 18, 'starts_at' => $this->period['starts_at'], 'ends_at' => $this->period['ends_at'],
        ]);
        $legacy = $this->park['parking']->blocks()->create([
            'type' => 'maintenance', 'spots' => 2, 'parking_listing_id' => $this->park['apiListing']->id,
            'starts_at' => $this->period['starts_at'], 'ends_at' => $this->period['ends_at'],
        ]);
        $this->check(true, ['spots' => 2]);
        $this->check(false, ['spots' => 3]);
        $legacy->update(['parking_listing_id' => $this->park['listing']->id]);
        $this->check(false);
    }

    public function test_transaction_rechecks_the_site_but_preserves_held_and_imported_bookings(): void
    {
        $this->post(route('public.booking.store'), $this->booking)->assertRedirect();
        $held = Reservation::where('customer_email', $this->booking['customer_email'])->sole();
        $this->block(['type' => 'sold_out']);
        $this->check(false);
        $service = app(ReservationService::class);
        $data = [
            'parking_product_id' => $this->park['product']->id, 'customer_name' => 'Cliente esempio',
            'starts_at' => $held->starts_at, 'ends_at' => $held->ends_at, 'spots' => 1, 'price' => 10,
        ];
        $attempt = $service->create($this->park['listing'], $data, publicBooking: true);
        $this->assertFalse($attempt->success);
        $this->assertStringContainsString('Parcheggio al completo', $attempt->error);
        $this->post(route('public.booking.onsite.confirm', $held->external_id))
            ->assertRedirect(route('public.booking.success', $held->external_id));
        $this->assertSame('confirmed', $held->fresh()->status->value);

        foreach (['sold_out', 'partial'] as $type) {
            if ($type === 'partial') {
                AvailabilityBlock::query()->update(['is_active' => false]);
                $this->block(['type' => 'partial', 'spots' => 20]);
            }
            $external = ['external_id' => 'PORTAL-'.$type] + $data;
            $result = $service->importFromExternal($this->park['apiListing'], $external);
            $this->assertSame('created', $result->action->value, $result->error ?? '');
            $result = $service->importFromExternal($this->park['apiListing'], ['spots' => 2] + $external);
            $this->assertSame('updated', $result->action->value, $result->error ?? '');
        }
        $this->assertSame('confirmed', $held->fresh()->status->value);
    }
}
