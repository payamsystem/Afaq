/* Afaq interactive night atmosphere — lightweight pointer-reactive ambient layers. */
(function () {
    'use strict';

    const root = document.documentElement;
    const blobs = Array.from(document.querySelectorAll('.auth-blob'));
    const reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    if (!blobs.length || reducedMotion) return;

    let frame = 0;
    let pointerX = 0;
    let pointerY = 0;

    function applyPointer() {
        frame = 0;
        blobs.forEach(function (blob, index) {
            const depth = [0.035, -0.055, 0.075][index] || 0.04;
            blob.style.translate = (pointerX * depth).toFixed(1) + 'px ' + (pointerY * depth).toFixed(1) + 'px';
        });
    }

    document.addEventListener('pointermove', function (event) {
        pointerX = event.clientX - window.innerWidth / 2;
        pointerY = event.clientY - window.innerHeight / 2;
        if (!frame) frame = window.requestAnimationFrame(applyPointer);
    }, { passive: true });

    document.addEventListener('pointerleave', function () {
        pointerX = 0;
        pointerY = 0;
        if (!frame) frame = window.requestAnimationFrame(applyPointer);
    });

    window.addEventListener('blur', function () {
        pointerX = 0;
        pointerY = 0;
        if (!frame) frame = window.requestAnimationFrame(applyPointer);
    });
})();
