<?php

namespace App\Filament\Widgets;

use App\Models\DriverBooking;
use App\Models\DriverProfile;
use App\Models\Ride;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\CurrencyExchangeService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StatsOverviewWidget extends BaseWidget
{
    protected static ?int $sort = 2;
    protected static ?string $pollingInterval = '10s';

    protected function getStats(): array
    {
        $totalGhs = 0.0;
        $totalUsd = 0.0;
        $activeRides = 0;
        $activeBookings = 0;
        $verifiedDrivers = 0;
        $pendingVerifications = 0;
        $totalVehicles = 0;
        $totalUsers = 0;

        try {
            foreach (Ride::where('status', 'completed')->get() as $r) {
                $fare = (float) ($r->fare ?: $r->total_amount ?: 0);
                if ($fare <= 0) {
                    continue;
                }
                $countryCode = strtoupper(trim($r->driver_country ?: $r->country ?: 'GHA'));
                $curr = \App\Services\CommissionReportService::resolveCurrency($r->currency ?: ($countryCode === 'USA' ? 'USD' : ($countryCode === 'IND' ? 'INR' : 'GHS')), $countryCode);
                $totalGhs += \App\Services\CommissionReportService::toExactGhs($fare, $curr, $countryCode);
            }

            foreach (DriverBooking::where('booking_status', 'completed')->get() as $b) {
                $price = (float) ($b->total_price ?? 0);
                if ($price <= 0) {
                    continue;
                }
                $totalGhs += \App\Services\CommissionReportService::toExactGhs($price, $b->currency ?: 'GHS');
            }

            $totalGhs = round($totalGhs, 2);
            $totalUsd = \App\Services\CommissionReportService::ghsToExactUsd($totalGhs);

            $activeRides = Ride::whereIn('status', ['pending', 'accepted', 'in_progress'])->count();
            $activeBookings = DriverBooking::whereIn('booking_status', ['pending', 'accepted', 'in_progress'])->count();
            $verifiedDrivers = DriverProfile::where('verification_status', 'verified')->count();
            $pendingVerifications = DriverProfile::whereIn('verification_status', ['submitted', 'under_review'])->count();
            $totalVehicles = Vehicle::count();
            $totalUsers = User::count();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('StatsOverviewWidget error: ' . $e->getMessage());
        }

        return [
            Stat::make('Total Platform Revenue', \App\Services\CommissionReportService::formatGhs($totalGhs) . ' (' . \App\Services\CommissionReportService::formatUsd($totalUsd) . ')')
                ->description('Completed rides & driver bookings (GHS & USD)')
                ->descriptionIcon('heroicon-m-arrow-trending-up')
                ->chart([12, 18, 25, 32, 45, 60, 85, $totalGhs > 0 ? (int)$totalGhs : 100])
                ->color('success'),

            Stat::make('Active Bookings & Rides', $activeRides + $activeBookings)
                ->description("{$activeRides} rides • {$activeBookings} driver hires")
                ->descriptionIcon('heroicon-m-clock')
                ->chart([5, 8, 12, 10, 15, 20, $activeRides + $activeBookings])
                ->color('warning'),

            Stat::make('Verified Drivers', $verifiedDrivers)
                ->description("{$pendingVerifications} driver verification pending")
                ->descriptionIcon('heroicon-m-check-badge')
                ->chart([2, 4, 6, 8, 10, $verifiedDrivers])
                ->color($pendingVerifications > 0 ? 'amber' : 'info'),

            Stat::make('Fleet & User Base', $totalVehicles . ' Vehicles')
                ->description("{$totalUsers} registered accounts")
                ->descriptionIcon('heroicon-m-users')
                ->color('primary'),
        ];
    }
}
