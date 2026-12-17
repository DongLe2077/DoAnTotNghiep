<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StayIndexRequest;
use App\Http\Requests\Tenant\UpdateProfileRequest;
use App\Http\Resources\AuthUserResource;
use App\Http\Resources\MyStayResource;
use App\Models\Tenant;
use App\Models\TenantStay;
use App\Services\RentalPropertyProfile;
use App\Services\TenantPortal;
use App\Services\TenantRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProfileController extends Controller
{
    public function __construct(private readonly TenantPortal $portal) {}

    public function show(Request $request): JsonResponse
    {
        return $this->profileResponse($request, $this->portal->profile($request->user('web')));
    }

    public function update(UpdateProfileRequest $request, TenantRegistry $registry): JsonResponse
    {
        $tenant = $this->portal->profile($request->user('web'));
        $tenant = $registry->update($tenant, $request->validated());

        return $this->profileResponse($request, $tenant);
    }

    public function currentStay(Request $request): JsonResponse
    {
        $filters = $request->validate(['occupancy_id' => ['sometimes', 'integer', 'min:1']]);
        $stay = $this->portal->currentStay($request->user('web'),
            occupancyId: isset($filters['occupancy_id']) ? (int) $filters['occupancy_id'] : null);
        $stay?->setRelation('portalProperty', app(RentalPropertyProfile::class)->current());

        return response()->json(['data' => $stay === null ? null : new MyStayResource($stay)]);
    }

    public function stays(StayIndexRequest $request): AnonymousResourceCollection
    {
        $property = app(RentalPropertyProfile::class)->current();
        $stays = $this->portal->stays($request->user('web'))
            ->orderByDesc('moved_in_at')->orderByDesc('id')
            ->paginate($request->validated('per_page', 15))->withQueryString()
            ->through(fn (TenantStay $stay) => $stay->setRelation('portalProperty', $property));

        return MyStayResource::collection($stays);
    }

    private function profileResponse(Request $request, Tenant $tenant): JsonResponse
    {
        return response()->json(['data' => [
            ...$tenant->only(['id', 'full_name', 'phone_number', 'identity_number', 'hometown']),
            'account' => new AuthUserResource($request->user('web')),
        ]]);
    }
}
