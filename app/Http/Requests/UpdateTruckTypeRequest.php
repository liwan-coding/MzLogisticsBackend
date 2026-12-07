<?php

namespace App\Http\Requests;

use App\Rules\TruckTypePhoto;
use App\Support\Permissions;
use App\Support\StaffRoles;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTruckTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user?->can(Permissions::FLEET_MANAGE)
            && (! $this->hasAny(['photo', 'remove_photo'])
                || ($user->isPlatform() && $user->hasRole(StaffRoles::SUPER_ADMIN)));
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
        $type = $this->route('truck_type');

        return [
            'code' => [
                'sometimes',
                'string',
                'max:32',
                'regex:/^[a-z0-9_\-]+$/',
                Rule::unique('truck_types', 'code')->ignore($type),
            ],
            'name' => ['sometimes', 'string', 'max:80'],
            'name_ar' => ['sometimes', 'string', 'max:80'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:999'],
            'photo' => ['sometimes', 'required', 'prohibits:remove_photo', new TruckTypePhoto],
            'remove_photo' => ['sometimes', 'required', 'boolean'],
        ];
    }
}
