<?php

namespace App\Notifications;

use App\Contracts\DriverInviteSender;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class WhatsAppDriverInviteSender implements DriverInviteSender
{
    public function send(User $driver, string $activationCode): bool
    {
        $display = strlen($activationCode) === 6
            ? substr($activationCode, 0, 3).' '.substr($activationCode, 3)
            : $activationCode;
        $message = 'تم إنشاء حسابك في MoveX. افتح التطبيق، أدخل رقم جوالك ورمز التفعيل: '.$display.'، ثم عيّن كلمة المرور.';

        return $this->deliver((string) $driver->phone, $message, $driver->id);
    }

    public function sendRegistrationCode(string $phone, string $code, string $locale): bool
    {
        return $this->deliver($phone, __('driver_registration.whatsapp', ['code' => $code], $locale));
    }

    private function deliver(string $phone, string $message, ?int $driverId = null): bool
    {
        if (! filter_var(config('mz.whatsapp.driver_invite_enabled'), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        $url = trim((string) config('mz.whatsapp.api_url'));
        $token = trim((string) config('mz.whatsapp.api_token'));
        if ($url === '' || $token === '' || blank($phone)) {
            return false;
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->asJson()
                ->timeout(10)
                ->post($url, [
                    'to' => PhoneNumber::digits($phone),
                    'from' => config('mz.whatsapp.from'),
                    'message' => $message,
                ]);

            if ($response->successful()) {
                return true;
            }

            Log::warning('Driver WhatsApp invite failed.', [
                'driver_id' => $driverId,
                'status' => $response->status(),
            ]);
        } catch (Throwable $exception) {
            Log::warning('Driver WhatsApp invite exception.', [
                'driver_id' => $driverId,
                'error_type' => get_class($exception),
            ]);
        }

        return false;
    }
}
