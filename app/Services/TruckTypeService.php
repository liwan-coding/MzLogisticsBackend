<?php

namespace App\Services;

use App\Models\Quotation;
use App\Models\ShipmentRequest;
use App\Models\Truck;
use App\Models\TruckType;
use App\Models\User;
use App\Support\StaffRoles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class TruckTypeService
{
    /**
     * @var array<string, TruckType>|null
     */
    private ?array $byCode = null;

    /**
     * @return Collection<int, TruckType>
     */
    public function visibleActive(?User $user): Collection
    {
        return TruckType::query()
            ->active()
            ->where(function ($query) use ($user) {
                $query->platform();
                if ($user?->organization_id) {
                    $query->orWhere('organization_id', $user->organization_id);
                }
            })
            ->ordered()
            ->get();
    }

    /**
     * @return Collection<int, TruckType>
     */
    public function manageable(?User $user): Collection
    {
        if ($user?->isPlatform()) {
            return TruckType::query()->platform()->ordered()->get();
        }

        return TruckType::query()
            ->where(function ($query) use ($user) {
                $query->platform();
                if ($user?->organization_id) {
                    $query->orWhere('organization_id', $user->organization_id);
                }
            })
            ->ordered()
            ->get();
    }

    public function isUsable(?User $user, string $code, ?string $currentCode = null): bool
    {
        $type = $this->findByCode($code);
        if (! $type) {
            return false;
        }

        if ($currentCode !== null && $code === $currentCode) {
            return $this->isVisibleTo($user, $type);
        }

        return $type->is_active && $this->isVisibleTo($user, $type);
    }

    public function isVisibleTo(?User $user, TruckType $type): bool
    {
        if ($type->isPlatform()) {
            return true;
        }

        return $user !== null && (int) $user->organization_id === (int) $type->organization_id;
    }

    public function canManage(?User $user, TruckType $type): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->isPlatform()) {
            return $type->isPlatform();
        }

        return ! $type->isPlatform()
            && (int) $user->organization_id === (int) $type->organization_id;
    }

    /**
     * @param  array{code: string, name: string, name_ar: string, is_active?: bool, sort_order?: int, photo?: UploadedFile}  $data
     */
    public function create(User $user, array $data): TruckType
    {
        if (! $user->isPlatform() && ! $user->organization_id) {
            abort(403);
        }

        $imagePath = isset($data['photo']) ? $this->storePhoto($data['photo']) : null;

        try {
            $type = TruckType::query()->create([
                'organization_id' => $user->isPlatform() ? null : $user->organization_id,
                'code' => Str::slug($data['code'], '_'),
                'name' => $data['name'],
                'name_ar' => $data['name_ar'],
                'is_active' => $data['is_active'] ?? true,
                'is_system' => false,
                'sort_order' => $data['sort_order'] ?? ((int) TruckType::query()->max('sort_order') + 1),
                'image_path' => $imagePath,
            ]);
        } catch (Throwable $exception) {
            $this->deletePhoto($imagePath);

            throw $exception;
        }
        $this->byCode = null;

        return $type;
    }

    /**
     * @param  array{name?: string, name_ar?: string, is_active?: bool, sort_order?: int, code?: string, photo?: UploadedFile, remove_photo?: bool}  $data
     */
    public function update(User $user, TruckType $type, array $data): TruckType
    {
        $this->assertCanManage($user, $type);

        if ($type->is_system) {
            unset($data['code']);
        }

        if (isset($data['code'])) {
            $data['code'] = Str::slug($data['code'], '_');
        }

        $imagePath = isset($data['photo']) ? $this->storePhoto($data['photo']) : null;
        $changesPhoto = $imagePath !== null || ($data['remove_photo'] ?? false);
        unset($data['photo'], $data['remove_photo']);

        try {
            [$type, $previousPath] = DB::transaction(function () use ($type, $data, $changesPhoto, $imagePath): array {
                $locked = TruckType::query()->lockForUpdate()->findOrFail($type->id);
                $previousPath = $changesPhoto ? $locked->image_path : null;
                $locked->fill($data);
                if ($changesPhoto) {
                    $locked->image_path = $imagePath;
                }
                $locked->save();

                return [$locked, $previousPath];
            });
        } catch (Throwable $exception) {
            $this->deletePhoto($imagePath);

            throw $exception;
        }

        $this->deletePhoto($previousPath);
        $this->byCode = null;

        return $type;
    }

    public function delete(User $user, TruckType $type): void
    {
        $this->assertCanManage($user, $type);

        if ($type->is_system) {
            throw ValidationException::withMessages([
                'truck_type' => ['System truck types cannot be deleted.'],
            ]);
        }

        if ($this->isUsed($type->code)) {
            throw ValidationException::withMessages([
                'truck_type' => ['This truck type is used by existing trucks, quotations, or shipment requests and cannot be deleted.'],
            ]);
        }

        $imagePath = DB::transaction(function () use ($user, $type): ?string {
            $locked = TruckType::query()->lockForUpdate()->findOrFail($type->id);
            abort_if($locked->image_path && ! $user->hasRole(StaffRoles::SUPER_ADMIN), 403);
            $locked->delete();

            return $locked->image_path;
        });
        $this->deletePhoto($imagePath);
        $this->byCode = null;
    }

    private function storePhoto(UploadedFile $photo): string
    {
        $image = getimagesize($photo->getPathname());
        $extension = $image[2] === IMAGETYPE_PNG ? 'png' : 'jpg';
        $path = $photo->storeAs('truck-types', Str::uuid().'.'.$extension, 'public');

        if ($path === false) {
            throw new RuntimeException('Unable to store the truck type photo.');
        }

        return $path;
    }

    private function deletePhoto(?string $path): void
    {
        if ($path !== null) {
            Storage::disk('public')->delete($path);
        }
    }

    public function label(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        return $this->findByCode($code)?->localizedName() ?? $code;
    }

    public function findByCode(string $code): ?TruckType
    {
        return $this->byCode()[$code] ?? null;
    }

    public function isUsed(string $code): bool
    {
        return Truck::query()->where('type', $code)->exists()
            || Quotation::query()->where('truck_type', $code)->exists()
            || ShipmentRequest::query()->where('truck_type', $code)->exists();
    }

    /**
     * @return array<string, TruckType>
     */
    private function byCode(): array
    {
        return $this->byCode ??= TruckType::query()->get()->keyBy('code')->all();
    }

    private function assertCanManage(User $user, TruckType $type): void
    {
        if (! $this->canManage($user, $type)) {
            abort(403);
        }
    }
}
