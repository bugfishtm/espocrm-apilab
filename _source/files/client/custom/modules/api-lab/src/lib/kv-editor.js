/**
 * The key/value table used for query parameters, headers, form fields,
 * variables, assertions and extractors.
 *
 * It edits its row array in place on every keystroke and only re-renders when
 * the shape changes (a row added, removed, or the bulk view toggled). Typing
 * therefore never costs a re-render, and the caret never jumps - which matters
 * a great deal in a panel people live in.
 */
define('api-lab:lib/kv-editor', ['api-lab:lib/util'], function (Util) {

    const esc = value => Util.esc(value);

    class KvEditor {

        /**
         * @param options {{
         *   container: HTMLElement,
         *   rows: Array,
         *   columns: string[],
         *   placeholders: Object,
         *   typeOptions: Array,
         *   allowSecret: boolean,
         *   allowBulk: boolean,
         *   onChange: Function,
         *   emptyText: string
         * }}
         */
        constructor(options) {
            this.container = options.container;
            this.rows = Util.normaliseRows(options.rows || []);
            this.columns = options.columns || ['key', 'value', 'description'];
            this.placeholders = options.placeholders || {};
            // Any column can be a dropdown instead of a text box; assertions
            // and extractors use that for source and operator.
            this.selects = options.selects || {};

            if (options.typeOptions) {
                this.selects.type = options.typeOptions;
            }
            this.allowSecret = !!options.allowSecret;
            this.allowBulk = options.allowBulk !== false;
            this.onChange = options.onChange || function () {};
            this.emptyText = options.emptyText || '';
            this.bulkMode = false;

            this.handleInput = this.handleInput.bind(this);
            this.handleClick = this.handleClick.bind(this);
            this.handleChange = this.handleChange.bind(this);
        }

        setRows(rows) {
            this.rows = Util.normaliseRows(rows || []);

            this.render();
        }

        /** Rows worth persisting: the trailing blank row is dropped. */
        getRows() {
            return Util.compactRows(this.rows);
        }

        render() {
            if (!this.container) {
                return;
            }

            this.container.innerHTML = this.bulkMode ? this.buildBulk() : this.buildTable();

            this.container.removeEventListener('input', this.handleInput);
            this.container.removeEventListener('click', this.handleClick);
            this.container.removeEventListener('change', this.handleChange);

            this.container.addEventListener('input', this.handleInput);
            this.container.addEventListener('click', this.handleClick);
            this.container.addEventListener('change', this.handleChange);
        }

        buildTable() {
            let html = '<div class="al-kv">';

            html += '<table class="al-kv-table"><tbody>';

            this.rows.forEach((row, index) => {
                html += this.buildRow(row, index);
            });

            html += '</tbody></table>';

            html += '<div class="al-kv-actions">';
            html += '<button type="button" class="btn btn-default btn-xs" data-action="add">+ ' +
                esc(this.placeholders.addLabel || 'Add row') + '</button>';

            if (this.allowBulk) {
                html += '<button type="button" class="btn btn-link btn-xs" data-action="bulk">Bulk edit</button>';
            }

            if (this.emptyText && !this.rows.length) {
                html += '<span class="al-kv-empty">' + esc(this.emptyText) + '</span>';
            }

            html += '</div></div>';

            return html;
        }

        buildRow(row, index) {
            let html = '<tr data-index="' + index + '">';

            html += '<td class="al-kv-check"><input type="checkbox" data-field="enabled"' +
                (row.enabled ? ' checked' : '') + ' title="Send this row"></td>';

            this.columns.forEach(column => {
                if (this.selects[column]) {
                    html += '<td class="al-kv-select al-kv-' + esc(column) + '">' +
                        '<select data-field="' + esc(column) + '">';

                    this.selects[column].forEach(option => {
                        html += '<option value="' + Util.attr(option.value) + '"' +
                            (String(row[column] || '') === option.value ? ' selected' : '') + '>' +
                            esc(option.label) + '</option>';
                    });

                    html += '</select></td>';

                    return;
                }

                const value = row[column] === undefined ? '' : row[column];
                const placeholder = this.placeholders[column] || column;

                html += '<td class="al-kv-cell al-kv-' + esc(column) + '">' +
                    '<input type="text" spellcheck="false" autocomplete="off" data-field="' + esc(column) + '"' +
                    ' placeholder="' + Util.attr(placeholder) + '"' +
                    ' value="' + Util.attr(value) + '"></td>';
            });

            if (this.allowSecret) {
                html += '<td class="al-kv-check"><input type="checkbox" data-field="secret"' +
                    (row.secret ? ' checked' : '') + ' title="Mask this value in stored conversations"></td>';
            }

            html += '<td class="al-kv-remove">' +
                '<button type="button" class="al-icon-button" data-action="remove" title="Remove">×</button></td>';

            return html + '</tr>';
        }

        /**
         * The bulk view is one "key: value" per line. It is how a set of headers
         * copied from documentation gets in without twenty clicks.
         */
        buildBulk() {
            const text = this.rows
                .map(row => (row.enabled ? '' : '// ') + row.key + ': ' + row.value)
                .join('\n');

            return '<div class="al-kv">' +
                '<textarea class="al-bulk" spellcheck="false" rows="8" ' +
                'placeholder="One per line:&#10;Accept: application/json&#10;// a line starting with // is disabled">' +
                esc(text) + '</textarea>' +
                '<div class="al-kv-actions">' +
                '<button type="button" class="btn btn-default btn-xs" data-action="applyBulk">Apply</button>' +
                '<button type="button" class="btn btn-link btn-xs" data-action="bulk">Back to table</button>' +
                '</div></div>';
        }

        handleInput(event) {
            const target = event.target;

            if (target.classList.contains('al-bulk')) {
                return;
            }

            const field = target.getAttribute('data-field');

            if (!field || target.type === 'checkbox') {
                return;
            }

            const row = this.rowFor(target);

            if (!row) {
                return;
            }

            row[field] = target.value;

            this.emit();
        }

        handleChange(event) {
            const target = event.target;
            const field = target.getAttribute('data-field');

            if (!field) {
                return;
            }

            const row = this.rowFor(target);

            if (!row) {
                return;
            }

            row[field] = target.type === 'checkbox' ? target.checked : target.value;

            this.emit();
        }

        handleClick(event) {
            const button = event.target.closest('[data-action]');

            if (!button || !this.container.contains(button)) {
                return;
            }

            const action = button.getAttribute('data-action');

            if (action === 'add') {
                this.rows.push(Util.normaliseRows([{}])[0]);
                this.render();

                const inputs = this.container.querySelectorAll('tr:last-child input[data-field="key"]');

                if (inputs.length) {
                    inputs[0].focus();
                }

                this.emit();

                return;
            }

            if (action === 'remove') {
                const rowElement = button.closest('tr');

                if (!rowElement) {
                    return;
                }

                this.rows.splice(parseInt(rowElement.getAttribute('data-index'), 10), 1);
                this.render();
                this.emit();

                return;
            }

            if (action === 'bulk') {
                this.bulkMode = !this.bulkMode;
                this.render();

                return;
            }

            if (action === 'applyBulk') {
                const area = this.container.querySelector('.al-bulk');

                if (area) {
                    this.rows = this.parseBulk(area.value);
                }

                this.bulkMode = false;
                this.render();
                this.emit();
            }
        }

        parseBulk(text) {
            const rows = [];

            String(text).split('\n').forEach(line => {
                let trimmed = line.trim();

                if (trimmed === '') {
                    return;
                }

                let enabled = true;

                if (trimmed.startsWith('//') || trimmed.startsWith('#')) {
                    enabled = false;
                    trimmed = trimmed.replace(/^(\/\/|#)\s*/, '');
                }

                const separator = trimmed.indexOf(':');

                const key = separator === -1 ? trimmed : trimmed.slice(0, separator);
                const value = separator === -1 ? '' : trimmed.slice(separator + 1);

                rows.push({key: key.trim(), value: value.trim(), enabled: enabled});
            });

            return Util.normaliseRows(rows);
        }

        rowFor(element) {
            const rowElement = element.closest('tr');

            if (!rowElement) {
                return null;
            }

            return this.rows[parseInt(rowElement.getAttribute('data-index'), 10)] || null;
        }

        emit() {
            this.onChange(this.getRows());
        }
    }

    return KvEditor;
});
