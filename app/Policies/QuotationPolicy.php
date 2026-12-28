<?php

namespace App\Policies;

use App\Enums\OfferSelectionMode;
use App\Models\Quotation;
use App\Models\User;
use App\Support\Permissions;

class QuotationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permissions::QUOTATIONS_VIEW);
    }

    public function view(User $user, Quotation $quotation): bool
    {
        if ($user->isPlatform()) {
            return $user->can(Permissions::QUOTATIONS_VIEW);
        }

        if ($user->isProvider()) {
            return $quotation->provider_organization_id === $user->organization_id;
        }

        if ($user->isCustomer()) {
            if ($quotation->shipmentRequest?->usesAdminOfferSelection()) {
                return false;
            }

            return $quotation->shipmentRequest?->customer_organization_id === $user->organization_id;
        }

        return false;
    }

    public function create(User $user): bool
    {
        return $user->isProvider() && $user->can(Permissions::QUOTATIONS_CREATE);
    }

    public function createOnBehalf(User $user): bool
    {
        return $user->isPlatform() && $user->can(Permissions::QUOTATIONS_CREATE);
    }

    public function createForPlatformFleet(User $user): bool
    {
        return $user->isPlatform() && $user->can(Permissions::QUOTATIONS_MANAGE);
    }

    public function withdraw(User $user, Quotation $quotation): bool
    {
        if ($user->isPlatform() && $quotation->providerOrganization?->isPlatform()) {
            return $quotation->shipmentRequest?->offer_selection_mode === OfferSelectionMode::Customer
                && $this->createForPlatformFleet($user);
        }

        if ($quotation->submitted_on_behalf && $user->isPlatform()) {
            return $user->can(Permissions::QUOTATIONS_CREATE) || $user->can(Permissions::QUOTATIONS_MANAGE);
        }

        return $user->isProvider()
            && $quotation->provider_organization_id === $user->organization_id
            && $user->can(Permissions::QUOTATIONS_MANAGE);
    }

    public function accept(User $user, Quotation $quotation): bool
    {
        return $user->isCustomer()
            && ! $quotation->shipmentRequest?->usesAdminOfferSelection()
            && $quotation->shipmentRequest?->customer_organization_id === $user->organization_id
            && $user->can(Permissions::QUOTATIONS_ACCEPT);
    }
}
