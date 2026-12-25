<?php

namespace App\Filament\Resources\Orders\Actions;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Orders\InvalidOrderTransition;
use App\Services\Orders\OrderStatusChanger;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

/**
 * One button per status an order may move to. A button is shown only for an allowed
 * transition (OrderStatus::staffCanMoveTo) and only to someone OrderPolicy::changeStatus allows; Filament
 * refuses to run a hidden action, and OrderStatusChanger checks the transition again under a
 * row lock, so a stale page (someone else already moved the order) gets an error, not a change.
 */
final class OrderStatusActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        return array_map(self::to(...), [OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Delivered, OrderStatus::Cancelled]);
    }

    public static function to(OrderStatus $status): Action
    {
        $cancel = $status === OrderStatus::Cancelled;

        return Action::make('status_'.$status->value)
            ->label($status->actionLabel())
            ->color($cancel ? 'danger' : 'success')
            ->visible(fn (Order $record) => $record->status->staffCanMoveTo($status) && (auth()->user()?->can('changeStatus', $record) ?? false))
            ->requiresConfirmation()
            ->modalHeading(fn (Order $record) => $status->actionLabel().' — '.$record->order_number)
            ->modalDescription(fn (Order $record) => $cancel
                ? 'سفارش لغو می‌شود و موجودی همهٔ اقلامش برمی‌گردد. این کار برگشت‌پذیر نیست.'
                    .($record->paid_at !== null ? ' این سفارش پرداخت شده است: بازگشت وجه خودکار نیست و باید از پنل درگاه انجام شود.' : '')
                : 'وضعیت سفارش به «'.$status->label().'» تغییر می‌کند.')
            ->modalSubmitActionLabel($status->actionLabel())
            ->modalCancelActionLabel('انصراف') // not «لغو», right next to «لغو سفارش»
            ->action(function (Order $record, ViewRecord $livewire) use ($status) {
                try {
                    $livewire->record = app(OrderStatusChanger::class)->change($record, $status);
                } catch (InvalidOrderTransition $exception) {
                    $livewire->record = $record->fresh();
                    Notification::make()->danger()->title('وضعیت تغییر نکرد')->body($exception->getMessage())->send();

                    return;
                }

                Notification::make()->success()->title('وضعیت سفارش «'.$status->label().'» شد.')->send();
            });
    }
}
