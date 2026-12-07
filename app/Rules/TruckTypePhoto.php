<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class TruckTypePhoto implements ValidationRule
{
    public static function uploadErrorMessage(Request $request): string
    {
        $photo = $request->file('photo');
        $error = $photo instanceof UploadedFile ? $photo->getError() : null;
        $key = match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'photo_upload_size',
            UPLOAD_ERR_PARTIAL => 'photo_upload_partial',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION => 'photo_upload_server',
            default => 'photo_upload_failed',
        };

        return __('truck_types.'.$key, [], $request->getPreferredLanguage(['en', 'ar']));
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $locale = request()->getPreferredLanguage(['en', 'ar']);
        $image = $value instanceof UploadedFile && $value->isValid()
            && in_array($value->getMimeType(), ['image/jpeg', 'image/png'], true)
            ? @getimagesize($value->getPathname())
            : false;

        if (! $image || ! in_array($image[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            $fail('truck_types.photo_format')->translate([], $locale);

            return;
        }

        if ($image[0] < 1 || $image[1] < 1 || $image[0] * $image[1] > 5_000_000) {
            $fail('truck_types.photo_dimensions')->translate([], $locale);
        }
    }
}
