/**
 * Controller behind the #ApiLab route.
 *
 * The scope is entity-less, so this only decides which workbench view to open
 * and with what preselected. #ApiLab/request/{id} and #ApiLab/conversation/{id}
 * make requests and conversations linkable, which is what the "Open in
 * Workbench" action on the record views uses.
 */
define('api-lab:controllers/api-lab', ['controller'], function (Controller) {

    return class extends Controller {

        checkAccess() {
            return true;
        }

        actionIndex() {
            this.main('api-lab:views/workspace/index');
        }

        actionRequest(options) {
            this.main('api-lab:views/workspace/index', {
                requestId: (options || {}).id,
            });
        }

        actionConversation(options) {
            this.main('api-lab:views/workspace/index', {
                conversationId: (options || {}).id,
            });
        }
    };
});
