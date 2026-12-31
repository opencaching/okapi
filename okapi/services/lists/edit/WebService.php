<?php

namespace okapi\services\lists\edit;

use Exception;
use okapi\core\Db;
use okapi\core\Exception\BadRequest;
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
        $current = ListsCommon::get_list($user_id, $list_id);

        // Every parameter is optional; one that is left out keeps the list's current value.
        // An empty description removes the description.
        $name = $request->get_parameter('name');
        $description = $request->get_parameter('description');
        $status = $request->get_parameter('status');
        $password = $request->get_parameter('password');
        if ($name === null && $description === null && $status === null && $password === null)
            throw new BadRequest('Nothing to change: give at least one of name, description, status, password.');

        // Invalid requests: HTTP 400.
        $current_status = ListsCommon::parse_status($current['status']);
        $status = ($status === null) ? $current_status : ListsCommon::parse_status($status);
        $name = ($name === null) ? $current['name'] : trim($name);
        if ($description !== null)
            $description = ListsCommon::description_to_store($description, $request->get_parameter('description_format'));
        if ($password !== null && $password !== '' && $status != 0)
            throw new InvalidParam('password', 'Only private lists have a password.');

        # What the user can fix: success false, with a message per parameter, nothing saved.
        # The name is checked when it changes, and when a private list becomes public (a public
        # list needs a longer name). An unchanged name is not checked again otherwise: the
        # website may have accepted it, and it counts the length differently.

        $check_name = ($name !== $current['name'] || ($current_status == 0 && $status != 0));
        $langpref = $request->get_parameter('langpref');
        Okapi::gettext_domain_init(explode('|', $langpref ? $langpref : 'en'));
        try {
            $messages = array();
            if ($check_name) {
                $problem = ListsCommon::name_problem($name, $status, $user_id, $list_id);
                if ($problem !== null) $messages['name'] = $problem;
            }
            if ($password !== null) {
                $problem = ListsCommon::password_problem($password);
                if ($problem !== null) $messages['password'] = $problem;
            }
            Okapi::gettext_domain_restore();
        } catch (Exception $e) {
            Okapi::gettext_domain_restore();
            throw $e;
        }
        if (count($messages) > 0) {
            $result = array('success' => false, 'messages' => $messages, 'list' => $current);
            return Okapi::formatted_response($request, $result);
        }

        $set = array(
            "name = '".Db::escape_string($name)."'",
            "is_public = '".Db::escape_string($status)."'",
        );
        if ($description !== null)
            $set[] = "description = '".Db::escape_string($description)."'";
        // Like on the website, a list that becomes public loses its password.
        if ($status != 0)
            $set[] = "password = ''";
        elseif ($password !== null)
            $set[] = "password = '".Db::escape_string($password)."'";
        Db::execute("
            update cache_lists set ".implode(', ', $set)."
            where id = '".Db::escape_string($list_id)."'
        ");

        $result = array('success' => true, 'messages' => array(), 'list' => ListsCommon::get_list($user_id, $list_id));
        return Okapi::formatted_response($request, $result);
    }
}
