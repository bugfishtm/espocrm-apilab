/**
 * The safety policy, plus a readout of what this server's libcurl can actually
 * do.
 *
 * The capability list is not decoration: whether HTTP/2, HTTP/3, NTLM or Brotli
 * are available depends on how libcurl was built, and knowing that before a
 * request fails saves a long detour.
 */
define('api-lab:views/modals/settings', ['views/modal', 'api-lab:lib/util'], function (Modal, Util) {

    const LIST_KEYS = ['apiLabAllowedSchemes', 'apiLabHostAllowList', 'apiLabHostDenyList'];

    const BOOLEAN_KEYS = ['apiLabBlockPrivateNetworks', 'apiLabAllowNonAdminExecution'];

    const NUMBER_KEYS = [
        'apiLabMaxTimeout',
        'apiLabMaxResponseSize',
        'apiLabMaxStoredBodySize',
        'apiLabExchangeRetentionDays',
    ];

    return class extends Modal {

        setup() {
            this.template = 'api-lab:modals/settings';

            this.headerText = 'API Lab settings';

            this.buttonList = [
                {name: 'save', label: 'Save', style: 'primary'},
                {name: 'cancel', label: 'Close'},
            ];

            this.policy = this.options.policy || {};
            this.system = this.options.system || {};
        }

        afterRender() {
            const root = this.element ? this.element : this.$el.get(0);

            this.root = root;

            root.querySelector('[data-role="intro"]').textContent =
                'The PHP engine sends from the CRM server, so it reaches whatever that server reaches. ' +
                'These settings bound it. They are stored in data/config.php.';

            LIST_KEYS.forEach(key => {
                const input = root.querySelector('[data-role="' + key + '"]');
                const value = this.policy[key];

                input.value = Array.isArray(value) ? value.join(', ') : (value || '');
            });

            NUMBER_KEYS.forEach(key => {
                root.querySelector('[data-role="' + key + '"]').value =
                    this.policy[key] === undefined ? '' : this.policy[key];
            });

            BOOLEAN_KEYS.forEach(key => {
                root.querySelector('[data-role="' + key + '"]').checked = !!this.policy[key];
            });

            this.renderSystem(root);
        }

        renderSystem(root) {
            const system = this.system || {};
            const rows = [];

            const add = (label, value) => rows.push([label, value]);

            add('PHP', system.phpVersion || '');
            add('libcurl', system.curlAvailable ? (system.curlVersion || 'available') : 'not available');
            add('TLS', system.sslVersion || '');

            const features = system.features || {};

            const enabled = Object.keys(features).filter(name => features[name]);

            add('Features', enabled.length ? enabled.join(', ') : 'none reported');
            add('Protocols', (system.protocols || []).join(', '));
            add('OpenSSL (RS256 JWT)', system.opensslAvailable ? 'yes' : 'no');
            add('YAML import', system.yamlSupport ? 'yes' : 'no - convert specs to JSON');

            root.querySelector('[data-role="system"]').innerHTML = rows
                .map(row => '<tr><th>' + Util.esc(row[0]) + '</th><td>' + Util.esc(row[1]) + '</td></tr>')
                .join('');
        }

        actionSave() {
            const root = this.root;
            const payload = {};

            LIST_KEYS.forEach(key => {
                payload[key] = root.querySelector('[data-role="' + key + '"]').value
                    .split(/[\s,;]+/)
                    .filter(item => item !== '');
            });

            NUMBER_KEYS.forEach(key => {
                payload[key] = Number(root.querySelector('[data-role="' + key + '"]').value) || 0;
            });

            BOOLEAN_KEYS.forEach(key => {
                payload[key] = root.querySelector('[data-role="' + key + '"]').checked;
            });

            Espo.Ajax.postRequest('ApiLab/action/settings', payload)
                .then(policy => {
                    this.trigger('saved', policy);

                    Espo.Ui.success('The API Lab policy has been saved.');

                    this.close();
                })
                .catch(() => {
                    Espo.Ui.error('The policy could not be saved. Administrator access is required.');
                });
        }
    };
});
