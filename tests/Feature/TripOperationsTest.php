<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\DriverStatus;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\OrganizationStatus;
use App\Enums\OrganizationType;
use App\Enums\TruckType;
use App\Enums\UserType;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Trip;
use App\Models\User;
use App\Services\DriverProvisioningService;
use App\Support\StaffRoles;
use Database\Seeders\PaymentMethodSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TripOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(PaymentMethodSeeder::class);
    }

    public function test_platform_can_record_trailer_delivery_note_and_operations_notes(): void
    {
        [$customer, $admin] = $this->makeActors();
        $tripId = $this->acceptedPlatformTrip($customer, $admin);

        $saved = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/trips/{$tripId}/operations", [
            'trailer_plate' => '4491 DK',
            'delivery_note_number' => '20',
            'operations_notes' => 'Waiting for invoice',
        ])->assertOk();

        $saved->assertJsonPath('data.trailer_plate', '4491 DK')
            ->assertJsonPath('data.delivery_note_number', '20')
            ->assertJsonPath('data.operations_notes', 'Waiting for invoice');

        $this->assertDatabaseHas('trips', [
            'id' => $tripId,
            'trailer_plate' => '4491 DK',
            'delivery_note_number' => '20',
            'operations_notes' => 'Waiting for invoice',
        ]);

        $customerView = $this->actingAs($customer, 'sanctum')->getJson("/api/v1/trips/{$tripId}")->assertOk();
        $customerView->assertJsonPath('data.trailer_plate', '4491 DK')
            ->assertJsonPath('data.delivery_note_number', '20');
        $this->assertArrayNotHasKey('operations_notes', $customerView->json('data'));

        $this->actingAs($customer, 'sanctum')->postJson("/api/v1/trips/{$tripId}/operations", [
            'trailer_plate' => '9999 XX',
        ])->assertForbidden();

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/trips/{$tripId}/operations", [
            'trailer_plate' => null,
            'delivery_note_number' => null,
            'operations_notes' => null,
        ])->assertOk()
            ->assertJsonPath('data.trailer_plate', null)
            ->assertJsonPath('data.delivery_note_number', null)
            ->assertJsonPath('data.operations_notes', null);
    }

    public function test_pallet_trip_assignment_uses_weight_instead_of_pallet_count(): void
    {
        [$customer, $admin] = $this->makeActors();
        $lightTrip = $this->acceptedPlatformTrip($customer, $admin, 2, 100, 'pallets');
        $heavyTrip = $this->acceptedPlatformTrip($customer, $admin, 26, 10, 'pallets');

        $driverId = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/drivers', [
            'name' => 'Dispatch Driver',
            'phone' => '99331121',
        ])->assertCreated()->json('data.driver.id');
        $truckId = $this->postJson('/api/v1/trucks', [
            'plate_number' => 'MX 4410',
            'type' => TruckType::Flatbed->value,
            'capacity_tons' => 30,
            'trip_load_limit_tons' => 25,
        ])->assertCreated()->json('data.id');
        $assignment = [
            'truck_id' => $truckId,
            'driver_id' => $driverId,
            'departure_time' => '10:00',
            'driver_pay_amount' => 12,
        ];

        $this->postJson("/api/v1/trips/{$heavyTrip}/assign", $assignment)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('truck_id');

        $response = $this->postJson("/api/v1/trips/{$lightTrip}/assign", $assignment)
            ->assertOk()
            ->assertJsonPath('data.quantity_unit', 'pallets');

        $this->assertSame(100.0, (float) $response->json('data.planned_quantity'));
        $this->assertSame(2.0, (float) $response->json('data.planned_weight_tons'));
    }

    public function test_platform_admin_can_advance_trip_status_on_behalf_of_the_driver(): void
    {
        [$customer, $admin] = $this->makeActors();
        $tripId = $this->acceptedPlatformTrip($customer, $admin);

        $driverId = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/drivers', [
            'name' => 'Afzal',
            'phone' => '99331121',
        ])->assertCreated()->json('data.driver.id');
        $truckId = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/trucks', [
            'plate_number' => 'MX 4410',
            'type' => TruckType::Flatbed->value,
            'capacity_tons' => 30,
        ])->assertCreated()->json('data.id');

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/trips/{$tripId}/assign", [
            'truck_id' => $truckId,
            'driver_id' => $driverId,
            'departure_time' => '10:00',
            'driver_pay_amount' => 12,
        ])->assertOk();

        $viewer = User::factory()->create(['user_type' => UserType::Platform]);
        $viewer->assignRole('Operations Staff');

        $this->actingAs($viewer, 'sanctum')->postJson("/api/v1/trips/{$tripId}/status", [
            'status' => 'arrived_at_pickup',
        ])->assertForbidden();

        $this->actingAs($customer, 'sanctum')->postJson("/api/v1/trips/{$tripId}/status", [
            'status' => 'arrived_at_pickup',
        ])->assertForbidden();

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/trips/{$tripId}/status", [
            'status' => 'in_transit',
        ])->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/trips/{$tripId}/status", [
            'status' => 'arrived_at_pickup',
        ])->assertOk()->assertJsonPath('data.status', 'arrived_at_pickup');

        $this->assertNotNull(Trip::query()->whereKey($tripId)->value('arrived_pickup_at'));
    }

    public function test_assignment_uses_the_trip_load_limit_instead_of_full_capacity(): void
    {
        [$customer, $admin] = $this->makeActors();
        $tripId = $this->acceptedPlatformTrip($customer, $admin);
        Trip::query()->whereKey($tripId)->update(['planned_quantity' => 30]);

        $driverId = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/drivers', [
            'name' => 'Afzal',
            'phone' => '99331131',
        ])->assertCreated()->json('data.driver.id');
        $truckId = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/trucks', [
            'plate_number' => 'MX 4425',
            'type' => TruckType::Flatbed->value,
            'capacity_tons' => 40,
        ])->assertCreated()->json('data.id');

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/trips/{$tripId}/assign", [
            'truck_id' => $truckId,
            'driver_id' => $driverId,
            'departure_time' => '10:00',
            'driver_pay_amount' => 12,
        ])->assertUnprocessable()->assertJsonValidationErrors('truck_id');

        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/trucks/{$truckId}", [
            'plate_number' => 'MX 4425',
            'type' => TruckType::Flatbed->value,
            'capacity_tons' => 40,
            'trip_load_limit_tons' => 30,
        ])->assertOk()->assertJsonPath('data.trip_load_limit_tons', '30.00');

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/trips/{$tripId}/assign", [
            'truck_id' => $truckId,
            'driver_id' => $driverId,
            'departure_time' => '10:00',
            'driver_pay_amount' => 12,
        ])->assertOk();
    }

    public function test_platform_driver_registration_must_be_approved_before_assignment(): void
    {
        [$customer, $admin] = $this->makeActors();
        $tripId = $this->acceptedPlatformTrip($customer, $admin);
        app(DriverProvisioningService::class)->registerForReview('New driver', '+96899331132', 'Password123!', 'en');
        $driver = User::query()->where('phone', '+96899331132')->sole();
        $driver->driverProfile->update(['status' => DriverStatus::Available]);
        $truckId = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/trucks', [
            'plate_number' => 'MX 4426',
            'type' => TruckType::Flatbed->value,
            'capacity_tons' => 40,
        ])->assertCreated()->json('data.id');

        $assignment = [
            'truck_id' => $truckId,
            'driver_id' => $driver->id,
            'departure_time' => '10:00',
            'driver_pay_amount' => 12,
        ];
        $this->postJson("/api/v1/trips/{$tripId}/assign", $assignment)
            ->assertUnprocessable()->assertJsonValidationErrors('driver_id');
        $this->patchJson('/api/v1/drivers/'.$driver->id.'/registration', ['decision' => 'approved'])->assertOk();
        $this->postJson("/api/v1/trips/{$tripId}/assign", $assignment)->assertOk();
    }

    public function test_cancelled_trip_rejects_operation_log_edits(): void
    {
        [$customer, $admin] = $this->makeActors();
        $tripId = $this->acceptedPlatformTrip($customer, $admin);
        Trip::query()->whereKey($tripId)->update(['status' => 'cancelled']);

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/trips/{$tripId}/operations", [
            'operations_notes' => 'Too late',
        ])->assertForbidden();
    }

    public function test_civil_id_is_stored_once_on_the_driver_and_rejected_when_duplicated(): void
    {
        $admin = User::factory()->create(['user_type' => UserType::Platform]);
        $admin->assignRole(StaffRoles::SUPER_ADMIN);

        $first = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/drivers', [
            'name' => 'Afzal',
            'phone' => '99331101',
            'civil_id' => '88940386',
        ])->assertCreated();

        $driverId = $first->json('data.driver.id');
        $this->assertSame('88940386', $first->json('data.driver.driver_profile.civil_id'));

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/drivers', [
            'name' => 'Amjad',
            'phone' => '99331102',
            'civil_id' => '88940386',
        ])->assertUnprocessable()->assertJsonValidationErrors('civil_id');

        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/drivers/{$driverId}", [
            'name' => 'Afzal',
            'phone' => '99331101',
            'civil_id' => '88940386',
        ])->assertOk()->assertJsonPath('data.driver_profile.civil_id', '88940386');

        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/drivers/{$driverId}", [
            'name' => 'Afzal',
            'phone' => '99331101',
            'civil_id' => '12',
        ])->assertUnprocessable()->assertJsonValidationErrors('civil_id');
    }

    public function test_platform_trip_list_includes_the_customer_invoice_summary(): void
    {
        [$customer, $admin] = $this->makeActors();
        $tripId = $this->acceptedPlatformTrip($customer, $admin);
        $trip = Trip::query()->with('transportJob')->findOrFail($tripId);
        $dueAt = now()->addDays(20)->startOfDay();

        Invoice::query()->create([
            'reference' => 'INV-TRIP-CUST',
            'organization_id' => $trip->transportJob->customer_organization_id,
            'transport_job_id' => $trip->transport_job_id,
            'trip_id' => $trip->id,
            'type' => InvoiceType::Customer,
            'amount' => 150,
            'currency' => 'OMR',
            'status' => InvoiceStatus::Issued,
            'issued_at' => now(),
            'due_at' => $dueAt,
        ]);
        Invoice::query()->create([
            'reference' => 'INV-TRIP-PROV',
            'organization_id' => $trip->transportJob->provider_organization_id,
            'transport_job_id' => $trip->transport_job_id,
            'trip_id' => $trip->id,
            'type' => InvoiceType::Provider,
            'amount' => 120,
            'currency' => 'OMR',
            'status' => InvoiceStatus::Paid,
            'issued_at' => now(),
        ]);

        $listed = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/trips')->assertOk();
        $row = collect($listed->json('data'))->firstWhere('id', $tripId);
        $this->assertNotNull($row);
        $this->assertSame('issued', $row['customer_invoice']['status']);
        $this->assertSame($dueAt->toJSON(), $row['customer_invoice']['due_at']);
        $this->assertNull($row['customer_invoice']['paid_at']);

        $hidden = $this->actingAs($customer, 'sanctum')->getJson('/api/v1/trips')->assertOk();
        $customerRow = collect($hidden->json('data'))->firstWhere('id', $tripId);
        $this->assertNotNull($customerRow);
        $this->assertArrayNotHasKey('customer_invoice', $customerRow);
    }

    /**
     * @return array{0: User, 1: User}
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

        $admin = User::factory()->create(['user_type' => UserType::Platform]);
        $admin->assignRole(StaffRoles::SUPER_ADMIN);

        return [$customer, $admin];
    }

    private function acceptedPlatformTrip(User $customer, User $admin, float $weight = 20, float $quantity = 20, string $unit = 'tons'): int
    {
        $this->actingAs($admin, 'sanctum')->putJson('/api/v1/settings/offer-selection', [
            'offer_selection_mode' => 'admin',
        ])->assertOk();

        $shipmentId = $this->actingAs($customer, 'sanctum')->postJson('/api/v1/shipments', [
            'cargo_type' => 'Cement',
            'truck_type' => 'flatbed',
            'weight_tons' => $weight,
            'quantity' => $quantity,
            'quantity_unit' => $unit,
            'pickup_address' => 'Sohar Port',
            'pickup_city' => 'Sohar',
            'delivery_address' => 'Nizwa',
            'delivery_city' => 'Nizwa',
            'required_date' => now()->addDay()->toDateString(),
            'publish' => true,
        ])->assertCreated()->json('data.id');

        $offerId = $this->actingAs($admin, 'sanctum')->postJson("/api/v1/shipments/{$shipmentId}/platform-offers", [
            'total_price' => 150,
            'truck_count' => 1,
            'truck_type' => TruckType::Flatbed->value,
            'truck_capacity_tons' => 30,
            'trip_count' => 1,
            'quantity_per_trip' => $quantity,
            'duration_days' => 1,
            'transport_start_date' => now()->addDay()->toDateString(),
        ])->assertCreated()->json('data.id');

        $jobId = $this->actingAs($customer, 'sanctum')
            ->postJson("/api/v1/platform-offers/{$offerId}/accept")
            ->assertOk()
            ->json('data.id');

        return (int) Trip::query()->where('transport_job_id', $jobId)->value('id');
    }
}
