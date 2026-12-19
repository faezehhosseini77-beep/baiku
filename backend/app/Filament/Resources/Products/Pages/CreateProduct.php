<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductFormData;
use App\Filament\Resources\Products\ProductResource;
use App\Services\Catalog\ProductWriter;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateProduct extends CreateRecord
{
    protected static string $resource = ProductResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(ProductWriter::class)->create(ProductFormData::toPayload($data));
        } catch (ValidationException $exception) {
            // $data is the dehydrated state (a list); the form's own keys are the repeater UUIDs.
            throw ProductFormData::mapErrors($exception, $this->data ?? []);
        }
    }
}
