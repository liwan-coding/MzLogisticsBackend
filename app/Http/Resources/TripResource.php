<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TripResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $otpRequired = $this->hasActiveDeliveryOtp();
        $canSeeOtp = $otpRequired && $request->user()?->isCustomer();

        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'sequence' => $this->sequence,
            'status' => $this->status,
            'planned_quantity' => $this->planned_quantity,
            'delivered_quantity' => $this->delivered_quantity,
            'pickup_address' => $this->pickup_address,
            'pickup_city' => $this->pickup_city,
            'pickup_lat' => $this->pickup_lat,
            'pickup_lng' => $this->pickup_lng,
            'delivery_address' => $this->delivery_address,
            'delivery_city' => $this->delivery_city,
            'delivery_lat' => $this->delivery_lat,
            'delivery_lng' => $this->delivery_lng,
            'current_lat' => $this->current_lat,
            'current_lng' => $this->current_lng,
            'eta_at' => $this->eta_at,
            'otp_required' => $otpRequired,
            'otp_code' => $this->when($canSeeOtp, $this->otp_code),
            'assigned_at' => $this->assigned_at,
            'planned_service_date' => $this->plannedServiceDate(),
            'quantity_unit' => $this->quantityUnit()->value,
            'planned_weight_tons' => $this->plannedWeightTons(),
            'scheduled_departure_at' => $this->scheduled_departure_at,
            'arrived_pickup_at' => $this->arrived_pickup_at,
            'loaded_at' => $this->loaded_at,
            'in_transit_at' => $this->in_transit_at,
            'arrived_at' => $this->arrived_at,
            'delivered_at' => $this->delivered_at,
            'completed_at' => $this->completed_at,
            'driver_pay_amount' => $this->when((bool) $request->user()?->isPlatform(), $this->driver_pay_amount),
            'trailer_plate' => $this->trailer_plate,
            'delivery_note_number' => $this->delivery_note_number,
            'operations_notes' => $this->when(! $request->user()?->isCustomer(), $this->operations_notes),
            'driver_payable' => $this->when(
                (bool) $request->user()?->isPlatform() && $this->relationLoaded('driverPayable'),
                fn () => $this->driverPayable ? [
                    'id' => $this->driverPayable->id,
                    'status' => $this->driverPayable->status,
                    'amount' => $this->driverPayable->amount,
                    'paid_at' => $this->driverPayable->paid_at,
                ] : null,
            ),
            'customer_invoice' => $this->when(
                (bool) $request->user()?->isPlatform() && $this->relationLoaded('customerInvoice'),
                function () {
                    $invoice = $this->customerInvoice;
                    if ($invoice === null) {
                        return null;
                    }

                    $payment = $invoice->relationLoaded('payment') ? $invoice->payment : null;
                    if ($payment === null && $invoice->relationLoaded('sourcePayment')) {
                        $payment = $invoice->sourcePayment;
                    }

                    return [
                        'status' => $invoice->status,
                        'due_at' => $invoice->due_at,
                        'paid_at' => $payment?->paid_at,
                    ];
                },
            ),
            'job' => JobResource::make($this->whenLoaded('transportJob')),
            'truck' => TruckResource::make($this->whenLoaded('truck')),
            'driver' => UserResource::make($this->whenLoaded('driver')),
            'proof_of_delivery' => $this->whenLoaded('proofOfDelivery'),
            'created_at' => $this->created_at,
        ];
    }
}
