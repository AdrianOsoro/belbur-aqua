{{-- Light only: most screens are designed for light, and a phone in dark mode (or an earlier "Dark"
     choice) would otherwise give white cards on a dark background. Runs before the page is drawn. --}}
<script>
    try { window.localStorage.setItem('flux.appearance', 'light'); } catch (e) {}
    document.documentElement.classList.remove('dark');
    if (window.Flux && window.Flux.applyAppearance) { window.Flux.applyAppearance('light'); }
</script>
