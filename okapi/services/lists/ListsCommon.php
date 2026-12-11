<?php

namespace okapi\services\lists;

use okapi\core\Db;
use okapi\core\Exception\BadRequest;
use okapi\core\Exception\InvalidParam;
use okapi\core\Exception\ParamMissing;
use okapi\services\logs\LogsCommon;
use okapi\Settings;

/**
 * Shared by the services/lists methods: the installation check, the ownership check, and the
 * rules the website applies to its own list form (htdocs/lib2/logic/cachelist.class.php,
 * htdocs/mylists.php).
 */
class ListsCommon
{
    const MAX_CODES = 500;

    public static function require_lists()
    {
        if (Settings::get('OC_BRANCH') != 'oc.de')
            throw new BadRequest('This method is not supported in this OKAPI installation. See the has_lists field in services/apisrv/installation method.');
    }

    /** The list's id, after checking that it is a number and belongs to the user. */
    public static function own_list_id($list_id, $user_id)
    {
        if ($list_id === null || $list_id === '')
            throw new ParamMissing('list_id');
        if (!ctype_digit((string)$list_id))
            throw new InvalidParam('list_id', 'Must be a number.');
        $found = Db::select_value("
            select id
            from cache_lists
            where id = '".Db::escape_string($list_id)."'
              and user_id = '".Db::escape_string($user_id)."'
        ");
        if (!$found)
            throw new InvalidParam('list_id', 'The specified list does not exist or does not belong to you.');
        return (int)$found;
    }

    /** status words and the website's visibility numbers (cache_lists.is_public). */
    private static $statuses = array('private' => 0, 'public' => 2, 'public_on_caches' => 3);

    /** The website's visibility number for a status word. */
    public static function parse_status($value)
    {
        if (!isset(self::$statuses[(string)$value]))
            throw new InvalidParam('status', "Must be 'private', 'public' or 'public_on_caches'.");
        return self::$statuses[(string)$value];
    }

    /** The status word for the website's visibility number. */
    public static function status_name($is_public)
    {
        $name = array_search((int)$is_public, self::$statuses, true);
        return ($name === false) ? 'private' : $name;
    }

    /**
     * The website's name rules: not empty, at most 80 characters, unique among the user's lists,
     * and at least 10 characters for a public list. Returns the problem as a message for the
     * user, or null.
     */
    public static function name_problem($name, $status, $user_id, $except_list_id = 0)
    {
        if ($name === '')
            return _('The list needs a name.');
        if (mb_strlen($name, 'UTF-8') > 80)
            return sprintf(_('The name must not be longer than %d characters.'), 80);
        if ($status >= 2 && mb_strlen($name, 'UTF-8') < 10)
            return sprintf(_('A public list needs a name of at least %d characters.'), 10);
        $other = Db::select_value("
            select id
            from cache_lists
            where user_id = '".Db::escape_string($user_id)."'
              and id <> '".Db::escape_string($except_list_id)."'
              and name = '".Db::escape_string($name)."'
        ");
        if ($other)
            return _('You already have a list with this name.');
        return null;
    }

    /** The password's problem as a message for the user, or null. */
    public static function password_problem($password)
    {
        if (mb_strlen($password, 'UTF-8') > 80)
            return sprintf(_('The password must not be longer than %d characters.'), 80);
        return null;
    }

    /**
     * The description to store, from the description and description_format parameters: HTML as
     * the website keeps it, purified like the website's list form and like log comments.
     */
    public static function description_to_store($description, $format)
    {
        if ($format === null || $format === '')
            throw new ParamMissing('description_format');
        if (!in_array($format, array('html', 'plaintext'), true))
            throw new InvalidParam('description_format', "Must be 'html' or 'plaintext'.");
        if (trim($description) === '')
            return '';
        list($html, $unused) = LogsCommon::process_comment(trim($description), $format);
        return $html;
    }

    /** Pipe-separated cache codes: at least one, at most MAX_CODES, duplicates dropped. */
    public static function parse_codes($cache_codes)
    {
        if ($cache_codes === null || $cache_codes === '')
            throw new ParamMissing('cache_codes');
        $codes = array_values(array_unique(array_filter(array_map(function ($c) { return strtoupper(trim($c)); }, explode('|', $cache_codes)), 'strlen')));
        if (count($codes) == 0)
            throw new ParamMissing('cache_codes');
        if (count($codes) > self::MAX_CODES)
            throw new InvalidParam('cache_codes', 'At most '.self::MAX_CODES.' cache codes per request.');
        return $codes;
    }

    /**
     * code => array(cache_id, visible) for the codes that exist. visible = OKAPI shows the cache
     * to this user: Available, Temporarily unavailable, Archived, and the user's own unpublished
     * caches. Looked up separately because OCDE's triggers on cache_list_items write to caches,
     * and MySQL refuses that inside a statement that reads caches (error 1442).
     */
    public static function find_caches($codes, $user_id)
    {
        $rs = Db::query("
            select wp_oc, cache_id, status, user_id
            from caches
            where wp_oc in ('".implode("','", array_map('\okapi\core\Db::escape_string', $codes))."')
        ");
        $found = array();
        while ($row = Db::fetch_assoc($rs)) {
            $visible = in_array($row['status'], array(1, 2, 3))
                || ($row['status'] == 5 && $row['user_id'] == $user_id);
            $found[strtoupper($row['wp_oc'])] = array((int)$row['cache_id'], $visible);
        }
        return $found;
    }

    /** OKAPI's date format (ISO 8601 with the offset) for a DATETIME of the database, or null. */
    private static function iso_date($value)
    {
        return ($value === null || $value === '') ? null : date('c', strtotime($value));
    }

    /** The user's lists in the structure of services/lists/query (all of them, or the ones in $only_ids). */
    public static function get_lists($user_id, $only_ids = null)
    {
        $rs = Db::query("
            select
                cl.id, cl.name, cl.description, cl.is_public, cl.password,
                cl.date_created, cl.last_modified, cl.last_added,
                (select count(*) from cache_list_items cli where cli.cache_list_id = cl.id) as caches_count,
                (select count(*) from cache_list_watches clw where clw.cache_list_id = cl.id) as watchers,
                (select count(*) from cache_list_watches clw where clw.cache_list_id = cl.id
                    and clw.user_id = '".Db::escape_string($user_id)."') as watched_by_me
            from cache_lists cl
            where cl.user_id = '".Db::escape_string($user_id)."'
            ".($only_ids !== null ? "and cl.id in ('".implode("','", array_map('intval', (array)$only_ids))."')" : "")."
            order by cl.name
        ");
        $owner = Db::select_row("
            select uuid, username
            from user
            where user_id = '".Db::escape_string($user_id)."'
        ");
        $owner = array(
            'uuid' => $owner['uuid'],
            'username' => $owner['username'],
            'profile_url' => Settings::get('SITE_URL')."viewprofile.php?userid=".$user_id,
        );
        $lists = array();
        while ($row = Db::fetch_assoc($rs))
        {
            $lists[] = array(
                'id' => (int)$row['id'],
                'name' => $row['name'],
                'url' => Settings::get('SITE_URL')."cachelist.php?id=".$row['id'],
                'owner' => $owner,
                'description' => $row['description'],
                'status' => self::status_name($row['is_public']),
                'password' => $row['is_public'] == 0 ? $row['password'] : '',
                'is_watched' => $row['watched_by_me'] > 0,
                'date_created' => self::iso_date($row['date_created']),
                'last_modified' => self::iso_date($row['last_modified']),
                'last_added' => self::iso_date($row['last_added']),
                'caches_count' => (int)$row['caches_count'],
                'watchers' => (int)$row['watchers'],
            );
        }
        return $lists;
    }

    /** One list in the structure of services/lists/query. */
    public static function get_list($user_id, $list_id)
    {
        $lists = self::get_lists($user_id, array($list_id));
        return $lists[0];
    }
}
