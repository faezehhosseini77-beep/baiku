<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\Actions\OrderStatusActions;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...OrderStatusActions::all(),
            Action::make('print')
                ->label('چاپ')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->visible(fn (Order $record) => auth()->user()?->can('print', $record) ?? false)
                ->url(fn (Order $record) => route('filament.admin.orders.print', $record))
                ->openUrlInNewTab(),
        ];
    }
}
