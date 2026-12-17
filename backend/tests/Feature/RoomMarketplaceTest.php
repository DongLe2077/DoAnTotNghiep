<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\User;
use App\Services\Tenancy\PropertyContext;
use App\Services\Tenancy\PropertyWorkspaces;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesCashBookSchema;
use Tests\TestCase;

class RoomMarketplaceTest extends TestCase
{
    use CreatesCashBookSchema;

    private const USER_LISTINGS = '/api/marketplace/listings';

    private const USER_REQUESTS = '/api/marketplace/requests';

    private const OWNER_LISTINGS = '/api/owner/marketplace/listings';

    private const OWNER_REQUESTS = '/api/owner/marketplace/requests';

    private User $owner;

    private User $otherOwner;

    private int $property;

    private int $otherProperty;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 11, 16)->setTime(8, 0));
        $this->createCashBookSchema();
        foreach ([
            '2026_11_09_000001_create_payos_checkout_tables',
            '2026_11_13_000001_create_scheduled_deletions',
            '2026_11_15_000001_add_property_ownership_foundation',
            '2026_11_15_000002_create_property_payment_settings',
            '2026_11_15_000003_scope_catalog_unique_keys',
            '2026_11_16_000001_create_property_onboarding',
            '2026_11_16_000002_create_room_marketplace',
            '2026_12_11_000002_allow_guest_room_viewings',
            '2026_12_12_000001_add_map_coordinates_to_room_listings',
        ] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        config(['tenancy.enabled' => true]);
        $this->owner = User::factory()->create();
        $this->otherOwner = User::factory()->create();
        $this->property = app(PropertyWorkspaces::class)->create($this->owner, ['name' => 'Khu A', 'address' => 'Đường A'])->id;
        $this->otherProperty = app(PropertyWorkspaces::class)->create($this->otherOwner, ['name' => 'Khu B', 'address' => 'Đường B'])->id;
    }

    public function test_public_catalog_filters_hides_and_serves_only_public_photo(): void
    {
        $room = $this->room(2);
        $image = UploadedFile::fake()->createWithContent('room.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO9WcXUAAAAASUVORK5CYII=',
        ));
        $id = $this->actingAs($this->owner)->post(self::OWNER_LISTINGS, $this->listingData() + [
            'room_id' => $room, 'photo' => $image, 'amenities' => 'điều hòa, Wifi',
        ], $this->scope())->assertCreated()->json('data.id');

        $this->actingAs($this->otherOwner)->postJson(self::OWNER_LISTINGS.'/'.$id, $this->listingData(), $this->scope($this->otherProperty))->assertNotFound();
        Auth::guard('web')->logout();
        $this->getJson(self::USER_LISTINGS.'?area=Quan+1&min_price=1900&max_price=2100&people=2')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.spots', 2)
            ->assertJsonMissingPath('data.0.photo_base64')->assertJsonMissingPath('data.0.owner_user_id');
        $this->getJson(self::USER_LISTINGS.'?people=3')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson(self::USER_LISTINGS.'?min_price=2100')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson(self::USER_LISTINGS.'?area=%25')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson(self::USER_LISTINGS.'?'.http_build_query(['keyword' => 'Khu A', 'amenities' => ['Điều hòa', 'Wifi']]))
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson(self::USER_LISTINGS.'?'.http_build_query(['keyword' => 'Phòng A', 'amenities' => ['Wifi', 'Ban công']]))
            ->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson(self::USER_LISTINGS.'?keyword=%25')->assertOk()->assertJsonPath('meta.total', 0);
        $this->get(self::USER_LISTINGS.'/'.$id.'/photo')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->postJson(self::USER_LISTINGS.'/'.$id.'/requests', $this->requestData('viewing'))->assertUnauthorized();

        DB::table('rooms')->where('id', $room)->update(['operational_status' => 'maintenance']);
        $this->getJson(self::USER_LISTINGS.'/'.$id)->assertNotFound();
        DB::table('rooms')->where('id', $room)->update(['operational_status' => 'available']);
        DB::table('scheduled_deletions')->insert([
            'property_id' => $this->property, 'record_type' => 'rooms', 'record_id' => $room,
            'label' => 'Phòng thử', 'records' => json_encode(['rooms' => [$room]]), 'purge_at' => now()->addDays(3),
        ]);
        $this->getJson(self::USER_LISTINGS.'/'.$id)->assertNotFound();

        DB::table('scheduled_deletions')->delete();
        $this->actingAs($this->owner)->deleteJson(self::OWNER_LISTINGS.'/'.$id, [], $this->scope())->assertNoContent();
        $this->get(self::USER_LISTINGS.'/'.$id.'/photo')->assertNotFound();
        $this->get(self::OWNER_LISTINGS.'/'.$id.'/photo', $this->scope())->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($this->otherOwner)->get(self::OWNER_LISTINGS.'/'.$id.'/photo', $this->scope($this->otherProperty))->assertNotFound();
        $this->actingAs($this->owner)->getJson(self::OWNER_LISTINGS, $this->scope())->assertOk()
            ->assertJsonPath('data.0.accepting', false)->assertJsonPath('summary.inactive', 1);
        $this->patchJson(self::OWNER_LISTINGS.'/'.$id.'/publish', [], $this->scope())->assertNoContent();
        $this->get(self::USER_LISTINGS.'/'.$id.'/photo')->assertOk();
    }

    public function test_map_filters_public_rooms_and_stores_only_rounded_approximate_coordinates(): void
    {
        $room = $this->room(2);
        $url = '/api/marketplace/map';
        $this->actingAs($this->owner)->postJson(self::OWNER_LISTINGS, $this->listingData() + [
            'room_id' => $room, 'latitude' => 16.463727,
        ], $this->scope())->assertUnprocessable()->assertJsonValidationErrors(['longitude', 'location_precision']);
        $id = $this->postJson(self::OWNER_LISTINGS, $this->listingData() + [
            'room_id' => $room, 'latitude' => 16.463727, 'longitude' => 107.590921, 'location_precision' => 'approximate',
        ], $this->scope())->assertCreated()->json('data.id');

        Auth::guard('web')->logout();
        $this->getJson($url.'?area=Quan+1&people=2')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.latitude', 16.46)
            ->assertJsonPath('data.0.longitude', 107.59)->assertJsonPath('data.0.location_precision', 'approximate');
        $this->getJson($url.'?people=3')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::USER_LISTINGS.'/'.$id)->assertJsonPath('data.latitude', 16.46);
        $this->assertEquals(16.46, DB::table('room_listings')->where('id', $id)->value('latitude'));

        $this->actingAs($this->owner)->postJson(self::OWNER_LISTINGS.'/'.$id, $this->listingData() + [
            'latitude' => 16.463727, 'longitude' => 107.590921, 'location_precision' => 'exact',
        ], $this->scope())->assertOk();
        $this->getJson($url)->assertJsonPath('data.0.latitude', 16.463727);
        $this->deleteJson(self::OWNER_LISTINGS.'/'.$id, [], $this->scope())->assertNoContent();
        $this->getJson($url)->assertJsonCount(0, 'data');
        $this->postJson(self::OWNER_LISTINGS.'/'.$id, $this->listingData() + [
            'latitude' => null, 'longitude' => null, 'location_precision' => null,
        ], $this->scope())->assertOk();
        $this->getJson(self::USER_LISTINGS)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.latitude', null);
        $this->getJson($url)->assertJsonCount(0, 'data');
    }

    public function test_album_selection_stays_private_until_selected_and_cover_tracks_order(): void
    {
        $migration = require database_path('migrations/2026_11_29_000001_create_room_photos.php');
        $migration->up();
        $room = $this->room(2);
        $listing = $this->listing($room);
        $album = '/api/owner/rooms/'.$room.'/photos';
        $upload = fn () => UploadedFile::fake()->createWithContent('room.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO9WcXUAAAAASUVORK5CYII='
        ));
        $ids = [];
        foreach (range(1, 3) as $index) {
            $ids[] = $this->actingAs($this->owner)->post($album, ['image' => $upload()], $this->scope())->assertCreated()->json('data.id');
        }
        $this->post($album, ['image' => $upload()], $this->scope())->assertUnprocessable();
        $this->getJson($album, $this->scope())->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.public_order', null);
        $this->getJson(self::USER_LISTINGS.'/'.$listing)->assertOk()->assertJsonCount(0, 'data.photos')->assertJsonPath('data.has_photo', false);
        $this->get(self::USER_LISTINGS.'/'.$listing.'/photos/'.$ids[0])->assertNotFound();
        $this->actingAs($this->otherOwner)->getJson($album, $this->scope($this->otherProperty))->assertNotFound();
        $this->deleteJson($album.'/'.$ids[0], [], $this->scope($this->otherProperty))->assertNotFound();

        $this->actingAs($this->owner)->postJson(self::OWNER_LISTINGS.'/'.$listing, $this->listingData() + [
            'public_photo_ids' => $ids[1].','.$ids[0],
        ], $this->scope())->assertOk();
        $this->getJson(self::USER_LISTINGS.'/'.$listing)->assertOk()->assertJsonPath('data.photos.0.id', $ids[1])
            ->assertJsonPath('data.photos.1.id', $ids[0])->assertJsonCount(2, 'data.photos')->assertJsonPath('data.has_photo', true);
        $this->get(self::USER_LISTINGS.'/'.$listing.'/photo')->assertOk();
        $this->get(self::USER_LISTINGS.'/'.$listing.'/photos/'.$ids[2])->assertNotFound();
        $this->get(self::USER_LISTINGS.'/'.$listing.'/photos/'.$ids[1])->assertOk();
        $this->assertDatabaseHas('room_photos', ['id' => $ids[1], 'public_order' => 1]);
        $this->postJson(self::OWNER_LISTINGS.'/'.$listing, $this->listingData() + ['public_photo_ids' => $ids[0].','.$ids[0]], $this->scope())->assertUnprocessable();

        // Old album-only releases did not duplicate a cover into room_listings.
        DB::table('room_listings')->where('id', $listing)->update(['photo_mime' => null, 'photo_base64' => null]);
        $this->getJson(self::USER_LISTINGS.'/'.$listing)->assertOk()->assertJsonPath('data.has_photo', true)->assertJsonCount(2, 'data.photos');
        $this->get(self::USER_LISTINGS.'/'.$listing.'/photo')->assertOk();
        $migration->up();
        $this->assertDatabaseCount('room_photos', 3);

        // A metadata-only edit does not withdraw a chosen album.
        $this->postJson(self::OWNER_LISTINGS.'/'.$listing, $this->listingData(), $this->scope())->assertOk();
        $this->getJson(self::USER_LISTINGS.'/'.$listing)->assertJsonCount(2, 'data.photos');
        $this->deleteJson($album.'/'.$ids[1], [], $this->scope())->assertNoContent();
        $this->getJson(self::USER_LISTINGS.'/'.$listing)->assertJsonPath('data.photos.0.id', $ids[0])->assertJsonCount(1, 'data.photos');
        $this->get(self::USER_LISTINGS.'/'.$listing.'/photos/'.$ids[1])->assertNotFound();
        $this->get(self::USER_LISTINGS.'/'.$listing.'/photo')->assertOk();
        $this->postJson(self::OWNER_LISTINGS.'/'.$listing, $this->listingData() + ['remove_photo' => true], $this->scope())->assertOk();
        $this->getJson(self::USER_LISTINGS.'/'.$listing)->assertJsonCount(0, 'data.photos')->assertJsonPath('data.has_photo', false);
        $this->get(self::USER_LISTINGS.'/'.$listing.'/photo')->assertNotFound();
        $this->assertDatabaseCount('room_photos', 2);
        $this->assertDatabaseHas('room_photos', ['id' => $ids[0], 'public_order' => null]);
    }

    public function test_owner_can_schedule_and_reschedule_guest_viewing_without_a_tenant_account(): void
    {
        $listing = $this->listing($this->room());
        $path = '/api/owner/marketplace/viewings';
        $data = [
            'listing_id' => $listing, 'preferred_at' => '2026-11-16 10:00:00',
            'people' => 1, 'contact_name' => 'Khách thử', 'contact_phone' => '0900000161',
        ];
        $this->actingAs($this->otherOwner)->postJson($path, $data, $this->scope($this->otherProperty))->assertNotFound();
        $id = $this->actingAs($this->owner)->postJson($path, $data, $this->scope())->assertCreated()
            ->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.appointment_at', $data['preferred_at'])->json('data.id');
        $this->assertDatabaseHas('room_requests', ['id' => $id, 'user_id' => null, 'handled_by' => $this->owner->id]);
        $this->postJson($path, $data, $this->scope())->assertConflict();
        $this->getJson(self::OWNER_REQUESTS.'?kind=viewing&sort=upcoming&q=0900000161', $this->scope())->assertOk()
            ->assertJsonPath('data.0.guest_appointment', true)->assertJsonPath('summary.today', 1);
        $this->ownerAction($id, 'propose', ['appointment_at' => '2026-11-17 09:30:00'])->assertOk()
            ->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.appointment_at', '2026-11-17 09:30:00');
        $this->getJson(self::OWNER_REQUESTS.'?kind=viewing', $this->scope())->assertOk()
            ->assertJsonPath('summary.today', 0)->assertJsonPath('summary.tomorrow', 1);
        $this->ownerAction($id, 'cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_viewing_reschedule_and_completed_visit_do_not_reserve_space(): void
    {
        $listing = $this->listing($this->room());
        $user = User::factory()->create(['role' => 'tenant']);
        $other = User::factory()->create(['role' => 'tenant']);
        $id = $this->actingAs($user)->postJson(self::USER_LISTINGS.'/'.$listing.'/requests', $this->requestData('viewing'))
            ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->postJson(self::USER_LISTINGS.'/'.$listing.'/requests', $this->requestData('viewing'))->assertConflict();
        $this->actingAs($other)->putJson(self::USER_REQUESTS.'/'.$id, ['action' => 'cancel'])->assertNotFound();
        $this->getJson(self::USER_REQUESTS)->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($this->otherOwner)->putJson(self::OWNER_REQUESTS.'/'.$id, ['action' => 'confirm'], $this->scope($this->otherProperty))->assertNotFound();
        $this->ownerAction($id, 'propose', ['appointment_at' => '2026-11-21 09:00:00', 'owner_note' => 'Hẹn tại cổng'])
            ->assertOk()->assertJsonPath('data.status', 'proposed');
        $this->actingAs($user)->putJson(self::USER_REQUESTS.'/'.$id, ['action' => 'accept_time'])
            ->assertUnprocessable();
        $this->putJson(self::USER_REQUESTS.'/'.$id, ['action' => 'accept_time', 'confirm_accept_time' => false, 'expected_appointment_at' => '2026-11-21 09:00:00'])
            ->assertUnprocessable();
        $this->putJson(self::USER_REQUESTS.'/'.$id, ['action' => 'accept_time', 'confirm_accept_time' => true, 'expected_appointment_at' => '2026-11-21 10:00:00'])
            ->assertConflict();
        $this->assertDatabaseHas('room_requests', ['id' => $id, 'status' => 'proposed']);
        $this->putJson(self::USER_REQUESTS.'/'.$id, ['action' => 'accept_time', 'confirm_accept_time' => true, 'expected_appointment_at' => '2026-11-21 09:00:00'])
            ->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->ownerAction($id, 'viewed')->assertConflict();
        $this->travelTo(now()->setDate(2026, 11, 21)->setTime(10, 0));
        $this->ownerAction($id, 'viewed')->assertOk()->assertJsonPath('data.status', 'viewed');
        $this->assertSame(
            ['pending', 'proposed', 'confirmed', 'viewed'],
            DB::table('room_request_events')->where('request_id', $id)->orderBy('id')->pluck('status')->all(),
        );
        $this->assertDatabaseHas('room_request_events', [
            'request_id' => $id, 'actor_id' => $user->id, 'status' => 'confirmed', 'appointment_at' => '2026-11-21 09:00:00',
        ]);
        $this->assertDatabaseCount('occupancies', 0);
        $this->getJson(self::USER_LISTINGS.'/'.$listing)->assertOk()->assertJsonPath('data.spots', 1);
    }

    public function test_tenant_can_request_a_new_time_and_contact_the_owner_after_confirmation(): void
    {
        DB::table('rental_properties')->where('id', $this->property)->update(['phone' => '0900000123']);
        $roomId = $this->room();
        $listing = $this->listing($roomId);
        $user = User::factory()->create(['role' => 'tenant']);
        $id = $this->actingAs($user)->postJson(self::USER_LISTINGS.'/'.$listing.'/requests', $this->requestData('viewing'))
            ->assertCreated()->json('data.id');
        $this->getJson(self::USER_REQUESTS)->assertOk()->assertJsonPath('data.0.owner_phone', null);
        $this->ownerAction($id, 'confirm', ['owner_note' => 'Hẹn tại cổng'])->assertOk();
        $this->actingAs($user)->getJson(self::USER_REQUESTS)->assertOk()
            ->assertJsonPath('data.0.owner_phone', '0900000123')
            ->assertJsonPath('data.0.room_number', DB::table('rooms')->where('id', $roomId)->value('room_number'))
            ->assertJsonPath('data.0.property_name', 'Khu A');

        $path = self::USER_REQUESTS.'/'.$id;
        $change = ['action' => 'reschedule', 'preferred_at' => '2026-11-22 10:00:00'];
        $this->actingAs(User::factory()->create(['role' => 'tenant']))->putJson($path, $change)->assertNotFound();
        $this->actingAs($user)->putJson($path, ['action' => 'reschedule', 'preferred_at' => '2026-11-15 10:00:00'])->assertUnprocessable();
        $this->putJson($path, $change)->assertOk()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.preferred_at', $change['preferred_at'])
            ->assertJsonPath('data.appointment_at', null)->assertJsonPath('data.owner_note', null);
        $this->ownerAction($id, 'confirm')->assertOk()->assertJsonPath('data.appointment_at', $change['preferred_at']);
    }

    public function test_move_in_automatically_approves_and_rechecks_room_capacity_before_creating_records(): void
    {
        $listing = $this->listing($this->room());
        $first = User::factory()->create(['role' => 'tenant']);
        $second = User::factory()->create(['role' => 'tenant']);
        $firstRequest = $this->rentalRequest($first, $listing);
        $secondRequest = $this->rentalRequest($second, $listing);
        $this->moveIn($firstRequest)->assertConflict();
        $this->ownerAction($firstRequest, 'accept')->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->ownerAction($secondRequest, 'accept')->assertOk();
        $this->assertDatabaseMissing('property_memberships', ['property_id' => $this->property, 'user_id' => $first->id]);
        $this->assertDatabaseCount('occupancies', 0);
        $this->getJson(self::USER_LISTINGS.'/'.$listing)->assertOk()->assertJsonPath('data.spots', 1);

        $occupancy = $this->moveIn($firstRequest)->assertOk()->assertJsonPath('data.status', 'moved_in')->json('data.occupancy_id');
        $this->moveIn($firstRequest)->assertOk()->assertJsonPath('data.occupancy_id', $occupancy);
        $this->moveIn($secondRequest)->assertConflict();
        $this->assertSame(1, DB::table('room_request_events')->where('request_id', $firstRequest)->where('status', 'moved_in')->count());
        $this->assertDatabaseCount('occupancies', 1);
        $this->assertDatabaseCount('tenants', 1);
        $this->actingAs($this->owner)->getJson('/api/owner/marketplace/requests?kind=rent&status=moved_in', $this->scope())
            ->assertOk()->assertJsonPath('data.0.tenant_name', DB::table('tenants')->value('full_name'));
        $this->assertDatabaseHas('room_requests', ['id' => $firstRequest, 'membership_approved_at_move_in' => true, 'handled_by' => $this->owner->id]);
        $this->assertDatabaseHas('property_memberships', ['property_id' => $this->property, 'user_id' => $first->id, 'role' => 'member', 'status' => 'approved']);
        $this->assertDatabaseMissing('property_memberships', ['property_id' => $this->property, 'user_id' => $second->id]);
        $this->getJson(self::USER_LISTINGS.'/'.$listing)->assertNotFound();
        $this->actingAs($first)->getJson('/api/tenant/invoices', $this->scope())->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_owner_can_confirm_rental_and_move_in_in_one_request(): void
    {
        $listing = $this->listing($this->room());
        $user = User::factory()->create(['role' => 'tenant']);
        $request = $this->rentalRequest($user, $listing);
        $profile = $this->actingAs($this->owner)->postJson('/api/owner/tenants', [
            'full_name' => 'Khách '.$user->id, 'phone_number' => '0905554321',
        ], $this->scope())->assertCreated()->json('data.id');

        $this->getJson(self::OWNER_REQUESTS.'?kind=rent&request_id='.$request, $this->scope())
            ->assertOk()->assertJsonPath('data.0.profile_candidates.0.id', $profile);
        $this->moveIn($request, ['confirm_rental' => true, 'tenant_id' => $profile, 'companion_ids' => [$profile]])
            ->assertUnprocessable();
        $this->assertDatabaseHas('room_requests', ['id' => $request, 'status' => 'new', 'occupancy_id' => null]);
        $this->assertDatabaseMissing('property_memberships', ['user_id' => $user->id]);

        $options = ['confirm_rental' => true, 'tenant_id' => $profile, 'owner_note' => 'Đã bàn giao phòng.'];
        $occupancy = $this->moveIn($request, $options)->assertOk()
            ->assertJsonPath('data.status', 'moved_in')
            ->assertJsonPath('data.owner_note', 'Đã bàn giao phòng.')
            ->json('data.occupancy_id');
        $this->moveIn($request, $options)->assertOk()->assertJsonPath('data.occupancy_id', $occupancy);
        $this->assertDatabaseCount('occupancies', 1);
        $this->assertDatabaseCount('tenants', 1);
        $this->assertDatabaseHas('property_memberships', [
            'property_id' => $this->property, 'user_id' => $user->id, 'tenant_id' => $profile, 'status' => 'approved',
        ]);
        $this->assertDatabaseHas('tenant_stays', ['occupancy_id' => $occupancy, 'tenant_id' => $profile]);
        $this->actingAs($user)->getJson('/api/marketplace/requests')->assertOk()
            ->assertJsonPath('data.0.status', 'moved_in')
            ->assertJsonPath('data.0.occupancy_id', $occupancy);
    }

    public function test_new_move_in_applies_basic_services_and_keeps_the_resident_name(): void
    {
        app(PropertyContext::class)->run($this->property, function () {
            foreach ([
                ['DIEN', 'Điện sinh hoạt', 'kWh', 'metered', '2300'],
                ['NUOC', 'Nước sinh hoạt', 'm³', 'metered', '10000'],
                ['MANG', 'Internet', 'tháng', 'per_room', '80000'],
                ['DIEN_KHAC', 'Điện khu phụ', 'kWh', 'metered', '2500'],
            ] as [$code, $name, $unit, $method, $price]) {
                \App\Models\Service::create([
                    'service_code' => $code, 'name' => $name, 'unit' => $unit,
                    'billing_method' => $method, 'default_unit_price' => $price, 'is_active' => true,
                ]);
            }
        });
        $listing = $this->listing($this->room());
        $tenant = User::factory()->create(['role' => 'tenant']);
        $request = $this->rentalRequest($tenant, $listing);
        $this->actingAs($this->owner);
        $options = ['confirm_rental' => true];
        $stay = $this->moveIn($request, $options)->assertOk()->json('data.occupancy_id');
        $this->moveIn($request, $options)->assertOk()->assertJsonPath('data.occupancy_id', $stay);

        $details = $this->getJson('/api/owner/occupancies/'.$stay, $this->scope())->assertOk()
            ->assertJsonPath('data.members.0.tenant.full_name', 'Khách '.$tenant->id)
            ->assertJsonPath('data.representatives.0.tenant.full_name', 'Khách '.$tenant->id)
            ->assertJsonCount(2, 'data.services')->json('data');
        $services = collect($details['services'])->keyBy('service.service_code');
        $this->assertEqualsCanonicalizing(['DIEN', 'NUOC'], $services->keys()->all());
        $this->assertSame('2300.0000', $services['DIEN']['unit_price']);
        $this->assertSame('10000.0000', $services['NUOC']['unit_price']);
        foreach ($services as $service) {
            $this->assertSame('metered', $service['billing_method']);
            $this->assertSame($details['started_at'], $service['effective_from']);
        }
    }

    public function test_confirming_now_finishes_an_accepted_request_using_the_server_time(): void
    {
        $listing = $this->listing($this->room());
        $user = User::factory()->create(['role' => 'tenant']);
        $request = $this->rentalRequest($user, $listing);
        $this->ownerAction($request, 'accept')->assertOk();

        $url = self::OWNER_REQUESTS.'/'.$request.'/move-in';
        $this->postJson($url, [], $this->scope())->assertUnprocessable()->assertJsonValidationErrors('started_at');
        $this->postJson($url, ['confirm_rental' => true, 'started_at' => now()->addDay()->toDateTimeString()], $this->scope())
            ->assertUnprocessable()->assertJsonValidationErrors('started_at');
        $this->assertDatabaseCount('occupancies', 0);

        $expected = now()->toDateTimeString();
        $saved = $this->postJson($url, ['confirm_rental' => true], $this->scope())->assertOk()
            ->assertJsonPath('data.status', 'moved_in')->assertJsonPath('data.moved_in_at', $expected);
        $id = $saved->json('data.occupancy_id');
        $this->postJson($url, ['confirm_rental' => true], $this->scope())->assertOk()->assertJsonPath('data.occupancy_id', $id);
        $this->assertDatabaseCount('occupancies', 1);
        $this->assertDatabaseHas('tenant_stays', ['occupancy_id' => $id]);
    }

    public function test_sharing_only_publishes_occupied_rooms_that_allow_sharing(): void
    {
        $room = $this->room(2);
        $listing = $this->listing($room);
        $first = User::factory()->create(['role' => 'tenant']);
        $second = User::factory()->create(['role' => 'tenant']);
        $firstRequest = $this->rentalRequest($first, $listing);
        $this->ownerAction($firstRequest, 'accept')->assertOk();
        $occupancy = $this->moveIn($firstRequest)->assertOk()->json('data.occupancy_id');
        $this->getJson(self::USER_LISTINGS.'/'.$listing)->assertNotFound();
        $this->actingAs($this->owner)->postJson(self::OWNER_LISTINGS.'/'.$listing,
            array_replace($this->listingData(), ['sharing' => true]), $this->scope())->assertOk();
        $this->getJson(self::USER_LISTINGS.'/'.$listing)->assertOk()->assertJsonPath('data.spots', 1);
        $secondRequest = $this->rentalRequest($second, $listing);
        $this->ownerAction($secondRequest, 'accept')->assertOk();
        $this->moveIn($secondRequest)->assertOk()->assertJsonPath('data.occupancy_id', $occupancy);
        $this->assertDatabaseCount('occupancies', 1);
        $this->assertDatabaseCount('tenant_stays', 2);
        $this->getJson(self::USER_LISTINGS.'/'.$listing)->assertNotFound();
    }

    public function test_move_in_duplicate_review_and_failed_save_do_not_create_partial_records(): void
    {
        $listing = $this->listing($this->room());
        $user = User::factory()->create(['role' => 'tenant']);
        $request = $this->rentalRequest($user, $listing);
        $profile = $this->actingAs($this->owner)->postJson('/api/owner/tenants', [
            'full_name' => 'Khách '.$user->id, 'phone_number' => '0905554321',
        ], $this->scope())->assertCreated()->json('data.id');
        $this->ownerAction($request, 'accept')->assertOk();
        $this->getJson(self::OWNER_REQUESTS.'?kind=rent&request_id='.$request, $this->scope())
            ->assertOk()->assertJsonPath('data.0.profile_candidates.0.id', $profile);
        $this->moveIn($request)->assertConflict();
        $this->moveIn($request, ['tenant_id' => $profile, 'companion_ids' => [$profile]])->assertUnprocessable();
        $this->assertDatabaseMissing('property_memberships', ['property_id' => $this->property, 'user_id' => $user->id]);
        $this->assertDatabaseCount('occupancies', 0);
        $this->assertDatabaseCount('tenants', 1);
        $this->assertDatabaseHas('tenants', ['id' => $profile, 'phone_number' => '0905554321']);
        $this->moveIn($request, ['tenant_id' => $profile, 'use_request_phone' => true])->assertOk();
        $this->assertDatabaseHas('property_memberships', ['property_id' => $this->property, 'user_id' => $user->id, 'tenant_id' => $profile]);
        $this->assertDatabaseHas('tenants', ['id' => $profile, 'phone_number' => '090000'.str_pad((string) $user->id, 4, '0', STR_PAD_LEFT)]);
    }

    public function test_failed_check_in_rolls_back_new_profile_and_membership(): void
    {
        $listing = $this->listing($this->room());
        $user = User::factory()->create(['role' => 'tenant']);
        $request = $this->rentalRequest($user, $listing);
        $this->ownerAction($request, 'accept')->assertOk();
        $this->mock(\App\Services\TenancyLifecycle::class, function ($tenancy) {
            $tenancy->shouldReceive('checkIn')->once()->andThrow(
                \Illuminate\Validation\ValidationException::withMessages(['started_at' => 'Thời điểm nhận phòng bị trùng.']),
            );
        });
        $this->moveIn($request)->assertUnprocessable()->assertJsonValidationErrors('started_at');
        $this->assertDatabaseHas('room_requests', ['id' => $request, 'status' => 'accepted', 'occupancy_id' => null]);
        $this->assertDatabaseMissing('property_memberships', ['property_id' => $this->property, 'user_id' => $user->id]);
        $this->assertDatabaseCount('occupancies', 0);
        $this->assertDatabaseCount('tenants', 0);
        $this->assertDatabaseCount('rental_groups', 0);
    }

    public function test_rental_companions_must_queue_for_this_room_without_other_pending_rentals_or_two_active_stays(): void
    {
        $listing = $this->listing($this->room(3));
        $otherListing = $this->listing($this->room(3, 'TEST-MARKET-OTHER'));
        $thirdListing = $this->listing($this->room(3, 'TEST-MARKET-THIRD'));
        $requester = User::factory()->create(['role' => 'tenant']);
        $request = $this->actingAs($requester)->postJson(self::USER_LISTINGS.'/'.$listing.'/requests',
            array_replace($this->requestData('rent'), ['people' => 2]))->assertCreated()->json('data.id');

        $profiles = [];
        foreach (['Cùng phòng', 'Đang chờ phòng khác', 'Không có yêu cầu', 'Đang thuê phòng khác'] as $name) {
            $user = User::factory()->create(['role' => 'tenant']);
            $profile = $this->actingAs($this->owner)->postJson('/api/owner/tenants', [
                'full_name' => $name, 'phone_number' => '0905554321',
            ], $this->scope())->assertCreated()->json('data.id');
            DB::table('property_memberships')->insert([
                'property_id' => $this->property, 'user_id' => $user->id, 'tenant_id' => $profile,
                'role' => 'member', 'status' => 'approved',
            ]);
            $profiles[] = $profile;
            if ($name !== 'Không có yêu cầu') {
                $this->rentalRequest($user, $listing);
            }
            if ($name === 'Đang chờ phòng khác' || $name === 'Đang thuê phòng khác') {
                $otherRequest = $this->rentalRequest($user, $otherListing);
                if ($name === 'Đang thuê phòng khác') {
                    $this->moveIn($otherRequest, ['confirm_rental' => true])->assertOk();
                    $this->moveIn($this->rentalRequest($user, $thirdListing), ['confirm_rental' => true])->assertOk();
                }
            }
        }

        $url = self::OWNER_REQUESTS.'/'.$request.'/companions';
        $this->actingAs($this->owner)->getJson($url, $this->scope())
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $profiles[0]);
        $this->getJson($url.'?q=Không', $this->scope())->assertOk()->assertJsonCount(0, 'data');
        foreach (array_slice($profiles, 1) as $profile) {
            $this->moveIn($request, ['confirm_rental' => true, 'companion_ids' => [$profile]])->assertUnprocessable();
        }
        $occupancy = $this->moveIn($request, ['confirm_rental' => true, 'companion_ids' => [$profiles[0]]])
            ->assertOk()->json('data.occupancy_id');
        $this->assertDatabaseHas('tenant_stays', ['occupancy_id' => $occupancy, 'tenant_id' => $profiles[0]]);
    }

    private function scope(?int $property = null): array
    {
        return ['X-Property-ID' => (string) ($property ?? $this->property), 'Accept' => 'application/json'];
    }

    private function room(int $capacity = 1, string $number = 'TEST-MARKET'): int
    {
        return app(PropertyContext::class)->run($this->property, fn () => Room::create([
            'room_number' => $number, 'capacity' => $capacity,
            'default_monthly_rent' => 2000, 'operational_status' => 'available',
        ])->id);
    }

    private function listingData(): array
    {
        return ['title' => 'Phòng A thử', 'area' => 'Quan 1', 'description' => 'Phòng sáng', 'sharing' => false, 'published' => true];
    }

    private function listing(int $room): int
    {
        return $this->actingAs($this->owner)->postJson(self::OWNER_LISTINGS, $this->listingData() + ['room_id' => $room], $this->scope())
            ->assertCreated()->json('data.id');
    }

    private function requestData(string $kind): array
    {
        return [
            'kind' => $kind, 'people' => 1, 'preferred_at' => '2026-11-20 09:00:00',
            'contact_name' => 'Khách thử', 'contact_phone' => '0900000021',
        ];
    }

    private function rentalRequest(User $user, int $listing): int
    {
        return $this->actingAs($user)->postJson(self::USER_LISTINGS.'/'.$listing.'/requests', array_replace($this->requestData('rent'), [
            'contact_name' => 'Khách '.$user->id, 'contact_phone' => '090000'.str_pad((string) $user->id, 4, '0', STR_PAD_LEFT),
        ]))
            ->assertCreated()->json('data.id');
    }

    private function ownerAction(int $id, string $action, array $data = [])
    {
        return $this->actingAs($this->owner)->putJson(self::OWNER_REQUESTS.'/'.$id, $data + ['action' => $action], $this->scope());
    }

    private function moveIn(int $id, array $profile = [])
    {
        return $this->actingAs($this->owner)->postJson(self::OWNER_REQUESTS.'/'.$id.'/move-in', [
            'started_at' => now()->toDateTimeString(),
        ] + $profile, $this->scope());
    }
}
