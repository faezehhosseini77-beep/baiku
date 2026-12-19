<?php

namespace App\Filament\Support;

use Closure;
use Illuminate\Validation\ValidationException;

/**
 * Panel pages save only through the catalog services, which throw ValidationException with
 * plain field keys ('kind'). Filament forms keep their state under 'data', so the keys are
 * moved to 'data.kind' to show each message under its own field.
 */
class ServiceErrors
{
    /**
     * @template T
     *
     * @param  Closure(): T  $save
     * @return T
     */
    public static function forForm(Closure $save, string $statePath = 'data'): mixed
    {
        try {
            return $save();
        } catch (ValidationException $exception) {
            $messages = [];
            foreach ($exception->errors() as $field => $fieldMessages) {
                $messages["{$statePath}.{$field}"] = $fieldMessages;
            }

            throw ValidationException::withMessages($messages);
        }
    }
}
