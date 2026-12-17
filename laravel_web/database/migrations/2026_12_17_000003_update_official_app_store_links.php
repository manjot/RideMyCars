<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('settings')) {
            return;
        }

        $links = [
            'app.ios_link' => ['value' => 'https://apps.apple.com/us/app/ridemycars-cabs-rental-ride/id6811307434', 'label' => 'App - iOS Download Link (Customer)'],
            'app.android_link' => ['value' => 'https://play.google.com/store/apps/details?id=com.ridemycars.app', 'label' => 'App - Android Download Link (Customer)'],
            'rider.ios_url' => ['value' => 'https://apps.apple.com/us/app/ridemycars-cabs-rental-ride/id6811307434', 'label' => 'Customer App - Apple iOS URL'],
            'rider.android_url' => ['value' => 'https://play.google.com/store/apps/details?id=com.ridemycars.app', 'label' => 'Customer App - Google Play URL'],
            'driver.ios_url' => ['value' => 'https://apps.apple.com/us/app/ridemycars-driver-partner/id6811314036', 'label' => 'Driver App - Apple iOS URL'],
            'driver.android_url' => ['value' => 'https://play.google.com/store/apps/details?id=com.ridemycars.driver', 'label' => 'Driver App - Google Play URL'],
        ];

        $now = now();
        foreach ($links as $key => $cfg) {
            DB::table('settings')->updateOrInsert(
                ['key' => $key],
                [
                    'value' => $cfg['value'],
                    'label' => $cfg['label'],
                    'group' => 'App Links',
                    'type' => 'text',
                    'updated_at' => $now,
                ]
            );
        }
    }

    public function down(): void
    {
        // Non-destructive data sync migration
    }
};
