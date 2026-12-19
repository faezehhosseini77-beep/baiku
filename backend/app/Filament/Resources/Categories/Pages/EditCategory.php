<?php

namespace App\Filament\Resources\Categories\Pages;

use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Support\ServiceErrors;
use App\Services\Catalog\CategoryService;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditCategory extends EditRecord
{
    protected static string $resource = CategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(), // hidden unless CategoryPolicy::delete allows it
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return ServiceErrors::forForm(fn () => app(CategoryService::class)->update($record, $data));
    }
}
