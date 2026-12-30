<?php

namespace App\Filament\Support;

use App\Support\Formatting\Amount;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Text;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;

/**
 * An amount in toman that is hard to mistype: a comma after every three digits while typing, and
 * the amount in words under the field. Both run in the browser (partials/price-input); Persian
 * digits and pasted separators are accepted too.
 *
 * A text field, because a number field cannot show commas. The saved state is plain digits.
 */
class PriceInput extends TextInput
{
    public const MAX = 9_999_999_999;

    private ?string $note = null;

    /** A line under the amount in words (helperText() would take the place of the words). */
    public function note(string $note): static
    {
        $this->note = $note;

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->inputMode('numeric')
            ->autocomplete(false)
            // In the capture phase, so Livewire reads the formatted value.
            ->extraInputAttributes(['dir' => 'ltr', 'x-on:input.capture' => 'baikuPriceInput($el)'])
            ->formatStateUsing(fn (mixed $state) => is_numeric($state) ? number_format((int) $state) : $state)
            ->mutateStateForValidationUsing(self::plain(...))
            ->dehydrateStateUsing(self::plain(...))
            ->rule('integer')
            ->minValue(0)
            ->maxValue(self::MAX)
            // wire:ignore: Livewire would otherwise empty it on every update of the form.
            ->belowContent(fn (self $component) => array_filter([
                Text::make(new HtmlString(
                    '<span wire:ignore x-data x-text="baikuPriceWords($wire.$get('.e(Js::from($component->getStatePath())).'))" data-price-words></span>',
                ))->color('neutral')->weight('medium'),
                $component->note === null ? null : Text::make($component->note),
            ]));
    }

    private static function plain(mixed $state): mixed
    {
        return is_string($state) ? Amount::normalize($state) : $state;
    }
}
