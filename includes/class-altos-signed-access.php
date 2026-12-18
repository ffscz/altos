<?php
/**
 * Signed access of one administrator's browser, read by SAPM_Core in the MU loader phase:
 * - admin safe mode: a signed cookie (15 minutes) under which every plugin loads in wp-admin, admin-ajax and REST;
 * - emergency link: a signed one-time link (30 days) that starts admin safe mode even when no ALTOS page loads;
 * - preview of unsaved rules: a signed one-time token (5 minutes) whose proposed rule set is used for one request.
 *
 * Threat model. These features only change which active plugins load for one browser. They never grant a
 * capability, never write rules and never skip the login: wp-admin still requires its auth cookie. In the MU phase
 * the pluggable auth functions do not exist yet, so the logged-in cookie cannot be validated; instead every value
 * is signed with HMAC-SHA256 under a random site key (option altos_access_key, autoload no, never sent to a
 * browser). The safe-mode cookie is bound to the login and to the session token of the logged-in cookie, so a
 * stolen safe-mode cookie is useless without the same session cookie. Tokens are one-time and expire. The emergency
 * link is only checked in the MU phase (all plugins load for that one request); it is consumed and the safe-mode
 * cookie is written in late_check() after WordPress has validated the user as its owner with manage_options. Once
 * pluggable functions exist (init) the real user is checked: a preview of another user or of a non-administrator
 * ends with HTTP 403, a safe-mode cookie of another user is cleared. The worst case of a forged early hint is the
 * unfiltered plugin list for one request, the same as without ALTOS.
 *
 * Nothing here may call pluggable functions before init (wp_generate_password, wp_validate_auth_cookie, ...).
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Signed_Access {

    /** Secret HMAC key of admin safe mode, emergency links and previews (autoload no). */
    public const KEY_OPTION = 'altos_access_key';

    public const SAFE_COOKIE = 'altos_admin_safe';
    public const SAFE_TTL = 900;

    /** Active emergency links: sha256(login) => [id, expires, created] (autoload no). */
    public const EMERGENCY_OPTION = 'altos_admin_emergency';
    public const EMERGENCY_PARAM = 'altos_emergency';
    public const EMERGENCY_TTL = 2592000;

    public const PREVIEW_PARAM = 'altos_preview';
    public const PREVIEW_PREFIX = 'altos_preview_';
    public const PREVIEW_TTL = 300;
    public const PREVIEW_SCOPES = ['admin', 'frontend'];

    /** Request types admin safe mode applies to (all of them are requests of a logged-in administrator). */
    // Frontend too: the toolbar and the panel offer Safe mode on the site, and only the verified administrator
    // whose cookie it is gets it (late_check()); page caches skip signed-in users.
    private const SAFE_REQUEST_TYPES = ['admin', 'ajax', 'rest', 'frontend'];

    /** @var int|null Fixed clock for tests. */
    public static $now = null;

    /** @var callable|null Cookie writer for tests: fn(string $value, int $expires). */
    public static $cookie_writer = null;

    /** @var array State of this request: safe => login|'', emergency => token|'', preview => array|null. */
    private static $state = ['safe' => '', 'emergency' => '', 'preview' => null];

    private static $late_check = false;

    public static function now(): int {
        return self::$now !== null ? (int) self::$now : time();
    }

    public static function reset_state(): void {
        self::$state = ['safe' => '', 'emergency' => '', 'preview' => null];
        self::$late_check = false;
    }

    // -- Key and signatures --------------------------------------------------------------------------

    /**
     * The stored key, '' when none exists yet (the MU phase never creates it).
     */
    public static function key(): string {
        $key = function_exists('get_option') ? get_option(self::KEY_OPTION, '') : '';
        return is_string($key) && strlen($key) >= 32 ? $key : '';
    }

    /**
     * The key, created with a strong random value when missing (autoload no). Called from admin actions only.
     */
    public static function ensure_key(): string {
        $key = self::key();
        if ($key !== '') {
            return $key;
        }
        try {
            $key = bin2hex(random_bytes(32));
        } catch (Exception $e) {
            $key = function_exists('wp_generate_password') ? wp_generate_password(64, true, true) : '';
        }
        if ($key === '') {
            return '';
        }
        if (!add_option(self::KEY_OPTION, $key, '', 'no')) {
            // Another request may have created it first: keep that key, replace only an invalid value.
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete(self::KEY_OPTION, 'options');
                wp_cache_delete('notoptions', 'options');
            }
            if (self::key() === '') {
                update_option(self::KEY_OPTION, $key, false);
            }
        }
        return self::key();
    }

    /**
     * HMAC-SHA256 of the purpose and the parts, joined by "|".
     */
    public static function sign(string $purpose, array $parts, string $key): string {
        return hash_hmac('sha256', $purpose . '|' . implode('|', array_map('strval', $parts)), $key);
    }

    /**
     * Expiring signed value "<expires>|<hmac(purpose|expires[|bind])>", the format of the frontend safe-mode cookie.
     */
    public static function sign_expiring(string $purpose, int $expires, string $key, string $bind = ''): string {
        $parts = $bind === '' ? [$expires] : [$expires, $bind];
        return $expires . '|' . self::sign($purpose, $parts, $key);
    }

    /**
     * Check a value of sign_expiring(): format, not expired, signature (constant time).
     */
    public static function verify_expiring(string $value, string $purpose, string $key, string $bind = ''): bool {
        if ($key === '' || !preg_match('/^([0-9]{1,12})\|([0-9a-f]{64})$/D', $value, $m)) {
            return false;
        }
        $expires = (int) $m[1];
        if ($expires <= self::now()) {
            return false;
        }
        return hash_equals(self::sign_expiring($purpose, $expires, $key, $bind), $value);
    }

    /**
     * 32 hex characters from the system CSPRNG, '' when it is not available.
     */
    private static function random_id(): string {
        try {
            return bin2hex(random_bytes(16));
        } catch (Exception $e) {
            return '';
        }
    }

    // -- Logged-in cookie (early hint) ---------------------------------------------------------------

    /**
     * Name of the logged-in cookie of this site, also before wp_cookie_constants() runs (MU phase).
     */
    public static function logged_in_cookie_name(): string {
        if (defined('LOGGED_IN_COOKIE')) {
            return (string) LOGGED_IN_COOKIE;
        }
        if (defined('COOKIEHASH')) {
            $hash = (string) COOKIEHASH;
        } else {
            $siteurl = function_exists('get_site_option') ? get_site_option('siteurl') : '';
            if (!is_string($siteurl) || $siteurl === '') {
                $siteurl = function_exists('get_option') ? (string) get_option('siteurl', '') : '';
            }
            $hash = md5($siteurl);
        }
        return 'wordpress_logged_in_' . $hash;
    }

    /**
     * Lowercase login named by a non-expired logged-in cookie of this site, '' when there is none.
     * Only a hint: the cookie HMAC is checked by WordPress later, and again by late_check().
     */
    public static function cookie_login(array $cookies): string {
        $value = $cookies[self::logged_in_cookie_name()] ?? '';
        if (!is_string($value) || $value === '') {
            return '';
        }
        $parts = explode('|', $value);
        if (count($parts) !== 4 || $parts[0] === '' || !preg_match('/^[0-9]+$/D', $parts[1]) || (int) $parts[1] < self::now()) {
            return '';
        }
        return strtolower($parts[0]);
    }

    /**
     * Hash of the session token in the logged-in cookie of this browser, '' when there is none. Binds the safe-mode
     * cookie to one login session: knowing the login is not enough to use a stolen safe-mode cookie.
     */
    public static function cookie_session(array $cookies): string {
        if (self::cookie_login($cookies) === '') {
            return '';
        }
        $parts = explode('|', (string) $cookies[self::logged_in_cookie_name()]);
        return $parts[2] === '' ? '' : hash('sha256', $parts[2]);
    }

    // -- Admin safe mode -----------------------------------------------------------------------------

    /**
     * Cookie value for $login and its login session, valid until $expires.
     */
    public static function safe_cookie_value(string $login, string $session, int $expires, string $key): string {
        return self::sign_expiring('admin_safe', $expires, $key, strtolower($login) . '|' . $session);
    }

    /**
     * Is the safe-mode cookie valid for this login and session (signature, expiry, at most SAFE_TTL ahead)?
     */
    public static function verify_safe_cookie(string $value, string $login, string $session, string $key): bool {
        if ($login === '' || $session === '' || !self::verify_expiring($value, 'admin_safe', $key, strtolower($login) . '|' . $session)) {
            return false;
        }
        return (int) strtok($value, '|') <= self::now() + self::SAFE_TTL + 60;
    }

    /**
     * Expiry of a valid safe-mode cookie of this browser, 0 when safe mode is off.
     */
    public static function safe_mode_expires(array $cookies): int {
        $value = $cookies[self::SAFE_COOKIE] ?? '';
        // No cookie: no key read (the key option is not autoloaded).
        if (!is_string($value) || $value === '') {
            return 0;
        }
        $login = self::cookie_login($cookies);
        if (!self::verify_safe_cookie($value, $login, self::cookie_session($cookies), self::key())) {
            return 0;
        }
        return (int) strtok($value, '|');
    }

    /**
     * Turn admin safe mode on for $login in the login session of $cookies (default: this request). Signed cookie for
     * SAFE_TTL seconds. Returns the expiry, 0 on failure.
     */
    public static function start_safe_mode(string $login, ?array $cookies = null): int {
        $key = self::ensure_key();
        $session = self::cookie_session($cookies ?? $_COOKIE);
        if ($key === '' || $login === '' || $session === '') {
            return 0;
        }
        $expires = self::now() + self::SAFE_TTL;
        self::write_cookie(self::safe_cookie_value($login, $session, $expires, $key), $expires);
        return $expires;
    }

    public static function stop_safe_mode(): void {
        self::write_cookie('', self::now() - 3600);
    }

    /**
     * MU phase: does admin safe mode apply to this request? Handles the emergency link (admin requests only)
     * before the cookie. Registers the late user check when it applies.
     */
    public static function admin_safe_mode_for_request(string $request_type, ?array $get = null, ?array $cookies = null): bool {
        if (!in_array($request_type, self::SAFE_REQUEST_TYPES, true)) {
            return false;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- signed one-time token, checked below.
        $get = $get ?? $_GET;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $cookies = $cookies ?? $_COOKIE;
        $login = self::cookie_login($cookies);
        if ($login === '') {
            return false;
        }

        if ($request_type === 'admin' && isset($get[self::EMERGENCY_PARAM]) && is_string($get[self::EMERGENCY_PARAM])) {
            // Checked only: the login is still an unverified hint here. late_check() consumes the token and writes
            // the cookie once WordPress has validated the user.
            if (self::check_emergency_token($get[self::EMERGENCY_PARAM], $login)) {
                self::$state['safe'] = $login;
                self::$state['emergency'] = $get[self::EMERGENCY_PARAM];
                self::register_late_check();
                return true;
            }
        }

        if (self::safe_mode_expires($cookies) > 0) {
            self::$state['safe'] = $login;
            self::register_late_check();
            return true;
        }
        return false;
    }

    /**
     * Did this request start admin safe mode from an emergency link?
     */
    public static function started_by_emergency(): bool {
        return self::$state['emergency'] !== '';
    }

    // -- Emergency link ------------------------------------------------------------------------------

    /**
     * Create the emergency token of $login (replaces an earlier one). Returns the token, '' on failure.
     */
    public static function create_emergency_token(string $login): string {
        $key = self::ensure_key();
        $login = strtolower($login);
        if ($key === '' || $login === '') {
            return '';
        }
        $id = self::random_id();
        if ($id === '') {
            return '';
        }
        $expires = self::now() + self::EMERGENCY_TTL;
        $links = self::emergency_links();
        $links[hash('sha256', $login)] = ['id' => $id, 'expires' => $expires, 'created' => self::now()];
        self::save_emergency_links($links);
        return $id . '-' . $expires . '-' . self::sign('emergency', [$id, $expires, $login], $key);
    }

    /**
     * Stored emergency link of $login (without the token), null when none is valid.
     *
     * @return array{expires:int,created:int}|null
     */
    public static function emergency_link_of(string $login): ?array {
        $entry = self::emergency_links()[hash('sha256', strtolower($login))] ?? null;
        if (!is_array($entry) || (int) ($entry['expires'] ?? 0) <= self::now()) {
            return null;
        }
        return ['expires' => (int) $entry['expires'], 'created' => (int) ($entry['created'] ?? 0)];
    }

    public static function revoke_emergency_token(string $login): void {
        $links = self::emergency_links();
        unset($links[hash('sha256', strtolower($login))]);
        self::save_emergency_links($links);
    }

    /**
     * An emergency link stops working when its owner's password, role or account changes (all request types,
     * also a password reset on wp-login.php).
     */
    public static function register_revoke_hooks(): void {
        foreach (['after_password_reset', 'set_user_role', 'delete_user', 'remove_user_from_blog'] as $hook) {
            add_action($hook, [__CLASS__, 'revoke_for_user'], 10, 1);
        }
        add_action('profile_update', [__CLASS__, 'revoke_on_password_change'], 10, 3);
    }

    /**
     * profile_update: revoke the emergency link when the password changed (WP 5.8+ passes the new user data).
     *
     * @param int   $user_id
     * @param mixed $old_user
     * @param mixed $data
     */
    public static function revoke_on_password_change($user_id, $old_user = null, $data = []): void {
        if (is_object($old_user) && is_array($data) && isset($data['user_pass']) && $data['user_pass'] !== ($old_user->user_pass ?? '')) {
            self::revoke_for_user($old_user);
        }
    }

    /**
     * Revoke the emergency link of a user whose password, role or account changed.
     *
     * @param mixed $user WP_User or user id.
     */
    public static function revoke_for_user($user): void {
        if (is_numeric($user) && function_exists('get_userdata')) {
            $user = get_userdata((int) $user);
        }
        if (is_object($user) && !empty($user->user_login)) {
            self::revoke_emergency_token((string) $user->user_login);
        }
    }

    /**
     * Check and consume an emergency token of $login: see check_emergency_token(), then the stored record is
     * deleted (one-time).
     */
    public static function consume_emergency_token(string $token, string $login): bool {
        if (!self::check_emergency_token($token, $login)) {
            return false;
        }
        $links = self::emergency_links();
        unset($links[hash('sha256', strtolower($login))]);
        self::save_emergency_links($links);
        return true;
    }

    /**
     * Is this a valid emergency token of $login: format, expiry, signature, stored record? Changes nothing.
     */
    public static function check_emergency_token(string $token, string $login): bool {
        $key = self::key();
        $login = strtolower($login);
        if ($key === '' || $login === '' || !preg_match('/^([0-9a-f]{32})-([0-9]{1,12})-([0-9a-f]{64})$/D', $token, $m)) {
            return false;
        }
        $id = $m[1];
        $expires = (int) $m[2];
        if ($expires <= self::now() || $expires > self::now() + self::EMERGENCY_TTL + 60) {
            return false;
        }
        if (!hash_equals(self::sign('emergency', [$id, $expires, $login], $key), $m[3])) {
            return false;
        }
        $links = self::emergency_links();
        $hash = hash('sha256', $login);
        $entry = $links[$hash] ?? null;
        return is_array($entry) && is_string($entry['id'] ?? null) && hash_equals($entry['id'], $id) && (int) ($entry['expires'] ?? 0) === $expires;
    }

    private static function emergency_links(): array {
        $links = get_option(self::EMERGENCY_OPTION, []);
        if (!is_array($links)) {
            return [];
        }
        // Drop expired records on every read.
        return array_filter($links, static function ($entry) {
            return is_array($entry) && (int) ($entry['expires'] ?? 0) > self::now();
        });
    }

    private static function save_emergency_links(array $links): void {
        if ($links === []) {
            delete_option(self::EMERGENCY_OPTION);
            return;
        }
        if (!add_option(self::EMERGENCY_OPTION, $links, '', 'no')) {
            update_option(self::EMERGENCY_OPTION, $links, false);
        }
    }

    // -- Preview of unsaved rules --------------------------------------------------------------------

    /**
     * Store a proposed rule set for one request of this user. Returns the token, '' on failure.
     *
     * @param array $rules Full proposed value of the rule option of the scope, already sanitized.
     */
    public static function create_preview_token(int $user_id, string $login, string $scope, array $rules): string {
        $key = self::ensure_key();
        $login = strtolower($login);
        if ($key === '' || $user_id <= 0 || $login === '' || !in_array($scope, self::PREVIEW_SCOPES, true)) {
            return '';
        }
        $id = self::random_id();
        if ($id === '') {
            return '';
        }
        $expires = self::now() + self::PREVIEW_TTL;
        set_transient(self::PREVIEW_PREFIX . $id, [
            'user' => $user_id,
            'login' => hash('sha256', $login),
            'scope' => $scope,
            'rules' => $rules,
            'expires' => $expires,
        ], self::PREVIEW_TTL);
        return $id . '-' . $expires . '-' . self::sign('preview', [$id, $expires, $login, $user_id, $scope], $key);
    }

    /**
     * Check and consume a preview token: format, expiry, signature bound to the login, stored record (deleted on
     * use), scope matching the request type.
     *
     * @return array{user:int,scope:string,rules:array,expires:int}|null
     */
    public static function consume_preview_token(string $token, string $login, string $request_type) {
        $key = self::key();
        $login = strtolower($login);
        if ($key === '' || $login === '' || !preg_match('/^([0-9a-f]{32})-([0-9]{1,12})-([0-9a-f]{64})$/D', $token, $m)) {
            return null;
        }
        $id = $m[1];
        $expires = (int) $m[2];
        if ($expires <= self::now() || $expires > self::now() + self::PREVIEW_TTL + 60) {
            return null;
        }
        $record = get_transient(self::PREVIEW_PREFIX . $id);
        if (!is_array($record)) {
            return null;
        }
        $user = (int) ($record['user'] ?? 0);
        $scope = (string) ($record['scope'] ?? '');
        if (!hash_equals(self::sign('preview', [$id, $expires, $login, $user, $scope], $key), $m[3])) {
            return null;
        }
        // Signed for this browser: one-time from here on, whatever the outcome.
        delete_transient(self::PREVIEW_PREFIX . $id);
        if ((int) ($record['expires'] ?? 0) !== $expires || !hash_equals((string) ($record['login'] ?? ''), hash('sha256', $login))
            || $scope !== $request_type || !is_array($record['rules'] ?? null)) {
            return null;
        }
        return ['user' => $user, 'scope' => $scope, 'rules' => $record['rules'], 'expires' => $expires];
    }

    /**
     * MU phase: the preview of this request (token in the URL), null when there is none or it is not valid.
     */
    public static function preview_for_request(string $request_type, ?array $get = null, ?array $cookies = null) {
        if (!in_array($request_type, self::PREVIEW_SCOPES, true)) {
            return null;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- signed one-time token, checked below.
        $get = $get ?? $_GET;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $token = $get[self::PREVIEW_PARAM] ?? '';
        if (!is_string($token) || $token === '') {
            return null;
        }
        $login = self::cookie_login($cookies ?? $_COOKIE);
        $preview = self::consume_preview_token($token, $login, $request_type);
        if ($preview !== null) {
            self::$state['preview'] = $preview + ['login' => $login];
            self::register_late_check();
        }
        return $preview;
    }

    // -- Late check (pluggable functions available) --------------------------------------------------

    private static function register_late_check(): void {
        if (!self::$late_check && function_exists('add_action')) {
            self::$late_check = true;
            add_action('init', [__CLASS__, 'late_check'], 0);
        }
    }

    /**
     * Compare what the MU phase trusted with the real user: a preview of another user or of a non-administrator
     * ends with 403, a safe-mode cookie that is not the current administrator's is cleared.
     */
    public static function late_check(): void {
        if (!function_exists('wp_get_current_user')) {
            return;
        }
        $user = wp_get_current_user();
        $login = $user && !empty($user->user_login) ? strtolower((string) $user->user_login) : '';
        $admin = $login !== '' && current_user_can('manage_options');

        $preview = self::$state['preview'];
        if (is_array($preview) && (!$admin || (int) $user->ID !== (int) $preview['user'] || $login !== $preview['login'])) {
            self::$state['preview'] = null;
            wp_die(esc_html__('This preview link is not valid for you.', 'altos'), '', ['response' => 403]);
        }

        if (self::$state['safe'] !== '' && (!$admin || $login !== self::$state['safe'])) {
            self::$state['safe'] = '';
            self::$state['emergency'] = '';
            self::stop_safe_mode();
            return;
        }

        // Emergency link of the validated owner: consume it now and start safe mode for this login session.
        if (self::$state['emergency'] !== '') {
            $token = self::$state['emergency'];
            if (!self::consume_emergency_token($token, $login) || self::start_safe_mode($login) === 0) {
                self::$state['emergency'] = '';
            }
        }
    }

    // -- Cookie writing ------------------------------------------------------------------------------

    private static function write_cookie(string $value, int $expires): void {
        if (self::$cookie_writer !== null) {
            (self::$cookie_writer)($value, $expires);
        } elseif (!headers_sent()) {
            $paths = [self::cookie_path()];
            $domains = [''];
            if ($value === '') {
                // Also clear copies written with the WordPress cookie paths or domain.
                foreach (['SITECOOKIEPATH', 'COOKIEPATH', 'ADMIN_COOKIE_PATH'] as $constant) {
                    if (defined($constant) && constant($constant)) {
                        $paths[] = (string) constant($constant);
                    }
                }
                $paths[] = '/';
                if (defined('COOKIE_DOMAIN') && COOKIE_DOMAIN) {
                    $domains[] = (string) COOKIE_DOMAIN;
                }
            }
            foreach (array_unique($paths) as $path) {
                foreach ($domains as $domain) {
                    setcookie(self::SAFE_COOKIE, $value, [
                        'expires' => $expires,
                        'path' => $path,
                        'domain' => $domain,
                        'secure' => function_exists('is_ssl') && is_ssl(),
                        'httponly' => true,
                        'samesite' => 'Lax',
                    ]);
                }
            }
        }
        if ($value === '') {
            unset($_COOKIE[self::SAFE_COOKIE]);
        } else {
            $_COOKIE[self::SAFE_COOKIE] = $value;
        }
    }

    /**
     * Cookie path covering wp-admin, admin-ajax and REST: the common part of the siteurl and home paths. Computed
     * from the options in every phase (the cookie constants do not exist yet in the MU phase), host-only cookie.
     */
    public static function cookie_path(): string {
        if (!function_exists('get_option')) {
            return '/';
        }
        $paths = [];
        foreach (['siteurl', 'home'] as $option) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- MU phase, plain path of the URL.
            $path = parse_url((string) get_option($option, ''), PHP_URL_PATH);
            $paths[] = explode('/', trim(is_string($path) ? $path : '', '/'));
        }
        $common = [];
        foreach ($paths[0] as $i => $segment) {
            if ($segment === '' || !isset($paths[1][$i]) || $paths[1][$i] !== $segment) {
                break;
            }
            $common[] = $segment;
        }
        return $common ? '/' . implode('/', $common) . '/' : '/';
    }
}
