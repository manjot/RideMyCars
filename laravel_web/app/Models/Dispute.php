<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Dispute extends Model
{
    use HasFactory;

    protected $fillable = [
        'dispute_code',
        'user_id',
        'reporter_role',
        'service_type',
        'booking_reference',
        'category',
        'subject',
        'description',
        'evidence_photo_url',
        'contact_email',
        'contact_phone',
        'status',
        'is_within_72h',
        'event_completed_at',
        'deadline_at',
        'admin_notes',
        'admin_response',
        'resolved_at',
    ];

    protected $casts = [
        'is_within_72h' => 'boolean',
        'event_completed_at' => 'datetime',
        'deadline_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function getReporterDisplayNameAttribute(): string
    {
        if ($this->user && !empty($this->user->name)) {
            return $this->user->name;
        }
        if (!empty($this->contact_email)) {
            return $this->contact_email;
        }
        if (!empty($this->contact_phone)) {
            return $this->contact_phone;
        }
        return 'Guest User';
    }

    public static function ensureSupportColumnsExist(): void
    {
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('disputes')) {
                \Illuminate\Support\Facades\Schema::table('disputes', function (\Illuminate\Database\Schema\Blueprint $table) {
                    if (!\Illuminate\Support\Facades\Schema::hasColumn('disputes', 'reporter_role')) {
                        $table->string('reporter_role', 30)->nullable()->after('user_id');
                    }
                    if (!\Illuminate\Support\Facades\Schema::hasColumn('disputes', 'subject')) {
                        $table->string('subject', 255)->nullable()->after('category');
                    }
                    if (!\Illuminate\Support\Facades\Schema::hasColumn('disputes', 'admin_response')) {
                        $table->text('admin_response')->nullable()->after('admin_notes');
                    }
                });
            }
        } catch (\Throwable $e) {
            // Safe fallback
        }
    }

    /**
     * Calculate whether a given date/time is within the 72-hour dispute window.
     */
    public static function checkWithin72Hours(?\DateTimeInterface $completedAt): bool
    {
        if (!$completedAt) {
            return true;
        }

        return now()->diffInHours($completedAt, false) >= -72;
    }
}
