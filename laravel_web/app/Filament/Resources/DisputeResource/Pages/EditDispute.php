<?php

namespace App\Filament\Resources\DisputeResource\Pages;

use App\Filament\Resources\DisputeResource;
use App\Services\NotificationService;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditDispute extends EditRecord
{
    protected static string $resource = DisputeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }

    protected function afterSave(): void
    {
        $record = $this->record;
        if (!$record || !$record->user_id) {
            return;
        }

        if (in_array($record->status, ['resolved', 'closed'], true) && empty($record->resolved_at)) {
            $record->resolved_at = now();
            $record->saveQuietly();
        }

        try {
            $statusLabel = ucwords(str_replace('_', ' ', (string) $record->status));
            $targetRole = in_array(strtolower((string) $record->reporter_role), ['driver', 'chauffeur', 'dispatcher'], true)
                ? 'driver'
                : 'rider';

            $body = "Your support ticket {$record->dispute_code} status is now {$statusLabel}.";
            if (!empty($record->admin_response)) {
                $body .= ' Support reply: ' . $record->admin_response;
            }

            NotificationService::send(
                (int) $record->user_id,
                'support_update',
                "Support Update: {$record->dispute_code}",
                $body,
                null,
                '/notifications',
                [
                    'target_role' => $targetRole,
                    'dispute_id' => $record->id,
                    'dispute_code' => $record->dispute_code,
                    'status' => $record->status,
                ]
            );
        } catch (\Throwable $e) {
            // Non-blocking
        }
    }
}
