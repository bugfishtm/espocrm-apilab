/**
 * Small helpers shared by every part of the workbench.
 *
 * The workbench renders its own markup rather than going through Handlebars for
 * each panel: the panels re-render constantly while typing, and a hand-rolled
 * string builder with one escaping funnel is both faster and easier to keep
 * safe than a dozen partial templates. esc() is that funnel - anything that
 * came from a response, a header or a user field goes through it.
 */
define('api-lab:lib/util', [], function () {

    const ESCAPE_MAP = {
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;',
    };

    const METHOD_LIST = [
        'GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS', 'TRACE',
        'PURGE', 'LINK', 'UNLINK', 'COPY', 'MOVE', 'LOCK', 'UNLOCK', 'MKCOL',
        'PROPFIND', 'PROPPATCH', 'REPORT', 'SEARCH', 'CUSTOM',
    ];

    const METHOD_COLOR = {
        GET: '#57a773',
        POST: '#4e9ad1',
        PUT: '#e8a33d',
        PATCH: '#c98d5c',
        DELETE: '#d1685e',
        HEAD: '#8b96a3',
        OPTIONS: '#8e79c4',
    };

    return {
        METHOD_LIST: METHOD_LIST,

        esc(value) {
            return String(value === null || value === undefined ? '' : value)
                .replace(/[&<>"']/g, character => ESCAPE_MAP[character]);
        },

        /** For values placed inside an HTML attribute that is itself quoted. */
        attr(value) {
            return this.esc(value);
        },

        uid() {
            return 'r' + Math.random().toString(36).slice(2, 10);
        },

        clone(value) {
            if (value === null || typeof value !== 'object') {
                return value;
            }

            return JSON.parse(JSON.stringify(value));
        },

        methodColor(method) {
            return METHOD_COLOR[String(method || '').toUpperCase()] || '#7d8fa3';
        },

        /** Green for 2xx, amber for 3xx, red for 4xx/5xx, grey for "nothing came back". */
        statusColor(code) {
            const value = parseInt(code, 10) || 0;

            if (value >= 200 && value < 300) {
                return '#57a773';
            }

            if (value >= 300 && value < 400) {
                return '#e8a33d';
            }

            if (value >= 400) {
                return '#d1685e';
            }

            return '#8b96a3';
        },

        formatBytes(bytes) {
            const value = Number(bytes) || 0;

            if (value < 1024) {
                return value + ' B';
            }

            if (value < 1048576) {
                return (value / 1024).toFixed(1) + ' KB';
            }

            return (value / 1048576).toFixed(2) + ' MB';
        },

        formatMs(milliseconds) {
            const value = Number(milliseconds) || 0;

            if (value < 1000) {
                return Math.round(value) + ' ms';
            }

            return (value / 1000).toFixed(2) + ' s';
        },

        formatDateTime(value) {
            if (!value) {
                return '';
            }

            // Espo stores UTC without a zone marker.
            const normalised = String(value).replace(' ', 'T');
            const date = new Date(/[Z+]/.test(normalised) ? normalised : normalised + 'Z');

            if (isNaN(date.getTime())) {
                return String(value);
            }

            return date.toLocaleString();
        },

        /**
         * Rows in the key/value editors always carry the same shape, so that a
         * row from an import, from a saved record and from the UI are
         * interchangeable.
         */
        normaliseRows(list) {
            if (!Array.isArray(list)) {
                return [];
            }

            // Unknown members are preserved, because assertion and extractor
            // rows travel through the same editor with their own fields.
            return list
                .filter(row => row && typeof row === 'object')
                .map(row => Object.assign({}, row, {
                    key: String(row.key === undefined ? '' : row.key),
                    value: String(row.value === undefined ? '' : row.value),
                    description: String(row.description === undefined ? '' : row.description),
                    enabled: row.enabled === undefined ? true : !!row.enabled,
                    secret: !!row.secret,
                    type: row.type === 'file' ? 'file' : 'text',
                    attachmentId: row.attachmentId || null,
                    fileName: row.fileName || '',
                    contentType: row.contentType || '',
                }));
        },

        /** Drops rows that carry nothing, so an empty trailing row is not saved. */
        compactRows(list) {
            return (list || []).filter(row => {
                return (row.key || '').trim() !== '' ||
                    (row.value || '').trim() !== '' ||
                    (row.name || '').trim() !== '' ||
                    (row.expression || '').trim() !== '' ||
                    (row.property || '').trim() !== '' ||
                    row.attachmentId;
            });
        },

        parseJson(text, fallback) {
            if (text === null || text === undefined || text === '') {
                return fallback;
            }

            if (typeof text === 'object') {
                return text;
            }

            try {
                const parsed = JSON.parse(text);

                return parsed === null ? fallback : parsed;
            }
            catch (error) {
                return fallback;
            }
        },

        /**
         * Case-insensitive header lookup over the {key, value} row shape used
         * everywhere in the lab.
         */
        findHeader(headers, name) {
            const lower = String(name).toLowerCase();

            for (const header of headers || []) {
                if (String(header.key || '').toLowerCase() === lower) {
                    return header.value;
                }
            }

            return null;
        },

        /** A short, readable host+path for lists and tabs. */
        shortUrl(url, maxLength) {
            const limit = maxLength || 60;
            const text = String(url || '');

            if (text.length <= limit) {
                return text;
            }

            return text.slice(0, limit - 1) + '…';
        },

        debounce(callback, delay) {
            let timer = null;

            return function (...args) {
                clearTimeout(timer);

                timer = setTimeout(() => callback.apply(this, args), delay);
            };
        },

        /**
         * Triggers a download of generated content. Used for response bodies
         * and collection exports.
         */
        download(fileName, content, mimeType) {
            const blob = content instanceof Blob
                ? content
                : new Blob([content], {type: mimeType || 'application/octet-stream'});

            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');

            link.href = url;
            link.download = fileName;

            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);

            setTimeout(() => URL.revokeObjectURL(url), 2000);
        },

        copyToClipboard(text) {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                return navigator.clipboard.writeText(text);
            }

            // Older browsers, and any page not served over https.
            return new Promise((resolve, reject) => {
                const area = document.createElement('textarea');

                area.value = text;
                area.style.position = 'fixed';
                area.style.opacity = '0';

                document.body.appendChild(area);
                area.select();

                try {
                    document.execCommand('copy');
                    resolve();
                }
                catch (error) {
                    reject(error);
                }
                finally {
                    document.body.removeChild(area);
                }
            });
        },

        base64ToBlob(base64, mimeType) {
            const binary = atob(base64 || '');
            const bytes = new Uint8Array(binary.length);

            for (let i = 0; i < binary.length; i++) {
                bytes[i] = binary.charCodeAt(i);
            }

            return new Blob([bytes], {type: mimeType || 'application/octet-stream'});
        },
    };
});
