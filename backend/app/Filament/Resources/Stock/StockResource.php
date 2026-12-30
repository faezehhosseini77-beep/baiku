<?php

namespace App\Filament\Resources\Stock;

use App\Enums\CategoryKind;
use App\Filament\Resources\Stock\Pages\ListStock;
use App\Models\ProductVariant;
use App\Services\Inventory\StockAdjuster;
use App\Services\Inventory\StockChanged;
use App\Support\Formatting\Toman;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * The stock page (stage 7-6): every variant with its stock, a low-stock filter and a quick
 * "set stock" action. Staff and admin (ProductVariantPolicy::updateStock). Price, SKU and the
 * rest stay on the product form (admin only). Saving goes through StockAdjuster, which writes
 * only if the stock is still what was shown, so a sale made meanwhile is never overwritten.
 */
class StockResource extends Resource
{
    protected static ?string $model = ProductVariant::class;

    protected static ?string $slug = 'stock';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static string|UnitEnum|null $navigationGroup = 'فروش';

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'موجودی';

    protected static ?string $modelLabel = 'تنوع';

    protected static ?string $pluralModelLabel = 'موجودی کالاها';

    public static function lowStockThreshold(): int
    {
        return (int) config('catalog.low_stock_threshold');
    }

    public static function table(Table $table): Table
    {
        $low = self::lowStockThreshold();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['product.category', 'tireSpec']))
            ->defaultSort('stock_quantity')
            ->searchPlaceholder('نام کالا یا کد کالا')
            ->columns([
                TextColumn::make('product.name')->label('کالا')->searchable()->wrap(),
                TextColumn::make('label')->label('تنوع')->state(fn (ProductVariant $record) => $record->fullLabel())->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('sku')->label('کد کالا')->fontFamily('mono')->searchable()->copyable(),
                TextColumn::make('product.category.kind')
                    ->label('نوع')
                    ->formatStateUsing(fn (CategoryKind $state) => $state->label()),
                TextColumn::make('price')->label('قیمت')->formatStateUsing(fn (int $state) => Toman::format($state)),
                TextColumn::make('stock_quantity')
                    ->label('موجودی')
                    ->badge()
                    ->formatStateUsing(fn (int $state) => Toman::number($state))
                    ->color(fn (int $state) => match (true) {
                        $state === 0 => 'danger',
                        $state <= $low => 'warning',
                        default => 'success',
                    })
                    ->sortable(),
                IconColumn::make('is_active')->label('فعال')->boolean(),
            ])
            ->filters([
                Filter::make('low_stock')
                    ->label('کم‌موجودی ('.Toman::number($low).' یا کمتر)')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->where('stock_quantity', '<=', $low)),
                SelectFilter::make('kind')
                    ->label('نوع')
                    ->options(collect(CategoryKind::cases())->mapWithKeys(fn (CategoryKind $kind) => [$kind->value => $kind->label()])->all())
                    ->query(fn (Builder $query, array $data) => $query->when(
                        filled($data['value'] ?? null),
                        fn (Builder $q) => $q->whereHas('product.category', fn (Builder $c) => $c->where('kind', $data['value'])),
                    )),
                TernaryFilter::make('is_active')->label('فعال'),
            ])
            ->recordActions([
                self::adjustStockAction(),
            ])
            ->toolbarActions([]);
    }

    public static function adjustStockAction(): Action
    {
        return Action::make('adjustStock')
            ->label('تغییر موجودی')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (ProductVariant $record) => auth()->user()?->can('updateStock', $record) ?? false)
            ->modalHeading(fn (ProductVariant $record) => 'موجودی '.$record->product->name.' — '.$record->fullLabel())
            ->modalWidth('md')
            ->fillForm(fn (ProductVariant $record) => [
                'stock_quantity' => $record->stock_quantity,
                'expected' => $record->stock_quantity,
            ])
            ->schema([
                TextInput::make('stock_quantity')
                    ->label('موجودی جدید')
                    ->helperText(fn (ProductVariant $record) => 'موجودی فعلی: '.Toman::number($record->stock_quantity))
                    ->integer()
                    ->required()
                    ->minValue(0)
                    ->maxValue(StockAdjuster::MAX)
                    ->validationMessages([
                        'required' => 'موجودی را وارد کنید.',
                        'integer' => 'موجودی باید عدد صحیح باشد.',
                        'min' => 'موجودی نمی‌تواند منفی باشد.',
                        'max' => 'موجودی حداکثر '.StockAdjuster::MAX.' است.',
                    ]),
                Hidden::make('expected'),
            ])
            ->modalSubmitActionLabel('ذخیره')
            ->action(function (ProductVariant $record, array $data) {
                try {
                    $fresh = app(StockAdjuster::class)->set($record, (int) $data['expected'], $data['stock_quantity']);
                } catch (StockChanged $exception) {
                    Notification::make()->danger()->title('موجودی ذخیره نشد')->body($exception->getMessage())->send();

                    return;
                }

                Notification::make()->success()->title('موجودی '.$record->sku.' به '.Toman::number($fresh->stock_quantity).' تغییر کرد.')->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStock::route('/'),
        ];
    }
}
