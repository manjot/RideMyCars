<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('admin_broadcasts')) {
            Schema::create('admin_broadcasts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('title', 200);
                $table->text('message');
                $table->string('target_group', 40)->default('all'); // all, riders, drivers, chauffeurs, dispatchers
                $table->unsignedInteger('recipients_count')->default(0);
                $table->unsignedInteger('push_sent_count')->default(0);
                $table->string('status', 30)->default('sent');
                $table->timestamps();

                $table->index(['target_group', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_broadcasts');
    }
};
