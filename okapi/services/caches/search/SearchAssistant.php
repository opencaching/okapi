<?php

namespace okapi\services\caches\search;

use Exception;
use okapi\core\Db;
use okapi\core\Exception\BadRequest;
use okapi\core\Exception\InvalidParam;
use okapi\core\Okapi;
use okapi\core\OkapiServiceRunner;
use okapi\core\Request\OkapiInternalRequest;
use okapi\core\Request\OkapiRequest;
use okapi\Settings;

class SearchAssistant
{
    /**
     * Current request issued by the client.
     */
    private $request; /* @var OkapiRequest */

    /**
     * Initializes an object with a content of the client request.
     * (The request should contain common geocache search parameters.)
     */
    public function __construct(OkapiRequest $request)
    {
        $this->request = $request;
        $this->longitude_expr = NULL;
        $this->latitude_expr = NULL;
        $this->location_extra_sql = NULL;
        $this->search_params = NULL;
    }

    /**
     * This member holds a dictionary, which is used to build SQL query. For details,
     * see documentation of get_search_params() and prepare_common_search_params()
     */
    private $search_params;

    /**
     * True if the search is limited to cache lists of the user (list_ids): it has no maximum offset then.
     */
    private $own_lists_only = false;

    /**
     * This function returns a dictionary of the following structure:
     *
     *  - "where_conds" - list of additional WHERE conditions to be ANDed
     *    to the rest of your SQL query,
     *  - "offset" - value of the offset parameter to be used in the LIMIT clause,
     *  - "limit" - value of the limit parameter to be used in the LIMIT clause,
     *  - "order_by" - list of order by clauses to be included in the "order by"
     *    SQL clause,
     *  - "extra_tables" - extra tables to be included in the FROM clause.
     *  - "extra_joins" - extra join statements to be included
     *
     * The dictionary is initalized by the call to prepare_common_search_params(),
     * and may be further altered before an actual SQL execution, performed usually
     * by get_common_search_result().
     *
     * If you alter the results, make sure to save them back to this class by calling
     * set_search_params().
     *
     * Important: YOU HAVE TO make sure that all options are properly sanitized
     * for SQL queries! I.e. they cannot contain unescaped user-supplied data.
     */
    public function get_search_params()
    {
        return $this->search_params;
    }

    /**
     * Set search params, a dictionary of the structure described in get_search_params().
     *
     * Important: YOU HAVE TO make sure that all options are properly sanitized
     * for SQL queries! I.e. they cannot contain unescaped user-supplied data.
     */
    public function set_search_params($search_params)
    {
        $this->search_params = $search_params;
    }

    /**
     * Load, parse and check common geocache search parameters (the ones
     * described in services/caches/search/all method) from $this->request.
     * Most cache search methods share a common set
     * of filtering parameters recognized by this method. It initalizes
     * search params, which can be further altered by calls to other methods
     * of this class, or outside of this class by a call to get_search_params();
     *
     * This method doesn't return anything. See get_search_params method.
     */
    public function prepare_common_search_params()
    {
        $where_conds = array('true');
        $extra_tables = array();
        $extra_joins = array();

        # At the beginning we have to set up some "magic e$Xpressions".
        # We will use them to make our query run on both OCPL and OCDE databases.

        if (Settings::get('OC_BRANCH') == 'oc.pl')
        {
            # OCPL's 'caches' table contains some fields which OCDE's does not
            # (topratings, founds, notfounds, last_found, votes, score). If
            # we're being run on OCPL installation, we will simply use them.

            $X_TOPRATINGS = 'caches.topratings';
            $X_FOUNDS = 'caches.founds';
            $X_NOTFOUNDS = 'caches.notfounds';
            $X_LAST_FOUND = 'caches.last_found';
            $X_VOTES = 'caches.votes';
            $X_SCORE = 'caches.score';
        }
        else
        {
            # OCDE holds this data in a separate table. Additionally, OCDE
            # does not provide a rating system (votes and score fields).
            # If we're being run on OCDE database, we will include this
            # additional table in our query and we will map the field
            # expressions to approriate places.

            # stat_caches entries are optional, therefore we must do a left join:
            $extra_joins[] = 'left join stat_caches on stat_caches.cache_id = caches.cache_id';

            $X_TOPRATINGS = 'ifnull(stat_caches.toprating,0)';
            $X_FOUNDS = 'ifnull(stat_caches.found,0)';
            $X_NOTFOUNDS = 'ifnull(stat_caches.notfound,0)';
            $X_LAST_FOUND = 'ifnull(stat_caches.last_found,0)';
            $X_VOTES = '0'; // no support for ratings
            $X_SCORE = '0'; // no support for ratings
        }

        #
        # type
        #

        if ($tmp = $this->request->get_parameter('type'))
        {
            $operator = "in";
            if ($tmp[0] == '-')
            {
                $tmp = substr($tmp, 1);
                $operator = "not in";
            }
            $types = array();
            foreach (explode("|", $tmp) as $name)
            {
                if (!Okapi::is_local_cachetype($name)) {
                    # Cache types not supported by THIS OC installation are accepted,
                    # but will no match any caches. We translate them to a dummy ID.

                    $types[] = -999;
                } else {
                    $id = Okapi::cache_type_name2id($name);
                    $types[] = $id;
                }
                foreach (Okapi::reverse_map_cache_type($name) as $mapped_type)
                    $types[] = Okapi::cache_type_name2id($mapped_type);
            }
            if (count($types) > 0)
                $where_conds[] = "caches.type $operator ('".implode("','", array_map('\okapi\core\Db::escape_string', $types))."')";
            else if ($operator == "in")
                $where_conds[] = "false";
        }

        #
        # size2
        #

        if ($tmp = $this->request->get_parameter('size2'))
        {
            $operator = "in";
            if ($tmp[0] == '-')
            {
                $tmp = substr($tmp, 1);
                $operator = "not in";
            }
            $sizes  = array();
            foreach (explode("|", $tmp) as $name)
            {
                try
                {
                    $id = Okapi::cache_size2_to_sizeid($name);
                    $sizes[] = $id;
                }
                catch (Exception $e)
                {
                    throw new InvalidParam('size2', "'$name' is not a valid cache size.");
                }
            }
            if (count($sizes) > 0)
                $where_conds[] = "caches.size $operator ('".implode("','", array_map('\okapi\core\Db::escape_string', $sizes))."')";
            else if ($operator == "in")
                $where_conds[] = "false";
        }

        #
        # status - filter by status codes
        #

        $tmp = $this->request->get_parameter('status');
        if ($tmp == null) $tmp = "Available";
        $codes = array();
        $own_unpublished = false;
        foreach (explode("|", $tmp) as $name)
        {
            if ($name == 'Unpublished')
            {
                # Only ever the caller's own caches, as in services/caches/geocaches.
                if ($this->request->token == null)
                    throw new InvalidParam('status', "'Unpublished' might be used only for requests signed with an Access Token.");
                $own_unpublished = true;
                continue;
            }
            try
            {
                $codes[] = Okapi::cache_status_name2id($name);
            }
            catch (Exception $e)
            {
                throw new InvalidParam('status', "'$name' is not a valid cache status.");
            }
        }
        $status_conds = array();
        if ($codes)
            $status_conds[] = "caches.status in ('".implode("','", array_map('\okapi\core\Db::escape_string', $codes))."')";
        if ($own_unpublished)
            $status_conds[] = "(caches.status = 5 and caches.user_id = '".Db::escape_string($this->request->token->user_id)."')";
        $where_conds[] = "(".implode(" or ", $status_conds).")";

        #
        # owner_uuid
        #

        if ($tmp = $this->request->get_parameter('owner_uuid'))
        {
            $operator = "in";
            if ($tmp[0] == '-')
            {
                $tmp = substr($tmp, 1);
                $operator = "not in";
            }

            $user_ids = $this->get_internal_user_ids($tmp, 'owner_uuid', false);

            if (!empty($user_ids)) {
                $where_conds[] = "caches.user_id $operator ('".implode("','", array_map('\okapi\core\Db::escape_string', $user_ids))."')";
            } elseif ($operator == "in") {
                $where_conds[] = "false";
            }
        }

        #
        # terrain, difficulty, size, rating - these are similar, we'll do them in a loop
        #

        foreach (array('terrain', 'difficulty', 'size', 'rating') as $param_name)
        {
            if ($tmp = $this->request->get_parameter($param_name))
            {
                # Note:
                # If searching for float terrain or difficulty values is enabled (e.g. 2.5-4),
                # $min and $max need to be passed through Db::float_sql; see issue #536.

                if (!preg_match("/^[1-5]-[1-5](\|X)?$/", $tmp))
                    throw new InvalidParam($param_name, "'$tmp'");
                list($min, $max) = explode("-", $tmp);
                if (strpos($max, "|X") !== false)
                {
                    $max = $max[0];
                    $allow_null = true;
                } else {
                    $allow_null = false;
                }
                if ($min > $max)
                    throw new InvalidParam($param_name, "'$tmp'");
                switch ($param_name)
                {
                    case 'terrain':
                        if ($allow_null)
                            throw new InvalidParam($param_name, "The '|X' suffix is not allowed here.");
                        if (($min == 1) && ($max == 5)) {
                            /* no extra condition necessary */
                        } else {
                            $where_conds[] = "caches.terrain between 2*$min and 2*$max";
                        }
                        break;
                    case 'difficulty':
                        if ($allow_null)
                            throw new InvalidParam($param_name, "The '|X' suffix is not allowed here.");
                        if (($min == 1) && ($max == 5)) {
                            /* no extra condition necessary */
                        } else {
                            $where_conds[] = "caches.difficulty between 2*$min and 2*$max";
                        }
                        break;
                    case 'size':
                        # Deprecated. Leave it for backward-compatibility. See issue 155.
                        if (($min == 1) && ($max == 5) && $allow_null) {
                            # No extra condition necessary ('other' caches will be
                            # included).
                        } else {
                            # 'other' size caches will NOT be included (user must use the
                            # 'size2' parameter to search these). 'nano' caches will be
                            # included whenever 'micro' caches are included ($min=1).
                            $where_conds[] = "(caches.size between $min+1 and $max+1)".
                                ($allow_null ? " or caches.size=7" : "").
                                (($min == 1) ? " or caches.size=8" : "");
                        }
                        break;
                    case 'rating':
                        if (Settings::get('OC_BRANCH') == 'oc.pl')
                        {
                            if (($min == 1) && ($max == 5) && $allow_null) {
                                /* no extra condition necessary */
                            } else {
                                # See also Okapi::decode_geocache_rating()
                                $divisors = array(-999, -1.0, 0.1, 1.4, 2.2, 999);
                                $min = Db::float_sql($divisors[$min - 1]);
                                $max = Db::float_sql($divisors[$max]);
                                $where_conds[] = "($X_SCORE >= $min and $X_SCORE < $max and $X_VOTES >= 3)".
                                    ($allow_null ? " or ($X_VOTES < 3)" : "");
                            }
                        }
                        else
                        {
                            # OCDE does not support rating. We will ignore this parameter.
                        }
                        break;
                }
            }
        }

        #
        # min_rcmds
        #

        if ($tmp = $this->request->get_parameter('min_rcmds'))
        {
            if ($tmp[strlen($tmp) - 1] == '%')
            {
                $tmp = substr($tmp, 0, strlen($tmp) - 1);
                if (!is_numeric($tmp))
                    throw new InvalidParam('min_rcmds', "'$tmp'");
                $tmp = intval($tmp);
                if ($tmp > 100 || $tmp < 0)
                    throw new InvalidParam('min_rcmds', "'$tmp'");
                $tmp = floatval($tmp) / 100.0;
                $where_conds[] = "$X_TOPRATINGS >= $X_FOUNDS * ".Db::float_sql($tmp);
                $where_conds[] = "$X_FOUNDS > 0";
            }
            else
            {
                if (!is_numeric($tmp))
                    throw new InvalidParam('min_rcmds', "'$tmp'");
                $where_conds[] = "$X_TOPRATINGS >= ".Db::float_sql($tmp);
            }
        }

        #
        # min_founds
        #

        if ($tmp = $this->request->get_parameter('min_founds'))
        {
            if (!is_numeric($tmp))
                throw new InvalidParam('min_founds', "'$tmp'");
            $where_conds[] = "$X_FOUNDS >= '".Db::escape_string($tmp)."'";
        }

        #
        # max_founds
        # may be '0' for FTF hunts
        #

        if (!is_null($tmp = $this->request->get_parameter('max_founds')))
        {
            if (!is_numeric($tmp))
                throw new InvalidParam('max_founds', "'$tmp'");
            $where_conds[] = "$X_FOUNDS <= '".Db::escape_string($tmp)."'";
        }

        #
        # modified_since
        #

        if ($tmp = $this->request->get_parameter('modified_since'))
        {
            $timestamp = strtotime($tmp);
            if ($timestamp)
                $where_conds[] = "unix_timestamp(caches.last_modified) > '".Db::escape_string($timestamp)."'";
            else
                throw new InvalidParam('modified_since', "'$tmp' is not in a valid format or is not a valid date.");
        }

        #
        # found_status
        #

        if ($tmp = $this->request->get_parameter('found_status'))
        {
            if ($this->request->token == null)
                throw new InvalidParam('found_status', "Might be used only for requests signed with an Access Token.");
            if (!in_array($tmp, array('found_only', 'notfound_only', 'either')))
                throw new InvalidParam('found_status', "'$tmp'");
            if ($tmp != 'either')
            {
                $operator = ($tmp == 'found_only') ? "in" : "not in";
                if (Settings::get('USE_SQL_SUBQUERIES')) {
                    $found_cache_subquery = self::get_found_cache_ids_subquery(array($this->request->token->user_id));
                    $where_conds[] = "caches.cache_id $operator (".$found_cache_subquery.")";
                } else {
                    $found_cache_ids = self::get_found_cache_ids(array($this->request->token->user_id));
                    if (count($found_cache_ids) > 0)
                        $where_conds[] = "caches.cache_id $operator ('".implode("','", array_map('\okapi\core\Db::escape_string', $found_cache_ids))."')";
                    else if ($operator == 'in')
                        $where_conds[] = "false";
                }
            }
        }

        #
        # found_by
        #

        $this->apply_found_by_filter($where_conds);

        #
        # not_found_by
        #

        $this->apply_found_by_filter($where_conds, true);

        #
        # recommended_only
        #

        if ($tmp = $this->request->get_parameter('recommended_only'))
        {
            if ($this->request->token == null)
                throw new InvalidParam('recommended_only', "Might be used only for requests signed with an Access Token.");
            if (!in_array($tmp, array('true', 'false')))
                throw new InvalidParam('recommended_only', "'$tmp'");
            $where_conds[] = self::get_recommended_by_sql([$this->request->token->user_id]);
        }

        #
        # recommended_by
        #

        if ($tmp = $this->request->get_parameter('recommended_by'))
        {
            $internal_user_ids = $this->get_internal_user_ids($tmp, 'recommended_by');
            $where_conds[] = self::get_recommended_by_sql($internal_user_ids);
        }

        #
        # watched_only
        #

        if ($tmp = $this->request->get_parameter('watched_only'))
        {
            if ($this->request->token == null)
                throw new InvalidParam('watched_only', "Might be used only for requests signed with an Access Token.");
            if (!in_array($tmp, array('true', 'false')))
                throw new InvalidParam('watched_only', "'$tmp'");
            if ($tmp == 'true')
            {
                $watched_cache_ids = Db::select_column("
                    select cache_id
                    from cache_watches
                    where user_id = '".Db::escape_string($this->request->token->user_id)."'
                ");
                if (Settings::get('OC_BRANCH') == 'oc.de')
                {
                    $watched_cache_ids = array_merge($watched_cache_ids, Db::select_column("
                        select cache_id
                        from cache_list_items cli, cache_list_watches clw
                        where cli.cache_list_id = clw.cache_list_id
                        and clw.user_id = '".Db::escape_string($this->request->token->user_id)."'
                    "));
                }
                $where_conds[] = "caches.cache_id in ('".implode("','", array_map('\okapi\core\Db::escape_string', $watched_cache_ids))."')";
            }
        }

        #
        # exclude_ignored, ignored_status and not_ignored_by
        #

        # not_ignored_by is an experimental paramter for OCPL map.
        # It accepts a single user UUID.
        # See https://github.com/opencaching/okapi/issues/496.

        $ignored_status = 'either';
        if (Settings::get('OC_BRANCH') == 'oc.pl' && $this->request->consumer->key == 'facade') {
            if ($tmp = $this->request->get_parameter('not_ignored_by')) {
                $user  = OkapiServiceRunner::call("services/users/user", new OkapiInternalRequest(
                    $this->request->consumer, null, array('user_uuid' => $tmp, 'fields' => 'internal_id')));
                $user_internal_id = $user['internal_id'];
                $ignored_status = 'notignored_only';
                unset($user);
            }
        }

        if ($tmp = $this->request->get_parameter('exclude_ignored'))
        {
            if ($this->request->token == null)
                throw new InvalidParam('exclude_ignored', "Might be used only for requests signed with an Access Token.");
            if ($tmp == 'true')
                $ignored_status = 'notignored_only';
            elseif ($tmp != 'false')
                throw new InvalidParam('exclude_ignored', "'$tmp'");
            $user_internal_id = $this->request->token->user_id;
        }
        if ($tmp = $this->request->get_parameter('ignored_status'))
        {
            if ($this->request->token == null)
                throw new InvalidParam('ignored_status', "Might be used only for requests signed with an Access Token.");
            if (!in_array($tmp, array('ignored_only', 'notignored_only', 'either')))
                throw new InvalidParam('ignored_status', "'$tmp'");
            if ($tmp != 'either') {
                if ($tmp == 'ignored_only' && $ignored_status == 'notignored_only')
                    $ignored_status = 'none';
                else
                    $ignored_status = $tmp;
                }
            $user_internal_id = $this->request->token->user_id;
        }

        if ($ignored_status == 'none')
            $where_conds[] = 'false';
        elseif ($ignored_status != 'either')
        {
            $ignored_cache_ids_sql = "
                select cache_id
                from cache_ignore
                where user_id = '".Db::escape_string($user_internal_id)."'";

            $not = ($ignored_status == 'notignored_only' ? 'not' : '');
            if (Settings::get('USE_SQL_SUBQUERIES')) {
                $where_conds[] = "caches.cache_id ".$not." in (".$ignored_cache_ids_sql.")";
            } else {
                $ignored_cache_ids = Db::select_column($ignored_cache_ids_sql);
                $where_conds[] = "caches.cache_id ".$not." in ('".implode("','", array_map('\okapi\core\Db::escape_string', $ignored_cache_ids))."')";
            }
        }
        unset($user_internal_id);

        #
        # exclude_my_own
        #

        if ($tmp = $this->request->get_parameter('exclude_my_own'))
        {
            if ($this->request->token == null)
                throw new InvalidParam('exclude_my_own', "Might be used only for requests signed with an Access Token.");
            if (!in_array($tmp, array('true', 'false')))
                throw new InvalidParam('exclude_my_own', "'$tmp'");
            if ($tmp == 'true')
                $where_conds[] = "caches.user_id != '".Db::escape_string($this->request->token->user_id)."'";
        }

        #
        # name
        #

        if ($tmp = $this->request->get_parameter('name'))
        {
            if (strlen($tmp) > 100)
                throw new InvalidParam('name', "Maximum length of 'name' parameter is 100 characters");
            # "*" and "_" are the documented wildcards. A literal "%" (and the
            # escape character "\") must match themselves in LIKE.
            $tmp = str_replace("*", "%", str_replace(array("\\", "%"), array("\\\\", "\\%"), $tmp));
            $where_conds[] = "caches.name LIKE '".Db::escape_string($tmp)."'";
        }

        #
        # with_trackables_only
        #

        if ($tmp = $this->request->get_parameter('with_trackables_only'))
        {
            if (!in_array($tmp, array('true', 'false'), 1))
                throw new InvalidParam('with_trackables_only', "'$tmp'");
            if ($tmp == 'true')
            {
                $where_conds[] = "
                    caches.wp_oc in (
                        select distinct wp
                        from gk_item_waypoint
                    )
                ";
            }
        }

        #
        # ftf_hunter
        #

        if ($tmp = $this->request->get_parameter('ftf_hunter'))
        {
            if (!in_array($tmp, array('true', 'false'), 1))
                throw new InvalidParam('ftf_hunter', "'$tmp'");
            if ($tmp == 'true')
            {
                $where_conds[] = "$X_FOUNDS = 0";
            }
        }

        #
        # powertrail_only, powertrail_ids
        #

        $join_powertrails = false;
        if ($tmp = $this->request->get_parameter('powertrail_only'))
        {
            if ($tmp === 'true') {
                $join_powertrails = true;
            } elseif ($tmp === 'false') {
                $join_powertrails = false;
            } else {
                throw new InvalidParam('powertrail_only', "Boolean expected, '$tmp' found.");
            }
        }
        $powertrail_ids = $this->request->get_parameter('powertrail_ids');
        if ($powertrail_ids) {
            $join_powertrails = true;
            if ($this->request->consumer->key != "facade") {  # temporary diagnostics
                Okapi::log_diagnostics('P', $powertrail_ids, $this->request->consumer->key, 30, false);
            }
        }
        if ($join_powertrails) {
            if (Settings::get('OC_BRANCH') == 'oc.pl') {
                $extra_tables[] = "powerTrail_caches";
                $extra_tables[] = "PowerTrail";
                $where_conds[] = "powerTrail_caches.cacheId = caches.cache_id";
                $where_conds[] = "PowerTrail.id = powerTrail_caches.powerTrailId";
                $where_conds[] = 'PowerTrail.status = 1';
                if ($powertrail_ids) {
                    $where_conds[] = "PowerTrail.id in ('".implode(
                        "','", array_map('\okapi\core\Db::escape_string', explode("|", $powertrail_ids))
                    )."')";
                }
            } else {
                $where_conds[] = "0=1";
            }
        }
        unset($powertrail_ids, $join_powertrails);

        #
        # list_ids
        #

        $tmp = $this->request->get_parameter('list_ids');
        if ($tmp !== null)
        {
            # Caches on the given cache lists: the user's own lists and public lists of others.
            # Other ids are ignored (like those of inactive geopaths), so 0 or an empty value
            # gives an empty result, not all caches.

            $list_ids = array_filter(array_map('trim', explode('|', $tmp)), 'strlen');
            foreach ($list_ids as $id) {
                if (!ctype_digit($id))
                    throw new InvalidParam('list_ids', "Numbers separated by | expected, '$tmp' found.");
            }
            if (count($list_ids) > 500)
                throw new InvalidParam('list_ids', 'At most 500 list ids.');
            if (Settings::get('OC_BRANCH') == 'oc.de' && count($list_ids) > 0) {
                $user_id = $this->request->token ? $this->request->token->user_id : null;
                $where_conds[] = "caches.cache_id in (
                    select cli.cache_id
                    from cache_list_items cli, cache_lists cl
                    where
                        cl.id = cli.cache_list_id
                        and cl.id in ('".implode("','", array_map('\okapi\core\Db::escape_string', $list_ids))."')
                        and (
                            cl.is_public >= 2
                            ".($user_id !== null ? "or cl.user_id = '".Db::escape_string($user_id)."'" : "")."
                        )
                )";

                # A user's own lists return only what the user put on them, so such a search can be
                # paged to its end. Public lists of others stay below the general maximum.

                $this->own_lists_only = $user_id !== null && !Db::select_value("
                    select 1
                    from cache_lists
                    where
                        id in ('".implode("','", array_map('\okapi\core\Db::escape_string', $list_ids))."')
                        and is_public >= 2
                        and user_id != '".Db::escape_string($user_id)."'
                    limit 1
                ");
            } else {
                $where_conds[] = "0=1";
            }
        }

        #
        # set_and
        #

        if ($tmp = $this->request->get_parameter('set_and'))
        {
            # Check if the set exists.

            $exists = Db::select_value("
                select 1
                from okapi_search_sets
                where id = '".Db::escape_string($tmp)."'
            ");
            if (!$exists)
                throw new InvalidParam('set_and', "Couldn't find a set by given ID.");
            $extra_tables[] = "okapi_search_results osr_and";
            $where_conds[] = "osr_and.cache_id = caches.cache_id";
            $where_conds[] = "osr_and.set_id = '".Db::escape_string($tmp)."'";
        }

        #
        # limit
        #

        $limit = $this->request->get_parameter('limit');
        if ($limit == null) $limit = "100";
        if (!is_numeric($limit))
            throw new InvalidParam('limit', "'$limit'");
        if ($limit < 1 || (($limit > 500) && (!$this->request->skip_limits)))
            throw new InvalidParam(
                'limit',
                $this->request->skip_limits
                    ? "Cannot be lower than 1."
                    : "Has to be between 1 and 500."
            );

        #
        # offset
        #

        $offset = $this->request->get_parameter('offset');
        if ($offset == null) $offset = "0";
        if (!is_numeric($offset))
            throw new InvalidParam('offset', "'$offset'");
        $any_offset = $this->request->skip_limits || $this->own_lists_only;
        if (($offset + $limit > 500) && (!$any_offset))
            throw new BadRequest("The sum of offset and limit may not exceed 500.");
        if ($offset < 0 || (($offset > 499) && (!$any_offset)))
            throw new InvalidParam(
                'offset',
                $any_offset
                    ? "Cannot be lower than 0."
                    : "Has to be between 0 and 499."
            );

        #
        # order_by
        #

        $order_clauses = array();
        $order_by = $this->request->get_parameter('order_by');
        if ($order_by != null)
        {
            $order_by = explode('|', $order_by);
            foreach ($order_by as $field)
            {
                $dir = 'asc';
                if ($field[0] == '-')
                {
                    $dir = 'desc';
                    $field = substr($field, 1);
                }
                elseif ($field[0] == '+')
                    $field = substr($field, 1); # ignore leading "+"
                switch ($field)
                {
                    case 'code': $cl = "caches.wp_oc"; break;
                    case 'name': $cl = "caches.name"; break;
                    case 'founds': $cl = "$X_FOUNDS"; break;
                    case 'rcmds': $cl = "$X_TOPRATINGS"; break;
                    case 'rcmds%':
                        $cl = "$X_TOPRATINGS / if($X_FOUNDS = 0, 1, $X_FOUNDS)";
                        break;
                    case 'date_created': $cl = "caches.date_created"; break;
                    case 'date_hidden': $cl = "caches.date_hidden"; break;
                    default:
                        throw new InvalidParam('order_by', "Unsupported field '$field'");
                }
                $order_clauses[] = "($cl) $dir";
            }
        }

        # To avoid join errors, put each of the $where_conds in extra paranthesis.

        $tmp = array();
        foreach($where_conds as $cond)
            $tmp[] = "(".$cond.")";
        $where_conds = $tmp;
        unset($tmp);

        $ret_array = array(
            'where_conds' => $where_conds,
            'offset' => (int)$offset,
            'limit' => (int)$limit,
            'order_by' => $order_clauses,
            'caches_indexhint' => '',
            'extra_tables' => $extra_tables,
            'extra_joins' => $extra_joins,
        );

        if ($this->search_params === NULL)
        {
            $this->search_params = $ret_array;
        } else {
            $this->search_params = array_merge_recursive($this->search_params, $ret_array);
        }
    }

    private function apply_found_by_filter(&$where_conds, $is_exclude = false)
    {
        $param_name = $is_exclude ? 'not_found_by' : 'found_by';

        if ($tmp = $this->request->get_parameter($param_name))
        {
            $internal_user_ids = $this->get_internal_user_ids($tmp, $param_name);
            $operator = $is_exclude ? "not in" : "in";

            if (Settings::get('USE_SQL_SUBQUERIES')) {
                $found_cache_subquery = self::get_found_cache_ids_subquery($internal_user_ids);
                $where_conds[] = "caches.cache_id $operator (".$found_cache_subquery.")";
            } else {
                $found_cache_ids = self::get_found_cache_ids($internal_user_ids);
                $where_conds[] = "caches.cache_id $operator ('".implode("','", array_map('\okapi\core\Db::escape_string', $found_cache_ids))."')";
            }
        }
    }

    private function get_internal_user_ids($user_uuids, $param_name, $strict = true)
    {
        try {
            $users = OkapiServiceRunner::call("services/users/users", new OkapiInternalRequest(
                $this->request->consumer,
                null,
                array(
                    'user_uuids' => $user_uuids,
                    'fields' => 'internal_id'
                )
            ));
        } catch (InvalidParam $e) { # too many uuids
            throw new InvalidParam($param_name, $e->whats_wrong_about_it);
        }

        if (empty($users) || !is_array($users)) {
            if (!$strict) {
                return [];
            }
            throw new InvalidParam($param_name, "No valid users found for the given parameter.");
        }

        $user_uuids = explode("|", $user_uuids);

        $invalid_uuids = [];
        foreach ($user_uuids as $uuid) {
            if (!isset($users[$uuid])) {
                $invalid_uuids[] = $uuid;
            }
        }

        if ($strict && !empty($invalid_uuids)) {
            throw new InvalidParam(
                $param_name,
                "The following UUID(s) are invalid or not found: " . implode(", ", $invalid_uuids)
            );
        }

        $users = array_filter($users, 'is_array');

        return array_map(function ($user) {
            return $user["internal_id"];
        }, $users);
    }

    /**
     * Search for caches using conditions and options stored in the instance
     * of this class. These conditions are usually initialized by the call
     * to prepare_common_search_params(), and may be further altered by the
     * client of this call by calling get_search_params() and set_search_params().
     *
     * Returns an array in a "standard" format of array('results' => list of
     * cache codes, 'more' => boolean). This method takes care of the
     * 'more' variable in an appropriate way.
     */
    public function get_common_search_result()
    {
        $tables = array_merge(
            array('caches '.$this->search_params['caches_indexhint']),
            $this->search_params['extra_tables']
        );
        $where_conds = array_merge(
            array('caches.wp_oc is not null'),
            $this->search_params['where_conds']
        );

        # Pages of a list must not overlap or leave a gap, so their order has to be unambiguous.

        $order_by = $this->search_params['order_by'];
        if ($this->own_lists_only)
            $order_by[] = 'caches.wp_oc';

        # We need to pull limit+1 items, in order to properly determine the
        # value of "more" variable.

        $cache_codes = Db::select_column("
            select caches.wp_oc
            from ".implode(", ", $tables)." ".
            implode(" ", $this->search_params['extra_joins'])."
            where ".implode(" and ", $where_conds)."
            ".((count($order_by) > 0) ? "order by ".implode(", ", $order_by) : "")."
            limit ".($this->search_params['offset']).", ".($this->search_params['limit'] + 1).";
        ");

        if (count($cache_codes) > $this->search_params['limit'])
        {
            $more = true;
            array_pop($cache_codes); # get rid of the one above the limit
        } else {
            $more = false;
        }

        $result = array(
            'results' => $cache_codes,
            'more' => $more,
        );
        return $result;
    }

    # Issue #298 - user coordinates implemented in oc.pl
    private $longitude_expr;
    private $latitude_expr;

    /**
     * This method extends search params in case you would like to search
     * using the geocache location, i.e. search for the geocaches nearest
     * to the given location. When you search for such geocaches, you must
     * use expressions returned by get_longitude_expr() and get_latitude_expr()
     * to query for the actual location of geocaches.
     */
    public function prepare_location_search_params()
    {
        $location_source = $this->request->get_parameter('location_source');
        if (!$location_source)
            $location_source = 'default-coords';

        # Make sure location_source has prefix alt_wpt:
        if ($location_source != 'default-coords' && strncmp($location_source, 'alt_wpt:', 8) != 0)
        {
            throw new InvalidParam('location_source', '\''.$location_source.'\'');
        }

        # Make sure we have sufficient authorization
        if ($location_source == 'alt_wpt:user-coords' && $this->request->token == null)
        {
            throw new BadRequest("Level 3 Authentication is required to access 'alt_wpt:user-coords'.");
        }

        if ($location_source != 'alt_wpt:user-coords') {
            # unsupported waypoint type - use default geocache coordinates
            $location_source = 'default-coords';
        }

        if ($location_source == 'default-coords')
        {
            $this->longitude_expr = 'caches.longitude';
            $this->latitude_expr = 'caches.latitude';
        } else {
            $extra_joins = null;
            if (Settings::get('OC_BRANCH') == 'oc.pl')
            {
                $this->longitude_expr = 'ifnull(cache_mod_cords.longitude, caches.longitude)';
                $this->latitude_expr = 'ifnull(cache_mod_cords.latitude, caches.latitude)';
                $extra_joins = array("
                    left join cache_mod_cords
                        on cache_mod_cords.cache_id = caches.cache_id
                        and cache_mod_cords.user_id = '".Db::escape_string($this->request->token->user_id)."'
                ");
            } else {
                # oc.de
                $this->longitude_expr = 'ifnull(coordinates.longitude, caches.longitude)';
                $this->latitude_expr = 'ifnull(coordinates.latitude, caches.latitude)';
                $extra_joins = array("
                    left join coordinates
                        on coordinates.cache_id = caches.cache_id
                        and coordinates.user_id = '".Db::escape_string($this->request->token->user_id)."'
                        and coordinates.type = 2
                        and coordinates.longitude != 0
                        and coordinates.latitude != 0
                ");
            }
            $location_extra_sql = array(
                'extra_joins' => $extra_joins
            );
            if ($this->search_params === NULL)
            {
                $this->search_params = $location_extra_sql;
            } else {
                $this->search_params = array_merge_recursive($this->search_params, $location_extra_sql);
            }
        }
    }

    /**
     * Returns the expression used as cache's longitude source. You may use this
     * method only after prepare_search_params_for_location() invocation.
     */
    public function get_longitude_expr()
    {
        return $this->longitude_expr;
    }

    /**
     * Returns the expression used as cache's latitude source. You may use this
     * method only after prepare_search_params_for_location() invocation.
     */
    public function get_latitude_expr()
    {
        return $this->latitude_expr;
    }

    /**
     * Get the list of cache IDs which were found by given user.
     * Parameter needs to be *internal* user id, not uuid.
     */
    private static function get_found_cache_ids($internal_user_ids)
    {
        return Db::select_column(self::get_found_cache_ids_subquery($internal_user_ids));
    }

    /**
     * Get the query which returns list of cache IDs which were found by given user.
     * Parameter needs to be *internal* user id, not uuid.
     */
    private static function get_found_cache_ids_subquery($internal_user_ids)
    {
        return "
            select cache_id
            from cache_logs
            where
                user_id in ('".implode("','", array_map('\okapi\core\Db::escape_string', $internal_user_ids))."')
                and type in (
                    '".Db::escape_string(Okapi::LOGTYPE_ID_FOUNDIT)."',
                    '".Db::escape_string(Okapi::LOGTYPE_ID_ATTENDED)."'
                )
                and ".((Settings::get('OC_BRANCH') == 'oc.pl') ? "deleted = 0" : "true")."
        ";
    }

    private static function get_recommended_by_sql($internal_user_ids)
    {
        $recommended_cache_ids_subquery = "
            select cache_id from cache_rating
            where user_id in ('".implode("','", array_map('\okapi\core\Db::escape_string', $internal_user_ids))."')
        ";
        if (Settings::get('USE_SQL_SUBQUERIES')) {
            return "caches.cache_id in (".$recommended_cache_ids_subquery.")";
        } else {
            $recommended_cache_ids = Db::select_column($recommended_cache_ids_subquery);
            return "caches.cache_id in ('".implode("','", array_map('\okapi\core\Db::escape_string', $recommended_cache_ids))."')";
        }
    }
}
