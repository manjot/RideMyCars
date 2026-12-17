<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\RideController;
use App\Http\Controllers\Api\VehicleController;
use App\Http\Controllers\Api\DriverApiController;
use App\Http\Controllers\Api\BannerApiController;
use App\Http\Controllers\Api\CategoryApiController;
use App\Http\Controllers\Api\ProductApiController;
use App\Http\Controllers\Api\StripePaymentController;
use App\Http\Controllers\Api\StripeWebhookController;
use App\Http\Controllers\Api\PlacesApiController;
use App\Http\Controllers\Api\AppConfigApiController;
use App\Http\Controllers\Api\WalletApiController;

// Public App Settings & Dynamic Ride Categories
Route::get('/app-settings', [AppConfigApiController::class, 'getPublicSettings']);
Route::get('/ride-categories', [AppConfigApiController::class, 'getRideCategories']);
Route::get('/rides/categories', [RideController::class, 'categories']);
Route::post('/rides/calculate-price', [RideController::class, 'calculatePrice']);

// Places Autocomplete, Geocoding & Reverse Geocoding
Route::get('/places/autocomplete', [PlacesApiController::class, 'autocomplete']);
Route::get('/places/details', [PlacesApiController::class, 'details']);
Route::get('/places/geocode', [PlacesApiController::class, 'geocode']);
Route::get('/places/reverse', [PlacesApiController::class, 'reverse']);

// Public Receipt Verification & Direct Download
Route::get('/receipts/verify/{token}', [\App\Http\Controllers\ReceiptController::class, 'apiShow']);
Route::get('/receipts/{token}/download', [\App\Http\Controllers\ReceiptController::class, 'download']);

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::match(['get', 'post'], '/logout', [AuthController::class, 'logout']);
Route::post('/otp/send', [AuthController::class, 'sendOtp'])->middleware('throttle:10,1');
Route::post('/otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:15,1');
Route::post('/auth/phone/send-otp', [AuthController::class, 'sendOtp'])->middleware('throttle:10,1');
Route::post('/auth/phone/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:15,1');
Route::post('/auth/social/google', [\App\Http\Controllers\Auth\SocialAuthController::class, 'apiGoogleAuth']);
Route::post('/auth/social/apple', [\App\Http\Controllers\Auth\SocialAuthController::class, 'apiAppleAuth']);
Route::post('/auth/google', [\App\Http\Controllers\Auth\SocialAuthController::class, 'apiGoogleAuth']);
Route::post('/auth/apple', [\App\Http\Controllers\Auth\SocialAuthController::class, 'apiAppleAuth']);
Route::post('/auth/email/send-otp', [AuthController::class, 'sendOtp'])->middleware('throttle:10,1');
Route::post('/auth/email/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:15,1');
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');

use App\Http\Controllers\StripeVerificationController;

// Stripe Payment Gateway & Webhooks
Route::post('/create-payment-intent', [StripePaymentController::class, 'createPaymentIntent']);
Route::post('/stripe/create-payment-intent', [StripePaymentController::class, 'createPaymentIntent']);
Route::post('/stripe/confirm-payment', [StripePaymentController::class, 'confirmPayment']);
Route::get('/stripe/payment-status/{identifier}', [StripePaymentController::class, 'getPaymentStatus']);
Route::post('/stripe/webhook', [StripeWebhookController::class, 'handleWebhook']);

// ExpressPay Ghana Gateway & Webhooks
Route::post('/expresspay/initiate', [\App\Http\Controllers\ExpressPayController::class, 'initiate']);
Route::post('/payment/expresspay/ipn', [\App\Http\Controllers\ExpressPayController::class, 'handleIpn']);
Route::get('/payment/expresspay/status/{token}', [\App\Http\Controllers\ExpressPayController::class, 'checkStatus']);

// Authorize.Net Gateway & Active Gateways Discovery
Route::get('/payment/gateways', [\App\Http\Controllers\AuthorizeNetController::class, 'getActiveGateways']);
Route::get('/api/payment/gateways', [\App\Http\Controllers\AuthorizeNetController::class, 'getActiveGateways']);
Route::post('/payment/authorizenet/charge', [\App\Http\Controllers\AuthorizeNetController::class, 'charge']);
Route::post('/payment/authorizenet/authorize-hold', [\App\Http\Controllers\AuthorizeNetController::class, 'authorizeHold']);
Route::post('/payment/authorizenet/pre-authorize', [\App\Http\Controllers\AuthorizeNetController::class, 'preAuthorizeRide'])->middleware(\App\Http\Middleware\ResolveApiUser::class);
Route::post('/payment/momo/pre-authorize', [RideController::class, 'initiateMomoPreAuth'])->middleware(\App\Http\Middleware\ResolveApiUser::class);
Route::post('/payment/momo/verify', [RideController::class, 'verifyMomoPreAuth'])->middleware(\App\Http\Middleware\ResolveApiUser::class);
Route::post('/authorizenet/charge', [\App\Http\Controllers\AuthorizeNetController::class, 'charge']);
Route::post('/authorizenet/authorize-hold', [\App\Http\Controllers\AuthorizeNetController::class, 'authorizeHold']);

// Active Chauffeur Switch (Supports both /api/driver/chauffeur-switch and /api/api/driver/chauffeur-switch for mobile app compatibility)
Route::post('/driver/chauffeur-switch', [DriverApiController::class, 'toggleChauffeurOnlineSwitch']);
Route::get('/driver/chauffeur-switch', [DriverApiController::class, 'getChauffeurSwitchStatus']);
Route::post('/api/driver/chauffeur-switch', [DriverApiController::class, 'toggleChauffeurOnlineSwitch']);
Route::get('/api/driver/chauffeur-switch', [DriverApiController::class, 'getChauffeurSwitchStatus']);

// Stripe Driver Verification & Multi-Payment Flow
Route::post('/payment/submit-verification', [StripeVerificationController::class, 'submitForVerification']);
Route::post('/payment/authorize-hold', [StripeVerificationController::class, 'authorizePaymentHold']);
Route::post('/payment/confirm-driver', [StripeVerificationController::class, 'confirmDriverAssignment']);
Route::post('/driver/verify-booking', [StripeVerificationController::class, 'driverRespond']);
Route::get('/payment/verification-status/{serviceType}/{serviceId}', [StripeVerificationController::class, 'getVerificationStatus']);
Route::post('/payment/retry-driver-search/{serviceType}/{serviceId}', [StripeVerificationController::class, 'retryDriverSearch']);
Route::get('/driver/pending-verifications', [StripeVerificationController::class, 'getPendingVerifications']);

// Public Banners, Categories & Products
Route::get('/banners', [BannerApiController::class, 'index']);
Route::get('/banners/{id}', [BannerApiController::class, 'show']);
Route::get('/categories', [CategoryApiController::class, 'index']);
Route::get('/categories/{id}', [CategoryApiController::class, 'show']);
Route::get('/products', [ProductApiController::class, 'index']);
Route::get('/products/{id}', [ProductApiController::class, 'show']);

// Public Rental Vehicles Listing, Details & Booking
Route::get('/rent/search', [\App\Http\Controllers\VehicleRentalController::class, 'searchApi']);
Route::get('/vehicles', [\App\Http\Controllers\VehicleRentalController::class, 'searchApi']);
Route::get('/rent/{vehicle}', [\App\Http\Controllers\VehicleRentalController::class, 'detailApi']);
Route::post('/rent/{vehicle}/book', [\App\Http\Controllers\VehicleRentalController::class, 'bookRentalApi']);
Route::post('/rent/book', [\App\Http\Controllers\VehicleRentalController::class, 'bookRentalApi']);

// Public driver listing & country info
Route::get('/drivers', [DriverApiController::class, 'drivers']);
Route::get('/drivers/{id}', [DriverApiController::class, 'driverDetail']);
Route::get('/countries', function (\Illuminate\Http\Request $request) {
    return response()->json([
        'status' => 'success',
        'data' => \App\Services\CountryService::getAll($request),
        'visitor_location' => \App\Services\CountryService::getVisitorLocationInfo($request),
        'is_unsupported_region' => \App\Services\CountryService::isUnsupportedRegion($request),
    ]);
});
Route::get('/country-pricing', function (Request $request) {
    $country = $request->query('country');
    $pricing = $country ? \App\Models\CountryPricing::forCountry($country) : \App\Services\CountryService::getCurrentPricing($request);
    return response()->json([
        'status' => 'success',
        'data' => $pricing,
    ]);
});
Route::post('/country/set', function (\Illuminate\Http\Request $request) {
    $country = $request->input('country') ?? $request->input('country_code');
    $code = \App\Services\CountryService::normalizeToCode($country) ?? 'USA';
    $isManual = $request->boolean('manual', true);
    \App\Services\CountryService::persistCountry($code, $isManual);

    $user = auth('sanctum')->user() ?? $request->user();
    if ($user) {
        $user->country = $code;
        $user->save();
        if ($user->driverProfile) {
            $user->driverProfile->country = $code;
            $user->driverProfile->save();
        }
    }

    $pricing = \App\Models\CountryPricing::forCountry($code);
    return response()->json([
        'status' => 'success',
        'country_code' => $code,
        'country_name' => $pricing->country_name,
        'currency_code' => $pricing->currency_code,
        'currency_symbol' => $pricing->currency_symbol,
        'pricing' => $pricing,
    ]);
});
Route::post('/drivers/calculate-price', [DriverApiController::class, 'calculatePrice']);
Route::post('/drivers/book', [DriverApiController::class, 'bookDriver']);
Route::post('/hire-driver/book', [DriverApiController::class, 'bookDriver']);

// In-App Trip Chat API Routes (Issue 3.7: Rider & Driver In-App Chat alongside WhatsApp)
Route::get('/chat/{type}/{id}', [\App\Http\Controllers\TripChatController::class, 'index']);
Route::post('/chat/{type}/{id}', [\App\Http\Controllers\TripChatController::class, 'store']);

// Public Package Delivery API Routes
Route::get('/delivery/categories', [\App\Http\Controllers\PackageDeliveryController::class, 'getCategories']);
Route::post('/delivery/calculate-price', [\App\Http\Controllers\PackageDeliveryController::class, 'calculatePrice']);
Route::post('/delivery/book', [\App\Http\Controllers\PackageDeliveryController::class, 'storeBooking']);
Route::get('/delivery/{id}/status', [\App\Http\Controllers\PackageDeliveryController::class, 'statusApi']);
Route::post('/delivery/{id}/cancel', [\App\Http\Controllers\PackageDeliveryController::class, 'cancelApi']);
Route::post('/delivery/{id}/verify-otp', [\App\Http\Controllers\PackageDeliveryController::class, 'verifyOtp']);
Route::post('/delivery/{id}/update-status', [\App\Http\Controllers\PackageDeliveryController::class, 'updateDeliveryStatus']);
Route::post('/delivery/prescriptions/upload', [\App\Http\Controllers\PackageDeliveryController::class, 'uploadPrescription']);
Route::delete('/delivery/prescriptions/{id}', [\App\Http\Controllers\PackageDeliveryController::class, 'deletePrescription']);
Route::get('/package-delivery/prescriptions/{id}/view', [\App\Http\Controllers\PackageDeliveryController::class, 'viewPrescription']);
Route::get('/package-delivery/prescriptions/{id}/download', [\App\Http\Controllers\PackageDeliveryController::class, 'downloadPrescription']);

Route::middleware(\App\Http\Middleware\ResolveApiUser::class)->group(function () {
    Route::get('/user', function (Request $request) {
        return $request->user();
    });
    
    // Auth & User Profile
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/user/profile', [AuthController::class, 'updateProfile']);
    Route::post('/user/avatar', [AuthController::class, 'uploadAvatar']);

    // Rides Lifecycle
    Route::get('/rides/active', [RideController::class, 'active']);
    Route::post('/rides/{id}/status', [RideController::class, 'updateStatus']);
    Route::post('/rides/{id}/verify-pin', [RideController::class, 'verifyPin']);
    Route::post('/driver/rides/{id}/verify-pin', [RideController::class, 'verifyPin']);
    Route::post('/rides/{id}/confirm-payment', [RideController::class, 'confirmPayment']);
    Route::post('/rides/{id}/cancel', [RideController::class, 'cancel']);
    Route::post('/rides/{id}/review', [RideController::class, 'submitReview']);
    Route::post('/ride/{id}/review', [RideController::class, 'submitReview']);

    // Proximity Chauffeur Backup Lifecycle
    Route::post('/rides/{id}/backup/toggle', [RideController::class, 'toggleBackupChauffeur']);
    Route::post('/rides/{id}/backup-chauffeur/toggle', [RideController::class, 'toggleBackupChauffeur']);
    Route::get('/rides/{id}/backup-drivers', [RideController::class, 'getNearbyBackupDrivers']);
    Route::post('/rides/{id}/backup-request', [RideController::class, 'sendBackupRequest']);
    Route::post('/rides/{id}/backup/confirm', [RideController::class, 'customerConfirmBackup']);
    Route::post('/rides/{id}/backup/decline', [RideController::class, 'customerDeclineBackup']);
    Route::post('/rides/{id}/backup/cancel', [RideController::class, 'cancelBackupAssignment']);
    Route::post('/driver/backup-ride/{assignmentId}/accept', [RideController::class, 'driverAcceptBackup']);
    Route::post('/driver/backup-ride/{assignmentId}/decline', [RideController::class, 'driverDeclineBackup']);

    Route::apiResource('rides', RideController::class);
    Route::apiResource('vehicles', VehicleController::class);

    // Customer Receipts & Downloads
    Route::get('/receipts', [\App\Http\Controllers\ReceiptController::class, 'apiIndex']);
    Route::get('/receipts/{id}', [\App\Http\Controllers\ReceiptController::class, 'apiShow']);
    Route::get('/receipts/{id}/download', [\App\Http\Controllers\ReceiptController::class, 'download']);
    Route::post('/receipts/{id}/resend', [\App\Http\Controllers\ReceiptController::class, 'resend']);


    // Universal FCM Token Registration (Riders, Drivers, Chauffeurs, Dispatchers)
    Route::post('/fcm-token', [DriverApiController::class, 'updateFcmToken']);

    // Support Tickets / Disputes & Claims (Rider & Driver Apps -> Admin Disputes & Claims)
    Route::get('/support/tickets', [\App\Http\Controllers\Api\SupportDisputeController::class, 'index']);
    Route::post('/support/tickets', [\App\Http\Controllers\Api\SupportDisputeController::class, 'store']);
    Route::get('/disputes', [\App\Http\Controllers\Api\SupportDisputeController::class, 'index']);
    Route::post('/disputes', [\App\Http\Controllers\Api\SupportDisputeController::class, 'store']);

    // Driver Dispatch & Operations
    Route::post('/driver/location', [DriverApiController::class, 'updateLocation']);
    Route::post('/driver/fcm-token', [DriverApiController::class, 'updateFcmToken']);
    Route::post('/driver/toggle-availability', [DriverApiController::class, 'toggleAvailability']);
    Route::get('/driver/requests', [DriverApiController::class, 'pendingRequests']);
    Route::post('/driver/respond', [DriverApiController::class, 'respondToAssignment']);
    Route::post('/driver/verify-booking', [StripeVerificationController::class, 'driverRespond']);
    Route::get('/driver/pending-verifications', [StripeVerificationController::class, 'getPendingVerifications']);
    Route::get('/driver/active-rides', [DriverApiController::class, 'activeRides']);
    Route::get('/driver/earnings', [DriverApiController::class, 'earnings']);
    Route::post('/driver/profile', [DriverApiController::class, 'updateProfile']);
    Route::post('/driver/photo', [DriverApiController::class, 'uploadPhoto']);
    Route::post('/driver/vehicle-certificates', [DriverApiController::class, 'uploadVehicleCertificates']);
    Route::post('/driver/verify-license', [DriverApiController::class, 'uploadDriverLicense']);
    Route::post('/driver/verify-id-card', [DriverApiController::class, 'uploadIdCard']);
    Route::post('/driver/submit-guarantor', [DriverApiController::class, 'submitGuarantor']);
    Route::post('/driver/toggle-chauffeur', [DriverApiController::class, 'toggleChauffeurRole']);
    Route::get('/driver/verification-status', [DriverApiController::class, 'getVerificationStatus']);
    Route::get('/driver/incentives', [\App\Http\Controllers\Api\IncentiveApiController::class, 'getIncentives']);
    Route::get('/driver/incentives/history', [\App\Http\Controllers\Api\IncentiveApiController::class, 'getHistory']);

    // Driver Bookings & Reviews
    Route::post('/drivers/book', [DriverApiController::class, 'bookDriver']);
    Route::post('/driver-bookings/{id}/review', [DriverApiController::class, 'submitReview']);

    // Notifications
    Route::get('/notifications', function (Request $request) {
        $user = $request->user();
        if (!$user) return response()->json(['success' => true, 'notifications' => [], 'unread_count' => 0]);

        $activeCountry = $request->input('country') ?: (\App\Services\CountryService::getCurrentCountryCode($request) ?: 'GHA');
        $fallbackCurrencyCode = \App\Models\CountryPricing::forCountry($activeCountry)->currency_code ?? 'GHS';

        $roleHeader = strtolower((string) $request->header('X-User-Role', ''));
        $userAgent = (string) $request->header('User-Agent', '');
        $isDriverRequest = $roleHeader === 'driver'
            || str_contains($userAgent, 'RideMyCarsDriver')
            || ($roleHeader === '' && !str_contains($userAgent, 'RideMyCars/') && $user->role === 'driver');
        $dp = $user->driverProfile;
        $driverOnline = (bool) ($dp && $dp->is_available);
        $chauffeurOnline = (bool) ($dp && $dp->active_chauffeur_online);

        // Strictly fetch notifications ONLY for the authenticated recipient user_id
        $rawNotifications = \App\Models\UserNotification::where('user_id', $user->id)
            ->orderBy('created_at', 'desc')
            ->take(30)
            ->get();

        if ($isDriverRequest) {
            // Driver App: exclude Rider-only notifications and Rider-initiated wallet alerts
            $rawNotifications = $rawNotifications->filter(function ($n) use ($driverOnline, $chauffeurOnline) {
                $t = strtolower((string) ($n->type ?? ''));
                $title = strtolower((string) ($n->title ?? ''));
                $link = (string) ($n->link ?? '');
                $dataArr = is_array($n->data) ? $n->data : [];
                $targetRole = strtolower((string) ($dataArr['target_role'] ?? ''));

                if ($t === 'admin_broadcast' || $t === 'announcement' || $t === 'support_update' || $t === 'vehicle_category_updated') {
                    return $targetRole === '' || $targetRole === 'all' || $targetRole === 'driver';
                }

                if ($targetRole === 'rider') {
                    return false;
                }

                // Allow ride_cancelled and delivery_cancelled when explicitly targeted at the driver!
                if (in_array($t, ['ride_cancelled', 'delivery_cancelled', 'cancelled'], true) && $targetRole === 'driver') {
                    return true;
                }

                if (in_array($t, [
                    'ride_requested',
                    'en_route',
                    'arrived',
                    'courier_accepted',
                    'delivery_cancelled',
                    'delivery_en_route',
                    'delivery_arrived_pickup',
                    'delivery_in_transit',
                    'delivery_completed',
                    'backup_searching',
                    'backup_driver_found',
                    'backup_confirmed',
                    'backup_unavailable',
                    'ride_cancelled',
                ], true)) {
                    return false;
                }

                if (str_starts_with($link, '/ride?resume=') || $link === '/my-rides' || str_starts_with($link, '/delivery/')) {
                    return false;
                }

                $isHire = in_array($t, ['driver_hiring_assigned', 'driver_booking'], true) || str_contains($title, 'chauffeur request') || str_contains($title, 'driver hire');
                $isRideOrDel = in_array($t, ['ride_assignment', 'new_ride_request', 'backup_ride_assigned', 'backup_ride_request', 'package_delivery_assigned', 'delivery_request'], true)
                    || str_contains($title, 'new ride request')
                    || str_contains($title, 'new parcel delivery');
                if ($isHire && !$chauffeurOnline) {
                    return false;
                }
                if ($isRideOrDel && !$driverOnline && !($dp && $dp->is_live)) {
                    return false;
                }
                return true;
            })->values();
        } else {
            // Rider App: exclude Driver-only notifications and Driver-initiated wallet alerts
            $rawNotifications = $rawNotifications->filter(function ($n) {
                $t = strtolower((string) ($n->type ?? ''));
                $title = strtolower((string) ($n->title ?? ''));
                $msg = trim((string) ($n->message ?? ''));
                $link = (string) ($n->link ?? '');
                $dataArr = is_array($n->data) ? $n->data : [];
                $targetRole = strtolower((string) ($dataArr['target_role'] ?? ''));

                if ($targetRole === 'driver') {
                    return false;
                }

                if (in_array($t, [
                    'courier_accepted_driver',
                    'delivery_cancelled_driver',
                    'package_delivery_assigned',
                    'delivery_request',
                    'ride_assignment',
                    'new_ride_request',
                    'driver_hiring_assigned',
                    'driver_booking',
                    'backup_ride_assigned',
                    'backup_ride_request',
                    'backup_waiting_confirmation',
                    'backup_customer_accepted',
                    'backup_customer_declined',
                    'commission_threshold_warning',
                    'commission_switch_locked',
                    'commission_switch_unlocked',
                    'rental_requested',
                ], true)) {
                    return false;
                }
                if (
                    str_starts_with($msg, 'You accepted ') ||
                    str_starts_with($msg, 'Completed Ride #') ||
                    str_starts_with($msg, 'Trip #') ||
                    str_contains($title, 'new ride request') ||
                    str_contains($title, 'new chauffeur request') ||
                    str_contains($title, 'new parcel delivery') ||
                    $link === '/driver/dashboard' ||
                    str_starts_with($link, '/owner/dashboard')
                ) {
                    return false;
                }
                return true;
            })->values();
        }

        $notifications = $rawNotifications->map(function ($n) use ($fallbackCurrencyCode) {
            $dataArr = is_array($n->data) ? $n->data : [];
            return [
                'id' => $n->id,
                'user_id' => $n->user_id,
                'type' => $n->type,
                'title' => $n->title,
                'message' => \App\Services\NotificationService::formatNotificationMessage($n, $fallbackCurrencyCode),
                'ride_id' => $n->ride_id ?? ($dataArr['ride_id'] ?? null),
                'link' => $n->link,
                'data' => $n->data,
                'is_read' => (bool)$n->is_read,
                'time_ago' => $n->created_at->diffForHumans(),
                'created_at' => $n->created_at->toIso8601String(),
            ];
        })->values();

        $unreadCount = $rawNotifications->where('is_read', false)->count();

        return response()->json([
            'success' => true,
            'notifications' => $notifications,
            'unread_count' => $unreadCount,
        ]);
    });

    Route::post('/notifications/mark-read', function (Request $request) {
        $user = $request->user();
        if (!$user) return response()->json(['success' => false], 401);

        $id = $request->input('id');
        if ($id) {
            \App\Models\UserNotification::where('user_id', $user->id)->where('id', $id)->update(['is_read' => true]);
        } else {
            \App\Models\UserNotification::where('user_id', $user->id)->update(['is_read' => true]);
        }
        return response()->json(['success' => true]);
    });

    Route::post('/notifications/clear', function (Request $request) {
        $user = $request->user();
        if (!$user) return response()->json(['success' => false], 401);

        \App\Models\UserNotification::where('user_id', $user->id)->delete();
        return response()->json(['success' => true]);
    });

    Route::delete('/notifications/{id}', function (Request $request, $id) {
        $user = $request->user();
        if (!$user) return response()->json(['success' => false], 401);

        \App\Models\UserNotification::where('user_id', $user->id)->where('id', $id)->delete();
        return response()->json(['success' => true]);
    });

    Route::post('/notifications/test', function (Request $request) {
        $user = $request->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        $title = $request->input('title', 'RideMyCars Push Alert');
        $message = $request->input('message', 'Realtime system notification received on your device! Push notifications are working.');
        $notif = \App\Services\NotificationService::send(
            $user->id,
            'test_alert',
            $title,
            $message,
            null,
            $user->role === 'driver' ? '/driver/dashboard' : '/my-rides',
            ['status' => 'test', 'icon' => 'bell', 'color' => 'indigo']
        );
        return response()->json(['success' => true, 'notification' => $notif]);
    });

    // Banners & Categories Management
    Route::post('/banners', [BannerApiController::class, 'store']);
    Route::put('/banners/{id}', [BannerApiController::class, 'update']);
    Route::delete('/banners/{id}', [BannerApiController::class, 'destroy']);
    Route::post('/categories', [CategoryApiController::class, 'store']);
    Route::put('/categories/{id}', [CategoryApiController::class, 'update']);
    Route::delete('/categories/{id}', [CategoryApiController::class, 'destroy']);
    Route::post('/products', [ProductApiController::class, 'store']);
    Route::put('/products/{id}', [ProductApiController::class, 'update']);
    Route::delete('/products/{id}', [ProductApiController::class, 'destroy']);

    // Activity Logs
    Route::get('/activity-logs', [DriverApiController::class, 'activityLogs']);

    // Wallet & Withdrawals Module (Customer, Driver & Owner)
    Route::get('/wallet/balance', [WalletApiController::class, 'getBalance']);
    Route::post('/wallet/topup', [WalletApiController::class, 'topupWallet']);
    Route::post('/wallet/withdraw', [WalletApiController::class, 'submitWithdrawal']);
    Route::get('/wallet/withdrawals', [WalletApiController::class, 'getWithdrawalHistory']);
    Route::get('/wallet/withdrawals/{id}', [WalletApiController::class, 'getWithdrawalDetail']);
    Route::get('/wallet/payout-methods', [WalletApiController::class, 'getPayoutMethods']);
    Route::post('/wallet/payout-methods', [WalletApiController::class, 'savePayoutMethod']);
    Route::post('/wallet/payout-methods/{id}/default', [WalletApiController::class, 'setDefaultPayoutMethod']);
    Route::delete('/wallet/payout-methods/{id}', [WalletApiController::class, 'deletePayoutMethod']);
    Route::get('/wallet/transactions', [WalletApiController::class, 'getTransactions']);

    // Admin Wallet Withdrawal Management
    Route::get('/admin/withdrawals', [WalletApiController::class, 'adminListWithdrawals']);
    Route::post('/admin/withdrawals/{id}/approve', [WalletApiController::class, 'adminApprove']);
    Route::post('/admin/withdrawals/{id}/reject', [WalletApiController::class, 'adminReject']);
    Route::get('/admin/withdrawal-settings', [WalletApiController::class, 'adminGetSettings']);
    Route::post('/admin/withdrawal-settings', [WalletApiController::class, 'adminUpdateSettings']);

    // Emergency SOS & Trusted Contacts Module (Rider & Driver)
    Route::get('/emergency-contacts', [\App\Http\Controllers\Api\SosApiController::class, 'index']);
    Route::post('/emergency-contacts', [\App\Http\Controllers\Api\SosApiController::class, 'store']);
    Route::put('/emergency-contacts/{id}', [\App\Http\Controllers\Api\SosApiController::class, 'update']);
    Route::delete('/emergency-contacts/{id}', [\App\Http\Controllers\Api\SosApiController::class, 'destroy']);
    Route::post('/sos/trigger', [\App\Http\Controllers\Api\SosApiController::class, 'trigger']);
});

