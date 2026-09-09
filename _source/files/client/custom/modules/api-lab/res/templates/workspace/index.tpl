<style>
/*
 * Colours are expressed as translucent greys over whatever the active EspoCRM
 * theme paints behind them, so the workbench follows light and dark themes
 * without knowing which one is in use. Only meaning-carrying colour - status
 * pills, method tags, pass/fail - is stated absolutely.
 */
.api-lab {
    --al-line: rgba(127, 137, 150, 0.28);
    --al-line-soft: rgba(127, 137, 150, 0.16);
    --al-fill: rgba(127, 137, 150, 0.08);
    --al-fill-strong: rgba(127, 137, 150, 0.16);
    --al-muted: rgba(127, 137, 150, 1);
    --al-accent: #4e9ad1;

    display: flex;
    align-items: stretch;
    gap: 0;
    height: calc(100vh - 165px);
    min-height: 460px;
    border: 1px solid var(--al-line);
    border-radius: 5px;
    overflow: hidden;
    font-size: 13px;
}

.api-lab * {
    box-sizing: border-box;
}

.api-lab button:focus-visible,
.api-lab input:focus-visible,
.api-lab select:focus-visible,
.api-lab textarea:focus-visible {
    outline: 2px solid var(--al-accent);
    outline-offset: -1px;
}

/* ---- panes ---- */

.al-sidebar {
    width: 262px;
    min-width: 190px;
    display: flex;
    flex-direction: column;
    border-right: 1px solid var(--al-line);
    background: var(--al-fill);
}

.al-main {
    flex: 1 1 auto;
    min-width: 320px;
    display: flex;
    flex-direction: column;
    overflow: hidden;
}

.al-thread {
    width: 268px;
    min-width: 200px;
    display: flex;
    flex-direction: column;
    border-left: 1px solid var(--al-line);
    background: var(--al-fill);
}

.al-builder-pane {
    flex: 0 0 auto;
    max-height: 58%;
    display: flex;
    flex-direction: column;
    overflow: hidden;
}

.al-response-pane {
    flex: 1 1 auto;
    border-top: 1px solid var(--al-line);
    overflow: hidden;
    display: flex;
    flex-direction: column;
}

.al-splitter {
    height: 5px;
    cursor: row-resize;
    background: var(--al-line-soft);
}

/* ---- sidebar ---- */

.al-side-head {
    display: flex;
    gap: 4px;
    padding: 8px;
    border-bottom: 1px solid var(--al-line-soft);
}

.al-env-select {
    flex: 1 1 auto;
    min-width: 0;
}

.al-side-actions {
    display: flex;
    gap: 4px;
    padding: 6px 8px;
}

.al-side-actions .btn {
    flex: 1 1 auto;
    padding: 2px 4px;
    font-size: 11px;
}

.al-side-switch {
    display: flex;
    gap: 4px;
    padding: 0 8px 6px;
}

.al-side-search {
    margin: 0 8px 8px;
    width: calc(100% - 16px);
}

.al-side-scroll {
    flex: 1 1 auto;
    overflow-y: auto;
    padding-bottom: 12px;
}

.al-side-empty {
    padding: 14px 12px;
    color: var(--al-muted);
    font-size: 12px;
    line-height: 1.5;
}

.al-side-empty-small {
    padding: 4px 12px 8px 26px;
}

.al-group-head {
    display: flex;
    align-items: center;
    gap: 4px;
    padding: 5px 8px;
    font-weight: 600;
    border-top: 1px solid var(--al-line-soft);
}

.al-group-name {
    flex: 1 1 auto;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.al-group-count {
    color: var(--al-muted);
    font-weight: 400;
    font-size: 11px;
}

.al-group-menu {
    display: none;
    gap: 1px;
}

.al-group-head:hover .al-group-menu {
    display: flex;
}

.al-request,
.al-conversation {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 4px 8px 4px 24px;
    cursor: pointer;
    border-left: 2px solid transparent;
}

.al-request:hover,
.al-conversation:hover {
    background: var(--al-fill-strong);
}

.al-request-active,
.al-conversation-active {
    background: var(--al-fill-strong);
    border-left-color: var(--al-accent);
}

.al-method-tag {
    font-size: 10px;
    font-weight: 700;
    letter-spacing: 0.02em;
    min-width: 42px;
}

.al-request-name {
    flex: 1 1 auto;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.al-request-status {
    font-size: 11px;
    font-variant-numeric: tabular-nums;
}

.al-request-delete,
.al-exchange-delete {
    visibility: hidden;
}

.al-request:hover .al-request-delete,
.al-exchange:hover .al-exchange-delete,
.al-conversation:hover .al-icon-button {
    visibility: visible;
}

.al-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    display: inline-block;
}

.al-conversation {
    display: block;
    padding: 6px 8px 6px 12px;
}

.al-conversation-top {
    display: flex;
    align-items: center;
    gap: 4px;
}

.al-conversation-name {
    flex: 1 1 auto;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.al-conversation-meta,
.al-exchange-meta {
    display: flex;
    gap: 8px;
    font-size: 11px;
    color: var(--al-muted);
    margin-top: 2px;
}

.al-pin {
    color: #e8a33d;
}

/* ---- url bar ---- */

.al-urlbar {
    display: flex;
    gap: 5px;
    padding: 8px;
    align-items: center;
    flex-wrap: wrap;
}

.al-method {
    width: 104px;
    font-weight: 700;
}

.al-custom-method {
    width: 92px;
}

.al-url {
    flex: 1 1 260px;
    min-width: 160px;
    font-family: Menlo, Consolas, monospace;
    font-size: 12px;
}

.al-engine {
    width: 118px;
}

.al-send {
    min-width: 74px;
}

.al-urlbar-menu {
    display: flex;
    gap: 3px;
}

.al-protocol-note {
    flex: 1 1 100%;
    font-size: 11px;
    color: var(--al-muted);
}

/* ---- tabs ---- */

.al-tabs {
    display: flex;
    gap: 2px;
    padding: 0 8px;
    border-bottom: 1px solid var(--al-line);
    overflow-x: auto;
    flex: 0 0 auto;
}

.al-tab {
    background: none;
    border: none;
    border-bottom: 2px solid transparent;
    padding: 5px 9px;
    color: inherit;
    opacity: 0.72;
    white-space: nowrap;
}

.al-tab:hover {
    opacity: 1;
}

.al-tab-active {
    opacity: 1;
    font-weight: 600;
    border-bottom-color: var(--al-accent);
}

.al-tab-count {
    display: inline-block;
    margin-left: 5px;
    padding: 0 5px;
    border-radius: 8px;
    background: var(--al-fill-strong);
    font-size: 10px;
    font-weight: 600;
}

.al-tabbody {
    flex: 1 1 auto;
    overflow-y: auto;
    padding: 10px;
}

/* ---- forms ---- */

.al-form {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(255px, 1fr));
    gap: 8px 14px;
}

.al-form-row {
    display: flex;
    flex-direction: column;
    gap: 3px;
    margin-bottom: 8px;
}

.al-form-row label {
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--al-muted);
    margin: 0;
}

.al-form-row input[type="text"],
.al-form-row input[type="password"],
.al-form-row input[type="number"],
.al-form-row input[type="search"],
.al-form-row select,
.al-kv input,
.al-kv select,
.al-side-search,
.al-env-select,
.al-url,
.al-search {
    background: transparent;
    color: inherit;
    border: 1px solid var(--al-line);
    border-radius: 3px;
    padding: 3px 6px;
    width: 100%;
    font-size: 12px;
}

.al-form-row input[type="checkbox"] {
    align-self: flex-start;
    width: auto;
}

.al-form-actions {
    display: flex;
    gap: 6px;
    margin: 10px 0;
    flex-wrap: wrap;
}

.al-label {
    display: block;
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--al-muted);
    margin: 10px 0 3px;
}

.al-code-area,
.al-bulk {
    width: 100%;
    font-family: Menlo, Consolas, monospace;
    font-size: 12px;
    line-height: 1.5;
    background: var(--al-fill);
    color: inherit;
    border: 1px solid var(--al-line);
    border-radius: 3px;
    padding: 7px 9px;
    resize: vertical;
}

.al-settings-group {
    margin-bottom: 16px;
}

.al-settings-group h5 {
    margin: 0 0 8px;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--al-muted);
    border-bottom: 1px solid var(--al-line-soft);
    padding-bottom: 4px;
}

.al-hint,
.al-note {
    font-size: 11px;
    color: var(--al-muted);
    line-height: 1.5;
}

.al-note {
    margin: 10px 0;
    padding: 7px 9px;
    background: var(--al-fill);
    border-left: 2px solid var(--al-line);
    border-radius: 0 3px 3px 0;
}

.al-note-inline {
    margin: 0 0 6px;
}

.al-warning {
    margin: 8px 0;
    padding: 7px 9px;
    border-left: 2px solid #e8a33d;
    background: rgba(232, 163, 61, 0.12);
    border-radius: 0 3px 3px 0;
    font-size: 12px;
}

.al-error {
    margin: 0 0 8px;
    padding: 8px 10px;
    border-left: 2px solid #d1685e;
    background: rgba(209, 104, 94, 0.13);
    border-radius: 0 3px 3px 0;
}

.al-badge {
    display: inline-block;
    margin-left: 5px;
    padding: 0 5px;
    border-radius: 3px;
    background: var(--al-fill-strong);
    font-size: 9px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--al-muted);
}

/* ---- key/value editor ---- */

.al-kv-table {
    width: 100%;
    border-collapse: collapse;
}

.al-kv-table td {
    padding: 1px 2px;
    border-bottom: 1px solid var(--al-line-soft);
    vertical-align: middle;
}

.al-kv-check {
    width: 26px;
    text-align: center;
}

.al-kv-remove {
    width: 26px;
    text-align: center;
}

.al-kv-key {
    width: 26%;
}

.al-kv-source,
.al-kv-operator,
.al-kv-target,
.al-kv-type {
    width: 17%;
}

.al-kv-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-top: 7px;
}

.al-kv-empty {
    font-size: 11px;
    color: var(--al-muted);
}

.al-file-name {
    font-size: 11px;
    color: var(--al-muted);
    margin-left: 6px;
}

.al-icon-button {
    background: none;
    border: none;
    color: var(--al-muted);
    padding: 0 4px;
    line-height: 1.2;
    font-size: 14px;
}

.al-icon-button:hover {
    color: inherit;
}

.al-chip {
    background: var(--al-fill);
    border: 1px solid var(--al-line);
    border-radius: 11px;
    padding: 1px 10px;
    font-size: 11px;
    color: inherit;
}

.al-chip-active {
    background: var(--al-accent);
    border-color: var(--al-accent);
    color: #fff;
}

/* ---- response ---- */

.al-response-status {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 7px 10px;
    border-bottom: 1px solid var(--al-line-soft);
    flex-wrap: wrap;
    flex: 0 0 auto;
}

.al-status-spacer {
    flex: 1 1 auto;
}

.al-pill {
    display: inline-block;
    padding: 1px 9px;
    border-radius: 10px;
    color: #fff;
    font-weight: 600;
    font-size: 11px;
}

.al-pill-small {
    padding: 0 6px;
    font-size: 10px;
}

.al-pill-warn {
    background: #e8a33d;
}

.al-stat {
    font-size: 12px;
    color: var(--al-muted);
    font-variant-numeric: tabular-nums;
}

.al-engine-badge {
    text-transform: uppercase;
    font-size: 10px;
    letter-spacing: 0.06em;
}

.al-muted {
    color: var(--al-muted);
}

.al-response-body {
    flex: 1 1 auto;
    overflow: auto;
    padding: 10px;
}

.al-response-empty {
    padding: 24px 12px;
    text-align: center;
    color: var(--al-muted);
}

.al-body-toolbar {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 8px;
    flex-wrap: wrap;
}

.al-search {
    width: 180px;
    margin-left: auto;
}

.al-wrap {
    font-size: 11px;
    color: var(--al-muted);
    font-weight: 400;
    margin: 0;
}

.al-code {
    font-family: Menlo, Consolas, monospace;
    font-size: 12px;
    line-height: 1.55;
    background: var(--al-fill);
    border: 1px solid var(--al-line-soft);
    border-radius: 3px;
    padding: 9px 11px;
    margin: 0;
    white-space: pre;
    overflow-x: auto;
    color: inherit;
}

.al-wrapped .al-code {
    white-space: pre-wrap;
    word-break: break-word;
}

.al-verbose {
    max-height: 460px;
    overflow: auto;
}

.al-key { color: #4e9ad1; }
.al-string { color: #63b784; }
.al-number { color: #c9739b; }
.al-bool { color: #e8a33d; }
.al-null { color: #8b96a3; }
.al-tag { color: #4e9ad1; }
.al-comment { color: #8b96a3; font-style: italic; }
.al-punct { color: #8b96a3; }
.al-index { color: #8b96a3; }

.al-tree {
    font-family: Menlo, Consolas, monospace;
    font-size: 12px;
    line-height: 1.6;
}

.al-tree-children {
    padding-left: 17px;
    border-left: 1px dotted var(--al-line);
}

.al-collapsed > .al-tree-children {
    display: none;
}

.al-summary {
    color: var(--al-muted);
    font-size: 11px;
    margin: 0 6px;
}

.al-collapsed > .al-summary {
    display: inline;
}

.al-tree-node:not(.al-collapsed) > .al-summary {
    display: none;
}

.al-toggle {
    background: none;
    border: none;
    color: var(--al-muted);
    padding: 0 3px 0 0;
    font-size: 10px;
}

.al-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 12px;
}

.al-table th,
.al-table td {
    text-align: left;
    padding: 4px 8px 4px 0;
    border-bottom: 1px solid var(--al-line-soft);
    vertical-align: top;
    font-weight: 400;
}

.al-table th {
    width: 190px;
    color: var(--al-muted);
    font-family: Menlo, Consolas, monospace;
}

.al-break {
    word-break: break-all;
}

.al-subhead {
    margin: 16px 0 6px;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--al-muted);
}

.al-table-tests .al-test-mark {
    width: 22px;
    font-weight: 700;
}

.al-pass .al-test-mark { color: #57a773; }
.al-fail .al-test-mark { color: #d1685e; }
.al-fail .al-test-message { color: #d1685e; font-size: 11px; }

.al-bar-cell {
    width: 55%;
}

.al-bar {
    display: block;
    height: 9px;
    border-radius: 2px;
    background: var(--al-accent);
}

.al-bar-value {
    width: 88px;
    text-align: right;
    font-variant-numeric: tabular-nums;
}

.al-total th,
.al-total td {
    font-weight: 700;
    border-bottom: none;
}

.al-iframe {
    width: 100%;
    height: 440px;
    border: 1px solid var(--al-line);
    border-radius: 3px;
    background: #fff;
}

.al-preview img {
    max-width: 100%;
    border: 1px solid var(--al-line);
    border-radius: 3px;
}

/* ---- thread ---- */

.al-thread-head {
    display: flex;
    align-items: center;
    gap: 4px;
    padding: 8px;
    border-bottom: 1px solid var(--al-line-soft);
}

.al-thread-title {
    flex: 1 1 auto;
    font-weight: 600;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.al-thread-list {
    flex: 1 1 auto;
    overflow-y: auto;
}

.al-exchange {
    padding: 7px 9px;
    border-bottom: 1px solid var(--al-line-soft);
    border-left: 2px solid transparent;
    cursor: pointer;
}

.al-exchange:hover {
    background: var(--al-fill-strong);
}

.al-exchange-active {
    background: var(--al-fill-strong);
    border-left-color: var(--al-accent);
}

.al-exchange-top {
    display: flex;
    align-items: center;
    gap: 5px;
}

.al-exchange-seq {
    color: var(--al-muted);
    font-size: 11px;
    font-variant-numeric: tabular-nums;
}

.al-exchange-url {
    font-family: Menlo, Consolas, monospace;
    font-size: 11px;
    margin-top: 3px;
    word-break: break-all;
    opacity: 0.85;
}

.al-exchange-error {
    color: #d1685e;
    font-size: 11px;
    margin-top: 3px;
}

.al-spinner {
    width: 15px;
    height: 15px;
    margin: 0 auto 9px;
    border: 2px solid var(--al-line);
    border-top-color: var(--al-accent);
    border-radius: 50%;
    animation: al-spin 0.8s linear infinite;
}

@keyframes al-spin {
    to { transform: rotate(360deg); }
}

.al-stream-log {
    font-family: Menlo, Consolas, monospace;
    font-size: 12px;
    max-height: 320px;
    overflow: auto;
}

.al-stream-line {
    padding: 2px 0;
    border-bottom: 1px solid var(--al-line-soft);
    word-break: break-all;
}

.al-stream-in { color: #63b784; }
.al-stream-out { color: #4e9ad1; }
.al-stream-sys { color: var(--al-muted); }

@media (max-width: 1100px) {
    .al-thread { display: none; }
}

@media (max-width: 800px) {
    .api-lab { flex-direction: column; height: auto; }
    .al-sidebar { width: 100%; border-right: none; border-bottom: 1px solid var(--al-line); }
    .al-builder-pane { max-height: none; }
}
</style>

<div class="page-header">
    <h3>
        <span class="al-title-name">{{title}}</span>
        <span class="al-title-sub text-muted" style="font-size: 13px; margin-left: 10px;">{{subtitle}}</span>
    </h3>
</div>

<div class="api-lab" data-role="root">
    <div class="al-sidebar" data-role="sidebar"></div>

    <div class="al-main">
        <div class="al-builder-pane" data-role="builder"></div>
        <div class="al-splitter" data-role="splitter"></div>
        <div class="al-response-pane" data-role="response"></div>
    </div>

    <div class="al-thread" data-role="thread"></div>
</div>
