/**
 * The left rail: collections and their requests, or the conversation history,
 * plus the environment selector that everything else resolves against.
 *
 * The environment picker sits here rather than in the builder on purpose - it
 * applies to the whole workspace, and putting it next to the request would
 * suggest it is a property of the request.
 */
define('api-lab:lib/sidebar', ['api-lab:lib/util'], function (Util) {

    const esc = value => Util.esc(value);

    class Sidebar {

        constructor(options) {
            this.container = options.container;
            this.handlers = options.handlers || {};

            this.data = {collections: [], requests: [], environments: [], conversations: []};
            this.mode = 'collections';
            this.filter = '';
            this.collapsed = {};
            this.activeRequestId = null;
            this.activeConversationId = null;
            this.environmentId = null;

            this.handleClick = this.handleClick.bind(this);
            this.handleInput = this.handleInput.bind(this);
            this.handleChange = this.handleChange.bind(this);

            this.container.addEventListener('click', this.handleClick);
            this.container.addEventListener('input', this.handleInput);
            this.container.addEventListener('change', this.handleChange);
        }

        setData(data) {
            this.data = Object.assign(this.data, data || {});

            this.render();
        }

        setActive(requestId, conversationId) {
            this.activeRequestId = requestId || null;
            this.activeConversationId = conversationId || null;

            this.render();
        }

        setEnvironment(environmentId) {
            this.environmentId = environmentId || null;

            this.render();
        }

        render() {
            this.container.innerHTML =
                this.buildHeader() +
                '<div class="al-side-scroll">' +
                (this.mode === 'collections' ? this.buildTree() : this.buildHistory()) +
                '</div>';
        }

        buildHeader() {
            let html = '<div class="al-side-head">';

            html += '<select class="al-env-select" data-role="environment" title="Environment">';
            html += '<option value="">No environment</option>';

            (this.data.environments || []).forEach(environment => {
                html += '<option value="' + Util.attr(environment.id) + '"' +
                    (this.environmentId === environment.id ? ' selected' : '') + '>' +
                    esc(environment.name) + (environment.isDefault ? ' ·' : '') + '</option>';
            });

            html += '</select>';

            html += '<button type="button" class="al-icon-button" data-action="editEnvironment" ' +
                'title="Edit environments">⚙</button>';

            html += '</div>';

            html += '<div class="al-side-actions">' +
                '<button type="button" class="btn btn-default btn-xs" data-action="newRequest">+ Request</button>' +
                '<button type="button" class="btn btn-default btn-xs" data-action="newCollection">+ Collection</button>' +
                '<button type="button" class="btn btn-default btn-xs" data-action="import">Import</button>' +
                '<button type="button" class="btn btn-default btn-xs" data-action="settings" ' +
                'title="Safety policy and server capabilities">⚙</button>' +
                '</div>';

            html += '<div class="al-side-switch">' +
                '<button type="button" class="al-chip' +
                (this.mode === 'collections' ? ' al-chip-active' : '') +
                '" data-mode="collections">Collections</button>' +
                '<button type="button" class="al-chip' +
                (this.mode === 'history' ? ' al-chip-active' : '') +
                '" data-mode="history">History</button>' +
                '</div>';

            html += '<input type="search" class="al-side-search" data-role="filter" ' +
                'placeholder="Filter" value="' + Util.attr(this.filter) + '">';

            return html;
        }

        buildTree() {
            const filter = this.filter.trim().toLowerCase();

            const matches = request => {
                if (!filter) {
                    return true;
                }

                return (request.name || '').toLowerCase().includes(filter) ||
                    (request.url || '').toLowerCase().includes(filter) ||
                    (request.method || '').toLowerCase().includes(filter) ||
                    (request.tags || []).join(' ').toLowerCase().includes(filter);
            };

            const groups = [];

            (this.data.collections || []).forEach(collection => {
                groups.push({
                    id: collection.id,
                    name: collection.name,
                    baseUrl: collection.baseUrl,
                    requests: (this.data.requests || [])
                        .filter(request => request.collectionId === collection.id && matches(request)),
                });
            });

            const loose = (this.data.requests || [])
                .filter(request => !request.collectionId && matches(request));

            if (loose.length) {
                groups.push({id: null, name: 'Not in a collection', requests: loose});
            }

            if (!groups.length) {
                return '<div class="al-side-empty">Nothing here yet. Create a request, or import a curl ' +
                    'command, an OpenAPI document, a Postman collection or a HAR file.</div>';
            }

            let html = '';

            groups.forEach(group => {
                const key = group.id || '_none';

                // A filter is a request to see matches, so collapse is ignored
                // while one is active.
                const isCollapsed = !filter && this.collapsed[key];

                html += '<div class="al-group">';

                html += '<div class="al-group-head" data-collection="' + Util.attr(group.id || '') + '">' +
                    '<button type="button" class="al-toggle" data-action="toggleGroup" ' +
                    'data-key="' + Util.attr(key) + '">' + (isCollapsed ? '▸' : '▾') + '</button>' +
                    '<span class="al-group-name">' + esc(group.name) + '</span>' +
                    '<span class="al-group-count">' + group.requests.length + '</span>';

                if (group.id) {
                    html += '<span class="al-group-menu">' +
                        '<button type="button" class="al-icon-button" data-action="newInCollection" ' +
                        'data-id="' + Util.attr(group.id) + '" title="New request here">+</button>' +
                        '<button type="button" class="al-icon-button" data-action="runCollection" ' +
                        'data-id="' + Util.attr(group.id) + '" title="Run every request">▶</button>' +
                        '<button type="button" class="al-icon-button" data-action="editCollection" ' +
                        'data-id="' + Util.attr(group.id) + '" title="Open the collection record">⚙</button>' +
                        '<button type="button" class="al-icon-button" data-action="exportCollection" ' +
                        'data-id="' + Util.attr(group.id) + '" title="Export">⭳</button>' +
                        '</span>';
                }

                html += '</div>';

                if (!isCollapsed) {
                    html += '<div class="al-group-body">';

                    group.requests.forEach(request => {
                        html += this.buildRequestRow(request);
                    });

                    if (!group.requests.length) {
                        html += '<div class="al-side-empty al-side-empty-small">No requests.</div>';
                    }

                    html += '</div>';
                }

                html += '</div>';
            });

            return html;
        }

        buildRequestRow(request) {
            const method = request.method === 'CUSTOM'
                ? (request.customMethod || 'CUSTOM')
                : request.method;

            let html = '<div class="al-request' +
                (this.activeRequestId === request.id ? ' al-request-active' : '') +
                '" data-action="openRequest" data-id="' + Util.attr(request.id) + '">';

            html += '<span class="al-method-tag" style="color:' + Util.methodColor(method) + '">' +
                esc(String(method).slice(0, 7)) + '</span>';

            html += '<span class="al-request-name">' + esc(request.name) + '</span>';

            if (request.isMonitored) {
                html += '<span class="al-dot" style="background:' +
                    (request.monitorStatus === 'failed' ? '#d1685e' :
                        (request.monitorStatus === 'ok' ? '#57a773' : '#8b96a3')) +
                    '" title="Monitored"></span>';
            }

            if (request.lastStatusCode) {
                html += '<span class="al-request-status" style="color:' +
                    Util.statusColor(request.lastStatusCode) + '">' + esc(request.lastStatusCode) + '</span>';
            }

            html += '<button type="button" class="al-icon-button al-request-delete" ' +
                'data-action="deleteRequest" data-id="' + Util.attr(request.id) + '" title="Delete">×</button>';

            return html + '</div>';
        }

        buildHistory() {
            const filter = this.filter.trim().toLowerCase();

            const list = (this.data.conversations || []).filter(conversation => {
                if (!filter) {
                    return true;
                }

                return (conversation.name || '').toLowerCase().includes(filter);
            });

            if (!list.length) {
                return '<div class="al-side-empty">No conversations yet. Every send appends to one, ' +
                    'so history builds itself.</div>';
            }

            let html = '';

            list.forEach(conversation => {
                html += '<div class="al-conversation' +
                    (this.activeConversationId === conversation.id ? ' al-conversation-active' : '') +
                    '" data-action="openConversation" data-id="' + Util.attr(conversation.id) + '">';

                html += '<div class="al-conversation-top">' +
                    (conversation.isPinned ? '<span class="al-pin">★</span>' : '') +
                    '<span class="al-conversation-name">' + esc(conversation.name) + '</span>' +
                    '<button type="button" class="al-icon-button" data-action="deleteConversation" ' +
                    'data-id="' + Util.attr(conversation.id) + '" title="Delete">×</button>' +
                    '</div>';

                html += '<div class="al-conversation-meta">' +
                    '<span style="color:' + Util.statusColor(conversation.lastStatusCode) + '">' +
                    esc(conversation.lastStatusCode || '—') + '</span>' +
                    '<span>' + conversation.exchangeCount + ' exchange' +
                    (conversation.exchangeCount === 1 ? '' : 's') + '</span>' +
                    '<span>' + esc(Util.formatDateTime(conversation.lastExecutedAt)) + '</span>' +
                    '</div>';

                html += '</div>';
            });

            return html;
        }

        handleClick(event) {
            const modeButton = event.target.closest('[data-mode]');

            if (modeButton && this.container.contains(modeButton)) {
                this.mode = modeButton.getAttribute('data-mode');

                this.render();

                return;
            }

            const actionElement = event.target.closest('[data-action]');

            if (!actionElement || !this.container.contains(actionElement)) {
                return;
            }

            const action = actionElement.getAttribute('data-action');
            const id = actionElement.getAttribute('data-id') || null;

            if (action === 'toggleGroup') {
                const key = actionElement.getAttribute('data-key');

                this.collapsed[key] = !this.collapsed[key];

                this.render();

                return;
            }

            // Delete buttons sit inside the row, so their click must not also
            // open the row.
            event.stopPropagation();

            const handler = this.handlers[action];

            if (handler) {
                handler(id);
            }
        }

        handleInput(event) {
            if (event.target.getAttribute('data-role') === 'filter') {
                this.filter = event.target.value;

                const scroll = this.container.querySelector('.al-side-scroll');

                if (scroll) {
                    scroll.innerHTML = this.mode === 'collections' ? this.buildTree() : this.buildHistory();
                }
            }
        }

        handleChange(event) {
            if (event.target.getAttribute('data-role') === 'environment') {
                this.environmentId = event.target.value || null;

                if (this.handlers.environmentChange) {
                    this.handlers.environmentChange(this.environmentId);
                }
            }
        }
    }

    return Sidebar;
});
