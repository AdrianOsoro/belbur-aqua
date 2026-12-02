<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />

<title>
    {{ filled($title ?? null) ? $title.' - '.config('app.name', 'Laravel') : config('app.name', 'Laravel') }}
</title>

<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="icon" href="/images/brand/mark.png" type="image/png" sizes="256x256">
<meta name="theme-color" content="#0b1a3a">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
{{-- Agents can add the app to their phone's home screen; with public/sw.js it opens on the reading screen with no signal. --}}
<link rel="manifest" href="/manifest.webmanifest">

@vite(['resources/css/app.css', 'resources/js/app.js'])
@fluxAppearance
@include('partials.force-light')
