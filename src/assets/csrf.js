// assets/csrf.js
// Loaded first in <head> by getHeadAssets() (includes/modules.php), on every page.
// Every fetch() that changes something on this site (POST, PUT, DELETE...) carries the session's
// CSRF token from <meta name="csrf-token"> as the X-CSRF-Token header. The server refuses such
// requests without it (includes/csrf.php). Other sites can't read the token, so they can't forge
// requests. Requests to other sites never get it.
(function () {
    var originalFetch = window.fetch;
    if (!originalFetch) return;

    window.fetch = function (input, init) {
        init = init || {};
        var isRequest = typeof Request !== 'undefined' && input instanceof Request;
        var method = String(init.method || (isRequest ? input.method : 'GET')).toUpperCase();
        if (method !== 'GET' && method !== 'HEAD') {
            var url;
            try { url = new URL(isRequest ? input.url : String(input), location.href); } catch (e) { url = null; }
            var meta = document.querySelector('meta[name="csrf-token"]');
            if (url && url.origin === location.origin && meta) {
                var headers = new Headers(init.headers || (isRequest ? input.headers : undefined));
                headers.set('X-CSRF-Token', meta.content);
                init = Object.assign({}, init, { headers: headers });
            }
        }
        return originalFetch.call(this, input, init);
    };
})();
