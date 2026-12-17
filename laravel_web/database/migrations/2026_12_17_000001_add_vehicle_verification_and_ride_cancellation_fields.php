<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('driver_profiles')) {
            Schema::table('driver_profiles', function (Blueprint $table) {
                if (!Schema::hasColumn('driver_profiles', 'vehicle_category')) {
                    $table->string('vehicle_category', 50)->nullable()->after('driver_type');
                }
                if (!Schema::hasColumn('driver_profiles', 'approved_vehicle_category')) {
                    $table->string('approved_vehicle_category', 50)->nullable()->after('vehicle_category');
                }
                if (!Schema::hasColumn('driver_profiles', 'vehicle_interior_photo')) {
                    $table->string('vehicle_interior_photo', 500)->nullable()->after('vehicle_fitness_rejection_reason');
                }
                if (!Schema::hasColumn('driver_profiles', 'vehicle_exterior_photo')) {
                    $table->string('vehicle_exterior_photo', 500)->nullable()->after('vehicle_interior_photo');
                }
                if (!Schema::hasColumn('driver_profiles', 'vehicle_photos_status')) {
                    $table->string('vehicle_photos_status', 30)->default('pending')->after('vehicle_exterior_photo');
                }
                if (!Schema::hasColumn('driver_profiles', 'vehicle_photos_rejection_reason')) {
                    $table->text('vehicle_photos_rejection_reason')->nullable()->after('vehicle_photos_status');
                }
            });
        }

        if (Schema::hasTable('rides')) {
            Schema::table('rides', function (Blueprint $table) {
                if (!Schema::hasColumn('rides', 'cancelled_by')) {
                    $table->string('cancelled_by', 30)->nullable()->after('cancellation_reason');
                }
                if (!Schema::hasColumn('rides', 'cancelled_at')) {
                    $table->timestamp('cancelled_at')->nullable()->after('cancelled_by');
                }
            });
        }

        if (Schema::hasTable('disputes')) {
            Schema::table('disputes', function (Blueprint $table) {
                if (!Schema::hasColumn('disputes', 'reporter_role')) {
                    $table->string('reporter_role', 30)->nullable()->after('user_id');
                }
                if (!Schema::hasColumn('disputes', 'subject')) {
                    $table->string('subject', 255)->nullable()->after('category');
                }
                if (!Schema::hasColumn('disputes', 'admin_response')) {
                    $table->text('admin_response')->nullable()->after('admin_notes');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('driver_profiles')) {
            Schema::table('driver_profiles', function (Blueprint $table) {
                $cols = array_filter([
                    'vehicle_category',
                    'approved_vehicle_category',
                    'vehicle_interior_photo',
                    'vehicle_exterior_photo',
                    'vehicle_photos_status',
                    'vehicle_photos_rejection_reason',
                ], fn ($c) => Schema::hasColumn('driver_profiles', $c));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('rides')) {
            Schema::table('rides', function (Blueprint $table) {
                $cols = array_filter(['cancelled_by', 'cancelled_at'], fn ($c) => Schema::hasColumn('rides', $c));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('disputes')) {
            Schema::table('disputes', function (Blueprint $table) {
                $cols = array_filter(['reporter_role', 'subject', 'admin_response'], fn ($c) => Schema::hasColumn('disputes', $c));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
