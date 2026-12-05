<?php

namespace App\Services\Tenancy;

use App\Models\ScheduledDeletion;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class IntakeProfiles
{
    public function directory(int $propertyId): array
    {
        return DB::table('tenants as t')->leftJoin('property_memberships as m', 'm.tenant_id', '=', 't.id')
            ->where('t.property_id', $propertyId)->orderBy('t.full_name')->orderBy('t.id')
            ->get(['t.id', 't.full_name', 't.phone_number', 'm.user_id'])->all();
    }

    public function candidates(array $directory, int $userId, ?string $name, ?string $phone): array
    {
        $name = Str::lower(Str::squish($name ?? ''));
        $phone = $this->phone($phone);
        $result = [];
        foreach ($directory as $profile) {
            if (($name !== '' && Str::lower(Str::squish($profile->full_name)) === $name) ||
                ($phone !== '' && $this->phone($profile->phone_number) === $phone)) {
                $result[] = [
                    'id' => (int) $profile->id,
                    'full_name' => $profile->full_name,
                    'phone_number' => $profile->phone_number,
                    'linked_to_other_account' => $profile->user_id !== null && (int) $profile->user_id !== $userId,
                ];
            }
        }

        return $result;
    }

    /** The caller owns the property lock and transaction for the intake. */
    public function resolve(int $propertyId, int $userId, ?int $linked, ?string $name, ?string $phone, array $options): Tenant
    {
        $chosen = isset($options['tenant_id']) ? (int) $options['tenant_id'] : $linked;
        $separate = (bool) ($options['create_separate_profile'] ?? false);
        abort_if($linked !== null && $chosen !== $linked, 409, 'Tài khoản đã liên kết với hồ sơ khác.');
        abort_if($chosen !== null && $separate, 422, 'Hãy chọn dùng hồ sơ có sẵn hoặc tạo hồ sơ riêng.');
        if ($chosen === null) {
            $matches = $this->candidates($this->directory($propertyId), $userId, $name, $phone);
            abort_if($matches !== [] && ! $separate, 409, 'Có hồ sơ có thể trùng. Hãy tải lại và đối chiếu trước khi xác nhận.');
            if (blank($name) || blank($phone)) {
                throw ValidationException::withMessages(['tenant_id' => 'Tài khoản chưa có đủ họ tên và số điện thoại. Hãy chọn một hồ sơ đã đối chiếu.']);
            }

            return Tenant::create(['full_name' => trim($name), 'phone_number' => trim($phone)]);
        }

        $tenant = Tenant::query()->where('property_id', $propertyId)->lockForUpdate()->findOrFail($chosen);
        abort_if(DB::table('property_memberships')->where('tenant_id', $chosen)->where('user_id', '!=', $userId)->exists(),
            409, 'Hồ sơ đã liên kết với tài khoản khác.');
        abort_if(ScheduledDeletion::query()->whereJsonContains('records->tenants', $chosen)->exists(),
            409, 'Hồ sơ người thuê đang chờ xóa.');
        if (! empty($options['use_request_phone']) && filled($phone)) {
            $tenant->update(['phone_number' => trim($phone)]);
        }

        return $tenant;
    }

    private function phone(?string $value): string
    {
        $digits = preg_replace('/[^0-9]/', '', $value ?? '');

        return str_starts_with($digits, '84') && strlen($digits) === 11 ? '0'.substr($digits, 2) : $digits;
    }
}
