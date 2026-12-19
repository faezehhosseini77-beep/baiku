<?php

namespace App\Filament\Support;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

/**
 * Filament's default avatar is an <img> from ui-avatars.com with the user's name in the URL,
 * which sends every panel user's name to a third party. This draws the initials as an inline
 * SVG instead, so nothing leaves the server.
 */
class LocalAvatarProvider implements AvatarProvider
{
    public function get(Model $record): string
    {
        $name = trim((string) Filament::getNameForDefaultAvatar($record));
        $words = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = implode(' ', array_map(fn (string $word) => mb_substr($word, 0, 1), array_slice($words, 0, 2)));

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">'
            .'<rect width="64" height="64" fill="#09090b"/>'
            .'<text x="32" y="38" font-family="sans-serif" font-size="22" fill="#ffffff" text-anchor="middle">'
            .htmlspecialchars($initials === '' ? '؟' : $initials, ENT_XML1 | ENT_QUOTES, 'UTF-8')
            .'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
