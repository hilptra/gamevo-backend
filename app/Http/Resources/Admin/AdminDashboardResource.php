<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminDashboardResource extends JsonResource
{
    /**
     * Transform the admin dashboard metrics into an API response array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'total_orders' => (int) ($this->resource['total_orders'] ?? 0),
            'orders_by_status' => $this->resource['orders_by_status'] ?? [],
            'total_revenue' => (string) ($this->resource['total_revenue'] ?? '0.00'),
            'payments_needing_reconciliation' => (int) ($this->resource['payments_needing_reconciliation'] ?? 0),
            'top_ups_needing_reconciliation' => (int) ($this->resource['top_ups_needing_reconciliation'] ?? 0),
            'top_ups_by_status' => $this->resource['top_ups_by_status'] ?? [],
        ];
    }
}
