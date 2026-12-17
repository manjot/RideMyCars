<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AdminBroadcast extends Model
{
    protected $table = 'admin_broadcasts';

    protected $fillable = [
        'sent_by',
        'title',
        'message',
        'target_group',
        'recipients_count',
        'push_sent_count',
        'status',
    ];

    protected $casts = [
        'recipients_count' => 'integer',
        'push_sent_count' => 'integer',
    ];

    public const TARGET_GROUPS = [
        'all' => 'All Users (Riders, Drivers, Chauffeurs & Dispatchers)',
        'riders' => 'Riders / Customers Only',
        'drivers' => 'Drivers Only',
        'chauffeurs' => 'Chauffeurs Only',
        'dispatchers' => 'Dispatchers / Couriers Only',
    ];

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public static function ensureTableExists(): void
    {
        if (!Schema::hasTable('admin_broadcasts')) {
            Schema::create('admin_broadcasts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('title', 200);
                $table->text('message');
                $table->string('target_group', 40)->default('all');
                $table->unsignedInteger('recipients_count')->default(0);
                $table->unsignedInteger('push_sent_count')->default(0);
                $table->string('status', 30)->default('sent');
                $table->timestamps();

                $table->index(['target_group', 'created_at']);
            });
        }
    }
}
