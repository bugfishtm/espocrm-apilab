<?php

namespace Espo\Modules\ApiLab\Controllers;

use Espo\Core\Templates\Controllers\Base;

/**
 * EspoCRM resolves controllers by class only - there is no fallback from the
 * scope template - so an entity without this class returns 404 from the API.
 */
class ApiLabConversation extends Base
{
}
