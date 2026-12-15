<?php

namespace App\Services\Marketplace;

use App\Models\Room;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;

class RoomListings
{
    private const SPOTS = 'r.capacity - COALESCE(residents.total, 0)';

    private const RENT = 'COALESCE(o.monthly_rent, r.default_monthly_rent)';

    public function search(array $filters): array
    {
        return self::page($this->filtered($filters)->latest('l.id')->paginate(12), $this->data(...));
    }

    public function map(array $filters): array
    {
        $limit = 1000;
        $rows = $this->filtered($filters)->whereNotNull('l.latitude')->whereNotNull('l.longitude')
            ->latest('l.id')->limit($limit + 1)->get();

        return [
            'data' => $rows->take($limit)->map(fn ($row) => [
                'id' => (int) $row->id, 'title' => $row->title, 'area' => $row->area,
                'monthly_rent' => $row->monthly_rent === null ? null : (string) $row->monthly_rent, 'spots' => (int) $row->spots,
                'has_photo' => $row->photo_mime !== null || $row->gallery_cover !== null,
                ...$this->location($row),
            ])->values(),
            'truncated' => $rows->count() > $limit,
        ];
    }

    private function filtered(array $filters): Builder
    {
        $query = $this->visible();
        if (isset($filters['area'])) {
            $query->whereRaw("l.area LIKE ? ESCAPE '!'", [self::likePattern($filters['area'])]);
        }
        if (isset($filters['keyword'])) {
            $pattern = self::likePattern($filters['keyword']);
            $query->where(fn (Builder $match) => $match->whereRaw("l.title LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("p.name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("r.room_number LIKE ? ESCAPE '!'", [$pattern]));
        }
        foreach ($filters['amenities'] ?? [] as $amenity) {
            $query->where(fn (Builder $match) => $match->whereRaw("l.amenities LIKE ? ESCAPE '!'", [self::likePattern($amenity)])
                ->orWhereRaw("l.amenities LIKE ? ESCAPE '!'", [self::likePattern(mb_strtolower($amenity))]));
        }
        if (isset($filters['min_price'])) {
            $query->whereRaw(self::RENT.' >= CAST(? AS DECIMAL(18,2))', [$filters['min_price']]);
        }
        if (isset($filters['max_price'])) {
            $query->whereRaw(self::RENT.' <= CAST(? AS DECIMAL(18,2))', [$filters['max_price']]);
        }
        if (isset($filters['people'])) {
            $query->whereRaw(self::SPOTS.' >= ?', [(int) $filters['people']]);
        }

        return $query;
    }

    private static function likePattern(string $text): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text).'%';
    }

    public function find(int $id): array
    {
        $row = $this->visible()->where('l.id', $id)->first();
        abort_unless($row, 404, 'Tin này hiện không nhận khách.');

        return $this->data($row) + ['photos' => $this->publicAlbum($row)->map(fn ($photo) => [
            'id' => (int) $photo->id, 'illustration' => (bool) $photo->illustration,
        ])->values()->all()];
    }

    /** A public order is an explicit publication choice, not an internal photo. */
    private function publicAlbum(stdClass $listing): \Illuminate\Support\Collection
    {
        if (! $listing->room_id || ! Schema::hasTable('room_photos')) {
            return collect();
        }
        return $this->selectedPhotos((int) $listing->room_id)->limit(3)->get(['id', 'illustration']);
    }

    private function selectedPhotos(int $roomId): Builder
    {
        return DB::table('room_photos')->where('room_id', $roomId)->whereBetween('public_order', [1, 3])
            ->whereIn('mime', ['image/jpeg', 'image/png', 'image/webp'])->orderBy('public_order')->orderBy('id');
    }

    public function albumPhoto(int $id, int $photoId): stdClass
    {
        $listing = $this->visible()->where('l.id', $id)->first();
        abort_unless($listing, 404);
        abort_unless($this->publicAlbum($listing)->contains(fn ($photo) => (int) $photo->id === $photoId), 404);
        $photo = $this->selectedPhotos((int) $listing->room_id)->where('id', $photoId)
            ->first(['mime as photo_mime', 'content as photo_base64']);
        abort_unless($photo, 404);

        return $photo;
    }

    public function photo(int $id, ?int $propertyId = null): stdClass
    {
        $query = $propertyId === null ? $this->visible() : DB::table('room_listings as l')->where('l.property_id', $propertyId);
        $row = $query->where('l.id', $id)->select(['l.id', 'l.room_id', 'l.photo_mime'])->first();
        abort_unless($row, 404);
        if ($row->room_id && Schema::hasTable('room_photos')) {
            $selected = $this->selectedPhotos((int) $row->room_id)->first(['mime as photo_mime', 'content as photo_base64']);
            if ($selected) return $selected;
        }
        abort_unless($row->photo_mime, 404);
        return DB::table('room_listings')->where('id', $id)->first(['photo_mime', 'photo_base64']);
    }

    public function forOwner(int $propertyId, array $filters = []): array
    {
        $query = $this->query()->where('l.property_id', $propertyId);
        if (! empty($filters['accepting'])) {
            $this->available($query)->where('l.published', true);
        }
        if (($filters['q'] ?? '') !== '') {
            $pattern = self::likePattern($filters['q']);
            $query->where(fn (Builder $match) => $match->whereRaw("l.title LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("r.room_number LIKE ? ESCAPE '!'", [$pattern]));
        }
        $active = $this->available(clone $query)->where('l.published', true)->count();
        $page = self::page($query->latest('l.id')->paginate(12), function ($row) {
            $available = $this->roomAvailable($row);

            return $this->data($row) + [
                'room_id' => $row->room_id === null ? null : (int) $row->room_id,
                'published' => (bool) $row->published, 'accepting' => $available && (bool) $row->published,
                'can_publish' => $available,
                'updated_at' => $row->updated_at,
                'public_photo_ids' => $this->publicAlbum($row)->map(fn ($photo) => (int) $photo->id)->values()->all(),
            ];
        });

        $active = min($active, $page['meta']['total']);

        return $page + ['summary' => ['active' => $active, 'inactive' => $page['meta']['total'] - $active]];
    }

    public function save(int $propertyId, array $data, ?int $listingId, ?array $selection = null): int
    {
        return DB::transaction(function () use ($propertyId, $data, $listingId, $selection) {
            $existing = $listingId === null ? null : DB::table('room_listings')
                ->where('property_id', $propertyId)->where('id', $listingId)->lockForUpdate()->first();
            abort_if($listingId !== null && ! $existing, 404);
            $room = Room::query()->where('property_id', $propertyId)->lockForUpdate()->findOrFail($existing ? $existing->room_id : $data['room_id']);
            abort_if($listingId === null && DB::table('room_listings')->where('room_id', $room->id)->exists(), 409,
                'Phòng này đã có tin. Hãy sửa hoặc đăng lại tin hiện có.');
            if ($selection !== null) {
                abort_if(array_key_exists('photo_mime', $data), 422, 'Chọn bộ ảnh hoặc ảnh bìa riêng, không chọn đồng thời.');
                abort_unless(Schema::hasTable('room_photos'), 409, 'Bộ ảnh phòng chưa được cài đặt.');
                $photos = DB::table('room_photos')->where('room_id', $room->id);
                abort_unless(count($selection) <= 3 && count(array_unique($selection)) === count($selection)
                    && (clone $photos)->whereIn('id', $selection)->whereIn('mime', ['image/jpeg', 'image/png', 'image/webp'])->count() === count($selection), 422, 'Hãy chọn tối đa 3 ảnh thuộc đúng phòng này.');
                $data += $this->setAlbum((int) $room->id, $selection);
            } elseif (array_key_exists('photo_mime', $data) && Schema::hasTable('room_photos')) {
                // The old single-cover API is still supported. Explicit replacement/removal
                // withdraws album publication, but never deletes the room's stored photos.
                DB::table('room_photos')->where('room_id', $room->id)->update(['public_order' => null]);
            }
            unset($data['room_id']);
            if ($existing) {
                DB::table('room_listings')->where('id', $existing->id)->update($data + ['updated_at' => now()]);

                return (int) $existing->id;
            }

            return DB::table('room_listings')->insertGetId($data + [
                'property_id' => $propertyId, 'room_id' => $room->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);
    }

    /** Call inside the transaction that locks the room/listing. Keep legacy cover in sync. */
    public function setAlbum(int $roomId, array $selection): array
    {
        $query = DB::table('room_photos')->where('room_id', $roomId);
        (clone $query)->update(['public_order' => null]);
        foreach ($selection as $order => $id) {
            (clone $query)->where('id', $id)->update(['public_order' => $order + 1]);
        }
        $first = $this->selectedPhotos($roomId)->first(['mime', 'content']);
        return ['photo_mime' => $first?->mime, 'photo_base64' => $first?->content];
    }

    public function hide(int $propertyId, int $listingId): void
    {
        $query = DB::table('room_listings')->where('property_id', $propertyId)->where('id', $listingId);
        abort_unless($query->exists(), 404);
        $query->update(['published' => false, 'updated_at' => now()]);
    }

    public function publish(int $propertyId, int $listingId): void
    {
        DB::transaction(function () use ($propertyId, $listingId) {
            $listing = DB::table('room_listings')->where('property_id', $propertyId)->where('id', $listingId)->lockForUpdate()->first();
            abort_unless($listing, 404);
            abort_unless($listing->room_id && Room::query()->whereKey($listing->room_id)->lockForUpdate()->first(), 409, 'Tin không còn phòng liên kết.');
            $row = $this->query()->where('l.property_id', $propertyId)->where('l.id', $listingId)->first();
            abort_unless($row && $this->roomAvailable($row), 409, 'Phòng đang hết chỗ, bảo trì hoặc chờ xóa. Hãy kiểm tra tình trạng phòng.');
            DB::table('room_listings')->where('id', $listingId)->update(['published' => true, 'updated_at' => now()]);
        }, 3);
    }

    /** Begins all request and move-in mutations at the room lock used by the tenancy lifecycle. */
    public function availableUnderLock(stdClass $listing, int $people): array
    {
        abort_unless($listing->room_id, 409, 'Phòng không còn nhận khách.');
        $room = Room::query()->lockForUpdate()->find($listing->room_id);
        abort_unless($room, 409, 'Phòng không còn nhận khách.');
        $row = $this->visible()->where('l.id', $listing->id)->first();
        abort_unless($row && (int) $row->spots >= $people, 409, 'Phòng đã hết chỗ, đang bảo trì hoặc đã ngừng nhận yêu cầu. Hãy làm mới danh sách.');

        return [$room, $row->occupancy_id];
    }

    public static function page($rows, callable $map): array
    {
        return ['data' => $rows->getCollection()->map($map)->all(), 'meta' => [
            'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total(),
        ]];
    }

    private function visible(): Builder
    {
        return $this->available($this->query())->where('l.published', true);
    }

    private function available(Builder $query): Builder
    {
        return $query->where('r.operational_status', 'available')->whereNull('d.id')
            ->whereRaw(self::SPOTS.' > 0')->where(fn ($query) => $query->whereNull('o.id')->orWhere('l.sharing', true));
    }

    private function query(): Builder
    {
        // Other occupants' records never enter the public SELECT list.
        $residents = DB::table('tenant_stays')->whereNull('moved_out_at')
            ->selectRaw('occupancy_id, COUNT(*) AS total')->groupBy('occupancy_id');

        $query = DB::table('room_listings as l')
            ->join('rental_properties as p', 'p.id', '=', 'l.property_id')
            ->leftJoin('rooms as r', fn ($join) => $join->on('r.id', '=', 'l.room_id')->on('r.property_id', '=', 'l.property_id'))
            ->leftJoin('occupancies as o', fn ($join) => $join->on('o.room_id', '=', 'r.id')->whereNull('o.ended_at'))
            ->leftJoinSub($residents, 'residents', 'residents.occupancy_id', '=', 'o.id')
            ->leftJoin('scheduled_deletions as d', fn ($join) => $join->on('d.record_id', '=', 'r.id')
                ->on('d.property_id', '=', 'l.property_id')->where('d.record_type', 'rooms'))
            ->select(['l.id', 'l.title', 'l.area', 'l.area_m2', 'l.description', 'l.amenities', 'l.fee_notes', 'l.photo_mime',
                'l.latitude', 'l.longitude', 'l.location_precision',
                'l.sharing', 'l.published', 'l.room_id', 'l.updated_at', 'p.name as property_name', 'r.room_number',
                'r.capacity', 'r.operational_status', 'o.id as occupancy_id', 'd.id as deletion_id'])
            ->selectRaw(self::SPOTS.' AS spots, '.self::RENT.' AS monthly_rent');
        if (Schema::hasTable('room_photos')) {
            $query->addSelect(['gallery_cover' => DB::table('room_photos')->select('id')->whereColumn('room_id', 'r.id')
                ->whereBetween('public_order', [1, 3])->whereIn('mime', ['image/jpeg', 'image/png', 'image/webp'])
                ->orderBy('public_order')->orderBy('id')->limit(1)]);
        } else {
            $query->selectRaw('NULL AS gallery_cover');
        }
        return $query;
    }

    private function roomAvailable(stdClass $row): bool
    {
        return $row->operational_status === 'available' && $row->deletion_id === null
            && (int) $row->spots > 0 && ($row->occupancy_id === null || $row->sharing);
    }

    private function data(stdClass $row): array
    {
        return [
            'id' => (int) $row->id, 'title' => $row->title, 'area' => $row->area,
            'area_m2' => $row->area_m2 === null ? null : (float) $row->area_m2,
            'description' => $row->description, 'amenities' => $row->amenities, 'fee_notes' => $row->fee_notes,
            'property_name' => $row->property_name, 'room_number' => $row->room_number, 'capacity' => (int) $row->capacity,
            'monthly_rent' => $row->monthly_rent === null ? null : (string) $row->monthly_rent,
            'spots' => max(0, (int) $row->spots), 'sharing' => (bool) $row->sharing,
            'occupied' => $row->occupancy_id !== null, 'has_photo' => $row->photo_mime !== null || $row->gallery_cover !== null,
            ...$this->location($row),
        ];
    }

    private function location(stdClass $row): array
    {
        return [
            'latitude' => $row->latitude === null ? null : (float) $row->latitude,
            'longitude' => $row->longitude === null ? null : (float) $row->longitude,
            'location_precision' => $row->location_precision,
        ];
    }
}
