/**
 * The browser send engine.
 *
 * It does not build the request - the server does that, through
 * ApiLab/action/prepare, and hands back the finished method, URL, headers and
 * body. So the two engines send byte-identical requests, and switching between
 * them isolates the transport instead of comparing two different clients.
 *
 * What the browser adds is what only a browser has: the page's session cookies,
 * a real WebSocket, EventSource, and the browser's own TLS stack. What it takes
 * away is honestly reported: CORS, and the headers fetch refuses to set.
 */
define('api-lab:lib/http', ['api-lab:lib/util'], function (Util) {

    /**
     * Headers fetch() silently drops or refuses. Naming them explicitly lets the
     * viewer say "this was not sent" rather than leaving the user to wonder why
     * the server behaved differently than on the PHP engine.
     */
    const FORBIDDEN_HEADERS = [
        'accept-charset', 'accept-encoding', 'access-control-request-headers',
        'access-control-request-method', 'connection', 'content-length',
        'cookie', 'cookie2', 'date', 'dnt', 'expect', 'host', 'keep-alive',
        'origin', 'referer', 'te', 'trailer', 'transfer-encoding', 'upgrade',
        'via', 'user-agent',
    ];

    function isForbidden(name) {
        const lower = String(name).toLowerCase();

        return FORBIDDEN_HEADERS.includes(lower) ||
            lower.startsWith('proxy-') ||
            lower.startsWith('sec-');
    }

    function buildBody(prepared, notes) {
        const meta = prepared.meta || {};
        const browserBody = meta.browserBody;
        const method = String(prepared.request.method || 'GET').toUpperCase();

        if (method === 'GET' || method === 'HEAD') {
            if (browserBody) {
                notes.push('The browser cannot attach a body to a ' + method + ' request; it was omitted.');
            }

            return undefined;
        }

        if (!browserBody) {
            return undefined;
        }

        if (browserBody.kind === 'text') {
            return browserBody.value;
        }

        if (browserBody.kind === 'form') {
            const params = new URLSearchParams();

            (browserBody.parts || []).forEach(part => params.append(part.name, part.value));

            return params.toString();
        }

        if (browserBody.kind === 'multipart') {
            const form = new FormData();

            (browserBody.parts || []).forEach(part => {
                if (part.kind === 'file') {
                    if (!part.dataBase64) {
                        notes.push('The file part "' + part.name + '" was too large to send from the browser.');

                        return;
                    }

                    form.append(
                        part.name,
                        Util.base64ToBlob(part.dataBase64, part.contentType),
                        part.fileName || 'file'
                    );

                    return;
                }

                form.append(part.name, part.value);
            });

            return form;
        }

        if (browserBody.kind === 'binary') {
            if (!browserBody.dataBase64) {
                notes.push('The binary body was too large to send from the browser.');

                return undefined;
            }

            return Util.base64ToBlob(browserBody.dataBase64, browserBody.contentType);
        }

        return undefined;
    }

    function buildHeaders(headerRows, body, notes) {
        const headers = new Headers();

        (headerRows || []).forEach(row => {
            const key = String(row.key || '').trim();

            if (!key || row.enabled === false) {
                return;
            }

            if (isForbidden(key)) {
                notes.push('The browser does not allow setting "' + key + '"; it was not sent.');

                return;
            }

            // A multipart body needs the boundary the browser generates.
            if (body instanceof FormData && key.toLowerCase() === 'content-type') {
                notes.push('Content-Type was left to the browser so that the multipart boundary matches the body.');

                return;
            }

            try {
                headers.set(key, String(row.value === undefined ? '' : row.value));
            }
            catch (error) {
                notes.push('The header "' + key + '" was rejected by the browser.');
            }
        });

        return headers;
    }

    /**
     * Reads the body once, then decides whether it is text. Binary payloads come
     * back base64-encoded so that the viewer can offer a download without a
     * second request.
     */
    async function readBody(response, contentType, maxSize) {
        const buffer = await response.arrayBuffer();
        const size = buffer.byteLength;

        const limited = maxSize > 0 && size > maxSize
            ? buffer.slice(0, maxSize)
            : buffer;

        const type = String(contentType || '').toLowerCase();

        const looksTextual = !type ||
            type.startsWith('text/') ||
            /json|xml|javascript|yaml|urlencoded|graphql|csv|html/.test(type);

        if (looksTextual) {
            try {
                const text = new TextDecoder('utf-8', {fatal: false}).decode(limited);

                return {
                    body: text,
                    bodyEncoding: 'text',
                    size: size,
                    truncated: limited.byteLength < size,
                };
            }
            catch (error) {
                // Falls through to base64.
            }
        }

        const bytes = new Uint8Array(limited);
        let binary = '';

        // Chunked to stay under the argument limit of String.fromCharCode.
        for (let i = 0; i < bytes.length; i += 8192) {
            binary += String.fromCharCode.apply(null, bytes.subarray(i, i + 8192));
        }

        return {
            body: btoa(binary),
            bodyEncoding: 'base64',
            size: size,
            truncated: limited.byteLength < size,
        };
    }

    function collectHeaders(response) {
        const result = [];

        try {
            response.headers.forEach((value, key) => {
                result.push({key: key, value: value});
            });
        }
        catch (error) {
            // Some browsers throw on an opaque response; an empty list is correct there.
        }

        return result;
    }

    /**
     * Uses the Resource Timing entry when the target allows it, so the browser
     * engine can show the same phase breakdown the PHP engine gets from cURL.
     */
    function readResourceTiming(url, startedAt) {
        if (!window.performance || !performance.getEntriesByType) {
            return {};
        }

        try {
            const entries = performance.getEntriesByType('resource')
                .filter(entry => entry.name === url && entry.startTime >= startedAt - 5);

            if (!entries.length) {
                return {};
            }

            const entry = entries[entries.length - 1];

            const round = value => Math.round((value || 0) * 100) / 100;

            return {
                dns: round(entry.domainLookupEnd - entry.domainLookupStart),
                tcp: round(entry.connectEnd - entry.connectStart),
                tls: entry.secureConnectionStart
                    ? round(entry.connectEnd - entry.secureConnectionStart)
                    : 0,
                request: round(entry.responseStart - entry.requestStart),
                ttfb: round(entry.responseStart - entry.requestStart),
                download: round(entry.responseEnd - entry.responseStart),
                total: round(entry.duration),
            };
        }
        catch (error) {
            return {};
        }
    }

    return {
        /**
         * @param prepared the ApiLab/action/prepare result
         * @returns {Promise<{response: object, sentRequest: object, notes: string[]}>}
         */
        async send(prepared) {
            const request = prepared.request || {};
            const settings = request.settings || {};
            const notes = (prepared.meta && prepared.meta.notes ? prepared.meta.notes.slice() : []);

            const method = String(request.method || 'GET').toUpperCase();
            const url = String(request.url || '');

            const body = buildBody(prepared, notes);
            const headers = buildHeaders(request.headers, body, notes);

            const controller = new AbortController();
            const timeoutMs = Math.max(1, Number(settings.timeout) || 30) * 1000;
            const timer = setTimeout(() => controller.abort(), timeoutMs);

            const options = {
                method: method,
                headers: headers,
                signal: controller.signal,
                cache: 'no-store',
                redirect: settings.followRedirects === false ? 'manual' : 'follow',
                credentials: settings.browserCredentials || 'same-origin',
                mode: settings.browserMode || 'cors',
            };

            if (body !== undefined) {
                options.body = body;
            }

            if (settings.verifySsl === false) {
                notes.push('Certificate verification cannot be disabled from a browser; use the PHP engine for that.');
            }

            if (settings.proxyUrl) {
                notes.push('A proxy cannot be set from a browser; the PHP engine honours it.');
            }

            const sentRequest = {
                method: method,
                url: url,
                headers: (request.headers || []).filter(row => row.key && !isForbidden(row.key)),
                body: typeof body === 'string' ? body : (request.body || null),
            };

            const startedAt = performance.now();

            try {
                const response = await fetch(url, options);

                const durationMs = performance.now() - startedAt;

                clearTimeout(timer);

                const headerList = collectHeaders(response);
                const contentType = Util.findHeader(headerList, 'content-type') || '';

                const maxSize = Math.max(0, Number(settings.maxResponseSize) || 0);
                const bodyResult = await readBody(response, contentType, maxSize);

                if (response.type === 'opaqueredirect') {
                    notes.push('The redirect was not followed because "follow redirects" is off; ' +
                        'the browser hides the target. The PHP engine shows the full chain.');
                }

                if (!headerList.length && response.status) {
                    notes.push('No response headers are visible. The server did not send ' +
                        'Access-Control-Expose-Headers, so the browser hides all but the safelisted ones.');
                }

                return {
                    notes: notes,
                    sentRequest: sentRequest,
                    response: {
                        ok: response.ok,
                        statusCode: response.status,
                        statusText: response.statusText,
                        headers: headerList,
                        body: bodyResult.body,
                        bodyEncoding: bodyResult.bodyEncoding,
                        truncated: bodyResult.truncated,
                        size: bodyResult.size,
                        contentType: contentType,
                        durationMs: Math.round(durationMs),
                        timings: Object.assign(
                            {total: Math.round(durationMs)},
                            readResourceTiming(url, startedAt)
                        ),
                        redirects: response.redirected ? [{to: response.url, statusCode: 0}] : [],
                        cookies: [],
                        effectiveUrl: response.url || url,
                        error: null,
                    },
                };
            }
            catch (error) {
                clearTimeout(timer);

                const aborted = error && error.name === 'AbortError';

                const message = aborted
                    ? 'Timed out after ' + (timeoutMs / 1000) + ' s.'
                    : (error && error.message ? error.message : 'Network error.');

                if (!aborted) {
                    notes.push('A browser network error is usually CORS. The server may have answered ' +
                        'normally while refusing the browser sight of it - try the PHP engine.');
                }

                return {
                    notes: notes,
                    sentRequest: sentRequest,
                    response: {
                        ok: false,
                        statusCode: 0,
                        statusText: '',
                        headers: [],
                        body: '',
                        bodyEncoding: 'text',
                        truncated: false,
                        size: 0,
                        contentType: '',
                        durationMs: Math.round(performance.now() - startedAt),
                        timings: {},
                        redirects: [],
                        cookies: [],
                        effectiveUrl: url,
                        error: message,
                    },
                };
            }
        },

        /**
         * A WebSocket session. The caller gets the raw events; the console panel
         * turns them into a message list that can be saved as a conversation.
         */
        openWebSocket(url, protocols, handlers) {
            let socket;

            try {
                socket = protocols && protocols.length
                    ? new WebSocket(url, protocols)
                    : new WebSocket(url);
            }
            catch (error) {
                handlers.onError(error.message || 'The WebSocket URL is not valid.');

                return null;
            }

            socket.onopen = () => handlers.onOpen();
            socket.onclose = event => handlers.onClose(event.code, event.reason);
            socket.onerror = () => handlers.onError('The WebSocket connection failed.');

            socket.onmessage = event => {
                if (typeof event.data === 'string') {
                    handlers.onMessage(event.data, 'text');

                    return;
                }

                const reader = new FileReader();

                reader.onload = () => handlers.onMessage(String(reader.result), 'binary');
                reader.readAsText(event.data);
            };

            return socket;
        },

        /**
         * Server-sent events. EventSource cannot carry custom headers, which is
         * a limitation of the API rather than of this tool - so auth has to ride
         * in the query string here.
         */
        openEventSource(url, handlers, withCredentials) {
            let source;

            try {
                source = new EventSource(url, {withCredentials: !!withCredentials});
            }
            catch (error) {
                handlers.onError(error.message || 'The SSE URL is not valid.');

                return null;
            }

            source.onopen = () => handlers.onOpen();
            source.onerror = () => handlers.onError('The event stream closed or could not be opened.');
            source.onmessage = event => handlers.onMessage(event.data, event.lastEventId, 'message');

            return source;
        },
    };
});
