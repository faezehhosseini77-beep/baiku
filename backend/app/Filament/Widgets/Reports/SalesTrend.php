<?php

namespace App\Filament\Widgets\Reports;

use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;

class SalesTrend extends ChartWidget
{
    use ReadsReport;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    protected ?string $heading = 'روند فروش';

    protected ?string $maxHeight = '320px';

    public ?string $filter = 'auto';

    protected function getFilters(): ?array
    {
        return ['auto' => 'خودکار', 'day' => 'روزانه', 'month' => 'ماهانه'];
    }

    protected function getData(): array
    {
        $trend = $this->report()->trend(in_array($this->filter, ['day', 'month'], true) ? $this->filter : null);

        if ($trend['labels'] === []) {
            return [];
        }

        return [
            'datasets' => [[
                'label' => 'فروش (تومان)',
                'data' => $trend['sales'],
                'fill' => true,
                'cubicInterpolationMode' => 'monotone',
                'pointRadius' => count($trend['labels']) > 60 ? 0 : 3,
            ]],
            'labels' => $trend['labels'],
        ];
    }

    protected function getOptions(): RawJs
    {
        return RawJs::make(<<<'JS'
            {
                locale: 'fa-IR',
                interaction: { mode: 'index', intersect: false },
                plugins: { legend: { display: false } },
                scales: { y: { beginAtZero: true, ticks: { precision: 0 } } },
            }
            JS);
    }

    public function getEmptyStateHeading(): string
    {
        return 'در این بازه فروشی ثبت نشده است.';
    }

    protected function getType(): string
    {
        return 'line';
    }
}
