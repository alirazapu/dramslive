<?php defined('SYSPATH') OR die('No direct script access.');

/**
 * Keeps one broken request from blocking a parse queue.
 *
 * Every parse cron takes the oldest request that is "Waiting for Parsing"
 * (processing_index 4). If parsing that request kills PHP (a fatal error, the
 * time limit, the memory limit, a killed process), its status never changes,
 * so every later run picks the same request and dies the same way, and the
 * whole queue behind it stops. The crons' catch blocks cannot see this:
 * Kohana's shutdown handler ends the process on a fatal error before anything
 * else runs.
 *
 * Usage, at the top of a parse cron's loop:
 *
 *     $guard = Helpers_ParseGuard::begin($data['request_id'], 'cron_parse_phone_4');
 *     if ($guard === Helpers_ParseGuard::STOP) { return; }
 *     if ($guard === Helpers_ParseGuard::SKIP) { continue; }
 *
 * What begin() does:
 * - It counts the runs that started parsing a request and never finished
 *   (the count is kept in a small file, so it survives a fatal error).
 * - After MAX_FAILED_RUNS such runs it marks the request as "Parsing Error"
 *   (processing_index 3), logs that to system_error_log, and returns SKIP so
 *   the cron moves on to the next request.
 * - It holds a lock while a request is being parsed. If an earlier run is still
 *   parsing the same request, it returns STOP (the old run keeps going, nothing
 *   is parsed twice). If that earlier run has held the lock for more than
 *   STALE_MINUTES it is treated as hung: the request is marked "Parsing Error"
 *   and begin() returns SKIP.
 *
 * The guard fails open: if its files cannot be written, begin() returns PARSE
 * and the cron behaves as it did before.
 */
class Helpers_ParseGuard {

    const PARSE = 'parse';
    const SKIP = 'skip';
    const STOP = 'stop';

    /** Runs that may die on one request before it is marked as an error. */
    const MAX_FAILED_RUNS = 2;

    /** A run holding a request longer than this is treated as hung. */
    const STALE_MINUTES = 60;

    /** State and lock files older than this are deleted. */
    const PRUNE_DAYS = 3;

    /** @var array request_id => array('lock' => resource, 'source' => string) for this process */
    private static $active = array();

    private static $shutdown_registered = false;
    private static $pruned = false;

    /**
     * Call before parsing a request. Returns PARSE, SKIP or STOP.
     */
    public static function begin($request_id, $source) {
        $request_id = (int) $request_id;
        if ($request_id <= 0) {
            return self::PARSE;
        }

        try {
            // The loop reached this request, so the requests begun earlier in this
            // run finished without killing PHP: forget them.
            self::finish_all();

            $dir = self::dir();
            if ($dir === null) {
                return self::PARSE;
            }
            self::prune($dir);

            $lock = @fopen($dir . DIRECTORY_SEPARATOR . $request_id . '.lock', 'c');
            if ($lock === false) {
                return self::PARSE;
            }

            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                // An earlier run is parsing this request right now.
                fclose($lock);
                $state = self::read_state($request_id);
                $started = isset($state['started']) ? (int) $state['started'] : 0;
                if ($started > 0 && (time() - $started) > self::STALE_MINUTES * 60) {
                    self::mark_error($request_id, $source, sprintf(
                        'Parser has been running on this request for %d minutes without finishing (probably hung). '
                        . 'Marked as Parsing Error so the queue can move on; resend it to parse again.',
                        (int) floor((time() - $started) / 60)
                    ), $state);
                    self::delete_state($request_id);
                    return self::SKIP;
                }
                return self::STOP;
            }

            $state = self::read_state($request_id);
            $failed_runs = isset($state['runs']) ? (int) $state['runs'] : 0;

            if ($failed_runs >= self::MAX_FAILED_RUNS) {
                self::mark_error($request_id, $source, sprintf(
                    'Parser stopped without finishing on %d runs in a row (PHP fatal error such as the time limit or memory limit, '
                    . 'or the process was stopped). Marked as Parsing Error so the queue can move on; resend it to parse again.',
                    $failed_runs
                ), $state);
                self::delete_state($request_id);
                self::unlock($lock, $request_id);
                return self::SKIP;
            }

            $starts = isset($state['starts']) && is_array($state['starts']) ? $state['starts'] : array();
            $starts[] = date('Y-m-d H:i:s');
            if (!self::write_state($request_id, array(
                'runs' => $failed_runs + 1,
                'started' => time(),
                'starts' => array_slice($starts, -5),
                'source' => (string) $source,
            ))) {
                self::unlock($lock, $request_id);
                return self::PARSE;
            }

            self::$active[$request_id] = array('lock' => $lock, 'source' => (string) $source);
            if (!self::$shutdown_registered) {
                register_shutdown_function(array('Helpers_ParseGuard', 'shutdown'));
                self::$shutdown_registered = true;
            }
            return self::PARSE;
        } catch (Throwable $e) {
            return self::PARSE;
        }
    }

    /**
     * Text for system_error_log. Exceptions keep their message as before; PHP errors
     * (TypeError, ValueError, ...) also name their class and where they happened.
     */
    public static function describe(Throwable $e) {
        if ($e instanceof Exception) {
            return $e->getMessage();
        }
        return get_class($e) . ': ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine();
    }

    /**
     * Shutdown handler. After a normal end (including the parsers' own exit calls)
     * the requests of this run are forgotten. After a fatal error their count stays,
     * so the next run knows. (On E_ERROR Kohana's handler exits first and this never
     * runs, which leaves the count in place as well.)
     */
    public static function shutdown() {
        if (empty(self::$active)) {
            return;
        }
        $error = error_get_last();
        $fatal = $error && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR), true);

        if (!$fatal) {
            self::finish_all();
            return;
        }

        foreach (self::$active as $request_id => $entry) {
            try {
                Model_ErrorLog::log(
                    $entry['source'],
                    'PHP fatal error while parsing: ' . $error['message'] . ' in ' . basename($error['file']) . ':' . $error['line'],
                    array('request_id' => $request_id, 'guard' => 'parse_guard'),
                    null,
                    'parsing_fatal',
                    'parse_guard'
                );
            } catch (Throwable $e) {
                // Nothing more can be done during shutdown.
            }
            @flock($entry['lock'], LOCK_UN);
            @fclose($entry['lock']);
        }
        self::$active = array();
    }

    // ------------------------------------------------------------------

    private static function finish_all() {
        foreach (self::$active as $request_id => $entry) {
            self::delete_state($request_id);
            self::unlock($entry['lock'], $request_id);
        }
        self::$active = array();
    }

    private static function mark_error($request_id, $source, $message, array $state) {
        Model_Email::email_status($request_id, 2, 3);
        try {
            Model_ErrorLog::log(
                $source,
                $message,
                array(
                    'request_id' => $request_id,
                    'guard' => 'parse_guard',
                    'run_starts' => isset($state['starts']) ? $state['starts'] : array(),
                ),
                null,
                'parsing_failure',
                'parse_guard'
            );
        } catch (Throwable $e) {
            error_log('[' . date('c') . '] parse_guard: request ' . $request_id . ' marked as Parsing Error; logging failed: ' . $e->getMessage());
        }
    }

    private static function unlock($lock, $request_id) {
        @flock($lock, LOCK_UN);
        @fclose($lock);
        $dir = self::dir();
        if ($dir !== null) {
            @unlink($dir . DIRECTORY_SEPARATOR . (int) $request_id . '.lock');
        }
    }

    private static function dir() {
        static $dir = false;
        if ($dir === false) {
            $path = rtrim(APPPATH, '/\\') . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'parse_guard';
            if (!is_dir($path)) {
                @mkdir($path, 0775, true);
            }
            $dir = (is_dir($path) && is_writable($path)) ? $path : null;
        }
        return $dir;
    }

    private static function state_file($request_id) {
        $dir = self::dir();
        return $dir === null ? null : $dir . DIRECTORY_SEPARATOR . (int) $request_id . '.json';
    }

    private static function read_state($request_id) {
        $file = self::state_file($request_id);
        if ($file === null || !is_file($file)) {
            return array();
        }
        $state = json_decode((string) @file_get_contents($file), true);
        return is_array($state) ? $state : array();
    }

    private static function write_state($request_id, array $state) {
        $file = self::state_file($request_id);
        return $file !== null && @file_put_contents($file, json_encode($state), LOCK_EX) !== false;
    }

    private static function delete_state($request_id) {
        $file = self::state_file($request_id);
        if ($file !== null && is_file($file)) {
            @unlink($file);
        }
    }

    private static function prune($dir) {
        if (self::$pruned) {
            return;
        }
        self::$pruned = true;
        $cutoff = time() - self::PRUNE_DAYS * 86400;
        foreach ((array) glob($dir . DIRECTORY_SEPARATOR . '*') as $file) {
            if (preg_match('/\.(json|lock)$/', $file) && is_file($file) && @filemtime($file) < $cutoff) {
                @unlink($file);
            }
        }
    }
}
