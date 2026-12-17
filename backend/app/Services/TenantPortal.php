<?php

namespace App\Services;

use App\Models\MeterReading;
use App\Models\Tenant;
use App\Models\TenantStay;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class TenantPortal
{
    public function profile(User $actor): Tenant
    {
        abort_if($actor->tenant_id === null, 404, 'Tài khoản chưa được liên kết với hồ sơ người thuê.');

        return Tenant::query()->findOrFail($actor->tenant_id);
    }

    public function stays(User $actor): Builder
    {
        $tenant = $this->profile($actor);
        $at = now();

        // Never expose the owner's OccupancyResource: it contains other residents.
        return TenantStay::query()->where('tenant_id', $tenant->id)->where('moved_in_at', '<=', $at)
            ->with('occupancy.room', 'occupancy.rentalGroup')
            ->withExists(['representativeAssignments as is_current_representative' => fn ($query) => $query
                ->whereColumn('representative_assignments.occupancy_id', 'tenant_stays.occupancy_id')
                ->whereNull('ended_at')->where('started_at', '<=', $at)]);
    }

    public function currentStay(User $actor, bool $withServices = true, ?int $occupancyId = null): ?TenantStay
    {
        $at = now();

        $stay = $this->stays($actor)->whereNull('moved_out_at')
            ->whereHas('occupancy', fn ($query) => $query->whereNull('ended_at')->where('started_at', '<=', $at))
            ->when($occupancyId !== null, fn ($query) => $query->where('occupancy_id', $occupancyId))
            ->orderByDesc('moved_in_at')->orderByDesc('id')
            ->first();

        if ($stay !== null && $withServices) {
            $latestReading = MeterReading::query()->select('meter_readings.current_reading')
                ->join('occupancy_services as reading_service', 'reading_service.id', '=', 'meter_readings.occupancy_service_id')
                ->whereColumn('reading_service.occupancy_id', 'occupancy_services.occupancy_id')
                ->whereColumn('reading_service.service_id', 'occupancy_services.service_id')
                ->where('meter_readings.period_end', '>=', $stay->moved_in_at)
                ->where('meter_readings.period_end', '<=', $at)
                ->orderByDesc('meter_readings.period_end')->orderByDesc('meter_readings.id')->limit(1);

            $stay->load(['occupancy.occupancyServices' => fn ($query) => $query->with('service')
                ->where('effective_from', '<=', $at)
                ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>', $at))
                ->addSelect(['latest_meter_value' => $latestReading])->withCasts(['latest_meter_value' => 'decimal:3'])
                ->orderBy('service_id')->orderBy('id')]);
        }

        return $stay;
    }
}
