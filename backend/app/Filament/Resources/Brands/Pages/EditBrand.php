<?php

namespace App\Filament\Resources\Brands\Pages;

use App\Filament\Resources\Brands\BrandResource;
use App\Filament\Support\ServiceErrors;
use App\Services\Catalog\BrandService;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditBrand extends EditRecord
{
    protected static string $resource = BrandResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(), // hidden unless BrandPolicy::delete allows it
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return ServiceErrors::forForm(fn () => app(BrandService::class)->update($record, $data));
    }
}
