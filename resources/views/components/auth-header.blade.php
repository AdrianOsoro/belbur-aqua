@props([
    'title',
    'description',
])

<div class="flex w-full flex-col text-center">
    {{-- Navy and semibold like every other page heading: the starter kit's grey, light heading made sign-in the one page that looked unbranded. --}}
    <flux:heading size="xl" level="1" class="font-semibold text-ink!">{{ $title }}</flux:heading>
    <flux:subheading>{{ $description }}</flux:subheading>
</div>
