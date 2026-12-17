<?php

namespace App\Http\Controllers;

use App\Models\DriverProfile;
use App\Models\PackageDelivery;
use App\Models\RideAssignment;
use App\Models\User;
use App\Services\CommissionReportService;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class DeliveryTrackerController extends Controller
{
    /**
     * Get Live Delivery Tracker data — PACKAGE DELIVERIES ONLY (never regular rides).
     */
    public function getData(Request $request)
    {
        $cachedData = Cache::remember('delivery_tracker_live_data_v2', 3, function () {
            $orders = collect();

            if (Schema::hasTable('package_deliveries')) {
                $deliveries = PackageDelivery::with(['customer', 'courier', 'courierProfile'])
                    ->orderBy('created_at', 'desc')
                    ->limit(200)
                    ->get();

                $orders = $deliveries->map(function (PackageDelivery $delivery) {
                    $fare = (float) ($delivery->total_price ?? 0);
                    $platformFee = (float) ($delivery->service_fee > 0 ? $delivery->service_fee : round($fare * 0.15, 2));
                    $driverPayout = round(max(0, $fare - $platformFee), 2);

                    $statusRaw = strtolower((string) ($delivery->delivery_status ?? 'pending'));
                    $statusLabel = 'PENDING PICKUP';
                    $badgeColor = 'amber';
                    $isDelayed = false;

                    if (in_array($statusRaw, ['delivered', 'completed'], true)) {
                        $statusLabel = 'COMPLETED';
                        $badgeColor = 'emerald';
                    } elseif ($statusRaw === 'cancelled') {
                        $statusLabel = 'CANCELLED';
                        $badgeColor = 'rose';
                    } elseif (in_array($statusRaw, ['parcel_picked_up', 'in_transit', 'arrived_at_destination'], true)) {
                        $statusLabel = 'IN-TRANSIT';
                        $badgeColor = 'brand';
                    } elseif (in_array($statusRaw, ['pending', 'searching', 'courier_assigned', 'courier_accepted', 'going_to_pickup', 'arrived_at_pickup'], true)) {
                        // Flag as delayed if pending pickup for > 45 minutes
                        if ($delivery->created_at && $delivery->created_at->diffInMinutes(now()) > 45 && !in_array($statusRaw, ['delivered', 'completed', 'cancelled'], true)) {
                            $isDelayed = true;
                            $statusLabel = 'DELAYED';
                            $badgeColor = 'rose';
                        } else {
                            $statusLabel = 'PENDING PICKUP';
                            $badgeColor = 'amber';
                        }
                    }

                    $pickupLat = (float) ($delivery->pickup_lat ?? 5.6037);
                    $pickupLng = (float) ($delivery->pickup_lng ?? -0.1870);
                    $dropoffLat = (float) ($delivery->dropoff_lat ?? 5.6350);
                    $dropoffLng = (float) ($delivery->dropoff_lng ?? -0.1620);

                    // Use real live courier GPS when available; otherwise pickup coordinates
                    $courierProfile = $delivery->courierProfile;
                    $currentLat = ($courierProfile && $courierProfile->current_lat)
                        ? (float) $courierProfile->current_lat
                        : ($statusLabel === 'COMPLETED' ? $dropoffLat : $pickupLat);
                    $currentLng = ($courierProfile && $courierProfile->current_lng)
                        ? (float) $courierProfile->current_lng
                        : ($statusLabel === 'COMPLETED' ? $dropoffLng : $pickupLng);

                    $distanceKm = $this->haversineKm($pickupLat, $pickupLng, $dropoffLat, $dropoffLng);
                    $estimatedMinutes = max(5, (int) round(($distanceKm / 25.0) * 60));

                    $currencySymbol = strtoupper((string) ($delivery->currency ?? 'GHS')) === 'USD' ? '$' : 'GH₵';
                    $podPhotoUrl = $delivery->pod_photo_url
                        ? (str_starts_with($delivery->pod_photo_url, 'http') ? $delivery->pod_photo_url : asset('storage/' . ltrim($delivery->pod_photo_url, '/')))
                        : null;
                    $podSigUrl = $delivery->pod_signature_url
                        ? (str_starts_with($delivery->pod_signature_url, 'http') ? $delivery->pod_signature_url : asset('storage/' . ltrim($delivery->pod_signature_url, '/')))
                        : null;

                    $specialHandling = is_array($delivery->special_handling)
                        ? implode(', ', $delivery->special_handling)
                        : ($delivery->special_handling ?? '');

                    return [
                        'id' => $delivery->id,
                        'digital_receipt_code' => $delivery->delivery_code ?: ('DEL-' . str_pad((string) $delivery->id, 5, '0', STR_PAD_LEFT)),
                        'status_raw' => $statusRaw,
                        'status_label' => $statusLabel,
                        'badge_color' => $badgeColor,
                        'is_delayed' => $isDelayed,
                        'vehicle_type' => $delivery->delivery_type ?: 'Package Delivery',
                        'delivery_type' => $delivery->delivery_type ?: 'Instant',
                        'schedule_mode' => $delivery->schedule_mode ?: 'now',
                        'elapsed_time' => $delivery->created_at ? $delivery->created_at->diffForHumans(null, true) : '0m',
                        'created_at_ghana' => CommissionReportService::formatGhanaDateTime($delivery->created_at),
                        'estimated_minutes' => $estimatedMinutes,
                        'distance_km' => round($distanceKm, 1),

                        // Package Details
                        'package' => [
                            'category' => $delivery->package_category ?: 'Standard Parcel',
                            'description' => $delivery->package_description ?: 'No description provided',
                            'size' => $delivery->package_size ?: 'Medium',
                            'weight_kg' => $delivery->package_weight_kg !== null ? (float) $delivery->package_weight_kg : null,
                            'quantity' => (int) ($delivery->quantity ?? 1),
                            'declared_value' => $delivery->declared_value !== null ? (float) $delivery->declared_value : null,
                            'has_prescription' => (bool) $delivery->has_prescription,
                            'special_handling' => $specialHandling,
                            'delivery_otp' => $delivery->delivery_otp,
                            'inspection_status' => strtoupper((string) ($delivery->inspection_status ?? 'PENDING')),
                        ],

                        // Participants
                        'merchant_account' => $delivery->customer?->name ?: ($delivery->sender_name ?: 'Package Sender'),
                        'sender' => [
                            'name' => $delivery->sender_name ?: ($delivery->customer?->name ?: 'Sender'),
                            'phone' => $delivery->sender_phone ?: ($delivery->customer?->phone ?: 'N/A'),
                            'address' => $delivery->sender_address ?: $delivery->pickup_location,
                        ],
                        'receiver' => [
                            'name' => $delivery->recipient_name ?: 'Recipient',
                            'phone' => $delivery->recipient_phone ?: 'N/A',
                            'address' => $delivery->recipient_address ?: $delivery->dropoff_location,
                        ],

                        // Locations
                        'pickup_location' => $delivery->pickup_location,
                        'dropoff_location' => $delivery->dropoff_location,
                        'pickup_lat' => $pickupLat,
                        'pickup_lng' => $pickupLng,
                        'dropoff_lat' => $dropoffLat,
                        'dropoff_lng' => $dropoffLng,
                        'current_lat' => $currentLat,
                        'current_lng' => $currentLng,

                        // Financial Split (15% / 85%)
                        'currency_symbol' => $currencySymbol,
                        'gross_fare' => number_format($fare, 2),
                        'platform_fee_15' => number_format($platformFee, 2),
                        'driver_payout_85' => number_format($driverPayout, 2),
                        'payment_method' => strtoupper((string) ($delivery->payment_method ?? 'CASH')),
                        'payment_status' => strtoupper((string) ($delivery->payment_status ?? 'PENDING')),

                        // Proof of Delivery
                        'pod' => [
                            'photo_url' => $podPhotoUrl,
                            'signature_url' => $podSigUrl,
                            'timestamp' => $delivery->pod_timestamp ? CommissionReportService::formatGhanaDateTime($delivery->pod_timestamp, 'M d, Y H:i') . ' GMT' : null,
                            'status' => strtoupper((string) ($delivery->pod_status ?? ($statusLabel === 'COMPLETED' ? 'VERIFIED' : 'PENDING'))),
                        ],

                        // Assigned Courier Info
                        'driver' => $delivery->courier ? [
                            'id' => $delivery->courier->id,
                            'name' => $delivery->courier->name,
                            'phone' => $delivery->courier->phone ?? 'N/A',
                        ] : null,
                        'notes' => $delivery->delivery_instructions,
                    ];
                });
            }

            // Available couriers/drivers for reassignment
            $availableDrivers = DriverProfile::where('is_live', true)
                ->with('user')
                ->get()
                ->map(function ($dp) {
                    return [
                        'id' => $dp->user_id,
                        'driver_profile_id' => $dp->id,
                        'name' => $dp->user ? $dp->user->name : 'Driver #' . $dp->id,
                        'rating' => $dp->rating ?? 5.0,
                        'vehicle_type' => $dp->vehicle_category_label ?: 'Courier / Driver',
                        'country' => $dp->country,
                        'location' => $dp->service_area ?? 'Accra',
                        'distance' => $dp->is_available ? 'Available Now' : 'On Trip',
                    ];
                });

            return [
                'success' => true,
                'orders' => $orders->values(),
                'available_drivers' => $availableDrivers->values(),
            ];
        });

        return response()->json($cachedData);
    }

    /**
     * Reassign a package delivery order to a new courier/driver.
     */
    public function reassignDriver(Request $request)
    {
        $validated = $request->validate([
            'order_id' => ['required', 'exists:package_deliveries,id'],
            'driver_id' => ['required', 'exists:users,id'],
        ]);

        $delivery = PackageDelivery::with('courier')->findOrFail($validated['order_id']);
        $newDriver = User::findOrFail($validated['driver_id']);
        $newDriverProfile = DriverProfile::where('user_id', $newDriver->id)->first();

        $previousDriverName = $delivery->courier ? $delivery->courier->name : 'Unassigned';

        $delivery->courier_id = $newDriver->id;
        if ($newDriverProfile) {
            $delivery->courier_profile_id = $newDriverProfile->id;
        }
        if (in_array($delivery->delivery_status, ['pending', 'searching'], true)) {
            $delivery->delivery_status = 'courier_assigned';
        }
        $delivery->save();

        // Update/create assignment record
        try {
            if (Schema::hasTable('ride_assignments')) {
                RideAssignment::where('package_delivery_id', $delivery->id)
                    ->whereIn('status', ['pending', 'offered'])
                    ->update(['status' => 'reassigned']);

                RideAssignment::create([
                    'package_delivery_id' => $delivery->id,
                    'driver_id' => $newDriver->id,
                    'status' => 'accepted',
                    'assigned_at' => now(),
                    'responded_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            // Safe fallback
        }

        // Notify assigned courier
        try {
            NotificationService::send(
                $newDriver->id,
                'delivery_request',
                'Package Delivery Assigned',
                "Admin assigned package delivery {$delivery->delivery_code} ({$delivery->pickup_location} → {$delivery->dropoff_location}) to you.",
                null,
                '/driver/dashboard',
                [
                    'target_role' => 'driver',
                    'package_delivery_id' => $delivery->id,
                    'delivery_code' => $delivery->delivery_code,
                ]
            );
        } catch (\Throwable $e) {
            // Non-blocking
        }

        Cache::forget('delivery_tracker_live_data_v2');

        if (class_exists('\App\Services\ActivityLogService')) {
            \App\Services\ActivityLogService::log(
                'delivery_reassigned',
                "Reassigned Package Delivery {$delivery->delivery_code} (#{$delivery->id}) from {$previousDriverName} to {$newDriver->name}"
            );
        }

        return response()->json([
            'success' => true,
            'message' => "Package Delivery {$delivery->delivery_code} successfully reassigned to {$newDriver->name}.",
            'order' => $delivery,
        ]);
    }

    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);
        return $earthRadius * (2 * atan2(sqrt($a), sqrt(1 - $a)));
    }
}
