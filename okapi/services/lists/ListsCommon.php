<?php

namespace okapi\services\lists;

use okapi\core\Db;
use okapi\core\Exception\BadRequest;
use okapi\core\Exception\InvalidParam;
use okapi\Settings;

/**
 * Shared by the services/lists methods: the installation check, the ownership check, and the
 * rules the website applies to its own list form (htdocs/lib2/logic/cachelist.class.php).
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
            throw new InvalidParam('list_id', 'Missing.');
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

    /** list_status / status words and the website's visibility numbers (cache_lists.is_public). */
    private static $statuses = array('private' => 0, 'public' => 2, 'public_on_caches' => 3);

    /** The website's visibility number for a list_status word. */
    public static function parse_status($value)
    {
        if (!isset(self::$statuses[(string)$value]))
            throw new InvalidParam('list_status', "Must be 'private', 'public' or 'public_on_caches'.");
        return self::$statuses[(string)$value];
    }

    /** The list_status word for the website's visibility number. */
    public static function status_name($is_public)
    {
        $name = array_search((int)$is_public, self::$statuses, true);
        return ($name === false) ? 'private' : $name;
    }

    public static function parse_bool($name, $value)
    {
        if (in_array($value, array('true', '1'), true)) return true;
        if (in_array($value, array('false', '0'), true)) return false;
        throw new InvalidParam($name, "Must be 'true' or 'false'.");
    }

    /**
     * The website's name rules: not empty, at most 80 characters, unique among the user's lists,
     * and at least 10 characters for a public list.
     */
    public static function check_name($name, $status, $user_id, $except_list_id = 0)
    {
        if ($name === '')
            throw new InvalidParam('list_name', 'Must not be empty.');
        if (mb_strlen($name, 'UTF-8') > 80)
            throw new InvalidParam('list_name', 'At most 80 characters.');
        if ($status >= 2 && mb_strlen($name, 'UTF-8') < 10)
            throw new InvalidParam('list_name', 'A public list needs a name of at least 10 characters.');
        $other = Db::select_value("
            select id
            from cache_lists
            where user_id = '".Db::escape_string($user_id)."'
              and id <> '".Db::escape_string($except_list_id)."'
              and name = '".Db::escape_string($name)."'
        ");
        if ($other)
            throw new InvalidParam('list_name', 'You already have a list with this name.');
    }

    /**
     * list_description is plain text. The website stores list descriptions as (purified) HTML,
     * so the text is escaped and its line breaks become <br />.
     */
    public static function description_html($text)
    {
        $text = str_replace(array("\r\n", "\r"), "\n", trim($text));
        return nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), true);
    }

    /** True if the HTML has no formatting beyond paragraphs and line breaks (what description_html writes). */
    public static function is_simple_description($html)
    {
        $rest = preg_replace('~<\s*(/?p|br\s*/?)\s*>~i', '', $html);
        return strpos($rest, '<') === false;
    }

    /** The plain text of a stored description (the reverse of description_html for simple ones). */
    public static function description_text($html)
    {
        $text = str_replace(array("\r\n", "\r"), "\n", $html);
        $text = preg_replace('~<\s*br\s*/?\s*>\n?~i', "\n", $text);
        $text = preg_replace('~<\s*/p\s*>\s*<\s*p\s*>~i', "\n\n", $text);
        $text = strip_tags($text);
        return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public static function check_password($password)
    {
        if (mb_strlen($password, 'UTF-8') > 80)
            throw new InvalidParam('list_password', 'At most 80 characters.');
        return $password;
    }

    /** Pipe-separated cache codes: at least one, at most MAX_CODES, duplicates dropped. */
    public static function parse_codes($cache_codes)
    {
        if ($cache_codes === null || $cache_codes === '')
            throw new InvalidParam('cache_codes', 'Missing.');
        $codes = array_values(array_unique(array_filter(array_map(function ($c) { return strtoupper(trim($c)); }, explode('|', $cache_codes)), 'strlen')));
        if (count($codes) == 0)
            throw new InvalidParam('cache_codes', 'Missing.');
        if (count($codes) > self::MAX_CODES)
            throw new InvalidParam('cache_codes', 'At most '.self::MAX_CODES.' cache codes per request.');
        return $codes;
    }

    /**
     * code => array(cache_id, visible) for the codes that exist; visible = a status OKAPI shows
     * (Available, Temporarily unavailable, Archived). Looked up separately because OCDE's triggers
     * on cache_list_items write to caches, and MySQL refuses that inside a statement that reads
     * caches (error 1442).
     */
    public static function find_caches($codes)
    {
        $rs = Db::query("
            select wp_oc, cache_id, status
            from caches
            where wp_oc in ('".implode("','", array_map('\okapi\core\Db::escape_string', $codes))."')
        ");
        $found = array();
        while ($row = Db::fetch_assoc($rs))
            $found[strtoupper($row['wp_oc'])] = array((int)$row['cache_id'], in_array($row['status'], array(1, 2, 3)));
        return $found;
    }

    /** list_ids of services/lists/query: pipe-separated numbers. */
    public static function parse_list_ids($list_ids)
    {
        $ids = array_values(array_unique(array_filter(array_map('trim', explode('|', $list_ids)), 'strlen')));
        if (count($ids) == 0)
            throw new InvalidParam('list_ids', 'Missing.');
        if (count($ids) > self::MAX_CODES)
            throw new InvalidParam('list_ids', 'At most '.self::MAX_CODES.' list ids per request.');
        foreach ($ids as $id)
            if (!ctype_digit($id))
                throw new InvalidParam('list_ids', 'Must be numbers separated by |.');
        return array_map('intval', $ids);
    }

    /** OKAPI's date format (ISO 8601 with the offset) for a DATETIME of the database, or null. */
    private static function iso_date($value)
    {
        return ($value === null || $value === '') ? null : date('c', strtotime($value));
    }

    /**
     * The user's lists in the structure of services/lists/query (all of them, or the ones in $only_ids).
     * $with_caches adds the codes of the caches on each list.
     */
    public static function get_lists($user_id, $only_ids = null, $with_caches = false)
    {
        $rs = Db::query("
            select
                cl.id, cl.name, cl.description, cl.is_public, cl.password,
                cl.date_created, cl.last_modified, cl.last_added,
                (select count(*) from cache_list_items cli where cli.cache_list_id = cl.id) as caches_count,
                (select count(*) from cache_list_watches clw where clw.cache_list_id = cl.id) as watches_count,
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
                'description' => self::description_text($row['description']),
                'description_html' => $row['description'],
                'status' => self::status_name($row['is_public']),
                'password' => $row['is_public'] == 0 ? $row['password'] : '',
                'is_watched' => $row['watched_by_me'] > 0,
                'date_created' => self::iso_date($row['date_created']),
                'last_modified' => self::iso_date($row['last_modified']),
                'last_added' => self::iso_date($row['last_added']),
                'caches_count' => (int)$row['caches_count'],
                'watches_count' => (int)$row['watches_count'],
            );
        }
        if ($with_caches && count($lists) > 0)
        {
            $ids = array_map(function ($l) { return $l['id']; }, $lists);
            $rs = Db::query("
                select cli.cache_list_id, c.wp_oc
                from cache_list_items cli
                join caches c on c.cache_id = cli.cache_id
                where cli.cache_list_id in ('".implode("','", array_map('intval', $ids))."')
                order by c.wp_oc
            ");
            $codes = array();
            while ($row = Db::fetch_assoc($rs))
                $codes[$row['cache_list_id']][] = $row['wp_oc'];
            foreach ($lists as &$list)
                $list['cache_codes'] = isset($codes[$list['id']]) ? $codes[$list['id']] : array();
            unset($list);
        }
        return $lists;
    }
}
