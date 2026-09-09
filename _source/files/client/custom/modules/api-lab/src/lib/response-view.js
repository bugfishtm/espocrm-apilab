/**
 * The response viewer.
 *
 * Beyond the body, it shows the things that actually explain a failing call:
 * the request as it really went out (after interpolation and signing), the
 * phase timings, the redirect chain, the assertion results and - on the PHP
 * engine - the libcurl transport log. Most "why does it work in curl but not
 * here" questions are answered by one of those five.
 */
define('api-lab:lib/response-view', ['api-lab:lib/util', 'api-lab:lib/format'], function (Util, Format) {

    const esc = value => Util.esc(value);

    const TAB_LIST = [
        {id: 'body', label: 'Body'},
        {id: 'headers', label: 'Headers'},
        {id: 'request', label: 'Request'},
        {id: 'tests', label: 'Tests'},
        {id: 'timings', label: 'Timings'},
        {id: 'redirects', label: 'Redirects'},
        {id: 'cookies', label: 'Cookies'},
        {id: 'console', label: 'Console'},
    ];

    class ResponseView {

        constructor(options) {
            this.container = options.container;
            this.onAction = options.onAction || function () {};

            this.result = null;
            this.tab = 'body';
            this.bodyMode = 'pretty';
            this.wrap = true;
            this.search = '';

            this.handleClick = this.handleClick.bind(this);
            this.handleInput = this.handleInput.bind(this);

            this.container.addEventListener('click', this.handleClick);
            this.container.addEventListener('input', this.handleInput);
        }

        setResult(result) {
            this.result = result;
            this.search = '';

            // A failed run is almost always about the error, not the body.
            if (result && result.response && result.response.error) {
                this.tab = 'body';
            }

            this.render();
        }

        setPending(message) {
            this.container.innerHTML =
                '<div class="al-response-empty"><div class="al-spinner"></div>' +
                esc(message || 'Sending…') + '</div>';
        }

        clear() {
            this.result = null;

            this.container.innerHTML =
                '<div class="al-response-empty">No response yet. Press Send, or Ctrl+Enter.</div>';
        }

        render() {
            if (!this.result) {
                this.clear();

                return;
            }

            this.container.innerHTML =
                '<div class="al-response-status">' + this.buildStatus() + '</div>' +
                '<div class="al-tabs al-tabs-response">' + this.buildTabs() + '</div>' +
                '<div class="al-response-body" data-role="body">' + this.buildTab() + '</div>';
        }

        buildStatus() {
            const response = this.result.response || {};
            const meta = this.result.meta || {};
            const assertions = this.result.assertions || {};

            const color = Util.statusColor(response.statusCode);

            let html = '<span class="al-pill" style="background:' + color + '">' +
                esc(response.statusCode || '—') + ' ' + esc(response.statusText || '') + '</span>';

            html += '<span class="al-stat">' + esc(Util.formatMs(response.durationMs)) + '</span>';
            html += '<span class="al-stat">' + esc(Util.formatBytes(response.size)) + '</span>';

            html += '<span class="al-stat al-engine-badge">' +
                (meta.engine === 'javascript' ? 'browser' : 'server') + '</span>';

            if (response.httpVersion) {
                html += '<span class="al-stat">' + esc(response.httpVersion) + '</span>';
            }

            if (response.remoteAddress) {
                html += '<span class="al-stat" title="Remote address">' + esc(response.remoteAddress) + '</span>';
            }

            if (assertions.passed || assertions.failed) {
                const failed = assertions.failed > 0;

                html += '<span class="al-pill" style="background:' +
                    (failed ? '#d1685e' : '#57a773') + '">' +
                    assertions.passed + ' passed' +
                    (failed ? ', ' + assertions.failed + ' failed' : '') + '</span>';
            }

            if (response.truncated) {
                html += '<span class="al-pill al-pill-warn">truncated</span>';
            }

            if (this.result.exchangeId) {
                html += '<span class="al-stat al-muted">saved</span>';
            }

            html += '<span class="al-status-spacer"></span>';

            html += '<button type="button" class="al-icon-button" data-action="copyBody" ' +
                'title="Copy the body">⧉</button>';
            html += '<button type="button" class="al-icon-button" data-action="downloadBody" ' +
                'title="Download the body">⭳</button>';
            html += '<button type="button" class="al-icon-button" data-action="copyCurl" ' +
                'title="Copy as curl">⌘</button>';

            return html;
        }

        buildTabs() {
            const response = this.result.response || {};
            const counts = {
                headers: (response.headers || []).length,
                tests: ((this.result.assertions || {}).list || []).length,
                redirects: (response.redirects || []).length,
                cookies: (response.cookies || []).length,
            };

            let html = '';

            TAB_LIST.forEach(tab => {
                if (tab.id === 'console' && !response.verbose && !(this.result.notes || []).length) {
                    return;
                }

                html += '<button type="button" class="al-tab' +
                    (this.tab === tab.id ? ' al-tab-active' : '') + '" data-rtab="' + tab.id + '">' +
                    esc(tab.label) +
                    (counts[tab.id] ? '<span class="al-tab-count">' + counts[tab.id] + '</span>' : '') +
                    '</button>';
            });

            return html;
        }

        buildTab() {
            switch (this.tab) {
                case 'headers':
                    return this.buildHeaders();

                case 'request':
                    return this.buildRequest();

                case 'tests':
                    return this.buildTests();

                case 'timings':
                    return this.buildTimings();

                case 'redirects':
                    return this.buildRedirects();

                case 'cookies':
                    return this.buildCookies();

                case 'console':
                    return this.buildConsole();

                default:
                    return this.buildBody();
            }
        }

        buildBody() {
            const response = this.result.response || {};

            let html = '';

            if (response.error) {
                html += '<div class="al-error">' + esc(response.error) + '</div>';
            }

            (this.result.notes || []).forEach(note => {
                html += '<div class="al-note al-note-inline">' + esc(note) + '</div>';
            });

            const body = response.body || '';

            if (response.bodyEncoding === 'base64') {
                const contentType = response.contentType || '';

                if (contentType.startsWith('image/')) {
                    return html + '<div class="al-preview"><img alt="response" src="data:' +
                        Util.attr(contentType) + ';base64,' + Util.attr(body) + '"></div>';
                }

                return html + '<div class="al-note">The response is binary (' + esc(contentType) +
                    '). Use the download button to save it.</div>' +
                    '<pre class="al-code al-muted">' + esc(body.slice(0, 4000)) + '</pre>';
            }

            if (!body) {
                return html + '<div class="al-response-empty">The response body is empty.</div>';
            }

            html += '<div class="al-body-toolbar">';

            ['pretty', 'raw', 'tree', 'preview'].forEach(mode => {
                html += '<button type="button" class="al-chip' +
                    (this.bodyMode === mode ? ' al-chip-active' : '') +
                    '" data-mode="' + mode + '">' + mode + '</button>';
            });

            html += '<label class="al-wrap"><input type="checkbox" data-role="wrap"' +
                (this.wrap ? ' checked' : '') + '> wrap</label>';

            html += '<input type="search" class="al-search" data-role="search" placeholder="Find in body" ' +
                'value="' + Util.attr(this.search) + '">';

            html += '</div>';

            html += '<div class="al-body-content' + (this.wrap ? ' al-wrapped' : '') + '">';

            if (this.search) {
                html += this.buildSearchView(body);
            }
            else if (this.bodyMode === 'preview') {
                html += this.buildPreview(body, response.contentType);
            }
            else {
                html += Format.render(body, response.contentType, this.bodyMode);
            }

            html += '</div>';

            return html;
        }

        /**
         * Searching happens on the escaped text, so the needle is matched
         * against exactly what the reader sees and no marker can be injected
         * through the response body.
         */
        buildSearchView(body) {
            const escapedBody = esc(body);
            const needle = esc(this.search).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

            let pattern;

            try {
                pattern = new RegExp(needle, 'gi');
            }
            catch (error) {
                return '<pre class="al-code">' + escapedBody + '</pre>';
            }

            const count = (escapedBody.match(pattern) || []).length;

            const highlighted = escapedBody.replace(pattern, match => '<mark>' + match + '</mark>');

            return '<div class="al-note">' + count + ' match' + (count === 1 ? '' : 'es') + '</div>' +
                '<pre class="al-code">' + highlighted + '</pre>';
        }

        /**
         * HTML previews render in a fully sandboxed iframe: no scripts, no
         * same-origin access, no forms. A response body is untrusted content and
         * must never get to run inside the CRM.
         */
        buildPreview(body, contentType) {
            const language = Format.detectLanguage(contentType, body);

            if (language === 'html') {
                return '<iframe class="al-iframe" sandbox="" srcdoc="' + Util.attr(body) + '"></iframe>';
            }

            return Format.render(body, contentType, 'pretty');
        }

        buildHeaders() {
            const headers = (this.result.response || {}).headers || [];

            if (!headers.length) {
                return '<div class="al-response-empty">No response headers are visible.</div>';
            }

            let html = '<table class="al-table"><tbody>';

            headers.forEach(header => {
                html += '<tr><th>' + esc(header.key) + '</th><td>' + esc(header.value) + '</td></tr>';
            });

            return html + '</tbody></table>';
        }

        buildRequest() {
            const request = this.result.request || {};
            const meta = this.result.meta || {};

            let html = '<table class="al-table"><tbody>';

            html += '<tr><th>Method</th><td>' + esc(request.method) + '</td></tr>';
            html += '<tr><th>URL</th><td class="al-break">' + esc(request.url) + '</td></tr>';

            if (meta.environmentName) {
                html += '<tr><th>Environment</th><td>' + esc(meta.environmentName) + '</td></tr>';
            }

            if (meta.authType && meta.authType !== 'none') {
                html += '<tr><th>Auth</th><td>' + esc(meta.authType) + '</td></tr>';
            }

            html += '</tbody></table>';

            html += '<h5 class="al-subhead">Headers sent</h5><table class="al-table"><tbody>';

            (request.headers || []).forEach(header => {
                html += '<tr><th>' + esc(header.key) + '</th><td class="al-break">' +
                    esc(header.value) + '</td></tr>';
            });

            html += '</tbody></table>';

            if (request.body) {
                html += '<h5 class="al-subhead">Body sent</h5>';

                html += typeof request.body === 'string'
                    ? '<pre class="al-code">' + esc(request.body) + '</pre>'
                    : '<pre class="al-code">' + esc(JSON.stringify(request.body, null, 2)) + '</pre>';
            }

            if (meta.variables && Object.keys(meta.variables).length) {
                html += '<h5 class="al-subhead">Variables in scope</h5><table class="al-table"><tbody>';

                Object.keys(meta.variables).sort().forEach(key => {
                    html += '<tr><th>' + esc(key) + '</th><td class="al-break">' +
                        esc(meta.variables[key]) + '</td></tr>';
                });

                html += '</tbody></table>';
            }

            if (meta.curl) {
                html += '<h5 class="al-subhead">As curl</h5><pre class="al-code">' + esc(meta.curl) + '</pre>';
            }

            return html;
        }

        buildTests() {
            const assertions = this.result.assertions || {};
            const list = assertions.list || [];
            const extracted = this.result.extracted || [];

            let html = '';

            if (!list.length) {
                html += '<div class="al-response-empty">No assertions are defined. ' +
                    'Add some on the Tests tab to turn this request into a check.</div>';
            }
            else {
                html += '<table class="al-table al-table-tests"><tbody>';

                list.forEach(item => {
                    html += '<tr class="' + (item.ok ? 'al-pass' : 'al-fail') + '">' +
                        '<td class="al-test-mark">' + (item.ok ? '✓' : '✕') + '</td>' +
                        '<td><div class="al-test-name">' + esc(item.name) + '</div>' +
                        (item.ok ? '' : '<div class="al-test-message">' + esc(item.message) + '</div>') +
                        '</td></tr>';
                });

                html += '</tbody></table>';
            }

            if (extracted.length) {
                html += '<h5 class="al-subhead">Extracted variables</h5><table class="al-table"><tbody>';

                extracted.forEach(item => {
                    html += '<tr class="' + (item.ok ? '' : 'al-fail') + '"><th>' + esc(item.name) + '</th>' +
                        '<td class="al-break">' + esc(item.ok ? item.value : item.message) +
                        (item.target === 'environment'
                            ? ' <span class="al-badge">saved to environment</span>'
                            : '') +
                        '</td></tr>';
                });

                html += '</tbody></table>';
            }

            return html;
        }

        buildTimings() {
            const timings = (this.result.response || {}).timings || {};
            const keys = ['dns', 'tcp', 'tls', 'request', 'ttfb', 'download'];

            const total = Number(timings.total) ||
                keys.reduce((sum, key) => sum + (Number(timings[key]) || 0), 0);

            if (!total) {
                return '<div class="al-response-empty">No timing breakdown is available for this run. ' +
                    'The PHP engine always reports one; the browser needs the target to send ' +
                    'Timing-Allow-Origin.</div>';
            }

            let html = '<table class="al-table al-table-timings"><tbody>';

            keys.forEach(key => {
                const value = Number(timings[key]) || 0;
                const share = total > 0 ? Math.max(0.5, (value / total) * 100) : 0;

                html += '<tr><th>' + esc(key) + '</th>' +
                    '<td class="al-bar-cell"><span class="al-bar" style="width:' + share.toFixed(1) + '%"></span></td>' +
                    '<td class="al-bar-value">' + esc(value.toFixed(1)) + ' ms</td></tr>';
            });

            html += '<tr class="al-total"><th>total</th><td></td><td class="al-bar-value">' +
                esc(Number(total).toFixed(1)) + ' ms</td></tr>';

            return html + '</tbody></table>';
        }

        buildRedirects() {
            const redirects = (this.result.response || {}).redirects || [];

            if (!redirects.length) {
                return '<div class="al-response-empty">The request was answered without a redirect.</div>';
            }

            let html = '<table class="al-table"><tbody>';

            redirects.forEach((hop, index) => {
                html += '<tr><th>' + (index + 1) + '. ' + esc(hop.statusCode || '') + '</th>' +
                    '<td class="al-break">' + esc(hop.from || '') +
                    '<div class="al-muted">→ ' + esc(hop.to || '') + '</div></td></tr>';
            });

            return html + '</tbody></table>';
        }

        buildCookies() {
            const cookies = (this.result.response || {}).cookies || [];

            if (!cookies.length) {
                return '<div class="al-response-empty">No cookies were set. ' +
                    'The browser engine never reports cookies: the browser keeps them out of reach of scripts.</div>';
            }

            let html = '<table class="al-table"><tbody>';

            cookies.forEach(cookie => {
                html += '<tr><th>' + esc(cookie.name) + '</th><td class="al-break">' +
                    esc(cookie.value) +
                    (cookie.domain ? ' <span class="al-muted">' + esc(cookie.domain) + '</span>' : '') +
                    '</td></tr>';
            });

            return html + '</tbody></table>';
        }

        buildConsole() {
            const response = this.result.response || {};

            let html = '';

            (this.result.notes || []).forEach(note => {
                html += '<div class="al-note al-note-inline">' + esc(note) + '</div>';
            });

            if (response.verbose) {
                html += '<pre class="al-code al-verbose">' + esc(response.verbose) + '</pre>';
            }
            else {
                html += '<div class="al-note">Turn on "Capture transport log" under Transport to record the ' +
                    'libcurl trace for the PHP engine.</div>';
            }

            return html;
        }

        handleClick(event) {
            const tab = event.target.closest('[data-rtab]');

            if (tab && this.container.contains(tab)) {
                this.tab = tab.getAttribute('data-rtab');

                this.render();

                return;
            }

            const mode = event.target.closest('[data-mode]');

            if (mode && this.container.contains(mode)) {
                this.bodyMode = mode.getAttribute('data-mode');

                this.render();

                return;
            }

            const toggle = event.target.closest('.al-toggle');

            if (toggle && this.container.contains(toggle)) {
                const node = toggle.closest('.al-tree-node');

                if (node) {
                    node.classList.toggle('al-collapsed');
                    toggle.textContent = node.classList.contains('al-collapsed') ? '▸' : '▾';
                }

                return;
            }

            const action = event.target.closest('[data-action]');

            if (action && this.container.contains(action)) {
                this.onAction(action.getAttribute('data-action'), this.result);
            }
        }

        handleInput(event) {
            const target = event.target;

            if (target.getAttribute('data-role') === 'search') {
                this.search = target.value;

                const content = this.container.querySelector('.al-body-content');

                if (content) {
                    const body = (this.result.response || {}).body || '';

                    content.innerHTML = this.search
                        ? this.buildSearchView(body)
                        : Format.render(body, (this.result.response || {}).contentType, this.bodyMode);
                }

                return;
            }

            if (target.getAttribute('data-role') === 'wrap') {
                this.wrap = target.checked;

                const content = this.container.querySelector('.al-body-content');

                if (content) {
                    content.classList.toggle('al-wrapped', this.wrap);
                }
            }
        }
    }

    return ResponseView;
});
