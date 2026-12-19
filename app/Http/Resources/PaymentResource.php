<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PaymentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'attempt_number' => $this->attempt_number,
            'midtrans_order_id' => $this->midtrans_order_id,
            'amount' => $this->amount,
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : $this->status,
            'snap_expires_at' => $this->snap_expires_at,
        ];
    }
}
