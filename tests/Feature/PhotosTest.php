<?php

use App\Support\Photos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

it('stores a photo on the private photo disk and returns its path', function () {
    Storage::fake('reading-photos');

    $path = Photos::store(UploadedFile::fake()->image('meter.jpg'), '2026/11');

    expect($path)->toStartWith('2026/11/');
    Storage::disk('reading-photos')->assertExists($path);
});

it('refuses a photo that could not be written instead of saving an empty path', function () {
    $photo = Mockery::mock(UploadedFile::class);
    $photo->shouldReceive('store')->once()->with('jobs/2026/11', 'reading-photos')->andReturn(false);

    expect(fn () => Photos::store($photo, 'jobs/2026/11'))
        ->toThrow(ValidationException::class, 'The photo could not be saved.');
});
