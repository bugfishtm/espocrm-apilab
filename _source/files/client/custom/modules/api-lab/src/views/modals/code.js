/**
 * Shows the current request as code in one of a dozen clients.
 *
 * The snippet is generated from the prepared request, so it carries the
 * interpolated URL and the signed headers - it is the request, not a
 * reconstruction of the editor fields.
 */
define('api-lab:views/modals/code', [
    'views/modal',
    'api-lab:lib/codegen',
    'api-lab:lib/util',
], function (Modal, Codegen, Util) {

    return class extends Modal {

        setup() {
            this.template = 'api-lab:modals/code';

            this.headerText = 'Code snippet';

            this.buttonList = [
                {name: 'copy', label: 'Copy', style: 'primary'},
                {name: 'download', label: 'Download'},
                {name: 'cancel', label: 'Close'},
            ];

            this.language = 'curl';
            this.request = this.options.request || {};
        }

        afterRender() {
            const root = this.element ? this.element : this.$el.get(0);

            const select = root.querySelector('[data-role="language"]');

            select.innerHTML = Codegen.LANGUAGE_LIST
                .map(item => '<option value="' + Util.attr(item.id) + '"' +
                    (item.id === this.language ? ' selected' : '') + '>' +
                    Util.esc(item.label) + '</option>')
                .join('');

            select.addEventListener('change', () => {
                this.language = select.value;

                this.renderSnippet();
            });

            this.renderSnippet();
        }

        renderSnippet() {
            const root = this.element ? this.element : this.$el.get(0);
            const target = root.querySelector('[data-role="snippet"]');

            this.snippet = Codegen.generate(this.language, this.request);

            target.textContent = this.snippet;
        }

        actionCopy() {
            Util.copyToClipboard(this.snippet || '')
                .then(() => Espo.Ui.success('Copied'));
        }

        actionDownload() {
            const extensions = {
                curl: 'sh',
                httpie: 'sh',
                http: 'http',
                phpCurl: 'php',
                phpGuzzle: 'php',
                espoPhp: 'php',
                fetch: 'js',
                axios: 'js',
                node: 'js',
                python: 'py',
                go: 'go',
                java: 'java',
                csharp: 'cs',
                ruby: 'rb',
                powershell: 'ps1',
            };

            Util.download(
                'api-lab-request.' + (extensions[this.language] || 'txt'),
                this.snippet || '',
                'text/plain'
            );
        }
    };
});
