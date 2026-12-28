<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\OrganizationStatus;
use App\Enums\OrganizationType;
use App\Enums\TruckType;
use App\Enums\UserType;
use App\Models\Organization;
use App\Models\User;
use App\Support\StaffRoles;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OfferSelectionModeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(PaymentMethodSeeder::class);
    }

    public function test_admin_selection_is_the_default_and_customer_mode_stays_frozen_after_publish(): void
    {
        [$customer, $provider, $admin] = $this->makeActors();

        $defaultShipmentId = $this->publishShipment($customer);
        $this->assertSame('admin', $this->actingAs($customer, 'sanctum')->getJson("/api/v1/shipments/{$defaultShipmentId}")->json('data.offer_selection_mode'));
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/shipments/{$defaultShipmentId}/quotations/movex", $this->quotationPayload(150))
            ->assertUnprocessable()->assertJsonValidationErrors('shipment');

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/settings/offer-selection', [
            'offer_selection_mode' => 'customer',
        ])->assertOk();

        $shipmentId = $this->publishShipment($customer);
        $this->assertSame('customer', $this->actingAs($customer, 'sanctum')->getJson("/api/v1/shipments/{$shipmentId}")->json('data.offer_selection_mode'));

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/settings/offer-selection', [
            'offer_selection_mode' => 'admin',
        ])->assertOk();

        $this->assertSame('customer', $this->actingAs($customer, 'sanctum')->getJson("/api/v1/shipments/{$shipmentId}")->json('data.offer_selection_mode'));
        $this->assertSame('admin', $this->actingAs($customer, 'sanctum')->getJson("/api/v1/shipments/{$defaultShipmentId}")->json('data.offer_selection_mode'));

        $arabicName = 'النقل السريع';
        Organization::query()->whereKey($provider->organization_id)->update(['name_ar' => $arabicName]);
        $quotation = $this->submitQuotation($provider, $shipmentId, 500);
        $quotationId = $quotation['id'];
        $this->assertArrayNotHasKey('provider', $quotation);
        $this->actingAs($provider, 'sanctum')->getJson("/api/v1/quotations/{$quotationId}")
            ->assertOk()
            ->assertJsonPath('data.reference', $quotation['reference'])
            ->assertJsonMissingPath('data.provider');
        $this->getJson('/api/v1/quotations?search='.urlencode('Fast Haul'))
            ->assertOk()->assertJsonCount(0, 'data');

        $otherProvider = $this->makeProvider('Second Haul', 'second@example.com');
        $otherQuotation = $this->submitQuotation($otherProvider, $shipmentId, 450);
        $operations = User::factory()->create(['user_type' => UserType::Platform]);
        $operations->assignRole('Operations Manager');
        $this->actingAs($operations, 'sanctum')->getJson("/api/v1/quotations/{$quotationId}")
            ->assertOk()
            ->assertJsonPath('data.provider.name', 'Fast Haul')
            ->assertJsonPath('data.provider.name_ar', $arabicName);
        $this->getJson('/api/v1/quotations?search='.urlencode($arabicName))
            ->assertOk()
            ->assertJsonPath('data.0.id', $quotationId)
            ->assertJsonPath('data.0.provider.name_ar', $arabicName);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/quotations/'.$otherQuotation['id'])
            ->assertOk()
            ->assertJsonPath('data.provider.name', 'Second Haul');

        $visible = $this->actingAs($customer, 'sanctum')->getJson("/api/v1/shipments/{$shipmentId}")->assertOk();
        $visible->assertJsonCount(2, 'data.quotations');
        $quotes = collect($visible->json('data.quotations'))->keyBy('id');
        foreach ([$quotation, $otherQuotation] as $submitted) {
            $shown = $quotes->get($submitted['id']);
            $this->assertSame($submitted['reference'], $shown['reference']);
            $this->assertSame((float) $submitted['total_price'], (float) $shown['total_price']);
            $this->assertArrayNotHasKey('provider', $shown);
        }
        $this->getJson("/api/v1/quotations/{$quotationId}")->assertOk()->assertJsonMissingPath('data.provider');
        $this->getJson('/api/v1/quotations?search='.urlencode($arabicName))
            ->assertOk()->assertJsonCount(0, 'data');

        $accepted = $this->actingAs($customer, 'sanctum')
            ->postJson("/api/v1/quotations/{$quotationId}/accept")
            ->assertOk()
            ->assertJsonMissingPath('data.provider')
            ->assertJsonMissingPath('data.quotation.provider');

        $jobId = $accepted->json('data.id');
        $this->getJson("/api/v1/jobs/{$jobId}")->assertOk()
            ->assertJsonMissingPath('data.provider')
            ->assertJsonMissingPath('data.quotation.provider');
        $tripId = $accepted->json('data.trips.0.id');
        $this->assertNotNull($tripId);
        $this->getJson("/api/v1/trips/{$tripId}")->assertOk()
            ->assertJsonMissingPath('data.job.provider')
            ->assertJsonMissingPath('data.job.quotation.provider');

        $this->assertDatabaseHas('payments', [
            'quotation_id' => $quotationId,
            'amount' => 500,
        ]);
    }

    public function test_admin_selection_hides_provider_quotes_and_bills_the_marked_up_price(): void
    {
        [$customer, $provider, $admin] = $this->makeActors();
        Organization::query()->whereKey($provider->organization_id)->update([
            'phone' => '+96891234567',
            'email' => 'haul@example.com',
        ]);

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/settings/offer-selection', [
            'offer_selection_mode' => 'admin',
        ])->assertOk();

        $shipmentId = $this->publishShipment($customer);
        $this->assertSame('admin', $this->actingAs($admin, 'sanctum')->getJson("/api/v1/shipments/{$shipmentId}")->json('data.offer_selection_mode'));

        $quotation = $this->submitQuotation($provider, $shipmentId, 100);
        $second = $this->submitQuotation($this->makeProvider('Other Haul', 'other@example.com'), $shipmentId, 140);

        $customerView = $this->actingAs($customer, 'sanctum')->getJson("/api/v1/shipments/{$shipmentId}")->assertOk();
        $this->assertNull($customerView->json('data.quotations'));
        $this->assertNull($customerView->json('data.platform_offer'));

        $this->actingAs($customer, 'sanctum')->getJson('/api/v1/quotations/'.$quotation['id'])->assertForbidden();
        $this->actingAs($customer, 'sanctum')->postJson('/api/v1/quotations/'.$quotation['id'].'/accept')->assertForbidden();

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/shipments/{$shipmentId}/platform-offers", [
            'quotation_id' => $quotation['id'],
            'customer_price' => 90,
        ])->assertUnprocessable()->assertJsonValidationErrors(['customer_price']);

        $published = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/shipments/{$shipmentId}/platform-offers", [
            'quotation_id' => $quotation['id'],
            'customer_price' => 130,
        ])->assertCreated();

        $offerId = $published->json('data.id');
        $this->assertSame(100.0, (float) $published->json('data.provider_price'));
        $this->assertSame(30.0, (float) $published->json('data.margin_amount'));

        $customerOffer = $this->actingAs($customer, 'sanctum')->getJson("/api/v1/shipments/{$shipmentId}")->assertOk();
        $this->assertSame(130.0, (float) $customerOffer->json('data.platform_offer.customer_price'));
        $this->assertArrayNotHasKey('provider_price', $customerOffer->json('data.platform_offer'));
        $this->assertArrayNotHasKey('provider', $customerOffer->json('data.platform_offer'));

        $accepted = $this->actingAs($customer, 'sanctum')
            ->postJson("/api/v1/platform-offers/{$offerId}/accept")
            ->assertOk();

        $this->assertSame(130.0, (float) $accepted->json('data.total_price'));
        $this->assertNull($accepted->json('data.quotation'));
        $this->assertArrayNotHasKey('provider', $accepted->json('data'));
        $this->assertStringNotContainsString('Fast Haul', json_encode($accepted->json('data')));
        $this->assertStringNotContainsString('+96891234567', json_encode($accepted->json('data')));
        $this->assertStringNotContainsString('haul@example.com', json_encode($accepted->json('data')));

        $customerJob = $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/jobs/'.$accepted->json('data.id'))
            ->assertOk();
        $this->assertArrayNotHasKey('provider', $customerJob->json('data'));
        $this->assertNull($customerJob->json('data.quotation'));
        $customerPayload = json_encode($customerJob->json('data'));
        $this->assertStringNotContainsString('Fast Haul', $customerPayload);
        $this->assertStringNotContainsString('+96891234567', $customerPayload);
        $this->assertStringNotContainsString('haul@example.com', $customerPayload);

        $listed = $this->actingAs($customer, 'sanctum')->getJson('/api/v1/jobs')->assertOk();
        $this->assertArrayNotHasKey('provider', $listed->json('data.0'));
        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/jobs?search='.urlencode('Fast Haul'))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $tripId = $customerJob->json('data.trips.0.id');
        $trip = $this->actingAs($customer, 'sanctum')->getJson("/api/v1/trips/{$tripId}")->assertOk();
        $this->assertArrayNotHasKey('provider', $trip->json('data.job'));

        $providerJob = $this->actingAs($provider, 'sanctum')
            ->getJson('/api/v1/jobs/'.$accepted->json('data.id'))
            ->assertOk();
        $this->assertSame(100.0, (float) $providerJob->json('data.total_price'));
        $this->assertSame('Fast Haul', $providerJob->json('data.provider.name'));
        $this->assertSame('+96891234567', $providerJob->json('data.provider.phone'));
        $providerJob->assertJsonMissingPath('data.quotation.provider');

        $adminJob = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/jobs/'.$accepted->json('data.id'))
            ->assertOk();
        $this->assertSame('Fast Haul', $adminJob->json('data.provider.name'));

        $this->assertDatabaseHas('payments', [
            'quotation_id' => $quotation['id'],
            'amount' => 130,
            'provider_amount' => 100,
            'commission_amount' => 30,
        ]);
        $this->assertDatabaseHas('quotations', [
            'id' => $quotation['id'],
            'status' => 'accepted',
        ]);
        $this->assertDatabaseHas('quotations', [
            'id' => $second['id'],
            'status' => 'rejected',
        ]);
        $this->assertDatabaseHas('platform_offers', [
            'id' => $offerId,
            'status' => 'accepted',
        ]);
    }

    public function test_withdrawing_a_provider_quotation_withdraws_the_platform_offer(): void
    {
        [$customer, $provider, $admin] = $this->makeActors();

        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/settings/offer-selection', [
            'offer_selection_mode' => 'admin',
        ])->assertOk();

        $shipmentId = $this->publishShipment($customer);
        $quotation = $this->submitQuotation($provider, $shipmentId, 80);
        $offerId = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/shipments/{$shipmentId}/platform-offers", [
            'quotation_id' => $quotation['id'],
            'customer_price' => 100,
        ])->assertCreated()->json('data.id');

        $this->actingAs($provider, 'sanctum')->postJson('/api/v1/quotations/'.$quotation['id'].'/withdraw')->assertOk();

        $this->assertDatabaseHas('platform_offers', [
            'id' => $offerId,
            'status' => 'withdrawn',
        ]);
        $this->assertNull($this->actingAs($customer, 'sanctum')->getJson("/api/v1/shipments/{$shipmentId}")->json('data.platform_offer'));
    }

    public function test_customer_can_select_a_movex_fleet_quotation_without_exposing_identity(): void
    {
        [$customer, $provider, $admin] = $this->makeActors();
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/settings/offer-selection', [
            'offer_selection_mode' => 'customer',
        ])->assertOk();
        $shipment = $this->publishShipment($customer);
        $submitted = $this->submitQuotation($provider, $shipment, 200);
        $url = "/api/v1/shipments/{$shipment}/quotations/movex";
        $payload = $this->quotationPayload(150);

        $this->postJson($url, $payload)->assertForbidden();
        $staff = User::factory()->create(['user_type' => UserType::Platform]);
        $staff->assignRole('Operations Staff');
        $this->actingAs($staff, 'sanctum')->postJson($url, $payload)->assertForbidden();

        $quote = $this->actingAs($admin, 'sanctum')->postJson($url, $payload)
            ->assertCreated()->assertJsonPath('data.owned_by_platform', true)->json('data');
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('quotation');
        $this->postJson('/api/v1/quotations/'.$quote['id'].'/withdraw')->assertOk();
        $this->postJson($url, $this->quotationPayload(140))
            ->assertCreated()->assertJsonPath('data.reference', $quote['reference']);

        $this->actingAs($customer, 'sanctum');
        $details = $this->getJson("/api/v1/shipments/{$shipment}")->assertOk()
            ->assertJsonCount(2, 'data.quotations')->assertJsonMissingPath('data.platform_offer')->json('data.quotations');
        $this->assertEqualsCanonicalizing([$quote['id'], $submitted['id']], array_column($details, 'id'));
        $comparison = $this->getJson("/api/v1/quotations?shipment_request_id={$shipment}")
            ->assertOk()->assertJsonCount(2, 'data');
        foreach ($comparison->json('data') as $item) {
            $this->assertArrayNotHasKey('provider', $item);
            $this->assertArrayNotHasKey('owned_by_platform', $item);
        }
        $job = $this->postJson('/api/v1/quotations/'.$quote['id'].'/accept')
            ->assertOk()->assertJsonMissingPath('data.provider')->assertJsonMissingPath('data.quotation.provider')
            ->json('data');
        $this->assertDatabaseHas('transport_jobs', [
            'id' => $job['id'],
            'provider_organization_id' => Organization::platform()->id,
            'total_price' => 140,
        ]);
        $this->assertDatabaseHas('payments', [
            'quotation_id' => $quote['id'],
            'amount' => 140,
            'provider_amount' => 0,
            'commission_amount' => 140,
        ]);
        $this->assertDatabaseMissing('invoices', ['transport_job_id' => $job['id'], 'type' => 'provider']);

        $this->actingAs($admin, 'sanctum');
        $driverId = $this->postJson('/api/v1/drivers', [
            'name' => 'MoveX Driver', 'phone' => '99331130',
        ])->assertCreated()->json('data.driver.id');
        $truckId = $this->postJson('/api/v1/trucks', [
            'plate_number' => 'MX 4427', 'type' => TruckType::Flatbed->value, 'capacity_tons' => 30,
        ])->assertCreated()->json('data.id');
        $tripId = $job['trips'][0]['id'];
        $this->postJson("/api/v1/trips/{$tripId}/assign", [
            'driver_id' => $driverId, 'truck_id' => $truckId, 'departure_time' => '10:00', 'driver_pay_amount' => 12,
        ])->assertOk();
    }

    public function test_movex_quotation_cannot_be_withdrawn_after_checkout_starts(): void
    {
        [$customer, , $admin] = $this->makeActors();
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/settings/offer-selection', [
            'offer_selection_mode' => 'customer',
        ])->assertOk();
        $shipment = $this->publishShipment($customer);
        $quoteId = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/shipments/{$shipment}/quotations/movex", $this->quotationPayload(150))
            ->assertCreated()->json('data.id');
        $this->actingAs($customer, 'sanctum')->postJson("/api/v1/quotations/{$quoteId}/accept", [
            'payment_method' => 'bank_transfer',
        ])->assertOk();

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/quotations/{$quoteId}/withdraw")
            ->assertUnprocessable()->assertJsonValidationErrors('quotation');
        $this->assertDatabaseHas('quotations', ['id' => $quoteId, 'status' => 'submitted']);
    }

    public function test_deferred_movex_quotation_allocates_trip_invoices_to_the_platform(): void
    {
        [$customer, , $admin] = $this->makeActors();
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/settings/offer-selection', [
            'offer_selection_mode' => 'customer',
        ])->assertOk();
        $shipment = $this->publishShipment($customer, [
            'billing_trigger' => 'on_delivery', 'due_days' => 30, 'billing_unit' => 'trip',
        ]);
        $quoteId = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/shipments/{$shipment}/quotations/movex", [
            ...$this->quotationPayload(150), 'trip_count' => 2, 'quantity_per_trip' => 10,
        ])->assertCreated()->json('data.id');
        $job = $this->actingAs($customer, 'sanctum')->postJson("/api/v1/quotations/{$quoteId}/accept")
            ->assertOk()->assertJsonCount(2, 'data.trips')->json('data');

        $this->assertDatabaseMissing('payments', ['quotation_id' => $quoteId]);
        $this->assertDatabaseMissing('invoices', ['transport_job_id' => $job['id'], 'type' => 'provider']);
        foreach ($job['trips'] as $trip) {
            $this->assertDatabaseHas('invoices', [
                'trip_id' => $trip['id'], 'type' => 'customer', 'amount' => 75,
            ]);
            $this->assertDatabaseHas('invoices', [
                'trip_id' => $trip['id'], 'type' => 'commission', 'amount' => 75,
                'organization_id' => Organization::platform()->id,
            ]);
        }
    }

    /**
     * @return array{0: User, 1: User, 2: User}
     */
    private function makeActors(): array
    {
        $customerOrg = Organization::query()->create([
            'type' => OrganizationType::Customer,
            'account_type' => AccountType::Company,
            'name' => 'Acme Trading',
            'status' => OrganizationStatus::Active,
        ]);
        $customer = User::factory()->create([
            'user_type' => UserType::Customer,
            'organization_id' => $customerOrg->id,
        ]);
        $customer->assignRole('Company Admin');

        $provider = $this->makeProvider();
        $admin = User::factory()->create(['user_type' => UserType::Platform]);
        $admin->assignRole(StaffRoles::SUPER_ADMIN);

        return [$customer, $provider, $admin];
    }

    private function makeProvider(string $name = 'Fast Haul', string $email = 'provider@example.com'): User
    {
        $providerOrg = Organization::query()->create([
            'type' => OrganizationType::Provider,
            'account_type' => AccountType::Company,
            'name' => $name,
            'status' => OrganizationStatus::Active,
        ]);
        $provider = User::factory()->create([
            'user_type' => UserType::Provider,
            'organization_id' => $providerOrg->id,
            'email' => $email,
        ]);
        $provider->assignRole('Provider Admin');

        return $provider;
    }

    private function publishShipment(User $customer, array $overrides = []): int
    {
        return $this->actingAs($customer, 'sanctum')->postJson('/api/v1/shipments', [
            'cargo_type' => 'Cement',
            'truck_type' => 'flatbed',
            'weight_tons' => 20,
            'quantity' => 20,
            'pickup_address' => 'Sohar Port',
            'pickup_city' => 'Sohar',
            'delivery_address' => 'Nizwa',
            'delivery_city' => 'Nizwa',
            'required_date' => now()->addDay()->toDateString(),
            'publish' => true,
            ...$overrides,
        ])->assertCreated()->json('data.id');
    }

    /**
     * @return array<string, mixed>
     */
    private function submitQuotation(User $provider, int $shipmentId, float $price): array
    {
        return $this->actingAs($provider, 'sanctum')->postJson(
            "/api/v1/shipments/{$shipmentId}/quotations",
            $this->quotationPayload($price),
        )->assertCreated()->json('data');
    }

    private function quotationPayload(float $price): array
    {
        return [
            'total_price' => $price,
            'truck_count' => 1,
            'truck_type' => TruckType::Flatbed->value,
            'truck_capacity_tons' => 30,
            'trip_count' => 1,
            'quantity_per_trip' => 20,
            'duration_days' => 2,
            'transport_start_date' => now()->addDay()->toDateString(),
        ];
    }
}
