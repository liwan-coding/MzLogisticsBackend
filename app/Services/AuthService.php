<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\OrganizationStatus;
use App\Enums\OrganizationType;
use App\Enums\UserType;
use App\Enums\DocumentType;
use App\Models\DriverActivationToken;
use App\Models\Organization;
use App\Models\User;
use App\Support\PhoneNumber;
use App\Support\ReferenceGenerator;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthService
{
    public function __construct(
        private readonly PaymentContractService $paymentContracts,
        private readonly DomainNotifier $notifier,
        private readonly DocumentService $documents,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{user: User, token: string}
     */
    public function registerCustomer(array $payload): array
    {
        return $this->issueToken($this->provisionCustomer($payload, OrganizationStatus::Pending));
    }

    /**
     * Create a customer organization and its sign-in user.
     *
     * Self-registration stays pending until review. Admin provisioning is active.
     *
     * @param  array<string, mixed>  $payload
     */
    public function provisionCustomer(array $payload, OrganizationStatus $status = OrganizationStatus::Active): User
    {
        return DB::transaction(function () use ($payload, $status) {
            $accountType = AccountType::from((string) $payload['account_type']);
            $individual = $accountType === AccountType::Individual;

            $organization = Organization::query()->create([
                'type' => OrganizationType::Customer,
                'account_type' => $accountType,
                'name' => $individual ? $payload['name'] : $payload['company_name'],
                'name_ar' => $individual ? null : ($payload['company_name_ar'] ?? null),
                'email' => $payload['email'],
                'phone' => $payload['phone'] ?? null,
                'city' => $payload['city'] ?? null,
                'country' => $payload['country'] ?? 'OM',
                'address' => $payload['address'] ?? null,
                'status' => $status,
            ]);

            $user = User::query()->create([
                'name' => $payload['name'],
                'email' => $payload['email'],
                'phone' => $payload['phone'] ?? null,
                'locale' => $payload['locale'] ?? 'ar',
                'user_type' => UserType::Customer,
                'organization_id' => $organization->id,
                'is_active' => true,
                'password' => $payload['password'],
            ]);

            $user->assignRole('Company Admin');

            $idCard = $payload['id_card'] ?? null;
            if ($idCard instanceof UploadedFile) {
                $this->documents->store($user, $idCard, DocumentType::Identity, null, $user);
            }

            $this->paymentContracts->ensureForCustomer($organization);

            if ($status === OrganizationStatus::Pending) {
                $this->notifier->customerRegistered($organization);
            }

            return $user->load('organization');
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{user: User, token: string}
     */
    public function registerProvider(array $payload): array
    {
        return $this->issueToken($this->provisionProvider($payload, OrganizationStatus::Pending));
    }

    /**
     * Create a provider organization and its sign-in user.
     *
     * Self-registration stays pending until review. Admin provisioning is active.
     *
     * @param  array<string, mixed>  $payload
     */
    public function provisionProvider(array $payload, OrganizationStatus $status = OrganizationStatus::Active): User
    {
        return DB::transaction(function () use ($payload, $status) {
            $organization = Organization::query()->create([
                'type' => OrganizationType::Provider,
                'account_type' => AccountType::Company,
                'name' => $payload['company_name'],
                'name_ar' => $payload['company_name_ar'] ?? null,
                'commercial_register' => $payload['commercial_register'] ?? null,
                'tax_number' => $payload['tax_number'] ?? null,
                'email' => $payload['email'],
                'phone' => $payload['phone'] ?? null,
                'city' => $payload['city'] ?? null,
                'country' => $payload['country'] ?? 'OM',
                'address' => $payload['address'] ?? null,
                'status' => $status,
            ]);

            $user = User::query()->create([
                'name' => $payload['name'],
                'email' => $payload['email'],
                'phone' => $payload['phone'] ?? null,
                'locale' => $payload['locale'] ?? 'ar',
                'user_type' => UserType::Provider,
                'organization_id' => $organization->id,
                'is_active' => true,
                'password' => $payload['password'],
            ]);

            $user->assignRole('Provider Admin');

            if ($status === OrganizationStatus::Pending) {
                $this->notifier->providerRegistered($organization);
            }

            return $user->load('organization');
        });
    }

    /**
     * @return array{user: User, token: string}
     */
    public function login(string $identifier, string $password, bool $driverOnly = false): array
    {
        $user = $this->findByLogin($identifier, $driverOnly);

        if (! $user || ! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if ($user->isDriver() && $user->driverProfile?->requiresRegistrationApproval()) {
            $status = $user->driverProfile->registration_status->value;
            throw ValidationException::withMessages([
                'registration_'.$status => [__('driver_registration.'.$status, [], $user->locale)],
            ]);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'email' => ['This account is inactive.'],
            ]);
        }

        if ($user->must_set_password) {
            throw ValidationException::withMessages([
                'email' => ['This account must be activated before signing in.'],
            ]);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        return $this->issueToken($user);
    }

    /**
     * @return array{user: User, token: string}
     */
    public function activateDriver(string $phoneInput, string $codeInput, string $password): array
    {
        $phone = PhoneNumber::normalize($phoneInput);
        if ($phone === null) {
            throw ValidationException::withMessages([
                'phone' => ['A valid mobile number is required.'],
            ]);
        }

        $code = preg_replace('/\D+/', '', $codeInput) ?? '';
        if (strlen($code) !== 6) {
            throw ValidationException::withMessages([
                'code' => ['Enter the 6-digit activation code.'],
            ]);
        }

        $user = User::query()
            ->where('phone', $phone)
            ->where('user_type', UserType::Driver)
            ->first();

        if (! $user || ! $user->must_set_password || ! $user->is_active) {
            throw ValidationException::withMessages([
                'code' => ['This activation code is invalid or has expired.'],
            ]);
        }

        $maxAttempts = max(1, (int) config('mz.driver_activation.max_attempts', 5));
        $outcome = DB::transaction(function () use ($user, $phone, $code, $password, $maxAttempts) {
            $token = DriverActivationToken::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if (! $token || ! $token->isUsable()) {
                return 'invalid';
            }

            if ($token->attempts >= $maxAttempts) {
                return 'locked';
            }

            if (! hash_equals($token->token_hash, DriverActivationToken::hashFor($phone, $code))) {
                $token->increment('attempts');

                return $token->attempts >= $maxAttempts ? 'locked' : 'invalid';
            }

            $user->forceFill([
                'password' => $password,
                'must_set_password' => false,
                'remember_token' => Str::random(60),
                'last_login_at' => now(),
            ])->save();

            $token->forceFill(['used_at' => now()])->save();
            DriverActivationToken::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            event(new PasswordReset($user));

            return $this->issueToken($user->fresh());
        });

        if ($outcome === 'locked') {
            throw ValidationException::withMessages([
                'code' => ['Too many attempts. Ask your company for a new activation code.'],
            ]);
        }

        if ($outcome === 'invalid') {
            throw ValidationException::withMessages([
                'code' => ['This activation code is invalid or has expired.'],
            ]);
        }

        return $outcome;
    }

    private function findByLogin(string $identifier, bool $driverOnly): ?User
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }

        $users = User::query()->when($driverOnly, fn ($query) => $query->where('user_type', UserType::Driver));

        $phone = str_contains($identifier, '@') ? null : PhoneNumber::normalize($identifier);
        if ($phone !== null) {
            $user = (clone $users)->where('phone', $phone)->first();
            if ($user) {
                return $user;
            }
        }

        return $users->where('email', $identifier)->first();
    }

    public function logout(User $user): void
    {
        $user->currentAccessToken()?->delete();
    }

    /**
     * @return array{user: User, token: string}
     */
    private function issueToken(User $user): array
    {
        $user->tokens()->delete();
        $token = $user->createToken(ReferenceGenerator::tokenName())->plainTextToken;

        return [
            'user' => $user->load(['organization', 'roles', 'permissions', 'driverProfile']),
            'token' => $token,
        ];
    }
}
