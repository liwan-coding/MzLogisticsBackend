<?php

namespace App\Models;

use App\Enums\DriverRegistrationStatus;
use App\Enums\DriverStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'organization_id',
    'license_number',
    'license_expires_at',
    'civil_id',
    'trip_rate',
    'status',
    'registration_status',
])]
class DriverProfile extends Model
{
    protected function casts(): array
    {
        return [
            'license_expires_at' => 'date',
            'trip_rate' => 'decimal:3',
            'status' => DriverStatus::class,
            'registration_status' => DriverRegistrationStatus::class,
        ];
    }

    public function requiresRegistrationApproval(): bool
    {
        return in_array($this->registration_status, [DriverRegistrationStatus::Pending, DriverRegistrationStatus::Rejected], true);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
