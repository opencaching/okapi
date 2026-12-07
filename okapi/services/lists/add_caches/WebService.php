<?php

namespace okapi\services\lists\add_caches;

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
        $list_id = ListsCommon::own_list_id($request->get_parameter('list_id'), $request->token->user_id);
        $codes = ListsCommon::parse_codes($request->get_parameter('cache_codes'));

        // Like on the website, only caches the user can see go on a list: the ones OKAPI shows
        // (Available, Temporarily unavailable, Archived). Every code that is not added is reported
        // with its reason.
        $found = ListsCommon::find_caches($codes);
        $added = 0;
        $not_added = array();
        foreach ($codes as $code) {
            if (!isset($found[$code])) {
                $not_added[] = array('code' => $code, 'reason' => 'unknown');
                continue;
            }
            list($cache_id, $visible) = $found[$code];
            if (!$visible) {
                $not_added[] = array('code' => $code, 'reason' => 'not_visible');
                continue;
            }
            $n = Db::execute("
                insert ignore into cache_list_items (cache_list_id, cache_id)
                values ('".Db::escape_string($list_id)."', '".Db::escape_string($cache_id)."')
            ");
            if ($n > 0)
                $added += $n;
            else
                $not_added[] = array('code' => $code, 'reason' => 'already_on_list');
        }

        $result = array('added_count' => $added, 'not_added' => $not_added);
        return Okapi::formatted_response($request, $result);
    }
}
