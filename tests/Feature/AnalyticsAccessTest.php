<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\ManagementFixtures;
use Tests\TestCase;

class AnalyticsAccessTest extends TestCase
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

    private function assertAnalyticsHidden(): void
    {
        $this->get(route('dashboard'))->assertOk()
            ->assertDontSee('href="'.route('analytics').'"', false)
            ->assertDontSee('<div class="pm-sidebar-section">Report</div>', false);
        $this->get(route('analytics'))->assertForbidden();
        $this->get(route('analytics', ['month' => now()->subMonth()->format('Y-m')]))->assertForbidden();
        $this->head(route('analytics'))->assertForbidden();
        $this->getJson(route('analytics', ['month' => now()->format('Y-m'), 'role' => 'admin']))->assertForbidden();
    }

    public function test_operator_cannot_see_analytics_or_access_it_directly_and_keeps_operational_pages(): void
    {
        $this->actingAs($this->fixtures['staff']);
        $this->assertAnalyticsHidden();
        foreach (['reservations.index', 'calendar', 'alerts'] as $route) {
            $this->get(route($route))->assertOk();
        }
    }

    public function test_admin_keeps_the_menu_and_analytics_for_only_the_current_parking(): void
    {
        $this->actingAs($this->fixtures['partner']);
        $this->get(route('dashboard'))->assertOk()->assertSee('href="'.route('analytics').'"', false);
        $this->get(route('analytics', ['month' => now()->format('Y-m')]))->assertOk()
            ->assertViewHas('totals', fn ($totals) => $totals['count'] === 1 && (float) $totals['revenue'] === 30.0)
            ->assertSeeText('Sito B (test)')->assertDontSeeText('Sito A (test)');
    }

    public function test_global_admin_role_does_not_override_operator_membership(): void
    {
        $operator = $this->fixtures['staff'];
        $operator->forceFill(['role' => 'admin'])->save();
        $this->actingAs($operator);
        $this->assertAnalyticsHidden();
    }

    public function test_global_staff_role_does_not_remove_admin_access_in_the_current_management(): void
    {
        $admin = $this->fixtures['partner'];
        $admin->forceFill(['role' => 'staff'])->save();
        $this->actingAs($admin);
        $this->get(route('dashboard'))->assertOk()->assertSee('href="'.route('analytics').'"', false);
        $this->get(route('analytics'))->assertOk();
    }

    public function test_switching_management_rechecks_the_role_for_both_the_menu_and_direct_access(): void
    {
        $parkA = $this->fixtures['parks']['A'];
        $parkB = $this->fixtures['parks']['B'];
        $parkB['management']->users()->updateExistingPivot($this->fixtures['owner']->id, ['role' => 'staff']);
        $this->actingAs($this->fixtures['owner'])->withSession(['active_parking_id' => $parkA['parking']->id]);
        $this->get(route('analytics'))->assertOk();
        $this->get(route('dashboard'))->assertOk()->assertSee('href="'.route('analytics').'"', false);
        $this->post(route('parking.switch'), ['parking_id' => $parkB['parking']->id])->assertRedirect(route('dashboard'));
        $this->assertAnalyticsHidden();
        $this->post(route('parking.switch'), ['parking_id' => $parkA['parking']->id])->assertRedirect(route('dashboard'));
        $this->get(route('analytics'))->assertOk();
        $this->get(route('dashboard'))->assertOk()->assertSee('href="'.route('analytics').'"', false);
    }

    public function test_demotion_applies_to_an_existing_session_on_the_next_request(): void
    {
        $admin = $this->fixtures['partner'];
        $this->actingAs($admin)->get(route('analytics'))->assertOk();
        $this->fixtures['parks']['B']['management']->users()->updateExistingPivot($admin->id, ['role' => 'staff']);
        $this->assertAnalyticsHidden();
    }

    public function test_admin_without_membership_cannot_access_analytics(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('analytics'))->assertForbidden();
    }

    public function test_guests_are_required_to_log_in(): void
    {
        $this->get(route('analytics'))->assertRedirect(route('login'));
        $this->getJson(route('analytics'))->assertUnauthorized();
    }
}
