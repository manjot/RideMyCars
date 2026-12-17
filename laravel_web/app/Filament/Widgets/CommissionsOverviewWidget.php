<?php

namespace App\Filament\Widgets;

use App\Services\CommissionReportService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class CommissionsOverviewWidget extends BaseWidget
{
    protected static ?int $sort = 1;
    protected static ?string $pollingInterval = '10s';

    protected function getStats(): array
    {
        $now = CommissionReportService::nowGhana();

        $daily = CommissionReportService::calculateMetricsForRange($now->copy()->startOfDay(), $now->copy()->endOfDay());
        $weekly = CommissionReportService::calculateMetricsForRange($now->copy()->startOfWeek(), $now->copy()->endOfWeek());
        $monthly = CommissionReportService::calculateMetricsForRange($now->copy()->startOfMonth(), $now->copy()->endOfMonth());
        $yearly = CommissionReportService::calculateMetricsForRange($now->copy()->startOfYear(), $now->copy()->endOfYear());

        $fmtGhs = fn (float $v) => CommissionReportService::formatGhs($v);
        $fmtUsd = fn (float $v) => CommissionReportService::formatUsd($v);

        return [
            Stat::make(
                "Today's Commissions (Daily)",
                $fmtGhs($daily['total_commission_ghs']) . ' (' . $fmtUsd($daily['total_commission_usd']) . ')'
            )
                ->description($fmtGhs($daily['cash_commission_ghs']) . ' (' . $fmtUsd($daily['cash_commission_usd']) . ') cash auto-deducted')
                ->descriptionIcon('heroicon-m-calendar')
                ->chart([5, 8, 12, 16, 22, 28, max(30, (int) round($daily['total_commission_ghs']))])
                ->color('primary')
                ->extraAttributes([
                    'class' => 'cursor-pointer',
                    'onclick' => "window.location.href='/admin/commissions-report'",
                ]),

            Stat::make(
                "This Week's Commissions (Weekly)",
                $fmtGhs($weekly['total_commission_ghs']) . ' (' . $fmtUsd($weekly['total_commission_usd']) . ')'
            )
                ->description('Monday through Sunday (Ghana GMT)')
                ->descriptionIcon('heroicon-m-arrow-trending-up')
                ->chart([20, 35, 45, 60, 80, 95, max(100, (int) round($weekly['total_commission_ghs']))])
                ->color('success')
                ->extraAttributes([
                    'class' => 'cursor-pointer',
                    'onclick' => "window.location.href='/admin/commissions-report'",
                ]),

            Stat::make(
                "This Month's Commissions (Monthly)",
                $fmtGhs($monthly['total_commission_ghs']) . ' (' . $fmtUsd($monthly['total_commission_usd']) . ')'
            )
                ->description($fmtGhs($monthly['cash_commission_ghs']) . ' (' . $fmtUsd($monthly['cash_commission_usd']) . ') from cash trips')
                ->descriptionIcon('heroicon-m-banknotes')
                ->chart([50, 90, 140, 200, 280, 350, max(400, (int) round($monthly['total_commission_ghs']))])
                ->color('warning')
                ->extraAttributes([
                    'class' => 'cursor-pointer',
                    'onclick' => "window.location.href='/admin/commissions-report'",
                ]),

            Stat::make(
                "Annual Commissions (Yearly)",
                $fmtGhs($yearly['total_commission_ghs']) . ' (' . $fmtUsd($yearly['total_commission_usd']) . ')'
            )
                ->description('Open Commissions Tab for details')
                ->descriptionIcon('heroicon-m-chart-bar-square')
                ->chart([100, 250, 450, 700, 1100, 1500, max(1600, (int) round($yearly['total_commission_ghs']))])
                ->color('info')
                ->extraAttributes([
                    'class' => 'cursor-pointer',
                    'onclick' => "window.location.href='/admin/commissions-report'",
                ]),
        ];
    }
}
