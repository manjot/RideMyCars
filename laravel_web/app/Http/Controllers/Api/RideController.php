<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Ride;
use App\Models\RideAssignment;
use App\Models\RideStop;
use App\Services\NotificationService;
use App\Services\PricingService;
use App\Services\RideAssignmentService;
use App\Services\BackupChauffeurService;
use App\Models\CountryPricing;
use App\Services\CountryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RideController extends Controller
{
    /**
     * List rides for the current authenticated user (rider or driver)
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user() ?: \App\Http\Controllers\Api\DriverApiController::resolveUser($request);
        if (!$user) {
            return response()->json([
                'success' => true,
                'data' => [],
                'rides' => [],
            ]);
        }

        // Include all driver IDs associated with this driver's identity
        $driverUserIds = [$user->id];
        if ($user->role === 'driver' || $user->driverProfile) {
            $matchingIds = \App\Models\User::where('name', $user->name)
                ->orWhere('email', 'like', explode('@', $user->email)[0] . '%')
                ->pluck('id')
                ->toArray();
            $driverUserIds = array_unique(array_merge($driverUserIds, $matchingIds));
        }

        $pricingCache = [];
        $getPricing = function ($country) use (&$pricingCache) {
            $code = strtoupper(trim((string)$country)) ?: 'IND';
            if (!isset($pricingCache[$code])) {
                $pricingCache[$code] = CountryPricing::forCountry($code);
            }
            return $pricingCache[$code];
        };

        $rides = Ride::with(['driver.driverProfile', 'rider', 'vehicle', 'receipt'])
            ->where(function ($q) use ($user, $driverUserIds) {
                $q->where('rider_id', $user->id)
                  ->orWhereIn('driver_id', $driverUserIds)
                  ->orWhereIn('verified_by_driver_id', $driverUserIds);
            })
            ->orderBy('created_at', 'desc')
            ->take(50)
            ->get();

        // Also fetch chauffeur bookings for this user/driver
        $driverBookings = \App\Models\DriverBooking::with(['client', 'driver'])
            ->where(function ($q) use ($user, $driverUserIds) {
                $q->where('client_id', $user->id)
                  ->orWhereIn('driver_id', $driverUserIds)
                  ->orWhereIn('verified_by_driver_id', $driverUserIds);
            })
            ->orderBy('created_at', 'desc')
            ->take(50)
            ->get();

        // Also fetch package deliveries for this user/driver
        $deliveries = \App\Models\PackageDelivery::with(['customer', 'courier'])
            ->where(function ($q) use ($user, $driverUserIds) {
                $q->where('customer_id', $user->id)
                  ->orWhereIn('courier_id', $driverUserIds);
            })
            ->orderBy('created_at', 'desc')
            ->take(50)
            ->get();

        $items = [];

        foreach ($rides as $r) {
            $rawVehicleType = (string)($r->vehicle_type ?? 'Standard');
            $isRental = $r->ride_type === 'rental' 
                || $r->vehicle_id !== null 
                || str_starts_with($rawVehicleType, 'RENTAL_')
                || str_contains(strtolower($rawVehicleType), 'rental')
                || str_starts_with($r->digital_receipt_code ?? '', 'RENT-')
                || str_starts_with($r->digital_receipt_code ?? '', 'RNT-');
            $isChauffeur = str_starts_with($rawVehicleType, 'CHAUFFEUR_');
            $isDelivery = str_starts_with($rawVehicleType, 'DELIVERY_');

            $cleanVehicleType = $rawVehicleType;
            $type = 'ride';

            if ($isRental) {
                $type = 'rental';
                if ($r->vehicle) {
                    $cleanVehicleType = $r->vehicle->year . ' ' . $r->vehicle->make . ' ' . $r->vehicle->model;
                } else {
                    $cleanVehicleType = preg_replace('/^RENTAL_\d+_/', '', $rawVehicleType);
                }
            } elseif ($isChauffeur) {
                $type = 'chauffeur';
                $cleanVehicleType = preg_replace('/^CHAUFFEUR_\d+_/', '', $rawVehicleType);
            } elseif ($isDelivery) {
                $type = 'delivery';
                $cleanVehicleType = preg_replace('/^DELIVERY_/', '', $rawVehicleType);
            }

            $rCountry = $r->driver_country ?? $r->country ?? 'IND';
            $rPricing = $getPricing($rCountry);
            $existingReview = \App\Models\RideReview::where('ride_id', $r->id)
                ->where('type', 'rider_to_driver')
                ->first();

            $items[] = [
                'id' => $r->id,
                'type' => $type,
                'has_review' => (bool) $existingReview,
                'user_rating' => $existingReview ? (int) $existingReview->rating : null,
                'user_review_comment' => $existingReview ? $existingReview->comment : null,
                'booking_code' => $isRental 
                    ? ($r->digital_receipt_code ?: ('RNT-' . $r->id)) 
                    : ($isDelivery ? ('DEL-' . $r->id) : ('RIDE-' . $r->id)),
                'status' => $r->status,
                'start_pin' => $r->start_pin,
                'otp' => $r->start_pin,
                'pin' => $r->start_pin,
                'receipt_id' => $r->receipt_id,
                'digital_receipt_code' => $r->digital_receipt_code ?: ($isRental ? ('RNT-' . $r->id) : ('REC-' . $r->id)),
                'receipt_url' => $r->receipt ? $r->receipt->view_url : url('/receipts/' . ($r->digital_receipt_code ?: ($isRental ? ('RNT-' . $r->id) : ('REC-' . $r->id)))),
                'receipt_download_url' => $r->receipt ? $r->receipt->download_url : url('/receipts/' . ($r->digital_receipt_code ?: ($isRental ? ('RNT-' . $r->id) : ('REC-' . $r->id))) . '/download'),
                'fare' => round((float)($r->total_amount ?? $r->fare ?? 0), 0),
                'paid_amount' => round((float)($r->paid_amount ?? 0), 0),
                'remaining_balance' => round((float)($r->remaining_balance ?? 0), 0),
                'currency_symbol' => $rPricing->currency_symbol,
                'currency_code' => $rPricing->currency_code,
                'country' => $rPricing->country_code,
                'payment_status' => $r->payment_status ?? ($r->status === 'completed' ? 'paid' : 'pending'),
                'pickup_location' => $r->pickup_location,
                'dropoff_location' => $r->dropoff_location,
                'vehicle_type' => $cleanVehicleType,
                'raw_vehicle_type' => $rawVehicleType,
                'pickup_date' => $r->pickup_date ? (\Carbon\Carbon::parse($r->pickup_date)->format('Y-m-d')) : null,
                'pickup_time' => $r->pickup_time,
                'return_date' => $r->return_date ? (\Carbon\Carbon::parse($r->return_date)->format('Y-m-d')) : null,
                'return_time' => $r->return_time,
                'protection_option' => $r->protection_option,
                'fuel_policy' => $r->fuel_policy,
                'vehicle' => $r->vehicle ? [
                    'id' => $r->vehicle->id,
                    'make' => $r->vehicle->make,
                    'model' => $r->vehicle->model,
                    'year' => $r->vehicle->year,
                    'category' => $r->vehicle->category,
                    'image_url' => $r->vehicle->image_url,
                    'daily_rate' => (float)$r->vehicle->daily_rate,
                    'transmission' => $r->vehicle->transmission,
                    'fuel_type' => $r->vehicle->fuel_type,
                    'seats' => $r->vehicle->seats,
                    'license_plate' => $r->vehicle->license_plate,
                ] : null,
                'created_at' => $r->created_at ? $r->created_at->toIso8601String() : null,
                'request_time_formatted' => $r->created_at ? $r->created_at->format('M d, Y • h:i A') : null,
                'request_time_human' => $r->created_at ? $r->created_at->diffForHumans() : null,
                'driver_phone' => $r->driver?->phone ?? $r->driver?->driverProfile?->phone ?? $r->driver_phone,
                'driver_email' => $r->driver?->email ?? $r->driver_email,
                'driver' => $r->driver ? [
                    'id' => $r->driver->id,
                    'name' => $r->driver->name,
                    'email' => $r->driver->email,
                    'phone' => $r->driver->phone ?? $r->driver->driverProfile?->phone ?? $r->driver_phone,
                    'whatsapp' => $r->driver->phone ?? $r->driver->driverProfile?->phone ?? $r->driver_phone,
                    'photo_url' => $r->driver->driverProfile?->photo_url,
                    'rating' => $r->driver->driverProfile ? floatval($r->driver->driverProfile->rating) : 4.9,
                    'vehicle' => $r->driver->driverProfile ? trim($r->driver->driverProfile->vehicle_make . ' ' . $r->driver->driverProfile->vehicle_model) : ($r->vehicle_type ?? 'Executive Sedan'),
                    'plate' => $r->driver->driverProfile?->license_number ?? $r->driver->driverProfile?->vehicle_plate ?? 'REG-8899',
                ] : null,
                'rider' => $r->rider ? [
                    'id' => $r->rider->id,
                    'name' => $r->rider->name,
                    'email' => $r->rider->email,
                ] : null,
                'passenger_name' => $r->passenger_name ?? ($r->rider->name ?? 'Passenger'),
            ];
        }

        foreach ($driverBookings as $db) {
            $dbCountry = $db->country ?? 'IND';
            $dbPricing = $getPricing($dbCountry);
            $cleanName = $db->driver ? $db->driver->name : ($db->car_make_model ?? 'Executive Chauffeur');
            $items[] = [
                'id' => $db->id,
                'type' => 'chauffeur',
                'booking_code' => $db->booking_code ?? ('BK-' . $db->id),
                'status' => $db->booking_status ?? ($db->verification_status === 'driver_verified' ? 'completed' : 'pending'),
                'receipt_id' => $db->receipt_id,
                'digital_receipt_code' => $db->booking_code ?? ('BK-' . $db->id),
                'receipt_url' => $db->receipt ? $db->receipt->view_url : url('/receipts/' . ($db->booking_code ?? ('BK-' . $db->id))),
                'receipt_download_url' => $db->receipt ? $db->receipt->download_url : url('/receipts/' . ($db->booking_code ?? ('BK-' . $db->id)) . '/download'),
                'fare' => round((float)($db->total_price ?? 0), 0),
                'currency_symbol' => $dbPricing->currency_symbol,
                'currency_code' => $dbPricing->currency_code,
                'country' => $dbPricing->country_code,
                'pickup_location' => $db->pickup_location,
                'dropoff_location' => $db->dropoff_location ?? 'As Directed',
                'vehicle_type' => 'Chauffeur: ' . $cleanName,
                'pickup_date' => $db->start_date ? \Carbon\Carbon::parse($db->start_date)->format('Y-m-d') : null,
                'pickup_time' => $db->start_time ?? null,
                'created_at' => $db->created_at ? $db->created_at->toIso8601String() : null,
                'request_time_formatted' => $db->created_at ? $db->created_at->format('M d, Y • h:i A') : null,
                'request_time_human' => $db->created_at ? $db->created_at->diffForHumans() : null,
                'driver_phone' => $db->driver?->phone ?? $db->driver?->driverProfile?->phone,
                'driver_email' => $db->driver?->email,
                'driver' => $db->driver ? [
                    'id' => $db->driver->id,
                    'name' => $db->driver->name,
                    'email' => $db->driver->email,
                    'phone' => $db->driver->phone ?? $db->driver->driverProfile?->phone,
                    'whatsapp' => $db->driver->phone ?? $db->driver->driverProfile?->phone,
                    'photo_url' => $db->driver->driverProfile?->photo_url,
                    'rating' => $db->driver->driverProfile ? floatval($db->driver->driverProfile->rating) : 4.9,
                ] : null,
                'rider' => $db->client ? [
                    'id' => $db->client->id,
                    'name' => $db->client->name,
                    'email' => $db->client->email,
                ] : null,
                'passenger_name' => $db->client->name ?? 'Client',
            ];
        }

        foreach ($deliveries as $del) {
            $delCountry = $del->country ?? 'IND';
            $delPricing = $getPricing($delCountry);
            $items[] = [
                'id' => $del->id,
                'type' => 'delivery',
                'booking_code' => $del->delivery_code ?: ('DEL-' . $del->id),
                'status' => $del->delivery_status ?: 'pending',
                'receipt_id' => $del->receipt_id,
                'digital_receipt_code' => $del->delivery_code ?: ('DEL-' . $del->id),
                'receipt_url' => $del->receipt ? $del->receipt->view_url : url('/receipts/' . ($del->delivery_code ?: ('DEL-' . $del->id))),
                'receipt_download_url' => $del->receipt ? $del->receipt->download_url : url('/receipts/' . ($del->delivery_code ?: ('DEL-' . $del->id)) . '/download'),
                'fare' => round((float)($del->total_price ?? 0), 0),
                'currency_symbol' => $delPricing->currency_symbol,
                'currency_code' => $delPricing->currency_code,
                'country' => $delPricing->country_code,
                'pickup_location' => $del->pickup_location,
                'dropoff_location' => $del->dropoff_location,
                'vehicle_type' => ($del->package_category ?: 'Parcel') . ' (' . ($del->delivery_type ?: 'Standard') . ')',
                'delivery_otp' => $del->delivery_otp,
                'sender_name' => $del->sender_name,
                'recipient_name' => $del->recipient_name,
                'package_size' => $del->package_size,
                'package_weight_kg' => $del->package_weight_kg,
                'pickup_date' => $del->pickup_date ? \Carbon\Carbon::parse($del->pickup_date)->format('Y-m-d') : null,
                'pickup_time' => $del->pickup_time ?? null,
                'created_at' => $del->created_at ? $del->created_at->toIso8601String() : null,
                'request_time_formatted' => $del->created_at ? $del->created_at->format('M d, Y • h:i A') : null,
                'request_time_human' => $del->created_at ? $del->created_at->diffForHumans() : null,
                'driver_phone' => $del->courier?->phone ?? $del->courier?->courierProfile?->phone,
                'driver_email' => $del->courier?->email,
                'courier' => $del->courier ? [
                    'id' => $del->courier->id,
                    'name' => $del->courier->name,
                    'email' => $del->courier->email,
                    'phone' => $del->courier->phone ?? $del->courier->courierProfile?->phone,
                    'whatsapp' => $del->courier->phone ?? $del->courier->courierProfile?->phone,
                ] : null,
                'driver' => $del->courier ? [
                    'id' => $del->courier->id,
                    'name' => $del->courier->name,
                    'email' => $del->courier->email,
                    'phone' => $del->courier->phone ?? $del->courier->courierProfile?->phone,
                    'whatsapp' => $del->courier->phone ?? $del->courier->courierProfile?->phone,
                ] : null,
                'rider' => $del->customer ? [
                    'id' => $del->customer->id,
                    'name' => $del->customer->name,
                    'email' => $del->customer->email,
                ] : null,
                'passenger_name' => $del->sender_name ?: ($del->customer->name ?? 'Sender'),
            ];
        }

        // Sort all trips descending by created_at
        usort($items, function ($a, $b) {
            return strcmp($b['created_at'] ?? '', $a['created_at'] ?? '');
        });

        return response()->json([
            'success' => true,
            'data' => $items,
            'rides' => $items,
        ]);
    }

    /**
     * Get available vehicle categories and pricing matrix for a country.
     */
    public function categories(Request $request): JsonResponse
    {
        $countryCode = $request->query('country') ?? CountryService::getCurrentCountryCode($request);
        $pricing = CountryPricing::forCountry($countryCode);
        $code = strtoupper(trim($pricing->country_code ?? 'USA'));
        $matrix = CountryPricing::getPricingMatrixForCountry($code);

        $isGhana = ($code === 'GHA' || strtoupper(trim($pricing->currency_code ?? '')) === 'GHS');
        $dynamicFactors = \App\Services\DynamicPricingService::calculateDynamicFactors(10.0, 15, $code);
        $surgeMultiplier = (float)($dynamicFactors['multiplier'] ?? 1.0);
        if ($isGhana) {
            $ghanaSurge = PricingService::getGhanaSurgeInfo();
            if (($ghanaSurge['multiplier'] ?? 1.0) > $surgeMultiplier) {
                $surgeMultiplier = (float)$ghanaSurge['multiplier'];
            }
        }
        $surgeInfo = array_merge($dynamicFactors, ['multiplier' => $surgeMultiplier]);

        $categories = [];
        $idx = 0;
        foreach ($matrix as $key => $tier) {
            $base = (float)($tier['base_fare'] ?? $tier['base'] ?? $pricing->ride_base_fare ?: 5.00);
            $perKm = (float)($tier['per_km_rate'] ?? $tier['perKm'] ?? $pricing->ride_per_km_rate ?: 1.50);
            $perMin = (float)($tier['per_minute_rate'] ?? $tier['perMin'] ?? $pricing->ride_per_minute_rate ?: 0.25);
            $minFare = (float)($tier['minimum_fare'] ?? $tier['min'] ?? $pricing->ride_minimum_fare ?: 10.00);
            $mult = (float)($tier['multiplier'] ?? 1.0);

            // Default estimate for 10 km, 15 min
            $sub = ($base + (10.0 * $perKm) + (15.0 * $perMin)) * $mult;
            $estFare = round(max($minFare, $sub * $surgeMultiplier), 0);

            $categories[] = [
                'id' => $tier['slug'] ?? $tier['category_key'] ?? $key,
                'slug' => $tier['slug'] ?? $tier['category_key'] ?? $key,
                'category_key' => $tier['category_key'] ?? $key,
                'name' => $tier['name'] ?? ucfirst($key),
                'icon' => $tier['icon'] ?? '🚗',
                'capacity' => $tier['capacity'] ?? $tier['seats'] ?? '1–4 seats',
                'luggage' => $tier['luggage'] ?? '2 Bags',
                'eta_minutes' => 3 + ($idx * 2),
                'base_fare' => round($base, 0),
                'per_km_rate' => round($perKm, 0),
                'per_minute_rate' => round($perMin, 0),
                'minimum_fare' => round($minFare, 0),
                'multiplier' => $mult,
                'default_fare' => $estFare,
                'default_fare_formatted' => $pricing->currency_symbol . number_format($estFare, 0),
                'description' => $tier['description'] ?? $tier['desc'] ?? '',
                'target' => $tier['target'] ?? ($tier['name'] ?? ''),
            ];
            $idx++;
        }

        return response()->json([
            'success' => true,
            'country_code' => $pricing->country_code,
            'country_name' => $pricing->country_name,
            'currency_symbol' => $pricing->currency_symbol,
            'currency_code' => $pricing->currency_code,
            'surge_info' => $surgeInfo,
            'categories' => $categories,
        ]);
    }

    /**
     * Calculate dynamic trip fare for all categories based on distance/duration/coordinates.
     */
    public function calculatePrice(Request $request): JsonResponse
    {
        $pickupLat = $request->input('pickup_lat');
        $pickupLng = $request->input('pickup_lng');
        $dropoffLat = $request->input('dropoff_lat');
        $dropoffLng = $request->input('dropoff_lng');
        $distanceKm = $request->input('distance_km');
        $durationMin = $request->input('duration_minutes');
        $stopsCount = (int) $request->input('stops_count', 0);
        $country = $request->input('country') ?? CountryService::getCurrentCountryCode($request);

        // If coordinates provided, compute precise distance
        if ($pickupLat !== null && $pickupLng !== null && $dropoffLat !== null && $dropoffLng !== null) {
            $computedDist = RideAssignmentService::haversineDistance(
                (float)$pickupLat,
                (float)$pickupLng,
                (float)$dropoffLat,
                (float)$dropoffLng
            );
            if ($computedDist > 0) {
                $distanceKm = round($computedDist, 2);
            }
        }

        $distanceKm = floatval($distanceKm ?: 10.0);
        // Estimated duration: (distanceKm / 30 km/h) * 60 mins + 5 mins per stop, minimum 5 mins
        if (empty($durationMin)) {
            $durationMin = max(5, intval(round(($distanceKm / 30.0) * 60) + ($stopsCount * 5)));
        } else {
            $durationMin = intval($durationMin);
        }

        $pricing = CountryPricing::forCountry($country);
        $code = strtoupper(trim($pricing->country_code ?? 'USA'));
        $matrix = CountryPricing::getPricingMatrixForCountry($code);

        $isGhana = ($code === 'GHA' || strtoupper(trim($pricing->currency_code ?? '')) === 'GHS');
        $context = [
            'pickup_lat' => $pickupLat,
            'pickup_lng' => $pickupLng,
            'weather' => $request->input('weather'),
            'traffic_level' => $request->input('traffic_level'),
            'demand_level' => $request->input('demand_level'),
        ];
        $dynamicFactors = \App\Services\DynamicPricingService::calculateDynamicFactors($distanceKm, $durationMin, $code, $context);
        $surgeMultiplier = (float)($dynamicFactors['multiplier'] ?? 1.0);
        if ($isGhana) {
            $ghanaSurge = PricingService::getGhanaSurgeInfo();
            if (($ghanaSurge['multiplier'] ?? 1.0) > $surgeMultiplier) {
                $surgeMultiplier = (float)$ghanaSurge['multiplier'];
            }
        }
        $surgeInfo = array_merge($dynamicFactors, ['multiplier' => $surgeMultiplier]);
        $additionalStopFee = (float)($pricing->ride_additional_stop_fee ?: 3.50);

        $results = [];
        $idx = 0;
        foreach ($matrix as $key => $tier) {
            $base = (float)($tier['base_fare'] ?? $tier['base'] ?? $pricing->ride_base_fare ?: 5.00);
            $perKm = (float)($tier['per_km_rate'] ?? $tier['perKm'] ?? $pricing->ride_per_km_rate ?: 1.50);
            $perMin = (float)($tier['per_minute_rate'] ?? $tier['perMin'] ?? $pricing->ride_per_minute_rate ?: 0.25);
            $minFare = (float)($tier['minimum_fare'] ?? $tier['min'] ?? $pricing->ride_minimum_fare ?: 10.00);
            $mult = (float)($tier['multiplier'] ?? 1.0);

            $distFare = round($distanceKm * $perKm, 0);
            $durFare = round($durationMin * $perMin, 0);
            $stopsFee = round(max(0, $stopsCount) * $additionalStopFee, 0);

            $standardSubtotal = round(($base + $distFare + $durFare + $stopsFee) * $mult, 0);
            $surgedSubtotal = round($standardSubtotal * $surgeMultiplier, 0);
            $finalFare = round(max($minFare, $surgedSubtotal), 0);
            $serviceTax = round($finalFare * 0.05, 0);
            $grandTotal = round($finalFare + $serviceTax, 0);

            $results[] = [
                'id' => $tier['slug'] ?? $tier['category_key'] ?? $key,
                'slug' => $tier['slug'] ?? $tier['category_key'] ?? $key,
                'category_key' => $tier['category_key'] ?? $key,
                'name' => $tier['name'] ?? ucfirst($key),
                'icon' => $tier['icon'] ?? '🚗',
                'capacity' => $tier['capacity'] ?? $tier['seats'] ?? '1–4 seats',
                'luggage' => $tier['luggage'] ?? '2 Bags',
                'eta_minutes' => 3 + ($idx * 2),
                'base_fare' => round($base, 0),
                'per_km_rate' => round($perKm, 0),
                'per_minute_rate' => round($perMin, 0),
                'minimum_fare' => round($minFare, 0),
                'multiplier' => $mult,
                'distance_km' => $distanceKm,
                'distance_fare' => $distFare,
                'duration_minutes' => $durationMin,
                'duration_fare' => $durFare,
                'stops_fee' => $stopsFee,
                'subtotal' => $standardSubtotal,
                'fare' => $finalFare,
                'fare_formatted' => $pricing->currency_symbol . number_format($finalFare, 0),
                'tax' => $serviceTax,
                'grand_total' => $grandTotal,
                'grand_total_formatted' => $pricing->currency_symbol . number_format($grandTotal, 0),
                'description' => $tier['description'] ?? $tier['desc'] ?? '',
                'target' => $tier['target'] ?? ($tier['name'] ?? ''),
            ];
            $idx++;
        }

        return response()->json([
            'success' => true,
            'distance_km' => $distanceKm,
            'duration_minutes' => $durationMin,
            'stops_count' => $stopsCount,
            'country_code' => $pricing->country_code,
            'country_name' => $pricing->country_name,
            'currency_symbol' => $pricing->currency_symbol,
            'currency_code' => $pricing->currency_code,
            'pricing_source' => $pricing->pricing_source ?? 'admin_configured',
            'exchange_rate' => (float) ($pricing->exchange_rate ?? 1.0),
            'surge_info' => $surgeInfo,
            'categories' => $results,
        ]);
    }

    /**
     * Book a new ride
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'pickup_location' => 'required|string|max:255',
            'dropoff_location' => 'required|string|max:255',
            'pickup_lat' => 'nullable|numeric',
            'pickup_lng' => 'nullable|numeric',
            'dropoff_lat' => 'nullable|numeric',
            'dropoff_lng' => 'nullable|numeric',
            'vehicle_type' => 'nullable|string|max:100',
            'payment_method' => 'nullable|string|max:50',
            'distance_km' => 'nullable|numeric',
            'duration_minutes' => 'nullable|integer',
            'stops' => 'nullable|array',
            'notes' => 'nullable|string',
            'country' => 'nullable|string|max:50',
        ]);

        $user = $request->user() ?: \App\Http\Controllers\Api\DriverApiController::resolveUser($request);
        if (!$user && $request->filled('rider_id')) {
            $user = \App\Models\User::find($request->input('rider_id'));
        }
        if (!$user && $request->filled('rider_email')) {
            $user = \App\Models\User::where('email', $request->input('rider_email'))->first();
        }
        if (!$user) {
            $user = \App\Models\User::where('role', 'customer')->first() ?: \App\Models\User::first();
        }
        $distanceKm = floatval($request->input('distance_km', 0));
        $durationMin = intval($request->input('duration_minutes', 0));
        $vehicleType = $request->input('vehicle_category') ?: $request->input('vehicle_type', 'Economy');
        $stopsInput = $request->input('stops', []);
        $stopsCount = is_array($stopsInput) ? count($stopsInput) : 0;

        if ($request->filled(['pickup_lat', 'pickup_lng', 'dropoff_lat', 'dropoff_lng'])) {
            $computedDist = RideAssignmentService::haversineDistance(
                (float)$request->pickup_lat,
                (float)$request->pickup_lng,
                (float)$request->dropoff_lat,
                (float)$request->dropoff_lng
            );
            if ($computedDist > 0 && ($distanceKm <= 0 || $distanceKm == 10.0 || $distanceKm == 15.0)) {
                $distanceKm = round($computedDist, 2);
            }
        }

        if ($distanceKm <= 0) {
            $distanceKm = 10.0;
        }

        if ($durationMin <= 0) {
            $durationMin = max(5, intval(round(($distanceKm / 30.0) * 60) + ($stopsCount * 5)));
        }

        $country = $request->input('country')
            ?? CountryService::detectCountryFromLocation(($request->pickup_location ?? '') . ' ' . ($request->dropoff_location ?? ''), $request->pickup_lat, $request->pickup_lng)
            ?? CountryService::getCurrentCountryCode($request)
            ?? 'IND';
        $context = [
            'pickup_lat' => $request->pickup_lat,
            'pickup_lng' => $request->pickup_lng,
            'weather' => $request->input('weather'),
            'traffic_level' => $request->input('traffic_level'),
            'demand_level' => $request->input('demand_level'),
        ];
        $breakdown = PricingService::calculateTripFareWithBreakdown($distanceKm, $durationMin, $vehicleType, $stopsCount, $country, $context);
        $amount = $breakdown['total_fare'];

        $rawMethod = strtolower($request->input('payment_method', 'cash'));
        $isRmcAccount = in_array($rawMethod, ['wallet', 'rmc_account', 'rmc_wallet'], true);
        if ($isRmcAccount) {
            $freshUser = \App\Models\User::find($user->id) ?? $user;
            $availBalance = round((float) ($freshUser->wallet_balance ?? 0.0), 2);
            $headerEmail = trim((string) $request->header('X-User-Email', ''));
            if ($availBalance + 0.01 < round((float) $amount, 2) && $headerEmail !== '') {
                $emailUser = \App\Models\User::where('email', $headerEmail)->first();
                if ($emailUser && round((float) ($emailUser->wallet_balance ?? 0.0), 2) + 0.01 >= round((float) $amount, 2)) {
                    $user = $emailUser;
                    $freshUser = $emailUser;
                    $availBalance = round((float) ($emailUser->wallet_balance ?? 0.0), 2);
                }
            }
            if ($availBalance + 0.01 < round((float) $amount, 2)) {
                $sym = \App\Models\CountryPricing::forCountry($country)->currency_symbol ?? '$';
                return response()->json([
                    'success' => false,
                    'message' => "Insufficient RMC Account balance ({$sym}" . number_format($availBalance, 2) . "). Trip fare is {$sym}" . number_format((float) $amount, 2) . ". Please top up your RMC Account or select another payment method.",
                ], 422);
            }
        }

        $digitalReceipt = 'REC-' . strtoupper(Str::random(8));
        $startPin = str_pad((string) rand(1000, 9999), 4, '0', STR_PAD_LEFT);
        $waitingMinutes = \App\Services\SettingService::getRideWaitingTimeMinutes();
        $expiresAt = now()->addMinutes($waitingMinutes);

        Ride::ensureColumnsExist();

        $ride = Ride::create([
            'rider_id' => $user->id,
            'pickup_location' => $request->pickup_location,
            'pickup_lat' => $request->pickup_lat,
            'pickup_lng' => $request->pickup_lng,
            'dropoff_location' => $request->dropoff_location,
            'dropoff_lat' => $request->dropoff_lat,
            'dropoff_lng' => $request->dropoff_lng,
            'distance_km' => $distanceKm,
            'duration_minutes' => $durationMin,
            'fare' => $amount,
            'total_amount' => $amount,
            'country' => $country,
            'driver_country' => $country,
            'vehicle_type' => $vehicleType,
            'payment_method' => $request->input('payment_method', 'cash'),
            'passenger_name' => $user->name,
            'passenger_phone' => $user->phone ?? 'N/A',
            'notes' => $request->notes,
            'digital_receipt_code' => $digitalReceipt,
            'status' => 'pending',
            'expires_at' => $expiresAt,
            'start_pin' => $startPin,
            'payment_status' => 'pending',
            'backup_chauffeur_enabled' => $request->boolean('backup_chauffeur_enabled', false),
            'driver_assignment_type' => 'primary',
        ]);

        // Save stops if provided
        if (is_array($stopsInput)) {
            $order = 1;
            foreach ($stopsInput as $s) {
                if (!empty($s['location'])) {
                    RideStop::create([
                        'ride_id' => $ride->id,
                        'stop_order' => $order++,
                        'location' => $s['location'],
                        'lat' => $s['lat'] ?? null,
                        'lng' => $s['lng'] ?? null,
                    ]);
                }
            }
        }

        // Initialize payment authorization hold / cash / RMC Account handling
        $isCash = in_array($rawMethod, ['cash', 'cash_direct', 'cash_on_trip', 'cash_payment'], true) || str_contains($rawMethod, 'cash');
        $paymentData = [];

        if ($isRmcAccount) {
            \Illuminate\Support\Facades\DB::transaction(function () use ($user, $ride, $amount, $country) {
                $lockedUser = \App\Models\User::where('id', $user->id)->lockForUpdate()->first();
                if ($lockedUser) {
                    $before = (float) ($lockedUser->wallet_balance ?? 0.0);
                    $after = max(0.0, round($before - (float) $amount, 2));
                    $lockedUser->wallet_balance = $after;
                    $lockedUser->save();

                    $sym = \App\Models\CountryPricing::forCountry($country)->currency_symbol ?? '$';
                    try {
                        \App\Models\WalletTransaction::create([
                            'user_id' => $lockedUser->id,
                            'transaction_ref' => 'WTX-RIDE-' . date('Ymd') . '-' . strtoupper(Str::random(6)),
                            'type' => 'payment',
                            'amount' => $amount,
                            'currency' => $sym,
                            'balance_before' => $before,
                            'balance_after' => $after,
                            'description' => "Paid from RMC Account for Ride #{$ride->id}",
                            'status' => 'completed',
                            'reference_id' => $ride->id,
                            'reference_type' => Ride::class,
                        ]);
                    } catch (\Throwable $we) {
                        \Illuminate\Support\Facades\Log::warning("WalletTransaction log warning: " . $we->getMessage());
                    }
                }
            });

            $ride->update([
                'payment_method' => 'wallet',
                'payment_status' => 'paid',
            ]);
            $paymentData = [
                'requires_payment_hold' => false,
                'payment_method' => 'wallet',
                'is_payment_confirmed' => true,
                'message' => 'Paid from RMC Account balance. Dispatched to nearby drivers.',
            ];
            try {
                \App\Services\NotificationService::notifyRideRequested($ride);
                \App\Services\RideAssignmentService::assignNextDriver($ride);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Ride wallet assignNextDriver error: " . $e->getMessage());
            }
        } elseif ($isCash) {
            $ride->update([
                'payment_method' => 'cash',
                'payment_status' => 'pending_cash',
            ]);
            $paymentData = [
                'requires_payment_hold' => false,
                'payment_method' => 'cash',
                'message' => 'Cash booking created. Dispatched to nearby drivers.',
            ];
            try {
                \App\Services\NotificationService::notifyRideRequested($ride);
                \App\Services\RideAssignmentService::assignNextDriver($ride);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Ride cash assignNextDriver error: " . $e->getMessage());
            }
        } elseif (in_array($rawMethod, ['momo', 'mobile_money', 'momo_pay', 'mtn_momo'], true)) {
            $momoPhone = $request->input('momo_phone', $user->phone ?? '0240000000');
            $momoNet = $request->input('momo_network', 'MTN');
            $submittedRef = trim((string) $request->input('transaction_ref', ''));

            // STRICT PAYMENT GATE: Only mark paid & dispatch if a REAL verified PaymentTransaction exists in DB
            $verifiedTxn = null;
            if ($submittedRef !== '') {
                $verifiedTxn = \App\Models\PaymentTransaction::where('transaction_ref', $submittedRef)
                    ->where('user_id', $user->id)
                    ->whereNull('ride_id')
                    ->whereIn('status', ['paid', 'succeeded', 'completed', 'authorized', 'authorized_hold'])
                    ->first();
            }

            if ($verifiedTxn) {
                $verifiedTxn->update(['ride_id' => $ride->id]);
                $ride->update([
                    'payment_method' => 'momo',
                    'payment_status' => 'paid',
                    'hold_authorization_code' => $verifiedTxn->transaction_ref,
                    'payment_held_at' => now(),
                ]);
                $paymentData = [
                    'requires_payment_hold' => false,
                    'payment_method' => 'momo',
                    'is_payment_confirmed' => true,
                    'transaction_ref' => $verifiedTxn->transaction_ref,
                    'message' => 'Mobile Money payment confirmed. Dispatched to nearby drivers.',
                ];
                try {
                    \App\Services\NotificationService::notifyRideRequested($ride);
                    \App\Services\RideAssignmentService::assignNextDriver($ride);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("Ride momo assignNextDriver error: " . $e->getMessage());
                }
            } else {
                // Initiate real payment prompt (ExpressPay Ghana / MoMo) and DO NOT dispatch drivers until payment completes
                $momoRes = [];
                try {
                    $momoRes = \App\Services\MomoPaymentService::requestToPay($ride, $momoPhone, $momoNet);
                } catch (\Throwable $me) {
                    \Illuminate\Support\Facades\Log::warning("Ride MoMo requestToPay warning: " . $me->getMessage());
                }

                $ride->update([
                    'payment_method' => 'momo',
                    'payment_status' => 'pending',
                ]);

                $paymentData = [
                    'requires_payment_hold' => true,
                    'is_payment_confirmed' => false,
                    'payment_method' => 'momo',
                    'transaction_ref' => $momoRes['transaction_ref'] ?? null,
                    'token' => $momoRes['token'] ?? null,
                    'checkout_url' => $momoRes['checkout_url'] ?? null,
                    'message' => $momoRes['message'] ?? 'Complete Mobile Money payment prompt before your ride request is dispatched.',
                ];
            }
        } else {
            // STRICT CARD PAYMENT GATE (Authorize.Net / Stripe / Apple Pay):
            // NEVER dispatch drivers without a verified pre-authorized or paid PaymentTransaction in DB!
            $normalizedCardMethod = str_contains($rawMethod, 'apple') ? 'apple_pay' : (str_contains($rawMethod, 'authorize') ? 'authorizenet' : 'stripe');
            $submittedRef = trim((string) ($request->input('transaction_ref') ?: $request->input('payment_intent_id') ?: ''));

            $verifiedTxn = null;
            if ($submittedRef !== '') {
                $verifiedTxn = \App\Models\PaymentTransaction::where(function ($q) use ($submittedRef) {
                    $q->where('transaction_ref', $submittedRef);
                })
                    ->where('user_id', $user->id)
                    ->whereNull('ride_id')
                    ->whereIn('status', ['authorized_hold', 'authorized', 'paid', 'succeeded', 'completed'])
                    ->first();
            }

            if ($verifiedTxn) {
                $verifiedTxn->update(['ride_id' => $ride->id]);
                $finalPayStatus = in_array($verifiedTxn->status, ['paid', 'succeeded', 'completed'], true) ? 'paid' : 'authorized_hold';
                $ride->update([
                    'payment_method' => $normalizedCardMethod,
                    'payment_status' => $finalPayStatus,
                    'hold_authorization_code' => $verifiedTxn->transaction_ref,
                    'payment_held_at' => now(),
                ]);

                $paymentData = [
                    'requires_payment_hold' => false,
                    'payment_method' => $normalizedCardMethod,
                    'is_payment_confirmed' => true,
                    'transaction_ref' => $verifiedTxn->transaction_ref,
                    'message' => 'Card payment authorized. Dispatched to nearby drivers.',
                ];

                try {
                    \App\Services\NotificationService::notifyRideRequested($ride);
                    \App\Services\RideAssignmentService::assignNextDriver($ride);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("Ride card assignNextDriver error: " . $e->getMessage());
                }
            } else {
                // Card payment not yet authorized -> DO NOT dispatch drivers!
                $intentData = [];
                if ($normalizedCardMethod === 'stripe') {
                    try {
                        $intentData = \App\Services\StripeService::createPaymentIntent('ride', $ride->id, $user->id);
                    } catch (\Throwable $se) {
                        \Illuminate\Support\Facades\Log::warning("Ride card createPaymentIntent warning: " . $se->getMessage());
                    }
                }

                $ride->update([
                    'payment_method' => $normalizedCardMethod,
                    'payment_status' => 'pending',
                ]);

                $paymentData = [
                    'requires_payment_hold' => true,
                    'is_payment_confirmed' => false,
                    'payment_method' => $normalizedCardMethod,
                    'stripe_client_secret' => $intentData['client_secret'] ?? null,
                    'stripe_publishable_key' => $intentData['publishable_key'] ?? null,
                    'payment_intent_id' => $intentData['payment_intent_id'] ?? null,
                    'message' => 'Please enter your card details and complete payment authorization before your ride request is dispatched.',
                ];
            }
        }

        $freshRide = $ride->fresh(['stops']);
        $rideData = $freshRide->toArray();
        $rideData['expires_at'] = $freshRide->expires_at ? $freshRide->expires_at->toIso8601String() : $expiresAt->toIso8601String();
        $rideData['waiting_time_minutes'] = $waitingMinutes;
        $rideData['waiting_time_seconds'] = $waitingMinutes * 60;
        $rideData['remaining_seconds'] = $freshRide->remainingSeconds();

        $bookingMessage = ($isCash || $isRmcAccount || !($paymentData['requires_payment_hold'] ?? false))
            ? 'Ride booking created. Searching for nearby drivers.'
            : 'Ride booking created. Complete payment to find nearby drivers.';

        return response()->json(array_merge([
            'success' => true,
            'message' => $bookingMessage,
            'ride' => $rideData,
            'expires_at' => $rideData['expires_at'],
            'waiting_time_minutes' => $waitingMinutes,
            'waiting_time_seconds' => $waitingMinutes * 60,
            'remaining_seconds' => $rideData['remaining_seconds'],
            'country_code' => $breakdown['country_code'] ?? 'USA',
            'currency' => $breakdown['currency'] ?? 'USD',
            'currency_symbol' => $breakdown['currency_symbol'] ?? '$',
            'breakdown' => $breakdown,
        ], $paymentData), 201);
    }

    /**
     * Get active ongoing ride for authenticated user
     */
    public function active(Request $request): JsonResponse
    {
        $user = $request->user();

        // Expire any overdue pending requests before querying
        try {
            \App\Services\RequestExpirationService::expireOverdueRides();
        } catch (\Throwable $e) {}

        $requestedRole = strtolower((string) $request->header('X-User-Role', ''));

        $ride = Ride::with(['driver.driverProfile', 'rider', 'stops', 'backupDriver.driverProfile'])
            ->where(function ($q) use ($user, $requestedRole) {
                if ($requestedRole === 'rider') {
                    $q->where('rider_id', $user->id);
                } elseif ($requestedRole === 'driver') {
                    $q->where('driver_id', $user->id)
                      ->orWhere('backup_driver_id', $user->id);
                } else {
                    $q->where('rider_id', $user->id)
                      ->orWhere('driver_id', $user->id)
                      ->orWhere('backup_driver_id', $user->id);
                }
            })
            ->whereIn('status', ['pending', 'accepted', 'en_route', 'arrived', 'in_progress'])
            ->latest()
            ->first();

        // If the ride is pending and has expired, cancel it immediately
        if ($ride && $ride->status === 'pending' && $ride->driver_id === null && $ride->isExpired()) {
            \App\Services\RequestExpirationService::cancelExpiredRide($ride);
            $ride = null;
        }

        if (!$ride) {
            // Check if there is a recently completed ride (completed within last 90 seconds)
            $recentCompleted = Ride::with(['driver.driverProfile', 'rider'])
                ->where('rider_id', $user->id)
                ->where('status', 'completed')
                ->where('updated_at', '>=', now()->subSeconds(90))
                ->latest('updated_at')
                ->first();

            if ($recentCompleted) {
                return response()->json([
                    'success' => true,
                    'ride' => [
                        'id' => $recentCompleted->id,
                        'status' => 'completed',
                        'pickup_location' => $recentCompleted->pickup_location,
                        'dropoff_location' => $recentCompleted->dropoff_location,
                        'fare' => floatval($recentCompleted->fare ?: $recentCompleted->total_amount),
                        'updated_at' => $recentCompleted->updated_at->toIso8601String(),
                    ],
                    'notification' => [
                        'type' => 'ride_completed',
                        'title' => 'Ride Completed',
                        'message' => 'Your trip has ended successfully. Thank you for riding with RideMyCars!',
                    ],
                ]);
            }

            $recentCancelled = Ride::with(['driver.driverProfile', 'rider'])
                ->where('rider_id', $user->id)
                ->where('status', 'cancelled')
                ->where('updated_at', '>=', now()->subSeconds(90))
                ->latest('updated_at')
                ->first();

            // CRITICAL FIX: Never boomerang a rider-initiated cancellation back as an unexpected popup on subsequent rides!
            // Only notify the rider about cancellations initiated by the driver or system (waiting-time expiration).
            if ($recentCancelled) {
                $cancelledBy = strtolower((string) ($recentCancelled->cancelled_by ?? ''));
                $reasonLower = strtolower((string) ($recentCancelled->cancellation_reason ?? ''));
                $isCustomerSelfCancel = ($cancelledBy === 'rider')
                    || str_contains($reasonLower, 'cancelled by customer')
                    || str_contains($reasonLower, 'cancelled by user')
                    || str_contains($reasonLower, 'cancelled by rider');

                if (!$isCustomerSelfCancel) {
                    $cancelledByDriver = ($cancelledBy === 'driver') || str_contains($reasonLower, 'assigned driver') || str_contains($reasonLower, 'by the driver');
                    $isExpired = str_contains($reasonLower, 'waiting') || str_contains($reasonLower, 'expire') || $recentCancelled->isExpired();

                    if ($cancelledByDriver) {
                        $title = 'Ride Canceled';
                        $message = $recentCancelled->cancellation_reason ?: 'Your ride was cancelled by the driver.';
                    } elseif ($isExpired) {
                        $title = 'No Driver Available';
                        $message = $recentCancelled->cancellation_reason ?: 'No driver was available within the waiting period.';
                    } else {
                        $title = 'Ride Canceled';
                        $message = $recentCancelled->cancellation_reason ?: 'Your ride has been cancelled.';
                    }

                    return response()->json([
                        'success' => true,
                        'ride' => [
                            'id' => $recentCancelled->id,
                            'status' => 'cancelled',
                            'cancelled_by' => $cancelledBy ?: ($cancelledByDriver ? 'driver' : 'system'),
                            'cancellation_reason' => $message,
                            'pickup_location' => $recentCancelled->pickup_location,
                            'dropoff_location' => $recentCancelled->dropoff_location,
                            'fare' => floatval($recentCancelled->fare ?: $recentCancelled->total_amount),
                            'updated_at' => $recentCancelled->updated_at->toIso8601String(),
                        ],
                        'notification' => [
                            'type' => 'ride_cancelled',
                            'title' => $title,
                            'message' => $message,
                        ],
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'ride' => null,
            ]);
        }

        // Live check (Issue 11): If pending and not expired, keep driver offers active throughout the full 5-minute waiting window.
        // Never trigger "Primary Chauffeur Unavailable" or cancel the ride early after 10 seconds!
        if ($ride->status === 'pending' && !$ride->isExpired()) {
            $activeOffer = RideAssignment::where('ride_id', $ride->id)
                ->where('status', 'pending')
                ->first();

            if ($activeOffer) {
                $isOfferExpired = $activeOffer->expires_at && $activeOffer->expires_at->lt(now());
                if ($isOfferExpired) {
                    $activeOffer->update(['status' => 'expired']);
                    try {
                        $nextOffer = \App\Services\RideAssignmentService::assignNextDriver($ride);
                        if (!$nextOffer) {
                            $waitMinutes = \App\Services\SettingService::getRideWaitingTimeMinutes();
                            $keepUntil = $ride->expires_at ?? now()->addMinutes($waitMinutes);
                            RideAssignment::where('ride_id', $ride->id)
                                ->where('status', 'expired')
                                ->update(['status' => 'pending', 'expires_at' => $keepUntil]);
                        }
                    } catch (\Throwable $e) {}
                    $ride->refresh();
                }
            } else {
                try {
                    $nextOffer = \App\Services\RideAssignmentService::assignNextDriver($ride);
                    if (!$nextOffer) {
                        $waitMinutes = \App\Services\SettingService::getRideWaitingTimeMinutes();
                        $keepUntil = $ride->expires_at ?? now()->addMinutes($waitMinutes);
                        RideAssignment::where('ride_id', $ride->id)
                            ->where('status', 'expired')
                            ->update(['status' => 'pending', 'expires_at' => $keepUntil]);
                    }
                } catch (\Throwable $e) {}
            }

            // Also check customer confirmation timeout for reserved backup driver
            if ($ride->backup_status === 'waiting' && $ride->backup_reserved_at) {
                $customerTimeout = (int) BackupChauffeurService::getConfig('backup.customer_timeout_sec', 60);
                if ($ride->backup_reserved_at->addSeconds($customerTimeout)->lt(now())) {
                    if ($ride->backup_driver_id) {
                        $dp = \App\Models\DriverProfile::where('user_id', $ride->backup_driver_id)->first();
                        if ($dp) $dp->update(['is_available' => true]);
                    }
                    $ride->update(['backup_driver_id' => null, 'backup_status' => 'none']);
                    $ride->refresh();
                }
            }
        } else {
            // Once a driver has accepted or arrived, clear any lingering 'searching' or 'waiting' backup_status
            if (in_array($ride->backup_status, ['searching', 'waiting'], true)) {
                $ride->update(['backup_status' => 'none']);
                $ride->backup_status = 'none';
            }
        }

        $isDriverAccepted = !empty($ride->driver_id) && in_array($ride->status, ['accepted', 'en_route', 'arrived', 'in_progress', 'completed'], true);
        $driverProfile = $ride->driver?->driverProfile;

        $driverData = null;
        if ($isDriverAccepted && $ride->driver) {
            $rawPhone = $ride->driver->phone ?: '';
            $cleanPhone = preg_replace('/[^0-9]/', '', $rawPhone);
            if (str_starts_with($cleanPhone, '0')) {
                $cleanPhone = '233' . substr($cleanPhone, 1);
            } elseif (!str_starts_with($cleanPhone, '233') && strlen($cleanPhone) === 9) {
                $cleanPhone = '233' . $cleanPhone;
            }
            $whatsappUrl = !empty($cleanPhone) ? "https://wa.me/{$cleanPhone}" : null;

            $driverData = [
                'id' => $ride->driver->id,
                'name' => $ride->driver->name,
                'phone' => $ride->driver->phone,
                'email' => $ride->driver->email,
                'whatsapp' => $cleanPhone,
                'whatsapp_url' => $whatsappUrl,
                'photo_url' => $driverProfile?->photo_url,
                'rating' => $driverProfile ? floatval($driverProfile->rating) : 4.9,
                'total_trips' => $driverProfile ? $driverProfile->total_completed_trips : 40,
                'vehicle' => $driverProfile ? trim($driverProfile->vehicle_make . ' ' . $driverProfile->vehicle_model) : ($ride->vehicle_type ?? 'Executive Sedan'),
                'plate' => $driverProfile?->license_number ?? 'REG-8899',
                'current_lat' => $ride->current_lat ? floatval($ride->current_lat) : ($driverProfile?->current_lat ? floatval($driverProfile->current_lat) : null),
                'current_lng' => $ride->current_lng ? floatval($ride->current_lng) : ($driverProfile?->current_lng ? floatval($driverProfile->current_lng) : null),
            ];
        }

        // Prepare backup driver preview if reserved
        $backupDriverData = null;
        if ($ride->backup_driver_id && $ride->backupDriver) {
            $bp = $ride->backupDriver->driverProfile;
            $rawBPhone = $ride->backupDriver->phone ?: '';
            $cleanBPhone = preg_replace('/[^0-9]/', '', $rawBPhone);
            $backupDriverData = [
                'id' => $ride->backupDriver->id,
                'name' => $ride->backupDriver->name,
                'phone' => $ride->backupDriver->phone,
                'email' => $ride->backupDriver->email,
                'photo_url' => $bp?->photo_url,
                'rating' => $bp ? floatval($bp->rating) : 4.9,
                'total_trips' => $bp ? $bp->total_completed_trips : 35,
                'vehicle' => $bp ? trim($bp->vehicle_make . ' ' . $bp->vehicle_model) : ($ride->vehicle_type ?? 'Executive Sedan'),
                'plate' => $bp?->license_number ?? 'REG-8899',
                'current_lat' => $bp?->current_lat ? floatval($bp->current_lat) : null,
                'current_lng' => $bp?->current_lng ? floatval($bp->current_lng) : null,
            ];
        }

        $liveEta = $ride->calculateLiveTrackingEta();
        if ($driverData) {
            if (empty($driverData['current_lat'])) $driverData['current_lat'] = $liveEta['driver_lat'];
            if (empty($driverData['current_lng'])) $driverData['current_lng'] = $liveEta['driver_lng'];
        }

        $activePricing = CountryPricing::forCountry($ride->driver_country ?? $ride->country ?? 'IND');

        return response()->json([
            'success' => true,
            'ride' => [
                'id' => $ride->id,
                'status' => $ride->status,
                'start_pin' => $ride->start_pin,
                'otp' => $ride->start_pin,
                'pin' => $ride->start_pin,
                'payment_status' => $ride->payment_status,
                'pickup_location' => $ride->pickup_location,
                'pickup_lat' => $ride->pickup_lat ? floatval($ride->pickup_lat) : null,
                'pickup_lng' => $ride->pickup_lng ? floatval($ride->pickup_lng) : null,
                'dropoff_location' => $ride->dropoff_location,
                'dropoff_lat' => $ride->dropoff_lat ? floatval($ride->dropoff_lat) : null,
                'dropoff_lng' => $ride->dropoff_lng ? floatval($ride->dropoff_lng) : null,
                'fare' => floatval($ride->fare ?: $ride->total_amount),
                'currency_symbol' => $activePricing->currency_symbol,
                'currency_code' => $activePricing->currency_code,
                'country' => $activePricing->country_code,
                'vehicle_type' => $ride->vehicle_type ?? 'Standard',
                'payment_method' => $ride->payment_method ?? 'stripe',
                'distance_km' => $ride->distance_km ? floatval($ride->distance_km) : null,
                'duration_minutes' => $ride->duration_minutes,
                'created_at' => $ride->created_at->toIso8601String(),
                'driver' => $driverData,
                'driver_lat' => $liveEta['driver_lat'],
                'driver_lng' => $liveEta['driver_lng'],
                'target_lat' => $liveEta['target_lat'],
                'target_lng' => $liveEta['target_lng'],
                'target_type' => $liveEta['target_type'],
                'live_eta' => $liveEta,
                'eta_minutes' => $liveEta['eta_minutes'],
                'eta_arrival_time' => $liveEta['eta_arrival_time'],
                'eta_text' => $liveEta['eta_text'],
                'eta_distance_km' => $liveEta['distance_km'],
                'eta_distance_text' => $liveEta['distance_text'],
                'badge_title' => $liveEta['badge_title'],
                'badge_subtitle' => $liveEta['badge_subtitle'],
                'is_moving_to_pickup' => $liveEta['is_moving_to_pickup'],
                'is_trip_in_progress' => $liveEta['is_trip_in_progress'],
                'backup_chauffeur_enabled' => (bool)$ride->backup_chauffeur_enabled,
                'backup_status' => $ride->status === 'pending' ? ($ride->backup_status ?? 'none') : 'none',
                'backup_driver_id' => $ride->status === 'pending' ? $ride->backup_driver_id : null,
                'driver_assignment_type' => $ride->driver_assignment_type ?? 'primary',
                'backup_driver' => $ride->status === 'pending' ? $backupDriverData : null,
                'backup_reserved_at' => $ride->backup_reserved_at?->toIso8601String(),
                'rider' => [
                    'id' => $ride->rider?->id,
                    'name' => $ride->rider?->name ?? $ride->passenger_name ?? 'Rider',
                    'phone' => $ride->passenger_phone ?? $ride->rider?->phone,
                    'customer_name' => $ride->rider?->name ?? 'Customer',
                    'customer_phone' => $ride->rider?->phone,
                    'poc_name' => $ride->passenger_name,
                    'poc_phone' => $ride->passenger_phone,
                    'is_for_someone_else' => (bool)$ride->is_for_someone_else,
                ],
                'stops' => $ride->stops,
                'expires_at' => $ride->expires_at ? $ride->expires_at->toIso8601String() : null,
                'waiting_time_minutes' => \App\Services\SettingService::getRideWaitingTimeMinutes(),
                'waiting_time_seconds' => \App\Services\SettingService::getRideWaitingTimeSeconds(),
                'remaining_seconds' => $ride->remainingSeconds(),
            ],
        ]);
    }

    /**
     * Show single ride details with IDOR protection
     */
    public function show(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        $ride = Ride::with(['driver.driverProfile', 'rider', 'stops'])->find($id);

        if (!$ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }

        // Fix IDOR: only allow rider, assigned driver, or admin
        if ($user && $user->id !== $ride->rider_id && $user->id !== $ride->driver_id && ($user->role ?? null) !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Unauthorized to view this ride details'], 403);
        }

        // If request has expired, auto-cancel it
        if ($ride->status === 'pending' && $ride->driver_id === null && $ride->isExpired()) {
            \App\Services\RequestExpirationService::cancelExpiredRide($ride);
            $ride->refresh();
        }

        // Gate driver contacts unless confirmed/accepted
        if (!in_array($ride->status, ['accepted', 'en_route', 'arrived', 'in_progress', 'completed'], true)) {
            $ride->setRelation('driver', null);
        }

        $rideData = $ride->toArray();
        $rideData['expires_at'] = $ride->expires_at ? $ride->expires_at->toIso8601String() : null;
        $rideData['waiting_time_minutes'] = \App\Services\SettingService::getRideWaitingTimeMinutes();
        $rideData['waiting_time_seconds'] = \App\Services\SettingService::getRideWaitingTimeSeconds();
        $rideData['remaining_seconds'] = $ride->remainingSeconds();

        return response()->json([
            'success' => true,
            'ride' => $rideData,
            'expires_at' => $rideData['expires_at'],
            'remaining_seconds' => $rideData['remaining_seconds'],
            'waiting_time_seconds' => $rideData['waiting_time_seconds'],
        ]);
    }

    /**
     * Verify payment hold / confirmation for API rides and start driver search
     */
    public function confirmPayment(Request $request, $id): JsonResponse
    {
        $user = $request->user();
        $ride = Ride::find($id);

        if (!$ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }

        if ($user && $user->id !== $ride->rider_id && ($user->role ?? null) !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $paymentIntentId = $request->input('payment_intent_id') ?: $ride->hold_payment_intent_id;
        $transactionRef = $request->input('transaction_ref') ?: $ride->hold_authorization_code;

        if ($paymentIntentId) {
            $result = \App\Services\StripeService::confirmPayment($paymentIntentId);
            if (!empty($result['success'])) {
                $ride->refresh();
                return response()->json([
                    'success' => true,
                    'status' => $ride->payment_status,
                    'message' => 'Payment hold verified. Driver search is now active.',
                    'ride' => $ride->fresh(['stops', 'driver.driverProfile']),
                ]);
            }
            return response()->json(['success' => false, 'error' => $result['error'] ?? 'Card authorization failed.'], 400);
        }

        if ($transactionRef) {
            $result = \App\Services\MomoPaymentService::confirmPayment($transactionRef);
            if (!empty($result['success'])) {
                $ride->refresh();
                return response()->json([
                    'success' => true,
                    'status' => $ride->payment_status,
                    'message' => 'Mobile Money payment confirmed. Driver search is now active.',
                    'ride' => $ride->fresh(['stops', 'driver.driverProfile']),
                ]);
            }
            return response()->json(['success' => false, 'error' => $result['message'] ?? 'MoMo confirmation failed.'], 400);
        }

        return response()->json(['success' => false, 'error' => 'Missing payment identifier.'], 422);
    }

    /**
     * Driver updates ride status
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $rawStatus = (string) $request->input('status');
        $newStatus = strtolower(trim($rawStatus));

        // Normalize status aliases
        if ($newStatus === 'started' || $newStatus === 'start' || $newStatus === 'picked_up') {
            $newStatus = 'in_progress';
        } elseif ($newStatus === 'finished' || $newStatus === 'end' || $newStatus === 'ended' || $newStatus === 'delivered') {
            $newStatus = 'completed';
        }

        $allowedStatuses = ['accepted', 'en_route', 'arrived', 'in_progress', 'completed', 'cancelled'];
        if (!in_array($newStatus, $allowedStatuses)) {
            return response()->json([
                'success' => false,
                'message' => "Invalid status: {$rawStatus}. Allowed: " . implode(', ', $allowedStatuses),
            ], 422);
        }

        $user = \App\Http\Controllers\Api\DriverApiController::resolveUser($request);
        $userIds = $user ? [$user->id] : [];

        // Clean up ID prefix if any (e.g. #RIDE-8, #DEL-8, #8)
        $rawId = trim((string)$id);
        $cleanId = ltrim($rawId, '#');
        $cleanId = preg_replace('/^(RIDE|DEL|DRV|BK)-?/i', '', $cleanId);

        $type = strtolower(trim((string)$request->input('type', '')));
        if (!$type) {
            if (stripos($rawId, 'DEL') !== false || stripos($rawId, 'PACKAGE') !== false) {
                $type = 'package_delivery';
            } elseif (stripos($rawId, 'DRV') !== false || stripos($rawId, 'BK') !== false || stripos($rawId, 'CHAUFFEUR') !== false) {
                $type = 'driver_booking';
            } elseif (stripos($rawId, 'RIDE') !== false) {
                $type = 'ride';
            }
        }

        // Intelligently infer type from driver's active assignments if numeric ID is ambiguous
        if (!$type && $user && is_numeric($cleanId)) {
            $hasActiveDelivery = \App\Models\RideAssignment::whereIn('driver_id', $userIds)
                ->where('package_delivery_id', $cleanId)
                ->whereNotIn('status', ['completed', 'cancelled', 'expired'])
                ->exists();
            if ($hasActiveDelivery || \App\Models\PackageDelivery::where('id', $cleanId)->whereIn('courier_id', $userIds)->whereNotIn('delivery_status', ['delivered', 'cancelled', 'completed'])->exists()) {
                $type = 'package_delivery';
            } elseif (\App\Models\RideAssignment::whereIn('driver_id', $userIds)
                ->where('driver_booking_id', $cleanId)
                ->whereNotIn('status', ['completed', 'cancelled', 'expired'])
                ->exists() || \App\Models\DriverBooking::where('id', $cleanId)->whereIn('driver_id', $userIds)->whereNotIn('booking_status', ['completed', 'cancelled'])->exists()) {
                $type = 'driver_booking';
            } elseif (\App\Models\RideAssignment::whereIn('driver_id', $userIds)
                ->where('ride_id', $cleanId)
                ->whereNotIn('status', ['completed', 'cancelled', 'expired'])
                ->exists() || \App\Models\Ride::where('id', $cleanId)->whereIn('driver_id', $userIds)->whereNotIn('status', ['completed', 'cancelled'])->exists()) {
                $type = 'ride';
            }
        }

        // 1. If type is package_delivery, prioritize PackageDelivery
        if (in_array($type, ['package_delivery', 'delivery'])) {
            $delivery = null;
            if (is_numeric($cleanId)) {
                $delivery = \App\Models\PackageDelivery::find($cleanId);
            }
            if (!$delivery && is_numeric($id)) {
                $delivery = \App\Models\PackageDelivery::find($id);
            }
            if (!$delivery) {
                $delivery = \App\Models\PackageDelivery::where('delivery_code', $rawId)->first();
            }
            if ($delivery) {
                return $this->handlePackageDeliveryUpdate($delivery, $newStatus, $user);
            }
        }

        // 2. If type is driver_booking, prioritize DriverBooking
        if (in_array($type, ['driver_booking', 'booking', 'chauffeur'])) {
            $booking = null;
            if (is_numeric($cleanId)) {
                $booking = \App\Models\DriverBooking::find($cleanId);
            }
            if (!$booking && is_numeric($id)) {
                $booking = \App\Models\DriverBooking::find($id);
            }
            if (!$booking) {
                $booking = \App\Models\DriverBooking::where('booking_code', $rawId)->first();
            }
            if ($booking) {
                return $this->handleDriverBookingUpdate($booking, $newStatus, $user);
            }
        }

        // 3. Check Ride model
        $ride = null;
        if (is_numeric($cleanId)) {
            $ride = Ride::find($cleanId);
        }
        if (!$ride && is_numeric($id)) {
            $ride = Ride::find($id);
        }
        if (!$ride) {
            $ride = Ride::where('digital_receipt_code', $rawId)->first();
        }

        // If a Ride was found, but does NOT belong to the active driver and driver has active delivery/booking, check those
        if ($ride && $type !== 'ride' && $user && !in_array($ride->driver_id, $userIds) && !in_array($ride->verified_by_driver_id, $userIds)) {
            $delivery = is_numeric($cleanId) ? \App\Models\PackageDelivery::find($cleanId) : null;
            if (!$delivery && is_numeric($id)) {
                $delivery = \App\Models\PackageDelivery::find($id);
            }
            if (!$delivery) {
                $delivery = \App\Models\PackageDelivery::where('delivery_code', $rawId)->first();
            }
            if ($delivery && (in_array($delivery->courier_id, $userIds) || \App\Models\RideAssignment::whereIn('driver_id', $userIds)->where('package_delivery_id', $delivery->id)->exists())) {
                return $this->handlePackageDeliveryUpdate($delivery, $newStatus, $user);
            }

            $booking = is_numeric($cleanId) ? \App\Models\DriverBooking::find($cleanId) : null;
            if (!$booking && is_numeric($id)) {
                $booking = \App\Models\DriverBooking::find($id);
            }
            if (!$booking) {
                $booking = \App\Models\DriverBooking::where('booking_code', $rawId)->first();
            }
            if ($booking && (in_array($booking->driver_id, $userIds) || \App\Models\RideAssignment::whereIn('driver_id', $userIds)->where('driver_booking_id', $booking->id)->exists())) {
                return $this->handleDriverBookingUpdate($booking, $newStatus, $user);
            }
        }

        if ($ride) {
            $updates = [
                'status' => $newStatus,
            ];

            // Require and verify 4-digit PIN before starting the ride
            if ($newStatus === 'in_progress') {
                $submittedPin = trim((string)($request->input('otp') ?? $request->input('pin') ?? $request->input('start_pin') ?? ''));
                $expectedPin = trim((string)($ride->start_pin ?? ''));

                if (empty($expectedPin)) {
                    $expectedPin = str_pad((string)(($ride->id ? ($ride->id % 9000) : rand(1000, 8999)) + 1000), 4, '0', STR_PAD_LEFT);
                    $ride->update(['start_pin' => $expectedPin]);
                }

                if (empty($submittedPin)) {
                    return response()->json([
                        'success' => false,
                        'message' => '4-Digit Start PIN is required to start the ride. Please ask the passenger for their PIN.',
                        'error_code' => 'PIN_REQUIRED',
                        'requires_pin' => true,
                    ], 422);
                }

                if ($submittedPin !== $expectedPin) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Invalid 4-digit PIN. Please verify the code with the customer.',
                        'error_code' => 'INVALID_PIN',
                        'requires_pin' => true,
                    ], 422);
                }
            }

            if ($newStatus === 'completed') {
                if (!in_array($ride->status, ['in_progress', 'started'])) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Trip cannot be completed before it has started. Please verify the customer PIN and start the trip first.',
                        'error_code' => 'TRIP_NOT_STARTED',
                    ], 422);
                }

                $updates['completed_at'] = now();
                $updates['payment_status'] = 'paid';
                try {
                    \App\Services\StripeService::captureRideHold($ride);
                } catch (\Throwable $e) {}

                // Complete all assignments for this ride
                \App\Models\RideAssignment::where('ride_id', $ride->id)->update(['status' => 'completed']);

                if ($user) {
                    if ($user->driverProfile) {
                        $user->driverProfile->update(['is_available' => true]);
                        if (\Illuminate\Support\Facades\Schema::hasColumn('driver_profiles', 'total_trips')) {
                            $user->driverProfile->increment('total_trips');
                        }
                    }
                    // Credit driver earnings via BookingRefundService:
                    // Only non-cash rides are credited. Driver receives zero wallet credit for cash rides.
                    \App\Services\BookingRefundService::creditDriverEarningsForCompletedBooking($ride, $ride->ride_type ?: 'ride', $user);
                }
            }
            if ($newStatus === 'cancelled') {
                // Ownership & safety guard: prevent unauthenticated or unrelated callers from randomly cancelling someone else's ride!
                $isGuestOwner = !$user && session('active_guest_ride_id') && (int) session('active_guest_ride_id') === (int) $ride->id;
                $isAdmin = $user && strtolower((string) ($user->role ?? '')) === 'admin';
                $isRiderOwner = $user && (int) $user->id === (int) $ride->rider_id;
                $isAssignedDriver = $user && $ride->driver_id && (int) $user->id === (int) $ride->driver_id;

                if (!$isGuestOwner && !$isAdmin && !$isRiderOwner && !$isAssignedDriver) {
                    // If a non-assigned driver accidentally calls cancel on a still-pending ride, only decline their own offer!
                    if ($user && $ride->status === 'pending' && in_array($user->role, ['driver', 'chauffeur'], true)) {
                        \App\Models\RideAssignment::where('ride_id', $ride->id)
                            ->where('driver_id', $user->id)
                            ->update(['status' => 'rejected', 'expires_at' => now()]);
                        return response()->json([
                            'success' => true,
                            'message' => 'Pending ride offer declined without cancelling the customer ride.',
                        ]);
                    }

                    return response()->json([
                        'success' => false,
                        'message' => 'Unauthorized to cancel this ride.',
                    ], 403);
                }

                if ($ride->status === 'completed') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Completed rides cannot be cancelled.',
                    ], 422);
                }

                $updates['status'] = 'cancelled';
                if (\Illuminate\Support\Facades\Schema::hasColumn('rides', 'cancelled_at')) {
                    $updates['cancelled_at'] = now();
                }
                $isUserDriver = $isAssignedDriver && !$isRiderOwner;
                $cancelledBy = $request->input('cancelled_by') ?: ($isUserDriver ? 'driver' : ($isAdmin ? 'admin' : 'rider'));
                if (\Illuminate\Support\Facades\Schema::hasColumn('rides', 'cancelled_by')) {
                    $updates['cancelled_by'] = $cancelledBy;
                }
                $cancelReason = $request->input('reason') ?: $request->input('cancellation_reason') ?: ($isUserDriver ? 'Your ride was cancelled by the driver.' : 'Ride request was cancelled by customer.');
                $updates['cancellation_reason'] = $cancelReason;
                $updates['payment_status'] = 'released';

                try {
                    \App\Services\StripeService::releaseRideHold($ride);
                } catch (\Throwable $e) {}

                // Capture all drivers who had an active/pending assignment BEFORE cancelling assignments
                $affectedDriverIds = \App\Models\RideAssignment::where('ride_id', $ride->id)
                    ->whereIn('status', ['pending', 'accepted', 'offered'])
                    ->pluck('driver_id')
                    ->toArray();
                if ($ride->driver_id) {
                    $affectedDriverIds[] = $ride->driver_id;
                }
                $affectedDriverIds = array_values(array_unique(array_filter($affectedDriverIds)));

                \App\Models\RideAssignment::where('ride_id', $ride->id)
                    ->whereNotIn('status', ['completed'])
                    ->update(['status' => 'cancelled']);

                // Restore assigned driver's availability (ONLY if they have no other active trips!)
                if ($ride->driver_id) {
                    $assignedDriver = \App\Models\User::with('driverProfile')->find($ride->driver_id);
                    if ($assignedDriver && $assignedDriver->driverProfile) {
                        $otherActiveCount = Ride::where('driver_id', $ride->driver_id)
                            ->where('id', '!=', $ride->id)
                            ->whereIn('status', ['accepted', 'en_route', 'arrived', 'in_progress'])
                            ->count();
                        if ($otherActiveCount === 0) {
                            $assignedDriver->driverProfile->update(['is_available' => true]);
                        }
                    }
                }

                // Process customer wallet refund if prepaid via Stripe, Authorize.Net, or MoMo
                \App\Services\BookingRefundService::refundCustomerForCancelledBooking($ride, $ride->ride_type ?: 'ride', $cancelReason);

                // Notify Rider if cancelled by Driver/Admin/System
                if ($ride->rider_id && $cancelledBy !== 'rider') {
                    try {
                        \App\Services\NotificationService::send(
                            $ride->rider_id,
                            'ride_cancelled',
                            'Ride Canceled',
                            $cancelReason,
                            $ride->id,
                            '/ride',
                            ['target_role' => 'rider', 'cancelled_by' => $cancelledBy]
                        );
                    } catch (\Throwable $e) {}
                }

                // CRITICAL SYNC: Notify assigned Driver AND pending-offer Drivers immediately when Rider cancels!
                if ($cancelledBy !== 'driver' && !empty($affectedDriverIds)) {
                    foreach ($affectedDriverIds as $dId) {
                        try {
                            \App\Services\NotificationService::send(
                                (int) $dId,
                                'ride_cancelled',
                                'Ride Cancelled by Rider',
                                "Ride #{$ride->id} ({$ride->pickup_location} → {$ride->dropoff_location}) was cancelled by the rider.",
                                $ride->id,
                                '/driver/dashboard',
                                [
                                    'target_role' => 'driver',
                                    'ride_id' => $ride->id,
                                    'cancelled_by' => $cancelledBy,
                                    'reason' => $cancelReason,
                                ]
                            );
                        } catch (\Throwable $e) {}
                    }
                }
            }

            $ride->update($updates);

            if ($newStatus === 'completed') {
                try {
                    \App\Services\IncentiveService::handleRideCompleted($ride);
                } catch (\Throwable $e) {}

                try {
                    \App\Services\ReceiptService::generateReceiptForRide($ride, true);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('Auto receipt generation for ride error: ' . $e->getMessage());
                }
            }

            // Notifications
            try {
                if ($newStatus === 'en_route') {
                    NotificationService::notifyEnRoute($ride);
                } elseif ($newStatus === 'arrived') {
                    NotificationService::notifyArrived($ride);
                } elseif ($newStatus === 'in_progress') {
                    NotificationService::notifyTripStarted($ride);
                } elseif ($newStatus === 'completed') {
                    NotificationService::notifyTripCompleted($ride);
                }
            } catch (\Throwable $e) {}

            return response()->json([
                'success' => true,
                'message' => "Ride status updated to {$newStatus}",
                'ride' => $ride->fresh(['rider', 'stops']),
                'start_pin' => $ride->start_pin,
                'otp' => $ride->start_pin,
            ]);
        }

        // 4. Fallback check PackageDelivery model
        $delivery = is_numeric($cleanId) ? \App\Models\PackageDelivery::find($cleanId) : null;
        if (!$delivery && is_numeric($id)) {
            $delivery = \App\Models\PackageDelivery::find($id);
        }
        if (!$delivery) {
            $delivery = \App\Models\PackageDelivery::where('delivery_code', $rawId)->first();
        }
        if ($delivery) {
            return $this->handlePackageDeliveryUpdate($delivery, $newStatus, $user);
        }

        // 5. Fallback check DriverBooking model
        $booking = is_numeric($cleanId) ? \App\Models\DriverBooking::find($cleanId) : null;
        if (!$booking && is_numeric($id)) {
            $booking = \App\Models\DriverBooking::find($id);
        }
        if (!$booking) {
            $booking = \App\Models\DriverBooking::where('booking_code', $rawId)->first();
        }
        if ($booking) {
            return $this->handleDriverBookingUpdate($booking, $newStatus, $user);
        }

        return response()->json(['success' => false, 'message' => 'Ride or order not found.'], 404);
    }

    /**
     * Dedicated endpoint to verify 4-digit start PIN and start the ride
     */
    public function verifyPin(Request $request, $id): JsonResponse
    {
        $submittedPin = trim((string)($request->input('otp') ?? $request->input('pin') ?? $request->input('start_pin') ?? ''));
        return $this->updateStatus($request->merge(['status' => 'in_progress', 'otp' => $submittedPin]), $id);
    }

    /**
     * Handle status updates for PackageDelivery models
     */
    protected function handlePackageDeliveryUpdate($delivery, string $newStatus, $user)
    {
        // Prevent completing delivery before pickup / in_transit
        if (in_array($newStatus, ['completed', 'delivered'])) {
            if (!in_array($delivery->delivery_status, ['in_transit', 'picked_up', 'in_progress', 'arrived_at_destination'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Delivery cannot be marked delivered before the package has been picked up.',
                    'error_code' => 'PACKAGE_NOT_PICKED_UP',
                ], 422);
            }
        }

        $delStatus = $newStatus;
        if ($newStatus === 'completed' || $newStatus === 'delivered') $delStatus = 'delivered';
        if ($newStatus === 'in_progress') $delStatus = 'in_transit';
        if ($newStatus === 'en_route') $delStatus = 'going_to_pickup';
        if ($newStatus === 'arrived') $delStatus = 'arrived_at_pickup';
        if ($newStatus === 'cancelled') $delStatus = 'cancelled';

        $delivery->update([
            'delivery_status' => $delStatus,
            'courier_id' => $user ? $user->id : ($delivery->courier_id ?: 259),
        ]);

        if (in_array($newStatus, ['completed', 'delivered', 'cancelled'])) {
            \App\Models\RideAssignment::where('package_delivery_id', $delivery->id)->update([
                'status' => ($newStatus === 'cancelled' ? 'cancelled' : 'completed')
            ]);
            if ($user) {
                if ($user->driverProfile) {
                    $user->driverProfile->update(['is_available' => true]);
                    if ($newStatus !== 'cancelled' && \Illuminate\Support\Facades\Schema::hasColumn('driver_profiles', 'total_trips')) {
                        $user->driverProfile->increment('total_trips');
                    }
                }
                if ($newStatus === 'cancelled') {
                    \App\Services\BookingRefundService::refundCustomerForCancelledBooking($delivery, 'package_delivery', 'Delivery cancelled');
                } else {
                    \App\Services\BookingRefundService::creditDriverEarningsForCompletedBooking($delivery, 'package_delivery', $user);
                }
            }
        } else {
            \App\Models\RideAssignment::where('package_delivery_id', $delivery->id)
                ->whereNotIn('status', ['completed', 'cancelled', 'expired'])
                ->update(['status' => 'accepted']);
        }

        // Trigger customer delivery notifications
        try {
            if ($delStatus === 'going_to_pickup') {
                NotificationService::notifyDeliveryEnRoute($delivery);
            } elseif ($delStatus === 'arrived_at_pickup') {
                NotificationService::notifyDeliveryArrivedAtPickup($delivery);
            } elseif ($delStatus === 'in_transit') {
                NotificationService::notifyDeliveryPickedUp($delivery);
            } elseif ($delStatus === 'delivered') {
                NotificationService::notifyDeliveryCompleted($delivery);
            } elseif ($delStatus === 'cancelled') {
                $reason = request()->input('reason');
                $isCourier = $user && ($user->role === 'driver' || $user->driverProfile || $delivery->courier_id == $user->id);
                NotificationService::notifyDeliveryCancelled($delivery, $reason, (bool) $isCourier);
            }
        } catch (\Throwable $e) {}

        return response()->json([
            'success' => true,
            'message' => "Package delivery status updated to {$newStatus}",
            'status' => $newStatus,
            'ride' => [
                'id' => $delivery->id,
                'status' => $newStatus,
                'raw_status' => $delStatus,
                'type' => 'package_delivery',
                'fare' => floatval($delivery->total_price),
            ],
        ]);
    }

    /**
     * Handle status updates for DriverBooking models
     */
    protected function handleDriverBookingUpdate($booking, string $newStatus, $user)
    {
        if ($newStatus === 'completed') {
            if (!in_array($booking->booking_status, ['in_progress', 'started'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Driver booking cannot be completed before service duty has started.',
                    'error_code' => 'DUTY_NOT_STARTED',
                ], 422);
            }
        }

        $bookStatus = $newStatus;
        if ($newStatus === 'completed') {
            $booking->update([
                'booking_status' => 'completed',
                'payment_status' => 'paid',
            ]);
            \App\Models\RideAssignment::where('driver_booking_id', $booking->id)->update(['status' => 'completed']);
        } elseif ($newStatus === 'cancelled') {
            $booking->update([
                'booking_status' => 'cancelled',
            ]);
            \App\Models\RideAssignment::where('driver_booking_id', $booking->id)->update(['status' => 'cancelled']);
        } else {
            $booking->update(['booking_status' => $bookStatus]);
        }

        if (in_array($newStatus, ['completed', 'cancelled'])) {
            if ($user) {
                if ($user->driverProfile) {
                    $user->driverProfile->update(['is_available' => true]);
                    if ($newStatus === 'completed' && \Illuminate\Support\Facades\Schema::hasColumn('driver_profiles', 'total_trips')) {
                        $user->driverProfile->increment('total_trips');
                    }
                }
                if ($newStatus === 'completed') {
                    \App\Services\BookingRefundService::creditDriverEarningsForCompletedBooking($booking, 'driver_booking', $user);
                } elseif ($newStatus === 'cancelled') {
                    \App\Services\BookingRefundService::refundCustomerForCancelledBooking($booking, 'driver_booking', 'Driver booking cancelled');
                }
            }
        }

        return response()->json([
            'success' => true,
            'message' => "Driver booking status updated to {$newStatus}",
            'status' => $newStatus,
            'ride' => [
                'id' => $booking->id,
                'status' => $bookStatus,
                'type' => 'driver_booking',
                'fare' => floatval($booking->total_amount ?: $booking->estimated_cost),
            ],
        ]);
    }

    /**
     * Enable or disable Backup Chauffeur option for a ride
     */
    public function toggleBackupChauffeur(Request $request, $id): JsonResponse
    {
        $ride = Ride::find($id);
        if (!$ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }

        $user = $request->user();
        if ($user && $user->id !== $ride->rider_id && ($user->role ?? null) !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $enabled = $request->has('enabled') ? $request->boolean('enabled') : !$ride->backup_chauffeur_enabled;
        $ride->update(['backup_chauffeur_enabled' => $enabled]);

        return response()->json([
            'success' => true,
            'message' => 'Backup chauffeur ' . ($enabled ? 'enabled' : 'disabled'),
            'backup_chauffeur_enabled' => $enabled,
        ]);
    }

    /**
     * Find nearby backup drivers for a ride
     */
    public function getNearbyBackupDrivers(Request $request, $id): JsonResponse
    {
        $ride = Ride::find($id);
        if (!$ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }

        $radius = $request->has('radius_km') ? floatval($request->radius_km) : null;
        $drivers = BackupChauffeurService::findNearbyBackupDrivers($ride, $radius);

        return response()->json([
            'success' => true,
            'count' => $drivers->count(),
            'drivers' => $drivers->map(fn($d) => [
                'id' => $d->user_id,
                'name' => $d->user?->name ?? 'Chauffeur',
                'distance_km' => round($d->distance_km ?? 0, 2),
                'rating' => floatval($d->rating ?? 4.9),
                'photo_url' => $d->photo_url,
                'vehicle' => trim($d->vehicle_make . ' ' . $d->vehicle_model),
            ]),
        ]);
    }

    /**
     * Send backup ride request to nearest drivers
     */
    public function sendBackupRequest(Request $request, $id): JsonResponse
    {
        $ride = Ride::find($id);
        if (!$ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }

        $assignment = BackupChauffeurService::dispatchBackupOffer($ride);

        if (!$assignment) {
            return response()->json([
                'success' => false,
                'message' => 'No nearby chauffeur is currently available.',
                'status' => 'cancelled',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Backup ride offer dispatched.',
            'assignment_id' => $assignment->id,
            'driver_id' => $assignment->driver_id,
            'expires_at' => $assignment->expires_at?->toIso8601String(),
        ]);
    }

    /**
     * Driver accepts backup ride offer (temporarily reserves driver)
     */
    public function driverAcceptBackup(Request $request, $assignmentId): JsonResponse
    {
        $assignment = RideAssignment::find($assignmentId);
        if (!$assignment) {
            return response()->json(['success' => false, 'message' => 'Assignment not found'], 404);
        }

        $user = $request->user();
        if ($user && $user->id !== $assignment->driver_id && ($user->role ?? null) !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $reserved = BackupChauffeurService::reserveBackupDriver($assignment);

        if (!$reserved) {
            return response()->json([
                'success' => false,
                'message' => 'Ride is no longer available for reservation.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Backup ride reserved. Customer waiting for confirmation.',
            'status' => 'waiting_confirmation',
        ]);
    }

    /**
     * Driver declines backup ride offer
     */
    public function driverDeclineBackup(Request $request, $assignmentId): JsonResponse
    {
        $assignment = RideAssignment::find($assignmentId);
        if (!$assignment) {
            return response()->json(['success' => false, 'message' => 'Assignment not found'], 404);
        }

        BackupChauffeurService::handleDriverDeclinedBackup($assignment);

        return response()->json([
            'success' => true,
            'message' => 'Backup ride offer declined.',
        ]);
    }

    /**
     * Customer confirms backup driver from the in-app modal
     */
    public function customerConfirmBackup(Request $request, $id): JsonResponse
    {
        $ride = Ride::find($id);
        if (!$ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }

        $result = BackupChauffeurService::customerConfirmBackupDriver($ride, $request->user());

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    /**
     * Customer declines backup driver from the in-app modal
     */
    public function customerDeclineBackup(Request $request, $id): JsonResponse
    {
        $ride = Ride::find($id);
        if (!$ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }

        $result = BackupChauffeurService::customerDeclineBackupDriver($ride, $request->user());

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    /**
     * Cancel active backup assignment
     */
    public function cancelBackupAssignment(Request $request, $id): JsonResponse
    {
        $ride = Ride::find($id);
        if (!$ride) {
            return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
        }

        BackupChauffeurService::cancelBackup($ride);

        return response()->json([
            'success' => true,
            'message' => 'Backup assignment cancelled.',
        ]);
    }

    /**
     * Cancel a ride
     */
    public function cancel(Request $request, $id): JsonResponse
    {
        $rawId = trim((string)$id);
        $cleanId = ltrim($rawId, '#');
        $cleanId = preg_replace('/^(RIDE|DEL|DRV)-?/i', '', $cleanId);
        $reqType = strtolower(trim((string) $request->input('type', '')));

        if (str_contains($reqType, 'delivery') || str_contains($reqType, 'package') || str_starts_with(strtoupper($rawId), 'DEL')) {
            $del = \App\Models\PackageDelivery::where('id', $id)->orWhere('id', $cleanId)->orWhere('delivery_code', $rawId)->first();
            if ($del) {
                return $this->handlePackageDeliveryUpdate($del, 'cancelled', $request->user());
            }
        }

        if (str_contains($reqType, 'booking') || str_contains($reqType, 'hire') || str_contains($reqType, 'chauffeur') || str_starts_with(strtoupper($rawId), 'DRV')) {
            $bk = \App\Models\DriverBooking::where('id', $id)->orWhere('id', $cleanId)->orWhere('booking_code', $rawId)->first();
            if ($bk) {
                return $this->updateStatus($request->merge(['status' => 'cancelled', 'type' => 'driver_booking']), $id);
            }
        }

        $ride = null;
        if (is_numeric($cleanId)) {
            $ride = Ride::find($cleanId);
        }
        if (!$ride && is_numeric($id)) {
            $ride = Ride::find($id);
        }
        if (!$ride) {
            $ride = Ride::where('digital_receipt_code', $rawId)->first();
        }
        if (!$ride) {
            // Also check PackageDelivery and DriverBooking models
            $del = \App\Models\PackageDelivery::where('id', $id)->orWhere('id', $cleanId)->first();
            if ($del) {
                return $this->updateStatus($request->merge(['status' => 'cancelled']), $id);
            }
            $bk = \App\Models\DriverBooking::where('id', $id)->orWhere('id', $cleanId)->first();
            if ($bk) {
                return $this->updateStatus($request->merge(['status' => 'cancelled']), $id);
            }

            session()->forget('active_guest_ride_id');
            return response()->json([
                'success' => true,
                'message' => 'Ride not found or already cancelled.',
                'status' => 'not_found',
            ], 200);
        }

        if ($ride->status === 'cancelled') {
            session()->forget('active_guest_ride_id');
            return response()->json([
                'success' => true,
                'message' => 'Ride is already cancelled.',
                'status' => 'cancelled',
                'ride_id' => $ride->id,
            ], 200);
        }

        if ($ride->status === 'completed') {
            return response()->json([
                'success' => false,
                'error' => 'Ride has already been completed and cannot be cancelled.',
                'status' => 'completed',
            ], 400);
        }

        $user = \App\Http\Controllers\Api\DriverApiController::resolveUser($request) ?? $request->user();
        $isGuestOwner = !$user && session('active_guest_ride_id') && (int) session('active_guest_ride_id') === (int) $ride->id;
        $isAdmin = $user && strtolower((string) ($user->role ?? '')) === 'admin';
        $isRiderOwner = $user && (int) $user->id === (int) $ride->rider_id;
        $isAssignedDriver = $user && $ride->driver_id && (int) $user->id === (int) $ride->driver_id;

        if (!$isGuestOwner && !$isAdmin && !$isRiderOwner && !$isAssignedDriver) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to cancel this ride.',
            ], 403);
        }

        $isUserDriver = $isAssignedDriver && !$isRiderOwner;
        $cancelledBy = $request->input('cancelled_by') ?: ($isUserDriver ? 'driver' : ($isAdmin ? 'admin' : 'rider'));
        $reason = $request->input('reason') ?: ($isUserDriver ? 'Your ride was cancelled by the driver.' : 'Ride request was cancelled by customer.');

        $cancelUpdate = [
            'status' => 'cancelled',
            'cancellation_reason' => $reason,
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('rides', 'cancelled_by')) {
            $cancelUpdate['cancelled_by'] = $cancelledBy;
        }
        if (\Illuminate\Support\Facades\Schema::hasColumn('rides', 'cancelled_at')) {
            $cancelUpdate['cancelled_at'] = now();
        }
        $ride->update($cancelUpdate);

        session()->forget('active_guest_ride_id');

        $affectedDriverIds = \App\Models\RideAssignment::where('ride_id', $ride->id)
            ->whereIn('status', ['pending', 'accepted', 'offered'])
            ->pluck('driver_id')
            ->toArray();
        if ($ride->driver_id) {
            $affectedDriverIds[] = $ride->driver_id;
        }
        $affectedDriverIds = array_values(array_unique(array_filter($affectedDriverIds)));

        \App\Models\RideAssignment::where('ride_id', $ride->id)
            ->whereNotIn('status', ['completed'])
            ->update(['status' => 'cancelled']);

        // If a driver was assigned to this ride, reset their availability only if they have no other active trip
        if ($ride->driver_id) {
            $driverUser = \App\Models\User::with('driverProfile')->find($ride->driver_id);
            if ($driverUser && $driverUser->driverProfile) {
                $otherActiveCount = Ride::where('driver_id', $ride->driver_id)
                    ->where('id', '!=', $ride->id)
                    ->whereIn('status', ['accepted', 'en_route', 'arrived', 'in_progress'])
                    ->count();
                if ($otherActiveCount === 0) {
                    $driverUser->driverProfile->update(['is_available' => true]);
                }
            }
        }

        try {
            if (class_exists(\App\Services\StripeService::class)) {
                \App\Services\StripeService::releaseRideHold($ride, $reason);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Ride cancel hold release notice for #{$ride->id}: " . $e->getMessage());
        }

        // Process customer wallet refund if prepaid via Stripe, Authorize.Net, or MoMo
        try {
            \App\Services\BookingRefundService::refundCustomerForCancelledBooking($ride, $ride->ride_type ?: 'ride', $reason);
        } catch (\Throwable $re) {
            \Illuminate\Support\Facades\Log::warning("Ride cancel wallet refund notice for #{$ride->id}: " . $re->getMessage());
        }

        try {
            if ($ride->rider_id && $cancelledBy !== 'rider' && class_exists(\App\Services\NotificationService::class)) {
                \App\Services\NotificationService::send(
                    $ride->rider_id,
                    'ride_cancelled',
                    'Ride Cancelled',
                    $reason,
                    $ride->id,
                    '/ride',
                    ['target_role' => 'rider', 'cancelled_by' => $cancelledBy]
                );
            }
            if ($cancelledBy !== 'driver' && !empty($affectedDriverIds) && class_exists(\App\Services\NotificationService::class)) {
                foreach ($affectedDriverIds as $dId) {
                    \App\Services\NotificationService::send(
                        (int) $dId,
                        'ride_cancelled',
                        'Ride Cancelled by Rider',
                        "Ride #{$ride->id} ({$ride->pickup_location} → {$ride->dropoff_location}) was cancelled by the rider.",
                        $ride->id,
                        '/driver/dashboard',
                        [
                            'target_role' => 'driver',
                            'ride_id' => $ride->id,
                            'cancelled_by' => $cancelledBy,
                            'reason' => $reason,
                        ]
                    );
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Ride cancel notification notice for #{$ride->id}: " . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Ride cancelled successfully.',
            'status' => 'cancelled',
            'ride_id' => $ride->id,
        ], 200);
    }

    /**
     * Initiate a real Mobile Money (ExpressPay Ghana / MTN MoMo) payment prompt BEFORE issuing a ride request.
     * Ensures no ride request is created or dispatched until MoMo payment succeeds.
     */
    public function initiateMomoPreAuth(Request $request): JsonResponse
    {
        $request->validate([
            'amount' => 'required|numeric|min:1',
            'momo_phone' => 'required|string|min:9|max:20',
            'momo_network' => 'nullable|string|max:30',
            'currency' => 'nullable|string|max:10',
        ]);

        $user = $request->user() ?? \App\Http\Controllers\Api\DriverApiController::resolveUser($request);
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $amount = round((float) $request->input('amount'), 2);
        $currency = \App\Services\CurrencyExchangeService::normalizeCurrencyCode($request->input('currency', 'GHS'));
        if ($currency !== 'GHS') {
            $amount = max(1.0, \App\Services\CurrencyExchangeService::convertExact($amount, $currency, 'GHS', 2));
            $currency = 'GHS';
        }

        $phone = \App\Services\MomoPaymentService::normalizePhoneNumber((string) $request->input('momo_phone'));
        $network = strtoupper(trim((string) $request->input('momo_network', 'MTN')));
        $txnRef = 'MOMO-PRE-' . strtoupper(Str::random(10));

        // 1. ExpressPay Ghana live/sandbox checkout prompt
        if (\App\Services\SettingService::isExpressPayEnabled()) {
            $epRes = \App\Services\ExpressPayService::createPayment([
                'service_type' => 'ride',
                'service_id' => 0,
                'amount' => $amount,
                'currency' => 'GHS',
                'customer_name' => $user->name ?: 'RideMyCars Rider',
                'customer_email' => $user->email ?: 'customer@ridemycars.com',
                'customer_phone' => $phone,
                'user_id' => $user->id,
                'order_desc' => "RideMyCars Ride Fare Pre-Payment ({$txnRef})",
            ]);

            if (!empty($epRes['success']) && !empty($epRes['token'])) {
                $token = (string) $epRes['token'];
                \App\Models\PaymentTransaction::create([
                    'transaction_ref' => $token,
                    'user_id' => $user->id,
                    'country' => 'GHA',
                    'currency' => 'GHS',
                    'amount' => $amount,
                    'gross_amount' => $amount,
                    'payment_method' => 'momo',
                    'provider' => 'ExpressPay_' . $network,
                    'status' => 'pending',
                    'service_vertical' => 'RIDE_HAILING',
                    'gateway_response' => array_merge($epRes, ['phone' => $phone, 'network' => $network]),
                ]);

                return response()->json([
                    'success' => true,
                    'requires_checkout' => true,
                    'payment_status' => 'pending',
                    'transaction_ref' => $token,
                    'token' => $token,
                    'checkout_url' => $epRes['checkout_url'] ?? null,
                    'message' => 'Mobile Money payment prompt created. Complete payment to issue your ride request.',
                ]);
            }
        }

        // 2. Fallback: MTN MoMo direct Request-to-Pay API if configured
        $apiUser = config('services.momo.api_user');
        $apiKey = config('services.momo.api_key');
        $subscriptionKey = config('services.momo.subscription_key');

        if (!empty($apiUser) && !empty($apiKey) && !empty($subscriptionKey)) {
            try {
                $uuid = (string) Str::uuid();
                $targetEnv = config('services.momo.target_environment', 'sandbox');
                $response = \Illuminate\Support\Facades\Http::withHeaders([
                    'X-Reference-Id' => $uuid,
                    'X-Target-Environment' => $targetEnv,
                    'Ocp-Apim-Subscription-Key' => $subscriptionKey,
                    'Content-Type' => 'application/json',
                ])->timeout(10)->post('https://ericssonbasicapi2.azure-api.net/collection/v1_0/requesttopay', [
                    'amount' => (string) $amount,
                    'currency' => 'GHS',
                    'externalId' => $txnRef,
                    'payer' => ['partyIdType' => 'MSISDN', 'partyId' => $phone],
                    'payerMessage' => 'RideMyCars Trip Payment',
                    'payeeNote' => $txnRef,
                ]);

                if ($response->successful()) {
                    \App\Models\PaymentTransaction::create([
                        'transaction_ref' => $uuid,
                        'user_id' => $user->id,
                        'country' => 'GHA',
                        'currency' => 'GHS',
                        'amount' => $amount,
                        'gross_amount' => $amount,
                        'payment_method' => 'momo',
                        'provider' => 'MoMo_' . $network,
                        'status' => 'pending',
                        'service_vertical' => 'RIDE_HAILING',
                        'gateway_response' => ['phone' => $phone, 'network' => $network, 'x_reference_id' => $uuid],
                    ]);

                    return response()->json([
                        'success' => true,
                        'requires_checkout' => false,
                        'payment_status' => 'pending',
                        'transaction_ref' => $uuid,
                        'token' => $uuid,
                        'message' => "Payment prompt sent to {$phone} ({$network}). Approve the prompt on your phone, then tap Verify Payment.",
                    ]);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('[RideController::initiateMomoPreAuth] MoMo API error: ' . $e->getMessage());
            }
        }

        return response()->json([
            'success' => false,
            'message' => 'Mobile Money gateway could not initiate a payment prompt right now. Please try again or use Cash Direct Pay.',
        ], 503);
    }

    /**
     * Verify a pre-ride Mobile Money payment before allowing ride creation/dispatch.
     */
    public function verifyMomoPreAuth(Request $request): JsonResponse
    {
        $request->validate([
            'transaction_ref' => 'required|string|max:120',
        ]);

        $user = $request->user() ?? \App\Http\Controllers\Api\DriverApiController::resolveUser($request);
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $ref = trim((string) $request->input('transaction_ref'));
        $txn = \App\Models\PaymentTransaction::where('transaction_ref', $ref)
            ->where('user_id', $user->id)
            ->first();

        if (!$txn) {
            return response()->json([
                'success' => false,
                'paid' => false,
                'message' => 'Payment transaction not found.',
            ], 404);
        }

        if (in_array($txn->status, ['paid', 'succeeded', 'completed'], true)) {
            return response()->json([
                'success' => true,
                'paid' => true,
                'transaction_ref' => $txn->transaction_ref,
                'message' => 'Mobile Money payment confirmed.',
            ]);
        }

        // Query ExpressPay Ghana transaction status
        if (str_starts_with((string) $txn->provider, 'ExpressPay') && \App\Services\SettingService::isExpressPayEnabled()) {
            $queryRes = \App\Services\ExpressPayService::queryTransaction($ref);
            $resultCode = (int) ($queryRes['result'] ?? 0);
            if (!empty($queryRes['success']) && $resultCode === 1) {
                $txn->update([
                    'status' => 'paid',
                    'paid_at' => now(),
                    'gateway_response' => array_merge((array) $txn->gateway_response, ['verify_response' => $queryRes]),
                ]);
                return response()->json([
                    'success' => true,
                    'paid' => true,
                    'transaction_ref' => $txn->transaction_ref,
                    'message' => 'Mobile Money payment verified. Issuing your ride request...',
                ]);
            }

            return response()->json([
                'success' => false,
                'paid' => false,
                'status' => 'pending',
                'message' => $queryRes['result-text'] ?? 'Payment has not been completed yet. Please approve the MoMo prompt first.',
            ], 200);
        }

        return response()->json([
            'success' => false,
            'paid' => false,
            'status' => $txn->status,
            'message' => 'Payment is still awaiting confirmation from your Mobile Money provider.',
        ], 200);
    }

    /**
     * Submit or update a rating & review for a completed ride (or chauffeur booking).
     */
    public function submitReview(Request $request, $id): JsonResponse
    {
        $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:500',
            'review_text' => 'nullable|string|max:500',
        ]);

        $user = $request->user()
            ?? auth('sanctum')->user()
            ?? auth()->user()
            ?? \App\Http\Controllers\Api\DriverApiController::resolveUser($request);

        $rating = (int) $request->input('rating');
        $comment = trim((string) ($request->input('comment') ?? $request->input('review_text') ?? ''));

        $ride = Ride::find($id);
        if (!$ride) {
            // Fallback: check if it's a DriverBooking
            $booking = \App\Models\DriverBooking::find($id);
            if ($booking) {
                $clientId = $user?->id ?? $booking->client_id ?? 1;
                $review = \App\Models\DriverReview::updateOrCreate(
                    [
                        'driver_booking_id' => $booking->id,
                        'client_id' => $clientId,
                    ],
                    [
                        'driver_profile_id' => $booking->driver_profile_id,
                        'rating' => $rating,
                        'review_text' => $comment !== '' ? $comment : 'Great chauffeur service!',
                    ]
                );
                if ($booking->driver_id) {
                    self::recalculateDriverRating($booking->driver_id, $booking->driver_profile_id);
                }
                return response()->json([
                    'success' => true,
                    'message' => 'Thank you! Your driver rating has been submitted.',
                    'review' => $review,
                ]);
            }
            return response()->json(['success' => false, 'error' => 'Ride not found'], 404);
        }

        $userId = $user?->id ?? $ride->rider_id;
        if ($userId && $userId == $ride->driver_id && $ride->driver_id != $ride->rider_id) {
            $type = 'driver_to_rider';
            $revieweeId = $ride->rider_id;
        } else {
            $type = 'rider_to_driver';
            $revieweeId = $ride->driver_id;
            $userId = $ride->rider_id ?? $userId;
        }

        $review = \App\Models\RideReview::updateOrCreate(
            [
                'ride_id' => $ride->id,
                'type' => $type,
            ],
            [
                'reviewer_id' => $userId,
                'reviewee_id' => $revieweeId,
                'rating' => $rating,
                'comment' => $comment,
            ]
        );

        if ($type === 'rider_to_driver' && $revieweeId) {
            self::recalculateDriverRating($revieweeId);
            try {
                \App\Services\NotificationService::notifyReviewReceived(
                    $revieweeId,
                    $user?->name ?? $ride->passenger_name ?? 'Rider',
                    $rating,
                    $comment,
                    $ride->id
                );
            } catch (\Throwable $e) {}
        }

        return response()->json([
            'success' => true,
            'message' => 'Thank you! Your driver rating has been submitted.',
            'rating' => $rating,
            'review' => $review,
        ]);
    }

    /**
     * Recalculate and persist a driver's average rating across RideReview and DriverReview.
     */
    public static function recalculateDriverRating(?int $driverUserId = null, ?int $driverProfileId = null): void
    {
        try {
            $dp = null;
            if ($driverProfileId) {
                $dp = \App\Models\DriverProfile::find($driverProfileId);
            }
            if (!$dp && $driverUserId) {
                $dp = \App\Models\DriverProfile::where('user_id', $driverUserId)->first();
            }
            if (!$dp) return;

            $uid = $driverUserId ?? $dp->user_id;
            $rideRatings = $uid
                ? \App\Models\RideReview::where('reviewee_id', $uid)
                    ->where('type', 'rider_to_driver')
                    ->pluck('rating')
                    ->toArray()
                : [];
            $chauffeurRatings = \App\Models\DriverReview::where('driver_profile_id', $dp->id)
                ->pluck('rating')
                ->toArray();

            $all = array_merge($rideRatings, $chauffeurRatings);
            if (count($all) > 0) {
                $avg = round(array_sum($all) / count($all), 2);
                $dp->update(['rating' => $avg]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("recalculateDriverRating warning: " . $e->getMessage());
        }
    }
}
