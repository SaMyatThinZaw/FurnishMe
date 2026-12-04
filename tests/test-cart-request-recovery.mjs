import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { setImmediate } from 'node:timers/promises';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

function element(selectors = {}) {
    const attributes = new Map();
    const listeners = new Map();
    return {
        classList: { add() {}, remove() {} },
        style: {},
        hidden: false,
        textContent: '',
        querySelector: selector => selectors[selector] ?? null,
        querySelectorAll: selector => selectors[selector] ?? [],
        getAttribute: name => attributes.get(name) ?? null,
        setAttribute: (name, value) => attributes.set(name, value),
        removeAttribute: name => attributes.delete(name),
        addEventListener: (type, handler) => listeners.set(type, handler),
        dispatch(type, extra = {}) {
            let prevented = false;
            listeners.get(type)?.({ preventDefault: () => { prevented = true; }, ...extra });
            return prevented;
        },
        matches: () => false,
        contains: () => false,
        appendChild(child) { this.firstElementChild = child; },
        replaceChildren(child) { this.firstElementChild = child; },
    };
}

function browser(document) {
    const requests = [];
    const navigations = [];
    const storage = new Map();
    const timers = new Map();
    let now = 0;
    let nextTimer = 0;
    const window = Object.assign(element(), {
        AbortController,
        FormData: class extends Map {
            constructor(form) { super(Object.entries(form.fields())); }
        },
        fetch(url, { body, signal }) {
            return new Promise((resolve, reject) => requests.push({ url, body, signal, resolve, reject }));
        },
        setTimeout(callback, delay) {
            timers.set(++nextTimer, { at: now + delay, callback });
            return nextTimer;
        },
        clearTimeout(id) { timers.delete(id); },
        location: { assign: url => navigations.push(url) },
    });
    const sandbox = {
        window, document, URLSearchParams, FormData: window.FormData,
        setTimeout: window.setTimeout, clearTimeout: window.clearTimeout,
        sessionStorage: {
            getItem: key => storage.get(key) ?? null,
            removeItem: key => storage.delete(key),
            setItem: (key, value) => storage.set(key, value),
        },
    };
    return {
        window, requests, navigations, storage,
        load(page) {
            for (const script of ['cart-request.js', page]) {
                const source = new URL('../public/js/' + script, import.meta.url);
                runInNewContext(readFileSync(source, 'utf8'), sandbox, { filename: script });
            }
        },
        async tick(ms) {
            const end = now + ms;
            let entry;
            while ((entry = [...timers].filter(([, task]) => task.at <= end).sort((a, b) => a[1].at - b[1].at)[0])) {
                const [id, task] = entry;
                now = task.at;
                timers.delete(id);
                task.callback();
                await setImmediate();
            }
            now = end;
        },
    };
}

function response(data) {
    return { ok: true, status: 200, text: async () => JSON.stringify(data), json: async () => data };
}

function summary(revision, quantity, extra = {}) {
    return {
        ok: true, message: '', revision, unit_count: quantity, can_checkout: true,
        lines: { 1: { quantity, unit_formatted: '$10.00', line_formatted: '$' + quantity * 10 + '.00' } },
        ...extra,
    };
}

function shopForm(id) {
    const token = { value: 'signed-' + id };
    const button = Object.assign(element(), { textContent: 'Add', disabled: false });
    const feedback = element();
    const form = element({ 'button[type="submit"]': button, '[data-shop-cart-feedback]': feedback, 'input[name="add_token"]': token });
    form.setAttribute('action', '/cart.php');
    form.quantity = '2';
    form.fields = () => ({ product_id: id, add_token: token.value, quantity: form.quantity });
    return { token, button, feedback, form };
}

test('Shop releases a stalled Add, ignores its late response and retries the same intent', async () => {
    const first = shopForm('1');
    const second = shopForm('2');
    const count = element();
    const toast = element({ a: element(), strong: element(), p: element(), button: element() });
    const document = Object.assign(element({
        '.shop-page form.product-card-cart-form': [first.form, second.form],
        '.header-cart-count': count,
    }), { body: element(), createElement: tag => tag === 'aside' ? toast : element() });
    const { load, requests, tick } = browser(document);
    load('shop-cart.js');
    assert.equal(first.form.dispatch('submit'), true);
    assert.equal(second.form.dispatch('submit'), true);
    await setImmediate();
    assert.equal(requests.length, 1);
    assert.equal(first.button.disabled && second.button.disabled, true);
    await tick(9999);
    assert.equal(requests.length, 1);
    assert.equal(requests[0].signal.aborted, false);
    await tick(1);
    assert.equal(requests[0].signal.aborted, true);
    assert.equal(first.button.disabled, false);
    assert.equal(first.button.textContent, 'Retry Add');
    assert.match(first.feedback.textContent, /status is unclear/);
    assert.equal(requests[1].body.get('product_id'), '2');
    requests[1].resolve(response(summary(3, 4, { next_add_token: 'new-second' })));
    await setImmediate();
    requests[0].resolve(response(summary(2, 2, { next_add_token: 'late-token' })));
    await setImmediate();
    assert.equal(first.token.value, 'signed-1');
    assert.equal(count.textContent, '4');

    first.form.quantity = '3';
    first.form.dispatch('submit');
    await setImmediate();
    assert.equal(requests[2].body.get('quantity'), '2');
    assert.equal(requests[2].body.get('add_token'), 'signed-1');
    requests[2].reject(new Error('Connection reset'));
    await setImmediate();
    assert.equal(first.button.textContent, 'Retry Add');
    first.form.dispatch('submit');
    await setImmediate();
    assert.equal(requests[3].body.get('add_token'), 'signed-1');
    requests[3].resolve(response(summary(3, 4, { next_add_token: 'confirmed-token', replayed: true })));
    await setImmediate();
    assert.equal(first.token.value, 'confirmed-token');
    assert.equal(first.button.textContent, 'Add');
});

function cart() {
    const input = Object.assign(element(), {
        value: '1', min: '1', max: '99', dataset: { cartConfirmedQuantity: '1' }, closest: () => null,
    });
    const form = Object.assign(element({ 'input[name="quantity"]': input }), {
        dataset: { productId: '1' }, elements: { quantity: input, revision: { value: '1' } },
    });
    form.setAttribute('data-product-id', '1');
    input.form = form;
    const status = element();
    const line = element({
        '[data-cart-update-form]': form, '[data-cart-line-status]': status,
        'input[name="quantity"]': input, '[data-cart-unit-price]': element(),
    });
    const checkout = element();
    checkout.querySelector = () => checkout.firstElementChild?.href ? checkout.firstElementChild : null;
    checkout.setAttribute('data-logged-in', '1');
    const refresh = element();
    const root = Object.assign(element({
        'form[data-cart-update-form]': [form], '[data-cart-line][data-product-id="1"]': line,
        '[data-cart-checkout]': checkout, '[data-cart-refresh]': refresh,
    }), { dataset: { cartUrl: '/cart.php', cartCsrf: 'csrf', cartRevision: '1' } });
    const document = Object.assign(element({ '[data-cart-page]': root }), {
        createElement: () => Object.assign(element(), { closest() { return this.href ? this : null; } }),
        documentElement: element(),
    });
    return { ...browser(document), input, form, status, checkout, refresh };
}

test('Cart deadline covers the response body and a current summary can confirm the saved quantity', async () => {
    const { load, requests, tick, navigations, input, form, checkout } = cart();
    load('cart.js');
    input.value = '3';
    input.dispatch('input');
    await tick(450);
    assert.equal(requests[0].body.get('revision'), '1');
    let finishBody;
    requests[0].resolve({ ok: true, json: () => new Promise(resolve => { finishBody = resolve; }) });
    await setImmediate();
    assert.equal(typeof finishBody, 'function');
    assert.equal(checkout.firstElementChild.href, undefined);
    await tick(10000);
    assert.equal(requests[0].signal.aborted, true);
    assert.equal(requests[1].body.get('action'), 'summary');
    requests[1].resolve(response(summary(2, 3)));
    await setImmediate();
    assert.equal(form.elements.revision.value, '2');
    assert.equal(input.value, '3');
    assert.equal(checkout.firstElementChild.href, 'checkout.php');
    finishBody(summary(1, 1));
    await setImmediate();
    assert.equal(input.value, '3');
    assert.equal(form.elements.revision.value, '2');
    checkout.dispatch('click', { target: checkout.firstElementChild });
    await setImmediate();
    assert.deepEqual(navigations, []);
    requests[2].resolve(response(summary(2, 3)));
    await setImmediate();
    assert.deepEqual(navigations, ['checkout.php']);
});

test('Cart keeps its draft and guards checkout when both the update and reconciliation are unconfirmed', async () => {
    const { load, requests, tick, storage, window, input, form, checkout, refresh, status } = cart();
    load('cart.js');
    input.value = '5';
    input.dispatch('input');
    await tick(450);
    requests[0].reject(new Error('Connection reset'));
    await setImmediate();
    await tick(10000);
    assert.equal(requests[1].signal.aborted, true);
    assert.match(status.textContent, /Save status is unclear/);
    assert.equal(refresh.hidden, false);
    assert.equal(checkout.firstElementChild.href, undefined);
    assert.equal(input.value, '5');
    assert.equal(form.dispatch('submit'), false);
    assert.deepEqual(JSON.parse([...storage.values()][0]).drafts, { 1: '5' });

    window.dispatch('focus');
    await setImmediate();
    requests[2].resolve(response(summary(2, 4)));
    await setImmediate();
    assert.equal(form.elements.revision.value, '2');
    assert.equal(input.value, '5');
    assert.equal(checkout.firstElementChild.href, undefined);
});

test('Cart leaves forms and checkout native when deadline support is unavailable', () => {
    const { load, window, form, checkout } = cart();
    window.AbortController = undefined;
    load('cart.js');
    assert.equal(form.dispatch('submit'), false);
    assert.equal(checkout.dispatch('click'), false);
});
