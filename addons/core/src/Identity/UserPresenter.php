<?php

namespace Sewaka\Core\Identity;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Bentuk JSON pengguna untuk API. PII (email/telepon) disamarkan tanpa izin core.user.view_pii. */
final class UserPresenter
{
    /** Profil milik sendiri (/me, respons login). @return array<string, mixed> */
    public static function self(User $user): array
    {
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $hotels = DB::table('hotels')->whereIn('id', DB::table('user_role_scopes')
            ->where(['user_id' => $user->getKey(), 'status' => 'active'])->where('valid_from', '<=', $now)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $now))->select('hotel_id'))
            ->where('status', 'active')->orderBy('code')->get(['id', 'code', 'name', 'timezone'])
            ->map(fn ($h) => (array) $h)->all();

        return [
            'id' => $user->getKey(),
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'locale' => $user->locale,
            'status' => $user->status,
            'mfa_enabled' => $user->hasMfa(),
            'home_hotel_id' => $user->hotel_id,
            'hotels' => $hotels,
        ];
    }

    /** Baris daftar pengguna untuk admin. @return array<string, mixed> */
    public static function admin(User $user, bool $withPii, ?string $departmentId): array
    {
        return [
            'id' => $user->getKey(),
            'name' => $user->name,
            'username' => $user->username,
            'email' => $withPii ? $user->email : self::mask($user->email),
            'phone' => $withPii ? $user->phone : self::mask($user->phone),
            'employee_external_id' => $user->employee_external_id,
            'user_type' => $user->user_type,
            'status' => $user->status,
            'status_reason' => $user->status_reason,
            'department_id' => $departmentId,
            'mfa_enabled' => $user->hasMfa(),
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'version' => (int) $user->version,
        ];
    }

    public static function mask(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if (str_contains($value, '@')) {
            [$local, $domain] = explode('@', $value, 2);

            return mb_substr($local, 0, 1).str_repeat('*', max(2, mb_strlen($local) - 1)).'@'.$domain;
        }

        return str_repeat('*', max(0, mb_strlen($value) - 3)).mb_substr($value, -3);
    }
}
