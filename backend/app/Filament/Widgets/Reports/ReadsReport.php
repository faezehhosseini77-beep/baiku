<?php

namespace App\Filament\Widgets\Reports;

use App\Filament\Pages\Reports;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\SalesReport;
use Livewire\Attributes\Reactive;

/**
 * A widget of the reports page: it follows the page's filters and, like the page, is admin
 * only (Filament checks canView on mount and on every Livewire request).
 */
trait ReadsReport
{
    /** @var array<string, string>|null */
    #[Reactive]
    public ?array $pageFilters = null;

    public static function canView(): bool
    {
        return Reports::canAccess();
    }

    /**
     * Loaded with the page. A widget that loads later would miss a filter changed meanwhile and
     * keep showing the old range.
     */
    public static function isLazyLoaded(): bool
    {
        return false;
    }

    protected function report(): SalesReport
    {
        return new SalesReport(ReportFilters::fromArray($this->pageFilters));
    }
}
