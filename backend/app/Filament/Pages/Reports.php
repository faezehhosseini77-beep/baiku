<?php

namespace App\Filament\Pages;

use App\Enums\ShippingMethod;
use App\Filament\Widgets\Reports\LowStock;
use App\Filament\Widgets\Reports\SalesStats;
use App\Filament\Widgets\Reports\SalesTrend;
use App\Filament\Widgets\Reports\ShippingBreakdown;
use App\Filament\Widgets\Reports\TopProducts;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportStatus;
use App\Services\Reports\SalesReport;
use App\Support\Formatting\PersianDate;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * Sales reports: Persian date range, status and shipping filters, with the widgets of
 * App\Filament\Widgets\Reports below and two CSV files (ExportReportController). Admin only,
 * as it shows the shop's income: staff do not see it in the menu and get a 403.
 *
 * $data is what is typed in the form; $filters is the last valid version of it, which is what
 * the widgets and the download links use. A wrong date shows an error and changes nothing.
 *
 * @property-read Schema $form
 */
class Reports extends Page
{
    /** The quick ranges, by how many days they reach back including today (null: no limit). */
    private const PRESETS = ['today' => 1, 'week' => 7, 'month' => 30, 'all' => null];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'فروش';

    protected static ?int $navigationSort = 30;

    protected static ?string $navigationLabel = 'گزارش‌ها';

    protected static ?string $title = 'گزارش‌ها';

    protected static ?string $slug = 'reports';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var array<string, string> */
    #[Locked]
    public array $filters = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function mount(): void
    {
        $this->form->fill(['preset' => 'month', ...self::presetDates('month'), 'status' => null, 'shipping' => null]);
        $this->applyFilters();
    }

    public function form(Schema $schema): Schema
    {
        $date = fn (string $name, string $label) => TextInput::make($name)
            ->label($label)
            ->placeholder('مثلاً '.PersianDate::short(now(), false))
            ->inputMode('numeric')
            ->autocomplete(false)
            ->maxLength(20)
            ->extraInputAttributes(['dir' => 'ltr', 'x-on:keydown.enter.prevent' => '$el.blur()']) // Enter applies it too
            ->live(onBlur: true);

        return $schema
            ->statePath('data')
            ->components([
                Section::make('فیلترها')
                    ->description(fn () => 'بازهٔ گزارش: '.$this->reportFilters()->rangeText())
                    ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                    ->schema([
                        ToggleButtons::make('preset')
                            ->label('بازهٔ زمانی')
                            ->options(['today' => 'امروز', 'week' => '۷ روز گذشته', 'month' => '۳۰ روز گذشته', 'all' => 'کل زمان‌ها'])
                            ->inline()
                            ->live()
                            ->columnSpanFull(),
                        $date('from', 'از تاریخ'),
                        $date('until', 'تا تاریخ'),
                        Select::make('status')
                            ->label('وضعیت سفارش')
                            ->options(ReportStatus::class)
                            ->placeholder('همه')
                            ->live(),
                        Select::make('shipping')
                            ->label('روش ارسال')
                            ->options(collect(ShippingMethod::cases())->mapWithKeys(fn (ShippingMethod $method) => [$method->value => SalesReport::methodName($method)])->all())
                            ->placeholder('همه')
                            ->live(),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedSchema::make('form')]);
    }

    /** Livewire calls this after any field changes. */
    public function updatedData(mixed $value, ?string $key = null): void
    {
        if ($key === 'preset' && is_string($value) && array_key_exists($value, self::PRESETS)) {
            $this->data = [...$this->data, ...self::presetDates($value)];
        } elseif ($key === 'from' || $key === 'until') {
            $this->data['preset'] = null;
        }

        $this->applyFilters();
    }

    private function applyFilters(): void
    {
        $this->resetErrorBag();
        $dates = [];

        foreach (['from', 'until'] as $field) {
            $typed = is_string($this->data[$field] ?? null) ? trim($this->data[$field]) : '';
            $dates[$field] = $typed === '' ? null : PersianDate::parse($typed);
            if ($typed !== '' && $dates[$field] === null) {
                $this->addError("data.{$field}", 'تاریخ شمسی را درست وارد کنید؛ مثلاً '.PersianDate::short(now(), false).'.');
            }
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        if ($dates['from'] !== null && $dates['until'] !== null && $dates['from']->gt($dates['until'])) {
            $this->addError('data.until', '«تا تاریخ» باید بعد از «از تاریخ» باشد.');

            return;
        }

        $this->filters = ReportFilters::fromArray([
            'from' => $dates['from']?->format('Y-m-d'),
            'until' => $dates['until']?->format('Y-m-d'),
            'status' => self::scalar($this->data['status'] ?? null),
            'shipping' => self::scalar($this->data['shipping'] ?? null),
        ])->toArray();
    }

    protected function getHeaderActions(): array
    {
        $download = fn (string $report, string $label) => Action::make("export_{$report}")
            ->label($label)
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->url(fn () => route('filament.admin.reports.export', ['report' => $report, ...$this->filters]));

        return [
            $download('orders', 'خروجی سفارش‌ها (CSV)'),
            $download('products', 'خروجی پرفروش‌ها (CSV)'),
        ];
    }

    protected function getFooterWidgets(): array
    {
        return [SalesStats::class, SalesTrend::class, TopProducts::class, LowStock::class, ShippingBreakdown::class];
    }

    /** @return array{default: int, xl: int} */
    public function getFooterWidgetsColumns(): int|array
    {
        return ['default' => 1, 'xl' => 2];
    }

    private function reportFilters(): ReportFilters
    {
        return ReportFilters::fromArray($this->filters);
    }

    /** @return array{from: ?string, until: ?string} */
    private static function presetDates(string $preset): array
    {
        $days = self::PRESETS[$preset];
        $today = Carbon::now(PersianDate::TIMEZONE);

        return $days === null
            ? ['from' => null, 'until' => null]
            : ['from' => PersianDate::short($today->copy()->subDays($days - 1), false), 'until' => PersianDate::short($today, false)];
    }

    private static function scalar(mixed $value): ?string
    {
        return $value instanceof BackedEnum ? (string) $value->value : (is_string($value) ? $value : null);
    }
}
