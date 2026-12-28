<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\OrganizationStatus;
use App\Enums\OrganizationType;
use App\Enums\UserType;
use App\Models\Organization;
use App\Models\TruckType;
use App\Models\User;
use App\Support\StaffRoles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TruckTypeManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_catalog_exposes_active_platform_truck_types(): void
    {
        $codes = collect($this->getJson('/api/v1/catalog')->assertOk()->json('data.truck_types'))->pluck('code')->all();

        $this->assertContains('flatbed', $codes);
        $this->assertContains('box', $codes);
        $this->assertContains('reefer', $codes);
    }

    public function test_admin_can_add_update_and_disable_a_platform_truck_type(): void
    {
        $admin = $this->makeAdmin();

        $created = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/truck-types', [
                'code' => 'heavy_haul',
                'name' => 'Heavy haul',
                'name_ar' => 'نقل ثقيل',
                'is_active' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'heavy_haul')
            ->assertJsonPath('data.is_platform', true)
            ->assertJsonPath('data.can_manage', true);

        $id = $created->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/v1/truck-types/'.$id, ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $catalogCodes = collect($this->getJson('/api/v1/catalog')->assertOk()->json('data.truck_types'))->pluck('code')->all();
        $this->assertNotContains('heavy_haul', $catalogCodes);
        $this->assertContains('flatbed', $catalogCodes);
    }

    public function test_system_truck_types_cannot_be_deleted(): void
    {
        $admin = $this->makeAdmin();
        $flatbed = TruckType::query()->where('code', 'flatbed')->firstOrFail();

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/api/v1/truck-types/'.$flatbed->id)
            ->assertStatus(422);
    }

    public function test_admin_can_publish_replace_and_remove_a_truck_type_photo(): void
    {
        Storage::fake('public');
        $admin = $this->makeAdmin();
        $created = $this->actingAs($admin, 'sanctum')->post('/api/v1/truck-types', [
            'code' => 'heavy_haul',
            'name' => 'Heavy haul',
            'name_ar' => 'Heavy haul',
            'photo' => UploadedFile::fake()->image('truck.png', 2500, 2000),
        ], ['Accept' => 'application/json'])->assertCreated();

        $type = TruckType::findOrFail($created->json('data.id'));
        $originalPath = $type->image_path;
        Storage::disk('public')->assertExists($originalPath);
        $this->get($created->json('data.image_url'))->assertOk()->assertHeader('Content-Type', 'image/png');

        $updated = $this->post('/api/v1/truck-types/'.$type->id, [
            '_method' => 'PATCH',
            'photo' => UploadedFile::fake()->image('truck.jpeg', 2500, 2000),
        ], ['Accept' => 'application/json'])->assertOk();
        $imageUrl = $updated->json('data.image_url');
        $this->assertNotSame($created->json('data.image_url'), $imageUrl);
        Storage::disk('public')->assertMissing($originalPath);
        $newPath = $type->fresh()->image_path;
        Storage::disk('public')->assertExists($newPath);
        $this->get($imageUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $customer = User::factory()->create(['user_type' => UserType::Customer]);
        foreach ([$customer, $this->makeProvider()] as $viewer) {
            $catalog = $this->actingAs($viewer, 'sanctum')->getJson('/api/v1/catalog')->assertOk();
            $this->assertSame($imageUrl, collect($catalog->json('data.truck_types'))->firstWhere('id', $type->id)['image_url']);
            $this->patchJson('/api/v1/truck-types/'.$type->id, ['remove_photo' => true])->assertForbidden();
        }

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/v1/truck-types/'.$type->id, ['remove_photo' => true])
            ->assertOk()
            ->assertJsonPath('data.image_url', null);
        Storage::disk('public')->assertMissing($newPath);
    }

    public function test_truck_type_photo_validation_and_provider_permissions(): void
    {
        Storage::fake('public');
        $type = TruckType::query()->where('code', 'flatbed')->firstOrFail();
        $url = '/api/v1/truck-types/'.$type->id;
        $this->actingAs($this->makeAdmin(), 'sanctum');

        foreach ([
            UploadedFile::fake()->image('oversized.png', 2501, 2000),
            UploadedFile::fake()->image('truck.gif'),
            UploadedFile::fake()->createWithContent('invalid.jpg', 'not an image'),
        ] as $photo) {
            $this->post($url, ['_method' => 'PATCH', 'photo' => $photo], ['Accept' => 'application/json'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('photo');
        }

        $provider = $this->makeProvider();
        $this->actingAs($provider, 'sanctum');
        $ownType = TruckType::query()->create([
            'organization_id' => $provider->organization_id,
            'code' => 'test_company_type',
            'name' => 'Company type',
            'name_ar' => 'Company type',
        ]);
        $this->post('/api/v1/truck-types/'.$ownType->id, [
            '_method' => 'PATCH',
            'photo' => UploadedFile::fake()->image('truck.png'),
        ], ['Accept' => 'application/json'])->assertForbidden();
        $this->patchJson('/api/v1/truck-types/'.$ownType->id, ['remove_photo' => true])->assertForbidden();

        $staff = User::factory()->create(['user_type' => UserType::Platform]);
        $staff->assignRole('Operations Manager');
        $this->actingAs($staff, 'sanctum')->post($url, [
            '_method' => 'PATCH',
            'photo' => UploadedFile::fake()->image('truck.png'),
        ], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_photo_upload_errors_explain_the_server_file_limit(): void
    {
        $this->actingAs($this->makeAdmin(), 'sanctum')->post('/api/v1/truck-types', [
            'code' => 'heavy_haul',
            'name' => 'Heavy haul',
            'name_ar' => 'Heavy haul',
            'photo' => new UploadedFile('', 'truck.png', 'image/png', UPLOAD_ERR_INI_SIZE, true),
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.photo.0', __('truck_types.photo_upload_size', [], 'en'));

        $type = TruckType::query()->where('code', 'flatbed')->firstOrFail();
        $this->post('/api/v1/truck-types/'.$type->id, [
            '_method' => 'PATCH',
            'photo' => new UploadedFile('', 'truck.png', 'image/png', UPLOAD_ERR_INI_SIZE, true),
        ], ['Accept' => 'application/json', 'Accept-Language' => 'ar'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.photo.0', __('truck_types.photo_upload_size', [], 'ar'));
    }

    public function test_provider_can_add_a_company_truck_type_and_see_it_in_catalog(): void
    {
        $provider = $this->makeProvider();

        $this->actingAs($provider, 'sanctum')
            ->postJson('/api/v1/truck-types', [
                'code' => 'sideloader',
                'name' => 'Sideloader',
                'name_ar' => 'سايد لودر',
            ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'sideloader')
            ->assertJsonPath('data.is_platform', false)
            ->assertJsonPath('data.organization_id', $provider->organization_id);

        $providerCodes = collect($this->actingAs($provider, 'sanctum')->getJson('/api/v1/catalog')->json('data.truck_types'))->pluck('code')->all();
        $this->assertContains('sideloader', $providerCodes);
        $this->assertContains('flatbed', $providerCodes);

        $this->app['auth']->forgetGuards();
        $guestCodes = collect($this->getJson('/api/v1/catalog')->json('data.truck_types'))->pluck('code')->all();
        $this->assertNotContains('sideloader', $guestCodes);
    }

    public function test_provider_cannot_update_platform_truck_types(): void
    {
        $provider = $this->makeProvider();
        $flatbed = TruckType::query()->where('code', 'flatbed')->firstOrFail();

        $this->actingAs($provider, 'sanctum')
            ->patchJson('/api/v1/truck-types/'.$flatbed->id, ['name' => 'Hacked'])
            ->assertForbidden();
    }

    public function test_provider_can_quote_with_a_company_truck_type(): void
    {
        $provider = $this->makeProvider();
        $this->actingAs($provider, 'sanctum')
            ->postJson('/api/v1/truck-types', [
                'code' => 'sideloader',
                'name' => 'Sideloader',
                'name_ar' => 'سايد لودر',
            ])
            ->assertCreated();

        $this->actingAs($provider, 'sanctum')
            ->postJson('/api/v1/trucks', [
                'plate_number' => 'H 9001',
                'type' => 'sideloader',
                'capacity_tons' => 40,
            ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'sideloader');
    }

    public function test_provider_cannot_use_another_company_truck_type(): void
    {
        $owner = $this->makeProvider('Alpha Haul');
        $other = $this->makeProvider('Beta Haul', 'beta.provider@example.com');

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/truck-types', [
                'code' => 'alpha_only',
                'name' => 'Alpha only',
                'name_ar' => 'خاص ألفا',
            ])
            ->assertCreated();

        $this->actingAs($other, 'sanctum')
            ->postJson('/api/v1/trucks', [
                'plate_number' => 'H 9002',
                'type' => 'alpha_only',
                'capacity_tons' => 20,
            ])
            ->assertStatus(422);
    }

    private function makeAdmin(): User
    {
        $admin = User::factory()->create(['user_type' => UserType::Platform]);
        $admin->assignRole(StaffRoles::SUPER_ADMIN);

        return $admin;
    }

    private function makeProvider(string $name = 'Fast Haul', string $email = 'provider@example.com'): User
    {
        $organization = Organization::query()->create([
            'type' => OrganizationType::Provider,
            'account_type' => AccountType::Company,
            'name' => $name,
            'status' => OrganizationStatus::Active,
        ]);
        $provider = User::factory()->create([
            'email' => $email,
            'user_type' => UserType::Provider,
            'organization_id' => $organization->id,
        ]);
        $provider->assignRole('Provider Admin');

        return $provider;
    }
}
