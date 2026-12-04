(function () {
    'use strict';

    var root = document.querySelector('[data-cart-page]');
    if (!root || typeof window.fetchCartResponse !== 'function') {
        return;
    }

    document.documentElement.classList.add('js');

    var messagesEl = root.querySelector('[data-cart-messages]');
    var unitSummaryEl = root.querySelector('[data-cart-unit-summary]');
    var summaryItemsEl = root.querySelector('[data-cart-summary-items]');
    var summaryTotalEl = root.querySelector('[data-cart-summary-total]');
    var checkoutEl = root.querySelector('[data-cart-checkout]');
    var globalWarningsEl = root.querySelector('[data-cart-global-warnings]');
    var refreshEl = root.querySelector('[data-cart-refresh]');
    var forms = root.querySelectorAll('form[data-cart-update-form]');
    var renderedIds = Array.from(forms, function (form) { return form.dataset.productId; });
    var csrf = root.dataset.cartCsrf;
    var draftKey = 'furnishme:cart-drafts:' + root.dataset.cartUrl;

    var state = Object.create(null);
    var checkoutAllowed = !!checkoutEl && root.querySelectorAll('[data-cart-line-issue]:not([hidden]), [data-cart-total-issue]').length === 0;
    var cartRevision = Number(root.dataset.cartRevision);
    var cartMutationQueue = Promise.resolve();
    var membershipChanged = false;
    var summaryUnknown = false;
    var checkingSummary = false;
    if (checkoutEl) {
        checkoutEl.setAttribute('aria-live', 'polite');
    }

    function unitLabel(count) {
        return count + ' item' + (count === 1 ? '' : 's') + ' in your cart';
    }

    function setPageMessage(type, text) {
        if (!messagesEl) {
            return;
        }
        messagesEl.innerHTML = '';
        if (!text) {
            return;
        }
        var p = document.createElement('p');
        p.className = 'cart-message cart-message-' + type;
        p.textContent = text;
        messagesEl.appendChild(p);
    }

    function updateHeaderCount(count) {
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
        var drawerIcon = document.querySelector('#site-navigation .bi-cart');
        if (drawerIcon) {
            Array.prototype.forEach.call(drawerIcon.parentElement.childNodes, function (node) {
                if (node.nodeType === 3 && node.textContent.trim()) node.textContent = 'Cart (' + count + ')';
            });
        }
    }

    function renderCheckout() {
        if (!checkoutEl) {
            return;
        }
        var hasDraft = Object.keys(state).some(function (id) { return state[id].draft; });
        if (membershipChanged || summaryUnknown || checkingSummary || hasDraft || !checkoutAllowed) {
            var message = 'Checkout unavailable until the cart is updated';
            if (membershipChanged) message = 'Refresh the cart before checking out.';
            else if (checkingSummary) message = 'Checking the cart…';
            else if (hasDraft) message = 'Save your cart quantity changes before checking out.';
            if (checkoutEl.firstElementChild && checkoutEl.firstElementChild.textContent === message) {
                return;
            }
            var span = document.createElement('span');
            span.className = 'cart-checkout-disabled';
            span.textContent = message;
            checkoutEl.replaceChildren(span);
            return;
        }
        if (checkoutEl.querySelector('a[href]')) {
            return;
        }
        var a = document.createElement('a');
        a.className = 'btn cart-checkout-button';
        if (checkoutEl.getAttribute('data-logged-in') === '1') {
            a.href = checkoutEl.getAttribute('data-checkout-url') || 'checkout.php';
            a.textContent = 'Proceed to Checkout';
        } else {
            a.href = checkoutEl.getAttribute('data-login-url') || 'login.php?return_to=checkout';
            a.textContent = 'Log in to checkout';
        }
        checkoutEl.replaceChildren(a);
    }

    function renderGlobalWarnings(data) {
        if (!globalWarningsEl) {
            return;
        }
        globalWarningsEl.innerHTML = '';
        if (data.has_issues) {
            var p = document.createElement('p');
            p.className = 'cart-message cart-message-warning';
            p.textContent = 'Some items need attention before checkout. Update or remove unavailable quantities.';
            globalWarningsEl.appendChild(p);
        }
        if (data.total_issue) {
            var p2 = document.createElement('p');
            p2.className = 'cart-message cart-message-warning';
            p2.setAttribute('data-cart-total-issue', '');
            p2.textContent = data.total_issue;
            globalWarningsEl.appendChild(p2);
        }
    }

    function applySummary(data) {
        var count = parseInt(data.unit_count, 10) || 0;
        if (unitSummaryEl) {
            unitSummaryEl.textContent = unitLabel(count);
        }
        if (summaryItemsEl) {
            summaryItemsEl.textContent = String(count);
        }
        if (summaryTotalEl) {
            summaryTotalEl.textContent = data.total_formatted ? data.total_formatted : 'Total unavailable';
        }
        updateHeaderCount(count);
        checkoutAllowed = data.can_checkout;
        renderCheckout();
        renderGlobalWarnings(data);
    }

    function applyLine(productId, line) {
        var article = root.querySelector('[data-cart-line][data-product-id="' + productId + '"]');
        if (!article || !line) {
            return;
        }
        var input = article.querySelector('input[name="quantity"]');
        if (input && typeof line.quantity !== 'undefined') {
            var st = getState(productId);
            var stock = article.querySelector('[data-cart-stock]');
            if (stock && typeof line.stock_quantity !== 'undefined') {
                stock.dataset.stockQuantity = line.stock_quantity === null ? '' : String(line.stock_quantity);
            }
            if (line.stock_limit !== null && typeof line.stock_limit !== 'undefined') {
                input.max = String(Math.max(1, line.stock_limit));
            }
            st.lastCommitted = String(line.quantity);
            input.form.elements.revision.value = String(cartRevision);
            if (!st.draft) {
                input.value = String(line.quantity);
            }
            syncStepper(input);
        }
        article.querySelector('[data-cart-unit-price]').textContent = line.unit_formatted || '—';
        var lineTotalEl = article.querySelector('[data-cart-line-total]');
        if (lineTotalEl) {
            lineTotalEl.textContent = line.line_formatted || '—';
        }
        var issueEl = article.querySelector('[data-cart-line-issue]');
        if (issueEl) {
            if (line.issue) {
                issueEl.textContent = line.issue;
                issueEl.hidden = false;
            } else {
                issueEl.textContent = '';
                issueEl.hidden = true;
            }
        }
    }

    function applyServerSummary(data) {
        if (data.revision < cartRevision) {
            return false;
        }
        var ids = Object.keys(data.lines);
        if (ids.length !== renderedIds.length || renderedIds.some(function (id) { return !Object.hasOwn(data.lines, id); })) {
            membershipChanged = true;
            refreshEl.hidden = false;
            setPageMessage('warning', 'Your cart items changed. Refresh to review them. Any unsaved quantities for items still in the cart will be kept.');
            renderCheckout();
            return false;
        }
        if (membershipChanged) {
            return false;
        }
        cartRevision = data.revision;
        var recovered = summaryUnknown;
        summaryUnknown = false;
        refreshEl.hidden = true;
        ids.forEach(function (productId) {
            var line = data.lines[productId];
            applyLine(productId, line);
        });
        applySummary(data);
        if (recovered) clearPageErrorIfResolved();
        return true;
    }

    function setLineStatus(productId, type, text) {
        var article = root.querySelector('[data-cart-line][data-product-id="' + productId + '"]');
        if (!article) {
            return;
        }
        var form = article.querySelector('[data-cart-update-form]');
        if (form) {
            if (type === 'error') {
                form.classList.add('has-error');
            } else {
                form.classList.remove('has-error');
            }
        }
        var statusEl = article.querySelector('[data-cart-line-status]');
        if (!statusEl) {
            return;
        }
        statusEl.textContent = text || '';
        statusEl.className = 'cart-line-status' + (type ? ' cart-line-status-' + type : '');
    }

    function clearPageErrorIfResolved() {
        if (!membershipChanged && !summaryUnknown && !root.querySelector('form[data-cart-update-form].has-error')) {
            setPageMessage('', '');
        }
    }

    function getState(productId) {
        if (!state[productId]) {
            state[productId] = {
                timer: null,
                version: 0,
                requestVersion: null,
                lastCommitted: null,
                nativeRetry: false,
                draft: false
            };
        }
        return state[productId];
    }

    function enqueueCartMutation(mutation) {
        var result = cartMutationQueue.then(mutation, mutation);
        cartMutationQueue = result.then(function () {}, function () {});
        return result;
    }

    function syncStepper(input) {
        var stepper = input.closest('.cart-stepper');
        if (!stepper) return;
        var value = Number(input.value);
        var valid = input.value.trim() !== '' && Number.isInteger(value);
        stepper.querySelector('[data-cart-step="-1"]').disabled = valid && value <= Number(input.min || 1);
        stepper.querySelector('[data-cart-step="1"]').disabled = valid && value >= Number(input.max || 99);
        var stock = input.closest('form').querySelector('[data-cart-stock]');
        if (stock) {
            var quantity = Number(stock.dataset.stockQuantity);
            stock.hidden = stock.dataset.stockQuantity === '' || quantity <= 0;
            var atLimit = valid && value >= quantity;
            stock.classList.toggle('cart-stock-limit', atLimit);
            stock.textContent = stock.hidden ? '' : (atLimit ? 'Only ' : '') + quantity + ' in stock';
        }
    }

    function requestCart(body) {
        return window.fetchCartResponse(root.dataset.cartUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            body: body
        }, function (response) {
            return response.json().then(function (data) {
                if (!data || typeof data.ok !== 'boolean' || typeof data.message !== 'string'
                    || (response.ok && (!data.ok || !hasSummary(data)))
                    || (!response.ok && (data.ok || (response.status >= 500 && response.status !== 503)))) {
                    throw new Error('Unconfirmed cart response');
                }
                return data;
            });
        });
    }

    function hasSummary(data) {
        return Number.isInteger(data.unit_count) && data.unit_count >= 0
            && Number.isInteger(data.revision) && data.revision >= 0
            && typeof data.can_checkout === 'boolean' && data.lines && typeof data.lines === 'object'
            && Object.values(data.lines).every(function (line) {
                return line && Number.isInteger(line.quantity)
                    && (line.unit_formatted === null || typeof line.unit_formatted === 'string');
            });
    }

    function rememberDrafts() {
        var drafts = {};
        forms.forEach(function (form) {
            if (getState(form.dataset.productId).draft) drafts[form.dataset.productId] = form.elements.quantity.value;
        });
        if (Object.keys(drafts).length === 0) return true;
        try {
            sessionStorage.setItem(draftKey, JSON.stringify({ csrf: csrf, drafts: drafts }));
            return true;
        } catch (error) {
            setPageMessage('warning', 'This tab could not transfer your unsaved quantities. Note them before reloading the page.');
            return false;
        }
    }

    function restoreDrafts() {
        var saved;
        try {
            saved = JSON.parse(sessionStorage.getItem(draftKey));
            sessionStorage.removeItem(draftKey);
        } catch (error) {
            return;
        }
        if (!saved || saved.csrf !== csrf) return;
        var restored = 0;
        forms.forEach(function (form) {
            var id = form.dataset.productId;
            if (!Object.hasOwn(saved.drafts, id)) return;
            restored += 1;
            if (saved.drafts[id] === getState(id).lastCommitted) return;
            form.elements.quantity.value = saved.drafts[id];
            getState(id).draft = true;
            syncStepper(form.elements.quantity);
            setLineStatus(id, 'error', 'Review this unsaved quantity, then use Update to save it.');
        });
        if (restored < Object.keys(saved.drafts).length) {
            setPageMessage('warning', 'Some unsaved quantities belonged to items removed from your cart.');
        }
    }

    function markSummaryUnknown() {
        summaryUnknown = true;
        refreshEl.hidden = false;
        setPageMessage('error', 'The cart totals shown are from the last confirmed response. Refresh the cart to check its current contents.');
        renderCheckout();
    }

    function checkCurrentCart(destination) {
        if (checkingSummary || membershipChanged) return;
        checkingSummary = true;
        renderCheckout();
        enqueueCartMutation(function () {
            if (membershipChanged) return;
            return requestCart(new URLSearchParams({ action: 'summary', csrf_token: csrf })).then(function (data) {
                if (!data.ok || !applyServerSummary(data)) {
                    if (!membershipChanged) markSummaryUnknown();
                } else if (destination && checkoutAllowed
                    && !Object.values(state).some(function (line) { return line.draft; })) {
                    window.location.assign(destination);
                }
            }, markSummaryUnknown);
        }).finally(function () {
            checkingSummary = false;
            renderCheckout();
        });
    }

    function submitUpdate(form) {
        var productId = form.getAttribute('data-product-id');
        var input = form.querySelector('input[name="quantity"]');
        var st = getState(productId);
        clearTimeout(st.timer);
        st.timer = null;
        if (membershipChanged) return;

        var raw = input.value.trim();
        var min = Number(input.min || 1);
        var max = Number(input.max || 99);
        if (!/^[1-9][0-9]*$/.test(raw) || Number(raw) < min || Number(raw) > max) {
            setLineStatus(productId, 'error', 'Enter a whole quantity from ' + min + ' to ' + max + '.');
            return;
        }
        if (st.requestVersion === st.version || (!st.draft && raw === st.lastCommitted)) {
            return;
        }

        var version = st.version;
        st.draft = true;
        renderCheckout();
        st.requestVersion = version;
        setLineStatus(productId, 'pending', 'Saving quantity...');
        var body = new URLSearchParams({ action: 'update', product_id: productId, quantity: raw, csrf_token: csrf });

        function applyResult(data, checking) {
            var accepted = hasSummary(data) && applyServerSummary(data);
            if (!accepted && !membershipChanged) markSummaryUnknown();
            if (version !== st.version) {
                return;
            }

            var line = accepted ? data.lines[productId] : null;
            if (line && data.ok && String(line.quantity) === raw
                && (!checking || data.revision !== Number(body.get('revision')))) {
                st.draft = false;
                renderCheckout();
                setLineStatus(productId, 'success', '');
                clearPageErrorIfResolved();
            } else {
                setLineStatus(productId, 'error', membershipChanged ? 'Refresh to review this unsaved quantity.' : checking && data.ok
                    ? 'Your requested quantity is still in the field. Use Update to save it.'
                    : data.message);
            }
        }

        enqueueCartMutation(function () {
            if (version !== st.version || membershipChanged) {
                return;
            }
            body.set('revision', String(cartRevision));
            return requestCart(body).then(function (data) {
                applyResult(data, false);
            }, function () {
                return requestCart(new URLSearchParams({ action: 'summary', csrf_token: csrf }))
                    .then(function (data) {
                        applyResult(data, true);
                    }, function () {
                        if (version === st.version) {
                            st.nativeRetry = true;
                            setLineStatus(productId, 'error', 'Save status is unclear. Use Update to retry this quantity with a full page request.');
                        }
                        markSummaryUnknown();
                    });
            });
        }).finally(function () {
            if (st.requestVersion === version) {
                st.requestVersion = null;
            }
        });
    }

    function scheduleUpdate(form, st) {
        st.version += 1;
        st.draft = true;
        renderCheckout();
        clearTimeout(st.timer);
        setLineStatus(form.getAttribute('data-product-id'), 'pending', 'Waiting to save quantity...');
        if (!st.nativeRetry && !membershipChanged) st.timer = setTimeout(function () { submitUpdate(form); }, 450);
    }

    Array.prototype.forEach.call(forms, function (form) {
        var productId = form.getAttribute('data-product-id');
        var input = form.querySelector('input[name="quantity"]');
        var st = getState(productId);
        st.lastCommitted = input.dataset.cartConfirmedQuantity;
        st.draft = input.value !== st.lastCommitted;

        form.addEventListener('submit', function (event) {
            if (st.nativeRetry && !membershipChanged && rememberDrafts()) return;
            event.preventDefault();
            submitUpdate(form);
        });

        input.addEventListener('input', function () {
            syncStepper(input);
            scheduleUpdate(form, st);
        });

        Array.prototype.forEach.call(form.querySelectorAll('[data-cart-step]'), function (button) {
            button.addEventListener('click', function () {
                var value = Number(input.value);
                if (!Number.isInteger(value) || input.value.trim() === '') value = Number(st.lastCommitted);
                value = Math.max(Number(input.min), Math.min(Number(input.max), value + Number(button.getAttribute('data-cart-step'))));
                input.value = String(value);
                syncStepper(input);
                scheduleUpdate(form, st);
            });
        });
        syncStepper(input);
        input.addEventListener('change', function () { if (!st.nativeRetry) submitUpdate(form); });
    });
    restoreDrafts();
    renderCheckout();
    refreshEl.addEventListener('click', function () {
        if (rememberDrafts()) window.location.assign(root.dataset.cartUrl);
    });
    window.addEventListener('focus', function () { checkCurrentCart(); });
    window.addEventListener('pageshow', function (event) { if (event.persisted) checkCurrentCart(); });
    if (checkoutEl) {
        checkoutEl.addEventListener('click', function (event) {
            var link = event.target.closest('a[href]');
            if (!link) return;
            event.preventDefault();
            checkCurrentCart(link.href);
        });
    }

    var clearCartForm = root.querySelector('[data-cart-clear-form]');
    var clearCartDialog = root.querySelector('[data-cart-clear-dialog]');
    if (clearCartForm && clearCartDialog && typeof clearCartDialog.showModal === 'function') {
        var clearCartTrigger = clearCartForm.querySelector('.cart-clear-button');
        var cancelButton = clearCartDialog.querySelector('[data-cart-clear-cancel]');
        var confirmButton = clearCartDialog.querySelector('[data-cart-clear-confirm]');
        var isSubmittingClear = false;
        var clearCartScrollPosition = null;

        if (clearCartTrigger && cancelButton && confirmButton) {
            clearCartForm.addEventListener('submit', function (e) {
                e.preventDefault();
                if (!clearCartDialog.open) {
                    clearCartScrollPosition = { x: window.scrollX, y: window.scrollY };
                    clearCartDialog.showModal();
                    cancelButton.focus();
                }
            });

            cancelButton.addEventListener('click', function () {
                clearCartDialog.close();
            });

            clearCartDialog.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    clearCartDialog.close();
                    return;
                }

                if (e.key === 'Tab') {
                    var focusable = clearCartDialog.querySelectorAll('button:not([disabled]), a[href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])');
                    if (focusable.length === 0) {
                        e.preventDefault();
                        return;
                    }

                    var firstFocusable = focusable[0];
                    var lastFocusable = focusable[focusable.length - 1];
                    if (e.shiftKey && (document.activeElement === firstFocusable || !clearCartDialog.contains(document.activeElement))) {
                        e.preventDefault();
                        lastFocusable.focus();
                    } else if (!e.shiftKey && (document.activeElement === lastFocusable || !clearCartDialog.contains(document.activeElement))) {
                        e.preventDefault();
                        firstFocusable.focus();
                    }
                }
            });

            confirmButton.addEventListener('click', function () {
                if (isSubmittingClear) {
                    return;
                }
                isSubmittingClear = true;
                confirmButton.disabled = true;
                clearCartTrigger.disabled = true;
                HTMLFormElement.prototype.submit.call(clearCartForm);
            });

            clearCartDialog.addEventListener('close', function () {
                if (!isSubmittingClear) {
                    clearCartTrigger.focus();
                    if (clearCartScrollPosition) {
                        window.scrollTo(clearCartScrollPosition.x, clearCartScrollPosition.y);
                        clearCartScrollPosition = null;
                    }
                }
            });
        }
    }
})();
