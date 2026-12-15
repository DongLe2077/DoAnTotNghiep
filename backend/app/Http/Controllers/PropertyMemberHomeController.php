<?php

namespace App\Http\Controllers;

use App\Models\RentalProperty;
use App\Services\AppNotifications;
use App\Services\Tenancy\PropertyContext;
use App\Services\TenantPortal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PropertyMemberHomeController extends Controller
{
    public function __invoke(Request $request, PropertyContext $context, TenantPortal $portal, AppNotifications $notifications): JsonResponse
    {
        abort_unless($context->enabled(), 404);
        $property = RentalProperty::query()->findOrFail($context->requireId());
        $member = $request->user('web');
        $linked = $member->tenant_id !== null;
        $stay = $linked ? $portal->currentStay($member, withServices: false) : null;
        $announcement = $notifications->visible($member)
            ->where('type', 'owner_announcement')
            ->whereHas('announcement', fn ($query) => $query->whereIn('audience', ['all', 'members']))
            ->with('announcement:id,title,body')
            ->latest('id')->first()?->announcement;

        return response()->json(['data' => [
            ...$property->only(['id', 'name', 'address', 'contact_name', 'phone', 'email']),
            'has_photo' => (bool) $property->photo_path,
            'rental_status' => ! $linked ? 'unlinked' : ($stay ? 'current' : 'no_current_stay'),
            'current_room' => $stay ? [
                ...$stay->occupancy->room->only(['room_number', 'area_label']),
                'monthly_room_rent' => $stay->occupancy->monthly_rent,
                'moved_in_on' => $stay->moved_in_at->toDateString(),
            ] : null,
            'latest_announcement' => $announcement ? [
                'id' => $announcement->id,
                'title' => $announcement->title,
                'excerpt' => Str::limit(Str::squish($announcement->body), 180),
            ] : null,
        ]]);
    }
}
