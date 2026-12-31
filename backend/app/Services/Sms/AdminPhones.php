<?php

namespace App\Services\Sms;

use App\Support\Formatting\IranianMobile;

/**
 * The shop's own numbers that hear about new orders (KAVENEGAR_ADMIN_PHONES, separated by
 * commas). Empty means nobody is texted. A mistyped number never stops the others.
 */
final readonly class AdminPhones
{
    /**
     * @param  list<string>  $valid  normalized, each once
     * @param  list<int>  $invalid  places in the list (from 1) that are not mobile numbers; never the text itself
     */
    private function __construct(public array $valid, public array $invalid) {}

    public static function fromConfig(): self
    {
        $entries = preg_split('/[,،]/u', (string) config('sms.admin_phones')) ?: [];
        $entries = array_values(array_filter(array_map(trim(...), $entries), fn (string $entry) => $entry !== ''));

        $valid = [];
        $invalid = [];

        foreach ($entries as $index => $entry) {
            $phone = IranianMobile::normalize($entry);
            $phone === null ? $invalid[] = $index + 1 : $valid[] = $phone;
        }

        return new self(array_values(array_unique($valid)), $invalid);
    }
}
