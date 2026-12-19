<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductFormData;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Services\Catalog\ProductWriter;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ProductResource::archiveAction()
                ->after(fn () => $this->fillForm()),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Product $product */
        $product = $this->getRecord();

        return ProductFormData::fromProduct($product);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Product $record */
        try {
            return app(ProductWriter::class)->update($record, ProductFormData::toPayload($data, $record));
        } catch (ValidationException $exception) {
            // $data is the dehydrated state (a list); the form's own keys are the repeater UUIDs.
            throw ProductFormData::mapErrors($exception, $this->data ?? []);
        }
    }
}
