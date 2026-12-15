<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Services\Marketplace\RoomListings;
use App\Services\Tenancy\PropertyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RoomPhotoController extends Controller
{
    public function __construct(private readonly PropertyContext $context, private readonly RoomListings $listings) {}

    public function index(int $room)
    {
        $this->room($room);
        $this->ready();
        return response()->json(['data' => DB::table('room_photos')->where('room_id', $room)->orderBy('id')->get()
            ->filter(fn ($photo) => in_array($photo->mime, ['image/jpeg', 'image/png', 'image/webp'], true))
            ->map(fn ($photo) => ['id' => (int) $photo->id, 'illustration' => (bool) $photo->illustration,
                'public_order' => $photo->public_order === null ? null : (int) $photo->public_order,
                'preview' => 'data:'.$photo->mime.';base64,'.$photo->content])->values()])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $room)
    {
        $this->ready();
        $request->validate(['image' => ['required', 'image', 'mimetypes:image/jpeg,image/png,image/webp',
            'max:1024', 'dimensions:max_width=4096,max_height=4096']]);
        $file = $request->file('image');
        $id = DB::transaction(function () use ($room, $file) {
            $this->room($room, true);
            $photos = DB::table('room_photos')->where('room_id', $room);
            abort_if($photos->count() >= 3, 422, 'Mỗi phòng có thể lưu tối đa 3 ảnh.');
            return DB::table('room_photos')->insertGetId([
                'room_id' => $room, 'mime' => $file->getMimeType(), 'content' => base64_encode($file->get()),
                'illustration' => false, 'public_order' => null,
            ]);
        }, 3);
        return response()->json(['data' => ['id' => (int) $id]], 201)->header('Cache-Control', 'private, no-store');
    }

    public function destroy(int $room, int $photo)
    {
        $this->ready();
        DB::transaction(function () use ($room, $photo) {
            $this->room($room, true);
            $listing = DB::table('room_listings')->where('property_id', $this->context->requireId())
                ->where('room_id', $room)->lockForUpdate()->first();
            $target = DB::table('room_photos')->where('room_id', $room)->where('id', $photo)->first();
            abort_unless($target, 404);
            DB::table('room_photos')->where('room_id', $room)->where('id', $photo)->delete();
            if ($target->public_order !== null) {
                $remaining = DB::table('room_photos')->where('room_id', $room)->whereBetween('public_order', [1, 3])
                    ->orderBy('public_order')->orderBy('id')->limit(3)->pluck('id')->map(fn ($id) => (int) $id)->all();
                $cover = $this->listings->setAlbum($room, $remaining);
                if ($listing) DB::table('room_listings')->where('id', $listing->id)->update($cover + ['updated_at' => now()]);
            }
        }, 3);
        return response()->noContent();
    }

    private function ready(): void
    {
        abort_unless(Schema::hasTable('room_photos'), 409, 'Bộ ảnh phòng chưa được cài đặt.');
    }

    private function room(int $room, bool $lock = false): Room
    {
        $query = Room::query()->where('property_id', $this->context->requireId());
        if ($lock) $query->lockForUpdate();
        return $query->findOrFail($room);
    }
}

