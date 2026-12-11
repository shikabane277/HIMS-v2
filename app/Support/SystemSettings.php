<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Typed accessors for platform-level settings stored in `system_settings`.
 */
final class SystemSettings
{
    public const KEY_NOTIFICATION_EMAILS_ENABLED = 'notification_emails_enabled';

    public const KEY_TWO_FACTOR_ENFORCED_ROLES = 'two_factor_enforced_roles';

    public const KEY_TWO_FACTOR_REQUIRE_AUTHENTICATOR = 'two_factor_require_authenticator';

    public const KEY_AI_INCLUDE_COMMENTS = 'ai_include_comments';

    public const KEY_AI_REDACT_NAMES = 'ai_redact_names';

    public const DEFAULT_TWO_FACTOR_ENFORCED_ROLES = [
        Roles::ADMIN,
        Roles::HR_MANAGER,
        Roles::SUPERVISOR,
    ];

    public static function get(string $key, ?string $default = null): ?string
    {
        if (! Schema::hasTable('system_settings')) {
            return $default;
        }

        $value = DB::table('system_settings')->where('key', $key)->value('value');

        return $value !== null ? (string) $value : $default;
    }

    public static function set(string $key, ?string $value): void
    {
        if (! Schema::hasTable('system_settings')) {
            return;
        }

        DB::table('system_settings')->updateOrInsert(
            ['key' => $key],
            ['value' => $value, 'updated_at' => now()]
        );
    }

    public static function notificationEmailsEnabled(): bool
    {
        return self::get(self::KEY_NOTIFICATION_EMAILS_ENABLED, '1') !== '0';
    }

    /**
     * @return list<string>
     */
    public static function twoFactorEnforcedRoles(): array
    {
        $raw = self::get(self::KEY_TWO_FACTOR_ENFORCED_ROLES);
        if ($raw === null || trim($raw) === '') {
            return self::DEFAULT_TWO_FACTOR_ENFORCED_ROLES;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return self::DEFAULT_TWO_FACTOR_ENFORCED_ROLES;
        }

        return array_values(array_intersect(
            array_map(fn ($r) => Roles::normalize((string) $r) ?? '', $decoded),
            Roles::ALL
        ));
    }

    public static function twoFactorRequireAuthenticator(): bool
    {
        return self::get(self::KEY_TWO_FACTOR_REQUIRE_AUTHENTICATOR, '0') === '1';
    }

    public static function roleRequiresAuthenticator(?string $role): bool
    {
        if (! self::twoFactorRequireAuthenticator()) {
            return false;
        }

        $normalized = Roles::normalize($role);

        return $normalized !== null && in_array($normalized, self::twoFactorEnforcedRoles(), true);
    }

    public static function aiIncludeComments(): bool
    {
        return self::get(self::KEY_AI_INCLUDE_COMMENTS, '0') === '1';
    }

    public static function aiRedactNames(): bool
    {
        return self::get(self::KEY_AI_REDACT_NAMES, '1') !== '0';
    }
}
