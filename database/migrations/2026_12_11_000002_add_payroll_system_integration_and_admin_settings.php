<?php

use App\Support\SystemSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('system_integrations')) {
            $exists = DB::table('system_integrations')->where('system_code', 'payroll')->exists();
            if (! $exists) {
                $rawToken = trim((string) env('PAYROLL_HR3_TOKEN', ''));
                $encryptedToken = $rawToken !== '' ? Crypt::encryptString($rawToken) : '';

                DB::table('system_integrations')->insert([
                    'integration_id' => (string) Str::uuid(),
                    'system_code' => 'payroll',
                    'system_name' => 'Payroll & Benefits System (payroll.djnrmhs.com)',
                    'description' => 'Receives final SPMS/IPCR performance ratings pushed from HR3 for bonuses, step increments, and incentives.',
                    'base_url' => trim((string) env('PAYROLL_API_BASE_URL', 'https://payroll.djnrmhs.com')),
                    'api_key' => $encryptedToken,
                    'timeout' => (int) env('PAYROLL_API_TIMEOUT', 30),
                    'is_active' => true,
                    'last_synced_at' => null,
                    'last_sync_status' => 'idle',
                    'last_sync_message' => 'Awaiting initial performance rating push to Payroll.',
                    'synced_records_count' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if (Schema::hasTable('system_settings')) {
            $defaults = [
                SystemSettings::KEY_NOTIFICATION_EMAILS_ENABLED => '1',
                SystemSettings::KEY_TWO_FACTOR_ENFORCED_ROLES => json_encode(SystemSettings::DEFAULT_TWO_FACTOR_ENFORCED_ROLES),
                SystemSettings::KEY_TWO_FACTOR_REQUIRE_AUTHENTICATOR => '0',
            ];

            foreach ($defaults as $key => $value) {
                if (! DB::table('system_settings')->where('key', $key)->exists()) {
                    DB::table('system_settings')->insert([
                        'key' => $key,
                        'value' => $value,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('system_integrations')) {
            DB::table('system_integrations')->where('system_code', 'payroll')->delete();
        }

        if (Schema::hasTable('system_settings')) {
            DB::table('system_settings')->whereIn('key', [
                SystemSettings::KEY_NOTIFICATION_EMAILS_ENABLED,
                SystemSettings::KEY_TWO_FACTOR_ENFORCED_ROLES,
                SystemSettings::KEY_TWO_FACTOR_REQUIRE_AUTHENTICATOR,
            ])->delete();
        }
    }
};
