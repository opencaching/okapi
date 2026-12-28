<?php

namespace okapi\core\Exception;

use okapi\core\Okapi;

/**
 * Writes internal errors (HTTP 500) to a file in VAR_DIR, for maintainers who
 * may see OKAPI's errors but not the site's data: which error, where in the
 * code, in which method. Values never get into it: quoted strings, numbers and
 * anything in parentheses are masked, function arguments and the values of
 * request parameters are left out. The full report is mailed to the admins.
 */
class ErrorFile
{
    /** The file is renamed to *.1 (replacing the previous one) at this size. */
    const MAX_SIZE = 1000000;

    /**
     * MySQL errors whose message quotes only names of tables and columns
     * (unknown column, no such table, no default value, column cannot be null,
     * data too long for a column). All others may quote data.
     */
    private static $safe_sql_errors = array(1048, 1054, 1146, 1364, 1406);

    /** Must never throw: it runs while another error is being handled. */
    public static function write($e)
    {
        try {
            # Cronjobs and updates may run as another user than the web server,
            # who then could not write to the same file.
            $file = Okapi::get_var_dir().(PHP_SAPI == 'cli' ? '/okapi-errors-cli.log' : '/okapi-errors.log');
            if (@filesize($file) > self::MAX_SIZE)
                @rename($file, $file.'.1');
            if (@file_put_contents($file, self::format($e), FILE_APPEND | LOCK_EX) === false)
                error_log("OKAPI cannot write to $file");
        } catch (\Throwable $e2) {
            # E.g. no VAR_DIR or broken settings. The error itself still goes to the admins.
            error_log('OKAPI cannot write its error file: '.get_class($e2).' in line '.$e2->getLine());
        }
    }

    public static function format($e)
    {
        $lines = array(
            '=== '.date('c').' '.get_class($e),
            'Message: '.self::mask_message($e),
            'Method: '.self::method(),
            'Version: '.Okapi::getVersionNumber().' ('.Okapi::getGitRevision().')',
            'At: '.self::short_path($e->getFile()).':'.$e->getLine(),
        );
        foreach ($e->getTrace() as $i => $frame) {
            if ($i == 30) {
                $lines[] = '  ...';
                break;
            }
            $lines[] = '  '.(isset($frame['file']) ? self::short_path($frame['file']).':'.$frame['line'] : '(internal)').
                ' '.(isset($frame['class']) ? $frame['class'].$frame['type'] : '').$frame['function'].'()';
        }

        # one error can't look like several, and no control characters
        return preg_replace('/[^\x20-\x7e\n]/', '?', implode("\n", $lines))."\n\n";
    }

    private static function mask_message($e)
    {
        $parts = explode("\n\nThe query was:\n", $e->getMessage(), 2);
        $message = $parts[0];
        $safe = $e instanceof DbException && preg_match('/^SQL Error (\d+): /', $message, $m)
            && in_array((int)$m[1], self::$safe_sql_errors);

        # keep the SQL error number, it says which error it is
        $prefix = '';
        if (preg_match('/^SQL Error \d+: /', $message, $m)) {
            $prefix = $m[0];
            $message = substr($message, strlen($prefix));
        }
        if (!$safe)
            $message = self::mask($message, true);

        # OKAPI's own exceptions put values behind a colon, unquoted
        if (!($e instanceof DbException || $e instanceof \Error || $e instanceof \ErrorException))
            $message = preg_replace('/: .*$/s', ': ?', $message);

        # Further lines may hold anything (dumped objects, nested errors), except
        # for the query of a DbException.
        $result = $prefix.substr(strtok($message, "\n"), 0, 300);
        if ($e instanceof DbException) {
            $query = null;
            if (isset($parts[1]))
                $query = $parts[1];
            elseif (preg_match('/ for:\n\n(.*)$/s', $e->getMessage(), $m))   # DbTooManyRowsException
                $query = $m[1];
            if ($query !== null)
                $result .= "\nQuery: ".substr(trim(preg_replace('/\s+/', ' ', self::mask($query, false))), 0, 2000);
        }
        return $result;
    }

    private static function mask($text, $parentheses)
    {
        # quoted strings, also an unfinished one at the end
        $text = preg_replace('/\'(?:[^\'\\\\]|\\\\.|\'\')*(?:\'|$)/s', "'?'", $text);
        $text = preg_replace('/"(?:[^"\\\\]|\\\\.|"")*(?:"|$)/s', '"?"', (string)$text);
        if ($parentheses)
            $text = preg_replace('/\([^()]+\)/', '(?)', (string)$text);
        $text = preg_replace('/(?<![A-Za-z_0-9])-?\d[\w.]*/', '?', (string)$text);

        # null after a failed preg_replace: rather nothing than the original
        return $text === null || $text === '' ? '(masked)' : $text;
    }

    /** The called method and the names (not the values) of the parameters in its URL. */
    private static function method()
    {
        if (!isset($_SERVER['REQUEST_URI']))
            return '(command line)';
        $path = strtok($_SERVER['REQUEST_URI'], '?');
        if (!preg_match('#^/okapi/[a-z0-9_/.]*$#i', $path))
            return '(Facade)';
        # from the URL: OKAPI makes $_GET and $_POST unusable during a request
        parse_str((string)parse_url('http://x'.$_SERVER['REQUEST_URI'], PHP_URL_QUERY), $params);
        $names = preg_grep('/^[a-z_]{1,40}$/', array_map('strval', array_keys($params)));
        return $path.($names ? ' with '.implode(', ', array_slice($names, 0, 40)) : '');
    }

    /** Path below OKAPI's directory; of other files only the name. */
    private static function short_path($path)
    {
        $root = dirname(__DIR__, 2).'/';
        return strpos($path, $root) === 0 ? substr($path, strlen($root)) : basename($path);
    }
}
