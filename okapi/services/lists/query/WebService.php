<?php

namespace okapi\services\lists\query;

use okapi\core\Db;
use okapi\core\Exception\InvalidParam;
use okapi\core\Exception\ParamMissing;
use okapi\core\Okapi;
use okapi\core\Request\OkapiRequest;
use okapi\services\lists\ListsCommon;

class WebService
{
    public static function options()
    {
        return array(
            'min_auth_level' => 3
        );
    }

    public static function call(OkapiRequest $request)
    {
        ListsCommon::require_lists();
        $user_id = $request->token->user_id;

        // Required, so that other users' lists can be added later without changing what a
        // request means. For now only the user's own UUID is accepted.
        $owner_uuid = $request->get_parameter('owner_uuid');
        if ($owner_uuid === null || $owner_uuid === '')
            throw new ParamMissing('owner_uuid');
        $own_uuid = Db::select_value("
            select uuid
            from user
            where user_id = '".Db::escape_string($user_id)."'
        ");
        if (strcasecmp($owner_uuid, (string)$own_uuid) != 0)
            throw new InvalidParam('owner_uuid', "Only the user's own UUID is supported (the lists of other users may follow).");

        $lists = ListsCommon::get_lists($user_id);
        return Okapi::formatted_response($request, $lists);
    }
}
