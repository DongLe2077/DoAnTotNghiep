<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Tenancy\PropertyWorkspaces;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesTenancySchema;
use Tests\TestCase;

class TenantHometownTest extends TestCase
{
    use CreatesTenancySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenancySchema();
        (require database_path('migrations/2026_11_15_000001_add_property_ownership_foundation.php'))->up();
        config(['tenancy.enabled' => true]);
    }

    public function test_owner_can_create_edit_and_clear_optional_hometown(): void
    {
        [$owner, $headers] = $this->createProperty('A');
        $this->actingAs($owner, 'web');
        $fields = ['full_name' => 'Nguyễn An', 'phone_number' => '0900000000'];
        $oldId = $this->postJson('/api/owner/tenants', $fields, $headers)->assertCreated()->json('data.id');
        $this->getJson('/api/owner/tenants/'.$oldId, $headers)
            ->assertOk()->assertJsonStructure(['data' => ['hometown']])->assertJsonPath('data.hometown', null);

        $created = $this->postJson('/api/owner/tenants', $fields + ['hometown' => '  Bình Định  '], $headers)
            ->assertCreated()->assertJsonPath('data.hometown', 'Bình Định');
        $path = '/api/owner/tenants/'.$created->json('data.id');

        $this->patchJson($path, ['full_name' => 'Nguyễn Văn An'], $headers)->assertOk()
            ->assertJsonPath('data.hometown', 'Bình Định');
        $this->patchJson($path, ['hometown' => 'Huế'], $headers)->assertOk();
        $this->getJson($path, $headers)->assertOk()->assertJsonPath('data.hometown', 'Huế');
        $this->patchJson($path, ['hometown' => str_repeat('ắ', 151)], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('hometown');
        $this->patchJson($path, ['hometown' => null], $headers)->assertOk()->assertJsonPath('data.hometown', null);
        $this->assertDatabaseHas('tenants', ['id' => $created->json('data.id'), 'hometown' => null]);
    }

    public function test_tenant_can_edit_only_own_hometown_in_selected_property(): void
    {
        $member = User::factory()->create();
        [$ownerA, $headersA, $propertyA] = $this->createProperty('A');
        [$ownerB, $headersB, $propertyB] = $this->createProperty('B');
        $fields = ['full_name' => 'Nguyễn An', 'phone_number' => '0900000000'];

        $this->actingAs($ownerA, 'web');
        $tenantA = $this->postJson('/api/owner/tenants', $fields, $headersA)->assertCreated()->json('data.id');
        $neighbor = $this->postJson('/api/owner/tenants', $fields, $headersA)->assertCreated()->json('data.id');
        $this->actingAs($ownerB, 'web');
        $tenantB = $this->postJson('/api/owner/tenants', $fields, $headersB)->assertCreated()->json('data.id');

        DB::table('property_memberships')->insert([
            ['property_id' => $propertyA, 'user_id' => $member->id, 'tenant_id' => $tenantA, 'role' => 'member', 'status' => 'approved'],
            ['property_id' => $propertyB, 'user_id' => $member->id, 'tenant_id' => $tenantB, 'role' => 'member', 'status' => 'approved'],
        ]);

        $path = '/api/tenant/profile';
        $this->actingAs($member, 'web');
        $this->patchJson($path, ['hometown' => '  Đà Nẵng  ', 'tenant_id' => $neighbor, 'property_id' => $propertyB,
            'full_name' => 'Ghi đè', 'phone_number' => '0111111111'], $headersA)->assertOk()
            ->assertJsonPath('data.id', $tenantA)->assertJsonPath('data.hometown', 'Đà Nẵng')
            ->assertJsonPath('data.full_name', 'Nguyễn An')->assertJsonPath('data.phone_number', '0900000000');
        $this->assertDatabaseHas('tenants', ['id' => $neighbor, 'hometown' => null]);
        $this->getJson($path, $headersB)->assertOk()->assertJsonPath('data.id', $tenantB)->assertJsonPath('data.hometown', null);

        $this->patchJson($path, [], $headersA)->assertUnprocessable()->assertJsonValidationErrors('hometown');
        $this->patchJson($path, ['hometown' => ['Huế']], $headersA)->assertUnprocessable()->assertJsonValidationErrors('hometown');
        $this->patchJson($path, ['hometown' => null])->assertStatus(409);
        $this->patchJson($path, ['hometown' => null], $headersA)->assertOk()->assertJsonPath('data.hometown', null);
    }

    public function test_unlinked_member_cannot_edit_a_tenant_profile(): void
    {
        [$owner, $headers, $property] = $this->createProperty('A');
        $tenantId = $this->actingAs($owner, 'web')
            ->postJson('/api/owner/tenants', ['full_name' => 'Nguyễn An', 'phone_number' => '0900000000'], $headers)
            ->assertCreated()->json('data.id');
        $member = User::factory()->create();
        DB::table('property_memberships')->insert([
            'property_id' => $property, 'user_id' => $member->id, 'role' => 'member', 'status' => 'approved',
        ]);

        $this->actingAs($member, 'web')->patchJson('/api/tenant/profile', [
            'hometown' => 'Huế', 'tenant_id' => $tenantId,
        ], $headers)->assertNotFound();
        $this->assertDatabaseHas('tenants', ['id' => $tenantId, 'hometown' => null]);
    }

    private function createProperty(string $name): array
    {
        $owner = User::factory()->create();
        $property = app(PropertyWorkspaces::class)->create($owner, ['name' => $name, 'address' => 'Địa chỉ '.$name])->id;

        return [$owner, ['X-Property-ID' => (string) $property], $property];
    }
}
