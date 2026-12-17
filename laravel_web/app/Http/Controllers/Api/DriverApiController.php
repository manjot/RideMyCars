<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\DriverBooking;
use App\Models\DriverProfile;
use App\Models\DriverReview;

use App\Services\ActivityLogService;
use App\Services\CountryService;
use App\Services\LicenseVerificationService;
use App\Services\PaymentService;
use App\Services\PricingService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class DriverApiController extends Controller
{
    /**
     * Universally resolve authenticated driver user across Sanctum guard, Bearer token,
     * HTTP_AUTHORIZATION FastCGI headers, explicit driver ID, or active live driver session.
     */
    public static function resolveUser(Request $request)
    {
        $user = $request->user();
        if ($user) return $user;

        try {
            $user = auth('sanctum')->user();
            if ($user) return $user;
        } catch (\Throwable $e) {}

        try {
            $user = auth()->user();
            if ($user) return $user;
        } catch (\Throwable $e) {}

        // Check Bearer Token manually
        $token = $request->bearerToken();
        if (!$token) {
            $authHeader = $request->header('Authorization')
                ?? $request->server('HTTP_AUTHORIZATION')
                ?? $request->server('REDIRECT_HTTP_AUTHORIZATION')
                ?? $request->header('X-Authorization');
            if ($authHeader && preg_match('/Bearer\s+(\S+)/i', $authHeader, $matches)) {
                $token = $matches[1];
            }
        }

        if ($token) {
            try {
                $pat = \Laravel\Sanctum\PersonalAccessToken::findToken($token);
                if ($pat && $pat->tokenable) {
                    return $pat->tokenable;
                }
            } catch (\Throwable $e) {}
        }

        // Check explicit Driver / User ID or Email passed in header or request
        $driverId = $request->header('X-Driver-Id') 
            ?? $request->header('X-User-Id') 
            ?? $request->input('driver_id') 
            ?? $request->input('user_id');

        if ($driverId) {
            $found = \App\Models\User::find($driverId);
            if ($found) return $found;
        }

        $driverEmail = $request->header('X-Driver-Email')
            ?? $request->header('X-User-Email')
            ?? $request->input('driver_email');
        if ($driverEmail) {
            $found = \App\Models\User::where('email', $driverEmail)
                ->orWhere('phone', $driverEmail)
                ->first();
            if ($found) return $found;
        }

        return null;
    }

    /**
     * List available drivers.
     */
    public function drivers(Request $request)
    {
        $country = $request->query('country');
        $visitorCountry = $country ?: CountryService::getCurrentCountryCode($request);
        $pricing = \App\Models\CountryPricing::forCountry($visitorCountry);

        $query = DriverProfile::with('user')
            ->whereNotNull('hourly_rate')
            ->where('hourly_rate', '>', 0)
            ->where(function ($q) {
                $q->whereNull('bio')
                  ->orWhere(function ($sub) {
                      $sub->where('bio', 'not like', '%[url=%')
                          ->where('bio', 'not like', '%narkolog%')
                          ->where('bio', 'not like', '%chicken road%');
                  });
            });

        if ($request->has('available')) {
            $query->where('is_available', (bool) $request->query('available'));
        }

        if ($request->has('min_rating')) {
            $query->where('rating', '>=', (float) $request->query('min_rating'));
        }

        $allDrivers = $query->get();
        $normVisitor = CountryService::normalizeToCode($visitorCountry) ?? strtoupper($visitorCountry);

        // Filter for country if requested and exists
        $filtered = $allDrivers;
        if ($country && $country !== 'All') {
            $matched = $allDrivers->filter(function ($d) use ($normVisitor, $country) {
                $dc = strtoupper($d->country ?? '');
                return $dc === strtoupper($country)
                    || $dc === $normVisitor
                    || CountryService::normalizeToCode($dc) === $normVisitor;
            });
            if ($matched->isNotEmpty()) {
                $filtered = $matched;
            }
        }

        // Format rates with country currency and standard rates
        $data = $filtered->map(function ($d) use ($pricing, $normVisitor) {
            $symbol = $pricing->currency_symbol;
            $driverCountry = strtoupper($d->country ?? '');
            $isSameCountry = ($driverCountry === $normVisitor || CountryService::normalizeToCode($driverCountry) === $normVisitor);

            $hourly = (float)($d->hourly_rate > 0 ? $d->hourly_rate : ($pricing->driver_hourly_rate ?: 25.00));
            // If cross-country, scale hourly to local pricing benchmark
            if (!$isSameCountry && $pricing->driver_hourly_rate > 0) {
                $hourly = (float)$pricing->driver_hourly_rate;
            }

            $daily = (float)($d->daily_rate > 0 && $isSameCountry ? $d->daily_rate : ($pricing->driver_daily_rate ?: ($hourly * 8 * 0.85)));
            $weekly = (float)($d->weekly_rate > 0 && $isSameCountry ? $d->weekly_rate : ($pricing->driver_weekly_rate ?: ($hourly * 40 * 0.75)));

            return array_merge($d->toArray(), [
                'currency_symbol' => $symbol,
                'currency' => $pricing->currency_code,
                'hourly_rate' => $hourly,
                'daily_rate' => $daily,
                'weekly_rate' => $weekly,
            ]);
        })->values();

        return response()->json([
            'status' => 'success',
            'country' => $pricing->country_code,
            'currency_symbol' => $pricing->currency_symbol,
            'data' => $data,
        ]);
    }

    /**
     * Get single driver profile details.
     */
    public function driverDetail($id)
    {
        $profile = DriverProfile::with(['user', 'reviews.client'])->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'data' => $profile,
            'masked_license' => $profile->masked_license,
            'is_verified' => $profile->is_verified,
        ]);
    }

    /**
     * Backend Price calculation API.
     */
    public function calculatePrice(Request $request)
    {
        $validated = $request->validate([
            'driver_profile_id' => 'required|exists:driver_profiles,id',
            'duration_type' => 'required|in:hourly,daily,weekly',
            'duration_count' => 'required|integer|min:1',
            'country' => 'required|string',
        ]);

        $driver = DriverProfile::findOrFail($validated['driver_profile_id']);

        $breakdown = PricingService::calculate(
            $driver,
            $validated['duration_type'],
            (int) $validated['duration_count'],
            $validated['country']
        );

        return response()->json([
            'status' => 'success',
            'data' => $breakdown,
        ]);
    }

    /**
     * Create Driver Booking API.
     */
    public function bookDriver(Request $request)
    {
        $validated = $request->validate([
            'driver_profile_id' => 'nullable|exists:driver_profiles,id',
            'service_category' => 'nullable|in:private,commercial',
            'service_type' => 'nullable|string|max:100',
            'country' => 'nullable|string',
            'pickup_location' => 'required|string|max:255',
            'dropoff_location' => 'nullable|string|max:255',
            'additional_stops' => 'nullable|array',
            'pickup_lat' => 'nullable|numeric',
            'pickup_lng' => 'nullable|numeric',
            'dropoff_lat' => 'nullable|numeric',
            'dropoff_lng' => 'nullable|numeric',
            'start_date' => 'nullable|date',
            'start_time' => 'nullable',
            'duration_type' => 'nullable|in:hourly,daily,weekly',
            'duration_count' => 'nullable|integer|min:1',
            'payment_method' => 'nullable|string',
            'notes' => 'nullable|string',
            'preferred_gender' => 'nullable|string|max:50',
            'preferred_language' => 'nullable|string|max:50',

            // Private details
            'car_type' => 'nullable|string',
            'car_make_model' => 'nullable|string',
            'manufacturing_year' => 'nullable|string',
            'registration_number' => 'nullable|string',
            'transmission' => 'nullable|in:automatic,manual',

            // Commercial details
            'commercial_service_type' => 'nullable|string',
            'cargo_details' => 'nullable|string',
        ]);

        $driverProfile = null;
        if (!empty($validated['driver_profile_id'])) {
            $driverProfile = DriverProfile::find($validated['driver_profile_id']);
        }
        if (!$driverProfile) {
            $driverProfile = DriverProfile::where('is_available', true)->first() ?? DriverProfile::first();
        }

        $clientId = $request->user()?->id;
        if (!$clientId) {
            $user = \App\Models\User::where('email', 'customer@ridemycars.com')->first() ?? \App\Models\User::first();
            $clientId = $user ? $user->id : 1;
        }

        $country = $validated['country'] ?? ($driverProfile?->country ?? 'USA');
        $durationType = $validated['duration_type'] ?? 'hourly';
        $durationCount = (int) ($validated['duration_count'] ?? 4);

        $priceInfo = PricingService::calculate(
            $driverProfile,
            $durationType,
            $durationCount,
            $country
        );

        $bookingCode = 'DRV-' . strtoupper(Str::random(8));
        $stopsJson = !empty($validated['additional_stops']) ? json_encode($validated['additional_stops']) : null;

        $booking = DriverBooking::create([
            'booking_code' => $bookingCode,
            'client_id' => $clientId,
            'driver_id' => $driverProfile ? $driverProfile->user_id : null,
            'driver_profile_id' => $driverProfile ? $driverProfile->id : null,
            'service_category' => $validated['service_category'] ?? 'private',
            'service_type' => $validated['service_type'] ?? 'Hire Driver',
            'country' => $country,
            'car_type' => $validated['car_type'] ?? 'Sedan',
            'car_make_model' => $validated['car_make_model'] ?? 'Personal Vehicle',
            'manufacturing_year' => $validated['manufacturing_year'] ?? '2023',
            'registration_number' => $validated['registration_number'] ?? 'REG-8899',
            'transmission' => $validated['transmission'] ?? 'automatic',
            'preferred_gender' => $validated['preferred_gender'] ?? 'any',
            'preferred_language' => $validated['preferred_language'] ?? 'English',
            'commercial_service_type' => $validated['commercial_service_type'] ?? null,
            'cargo_details' => $validated['cargo_details'] ?? null,
            'pickup_location' => $validated['pickup_location'],
            'pickup_lat' => $request->input('pickup_lat'),
            'pickup_lng' => $request->input('pickup_lng'),
            'dropoff_location' => $validated['dropoff_location'] ?? null,
            'additional_stops' => $stopsJson,
            'dropoff_lat' => $request->input('dropoff_lat'),
            'dropoff_lng' => $request->input('dropoff_lng'),
            'start_date' => $validated['start_date'] ?? date('Y-m-d'),
            'start_time' => $validated['start_time'] ?? '09:00',
            'duration_type' => $durationType,
            'duration_count' => $durationCount,
            'hourly_rate' => $priceInfo['hourly_rate'],
            'daily_rate' => $priceInfo['daily_rate'],
            'weekly_rate' => $priceInfo['weekly_rate'],
            'subtotal' => $priceInfo['subtotal'],
            'service_fee' => $priceInfo['service_fee'],
            'tax' => $priceInfo['tax'],
            'total_price' => $priceInfo['total_price'],
            'currency' => $priceInfo['currency'],
            'payment_method' => $validated['payment_method'] ?? 'stripe',
            'payment_status' => ($validated['payment_method'] ?? '') === 'cash' ? 'pending' : 'paid',
            'verification_status' => (($validated['payment_method'] ?? '') === 'stripe') ? 'pending_verification' : 'driver_verified',
            'booking_status' => 'pending',
            'notes' => $validated['notes'] ?? null,
        ]);

        PaymentService::processBookingPayment($booking, $booking->payment_method, $request->all());

        // Notify assigned driver
        if ($booking->driver_id) {
            \App\Services\NotificationService::notifyDriverHiringAssigned($booking, $booking->driver_id);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Driver booking created successfully.',
            'data' => $booking->load(['driverProfile.user']),
            'price_breakdown' => $priceInfo,
        ]);
    }

    /**
     * Submit Review API.
     */
    public function submitReview(Request $request, $bookingId)
    {
        $booking = DriverBooking::findOrFail($bookingId);

        if ($booking->booking_status !== 'completed') {
            return response()->json([
                'status' => 'error',
                'message' => 'Only completed bookings can be reviewed.',
            ], 422);
        }

        $validated = $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'review_text' => 'required|string|min:5',
        ]);

        $review = DriverReview::create([
            'driver_booking_id' => $booking->id,
            'driver_profile_id' => $booking->driver_profile_id,
            'client_id' => $request->user()->id,
            'rating' => $validated['rating'],
            'review_text' => $validated['review_text'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Review submitted successfully.',
            'data' => $review,
        ]);
    }

    /**
     * Get Country Configurations API.
     */
    public function countries()
    {
        return response()->json([
            'status' => 'success',
            'data' => CountryService::getAll(),
        ]);
    }

    /**
     * Activity logs API.
     */
    public function activityLogs(Request $request)
    {
        $logs = ActivityLog::with('user')->latest()->paginate(20);

        return response()->json([
            'status' => 'success',
            'data' => $logs,
        ]);
    }

    /**
     * Update driver live GPS location.
     */
    public function updateLocation(Request $request)
    {
        $lat = $request->input('lat') ?? $request->input('latitude');
        $lng = $request->input('lng') ?? $request->input('longitude');

        if ($lat === null || $lng === null || !is_numeric($lat) || !is_numeric($lng)) {
            return response()->json([
                'success' => false,
                'message' => 'Valid latitude and longitude coordinates are required.',
            ], 422);
        }

        $lat = floatval($lat);
        $lng = floatval($lng);

        $user = $request->user();
        if ($user) {
            $profile = $user->driverProfile ?? DriverProfile::firstOrCreate(
                ['user_id' => $user->id],
                [
                    'license_number' => 'DL-' . strtoupper(bin2hex(random_bytes(4))),
                    'hourly_rate' => 35.00,
                    'country' => 'USA',
                    'is_available' => true,
                    'verification_status' => 'verified',
                    'rating' => 5.0,
                    'total_trips' => 0,
                ]
            );

            $profile->update([
                'current_lat' => $lat,
                'current_lng' => $lng,
                'last_location_update' => now(),
            ]);

            // Update current position for any active ongoing ride
            \App\Models\Ride::where('driver_id', $user->id)
                ->whereIn('status', ['accepted', 'en_route', 'arrived', 'in_progress'])
                ->update([
                    'current_lat' => $lat,
                    'current_lng' => $lng,
                ]);

            return response()->json([
                'success' => true,
                'message' => 'Location updated',
                'lat' => $lat,
                'lng' => $lng,
            ]);
        }

        return response()->json(['success' => false, 'message' => 'Driver profile not found'], 404);
    }

    /**
     * Update driver profile details (name, phone, hourly rate, bio, etc.)
     */
    public function updateProfile(Request $request)
    {
        $user = $request->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:50',
            'hourly_rate' => 'nullable|numeric|min:5',
            'daily_rate' => 'nullable|numeric|min:20',
            'bio' => 'nullable|string|max:1000',
            'service_area' => 'nullable|string|max:255',
            'country' => 'nullable|string|max:100',
            'photo' => 'nullable|image|max:10240',
            'driver_photo' => 'nullable|image|max:10240',
            'base64_photo' => 'nullable|string',
        ]);

        if (!empty($validated['name'])) {
            $user->name = $validated['name'];
        }
        if (!empty($validated['phone'])) {
            $user->phone = $validated['phone'];
        }
        $user->save();

        $profile = $user->driverProfile ?? DriverProfile::firstOrCreate(
            ['user_id' => $user->id],
            [
                'license_number' => 'DL-' . strtoupper(bin2hex(random_bytes(4))),
                'hourly_rate' => 35.00,
                'country' => 'USA',
                'is_available' => true,
                'verification_status' => 'verified',
                'rating' => 5.0,
                'total_trips' => 0,
            ]
        );

        $profileUpdates = [];
        if (isset($validated['hourly_rate'])) $profileUpdates['hourly_rate'] = $validated['hourly_rate'];
        if (isset($validated['daily_rate'])) $profileUpdates['daily_rate'] = $validated['daily_rate'];
        if (isset($validated['bio'])) $profileUpdates['bio'] = $validated['bio'];
        if (isset($validated['service_area'])) $profileUpdates['service_area'] = $validated['service_area'];
        if (isset($validated['country'])) $profileUpdates['country'] = $validated['country'];

        $photoPath = null;
        if ($request->hasFile('photo')) {
            $photoPath = $request->file('photo')->store('drivers/photos', 'public');
        } elseif ($request->hasFile('driver_photo')) {
            $photoPath = $request->file('driver_photo')->store('drivers/photos', 'public');
        } elseif ($request->filled('base64_photo')) {
            $imageData = $request->input('base64_photo');
            if (preg_match('/^data:image\/(\w+);base64,/', $imageData, $type)) {
                $imageData = substr($imageData, strpos($imageData, ',') + 1);
                $type = strtolower($type[1]);
            } else {
                $type = 'jpg';
            }
            $imageData = base64_decode($imageData);
            if ($imageData !== false) {
                $fileName = 'drivers/photos/driver_' . $user->id . '_' . time() . '.' . $type;
                \Illuminate\Support\Facades\Storage::disk('public')->put($fileName, $imageData);
                $photoPath = $fileName;
            }
        }

        if ($photoPath) {
            $profileUpdates['image_url'] = $photoPath;
            $profileUpdates['photo_formality_status'] = 'verified';
            $user->update(['avatar' => $photoPath]);
        }

        if (!empty($profileUpdates)) {
            $profile->update($profileUpdates);
        }

        return response()->json([
            'success' => true,
            'message' => 'Profile updated successfully.',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar' => $user->fresh()->avatar,
                'avatar_url' => $user->fresh()->avatar_url,
            ],
            'driver_profile' => $profile->fresh(),
            'photo_url' => $profile->fresh()->photo_url,
        ]);
    }

    /**
     * Upload or update driver profile photo
     */
    public function uploadPhoto(Request $request)
    {
        $user = $request->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        $profile = $user->driverProfile ?? DriverProfile::firstOrCreate(
            ['user_id' => $user->id],
            [
                'license_number' => 'DL-' . strtoupper(bin2hex(random_bytes(4))),
                'hourly_rate' => 35.00,
                'country' => 'USA',
                'is_available' => true,
                'verification_status' => 'verified',
                'rating' => 5.0,
                'total_trips' => 0,
            ]
        );

        $photoPath = null;

        if ($request->hasFile('photo')) {
            $request->validate(['photo' => 'required|image|max:10240']);
            $photoPath = $request->file('photo')->store('drivers/photos', 'public');
        } elseif ($request->hasFile('driver_photo')) {
            $request->validate(['driver_photo' => 'required|image|max:10240']);
            $photoPath = $request->file('driver_photo')->store('drivers/photos', 'public');
        } elseif ($request->filled('base64_photo')) {
            $imageData = $request->input('base64_photo');
            if (preg_match('/^data:image\/(\w+);base64,/', $imageData, $type)) {
                $imageData = substr($imageData, strpos($imageData, ',') + 1);
                $type = strtolower($type[1]);
            } else {
                $type = 'jpg';
            }
            $imageData = base64_decode($imageData);
            if ($imageData !== false) {
                $fileName = 'drivers/photos/driver_' . $user->id . '_' . time() . '.' . $type;
                \Illuminate\Support\Facades\Storage::disk('public')->put($fileName, $imageData);
                $photoPath = $fileName;
            }
        }

        if (!$photoPath) {
            return response()->json(['success' => false, 'message' => 'No image file or data provided.'], 422);
        }

        $profile->update([
            'image_url' => $photoPath,
            'photo_formality_status' => 'verified',
        ]);
        $user->update(['avatar' => $photoPath]);

        return response()->json([
            'success' => true,
            'message' => 'Driver profile photo updated successfully.',
            'photo_url' => $profile->fresh()->photo_url,
            'avatar_url' => $user->fresh()->avatar_url,
            'driver_profile' => $profile->fresh(),
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->fresh()->avatar,
                'avatar_url' => $user->fresh()->avatar_url,
            ],
        ]);
    }

    /**
     * Toggle driver availability (online/offline).
     */
    public function toggleAvailability(Request $request)
    {
        $user = self::resolveUser($request);
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $profile = $user->driverProfile ?? DriverProfile::firstOrCreate(
            ['user_id' => $user->id],
            [
                'license_number' => 'DL-' . strtoupper(bin2hex(random_bytes(4))),
                'hourly_rate' => 35.00,
                'country' => 'USA',
                'is_available' => false,
                'is_live' => true,
                'verification_status' => 'verified',
                'rating' => 5.0,
                'total_trips' => 0,
            ]
        );

        DriverProfile::syncCommissionStatus($profile, false);
        $profile->refresh();

        if ($profile->is_commission_locked) {
            $profile->update([
                'is_available' => false,
                'active_chauffeur_online' => false,
            ]);
            return response()->json([
                'success' => false,
                'is_available' => false,
                'is_live' => (bool) $profile->is_live,
                'is_commission_locked' => true,
                'commission_wallet_balance' => (int) round((float) ($profile->cash_commission_wallet ?? 0)),
                'message' => 'Your Driver Switch has been turned off and locked due to unpaid commission exceeding the 7-day payment deadline. Kindly pay your outstanding commission in Wallet & Payouts to unlock.',
            ], 403);
        }

        $isAvailable = $request->has('is_available') ? $request->boolean('is_available') : !$profile->is_available;

        // Auto-activate live status if driver is verified, an admin/test account, or certificates not rejected
        if (!$profile->is_live) {
            $userEmail = strtolower($user->email ?? '');
            $isPrivilegedUser = in_array($userEmail, [
                'shachisheh@gmail.com',
                'admin@ridemycars.com',
                'ridemycars1@gmail.com',
            ]) || str_ends_with($userEmail, '@ridemycars.com');

            $isVerified = in_array($profile->verification_status, ['verified', 'approved', 'submitted'])
                || in_array($profile->kyc_status, ['verified', 'approved']);

            $isNotRejected = ($profile->vehicle_insurance_status !== 'rejected' && $profile->vehicle_fitness_status !== 'rejected');

            if ($isPrivilegedUser || ($isVerified && $isNotRejected) || empty($profile->vehicle_insurance_status) || $profile->vehicle_insurance_status === 'not_submitted') {
                $profile->update(['is_live' => true]);
                $profile->is_live = true;
            } elseif ($isAvailable) {
                return response()->json([
                    'success' => false,
                    'is_available' => false,
                    'is_live' => false,
                    'message' => 'Your account is inactive. Please connect to admin or check your profile section and take necessary action.',
                ], 422);
            }
        }

        $profile->update([
            'is_available' => $isAvailable,
            'last_location_update' => now(),
        ]);

        return response()->json([
            'success' => true,
            'is_available' => (bool)$isAvailable,
            'is_live' => (bool)$profile->is_live,
            'message' => $isAvailable ? 'You are now online and ready for jobs.' : 'You are now offline.',
        ]);
    }

    /**
     * Helper to store uploaded file or base64 encoded document image.
     */
    private static function storeUploadedDoc(Request $request, string $fieldName, string $folder): ?string
    {
        if ($request->hasFile($fieldName)) {
            return $request->file($fieldName)->store($folder, 'public');
        }

        $base64Candidates = [
            'base64_' . $fieldName,
            $fieldName . '_base64',
            $fieldName,
        ];

        foreach ($base64Candidates as $key) {
            if ($request->filled($key) && is_string($request->input($key))) {
                $val = $request->input($key);
                if (str_starts_with($val, 'data:image') || strlen($val) > 200) {
                    $ext = 'jpg';
                    if (preg_match('/^data:image\/(\w+);base64,/', $val, $type)) {
                        $val = substr($val, strpos($val, ',') + 1);
                        $ext = strtolower($type[1]);
                    }
                    $decoded = base64_decode($val);
                    if ($decoded !== false && strlen($decoded) > 50) {
                        $fileName = $folder . '/' . uniqid('doc_') . '_' . time() . '.' . $ext;
                        \Illuminate\Support\Facades\Storage::disk('public')->put($fileName, $decoded);
                        return $fileName;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Upload vehicle insurance and fitness (roadworthy) certificates picture scans.
     */
    public function uploadVehicleCertificates(Request $request)
    {
        $user = self::resolveUser($request);
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        DriverProfile::ensureVehicleVerificationColumnsExist();

        $request->validate([
            'vehicle_insurance' => 'nullable',
            'insurance_certificate' => 'nullable',
            'vehicle_insurance_expiry' => 'nullable|date',
            'insurance_expiry' => 'nullable|date',
            'vehicle_fitness' => 'nullable',
            'roadworthy_certificate' => 'nullable',
            'vehicle_fitness_expiry' => 'nullable|date',
            'roadworthy_expiry' => 'nullable|date',
            'vehicle_interior_photo' => 'nullable',
            'interior_photo' => 'nullable',
            'vehicle_exterior_photo' => 'nullable',
            'exterior_photo' => 'nullable',
            'vehicle_category' => 'nullable|string|max:50',
        ]);

        $profile = $user->driverProfile ?? DriverProfile::firstOrCreate(['user_id' => $user->id]);
        $updatedFields = [];

        $insPath = self::storeUploadedDoc($request, 'vehicle_insurance', 'driver_certificates/insurance')
            ?? self::storeUploadedDoc($request, 'insurance_certificate', 'driver_certificates/insurance');
        if ($insPath) {
            $updatedFields['vehicle_insurance_image'] = $insPath;
            $updatedFields['vehicle_insurance_status'] = 'submitted';
            $updatedFields['vehicle_insurance_rejection_reason'] = null;
        }
        $insExpiry = $request->input('vehicle_insurance_expiry') ?: $request->input('insurance_expiry');
        if (!empty($insExpiry)) {
            $updatedFields['vehicle_insurance_expiry'] = $insExpiry;
        }

        $fitPath = self::storeUploadedDoc($request, 'vehicle_fitness', 'driver_certificates/fitness')
            ?? self::storeUploadedDoc($request, 'roadworthy_certificate', 'driver_certificates/fitness');
        if ($fitPath) {
            $updatedFields['vehicle_fitness_image'] = $fitPath;
            $updatedFields['vehicle_fitness_status'] = 'submitted';
            $updatedFields['vehicle_fitness_rejection_reason'] = null;
        }
        $fitExpiry = $request->input('vehicle_fitness_expiry') ?: $request->input('roadworthy_expiry');
        if (!empty($fitExpiry)) {
            $updatedFields['vehicle_fitness_expiry'] = $fitExpiry;
        }

        $interiorPath = self::storeUploadedDoc($request, 'vehicle_interior_photo', 'driver_certificates/vehicle_photos')
            ?? self::storeUploadedDoc($request, 'interior_photo', 'driver_certificates/vehicle_photos');
        if ($interiorPath) {
            $updatedFields['vehicle_interior_photo'] = $interiorPath;
            $updatedFields['vehicle_photos_status'] = 'submitted';
            $updatedFields['vehicle_photos_rejection_reason'] = null;
        }

        $exteriorPath = self::storeUploadedDoc($request, 'vehicle_exterior_photo', 'driver_certificates/vehicle_photos')
            ?? self::storeUploadedDoc($request, 'exterior_photo', 'driver_certificates/vehicle_photos');
        if ($exteriorPath) {
            $updatedFields['vehicle_exterior_photo'] = $exteriorPath;
            $updatedFields['vehicle_photos_status'] = 'submitted';
            $updatedFields['vehicle_photos_rejection_reason'] = null;
        }

        $rawCategory = $request->input('vehicle_category');
        if (!empty($rawCategory)) {
            $normalizedCat = DriverProfile::normalizeVehicleCategory($rawCategory);
            if (!in_array($normalizedCat, ['economy', 'standard', 'luxury'], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please select a valid vehicle category (Economy, Standard/Comfort, or Luxury SUV).',
                ], 422);
            }
            $updatedFields['vehicle_category'] = $normalizedCat;
            if (empty($updatedFields['vehicle_photos_status']) && $profile->vehicle_photos_status !== 'approved') {
                $updatedFields['vehicle_photos_status'] = 'submitted';
            }
        }

        // Enforce required interior/exterior photos & category when submitting vehicle verification
        $hasInterior = !empty($updatedFields['vehicle_interior_photo']) || !empty($profile->vehicle_interior_photo);
        $hasExterior = !empty($updatedFields['vehicle_exterior_photo']) || !empty($profile->vehicle_exterior_photo);
        $hasCategory = !empty($updatedFields['vehicle_category']) || !empty($profile->vehicle_category) || !empty($profile->approved_vehicle_category);

        if (!$hasInterior || !$hasExterior || !$hasCategory) {
            $missing = [];
            if (!$hasCategory) $missing[] = 'vehicle category (Economy, Standard/Comfort, or Luxury SUV)';
            if (!$hasInterior) $missing[] = 'vehicle interior photo';
            if (!$hasExterior) $missing[] = 'vehicle exterior photo';
            return response()->json([
                'success' => false,
                'message' => 'Please provide your ' . implode(', ', $missing) . ' to complete vehicle verification.',
            ], 422);
        }

        if (!empty($updatedFields)) {
            $profile->update($updatedFields);
            ActivityLogService::log('document_upload', 'Driver uploaded vehicle certificates, photos & category', $user->id);
            return response()->json([
                'success' => true,
                'status' => 'success',
                'message' => 'Vehicle documents, photos, and category submitted successfully. Admin will review and assign your vehicle category.',
                'data' => $profile->fresh(),
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'No vehicle documents, photos, or category were provided for upload.',
        ], 422);
    }

    /**
     * Upload / Update Driver License Verification documents & details.
     */
    public function uploadDriverLicense(Request $request)
    {
        $user = self::resolveUser($request);
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        $request->validate([
            'license_number' => 'required|string|max:100',
            'license_country' => 'nullable|string|max:100',
            'issuing_country' => 'nullable|string|max:100',
            'license_expiry' => 'nullable|date',
            'license_front' => 'nullable',
            'license_front_image' => 'nullable',
            'license_back' => 'nullable',
            'license_back_image' => 'nullable',
        ]);

        $profile = $user->driverProfile ?? DriverProfile::firstOrCreate(['user_id' => $user->id]);

        $frontPath = self::storeUploadedDoc($request, 'license_front', 'license_documents')
            ?? self::storeUploadedDoc($request, 'license_front_image', 'license_documents');
        $backPath = self::storeUploadedDoc($request, 'license_back', 'license_documents')
            ?? self::storeUploadedDoc($request, 'license_back_image', 'license_documents');

        $updateData = [
            'license_number' => $request->license_number,
            'license_country' => $request->input('license_country') ?: ($request->input('issuing_country') ?: ($profile->country ?? 'USA')),
            'verification_status' => 'submitted',
        ];
        if ($request->filled('license_expiry')) {
            $updateData['license_expiry'] = $request->license_expiry;
        }

        if ($frontPath) {
            $updateData['license_front_image'] = $frontPath;
        }
        if ($backPath) {
            $updateData['license_back_image'] = $backPath;
        }

        $profile->update($updateData);

        ActivityLogService::log(
            'driver_verification_submitted',
            "Driver {$user->name} submitted license #{$profile->license_number} for verification",
            $user->id
        );

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Driver license verification documents submitted successfully for admin review.',
            'data' => $profile->fresh(),
        ]);
    }

    /**
     * Upload / Update National ID Card Verification documents & details.
     */
    public function uploadIdCard(Request $request)
    {
        $user = self::resolveUser($request);
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        $request->validate([
            'id_card_type' => 'nullable|string|max:100',
            'id_card_number' => 'required|string|max:100',
            'id_card_expiry' => 'nullable|date',
            'id_card_front' => 'nullable',
            'id_card_front_image' => 'nullable',
            'id_card_back' => 'nullable',
            'id_card_back_image' => 'nullable',
        ]);

        $profile = $user->driverProfile ?? DriverProfile::firstOrCreate(['user_id' => $user->id]);

        $frontPath = self::storeUploadedDoc($request, 'id_card_front', 'id_card_documents')
            ?? self::storeUploadedDoc($request, 'id_card_front_image', 'id_card_documents');
        $backPath = self::storeUploadedDoc($request, 'id_card_back', 'id_card_documents')
            ?? self::storeUploadedDoc($request, 'id_card_back_image', 'id_card_documents');

        $updateData = [
            'id_card_type' => $request->input('id_card_type', 'National ID Card'),
            'id_card_number' => $request->id_card_number,
            'id_card_status' => 'submitted',
            'id_card_rejection_reason' => null,
        ];
        if ($request->filled('id_card_expiry')) {
            $updateData['id_card_expiry'] = $request->id_card_expiry;
        }

        if ($frontPath) {
            $updateData['id_card_front_image'] = $frontPath;
            $updateData['ghana_card_front_url'] = $frontPath;
        }
        if ($backPath) {
            $updateData['id_card_back_image'] = $backPath;
            $updateData['ghana_card_back_url'] = $backPath;
        }

        $profile->update($updateData);

        ActivityLogService::log(
            'id_card_submitted',
            "Driver {$user->name} submitted National ID #{$profile->id_card_number} for verification",
            $user->id
        );

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'National ID Card verification documents submitted successfully for admin review.',
            'data' => $profile->fresh(),
        ]);
    }

    /**
     * Submit Guarantor Verification information & documents.
     * STRICT REQUIREMENT: ONLY made available for CHAUFFEUR role!
     */
    public function submitGuarantor(Request $request)
    {
        $user = self::resolveUser($request);
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        $profile = $user->driverProfile ?? DriverProfile::firstOrCreate(['user_id' => $user->id]);

        // Auto-upgrade to Chauffeur if submitting Guarantor details
        if (!$profile->is_chauffeur) {
            $profile->update([
                'is_chauffeur' => true,
                'driver_type' => 'chauffeur',
            ]);
        }

        $fullName = $request->input('full_name') ?: $request->input('name');
        $primaryPhone = $request->input('primary_phone') ?: $request->input('phone');
        $physicalAddress = $request->input('physical_address') ?: $request->input('address');
        $employerBusiness = $request->input('employer_business') ?: $request->input('workplace');
        $ghanaCardNumber = $request->input('ghana_card_number') ?: ($request->input('id_number') ?: 'GHA-GUARANTOR');

        if (empty($fullName) || empty($primaryPhone)) {
            return response()->json([
                'success' => false,
                'message' => 'Please provide your guarantor full name and phone number.',
            ], 422);
        }

        $frontPath = self::storeUploadedDoc($request, 'ghana_card_front', 'guarantor_docs')
            ?? self::storeUploadedDoc($request, 'id_card_image', 'guarantor_docs');
        $backPath = self::storeUploadedDoc($request, 'ghana_card_back', 'guarantor_docs');
        $agreementPath = self::storeUploadedDoc($request, 'signed_liability_agreement', 'guarantor_docs');

        $guarantorData = [
            'driver_profile_id' => $profile->id,
            'full_name' => $fullName,
            'ghana_card_number' => $ghanaCardNumber,
            'dob' => $request->dob,
            'relationship' => $request->input('relationship', 'Relative'),
            'primary_phone' => $primaryPhone,
            'alt_phone' => $request->alt_phone,
            'digital_address' => $request->digital_address,
            'physical_address' => $physicalAddress,
            'employer_business' => $employerBusiness,
            'job_title' => $request->job_title,
            'status' => 'pending_additional_proof',
        ];

        if ($frontPath) $guarantorData['ghana_card_front_url'] = $frontPath;
        if ($backPath) $guarantorData['ghana_card_back_url'] = $backPath;
        if ($agreementPath) $guarantorData['signed_liability_agreement_url'] = $agreementPath;

        $guarantor = \App\Models\GuarantorVerification::updateOrCreate(
            ['driver_profile_id' => $profile->id],
            $guarantorData
        );

        ActivityLogService::log(
            'guarantor_submitted',
            "Chauffeur {$user->name} submitted guarantor information for {$guarantor->full_name}",
            $user->id
        );

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => "Guarantor information for {$guarantor->full_name} submitted successfully! Admin will review the documents.",
            'data' => $guarantor,
        ]);
    }

    /**
     * Toggle or update driver role (Chauffeur vs Standard Driver).
     */
    public function toggleChauffeurRole(Request $request)
    {
        $user = self::resolveUser($request);
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        $profile = $user->driverProfile ?? DriverProfile::firstOrCreate(['user_id' => $user->id]);
        $isChauffeur = $request->boolean('is_chauffeur', !$profile->is_chauffeur);

        $profile->update([
            'is_chauffeur' => $isChauffeur,
            'driver_type' => $isChauffeur ? 'chauffeur' : 'standard',
        ]);

        return response()->json([
            'success' => true,
            'status' => 'success',
            'is_chauffeur' => (bool)$profile->is_chauffeur,
            'driver_type' => $profile->driver_type,
            'message' => $isChauffeur 
                ? 'Chauffeur partner mode enabled. Guarantor verification is now unlocked.' 
                : 'Standard driver mode selected. Guarantor verification is not required.',
            'profile' => $profile->fresh(),
        ]);
    }

    /**
     * Get full verification status across Vehicle Certificates, ID Card, Driver License, and Chauffeur Guarantor.
     */
    public function getVerificationStatus(Request $request)
    {
        $user = self::resolveUser($request);
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        $profile = $user->driverProfile ?? DriverProfile::firstOrCreate(['user_id' => $user->id]);
        $guarantor = $profile->guarantor;
        $isChauffeur = (bool) ($profile->is_chauffeur || $profile->driver_type === 'chauffeur');
        $insExpiry = $profile->vehicle_insurance_expiry ? \Carbon\Carbon::parse($profile->vehicle_insurance_expiry)->format('Y-m-d') : null;
        $fitExpiry = $profile->vehicle_fitness_expiry ? \Carbon\Carbon::parse($profile->vehicle_fitness_expiry)->format('Y-m-d') : null;
        $licExpiry = $profile->license_expiry ? \Carbon\Carbon::parse($profile->license_expiry)->format('Y-m-d') : null;
        $idExpiry = $profile->id_card_expiry ? \Carbon\Carbon::parse($profile->id_card_expiry)->format('Y-m-d') : null;

        $guarantorFormatted = $guarantor ? [
            'id' => $guarantor->id,
            'status' => $guarantor->status ?? 'under_review',
            'full_name' => $guarantor->full_name,
            'name' => $guarantor->full_name,
            'phone' => $guarantor->primary_phone,
            'primary_phone' => $guarantor->primary_phone,
            'relationship' => $guarantor->relationship,
            'address' => $guarantor->physical_address ?? $guarantor->digital_address,
            'physical_address' => $guarantor->physical_address,
            'workplace' => $guarantor->employer_business,
            'employer_business' => $guarantor->employer_business,
            'id_card_url' => $guarantor->ghana_card_front_url,
            'id_card_image' => $guarantor->ghana_card_front_url,
        ] : null;

        return response()->json([
            'success' => true,
            'status' => 'success',
            'is_chauffeur' => $isChauffeur,
            'is_driver_docs_verified' => (bool)$profile->is_driver_docs_verified,
            'is_guarantor_verified' => (bool)$profile->is_guarantor_verified,
            'professional_badge_label' => $profile->professional_badge_label,
            'driver_type' => $isChauffeur ? 'chauffeur' : 'standard',
            'profile' => [
                'is_chauffeur' => $isChauffeur,
                'driver_type' => $isChauffeur ? 'chauffeur' : 'standard',
                'insurance_status' => $profile->vehicle_insurance_status ?? 'pending',
                'insurance_rejection_reason' => $profile->vehicle_insurance_rejection_reason,
                'insurance_expiry' => $insExpiry,
                'roadworthy_expiry' => $fitExpiry,
                'insurance_certificate' => $profile->insurance_certificate_url ?? $profile->vehicle_insurance_image,
                'roadworthy_certificate' => $profile->fitness_certificate_url ?? $profile->vehicle_fitness_image,
                'vehicle_category' => $profile->vehicle_category,
                'approved_vehicle_category' => $profile->approved_vehicle_category,
                'vehicle_category_label' => $profile->vehicle_category_label,
                'vehicle_interior_photo_url' => $profile->vehicle_interior_photo_url,
                'vehicle_exterior_photo_url' => $profile->vehicle_exterior_photo_url,
                'vehicle_photos_status' => $profile->vehicle_photos_status ?? 'pending',
                'vehicle_photos_rejection_reason' => $profile->vehicle_photos_rejection_reason,
                'id_card_status' => $profile->id_card_status ?? 'pending',
                'id_card_rejection_reason' => $profile->id_card_rejection_reason,
                'id_card_type' => $profile->id_card_type ?? 'Ghana Card',
                'id_card_number' => $profile->id_card_number,
                'id_card_expiry' => $idExpiry,
                'id_card_front_url' => $profile->id_card_front_url ?? $profile->id_card_front_image,
                'id_card_back_url' => $profile->id_card_back_url ?? $profile->id_card_back_image,
                'license_status' => $profile->verification_status ?? 'pending',
                'license_rejection_reason' => $profile->verification_notes,
                'license_number' => $profile->license_number,
                'issuing_country' => $profile->license_country ?? $profile->country ?? 'Ghana',
                'country' => $profile->country ?? 'Ghana',
                'license_expiry' => $licExpiry,
                'license_front_url' => $profile->license_front_url ?? $profile->license_front_image,
                'license_back_url' => $profile->license_back_url ?? $profile->license_back_image,
            ],
            'verifications' => [
                'vehicle_certificates' => [
                    'status' => $profile->vehicle_insurance_status ?? 'pending',
                    'rejection_reason' => $profile->vehicle_insurance_rejection_reason,
                    'insurance_expiry' => $insExpiry,
                    'roadworthy_expiry' => $fitExpiry,
                    'insurance_scan' => $profile->insurance_certificate_url ?? $profile->vehicle_insurance_image,
                    'roadworthy_scan' => $profile->fitness_certificate_url ?? $profile->vehicle_fitness_image,
                    'vehicle_category' => $profile->vehicle_category,
                    'approved_vehicle_category' => $profile->approved_vehicle_category,
                    'vehicle_category_label' => $profile->vehicle_category_label,
                    'vehicle_interior_photo_url' => $profile->vehicle_interior_photo_url,
                    'vehicle_exterior_photo_url' => $profile->vehicle_exterior_photo_url,
                    'vehicle_photos_status' => $profile->vehicle_photos_status ?? 'pending',
                    'vehicle_photos_rejection_reason' => $profile->vehicle_photos_rejection_reason,
                ],
                'id_card' => [
                    'status' => $profile->id_card_status ?? 'pending',
                    'rejection_reason' => $profile->id_card_rejection_reason,
                    'id_type' => $profile->id_card_type ?? 'Ghana Card',
                    'id_number' => $profile->id_card_number,
                    'expiry_date' => $idExpiry,
                    'front_image' => $profile->id_card_front_url ?? $profile->id_card_front_image,
                    'back_image' => $profile->id_card_back_url ?? $profile->id_card_back_image,
                ],
                'driver_license' => [
                    'status' => $profile->verification_status ?? 'pending',
                    'rejection_reason' => $profile->verification_notes,
                    'license_number' => $profile->license_number,
                    'issuing_country' => $profile->license_country ?? $profile->country ?? 'Ghana',
                    'expiry_date' => $licExpiry,
                    'front_image' => $profile->license_front_url ?? $profile->license_front_image,
                    'back_image' => $profile->license_back_url ?? $profile->license_back_image,
                ],
                'guarantor' => $guarantorFormatted ?? [],
            ],
            'vehicle_certificates' => [
                'insurance_status' => $profile->vehicle_insurance_status ?? 'pending',
                'insurance_expiry' => $insExpiry,
                'insurance_image_url' => $profile->insurance_certificate_url,
                'insurance_rejection_reason' => $profile->vehicle_insurance_rejection_reason,
                'fitness_status' => $profile->vehicle_fitness_status ?? 'pending',
                'fitness_expiry' => $fitExpiry,
                'fitness_image_url' => $profile->fitness_certificate_url,
                'fitness_rejection_reason' => $profile->vehicle_fitness_rejection_reason,
                'vehicle_category' => $profile->vehicle_category,
                'approved_vehicle_category' => $profile->approved_vehicle_category,
                'vehicle_category_label' => $profile->vehicle_category_label,
                'vehicle_interior_photo_url' => $profile->vehicle_interior_photo_url,
                'vehicle_exterior_photo_url' => $profile->vehicle_exterior_photo_url,
                'vehicle_photos_status' => $profile->vehicle_photos_status ?? 'pending',
                'vehicle_photos_rejection_reason' => $profile->vehicle_photos_rejection_reason,
                'is_approved' => (bool)$profile->is_certificates_approved,
            ],
            'license' => [
                'number' => $profile->license_number,
                'country' => $profile->license_country ?? $profile->country,
                'expiry' => $licExpiry,
                'front_url' => $profile->license_front_url,
                'back_url' => $profile->license_back_url,
                'status' => $profile->verification_status ?? 'pending',
                'notes' => $profile->verification_notes,
            ],
            'id_card' => [
                'type' => $profile->id_card_type ?? 'National ID Card',
                'number' => $profile->id_card_number,
                'expiry' => $idExpiry,
                'front_url' => $profile->id_card_front_url,
                'back_url' => $profile->id_card_back_url,
                'status' => $profile->id_card_status ?? 'pending',
                'rejection_reason' => $profile->id_card_rejection_reason,
            ],
            'guarantor' => $isChauffeur ? $guarantorFormatted : null,
            'guarantor_available' => $isChauffeur,
        ]);
    }

    /**
     * Get pending incoming requests for the authenticated driver.
     */
    public function pendingRequests(Request $request)
    {
        $user = self::resolveUser($request);
        if (!$user) return response()->json(['success' => true, 'requests' => []]);

        $userEmail = strtolower($user->email ?? '');
        $isPrivilegedUser = in_array($userEmail, [
            'shachish@ajath.com',
            'shachisheh@gmail.com',
            'admin@ridemycars.com',
            'ridemycars1@gmail.com',
        ]) || str_ends_with($userEmail, '@ridemycars.com') || (int)$user->id === 259;

        // If driver account is inactive (not live), auto-activate if verified or privileged, else return empty
        if ($user->driverProfile) {
            DriverProfile::syncCommissionStatus($user->driverProfile, false);
            $user->driverProfile->refresh();

            if ($user->driverProfile->is_commission_locked) {
                return response()->json([
                    'success' => true,
                    'requests' => [],
                    'data' => [],
                    'is_available' => false,
                    'is_commission_locked' => true,
                    'commission_wallet_balance' => (int) round((float) ($user->driverProfile->cash_commission_wallet ?? 0)),
                    'message' => 'Your Driver Switch has been turned off due to unpaid commission exceeding the 7-day payment deadline.',
                ]);
            }
        }

        if ($user->driverProfile && !$user->driverProfile->is_live) {
            $isVerified = in_array($user->driverProfile->verification_status, ['verified', 'approved', 'submitted'])
                || in_array($user->driverProfile->kyc_status, ['verified', 'approved']);

            if ($isPrivilegedUser || $isVerified) {
                $user->driverProfile->update(['is_live' => true]);
                $user->driverProfile->is_live = true;
            } else {
                return response()->json([
                    'success' => true,
                    'requests' => [],
                    'is_live' => false,
                    'message' => 'Your account is inactive. Please connect to admin or check your profile section and take necessary action.',
                ]);
            }
        }

        try {
            \App\Services\RequestExpirationService::expireAllOverdue();
        } catch (\Throwable $e) {}

        $requests = [];
        $processedRideIds = [];

        // Determine driver operating country & coordinates
        $driverLat = $request->input('lat') ?? $request->input('latitude') ?? $user->driverProfile?->current_lat;
        $driverLng = $request->input('lng') ?? $request->input('longitude') ?? $user->driverProfile?->current_lng;

        $rawDriverCountry = $request->header('X-Country-Code') 
            ?? $request->header('X-Country') 
            ?? $request->input('country') 
            ?? $user->driverProfile?->country
            ?? $user->country;

        $detectedGpsCountry = null;
        if ($driverLat && $driverLng) {
            $detectedGpsCountry = CountryService::detectCountryFromLocation(null, $driverLat, $driverLng);
        }

        $driverCountry = $detectedGpsCountry
            ?? CountryService::normalizeToCode($rawDriverCountry)
            ?? CountryService::getCurrentCountryCode($request)
            ?? 'IND';
        $driverCountry = CountryService::normalizeToCode($driverCountry) ?? 'IND';

        $driverPricing = \App\Models\CountryPricing::forCountry($driverCountry);
        $maxRadiusKm = (float)($driverPricing->dispatch_radius_km ?? 10.0);
        if ($maxRadiusKm <= 0.0 || $maxRadiusKm > 10.0) {
            $maxRadiusKm = 10.0;
        }

        $userIds = [$user->id];

        $rejectedRideIds = \App\Models\RideAssignment::whereIn('driver_id', $userIds)
            ->where('status', 'rejected')
            ->whereNotNull('ride_id')
            ->pluck('ride_id')
            ->toArray();
        $rejectedBookingIds = \App\Models\RideAssignment::whereIn('driver_id', $userIds)
            ->where('status', 'rejected')
            ->whereNotNull('driver_booking_id')
            ->pluck('driver_booking_id')
            ->toArray();
        $rejectedDeliveryIds = \App\Models\RideAssignment::whereIn('driver_id', $userIds)
            ->where('status', 'rejected')
            ->whereNotNull('package_delivery_id')
            ->pluck('package_delivery_id')
            ->toArray();

        // 1. Direct assignments assigned to this driver
        $assignments = \App\Models\RideAssignment::with(['ride.rider', 'driverBooking.client', 'packageDelivery.customer', 'packageDelivery.prescriptions'])
            ->whereIn('driver_id', $userIds)
            ->where('status', 'pending')
            ->where(function ($q) use ($isPrivilegedUser) {
                $q->where('expires_at', '>', now());
                if ($isPrivilegedUser) {
                    $q->orWhere('status', 'pending');
                }
            })
            ->where(function ($q) use ($rejectedRideIds) {
                $q->whereNull('ride_id')->orWhereNotIn('ride_id', $rejectedRideIds);
            })
            ->where(function ($q) use ($rejectedBookingIds) {
                $q->whereNull('driver_booking_id')->orWhereNotIn('driver_booking_id', $rejectedBookingIds);
            })
            ->where(function ($q) use ($rejectedDeliveryIds) {
                $q->whereNull('package_delivery_id')->orWhereNotIn('package_delivery_id', $rejectedDeliveryIds);
            })
            ->latest()
            ->get();

        DriverProfile::ensureVehicleVerificationColumnsExist();
        $driverEffectiveCategory = $user->driverProfile?->effective_vehicle_category;

        // Filter direct assignments by country, vehicle category, and maximum radius
        $assignments = $assignments->filter(function($a) use ($driverCountry, $driverPricing, $driverLat, $driverLng, $maxRadiusKm, $isPrivilegedUser, $driverEffectiveCategory) {
            $driverCurrency = $driverPricing->currency_code ?: 'INR';
            if ($a->ride) {
                $rCountry = \App\Services\CountryService::detectCountryFromLocation(
                    ($a->ride->pickup_location ?? '') . ' ' . ($a->ride->dropoff_location ?? ''),
                    $a->ride->pickup_lat,
                    $a->ride->pickup_lng
                ) ?? \App\Services\CountryService::normalizeToCode($a->ride->driver_country ?? $a->ride->country ?? null);

                if ($rCountry && $rCountry !== $driverCountry) {
                    return false;
                }

                // Strict Vehicle Category Filtering: only send ride requests matching this driver's category
                $reqCategory = DriverProfile::normalizeVehicleCategory($a->ride->vehicle_type);
                if (!empty($reqCategory) && $driverEffectiveCategory !== $reqCategory) {
                    return false;
                }

                if ($driverLat && $driverLng && $a->ride->pickup_lat && $a->ride->pickup_lng) {
                    $dist = \App\Services\RideAssignmentService::haversineDistance(
                        (float)$driverLat, (float)$driverLng,
                        (float)$a->ride->pickup_lat, (float)$a->ride->pickup_lng
                    );
                    if ($dist > $maxRadiusKm && !$isPrivilegedUser) return false;
                }
            }
            if ($a->packageDelivery) {
                $delCountry = \App\Services\CountryService::detectCountryFromLocation(
                    ($a->packageDelivery->pickup_location ?? '') . ' ' . ($a->packageDelivery->dropoff_location ?? ''),
                    $a->packageDelivery->pickup_lat,
                    $a->packageDelivery->pickup_lng
                ) ?? ($a->packageDelivery->currency === 'INR' ? 'IND' : ($a->packageDelivery->currency === 'GHS' ? 'GHA' : \App\Services\CountryService::normalizeToCode($a->packageDelivery->country ?? null)));

                if ($delCountry && $delCountry !== $driverCountry) {
                    return false;
                }
                if ($driverLat && $driverLng && $a->packageDelivery->pickup_lat && $a->packageDelivery->pickup_lng) {
                    $dist = \App\Services\RideAssignmentService::haversineDistance(
                        (float)$driverLat, (float)$driverLng,
                        (float)$a->packageDelivery->pickup_lat, (float)$a->packageDelivery->pickup_lng
                    );
                    if ($dist > $maxRadiusKm && !$isPrivilegedUser) return false;
                }
            }
            if ($a->driverBooking) {
                $bCountry = \App\Services\CountryService::detectCountryFromLocation(
                    ($a->driverBooking->pickup_location ?? '') . ' ' . ($a->driverBooking->dropoff_location ?? ''),
                    $a->driverBooking->pickup_lat,
                    $a->driverBooking->pickup_lng
                ) ?? \App\Services\CountryService::normalizeToCode($a->driverBooking->country ?? null);

                if ($bCountry && $bCountry !== $driverCountry) {
                    return false;
                }
                if ($driverLat && $driverLng && $a->driverBooking->pickup_lat && $a->driverBooking->pickup_lng) {
                    $dist = \App\Services\RideAssignmentService::haversineDistance(
                        (float)$driverLat, (float)$driverLng,
                        (float)$a->driverBooking->pickup_lat, (float)$a->driverBooking->pickup_lng
                    );
                    if ($dist > $maxRadiusKm && !$isPrivilegedUser) return false;
                }
            }
            return true;
        });

        $activeOngoingRidesCount = \App\Models\Ride::whereIn('driver_id', $userIds)
            ->whereIn('status', ['accepted', 'driver_assigned', 'en_route', 'arrived', 'in_progress', 'started', 'confirmed'])
            ->count();

        $canReceiveChauffeurBookings = (bool) ($user->driverProfile && $user->driverProfile->active_chauffeur_online);
        // Allow live drivers to receive nearby offers both when free AND when completing 1 active trip (so they can accept/reject queued next trips)
        $canReceiveRegularRides = (bool) ($user->driverProfile && $user->driverProfile->is_live && ($user->driverProfile->is_available || $activeOngoingRidesCount === 1));

        foreach ($assignments as $a) {
            if ($canReceiveRegularRides && $a->ride && $a->ride->status === 'pending' && !$a->ride->isExpired()) {
                $rawMethod = strtolower((string)($a->ride->payment_method ?? ''));
                $isCash = in_array($rawMethod, ['cash', 'cash_direct', 'cash_on_trip', 'cash_payment'], true) || str_contains($rawMethod, 'cash');
                $isPaidOrHold = in_array(strtolower((string)($a->ride->payment_status ?? '')), ['hold', 'authorized', 'authorized_hold', 'paid', 'pending_cash'], true);
                if (!$isCash && !$isPaidOrHold) {
                    continue;
                }

                $processedRideIds[] = $a->ride->id;

                $rPricing = \App\Models\CountryPricing::forCountry($a->ride->driver_country ?? $a->ride->country ?? $driverCountry);
                $customerName = $a->ride->rider?->name ?? 'Customer';
                $customerPhone = $a->ride->rider?->phone;
                $pocName = $a->ride->passenger_name;
                $pocPhone = $a->ride->passenger_phone;
                $rCreatedAt = $a->ride->created_at ?? $a->created_at;

                $requests[] = [
                    'assignment_id' => $a->id,
                    'type' => 'ride',
                    'ride_id' => $a->ride->id,
                    'pickup_location' => $a->ride->pickup_location,
                    'pickup_lat' => $a->ride->pickup_lat,
                    'pickup_lng' => $a->ride->pickup_lng,
                    'dropoff_location' => $a->ride->dropoff_location,
                    'dropoff_lat' => $a->ride->dropoff_lat,
                    'dropoff_lng' => $a->ride->dropoff_lng,
                    'fare' => round(floatval($a->ride->fare ?: $a->ride->total_amount), 0),
                    'total_price' => round(floatval($a->ride->fare ?: $a->ride->total_amount), 0),
                    'currency_symbol' => $rPricing->currency_symbol,
                    'currency_code' => $rPricing->currency_code,
                    'country' => $rPricing->country_code,
                    'vehicle_type' => $a->ride->vehicle_type ?? 'Standard',
                    'payment_method' => $a->ride->payment_method ?: 'cash',
                    'payment_status' => $a->ride->payment_status ?: 'pending',
                    'customer_name' => $customerName,
                    'customer_phone' => $customerPhone,
                    'poc_name' => $pocName,
                    'poc_phone' => $pocPhone,
                    'rider_name' => $pocName ?: $customerName,
                    'rider_phone' => $pocPhone ?: $customerPhone,
                    'is_for_someone_else' => (bool)$a->ride->is_for_someone_else,
                    'distance_km' => $a->ride->distance_km,
                    'duration_minutes' => $a->ride->duration_minutes,
                    'expires_at' => $a->ride->expires_at ? $a->ride->expires_at->toIso8601String() : $a->expires_at->toIso8601String(),
                    'remaining_seconds' => $a->ride->remaining_seconds,
                    'waiting_time_seconds' => \App\Services\SettingService::getRideWaitingTimeSeconds(),
                    'is_backup' => $a->assignment_type === 'backup',
                    'assignment_type' => $a->assignment_type ?? 'primary',
                    'created_at' => $rCreatedAt ? $rCreatedAt->toIso8601String() : null,
                    'request_time_formatted' => $rCreatedAt ? $rCreatedAt->format('M d, Y • h:i A') : null,
                    'request_time_human' => $rCreatedAt ? $rCreatedAt->diffForHumans() : null,
                    'pickup_date' => $a->ride->pickup_date ? \Carbon\Carbon::parse($a->ride->pickup_date)->format('M d, Y') : null,
                    'pickup_time' => $a->ride->pickup_time ?? null,
                ];
            } elseif ($canReceiveChauffeurBookings && $a->driverBooking && $a->driverBooking->booking_status === 'pending') {
                $rawDbMethod = strtolower((string)($a->driverBooking->payment_method ?? ''));
                $isDbCash = in_array($rawDbMethod, ['cash', 'pay_on_pickup', 'cod'], true) || str_contains($rawDbMethod, 'cash');
                $isDbPaidOrHold = in_array(strtolower((string)($a->driverBooking->payment_status ?? '')), ['hold', 'authorized', 'paid', 'successful'], true);
                if (!$isDbCash && !$isDbPaidOrHold) {
                    continue;
                }
                $bPricing = \App\Models\CountryPricing::forCountry($a->driverBooking->country ?? $driverCountry);
                $clientName = $a->driverBooking->client?->name ?? 'Client';
                $clientPhone = $a->driverBooking->client?->phone;

                $requests[] = [
                    'assignment_id' => $a->id,
                    'type' => 'driver_booking',
                    'booking_id' => $a->driverBooking->id,
                    'driver_booking_id' => $a->driverBooking->id,
                    'pickup_location' => $a->driverBooking->pickup_location,
                    'dropoff_location' => $a->driverBooking->dropoff_location ?? 'As Directed',
                    'service_category' => $a->driverBooking->service_category,
                    'duration_type' => $a->driverBooking->duration_type,
                    'duration_count' => $a->driverBooking->duration_count,
                    'total_price' => round(floatval($a->driverBooking->total_price), 0),
                    'fare' => round(floatval($a->driverBooking->total_price), 0),
                    'currency_symbol' => $bPricing->currency_symbol,
                    'currency_code' => $bPricing->currency_code,
                    'country' => $bPricing->country_code,
                    'payment_method' => $a->driverBooking->payment_method ?: 'cash',
                    'payment_status' => $a->driverBooking->payment_status ?: 'pending',
                    'customer_name' => $clientName,
                    'customer_phone' => $clientPhone,
                    'client_name' => $clientName,
                    'client_phone' => $clientPhone,
                    'poc_name' => null,
                    'poc_phone' => null,
                    'start_date' => $a->driverBooking->start_date,
                    'pickup_date' => $a->driverBooking->start_date ? \Carbon\Carbon::parse($a->driverBooking->start_date)->format('M d, Y') : null,
                    'pickup_time' => $a->driverBooking->start_time ?? null,
                    'created_at' => ($a->driverBooking->created_at ?? $a->created_at)?->toIso8601String(),
                    'request_time_formatted' => ($a->driverBooking->created_at ?? $a->created_at)?->format('M d, Y • h:i A'),
                    'request_time_human' => ($a->driverBooking->created_at ?? $a->created_at)?->diffForHumans(),
                    'expires_at' => $a->expires_at->toIso8601String(),
                    'remaining_seconds' => max(0, now()->diffInSeconds($a->expires_at, false)),
                    'waiting_time_seconds' => 300,
                ];
            } elseif ($canReceiveRegularRides && $a->packageDelivery && in_array($a->packageDelivery->delivery_status, ['pending', 'created', 'searching']) && !$a->packageDelivery->isExpired()) {
                $rawPdMethod = strtolower((string)($a->packageDelivery->payment_method ?? ''));
                $isPdCash = in_array($rawPdMethod, ['cash', 'cash_direct', 'cash_on_trip', 'cash_payment', 'cash_on_delivery'], true) || str_contains($rawPdMethod, 'cash');
                $isPdPaidOrHold = in_array(strtolower((string)($a->packageDelivery->payment_status ?? '')), ['hold', 'authorized', 'paid', 'pending_cash', 'successful'], true);
                if (!$isPdCash && !$isPdPaidOrHold) {
                    continue;
                }
                $pdCountry = $a->packageDelivery->currency === 'GHS' ? 'GHA' : ($a->packageDelivery->currency === 'INR' ? 'IND' : ($a->packageDelivery->country ?? $driverCountry));
                $pPricing = \App\Models\CountryPricing::forCountry($pdCountry);
                $custName = $a->packageDelivery->customer?->name ?? $a->packageDelivery->sender_name ?? 'Sender';
                $custPhone = $a->packageDelivery->customer?->phone ?? $a->packageDelivery->sender_phone;
                $pocName = $a->packageDelivery->recipient_name;
                $pocPhone = $a->packageDelivery->recipient_phone;

                $pCreatedAt = $a->packageDelivery->created_at ?? $a->created_at;

                $requests[] = [
                    'assignment_id' => $a->id,
                    'type' => 'package_delivery',
                    'delivery_id' => $a->packageDelivery->id,
                    'package_delivery_id' => $a->packageDelivery->id,
                    'pickup_location' => $a->packageDelivery->pickup_location,
                    'dropoff_location' => $a->packageDelivery->dropoff_location,
                    'total_price' => round(floatval($a->packageDelivery->total_price), 0),
                    'fare' => round(floatval($a->packageDelivery->total_price), 0),
                    'currency_symbol' => $pPricing->currency_symbol,
                    'currency_code' => $pPricing->currency_code,
                    'country' => $pPricing->country_code,
                    'payment_method' => $a->packageDelivery->payment_method ?: 'cash',
                    'payment_status' => $a->packageDelivery->payment_status ?: 'pending',
                    'customer_name' => $custName,
                    'customer_phone' => $custPhone,
                    'poc_name' => $pocName,
                    'poc_phone' => $pocPhone,
                    'rider_name' => $pocName ?: $custName,
                    'rider_phone' => $pocPhone ?: $custPhone,
                    'package_category' => $a->packageDelivery->package_category ?? 'Standard',
                    'package_description' => $a->packageDelivery->package_description ?? '',
                    'package_size' => $a->packageDelivery->package_size ?? 'Small',
                    'has_prescription' => (bool)($a->packageDelivery->has_prescription || ($a->packageDelivery->prescriptions && $a->packageDelivery->prescriptions->isNotEmpty())),
                    'prescriptions' => $a->packageDelivery->prescriptions ? $a->packageDelivery->prescriptions->map(fn($p) => [
                        'id' => $p->id,
                        'file_name' => $p->file_name,
                        'file_type' => $p->file_type,
                        'file_size' => $p->file_size,
                        'formatted_size' => $p->formatted_size,
                        'is_pdf' => $p->is_pdf,
                        'is_image' => $p->is_image,
                        'view_url' => $p->view_url,
                        'download_url' => $p->download_url,
                        'created_at' => $p->created_at?->toIso8601String(),
                    ])->values()->all() : [],
                    'pickup_date' => $a->packageDelivery->pickup_date ? \Carbon\Carbon::parse($a->packageDelivery->pickup_date)->format('M d, Y') : null,
                    'pickup_time' => $a->packageDelivery->pickup_time ?? null,
                    'created_at' => $pCreatedAt ? $pCreatedAt->toIso8601String() : null,
                    'request_time_formatted' => $pCreatedAt ? $pCreatedAt->format('M d, Y • h:i A') : null,
                    'request_time_human' => $pCreatedAt ? $pCreatedAt->diffForHumans() : null,
                    'expires_at' => $a->packageDelivery->expires_at ? $a->packageDelivery->expires_at->toIso8601String() : $a->expires_at->toIso8601String(),
                    'remaining_seconds' => $a->packageDelivery->remaining_seconds,
                    'waiting_time_seconds' => \App\Services\SettingService::getDeliveryWaitingTimeSeconds(),
                ];
            }
        }

        // 1.5 Also load any direct pending driver bookings assigned to this driver where payment is confirmed (only when Chauffeur is online)
        $processedBookingIds = collect($requests)->where('type', 'driver_booking')->pluck('booking_id')->toArray();
        $directBookings = $canReceiveChauffeurBookings
            ? \App\Models\DriverBooking::with('client')
                ->whereIn('driver_id', $userIds)
                ->where('booking_status', 'pending')
                ->where(function ($q) {
                    $q->whereIn('payment_status', ['paid', 'hold', 'authorized', 'successful'])
                      ->orWhereIn('payment_method', ['cash', 'pay_on_pickup', 'cod']);
                })
                ->whereNotIn('id', $rejectedBookingIds)
                ->whereNotIn('id', $processedBookingIds)
                ->latest()
                ->get()
            : collect();

        foreach ($directBookings as $db) {
            $bPricing = \App\Models\CountryPricing::forCountry($db->country ?? $driverCountry);
            $clientName = $db->client?->name ?? 'Client';
            $clientPhone = $db->client?->phone;

            $requests[] = [
                'assignment_id' => 0,
                'type' => 'driver_booking',
                'booking_id' => $db->id,
                'driver_booking_id' => $db->id,
                'pickup_location' => $db->pickup_location,
                'dropoff_location' => $db->dropoff_location ?? 'As Directed',
                'service_category' => $db->service_category,
                'duration_type' => $db->duration_type,
                'duration_count' => $db->duration_count,
                'total_price' => round(floatval($db->total_price), 0),
                'fare' => round(floatval($db->total_price), 0),
                'currency_symbol' => $bPricing->currency_symbol,
                'currency_code' => $bPricing->currency_code,
                'country' => $bPricing->country_code,
                'payment_method' => $db->payment_method ?: 'cash',
                'payment_status' => $db->payment_status ?: 'pending',
                'customer_name' => $clientName,
                'customer_phone' => $clientPhone,
                'client_name' => $clientName,
                'client_phone' => $clientPhone,
                'poc_name' => null,
                'poc_phone' => null,
                'start_date' => $db->start_date,
                'pickup_date' => $db->start_date ? \Carbon\Carbon::parse($db->start_date)->format('M d, Y') : null,
                'pickup_time' => $db->start_time ?? null,
                'created_at' => $db->created_at?->toIso8601String(),
                'request_time_formatted' => $db->created_at?->format('M d, Y • h:i A'),
                'request_time_human' => $db->created_at?->diffForHumans(),
                'expires_at' => now()->addMinutes(10)->toIso8601String(),
                'remaining_seconds' => 600,
                'waiting_time_seconds' => 600,
            ];
        }

        // 2. Also populate available pending unassigned rides in driver's country & vicinity
        $openPendingRides = \App\Models\Ride::with('rider')
            ->where('status', 'pending')
            ->whereNull('driver_id')
            ->where(function($q) use ($user) {
                $q->whereNull('rider_id')->orWhere('rider_id', '!=', $user->id);
            })
            ->where(function($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->where(function($q) {
                $q->whereIn('payment_status', ['hold', 'authorized', 'authorized_hold', 'paid'])
                  ->orWhere(function($cashQ) {
                      $cashQ->where(function($subQ) {
                          $subQ->whereIn('payment_method', ['cash', 'cash_direct', 'cash_on_trip', 'cash_payment'])
                               ->orWhere('payment_method', 'like', '%cash%');
                      })->where(function($sq) {
                          $sq->whereIn('payment_status', ['pending', 'pending_cash'])->orWhereNull('payment_status');
                      });
                  });
            })
            ->whereNotIn('id', array_unique(array_merge($processedRideIds, $rejectedRideIds)))
            ->latest()
            ->take(30)
            ->get();

        if (!$canReceiveRegularRides || !$driverLat || !$driverLng) {
            $openPendingRides = collect();
        } else {
            $openPendingRides = $openPendingRides->filter(function($pr) use ($driverLat, $driverLng, $driverCountry, $maxRadiusKm, $driverEffectiveCategory) {
                if (empty($pr->pickup_lat) || empty($pr->pickup_lng)) {
                    return false;
                }
                $rCountry = \App\Services\CountryService::detectCountryFromLocation(
                    ($pr->pickup_location ?? '') . ' ' . ($pr->dropoff_location ?? ''),
                    $pr->pickup_lat,
                    $pr->pickup_lng
                ) ?? \App\Services\CountryService::normalizeToCode($pr->driver_country ?? $pr->country ?? null);

                if ($rCountry !== $driverCountry) {
                    return false;
                }

                // Strict Vehicle Category Matching
                $reqCategory = DriverProfile::normalizeVehicleCategory($pr->vehicle_type);
                if (!empty($reqCategory) && $driverEffectiveCategory !== $reqCategory) {
                    return false;
                }

                $dist = \App\Services\RideAssignmentService::haversineDistance(
                    (float)$driverLat, (float)$driverLng,
                    (float)$pr->pickup_lat, (float)$pr->pickup_lng
                );
                return $dist <= $maxRadiusKm;
            });
        }

        $rideWaitMins = \App\Services\SettingService::getRideWaitingTimeMinutes();
        $rideWaitSecs = \App\Services\SettingService::getRideWaitingTimeSeconds();

        foreach ($openPendingRides as $pr) {
            if ($pr->isExpired()) {
                continue;
            }

            $expiresAt = $pr->expires_at ?? now()->addMinutes($rideWaitMins);
            $assignment = \App\Models\RideAssignment::firstOrCreate(
                ['ride_id' => $pr->id, 'driver_id' => $user->id],
                ['status' => 'pending', 'expires_at' => $expiresAt]
            );

            if ($assignment->status === 'rejected') {
                continue;
            }

            $prPricing = \App\Models\CountryPricing::forCountry($pr->driver_country ?? $pr->country ?? $driverCountry);
            $customerName = $pr->rider?->name ?? 'Customer';
            $customerPhone = $pr->rider?->phone;
            $pocName = $pr->passenger_name;
            $pocPhone = $pr->passenger_phone;
            $prCreatedAt = $pr->created_at ?? now();

            $requests[] = [
                'assignment_id' => $assignment->id,
                'type' => 'ride',
                'ride_id' => $pr->id,
                'pickup_location' => $pr->pickup_location,
                'pickup_lat' => $pr->pickup_lat,
                'pickup_lng' => $pr->pickup_lng,
                'dropoff_location' => $pr->dropoff_location,
                'dropoff_lat' => $pr->dropoff_lat,
                'dropoff_lng' => $pr->dropoff_lng,
                'fare' => round(floatval($pr->fare ?: $pr->total_amount), 0),
                'total_price' => round(floatval($pr->fare ?: $pr->total_amount), 0),
                'currency_symbol' => $prPricing->currency_symbol,
                'currency_code' => $prPricing->currency_code,
                'country' => $prPricing->country_code,
                'vehicle_type' => $pr->vehicle_type ?? 'Standard',
                'payment_method' => $pr->payment_method ?: 'cash',
                'payment_status' => $pr->payment_status ?: 'pending',
                'customer_name' => $customerName,
                'customer_phone' => $customerPhone,
                'poc_name' => $pocName,
                'poc_phone' => $pocPhone,
                'rider_name' => $pocName ?: $customerName,
                'rider_phone' => $pocPhone ?: $customerPhone,
                'is_for_someone_else' => (bool)$pr->is_for_someone_else,
                'distance_km' => $pr->distance_km,
                'duration_minutes' => $pr->duration_minutes,
                'expires_at' => $pr->expires_at ? $pr->expires_at->toIso8601String() : ($assignment->expires_at ? $assignment->expires_at->toIso8601String() : now()->addMinutes($rideWaitMins)->toIso8601String()),
                'remaining_seconds' => $pr->remaining_seconds,
                'waiting_time_seconds' => $rideWaitSecs,
                'created_at' => $prCreatedAt ? $prCreatedAt->toIso8601String() : null,
                'request_time_formatted' => $prCreatedAt ? $prCreatedAt->format('M d, Y • h:i A') : null,
                'request_time_human' => $prCreatedAt ? $prCreatedAt->diffForHumans() : null,
                'pickup_date' => $pr->pickup_date ? \Carbon\Carbon::parse($pr->pickup_date)->format('M d, Y') : null,
                'pickup_time' => $pr->pickup_time ?? null,
            ];
        }

        // 3. Also populate unassigned pending package deliveries matching country & radius
        $processedDeliveryIds = [];
        foreach ($assignments as $a) {
            if ($a->package_delivery_id) {
                $processedDeliveryIds[] = $a->package_delivery_id;
            }
        }
        foreach ($requests as $r) {
            if (($r['type'] ?? '') === 'package_delivery' && !empty($r['delivery_id'])) {
                $processedDeliveryIds[] = (int) $r['delivery_id'];
            }
        }
        $processedDeliveryIds = array_unique($processedDeliveryIds);

        $driverCurrency = $driverPricing->currency_code ?: 'INR';

        $openPendingDeliveries = \App\Models\PackageDelivery::with(['customer', 'prescriptions'])
            ->whereIn('delivery_status', ['pending', 'created', 'searching'])
            ->whereNull('courier_id')
            ->where(function($q) use ($user) {
                $q->whereNull('customer_id')->orWhere('customer_id', '!=', $user->id);
            })
            ->where(function($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->where(function($q) {
                $q->whereIn('payment_status', ['hold', 'authorized', 'paid', 'successful'])
                  ->orWhere(function($cashQ) {
                      $cashQ->where(function($subQ) {
                          $subQ->whereIn('payment_method', ['cash', 'cash_direct', 'cash_on_trip', 'cash_payment', 'cash_on_delivery'])
                               ->orWhere('payment_method', 'like', '%cash%');
                      })->where(function($sq) {
                          $sq->whereIn('payment_status', ['pending', 'pending_cash'])->orWhereNull('payment_status');
                      });
                  });
            })
            ->whereNotIn('id', array_unique(array_merge($processedDeliveryIds, $rejectedDeliveryIds)))
            ->latest()
            ->take(20)
            ->get();

        if (!$canReceiveRegularRides || !$driverLat || !$driverLng) {
            $openPendingDeliveries = collect();
        } else {
            $openPendingDeliveries = $openPendingDeliveries->filter(function($pd) use ($driverLat, $driverLng, $driverCountry, $maxRadiusKm, $isPrivilegedUser) {
                if (empty($pd->pickup_lat) || empty($pd->pickup_lng)) {
                    return false;
                }
                $delCountry = \App\Services\CountryService::detectCountryFromLocation(
                    ($pd->pickup_location ?? '') . ' ' . ($pd->dropoff_location ?? ''),
                    $pd->pickup_lat,
                    $pd->pickup_lng
                ) ?? ($pd->currency === 'INR' ? 'IND' : ($pd->currency === 'GHS' ? 'GHA' : \App\Services\CountryService::normalizeToCode($pd->country ?? null)));

                if ($delCountry !== $driverCountry) {
                    return false;
                }

                $dist = \App\Services\RideAssignmentService::haversineDistance(
                    (float)$driverLat, (float)$driverLng,
                    (float)$pd->pickup_lat, (float)$pd->pickup_lng
                );
                return $dist <= $maxRadiusKm;
            });
        }

        $deliveryWaitMins = \App\Services\SettingService::getDeliveryWaitingTimeMinutes();
        $deliveryWaitSecs = \App\Services\SettingService::getDeliveryWaitingTimeSeconds();

        foreach ($openPendingDeliveries as $pd) {
            if ($pd->isExpired()) {
                continue;
            }

            $dExpiresAt = $pd->expires_at ?? now()->addMinutes($deliveryWaitMins);
            $assignment = \App\Models\RideAssignment::firstOrCreate(
                ['package_delivery_id' => $pd->id, 'driver_id' => $user->id],
                ['status' => 'pending', 'expires_at' => $dExpiresAt]
            );

            if ($assignment->status === 'rejected') {
                continue;
            }

            $pdPricing = \App\Models\CountryPricing::forCountry($driverCountry);
            $custName = $pd->customer?->name ?? $pd->sender_name ?? 'Sender';
            $custPhone = $pd->customer?->phone ?? $pd->sender_phone;
            $pocName = $pd->recipient_name;
            $pocPhone = $pd->recipient_phone;
            $pdCreatedAt = $pd->created_at ?? now();

            $requests[] = [
                'assignment_id' => $assignment->id,
                'type' => 'package_delivery',
                'delivery_id' => $pd->id,
                'package_delivery_id' => $pd->id,
                'pickup_location' => $pd->pickup_location,
                'dropoff_location' => $pd->dropoff_location,
                'total_price' => round(floatval($pd->total_price), 0),
                'fare' => round(floatval($pd->total_price), 0),
                'currency_symbol' => $pdPricing->currency_symbol,
                'currency_code' => $pdPricing->currency_code,
                'country' => $pdPricing->country_code,
                'payment_method' => $pd->payment_method ?: 'cash',
                'payment_status' => $pd->payment_status ?: 'pending',
                'customer_name' => $custName,
                'customer_phone' => $custPhone,
                'poc_name' => $pocName,
                'poc_phone' => $pocPhone,
                'rider_name' => $pocName ?: $custName,
                'rider_phone' => $pocPhone ?: $custPhone,
                'package_category' => $pd->package_category ?? 'Standard',
                'package_description' => $pd->package_description ?? '',
                'package_size' => $pd->package_size ?? 'Small',
                'has_prescription' => (bool)($pd->has_prescription || ($pd->prescriptions && $pd->prescriptions->isNotEmpty())),
                'prescriptions' => $pd->prescriptions ? $pd->prescriptions->map(fn($p) => [
                    'id' => $p->id,
                    'file_name' => $p->file_name,
                    'file_type' => $p->file_type,
                    'file_size' => $p->file_size,
                    'formatted_size' => $p->formatted_size,
                    'is_pdf' => $p->is_pdf,
                    'is_image' => $p->is_image,
                    'view_url' => $p->view_url,
                    'download_url' => $p->download_url,
                    'created_at' => $p->created_at?->toIso8601String(),
                ])->values()->all() : [],
                'pickup_date' => $pd->pickup_date ? \Carbon\Carbon::parse($pd->pickup_date)->format('M d, Y') : null,
                'pickup_time' => $pd->pickup_time ?? null,
                'created_at' => $pdCreatedAt ? $pdCreatedAt->toIso8601String() : null,
                'request_time_formatted' => $pdCreatedAt ? $pdCreatedAt->format('M d, Y • h:i A') : null,
                'request_time_human' => $pdCreatedAt ? $pdCreatedAt->diffForHumans() : null,
                'expires_at' => $pd->expires_at ? $pd->expires_at->toIso8601String() : ($assignment->expires_at ? $assignment->expires_at->toIso8601String() : now()->addMinutes($deliveryWaitMins)->toIso8601String()),
                'remaining_seconds' => $pd->remaining_seconds,
                'waiting_time_seconds' => $deliveryWaitSecs,
            ];
        }

        // Deduplicate requests by composite unique key (type + id) to prevent double notification
        $uniqueRequests = [];
        $seenRequestKeys = [];
        foreach ($requests as $req) {
            $rType = $req['type'] ?? 'unknown';
            $rId = $req['delivery_id'] ?? $req['ride_id'] ?? $req['booking_id'] ?? $req['id'] ?? $req['assignment_id'] ?? null;
            $compositeKey = "{$rType}_{$rId}";
            if ($rId && isset($seenRequestKeys[$compositeKey])) {
                continue;
            }
            if ($rId) {
                $seenRequestKeys[$compositeKey] = true;
            }
            $uniqueRequests[] = $req;
        }
        $requests = $uniqueRequests;

        return response()->json(['success' => true, 'requests' => $requests, 'data' => $requests]);
    }

    /**
     * Driver responds to assignment (accept or reject).
     */
    public function respondToAssignment(Request $request)
    {
        $rawAction = strtolower(trim((string)($request->input('action') ?? $request->input('status') ?? 'accept')));
        if (in_array($rawAction, ['accept', 'accepted', 'confirm', 'approve'])) {
            $action = 'accept';
        } else {
            $action = 'reject';
        }

        $user = self::resolveUser($request);
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated driver.'], 401);
        }

        $userIds = [$user->id];

        $assignment = null;

        $assignmentId = $request->input('assignment_id') ?? $request->assignment_id ?? $request->input('id') ?? $request->id;
        if ($assignmentId) {
            $assignment = \App\Models\RideAssignment::find($assignmentId);
        }

        $deliveryId = $request->input('delivery_id') ?? $request->delivery_id ?? $request->input('package_delivery_id') ?? $request->package_delivery_id;
        if (!$assignment && $deliveryId) {
            $assignment = \App\Models\RideAssignment::where('package_delivery_id', $deliveryId)
                ->whereIn('driver_id', $userIds)
                ->first();
            if (!$assignment) {
                $assignment = \App\Models\RideAssignment::firstOrCreate(
                    ['package_delivery_id' => $deliveryId, 'driver_id' => $user->id],
                    ['status' => 'pending', 'expires_at' => now()->addMinutes(30)]
                );
            }
        }

        $rideId = $request->input('ride_id') ?? $request->ride_id;
        if (!$assignment && $rideId) {
            $assignment = \App\Models\RideAssignment::where('ride_id', $rideId)
                ->whereIn('driver_id', $userIds)
                ->first();
            if (!$assignment) {
                $assignment = \App\Models\RideAssignment::firstOrCreate(
                    ['ride_id' => $rideId, 'driver_id' => $user->id],
                    ['status' => 'pending', 'expires_at' => now()->addMinutes(30)]
                );
            }
        }

        $bookingId = $request->input('driver_booking_id') ?? $request->driver_booking_id;
        if (!$assignment && $bookingId) {
            $assignment = \App\Models\RideAssignment::where('driver_booking_id', $bookingId)
                ->whereIn('driver_id', $userIds)
                ->first();
            if (!$assignment) {
                $assignment = \App\Models\RideAssignment::firstOrCreate(
                    ['driver_booking_id' => $bookingId, 'driver_id' => $user->id],
                    ['status' => 'pending', 'expires_at' => now()->addMinutes(30)]
                );
            }
        }

        if (!$assignment) {
            // Find latest pending assignment for this driver
            $assignment = \App\Models\RideAssignment::whereIn('driver_id', $userIds)
                ->where('status', 'pending')
                ->latest()
                ->first();
        }

        if (!$assignment) {
            return response()->json(['success' => false, 'message' => 'Assignment not found or expired.'], 404);
        }

        if ($action === 'accept') {
            if ($assignment->assignment_type === 'backup' && $assignment->ride) {
                $reserved = \App\Services\BackupChauffeurService::reserveBackupDriver($assignment);
                if (!$reserved) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Ride is no longer available for reservation.',
                    ], 422);
                }
                return response()->json([
                    'success' => true,
                    'status' => 'accepted',
                    'message' => 'Backup ride reserved. Customer waiting for confirmation.',
                    'is_backup' => true,
                    'ride' => $assignment->ride->fresh(['rider', 'stops']),
                ]);
            }

            $userEmail = strtolower($user->email ?? '');
            $isPrivilegedUser = in_array($userEmail, [
                'shachish@ajath.com',
                'shachisheh@gmail.com',
                'admin@ridemycars.com',
                'ridemycars1@gmail.com',
            ]) || str_ends_with($userEmail, '@ridemycars.com') || (int)$user->id === 259;

            // Resolve live request GPS coordinates if provided
            $reqLat = $request->input('lat') ?? $request->input('latitude');
            $reqLng = $request->input('lng') ?? $request->input('longitude');
            if ($reqLat && $reqLng && $user->driverProfile) {
                try {
                    $user->driverProfile->update([
                        'current_lat' => (float)$reqLat,
                        'current_lng' => (float)$reqLng,
                        'last_location_update' => now(),
                    ]);
                } catch (\Throwable $e) {}
            }
            $driverLat = $reqLat ?? $user->driverProfile?->current_lat;
            $driverLng = $reqLng ?? $user->driverProfile?->current_lng;

            // Detect if driver currently has an active ongoing trip in progress/motion
            $activeOngoingTrip = \App\Models\Ride::whereIn('driver_id', $userIds)
                ->whereIn('status', ['accepted', 'driver_assigned', 'en_route', 'arrived', 'in_progress', 'started', 'confirmed'])
                ->latest()
                ->first();
            $isChainedOrQueued = (bool)$activeOngoingTrip;

            $ride = $assignment->ride ?? ($assignment->ride_id ? \App\Models\Ride::find($assignment->ride_id) : ($request->ride_id ? \App\Models\Ride::find($request->ride_id) : null));
            if ($ride) {
                if ($ride->status !== 'pending' || $ride->isExpired() || ($ride->driver_id !== null && $ride->driver_id != $user->id)) {
                    $assignment->update(['status' => 'expired']);
                    return response()->json([
                        'success' => false,
                        'error' => 'This ride request has expired or was already accepted/cancelled.',
                        'message' => 'This ride request has expired or was already accepted/cancelled.',
                        'is_expired' => true,
                    ], 410);
                }

                // Verify operating country & proximity
                $rideCountry = \App\Services\CountryService::detectCountryFromLocation(
                    ($ride->pickup_location ?? '') . ' ' . ($ride->dropoff_location ?? ''),
                    $ride->pickup_lat,
                    $ride->pickup_lng
                ) ?? \App\Services\CountryService::normalizeToCode($ride->driver_country ?? $ride->country ?? null);

                $driverCountry = \App\Services\CountryService::normalizeToCode($user->driverProfile?->country ?? $user->country ?? '');
                if (!$driverCountry && $driverLat && $driverLng) {
                    $driverCountry = \App\Services\CountryService::detectCountryFromLocation(null, $driverLat, $driverLng);
                }

                if ($driverCountry && $rideCountry && $driverCountry !== $rideCountry) {
                    return response()->json([
                        'success' => false,
                        'message' => 'This ride request is in another country and cannot be accepted.',
                    ], 403);
                }

                // Enforce strict vehicle category matching on accept
                DriverProfile::ensureVehicleVerificationColumnsExist();
                $reqCategory = DriverProfile::normalizeVehicleCategory($ride->vehicle_type);
                $driverCategory = $user->driverProfile?->effective_vehicle_category;
                if (!empty($reqCategory) && $driverCategory !== $reqCategory && !$isPrivilegedUser) {
                    $catLabel = DriverProfile::getCategoryDisplayLabel($reqCategory) ?? $ride->vehicle_type;
                    return response()->json([
                        'success' => false,
                        'message' => "This ride requires a {$catLabel} vehicle category.",
                    ], 403);
                }

                // Dispatch & Proximity verification
                $pricing = \App\Models\CountryPricing::forCountry($rideCountry ?: ($driverCountry ?: 'IND'));
                $maxRadiusKm = (float)($pricing->dispatch_radius_km ?? 10.0);
                if ($maxRadiusKm <= 0.0 || $maxRadiusKm > 10.0) {
                    $maxRadiusKm = 10.0;
                }
                // Allow up to 15 km when driver is completing an active trip so they can queue their next ride
                $effectiveMaxRadius = $isChainedOrQueued ? max($maxRadiusKm, 15.0) : $maxRadiusKm;

                if ($ride->pickup_lat && $ride->pickup_lng) {
                    $distCurrent = ($driverLat && $driverLng)
                        ? \App\Services\RideAssignmentService::haversineDistance((float)$driverLat, (float)$driverLng, (float)$ride->pickup_lat, (float)$ride->pickup_lng)
                        : 99999.0;

                    $distDropoff = ($isChainedOrQueued && $activeOngoingTrip?->dropoff_lat && $activeOngoingTrip?->dropoff_lng)
                        ? \App\Services\RideAssignmentService::haversineDistance((float)$activeOngoingTrip->dropoff_lat, (float)$activeOngoingTrip->dropoff_lng, (float)$ride->pickup_lat, (float)$ride->pickup_lng)
                        : 99999.0;

                    $minDist = min($distCurrent, $distDropoff);
                    $isDirectAssignment = ((int)$assignment->driver_id === (int)$user->id);

                    if ($minDist > $effectiveMaxRadius && !$isPrivilegedUser && !$isDirectAssignment && $minDist < 99990.0) {
                        return response()->json([
                            'success' => false,
                            'message' => "You are too far from the pickup location (exceeds {$effectiveMaxRadius} km limit).",
                        ], 422);
                    }
                }

                $assignment->update(['status' => 'accepted', 'driver_id' => $user->id]);

                $ride->update([
                    'driver_id' => $user->id,
                    'status' => 'accepted',
                    'backup_status' => 'none',
                    'backup_driver_id' => null,
                ]);

                // Expire competing assignments
                \App\Models\RideAssignment::where('ride_id', $ride->id)
                    ->where('id', '!=', $assignment->id)
                    ->update(['status' => 'expired']);

                if ($user->driverProfile) {
                    $user->driverProfile->update(['is_available' => false]);
                }

                try {
                    \App\Services\NotificationService::notifyRideAccepted($ride);
                } catch (\Throwable $e) {}

                $freshRide = $ride->fresh(['rider', 'stops']);
                $custName = $freshRide->rider?->name ?? $freshRide->passenger_name ?? 'Rider';
                $rideData = array_merge($freshRide->toArray(), [
                    'id' => $freshRide->id,
                    'status' => 'accepted',
                    'type' => $freshRide->ride_type ?: 'ride',
                    'fare' => floatval($freshRide->fare ?: $freshRide->total_amount),
                    'total_price' => floatval($freshRide->fare ?: $freshRide->total_amount),
                    'pickup_location' => $freshRide->pickup_location ?: 'Pickup location',
                    'dropoff_location' => $freshRide->dropoff_location ?: 'Dropoff destination',
                    'customer_name' => $custName,
                    'rider_name' => $custName,
                    'passenger_name' => $freshRide->passenger_name ?: $custName,
                    'is_queued' => $isChainedOrQueued,
                ]);

                return response()->json([
                    'success' => true,
                    'status' => 'accepted',
                    'is_queued' => $isChainedOrQueued,
                    'message' => $isChainedOrQueued ? 'Additional ride accepted and queued as your next trip.' : 'Ride accepted successfully.',
                    'ride' => $rideData,
                ]);
            } elseif ($assignment->packageDelivery || $assignment->package_delivery_id) {
                $delivery = $assignment->packageDelivery ?: \App\Models\PackageDelivery::find($assignment->package_delivery_id);
                if ($delivery) {
                    if (!in_array($delivery->delivery_status, ['pending', 'created', 'searching']) || $delivery->isExpired() || ($delivery->courier_id !== null && $delivery->courier_id != $user->id)) {
                        $assignment->update(['status' => 'expired']);
                        return response()->json([
                            'success' => false,
                            'error' => 'This delivery request has expired or was already accepted/cancelled.',
                            'message' => 'This delivery request has expired or was already accepted/cancelled.',
                            'is_expired' => true,
                        ], 410);
                    }

                    $delCountry = \App\Services\CountryService::detectCountryFromLocation(
                        ($delivery->pickup_location ?? '') . ' ' . ($delivery->dropoff_location ?? ''),
                        $delivery->pickup_lat,
                        $delivery->pickup_lng
                    ) ?? ($delivery->currency === 'INR' ? 'IND' : ($delivery->currency === 'GHS' ? 'GHA' : \App\Services\CountryService::normalizeToCode($delivery->country ?? null)));

                    $driverCountry = \App\Services\CountryService::normalizeToCode($user->driverProfile?->country ?? $user->country ?? '');
                    if (!$driverCountry && $user->driverProfile?->current_lat && $user->driverProfile?->current_lng) {
                        $driverCountry = \App\Services\CountryService::detectCountryFromLocation(null, $user->driverProfile->current_lat, $user->driverProfile->current_lng);
                    }

                    if ($driverCountry && $delCountry && $driverCountry !== $delCountry) {
                        return response()->json(['success' => false, 'message' => 'This delivery request is in another country.'], 403);
                    }

                    $pricing = \App\Models\CountryPricing::forCountry($delCountry ?: ($driverCountry ?: 'IND'));
                    $maxRadiusKm = (float)($pricing->dispatch_radius_km ?? 10.0);
                    if ($maxRadiusKm <= 0.0 || $maxRadiusKm > 10.0) {
                        $maxRadiusKm = 10.0;
                    }
                    $effectiveMaxRadius = $isChainedOrQueued ? max($maxRadiusKm, 15.0) : $maxRadiusKm;

                    if ($delivery->pickup_lat && $delivery->pickup_lng) {
                        $distCurrent = ($driverLat && $driverLng)
                            ? \App\Services\RideAssignmentService::haversineDistance((float)$driverLat, (float)$driverLng, (float)$delivery->pickup_lat, (float)$delivery->pickup_lng)
                            : 99999.0;

                        $distDropoff = ($isChainedOrQueued && $activeOngoingTrip?->dropoff_lat && $activeOngoingTrip?->dropoff_lng)
                            ? \App\Services\RideAssignmentService::haversineDistance((float)$activeOngoingTrip->dropoff_lat, (float)$activeOngoingTrip->dropoff_lng, (float)$delivery->pickup_lat, (float)$delivery->pickup_lng)
                            : 99999.0;

                        $minDist = min($distCurrent, $distDropoff);
                        $isDirectAssignment = ((int)$assignment->driver_id === (int)$user->id);

                        if ($minDist > $effectiveMaxRadius && !$isPrivilegedUser && !$isDirectAssignment && $minDist < 99990.0) {
                            return response()->json(['success' => false, 'message' => "You are too far from the pickup location (exceeds {$effectiveMaxRadius} km limit)."], 422);
                        }
                    }

                    $assignment->update(['status' => 'accepted', 'driver_id' => $user->id]);

                    $delivery->update([
                        'courier_id' => $user->id,
                        'courier_profile_id' => $user->driverProfile?->id,
                        'delivery_status' => 'courier_accepted',
                    ]);

                    // Expire competing assignments
                    \App\Models\RideAssignment::where('package_delivery_id', $delivery->id)
                        ->where('id', '!=', $assignment->id)
                        ->update(['status' => 'expired']);

                    if ($user->driverProfile) {
                        $user->driverProfile->update(['is_available' => false]);
                    }

                    try {
                        \App\Services\NotificationService::notifyDeliveryAccepted($delivery);
                    } catch (\Throwable $ne) {
                        \Illuminate\Support\Facades\Log::warning("Notification failed for delivery {$delivery->id}: " . $ne->getMessage());
                    }

                    return response()->json([
                        'success' => true,
                        'status' => 'accepted',
                        'message' => 'Package delivery accepted successfully.',
                        'delivery' => $delivery->fresh(['customer']),
                        'ride' => [
                            'id' => $delivery->id,
                            'status' => 'accepted',
                            'type' => 'package_delivery',
                            'package_delivery_id' => $delivery->id,
                            'fare' => floatval($delivery->total_price),
                            'total_price' => floatval($delivery->total_price),
                            'pickup_location' => $delivery->pickup_location ?: $delivery->pickup_address,
                            'dropoff_location' => $delivery->dropoff_location ?: $delivery->delivery_address,
                            'customer_name' => $delivery->sender_name ?: ($delivery->customer?->name ?? 'Sender'),
                            'customer_phone' => $delivery->sender_phone ?: $delivery->customer?->phone,
                        ],
                    ]);
                }
            } elseif ($assignment->driverBooking) {
                $booking = $assignment->driverBooking;

                $bCountry = \App\Services\CountryService::detectCountryFromLocation(
                    ($booking->pickup_location ?? '') . ' ' . ($booking->dropoff_location ?? ''),
                    $booking->pickup_lat,
                    $booking->pickup_lng
                ) ?? \App\Services\CountryService::normalizeToCode($booking->country ?? null);

                $driverCountry = \App\Services\CountryService::normalizeToCode($user->driverProfile?->country ?? $user->country ?? '');
                if (!$driverCountry && $user->driverProfile?->current_lat && $user->driverProfile?->current_lng) {
                    $driverCountry = \App\Services\CountryService::detectCountryFromLocation(null, $user->driverProfile->current_lat, $user->driverProfile->current_lng);
                }

                if ($driverCountry && $bCountry && $driverCountry !== $bCountry) {
                    return response()->json(['success' => false, 'message' => 'This driver booking is in another country.'], 403);
                }

                $pricing = \App\Models\CountryPricing::forCountry($bCountry ?: ($driverCountry ?: 'IND'));
                $maxRadiusKm = (float)($pricing->dispatch_radius_km ?? 10.0);
                if ($maxRadiusKm <= 0.0 || $maxRadiusKm > 10.0) {
                    $maxRadiusKm = 10.0;
                }
                $effectiveMaxRadius = $isChainedOrQueued ? max($maxRadiusKm, 15.0) : $maxRadiusKm;

                if ($booking->pickup_lat && $booking->pickup_lng) {
                    $distCurrent = ($driverLat && $driverLng)
                        ? \App\Services\RideAssignmentService::haversineDistance((float)$driverLat, (float)$driverLng, (float)$booking->pickup_lat, (float)$booking->pickup_lng)
                        : 99999.0;

                    $distDropoff = ($isChainedOrQueued && $activeOngoingTrip?->dropoff_lat && $activeOngoingTrip?->dropoff_lng)
                        ? \App\Services\RideAssignmentService::haversineDistance((float)$activeOngoingTrip->dropoff_lat, (float)$activeOngoingTrip->dropoff_lng, (float)$booking->pickup_lat, (float)$booking->pickup_lng)
                        : 99999.0;

                    $minDist = min($distCurrent, $distDropoff);
                    $isDirectAssignment = ((int)$assignment->driver_id === (int)$user->id);

                    if ($minDist > $effectiveMaxRadius && !$isPrivilegedUser && !$isDirectAssignment && $minDist < 99990.0) {
                        return response()->json(['success' => false, 'message' => "You are too far from the pickup location (exceeds {$effectiveMaxRadius} km limit)."], 422);
                    }
                }

                $booking->update([
                    'driver_id' => $user->id,
                    'booking_status' => 'accepted',
                ]);

                \App\Models\RideAssignment::where('driver_booking_id', $booking->id)
                    ->where('id', '!=', $assignment->id)
                    ->update(['status' => 'expired']);

                if ($user->driverProfile) {
                    $user->driverProfile->update(['is_available' => false]);
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Driver booking accepted successfully.',
                    'booking' => $booking->fresh(['client']),
                    'ride' => [
                        'id' => $booking->id,
                        'status' => 'accepted',
                        'type' => 'driver_booking',
                        'fare' => floatval($booking->total_price),
                        'pickup_location' => $booking->pickup_location,
                        'dropoff_location' => $booking->dropoff_location,
                        'customer_name' => $booking->client?->name ?? 'Client',
                        'customer_phone' => $booking->client?->phone,
                    ],
                ]);
            }
        } else {
            // Reject / Decline incoming offer by driver
            if ($assignment->assignment_type === 'backup') {
                \App\Services\BackupChauffeurService::handleDriverDeclinedBackup($assignment);
                return response()->json(['success' => true, 'message' => 'Backup job declined.']);
            }

            $assignment->update(['status' => 'rejected', 'expires_at' => now()]);

            // CRITICAL FIX: Distinguish pre-acceptance DECLINE of an incoming offer (especially while driver is busy on another trip!)
            // from post-acceptance CANCELLATION of an already-accepted booking.
            // A pre-acceptance decline MUST NEVER cancel the booking or notify the rider that "Driver cancelled"!
            if ($assignment->ride) {
                $ride = $assignment->ride->fresh();
                $wasAcceptedByThisDriver = $ride
                    && (int) $ride->driver_id === (int) $user->id
                    && in_array($ride->status, ['accepted', 'driver_assigned', 'en_route', 'arrived', 'in_progress'], true);

                if ($wasAcceptedByThisDriver) {
                    \App\Services\BookingRefundService::handleDriverCancelledBooking($ride, 'ride', $user->id);
                } elseif ($ride && $ride->status === 'pending' && is_null($ride->driver_id) && !$ride->isExpired()) {
                    // Simply pass the still-pending ride to the next eligible driver without disturbing the rider!
                    try {
                        \App\Services\RideAssignmentService::assignNextDriver($ride);
                    } catch (\Throwable $e) {}
                }
            } elseif ($assignment->packageDelivery) {
                $delivery = $assignment->packageDelivery->fresh();
                $wasAcceptedByThisCourier = $delivery
                    && (int) $delivery->courier_id === (int) $user->id
                    && in_array($delivery->delivery_status, ['courier_assigned', 'courier_accepted', 'going_to_pickup', 'arrived_at_pickup', 'parcel_picked_up', 'in_transit'], true);

                if ($wasAcceptedByThisCourier) {
                    \App\Services\BookingRefundService::handleDriverCancelledBooking($delivery, 'package_delivery', $user->id);
                }
            } elseif ($assignment->driverBooking) {
                $booking = $assignment->driverBooking->fresh();
                $wasAcceptedByThisDriver = $booking
                    && (int) $booking->driver_id === (int) $user->id
                    && in_array($booking->booking_status, ['accepted', 'confirmed', 'en_route', 'arrived', 'in_progress'], true);

                if ($wasAcceptedByThisDriver) {
                    \App\Services\BookingRefundService::handleDriverCancelledBooking($booking, 'driver_booking', $user->id);
                } elseif ($booking && $booking->booking_status === 'pending') {
                    try {
                        \App\Services\DriverBookingAssignmentService::assignNextDriver($booking);
                    } catch (\Throwable $e) {}
                }
            }

            return response()->json(['success' => true, 'message' => 'Request declined successfully.']);
        }

        return response()->json(['success' => true]);
    }

    /**
     * Get active rides, deliveries, and bookings for driver.
     */
    public function activeRides(Request $request)
    {
        $user = self::resolveUser($request);
        if (!$user) return response()->json(['success' => false, 'rides' => [], 'data' => []]);

        $userIds = [$user->id];
        $driverProfileId = $user->driverProfile?->id;

        $items = [];

        // 1. Fetch active Rides
        $rides = \App\Models\Ride::with(['rider', 'driver.driverProfile'])
            ->where(function ($q) use ($userIds) {
                $q->whereIn('driver_id', $userIds)
                  ->orWhereIn('verified_by_driver_id', $userIds);
            })
            ->whereIn('status', ['accepted', 'driver_assigned', 'en_route', 'arrived', 'in_progress', 'started', 'confirmed'])
            ->orderBy('created_at', 'desc')
            ->get();

        // Check if there are active RideAssignments for this driver
        $assignedRideIds = \App\Models\RideAssignment::whereIn('driver_id', $userIds)
            ->where('status', 'accepted')
            ->pluck('ride_id')
            ->filter()
            ->toArray();
        if (!empty($assignedRideIds)) {
            $extraRides = \App\Models\Ride::with(['rider', 'driver.driverProfile'])
                ->whereIn('id', $assignedRideIds)
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->get();
            $rides = $rides->merge($extraRides)->unique('id');
        }

        foreach ($rides as $r) {
            $rPricing = \App\Models\CountryPricing::forCountry($r->driver_country ?? $r->country ?? 'IND');
            $custName = $r->rider?->name ?? $r->passenger_name ?? 'Rider';
            $custPhone = $r->rider?->phone ?? $r->passenger_phone;
            $pocName = $r->poc_name;
            $pocPhone = $r->poc_phone;

            $items[] = [
                'id' => $r->id,
                'type' => $r->ride_type ?: 'ride',
                'status' => in_array($r->status, ['driver_assigned', 'confirmed']) ? 'accepted' : $r->status,
                'raw_status' => $r->status,
                'pickup_location' => $r->pickup_location ?: 'Pickup location',
                'dropoff_location' => $r->dropoff_location ?: 'Dropoff destination',
                'pickup_lat' => $r->pickup_lat ? floatval($r->pickup_lat) : null,
                'pickup_lng' => $r->pickup_lng ? floatval($r->pickup_lng) : null,
                'dropoff_lat' => $r->dropoff_lat ? floatval($r->dropoff_lat) : null,
                'dropoff_lng' => $r->dropoff_lng ? floatval($r->dropoff_lng) : null,
                'fare' => floatval($r->fare ?: $r->total_amount),
                'total_price' => floatval($r->fare ?: $r->total_amount),
                'currency_symbol' => $rPricing->currency_symbol,
                'currency_code' => $rPricing->currency_code,
                'country' => $rPricing->country_code,
                'customer_name' => $custName,
                'customer_phone' => $custPhone,
                'rider_name' => $custName,
                'rider_phone' => $custPhone,
                'passenger_name' => $r->passenger_name ?: $custName,
                'passenger_phone' => $r->passenger_phone ?: $custPhone,
                'poc_name' => $pocName,
                'poc_phone' => $pocPhone,
                'vehicle_type' => $r->vehicle_type ?: 'Standard',
                'payment_method' => $r->payment_method ?: 'cash',
                'payment_status' => $r->payment_status ?: 'pending',
                'pickup_date' => $r->pickup_date ? \Carbon\Carbon::parse($r->pickup_date)->format('M d, Y') : null,
                'pickup_time' => $r->pickup_time ?? null,
                'created_at' => $r->created_at ? $r->created_at->toIso8601String() : null,
                'request_time_formatted' => $r->created_at ? $r->created_at->format('M d, Y • h:i A') : null,
                'request_time_human' => $r->created_at ? $r->created_at->diffForHumans() : null,
            ];
        }

        // 2. Fetch active Package Deliveries
        $deliveries = \App\Models\PackageDelivery::with(['customer', 'prescriptions'])
            ->where(function ($q) use ($userIds, $driverProfileId) {
                $q->whereIn('courier_id', $userIds);
                if ($driverProfileId) {
                    $q->orWhere('courier_profile_id', $driverProfileId);
                }
            })
            ->whereIn('delivery_status', ['courier_assigned', 'courier_accepted', 'accepted', 'picked_up', 'in_transit', 'arrived_at_pickup', 'going_to_pickup', 'en_route', 'arrived', 'in_progress'])
            ->orderBy('created_at', 'desc')
            ->get();

        $assignedDeliveryIds = \App\Models\RideAssignment::whereIn('driver_id', $userIds)
            ->where('status', 'accepted')
            ->pluck('package_delivery_id')
            ->filter()
            ->toArray();
        if (!empty($assignedDeliveryIds)) {
            $extraDeliveries = \App\Models\PackageDelivery::with(['customer', 'prescriptions'])
                ->whereIn('id', $assignedDeliveryIds)
                ->whereNotIn('delivery_status', ['delivered', 'completed', 'cancelled', 'failed'])
                ->get();
            $deliveries = $deliveries->merge($extraDeliveries)->unique('id');
        }

        foreach ($deliveries as $del) {
            $delPricing = \App\Models\CountryPricing::forCountry($del->country ?? 'IND');
            $custName = $del->sender_name ?: ($del->customer?->name ?? 'Sender');
            $custPhone = $del->sender_phone ?: $del->customer?->phone;
            
            $status = 'accepted';
            if (in_array($del->delivery_status, ['en_route', 'going_to_pickup'])) {
                $status = 'en_route';
            } elseif (in_array($del->delivery_status, ['arrived', 'arrived_at_pickup'])) {
                $status = 'arrived';
            } elseif (in_array($del->delivery_status, ['in_transit', 'picked_up', 'in_progress'])) {
                $status = 'in_progress';
            }

            $items[] = [
                'id' => $del->id,
                'type' => 'package_delivery',
                'package_delivery_id' => $del->id,
                'status' => $status,
                'raw_status' => $del->delivery_status,
                'pickup_location' => $del->pickup_location ?: ($del->pickup_address ?: 'Pickup address'),
                'dropoff_location' => $del->dropoff_location ?: ($del->delivery_address ?: 'Delivery address'),
                'pickup_lat' => $del->pickup_lat ? floatval($del->pickup_lat) : null,
                'pickup_lng' => $del->pickup_lng ? floatval($del->pickup_lng) : null,
                'dropoff_lat' => $del->dropoff_lat ? floatval($del->dropoff_lat) : null,
                'dropoff_lng' => $del->dropoff_lng ? floatval($del->dropoff_lng) : null,
                'fare' => floatval($del->total_price),
                'total_price' => floatval($del->total_price),
                'currency_symbol' => $delPricing->currency_symbol,
                'currency_code' => $delPricing->currency_code,
                'country' => $delPricing->country_code,
                'customer_name' => $custName,
                'customer_phone' => $custPhone,
                'rider_name' => $custName,
                'rider_phone' => $custPhone,
                'poc_name' => $del->recipient_name,
                'poc_phone' => $del->recipient_phone,
                'vehicle_type' => 'Delivery Courier',
                'package_category' => $del->package_category ?? 'Standard',
                'package_description' => $del->package_description ?? '',
                'package_size' => $del->package_size ?? 'Small',
                'has_prescription' => (bool)($del->has_prescription || ($del->prescriptions && $del->prescriptions->isNotEmpty())),
                'prescriptions' => $del->prescriptions ? $del->prescriptions->map(fn($p) => [
                    'id' => $p->id,
                    'file_name' => $p->file_name,
                    'file_type' => $p->file_type,
                    'file_size' => $p->file_size,
                    'formatted_size' => $p->formatted_size,
                    'is_pdf' => $p->is_pdf,
                    'is_image' => $p->is_image,
                    'view_url' => $p->view_url,
                    'download_url' => $p->download_url,
                    'created_at' => $p->created_at?->toIso8601String(),
                ])->values()->all() : [],
                'payment_method' => $del->payment_method ?: 'cash',
                'pickup_date' => $del->pickup_date ? \Carbon\Carbon::parse($del->pickup_date)->format('M d, Y') : null,
                'pickup_time' => $del->pickup_time ?? null,
                'created_at' => $del->created_at ? $del->created_at->toIso8601String() : null,
                'request_time_formatted' => $del->created_at ? $del->created_at->format('M d, Y • h:i A') : null,
                'request_time_human' => $del->created_at ? $del->created_at->diffForHumans() : null,
            ];
        }

        // 3. Fetch active Chauffeur / Driver Bookings
        $bookings = \App\Models\DriverBooking::with(['client'])
            ->where(function ($q) use ($userIds, $driverProfileId) {
                $q->whereIn('driver_id', $userIds);
                if ($driverProfileId) {
                    $q->orWhere('driver_profile_id', $driverProfileId);
                }
            })
            ->whereIn('booking_status', ['accepted', 'in_progress', 'started', 'confirmed'])
            ->orderBy('created_at', 'desc')
            ->get();

        foreach ($bookings as $bk) {
            $bkPricing = \App\Models\CountryPricing::forCountry($bk->country ?? 'IND');
            $custName = $bk->client?->name ?? 'Client';
            $custPhone = $bk->client?->phone;

            $items[] = [
                'id' => $bk->id,
                'type' => 'driver_booking',
                'driver_booking_id' => $bk->id,
                'status' => in_array($bk->booking_status, ['accepted', 'confirmed']) ? 'accepted' : 'in_progress',
                'raw_status' => $bk->booking_status,
                'pickup_location' => $bk->pickup_location ?: 'Pickup location',
                'dropoff_location' => $bk->dropoff_location ?: 'Dropoff location',
                'pickup_lat' => $bk->pickup_lat ? floatval($bk->pickup_lat) : null,
                'pickup_lng' => $bk->pickup_lng ? floatval($bk->pickup_lng) : null,
                'dropoff_lat' => $bk->dropoff_lat ? floatval($bk->dropoff_lat) : null,
                'dropoff_lng' => $bk->dropoff_lng ? floatval($bk->dropoff_lng) : null,
                'fare' => floatval($bk->total_price),
                'total_price' => floatval($bk->total_price),
                'currency_symbol' => $bkPricing->currency_symbol,
                'currency_code' => $bkPricing->currency_code,
                'country' => $bkPricing->country_code,
                'customer_name' => $custName,
                'customer_phone' => $custPhone,
                'rider_name' => $custName,
                'rider_phone' => $custPhone,
                'poc_name' => $bk->contact_person_name,
                'poc_phone' => $bk->contact_phone,
                'vehicle_type' => 'Personal Driver',
                'payment_method' => $bk->payment_method ?: 'cash',
                'pickup_date' => $bk->start_date ? \Carbon\Carbon::parse($bk->start_date)->format('M d, Y') : null,
                'pickup_time' => $bk->start_time ?? null,
                'created_at' => $bk->created_at ? $bk->created_at->toIso8601String() : null,
                'request_time_formatted' => $bk->created_at ? $bk->created_at->format('M d, Y • h:i A') : null,
                'request_time_human' => $bk->created_at ? $bk->created_at->diffForHumans() : null,
            ];
        }

        // Sort items so currently in-progress/motion trips stay at index 0, followed by en_route, arrived, and queued accepted trips
        usort($items, function ($a, $b) {
            $priority = [
                'in_progress' => 1,
                'started' => 1,
                'arrived' => 2,
                'en_route' => 3,
                'driver_assigned' => 4,
                'confirmed' => 5,
                'accepted' => 6,
            ];
            $sA = strtolower((string)($a['raw_status'] ?? $a['status'] ?? ''));
            $sB = strtolower((string)($b['raw_status'] ?? $b['status'] ?? ''));
            $pA = $priority[$sA] ?? 99;
            $pB = $priority[$sB] ?? 99;
            if ($pA !== $pB) {
                return $pA <=> $pB;
            }
            return strtotime($b['created_at'] ?? '0') <=> strtotime($a['created_at'] ?? '0');
        });

        // Include rides recently cancelled by the rider (last 2 minutes) so the Driver app immediately reflects rider cancellations
        $recentCancelled = [];
        try {
            $cancelledRides = \App\Models\Ride::with('rider')
                ->whereIn('driver_id', $userIds)
                ->where('status', 'cancelled')
                ->where('updated_at', '>=', now()->subSeconds(120))
                ->orderBy('updated_at', 'desc')
                ->limit(10)
                ->get();

            foreach ($cancelledRides as $cr) {
                $cancelledBy = strtolower((string) ($cr->cancelled_by ?? ''));
                if ($cancelledBy === 'driver') {
                    continue;
                }
                $recentCancelled[] = [
                    'id' => $cr->id,
                    'type' => $cr->ride_type ?: 'ride',
                    'status' => 'cancelled',
                    'cancelled_by' => $cancelledBy ?: 'rider',
                    'reason' => $cr->cancellation_reason ?: 'Ride request was cancelled by customer.',
                    'pickup_location' => $cr->pickup_location,
                    'dropoff_location' => $cr->dropoff_location,
                    'rider_name' => $cr->rider?->name ?? $cr->passenger_name ?? 'Rider',
                    'cancelled_at' => ($cr->cancelled_at ?? $cr->updated_at)?->toIso8601String(),
                ];
            }
        } catch (\Throwable $e) {
            // Non-blocking
        }

        return response()->json([
            'success' => true,
            'rides' => $items,
            'data' => $items,
            'recent_cancelled' => $recentCancelled,
        ]);
    }

    /**
     * Driver earnings summary.
     */
    public function earnings(Request $request)
    {
        $user = self::resolveUser($request);
        $driverCountry = $request->header('X-Country-Code') ?? $request->header('X-Country') ?? $request->input('country') ?? $user?->driverProfile?->country ?? CountryService::getCurrentCountryCode($request) ?? 'IND';
        $driverPricing = \App\Models\CountryPricing::forCountry($driverCountry);

        if (!$user) {
            return response()->json([
                'success' => true,
                'today' => 0.0,
                'week' => 0.0,
                'month' => 0.0,
                'total_trips' => 0,
                'currency_symbol' => $driverPricing->currency_symbol,
                'currency_code' => $driverPricing->currency_code,
            ]);
        }
        $completedRides = \App\Models\Ride::where('driver_id', $user->id)->where('status', 'completed');
        $completedDeliveries = \App\Models\PackageDelivery::where('courier_id', $user->id)->whereIn('delivery_status', ['delivered', 'completed']);
        $completedBookings = \App\Models\DriverBooking::where('driver_id', $user->id)->where('booking_status', 'completed');

        // Sum earnings (net 85% of fare/price) across completed jobs
        $rideToday = (clone $completedRides)->whereDate('completed_at', today())->orWhere(fn($q) => $q->whereNull('completed_at')->whereDate('created_at', today())->where('driver_id', $user->id)->where('status', 'completed'))->sum('fare');
        $delToday = (clone $completedDeliveries)->whereDate('delivered_at', today())->orWhere(fn($q) => $q->whereNull('delivered_at')->whereDate('created_at', today())->where('courier_id', $user->id)->whereIn('delivery_status', ['delivered', 'completed']))->sum('total_price');
        $bkToday = (clone $completedBookings)->whereDate('completed_at', today())->orWhere(fn($q) => $q->whereNull('completed_at')->whereDate('created_at', today())->where('driver_id', $user->id)->where('booking_status', 'completed'))->sum('total_price');

        $rideWeek = (clone $completedRides)->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()])->sum('fare');
        $delWeek = (clone $completedDeliveries)->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()])->sum('total_price');
        $bkWeek = (clone $completedBookings)->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()])->sum('total_price');

        $rideMonth = (clone $completedRides)->whereMonth('created_at', now()->month)->sum('fare');
        $delMonth = (clone $completedDeliveries)->whereMonth('created_at', now()->month)->sum('total_price');
        $bkMonth = (clone $completedBookings)->whereMonth('created_at', now()->month)->sum('total_price');

        $totalTrips = $completedRides->count() + $completedDeliveries->count() + $completedBookings->count();

        $today = round(($rideToday + $delToday + $bkToday) * 0.85, 0);
        $week = round(($rideWeek + $delWeek + $bkWeek) * 0.85, 0);
        $month = round(($rideMonth + $delMonth + $bkMonth) * 0.85, 0);

        return response()->json([
            'success' => true,
            'today' => (int) round($today),
            'week' => (int) round($week),
            'month' => (int) round($month),
            'total_trips' => $totalTrips,
            'currency_symbol' => $driverPricing->currency_symbol,
            'currency_code' => $driverPricing->currency_code,
        ]);
    }

    /**
     * Register or update driver FCM device token.
     */
    public function updateFcmToken(Request $request)
    {
        $user = self::resolveUser($request);
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $token = $request->input('fcm_token') ?? $request->input('token');
        $deviceType = $request->input('device_type') ?? $request->input('platform', 'android');

        if (empty($token)) {
            return response()->json(['success' => false, 'message' => 'Token is required.'], 422);
        }

        $isDriverApp = strtolower((string) $request->header('X-User-Role', '')) === 'driver'
            || str_contains((string) $request->header('User-Agent', ''), 'RideMyCarsDriver');

        // Deduplicate FCM token across all other accounts so device switches never leak push notifications
        try {
            \App\Models\User::where('fcm_token', $token)
                ->where('id', '!=', $user->id)
                ->update(['fcm_token' => null]);
        } catch (\Throwable $e) {}

        try {
            \App\Models\DriverProfile::where('fcm_token', $token)
                ->where('user_id', '!=', $user->id)
                ->update(['fcm_token' => null]);
        } catch (\Throwable $e) {}

        try {
            $user->update([
                'fcm_token' => $token,
                'device_type' => $deviceType,
            ]);
        } catch (\Throwable $e) {}

        if ($user->driverProfile && ($isDriverApp || in_array($user->role, ['driver', 'chauffeur'], true))) {
            try {
                $user->driverProfile->update([
                    'fcm_token' => $token,
                    'device_type' => $deviceType,
                ]);
            } catch (\Throwable $e) {}
        }

        return response()->json([
            'success' => true,
            'message' => 'FCM token registered successfully.',
        ]);
    }

    /**
     * Active Chauffeur Switch endpoint.
     * Chauffeurs receive Hiring Requests and SMS notifications ONLY when online.
     */
    public function toggleChauffeurOnlineSwitch(Request $request)
    {
        $user = self::resolveUser($request);
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $profile = $user->driverProfile;
        if (!$profile) {
            return response()->json(['success' => false, 'message' => 'Driver profile not found.'], 404);
        }

        \App\Models\DriverCashCommission::ensureTableExists();
        DriverProfile::syncCommissionStatus($profile, false);
        $profile->refresh();

        if ($profile->is_commission_locked) {
            $profile->update([
                'is_available' => false,
                'active_chauffeur_online' => false,
                'chauffeur_mode' => false,
            ]);
            return response()->json([
                'success' => false,
                'is_chauffeur' => (bool) ($profile->is_chauffeur || $profile->driver_type === 'chauffeur'),
                'active_chauffeur_online' => false,
                'chauffeur_mode' => false,
                'is_commission_locked' => true,
                'message' => 'Your Driver Switch has been turned off and locked due to unpaid commission exceeding the 7-day payment deadline. Kindly pay your outstanding commission in Wallet & Payouts to unlock.',
            ], 403);
        }

        // If explicitly passed (boolean/string), use it; otherwise toggle current state
        $newState = $request->has('online') 
            ? filter_var($request->input('online'), FILTER_VALIDATE_BOOLEAN)
            : !($profile->active_chauffeur_online);

        $updatePayload = [
            'active_chauffeur_online' => $newState,
            'chauffeur_mode' => $newState,
            'last_location_update' => now(),
        ];
        if ($newState && !$profile->is_live) {
            $updatePayload['is_live'] = true;
        }

        $profile->update($updatePayload);

        $message = $newState 
            ? 'Active Chauffeur Switch turned ONLINE. You will receive Driver Hire requests and SMS notifications.'
            : 'Active Chauffeur Switch turned OFFLINE. You will not receive Driver Hire requests or SMS notifications while offline.';

        return response()->json([
            'success' => true,
            'is_chauffeur' => (bool) ($profile->is_chauffeur || $profile->driver_type === 'chauffeur'),
            'active_chauffeur_online' => (bool) $profile->active_chauffeur_online,
            'chauffeur_mode' => (bool) $profile->chauffeur_mode,
            'message' => $message,
            'status_label' => $newState ? 'Online (Receiving Hire Requests & SMS)' : 'Offline (No Hire Requests or SMS)',
        ]);
    }

    /**
     * Get current chauffeur switch status.
     */
    public function getChauffeurSwitchStatus(Request $request)
    {
        $user = self::resolveUser($request);
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $profile = $user->driverProfile;
        if (!$profile) {
            return response()->json(['success' => false, 'message' => 'Driver profile not found.'], 404);
        }

        \App\Models\DriverCashCommission::ensureTableExists();

        return response()->json([
            'success' => true,
            'is_chauffeur' => (bool) ($profile->is_chauffeur || $profile->driver_type === 'chauffeur'),
            'active_chauffeur_online' => (bool) $profile->active_chauffeur_online,
            'chauffeur_mode' => (bool) $profile->chauffeur_mode,
            'status_label' => $profile->active_chauffeur_online ? 'Online (Receiving Hire Requests & SMS)' : 'Offline (No Hire Requests or SMS)',
        ]);
    }
}
