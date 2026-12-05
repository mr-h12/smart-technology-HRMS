<?php

declare(strict_types=1);

namespace App\Modules\Pdf\Infrastructure;

use RuntimeException;

/** Fonts and images inlined as data URLs: the renderer blocks every network request. */
final class FilePdfAssets
{
    /** @param string $path relative to resources/pdf, e.g. `fonts/…` or `letterhead/…` */
    public static function asset(string $path, string $mime): string
    {
        $bytes = file_get_contents(resource_path("pdf/{$path}"));
        if ($bytes === false) {
            throw new RuntimeException('Form asset unavailable.');
        }

        return self::dataUrl($mime, $bytes);
    }

    /** @return array{markaziArabic: string, markaziLatin: string, carlito: string} the page shell's three fonts, by the variable its `@font-face` reads */
    public static function fonts(): array
    {
        return [
            'markaziArabic' => self::asset('fonts/markazi-text-arabic-700-normal.woff2', 'font/woff2'),
            'markaziLatin' => self::asset('fonts/markazi-text-latin-700-normal.woff2', 'font/woff2'),
            'carlito' => self::asset('fonts/Carlito-Bold.ttf', 'font/ttf'),
        ];
    }

    public static function dataUrl(string $mime, string $bytes): string
    {
        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }
}
