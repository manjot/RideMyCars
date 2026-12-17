<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Dispute;
use App\Models\User;
use App\Services\CommissionReportService;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SupportDisputeController extends Controller
{
    /**
     * List the authenticated Rider or Driver's support tickets / disputes.
     */
    public function index(Request $request)
    {
        Dispute::ensureSupportColumnsExist();

        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
        }

        $tickets = Dispute::where(function ($q) use ($user) {
            $q->where('user_id', $user->id);
            if (!empty($user->email)) {
                $q->orWhere('contact_email', $user->email);
            }
        })
            ->orderBy('created_at', 'desc')
            ->limit(50)
            ->get()
            ->map(function (Dispute $d) {
                return [
                    'id' => $d->id,
                    'dispute_code' => $d->dispute_code,
                    'service_type' => $d->service_type,
                    'booking_reference' => $d->booking_reference,
                    'category' => $d->category,
                    'subject' => $d->subject ?: $d->category,
                    'description' => $d->description,
                    'status' => $d->status,
                    'reporter_role' => $d->reporter_role,
                    'admin_response' => $d->admin_response,
                    'evidence_photo_url' => $d->evidence_photo_url
                        ? (str_starts_with($d->evidence_photo_url, 'http') ? $d->evidence_photo_url : asset('storage/' . ltrim($d->evidence_photo_url, '/')))
                        : null,
                    'created_at' => CommissionReportService::formatGhanaDateTime($d->created_at),
                    'resolved_at' => $d->resolved_at ? CommissionReportService::formatGhanaDateTime($d->resolved_at) : null,
                ];
            });

        return response()->json([
            'success' => true,
            'tickets' => $tickets,
            'disputes' => $tickets,
        ]);
    }

    /**
     * Submit a support challenge, question, feedback, or claim from Rider App or Driver App.
     * Automatically appears in Admin -> Disputes & Claims (/admin/disputes).
     */
    public function store(Request $request)
    {
        Dispute::ensureSupportColumnsExist();

        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
        }

        $validated = $request->validate([
            'service_type' => ['nullable', 'string', 'max:50'],
            'category' => ['required', 'string', 'max:120'],
            'subject' => ['nullable', 'string', 'max:255'],
            'booking_reference' => ['nullable', 'string', 'max:100'],
            'description' => ['required', 'string', 'min:5', 'max:5000'],
            'contact_email' => ['nullable', 'email', 'max:190'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'reporter_role' => ['nullable', 'string', 'max:30'],
            'evidence_photo' => ['nullable', 'image', 'max:8192'],
        ]);

        $evidencePath = null;
        if ($request->hasFile('evidence_photo')) {
            $evidencePath = $request->file('evidence_photo')->store('disputes/evidence', 'public');
        }

        $headerRole = strtolower((string) $request->header('X-User-Role', ''));
        $reporterRole = strtolower((string) ($validated['reporter_role'] ?? $headerRole ?: ($user->role === 'driver' ? 'driver' : 'rider')));
        if (!in_array($reporterRole, ['rider', 'driver', 'chauffeur', 'dispatcher', 'customer'], true)) {
            $reporterRole = 'rider';
        }
        if ($reporterRole === 'customer') {
            $reporterRole = 'rider';
        }

        $serviceType = strtolower(trim((string) ($validated['service_type'] ?? 'other')));
        $allowedServiceTypes = ['ride', 'rental', 'chauffeur', 'delivery', 'payment', 'safety', 'account', 'feedback', 'other'];
        if (!in_array($serviceType, $allowedServiceTypes, true)) {
            $serviceType = 'other';
        }

        $code = 'DSP-' . date('Y') . '-' . strtoupper(Str::random(5));
        while (Dispute::where('dispute_code', $code)->exists()) {
            $code = 'DSP-' . date('Y') . '-' . strtoupper(Str::random(5));
        }

        $dispute = Dispute::create([
            'dispute_code' => $code,
            'user_id' => $user->id,
            'reporter_role' => $reporterRole,
            'service_type' => $serviceType,
            'booking_reference' => $validated['booking_reference'] ?? null,
            'category' => trim($validated['category']),
            'subject' => trim((string) ($validated['subject'] ?? $validated['category'])),
            'description' => trim($validated['description']),
            'evidence_photo_url' => $evidencePath,
            'contact_email' => $validated['contact_email'] ?? $user->email ?? 'support@ridemycars.com',
            'contact_phone' => $validated['contact_phone'] ?? $user->phone,
            'status' => 'submitted',
            'is_within_72h' => true,
            'deadline_at' => now()->addHours(72),
        ]);

        // Notify admins of new support/dispute submission
        try {
            $adminIds = User::where('role', 'admin')->pluck('id');
            foreach ($adminIds as $adminId) {
                NotificationService::send(
                    (int) $adminId,
                    'support_ticket_created',
                    "New Support Submission ({$dispute->dispute_code})",
                    ucfirst($reporterRole) . " {$user->name} submitted: {$dispute->subject}",
                    null,
                    "/admin/disputes/{$dispute->id}/edit",
                    ['dispute_id' => $dispute->id, 'dispute_code' => $dispute->dispute_code]
                );
            }
        } catch (\Throwable $e) {
            Log::warning('[SupportDisputeController] Admin notify failed: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => "Your request ({$dispute->dispute_code}) has been submitted to our Support & Claims team.",
            'ticket' => [
                'id' => $dispute->id,
                'dispute_code' => $dispute->dispute_code,
                'service_type' => $dispute->service_type,
                'booking_reference' => $dispute->booking_reference,
                'category' => $dispute->category,
                'subject' => $dispute->subject,
                'description' => $dispute->description,
                'status' => $dispute->status,
                'reporter_role' => $dispute->reporter_role,
                'admin_response' => $dispute->admin_response,
                'created_at' => CommissionReportService::formatGhanaDateTime($dispute->created_at),
            ],
        ], 201);
    }
}
