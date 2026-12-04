(() => {
    'use strict';

    const carousel = document.querySelector('[data-home-hero]');
    if (!carousel || carousel.dataset.heroReady === 'true') {
        return;
    }

    const slides = Array.from(carousel.querySelectorAll('.slide'));
    const dots = Array.from(carousel.querySelectorAll('[data-hero-dot]'));
    const controls = carousel.querySelector('.home-hero-controls');
    const rotation = carousel.querySelector('[data-hero-rotation]');
    const previous = carousel.querySelector('[data-hero-previous]');
    const next = carousel.querySelector('[data-hero-next]');
    const status = carousel.querySelector('[data-hero-status]');
    if (slides.length < 2 || dots.length !== slides.length || !controls || !rotation || !previous || !next || !status) {
        return;
    }

    carousel.dataset.heroReady = 'true';
    const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const imagePromises = new Map();
    let activeIndex = 0;
    let timer = null;
    let fadeTimer = null;
    let requestId = 0;
    let imagesReady = false;
    let rotationPaused = false;
    let hovered = carousel.matches(':hover');
    let focused = carousel.contains(document.activeElement);

    const mayRotate = () => imagesReady && !rotationPaused && !motion.matches && !hovered && !focused && !document.hidden;

    function stopTimer() {
        window.clearTimeout(timer);
        timer = null;
    }

    function scheduleRotation() {
        stopTimer();
        if (mayRotate()) {
            timer = window.setTimeout(() => {
                timer = null;
                showSlide(activeIndex + 1, false);
            }, 3500);
        }
    }
    // Load and decode before swapping; retain the current slide on a failed image.
    function prepareImage(index) {
        if (!imagePromises.has(index)) {
            const img = slides[index].querySelector('img');
            imagePromises.set(index, (async () => {
                if (!img) {
                    return false;
                }
                img.loading = 'eager';
                if (!img.complete) {
                    await new Promise((resolve) => {
                        const done = () => {
                            img.removeEventListener('load', done);
                            img.removeEventListener('error', done);
                            resolve();
                        };
                        img.addEventListener('load', done);
                        img.addEventListener('error', done);
                    });
                }
                if (!img.naturalWidth) {
                    return false;
                }
                if (typeof img.decode === 'function') {
                    try {
                        await img.decode();
                    } catch (error) {
                        return false;
                    }
                }
                return true;
            })());
        }
        return imagePromises.get(index);
    }

    async function showSlide(index, manual) {
        const target = (index + slides.length) % slides.length;
        const thisRequest = ++requestId;
        stopTimer();
        const ready = await prepareImage(target);
        if (thisRequest !== requestId) {
            return;
        }
        if (!manual && !mayRotate()) {
            scheduleRotation();
            return;
        }
        // Hover, focus, visibility or motion may change while an image is loading.
        if (!ready) {
            if (manual) {
                status.textContent = 'This collection image is unavailable. Please try another slide.';
            }
            scheduleRotation();
            return;
        }
        if (target !== activeIndex) {
            window.clearTimeout(fadeTimer);
            slides.forEach((slide) => slide.classList.remove('is-outgoing'));
            const outgoing = slides[activeIndex];
            outgoing.classList.add('is-outgoing');
            // Keep keyboard focus on a visible control when arrow keys replace a CTA.
            if (slides[activeIndex].contains(document.activeElement)) {
                dots[target].focus({ preventScroll: true });
            }
            slides.forEach((slide, slideIndex) => {
                const active = slideIndex === target;
                slide.classList.toggle('active', active);
                slide.setAttribute('aria-hidden', String(!active));
                slide.toggleAttribute('inert', !active);
                // Also cover browsers without native inert support.
                slide.querySelectorAll('a, button').forEach((link) => {
                    if (active) {
                        link.removeAttribute('tabindex');
                    } else {
                        link.setAttribute('tabindex', '-1');
                    }
                });
                if (active) {
                    dots[slideIndex].setAttribute('aria-current', 'true');
                } else {
                    dots[slideIndex].removeAttribute('aria-current');
                }
            });
            activeIndex = target;
            fadeTimer = window.setTimeout(() => {
                outgoing.classList.remove('is-outgoing');
            }, motion.matches ? 0 : 800);
            if (manual) {
                status.textContent = slides[target].getAttribute('aria-label');
            }
        }
        scheduleRotation();
    }

    carousel.addEventListener('pointerenter', (event) => {
        if (event.pointerType !== 'touch') {
            hovered = true;
            stopTimer();
        }
    });
    carousel.addEventListener('pointerleave', () => {
        hovered = false;
        scheduleRotation();
    });
    carousel.addEventListener('focusin', () => {
        focused = true;
        stopTimer();
    });
    carousel.addEventListener('focusout', (event) => {
        focused = carousel.contains(event.relatedTarget);
        scheduleRotation();
    });
    document.addEventListener('visibilitychange', scheduleRotation);
    motion.addEventListener('change', syncRotationControl);

    const rotationIcon = rotation.querySelector('i');
    function syncRotationControl() {
        if (motion.matches && document.activeElement === rotation) {
            previous.focus({ preventScroll: true });
        }
        rotation.hidden = motion.matches;
        const label = rotationPaused ? 'Play slideshow' : 'Pause slideshow';
        rotation.setAttribute('aria-label', label);
        rotation.title = label;
        rotationIcon.classList.toggle('bi-play-fill', rotationPaused);
        rotationIcon.classList.toggle('bi-pause-fill', !rotationPaused);
        scheduleRotation();
    }

    rotation.addEventListener('click', () => {
        rotationPaused = !rotationPaused;
        syncRotationControl();
    });

    previous.addEventListener('click', () => showSlide(activeIndex - 1, true));
    next.addEventListener('click', () => showSlide(activeIndex + 1, true));
    dots.forEach((dot, index) => dot.addEventListener('click', () => showSlide(index, true)));


    carousel.addEventListener('keydown', (event) => {
        if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
            return;
        }
        const targets = {
            ArrowLeft: activeIndex - 1,
            ArrowRight: activeIndex + 1,
            Home: 0,
            End: slides.length - 1,
        };
        if (Object.prototype.hasOwnProperty.call(targets, event.key)) {
            event.preventDefault();
            showSlide(targets[event.key], true);
        }
    });

    slides.forEach((slide, index) => {
        if (index !== 0) {
            slide.querySelectorAll('a, button').forEach((link) => link.setAttribute('tabindex', '-1'));
        }
    });
    syncRotationControl();
    controls.hidden = false;
    Promise.all(slides.map((slide, index) => prepareImage(index))).then(() => {
        imagesReady = true;
        scheduleRotation();
    });
})();
