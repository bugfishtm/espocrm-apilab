/**
 * The conversation thread.
 *
 * Every send appends an exchange, so a request's history reads as an ordered
 * transcript: what was sent, what came back, how long it took, whether the
 * assertions held. Being able to click two entries in the same thread and
 * compare them is most of what "why did this stop working" needs.
 *
 * Exchanges can be deleted one at a time, and the whole conversation at once -
 * which also disposes of the request bodies and tokens it contains.
 */
define('api-lab:lib/conversation-view', ['api-lab:lib/util'], function (Util) {

    const esc = value => Util.esc(value);

    class ConversationView {

        constructor(options) {
            this.container = options.container;
            this.handlers = options.handlers || {};

            this.conversation = null;
            this.exchanges = [];
            this.activeExchangeId = null;

            this.handleClick = this.handleClick.bind(this);

            this.container.addEventListener('click', this.handleClick);
        }

        setConversation(conversation, exchanges) {
            this.conversation = conversation || null;
            this.exchanges = exchanges || [];

            this.render();
        }

        setActive(exchangeId) {
            this.activeExchangeId = exchangeId || null;

            this.render();
        }

        /** Adds a just-finished run without a round trip to the server. */
        append(exchange) {
            this.exchanges.push(exchange);
            this.activeExchangeId = exchange.id;

            this.render();
        }

        render() {
            if (!this.conversation && !this.exchanges.length) {
                this.container.innerHTML =
                    '<div class="al-thread-head"><span class="al-thread-title">Conversation</span></div>' +
                    '<div class="al-side-empty">Nothing sent yet. The first send starts a conversation, ' +
                    'and every send after it appends here.</div>';

                return;
            }

            let html = '<div class="al-thread-head">';

            html += '<span class="al-thread-title">' +
                esc(this.conversation ? this.conversation.name : 'Conversation') + '</span>';

            html += '<span class="al-thread-actions">' +
                '<button type="button" class="al-icon-button" data-action="newConversation" ' +
                'title="Start a new conversation">＋</button>' +
                '<button type="button" class="al-icon-button" data-action="renameConversation" ' +
                'title="Rename">✎</button>' +
                '<button type="button" class="al-icon-button" data-action="exportConversation" ' +
                'title="Export as JSON">⭳</button>' +
                '<button type="button" class="al-icon-button" data-action="deleteConversation" ' +
                'title="Delete the whole conversation">×</button>' +
                '</span></div>';

            html += '<div class="al-thread-list">';

            if (!this.exchanges.length) {
                html += '<div class="al-side-empty al-side-empty-small">No exchanges yet.</div>';
            }

            this.exchanges.forEach(exchange => {
                html += this.buildExchange(exchange);
            });

            html += '</div>';

            this.container.innerHTML = html;

            const list = this.container.querySelector('.al-thread-list');

            if (list) {
                list.scrollTop = list.scrollHeight;
            }
        }

        buildExchange(exchange) {
            const failed = exchange.assertionsFailed > 0;

            let html = '<div class="al-exchange' +
                (this.activeExchangeId === exchange.id ? ' al-exchange-active' : '') +
                '" data-action="openExchange" data-id="' + Util.attr(exchange.id) + '">';

            html += '<div class="al-exchange-top">' +
                '<span class="al-exchange-seq">#' + esc(exchange.sequence) + '</span>' +
                '<span class="al-method-tag" style="color:' + Util.methodColor(exchange.method) + '">' +
                esc(exchange.method) + '</span>' +
                '<span class="al-pill al-pill-small" style="background:' +
                Util.statusColor(exchange.statusCode) + '">' +
                esc(exchange.statusCode || '—') + '</span>';

            if (exchange.engine === 'javascript') {
                html += '<span class="al-badge">browser</span>';
            }

            if (exchange.isMonitorRun) {
                html += '<span class="al-badge">monitor</span>';
            }

            html += '<button type="button" class="al-icon-button al-exchange-delete" ' +
                'data-action="deleteExchange" data-id="' + Util.attr(exchange.id) + '" ' +
                'title="Delete this exchange">×</button>';

            html += '</div>';

            html += '<div class="al-exchange-url">' + esc(Util.shortUrl(exchange.url, 70)) + '</div>';

            html += '<div class="al-exchange-meta">' +
                '<span>' + esc(Util.formatMs(exchange.durationMs)) + '</span>' +
                '<span>' + esc(Util.formatBytes(exchange.responseSize)) + '</span>' +
                '<span>' + esc(Util.formatDateTime(exchange.executedAt)) + '</span>';

            if (exchange.assertionsPassed || exchange.assertionsFailed) {
                html += '<span style="color:' + (failed ? '#d1685e' : '#57a773') + '">' +
                    esc(exchange.assertionsPassed) + '/' +
                    esc(exchange.assertionsPassed + exchange.assertionsFailed) + ' tests</span>';
            }

            html += '</div>';

            if (exchange.errorMessage) {
                html += '<div class="al-exchange-error">' + esc(exchange.errorMessage) + '</div>';
            }

            return html + '</div>';
        }

        handleClick(event) {
            const actionElement = event.target.closest('[data-action]');

            if (!actionElement || !this.container.contains(actionElement)) {
                return;
            }

            const action = actionElement.getAttribute('data-action');
            const id = actionElement.getAttribute('data-id') || null;

            // The delete button lives inside the clickable row.
            event.stopPropagation();

            const handler = this.handlers[action];

            if (handler) {
                handler(id);
            }
        }
    }

    return ConversationView;
});
