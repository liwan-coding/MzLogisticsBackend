<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\OrganizationStatus;
use App\Enums\OrganizationType;
use App\Enums\UserType;
use App\Models\Organization;
use App\Models\User;
use App\Support\StaffRoles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DriverRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '99228801';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        config([
            'mz.driver_registration.test_code' => '',
            'mz.whatsapp.driver_invite_enabled' => true,
            'mz.whatsapp.api_url' => 'https://whatsapp.test/messages',
            'mz.whatsapp.api_token' => 'test-token',
        ]);
    }

    public function test_whatsapp_verification_creates_a_pending_driver_for_movex_only(): void
    {
        Http::fake(['https://whatsapp.test/messages' => Http::response()]);
        User::factory()->create(['phone' => '+968'.self::PHONE, 'user_type' => UserType::Customer]);
        $code = $this->requestCode();
        $this->assertDatabaseMissing('users', ['phone' => '+968'.self::PHONE, 'user_type' => 'driver']);
        $this->verify($code)->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonMissingPath('data.token');
        $this->verify($code)->assertUnprocessable()->assertJsonValidationErrors('code');

        $driver = User::query()->where('user_type', UserType::Driver)->where('phone', '+968'.self::PHONE)->sole();
        $platformId = Organization::platform()->id;
        $this->assertSame($platformId, $driver->organization_id);
        $this->assertSame($platformId, $driver->driverProfile->organization_id);
        $this->assertFalse($driver->is_active);
        $this->login()->assertUnprocessable()->assertJsonValidationErrors('registration_pending');

        $provider = $this->provider();
        $review = '/api/v1/drivers/'.$driver->id.'/registration';
        $this->actingAs($provider, 'sanctum')->patchJson($review, ['decision' => 'approved'])->assertForbidden();
        $this->getJson('/api/v1/drivers')->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($this->admin(), 'sanctum');
        $this->getJson('/api/v1/drivers?owner=platform&registration_status=pending')
            ->assertOk()->assertJsonPath('data.0.id', $driver->id);
        $this->getJson('/api/v1/drivers?owner=platform&exclude_unapproved=1')
            ->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson($review, ['decision' => 'approved'])->assertOk()
            ->assertJsonPath('data.driver_profile.registration_status', 'approved')
            ->assertJsonPath('data.driver_profile.status', 'available');
        $this->patchJson($review, ['decision' => 'rejected'])->assertUnprocessable();
        $this->login()->assertOk()->assertJsonPath('data.user.id', $driver->id);
    }

    public function test_rejected_driver_is_inactive_and_receives_the_review_result(): void
    {
        Http::fake(['https://whatsapp.test/messages' => Http::response()]);
        $this->verify($this->requestCode())->assertCreated();
        $driver = User::query()->where('phone', '+968'.self::PHONE)->sole();

        $this->actingAs($this->admin(), 'sanctum')
            ->patchJson('/api/v1/drivers/'.$driver->id.'/registration', ['decision' => 'rejected'])
            ->assertOk()->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.driver_profile.registration_status', 'rejected');
        $this->login()->assertUnprocessable()->assertJsonValidationErrors('registration_rejected');
    }

    public function test_delivery_failure_leaves_no_account_and_can_be_retried(): void
    {
        Http::fake(['https://whatsapp.test/messages' => Http::sequence()->pushStatus(503)->pushStatus(200)]);
        $this->postJson('/api/v1/auth/register/driver/code', ['phone' => self::PHONE])
            ->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->verify('123456')->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertDatabaseMissing('users', ['phone' => '+968'.self::PHONE]);
        $this->travel(61)->seconds();
        $this->verify($this->requestCode())->assertCreated();
    }

    public function test_fixed_test_code_requires_a_request_and_skips_whatsapp(): void
    {
        Http::fake();
        config([
            'cache.default' => 'database',
            'mz.driver_registration.test_code' => '123456',
        ]);

        $this->verify('123456')->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->postJson('/api/v1/auth/register/driver/code', ['phone' => self::PHONE])
            ->assertStatus(202)->assertJsonMissingPath('data.code');
        $this->verify('654321')->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->verify('123456')->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonMissingPath('data.token');

        Http::assertNothingSent();
    }

    public function test_disabling_the_test_setting_invalidates_an_existing_test_code(): void
    {
        Http::fake();
        config(['mz.driver_registration.test_code' => '123456']);
        $this->postJson('/api/v1/auth/register/driver/code', ['phone' => self::PHONE])->assertStatus(202);

        config(['mz.driver_registration.test_code' => '']);
        $this->verify('123456')->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertDatabaseMissing('users', ['phone' => '+968'.self::PHONE]);

        Http::assertNothingSent();
    }

    public function test_production_ignores_the_test_setting_and_rejects_cached_test_codes(): void
    {
        Http::fake(['https://whatsapp.test/messages' => Http::response([], 503)]);
        config(['mz.driver_registration.test_code' => '123456']);
        $this->postJson('/api/v1/auth/register/driver/code', ['phone' => self::PHONE])->assertStatus(202);

        $this->app->instance('env', 'production');
        $this->verify('123456')->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/register/driver/code', ['phone' => self::PHONE])
            ->assertUnprocessable()->assertJsonPath('errors.phone.0', __('driver_registration.delivery', [], 'en'));

        Http::assertSentCount(1);
        $this->assertDatabaseMissing('users', ['phone' => '+968'.self::PHONE]);
    }

    public function test_registration_code_expires_and_a_resend_replaces_the_previous_code(): void
    {
        Http::fake(['https://whatsapp.test/messages' => Http::response()]);
        $first = $this->requestCode();
        $this->postJson('/api/v1/auth/register/driver/code', ['phone' => self::PHONE])
            ->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->travel(61)->seconds();
        $second = $this->requestCode();
        $this->assertNotSame($first, $second);
        $this->verify($first)->assertUnprocessable()->assertJsonValidationErrors('code');

        $wrong = $second === '000000' ? '111111' : '000000';
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->verify($wrong)->assertUnprocessable()->assertJsonValidationErrors('code');
        }
        $this->verify($second)->assertUnprocessable()
            ->assertJsonPath('errors.code.0', __('driver_registration.locked'));

        $this->travel(61)->seconds();
        $third = $this->requestCode();
        $this->travel(11)->minutes();
        $this->verify($third)->assertUnprocessable()
            ->assertJsonPath('errors.code.0', __('driver_registration.invalid'));
    }

    public function test_provider_can_invite_a_driver_while_a_public_challenge_is_pending(): void
    {
        Http::fake(['https://whatsapp.test/messages' => Http::response()]);
        $publicCode = $this->requestCode();
        $provider = $this->provider();
        $invite = $this->actingAs($provider, 'sanctum')->postJson('/api/v1/drivers', [
            'name' => 'Provider driver',
            'phone' => self::PHONE,
            'email' => 'invited-driver@example.test',
        ])->assertCreated()->assertJsonPath('data.driver.organization_id', $provider->organization_id);

        $this->verify($publicCode)->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->postJson('/api/v1/auth/register/driver/code', ['phone' => self::PHONE])
            ->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->postJson('/api/v1/auth/driver/activate', [
            'phone' => self::PHONE,
            'code' => $invite->json('data.activation_code'),
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertOk()->assertJsonPath('data.user.organization_id', $provider->organization_id);
    }

    public function test_verification_can_retry_after_a_concurrent_driver_provisioning_lock(): void
    {
        Http::fake(['https://whatsapp.test/messages' => Http::response()]);
        $code = $this->requestCode();
        $lock = Cache::lock('driver-phone:'.hash('sha256', '+968'.self::PHONE), 30);
        $this->assertTrue($lock->get());

        try {
            $this->verify($code)->assertUnprocessable()->assertJsonValidationErrors('phone');
            $this->assertDatabaseMissing('users', ['phone' => '+968'.self::PHONE]);
        } finally {
            $lock->release();
        }

        $this->verify($code)->assertCreated();
    }

    private function requestCode(): string
    {
        $this->postJson('/api/v1/auth/register/driver/code', ['phone' => self::PHONE])
            ->assertStatus(202)->assertJsonMissingPath('data.code');
        [$request] = Http::recorded()->last();
        $this->assertSame('968'.self::PHONE, $request['to']);
        $this->assertSame(1, preg_match('/\b(\d{6})\b/', $request['message'], $matches));

        return $matches[1];
    }

    private function verify(string $code): TestResponse
    {
        return $this->postJson('/api/v1/auth/register/driver/verify', [
            'name' => 'MoveX driver',
            'phone' => self::PHONE,
            'code' => $code,
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'locale' => 'en',
        ]);
    }

    private function login(): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', [
            'login' => self::PHONE,
            'password' => 'Password123!',
            'driver_only' => true,
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['user_type' => UserType::Platform])->assignRole(StaffRoles::SUPER_ADMIN);
    }

    private function provider(): User
    {
        $organization = Organization::query()->create([
            'type' => OrganizationType::Provider,
            'account_type' => AccountType::Company,
            'name' => 'Provider',
            'status' => OrganizationStatus::Active,
        ]);

        return User::factory()->create([
            'user_type' => UserType::Provider,
            'organization_id' => $organization->id,
        ])->assignRole(StaffRoles::PROVIDER_ADMIN);
    }
}
