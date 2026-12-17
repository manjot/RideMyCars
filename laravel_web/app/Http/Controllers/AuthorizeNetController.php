<?php

namespace App\Http\Controllers;

use App\Models\DriverBooking;
use App\Models\PackageDelivery;
use App\Models\PaymentTransaction;
use App\Models\Ride;
use App\Services\ActivityLogService;
use App\Services\AuthorizeNetService;
use App\Services\CountryService;
use App\Services\NotificationService;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AuthorizeNetController extends Controller
{
    /**
     * Get active payment gateways with their client keys and branding.
     */
    public function getActiveGateways(): JsonResponse
    {
        $gateways = SettingService::getActivePaymentGateways();
        $activeMap = [];
        foreach (['authorizenet', 'stripe', 'momo', 'cash'] as $gw) {
            $activeMap[$gw] = isset($gateways[$gw]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $gateways,
            'active_gateways' => $activeMap,
            'authorizenet' => $gateways['authorizenet'] ?? null,
            'stripe' => $gateways['stripe'] ?? null,
            'momo' => $gateways['momo'] ?? null,
            'cash' => $gateways['cash'] ?? null,
        ]);
    }

    /**
     * Charge via Authorize.Net (for driver hiring, vehicle rental, or completed services).
     */
    public function charge(Request $request): JsonResponse
    {
        $request->validate([
            'service_type' => 'required|string|in:ride,rental,driver_booking,hire-driver,package_delivery,delivery',
            'service_id' => 'required|integer',
            'card_number' => 'nullable|string',
            'expiration_date' => 'nullable|string',
            'card_code' => 'nullable|string',
            'card_holder' => 'nullable|string',
            'opaque_data_value' => 'nullable|string',
            'opaque_data_descriptor' => 'nullable|string',
        ]);

        if (!SettingService::isAuthorizeNetEnabled()) {
            return response()->json([
                'success' => false,
                'message' => 'Authorize.Net is currently disabled in system settings. Please choose another payment method.',
            ], 400);
        }

        $serviceType = $request->input('service_type');
        $serviceId = (int) $request->input('service_id');
        $booking = $this->getBookingModel($serviceType, $serviceId);

        if (!$booking) {
            return response()->json(['success' => false, 'message' => 'Booking record not found.'], 404);
        }

        $amount = (float) ($booking->total_price ?? $booking->fare ?? $booking->total_amount ?? 0.00);
        $currency = $booking->currency ?: 'USD';
        $userId = $booking->client_id ?? $booking->customer_id ?? $booking->rider_id ?? Auth::id() ?? 1;
        $bookingCode = $booking->booking_code ?? $booking->delivery_code ?? ("BK-{$serviceId}");

        $refId = 'ANET-' . strtoupper(Str::random(10));

        $paymentParams = [
            'amount' => $amount,
            'currency' => $currency,
            'ref_id' => $refId,
            'order_id' => $bookingCode,
            'description' => "RideMyCars " . ucfirst(str_replace('_', ' ', $serviceType)) . " #{$bookingCode}",
            'customer_id' => $userId,
            'customer_email' => $booking->customer_email ?? $booking->client_email ?? $booking->passenger_email ?? 'customer@ridemycars.com',
            'customer_name' => $booking->customer_name ?? $booking->client_name ?? $booking->passenger_name ?? 'Valued Customer',
            'card_number' => $request->input('card_number'),
            'expiration_date' => $request->input('expiration_date'),
            'card_code' => $request->input('card_code'),
            'card_holder' => $request->input('card_holder'),
            'opaque_data_value' => $request->input('opaque_data_value'),
            'opaque_data_descriptor' => $request->input('opaque_data_descriptor'),
        ];

        $result = AuthorizeNetService::createPayment($paymentParams);

        if (!$result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Payment authorization failed.',
                'error_code' => $result['error_code'] ?? 'AUTH_FAILED',
            ], 422);
        }

        // Create transaction record
        $transData = [
            'transaction_ref' => $refId,
            'user_id' => $userId,
            'country' => $booking->country ?? 'USA',
            'currency' => $currency,
            'amount' => $amount,
            'gross_amount' => $amount,
            'payment_method' => 'authorizenet',
            'provider' => 'AuthorizeNet',
            'status' => 'paid',
            'paid_at' => now(),
            'service_vertical' => in_array($serviceType, ['package_delivery', 'delivery']) ? 'package_delivery' : ($serviceType === 'ride' ? 'RIDE_HAILING' : 'driver_hiring'),
            'gateway_response' => $result,
        ];

        if (in_array($serviceType, ['package_delivery', 'delivery'])) {
            $transData['package_delivery_id'] = $booking->id;
        } elseif ($serviceType === 'ride') {
            $transData['ride_id'] = $booking->id;
        } else {
            $transData['driver_booking_id'] = $booking->id;
        }

        $transaction = PaymentTransaction::create($transData);

        $booking->update([
            'payment_status' => 'paid',
            'payment_method' => 'authorizenet',
        ]);

        if ($serviceType === 'ride' && $booking instanceof Ride && $booking->status === 'pending' && is_null($booking->driver_id)) {
            try {
                \App\Services\NotificationService::notifyRideRequested($booking);
                \App\Services\RideAssignmentService::assignNextDriver($booking);
            } catch (\Throwable $e) {}
        }

        ActivityLogService::log(
            'payment_successful',
            "Authorize.Net payment of {$currency} {$amount} succeeded (TransID: {$result['transaction_id']}) for booking #{$bookingCode}",
            $userId,
            [
                'booking_id' => $booking->id,
                'transaction_id' => $result['transaction_id'],
                'auth_code' => $result['auth_code'],
                'amount' => $amount,
                'payment_method' => 'authorizenet',
            ]
        );

        return response()->json([
            'success' => true,
            'status' => 'paid',
            'payment_method' => 'authorizenet',
            'transaction_id' => $result['transaction_id'],
            'auth_code' => $result['auth_code'],
            'transaction_ref' => $refId,
            'message' => 'Payment approved successfully via Authorize.Net.',
        ]);
    }

    /**
     * Authorize Hold via Authorize.Net (authOnlyTransaction for ride hailing pre-authorization).
     */
    public function authorizeHold(Request $request): JsonResponse
    {
        $request->validate([
            'service_type' => 'required|string|in:ride,rental,driver_booking,hire-driver,package_delivery,delivery',
            'service_id' => 'required|integer',
            'card_number' => 'nullable|string',
            'expiration_date' => 'nullable|string',
            'card_code' => 'nullable|string',
            'card_holder' => 'nullable|string',
            'opaque_data_value' => 'nullable|string',
            'opaque_data_descriptor' => 'nullable|string',
        ]);

        if (!SettingService::isAuthorizeNetEnabled()) {
            return response()->json([
                'success' => false,
                'message' => 'Authorize.Net is currently disabled in system settings.',
            ], 400);
        }

        $serviceType = $request->input('service_type');
        $serviceId = (int) $request->input('service_id');
        $booking = $this->getBookingModel($serviceType, $serviceId);

        if (!$booking) {
            return response()->json(['success' => false, 'message' => 'Booking record not found.'], 404);
        }

        $amount = (float) ($booking->total_price ?? $booking->fare ?? $booking->total_amount ?? 0.00);
        $rawCountry = strtoupper((string) ($booking->driver_country ?? $booking->country ?? ''));
        $sourceCurrency = strtoupper((string) ($booking->currency ?: ($rawCountry === 'GHA' ? 'GHS' : ($rawCountry === 'IND' ? 'INR' : 'USD'))));
        $currency = 'USD';
        $usdAmount = $sourceCurrency === 'USD'
            ? round($amount, 2)
            : max(0.50, \App\Services\CurrencyExchangeService::convertExact($amount, $sourceCurrency, 'USD', 2));
        $userId = $booking->client_id ?? $booking->customer_id ?? $booking->rider_id ?? Auth::id() ?? 1;
        $bookingCode = $booking->booking_code ?? $booking->delivery_code ?? ("BK-{$serviceId}");

        $refId = 'ANET-HOLD-' . strtoupper(Str::random(10));

        $paymentParams = [
            'amount' => $usdAmount,
            'currency' => $currency,
            'ref_id' => $refId,
            'order_id' => $bookingCode,
            'description' => "RideMyCars Pre-auth Hold for #{$bookingCode}",
            'customer_id' => $userId,
            'customer_email' => $booking->customer_email ?? $booking->client_email ?? $booking->passenger_email ?? 'customer@ridemycars.com',
            'customer_name' => $booking->customer_name ?? $booking->client_name ?? $booking->passenger_name ?? 'Valued Customer',
            'card_number' => $request->input('card_number'),
            'expiration_date' => $request->input('expiration_date'),
            'card_code' => $request->input('card_code'),
            'card_holder' => $request->input('card_holder'),
            'opaque_data_value' => $request->input('opaque_data_value'),
            'opaque_data_descriptor' => $request->input('opaque_data_descriptor'),
        ];

        $result = AuthorizeNetService::authorizeHold($paymentParams);

        if (!$result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Authorize.Net hold declined.',
                'error_code' => $result['error_code'] ?? 'HOLD_FAILED',
            ], 422);
        }

        $waitingMinutes = in_array($serviceType, ['package_delivery', 'delivery'], true)
            ? SettingService::deliveryWaitingTimeMinutes()
            : SettingService::rideWaitingTimeMinutes();
        $freshExpiresAt = now()->addMinutes($waitingMinutes);

        // Create transaction record in authorized_hold status
        $transData = [
            'transaction_ref' => $refId,
            'user_id' => $userId,
            'country' => $booking->country ?? 'USA',
            'currency' => $currency,
            'amount' => $amount,
            'gross_amount' => $amount,
            'payment_method' => 'authorizenet',
            'provider' => 'AuthorizeNet',
            'status' => 'authorized_hold',
            'service_vertical' => in_array($serviceType, ['package_delivery', 'delivery']) ? 'package_delivery' : ($serviceType === 'ride' ? 'RIDE_HAILING' : 'driver_hiring'),
            'gateway_response' => $result,
        ];

        if (in_array($serviceType, ['package_delivery', 'delivery'])) {
            $transData['package_delivery_id'] = $booking->id;
        } elseif ($serviceType === 'ride') {
            $transData['ride_id'] = $booking->id;
        } else {
            $transData['driver_booking_id'] = $booking->id;
        }

        $transaction = PaymentTransaction::create($transData);

        $booking->update([
            'payment_status' => 'authorized_hold',
            'payment_method' => 'authorizenet',
            'expires_at' => $freshExpiresAt,
        ]);

        if ($serviceType === 'ride' && $booking instanceof Ride && $booking->status === 'pending' && is_null($booking->driver_id)) {
            try {
                \App\Services\NotificationService::notifyRideRequested($booking);
                \App\Services\RideAssignmentService::assignNextDriver($booking);
            } catch (\Throwable $e) {}
        }

        ActivityLogService::log(
            'payment_hold_authorized',
            "Authorize.Net pre-auth hold of {$currency} {$amount} placed (TransID: {$result['transaction_id']}) for booking #{$bookingCode}",
            $userId,
            [
                'booking_id' => $booking->id,
                'transaction_id' => $result['transaction_id'],
                'auth_code' => $result['auth_code'],
                'amount' => $amount,
                'payment_method' => 'authorizenet',
            ]
        );

        return response()->json([
            'success' => true,
            'payment_status' => 'authorized_hold',
            'payment_method' => 'authorizenet',
            'transaction_id' => $result['transaction_id'],
            'auth_code' => $result['auth_code'],
            'transaction_ref' => $refId,
            'is_payment_confirmed' => true,
            'remaining_seconds' => $waitingMinutes * 60,
            'waiting_time_minutes' => $waitingMinutes,
            'expires_at' => $freshExpiresAt->toIso8601String(),
            'message' => 'Authorize.Net payment pre-authorization hold secured.',
        ]);
    }

    /**
     * Pre-authorize a card payment BEFORE creating/issuing a ride request.
     * Guarantees no ride request is created or dispatched if card payment fails or is cancelled.
     */
    public function preAuthorizeRide(Request $request): JsonResponse
    {
        $request->validate([
            'amount' => 'required|numeric|min:0.5',
            'currency' => 'nullable|string|max:10',
            'country' => 'nullable|string|max:10',
            'card_number' => 'required_without:opaque_data_value|nullable|string|min:12|max:24',
            'expiration_date' => 'required_without:opaque_data_value|nullable|string|min:4|max:10',
            'card_code' => 'required_without:opaque_data_value|nullable|string|min:3|max:4',
            'card_holder' => 'nullable|string|max:120',
            'billing_zip' => 'nullable|string|max:20',
            'opaque_data_value' => 'nullable|string',
            'opaque_data_descriptor' => 'nullable|string',
        ]);

        if (!SettingService::isAuthorizeNetEnabled()) {
            return response()->json([
                'success' => false,
                'message' => 'Card payments via Authorize.Net are currently disabled.',
            ], 400);
        }

        $user = $request->user() ?? Auth::user();
        $userId = $user?->id ?? 1;
        $rawAmount = (float) $request->input('amount');
        $country = strtoupper((string) ($request->input('country') ?: 'GHA'));
        $sourceCurrency = \App\Services\CurrencyExchangeService::normalizeCurrencyCode(
            $request->input('currency') ?: ($country === 'GHA' ? 'GHS' : ($country === 'IND' ? 'INR' : 'USD'))
        );
        $usdAmount = $sourceCurrency === 'USD'
            ? round($rawAmount, 2)
            : max(0.50, \App\Services\CurrencyExchangeService::convertExact($rawAmount, $sourceCurrency, 'USD', 2));

        $refId = 'ANET-PRE-' . strtoupper(Str::random(10));
        $cardDigits = preg_replace('/\D+/', '', (string) $request->input('card_number', ''));
        $cardLast4 = strlen($cardDigits) >= 4 ? substr($cardDigits, -4) : null;

        $paymentParams = [
            'amount' => $usdAmount,
            'currency' => 'USD',
            'ref_id' => $refId,
            'order_id' => $refId,
            'description' => "RideMyCars Pre-Ride Card Hold ({$sourceCurrency} {$rawAmount})",
            'customer_id' => $userId,
            'customer_email' => $user?->email ?? 'customer@ridemycars.com',
            'customer_name' => $request->input('card_holder') ?: ($user?->name ?? 'Valued Customer'),
            'card_number' => $cardDigits,
            'expiration_date' => $request->input('expiration_date'),
            'card_code' => $request->input('card_code'),
            'card_holder' => $request->input('card_holder'),
            'billing_zip' => $request->input('billing_zip'),
            'opaque_data_value' => $request->input('opaque_data_value'),
            'opaque_data_descriptor' => $request->input('opaque_data_descriptor'),
        ];

        $result = AuthorizeNetService::authorizeHold($paymentParams);

        if (empty($result['success'])) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Card authorization was declined. Please check your card details.',
                'error_code' => $result['error_code'] ?? 'CARD_DECLINED',
            ], 422);
        }

        PaymentTransaction::create([
            'transaction_ref' => $refId,
            'user_id' => $userId,
            'country' => $country,
            'currency' => $sourceCurrency,
            'amount' => $rawAmount,
            'gross_amount' => $rawAmount,
            'payment_method' => 'authorizenet',
            'provider' => 'AuthorizeNet',
            'status' => 'authorized_hold',
            'service_vertical' => 'RIDE_HAILING',
            'gateway_response' => array_merge($result, [
                'charged_usd' => $usdAmount,
                'card_last4' => $cardLast4,
            ]),
        ]);

        return response()->json([
            'success' => true,
            'payment_status' => 'authorized_hold',
            'payment_method' => 'authorizenet',
            'transaction_ref' => $refId,
            'transaction_id' => $result['transaction_id'] ?? $refId,
            'auth_code' => $result['auth_code'] ?? null,
            'card_last4' => $cardLast4,
            'charged_usd' => $usdAmount,
            'message' => 'Card authorized successfully. Issuing your ride request...',
        ]);
    }

    /**
     * Resolve booking model.
     */
    protected function getBookingModel(string $serviceType, int $serviceId)
    {
        return match ($serviceType) {
            'ride', 'rental' => Ride::find($serviceId),
            'driver_booking', 'hire-driver' => DriverBooking::find($serviceId),
            'package_delivery', 'delivery' => PackageDelivery::find($serviceId),
            default => null,
        };
    }
}
