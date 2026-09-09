/**
 * Turning a response body into something readable.
 *
 * Everything here is local: no highlighter library, no network, no eval. A
 * response body is untrusted input by definition - it is the whole point of the
 * tool that it comes from somewhere unfamiliar - so it is escaped first and
 * decorated afterwards, never the other way round.
 */
define('api-lab:lib/format', ['api-lab:lib/util'], function (Util) {

    const esc = value => Util.esc(value);

    /** Content types that are worth parsing rather than dumping. */
    function detectLanguage(contentType, body) {
        const type = String(contentType || '').toLowerCase();

        if (type.includes('json') || type.includes('+json')) {
            return 'json';
        }

        if (type.includes('html')) {
            return 'html';
        }

        if (type.includes('xml') || type.includes('+xml')) {
            return 'xml';
        }

        if (type.includes('javascript')) {
            return 'javascript';
        }

        if (type.includes('yaml')) {
            return 'yaml';
        }

        if (type.includes('csv')) {
            return 'csv';
        }

        if (type.startsWith('image/')) {
            return 'image';
        }

        if (type.startsWith('text/')) {
            return 'text';
        }

        // No usable content type: fall back to sniffing the first character.
        const trimmed = String(body || '').trim();

        if (trimmed.startsWith('{') || trimmed.startsWith('[')) {
            return 'json';
        }

        if (trimmed.startsWith('<?xml')) {
            return 'xml';
        }

        if (trimmed.startsWith('<')) {
            return 'html';
        }

        return 'text';
    }

    function prettyJson(text) {
        try {
            return JSON.stringify(JSON.parse(text), null, 2);
        }
        catch (error) {
            return null;
        }
    }

    /**
     * Highlighting runs over the *escaped* text, so the patterns must look for
     * &quot; rather than a quote character. Doing it the other way round - mark
     * up first, escape after - would either destroy the markup or leave the
     * response body able to inject its own.
     */
    const JSON_TOKEN_PATTERN = new RegExp(
        '(&quot;(?:\\\\(?:&quot;|[^\\n])|(?!&quot;)[^\\n])*&quot;(\\s*:)?)' +
        '|(\\b(?:true|false|null)\\b)' +
        '|(-?\\d+(?:\\.\\d+)?(?:[eE][+-]?\\d+)?)',
        'g'
    );

    function highlightJson(text) {
        return esc(text).replace(
            JSON_TOKEN_PATTERN,
            (match, stringToken, colon, literal, number) => {
                if (stringToken) {
                    return '<span class="' + (colon ? 'al-key' : 'al-string') + '">' +
                        stringToken + '</span>';
                }

                if (literal) {
                    return '<span class="' + (literal === 'null' ? 'al-null' : 'al-bool') + '">' +
                        literal + '</span>';
                }

                return '<span class="al-number">' + number + '</span>';
            }
        );
    }

    /**
     * Indents XML without a parser, so that a document the browser would refuse
     * to parse is still formatted rather than rejected.
     */
    function prettyXml(text) {
        const compact = String(text)
            .replace(/\r\n/g, '\n')
            .replace(/>\s*</g, '><')
            .trim();

        let indent = 0;
        const lines = [];

        compact.split(/(?=<)/).forEach(piece => {
            if (!piece) {
                return;
            }

            const isClosing = /^<\//.test(piece);
            const isSelfClosing = /\/>$/.test(piece) || /^<\?/.test(piece) || /^<!/.test(piece);
            const hasInlineText = /^<[^>]+>[^<]+<\/[^>]+>$/.test(piece);

            if (isClosing) {
                indent = Math.max(0, indent - 1);
            }

            lines.push('  '.repeat(indent) + piece.trim());

            if (!isClosing && !isSelfClosing && !hasInlineText) {
                indent++;
            }
        });

        return lines.join('\n');
    }

    function highlightXml(text) {
        return esc(text)
            .replace(/(&lt;\/?)([\w:.-]+)/g, '$1<span class="al-tag">$2</span>')
            .replace(/([\w:.-]+)=(&quot;.*?&quot;)/g,
                '<span class="al-key">$1</span>=<span class="al-string">$2</span>')
            .replace(/(&lt;!--[\s\S]*?--&gt;)/g, '<span class="al-comment">$1</span>');
    }

    /**
     * A collapsible tree for JSON. Large arrays and objects collapse by default
     * so that a 5000-element list does not push the interesting part off screen.
     */
    function jsonTree(value, path, depth) {
        path = path || '$';
        depth = depth || 0;

        if (value === null) {
            return '<span class="al-null">null</span>';
        }

        const type = typeof value;

        if (type === 'string') {
            return '<span class="al-string">"' + esc(value) + '"</span>';
        }

        if (type === 'number') {
            return '<span class="al-number">' + esc(String(value)) + '</span>';
        }

        if (type === 'boolean') {
            return '<span class="al-bool">' + (value ? 'true' : 'false') + '</span>';
        }

        const isArray = Array.isArray(value);
        const keys = isArray ? value.map((item, index) => index) : Object.keys(value);

        if (!keys.length) {
            return '<span class="al-punct">' + (isArray ? '[]' : '{}') + '</span>';
        }

        const collapsed = depth > 2 || keys.length > 60;
        const summary = isArray ? keys.length + ' items' : keys.length + ' keys';

        let html = '<span class="al-tree-node' + (collapsed ? ' al-collapsed' : '') + '">';

        html += '<button type="button" class="al-toggle" aria-label="toggle">' +
            (collapsed ? '▸' : '▾') + '</button>';

        html += '<span class="al-punct">' + (isArray ? '[' : '{') + '</span>';
        html += '<span class="al-summary">' + esc(summary) + '</span>';
        html += '<div class="al-tree-children">';

        keys.forEach(key => {
            const childPath = isArray
                ? path + '[' + key + ']'
                : path + '.' + key;

            html += '<div class="al-tree-row" data-path="' + Util.attr(childPath) + '">';

            if (!isArray) {
                html += '<span class="al-key">"' + esc(key) + '"</span>' +
                    '<span class="al-punct">: </span>';
            }
            else {
                html += '<span class="al-index">' + key + '</span>' +
                    '<span class="al-punct">: </span>';
            }

            html += jsonTree(value[key], childPath, depth + 1);
            html += '</div>';
        });

        html += '</div>';
        html += '<span class="al-punct">' + (isArray ? ']' : '}') + '</span>';
        html += '</span>';

        return html;
    }

    /**
     * The single entry point the response viewer uses: give it a body and a
     * content type, get back HTML that is safe to inject.
     */
    function render(body, contentType, mode) {
        const language = detectLanguage(contentType, body);

        if (mode === 'raw') {
            return '<pre class="al-code">' + esc(body) + '</pre>';
        }

        if (language === 'json') {
            const pretty = prettyJson(body);

            if (pretty === null) {
                return '<pre class="al-code">' + esc(body) + '</pre>' +
                    '<div class="al-note">The body is served as JSON but does not parse as JSON.</div>';
            }

            if (mode === 'tree') {
                try {
                    return '<div class="al-tree">' + jsonTree(JSON.parse(body)) + '</div>';
                }
                catch (error) {
                    return '<pre class="al-code">' + esc(pretty) + '</pre>';
                }
            }

            return '<pre class="al-code">' + highlightJson(pretty) + '</pre>';
        }

        if (language === 'xml' || language === 'html') {
            return '<pre class="al-code">' + highlightXml(prettyXml(body)) + '</pre>';
        }

        return '<pre class="al-code">' + esc(body) + '</pre>';
    }

    return {
        detectLanguage: detectLanguage,
        prettyJson: prettyJson,
        highlightJson: highlightJson,
        prettyXml: prettyXml,
        highlightXml: highlightXml,
        jsonTree: jsonTree,
        render: render,
    };
});
