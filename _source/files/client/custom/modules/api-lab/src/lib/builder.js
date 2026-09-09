/**
 * The request builder: the URL bar and everything under the tab strip.
 *
 * The panel is field-spec driven. Auth schemes, transport options and assertion
 * operators are declared as data at the top of this file and rendered by one
 * generic form renderer, which is why adding a new auth scheme or a new cURL
 * option is a two-line change here and a two-line change in the PHP signer,
 * rather than a new bespoke panel.
 *
 * Editing binds straight into the draft object through data-bind attributes and
 * a single delegated listener, so typing never triggers a re-render.
 */
define('api-lab:lib/builder', ['api-lab:lib/util', 'api-lab:lib/kv-editor'], function (Util, KvEditor) {

    const esc = value => Util.esc(value);

    const BODY_TYPE_LIST = [
        {value: 'none', label: 'None'},
        {value: 'json', label: 'JSON'},
        {value: 'text', label: 'Text'},
        {value: 'xml', label: 'XML'},
        {value: 'html', label: 'HTML'},
        {value: 'javascript', label: 'JavaScript'},
        {value: 'yaml', label: 'YAML'},
        {value: 'formUrlEncoded', label: 'Form URL-encoded'},
        {value: 'multipartFormData', label: 'Multipart form data'},
        {value: 'binary', label: 'Binary file'},
        {value: 'graphql', label: 'GraphQL'},
        {value: 'raw', label: 'Raw (no content type)'},
    ];

    const AUTH_TYPE_LIST = [
        {value: 'inherit', label: 'Inherit from collection'},
        {value: 'none', label: 'No auth'},
        {value: 'basic', label: 'Basic'},
        {value: 'bearer', label: 'Bearer token'},
        {value: 'apiKey', label: 'API key'},
        {value: 'customHeader', label: 'Custom header'},
        {value: 'jwtBearer', label: 'JWT bearer'},
        {value: 'oauth1', label: 'OAuth 1.0a'},
        {value: 'oauth2', label: 'OAuth 2.0'},
        {value: 'awsSigV4', label: 'AWS Signature v4'},
        {value: 'digest', label: 'Digest'},
        {value: 'ntlm', label: 'NTLM'},
        {value: 'espoApiKey', label: 'EspoCRM API key'},
        {value: 'espoHmac', label: 'EspoCRM HMAC'},
    ];

    /** Auth schemes libcurl can speak but a browser cannot. */
    const PHP_ONLY_AUTH = ['digest', 'ntlm'];

    const AUTH_FIELDS = {
        none: [],
        inherit: [],
        basic: [
            {name: 'username', label: 'Username'},
            {name: 'password', label: 'Password', type: 'password'},
        ],
        bearer: [
            {name: 'token', label: 'Token', type: 'textarea', rows: 3},
            {name: 'prefix', label: 'Prefix', placeholder: 'Bearer'},
            {name: 'headerName', label: 'Header name', placeholder: 'Authorization'},
        ],
        apiKey: [
            {name: 'key', label: 'Key', placeholder: 'X-Api-Key'},
            {name: 'value', label: 'Value', type: 'password'},
            {name: 'in', label: 'Add to', type: 'select', options: [
                {value: 'header', label: 'Header'},
                {value: 'query', label: 'Query parameter'},
                {value: 'cookie', label: 'Cookie'},
            ]},
        ],
        customHeader: [
            {name: 'key', label: 'Header name', placeholder: 'Authorization'},
            {name: 'value', label: 'Header value', type: 'textarea', rows: 2},
        ],
        jwtBearer: [
            {name: 'algorithm', label: 'Algorithm', type: 'select', options: [
                {value: 'HS256', label: 'HS256'},
                {value: 'HS384', label: 'HS384'},
                {value: 'HS512', label: 'HS512'},
                {value: 'RS256', label: 'RS256 (server engine)'},
                {value: 'RS384', label: 'RS384 (server engine)'},
                {value: 'RS512', label: 'RS512 (server engine)'},
                {value: 'none', label: 'none (unsigned)'},
            ]},
            {name: 'secret', label: 'Secret or private key', type: 'textarea', rows: 4,
                hint: 'HMAC secret, or a PEM private key for RS*.'},
            {name: 'secretIsBase64', label: 'Secret is base64', type: 'bool'},
            {name: 'payload', label: 'Payload claims (JSON)', type: 'textarea', rows: 5,
                placeholder: '{"sub": "1234", "aud": "api"}'},
            {name: 'ttl', label: 'Expiry in seconds', type: 'number',
                hint: 'Adds exp = now + ttl when the payload has no exp.'},
            {name: 'keyId', label: 'Key id (kid)'},
            {name: 'headerName', label: 'Header name', placeholder: 'Authorization'},
            {name: 'prefix', label: 'Prefix', placeholder: 'Bearer'},
        ],
        oauth1: [
            {name: 'consumerKey', label: 'Consumer key'},
            {name: 'consumerSecret', label: 'Consumer secret', type: 'password'},
            {name: 'token', label: 'Token'},
            {name: 'tokenSecret', label: 'Token secret', type: 'password'},
            {name: 'signatureMethod', label: 'Signature method', type: 'select', options: [
                {value: 'HMAC-SHA1', label: 'HMAC-SHA1'},
                {value: 'HMAC-SHA256', label: 'HMAC-SHA256'},
                {value: 'PLAINTEXT', label: 'PLAINTEXT'},
            ]},
            {name: 'realm', label: 'Realm'},
            {name: 'callback', label: 'Callback URL'},
            {name: 'verifier', label: 'Verifier'},
            {name: 'addTo', label: 'Add to', type: 'select', options: [
                {value: 'header', label: 'Authorization header'},
                {value: 'query', label: 'Query parameters'},
            ]},
            {name: 'includeBodyInSignature', label: 'Sign form body', type: 'bool',
                hint: 'Include an application/x-www-form-urlencoded body in the signature base string.'},
        ],
        oauth2: [
            {name: 'grantType', label: 'Grant type', type: 'select', options: [
                {value: 'client_credentials', label: 'Client credentials'},
                {value: 'password', label: 'Password'},
                {value: 'refresh_token', label: 'Refresh token'},
                {value: 'authorization_code', label: 'Authorization code'},
            ]},
            {name: 'tokenUrl', label: 'Token URL'},
            {name: 'authUrl', label: 'Authorization URL',
                hint: 'Only for the authorization code grant.'},
            {name: 'clientId', label: 'Client id'},
            {name: 'clientSecret', label: 'Client secret', type: 'password'},
            {name: 'clientAuth', label: 'Client authentication', type: 'select', options: [
                {value: 'body', label: 'In the request body'},
                {value: 'basic', label: 'Basic auth header'},
            ]},
            {name: 'scope', label: 'Scope'},
            {name: 'audience', label: 'Audience'},
            {name: 'username', label: 'Username', hint: 'Password grant only.'},
            {name: 'password', label: 'Password', type: 'password', hint: 'Password grant only.'},
            {name: 'redirectUri', label: 'Redirect URI'},
            {name: 'usePkce', label: 'Use PKCE (S256)', type: 'bool'},
            {name: 'code', label: 'Authorization code'},
            {name: 'codeVerifier', label: 'Code verifier'},
            {name: 'refreshToken', label: 'Refresh token', type: 'password'},
            {name: 'accessToken', label: 'Access token', type: 'textarea', rows: 3,
                hint: 'Filled in by "Get token". You can also paste one.'},
            {name: 'prefix', label: 'Prefix', placeholder: 'Bearer'},
            {name: 'addTo', label: 'Add to', type: 'select', options: [
                {value: 'header', label: 'Authorization header'},
                {value: 'query', label: 'Query parameter'},
            ]},
        ],
        awsSigV4: [
            {name: 'accessKey', label: 'Access key id'},
            {name: 'secretKey', label: 'Secret access key', type: 'password'},
            {name: 'sessionToken', label: 'Session token', type: 'password'},
            {name: 'region', label: 'Region', placeholder: 'us-east-1'},
            {name: 'service', label: 'Service', placeholder: 'execute-api'},
            {name: 'unsignedPayload', label: 'Unsigned payload', type: 'bool',
                hint: 'Required for multipart bodies, which the client assembles itself.'},
        ],
        digest: [
            {name: 'username', label: 'Username'},
            {name: 'password', label: 'Password', type: 'password'},
        ],
        ntlm: [
            {name: 'username', label: 'Username'},
            {name: 'password', label: 'Password', type: 'password'},
            {name: 'domain', label: 'Domain'},
        ],
        espoApiKey: [
            {name: 'apiKey', label: 'API key', type: 'password',
                hint: 'From an API user in Administration - API Users.'},
        ],
        espoHmac: [
            {name: 'apiKey', label: 'API key'},
            {name: 'secretKey', label: 'Secret key', type: 'password'},
        ],
    };

    const SETTING_GROUPS = [
        {
            label: 'Timeouts and retries',
            fields: [
                {name: 'timeout', label: 'Timeout (seconds)', type: 'number'},
                {name: 'connectTimeout', label: 'Connect timeout (seconds)', type: 'number', php: true},
                {name: 'retryCount', label: 'Retries', type: 'number', php: true},
                {name: 'retryDelayMs', label: 'Retry delay (ms)', type: 'number', php: true},
                {name: 'retryOnStatus', label: 'Retry on statuses', type: 'list', php: true,
                    placeholder: '429, 502, 503'},
                {name: 'retryOnError', label: 'Retry on transport error', type: 'bool', php: true},
            ],
        },
        {
            label: 'Redirects',
            fields: [
                {name: 'followRedirects', label: 'Follow redirects', type: 'bool'},
                {name: 'maxRedirects', label: 'Maximum redirects', type: 'number', php: true},
            ],
        },
        {
            label: 'TLS',
            fields: [
                {name: 'verifySsl', label: 'Verify certificate', type: 'bool', php: true},
                {name: 'verifyHost', label: 'Verify host name', type: 'bool', php: true},
                {name: 'caCertAttachmentId', label: 'CA bundle', type: 'file', php: true},
                {name: 'clientCertAttachmentId', label: 'Client certificate', type: 'file', php: true},
                {name: 'clientKeyAttachmentId', label: 'Client key', type: 'file', php: true},
                {name: 'clientKeyPassword', label: 'Client key password', type: 'password', php: true},
            ],
        },
        {
            label: 'Proxy',
            fields: [
                {name: 'proxyUrl', label: 'Proxy URL', php: true, placeholder: 'http://proxy.local:3128'},
                {name: 'proxyAuth', label: 'Proxy credentials', type: 'password', php: true,
                    placeholder: 'user:password'},
                {name: 'proxyType', label: 'Proxy type', type: 'select', php: true, options: [
                    {value: 'http', label: 'HTTP'},
                    {value: 'socks4', label: 'SOCKS4'},
                    {value: 'socks5', label: 'SOCKS5'},
                    {value: 'socks5h', label: 'SOCKS5 with remote DNS'},
                ]},
                {name: 'noProxy', label: 'Bypass hosts', php: true, placeholder: 'localhost,.internal'},
            ],
        },
        {
            label: 'Protocol',
            fields: [
                {name: 'httpVersion', label: 'HTTP version', type: 'select', php: true, options: [
                    {value: 'auto', label: 'Negotiate'},
                    {value: '1.0', label: 'HTTP/1.0'},
                    {value: '1.1', label: 'HTTP/1.1'},
                    {value: '2', label: 'HTTP/2'},
                    {value: '3', label: 'HTTP/3'},
                ]},
                {name: 'ipVersion', label: 'IP version', type: 'select', php: true, options: [
                    {value: 'auto', label: 'Either'},
                    {value: 'v4', label: 'IPv4 only'},
                    {value: 'v6', label: 'IPv6 only'},
                ]},
                {name: 'acceptEncoding', label: 'Accept-Encoding', php: true,
                    placeholder: 'gzip, deflate'},
                {name: 'keepAlive', label: 'Reuse connections', type: 'bool', php: true},
                {name: 'dnsResolve', label: 'DNS overrides', type: 'list', php: true,
                    placeholder: 'example.com:443:127.0.0.1'},
            ],
        },
        {
            label: 'Identity',
            fields: [
                {name: 'userAgent', label: 'User agent', php: true},
                {name: 'referer', label: 'Referer', php: true},
                {name: 'sendCookies', label: 'Send and keep cookies', type: 'bool', php: true},
                {name: 'cookieJar', label: 'Cookie jar', type: 'textarea', rows: 3, php: true,
                    placeholder: 'session=abc; theme=dark'},
            ],
        },
        {
            label: 'Browser engine',
            fields: [
                {name: 'browserCredentials', label: 'Credentials', type: 'select', options: [
                    {value: 'same-origin', label: 'Same origin (sends your Espo session)'},
                    {value: 'omit', label: 'Omit'},
                    {value: 'include', label: 'Include (needs CORS credentials)'},
                ]},
                {name: 'browserMode', label: 'Fetch mode', type: 'select', options: [
                    {value: 'cors', label: 'CORS'},
                    {value: 'same-origin', label: 'Same origin only'},
                ]},
            ],
        },
        {
            label: 'Limits and privacy',
            fields: [
                {name: 'maxResponseSize', label: 'Maximum response size (bytes)', type: 'number'},
                {name: 'urlEncodeParams', label: 'URL-encode query parameters', type: 'bool'},
                {name: 'redactStoredCredentials', label: 'Mask credentials in saved history', type: 'bool'},
                {name: 'verbose', label: 'Capture transport log', type: 'bool', php: true,
                    hint: 'Records the libcurl trace: TLS handshake, negotiated protocol, raw headers.'},
            ],
        },
    ];

    const ASSERTION_SOURCES = [
        {value: 'status', label: 'Status code'},
        {value: 'statusText', label: 'Status text'},
        {value: 'responseTime', label: 'Response time (ms)'},
        {value: 'responseSize', label: 'Response size'},
        {value: 'header', label: 'Header'},
        {value: 'contentType', label: 'Content type'},
        {value: 'body', label: 'Body text'},
        {value: 'jsonPath', label: 'JSON path'},
        {value: 'cookie', label: 'Cookie'},
        {value: 'redirectCount', label: 'Redirect count'},
        {value: 'error', label: 'Transport error'},
    ];

    const ASSERTION_OPERATORS = [
        {value: 'equals', label: 'equals'},
        {value: 'notEquals', label: 'does not equal'},
        {value: 'contains', label: 'contains'},
        {value: 'notContains', label: 'does not contain'},
        {value: 'startsWith', label: 'starts with'},
        {value: 'endsWith', label: 'ends with'},
        {value: 'matches', label: 'matches regex'},
        {value: 'notMatches', label: 'does not match regex'},
        {value: 'exists', label: 'exists'},
        {value: 'notExists', label: 'does not exist'},
        {value: 'greaterThan', label: 'is greater than'},
        {value: 'lessThan', label: 'is less than'},
        {value: 'greaterOrEqual', label: 'is at least'},
        {value: 'lessOrEqual', label: 'is at most'},
        {value: 'between', label: 'is between (a,b)'},
        {value: 'inList', label: 'is one of (a,b,c)'},
        {value: 'notInList', label: 'is none of (a,b,c)'},
        {value: 'isEmpty', label: 'is empty'},
        {value: 'isNotEmpty', label: 'is not empty'},
        {value: 'isJson', label: 'is JSON'},
        {value: 'isXml', label: 'is XML'},
        {value: 'isNull', label: 'is null'},
        {value: 'isTrue', label: 'is true'},
        {value: 'isFalse', label: 'is false'},
        {value: 'isArray', label: 'is an array'},
        {value: 'isObject', label: 'is an object'},
        {value: 'isNumber', label: 'is a number'},
        {value: 'hasKeys', label: 'has keys (a,b)'},
        {value: 'lengthEquals', label: 'has length'},
        {value: 'countEquals', label: 'has item count'},
    ];

    const EXTRACTOR_SOURCES = [
        {value: 'jsonPath', label: 'JSON path'},
        {value: 'header', label: 'Header'},
        {value: 'cookie', label: 'Cookie'},
        {value: 'regex', label: 'Regex (first group)'},
        {value: 'xpath', label: 'XPath'},
        {value: 'status', label: 'Status code'},
        {value: 'body', label: 'Whole body'},
    ];

    const EXTRACTOR_TARGETS = [
        {value: 'runtime', label: 'This run only'},
        {value: 'environment', label: 'Save to environment'},
    ];

    const TAB_LIST = [
        {id: 'params', label: 'Params'},
        {id: 'headers', label: 'Headers'},
        {id: 'auth', label: 'Auth'},
        {id: 'body', label: 'Body'},
        {id: 'tests', label: 'Tests'},
        {id: 'extract', label: 'Extract'},
        {id: 'vars', label: 'Vars'},
        {id: 'transport', label: 'Transport'},
        {id: 'docs', label: 'Docs'},
    ];

    class Builder {

        /**
         * @param options {{
         *   container: HTMLElement,
         *   draft: Object,
         *   onChange: Function,
         *   onSend: Function,
         *   onAction: Function,
         *   uploadFile: Function
         * }}
         */
        constructor(options) {
            this.container = options.container;
            this.draft = options.draft;
            this.onChange = options.onChange || function () {};
            this.onSend = options.onSend || function () {};
            this.onAction = options.onAction || function () {};
            this.uploadFile = options.uploadFile || function () { return Promise.resolve(null); };

            this.tab = 'params';
            this.editors = {};
            this.sending = false;

            this.handleInput = this.handleInput.bind(this);
            this.handleChange = this.handleChange.bind(this);
            this.handleClick = this.handleClick.bind(this);
            this.handleKeydown = this.handleKeydown.bind(this);
        }

        setDraft(draft) {
            this.draft = draft;

            this.render();
        }

        setSending(sending) {
            this.sending = sending;

            const button = this.container.querySelector('[data-action="send"]');

            if (button) {
                button.disabled = sending;
                button.textContent = sending ? 'Sending…' : 'Send';
            }
        }

        render() {
            this.container.innerHTML =
                '<div class="al-urlbar">' + this.buildUrlBar() + '</div>' +
                '<div class="al-tabs">' + this.buildTabs() + '</div>' +
                '<div class="al-tabbody" data-role="tabbody"></div>';

            this.container.removeEventListener('input', this.handleInput);
            this.container.removeEventListener('change', this.handleChange);
            this.container.removeEventListener('click', this.handleClick);
            this.container.removeEventListener('keydown', this.handleKeydown);

            this.container.addEventListener('input', this.handleInput);
            this.container.addEventListener('change', this.handleChange);
            this.container.addEventListener('click', this.handleClick);
            this.container.addEventListener('keydown', this.handleKeydown);

            this.renderTab();
        }

        buildUrlBar() {
            const draft = this.draft;
            const isCustom = draft.method === 'CUSTOM';

            let html = '<select class="al-method" data-bind="method" ' +
                'style="color:' + Util.methodColor(draft.method) + '">';

            Util.METHOD_LIST.forEach(method => {
                html += '<option value="' + method + '"' +
                    (draft.method === method ? ' selected' : '') + '>' + method + '</option>';
            });

            html += '</select>';

            if (isCustom) {
                html += '<input type="text" class="al-custom-method" data-bind="customMethod" ' +
                    'placeholder="VERB" value="' + Util.attr(draft.customMethod || '') + '">';
            }

            html += '<input type="text" class="al-url" data-bind="url" spellcheck="false" ' +
                'autocomplete="off" placeholder="https://api.example.com/v1/resource   -   or paste a curl command" ' +
                'value="' + Util.attr(draft.url || '') + '">';

            html += '<select class="al-engine" data-bind="engine" title="Where the request is sent from">' +
                '<option value="php"' + (draft.engine === 'php' ? ' selected' : '') + '>PHP · server</option>' +
                '<option value="javascript"' + (draft.engine === 'javascript' ? ' selected' : '') +
                '>JS · browser</option>' +
                '</select>';

            html += '<button type="button" class="btn btn-primary al-send" data-action="send">Send</button>';

            html += '<div class="al-urlbar-menu">' +
                '<button type="button" class="btn btn-default" data-action="save" title="Save (Ctrl+S)">Save</button>' +
                '<button type="button" class="btn btn-default" data-action="code" title="Code snippet">&lt;/&gt;</button>' +
                '<button type="button" class="btn btn-default" data-action="preview" ' +
                'title="Show the request as it will be sent">⤳</button>' +
                '</div>';

            if (draft.protocol !== 'http') {
                html += '<div class="al-protocol-note">Protocol: ' + esc(draft.protocol) +
                    ' — runs in the browser.</div>';
            }

            return html;
        }

        buildTabs() {
            let html = '';

            TAB_LIST.forEach(tab => {
                const count = this.tabCount(tab.id);

                html += '<button type="button" class="al-tab' +
                    (this.tab === tab.id ? ' al-tab-active' : '') + '" data-tab="' + tab.id + '">' +
                    esc(tab.label) +
                    (count ? '<span class="al-tab-count">' + count + '</span>' : '') +
                    '</button>';
            });

            if (this.draft.protocol !== 'http') {
                html += '<button type="button" class="al-tab' +
                    (this.tab === 'socket' ? ' al-tab-active' : '') + '" data-tab="socket">Stream</button>';
            }

            return html;
        }

        /** The little badge that says a tab holds something. */
        tabCount(tabId) {
            const draft = this.draft;

            switch (tabId) {
                case 'params':
                    return (draft.params || []).filter(row => row.enabled !== false && row.key).length;

                case 'headers':
                    return (draft.headers || []).filter(row => row.enabled !== false && row.key).length;

                case 'tests':
                    return (draft.assertions || []).length;

                case 'extract':
                    return (draft.extractors || []).length;

                case 'vars':
                    return (draft.variables || []).length;

                case 'auth':
                    return draft.authType && draft.authType !== 'none' && draft.authType !== 'inherit' ? 1 : 0;

                case 'body':
                    return draft.bodyType && draft.bodyType !== 'none' ? 1 : 0;

                default:
                    return 0;
            }
        }

        renderTab() {
            const body = this.container.querySelector('[data-role="tabbody"]');

            if (!body) {
                return;
            }

            this.editors = {};

            switch (this.tab) {
                case 'params':
                    body.innerHTML = '<div data-role="params"></div>' +
                        this.note('Query parameters are appended to the URL. ' +
                            'Values may use {{variables}}.');

                    this.mountEditor('params', body.querySelector('[data-role="params"]'), {
                        rows: this.draft.params,
                        columns: ['key', 'value', 'description'],
                        placeholders: {key: 'Parameter', value: 'Value', description: 'Description'},
                        onChange: rows => {
                            this.draft.params = rows;
                            this.refreshTabs();
                            this.onChange();
                        },
                    });

                    break;

                case 'headers':
                    body.innerHTML = '<div data-role="headers"></div>' +
                        this.note('A row with an empty value removes a header the client would otherwise add. ' +
                            'Collection headers are merged in first; a header here wins.');

                    this.mountEditor('headers', body.querySelector('[data-role="headers"]'), {
                        rows: this.draft.headers,
                        columns: ['key', 'value', 'description'],
                        placeholders: {key: 'Header', value: 'Value', description: 'Description'},
                        onChange: rows => {
                            this.draft.headers = rows;
                            this.refreshTabs();
                            this.onChange();
                        },
                    });

                    break;

                case 'auth':
                    body.innerHTML = this.buildAuth();

                    break;

                case 'body':
                    body.innerHTML = this.buildBody();

                    this.mountBodyEditors(body);

                    break;

                case 'tests':
                    body.innerHTML = '<div data-role="tests"></div>' +
                        this.note('Assertions are evaluated on the server for both engines and by the ' +
                            'scheduled monitor, so a test written here behaves the same everywhere.');

                    this.mountEditor('tests', body.querySelector('[data-role="tests"]'), {
                        rows: this.draft.assertions,
                        columns: ['source', 'property', 'operator', 'value', 'name'],
                        selects: {source: ASSERTION_SOURCES, operator: ASSERTION_OPERATORS},
                        placeholders: {
                            property: 'Header / JSON path',
                            value: 'Expected',
                            name: 'Test name (optional)',
                            addLabel: 'Add assertion',
                        },
                        allowBulk: false,
                        onChange: rows => {
                            this.draft.assertions = rows;
                            this.refreshTabs();
                            this.onChange();
                        },
                    });

                    break;

                case 'extract':
                    body.innerHTML = '<div data-role="extract"></div>' +
                        this.note('Extracted values become variables. Choose "Save to environment" to chain ' +
                            'a login response into every following request.');

                    this.mountEditor('extract', body.querySelector('[data-role="extract"]'), {
                        rows: this.draft.extractors,
                        columns: ['name', 'source', 'expression', 'target'],
                        selects: {source: EXTRACTOR_SOURCES, target: EXTRACTOR_TARGETS},
                        placeholders: {
                            name: 'Variable name',
                            expression: '$.access_token',
                            addLabel: 'Add extractor',
                        },
                        allowBulk: false,
                        onChange: rows => {
                            this.draft.extractors = rows;
                            this.refreshTabs();
                            this.onChange();
                        },
                    });

                    break;

                case 'vars':
                    body.innerHTML = '<div data-role="vars"></div>' +
                        this.note('Request variables beat environment variables, which beat collection ' +
                            'variables. Dynamic helpers: {{$guid}}, {{$timestamp}}, {{$isoTimestamp}}, ' +
                            '{{$randomInt:100}}, {{$randomHex:32}}, {{$nonce}}, {{$randomEmail}}.');

                    this.mountEditor('vars', body.querySelector('[data-role="vars"]'), {
                        rows: this.draft.variables,
                        columns: ['key', 'value', 'description'],
                        allowSecret: true,
                        placeholders: {key: 'Name', value: 'Value', description: 'Description'},
                        onChange: rows => {
                            this.draft.variables = rows;
                            this.refreshTabs();
                            this.onChange();
                        },
                    });

                    break;

                case 'transport':
                    body.innerHTML = this.buildTransport();

                    break;

                case 'docs':
                    body.innerHTML = this.buildDocs();

                    break;

                case 'socket':
                    body.innerHTML = this.buildSocket();

                    break;
            }
        }

        refreshTabs() {
            const tabs = this.container.querySelector('.al-tabs');

            if (tabs) {
                tabs.innerHTML = this.buildTabs();
            }
        }

        mountEditor(name, element, options) {
            if (!element) {
                return;
            }

            const editor = new KvEditor(Object.assign({container: element}, options));

            editor.render();

            this.editors[name] = editor;
        }

        note(text) {
            return '<div class="al-note">' + esc(text) + '</div>';
        }

        // -- auth -------------------------------------------------------------

        buildAuth() {
            const draft = this.draft;

            let html = '<div class="al-form-row"><label>Auth type</label>' +
                '<select data-bind="authType">';

            AUTH_TYPE_LIST.forEach(option => {
                html += '<option value="' + option.value + '"' +
                    (draft.authType === option.value ? ' selected' : '') + '>' +
                    esc(option.label) + '</option>';
            });

            html += '</select></div>';

            if (draft.authType === 'inherit') {
                return html + this.note('This request uses the auth configured on its collection.');
            }

            if (PHP_ONLY_AUTH.includes(draft.authType) && draft.engine === 'javascript') {
                html += '<div class="al-warning">' + esc(draft.authType) +
                    ' authentication is only available on the PHP engine.</div>';
            }

            const fields = AUTH_FIELDS[draft.authType] || [];

            html += '<div class="al-form">';

            fields.forEach(field => {
                html += this.buildField(field, draft.auth || {}, 'data-bind-auth');
            });

            html += '</div>';

            if (draft.authType === 'oauth2') {
                html += '<div class="al-form-actions">' +
                    '<button type="button" class="btn btn-default btn-sm" data-action="oauthToken">' +
                    'Get token</button>' +
                    '<button type="button" class="btn btn-default btn-sm" data-action="oauthAuthorize">' +
                    'Open authorization URL</button>' +
                    '</div>' +
                    this.note('The token is fetched by the server, so the client secret never reaches the ' +
                        'browser, and the token is cached on the selected environment for the monitor to use.');
            }

            if (draft.authType === 'espoHmac' || draft.authType === 'espoApiKey') {
                html += this.note('For testing this EspoCRM instance: point the URL at ' +
                    '{{siteUrl}}/api/v1/… and use an API user from Administration - API Users.');
            }

            return html;
        }

        // -- body -------------------------------------------------------------

        buildBody() {
            const draft = this.draft;

            let html = '<div class="al-form-row"><label>Body type</label><select data-bind="bodyType">';

            BODY_TYPE_LIST.forEach(option => {
                html += '<option value="' + option.value + '"' +
                    (draft.bodyType === option.value ? ' selected' : '') + '>' +
                    esc(option.label) + '</option>';
            });

            html += '</select>';

            if (['json', 'xml'].includes(draft.bodyType)) {
                html += '<button type="button" class="btn btn-default btn-xs" data-action="formatBody">' +
                    'Format</button>';
            }

            html += '</div>';

            switch (draft.bodyType) {
                case 'none':
                    return html + this.note('No body is sent.');

                case 'formUrlEncoded':
                case 'multipartFormData':
                    return html + '<div data-role="form-fields"></div>' +
                        (draft.bodyType === 'multipartFormData'
                            ? this.note('File parts read from the request attachments. ' +
                                'Choose a row type of "file" and pick a file to upload it.')
                            : '');

                case 'binary':
                    return html + this.buildBinary();

                case 'graphql':
                    return html +
                        '<label class="al-label">Query</label>' +
                        '<textarea class="al-code-area" rows="10" data-bind="graphqlQuery" ' +
                        'spellcheck="false" placeholder="query Example($id: ID!) { node(id: $id) { id } }">' +
                        esc(draft.graphqlQuery || '') + '</textarea>' +
                        '<label class="al-label">Variables (JSON)</label>' +
                        '<textarea class="al-code-area" rows="5" data-bind="graphqlVariables" ' +
                        'spellcheck="false" placeholder=\'{"id": "1"}\'>' +
                        esc(draft.graphqlVariables || '') + '</textarea>' +
                        '<div class="al-form-row"><label>Operation name</label>' +
                        '<input type="text" data-bind="graphqlOperationName" value="' +
                        Util.attr(draft.graphqlOperationName || '') + '"></div>';

                default:
                    return html +
                        '<textarea class="al-code-area" rows="16" data-bind="body" spellcheck="false" ' +
                        'placeholder="Request body. {{variables}} are interpolated.">' +
                        esc(draft.body || '') + '</textarea>';
            }
        }

        buildBinary() {
            const attachmentId = this.draft.bodyAttachmentId;

            return '<div class="al-form-row"><label>File</label>' +
                '<input type="file" data-role="binary-file"></div>' +
                (attachmentId
                    ? this.note('Attached file id: ' + attachmentId +
                        (this.draft.bodyFileName ? ' (' + this.draft.bodyFileName + ')' : ''))
                    : this.note('The file is uploaded to EspoCRM and sent as the raw request body.'));
        }

        mountBodyEditors(body) {
            const draft = this.draft;

            if (draft.bodyType === 'formUrlEncoded' || draft.bodyType === 'multipartFormData') {
                const isMultipart = draft.bodyType === 'multipartFormData';

                this.mountEditor('formFields', body.querySelector('[data-role="form-fields"]'), {
                    rows: draft.formFields,
                    columns: isMultipart ? ['key', 'value', 'type'] : ['key', 'value', 'description'],
                    typeOptions: isMultipart
                        ? [{value: 'text', label: 'Text'}, {value: 'file', label: 'File'}]
                        : null,
                    placeholders: {key: 'Field', value: 'Value', description: 'Description'},
                    onChange: rows => {
                        draft.formFields = rows;
                        this.onChange();

                        if (isMultipart) {
                            this.decorateFileRows(body);
                        }
                    },
                });

                if (isMultipart) {
                    this.decorateFileRows(body);
                }
            }
        }

        /**
         * Adds a file picker to every multipart row whose type is "file". The
         * file is uploaded as an EspoCRM attachment, so the PHP engine can stream
         * it and the browser engine can be handed it back base64-encoded.
         */
        decorateFileRows(body) {
            const rows = body.querySelectorAll('.al-kv-table tr');

            rows.forEach(rowElement => {
                const index = parseInt(rowElement.getAttribute('data-index'), 10);
                const row = (this.draft.formFields || [])[index];

                if (!row || row.type !== 'file') {
                    return;
                }

                const valueCell = rowElement.querySelector('.al-kv-value');

                if (!valueCell || valueCell.querySelector('input[type="file"]')) {
                    return;
                }

                valueCell.innerHTML = '<input type="file" data-role="part-file" data-index="' + index + '">' +
                    (row.fileName ? '<span class="al-file-name">' + esc(row.fileName) + '</span>' : '');
            });
        }

        // -- transport --------------------------------------------------------

        buildTransport() {
            let html = '';

            SETTING_GROUPS.forEach(group => {
                html += '<div class="al-settings-group"><h5>' + esc(group.label) + '</h5><div class="al-form">';

                group.fields.forEach(field => {
                    html += this.buildField(field, this.draft.settings || {}, 'data-bind-setting');
                });

                html += '</div></div>';
            });

            return html + this.note('Options marked "server" are applied by libcurl and are ignored when the ' +
                'request runs in the browser. The collection supplies defaults; these override them.');
        }

        buildDocs() {
            return '<div class="al-form-row"><label>Name</label>' +
                '<input type="text" data-bind="name" value="' + Util.attr(this.draft.name || '') + '"></div>' +
                '<label class="al-label">Description</label>' +
                '<textarea rows="3" data-bind="description" class="al-code-area">' +
                esc(this.draft.description || '') + '</textarea>' +
                '<label class="al-label">Documentation</label>' +
                '<textarea rows="12" data-bind="docs" class="al-code-area" ' +
                'placeholder="Notes about this endpoint: what it does, what it needs, what it returns.">' +
                esc(this.draft.docs || '') + '</textarea>' +
                '<label class="al-label">Pre-request script (browser only)</label>' +
                '<textarea rows="8" data-bind="preRequestScript" class="al-code-area" spellcheck="false" ' +
                'placeholder="lab.setVar(\'nonce\', String(Date.now()));">' +
                esc(this.draft.preRequestScript || '') + '</textarea>' +
                this.note('The script runs in your browser just before the send, with lab.setVar(name, value), ' +
                    'lab.getVar(name) and lab.draft available. The scheduled monitor does not run scripts - ' +
                    'use variables and extractors for anything that has to work unattended.');
        }

        buildSocket() {
            const socket = this.draft.websocket || {};

            let html = this.note(this.draft.protocol === 'websocket'
                ? 'WebSocket sessions run in the browser. Connect, then send messages; the whole session is ' +
                  'recorded as one conversation.'
                : 'Server-sent events run in the browser. EventSource cannot carry custom headers, so any ' +
                  'token has to travel in the query string.');

            html += '<div class="al-form-row"><label>Subprotocols</label>' +
                '<input type="text" data-bind-socket="subprotocols" placeholder="graphql-ws, json" value="' +
                Util.attr((socket.subprotocols || []).join(', ')) + '"></div>';

            html += '<label class="al-label">Message to send</label>' +
                '<textarea rows="6" class="al-code-area" data-bind-socket="draftMessage" ' +
                'placeholder=\'{"type":"ping"}\'>' + esc(socket.draftMessage || '') + '</textarea>';

            html += '<div class="al-form-actions">' +
                '<button type="button" class="btn btn-primary btn-sm" data-action="socketConnect">Connect</button>' +
                '<button type="button" class="btn btn-default btn-sm" data-action="socketSend">Send message</button>' +
                '<button type="button" class="btn btn-default btn-sm" data-action="socketClose">Disconnect</button>' +
                '</div>';

            return html;
        }

        // -- generic field renderer -------------------------------------------

        buildField(field, values, bindAttribute) {
            const value = values[field.name];
            const bind = bindAttribute + '="' + esc(field.name) + '"';
            const badge = field.php ? '<span class="al-badge">server</span>' : '';

            let control;

            switch (field.type) {
                case 'bool':
                    control = '<input type="checkbox" ' + bind + (value ? ' checked' : '') + '>';

                    break;

                case 'number':
                    control = '<input type="number" ' + bind + ' value="' +
                        Util.attr(value === undefined || value === null ? '' : value) + '"' +
                        (field.placeholder ? ' placeholder="' + Util.attr(field.placeholder) + '"' : '') + '>';

                    break;

                case 'select':
                    control = '<select ' + bind + '>';

                    (field.options || []).forEach(option => {
                        control += '<option value="' + Util.attr(option.value) + '"' +
                            (String(value || '') === option.value ? ' selected' : '') + '>' +
                            esc(option.label) + '</option>';
                    });

                    control += '</select>';

                    break;

                case 'textarea':
                    control = '<textarea rows="' + (field.rows || 3) + '" class="al-code-area" ' + bind +
                        ' spellcheck="false"' +
                        (field.placeholder ? ' placeholder="' + Util.attr(field.placeholder) + '"' : '') + '>' +
                        esc(value === undefined || value === null ? '' : value) + '</textarea>';

                    break;

                case 'password':
                    control = '<input type="password" autocomplete="new-password" ' + bind + ' value="' +
                        Util.attr(value === undefined || value === null ? '' : value) + '">';

                    break;

                case 'list':
                    control = '<input type="text" ' + bind + ' value="' +
                        Util.attr(Array.isArray(value) ? value.join(', ') : (value || '')) + '"' +
                        (field.placeholder ? ' placeholder="' + Util.attr(field.placeholder) + '"' : '') + '>';

                    break;

                case 'file':
                    control = '<input type="file" data-role="setting-file" data-setting="' +
                        esc(field.name) + '">' +
                        (value ? '<span class="al-file-name">attached</span>' : '');

                    break;

                default:
                    control = '<input type="text" ' + bind + ' value="' +
                        Util.attr(value === undefined || value === null ? '' : value) + '"' +
                        (field.placeholder ? ' placeholder="' + Util.attr(field.placeholder) + '"' : '') + '>';
            }

            return '<div class="al-form-row">' +
                '<label>' + esc(field.label) + badge + '</label>' +
                control +
                (field.hint ? '<div class="al-hint">' + esc(field.hint) + '</div>' : '') +
                '</div>';
        }

        // -- events -----------------------------------------------------------

        handleInput(event) {
            this.applyBinding(event.target);
        }

        handleChange(event) {
            const target = event.target;

            if (target.getAttribute('data-role') === 'binary-file') {
                this.uploadBinary(target);

                return;
            }

            if (target.getAttribute('data-role') === 'part-file') {
                this.uploadPart(target);

                return;
            }

            if (target.getAttribute('data-role') === 'setting-file') {
                this.uploadSetting(target);

                return;
            }

            this.applyBinding(target, true);
        }

        applyBinding(target, isChange) {
            const path = target.getAttribute('data-bind');
            const authField = target.getAttribute('data-bind-auth');
            const settingField = target.getAttribute('data-bind-setting');
            const socketField = target.getAttribute('data-bind-socket');

            if (!path && !authField && !settingField && !socketField) {
                return;
            }

            let value = target.type === 'checkbox' ? target.checked : target.value;

            if (target.type === 'number') {
                value = value === '' ? null : Number(value);
            }

            if (path) {
                this.draft[path] = value;

                // These four change what the rest of the panel looks like:
                // CUSTOM adds a verb box, and the auth and body panels are
                // entirely different forms per type.
                if (isChange && ['method', 'authType', 'bodyType', 'engine'].includes(path)) {
                    this.render();
                }

                this.refreshTabs();
                this.onChange();

                return;
            }

            if (authField) {
                this.draft.auth = this.draft.auth || {};
                this.draft.auth[authField] = value;
            }

            if (settingField) {
                this.draft.settings = this.draft.settings || {};

                const field = this.findSettingField(settingField);

                this.draft.settings[settingField] = field && field.type === 'list'
                    ? String(value).split(/[\s,;]+/).filter(item => item !== '')
                    : value;
            }

            if (socketField) {
                this.draft.websocket = this.draft.websocket || {};

                this.draft.websocket[socketField] = socketField === 'subprotocols'
                    ? String(value).split(/[\s,]+/).filter(item => item !== '')
                    : value;
            }

            this.onChange();
        }

        findSettingField(name) {
            for (const group of SETTING_GROUPS) {
                for (const field of group.fields) {
                    if (field.name === name) {
                        return field;
                    }
                }
            }

            return null;
        }

        handleClick(event) {
            const tabButton = event.target.closest('.al-tab');

            if (tabButton && this.container.contains(tabButton)) {
                this.tab = tabButton.getAttribute('data-tab');

                this.refreshTabs();
                this.renderTab();

                return;
            }

            const actionButton = event.target.closest('[data-action]');

            if (!actionButton || !this.container.contains(actionButton)) {
                return;
            }

            const action = actionButton.getAttribute('data-action');

            if (action === 'send') {
                this.onSend();

                return;
            }

            if (action === 'formatBody') {
                this.formatBody();

                return;
            }

            this.onAction(action);
        }

        handleKeydown(event) {
            // Ctrl/Cmd+Enter sends from anywhere in the builder, which is the
            // shortcut people already have in their fingers.
            if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
                event.preventDefault();

                this.onSend();

                return;
            }

            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
                event.preventDefault();

                this.onAction('save');
            }
        }

        formatBody() {
            const area = this.container.querySelector('[data-bind="body"]');

            if (!area) {
                return;
            }

            if (this.draft.bodyType === 'json') {
                try {
                    const formatted = JSON.stringify(JSON.parse(area.value), null, 2);

                    area.value = formatted;
                    this.draft.body = formatted;
                    this.onChange();
                }
                catch (error) {
                    this.onAction('bodyNotJson');
                }

                return;
            }

            const compact = area.value.replace(/>\s*</g, '><').trim();
            let indent = 0;
            const lines = [];

            compact.split(/(?=<)/).forEach(piece => {
                if (!piece.trim()) {
                    return;
                }

                if (/^<\//.test(piece)) {
                    indent = Math.max(0, indent - 1);
                }

                lines.push('  '.repeat(indent) + piece.trim());

                if (!/^<\//.test(piece) && !/\/>$/.test(piece) && !/^<[?!]/.test(piece) &&
                    !/^<[^>]+>[^<]+<\/[^>]+>$/.test(piece)) {
                    indent++;
                }
            });

            area.value = lines.join('\n');
            this.draft.body = area.value;
            this.onChange();
        }

        uploadBinary(input) {
            const file = input.files && input.files[0];

            if (!file) {
                return;
            }

            this.uploadFile(file).then(attachment => {
                if (!attachment) {
                    return;
                }

                this.draft.bodyAttachmentId = attachment.id;
                this.draft.bodyFileName = attachment.name;

                this.onChange();
                this.renderTab();
            });
        }

        uploadPart(input) {
            const file = input.files && input.files[0];
            const index = parseInt(input.getAttribute('data-index'), 10);

            if (!file || isNaN(index)) {
                return;
            }

            this.uploadFile(file).then(attachment => {
                if (!attachment) {
                    return;
                }

                const row = (this.draft.formFields || [])[index];

                if (!row) {
                    return;
                }

                row.attachmentId = attachment.id;
                row.fileName = attachment.name;
                row.contentType = attachment.type;

                this.onChange();
                this.renderTab();
            });
        }

        uploadSetting(input) {
            const file = input.files && input.files[0];
            const name = input.getAttribute('data-setting');

            if (!file || !name) {
                return;
            }

            this.uploadFile(file).then(attachment => {
                if (!attachment) {
                    return;
                }

                this.draft.settings = this.draft.settings || {};
                this.draft.settings[name] = attachment.id;

                this.onChange();
                this.renderTab();
            });
        }
    }

    Builder.AUTH_TYPE_LIST = AUTH_TYPE_LIST;
    Builder.BODY_TYPE_LIST = BODY_TYPE_LIST;
    Builder.SETTING_GROUPS = SETTING_GROUPS;

    return Builder;
});
