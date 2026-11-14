{{-- Toasts: short confirmations from Livewire (dispatch('toast', message: ..., type: ...)), for every layout. --}}
<style>
    .ba-toast-container {
        position: fixed;
        top: 20px;
        right: 20px;
        z-index: 70;
        display: flex;
        flex-direction: column;
        gap: 8px;
        pointer-events: none;
    }

    .ba-toast {
        pointer-events: auto;
        min-width: 240px;
        max-width: 360px;
        padding: 12px 16px;
        border-radius: 10px;
        font-size: 13px;
        font-weight: 500;
        color: #ffffff;
        background: #111827;
        box-shadow: 0 10px 30px rgba(15, 23, 42, 0.25);
        opacity: 0;
        transform: translateY(-8px);
        transition: opacity 0.2s ease, transform 0.2s ease;
    }

    .ba-toast.is-visible {
        opacity: 1;
        transform: translateY(0);
    }

    .ba-toast--success { background: #166534; }
    .ba-toast--error { background: #b91c1c; }
    .ba-toast--warning { background: #a16207; }
    .ba-toast--info { background: #1e40af; }

    @media (max-width: 640px) {
        .ba-toast-container { left: 16px; right: 16px; top: 12px; }
        .ba-toast { min-width: 0; max-width: none; }
    }
</style>
<div id="ba-toast-container" class="ba-toast-container" aria-live="polite"></div>
<script>
    (function () {
        const container = document.getElementById('ba-toast-container');
        window.baToast = function (message, type) {
            type = type || 'success';
            const toast = document.createElement('div');
            toast.className = 'ba-toast ba-toast--' + type;
            toast.textContent = message;
            container.appendChild(toast);
            requestAnimationFrame(() => toast.classList.add('is-visible'));
            setTimeout(() => {
                toast.classList.remove('is-visible');
                setTimeout(() => toast.remove(), 250);
            }, 3200);
        };

        document.addEventListener('livewire:init', () => {
            Livewire.on('toast', (payload) => {
                const data = Array.isArray(payload) ? payload[0] : payload;
                window.baToast(data.message || data, data.type || 'success');
            });
        });
    })();
</script>
