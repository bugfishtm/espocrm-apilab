/**
 * The API Lab workbench.
 *
 * This view owns the state - the draft being edited, the selected environment,
 * the open conversation - and wires the four panels together. The panels
 * themselves are plain classes rather than Espo views: they re-render on every
 * keystroke, and going through the view lifecycle for that would be both slower
 * and harder to reason about.
 *
 * Sending always goes through the server's prepare step, whichever engine runs
 * it, so the two engines cannot drift apart.
 */
define('api-lab:views/workspace/index', [
    'view',
    'api-lab:lib/util',
    'api-lab:lib/sidebar',
    'api-lab:lib/builder',
    'api-lab:lib/response-view',
    'api-lab:lib/conversation-view',
    'api-lab:lib/http',
], function (View, Util, Sidebar, Builder, ResponseView, ConversationView, Http) {

    const DEFAULT_SETTINGS = {
        timeout: 30,
        connectTimeout: 10,
        followRedirects: true,
        maxRedirects: 5,
        verifySsl: true,
        verifyHost: true,
        acceptEncoding: 'gzip, deflate',
        httpVersion: 'auto',
        ipVersion: 'auto',
        sendCookies: true,
        retryCount: 0,
        retryDelayMs: 500,
        keepAlive: true,
        urlEncodeParams: true,
        redactStoredCredentials: true,
        verbose: false,
        browserCredentials: 'same-origin',
        browserMode: 'cors',
    };

    return class extends View {

        setup() {
            this.template = 'api-lab:workspace/index';

            this.lab = {
                collections: [],
                requests: [],
                environments: [],
                conversations: [],
                policy: {},
                system: {},
                isAdmin: false,
                canExecute: false,
            };

            this.draft = this.createDraft();
            this.dirty = false;
            this.environmentId = null;
            this.conversationId = null;
            this.exchanges = [];
            this.stream = null;

            this.wait(this.loadBootstrap());
        }

        data() {
            return {
                title: 'API Lab',
                subtitle: this.draft.name + (this.dirty ? ' •' : ''),
            };
        }

        loadBootstrap() {
            return Espo.Ajax.getRequest('ApiLab/action/bootstrap')
                .then(response => {
                    this.lab = Object.assign(this.lab, response || {});

                    const preselected = (this.lab.environments || [])
                        .find(environment => environment.isDefault);

                    this.environmentId = preselected ? preselected.id : null;
                })
                .catch(() => {
                    // A failure here is almost always an access problem; the
                    // panels still render so the message is visible.
                    Espo.Ui.error('API Lab could not load. Check that you have access to API Lab requests.');
                });
        }

        createDraft(source) {
            const draft = {
                id: null,
                name: 'Untitled request',
                description: '',
                apiCollectionId: null,
                protocol: 'http',
                method: 'GET',
                customMethod: '',
                url: '',
                engine: 'php',
                params: [],
                headers: [],
                bodyType: 'none',
                body: '',
                formFields: [],
                bodyAttachmentId: null,
                bodyFileName: '',
                graphqlQuery: '',
                graphqlVariables: '',
                graphqlOperationName: '',
                authType: 'inherit',
                auth: {},
                settings: Object.assign({}, DEFAULT_SETTINGS),
                assertions: [],
                extractors: [],
                variables: [],
                websocket: {subprotocols: [], messages: [], draftMessage: ''},
                preRequestScript: '',
                docs: '',
                tags: [],
            };

            return source ? Object.assign(draft, source) : draft;
        }

        afterRender() {
            const root = this.element ? this.element : this.$el.get(0);

            this.sidebar = new Sidebar({
                container: root.querySelector('[data-role="sidebar"]'),
                handlers: {
                    openRequest: id => this.openRequest(id),
                    deleteRequest: id => this.deleteRequest(id),
                    newRequest: () => this.newRequest(null),
                    newInCollection: id => this.newRequest(id),
                    newCollection: () => this.getRouter().navigate('#ApiLabCollection/create', {trigger: true}),
                    editCollection: id => this.getRouter().navigate('#ApiLabCollection/edit/' + id, {trigger: true}),
                    exportCollection: id => this.exportCollection(id),
                    runCollection: id => this.runCollection(id),
                    editEnvironment: () => this.openEnvironments(),
                    import: () => this.openImport(),
                    settings: () => this.openSettings(),
                    openConversation: id => this.openConversation(id),
                    deleteConversation: id => this.deleteConversation(id),
                    environmentChange: id => {
                        this.environmentId = id;
                    },
                },
            });

            this.builder = new Builder({
                container: root.querySelector('[data-role="builder"]'),
                draft: this.draft,
                onChange: () => this.markDirty(),
                onSend: () => this.send(),
                onAction: action => this.handleBuilderAction(action),
                uploadFile: file => this.uploadFile(file),
            });

            this.response = new ResponseView({
                container: root.querySelector('[data-role="response"]'),
                onAction: (action, result) => this.handleResponseAction(action, result),
            });

            this.thread = new ConversationView({
                container: root.querySelector('[data-role="thread"]'),
                handlers: {
                    openExchange: id => this.openExchange(id),
                    deleteExchange: id => this.deleteExchange(id),
                    deleteConversation: () => this.deleteConversation(this.conversationId),
                    newConversation: () => this.startNewConversation(),
                    renameConversation: () => this.renameConversation(),
                    exportConversation: () => this.exportConversation(),
                },
            });

            this.sidebar.setData(this.lab);
            this.sidebar.setEnvironment(this.environmentId);
            this.builder.render();
            this.response.clear();
            this.thread.render();

            this.setupSplitter(root);
            this.setupUrlPaste(root);

            if (this.options.requestId) {
                this.openRequest(this.options.requestId);
            }

            if (this.options.conversationId) {
                this.openConversation(this.options.conversationId);
            }
        }

        /** Drag the divider between the builder and the response. */
        setupSplitter(root) {
            const splitter = root.querySelector('[data-role="splitter"]');
            const pane = root.querySelector('.al-builder-pane');

            if (!splitter || !pane) {
                return;
            }

            let startY = 0;
            let startHeight = 0;

            const onMove = event => {
                const delta = event.clientY - startY;

                pane.style.maxHeight = 'none';
                pane.style.height = Math.max(120, startHeight + delta) + 'px';
            };

            const onUp = () => {
                document.removeEventListener('mousemove', onMove);
                document.removeEventListener('mouseup', onUp);
            };

            splitter.addEventListener('mousedown', event => {
                startY = event.clientY;
                startHeight = pane.offsetHeight;

                document.addEventListener('mousemove', onMove);
                document.addEventListener('mouseup', onUp);

                event.preventDefault();
            });
        }

        /**
         * Pasting a curl command into the URL bar parses it into the builder.
         * It is the single most-used way to get a real request into a lab.
         */
        setupUrlPaste(root) {
            root.addEventListener('paste', event => {
                const target = event.target;

                if (!target.classList || !target.classList.contains('al-url')) {
                    return;
                }

                const text = (event.clipboardData || window.clipboardData).getData('text') || '';

                if (!/^\s*curl\s/i.test(text)) {
                    return;
                }

                event.preventDefault();

                this.importCurl(text);
            });
        }

        markDirty() {
            this.dirty = true;

            const subtitle = this.$el.find('.al-title-sub');

            if (subtitle.length) {
                subtitle.text(this.draft.name + ' •');
            }
        }

        clearDirty() {
            this.dirty = false;

            const subtitle = this.$el.find('.al-title-sub');

            if (subtitle.length) {
                subtitle.text(this.draft.name);
            }
        }

        // -- request lifecycle -------------------------------------------------

        newRequest(collectionId) {
            this.draft = this.createDraft({apiCollectionId: collectionId || null});
            this.conversationId = null;
            this.exchanges = [];

            this.builder.setDraft(this.draft);
            this.response.clear();
            this.thread.setConversation(null, []);
            this.sidebar.setActive(null, null);
            this.clearDirty();
        }

        openRequest(id) {
            Espo.Ui.notify(' ... ');

            Espo.Ajax.getRequest('ApiLabRequest/' + id)
                .then(record => {
                    const storedSettings = Util.parseJson(record.settings, {}) || {};

                    this.draft = this.createDraft({
                        id: record.id,
                        name: record.name,
                        description: record.description || '',
                        apiCollectionId: record.apiCollectionId || null,
                        protocol: record.protocol || 'http',
                        method: record.method || 'GET',
                        customMethod: record.customMethod || '',
                        url: record.url || '',
                        engine: record.engine || 'php',
                        params: Util.parseJson(record.params, []),
                        headers: Util.parseJson(record.headers, []),
                        bodyType: record.bodyType || 'none',
                        body: record.body || '',
                        formFields: Util.parseJson(record.formFields, []),
                        bodyAttachmentId: storedSettings.bodyAttachmentId || null,
                        bodyFileName: storedSettings.bodyFileName || '',
                        graphqlQuery: record.graphqlQuery || '',
                        graphqlVariables: record.graphqlVariables || '',
                        graphqlOperationName: record.graphqlOperationName || '',
                        authType: record.authType || 'inherit',
                        auth: Util.parseJson(record.auth, {}),
                        settings: Object.assign({}, DEFAULT_SETTINGS, storedSettings),
                        assertions: Util.parseJson(record.assertions, []),
                        extractors: Util.parseJson(record.extractors, []),
                        variables: Util.parseJson(record.variables, []),
                        websocket: Util.parseJson(record.websocket, {subprotocols: [], messages: []}),
                        preRequestScript: record.preRequestScript || '',
                        docs: record.docs || '',
                        tags: record.tags || [],
                    });

                    this.conversationId = null;
                    this.exchanges = [];

                    this.builder.setDraft(this.draft);
                    this.response.clear();
                    this.sidebar.setActive(id, null);
                    this.clearDirty();

                    Espo.Ui.notify(false);

                    return this.loadConversationsFor(id);
                })
                .catch(() => {
                    Espo.Ui.error('The request could not be opened.');
                });
        }

        loadConversationsFor(requestId) {
            return Espo.Ajax
                .getRequest('ApiLab/action/conversations', {requestId: requestId, maxSize: 30})
                .then(response => {
                    const list = (response || {}).list || [];

                    if (!list.length) {
                        this.thread.setConversation(null, []);

                        return;
                    }

                    return this.openConversation(list[0].id);
                });
        }

        saveRequest() {
            const draft = this.draft;

            // The binary-body attachment rides inside settings rather than in a
            // column of its own; it is an internal reference, not a user field.
            draft.settings = draft.settings || {};

            if (draft.bodyAttachmentId) {
                draft.settings.bodyAttachmentId = draft.bodyAttachmentId;
                draft.settings.bodyFileName = draft.bodyFileName || '';
            }
            else {
                delete draft.settings.bodyAttachmentId;
                delete draft.settings.bodyFileName;
            }

            if (!draft.name || draft.name === 'Untitled request') {
                const name = prompt('Name for this request', this.suggestName());

                if (!name) {
                    return Promise.resolve();
                }

                draft.name = name;
            }

            const payload = {
                name: draft.name,
                description: draft.description,
                apiCollectionId: draft.apiCollectionId,
                protocol: draft.protocol,
                method: draft.method,
                customMethod: draft.customMethod,
                url: draft.url,
                engine: draft.engine,
                params: JSON.stringify(draft.params || []),
                headers: JSON.stringify(draft.headers || []),
                bodyType: draft.bodyType,
                body: draft.body,
                formFields: JSON.stringify(draft.formFields || []),
                graphqlQuery: draft.graphqlQuery,
                graphqlVariables: draft.graphqlVariables,
                graphqlOperationName: draft.graphqlOperationName,
                authType: draft.authType,
                auth: JSON.stringify(draft.auth || {}),
                settings: JSON.stringify(draft.settings || {}),
                assertions: JSON.stringify(draft.assertions || []),
                extractors: JSON.stringify(draft.extractors || []),
                variables: JSON.stringify(draft.variables || []),
                websocket: JSON.stringify(draft.websocket || {}),
                preRequestScript: draft.preRequestScript,
                docs: draft.docs,
                tags: draft.tags || [],

                // Relating the uploads to the record is what stops EspoCRM's
                // orphan-attachment cleanup from deleting a saved binary body
                // or client certificate a few days later.
                attachmentsIds: this.collectAttachmentIds(draft),
            };

            const promise = draft.id
                ? Espo.Ajax.putRequest('ApiLabRequest/' + draft.id, payload)
                : Espo.Ajax.postRequest('ApiLabRequest', payload);

            return promise
                .then(record => {
                    this.draft.id = record.id;

                    this.clearDirty();

                    Espo.Ui.success('Saved');

                    return this.refreshLists(record.id);
                })
                .catch(() => {
                    Espo.Ui.error('The request could not be saved.');
                });
        }

        /** Every attachment the draft points at, from any of the three places. */
        collectAttachmentIds(draft) {
            const ids = [];

            if (draft.bodyAttachmentId) {
                ids.push(draft.bodyAttachmentId);
            }

            (draft.formFields || []).forEach(row => {
                if (row.attachmentId) {
                    ids.push(row.attachmentId);
                }
            });

            ['caCertAttachmentId', 'clientCertAttachmentId', 'clientKeyAttachmentId'].forEach(key => {
                const value = (draft.settings || {})[key];

                if (value) {
                    ids.push(value);
                }
            });

            return ids.filter((id, index) => ids.indexOf(id) === index);
        }

        suggestName() {
            const url = this.draft.url || '';

            try {
                const parsed = new URL(url);

                return this.draft.method + ' ' + parsed.pathname;
            }
            catch (error) {
                return this.draft.method + ' request';
            }
        }

        deleteRequest(id) {
            this.confirm({
                message: 'Delete this request? Its conversations are deleted with it.',
                confirmText: 'Delete',
            }).then(() => {
                Espo.Ajax.deleteRequest('ApiLabRequest/' + id)
                    .then(() => {
                        Espo.Ui.success('Request deleted.');

                        if (this.draft.id === id) {
                            this.newRequest(null);
                        }

                        return this.refreshLists();
                    });
            });
        }

        refreshLists(activeRequestId) {
            return Espo.Ajax.getRequest('ApiLab/action/bootstrap')
                .then(response => {
                    this.lab = Object.assign(this.lab, response || {});

                    this.sidebar.setData(this.lab);
                    this.sidebar.setEnvironment(this.environmentId);
                    this.sidebar.setActive(
                        activeRequestId || this.draft.id,
                        this.conversationId
                    );
                });
        }

        // -- sending -----------------------------------------------------------

        buildSpec() {
            const draft = this.draft;

            return {
                name: draft.name,
                protocol: draft.protocol,
                method: draft.method,
                customMethod: draft.customMethod,
                url: draft.url,
                engine: draft.engine,
                apiCollectionId: draft.apiCollectionId,
                params: draft.params,
                headers: draft.headers,
                bodyType: draft.bodyType,
                body: draft.body,
                formFields: draft.formFields,
                bodyAttachmentId: draft.bodyAttachmentId,
                graphqlQuery: draft.graphqlQuery,
                graphqlVariables: draft.graphqlVariables,
                graphqlOperationName: draft.graphqlOperationName,
                authType: draft.authType,
                auth: draft.auth,
                settings: draft.settings,
                assertions: draft.assertions,
                extractors: draft.extractors,
                variables: draft.variables,
                websocket: draft.websocket,
            };
        }

        buildPayload(extra) {
            return Object.assign({
                requestId: this.draft.id,
                environmentId: this.environmentId,
                conversationId: this.conversationId,
                spec: this.buildSpec(),
                runtimeVariables: this.runtimeVariables || {},
                saveExchange: true,
            }, extra || {});
        }

        send() {
            if (!this.draft.url) {
                this.warn('Enter a URL first.');

                return;
            }

            if (this.draft.protocol !== 'http') {
                this.builder.tab = 'socket';
                this.builder.render();

                this.warn('This request uses ' + this.draft.protocol +
                    '. Use Connect on the Stream tab.');

                return;
            }

            this.runPreRequestScript();

            this.builder.setSending(true);
            this.response.setPending('Sending…');

            const engine = this.draft.engine;

            const finish = result => {
                this.builder.setSending(false);

                // The server's own notes (skipped parts, unsigned payloads)
                // belong next to the browser's.
                result.notes = result.notes || ((result.meta || {}).notes || []);

                this.response.setResult(result);

                this.conversationId = result.conversationId || this.conversationId;

                if (result.exchangeId) {
                    return this.reloadThread(this.conversationId, result.exchangeId)
                        .then(() => this.refreshConversationList());
                }
            };

            const fail = error => {
                this.builder.setSending(false);

                const message = this.readError(error);

                this.response.setResult({
                    response: {
                        statusCode: 0,
                        statusText: '',
                        error: message,
                        headers: [],
                        body: '',
                        durationMs: 0,
                        size: 0,
                    },
                    request: {},
                    meta: {engine: engine},
                    notes: [],
                });
            };

            if (engine === 'php') {
                Espo.Ajax.postRequest('ApiLab/action/execute', this.buildPayload())
                    .then(finish)
                    .catch(fail);

                return;
            }

            // Browser engine: the server still prepares and still verifies.
            Espo.Ajax.postRequest('ApiLab/action/prepare', this.buildPayload())
                .then(prepared => {
                    return Http.send(prepared).then(sent => {
                        return Espo.Ajax.postRequest('ApiLab/action/record', this.buildPayload({
                            response: sent.response,
                            sentRequest: sent.sentRequest,
                        })).then(result => {
                            result.notes = (result.meta.notes || []).concat(sent.notes || []);

                            return finish(result);
                        });
                    });
                })
                .catch(fail);
        }

        /**
         * The pre-request script runs here, in the browser, for both engines -
         * the PHP engine receives the variables it produced. Scheduled monitor
         * runs never execute it, which is why extractors exist.
         */
        runPreRequestScript() {
            this.runtimeVariables = {};

            const source = (this.draft.preRequestScript || '').trim();

            if (!source) {
                return;
            }

            const lab = {
                setVar: (name, value) => {
                    this.runtimeVariables[String(name)] = String(value);
                },
                getVar: name => this.runtimeVariables[String(name)],
                draft: this.draft,
                environmentId: this.environmentId,
            };

            try {
                // eslint-disable-next-line no-new-func
                new Function('lab', 'console', source)(lab, window.console);
            }
            catch (error) {
                this.warn('Pre-request script: ' + (error.message || error));
            }
        }

        /** Espo.Ui.warning is not present in every supported version. */
        warn(message) {
            if (Espo.Ui && typeof Espo.Ui.warning === 'function') {
                Espo.Ui.warning(message);

                return;
            }

            Espo.Ui.notify(message, 'warning', 4000);
        }

        readError(error) {
            if (!error) {
                return 'The request failed.';
            }

            const xhr = error.xhr || error;

            const reason = xhr.getResponseHeader
                ? xhr.getResponseHeader('X-Status-Reason')
                : null;

            if (reason) {
                return reason;
            }

            if (xhr.responseText) {
                return String(xhr.responseText).slice(0, 500);
            }

            return error.message || 'The request failed.';
        }

        // -- conversations -----------------------------------------------------

        openConversation(id) {
            this.conversationId = id;

            return this.reloadThread(id).then(() => {
                this.sidebar.setActive(this.draft.id, id);
            });
        }

        reloadThread(conversationId, activeExchangeId) {
            if (!conversationId) {
                this.thread.setConversation(null, []);

                return Promise.resolve();
            }

            return Espo.Ajax
                .getRequest('ApiLab/action/exchanges', {conversationId: conversationId})
                .then(response => {
                    this.exchanges = (response || {}).list || [];

                    const conversation = (this.lab.conversations || [])
                        .find(item => item.id === conversationId);

                    this.thread.setConversation(
                        conversation || {id: conversationId, name: 'Conversation'},
                        this.exchanges
                    );

                    if (activeExchangeId) {
                        this.thread.setActive(activeExchangeId);
                    }
                });
        }

        refreshConversationList() {
            return Espo.Ajax.getRequest('ApiLab/action/conversations', {maxSize: 60})
                .then(response => {
                    this.lab.conversations = (response || {}).list || [];

                    this.sidebar.setData(this.lab);
                    this.sidebar.setEnvironment(this.environmentId);
                    this.sidebar.setActive(this.draft.id, this.conversationId);
                });
        }

        /** Loads a stored exchange back into the response viewer. */
        openExchange(id) {
            const exchange = this.exchanges.find(item => item.id === id);

            if (!exchange) {
                return;
            }

            this.thread.setActive(id);

            this.response.setResult({
                response: {
                    ok: exchange.ok,
                    statusCode: exchange.statusCode,
                    statusText: exchange.statusText,
                    headers: exchange.responseHeaders || [],
                    body: exchange.responseBody || '',
                    bodyEncoding: exchange.responseEncoding,
                    truncated: exchange.responseTruncated,
                    size: exchange.responseSize,
                    contentType: exchange.contentType,
                    durationMs: exchange.durationMs,
                    timings: exchange.timings || {},
                    redirects: exchange.redirectChain || [],
                    cookies: exchange.cookies || [],
                    verbose: exchange.verboseLog || '',
                    error: exchange.errorMessage || null,
                },
                request: {
                    method: exchange.method,
                    url: exchange.url,
                    headers: exchange.requestHeaders || [],
                    body: exchange.requestBody || '',
                },
                meta: {
                    engine: exchange.engine,
                    curl: exchange.curlCommand,
                },
                assertions: {
                    passed: exchange.assertionsPassed,
                    failed: exchange.assertionsFailed,
                    list: exchange.assertionResult || [],
                },
                extracted: exchange.extractedVariables || [],
                notes: ['Loaded from the stored conversation. Credentials are masked in stored copies.'],
                exchangeId: exchange.id,
            });
        }

        deleteExchange(id) {
            this.confirm({message: 'Delete this exchange?', confirmText: 'Delete'})
                .then(() => {
                    Espo.Ajax.deleteRequest('ApiLabExchange/' + id).then(() => {
                        Espo.Ui.success('Exchange deleted.');

                        return this.reloadThread(this.conversationId);
                    });
                });
        }

        deleteConversation(id) {
            if (!id) {
                return;
            }

            this.confirm({
                message: 'Delete this conversation and all of its exchanges?',
                confirmText: 'Delete',
            }).then(() => {
                Espo.Ajax.deleteRequest('ApiLabConversation/' + id).then(() => {
                    Espo.Ui.success('Conversation deleted.');

                    if (this.conversationId === id) {
                        this.conversationId = null;
                        this.exchanges = [];
                        this.thread.setConversation(null, []);
                    }

                    return this.refreshConversationList();
                });
            });
        }

        startNewConversation() {
            this.conversationId = null;
            this.exchanges = [];

            this.thread.setConversation(null, []);

            Espo.Ui.success('The next send starts a new conversation.');
        }

        renameConversation() {
            if (!this.conversationId) {
                return;
            }

            const current = (this.lab.conversations || [])
                .find(item => item.id === this.conversationId);

            const name = prompt('Conversation name', current ? current.name : '');

            if (!name) {
                return;
            }

            Espo.Ajax.putRequest('ApiLabConversation/' + this.conversationId, {name: name})
                .then(() => this.refreshConversationList())
                .then(() => this.reloadThread(this.conversationId));
        }

        exportConversation() {
            if (!this.exchanges.length) {
                return;
            }

            Util.download(
                'api-lab-conversation.json',
                JSON.stringify({exchanges: this.exchanges}, null, 2),
                'application/json'
            );
        }

        // -- collections -------------------------------------------------------

        exportCollection(id) {
            Espo.Ajax.getRequest('ApiLab/action/export', {collectionId: id})
                .then(data => {
                    Util.download(
                        'api-lab-' + (data.collection.name || 'collection').replace(/\W+/g, '-') + '.json',
                        JSON.stringify(data, null, 2),
                        'application/json'
                    );
                });
        }

        /**
         * Runs every request of a collection in order, into one conversation, so
         * that extractors can chain a login into the calls that follow it.
         */
        runCollection(collectionId) {
            const requests = (this.lab.requests || [])
                .filter(request => request.collectionId === collectionId);

            if (!requests.length) {
                this.warn('This collection has no requests.');

                return;
            }

            const collection = (this.lab.collections || [])
                .find(item => item.id === collectionId);

            this.conversationId = null;

            const results = [];
            const conversationName = 'Run: ' + (collection ? collection.name : 'collection') +
                ' - ' + new Date().toLocaleString();

            const runNext = index => {
                if (index >= requests.length) {
                    return Promise.resolve();
                }

                const request = requests[index];

                this.response.setPending('Running ' + (index + 1) + ' of ' + requests.length +
                    ': ' + request.name);

                return Espo.Ajax.postRequest('ApiLab/action/execute', {
                    requestId: request.id,
                    environmentId: this.environmentId,
                    conversationId: this.conversationId,
                    conversationName: conversationName,
                    saveExchange: true,
                })
                    .then(result => {
                        this.conversationId = result.conversationId || this.conversationId;

                        results.push({
                            name: request.name,
                            statusCode: (result.response || {}).statusCode,
                            durationMs: (result.response || {}).durationMs,
                            passed: (result.assertions || {}).passed || 0,
                            failed: (result.assertions || {}).failed || 0,
                            error: (result.response || {}).error,
                        });
                    })
                    .catch(error => {
                        results.push({
                            name: request.name,
                            statusCode: 0,
                            durationMs: 0,
                            passed: 0,
                            failed: 0,
                            error: this.readError(error),
                        });
                    })
                    .then(() => runNext(index + 1));
            };

            runNext(0).then(() => {
                this.showRunnerSummary(results);

                return this.reloadThread(this.conversationId)
                    .then(() => this.refreshConversationList());
            });
        }

        showRunnerSummary(results) {
            const esc = value => Util.esc(value);

            let html = '<div class="al-response-status"><span class="al-pill" style="background:' +
                (results.some(item => item.failed || item.error) ? '#d1685e' : '#57a773') +
                '">Collection run</span><span class="al-stat">' + results.length +
                ' request(s)</span></div><div class="al-response-body">';

            html += '<table class="al-table"><tbody>';

            results.forEach(item => {
                html += '<tr><th>' + esc(item.name) + '</th><td>' +
                    '<span class="al-pill al-pill-small" style="background:' +
                    Util.statusColor(item.statusCode) + '">' + esc(item.statusCode || '—') + '</span> ' +
                    esc(Util.formatMs(item.durationMs)) +
                    (item.passed || item.failed
                        ? ' · <span style="color:' + (item.failed ? '#d1685e' : '#57a773') + '">' +
                          item.passed + '/' + (item.passed + item.failed) + ' tests</span>'
                        : '') +
                    (item.error ? '<div class="al-exchange-error">' + esc(item.error) + '</div>' : '') +
                    '</td></tr>';
            });

            html += '</tbody></table></div>';

            this.response.result = null;
            this.response.container.innerHTML = html;
        }

        // -- modals and side actions -------------------------------------------

        handleBuilderAction(action) {
            switch (action) {
                case 'save':
                    this.saveRequest();

                    break;

                case 'code':
                    this.openCode();

                    break;

                case 'preview':
                    this.previewRequest();

                    break;

                case 'oauthToken':
                    this.fetchOauthToken();

                    break;

                case 'oauthAuthorize':
                    this.openAuthorizeUrl();

                    break;

                case 'socketConnect':
                    this.connectStream();

                    break;

                case 'socketSend':
                    this.sendStreamMessage();

                    break;

                case 'socketClose':
                    this.closeStream();

                    break;

                case 'bodyNotJson':
                    this.warn('The body is not valid JSON, so it was left as it is.');

                    break;
            }
        }

        handleResponseAction(action, result) {
            if (!result) {
                return;
            }

            const response = result.response || {};

            if (action === 'copyBody') {
                Util.copyToClipboard(response.body || '')
                    .then(() => Espo.Ui.success('Copied'));

                return;
            }

            if (action === 'downloadBody') {
                const contentType = response.contentType || 'application/octet-stream';

                const content = response.bodyEncoding === 'base64'
                    ? Util.base64ToBlob(response.body, contentType)
                    : (response.body || '');

                Util.download('api-lab-response', content, contentType);

                return;
            }

            if (action === 'copyCurl') {
                Util.copyToClipboard((result.meta || {}).curl || '')
                    .then(() => Espo.Ui.success('Copied'));
            }
        }

        previewRequest() {
            Espo.Ajax.postRequest('ApiLab/action/prepare', this.buildPayload())
                .then(prepared => {
                    this.response.setResult({
                        response: {
                            statusCode: 0,
                            statusText: 'not sent',
                            headers: [],
                            body: '',
                            size: 0,
                            durationMs: 0,
                        },
                        request: prepared.request,
                        meta: prepared.meta,
                        assertions: {passed: 0, failed: 0, list: []},
                        extracted: [],
                        notes: ['This is a preview: nothing was sent.'].concat(prepared.meta.notes || []),
                    });

                    this.response.tab = 'request';
                    this.response.render();
                })
                .catch(error => Espo.Ui.error(this.readError(error)));
        }

        openCode() {
            Espo.Ajax.postRequest('ApiLab/action/prepare', this.buildPayload())
                .then(prepared => {
                    this.createView('dialog', 'api-lab:views/modals/code', {
                        request: prepared.request,
                    }, view => view.render());
                })
                .catch(error => Espo.Ui.error(this.readError(error)));
        }

        openImport() {
            this.createView('dialog', 'api-lab:views/modals/import', {
                collections: this.lab.collections,
            }, view => {
                view.render();

                this.listenToOnce(view, 'imported', () => {
                    this.refreshLists();
                });
            });
        }

        openSettings() {
            this.createView('dialog', 'api-lab:views/modals/settings', {
                policy: this.lab.policy || {},
                system: this.lab.system || {},
            }, view => {
                view.render();

                this.listenToOnce(view, 'saved', policy => {
                    this.lab.policy = policy;
                });
            });
        }

        openEnvironments() {
            this.getRouter().navigate('#ApiLabEnvironment', {trigger: true});
        }

        importCurl(text) {
            Espo.Ajax.postRequest('ApiLab/action/import', {
                type: 'curl',
                payload: text,
                options: {preview: true},
            })
                .then(result => {
                    const parsed = (result.requests || [])[0];

                    if (!parsed) {
                        return;
                    }

                    this.draft = this.createDraft({
                        id: this.draft.id,
                        name: parsed.name || this.draft.name,
                        apiCollectionId: this.draft.apiCollectionId,
                        method: parsed.method,
                        url: parsed.url,
                        headers: parsed.headers || [],
                        params: parsed.params || [],
                        bodyType: parsed.bodyType || 'none',
                        body: parsed.body || '',
                        formFields: parsed.formFields || [],
                        authType: parsed.authType || 'none',
                        auth: parsed.auth || {},
                        settings: Object.assign({}, DEFAULT_SETTINGS, parsed.settings || {}),
                        engine: this.draft.engine,
                    });

                    this.builder.setDraft(this.draft);
                    this.markDirty();

                    Espo.Ui.success('The curl command was parsed into the builder.');
                })
                .catch(error => Espo.Ui.error(this.readError(error)));
        }

        fetchOauthToken() {
            Espo.Ui.notify(' ... ');

            Espo.Ajax.postRequest('ApiLab/action/oauthToken', {
                auth: this.draft.auth || {},
                environmentId: this.environmentId,
            })
                .then(result => {
                    Espo.Ui.notify(false);

                    if (!result.ok) {
                        Espo.Ui.error('Token request failed: ' + (result.error || result.statusCode));

                        return;
                    }

                    this.draft.auth.accessToken = result.accessToken;

                    if (result.refreshToken) {
                        this.draft.auth.refreshToken = result.refreshToken;
                    }

                    this.builder.render();
                    this.markDirty();

                    Espo.Ui.success('Access token retrieved' +
                        (result.expiresIn ? ', valid for ' + result.expiresIn + ' s.' : '.'));
                })
                .catch(error => Espo.Ui.error(this.readError(error)));
        }

        openAuthorizeUrl() {
            Espo.Ajax.postRequest('ApiLab/action/oauthAuthorizeUrl', {auth: this.draft.auth || {}})
                .then(result => {
                    if (result.codeVerifier) {
                        this.draft.auth.codeVerifier = result.codeVerifier;

                        this.builder.render();
                    }

                    window.open(result.url, '_blank', 'noopener');

                    Espo.Ui.success('Approve in the new tab, then paste the code into "Authorization code".');
                })
                .catch(error => Espo.Ui.error(this.readError(error)));
        }

        uploadFile(file) {
            if (file.size > 20 * 1024 * 1024) {
                Espo.Ui.error('Files above 20 MB are not accepted here.');

                return Promise.resolve(null);
            }

            return new Promise(resolve => {
                const reader = new FileReader();

                reader.onload = () => {
                    Espo.Ajax.postRequest('Attachment', {
                        name: file.name,
                        type: file.type || 'application/octet-stream',
                        size: file.size,
                        role: 'Attachment',
                        relatedType: 'ApiLabRequest',
                        field: 'attachments',
                        parentType: 'ApiLabRequest',
                        file: reader.result,
                    })
                        .then(attachment => resolve(attachment))
                        .catch(() => {
                            Espo.Ui.error('The file could not be uploaded.');

                            resolve(null);
                        });
                };

                reader.onerror = () => resolve(null);

                reader.readAsDataURL(file);
            });
        }

        // -- websocket and SSE --------------------------------------------------

        connectStream() {
            this.closeStream();

            const url = this.draft.url;

            if (!url) {
                this.warn('Enter a URL first.');

                return;
            }

            this.streamLog = [];

            const appendLine = (kind, text) => {
                this.streamLog.push({kind: kind, text: text, at: new Date().toLocaleTimeString()});

                this.renderStreamLog();
            };

            if (this.draft.protocol === 'sse') {
                this.stream = Http.openEventSource(url, {
                    onOpen: () => appendLine('sys', 'Stream open.'),
                    onError: message => appendLine('sys', message),
                    onMessage: (data, id) => appendLine('in', (id ? '[' + id + '] ' : '') + data),
                }, (this.draft.settings || {}).browserCredentials === 'include');

                return;
            }

            this.stream = Http.openWebSocket(
                url,
                (this.draft.websocket || {}).subprotocols || [],
                {
                    onOpen: () => appendLine('sys', 'Connected.'),
                    onClose: (code, reason) => appendLine('sys', 'Closed (' + code + ') ' + (reason || '')),
                    onError: message => appendLine('sys', message),
                    onMessage: data => appendLine('in', data),
                }
            );
        }

        sendStreamMessage() {
            const message = (this.draft.websocket || {}).draftMessage || '';

            if (!this.stream || !message) {
                return;
            }

            if (this.stream.readyState !== 1) {
                this.warn('The socket is not open.');

                return;
            }

            this.stream.send(message);

            this.streamLog.push({kind: 'out', text: message, at: new Date().toLocaleTimeString()});

            this.renderStreamLog();
        }

        closeStream() {
            if (!this.stream) {
                return;
            }

            try {
                this.stream.close();
            }
            catch (error) {
                // Already closed.
            }

            this.stream = null;
        }

        renderStreamLog() {
            const esc = value => Util.esc(value);

            let html = '<div class="al-response-status"><span class="al-pill" style="background:#4e9ad1">' +
                esc(this.draft.protocol) + '</span><span class="al-stat">' +
                this.streamLog.length + ' event(s)</span></div>' +
                '<div class="al-response-body"><div class="al-stream-log">';

            this.streamLog.forEach(line => {
                html += '<div class="al-stream-line al-stream-' + line.kind + '">' +
                    '<span class="al-muted">' + esc(line.at) + '</span> ' +
                    (line.kind === 'out' ? '▲ ' : (line.kind === 'in' ? '▼ ' : '· ')) +
                    esc(line.text) + '</div>';
            });

            html += '</div></div>';

            this.response.result = null;
            this.response.container.innerHTML = html;
        }

        onRemove() {
            this.closeStream();
        }
    };
});
