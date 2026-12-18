<?php
/**
 * Safeguards of the frontend asset rules (option sapm_frontend_asset_rules): assets no rule may touch and the
 * dependency checks, shared by the runtime (SAPM_Frontend) and the Rules / Assets page.
 *
 * Stored value: {"_global"|"<context>": {"dequeue_scripts": [...], "dequeue_styles": [...], "defer_scripts": [...],
 * "async_scripts": [...]}}. Lists of a page type add to the lists of "_global".
 *
 * Pure logic on plain arrays plus thin readers of WP_Dependencies objects; no pluggable functions.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SAPM_Asset_Guard', false)) {
    final class SAPM_Asset_Guard {

        /** Lists of one rule entry, list => asset type. */
        const LISTS = [
            'dequeue_scripts' => 'script',
            'dequeue_styles' => 'style',
            'defer_scripts' => 'script',
            'async_scripts' => 'script',
        ];

        /** jQuery handles: no rule at all (inline scripts of themes and plugins expect jQuery right away). */
        const JQUERY = ['jquery', 'jquery-core', 'jquery-migrate'];

        /** WooCommerce pages where WooCommerce assets keep loading as they are. */
        const WC_CONTEXTS = ['wc_cart', 'wc_checkout', 'wc_account', 'wc_endpoint'];

        /** Core assets a page can do without (all other wp-* handles and wp-includes files are protected). */
        const OPTIONAL_CORE = [
            'script' => ['wp-embed', 'comment-reply'],
            'style' => ['wp-block-library', 'wp-block-library-theme', 'classic-theme-styles'],
        ];

        const MAX_HANDLE = 190;

        /**
         * A handle as stored, '' when it is not a valid handle (handles keep their case, dots and slashes).
         *
         * @param mixed $handle
         */
        public static function clean_handle($handle): string {
            if (!is_string($handle)) {
                return '';
            }
            $handle = trim($handle);
            if ($handle === '' || strlen($handle) > self::MAX_HANDLE || !preg_match('#^[A-Za-z0-9_][A-Za-z0-9._\-/:@+]*$#', $handle)) {
                return '';
            }
            return $handle;
        }

        /**
         * Clean the whole option: known context keys, the four lists with valid unique handles, a script in at most
         * one script list (dequeue wins over defer, defer over async), empty entries dropped.
         *
         * @param mixed         $rules
         * @param string[]|null $contexts Allowed context ids ('_global' is always allowed), null = any id.
         */
        public static function sanitize_rules($rules, ?array $contexts = null): array {
            $clean = [];
            if (!is_array($rules)) {
                return $clean;
            }
            foreach ($rules as $ctx => $entry) {
                $ctx = (string) $ctx;
                if (!preg_match('/^[a-z0-9_\-]{1,64}$/', $ctx) || ($contexts !== null && $ctx !== '_global' && !in_array($ctx, $contexts, true))) {
                    continue;
                }
                if (!is_array($entry)) {
                    continue;
                }
                $out = [];
                $taken = [];
                foreach (array_keys(self::LISTS) as $list) {
                    $items = [];
                    foreach ((array) ($entry[$list] ?? []) as $handle) {
                        $handle = self::clean_handle($handle);
                        if ($handle === '' || isset($items[$handle])) {
                            continue;
                        }
                        if (self::LISTS[$list] === 'script') {
                            if (isset($taken[$handle])) {
                                continue;
                            }
                            $taken[$handle] = true;
                        }
                        $items[$handle] = true;
                    }
                    $out[$list] = array_keys($items);
                }
                if (array_filter($out)) {
                    $clean[$ctx] = $out;
                }
            }
            return $clean;
        }

        /**
         * Lists that apply on a page type: the lists of "_global" plus the lists of the page type.
         *
         * @return array<string,string[]>
         */
        public static function effective(array $rules, string $context): array {
            $out = [];
            foreach (array_keys(self::LISTS) as $list) {
                $global = isset($rules['_global'][$list]) && is_array($rules['_global'][$list]) ? $rules['_global'][$list] : [];
                $own = $context !== '_global' && isset($rules[$context][$list]) && is_array($rules[$context][$list]) ? $rules[$context][$list] : [];
                $out[$list] = array_values(array_unique(array_map('strval', array_merge($global, $own))));
            }
            return $out;
        }

        /**
         * Why no rule may touch an asset here: '' (rules allowed), 'jquery', 'core', 'altos' or 'wc'. The filter
         * altos_asset_protected can protect more assets (return a non-empty reason), never fewer.
         *
         * @param string $type    script or style.
         * @param string $context Page type; '' or '_global' skips the page type checks.
         */
        public static function reason(string $type, string $handle, string $src = '', string $context = ''): string {
            $reason = self::base_reason($type, $handle, $src, $context);
            if ($reason !== '' || !function_exists('apply_filters')) {
                return $reason;
            }
            $filtered = apply_filters('altos_asset_protected', '', $type, $handle, $src, $context);
            return is_string($filtered) && $filtered !== '' ? self::clean_reason($filtered) : '';
        }

        /** A reason from the filter as a short lowercase id. */
        private static function clean_reason(string $reason): string {
            $reason = strtolower((string) preg_replace('/[^A-Za-z0-9_\-]/', '', $reason));
            return $reason !== '' ? substr($reason, 0, 32) : 'filter';
        }

        private static function base_reason(string $type, string $handle, string $src, string $context): string {
            $lower = strtolower($handle);
            if (in_array($lower, self::JQUERY, true)) {
                return 'jquery';
            }
            if (self::is_own($lower, $src)) {
                return 'altos';
            }
            if (self::is_core($type, $lower, $src)) {
                return 'core';
            }
            if (in_array($context, self::WC_CONTEXTS, true) && self::is_wc($lower, $src)) {
                return 'wc';
            }
            return '';
        }

        /** Assets of ALTOS itself. */
        public static function is_own(string $handle, string $src): bool {
            $handle = strtolower($handle);
            if (strpos($handle, 'altos-') === 0 || strpos($handle, 'sapm-') === 0) {
                return true;
            }
            if ($src === '') {
                return false;
            }
            $url_path = defined('SAPM_PLUGIN_URL') ? (string) wp_parse_url((string) SAPM_PLUGIN_URL, PHP_URL_PATH) : '';
            if ($url_path !== '' && $url_path !== '/' && strpos($src, $url_path) !== false) {
                return true;
            }
            $dir = defined('SAPM_PLUGIN_DIR') ? basename(rtrim(str_replace('\\', '/', (string) SAPM_PLUGIN_DIR), '/')) : 'altos';
            return $dir !== '' && strpos($src, '/plugins/' . $dir . '/') !== false;
        }

        /** Core assets (wp-* handles and files from wp-includes or wp-admin) apart from OPTIONAL_CORE. */
        public static function is_core(string $type, string $handle, string $src): bool {
            $handle = strtolower($handle);
            if (in_array($handle, self::OPTIONAL_CORE[$type] ?? [], true)) {
                return false;
            }
            return strpos($handle, 'wp-') === 0 || preg_match('#(^|/)wp-(includes|admin)/#', $src) === 1;
        }

        /** Assets of WooCommerce and its extensions (handle prefix or plugin folder). */
        public static function is_wc(string $handle, string $src): bool {
            $handle = strtolower($handle);
            foreach (['wc-', 'wc_', 'woocommerce', 'wcpay'] as $prefix) {
                if (strpos($handle, $prefix) === 0) {
                    return true;
                }
            }
            return preg_match('#/plugins/(wc-[^/]+|[^/]*woocommerce[^/]*)/#i', $src) === 1;
        }

        // -- Dependency graph ---------------------------------------------------------------------------

        /**
         * Every handle the roots need, the roots included: handle => true.
         *
         * @param array<string,string[]> $graph handle => direct dependencies.
         */
        public static function closure(array $graph, array $roots): array {
            $seen = [];
            $stack = array_values(array_map('strval', $roots));
            while ($stack) {
                $handle = array_pop($stack);
                if (isset($seen[$handle])) {
                    continue;
                }
                $seen[$handle] = true;
                foreach ((array) ($graph[$handle] ?? []) as $dep) {
                    $dep = (string) $dep;
                    if (!isset($seen[$dep])) {
                        $stack[] = $dep;
                    }
                }
            }
            return $seen;
        }

        /**
         * Handles of $universe that need $handle, directly or through other handles.
         *
         * @return string[]
         */
        public static function dependents(array $graph, array $universe, string $handle): array {
            $out = [];
            foreach ($universe as $other) {
                $other = (string) $other;
                if ($other === $handle) {
                    continue;
                }
                $need = self::closure($graph, [$other]);
                if (isset($need[$handle])) {
                    $out[] = $other;
                }
            }
            return $out;
        }

        /**
         * Which of the candidates may be dequeued on this request: protected handles stay, and so does every handle
         * an asset that stays in the queue still needs (dequeueing it would drop that asset too).
         *
         * @param array<string,string[]> $graph    Registered handles with their dependencies.
         * @param string[]               $queue    Enqueued handles.
         * @param string[]               $handles  Handles the rules dequeue.
         * @param callable               $protect  fn(string $handle): string reason, '' when rules may touch it.
         * @return array{remove:string[],kept:array<string,string>}
         */
        public static function plan_dequeue(array $graph, array $queue, array $handles, callable $protect): array {
            $remove = [];
            $kept = [];
            foreach (array_unique(array_map('strval', $handles)) as $handle) {
                $reason = (string) $protect($handle);
                if ($reason !== '') {
                    $kept[$handle] = $reason;
                    continue;
                }
                $remove[$handle] = true;
            }
            do {
                $changed = false;
                $roots = [];
                foreach ($queue as $q) {
                    if (!isset($remove[(string) $q])) {
                        $roots[] = (string) $q;
                    }
                }
                $needed = self::closure($graph, $roots);
                foreach (array_keys($remove) as $handle) {
                    if (isset($needed[$handle])) {
                        unset($remove[$handle]);
                        $kept[$handle] = 'needed';
                        $changed = true;
                    }
                }
            } while ($changed);
            return ['remove' => array_map('strval', array_keys($remove)), 'kept' => $kept];
        }

        /**
         * Scripts that really get defer or async on this request. Left out: protected scripts, scripts with inline
         * code after them (it would run before the script), async scripts other scripts need, deferred scripts
         * needed by a script that is not deferred too. "*" in the defer list means every script.
         *
         * @param string[] $queue     Enqueued handles.
         * @param string[] $defer     Handles to defer.
         * @param string[] $async     Handles to load async.
         * @param array    $has_after handle => true for scripts with inline code after them.
         * @return array{defer:array<string,bool>,async:array<string,bool>}
         */
        public static function plan_attributes(array $graph, array $queue, array $defer, array $async, array $has_after, callable $protect): array {
            $all = array_keys(self::closure($graph, $queue));
            $all = array_map('strval', $all);
            if (in_array('*', $defer, true)) {
                $defer = $all;
            }
            $ok = static function (string $handle) use ($protect, $has_after): bool {
                return empty($has_after[$handle]) && (string) $protect($handle) === '';
            };
            $direct = [];
            foreach ($all as $handle) {
                foreach ((array) ($graph[$handle] ?? []) as $dep) {
                    $direct[(string) $dep][] = $handle;
                }
            }

            $d = [];
            foreach (array_unique(array_map('strval', $defer)) as $handle) {
                if ($handle !== '*' && $ok($handle)) {
                    $d[$handle] = true;
                }
            }
            do {
                $changed = false;
                foreach (array_keys($d) as $handle) {
                    foreach ($direct[$handle] ?? [] as $user) {
                        if (!isset($d[$user])) {
                            unset($d[$handle]);
                            $changed = true;
                            break;
                        }
                    }
                }
            } while ($changed);

            $a = [];
            foreach (array_unique(array_map('strval', $async)) as $handle) {
                if (!isset($d[$handle]) && $ok($handle) && empty($direct[$handle])) {
                    $a[$handle] = true;
                }
            }
            return ['defer' => $d, 'async' => $a];
        }

        // -- WP_Dependencies readers ----------------------------------------------------------------------

        /**
         * Registered handles with their dependencies.
         *
         * @param object $deps WP_Scripts or WP_Styles.
         * @return array<string,string[]>
         */
        public static function graph_of($deps): array {
            $graph = [];
            if (!is_object($deps) || !isset($deps->registered) || !is_array($deps->registered)) {
                return $graph;
            }
            foreach ($deps->registered as $handle => $item) {
                $graph[(string) $handle] = is_object($item) && isset($item->deps) ? array_values(array_map('strval', (array) $item->deps)) : [];
            }
            return $graph;
        }

        /**
         * @param object $deps WP_Scripts or WP_Styles.
         * @return string[]
         */
        public static function queue_of($deps): array {
            return is_object($deps) && isset($deps->queue) && is_array($deps->queue) ? array_values(array_map('strval', $deps->queue)) : [];
        }

        /**
         * Source URL of a registered handle, '' for inline or alias handles.
         *
         * @param object $deps WP_Scripts or WP_Styles.
         */
        public static function src_of($deps, string $handle): string {
            $item = is_object($deps) && isset($deps->registered[$handle]) ? $deps->registered[$handle] : null;
            return is_object($item) && isset($item->src) && is_string($item->src) ? $item->src : '';
        }

        /**
         * Handles with inline code printed after the script.
         *
         * @param object $deps WP_Scripts.
         */
        public static function after_of($deps): array {
            $out = [];
            if (!is_object($deps) || !isset($deps->registered) || !is_array($deps->registered)) {
                return $out;
            }
            foreach ($deps->registered as $handle => $item) {
                if (is_object($item) && isset($item->extra['after']) && array_filter((array) $item->extra['after'])) {
                    $out[(string) $handle] = true;
                }
            }
            return $out;
        }
    }
}

