<?php
/** Disposable manual ZIP replacement fixture. Never shipped in the plugin. */
if (!defined('ABSPATH') || getenv('ESP_FG_CI_HTTP_AUTH') !== '1' ||
    !defined('DB_NAME') || DB_NAME !== 'esp_fg_lifecycle') { return; }

const ESP_FG_MANUAL_SYNC = '/tmp/esp-fg-manual';
const ESP_FG_MANUAL_PLUGIN = 'easy-slug-protect/easy-slug-protect.php';

// Hold, or break, the REAL Core replacement at the point where it has already
// deleted the old plugin directory and not yet placed the new one.
add_filter('upgrader_clear_destination', static function ($removed, $local, $remote, $extra) {
    $request = ESP_FG_MANUAL_SYNC . '/mode';
    if (is_wp_error($removed) || ($extra['action'] ?? '') !== 'install' ||
        basename((string)$remote) !== 'easy-slug-protect' || !is_file($request)) {
        return $removed;
    }
    $mode = trim((string)file_get_contents($request));
    unlink($request);
    if ($mode === 'fail') {
        return new WP_Error('esp_ci_copy_failed', 'Injected failure after the old files were removed.');
    }
    touch(ESP_FG_MANUAL_SYNC . '/paused');
    for ($i = 0; $i < 3000 && !is_file(ESP_FG_MANUAL_SYNC . '/continue'); ++$i) {
        usleep(100000);
        clearstatcache();
    }
    return is_file(ESP_FG_MANUAL_SYNC . '/continue') ? $removed :
        new WP_Error('esp_ci_pause_timeout', 'The test never resumed the replacement.');
}, PHP_INT_MAX, 4);

add_action('wp_loaded', static function () {
    $action = $_GET['esp_fg_ci_manual'] ?? '';
    if (!in_array($action, ['setup', 'status', 'teardown'], true)) { return; }
    header('Cache-Control: no-store');
    header('Content-Type: application/json');
    $uploads = wp_upload_dir(null, false);
    $unlisted = $uploads['basedir'] . '/fg-ci-unlisted.m4a';
    if ($action === 'setup') {
        // The lifecycle site uses plain permalinks; a protected PAGE needs its
        // pretty path. Teardown restores whatever was configured before.
        global $wp_rewrite;
        update_option('esp_fg_ci_manual_permalinks', get_option('permalink_structure'), false);
        $wp_rewrite->set_permalink_structure('/%postname%/');
        flush_rewrite_rules(false);
        $page = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish',
            'post_title' => 'FG CI protected page', 'post_name' => 'fg-test-secret',
            'post_content' => 'FG-CI-PROTECTED-TEXT'], true);
        // An uploads file type ESP does not manage: only a site-side block hides it.
        file_put_contents($unlisted, 'FG-CI-PROTECTED-TEXT');
        echo wp_json_encode(['page' => is_wp_error($page) ? 0 : $page]);
        exit;
    }
    if ($action === 'teardown') {
        global $wp_rewrite;
        $page = get_page_by_path('fg-test-secret');
        $deleted = $page && wp_delete_post($page->ID, true);
        $removed = @unlink($unlisted);
        $wp_rewrite->set_permalink_structure((string)get_option('esp_fg_ci_manual_permalinks'));
        flush_rewrite_rules(false);
        delete_option('esp_fg_ci_manual_permalinks');
        echo wp_json_encode(['removed' => $deleted && $removed]);
        exit;
    }
    // Must also answer while the plugin files are missing or inactive.
    $main = WP_PLUGIN_DIR . '/' . ESP_FG_MANUAL_PLUGIN;
    $runtime = get_option('esp_runtime_state');
    $out = [
        'on_disk' => is_file($main) ? hash_file('sha256', $main) : null,
        'enabled' => in_array(ESP_FG_MANUAL_PLUGIN, (array)get_option('active_plugins'), true),
        'loaded' => defined('ESP_VERSION'),
        'runtime' => is_array($runtime) ? ($runtime['state'] ?? null) : null,
        'route' => get_option('esp_fast_gate_v2_route', 'legacy'),
        'gate_option' => (string)get_option('esp_fast_gate_v2_active', '0'),
        'maintenance' => is_file(ABSPATH . '.maintenance'),
    ];
    if (class_exists('ESP_Fast_Gate_Deployment')) {
        $db = ESP_Fast_Gate_WP::ledger(false);
        $out['serving'] = $db && $db->serving();
        $out['rewrite_current'] = ESP_Media_Protection::audit_rewrite_policy() === true;
        $out['index'] = ESP_Fast_Gate_Deployment::index_preflight();
    }
    echo wp_json_encode($out);
    exit;
}, 100);
