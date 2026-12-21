<?php
/**
 * Plugin profiler of a sampled request: the time each plugin spends in its hook callbacks, shortcodes, block
 * render callbacks and REST handlers, on top of the include time SAPM_Core measures.
 *
 * Only a sampled request starts it. At a few checkpoints the callbacks of plugins in $wp_filter, $shortcode_tags
 * and the block type registry are replaced by an ALTOS_Profiled_Callback that times the call; the hook keys stay,
 * so remove_action() and has_filter() keep working. Time is exclusive: a nested wrapped call is subtracted from
 * its caller, so a plugin pays for the core code it calls but never for another plugin's callback. Everything is
 * put back at the end of shutdown. Tools that list the hooks during the request (Query Monitor) show the wrapper
 * on a sampled request, and code that looks a callback up by its object class in $wp_filter does not find it on
 * that request. Only requests of verified administrators are profiled; a visitor's sampled page view (frontend
 * Performance sampling) measures the file load and the whole request without it. The filter altos_profiler_enabled
 * ($enabled, $request_type) switches the profiler off or on, for example for the frontend.
 *
 * @package SmartAdminPluginManager
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Profiler {

    /** Actions after which newly added callbacks are wrapped. */
    private const CHECKPOINTS = [
        'plugins_loaded', 'after_setup_theme', 'init', 'wp_loaded', 'admin_menu', 'admin_init', 'current_screen',
        'admin_enqueue_scripts', 'rest_api_init', 'wp', 'template_redirect', 'wp_enqueue_scripts',
    ];

    /** @var bool */
    private static $running = false;
    /** @var array<int,array{0:string,1:int,2:int}> [owner, start ns, time of wrapped children ns] */
    private static $stack = [];
    /** @var array<string,array{hooks:int,calls:int,queries:int}> owner => totals (ns) */
    private static $cost = [];
    /** @var array<string,string> callback id => owner ('' = not wrapped) */
    private static $owner_by_id = [];
    /** @var array<string,ALTOS_Profiled_Callback> */
    private static $wrapper_by_id = [];
    /** @var array<string,int> hook => callbacks counted at the last checkpoint */
    private static $seen = [];
    /** @var array<string,string> directory prefix (normalized, trailing slash) => plugin file */
    private static $dirs = [];
    /** @var array<string,string> single file plugin path => plugin file */
    private static $files = [];
    /** @var array<string,string> source file => owner */
    private static $file_owner = [];
    /** @var int */
    private static $overhead_ns = 0;
    /** @var int Callbacks left unwrapped because a parameter is passed by reference. */
    private static $byref = 0;
    /** @var array<int,array{0:string,1:string,2:mixed}> ['shortcode' | 'block', tag or block name, original callback] */
    private static $replaced = [];

    /**
     * Start on a sampled request. $plugins: active plugin files (relative to the plugins folder), network ones included.
     *
     * @param string[] $plugins
     */
    public static function start(array $plugins): void {
        if (self::$running || !function_exists('hrtime')) {
            return;
        }
        self::$running = true;
        self::map_plugins($plugins);
        foreach (self::CHECKPOINTS as $hook) {
            add_action($hook, [__CLASS__, 'checkpoint'], PHP_INT_MIN);
        }
        add_filter('rest_request_before_callbacks', [__CLASS__, 'open_rest'], PHP_INT_MAX, 3);
        add_filter('rest_request_after_callbacks', [__CLASS__, 'close_rest'], PHP_INT_MIN);
        add_filter('query', [__CLASS__, 'count_query'], 0);
        add_action('shutdown', [__CLASS__, 'close_open_frames'], PHP_INT_MIN);
        // The shutdown work of plugins (Action Scheduler, sessions, cron spawn) is part of the request: measured too.
        add_action('shutdown', [__CLASS__, 'stop'], PHP_INT_MAX - 1);
    }

    public static function is_running(): bool {
        return self::$running;
    }

    /**
     * Stop and put every original callback back. Safe to call more than once.
     */
    public static function stop(): void {
        if (!self::$running) {
            return;
        }
        self::$running = false;
        global $wp_filter, $shortcode_tags;
        foreach (self::CHECKPOINTS as $hook) {
            remove_action($hook, [__CLASS__, 'checkpoint'], PHP_INT_MIN);
        }
        remove_filter('rest_request_before_callbacks', [__CLASS__, 'open_rest'], PHP_INT_MAX);
        remove_filter('rest_request_after_callbacks', [__CLASS__, 'close_rest'], PHP_INT_MIN);
        remove_filter('query', [__CLASS__, 'count_query'], 0);
        if (is_array($wp_filter)) {
            foreach ($wp_filter as $h) {
                if (!$h instanceof WP_Hook) {
                    continue;
                }
                foreach ($h->callbacks as $prio => $cbs) {
                    foreach ($cbs as $id => $entry) {
                        if (($entry['function'] ?? null) instanceof ALTOS_Profiled_Callback) {
                            $h->callbacks[$prio][$id]['function'] = $entry['function']->cb;
                        }
                    }
                }
            }
        }
        foreach (self::$replaced as $item) {
            list($kind, $name, $original) = $item;
            if ($kind === 'shortcode' && is_array($shortcode_tags) && isset($shortcode_tags[$name]) && $shortcode_tags[$name] instanceof ALTOS_Profiled_Callback) {
                $shortcode_tags[$name] = $original;
            } elseif ($kind === 'block' && class_exists('WP_Block_Type_Registry')) {
                $type = WP_Block_Type_Registry::get_instance()->get_registered($name);
                if ($type && $type->render_callback instanceof ALTOS_Profiled_Callback) {
                    $type->render_callback = $original;
                }
            }
        }
        self::$replaced = [];
        self::$stack = [];
    }

    /**
     * Wrap the plugin callbacks added since the previous checkpoint.
     *
     * @param mixed $value Passed through (some checkpoints are filters in disguise).
     * @return mixed
     */
    public static function checkpoint($value = null) {
        if (!self::$running) {
            return $value;
        }
        $t = hrtime(true);
        global $wp_filter, $shortcode_tags;
        if (is_array($wp_filter)) {
            foreach ($wp_filter as $hook => $h) {
                if (!$h instanceof WP_Hook || !$h->callbacks) {
                    continue;
                }
                $n = count($h->callbacks, COUNT_RECURSIVE);
                if ((self::$seen[$hook] ?? -1) === $n) {
                    continue;
                }
                self::$seen[$hook] = $n;
                foreach ($h->callbacks as $prio => $cbs) {
                    foreach ($cbs as $id => $entry) {
                        $fn = $entry['function'] ?? null;
                        if ($fn === null || $fn instanceof ALTOS_Profiled_Callback) {
                            continue;
                        }
                        $wrapper = self::wrapper((string) $id, $fn);
                        if ($wrapper) {
                            $h->callbacks[$prio][$id]['function'] = $wrapper;
                        }
                    }
                }
            }
        }
        if (is_array($shortcode_tags)) {
            foreach ($shortcode_tags as $tag => $fn) {
                if (!$fn instanceof ALTOS_Profiled_Callback) {
                    $wrapper = self::wrapper('sc|' . $tag, $fn);
                    if ($wrapper) {
                        self::$replaced[] = ['shortcode', (string) $tag, $fn];
                        $shortcode_tags[$tag] = $wrapper;
                    }
                }
            }
        }
        if (class_exists('WP_Block_Type_Registry') && did_action('init')) {
            foreach (WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type) {
                $fn = $type->render_callback;
                if ($fn !== null && !$fn instanceof ALTOS_Profiled_Callback) {
                    $wrapper = self::wrapper('bl|' . $name, $fn);
                    if ($wrapper) {
                        self::$replaced[] = ['block', (string) $name, $fn];
                        $type->render_callback = $wrapper;
                    }
                }
            }
        }
        self::$overhead_ns += hrtime(true) - $t;
        return $value;
    }

    /**
     * Wrapper of a plugin callback, null for core, theme, MU plugins, ALTOS's profiler and by reference callbacks.
     *
     * @param mixed $fn
     */
    private static function wrapper(string $id, $fn): ?ALTOS_Profiled_Callback {
        if (!isset(self::$owner_by_id[$id]) || (isset(self::$wrapper_by_id[$id]) && self::$wrapper_by_id[$id]->cb !== $fn)) {
            $owner = self::owner_of_callable($fn);
            if ($owner === null) {
                return null; // class not loaded yet: try again at the next checkpoint
            }
            self::$owner_by_id[$id] = $owner;
            unset(self::$wrapper_by_id[$id]);
        }
        $owner = self::$owner_by_id[$id];
        if ($owner === '') {
            return null;
        }
        if (!isset(self::$wrapper_by_id[$id])) {
            self::$wrapper_by_id[$id] = new ALTOS_Profiled_Callback($fn, $owner);
        }
        return self::$wrapper_by_id[$id];
    }

    /**
     * Plugin file that owns a callback, '' when it is not a plugin's (or must stay unwrapped), null when unknown yet.
     *
     * @param mixed $fn
     */
    private static function owner_of_callable($fn): ?string {
        try {
            if ($fn instanceof Closure) {
                $ref = new ReflectionFunction($fn);
            } elseif (is_string($fn) && strpos($fn, '::') !== false) {
                list($class, $method) = explode('::', $fn, 2);
                if (!class_exists($class, false)) {
                    return null;
                }
                $ref = method_exists($class, $method) ? new ReflectionMethod($class, $method) : new ReflectionClass($class);
            } elseif (is_string($fn)) {
                if (!function_exists($fn)) {
                    return null;
                }
                $ref = new ReflectionFunction($fn);
            } elseif (is_array($fn) && count($fn) === 2 && is_string($fn[1] ?? null)) {
                $class = is_object($fn[0]) ? get_class($fn[0]) : (string) $fn[0];
                if ($class === __CLASS__ || !class_exists($class, false)) {
                    return $class === __CLASS__ ? '' : null;
                }
                // The concrete class decides: a method inherited from a core class belongs to the plugin of the object.
                $owner = self::owner_of_file((string) (new ReflectionClass($class))->getFileName());
                if ($owner !== '' && method_exists($class, $fn[1]) && self::by_reference(new ReflectionMethod($class, $fn[1]))) {
                    self::$byref++;
                    return '';
                }
                return $owner;
            } elseif (is_object($fn)) {
                $ref = new ReflectionClass(get_class($fn));
            } else {
                return '';
            }
        } catch (ReflectionException $e) {
            return '';
        }
        $file = $ref->getFileName();
        if ($file === false) {
            return ''; // internal PHP function
        }
        $owner = self::owner_of_file($file);
        if ($owner !== '' && $ref instanceof ReflectionFunctionAbstract && self::by_reference($ref)) {
            self::$byref++;
            return '';
        }
        return $owner;
    }

    /** A wrapper with ...$args would drop the reference. */
    private static function by_reference(ReflectionFunctionAbstract $ref): bool {
        if ($ref->returnsReference()) {
            return true;
        }
        foreach ($ref->getParameters() as $param) {
            if ($param->isPassedByReference()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Plugin file of a source file, '' for core, themes, MU plugins and files outside the active plugins.
     */
    public static function owner_of_file(string $file): string {
        if (isset(self::$file_owner[$file])) {
            return self::$file_owner[$file];
        }
        $norm = str_replace('\\', '/', $file);
        $owner = self::$files[$norm] ?? '';
        if ($owner === '') {
            foreach (self::$dirs as $prefix => $plugin) {
                if (strncasecmp($norm, $prefix, strlen($prefix)) === 0) {
                    $owner = $plugin;
                    break;
                }
            }
        }
        return self::$file_owner[$file] = $owner;
    }

    /**
     * Folder prefixes of the active plugins, with the real path of a plugin folder that is a symlink or junction
     * ($wp_plugin_paths), so files loaded through it are found.
     *
     * @param string[] $plugins
     */
    private static function map_plugins(array $plugins): void {
        global $wp_plugin_paths;
        $root = rtrim(str_replace('\\', '/', WP_PLUGIN_DIR), '/') . '/';
        $real = [];
        foreach (is_array($wp_plugin_paths) ? $wp_plugin_paths : [] as $real_dir => $link_dir) {
            $real[rtrim(str_replace('\\', '/', (string) $link_dir), '/')] = rtrim(str_replace('\\', '/', (string) $real_dir), '/');
        }
        foreach ($plugins as $plugin) {
            $plugin = (string) $plugin;
            $dir = dirname($plugin);
            if ($dir === '.' || $dir === '') {
                self::$files[$root . $plugin] = $plugin;
                continue;
            }
            $path = $root . $dir;
            self::$dirs[$path . '/'] = $plugin;
            $resolved = $real[$path] ?? (function_exists('realpath') ? realpath($path) : false);
            if (is_string($resolved) && $resolved !== '') {
                $resolved = rtrim(str_replace('\\', '/', $resolved), '/');
                if ($resolved !== $path) {
                    self::$dirs[$resolved . '/'] = $plugin;
                }
            }
        }
    }

    public static function enter(string $owner): void {
        self::$stack[] = [$owner, hrtime(true), 0];
    }

    public static function leave(): void {
        $end = hrtime(true);
        $frame = array_pop(self::$stack);
        if ($frame === null) {
            return;
        }
        list($owner, $t0, $children) = $frame;
        $dur = $end - $t0;
        if (!isset(self::$cost[$owner])) {
            self::$cost[$owner] = ['hooks' => 0, 'calls' => 0, 'queries' => 0];
        }
        self::$cost[$owner]['hooks'] += max(0, $dur - $children);
        self::$cost[$owner]['calls']++;
        $n = count(self::$stack);
        if ($n) {
            self::$stack[$n - 1][2] += $dur;
        }
    }

    /** A callback that ends the request (wp_die() of an AJAX handler, a redirect) never comes back to leave(). */
    public static function close_open_frames(): void {
        while (self::$stack) {
            self::close_rest(null);
        }
    }

    /**
     * @param mixed $response
     * @param mixed $handler
     * @return mixed
     */
    public static function open_rest($response, $handler = null, $request = null) {
        $owner = is_array($handler) && isset($handler['callback']) ? (string) self::owner_of_callable($handler['callback']) : '';
        self::$stack[] = [$owner !== '' ? $owner : '#rest', hrtime(true), 0];
        return $response;
    }

    /**
     * @param mixed $response
     * @return mixed
     */
    public static function close_rest($response) {
        $n = count(self::$stack);
        if ($n) {
            if (self::$stack[$n - 1][0] === '#rest') {
                array_pop(self::$stack); // a core handler: its time stays unassigned
            } else {
                self::leave();
            }
        }
        return $response;
    }

    /**
     * Database queries of the plugin on top of the stack.
     *
     * @param mixed $query
     * @return mixed
     */
    public static function count_query($query) {
        $n = count(self::$stack);
        if ($n && is_string($query)) {
            $owner = self::$stack[$n - 1][0];
            if ($owner !== '#rest') {
                if (!isset(self::$cost[$owner])) {
                    self::$cost[$owner] = ['hooks' => 0, 'calls' => 0, 'queries' => 0];
                }
                self::$cost[$owner]['queries']++;
            }
        }
        return $query;
    }

    /**
     * Result in milliseconds: plugin file => [hooks_ms, calls, queries], the measuring overhead and the callbacks
     * left unwrapped. The cost of an empty wrapper call is measured here and subtracted per call.
     *
     * @return array{plugins:array<string,array{hooks_ms:float,calls:int,queries:int}>,overhead_ms:float,byref:int}
     */
    public static function results(): array {
        $calib = self::calibrate();
        $plugins = [];
        $calls = 0;
        foreach (self::$cost as $owner => $c) {
            $calls += $c['calls'];
            $plugins[$owner] = [
                'hooks_ms' => round(max(0, $c['hooks'] - $c['calls'] * $calib) / 1e6, 3),
                'calls' => $c['calls'],
                'queries' => $c['queries'],
            ];
        }
        return [
            'plugins' => $plugins,
            'overhead_ms' => round((self::$overhead_ns + $calls * $calib) / 1e6, 3),
            'byref' => self::$byref,
        ];
    }

    /** Nanoseconds of one empty wrapped call (median of 5 rounds of 50). */
    private static function calibrate(): float {
        static $ns = null;
        if ($ns !== null) {
            return $ns;
        }
        $saved = self::$cost;
        $stack = self::$stack;
        self::$stack = [];
        $w = new ALTOS_Profiled_Callback('__return_null', '#calib');
        $rounds = [];
        for ($r = 0; $r < 5; $r++) {
            $t = hrtime(true);
            for ($i = 0; $i < 50; $i++) {
                $w();
            }
            $rounds[] = (hrtime(true) - $t) / 50;
        }
        // the wrapped function's own call is part of the plugin's time; only the wrapper's share is subtracted
        $t = hrtime(true);
        for ($i = 0; $i < 50; $i++) {
            __return_null();
        }
        $plain = (hrtime(true) - $t) / 50;
        sort($rounds);
        self::$cost = $saved;
        self::$stack = $stack;
        return $ns = max(0.0, $rounds[2] - $plain);
    }

    /** For tests. */
    public static function reset(): void {
        self::stop();
        self::$stack = [];
        self::$cost = [];
        self::$owner_by_id = [];
        self::$wrapper_by_id = [];
        self::$seen = [];
        self::$dirs = [];
        self::$files = [];
        self::$file_owner = [];
        self::$overhead_ns = 0;
        self::$byref = 0;
    }
}

/**
 * A plugin callback with timing. WordPress calls it like the original (call_user_func_array with the accepted
 * arguments); the original stays in $cb.
 */
final class ALTOS_Profiled_Callback {
    /** @var mixed */
    public $cb;
    /** @var string */
    public $owner;

    /**
     * @param mixed $cb
     */
    public function __construct($cb, string $owner) {
        $this->cb = $cb;
        $this->owner = $owner;
    }

    /**
     * @param mixed ...$args
     * @return mixed
     */
    public function __invoke(...$args) {
        ALTOS_Profiler::enter($this->owner);
        try {
            return ($this->cb)(...$args);
        } finally {
            ALTOS_Profiler::leave();
        }
    }
}
