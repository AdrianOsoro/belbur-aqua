<?php

namespace App\Http\Controllers;

use App\Models\SourceReading;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Serves the photo kept with a source meter reading to signed-in staff (the route requires record-readings). */
class SourceReadingPhotoController extends Controller
{
    public function __invoke(SourceReading $sourceReading): StreamedResponse
    {
        $disk = Storage::disk('reading-photos');
        abort_unless($sourceReading->photo_path !== null && $disk->exists($sourceReading->photo_path), 404);

        return $disk->response($sourceReading->photo_path, 'source-reading-'.$sourceReading->id.'.'.pathinfo($sourceReading->photo_path, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
