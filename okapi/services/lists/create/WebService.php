<?php

namespace okapi\services\lists\create;

use Exception;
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

        // Invalid requests: HTTP 400.
        $status = $request->get_parameter('status');
        $status = ($status === null) ? 0 : ListsCommon::parse_status($status);
        $name = $request->get_parameter('name');
        if ($name === null)
            throw new ParamMissing('name');
        $name = trim($name);
        $description = $request->get_parameter('description');
        $description = ($description === null) ? '' : ListsCommon::description_to_store($description, $request->get_parameter('description_format'));
        // The website keeps a password only for private lists (it lets others open the list).
        $password = $request->get_parameter('password');
        if ($password !== null && $password !== '' && $status != 0)
            throw new InvalidParam('password', 'Only private lists have a password.');
        $password = (string)$password;

        // What the user can fix: success false, with a message per parameter.
        $langpref = $request->get_parameter('langpref');
        Okapi::gettext_domain_init(explode('|', $langpref ? $langpref : 'en'));
        try {
            $messages = array();
            $problem = ListsCommon::name_problem($name, $status, $user_id);
            if ($problem !== null) $messages['name'] = $problem;
            $problem = ListsCommon::password_problem($password);
            if ($problem !== null) $messages['password'] = $problem;
            Okapi::gettext_domain_restore();
        } catch (Exception $e) {
            Okapi::gettext_domain_restore();
            throw $e;
        }
        if (count($messages) > 0) {
            $result = array('success' => false, 'messages' => $messages, 'list' => null);
            return Okapi::formatted_response($request, $result);
        }

        // uuid, date_created and last_modified are set by OCDE's triggers. description and password
        // are NOT NULL without a default.
        Db::execute("
            insert into cache_lists (user_id, name, is_public, description, password)
            values (
                '".Db::escape_string($user_id)."',
                '".Db::escape_string($name)."',
                '".Db::escape_string($status)."',
                '".Db::escape_string($description)."',
                '".Db::escape_string($password)."'
            )
        ");
        $list_id = (int)Db::last_insert_id();

        $result = array('success' => true, 'messages' => array(), 'list' => ListsCommon::get_list($user_id, $list_id));
        return Okapi::formatted_response($request, $result);
    }
}
