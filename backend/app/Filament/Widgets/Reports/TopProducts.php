<?php

namespace App\Filament\Widgets\Reports;

use App\Support\Formatting\Toman;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class TopProducts extends TableWidget
{
    use ReadsReport;

    public const LIMIT = 10;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('پرفروش‌ترین محصولات')
            ->description(Toman::number(self::LIMIT).' محصول اول؛ فهرست کامل در خروجی CSV است. مبلغ بدون هزینهٔ ارسال است و سود فقط برای تعدادی است که قیمت خرید دارد.')
            ->records(fn (): array => collect($this->report()->topProducts(self::LIMIT))->keyBy('id')->all())
            ->columns([
                TextColumn::make('name')->label('نام محصول')->wrap(),
                TextColumn::make('quantity')->label('تعداد فروش')->formatStateUsing(fn (int $state) => Toman::number($state)),
                TextColumn::make('total')->label('جمع فروش')->formatStateUsing(fn (int $state) => Toman::format($state)),
                TextColumn::make('cost')
                    ->label('جمع خرید')
                    ->state(fn (array $record) => $record['profit']->costText())
                    ->description(fn (array $record) => $record['costed'] > 0 && $record['costed'] < $record['quantity']
                        ? 'برای '.Toman::number($record['costed']).' از '.Toman::number($record['quantity']).' عدد' : null),
                TextColumn::make('profit_amount')
                    ->label('سود')
                    ->state(fn (array $record) => $record['profit']->amountText())
                    ->color(fn (array $record) => $record['profit']->color()),
                TextColumn::make('margin')->label('درصد سود')->state(fn (array $record) => $record['profit']->marginText()),
            ])
            ->paginated(false)
            ->emptyStateHeading('در این بازه فروشی ثبت نشده است.');
    }
}
