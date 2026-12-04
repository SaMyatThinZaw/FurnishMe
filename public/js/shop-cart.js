(function () {
    'use strict';

    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            window.location.reload();
        }
    });

    if (typeof window.fetchCartResponse !== 'function' || typeof window.FormData !== 'function') {
        return;
    }

    var forms = document.querySelectorAll('.shop-page form.product-card-cart-form');
    var cartMutationQueue = Promise.resolve();
    var cartRevision = -1;
    if (!forms.length) {
        return;
    }

    var toast = document.createElement('aside');
    toast.className = 'shop-cart-toast';
    toast.hidden = true;
    toast.setAttribute('aria-label', 'Cart notification');
    toast.innerHTML = '<span class="shop-cart-toast-icon ri-checkbox-circle-line" aria-hidden="true"></span>'
        + '<div class="shop-cart-toast-content"><strong>Added to Cart</strong>'
        + '<p></p><a class="shop-cart-toast-link">View Cart</a></div>'
        + '<button type="button" class="shop-cart-toast-close ri-close-line" aria-label="Close cart notification"></button>';
    document.body.appendChild(toast);

    var announcement = document.createElement('div');
    announcement.className = 'shop-cart-announcement';
    announcement.setAttribute('role', 'status');
    announcement.setAttribute('aria-live', 'polite');
    announcement.setAttribute('aria-atomic', 'true');
    document.body.appendChild(announcement);

    var dismissTimer;
    var announcementTimer;
    var remaining = 6000;
    var startedAt = 0;
    var lastButton;

    function positionToast() {
        var header = document.querySelector('.header');
        var bottom = header ? Math.max(0, header.getBoundingClientRect().bottom) : 0;
        toast.style.top = (bottom + 16) + 'px';
    }

    function dismissToast() {
        window.clearTimeout(dismissTimer);
        window.clearTimeout(announcementTimer);
        if (toast.contains(document.activeElement) && lastButton) {
            lastButton.focus();
        }
        toast.hidden = true;
        announcement.textContent = '';
    }

    function resumeDismissal() {
        window.clearTimeout(dismissTimer);
        if (toast.hidden || toast.matches(':hover') || toast.contains(document.activeElement)) {
            return;
        }
        startedAt = Date.now();
        dismissTimer = window.setTimeout(dismissToast, remaining);
    }

    function pauseDismissal() {
        window.clearTimeout(dismissTimer);
        if (startedAt) {
            remaining = Math.max(0, remaining - (Date.now() - startedAt));
            startedAt = 0;
        }
    }

    function showToast(cartUrl, button, count, replayed) {
        window.clearTimeout(dismissTimer);
        window.clearTimeout(announcementTimer);
        remaining = 6000;
        startedAt = 0;
        lastButton = button;
        toast.querySelector('a').href = cartUrl;
        var heading = replayed ? 'Add confirmed' : 'Added to Cart';
        toast.querySelector('strong').textContent = heading;
        var description = count + ' item' + (count === 1 ? '' : 's') + ' in your cart.';
        toast.querySelector('p').textContent = description;
        positionToast();
        toast.hidden = false;
        announcement.textContent = '';
        announcementTimer = window.setTimeout(function () {
            announcement.textContent = heading + '. ' + description + ' View Cart is available in the cart notification.';
        }, 50);
        resumeDismissal();
    }

    toast.querySelector('button').addEventListener('click', dismissToast);
    toast.addEventListener('mouseenter', pauseDismissal);
    toast.addEventListener('mouseleave', resumeDismissal);
    toast.addEventListener('focusin', pauseDismissal);
    toast.addEventListener('focusout', function () {
        window.setTimeout(resumeDismissal, 0);
    });
    window.addEventListener('resize', positionToast);
    window.addEventListener('scroll', positionToast, { passive: true });

    function updateHeaderCartCount(count) {
        var countEl = document.querySelector('.header-cart-count');
        if (countEl) {
            countEl.textContent = String(count);
        }

        var link = document.querySelector('.header-cart-link');
        if (link) {
            var label = 'View cart, ' + count + ' item' + (count === 1 ? '' : 's');
            link.setAttribute('aria-label', label);
            link.setAttribute('title', label);
        }

        var drawerCartIcon = document.querySelector('#site-navigation .bi-cart');
        if (drawerCartIcon) {
            Array.prototype.forEach.call(drawerCartIcon.parentElement.childNodes, function (node) {
                if (node.nodeType === 3 && node.textContent.trim()) {
                    node.textContent = 'Cart (' + count + ')';
                }
            });
        }
    }

    function updateCartIndicators(lines) {
        var indicators = document.querySelectorAll('.shop-page [data-cart-indicator]');
        Array.prototype.forEach.call(indicators, function (indicator) {
            var line = lines[indicator.getAttribute('data-product-id')];
            var quantity = line ? Number(line.quantity) : 0;
            if (!isFinite(quantity) || quantity < 1 || Math.floor(quantity) !== quantity) {
                quantity = 0;
            }
            var quantityEl = indicator.querySelector('[data-cart-indicator-quantity]');
            if (quantityEl) {
                quantityEl.textContent = String(quantity);
            }
            indicator.hidden = quantity === 0;
        });
    }

    function setFeedback(feedback, type, message) {
        feedback.className = 'shop-cart-feedback';
        if (type === 'error') {
            dismissToast();
            feedback.classList.add('shop-cart-feedback--error');
        } else if (type === 'pending') {
            feedback.classList.add('shop-cart-feedback--pending');
        }
        feedback.textContent = message;
    }

    function getResponseData(response) {
        return response.text().then(function (text) {
            var data = null;
            try {
                data = JSON.parse(text);
            } catch (error) {
                data = null;
            }
            return { response: response, data: data };
        });
    }

    Array.prototype.forEach.call(forms, function (form) {
        var button = form.querySelector('button[type="submit"]');
        var feedback = form.querySelector('[data-shop-cart-feedback]');
        var token = form.querySelector('input[name="add_token"]');
        var actionUrl = form.getAttribute('action');
        if (!button || !feedback || !token || !actionUrl) {
            return;
        }
        var label = button.textContent;
        var accessibleLabel = button.getAttribute('aria-label') || label;
        var reloadRequired = false;
        var retryBody = null;

        form.addEventListener('submit', function (event) {
            if (reloadRequired || form.getAttribute('data-add-pending') === 'true') {
                event.preventDefault();
                return;
            }

            var formData;
            try {
                formData = retryBody;
                if (!formData) {
                    formData = new FormData(form);
                    formData.set('action', 'add');
                }
            } catch (error) {
                return;
            }

            event.preventDefault();
            form.setAttribute('data-add-pending', 'true');
            var wasDisabled = button.disabled;
            button.disabled = true;
            setFeedback(feedback, 'pending', 'Adding to cart...');

            var request = function () {
                return window.fetchCartResponse(actionUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    },
                    body: formData
                }, getResponseData).then(function (result) {
                    var data = result.data;
                    var count = data && data.unit_count;
                    var hasSummary = Number.isInteger(count) && count >= 0 && Number.isInteger(data.revision)
                        && data.revision >= 0 && data.lines && typeof data.lines === 'object';
                    if (hasSummary && data.revision >= cartRevision) {
                        cartRevision = data.revision;
                        updateHeaderCartCount(count);
                        updateCartIndicators(data.lines);
                    }
                    if (result.response.ok && data && data.ok === true && hasSummary
                        && typeof data.next_add_token === 'string' && data.next_add_token !== '') {
                        retryBody = null;
                        token.value = data.next_add_token;
                        button.textContent = label;
                        button.setAttribute('aria-label', accessibleLabel);
                        setFeedback(feedback, 'success', '');
                        showToast(actionUrl, button, count, data.replayed === true);
                        return;
                    }

                    if (!result.response.ok && result.response.status < 500
                        && data && data.ok === false && typeof data.message === 'string') {
                        retryBody = null;
                        reloadRequired = data.reload_required === true || result.response.status === 403;
                        button.textContent = label;
                        button.setAttribute('aria-label', accessibleLabel);
                        setFeedback(feedback, 'error', data.message);
                        return;
                    }
                    throw new Error('Unconfirmed Add response');
                });
            };

            var operation = cartMutationQueue.then(request).catch(function () {
                retryBody = formData;
                button.textContent = 'Retry Add';
                button.setAttribute('aria-label', 'Retry ' + accessibleLabel);
                setFeedback(feedback, 'error', 'Add status is unclear. Retry Add to check the same request, or view your cart.');
            }).then(function () {
                form.removeAttribute('data-add-pending');
                button.disabled = wasDisabled || reloadRequired;
            });
            cartMutationQueue = operation.then(function () {}, function () {});
        });
    });
})();
