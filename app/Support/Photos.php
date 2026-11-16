<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** Meter and job photos, kept on the private reading-photos disk (served only to signed-in staff). */
final class Photos
{
    /**
     * Stores an uploaded photo under the folder given and returns its path on the disk. A photo that could not be
     * written (disk full, permissions) is refused, so nothing is saved pointing at a photo that is not there.
     */
    public static function store(UploadedFile $photo, string $folder, string $field = 'photo'): string
    {
        $path = $photo->store($folder, 'reading-photos');
        if ($path === false) {
            throw ValidationException::withMessages([$field => 'The photo could not be saved. Try again; if it keeps failing, tell an administrator.']);
        }

        return $path;
    }
}
