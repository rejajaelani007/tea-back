<?php

namespace App\Shared;

use App\Modules\HRIS\Reimbursement\ReimbursementFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Validated uploads stored in the database-backed private file store (the hosted runtime has no
 * persistent disk). The content is inspected, not just the extension, so a renamed file is refused.
 */
class Uploads
{
    public const MAX_KB = 5120;

    /**
     * Checks one upload and returns its metadata and bytes. $pdf allows PDF documents besides JPEG/PNG photos.
     * Throws a validation error on $field when the file is not acceptable.
     */
    public static function inspect(UploadedFile $file, string $field, bool $pdf = false): array
    {
        $fail = fn (string $message) => throw ValidationException::withMessages([$field => $message]);
        if (!$file->isValid()) $fail('File gagal diunggah. Coba kirim ulang.');
        if ($file->getSize() > self::MAX_KB * 1024) $fail('Ukuran file maksimal '.(self::MAX_KB / 1024).' MB.');
        $bytes = $file->getContent();
        if ($pdf && str_starts_with($bytes, '%PDF-')) {
            return ['bytes' => $bytes, 'mime' => 'application/pdf', 'extension' => 'pdf', 'width' => null, 'height' => null];
        }
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true))
            $fail($pdf ? 'Lampiran harus foto JPEG/PNG atau dokumen PDF.' : 'Foto harus berformat JPEG atau PNG.');
        if ($info[0] < 200 || $info[1] < 200 || $info[0] > 12000 || $info[1] > 12000)
            $fail('Foto terlalu kecil atau terlalu besar (minimal 200 piksel per sisi).');
        $png = $info[2] === IMAGETYPE_PNG;
        return ['bytes' => $bytes, 'mime' => $png ? 'image/png' : 'image/jpeg', 'extension' => $png ? 'png' : 'jpg', 'width' => $info[0], 'height' => $info[1]];
    }

    /** Stores inspected bytes under $path (without extension) and returns the stored key. */
    public static function store(string $path, array $file): string
    {
        return ReimbursementFiles::put($path.'.'.$file['extension'], $file['bytes']);
    }

    public static function read(string $key): string
    {
        return ReimbursementFiles::read($key);
    }

    public static function delete(string $key): void
    {
        ReimbursementFiles::delete($key);
    }

    /** Response headers for serving a stored private file inline. */
    public static function headers(string $mime, string $name): array
    {
        return ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="'.$name.'"'];
    }
}
