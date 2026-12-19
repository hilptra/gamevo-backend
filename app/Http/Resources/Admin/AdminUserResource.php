<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminUserResource extends JsonResource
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
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'is_verified' => $this->email_verified_at !== null,
            'email_verified_at' => $this->email_verified_at?->toIso8601String(),
            'orders_count' => $this->whenCounted('orders', (int) ($this->orders_count ?? 0), 0),
            'paid_orders_count' => (int) ($this->paid_orders_count ?? 0),
            'completed_orders_count' => (int) ($this->completed_orders_count ?? 0),
            'total_spending' => number_format((float) ($this->total_spending ?? 0), 2, '.', ''),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
