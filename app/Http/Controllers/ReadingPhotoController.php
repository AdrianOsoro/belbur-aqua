<?php

namespace App\Http\Controllers;

use App\Models\MeterReading;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Serves the meter photo kept with a reading to signed-in staff (the route requires record-readings). */
class ReadingPhotoController extends Controller
{
    public function __invoke(MeterReading $reading): StreamedResponse
    {
        $disk = Storage::disk('reading-photos');
        abort_unless($reading->photo_path !== null && $disk->exists($reading->photo_path), 404);

        return $disk->response($reading->photo_path, 'reading-'.$reading->id.'.'.pathinfo($reading->photo_path, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
