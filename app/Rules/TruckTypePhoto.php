<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

class TruckTypePhoto implements ValidationRule
{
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
