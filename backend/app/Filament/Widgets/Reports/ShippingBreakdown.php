<?php

namespace App\Filament\Widgets\Reports;

use App\Support\Formatting\Toman;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class ShippingBreakdown extends TableWidget
{
    use ReadsReport;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        $weight = fn (array $record) => $record['is_total'] ? 'bold' : null;

        return $table
            ->heading('روش ارسال و شهر')
            ->description('«شهر تهران» همان شهر تهران در تسویه‌حساب است؛ شهرهای دیگر استان تهران در «شهرهای دیگر» می‌آیند.')
            ->records(fn (): array => $this->report()->shipping())
            ->columns([
                TextColumn::make('zone')->label('مقصد')->weight($weight),
                TextColumn::make('method')->label('روش ارسال')->weight($weight),
                TextColumn::make('orders')->label('همهٔ سفارش‌ها')->formatStateUsing(fn (int $state) => Toman::number($state))->weight($weight),
                TextColumn::make('paid')->label('پرداخت‌شده')->formatStateUsing(fn (int $state) => Toman::number($state))->weight($weight),
                TextColumn::make('sales')->label('جمع فروش')->formatStateUsing(fn (int $state) => Toman::format($state))->weight($weight),
            ])
            ->paginated(false)
            ->emptyStateHeading('در این بازه سفارشی ثبت نشده است.');
    }
}
