<?php

namespace App\Filament\Resources\Products;

use App\Enums\CategoryKind;
use App\Enums\OilBaseType;
use App\Enums\OilEngineType;
use App\Enums\TirePosition;
use App\Enums\TubeType;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\Product;
use App\Services\Catalog\ProductWriter;
use App\Services\Catalog\TireSize;
use App\Support\Media\ImageInspector;
use App\Support\Media\MediaDisks;
use App\Support\Media\ValidImage;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Products (B-7-5, B-9). Access: ProductPolicy (staff and admin edit, nobody deletes).
 * The form has the sections of B-9: details, specs by the category's kind, variants and photos.
 * Product rows are saved only through ProductWriter (via ProductFormData); photos go to the
 * Media Library after the product is saved.
 */
class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static string|UnitEnum|null $navigationGroup = 'کاتالوگ';

    protected static ?int $navigationSort = 10;

    protected static ?string $modelLabel = 'محصول';

    protected static ?string $pluralModelLabel = 'محصولات';

    protected static ?string $recordTitleAttribute = 'name';

    /** Most variants one product may have in the form. */
    public const MAX_VARIANTS = 30;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                self::detailsSection(),
                self::specsSection(),
                self::variantsSection(),
                self::photosSection(),
            ]);
    }

    /**
     * The kind that decides which spec fields show: the saved product's own kind, or on create
     * the kind of the chosen category. $up is the path from the calling field to the form root.
     */
    public static function kind(Get $get, ?Product $record, string $up = ''): ?CategoryKind
    {
        return $record?->category->kind ?? ProductFormData::kindOf($get($up.'category_id'));
    }

    private static function detailsSection(): Section
    {
        return Section::make('۱. اطلاعات محصول')
            ->columns(2)
            ->schema([
                Select::make('category_id')
                    ->label('دسته')
                    ->options(fn (?Product $record) => self::categoryOptions($record))
                    ->required()
                    ->searchable()
                    ->live()
                    ->helperText(fn (?Product $record) => $record
                        ? 'محصول فقط به دسته‌ای از همان نوع ('.$record->category->kind->label().') منتقل می‌شود.'
                        : 'نوع دسته تعیین می‌کند کدام مشخصات پرسیده شود.'),
                Select::make('brand_id')
                    ->label('برند')
                    ->relationship('brand', 'name')
                    ->searchable()
                    ->preload(),
                TextInput::make('name')
                    ->label('نام')
                    ->required()
                    ->maxLength(255),
                TextInput::make('slug')
                    ->label('نامک (slug)')
                    ->required()
                    ->maxLength(255)
                    ->rule('alpha_dash:ascii') // without ascii, Persian letters pass too
                    ->unique(ignoreRecord: true)
                    ->helperText('در آدرس صفحهٔ محصول می‌آید؛ فقط حروف انگلیسی کوچک، عدد و خط تیره، مثل pirelli-diablo-90-90-17.'),
                Textarea::make('description')
                    ->label('توضیحات')
                    ->rows(4)
                    ->columnSpanFull(),
                Toggle::make('is_active')
                    ->label('نمایش در فروشگاه')
                    ->helperText('خاموش = بایگانی: در سایت دیده نمی‌شود، ولی سفارش‌های قبلی سالم می‌مانند.')
                    ->default(true),
                Toggle::make('is_featured')
                    ->label('محصول ویژه')
                    ->default(false),
            ]);
    }

    private static function specsSection(): Section
    {
        return Section::make('۲. مشخصات')
            ->description(fn (Get $get, ?Product $record) => match (self::kind($get, $record)) {
                CategoryKind::Tire => 'سایز هر لاستیک در بخش «تنوع‌ها» برای هر تنوع جداگانه وارد می‌شود.',
                CategoryKind::Oil => 'مشخصات روغن برای همهٔ حجم‌ها یکی است؛ حجم هر تنوع در بخش «تنوع‌ها» می‌آید.',
                null => 'ابتدا دسته را انتخاب کنید.',
                default => 'برای این نوع دسته فقط مشخصات نمایشی لازم است.',
            })
            ->schema([
                Grid::make(['default' => 1, 'md' => 3])
                    ->statePath('oil')
                    ->visible(fn (Get $get, ?Product $record) => self::kind($get, $record) === CategoryKind::Oil)
                    ->schema([
                        Select::make('engine_type')
                            ->label('نوع موتور')
                            ->options(self::enumOptions(OilEngineType::class))
                            ->required(),
                        Select::make('base_type')
                            ->label('پایه')
                            ->options(self::enumOptions(OilBaseType::class))
                            ->required(),
                        TextInput::make('viscosity')
                            ->label('گرانروی')
                            ->maxLength(20)
                            ->placeholder('10W-40'),
                        TextInput::make('api_grade')
                            ->label('استاندارد API')
                            ->maxLength(10)
                            ->placeholder('SL'),
                        TextInput::make('jaso_grade')
                            ->label('استاندارد JASO')
                            ->maxLength(10)
                            ->placeholder('MA2'),
                    ]),
                Repeater::make('specs')
                    ->label('مشخصات نمایشی')
                    ->helperText('جدول مشخصاتی که در صفحهٔ محصول نشان داده می‌شود؛ برای فیلتر استفاده نمی‌شود.')
                    ->visible(fn (Get $get, ?Product $record) => self::kind($get, $record) !== null)
                    ->table([
                        Repeater\TableColumn::make('عنوان'),
                        Repeater\TableColumn::make('مقدار'),
                    ])
                    ->schema([
                        TextInput::make('label')->required()->maxLength(100),
                        TextInput::make('value')->required()->maxLength(255),
                    ])
                    ->defaultItems(0)
                    ->maxItems(30)
                    ->reorderable()
                    ->addActionLabel('افزودن ردیف مشخصات'),
            ]);
    }

    private static function variantsSection(): Section
    {
        return Section::make('۳. تنوع‌ها')
            ->description('هر سایز، حجم یا مدل یک تنوع است با SKU، قیمت و موجودی خودش. محصول ساده یک تنوع دارد. ترتیب این فهرست، ترتیب نمایش در سایت است.')
            ->visible(fn (Get $get, ?Product $record) => self::kind($get, $record) !== null)
            ->schema([
                Repeater::make('variants')
                    ->hiddenLabel()
                    ->minItems(1)
                    ->maxItems(self::MAX_VARIANTS)
                    ->defaultItems(1)
                    ->required()
                    ->reorderableWithButtons()
                    ->collapsible()
                    ->itemLabel(fn (array $state) => self::variantTitle($state))
                    ->addActionLabel('افزودن تنوع')
                    // A saved variant is archived with its toggle, never deleted (orders point to it).
                    ->deleteAction(fn (Action $action) => $action->visible(
                        fn (array $arguments, Repeater $component) => blank($component->getRawItemState($arguments['item'])['id'] ?? null),
                    ))
                    ->columns(['default' => 1, 'md' => 4])
                    ->schema([
                        Hidden::make('id'),
                        TextInput::make('sku')
                            ->label('SKU')
                            ->required()
                            ->maxLength(64)
                            ->regex('/^[A-Za-z0-9][A-Za-z0-9._-]*$/')
                            ->validationMessages(['regex' => 'SKU فقط حروف انگلیسی، عدد، نقطه، خط تیره و زیرخط دارد.'])
                            ->distinct()
                            ->default(fn () => ProductFormData::newSku())
                            ->disabled(fn (Get $get) => filled($get('id')))
                            ->helperText(fn (Get $get) => filled($get('id')) ? 'SKU تنوع ذخیره‌شده تغییر نمی‌کند.' : null),
                        TextInput::make('label')
                            ->label('عنوان تنوع')
                            ->maxLength(255)
                            ->placeholder(fn (Get $get, ?Product $record) => self::kind($get, $record, '../../') === CategoryKind::Tire ? 'خالی = سایز' : null),
                        TextInput::make('price')
                            ->label('قیمت (تومان)')
                            ->required()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(9_999_999_999),
                        TextInput::make('compare_at_price')
                            ->label('قیمت قبل از تخفیف')
                            ->integer()
                            ->minValue(0)
                            ->maxValue(9_999_999_999),
                        TextInput::make('cost_price')
                            ->label('قیمت خرید (تومان)')
                            ->helperText('اختیاری؛ فقط مدیر می‌بیند. سود سفارش‌های بعدی با آن حساب می‌شود.')
                            ->visible(fn () => ProductFormData::seesCosts())
                            ->integer()
                            ->minValue(1)
                            ->maxValue(9_999_999_999),
                        TextInput::make('stock_quantity')
                            ->label('موجودی')
                            // Saved variants: only the stock page changes the count (StockAdjuster),
                            // so a sale made while this form is open is never overwritten.
                            ->disabled(fn (Get $get) => filled($get('id')))
                            ->helperText(fn (Get $get) => filled($get('id')) ? 'موجودی تنوع ذخیره‌شده را از صفحهٔ «موجودی» تغییر دهید.' : 'موجودی اولیه.')
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000)
                            ->default(0),
                        TextInput::make('volume_ml')
                            ->label('حجم (میلی‌لیتر)')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(100_000)
                            ->required()
                            ->visible(fn (Get $get, ?Product $record) => self::kind($get, $record, '../../') === CategoryKind::Oil),
                        Toggle::make('is_active')
                            ->label('فعال')
                            ->helperText('خاموش = بایگانی این تنوع')
                            ->default(true)
                            ->inline(false),
                        self::tireFields(),
                    ]),
            ]);
    }

    private static function photosSection(): Section
    {
        return Section::make('۴. عکس‌ها')
            ->description('عکس اول، عکس اصلی در فهرست محصولات است. ترتیب را با کشیدن عکس‌ها عوض کنید. در سایت فقط نسخه‌های WebP بازسازی‌شده نمایش داده می‌شود.')
            ->schema([
                SpatieMediaLibraryFileUpload::make('photos')
                    ->hiddenLabel()
                    ->helperText('JPEG، PNG یا WebP؛ حداکثر '.Product::MAX_PHOTOS.' عکس، هر کدام ۵ مگابایت، بین '.Product::PHOTO_MIN_SIDE.' و '.Product::PHOTO_MAX_SIDE.' پیکسل.')
                    ->collection(Product::PHOTOS)
                    // Filament would otherwise pass its own default disk ('local'); MediaDisks refuses it too.
                    ->disk(MediaDisks::ORIGINALS)
                    ->conversionsDisk(MediaDisks::PUBLIC)
                    ->visibility('private')
                    ->conversion(Product::CARD) // previews come from the public WebP, never the original
                    ->multiple()
                    ->reorderable()
                    ->appendFiles()
                    ->maxFiles(Product::MAX_PHOTOS)
                    ->image()
                    ->acceptedFileTypes(ImageInspector::MIME_TYPES)
                    ->validationAttribute('عکس')
                    ->validationMessages([
                        'mimetypes' => 'فقط عکس JPEG، PNG یا WebP پذیرفته می‌شود.',
                        'image' => 'فقط عکس JPEG، PNG یا WebP پذیرفته می‌شود.',
                    ])
                    ->maxSize(intdiv(Product::PHOTO_MAX_BYTES, 1024))
                    ->rules([new ValidImage(Product::PHOTO_MAX_BYTES, Product::PHOTO_MAX_SIDE, Product::PHOTO_MIN_SIDE)])
                    ->panelLayout('grid'),
            ]);
    }

    private static function tireFields(): Fieldset
    {
        return Fieldset::make('سایز و مشخصات لاستیک')
            ->statePath('tire')
            ->columnSpanFull()
            ->columns(['default' => 2, 'md' => 4])
            ->visible(fn (Get $get, ?Product $record) => self::kind($get, $record, '../../') === CategoryKind::Tire)
            ->schema([
                TextInput::make('width')
                    ->label('پهنا')
                    ->required()
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(400)
                    ->live(onBlur: true)
                    ->helperText('میلی‌متر (مثل 90)، یا اینچ برای سایز اینچی (مثل 2.75)'),
                TextInput::make('aspect_ratio')
                    ->label('نسبت ابعاد')
                    ->integer()
                    ->minValue(20)
                    ->maxValue(100)
                    ->live(onBlur: true)
                    ->helperText('برای سایز اینچی خالی بماند'),
                TextInput::make('rim_diameter')
                    ->label('قطر رینگ (اینچ)')
                    ->required()
                    ->integer()
                    ->minValue(8)
                    ->maxValue(30)
                    ->live(onBlur: true),
                TextEntry::make('size_preview')
                    ->label('سایز')
                    ->state(fn (Get $get) => TireSize::format($get('width'), $get('aspect_ratio'), $get('rim_diameter')) ?? '—'),
                Select::make('position')
                    ->label('محل نصب')
                    ->options(self::enumOptions(TirePosition::class))
                    ->required(),
                Select::make('tube_type')
                    ->label('نوع')
                    ->options(self::enumOptions(TubeType::class))
                    ->required(),
                TextInput::make('load_index')
                    ->label('شاخص بار')
                    ->maxLength(5),
                TextInput::make('speed_rating')
                    ->label('شاخص سرعت')
                    ->maxLength(3),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['category', 'brand', ...Product::photosRelation()])
                ->withCount('variants')
                ->withMinActivePrice())
            ->defaultSort('id', 'desc')
            ->columns([
                SpatieMediaLibraryImageColumn::make('photo')
                    ->label('عکس')
                    ->collection(Product::PHOTOS)
                    ->conversion(Product::CARD)
                    ->limit(1),
                TextColumn::make('name')
                    ->label('نام')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('category.name')
                    ->label('دسته'),
                TextColumn::make('brand.name')
                    ->label('برند')
                    ->placeholder('—'),
                TextColumn::make('variants_count')
                    ->label('تنوع')
                    ->numeric(),
                TextColumn::make('min_price')
                    ->label('از قیمت (تومان)')
                    ->numeric()
                    ->placeholder('—'),
                IconColumn::make('is_active')
                    ->label('در فروشگاه')
                    ->boolean(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('وضعیت')
                    ->trueLabel('فعال')
                    ->falseLabel('بایگانی‌شده'),
                SelectFilter::make('kind')
                    ->label('نوع')
                    ->options(self::enumOptions(CategoryKind::class))
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereHas('category', fn (Builder $category) => $category->where('kind', $data['value']))
                        : $query),
            ])
            ->recordActions([
                EditAction::make(),
                self::archiveAction(),
            ]);
    }

    /**
     * Archive (B-4): hides the product from the store and keeps every row orders point to.
     * There is no delete: ProductPolicy refuses it for everyone.
     */
    public static function archiveAction(): Action
    {
        return Action::make('archive')
            ->label('بایگانی')
            ->icon(Heroicon::OutlinedArchiveBox)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (Product $record) => "بایگانی {$record->name}")
            ->modalDescription('محصول از سایت برداشته می‌شود ولی حذف نمی‌شود و سفارش‌های قبلی سالم می‌مانند. برای برگرداندن، «نمایش در فروشگاه» را در فرم روشن کنید.')
            ->modalSubmitActionLabel('بایگانی')
            ->authorize('archive')
            ->action(function (Product $record): void {
                app(ProductWriter::class)->archive($record);

                Notification::make()->title('محصول بایگانی شد.')->success()->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'create' => CreateProduct::route('/create'),
            'edit' => EditProduct::route('/{record}/edit'),
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function categoryOptions(?Product $record): array
    {
        return Category::query()
            ->with('parent')
            ->when($record, fn (Builder $query) => $query->where('kind', $record->category->kind))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Category $category) => [
                $category->id => ($category->parent ? $category->parent->name.' › ' : '').$category->name
                    .' ('.$category->kind->label().')',
            ])
            ->sort()
            ->all();
    }

    /**
     * @param  class-string<BackedEnum>  $enum
     * @return array<string, string>
     */
    private static function enumOptions(string $enum): array
    {
        return collect($enum::cases())->mapWithKeys(fn ($case) => [$case->value => $case->label()])->all();
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private static function variantTitle(array $state): string
    {
        $size = TireSize::format($state['tire']['width'] ?? null, $state['tire']['aspect_ratio'] ?? null, $state['tire']['rim_diameter'] ?? null);
        $title = $state['label'] ?: $size ?: (filled($state['volume_ml'] ?? null) ? $state['volume_ml'].' ml' : null) ?: ($state['sku'] ?? 'تنوع جدید');

        return empty($state['is_active']) ? "{$title} (بایگانی)" : $title;
    }
}
