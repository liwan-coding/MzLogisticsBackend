<?php

namespace App\Services;

use App\Notifications\WhatsAppDriverInviteSender;
use App\Support\PhoneNumber;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class DriverRegistrationService
{
    public function __construct(
        private readonly WhatsAppDriverInviteSender $whatsapp,
        private readonly DriverProvisioningService $provisioning,
    ) {}

    public function requestCode(string $phoneInput, string $locale): void
    {
        $this->withChallenge($phoneInput, $locale, function (string $phone, string $key) use ($locale): void {
            $this->provisioning->assertPhoneAvailable($phone, locale: $locale);
            if (! Cache::add($key.':cooldown', true, 60)) {
                $this->fail('phone', 'wait', $locale);
            }

            $previousHash = Cache::get($key)['hash'] ?? null;
            do {
                $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                $hash = $this->codeHash($phone, $code);
            } while ($hash === $previousHash);
            if (! $this->whatsapp->sendRegistrationCode($phone, $code, $locale)) {
                $this->fail('phone', 'delivery', $locale);
            }

            $expires = now()->addMinutes(10);
            Cache::put($key, [
                'hash' => $hash,
                'attempts' => 0,
                'expires' => $expires,
            ], $expires);
        });
    }

    public function verify(string $phoneInput, string $code, string $name, string $password, string $locale): void
    {
        $this->withChallenge($phoneInput, $locale, function (string $phone, string $key) use ($code, $name, $password, $locale): void {
            $challenge = Cache::get($key);
            if ($challenge === null) {
                $this->fail('code', 'invalid', $locale);
            }
            if ($challenge['attempts'] >= 5) {
                $this->fail('code', 'locked', $locale);
            }
            if (! hash_equals($challenge['hash'], $this->codeHash($phone, $code))) {
                $challenge['attempts']++;
                Cache::put($key, $challenge, $challenge['expires']);
                $this->fail('code', $challenge['attempts'] >= 5 ? 'locked' : 'invalid', $locale);
            }

            $this->provisioning->registerForReview($name, $phone, $password, $locale);
            Cache::forget($key);
        });
    }

    private function withChallenge(string $phoneInput, string $locale, Closure $callback): void
    {
        $phone = PhoneNumber::normalize($phoneInput);
        if ($phone === null) {
            $this->fail('phone', 'phone', $locale);
        }

        $key = 'driver-registration:'.hash('sha256', $phone);
        try {
            Cache::lock($key.':lock', 30)->block(3, fn () => $callback($phone, $key));
        } catch (LockTimeoutException) {
            $this->fail('phone', 'wait', $locale);
        }
    }

    private function codeHash(string $phone, string $code): string
    {
        return hash_hmac('sha256', $phone.'|'.$code, (string) config('app.key'));
    }

    private function fail(string $field, string $message, string $locale): never
    {
        throw ValidationException::withMessages([$field => [__('driver_registration.'.$message, [], $locale)]]);
    }
}
