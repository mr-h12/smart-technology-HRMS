<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Application;

use finfo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The employee's drawn signature on an early-leave permission (owner, 2026-12-06): a PNG drawn on screen, sent as a data URL. It is
 * checked to be a real, small PNG, then kept as a private file.
 */
final class PermissionSignatures
{
    /** A drawn signature is a few kilobytes; this is far above that. */
    public const MAX_BYTES = 300_000;

    private const MAX_PIXELS = 2_000_000;

    private const DIRECTORY = 'permission-signatures';

    /** @return array{path: string, checksum: string} */
    public function store(string $dataUrl): array
    {
        $bytes = self::png($dataUrl);
        $path = self::DIRECTORY.'/'.Str::uuid7().'.png';
        if (! Storage::disk('local')->put($path, $bytes)) {
            throw new RuntimeException('Signature storage unavailable.');
        }

        return ['path' => $path, 'checksum' => hash('sha256', $bytes)];
    }

    /** Takes back a stored file whose row was not written. */
    public function discard(string $path): void
    {
        Storage::disk('local')->delete($path);
    }

    /** The stored PNG's bytes, or an error when the file is missing or changed. */
    public static function read(string $path, string $checksum): string
    {
        $bytes = Storage::disk('local')->get($path);
        if ($bytes === null || ! hash_equals($checksum, hash('sha256', $bytes))) {
            throw new RuntimeException('Signature file unavailable.');
        }

        return $bytes;
    }

    private static function png(string $dataUrl): string
    {
        $fail = fn () => ValidationException::withMessages(['signature' => __('attendance.signature_invalid')]);
        if (! str_starts_with($dataUrl, 'data:image/png;base64,')) {
            throw $fail();
        }
        $bytes = base64_decode(substr($dataUrl, 22), true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw $fail();
        }
        if ((new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== 'image/png') {
            throw $fail();
        }
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size['mime'] !== 'image/png' || $size[0] < 1 || $size[1] < 1 || $size[0] > intdiv(self::MAX_PIXELS, $size[1])) {
            throw $fail();
        }
        if (@imagecreatefromstring($bytes) === false) {
            throw $fail();
        }

        return $bytes;
    }
}
