<?php

namespace App\Filament\Pages;

use App\Models\AdminBroadcast;
use App\Models\DriverProfile;
use App\Models\User;
use App\Services\CommissionReportService;
use App\Services\FcmService;
use App\Services\NotificationService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

class BroadcastMessages extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-megaphone';
    protected static ?string $navigationGroup = 'Communications';
    protected static ?string $navigationLabel = 'Broadcast Messages';
    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.pages.broadcast-messages';

    public string $targetGroup = 'all';
    public string $messageTitle = '';
    public string $messageBody = '';
    public bool $isSending = false;

    public function getTitle(): string
    {
        return 'General Messaging & App Broadcasts';
    }

    public function getMaxContentWidth(): string
    {
        return 'full';
    }

    public function mount(): void
    {
        AdminBroadcast::ensureTableExists();
    }

    /**
     * Resolve recipient users for the selected target group.
     */
    protected function resolveRecipients(string $group)
    {
        return match ($group) {
            'riders' => User::whereIn('role', ['customer', 'rider'])->get(),
            'drivers' => User::where('role', 'driver')
                ->orWhereHas('driverProfile', function ($q) {
                    $q->where(function ($sub) {
                        $sub->whereNull('driver_type')
                            ->orWhereNotIn('driver_type', ['chauffeur', 'dispatcher']);
                    });
                })
                ->get()
                ->unique('id'),
            'chauffeurs' => User::where('role', 'chauffeur')
                ->orWhereHas('driverProfile', function ($q) {
                    $q->where('is_chauffeur', true)
                      ->orWhere('driver_type', 'chauffeur');
                })
                ->get()
                ->unique('id'),
            'dispatchers' => User::where('role', 'dispatcher')
                ->orWhereHas('driverProfile', function ($q) {
                    $q->whereIn('driver_type', ['dispatcher', 'courier']);
                })
                ->get()
                ->unique('id'),
            default => User::where('role', '!=', 'admin')->get(),
        };
    }

    /**
     * Get live audience counts for each target group.
     */
    public function getAudienceCounts(): array
    {
        return [
            'all' => User::where('role', '!=', 'admin')->count(),
            'riders' => User::whereIn('role', ['customer', 'rider'])->count(),
            'drivers' => User::where('role', 'driver')->count(),
            'chauffeurs' => User::where('role', 'chauffeur')
                ->orWhereHas('driverProfile', function ($q) {
                    $q->where('is_chauffeur', true)->orWhere('driver_type', 'chauffeur');
                })
                ->count(),
            'dispatchers' => User::where('role', 'dispatcher')
                ->orWhereHas('driverProfile', function ($q) {
                    $q->whereIn('driver_type', ['dispatcher', 'courier']);
                })
                ->count(),
        ];
    }

    /**
     * Send broadcast message to all matching users as in-app notification + FCM mobile push.
     */
    public function sendBroadcast(): void
    {
        $this->validate([
            'targetGroup' => ['required', 'in:all,riders,drivers,chauffeurs,dispatchers'],
            'messageTitle' => ['required', 'string', 'min:2', 'max:200'],
            'messageBody' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        AdminBroadcast::ensureTableExists();
        $this->isSending = true;

        try {
            $recipients = $this->resolveRecipients($this->targetGroup);
            $targetRole = match ($this->targetGroup) {
                'riders' => 'rider',
                'drivers', 'chauffeurs', 'dispatchers' => 'driver',
                default => 'all',
            };

            $broadcast = AdminBroadcast::create([
                'sent_by' => Auth::id(),
                'title' => trim($this->messageTitle),
                'message' => trim($this->messageBody),
                'target_group' => $this->targetGroup,
                'recipients_count' => $recipients->count(),
                'push_sent_count' => 0,
                'status' => 'sending',
            ]);

            $pushSent = 0;
            foreach ($recipients as $user) {
                // Save in-app notification so it always appears in the mobile app's Notifications screen & polling
                NotificationService::send(
                    $user->id,
                    'admin_broadcast',
                    $broadcast->title,
                    $broadcast->message,
                    null,
                    '/notifications',
                    [
                        'target_role' => $targetRole,
                        'target_group' => $this->targetGroup,
                        'broadcast_id' => $broadcast->id,
                        'is_admin_broadcast' => true,
                    ]
                );

                // Count users who have an FCM token registered
                if (!empty($user->fcm_token) || !empty($user->driverProfile?->fcm_token)) {
                    $pushSent++;
                }
            }

            $broadcast->update([
                'push_sent_count' => $pushSent,
                'status' => 'sent',
            ]);

            $groupLabel = AdminBroadcast::TARGET_GROUPS[$this->targetGroup] ?? ucfirst($this->targetGroup);
            Notification::make()
                ->title('Broadcast Sent Successfully')
                ->body("Delivered to {$recipients->count()} user(s) in {$groupLabel} ({$pushSent} mobile push device(s) targeted).")
                ->success()
                ->send();

            $this->messageTitle = '';
            $this->messageBody = '';
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Failed to Send Broadcast')
                ->body($e->getMessage())
                ->danger()
                ->send();
        } finally {
            $this->isSending = false;
        }
    }

    protected function getViewData(): array
    {
        AdminBroadcast::ensureTableExists();
        $history = AdminBroadcast::with('sender:id,name')
            ->orderBy('created_at', 'desc')
            ->limit(50)
            ->get()
            ->map(function (AdminBroadcast $b) {
                return [
                    'id' => $b->id,
                    'title' => $b->title,
                    'message' => $b->message,
                    'target_group' => $b->target_group,
                    'target_label' => AdminBroadcast::TARGET_GROUPS[$b->target_group] ?? ucfirst($b->target_group),
                    'recipients_count' => $b->recipients_count,
                    'push_sent_count' => $b->push_sent_count,
                    'sent_by' => $b->sender?->name ?? 'Admin',
                    'sent_at' => CommissionReportService::formatGhanaDateTime($b->created_at) . ' GMT',
                ];
            })
            ->toArray();

        return [
            'targetGroups' => AdminBroadcast::TARGET_GROUPS,
            'audienceCounts' => $this->getAudienceCounts(),
            'broadcastHistory' => $history,
        ];
    }
}
