(function () {
    'use strict';

    if (typeof window.fetch !== 'function' || typeof window.AbortController !== 'function') {
        return;
    }

    var requestDeadlineMs = 10000;

    // Bound both the response headers and the body. Aborting leaves the server outcome unknown.
    window.fetchCartResponse = function (url, options, readResponse) {
        var controller = new window.AbortController();
        var timer;
        var deadline = new Promise(function (resolve, reject) {
            timer = window.setTimeout(function () {
                reject(new Error('Cart request deadline exceeded'));
                controller.abort();
            }, requestDeadlineMs);
        });
        var response = Promise.resolve().then(function () {
            return window.fetch(url, Object.assign({}, options, { signal: controller.signal }));
        }).then(readResponse);
        return Promise.race([response, deadline]).finally(function () {
            window.clearTimeout(timer);
        });
    };
})();
