<?php

namespace App\Http\Controllers;

use App\Services\Marketplace\RoomListings;
use App\Services\Marketplace\RoomRequests;
use App\Services\Tenancy\PropertyContext;
use Illuminate\Http\Request;

class RoomMarketplaceController extends Controller
{
    public function __construct(
        private readonly PropertyContext $context,
        private readonly RoomListings $listings,
        private readonly RoomRequests $requests,
    ) {}

    public function index(Request $request)
    {
        $this->enabled();
        return response()->json($this->listings->search($this->searchFilters($request)));
    }

    public function map(Request $request)
    {
        $this->enabled();
        return response()->json($this->listings->map($this->searchFilters($request)));
    }

    private function searchFilters(Request $request): array
    {
        $filters = $request->validate([
            'area' => ['sometimes', 'string', 'max:150'],
            'keyword' => ['sometimes', 'string', 'max:150'],
            'amenities' => ['sometimes', 'array', 'list', 'max:6'],
            'amenities.*' => ['required', 'string', 'distinct', 'max:40'],
            'min_price' => ['sometimes', 'numeric', 'min:0', 'max:1000000000000'],
            'max_price' => ['sometimes', 'numeric', 'min:0', 'max:1000000000000'],
            'people' => ['sometimes', 'integer', 'between:1,50'],
            'page' => ['sometimes', 'integer', 'between:1,10000'],
        ]);
        abort_if(isset($filters['min_price'], $filters['max_price']) && $filters['min_price'] > $filters['max_price'],
            422, 'Giá thấp nhất phải nhỏ hơn hoặc bằng giá cao nhất.');

        return $filters;
    }

    public function detail(int $id)
    {
        $this->enabled();

        return response()->json(['data' => $this->listings->find($id)]);
    }

    public function photo(int $id)
    {
        $this->enabled();

        return $this->photoResponse($this->listings->photo($id))->header('Cache-Control', 'no-store');
    }

    public function albumPhoto(int $id, int $photoId)
    {
        $this->enabled();
        return $this->photoResponse($this->listings->albumPhoto($id, $photoId))
            ->header('Cache-Control', 'no-store');
    }

    public function ownerPhoto(int $id)
    {
        return $this->photoResponse($this->listings->photo($id, $this->property()))
            ->header('Cache-Control', 'private, no-store');
    }

    private function photoResponse(\stdClass $row)
    {
        $contents = base64_decode($row->photo_base64, true);
        abort_unless($contents && in_array($row->photo_mime, ['image/jpeg', 'image/png', 'image/webp'], true), 404);

        return response($contents, 200, ['Content-Type' => $row->photo_mime]);
    }

    public function ownerListings(Request $request)
    {
        $propertyId = $this->property();
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'between:1,10000'],
            'q' => ['nullable', 'string', 'max:150'],
            'accepting' => ['sometimes', 'boolean'],
        ]);

        return response()->json($this->listings->forOwner($propertyId, $filters));
    }

    public function publishListing(int $id)
    {
        $this->listings->publish($this->property(), $id);

        return response()->noContent();
    }

    public function saveListing(Request $request, ?int $id = null)
    {
        $propertyId = $this->property();
        $data = $request->validate([
            'room_id' => $id === null ? ['required', 'integer', 'exists:rooms,id'] : ['prohibited'],
            'title' => ['required', 'string', 'max:120'],
            'area' => ['required', 'string', 'max:150'],
            'area_m2' => ['nullable', 'numeric', 'between:1,99999'],
            'description' => ['required', 'string', 'max:3000'],
            'fee_notes' => ['nullable', 'string', 'max:500'],
            'amenities' => ['nullable', 'string', 'max:500'],
            'sharing' => ['required', 'boolean'],
            'published' => ['required', 'boolean'],
            'photo' => ['nullable', 'image', 'mimetypes:image/jpeg,image/png,image/webp', 'max:1024', 'dimensions:max_width=4096,max_height=4096'],
            'remove_photo' => ['sometimes', 'boolean'],
            'public_photo_ids' => ['sometimes', 'nullable', 'string', 'regex:/^\d+(,\d+){0,2}$/D'],
            'latitude' => ['nullable', 'required_with:longitude,location_precision', 'numeric', 'between:-85,85'],
            'longitude' => ['nullable', 'required_with:latitude,location_precision', 'numeric', 'between:-180,180'],
            'location_precision' => ['nullable', 'required_with:latitude,longitude', 'in:approximate,exact'],
        ]);
        if (array_key_exists('location_precision', $data) || array_key_exists('latitude', $data) || array_key_exists('longitude', $data)) {
            $data['location_precision'] ??= null;
            $digits = $data['location_precision'] === 'approximate' ? 2 : 6;
            $data['latitude'] = $data['location_precision'] === null ? null : round((float) $data['latitude'], $digits);
            $data['longitude'] = $data['location_precision'] === null ? null : round((float) $data['longitude'], $digits);
        }
        if ($file = $request->file('photo')) {
            $data['photo_mime'] = $file->getMimeType();
            $data['photo_base64'] = base64_encode($file->get());
        } elseif (! empty($data['remove_photo'])) {
            $data['photo_mime'] = null;
            $data['photo_base64'] = null;
        }
        $selection = array_key_exists('public_photo_ids', $data)
            ? array_map('intval', array_filter(explode(',', $data['public_photo_ids'] ?? ''), 'strlen'))
            : null;
        unset($data['photo'], $data['remove_photo'], $data['public_photo_ids']);

        return response()->json(['data' => ['id' => $this->listings->save($propertyId, $data, $id, $selection)]], $id === null ? 201 : 200);
    }

    public function hideListing(int $id)
    {
        $this->listings->hide($this->property(), $id);

        return response()->noContent();
    }

    public function createRequest(Request $request, int $id)
    {
        $this->enabled();
        $data = $request->validate([
            'kind' => ['required', 'in:viewing,rent'],
            'preferred_at' => ['required', 'date_format:Y-m-d H:i:s', 'after:now', 'before_or_equal:'.now()->addMonths(6)->toDateTimeString()],
            'people' => ['required', 'integer', 'between:1,50'],
            'contact_name' => ['required', 'string', 'max:150'],
            'contact_phone' => ['required', 'string', 'regex:/^\+?[0-9]{8,15}$/D'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['preferred_at.after' => 'Hãy chọn ngày giờ trong tương lai.', 'contact_phone.regex' => 'Nhập số điện thoại hợp lệ.']);

        return response()->json(['data' => $this->requests->create($request->user('web'), $id, $data)], 201);
    }

    public function ownRequests(Request $request)
    {
        $this->enabled();
        $request->validate(['page' => ['sometimes', 'integer', 'between:1,10000']]);

        return response()->json($this->requests->forUser($request->user('web')));
    }

    public function userAction(Request $request, int $id)
    {
        $this->enabled();
        $data = $request->validate([
            'action' => ['required', 'in:accept_time,cancel,reschedule'],
            'confirm_accept_time' => ['exclude_unless:action,accept_time', 'required', 'accepted'],
            'expected_appointment_at' => ['exclude_unless:action,accept_time', 'required', 'date_format:Y-m-d H:i:s'],
            'preferred_at' => ['exclude_unless:action,reschedule', 'required', 'date_format:Y-m-d H:i:s', 'after:now', 'before_or_equal:'.now()->addMonths(6)->toDateTimeString()],
        ], [
            'preferred_at.after' => 'Hãy chọn ngày giờ trong tương lai.',
            'confirm_accept_time.required' => 'Hãy tải lại trang và xác nhận giờ hẹn mới.',
            'confirm_accept_time.accepted' => 'Bạn cần chủ động xác nhận giờ hẹn mới.',
            'expected_appointment_at.required' => 'Hãy tải lại trang và xem giờ hẹn mới trước khi xác nhận.',
        ]);

        return response()->json(['data' => $this->requests->userAction($request->user('web'), $id, $data['action'], $data['preferred_at'] ?? null, $data['expected_appointment_at'] ?? null)]);
    }

    public function ownerRequests(Request $request)
    {
        $propertyId = $this->property();
        $filters = $request->validate([
            'kind' => ['sometimes', 'in:viewing,rent'],
            'request_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:pending,confirmed,proposed,viewed,cancelled,no_show,new,discussing,accepted,rejected,withdrawn,moved_in'],
            'q' => ['nullable', 'string', 'max:150'],
            'sort' => ['sometimes', 'in:upcoming'],
            'page' => ['sometimes', 'integer', 'between:1,10000'],
        ]);

        return response()->json($this->requests->forOwner($propertyId, $filters));
    }

    public function createOwnerViewing(Request $request)
    {
        $propertyId = $this->property();
        $data = $request->validate([
            'listing_id' => ['required', 'integer', 'min:1'],
            'preferred_at' => ['required', 'date_format:Y-m-d H:i:s', 'after:now', 'before_or_equal:'.now()->addMonths(6)->toDateTimeString()],
            'people' => ['required', 'integer', 'between:1,50'],
            'contact_name' => ['required', 'string', 'max:150'],
            'contact_phone' => ['required', 'string', 'regex:/^\+?[0-9]{8,15}$/D'],
            'owner_note' => ['nullable', 'string', 'max:500'],
        ], ['preferred_at.after' => 'Hãy chọn ngày giờ trong tương lai.', 'contact_phone.regex' => 'Nhập số điện thoại hợp lệ.']);

        return response()->json(['data' => $this->requests->createOwnerViewing($request->user('web'), $propertyId, $data)], 201);
    }

    public function ownerAction(Request $request, int $id)
    {
        $propertyId = $this->property();
        $data = $request->validate([
            'action' => ['required', 'in:confirm,propose,cancel,viewed,no_show,discuss,accept,reject'],
            'owner_note' => ['nullable', 'string', 'max:500'],
            'appointment_at' => ['required_if:action,propose', 'nullable', 'date_format:Y-m-d H:i:s',
                'after:now', 'before_or_equal:'.now()->addMonths(6)->toDateTimeString()],
        ]);

        return response()->json(['data' => $this->requests->ownerAction($request->user('web'), $propertyId, $id, $data)]);
    }

    public function companionOptions(Request $request, int $id)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'page' => ['sometimes', 'integer', 'between:1,10000'],
            'per_page' => ['sometimes', 'integer', 'between:1,50'],
        ]);
        $options = $this->requests->companionOptions($this->property(), $id, $filters);

        return response()->json([
            'data' => $options->items(),
            'meta' => ['current_page' => $options->currentPage(), 'last_page' => $options->lastPage(), 'total' => $options->total()],
        ]);
    }

    public function moveIn(Request $request, int $id)
    {
        $propertyId = $this->property();
        $data = $request->validate([
            'started_at' => [$request->boolean('confirm_rental') ? 'nullable' : 'required', 'date_format:Y-m-d H:i:s', 'before_or_equal:now'],
            'confirm_rental' => ['sometimes', 'boolean'],
            'owner_note' => ['nullable', 'string', 'max:500'],
            'approve_membership' => ['sometimes', 'boolean'],
            'tenant_id' => ['nullable', 'integer', 'min:1'],
            'create_separate_profile' => ['sometimes', 'boolean'],
            'use_request_phone' => ['sometimes', 'boolean'],
            'companion_ids' => ['sometimes', 'array', 'max:49'],
            'companion_ids.*' => ['required', 'integer', 'distinct', 'exists:tenants,id'],
        ]);
        $data['started_at'] ??= now()->toDateTimeString();

        return response()->json(['data' => $this->requests->moveIn($request->user('web'), $propertyId, $id, $data)]);
    }

    private function enabled(): void
    {
        abort_unless($this->context->enabled(), 404);
    }

    private function property(): int
    {
        $this->enabled();

        return $this->context->requireId();
    }
}
