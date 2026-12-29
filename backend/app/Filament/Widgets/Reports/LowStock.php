<?php

namespace App\Filament\Widgets\Reports;

use App\Filament\Resources\Stock\StockResource;
use App\Models\ProductVariant;
use App\Services\Reports\SalesReport;
use App\Support\Formatting\Toman;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class LowStock extends TableWidget
{
    use ReadsReport;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = ['default' => 'full', 'xl' => 1];

    public function table(Table $table): Table
    {
        $low = Toman::number(StockResource::lowStockThreshold());

        return $table
            ->heading('وضعیت موجودی انبار')
            ->description("ناموجود یا کم‌موجودی ({$low} عدد یا کمتر)؛ وضعیت همین حالا، بدون توجه به فیلترها.")
            ->query(SalesReport::lowStock())
            ->defaultSort(fn ($query) => $query->orderBy('stock_quantity')->orderBy('id'))
            ->columns([
                TextColumn::make('product.name')->label('محصول')->wrap()->description(fn (ProductVariant $record) => $record->label),
                TextColumn::make('stock_quantity')
                    ->label('موجودی')
                    ->badge()
                    ->formatStateUsing(fn (int $state) => $state === 0 ? 'ناموجود' : Toman::number($state).' عدد')
                    ->color(fn (int $state) => $state === 0 ? 'danger' : 'warning'),
            ])
            ->headerActions([
                Action::make('stock')->label('صفحهٔ موجودی')->link()->url(fn () => StockResource::getUrl()),
            ])
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(10)
            ->emptyStateHeading('موجودی همهٔ کالاها کافی است.');
    }
}
