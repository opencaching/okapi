<?php

namespace okapi\services\lists\remove_caches;

use okapi\core\Db;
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
        $codes = ListsCommon::parse_codes($request->get_parameter('cache_codes'));

        // Every code that is not removed is reported with its reason. A cache on the list is
        // removed even if OKAPI no longer shows it (e.g. locked since it was added); one that is not
        // on the list and that OKAPI doesn't show is not_found, as if it didn't exist.
        $found = ListsCommon::find_caches($codes, $user_id);
        $removed = 0;
        $not_removed = array();
        foreach ($codes as $code) {
            if (!isset($found[$code])) {
                $not_removed[] = array('cache_code' => $code, 'reason' => 'not_found');
                continue;
            }
            $n = Db::execute("
                delete from cache_list_items
                where cache_list_id = '".Db::escape_string($list_id)."'
                  and cache_id = '".Db::escape_string($found[$code][0])."'
            ");
            if ($n > 0)
                $removed += $n;
            elseif ($found[$code][1])
                $not_removed[] = array('cache_code' => $code, 'reason' => 'not_on_list');
            else
                $not_removed[] = array('cache_code' => $code, 'reason' => 'not_found');
        }

        $result = array('removed_count' => $removed, 'not_removed' => $not_removed);
        return Okapi::formatted_response($request, $result);
    }
}
