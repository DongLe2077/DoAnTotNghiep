<?php

namespace App\Http\Resources;

use App\Services\InvoiceReports;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReceivableGroupResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $due = $this->earliest_due_date ? CarbonImmutable::parse($this->earliest_due_date)->startOfDay() : null;
        $today = CarbonImmutable::today();
        $overdue = $due?->lessThan($today) ?? false;

        return [
            'group_by' => $request->input('group_by', 'room'),
            'group_id' => (int) $this->group_id,
            'group_label' => $this->group_label,
            'invoice_count' => (int) $this->invoice_count,
            'first_billing_month' => substr((string) $this->first_billing_month, 0, 7),
            'last_billing_month' => substr((string) $this->last_billing_month, 0, 7),
            'representative_name' => $this->representative_name,
            'due_status' => $due === null ? 'not_set' : ($overdue ? 'overdue' : 'upcoming'),
            'overdue_days' => $overdue ? (int) $due->diffInDays($today) : 0,
            'total_amount' => InvoiceReports::money($this->total_amount),
            'paid_amount' => InvoiceReports::money($this->paid_amount),
            'outstanding_amount' => InvoiceReports::money($this->outstanding_amount),
        ];
    }
}
