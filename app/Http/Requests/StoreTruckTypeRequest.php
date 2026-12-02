<?php

namespace App\Http\Requests;

use App\Rules\TruckTypePhoto;
use App\Support\Permissions;
use App\Support\StaffRoles;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTruckTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user?->can(Permissions::FLEET_MANAGE)
            && (! $this->has('photo') || ($user->isPlatform() && $user->hasRole(StaffRoles::SUPER_ADMIN)));
    }

    public function messages(): array
    {
        return ['photo.uploaded' => TruckTypePhoto::uploadErrorMessage($this)];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9_\-]+$/', Rule::unique('truck_types', 'code')],
            'name' => ['required', 'string', 'max:80'],
            'name_ar' => ['required', 'string', 'max:80'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:999'],
            'photo' => ['sometimes', 'required', new TruckTypePhoto],
        ];
    }
}
