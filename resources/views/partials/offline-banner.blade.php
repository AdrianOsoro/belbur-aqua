{{--
    Shown while the device has no connection. Most screens save on the server, so with no signal nothing is
    saved: the banner says so instead of leaving a silent "Saving…". The reading screen is the exception: it
    keeps readings on the phone and sends them later (resources/js/offline-readings.js), and the banner says that.
    Alpine (bundled with Livewire) listens to the browser's online/offline events.
--}}
<div x-data="{ online: navigator.onLine, keepsReadings: false }" x-init="keepsReadings = document.querySelector('[data-offline-panel]') !== null"
     x-on:online.window="online = true" x-on:offline.window="online = false; keepsReadings = document.querySelector('[data-offline-panel]') !== null"
     x-show="! online" x-cloak role="alert"
     class="sticky top-0 z-40 border-b border-amber-300 bg-amber-100 px-4 py-2 text-center text-sm font-medium text-amber-900">
    <span x-show="! keepsReadings">No signal. Nothing is saved until the connection is back: keep this page open and press save again then.</span>
    <span x-show="keepsReadings">No signal. Readings are kept on this phone and sent when the signal is back.</span>
</div>
