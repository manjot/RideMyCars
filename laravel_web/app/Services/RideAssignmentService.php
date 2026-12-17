<?php

namespace App\Services;

use App\Models\Ride;
use App\Models\RideAssignment;
use App\Models\DriverProfile;

class RideAssignmentService
{
    /**
     * Haversine formula to compute distance between two GPS coordinates in kilometers.
     */
    public static function haversineDistance(?float $lat1, ?float $lng1, ?float $lat2, ?float $lng2): float
    {
        if (is_null($lat1) || is_null($lng1) || is_null($lat2) || is_null($lng2)) {
            return 99999.0;
        }

        $earthRadius = 6371; // Earth radius in kilometers

        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) * sin($dLat / 2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($dLng / 2) * sin($dLng / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return round($earthRadius * $c, 3);
    }

    /**
     * Proximity-based driver matching: Finds the closest available driver using expanding radius search.
     */
    public static function assignNextDriver(Ride $ride)
    {
        // 0. PAYMENT GATE: Drivers cannot be searched or dispatched unless payment is confirmed, authorized, on hold, or cash
        $rawMethod = strtolower((string)($ride->payment_method ?? ''));
        $isCashTrip = in_array($rawMethod, ['cash', 'cash_direct', 'cash_on_trip', 'cash_payment'], true) || str_contains($rawMethod, 'cash');

        $allowedPaymentStatuses = ['hold', 'authorized', 'authorized_hold', 'paid', 'pending_cash'];
        if ($isCashTrip) {
            $allowedPaymentStatuses[] = 'pending';
        }

        $currentPaymentStatus = strtolower((string) ($ride->payment_status ?? ''));
        if (!in_array($currentPaymentStatus, $allowedPaymentStatuses, true)) {
            \Illuminate\Support\Facades\Log::info("RideAssignmentService: Driver matching blocked for ride #{$ride->id}. Payment method '{$rawMethod}' with status '{$currentPaymentStatus}' requires payment completion first.");
            return null;
        }

        // Must still be an unassigned pending ride
        if ($ride->status !== 'pending' || !is_null($ride->driver_id)) {
            return null;
        }

        // Deduplication: If an active unexpired assignment is already running for this ride, reuse it
        $existingPendingAssignment = RideAssignment::where('ride_id', $ride->id)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->first();
        if ($existingPendingAssignment) {
            return $existingPendingAssignment;
        }

        // Record timestamp when driver search actually started
        if (is_null($ride->driver_search_started_at)) {
            $ride->update(['driver_search_started_at' => now()]);
        }

        // 1. Exclude drivers who explicitly rejected or currently have an active unexpired offer
        $excludedDriverIds = RideAssignment::where('ride_id', $ride->id)
            ->where(function ($q) {
                $q->where('status', 'rejected')
                  ->orWhere(function ($sq) {
                      $sq->where('status', 'pending')->where('expires_at', '>', now());
                  });
            })
            ->pluck('driver_id')
            ->toArray();

        // 2. Count active ongoing rides per driver:
        //    - Drivers with >= 2 active/queued rides are excluded completely.
        //    - Free drivers (0 active rides) are prioritized first.
        //    - Drivers with 1 active ongoing ride (and is_live=true) can receive nearby queued next-trip offers if no free driver is available.
        $activeCountsByDriver = Ride::whereIn('status', ['accepted', 'en_route', 'arrived', 'in_progress'])
            ->whereNotNull('driver_id')
            ->selectRaw('driver_id, COUNT(*) as cnt')
            ->groupBy('driver_id')
            ->pluck('cnt', 'driver_id')
            ->toArray();

        $fullyBusyDriverIds = array_keys(array_filter($activeCountsByDriver, fn ($cnt) => (int) $cnt >= 2));

        $allExcluded = array_values(array_unique(array_merge(
            $excludedDriverIds,
            $fullyBusyDriverIds,
            $ride->rider_id ? [(int) $ride->rider_id] : []
        )));

        // 3. Get all live (active) drivers (both free is_available=true and busy-on-1-trip drivers)
        DriverProfile::ensureVehicleVerificationColumnsExist();
        $query = DriverProfile::where('is_live', true)
            ->where(function ($availQ) use ($activeCountsByDriver) {
                $availQ->where('is_available', true);
                $singleTripDriverIds = array_keys(array_filter($activeCountsByDriver, fn ($cnt) => (int) $cnt === 1));
                if (!empty($singleTripDriverIds)) {
                    $availQ->orWhereIn('user_id', $singleTripDriverIds);
                }
            })
            ->whereNotIn('user_id', $allExcluded)
            ->whereHas('user', function ($uq) {
                $uq->whereIn('role', ['driver', 'chauffeur']);
            });

        // Requirement 5: Drivers upgraded to Chauffeurs operating in Chauffeur mode
        // must NOT receive regular ride requests.
        $query->where(function ($q) {
            $q->where(function ($sub) {
                $sub->where('is_chauffeur', false)
                    ->orWhereNull('is_chauffeur');
            })->orWhere(function ($sub) {
                // If they are a chauffeur, only allow regular rides if Active Chauffeur Switch is OFFLINE
                $sub->where('is_chauffeur', true)
                    ->where(function ($cMode) {
                        $cMode->where('active_chauffeur_online', false)
                              ->orWhereNull('active_chauffeur_online');
                    })
                    ->where(function ($cMode2) {
                        $cMode2->where('chauffeur_mode', false)
                               ->orWhereNull('chauffeur_mode');
                    });
            });
        });

        // Prioritize active drivers who have recent activity over ghost/seed accounts
        $onlineDrivers = $query->get()->sortByDesc(function ($driver) {
            return $driver->last_location_update ? $driver->last_location_update->timestamp : 0;
        });

        if ($onlineDrivers->isEmpty()) {
            return null;
        }

        // 4. Determine verified ride country
        $rideCountry = \App\Services\CountryService::detectCountryFromLocation(
            ($ride->pickup_location ?? '') . ' ' . ($ride->dropoff_location ?? ''),
            $ride->pickup_lat,
            $ride->pickup_lng
        ) ?? \App\Services\CountryService::normalizeToCode($ride->driver_country ?? $ride->country ?? null)
          ?? 'IND';

        $pickupLat = $ride->pickup_lat;
        $pickupLng = $ride->pickup_lng;

        // If pickup coordinates aren't set, attempt geocoding once
        if (is_null($pickupLat) || is_null($pickupLng)) {
            if (!empty($ride->pickup_location)) {
                try {
                    $geoRes = app(\App\Http\Controllers\Api\PlacesApiController::class)->geocode(request()->merge(['query' => $ride->pickup_location]));
                    $geoData = $geoRes->getData(true);
                    if (!empty($geoData['lat']) && !empty($geoData['lng'])) {
                        $pickupLat = (float) $geoData['lat'];
                        $pickupLng = (float) $geoData['lng'];
                        $ride->update(['pickup_lat' => $pickupLat, 'pickup_lng' => $pickupLng]);
                    }
                } catch (\Throwable $e) {}
            }
        }

        // If coordinates still missing, NEVER assign randomly to overseas drivers
        if (is_null($pickupLat) || is_null($pickupLng)) {
            \Illuminate\Support\Facades\Log::info("RideAssignmentService: Cannot proximity dispatch ride #{$ride->id} because pickup coordinates are missing.");
            return null;
        }

        // Strict 10.0 km proximity matching based on country-configured dispatch_radius_km
        $countryPricing = \App\Models\CountryPricing::forCountry($rideCountry);
        $maxRadius = (float)($countryPricing->dispatch_radius_km ?? 10.0);
        if ($maxRadius <= 0.0 || $maxRadius > 10.0) {
            $maxRadius = 10.0;
        }

        // Normalize requested ride vehicle category for strict category matching
        $requestedCategory = DriverProfile::normalizeVehicleCategory($ride->vehicle_type);

        // Filter drivers strictly within 10 km in the same country AND matching the selected vehicle category
        $chosenDriver = $onlineDrivers->map(function ($driver) use ($pickupLat, $pickupLng, $activeCountsByDriver) {
            $dist = self::haversineDistance($pickupLat, $pickupLng, $driver->current_lat, $driver->current_lng);
            $driver->distance_km = $dist;
            $driver->active_ride_count = (int) ($activeCountsByDriver[$driver->user_id] ?? 0);
            return $driver;
        })
        ->filter(function ($d) use ($maxRadius, $rideCountry, $requestedCategory) {
            // Must have valid GPS coordinates
            if (is_null($d->current_lat) || is_null($d->current_lng)) {
                return false;
            }

            // Must match operating country
            $driverUser = $d->user ?? \App\Models\User::find($d->user_id);
            $rawDriverCountry = $d->country ?? $driverUser?->country ?? null;
            $driverCountry = \App\Services\CountryService::normalizeToCode($rawDriverCountry);
            if (!$driverCountry && $d->current_lat && $d->current_lng) {
                $driverCountry = \App\Services\CountryService::detectCountryFromLocation(null, $d->current_lat, $d->current_lng);
            }

            if ($driverCountry !== $rideCountry) {
                return false;
            }

            // Strict Vehicle Category Matching:
            // When rider selected a vehicle category (e.g. Economy, Standard/Comfort, Luxury SUV),
            // ONLY dispatch to drivers whose approved/assigned vehicle category matches!
            if (!empty($requestedCategory)) {
                $driverCategory = $d->effective_vehicle_category;
                if ($driverCategory !== $requestedCategory) {
                    return false;
                }
            }

            // Must be within strict 10.0 km radius
            return $d->distance_km <= $maxRadius;
        })
        ->sortBy(function ($d) {
            // Always prioritize free drivers (active_ride_count == 0) ahead of drivers finishing a trip, then closest distance
            return sprintf('%d_%010.3f', $d->active_ride_count, $d->distance_km);
        })
        ->first();

        if (!$chosenDriver) {
            return null;
        }

        // Create assignment for the closest eligible driver (valid for the full ride waiting window)
        $waitMinutes = \App\Services\SettingService::getRideWaitingTimeMinutes();
        $offerExpiresAt = ($ride->expires_at && $ride->expires_at->gt(now()))
            ? $ride->expires_at
            : now()->addMinutes($waitMinutes);

        $assignment = RideAssignment::create([
            'ride_id' => $ride->id,
            'driver_id' => $chosenDriver->user_id,
            'status' => 'pending',
            'expires_at' => $offerExpiresAt,
        ]);
        \App\Services\NotificationService::notifyDriverRideAssigned($ride, $chosenDriver->user_id);
        return $assignment;
    }
}
