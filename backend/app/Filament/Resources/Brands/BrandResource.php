<?php

namespace App\Filament\Resources\Brands;

use App\Filament\Resources\Brands\Pages\CreateBrand;
use App\Filament\Resources\Brands\Pages\EditBrand;
use App\Filament\Resources\Brands\Pages\ListBrands;
use App\Models\Brand;
use App\Support\Media\ImageInspector;
use App\Support\Media\MediaDisks;
use App\Support\Media\ValidImage;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Brands (B-9). Access: BrandPolicy (staff view, admin edits). Saving: BrandService only.
 * The logo is a Media Library upload: the original stays on the private media-originals disk,
 * the site only gets the re-encoded WebP conversion under /uploads.
 */
class BrandResource extends Resource
{
    protected static ?string $model = Brand::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|UnitEnum|null $navigationGroup = 'کاتالوگ';

    protected static ?int $navigationSort = 30;

    protected static ?string $modelLabel = 'برند';

    protected static ?string $pluralModelLabel = 'برندها';

    protected static ?string $recordTitleAttribute = 'name';

    public const LOGO_MAX_KB = 2048;

    public const LOGO_MAX_PIXELS = 4000;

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
                    ->helperText('فقط حروف انگلیسی کوچک، عدد و خط تیره، مثل michelin.')
                    ->required()
                    ->maxLength(255)
                    ->rule('alpha_dash:ascii') // without ascii, Persian letters pass too
                    ->unique(ignoreRecord: true),
                Toggle::make('is_active')
                    ->label('فعال')
                    ->default(true),
                SpatieMediaLibraryFileUpload::make('logo')
                    ->label('لوگو')
                    ->helperText('JPEG، PNG یا WebP، حداکثر ۲ مگابایت و ۴۰۰۰ پیکسل. در سایت نسخهٔ WebP بازسازی‌شده نمایش داده می‌شود.')
                    ->collection(Brand::LOGO)
                    // Filament would otherwise pass its own default disk ('local'), which overrides the
                    // Media Library config; MediaDisks also refuses any other disk (see AppServiceProvider).
                    ->disk(MediaDisks::ORIGINALS)
                    ->conversionsDisk(MediaDisks::PUBLIC)
                    ->visibility('private')
                    ->conversion(Brand::LOGO) // preview from the public WebP; the original is never served
                    ->image()
                    ->acceptedFileTypes(ImageInspector::MIME_TYPES)
                    ->validationAttribute('لوگو')
                    ->validationMessages([
                        'mimetypes' => 'فقط عکس JPEG، PNG یا WebP پذیرفته می‌شود.',
                        'image' => 'فقط عکس JPEG، PNG یا WebP پذیرفته می‌شود.',
                    ])
                    ->maxSize(self::LOGO_MAX_KB)
                    ->rules([new ValidImage(self::LOGO_MAX_KB * 1024, self::LOGO_MAX_PIXELS)])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount('products'))
            ->defaultSort('name')
            ->columns([
                SpatieMediaLibraryImageColumn::make('logo')->label('لوگو')->collection(Brand::LOGO)->conversion(Brand::LOGO),
                TextColumn::make('name')->label('نام')->searchable()->sortable(),
                TextColumn::make('slug')->label('نامک')->searchable(),
                TextColumn::make('products_count')->label('محصولات')->numeric(),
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
            'index' => ListBrands::route('/'),
            'create' => CreateBrand::route('/create'),
            'edit' => EditBrand::route('/{record}/edit'),
        ];
    }
}
