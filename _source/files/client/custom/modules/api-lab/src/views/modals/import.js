/**
 * Bulk import: curl, OpenAPI, Postman, HAR, or a lab export.
 *
 * All five parsers live on the server, so the same input produces the same
 * result whether it arrives here or through the API. This dialog only collects
 * the document and the target collection.
 */
define('api-lab:views/modals/import', ['views/modal', 'api-lab:lib/util'], function (Modal, Util) {

    const HINTS = {
        curl: 'Paste a curl command - "Copy as cURL" from any browser network panel works. ' +
            'One request is created.',
        openapi: 'An OpenAPI 3 or Swagger 2 document. Every operation becomes a request, with an ' +
            'example body generated from its schema and path parameters turned into variables.',
        postman: 'A Postman collection export in v2 or v2.1 format. Folders are flattened into the ' +
            'request names; auth, variables and bodies are carried over.',
        har: 'A HAR capture. Duplicate calls are collapsed and static assets are skipped by default.',
        apiLab: 'A collection exported from another API Lab.',
    };

    return class extends Modal {

        setup() {
            this.template = 'api-lab:modals/import';

            this.headerText = 'Import';

            this.buttonList = [
                {name: 'import', label: 'Import', style: 'primary'},
                {name: 'cancel', label: 'Cancel'},
            ];

            this.collections = this.options.collections || [];
        }

        afterRender() {
            const root = this.element ? this.element : this.$el.get(0);

            this.root = root;

            const collectionSelect = root.querySelector('[data-role="collection"]');

            collectionSelect.innerHTML = '<option value="">Create a new collection</option>' +
                this.collections
                    .map(collection => '<option value="' + Util.attr(collection.id) + '">' +
                        Util.esc(collection.name) + '</option>')
                    .join('');

            const typeSelect = root.querySelector('[data-role="type"]');

            const applyType = () => {
                root.querySelector('[data-role="hint"]').textContent = HINTS[typeSelect.value] || '';

                root.querySelector('[data-role="har-options"]').style.display =
                    typeSelect.value === 'har' ? '' : 'none';
            };

            typeSelect.addEventListener('change', applyType);

            applyType();

            root.querySelector('[data-role="file"]').addEventListener('change', event => {
                const file = event.target.files && event.target.files[0];

                if (!file) {
                    return;
                }

                if (file.size > 25 * 1024 * 1024) {
                    Espo.Ui.error('That file is larger than 25 MB.');

                    return;
                }

                const reader = new FileReader();

                reader.onload = () => {
                    root.querySelector('[data-role="payload"]').value = String(reader.result);

                    // A .har file is unambiguous; save the user a choice.
                    if (/\.har$/i.test(file.name)) {
                        typeSelect.value = 'har';

                        applyType();
                    }
                };

                reader.readAsText(file);
            });
        }

        actionImport() {
            const root = this.root;

            const type = root.querySelector('[data-role="type"]').value;
            const payload = root.querySelector('[data-role="payload"]').value;

            if (!payload.trim()) {
                Espo.Ui.error('Paste a document or choose a file first.');

                return;
            }

            const options = {
                collectionId: root.querySelector('[data-role="collection"]').value || null,
                skipStatic: root.querySelector('[data-role="skipStatic"]').checked,
                onlyXhr: root.querySelector('[data-role="onlyXhr"]').checked,
            };

            Espo.Ui.notify(' ... ');

            Espo.Ajax.postRequest('ApiLab/action/import', {
                type: type,
                payload: payload,
                options: options,
            })
                .then(result => {
                    Espo.Ui.notify(false);

                    Espo.Ui.success(
                        'Imported ' + result.count + ' request(s) into ' + result.collectionName + '.'
                    );

                    this.trigger('imported', result);

                    this.close();
                })
                .catch(error => {
                    Espo.Ui.notify(false);

                    const xhr = (error && error.xhr) || error;

                    const reason = xhr && xhr.getResponseHeader
                        ? xhr.getResponseHeader('X-Status-Reason')
                        : null;

                    Espo.Ui.error(reason || 'The document could not be imported.');
                });
        }
    };
});
