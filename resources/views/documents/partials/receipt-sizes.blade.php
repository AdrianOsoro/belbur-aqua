{{-- The receipt paper switch: A4 for the office printer, small for an 80 mm receipt printer (remembered). --}}
<span class="sizes" role="group" aria-label="Receipt size">
    <a href="{{ request()->fullUrlWithQuery(['size' => 'a4']) }}" @if ($size === 'a4') aria-current="true" @endif>A4</a>
    <a href="{{ request()->fullUrlWithQuery(['size' => 'small']) }}" @if ($size === 'small') aria-current="true" @endif>Small (80 mm)</a>
</span>
