<?php

namespace okapi\services\lists\mark;

use okapi\core\Db;
use okapi\core\Exception\InvalidParam;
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
        $list_id = ListsCommon::own_list_id($request->get_parameter('list_id'), $user_id);

        $watched = $request->get_parameter('watched');
        if ($watched === null) $watched = 'unchanged';
        if (!in_array($watched, array('true', 'false', 'unchanged'), true))
            throw new InvalidParam('watched', "Must be 'true', 'false' or 'unchanged'.");
        if ($watched === 'true') {
            Db::execute("
                insert ignore into cache_list_watches (cache_list_id, user_id)
                values ('".Db::escape_string($list_id)."', '".Db::escape_string($user_id)."')
            ");
        } elseif ($watched === 'false') {
            Db::execute("
                delete from cache_list_watches
                where cache_list_id = '".Db::escape_string($list_id)."'
                  and user_id = '".Db::escape_string($user_id)."'
            ");
        }

        $result = array('success' => true);
        return Okapi::formatted_response($request, $result);
    }
}
