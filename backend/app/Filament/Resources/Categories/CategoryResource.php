<?php

namespace App\Filament\Resources\Categories;

use App\Enums\CategoryKind;
use App\Filament\Resources\Categories\Pages\CreateCategory;
use App\Filament\Resources\Categories\Pages\EditCategory;
use App\Filament\Resources\Categories\Pages\ListCategories;
use App\Models\Category;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Categories (B-9). Access: CategoryPolicy (staff view, admin edits). Saving: CategoryService only,
 * which also refuses a kind change once the category has products or subcategories.
 */
class CategoryResource extends Resource
{
    protected static ?string $model = Category::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|UnitEnum|null $navigationGroup = 'کاتالوگ';

    protected static ?int $navigationSort = 20;

    protected static ?string $modelLabel = 'دسته';

    protected static ?string $pluralModelLabel = 'دسته‌ها';

    protected static ?string $recordTitleAttribute = 'name';

    /** A kind that the service would refuse to change: the form shows it fixed. */
    public static function kindIsLocked(?Category $record): bool
    {
        return $record !== null && ($record->products()->exists() || $record->children()->exists());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('نام')
                    ->required()
                    ->maxLength(255),
                TextInput::make('slug')
                    ->label('نامک (slug)')
                    ->helperText('در آدرس صفحه دیده می‌شود: فقط حروف انگلیسی کوچک، عدد و خط تیره، مثل tires.')
                    ->required()
                    ->maxLength(255)
                    ->rule('alpha_dash:ascii') // without ascii, Persian letters pass too
                    ->unique(ignoreRecord: true),
                Select::make('parent_id')
                    ->label('دستهٔ والد')
                    ->placeholder('بدون والد (دستهٔ اصلی)')
                    ->relationship(
                        'parent',
                        'name',
                        fn (Builder $query, ?Category $record) => $query->whereNull('parent_id')
                            ->when($record, fn (Builder $q) => $q->whereKeyNot($record->getKey())),
                    )
                    ->disabled(fn (?Category $record) => $record?->children()->exists() ?? false)
                    ->helperText(fn (?Category $record) => $record?->children()->exists()
                        ? 'این دسته زیردسته دارد و خودش نمی‌تواند زیردسته شود (حداکثر دو سطح).'
                        : 'زیردسته نوع دستهٔ والد را می‌گیرد.')
                    ->live(),
                Select::make('kind')
                    ->label('نوع')
                    ->options(collect(CategoryKind::cases())->mapWithKeys(fn (CategoryKind $kind) => [$kind->value => $kind->label()]))
                    ->required(fn (Get $get) => blank($get('parent_id')))
                    ->disabled(fn (Get $get, ?Category $record) => filled($get('parent_id')) || static::kindIsLocked($record))
                    ->helperText(fn (?Category $record) => static::kindIsLocked($record)
                        ? 'این دسته محصول یا زیردسته دارد، پس نوع آن قابل تغییر نیست.'
                        : 'فیلترها و مشخصات محصولات بر اساس نوع دسته است.'),
                TextInput::make('sort_order')
                    ->label('ترتیب')
                    ->integer()
                    ->minValue(0)
                    ->default(0)
                    ->required(),
                Toggle::make('is_active')
                    ->label('فعال (در سایت دیده می‌شود)')
                    ->default(true),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('parent')->withCount(['products', 'children']))
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name')->label('نام')->searchable(),
                TextColumn::make('slug')->label('نامک')->searchable(),
                TextColumn::make('kind')->label('نوع')->formatStateUsing(fn (CategoryKind $state) => $state->label()),
                TextColumn::make('parent.name')->label('والد')->placeholder('—'),
                TextColumn::make('products_count')->label('محصولات')->numeric(),
                TextColumn::make('sort_order')->label('ترتیب')->sortable(),
                IconColumn::make('is_active')->label('فعال')->boolean(),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCategories::route('/'),
            'create' => CreateCategory::route('/create'),
            'edit' => EditCategory::route('/{record}/edit'),
        ];
    }
}
