<?php

namespace App\Services;

use App\Models\DriverBooking;
use App\Models\DriverCashCommission;
use App\Models\DriverProfile;
use App\Models\PackageDelivery;
use App\Models\PaymentTransaction;
use App\Models\Ride;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Single source of truth for platform commission metrics & history across
 * both the Admin Dashboard widget and the Commissions Report tab.
 *
 * Guarantees:
 * - Identical Daily, Weekly, Monthly, Yearly & All-Time totals everywhere.
 * - Exact floating-point GHS summation before converting totals to USD (no per-row rounding distortion).
 * - Proper Ghanaian local time (Africa/Accra, GMT/UTC+0) for period boundaries and timestamps.
 */
class CommissionReportService
{
    public const GHANA_TIMEZONE = 'Africa/Accra';

    public static function nowGhana(): Carbon
    {
        return Carbon::now(self::GHANA_TIMEZONE);
    }

    public static function formatGhanaDateTime($dateTime, string $format = 'M d, Y H:i'): string
    {
        if (empty($dateTime)) {
            return 'N/A';
        }

        try {
            $carbon = $dateTime instanceof Carbon ? $dateTime->copy() : Carbon::parse($dateTime);
            return $carbon->timezone(self::GHANA_TIMEZONE)->format($format);
        } catch (\Throwable $e) {
            return 'N/A';
        }
    }

    /**
     * Normalize record currency, correcting legacy default '₹' saved on Ghana records.
     */
    public static function resolveCurrency(?string $currency, ?string $country = null): string
    {
        $raw = trim((string) $currency);
        $countryUpper = strtoupper(trim((string) $country));

        // Legacy migration defaulted driver_cash_commissions.currency to '₹' even for Ghana trips.
        if (($raw === '' || $raw === '₹') && ($countryUpper === '' || in_array($countryUpper, ['GHA', 'GH', 'GHANA'], true))) {
            return 'GHS';
        }

        return CurrencyExchangeService::normalizeCurrencyCode($raw ?: 'GHS');
    }

    /**
     * Convert a single amount from its record currency to exact GHS (2 decimals).
     */
    public static function toExactGhs(float $amount, ?string $currency = 'GHS', ?string $country = null): float
    {
        if ($amount == 0.0) {
            return 0.0;
        }
        $code = static::resolveCurrency($currency, $country);
        if ($code === 'GHS') {
            return round($amount, 2);
        }
        return CurrencyExchangeService::convertExact($amount, $code, 'GHS', 2);
    }

    /**
     * Convert an exact GHS amount to exact USD (2 decimals) using live FX rate.
     */
    public static function ghsToExactUsd(float $ghsAmount): float
    {
        if ($ghsAmount == 0.0) {
            return 0.0;
        }
        return CurrencyExchangeService::convertExact($ghsAmount, 'GHS', 'USD', 2);
    }

    /**
     * Return live 1 USD -> GHS exchange rate for display.
     */
    public static function getGhsPerUsdRate(): float
    {
        return round(CurrencyExchangeService::getExchangeRate('GHS'), 2);
    }

    /**
     * Format a GHS value cleanly (0 decimals if whole, 2 decimals otherwise).
     */
    public static function formatGhs(float $amount): string
    {
        $rounded = round($amount, 2);
        $decimals = (abs($rounded - round($rounded)) < 0.005) ? 0 : 2;
        return 'GH₵ ' . number_format($rounded, $decimals);
    }

    /**
     * Format a USD value accurately with 2 decimal places so small amounts are never distorted.
     */
    public static function formatUsd(float $amount): string
    {
        return '$' . number_format(round($amount, 2), 2);
    }

    /**
     * Compute platform commission metrics for a given Ghana-local date range.
     * Sums exact GHS across all 5 sources first, then converts aggregated GHS totals to USD.
     */
    public static function calculateMetricsForRange(Carbon $startGhana, Carbon $endGhana): array
    {
        // Convert Ghana boundaries to app/DB timezone for SQL comparisons
        $appTz = config('app.timezone', self::GHANA_TIMEZONE);
        $start = $startGhana->copy()->timezone($appTz);
        $end = $endGhana->copy()->timezone($appTz);

        $cashCommissionGhs = 0.0;
        $cashGrossGhs = 0.0;
        $cashTripsCount = 0;

        $onlineCommissionGhs = 0.0;
        $onlineGrossGhs = 0.0;
        $onlineTripsCount = 0;

        $countedRideIds = [];
        $countedBookingIds = [];
        $countedDeliveryIds = [];

        $rideRatePercent = (float) (Setting::where('key', 'ride_hailing.platform_commission')->value('value') ?? 10.0);
        if ($rideRatePercent <= 0) {
            $rideRatePercent = 10.0;
        }
        $rideRateFraction = $rideRatePercent / 100.0;

        $rentalRatePercent = (float) (Setting::where('key', 'vehicle_rental.platform_commission')->value('value') ?? $rideRatePercent);
        $rentalRateFraction = ($rentalRatePercent > 0 ? $rentalRatePercent : $rideRatePercent) / 100.0;

        $deliveryRatePercent = (float) (Setting::where('key', 'package_delivery.platform_commission')->value('value') ?? 15.0);
        $deliveryRateFraction = ($deliveryRatePercent > 0 ? $deliveryRatePercent : $rideRatePercent) / 100.0;

        // 1. Cash trip auto-deductions from driver_cash_commissions
        try {
            if (Schema::hasTable('driver_cash_commissions')) {
                $cashRows = DriverCashCommission::with('driver:id,country')
                    ->whereBetween('created_at', [$start, $end])
                    ->get();

                foreach ($cashRows as $row) {
                    $driverCountry = $row->driver?->country;
                    $grossRaw = (float) ($row->gross_fare ?: ($row->cash_amount_collected ?? 0));
                    $commRaw = $grossRaw > 0
                        ? round($grossRaw * $rideRateFraction, 2)
                        : (float) ($row->commission_amount ?? 0);

                    $cashCommissionGhs += static::toExactGhs($commRaw, $row->currency, $driverCountry);
                    $cashGrossGhs += static::toExactGhs($grossRaw, $row->currency, $driverCountry);
                    $cashTripsCount++;

                    $tripType = strtolower((string) ($row->service_type ?: ($row->trip_type ?? 'ride')));
                    $refTripId = $row->booking_id ?: ($row->trip_id ?? null);
                    if ($refTripId) {
                        if (str_contains($tripType, 'booking') || str_contains($tripType, 'chauffeur')) {
                            $countedBookingIds[$refTripId] = true;
                        } elseif (str_contains($tripType, 'delivery')) {
                            $countedDeliveryIds[$refTripId] = true;
                        } else {
                            $countedRideIds[$refTripId] = true;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // Continue safely
        }

        // 2. Online payment platform commissions from payment_transactions
        try {
            if (Schema::hasTable('payment_transactions')) {
                $onlineRows = PaymentTransaction::with('user:id,country')
                    ->whereBetween('created_at', [$start, $end])
                    ->whereIn('status', ['succeeded', 'completed', 'paid'])
                    ->get();

                foreach ($onlineRows as $row) {
                    $userCountry = $row->user?->country;
                    $grossVal = (float) ($row->gross_amount ?: ($row->amount ?? 0));
                    $feeVal = $grossVal > 0
                        ? round($grossVal * $rideRateFraction, 2)
                        : (float) ($row->platform_fee ?? 0);

                    $onlineCommissionGhs += static::toExactGhs($feeVal, $row->currency, $userCountry);
                    $onlineGrossGhs += static::toExactGhs($grossVal, $row->currency, $userCountry);
                    $onlineTripsCount++;

                    if (!empty($row->ride_id)) {
                        $countedRideIds[$row->ride_id] = true;
                    }
                    if (!empty($row->driver_booking_id)) {
                        $countedBookingIds[$row->driver_booking_id] = true;
                    }
                    if (!empty($row->package_delivery_id)) {
                        $countedDeliveryIds[$row->package_delivery_id] = true;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Continue safely
        }

        // 3. Completed Rides not already counted above
        try {
            if (Schema::hasTable('rides')) {
                $completedRides = Ride::where('status', 'completed')
                    ->where(function ($q) use ($start, $end) {
                        $q->whereBetween('completed_at', [$start, $end])
                          ->orWhere(function ($q2) use ($start, $end) {
                              $q2->whereNull('completed_at')->whereBetween('updated_at', [$start, $end]);
                          });
                    })
                    ->get();

                foreach ($completedRides as $ride) {
                    if (isset($countedRideIds[$ride->id])) {
                        continue;
                    }
                    $countedRideIds[$ride->id] = true;

                    $fare = (float) ($ride->fare ?? 0);
                    if ($fare <= 0) {
                        continue;
                    }
                    $country = $ride->driver_country ?? $ride->country ?? 'GHA';
                    $comm = round($fare * $rideRateFraction, 2);
                    $commGhs = static::toExactGhs($comm, $ride->currency ?? 'GHS', $country);
                    $grossGhs = static::toExactGhs($fare, $ride->currency ?? 'GHS', $country);

                    $pm = strtolower((string) ($ride->payment_method ?? 'cash'));
                    if ($pm === 'cash') {
                        $cashCommissionGhs += $commGhs;
                        $cashGrossGhs += $grossGhs;
                        $cashTripsCount++;
                    } else {
                        $onlineCommissionGhs += $commGhs;
                        $onlineGrossGhs += $grossGhs;
                        $onlineTripsCount++;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Continue safely
        }

        // 4. Completed Driver Bookings not already counted above
        try {
            if (Schema::hasTable('driver_bookings')) {
                $completedBookings = DriverBooking::where('booking_status', 'completed')
                    ->whereBetween('updated_at', [$start, $end])
                    ->get();

                foreach ($completedBookings as $booking) {
                    if (isset($countedBookingIds[$booking->id])) {
                        continue;
                    }
                    $countedBookingIds[$booking->id] = true;

                    $price = (float) ($booking->total_price ?? $booking->total_amount ?? 0);
                    if ($price <= 0) {
                        continue;
                    }
                    $comm = round($price * $rentalRateFraction, 2);
                    $commGhs = static::toExactGhs($comm, $booking->currency ?? 'GHS');
                    $grossGhs = static::toExactGhs($price, $booking->currency ?? 'GHS');

                    $pm = strtolower((string) ($booking->payment_method ?? 'online'));
                    if ($pm === 'cash') {
                        $cashCommissionGhs += $commGhs;
                        $cashGrossGhs += $grossGhs;
                        $cashTripsCount++;
                    } else {
                        $onlineCommissionGhs += $commGhs;
                        $onlineGrossGhs += $grossGhs;
                        $onlineTripsCount++;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Continue safely
        }

        // 5. Delivered/Completed Package Deliveries (uses delivery_status column!)
        try {
            if (Schema::hasTable('package_deliveries')) {
                $statusCol = Schema::hasColumn('package_deliveries', 'delivery_status') ? 'delivery_status' : 'status';
                $completedDeliveries = PackageDelivery::whereIn($statusCol, ['delivered', 'completed'])
                    ->where(function ($q) use ($start, $end) {
                        $q->whereBetween('delivered_at', [$start, $end])
                          ->orWhere(function ($q2) use ($start, $end) {
                              $q2->whereNull('delivered_at')->whereBetween('updated_at', [$start, $end]);
                          });
                    })
                    ->get();

                foreach ($completedDeliveries as $delivery) {
                    if (isset($countedDeliveryIds[$delivery->id])) {
                        continue;
                    }
                    $countedDeliveryIds[$delivery->id] = true;

                    $price = (float) ($delivery->total_price ?? $delivery->price ?? $delivery->estimated_fare ?? 0);
                    if ($price <= 0) {
                        continue;
                    }
                    $comm = (float) ($delivery->service_fee > 0 ? $delivery->service_fee : round($price * $deliveryRateFraction, 2));
                    $commGhs = static::toExactGhs($comm, $delivery->currency ?? 'GHS');
                    $grossGhs = static::toExactGhs($price, $delivery->currency ?? 'GHS');

                    $pm = strtolower((string) ($delivery->payment_method ?? 'cash'));
                    if ($pm === 'cash') {
                        $cashCommissionGhs += $commGhs;
                        $cashGrossGhs += $grossGhs;
                        $cashTripsCount++;
                    } else {
                        $onlineCommissionGhs += $commGhs;
                        $onlineGrossGhs += $grossGhs;
                        $onlineTripsCount++;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Continue safely
        }

        // Aggregate exact GHS first, then convert totals to exact USD (no per-row rounding distortion!)
        $cashCommissionGhs = round($cashCommissionGhs, 2);
        $onlineCommissionGhs = round($onlineCommissionGhs, 2);
        $totalCommissionGhs = round($cashCommissionGhs + $onlineCommissionGhs, 2);

        $cashGrossGhs = round($cashGrossGhs, 2);
        $onlineGrossGhs = round($onlineGrossGhs, 2);
        $totalGrossGhs = round($cashGrossGhs + $onlineGrossGhs, 2);

        $totalCommissionUsd = static::ghsToExactUsd($totalCommissionGhs);
        $cashCommissionUsd = static::ghsToExactUsd($cashCommissionGhs);
        $onlineCommissionUsd = static::ghsToExactUsd($onlineCommissionGhs);
        $totalGrossUsd = static::ghsToExactUsd($totalGrossGhs);

        $totalTrips = $cashTripsCount + $onlineTripsCount;

        return [
            'total_commission' => $totalCommissionGhs,
            'total_commission_ghs' => $totalCommissionGhs,
            'total_commission_usd' => $totalCommissionUsd,
            'cash_commission' => $cashCommissionGhs,
            'cash_commission_ghs' => $cashCommissionGhs,
            'cash_commission_usd' => $cashCommissionUsd,
            'online_commission' => $onlineCommissionGhs,
            'online_commission_ghs' => $onlineCommissionGhs,
            'online_commission_usd' => $onlineCommissionUsd,
            'gross_volume' => $totalGrossGhs,
            'gross_volume_ghs' => $totalGrossGhs,
            'gross_volume_usd' => $totalGrossUsd,
            'trips_count' => $totalTrips,
            'cash_trips_count' => $cashTripsCount,
            'online_trips_count' => $onlineTripsCount,
            'average_commission_per_trip' => $totalTrips > 0 ? round($totalCommissionGhs / $totalTrips, 2) : 0.0,
            'average_commission_per_trip_usd' => $totalTrips > 0 ? round($totalCommissionUsd / $totalTrips, 2) : 0.0,
        ];
    }

    /**
     * Get individual driver commission history records formatted in Ghana local time (Africa/Accra)
     * with accurate GHS and 2-decimal USD equivalents.
     */
    public static function getDriverCommissionsHistory(): array
    {
        $records = [];
        $seenRides = [];
        $seenBookings = [];
        $seenDeliveries = [];

        $configuredRideRate = round((float) (Setting::where('key', 'ride_hailing.platform_commission')->value('value') ?? 10.0), 2);
        if ($configuredRideRate <= 0) {
            $configuredRideRate = 10.0;
        }
        $configuredRideFraction = $configuredRideRate / 100.0;

        // 1. Cash trip commission deductions
        try {
            if (Schema::hasTable('driver_cash_commissions')) {
                DriverCashCommission::ensureTableExists();
                $cashRecords = DriverCashCommission::with(['driver'])
                    ->orderBy('created_at', 'desc')
                    ->limit(150)
                    ->get();

                foreach ($cashRecords as $rec) {
                    $user = $rec->driver;
                    $driverName = $user?->name ?? 'Driver #' . ($rec->driver_id ?? 'N/A');
                    $driverPhone = $user?->phone ?? '';

                    $grossRaw = (float) ($rec->gross_fare ?: ($rec->cash_amount_collected ?? 0));
                    $commRaw = $grossRaw > 0
                        ? round($grossRaw * $configuredRideFraction, 2)
                        : (float) ($rec->commission_amount ?? 0);

                    $grossGhs = static::toExactGhs($grossRaw, $rec->currency, $user?->country);
                    $commGhs = static::toExactGhs($commRaw, $rec->currency, $user?->country);

                    $tripType = strtolower((string) ($rec->service_type ?: ($rec->trip_type ?? 'ride')));
                    $refTripId = $rec->booking_id ?: ($rec->trip_id ?? null);
                    if ($refTripId) {
                        if (str_contains($tripType, 'booking') || str_contains($tripType, 'chauffeur')) {
                            $seenBookings[$refTripId] = true;
                        } elseif (str_contains($tripType, 'delivery')) {
                            $seenDeliveries[$refTripId] = true;
                        } else {
                            $seenRides[$refTripId] = true;
                        }
                    }

                    $records[] = [
                        'id' => 'cash_' . $rec->id,
                        'date' => static::formatGhanaDateTime($rec->created_at),
                        'timestamp' => $rec->created_at ? $rec->created_at->timestamp : 0,
                        'driver_id' => $rec->driver_id,
                        'driver_name' => $driverName,
                        'driver_phone' => $driverPhone,
                        'driver_avatar' => $user?->avatar_url ?? null,
                        'vertical' => ucfirst(str_replace('_', ' ', $tripType)),
                        'trip_ref' => $rec->trip_ref ?: ('#RIDE-' . ($refTripId ?? $rec->id)),
                        'payment_mode' => 'Cash (Auto-Deducted from Main Wallet)',
                        'is_cash' => true,
                        'gross_fare' => $grossGhs,
                        'gross_fare_ghs' => $grossGhs,
                        'gross_fare_usd' => static::ghsToExactUsd($grossGhs),
                        'commission_rate' => $configuredRideRate,
                        'commission_amount' => $commGhs,
                        'commission_amount_ghs' => $commGhs,
                        'commission_amount_usd' => static::ghsToExactUsd($commGhs),
                        'currency' => 'GHS',
                        'deducted_from_wallet' => true,
                        'status' => 'Auto-Deducted',
                        'status_color' => 'success',
                    ];
                }
            }
        } catch (\Throwable $e) {
            // Ignore
        }

        // 2. Online payment platform commissions
        try {
            if (Schema::hasTable('payment_transactions')) {
                $onlineRecords = PaymentTransaction::with(['user'])
                    ->whereIn('status', ['succeeded', 'completed', 'paid'])
                    ->orderBy('created_at', 'desc')
                    ->limit(150)
                    ->get();

                foreach ($onlineRecords as $rec) {
                    $user = $rec->user;
                    $driverName = $user?->name ?? 'Account #' . ($rec->user_id ?? 'N/A');
                    $driverPhone = $user?->phone ?? '';

                    $grossVal = (float) ($rec->gross_amount ?: ($rec->amount ?? 0));
                    $feeVal = $grossVal > 0
                        ? round($grossVal * $configuredRideFraction, 2)
                        : (float) ($rec->platform_fee ?? 0);

                    $grossGhs = static::toExactGhs($grossVal, $rec->currency, $user?->country);
                    $commGhs = static::toExactGhs($feeVal, $rec->currency, $user?->country);

                    if (!empty($rec->ride_id)) {
                        $seenRides[$rec->ride_id] = true;
                    }
                    if (!empty($rec->driver_booking_id)) {
                        $seenBookings[$rec->driver_booking_id] = true;
                    }
                    if (!empty($rec->package_delivery_id)) {
                        $seenDeliveries[$rec->package_delivery_id] = true;
                    }

                    $records[] = [
                        'id' => 'online_' . $rec->id,
                        'date' => static::formatGhanaDateTime($rec->created_at),
                        'timestamp' => $rec->created_at ? $rec->created_at->timestamp : 0,
                        'driver_id' => $rec->user_id,
                        'driver_name' => $driverName,
                        'driver_phone' => $driverPhone,
                        'driver_avatar' => $user?->avatar_url ?? null,
                        'vertical' => ucfirst($rec->service_vertical ?? 'Trip'),
                        'trip_ref' => $rec->transaction_ref ?: ('#' . ($rec->ride_id ?: $rec->driver_booking_id ?: $rec->id)),
                        'payment_mode' => 'Online Gateway Split (' . ucfirst($rec->provider ?? 'Gateway') . ')',
                        'is_cash' => false,
                        'gross_fare' => $grossGhs,
                        'gross_fare_ghs' => $grossGhs,
                        'gross_fare_usd' => static::ghsToExactUsd($grossGhs),
                        'commission_rate' => $configuredRideRate,
                        'commission_amount' => $commGhs,
                        'commission_amount_ghs' => $commGhs,
                        'commission_amount_usd' => static::ghsToExactUsd($commGhs),
                        'currency' => 'GHS',
                        'deducted_from_wallet' => false,
                        'status' => 'Gateway Disbursed',
                        'status_color' => 'info',
                    ];
                }
            }
        } catch (\Throwable $e) {
            // Ignore
        }

        // 3. Completed Rides not already in driver_cash_commissions / payment_transactions
        try {
            if (Schema::hasTable('rides')) {
                $completedRides = Ride::with(['driver'])
                    ->where('status', 'completed')
                    ->orderBy('updated_at', 'desc')
                    ->limit(150)
                    ->get();

                foreach ($completedRides as $ride) {
                    if (isset($seenRides[$ride->id])) {
                        continue;
                    }
                    $fare = (float) ($ride->fare ?? 0);
                    if ($fare <= 0) {
                        continue;
                    }
                    $country = $ride->driver_country ?? $ride->country ?? 'GHA';
                    $comm = round($fare * $configuredRideFraction, 2);
                    $grossGhs = static::toExactGhs($fare, $ride->currency ?? 'GHS', $country);
                    $commGhs = static::toExactGhs($comm, $ride->currency ?? 'GHS', $country);

                    $isCash = strtolower((string) ($ride->payment_method ?? 'cash')) === 'cash';
                    $ts = $ride->completed_at ?? $ride->updated_at ?? $ride->created_at;

                    $records[] = [
                        'id' => 'ride_' . $ride->id,
                        'date' => static::formatGhanaDateTime($ts),
                        'timestamp' => $ts ? Carbon::parse($ts)->timestamp : 0,
                        'driver_id' => $ride->driver_id,
                        'driver_name' => $ride->driver?->name ?? ('Driver #' . ($ride->driver_id ?? 'N/A')),
                        'driver_phone' => $ride->driver?->phone ?? '',
                        'driver_avatar' => $ride->driver?->avatar_url ?? null,
                        'vertical' => 'Ride',
                        'trip_ref' => '#RIDE-' . $ride->id,
                        'payment_mode' => $isCash ? 'Cash (Auto-Deducted from Main Wallet)' : 'Online / Digital Payment',
                        'is_cash' => $isCash,
                        'gross_fare' => $grossGhs,
                        'gross_fare_ghs' => $grossGhs,
                        'gross_fare_usd' => static::ghsToExactUsd($grossGhs),
                        'commission_rate' => $configuredRideRate,
                        'commission_amount' => $commGhs,
                        'commission_amount_ghs' => $commGhs,
                        'commission_amount_usd' => static::ghsToExactUsd($commGhs),
                        'currency' => 'GHS',
                        'deducted_from_wallet' => $isCash,
                        'status' => $isCash ? 'Auto-Deducted' : 'Completed',
                        'status_color' => $isCash ? 'success' : 'info',
                    ];
                }
            }
        } catch (\Throwable $e) {
            // Ignore
        }

        usort($records, fn ($a, $b) => $b['timestamp'] <=> $a['timestamp']);

        return $records;
    }

    /**
     * Get drivers who exceeded the 7-day cash commission payment deadline, with Ghana local time & exact USD.
     */
    public static function getOverdueCommissionDrivers(): array
    {
        try {
            if (!Schema::hasTable('driver_profiles')) {
                return [];
            }

            DriverProfile::ensureCommissionColumnsExist();

            $nowGhana = static::nowGhana();

            $profiles = DriverProfile::with('user')
                ->where('cash_commission_wallet', '>=', 100)
                ->where(function ($q) {
                    $q->where('commission_locked', true)
                      ->orWhere('commission_threshold_reached_at', '<=', now()->subDays(7));
                })
                ->orderBy('commission_threshold_reached_at', 'asc')
                ->get();

            $list = [];
            foreach ($profiles as $profile) {
                $user = $profile->user;
                $commGhs = round((float) ($profile->cash_commission_wallet ?? 0), 2);
                $commUsd = static::ghsToExactUsd($commGhs);

                $reachedAt = $profile->commission_threshold_reached_at
                    ? Carbon::parse($profile->commission_threshold_reached_at)->timezone(self::GHANA_TIMEZONE)
                    : $nowGhana->copy()->subDays(7);
                $deadlineAt = $reachedAt->copy()->addDays(7);
                $daysOverdue = max(1, (int) ceil($deadlineAt->diffInHours($nowGhana, false) / 24));

                $list[] = [
                    'profile_id' => $profile->id,
                    'user_id' => $profile->user_id,
                    'driver_name' => $user?->name ?? ('Driver #' . $profile->id),
                    'driver_email' => $user?->email ?? 'N/A',
                    'driver_phone' => $user?->phone ?? 'N/A',
                    'commission_ghs' => $commGhs,
                    'commission_usd' => $commUsd,
                    'threshold_reached_at' => $reachedAt->format('M d, Y H:i'),
                    'deadline_at' => $deadlineAt->format('M d, Y H:i'),
                    'days_overdue' => $daysOverdue,
                    'is_switch_locked' => (bool) $profile->commission_locked,
                    'is_available' => (bool) $profile->is_available,
                    'locked_at' => $profile->commission_locked_at
                        ? static::formatGhanaDateTime($profile->commission_locked_at)
                        : $deadlineAt->format('M d, Y H:i'),
                ];
            }

            return $list;
        } catch (\Throwable $e) {
            return [];
        }
    }
}
