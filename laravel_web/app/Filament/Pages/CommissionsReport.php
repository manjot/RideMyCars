<?php

namespace App\Filament\Pages;

use App\Models\DriverProfile;
use App\Services\CommissionReportService;
use Carbon\Carbon;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Schema;

class CommissionsReport extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-banknotes';
    protected static ?string $navigationGroup = 'Finance & Payouts';
    protected static ?string $navigationLabel = 'Commissions Tab';
    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.pages.commissions-report';

    public string $activePeriodTab = 'overview';
    public ?string $driverFilter = null;
    public ?string $typeFilter = 'all';
    public ?string $verticalFilter = 'all';
    public ?string $searchQuery = '';

    public function getTitle(): string
    {
        return 'Platform Commissions — Daily, Weekly, Monthly & Yearly';
    }

    public function getMaxContentWidth(): string
    {
        return 'full';
    }

    public function setPeriodTab(string $tab): void
    {
        $this->activePeriodTab = $tab;
    }

    protected function getViewData(): array
    {
        $now = CommissionReportService::nowGhana();

        // Summary metrics using the exact same service & Ghana timezone as Dashboard widget
        $daily = CommissionReportService::calculateMetricsForRange($now->copy()->startOfDay(), $now->copy()->endOfDay());
        $weekly = CommissionReportService::calculateMetricsForRange($now->copy()->startOfWeek(), $now->copy()->endOfWeek());
        $monthly = CommissionReportService::calculateMetricsForRange($now->copy()->startOfMonth(), $now->copy()->endOfMonth());
        $yearly = CommissionReportService::calculateMetricsForRange($now->copy()->startOfYear(), $now->copy()->endOfYear());
        $allTime = CommissionReportService::calculateMetricsForRange(
            Carbon::create(2020, 1, 1, 0, 0, 0, CommissionReportService::GHANA_TIMEZONE),
            $now->copy()->endOfDay()
        );

        // Previous periods for trend comparisons
        $yesterday = CommissionReportService::calculateMetricsForRange($now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay());
        $lastWeek = CommissionReportService::calculateMetricsForRange($now->copy()->subWeek()->startOfWeek(), $now->copy()->subWeek()->endOfWeek());
        $lastMonth = CommissionReportService::calculateMetricsForRange($now->copy()->subMonth()->startOfMonth(), $now->copy()->subMonth()->endOfMonth());

        // Daily Series (Past 14 Days — Ghana local dates)
        $dailySeries = [];
        for ($i = 0; $i < 14; $i++) {
            $day = $now->copy()->subDays($i);
            $dayMetrics = CommissionReportService::calculateMetricsForRange($day->copy()->startOfDay(), $day->copy()->endOfDay());
            $dailySeries[] = array_merge($dayMetrics, [
                'date_label' => $day->format('M d, Y'),
                'day_name' => $day->format('D'),
                'is_today' => $i === 0,
            ]);
        }

        // Weekly Series (Past 10 Weeks)
        $weeklySeries = [];
        for ($w = 0; $w < 10; $w++) {
            $startOfWeek = $now->copy()->subWeeks($w)->startOfWeek();
            $endOfWeek = $now->copy()->subWeeks($w)->endOfWeek();
            $wMetrics = CommissionReportService::calculateMetricsForRange($startOfWeek, $endOfWeek);
            $weeklySeries[] = array_merge($wMetrics, [
                'week_label' => 'Week ' . $startOfWeek->format('W') . ' (' . $startOfWeek->format('M d') . ' – ' . $endOfWeek->format('M d, Y') . ')',
                'is_current' => $w === 0,
            ]);
        }

        // Monthly Series (Past 12 Months)
        $monthlySeries = [];
        for ($m = 0; $m < 12; $m++) {
            $month = $now->copy()->subMonths($m);
            $mMetrics = CommissionReportService::calculateMetricsForRange($month->copy()->startOfMonth(), $month->copy()->endOfMonth());
            $monthlySeries[] = array_merge($mMetrics, [
                'month_label' => $month->format('F Y'),
                'is_current' => $m === 0,
            ]);
        }

        // Yearly Series (Past 5 Years)
        $yearlySeries = [];
        for ($y = 0; $y < 5; $y++) {
            $year = $now->copy()->subYears($y);
            $yMetrics = CommissionReportService::calculateMetricsForRange($year->copy()->startOfYear(), $year->copy()->endOfYear());
            $yearlySeries[] = array_merge($yMetrics, [
                'year_label' => $year->format('Y'),
                'is_current' => $y === 0,
            ]);
        }

        DriverProfile::enforceAllOverdueCommissionDeadlines();
        $overdueDrivers = CommissionReportService::getOverdueCommissionDrivers();
        $driverCommissionsHistory = CommissionReportService::getDriverCommissionsHistory();
        $driversList = $this->getDriversList();

        return [
            'metrics' => [
                'daily' => $daily,
                'weekly' => $weekly,
                'monthly' => $monthly,
                'yearly' => $yearly,
                'all_time' => $allTime,
                'yesterday' => $yesterday,
                'last_week' => $lastWeek,
                'last_month' => $lastMonth,
            ],
            'ghsPerUsdRate' => CommissionReportService::getGhsPerUsdRate(),
            'ghanaNowFormatted' => $now->format('M d, Y H:i') . ' GMT',
            'dailySeries' => $dailySeries,
            'weeklySeries' => $weeklySeries,
            'monthlySeries' => $monthlySeries,
            'yearlySeries' => $yearlySeries,
            'driverHistory' => $driverCommissionsHistory,
            'overdueDrivers' => $overdueDrivers,
            'driversList' => $driversList,
            'activePeriodTab' => $this->activePeriodTab,
            'driverFilter' => $this->driverFilter,
            'typeFilter' => $this->typeFilter,
            'verticalFilter' => $this->verticalFilter,
            'searchQuery' => $this->searchQuery,
        ];
    }

    protected function getDriversList(): array
    {
        try {
            if (!Schema::hasTable('driver_profiles')) {
                return [];
            }

            return DriverProfile::with('user')
                ->limit(50)
                ->get()
                ->map(fn ($d) => [
                    'id' => $d->id,
                    'name' => $d->user?->name ?? 'Driver #' . $d->id,
                ])
                ->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }
}
