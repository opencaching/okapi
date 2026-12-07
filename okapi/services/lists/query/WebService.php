<?php

namespace okapi\services\lists\query;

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
        $include_caches = $request->get_parameter('include_caches');
        $include_caches = ($include_caches === null) ? false : ListsCommon::parse_bool('include_caches', $include_caches);

        $list_ids = $request->get_parameter('list_ids');
        $list_ids = ($list_ids === null) ? null : ListsCommon::parse_list_ids($list_ids);

        $lists = ListsCommon::get_lists($request->token->user_id, $list_ids, $include_caches);
        return Okapi::formatted_response($request, $lists);
    }
}
