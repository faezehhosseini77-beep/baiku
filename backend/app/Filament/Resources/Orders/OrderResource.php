<?php

namespace App\Filament\Resources\Orders;

use App\Enums\OrderPaymentState;
use App\Enums\OrderStatus;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Support\Formatting\PersianDate;
use App\Support\Formatting\Toman;
use App\Support\Profit;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * Orders in the panel (stage 7-6). Read-only: no create, edit or delete page, and items and
 * amounts are shown only as the order's snapshot. The status changes only with the buttons on
 * the view page (OrderStatusActions → OrderStatusChanger), one per allowed transition.
 * Access: OrderPolicy (staff and admin).
 */
class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static string|UnitEnum|null $navigationGroup = 'فروش';

    protected static ?int $navigationSort = 10;

    protected static ?string $modelLabel = 'سفارش';

    protected static ?string $pluralModelLabel = 'سفارش‌ها';

    protected static ?string $recordTitleAttribute = 'order_number';

    /** Orders come only from checkout (OrderPolicy::create is for customers on the API). */
    public static function canCreate(): bool
    {
        return false;
    }

    /** Persian or Arabic digits typed in the search box become ASCII; spaces go. */
    public static function normalizeSearch(string $search): string
    {
        $search = strtr($search, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        return strtoupper((string) preg_replace('/\s+/u', '', $search));
    }

    /** Order number or recipient phone, never anything else. */
    public static function applySearch(Builder $query, string $search): Builder
    {
        $term = self::normalizeSearch($search);
        if ($term === '') {
            return $query;
        }
        $like = fn (string $value) => '%'.addcslashes($value, '\\%_').'%';
        // a phone typed as 0912-345-6789 still matches
        $phone = preg_match('/^[\d\-]{3,15}$/', $term) === 1 ? str_replace('-', '', $term) : null;

        return $query->where(function (Builder $where) use ($term, $phone, $like) {
            $where->where('order_number', 'like', $like($term));
            if ($phone !== null && $phone !== '') {
                $where->orWhere('recipient_phone', 'like', $like($phone));
            }
        });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user')->withCount('items'))
            ->defaultSort('placed_at', 'desc')
            ->searchPlaceholder('شماره سفارش یا تلفن')
            ->columns([
                TextColumn::make('order_number')
                    ->label('شماره سفارش')
                    ->fontFamily('mono')
                    ->copyable()
                    ->searchable(query: fn (Builder $query, string $search) => self::applySearch($query, $search)),
                TextColumn::make('placed_at')
                    ->label('تاریخ ثبت')
                    ->formatStateUsing(fn (?Carbon $state) => PersianDate::short($state))
                    ->sortable(),
                TextColumn::make('recipient_name')->label('گیرنده'),
                TextColumn::make('recipient_phone')->label('تلفن')->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('user.phone')
                    ->label('حساب مشتری')
                    ->state(fn (Order $record) => self::customerAccount($record))
                    ->extraAttributes(['dir' => 'ltr'])
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')->label('وضعیت')->badge(),
                TextColumn::make('payment_state')
                    ->label('پرداخت')
                    ->badge()
                    ->state(fn (Order $record) => OrderPaymentState::of($record)),
                TextColumn::make('shipping_label')
                    ->label('روش ارسال')
                    ->state(fn (Order $record) => $record->shippingText())
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('items_count')->label('اقلام')->numeric(),
                TextColumn::make('grand_total')
                    ->label('مبلغ کل')
                    ->formatStateUsing(fn (int $state) => Toman::format($state))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('وضعیت')
                    ->options(OrderStatus::class),
                SelectFilter::make('payment_state')
                    ->label('وضعیت پرداخت')
                    ->options(OrderPaymentState::class)
                    ->query(fn (Builder $query, array $data) => self::applyPaymentFilter($query, $data)),
                Filter::make('placed_at')
                    ->label('تاریخ ثبت')
                    ->schema([
                        DatePicker::make('from')->label('از تاریخ'),
                        DatePicker::make('until')->label('تا تاریخ'),
                    ])
                    ->query(fn (Builder $query, array $data) => self::applyDateFilter($query, $data))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if (filled($data['from'] ?? null)) {
                            $indicators[] = Indicator::make('از '.PersianDate::short(Carbon::parse($data['from'], config('app.timezone')), false))->removeField('from');
                        }
                        if (filled($data['until'] ?? null)) {
                            $indicators[] = Indicator::make('تا '.PersianDate::short(Carbon::parse($data['until'], config('app.timezone')), false))->removeField('until');
                        }

                        return $indicators;
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->toolbarActions([]);
    }

    /**
     * @param  array{value?: ?string}  $data  an unknown value is ignored, like no filter
     */
    public static function applyPaymentFilter(Builder $query, array $data): Builder
    {
        return OrderPaymentState::tryFrom((string) ($data['value'] ?? ''))?->apply($query) ?? $query;
    }

    /**
     * Whole days: "until 1405/09/28" includes all of that day. Order times are stored in the
     * app's timezone (Asia/Tehran), so the days are that timezone's days.
     *
     * @param  array{from?: ?string, until?: ?string}  $data
     */
    public static function applyDateFilter(Builder $query, array $data): Builder
    {
        $day = fn (string $value) => Carbon::parse($value, config('app.timezone'));

        return $query
            ->when(filled($data['from'] ?? null), fn (Builder $q) => $q->where('placed_at', '>=', $day($data['from'])->startOfDay()))
            ->when(filled($data['until'] ?? null), fn (Builder $q) => $q->where('placed_at', '<=', $day($data['until'])->endOfDay()));
    }

    /**
     * The customer's login (stage 9-6): their mobile number; an email only for an account
     * from before SMS sign-in. Null when the account was deleted.
     */
    public static function customerAccount(Order $order): ?string
    {
        return $order->user?->phone ?? $order->user?->email;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make('سفارش')
                    ->columnSpan(1)
                    ->schema([
                        TextEntry::make('order_number')->label('شماره سفارش')->fontFamily('mono')->copyable(),
                        TextEntry::make('status')->label('وضعیت')->badge(),
                        TextEntry::make('placed_at')->label('تاریخ ثبت')->formatStateUsing(fn (?Carbon $state) => PersianDate::long($state)),
                        TextEntry::make('user.phone')
                            ->label('حساب مشتری')
                            ->state(fn (Order $record) => self::customerAccount($record))
                            ->extraAttributes(['dir' => 'ltr'])
                            ->copyable()
                            ->placeholder('حساب حذف شده'),
                    ]),
                Section::make('گیرنده و نشانی')
                    ->columnSpan(2)
                    ->columns(2)
                    ->schema([
                        TextEntry::make('recipient_name')->label('نام گیرنده'),
                        TextEntry::make('recipient_phone')->label('تلفن')->extraAttributes(['dir' => 'ltr'])->copyable(),
                        TextEntry::make('province')->label('استان'),
                        TextEntry::make('city')->label('شهر'),
                        TextEntry::make('postal_code')->label('کد پستی')->extraAttributes(['dir' => 'ltr']),
                        TextEntry::make('shipping_label')
                            ->label('روش ارسال')
                            ->state(fn (Order $record) => $record->shippingText())
                            ->weight('bold')
                            ->placeholder('ثبت نشده (سفارش قدیمی)')
                            ->helperText(fn (Order $record) => $record->shipping_collect ? 'کرایه در این سفارش حساب نشده است؛ مشتری آن را هنگام تحویل می‌پردازد.' : null),
                        TextEntry::make('address_line')->label('نشانی')->columnSpanFull(),
                        TextEntry::make('customer_note')->label('توضیحات مشتری')->placeholder('—')->columnSpanFull(),
                    ]),
                self::paymentSection(),
                Section::make('اقلام (همان‌طور که خریده شد)')
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('items')
                            ->label('اقلام')
                            ->hiddenLabel()
                            ->columns(['default' => 2, 'lg' => 12])
                            ->schema([
                                TextEntry::make('product_name')->label('کالا')->columnSpan(['default' => 2, 'lg' => 3]),
                                TextEntry::make('variant_label')->label('تنوع')->columnSpan(['default' => 1, 'lg' => 2]),
                                TextEntry::make('sku')->label('کد کالا')->fontFamily('mono')->columnSpan(['default' => 1, 'lg' => 2]),
                                TextEntry::make('unit_price')->label('قیمت واحد')->formatStateUsing(fn (int $state) => Toman::format($state))->columnSpan(['default' => 1, 'lg' => 2]),
                                TextEntry::make('quantity')->label('تعداد')->formatStateUsing(fn (int $state) => Toman::number($state))->columnSpan(['default' => 1, 'lg' => 1]),
                                TextEntry::make('line_total')->label('جمع')->weight('bold')->formatStateUsing(fn (int $state) => Toman::format($state))->columnSpan(['default' => 2, 'lg' => 2]),
                            ]),
                    ]),
                Section::make('مبلغ‌ها')
                    ->columnSpanFull()
                    ->columns(4)
                    ->description('مبلغ‌ها بدون مالیات است و قابل ویرایش نیست.')
                    ->schema([
                        TextEntry::make('subtotal')->label('جمع کالاها')->formatStateUsing(fn (int $state) => Toman::format($state)),
                        TextEntry::make('shipping_total')->label('هزینهٔ ارسال')->state(fn (Order $record) => $record->shippingCostText()),
                        TextEntry::make('discount_total')->label('تخفیف')->formatStateUsing(fn (int $state) => Toman::format($state)),
                        TextEntry::make('grand_total')->label('مبلغ کل')->weight('bold')->formatStateUsing(fn (int $state) => Toman::format($state)),
                    ]),
                self::profitSection(),
            ]);
    }

    /**
     * Cost and profit, admin only. Both come from the costs saved with the order, so a later
     * change of a product's cost does not change them.
     */
    private static function profitSection(): Section
    {
        return Section::make('سود این سفارش')
            ->description('فقط مدیر این بخش را می‌بیند. هزینهٔ ارسال در سود حساب نشده و قیمت خرید، قیمتِ لحظهٔ ثبت سفارش است.')
            ->visible(fn () => auth()->user()?->canSeeCosts() ?? false)
            ->columnSpanFull()
            ->columns(['default' => 2, 'lg' => 4])
            ->schema([
                RepeatableEntry::make('profit_lines')
                    ->hiddenLabel()
                    ->state(fn (Order $record) => $record->items)
                    ->columnSpanFull()
                    ->table([
                        TableColumn::make('کالا'),
                        TableColumn::make('تعداد'),
                        TableColumn::make('قیمت خرید واحد'),
                        TableColumn::make('قیمت فروش واحد'),
                        TableColumn::make('جمع خرید'),
                        TableColumn::make('جمع فروش'),
                        TableColumn::make('سود'),
                        TableColumn::make('درصد سود'),
                    ])
                    // The labels show on phones, where each row becomes a card.
                    ->schema([
                        TextEntry::make('product_name')->label('کالا')->state(fn (OrderItem $record) => implode(' — ', array_filter([$record->product_name, $record->variant_label]))),
                        TextEntry::make('quantity')->label('تعداد')->formatStateUsing(fn (int $state) => Toman::number($state)),
                        TextEntry::make('unit_cost')->label('قیمت خرید واحد')->state(fn (OrderItem $record) => Profit::toman($record->unit_cost)),
                        TextEntry::make('unit_price')->label('قیمت فروش واحد')->formatStateUsing(fn (int $state) => Toman::format($state)),
                        TextEntry::make('line_cost')->label('جمع خرید')->state(fn (OrderItem $record) => $record->profit()->costText()),
                        TextEntry::make('line_total')->label('جمع فروش')->formatStateUsing(fn (int $state) => Toman::format($state)),
                        TextEntry::make('line_profit')->label('سود')->state(fn (OrderItem $record) => $record->profit()->amountText())->color(fn (OrderItem $record) => $record->profit()->color()),
                        TextEntry::make('line_margin')->label('درصد سود')->state(fn (OrderItem $record) => $record->profit()->marginText()),
                    ]),
                TextEntry::make('total_cost')->label('جمع خرید')->state(fn (Order $record) => $record->profit()->costText()),
                TextEntry::make('goods_sales')->label('جمع فروش کالاها (بدون ارسال)')->state(fn (Order $record) => Toman::format($record->profit()->sales)),
                TextEntry::make('profit')
                    ->label('سود سفارش')
                    ->weight('bold')
                    ->state(fn (Order $record) => $record->profit()->amountText())
                    ->color(fn (Order $record) => $record->profit()->color())
                    ->helperText(fn (Order $record) => OrderPaymentState::of($record) === OrderPaymentState::Paid
                        ? null : 'این سفارش فروش قطعی نیست و در گزارش سود حساب نمی‌شود.'),
                TextEntry::make('margin')
                    ->label('درصد سود (از مبلغ فروش)')
                    ->weight('bold')
                    ->state(fn (Order $record) => $record->profit()->marginText()),
                TextEntry::make('missing_costs')
                    ->hiddenLabel()
                    ->columnSpanFull()
                    ->color('warning')
                    ->visible(fn (Order $record) => $record->linesWithoutCost() > 0)
                    ->state(fn (Order $record) => 'قیمت خرید '.Toman::number($record->linesWithoutCost()).' قلم هنگام ثبت سفارش وارد نشده بود؛ برای همین سود کل سفارش نامشخص است.'),
            ]);
    }

    /**
     * Payment (stage 10-5), read-only: the state, the verified payment and every attempt.
     * Card numbers are stored only as the gateway masks them.
     */
    private static function paymentSection(): Section
    {
        $date = fn (?Carbon $state) => PersianDate::long($state);

        return Section::make('پرداخت')
            ->columnSpanFull()
            ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
            ->schema([
                TextEntry::make('payment_state')
                    ->label('وضعیت پرداخت')
                    ->badge()
                    ->state(fn (Order $record) => OrderPaymentState::of($record))
                    ->helperText(fn (Order $record) => OrderPaymentState::of($record) === OrderPaymentState::RefundDue
                        ? 'بازگشت وجه خودکار نیست؛ باید از پنل درگاه انجام شود.' : null),
                TextEntry::make('payment_method')->label('روش پرداخت'),
                TextEntry::make('payment_expires_at')
                    ->label('مهلت پرداخت')
                    ->formatStateUsing($date)
                    ->visible(fn (Order $record) => OrderPaymentState::of($record) === OrderPaymentState::Awaiting),
                TextEntry::make('paid_at')
                    ->label('زمان پرداخت')
                    ->formatStateUsing($date)
                    ->visible(fn (Order $record) => $record->paid_at !== null),
                TextEntry::make('successfulPayment.ref_id')
                    ->label('کد پیگیری')
                    ->fontFamily('mono')
                    ->copyable()
                    ->placeholder('—')
                    ->visible(fn (Order $record) => $record->paid_at !== null),
                TextEntry::make('successfulPayment.card_pan')
                    ->label('شمارهٔ کارت')
                    ->fontFamily('mono')
                    ->extraAttributes(['dir' => 'ltr'])
                    ->placeholder('—')
                    ->visible(fn (Order $record) => $record->paid_at !== null),
                TextEntry::make('successfulPayment.driver')
                    ->label('درگاه')
                    ->state(fn (Order $record) => $record->successfulPayment?->driverLabel())
                    ->placeholder('—')
                    ->visible(fn (Order $record) => $record->paid_at !== null),
                RepeatableEntry::make('payments')
                    ->label('تلاش‌های پرداخت')
                    ->placeholder('هنوز تلاشی برای پرداخت نشده است.')
                    ->columnSpanFull()
                    ->columns(['default' => 2, 'lg' => 5])
                    ->schema([
                        TextEntry::make('created_at')->label('شروع')->formatStateUsing(fn (?Carbon $state) => PersianDate::short($state)),
                        TextEntry::make('status')->label('نتیجه')->badge(),
                        TextEntry::make('amount')->label('مبلغ')->formatStateUsing(fn (int $state) => Toman::format($state)),
                        TextEntry::make('driver')->label('درگاه')->state(fn (Payment $record) => $record->driverLabel()),
                        TextEntry::make('failure_reason')->label('توضیح')->state(fn (Payment $record) => $record->failureLabel())->placeholder('—'),
                    ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'view' => ViewOrder::route('/{record}'),
        ];
    }
}
