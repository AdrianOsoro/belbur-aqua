/**
 * Shrink a meter photo in the browser before it is uploaded over mobile data: at most 1600 px on the
 * long side, JPEG at 80% (a 4–8 MB phone photo becomes about 300 KB and the dial stays readable).
 * Small files, and anything the browser cannot draw, are returned unchanged.
 */
window.belburShrinkPhoto = async function (file, maxSide = 1600, quality = 0.8) {
    if (!file || !file.type.startsWith('image/') || file.size < 600 * 1024 || typeof createImageBitmap !== 'function') {
        return file;
    }
    const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
    const scale = Math.min(1, maxSide / Math.max(bitmap.width, bitmap.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.round(bitmap.width * scale);
    canvas.height = Math.round(bitmap.height * scale);
    canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    bitmap.close();
    const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
    if (!blob || blob.size >= file.size) {
        return file;
    }

    return new File([blob], (file.name.replace(/\.[^.]+$/, '') || 'meter') + '.jpg', { type: 'image/jpeg' });
};

/**
 * When a dialog opens, put keyboard focus inside it: the first field, or the first button (in a
 * confirmation that is "Go back", the safe choice). Focus otherwise stayed on the page behind, so
 * Tab and screen readers started from the wrong place.
 */
const belburFocusDialog = (dialog) => {
    requestAnimationFrame(() => {
        if (!dialog.open || dialog.contains(document.activeElement)) {
            return;
        }
        const target = dialog.querySelector('[autofocus]')
            ?? dialog.querySelector('input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled])')
            ?? dialog.querySelector('button:not([disabled]), a[href]');
        target?.focus({ preventScroll: true });
    });
};

new MutationObserver((mutations) => {
    for (const mutation of mutations) {
        if (mutation.target instanceof HTMLDialogElement && mutation.target.open) {
            belburFocusDialog(mutation.target);
        }
    }
}).observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['open'] });
