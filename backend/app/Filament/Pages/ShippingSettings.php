<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use App\Support\Formatting\Amount;
use App\Support\Formatting\Toman;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * The prices of پست پیشتاز, for Tehran and for other cities. Every other method adds 0 to the
 * order (ShippingMethod), so it has no field here. Admin only: staff do not see it in the menu and get
 * a 403 on the address and on every Livewire request (canAccess is checked on mount and
 * hydrate). Cart quotes and new orders read them through ShippingRates; orders
 * already placed keep the shipping they were placed with.
 *
 * The fields are text with inputMode numeric (no arrows). Persian digits and separators are
 * converted while typing, and again on save.
 *
 * @property-read Schema $form
 */
class ShippingSettings extends Page
{
    public const MAX_FEE = 100_000_000;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|UnitEnum|null $navigationGroup = 'تنظیمات';

    protected static ?string $navigationLabel = 'هزینهٔ ارسال';

    protected static ?string $title = 'هزینهٔ ارسال';

    protected static ?string $slug = 'settings/shipping';

    /** The settings on this page, by form field. */
    private const FIELDS = [Setting::SHIPPING_POST_TEHRAN, Setting::SHIPPING_POST_OTHER];

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function mount(): void
    {
        $this->form->fill(array_combine(self::FIELDS, array_map(Setting::amount(...), self::FIELDS)));
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('شهر تهران')
                    ->description('پیک فوری (پس‌کرایه)، پست پیشتاز، تیپاکس (پس‌کرایه) و تحویل حضوری. فقط پست پیشتاز به مبلغ سفارش اضافه می‌شود.')
                    ->schema([self::amountInput(Setting::SHIPPING_POST_TEHRAN, 'پست پیشتاز به تهران (تومان)')]),
                Section::make('شهرهای دیگر')
                    ->description('پست پیشتاز و تیپاکس (پس‌کرایه). فقط پست پیشتاز به مبلغ سفارش اضافه می‌شود.')
                    ->schema([self::amountInput(Setting::SHIPPING_POST_OTHER, 'پست پیشتاز به شهرهای دیگر (تومان)')]),
            ]);
    }

    private static function amountInput(string $name, string $label): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->helperText('فقط برای سفارش‌های تازه؛ سفارش‌های ثبت‌شده تغییر نمی‌کنند.')
            ->inputMode('numeric')
            ->autocomplete(false)
            ->extraInputAttributes([
                'dir' => 'ltr',
                // In the capture phase, so Livewire reads the converted value.
                'x-on:input.capture' => <<<'JS'
                    const clean = $el.value
                        .replace(/[۰-۹]/g, (d) => d.charCodeAt(0) - 0x06F0)
                        .replace(/[٠-٩]/g, (d) => d.charCodeAt(0) - 0x0660)
                        .replace(/[\s,،٬]/g, '');
                    if (clean !== $el.value) $el.value = clean;
                    JS,
            ])
            ->required()
            ->rules(['bail', 'regex:/^\d{1,12}$/', 'integer', 'max:'.self::MAX_FEE])
            ->suffix('تومان')
            ->validationMessages([
                'required' => 'مبلغ را وارد کنید (صفر یعنی رایگان).',
                'regex' => 'مبلغ باید فقط عدد باشد، بدون اعشار و منفی.',
                'max' => 'مبلغ حداکثر '.Toman::format(self::MAX_FEE).' است.',
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label('ذخیره')->submit('save'),
                    ]),
                ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403); // also checked on hydrate; kept next to the write

        foreach (self::FIELDS as $field) {
            $value = $this->data[$field] ?? null;
            $this->data[$field] = is_scalar($value) ? Amount::normalize((string) $value) : null;
        }

        $state = $this->form->getState();
        foreach (self::FIELDS as $field) {
            Setting::put($field, (string) (int) $state[$field]);
        }

        Notification::make()->success()
            ->title('هزینهٔ ارسال ذخیره شد.')
            ->body('پست پیشتاز: تهران '.Toman::format((int) $state[Setting::SHIPPING_POST_TEHRAN])
                .'، شهرهای دیگر '.Toman::format((int) $state[Setting::SHIPPING_POST_OTHER]).'.')
            ->send();
    }
}
