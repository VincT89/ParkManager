<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Services\StripeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiConnectionException;
use Tests\Support\ManagementFixtures;
use Tests\TestCase;

class StripeIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected bool $legacyFixtures = false;

    private array $fixtures;

    private array $park;

    private $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = ManagementFixtures::create();
        $this->park = $this->fixtures['parks']['B'];
        $this->park['payment']->delete();
        $this->park['reservation']->update([
            'status' => 'pending', 'expires_at' => now()->addMinutes(15), 'price' => 120,
            'is_valet' => true, 'car_wash' => 'both', 'car_wash_surcharge' => 20,
            'raw_data' => ['parking_price' => 90, 'valet_surcharge' => 10],
        ]);
        $management = $this->park['management'];
        $management->payment_settings = ['enabled' => true, 'currency' => 'EUR', 'stripe' => [
            'enabled' => true, 'public_key' => 'pk_test_artificialPublic', 'secret_key' => 'sk_test_artificialSecret',
            'webhook_secret' => 'whsec_artificialWebhook',
        ], 'paypal' => ['client_id' => 'artificial-paypal-id', 'client_secret' => 'artificial-paypal-secret']];
        $management->save();
        $this->gateway = $this->mock(StripeGateway::class);
    }

    private function bookingUrl(string $route): string
    {
        return route('public.booking.'.$route, $this->park['reservation']->external_id);
    }

    private function stripeSession(array $overrides = []): Session
    {
        $payment = Payment::where('reservation_id', $this->park['reservation']->id)->where('provider', 'stripe')->first();

        return Session::constructFrom(array_replace([
            'id' => 'cs_test_artificialSession', 'object' => 'checkout.session', 'mode' => 'payment',
            'status' => 'open', 'payment_status' => 'unpaid', 'amount_total' => 12000, 'currency' => 'eur',
            'livemode' => false, 'payment_intent' => null, 'url' => 'https://checkout.stripe.com/c/pay/artificial',
            'metadata' => ['payment_id' => (string) $payment?->id, 'reservation_id' => (string) $this->park['reservation']->id],
        ], $overrides));
    }

    private function start(): Payment
    {
        $this->gateway->shouldReceive('createSession')->once()->andReturnUsing(fn () => $this->stripeSession());
        $this->post($this->bookingUrl('stripe.checkout'))->assertRedirect('https://checkout.stripe.com/c/pay/artificial');

        return Payment::where('reservation_id', $this->park['reservation']->id)->where('provider', 'stripe')->firstOrFail();
    }

    private function event(string $type, array $object, ?string $managementKey = null, string $secret = 'whsec_artificialWebhook')
    {
        $payload = json_encode(['id' => 'evt_artificial', 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]]);
        $timestamp = time();
        $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

        return $this->call('POST', route('management.webhooks.stripe', $managementKey ?? $this->park['management']->public_key), [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $signature], $payload);
    }

    private function settingsPayload(array $overrides = []): array
    {
        return array_replace(['_parking_context' => $this->park['parking']->id, 'enabled' => '1', 'mode' => 'test',
            'public_key' => 'pk_test_artificialPublic', 'credentials' => ['secret_key' => '', 'webhook_secret' => '']], $overrides);
    }

    public function test_settings_are_admin_only_and_never_render_saved_secrets(): void
    {
        $url = route('management.payments.edit');
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($this->fixtures['staff'])->get($url)->assertForbidden();
        $this->put(route('management.payments.update'), $this->settingsPayload())->assertForbidden();
        $this->actingAs($this->fixtures['partner'])->get($url)->assertOk()->assertSee('Collega Stripe')
            ->assertSee(route('management.webhooks.stripe', $this->park['management']->public_key))
            ->assertDontSee('sk_test_artificialSecret')->assertDontSee('whsec_artificialWebhook');
    }

    public function test_settings_are_encrypted_and_preserve_other_providers_and_managements(): void
    {
        $other = $this->fixtures['parks']['A']['management'];
        $before = $other->getRawOriginal();
        $this->actingAs($this->fixtures['partner'])->put(route('management.payments.update'), $this->settingsPayload([
            'credentials' => ['secret_key' => 'sk_test_updatedSecret', 'webhook_secret' => 'whsec_updatedWebhook'],
        ]))->assertSessionHasNoErrors()->assertRedirect(route('management.payments.edit'));
        $management = $this->park['management']->fresh();
        $this->assertSame('sk_test_updatedSecret', $management->payment_settings['stripe']['secret_key']);
        $this->assertStringNotContainsString('sk_test_updatedSecret', $management->getRawOriginal('payment_settings'));
        $this->assertSame('artificial-paypal-secret', $management->payment_settings['paypal']['client_secret']);
        $this->assertSame($before, $other->fresh()->getRawOriginal());
    }

    public function test_blank_secret_fields_keep_existing_values_and_disable_only_new_checkouts(): void
    {
        $payment = $this->start();
        $this->actingAs($this->fixtures['partner'])->put(route('management.payments.update'), $this->settingsPayload(['enabled' => '0']))->assertSessionHasNoErrors();
        $settings = $this->park['management']->fresh()->payment_settings;
        $this->assertFalse($settings['stripe']['enabled']);
        $this->assertSame('sk_test_artificialSecret', $settings['stripe']['secret_key']);
        $this->gateway->shouldReceive('retrieveSession')->once()->andReturnUsing(fn () => $this->stripeSession());
        $this->actingAs($this->fixtures['partner'])->post($this->bookingUrl('stripe.checkout'))->assertRedirect();
        $another = $this->park['reservation']->replicate();
        $another->external_id = 'WEB-ARTIFICIAL-DISABLED';
        $another->save();
        $this->post(route('public.booking.stripe.checkout', $another->external_id))->assertStatus(503);
        $this->event('checkout.session.completed', $this->stripeSession(['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_artificial'])->toArray())->assertOk();
        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_mixed_test_and_live_keys_are_rejected_without_flashing_secrets(): void
    {
        $this->actingAs($this->fixtures['partner'])->from(route('management.payments.edit'))->put(route('management.payments.update'), $this->settingsPayload([
            'credentials' => ['secret_key' => 'sk_live_artificialSecret', 'webhook_secret' => 'whsec_artificialWebhook'],
        ]))->assertSessionHasErrors('credentials.secret_key')->assertSessionMissing('_old_input.credentials');
        $this->get(route('management.payments.edit'))->assertDontSee('sk_live_artificialSecret');
        $this->assertSame('sk_test_artificialSecret', $this->park['management']->fresh()->payment_settings['stripe']['secret_key']);
    }

    public function test_credentials_cannot_change_while_a_payment_is_pending(): void
    {
        $this->start();
        $this->actingAs($this->fixtures['partner'])->put(route('management.payments.update'), $this->settingsPayload([
            'credentials' => ['secret_key' => 'sk_test_changedSecret', 'webhook_secret' => 'whsec_artificialWebhook'],
        ]))->assertSessionHasErrors('public_key');
        $this->assertSame('sk_test_artificialSecret', $this->park['management']->fresh()->payment_settings['stripe']['secret_key']);
    }

    public function test_public_page_keeps_only_the_existing_pay_on_arrival_option(): void
    {
        $this->get($this->bookingUrl('payment'))->assertOk()->assertSee("Conferma prenotazione (paga all'arrivo)", false)
            ->assertDontSee('id="stripe-form"', false);
    }

    public function test_saved_total_and_single_session_are_preserved_on_repeated_attempts(): void
    {
        $payment = $this->start();
        $raw = $payment->raw_data;
        $hold = $this->park['reservation']->fresh()->expires_at;
        $this->assertSame(12000, $raw['checkout_request']['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame(['card'], $raw['checkout_request']['payment_method_types']);
        $this->assertSame(300, $hold->timestamp - $raw['checkout_request']['expires_at']);
        $this->travel(2)->minutes();
        $this->gateway->shouldReceive('retrieveSession')->once()->with('sk_test_artificialSecret', $payment->provider_session_id)->andReturnUsing(fn () => $this->stripeSession());
        $this->post($this->bookingUrl('stripe.checkout'))->assertRedirect();
        $this->assertSame(1, Payment::where('provider', 'stripe')->count());
        $this->assertEquals($hold, $this->park['reservation']->fresh()->expires_at);
        $this->assertSame($raw['idempotency_key'], $payment->fresh()->raw_data['idempotency_key']);
    }

    public function test_timeout_retry_reuses_identical_persisted_parameters_and_idempotency_key(): void
    {
        $calls = [];
        $this->gateway->shouldReceive('createSession')->twice()->andReturnUsing(function ($secret, $parameters, $key) use (&$calls) {
            $calls[] = [$parameters, $key];
            if (count($calls) === 1) {
                throw new ApiConnectionException('Artificial timeout');
            }

            return $this->stripeSession();
        });
        $this->post($this->bookingUrl('stripe.checkout'))->assertStatus(503)->assertSee('tentativo già avviato verrà recuperato');
        $this->post($this->bookingUrl('stripe.checkout'))->assertRedirect();
        $this->assertSame($calls[0], $calls[1]);
        $this->assertSame(1, Payment::where('provider', 'stripe')->count());
    }

    public function test_open_online_payment_blocks_confirmation_on_arrival(): void
    {
        $this->start();
        $this->post($this->bookingUrl('onsite.confirm'))->assertStatus(409);
        $this->get($this->bookingUrl('payment'))->assertOk()->assertSee('Non effettuare un altro pagamento');
        $this->assertSame('pending', $this->park['reservation']->fresh()->status->value);
        $this->actingAs($this->fixtures['partner'])->post(route('reservations.mark-paid', $this->park['reservation']), [
            '_parking_context' => $this->park['parking']->id,
        ])->assertSessionHas('error');
        $this->get(route('reservations.show', $this->park['reservation']))->assertOk()->assertDontSee('Segna come pagato');
        $this->assertSame('pending', Payment::where('provider', 'stripe')->firstOrFail()->status);
    }

    public function test_repeated_paid_webhooks_confirm_once(): void
    {
        $payment = $this->start();
        $session = $this->stripeSession(['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_artificial']);
        $this->event('checkout.session.completed', $session->toArray())->assertOk();
        $paidAt = $payment->fresh()->paid_at;
        $this->travel(1)->minutes();
        $this->event('checkout.session.completed', $session->toArray())->assertOk();
        $this->assertSame('confirmed', $this->park['reservation']->fresh()->status->value);
        $this->assertEquals($paidAt, $payment->fresh()->paid_at);
        $this->assertNull($this->park['reservation']->fresh()->expires_at);
    }

    public function test_completed_but_unpaid_session_waits_for_actual_payment(): void
    {
        $payment = $this->start();
        $session = $this->stripeSession(['status' => 'complete', 'payment_status' => 'unpaid', 'payment_intent' => 'pi_artificial']);
        $this->event('checkout.session.completed', $session->toArray())->assertOk();
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $this->park['reservation']->fresh()->status->value);
        $session->payment_status = 'paid';
        $this->event('checkout.session.async_payment_succeeded', $session->toArray())->assertOk();
        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_early_webhook_recovers_session_before_checkout_response_is_saved(): void
    {
        $this->gateway->shouldReceive('createSession')->once()->andReturnUsing(function () {
            $session = $this->stripeSession(['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_artificial']);
            $this->event('checkout.session.completed', $session->toArray())->assertOk();

            return $session;
        });
        $this->post($this->bookingUrl('stripe.checkout'))->assertRedirect();
        $payment = Payment::where('provider', 'stripe')->firstOrFail();
        $this->assertSame('cs_test_artificialSession', $payment->provider_session_id);
        $this->assertSame('paid', $payment->status);
        $this->assertSame('confirmed', $this->park['reservation']->fresh()->status->value);
    }

    public function test_signed_event_from_another_management_and_invalid_signature_are_ignored(): void
    {
        $payment = $this->start();
        $session = $this->stripeSession(['status' => 'complete', 'payment_status' => 'paid'])->toArray();
        $this->event('checkout.session.completed', $session, null, 'wrong-secret')->assertStatus(400);
        config(['payments.stripe.webhook_secret' => 'whsec_otherManagement']);
        $this->event('checkout.session.completed', $session, $this->fixtures['parks']['A']['management']->public_key, 'whsec_otherManagement')->assertOk();
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_paid_notification_after_hold_expiry_is_recorded_for_admin_review(): void
    {
        $payment = $this->start();
        $this->travel(37)->minutes();
        $this->event('checkout.session.completed', $this->stripeSession(['status' => 'complete', 'payment_status' => 'paid'])->toArray())->assertOk();
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertTrue($payment->fresh()->raw_data['requires_review']);
        $this->assertSame('cancelled', $this->park['reservation']->fresh()->status->value);
        $this->actingAs($this->fixtures['partner'])->get(route('management.payments.edit'))->assertOk()->assertSee('Pagamenti da verificare')->assertSee($this->park['reservation']->external_id);
        $this->get(route('reservations.show', $this->park['reservation']))->assertOk()->assertSee('Pagamento da verificare')->assertDontSee('Segna come pagato');
    }

    public function test_wrong_amount_is_persisted_and_never_confirms_reservation(): void
    {
        $payment = $this->start();
        $this->event('checkout.session.completed', $this->stripeSession(['status' => 'complete', 'payment_status' => 'paid', 'amount_total' => 100])->toArray())->assertOk();
        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame(100, $payment->fresh()->raw_data['actual_amount_cents']);
        $this->assertTrue($payment->fresh()->raw_data['requires_review']);
        $this->assertSame('pending', $this->park['reservation']->fresh()->status->value);
        $this->post($this->bookingUrl('onsite.confirm'))->assertStatus(409);
    }

    public function test_return_verifies_payment_when_webhook_is_delayed(): void
    {
        $payment = $this->start();
        $this->gateway->shouldReceive('retrieveSession')->once()->andReturnUsing(fn () => $this->stripeSession(['status' => 'complete', 'payment_status' => 'paid']));
        $this->get($this->bookingUrl('stripe.return').'?session_id='.$payment->provider_session_id)->assertRedirect($this->bookingUrl('success'));
        $this->get($this->bookingUrl('stripe.status'))->assertOk()->assertJsonPath('state', 'paid')->assertJsonPath('redirect_url', $this->bookingUrl('success'));
    }

    public function test_return_during_provider_outage_shows_waiting_page_without_a_second_payment(): void
    {
        $payment = $this->start();
        $this->gateway->shouldReceive('retrieveSession')->once()->andThrow(new ApiConnectionException('Artificial timeout'));
        $this->get($this->bookingUrl('stripe.return').'?session_id='.$payment->provider_session_id)->assertOk()->assertSee('Non effettuare un altro pagamento');
        $this->get($this->bookingUrl('stripe.return').'?session_id=cs_test_foreign')->assertNotFound();
    }

    public function test_expiration_job_closes_checkout_and_preserves_paid_records(): void
    {
        $payment = $this->start();
        $this->travel(37)->minutes();
        $this->gateway->shouldReceive('retrieveSession')->once()->andReturnUsing(fn () => $this->stripeSession());
        $this->gateway->shouldReceive('expireSession')->once()->andReturnUsing(fn () => $this->stripeSession(['status' => 'expired']));
        $this->artisan('app:cancel-expired-pending-reservations')->assertSuccessful();
        $this->assertSame('expired', $payment->fresh()->status);
        $this->assertSame('cancelled', $this->park['reservation']->fresh()->status->value);
        $this->event('checkout.session.completed', $this->stripeSession(['status' => 'complete', 'payment_status' => 'paid'])->toArray())->assertOk();
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertTrue($payment->fresh()->raw_data['requires_review']);
    }

    public function test_payment_intent_can_arrive_before_the_session_completed_event(): void
    {
        $payment = $this->start();
        $this->event('payment_intent.succeeded', [
            'id' => 'pi_artificial', 'object' => 'payment_intent', 'status' => 'succeeded',
            'amount_received' => 12000, 'currency' => 'eur', 'livemode' => false,
            'metadata' => ['payment_id' => (string) $payment->id, 'reservation_id' => (string) $payment->reservation_id],
        ])->assertOk();
        $this->assertSame('paid', $payment->fresh()->status);
        $this->event('checkout.session.completed', $this->stripeSession([
            'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_artificial',
        ])->toArray())->assertOk();
        $this->assertSame('pi_artificial', $payment->fresh()->provider_payment_id);
        $this->assertSame('confirmed', $this->park['reservation']->fresh()->status->value);
    }

    public function test_wrong_mode_or_metadata_never_confirms_the_payment(): void
    {
        $payment = $this->start();
        $this->event('checkout.session.completed', $this->stripeSession([
            'status' => 'complete', 'payment_status' => 'paid', 'livemode' => true,
        ])->toArray())->assertOk();
        $this->event('checkout.session.completed', $this->stripeSession([
            'status' => 'complete', 'payment_status' => 'paid', 'metadata' => ['payment_id' => '999999', 'reservation_id' => (string) $payment->reservation_id],
        ])->toArray())->assertOk();
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $this->park['reservation']->fresh()->status->value);
    }

    public function test_another_real_payment_is_recorded_but_requires_review(): void
    {
        $first = $this->start();
        $this->event('checkout.session.completed', $this->stripeSession(['status' => 'complete', 'payment_status' => 'paid'])->toArray())->assertOk();
        $second = $this->park['reservation']->payments()->create([
            'provider' => 'stripe', 'status' => 'pending', 'amount' => 120, 'currency' => 'EUR', 'provider_session_id' => 'cs_test_legacyDuplicate',
        ]);
        $this->event('checkout.session.completed', [
            'id' => $second->provider_session_id, 'object' => 'checkout.session', 'status' => 'complete', 'payment_status' => 'paid',
            'amount_total' => 12000, 'currency' => 'eur',
        ])->assertOk();
        $this->assertSame('paid', $first->fresh()->status);
        $this->assertSame('paid', $second->fresh()->status);
        $this->assertTrue($second->fresh()->raw_data['requires_review']);
        $this->assertSame('confirmed', $this->park['reservation']->fresh()->status->value);
    }

    public function test_on_arrival_and_expired_bookings_cannot_start_stripe(): void
    {
        $this->post($this->bookingUrl('onsite.confirm'))->assertRedirect($this->bookingUrl('success'));
        $this->post($this->bookingUrl('stripe.checkout'))->assertStatus(409);
        $this->park['reservation']->refresh()->update(['status' => 'pending', 'expires_at' => now()->subMinute()]);
        $this->post($this->bookingUrl('stripe.checkout'))->assertStatus(410);
        $this->assertSame(0, Payment::where('provider', 'stripe')->count());
    }

    public function test_manual_price_change_during_checkout_cannot_create_another_charge(): void
    {
        $payment = $this->start();
        $this->park['reservation']->update(['price' => 150]);
        $this->post($this->bookingUrl('stripe.checkout'))->assertStatus(409);
        $this->assertEquals(120, $payment->fresh()->amount);
        $this->assertSame(1, Payment::where('provider', 'stripe')->count());
        $this->event('checkout.session.completed', $this->stripeSession(['status' => 'complete', 'payment_status' => 'paid'])->toArray())->assertOk();
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertTrue($payment->fresh()->raw_data['requires_review']);
        $this->assertSame('pending', $this->park['reservation']->fresh()->status->value);
    }

    public function test_legacy_configuration_is_moved_to_encrypted_settings_without_losing_paypal(): void
    {
        config(['payments' => ['enabled' => true, 'currency' => 'EUR', 'stripe' => [
            'enabled' => false, 'public_key' => 'pk_test_legacyArtificial', 'secret_key' => 'sk_test_legacyArtificial', 'webhook_secret' => 'whsec_legacyArtificial',
        ], 'paypal' => ['client_id' => 'legacy-artificial-paypal']]]);
        $initial = $this->fixtures['parks']['A'];
        $this->actingAs($this->fixtures['owner'])->put(route('management.payments.update'), [
            '_parking_context' => $initial['parking']->id, 'enabled' => '1', 'mode' => 'test', 'public_key' => 'pk_test_legacyArtificial',
            'credentials' => ['secret_key' => '', 'webhook_secret' => ''],
        ])->assertSessionHasNoErrors();
        $management = $initial['management']->fresh();
        $this->assertFalse($management->uses_legacy_payments);
        $this->assertSame('sk_test_legacyArtificial', $management->payment_settings['stripe']['secret_key']);
        $this->assertSame('legacy-artificial-paypal', $management->payment_settings['paypal']['client_id']);
    }
}
