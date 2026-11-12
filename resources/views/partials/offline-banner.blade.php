{{--
    Shown while the device has no connection. Readings and payments are saved on the server, so with
    no signal nothing is saved: the banner says so instead of leaving a silent "Saving…".
    Alpine (bundled with Livewire) listens to the browser's online/offline events.
--}}
<div x-data="{ online: navigator.onLine }" x-on:online.window="online = true" x-on:offline.window="online = false"
     x-show="! online" x-cloak role="alert"
     class="sticky top-0 z-40 border-b border-amber-300 bg-amber-100 px-4 py-2 text-center text-sm font-medium text-amber-900">
    No signal. Nothing is saved until the connection is back: keep this page open and press save again then.
</div>
