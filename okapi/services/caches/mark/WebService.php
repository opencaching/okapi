<?php

namespace okapi\services\caches\mark;

use okapi\core\Db;
use okapi\core\Exception\InvalidParam;
use okapi\core\Exception\ParamMissing;
use okapi\core\Okapi;
use okapi\core\OkapiServiceRunner;
use okapi\core\Request\OkapiInternalRequest;
use okapi\core\Request\OkapiRequest;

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
        # User is already verified (via OAuth), but we need to verify the cache
        # code. We will simply call a geocache method on it - this will also throw
        # a proper exception if it doesn't exist. But first, if marks are only to
        # be removed, we look for a cache which has such a mark of the user. This
        # way they can also be removed if the cache is not accessible via OKAPI.

        $cache_code = $request->get_parameter('cache_code');
        if ($cache_code == null)
            throw new ParamMissing('cache_code');

        $geocache = null;
        $watched = $request->get_parameter('watched');
        $ignored = $request->get_parameter('ignored');
        if (!array_diff(array($watched, $ignored), array('false', 'unchanged', '')))
        {
            # The code must match exactly, as in the geocache method, hence
            # "binary". The first condition is there to use the index.

            $user_id = Db::escape_string($request->token->user_id);
            $geocache = Db::select_row("
                select c.cache_id as internal_id
                from caches c
                where
                    c.wp_oc = '".Db::escape_string($cache_code)."'
                    and binary c.wp_oc = '".Db::escape_string($cache_code)."'
                    and (
                        ".(($watched == 'false') ? "true" : "false")." and exists (
                            select 1 from cache_watches cw
                            where cw.cache_id = c.cache_id and cw.user_id = '".$user_id."'
                        )
                        or ".(($ignored == 'false') ? "true" : "false")." and exists (
                            select 1 from cache_ignore ci
                            where ci.cache_id = c.cache_id and ci.user_id = '".$user_id."'
                        )
                    )
            ");
        }
        if (!$geocache)
            $geocache = OkapiServiceRunner::call('services/caches/geocache',
                new OkapiInternalRequest($request->consumer, $request->token, array(
                    'cache_code' => $cache_code, 'fields' => 'internal_id')));

        # watched

        if ($tmp = $request->get_parameter('watched'))
        {
            if (!in_array($tmp, array('true', 'false', 'unchanged')))
                throw new InvalidParam('watched', $tmp);
            if ($tmp == 'true')
                Db::execute("
                    insert ignore into cache_watches (cache_id, user_id)
                    values (
                        '".Db::escape_string($geocache['internal_id'])."',
                        '".Db::escape_string($request->token->user_id)."'
                    );
                ");
            elseif ($tmp == 'false')
                Db::execute("
                    delete from cache_watches
                    where
                        cache_id = '".Db::escape_string($geocache['internal_id'])."'
                        and user_id = '".Db::escape_string($request->token->user_id)."';
                ");
        }

        # ignored

        if ($tmp = $request->get_parameter('ignored'))
        {
            if (!in_array($tmp, array('true', 'false', 'unchanged')))
                throw new InvalidParam('ignored', $tmp);
            if ($tmp == 'true')
                Db::execute("
                    insert ignore into cache_ignore (cache_id, user_id)
                    values (
                        '".Db::escape_string($geocache['internal_id'])."',
                        '".Db::escape_string($request->token->user_id)."'
                    );
                ");
            elseif ($tmp == 'false')
                Db::execute("
                    delete from cache_ignore
                    where
                        cache_id = '".Db::escape_string($geocache['internal_id'])."'
                        and user_id = '".Db::escape_string($request->token->user_id)."'
                ");
        }

        $result = array(
            'success' => true,
        );
        return Okapi::formatted_response($request, $result);
    }
}
