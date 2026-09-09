/**
 * Adds "Open in Workbench" to the detail view of requests, collections and
 * conversations.
 *
 * The records are ordinary EspoCRM entities, so they get list views, filters,
 * mass update, ACL and audit for free. This is the bridge back: from the record
 * a user found through search, straight into the workbench with it loaded.
 */
define('api-lab:views/detail-open-in-lab', ['views/detail'], function (Detail) {

    return class extends Detail {

        actionOpenInLab() {
            const scope = this.scope || this.model.entityType;
            const id = this.model.id;

            if (scope === 'ApiLabRequest') {
                this.getRouter().navigate('#ApiLab/request/' + id, {trigger: true});

                return;
            }

            if (scope === 'ApiLabConversation') {
                this.getRouter().navigate('#ApiLab/conversation/' + id, {trigger: true});

                return;
            }

            this.getRouter().navigate('#ApiLab', {trigger: true});
        }
    };
});
