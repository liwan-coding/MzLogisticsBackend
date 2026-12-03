<?php

namespace App\Http\Requests;

use App\Models\Quotation;

class StorePlatformQuotationRequest extends StoreQuotationRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('createForPlatformFleet', Quotation::class) ?? false;
    }
}
