<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use App\Support\Formatting\Toman;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * The fixed shipping fee (D12, stage 7-6). Admin only: staff do not see it in the menu and get
 * a 403 on the address and on every Livewire request (canAccess is checked on mount and
 * hydrate). Cart quotes and new orders read it from Setting::shippingFee(); orders already
 * placed keep the fee they were placed with.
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

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function mount(): void
    {
        $this->form->fill(['shipping_fee' => Setting::shippingFee()]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                TextInput::make('shipping_fee')
                    ->label('هزینهٔ ثابت ارسال (تومان)')
                    ->helperText('برای همهٔ سفارش‌های تازه. صفر یعنی ارسال رایگان. سفارش‌های ثبت‌شده تغییر نمی‌کنند.')
                    ->integer()
                    ->required()
                    ->minValue(0)
                    ->maxValue(self::MAX_FEE)
                    ->suffix('تومان')
                    ->validationMessages([
                        'required' => 'هزینهٔ ارسال را وارد کنید.',
                        'integer' => 'هزینهٔ ارسال باید عدد صحیح باشد.',
                        'min' => 'هزینهٔ ارسال نمی‌تواند منفی باشد.',
                        'max' => 'هزینهٔ ارسال حداکثر '.Toman::format(self::MAX_FEE).' است.',
                    ]),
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

        $fee = (int) $this->form->getState()['shipping_fee'];
        Setting::put(Setting::SHIPPING_FEE, (string) $fee);

        Notification::make()->success()->title('هزینهٔ ارسال '.Toman::format($fee).' شد.')->send();
    }
}
