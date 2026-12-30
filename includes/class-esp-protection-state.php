<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * リクエスト開始時に保護状態を検証する認可ゲート。
 * 更新失敗や保護設定の読み取り不能を、公開レスポンスに置き換えない。
 *
 * ここでは起動時の拒否制御を担当し、永続的な移行状態の管理は
 * #44の後続実装（ESP_Migrator）で扱う。
 */
final class ESP_Protection_State {
    /**
     * 通常リクエストの軽量ゲート。更新・DB版・Rewriteの検査は行わない。
     * READYはあくまで既知のセットアップ状態であり、個々の認可を代替しない。
     */
    const RUNTIME_STATE_OPTION = 'esp_runtime_state';
    const AUDIT_OPTION = 'esp_integrity_last_audit';
    /** 更新ジョブの終了を確認した管理者にのみ復旧を許可する下限。 */
    private const STUCK_UPGRADE_SECONDS = 1800;

    /** 同じPHPリクエストでの再入検証も防ぐ。 */
    private static $verification_in_progress = false;

    private const VALID_STATES = [
        'READY', 'PENDING', 'FAILED', 'UNKNOWN', 'UPDATING', 'VERIFY_REQUIRED',
    ];

    /**
     * 永続状態の読取窓口。旧文字列形式は検証済み版を持たないものとして扱う。
     * 不正なデータをREADYと解釈しない。未登録のみ初回検証の対象にする。
     *
     * @return array{state: string|null, version: string|null}
     */
    private static function get_runtime_state() {
        return self::normalize_runtime_state(get_option(self::RUNTIME_STATE_OPTION, null));
    }

    /** Apply identical validation to WordPress cached reads and direct SQL snapshots. */
    private static function normalize_runtime_state($stored) {
        if ($stored === null) {
            return ['state' => null, 'version' => null];
        }
        if (is_string($stored) && in_array($stored, self::VALID_STATES, true)) {
            return ['state' => $stored, 'version' => null];
        }
        if (is_array($stored) &&
            isset($stored['state']) && is_string($stored['state']) &&
            in_array($stored['state'], self::VALID_STATES, true)) {
            $version = $stored['version'] ?? null;
            $result = [
                'state' => $stored['state'],
                'version' => is_string($version) && $version !== '' ? $version : null,
            ];
            if ($stored['state'] === 'UPDATING') {
                $since = $stored['since'] ?? null;
                $result['since'] = is_int($since) && $since > 0 ? $since : null;
            }
            return $result;
        }
        return ['state' => 'UNKNOWN', 'version' => null];
    }

    /** READYは現在実行中のコードによる保護前提の検証を完了して初めて有効。 */
    private static function is_verified_ready($runtime) {
        return $runtime['state'] === 'READY' && $runtime['version'] === ESP_VERSION;
    }

    /**
     * 新しいコードによる状態・版印を見た旧PHPワーカーは共有状態を書かない。
     * リクエスト自身は非READYで拒否する。正式なロールバックは#44で扱う。
     */
    private static function is_stale_worker($runtime = null) {
        if ($runtime === null) {
            $runtime = self::get_runtime_state();
        }
        $verified_version = $runtime['version'] ?? null;
        $installed_version = get_option(ESP_Config::VERSION_OPTION_KEY, null);
        return (is_string($verified_version) &&
                version_compare($verified_version, ESP_VERSION, '>')) ||
            (is_string($installed_version) &&
                version_compare($installed_version, ESP_VERSION, '>'));
    }

    /**
     * 有効化のDDL・設定更新より前に確認する。新しいESPが作成したDBを
     * 古いZIPのdbDeltaで変更してから拒否する順序は認めない。
     */
    public static function can_run_activation_migration() {
        if (self::is_stale_worker()) {
            return false;
        }
        $stored = get_option('esp_db_version', null);
        $required = (int) ESP_Config::OPTION_DEFAULTS['db_version'];
        return !((is_int($stored) || (is_string($stored) && ctype_digit($stored))) &&
            (int) $stored > $required);
    }

    /** 旧READYやコードの手動差し替えも、一度限りの検証へ誘導する。 */
    private static function needs_verification($runtime) {
        return in_array($runtime['state'], [null, 'PENDING', 'VERIFY_REQUIRED'], true) ||
            ($runtime['state'] === 'READY' && !self::is_verified_ready($runtime));
    }

    public static function boot($setup) {
        $runtime = self::get_runtime_state();
        // 新版がすでに検証済みなら、残存する旧PHPプロセスは状態に触れず
        // 自リクエストのみ拒否する（READY@新版をFAILEDで上書きしない）。
        if (self::is_stale_worker($runtime)) {
            self::register_failure_hooks(get_option(ESP_Config::OPTION_KEY, null));
            return false;
        }
        // READYの通常アクセスでは軽量な版照合だけ。DB版・Rewriteの検査はしない。
        if (self::needs_verification($runtime)) {
            self::verify_once($setup);
            $runtime = self::get_runtime_state();
        }
        $settings = get_option(ESP_Config::OPTION_KEY, null);
        if (self::is_verified_ready($runtime) && self::valid_settings($settings)) {
            return true;
        }
        self::register_failure_hooks($settings);
        return false;
    }

    /**
     * WP-CLI有効化ではSERVER_SOFTWAREが無い場合、WebのRewriteを実証できない。
     * 保護済みメディアが無いと確認できる時だけ検証を次のHTTPへ延期する。
     * 保護メディアあり／件数不明を延期してしまうと、PHP起動前の静的直URLが
     * 再有効化直後から公開され得るため、CLIの有効化失敗として明示する。
     */
    public static function defer_cli_activation_verification() {
        if (!(defined('WP_CLI') && WP_CLI) ||
            trim((string) ($_SERVER['SERVER_SOFTWARE'] ?? '')) !== '') {
            return false;
        }
        $settings = get_option(ESP_Config::OPTION_KEY, null);
        if (!self::valid_settings($settings)) {
            error_log('ESP: CLI activation cannot verify protection settings');
            return false;
        }
        $media_on = !isset($settings['media']) || !is_array($settings['media']) ||
            !array_key_exists('enabled', $settings['media']) ||
            (bool) $settings['media']['enabled'];
        if ($media_on && (!class_exists('ESP_Media_Protection') ||
            ESP_Media_Protection::protected_media_records_exist() !== false)) {
            // 失敗後もFAILEDに固定せず、明示的Webサーバー指定で再有効化可能。
            self::set_runtime_state('VERIFY_REQUIRED');
            error_log('ESP: CLI activation requires verified web-server context when protected media exist');
            return false;
        }
        return self::set_runtime_state('VERIFY_REQUIRED');
    }

    /** WordPress更新開始・完了、単発Cron、管理者復旧を登録する。 */
    public static function register_runtime_hooks($setup) {
        add_filter('upgrader_pre_install', [self::class, 'before_plugin_upgrade'], 10, 2);
        add_filter('upgrader_post_install', [self::class, 'after_plugin_upgrade'], 10, 3);
        add_filter('upgrader_install_package_result', [self::class, 'after_install_package_result'], 10, 2);
        add_action('upgrader_process_complete', [self::class, 'upgrade_process_complete'], 10, 2);
        add_action('esp_verify_runtime_once', static function () use ($setup) {
            self::verify_once($setup);
        });
        add_action('admin_notices', [self::class, 'render_audit_notice']);
        add_action('admin_post_esp_recheck_audit', [self::class, 'handle_audit_recheck']);
        add_action('admin_post_esp_recover_stuck_upgrade', static function () use ($setup) {
            if (!current_user_can('manage_options')) {
                wp_die(__('操作権限がありません。', ESP_Config::TEXT_DOMAIN), '', ['response' => 403]);
            }
            check_admin_referer('esp_recover_stuck_upgrade');
            $confirmed = isset($_POST['confirm_upgrade_stopped']) &&
                $_POST['confirm_upgrade_stopped'] === '1';
            if (!$confirmed || !self::recover_stuck_upgrade($setup, true)) {
                wp_die(__('更新の停止確認、経過時間、または排他ロックを確認できないため、復旧できません。', ESP_Config::TEXT_DOMAIN),
                    '', ['response' => 409]);
            }
            wp_safe_redirect(admin_url('admin.php?page=esp-settings'));
            exit;
        });
        add_action('admin_post_esp_verify_runtime', static function () use ($setup) {
            if (!current_user_can('manage_options')) {
                wp_die(__('操作権限がありません。', ESP_Config::TEXT_DOMAIN), '', ['response' => 403]);
            }
            check_admin_referer('esp_verify_runtime');
            self::verify_and_commit($setup);
            wp_safe_redirect(admin_url('admin.php?page=esp-settings'));
            exit;
        });
    }

    /**
     * 初回導入・検証待ちに限り一度だけ厳密検証する。
     * 排他が取れない別リクエストは一時的に拒否し、未検証で通過させない。
     * FAILED/UPDATINGを自動解除しない。復旧用の管理画面は利用できる。
     */
    private static function verify_once($setup) {
        $runtime = self::get_runtime_state();
        if (!self::needs_verification($runtime)) {
            return self::is_verified_ready($runtime);
        }
        // WP-CLIのサーバー種別不明はRewriteの検証失敗を意味しない。
        // 検証待ちを維持し、Webサーバー情報のある最初のHTTPアクセスへ委ねる。
        // CLIの一時CronがFAILEDを永続化して自動復帰を妨げないようにする。
        if (defined('WP_CLI') && WP_CLI &&
            trim((string) ($_SERVER['SERVER_SOFTWARE'] ?? '')) === '') {
            return false;
        }
        if (class_exists('ESP_Updater') && !ESP_Updater::can_finish_now()) {
            ESP_Updater::schedule_retry();
            return false;
        }
        return self::verify_and_commit($setup, true);
    }

    /**
     * 対象プラグインの識別。単体/一括の install_package() には
     * plugin のみが渡ることがあるため、type/action は存在する場合だけ検証する。
     */
    private static function is_esp_install($extra) {
        if (!is_array($extra) ||
            (isset($extra['type']) && $extra['type'] !== 'plugin') ||
            (isset($extra['action']) && $extra['action'] !== 'update')) {
            return false;
        }
        return isset($extra['plugin']) &&
            $extra['plugin'] === plugin_basename(ESP_PATH . 'easy-slug-protect.php');
    }

    /** upgrader_process_complete はtype/actionを持つ別形式のイベント。 */
    private static function is_esp_completed_update($extra) {
        if (!is_array($extra) || ($extra['type'] ?? '') !== 'plugin' ||
            ($extra['action'] ?? '') !== 'update') {
            return false;
        }
        $plugin = plugin_basename(ESP_PATH . 'easy-slug-protect.php');
        return ($extra['plugin'] ?? null) === $plugin ||
            (isset($extra['plugins']) && is_array($extra['plugins']) &&
                in_array($plugin, $extra['plugins'], true));
    }

    /** インストール開始前に、更新中フラグの永続化に成功した場合のみ続行。 */
    public static function before_plugin_upgrade($response, $hook_extra) {
        if (is_wp_error($response) || !self::is_esp_install($hook_extra)) {
            return $response;
        }
        if (!self::set_runtime_state('UPDATING', null, null, 2)) {
            return new WP_Error('esp_upgrade_pending_unavailable',
                __('保護状態を更新中として記録できないため、ESPの更新を中止しました。', ESP_Config::TEXT_DOMAIN));
        }
        return $response;
    }

    /**
     * 置換完了の判定は旧PHPコードで行われ得る。
     * 新コードによる一度限りの検証を予約し、ここではREADYにしない。
     */
    public static function after_plugin_upgrade($response, $hook_extra, $result) {
        if (is_wp_error($response) || $response === false ||
            !self::is_esp_install($hook_extra)) {
            return $response;
        }
        // 他のpost_installフィルターによる失敗やWPのロールバックも
        // 考慮し、最終状態への遷移はリクエスト終了時に行う。
        self::schedule_verification_after_shutdown();
        return $response;
    }

    /**
     * install_package()が失敗した場合、WPのバックアップ復元はshutdownで
     * 行われ得る。復元完了後に検証待ちへ遷移させる。
     */
    public static function after_install_package_result($result, $hook_extra) {
        if (self::is_esp_install($hook_extra) &&
            (is_wp_error($result) || $result === false) &&
            self::get_runtime_state()['state'] === 'UPDATING') {
            self::schedule_verification_after_shutdown();
        }
        // ZIPの手動上書きには更新中印がなく、版番号が同じ別ビルドは版照合でも
        // 検出できない。配置できたら、新コードに一度だけ検証し直させる。
        if (self::is_manual_replacement($result, $hook_extra) &&
            !self::request_verification('READY')) {
            return new WP_Error('esp_verification_not_recorded',
                __('プラグインのファイルは置き換わりましたが、再検証を記録できませんでした。同じZIPをもう一度上書きしてください。', ESP_Config::TEXT_DOMAIN));
        }
        return $result;
    }

    /**
     * 管理画面のZIP上書きと wp plugin install --force は action=install で届き、
     * 対象プラグイン名を持たない。配置先フォルダが自分自身の場合だけ該当する。
     */
    private static function is_manual_replacement($result, $extra) {
        return is_array($result) && is_array($extra) &&
            ($extra['type'] ?? '') === 'plugin' &&
            ($extra['action'] ?? '') === 'install' &&
            ($result['destination_name'] ?? null) ===
                dirname(plugin_basename(ESP_PATH . 'easy-slug-protect.php'));
    }

    public static function upgrade_process_complete($upgrader, $hook_extra) {
        if (!self::is_esp_completed_update($hook_extra) ||
            self::get_runtime_state()['state'] !== 'UPDATING') {
            return;
        }
        // 一括更新の一部失敗も扱う。成功時はpost_installですでに遷移済み。
        self::schedule_verification_after_shutdown();
    }

    private static function schedule_verification_after_shutdown() {
        // WP_Upgraderのshutdown時ロールバック（優先度10）より後で処理する。
        add_action('shutdown', [self::class, 'mark_verification_required'], 200);
    }

    public static function mark_verification_required() {
        self::request_verification('UPDATING');
    }

    /**
     * 想定した状態からだけ遷移する。FAILEDなど管理者対応が必要な状態は解除しない。
     * ロックを取れない間は、旧コードの検証がこの後READYを確定し得るため失敗とする。
     *
     * @return bool 未検証のコードがREADYのまま動かないと確認できたか
     */
    private static function request_verification($expected_state) {
        $lock = self::acquire_verification_lock(2);
        if ($lock === null) {
            return false;
        }
        try {
            $stored = self::stored_runtime_row();
            if ($stored === false) {
                return false;
            }
            $current = self::normalize_runtime_state(
                $stored === null ? null : maybe_unserialize($stored['option_value']));
            if ($current['state'] !== $expected_state) {
                return true;
            }
            if (!self::set_runtime_state('VERIFY_REQUIRED', $lock, $expected_state)) {
                return false;
            }
        } finally {
            self::release_verification_lock($lock);
        }
        if (!wp_next_scheduled('esp_verify_runtime_once')) {
            wp_schedule_single_event(time(), 'esp_verify_runtime_once');
        }
        return true;
    }

    /**
     * state/versionを同じオプションに保存する。
     * READYの確定時だけESP_VERSIONを刻み、それ以外は最後の検証済み版を保持。
     * 版印は更新・移行の完了ではなく、保護前提の検証成功を意味する。
     */
    private static function set_runtime_state($state, $held_lock = null, $expected_state = null, $lock_timeout = 0) {
        if (!in_array($state, self::VALID_STATES, true)) {
            return false;
        }
        // The same MySQL connection owns the lock and performs the write.
        // wpdb may reconnect/replay a query; server-side ownership and the
        // exact previous option bytes are therefore part of the SQL predicate.
        $lock = $held_lock ?? self::acquire_verification_lock($lock_timeout);
        if ($lock === null) {
            return false;
        }
        try {
            if (!self::owns_verification_lock($lock)) {
                return false;
            }
            global $wpdb;
            $stored = self::stored_runtime_row();
            if ($stored === false) {
                return false;
            }
            $current = self::normalize_runtime_state(
                $stored === null ? null : maybe_unserialize($stored['option_value']));
            if (($expected_state !== null && $current['state'] !== $expected_state) ||
                self::is_stale_worker($current) ||
                ($state === 'UPDATING' && $current['state'] === 'UPDATING') ||
                ($state === 'PENDING' && $current['state'] === 'UPDATING' &&
                    $expected_state !== 'UPDATING') ||
                !self::owns_verification_lock($lock)) {
                return false;
            }
            $runtime = [
                'state' => $state,
                'version' => $state === 'READY' ? ESP_VERSION : $current['version'],
            ];
            if ($state === 'UPDATING') {
                $runtime['since'] = time();
            }
            $value = maybe_serialize($runtime);
            if ($stored === null) {
                // No option exists yet: an atomic conditional INSERT. An
                // intervening insert must not become an unconditional UPDATE.
                $write = $wpdb->prepare(
                    "INSERT IGNORE INTO `{$wpdb->options}` (option_name, option_value, autoload)
                     SELECT %s, %s, 'no'
                     WHERE IS_USED_LOCK(%s) = CONNECTION_ID() AND CONNECTION_ID() = %d",
                    self::RUNTIME_STATE_OPTION, $value, $lock['name'], $lock['connection']);
            } else {
                // The comparison is on serialized bytes, not PHP's cached
                // state; a second writer may have changed state since SELECT.
                $write = $wpdb->prepare(
                    "UPDATE `{$wpdb->options}` SET option_value = %s, autoload = 'no'
                     WHERE option_name = %s AND BINARY option_value = BINARY %s
                       AND IS_USED_LOCK(%s) = CONNECTION_ID() AND CONNECTION_ID() = %d",
                    $value, self::RUNTIME_STATE_OPTION, $stored['option_value'],
                    $lock['name'], $lock['connection']);
            }
            $written = $wpdb->query($write);
            // A zero-row UPDATE is permissible only for a byte-identical
            // no-op. In every other case it indicates a lost lock or CAS race.
            if ($written === false || ($written !== 1 &&
                ($stored === null || $stored['option_value'] !== $value))) {
                return false;
            }
            if (!self::owns_verification_lock($lock)) {
                return false;
            }
            self::refresh_runtime_state_cache();
            $saved = self::stored_runtime_row();
            if (!is_array($saved) || $saved['option_value'] !== $value ||
                !self::owns_verification_lock($lock)) {
                return false;
            }
            return true;
        } finally {
            if ($held_lock === null) {
                self::release_verification_lock($lock);
            }
        }
    }

    /** キャッシュを経由しない保存値。未登録は null、読み取り失敗は false。 */
    private static function stored_runtime_row() {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s",
            self::RUNTIME_STATE_OPTION), ARRAY_A);
        return $wpdb->last_error !== '' ? false : $row;
    }

    /** 状態はautoload対象から外し、ロック取得後に最新値を読み直す。 */
    private static function refresh_runtime_state_cache() {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete(self::RUNTIME_STATE_OPTION, 'options');
            wp_cache_delete(ESP_Config::VERSION_OPTION_KEY, 'options');
            wp_cache_delete('notoptions', 'options');
        }
    }

    /**
     * 管理者が更新ジョブ停止を確認したときだけUPDATINGの行き止まりを解除。
     * 無操作では解除しない。レガシーのsince無しは明示確認の下でのみ許容。
     */
    public static function recover_stuck_upgrade($setup, $confirmed = false) {
        if ($confirmed !== true || !current_user_can('manage_options')) {
            return false;
        }
        $lock = self::acquire_verification_lock(2);
        if ($lock === null) {
            return false;
        }
        try {
            self::refresh_runtime_state_cache();
            $runtime = self::get_runtime_state();
            if ($runtime['state'] !== 'UPDATING' || self::is_stale_worker($runtime)) {
                return false;
            }
            $since = $runtime['since'] ?? null;
            if ($since !== null && time() - $since < self::STUCK_UPGRADE_SECONDS) {
                return false;
            }
            if (!self::set_runtime_state('PENDING', $lock, 'UPDATING')) {
                return false;
            }
        } finally {
            self::release_verification_lock($lock);
        }
        // ロックを一度解放し、通常の検証ロックでスキーマ・Rewriteを確認。
        // 再検証に失敗しても未検証状態から勝手にREADYへは進めない。
        return self::verify_and_commit($setup);
    }

    /** 管理者による検証、プラグイン有効化、更新後の復旧でのみ実行する。 */
    /**
     * MySQL/MariaDB の接続単位ロックを WordPress の $wpdb 経由で取得する。
     * タイムアウトで「所有中のロックを削除」する実装はしない。
     * DB接続終了時にはサーバーが自動解放する。
     */
    public static function acquire_verification_lock($timeout = 0) {
        global $wpdb;
        if (!is_object($wpdb) || !isset($wpdb->prefix)) {
            return null;
        }
        $name = 'esp_verify_' . md5((defined('DB_NAME') ? DB_NAME : '') . ':' . $wpdb->prefix);
        $result = $wpdb->get_var($wpdb->prepare(
            'SELECT GET_LOCK(%s, %d)', $name, $timeout));
        if ((string) $result !== '1') {
            return null;
        }
        $connection = $wpdb->get_var('SELECT CONNECTION_ID()');
        if (!is_numeric($connection)) {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
            return null;
        }
        return ['name' => $name, 'connection' => (string) $connection];
    }

    /**
     * wpdb が途中で自動再接続した場合はロックを失ったものと扱う。
     * 他の検証が獲得した新しいロックを解放したりREADY確定したりしない。
     */
    public static function owns_verification_lock($lock) {
        global $wpdb;
        $owner = $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)', $lock['name']));
        $connection = $wpdb->get_var('SELECT CONNECTION_ID()');
        return is_numeric($owner) && is_numeric($connection) &&
            (string) $owner === $lock['connection'] &&
            (string) $connection === $lock['connection'];
    }

    public static function release_verification_lock($lock) {
        global $wpdb;
        if (self::owns_verification_lock($lock)) {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock['name']));
        }
    }

    /** 管理者による検証、プラグイン有効化、更新後の復旧でのみ実行する。 */
    public static function verify_and_commit($setup, $only_if_pending = false) {
        if (self::$verification_in_progress) {
            return false;
        }
        $lock = self::acquire_verification_lock();
        if ($lock === null) {
            return false; // 他リクエストが検証中 / DBロック利用不可
        }
        self::$verification_in_progress = true;
        try {
            // GET_LOCK取得待ちの間に別プロセスがREADYへ遷移したなら、
            // 初回アクセスの自動検証をもう一度実行しない。
            self::refresh_runtime_state_cache();
            $runtime = self::get_runtime_state();
            // updaterが置換・復元中なら手動の再検証でもREADYへ進めない。
            // UPDATINGはshutdownの復旧判定まで維持する。
            if ($runtime['state'] === 'UPDATING') {
                return false;
            }
            if ($only_if_pending && !self::needs_verification($runtime)) {
                return self::is_verified_ready($runtime);
            }
            return self::verify_and_commit_unlocked($setup, $lock);
        } finally {
            self::release_verification_lock($lock);
            self::$verification_in_progress = false;
        }
    }

    private static function verify_and_commit_unlocked($setup, $lock) {
        if (!self::owns_verification_lock($lock) ||
            self::is_stale_worker() ||
            !self::set_runtime_state('PENDING', $lock)) {
            return false;
        }
        $ready = false;
        try {
            // #44の互換判定がない間、検証済み版や更新版印より古いコードを
            // 単に「移行不要」と扱ってREADYにしない（手動ロールバックを含む）。
            $last_verified = self::get_runtime_state()['version'];
            $installed_version = get_option(ESP_Config::VERSION_OPTION_KEY, null);
            $downgrade = ($last_verified !== null &&
                    version_compare($last_verified, ESP_VERSION, '>')) ||
                (is_string($installed_version) &&
                    version_compare($installed_version, ESP_VERSION, '>'));
            if ($downgrade) {
                error_log('ESP: plugin downgrade requires explicit compatibility review');
            } else {
                $ready = $setup->check_plugin_version($lock) === true;
            }
            // バージョン移行の途中でDBが再接続されていれば以後は触らない。
            if (!self::owns_verification_lock($lock)) {
                return false;
            }
            $settings = get_option(ESP_Config::OPTION_KEY, null);
            $ready = $ready && self::valid_settings($settings);
            if ($ready) {
                $stored = get_option('esp_db_version', null);
                $required = (int) ESP_Config::OPTION_DEFAULTS['db_version'];
                $known = is_int($stored) || (is_string($stored) && ctype_digit($stored));
                // 既存サイトではDB版印だけが欠落している場合がある。欠損を
                // 未移行状態と決めつけず、保存済みpath IDと実スキーマの双方で
                // 読み取り専用の互換性確認をする。不正な版印はREADYにしない。
                $missing_marker = $stored === null || $stored === false || $stored === '';
                $ready = ($known
                    ? (int) $stored <= $required
                    : ($missing_marker && self::has_stable_path_ids($settings['path']))) &&
                    self::verify_legacy_security_schema();
            }
            if (!self::owns_verification_lock($lock)) {
                return false;
            }
            if ($ready && class_exists('ESP_Media_Protection')) {
                // PHPの認可を成立させるDB/設定検証と、Webサーバー側のメディア
                // 配信経路の検証を混同しない。Rewriteが更新不能でも通常の
                // ESP_Coreを登録し、投稿・REST・PHPメディアを既存認可で守る。
                // ただし静的直URLの保護は保証せず、異常を管理者へ継続通知する。
                // 新規メディア保護指定/OFF→ONでは、その都度現物のRewriteを
                // 厳密に確認する（ESP_Media_Protection側の事前ガード）。
                try {
                    if (ESP_Media_Protection::ensure_rewrite_policy() !== true &&
                        !get_option('esp_rewrite_last_error', '')) {
                        update_option('esp_rewrite_last_error',
                            'esp_rewrite_unverified', false);
                        if (get_option('esp_rewrite_last_error', '') !==
                            'esp_rewrite_unverified') {
                            // 配信の異常を通知できない状態でREADYにしない。
                            $ready = false;
                        }
                    }
                } catch (\Throwable $rewrite_error) {
                    // 想定されたRewrite競合と、予期しない実行時例外を混同しない。
                    // DB/設定障害の可能性が残る例外はPHP側もfail-closed。
                    error_log('ESP: media Rewrite verification raised an exception');
                    update_option('esp_rewrite_last_error',
                        'esp_rewrite_verify_exception', false);
                    $ready = false;
                }
                // esp_runtime_stateのREADYは内部認可の検証だけを表す。
                // #44の更新後処理完了は、Rewrite等の別検証を必須とする。
            }
        } catch (\Throwable $error) {
            error_log('ESP: explicit runtime verification failed');
            $ready = false;
        }
        // ロック喪失や新版への切替後は旧プロセスから共有状態を変更しない。
        if (!self::owns_verification_lock($lock) || self::is_stale_worker()) {
            return false;
        }
        if (!$ready) {
            error_log('ESP: runtime verification failed; ESP protection requires administrator review');
            self::set_runtime_state('FAILED', $lock);
            return false;
        }
        return self::set_runtime_state('READY', $lock);
    }

    /**
     * 日次WP-Cronからの読取専用監査。Rewriteは修復せず、異常コードだけ保存。
     * 新規保護の直前検査は別途必須とし、Cron遅延へ安全性を依存させない。
     */
    public static function audit() {
        $saved = self::run_audit('daily_hook');
        return is_array($saved) && $saved['errors'] === [];
    }

    // A separate, request-owned advisory lock serializes audit publishers
    // without blocking the runtime verification or the serving path.
    private static function run_audit($source) {
        global $wpdb;
        if (!is_object($wpdb) || !isset($wpdb->prefix)) { return null; }
        $name = 'esp_audit_' . md5((defined('DB_NAME') ? DB_NAME : '') . ':' . $wpdb->prefix);
        $connection = $wpdb->get_var('SELECT CONNECTION_ID()');
        if (!is_numeric($connection) ||
            (string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, 0)) !== '1') {
            return null;
        }
        $lock = ['name'=>$name, 'connection'=>(string)$connection];
        try {
            if (!self::owns_verification_lock($lock)) { return null; }
            if (function_exists('wp_cache_delete')) {
                foreach (['alloptions','notoptions',self::AUDIT_OPTION] as $key) {
                    wp_cache_delete($key, 'options');
                }
            }
            $previous = get_option(self::AUDIT_OPTION, null);
            $errors = [];
            $rewrite = ['status'=>'unknown','reason'=>'audit_not_completed',
                'context'=>in_array(PHP_SAPI, ['cli','phpdbg'], true) ? 'cli' : 'http',
                'server_family'=>'unknown','file_status'=>'unverified'];
            try {
                $settings = get_option(ESP_Config::OPTION_KEY, null);
                if (!self::valid_settings($settings)) { $errors[] = 'settings_invalid'; }
                $stored = get_option('esp_db_version', null);
                $required = (int) ESP_Config::OPTION_DEFAULTS['db_version'];
                if ((is_int($stored) || (is_string($stored) && ctype_digit($stored))) &&
                    (int)$stored > $required) { $errors[] = 'future_schema'; }
                if (!self::verify_legacy_security_schema()) { $errors[] = 'schema_invalid'; }
                if (class_exists('ESP_Media_Protection')) {
                    $rewrite = ESP_Media_Protection::inspect_rewrite_policy();
                }
                $installed_version = get_option(ESP_Config::VERSION_OPTION_KEY, null);
                if ($installed_version !== ESP_VERSION) { $errors[] = 'version_unverified'; }
                if (!self::is_verified_ready(self::get_runtime_state())) { $errors[] = 'runtime_not_ready'; }
            } catch (\Throwable $error) {
                $errors[] = 'audit_exception';
            }
            if ($rewrite['status'] === 'mismatch') { $errors[] = 'rewrite_mismatch'; }
            elseif ($rewrite['status'] === 'unknown') { $errors[] = 'rewrite_unverified'; }

            // Preserve a previous HTTP failure (or a legacy mismatch of
            // unknown provenance) until an equivalent HTTP file check passes.
            // A successful CLI file check can clear its OWN earlier file error.
            $retained = is_array($previous) ? ($previous['rewrite_http_failure'] ?? null) : null;
            if (!is_array($retained) && is_array($previous) && !isset($previous['rewrite']) &&
                in_array('rewrite_mismatch', (array)($previous['errors'] ?? []), true)) {
                $retained = ['checked_at'=>(int)($previous['checked_at'] ?? 0),
                    'server_family'=>'unknown','reason'=>'legacy_audit'];
            }
            $web_family = ($rewrite['context'] ?? '') === 'http' &&
                in_array($rewrite['server_family'] ?? '', ['apache','litespeed','nginx'], true);
            if ($web_family && $rewrite['status'] === 'mismatch') {
                $retained = ['checked_at'=>time(),'server_family'=>$rewrite['server_family'],
                    'reason'=>$rewrite['reason']];
            } elseif ($web_family && $rewrite['status'] === 'ok') {
                $retained = null;
            }
            if (is_array($retained)) { $errors[] = 'rewrite_mismatch'; }
            $now = time();
            $record = ['schema'=>2, 'checked_at'=>$now, 'version'=>ESP_VERSION,
                'source'=>$source,
                'last_daily_hook_at'=>$source === 'daily_hook' ? $now :
                    (int)($previous['last_daily_hook_at'] ?? (!isset($previous['schema']) ? ($previous['checked_at'] ?? 0) : 0)),
                'errors'=>array_values(array_unique($errors)), 'rewrite'=>$rewrite,
                'rewrite_http_failure'=>$retained];
            if (!self::owns_verification_lock($lock)) { return null; }
            $written = update_option(self::AUDIT_OPTION, $record, false);
            // update_option returns false for identical values, too.
            if (!$written && get_option(self::AUDIT_OPTION, null) !== $record) { return null; }
            return $record;
        } finally {
            self::release_verification_lock($lock);
        }
    }

    public static function handle_audit_recheck() {
        if (!current_user_can('manage_options') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(__('操作権限がありません。', ESP_Config::TEXT_DOMAIN), '', ['response'=>403]);
        }
        check_admin_referer('esp_recheck_audit');
        $saved = self::run_audit('manual');
        if (!is_array($saved)) {
            wp_die(__('点検結果を保存できませんでした。DBまたは実行中の点検を確認して再試行してください。',
                ESP_Config::TEXT_DOMAIN), '', ['response'=>503]);
        }
        wp_safe_redirect(admin_url('admin.php?page=esp-settings#esp-daily-audit'));
        exit;
    }

    private static function audit_stale($audit) {
        $checked = is_array($audit) ? (int)($audit['checked_at'] ?? 0) : 0;
        return $checked <= 0 || $checked > time() || time() - $checked > 48 * 3600;
    }

    private static function audit_time($checked) {
        return $checked > 0 ? wp_date('Y-m-d H:i:s T', $checked) : __('未実行', ESP_Config::TEXT_DOMAIN);
    }

    /** Only stored evidence; no schema or filesystem scan on admin load. */
    public static function render_audit_notice() {
        if (!current_user_can('manage_options')) { return; }
        $audit = get_option(self::AUDIT_OPTION, null);
        if (!is_array($audit) || (empty($audit['errors']) && !self::audit_stale($audit))) { return; }
        echo '<div class="notice notice-warning"><p>' .
            esc_html__('Easy Slug Protect: 保存済み定期点検結果に異常、確認不能、または遅延があります。', ESP_Config::TEXT_DOMAIN) . ' ' .
            esc_html(self::audit_time((int)($audit['checked_at'] ?? 0))) . ' ' .
            esc_html(implode(', ', (array)($audit['errors'] ?? []))) .
            ' <a href="' . esc_url(admin_url('admin.php?page=esp-settings#esp-daily-audit')) . '">' .
            esc_html__('点検結果の確認・再実行', ESP_Config::TEXT_DOMAIN) . '</a></p></div>';
    }

    public static function render_audit_panel() {
        if (!current_user_can('manage_options')) { return; }
        $audit = get_option(self::AUDIT_OPTION, null);
        $rewrite = is_array($audit) && is_array($audit['rewrite'] ?? null) ? $audit['rewrite'] : [];
        $labels = [
            'ok'=>__('管理ルールのファイル照合: 正常', ESP_Config::TEXT_DOMAIN),
            'partial'=>__('管理ルールのファイル照合: 正常（サーバー適合性は未確認）', ESP_Config::TEXT_DOMAIN),
            'mismatch'=>__('管理ルールの不整合を検出', ESP_Config::TEXT_DOMAIN),
            'unknown'=>__('Rewriteを確認できませんでした', ESP_Config::TEXT_DOMAIN),
            'external'=>__('外部サーバー設定で管理（未検証）', ESP_Config::TEXT_DOMAIN),
        ];
        echo '<div id="esp-daily-audit"><h2>' . esc_html__('定期点検', ESP_Config::TEXT_DOMAIN) . '</h2><p>' .
            esc_html__('以下は保存された点検結果です。現在のHTTP配信・認可経路を証明するものではありません。', ESP_Config::TEXT_DOMAIN) .
            '</p><p>' . esc_html__('最終点検日時: ', ESP_Config::TEXT_DOMAIN) .
            esc_html(self::audit_time((int)($audit['checked_at'] ?? 0))) . '</p>';
        $daily = (int)($audit['last_daily_hook_at'] ?? (!isset($audit['schema']) ? ($audit['checked_at'] ?? 0) : 0));
        $next = (int)wp_next_scheduled(ESP_Config::DAILY_CLEANUP_HOOK);
        echo '<p>' . esc_html__('日次フック最終実行: ', ESP_Config::TEXT_DOMAIN) .
            esc_html(self::audit_time($daily)) . ' / ' . esc_html__('次回予約: ', ESP_Config::TEXT_DOMAIN) .
            esc_html($next > 0 ? self::audit_time($next) : __('予約なし', ESP_Config::TEXT_DOMAIN)) . '</p>';
        if (self::audit_stale($audit) || ($daily > 0 && time() - $daily > 48 * 3600) ||
            $next <= 0 || $next + 3600 < time()) {
            echo '<p>' . esc_html__('点検結果がない、古い、または日次予約が遅延しています。Cronの設定・実行状況を確認してください。', ESP_Config::TEXT_DOMAIN) . '</p>';
        }
        if (is_array($audit)) {
            echo '<p>' . esc_html__('点検コード: ', ESP_Config::TEXT_DOMAIN) .
                esc_html(empty($audit['errors']) ? __('なし', ESP_Config::TEXT_DOMAIN) : implode(', ', (array)$audit['errors'])) . '</p>';
        }
        if ($rewrite) {
            echo '<p>' . esc_html($labels[$rewrite['status'] ?? 'unknown'] ?? $labels['unknown']) .
                ' (' . esc_html(($rewrite['context'] ?? 'unknown') . ' / ' . ($rewrite['server_family'] ?? 'unknown') .
                ' / ' . ($rewrite['reason'] ?? 'unknown')) . ')</p>';
        }
        if (is_array($audit['rewrite_http_failure'] ?? null)) {
            echo '<p>' . esc_html__('以前のRewrite異常は、HTTP環境での正常なファイル照合が完了するまで維持します。', ESP_Config::TEXT_DOMAIN) . ' ' .
                esc_html(self::audit_time((int)($audit['rewrite_http_failure']['checked_at'] ?? 0))) . '</p>';
        }
        echo '<p>' . esc_html__('不整合がある場合は保護設定・uploads/.htaccess・外部サーバー設定を確認してください。点検の再実行は保護状態の再検証やRewrite再設定とは異なり、監査結果のみ更新します。', ESP_Config::TEXT_DOMAIN) .
            '</p><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('esp_recheck_audit');
        echo '<input type="hidden" name="action" value="esp_recheck_audit" /><p><button type="submit" class="button button-secondary">' .
            esc_html__('定期点検を再実行する', ESP_Config::TEXT_DOMAIN) . '</button></p></form></div>';
    }

    /** 設定欠損・形状異常だけは軽い認可前チェックで拒否する。 */
    private static function valid_settings($settings) {
        if (!is_array($settings) || !isset($settings['path']) ||
            !is_array($settings['path'])) {
            return false;
        }
        foreach ($settings['path'] as $path) {
            if (!is_array($path) || !isset($path['path']) ||
                !is_string($path['path']) || !$path['path'] ||
                trim($path['path'], " /\t\n\r\0\x0B") === '') {
                return false;
            }
        }
        return true;
    }

    /**
     * DB版印が欠落した既存サイトでは、旧V1移行が途中で止まって
     * 保護path IDの参照関係が壊れていないことを確認する。
     * 修復・ID再採番はここでは行わない（#44）。
     */
    private static function has_stable_path_ids($paths) {
        if (!is_array($paths)) {
            return false;
        }
        foreach ($paths as $key => $path) {
            if (!is_string($key) || $key === '' ||
                !is_array($path) || !isset($path['id'], $path['path']) ||
                !is_string($path['id']) || $path['id'] !== $key ||
                !is_string($path['path']) || trim($path['path'], " /\t\n\r") === '') {
                return false;
            }
        }
        return true;
    }

    /**
     * 旧版でDB版印だけが無い／古いサイトのread-only互換検証。
     * 一度もDDLを実行せず、必要テーブルの列と原子的な試行制限索引を確認する。
     * #44のMigratorが版印と全テーブルの検証を正式管理するまでの橋渡し。
     */
    public static function verify_legacy_security_schema() {
        global $wpdb;
        if (!is_object($wpdb) || !isset($wpdb->prefix)) {
            return false;
        }
        $required = [
            // 既存認証処理が実際に読む・書く列だけを最低限確認する。
            // 完全なスキーマ履歴・移行ステップ管理は#44のMigratorで扱う。
            'brute' => ['id', 'ip_address', 'path', 'path_id', 'time'],
            'remember' => ['id', 'path', 'path_id', 'password_version', 'user_id',
                'token', 'created', 'expires'],
            'session' => ['id', 'path_id', 'password_version', 'token', 'created', 'expires'],
            'limit' => ['ip_address', 'path_id', 'window_started', 'attempts',
                'blocked_until', 'updated_at', 'attempt_times', 'last_attempt_token'],
        ];
        try {
            foreach ($required as $kind => $columns) {
                $table = str_replace('`', '``', $wpdb->prefix . ESP_Config::DB_TABLES[$kind]);
                $available = $wpdb->get_col("SHOW COLUMNS FROM `{$table}`");
                if (!is_array($available) || array_diff($columns, $available) ||
                    $wpdb->last_error !== '') {
                    return false;
                }
            }
            $limit_table = $wpdb->prefix . ESP_Config::DB_TABLES['limit'];
            $engine = $wpdb->get_var($wpdb->prepare(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
                $limit_table
            ));
            if (strcasecmp((string) $engine, 'InnoDB') !== 0 || $wpdb->last_error !== '') {
                return false;
            }
            $quoted = str_replace('`', '``', $limit_table);
            $rows = $wpdb->get_results("SHOW INDEX FROM `{$quoted}` WHERE Key_name = 'PRIMARY'", ARRAY_A);
            if (!is_array($rows) || $wpdb->last_error !== '') {
                return false;
            }
            $primary = [];
            foreach ($rows as $row) {
                if (!isset($row['Seq_in_index'], $row['Column_name'])) {
                    return false;
                }
                $primary[(int) $row['Seq_in_index']] = $row['Column_name'];
            }
            ksort($primary);
            return array_values($primary) === ['ip_address', 'path_id'];
        } catch (\Throwable $error) {
            return false;
        }
    }

    /**
     * 通常の設定フォームを読み込めない場合の診断用ページ。
     * 設定を上書きする操作は提供しない。
     */
    public static function register_recovery_admin() {
        add_action('admin_menu', static function () {
            add_menu_page(
                __('Easy Slug Protect 復旧', ESP_Config::TEXT_DOMAIN),
                'Easy Slug Protect',
                'manage_options',
                'esp-settings',
                [self::class, 'render_recovery_admin'],
                'dashicons-warning',
                80
            );
        });
    }

    public static function render_recovery_admin() {
        if (!current_user_can('manage_options')) {
            wp_die(__('操作権限がありません。', ESP_Config::TEXT_DOMAIN), '', ['response' => 403]);
        }
        echo '<div class="wrap"><h1>' .
            esc_html__('Easy Slug Protect — 保護状態を確認できません', ESP_Config::TEXT_DOMAIN) .
            '</h1><p>' .
            esc_html__('保護設定または更新状態が未確認です。通常アクセス時には詳細検証や自動修復を実行しません。', ESP_Config::TEXT_DOMAIN) .
            '</p><p>' .
            esc_html__('DBとuploads/.htaccessを確認してから、必要なら管理者として再検証してください。静的ファイルの直接公開はPHP側では停止できません。', ESP_Config::TEXT_DOMAIN) .
            '</p><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('esp_verify_runtime');
        echo '<input type="hidden" name="action" value="esp_verify_runtime" />'
            . '<p><button type="submit" class="button button-primary">'
            . esc_html__('保護状態を再検証する', ESP_Config::TEXT_DOMAIN)
            . '</button></p></form>';
        self::render_audit_panel();
        $runtime = self::get_runtime_state();
        if ($runtime['state'] === 'UPDATING') {
            $since = $runtime['since'] ?? null;
            echo '<h2>' .
                esc_html__('ESPの更新が完了していません', ESP_Config::TEXT_DOMAIN) .
                '</h2><p>' .
                esc_html__('更新処理が途中停止した可能性があります。実行中の更新・Cron・バックアップ復元が完全に終了したことを確認してください。開始から30分未満の更新は復旧できません。', ESP_Config::TEXT_DOMAIN) .
                '</p>';
            if ($since !== null) {
                echo '<p>' .
                    esc_html(sprintf(__('更新開始（Unix時刻）: %d', ESP_Config::TEXT_DOMAIN), $since)) .
                    '</p>';
            } else {
                echo '<p>' .
                    esc_html__('古い更新状態には開始時刻がありません。更新ジョブ停止の確認が必要です。', ESP_Config::TEXT_DOMAIN) .
                    '</p>';
            }
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('esp_recover_stuck_upgrade');
            echo '<input type="hidden" name="action" value="esp_recover_stuck_upgrade" />'
                . '<label><input type="checkbox" name="confirm_upgrade_stopped" value="1" required /> '
                . esc_html__('更新ジョブ・ロールバックの完全停止を確認しました', ESP_Config::TEXT_DOMAIN)
                . '</label><p><button type="submit" class="button">'
                . esc_html__('停止した更新を再検証して復旧する', ESP_Config::TEXT_DOMAIN)
                . '</button></p></form>';
        }
        echo '</div>';
    }

    /** 起動失敗中は通常の認可フックを登録しないため、公開経路を限定して守る。 */
    private static function register_failure_hooks($settings) {
        // ここは plugins_loaded で動き、翻訳を読み込むには早すぎる。表示するときに訳す。
        $message = static function () {
            return __('Easy Slug Protectの保護設定または更新状態を検証できません。管理者による復旧が必要です。', ESP_Config::TEXT_DOMAIN);
        };

        // 設定そのものを信頼できない場合に限り、保護範囲を推測せず広く拒否。
        if (!self::valid_settings($settings)) {
            self::log_configuration_failure();
            add_filter('rest_pre_dispatch', static function ($result) use ($message) {
                return new WP_Error('esp_protection_unavailable', $message(), ['status' => 503]);
            }, -1000, 1);
            add_action('template_redirect', static function () use ($message) {
                self::deny_public_content($message());
            }, -1000);
            add_action('admin_init', static function () use ($message) {
                if (function_exists('wp_doing_ajax') && wp_doing_ajax() &&
                    !current_user_can('manage_options')) {
                    self::deny_public_content($message());
                }
            }, -1000);
        } else {
            $paths = $settings['path'];
            // enabled が確実にOFFである場合以外はメディア配信を保護対象とする。
            $media_enabled = !isset($settings['media']) ||
                !is_array($settings['media']) ||
                !array_key_exists('enabled', $settings['media']) ||
                (bool) $settings['media']['enabled'];

            if ($paths || $media_enabled) {
                // ESP_Coreを初期化しない場合にも、既存Rewriteが送るquery varを認識する。
                add_filter('query_vars', static function ($vars) {
                    if (!in_array(ESP_Media_Protection::REWRITE_ENDPOINT, $vars, true)) {
                        $vars[] = ESP_Media_Protection::REWRITE_ENDPOINT;
                    }
                    return $vars;
                });

                add_action('template_redirect', static function () use ($paths, $media_enabled, $message) {
                    if (($media_enabled && self::is_media_php_request()) ||
                        ($paths && self::must_block_unverified_page($paths))) {
                        self::deny_public_content($message());
                    }
                }, -1000);

                // RESTの投稿一覧等はテンプレートフックを通らず保護情報を含み得る。
                add_filter('rest_pre_dispatch', static function ($result, $server = null, $request = null) use ($paths, $media_enabled, $message) {
                    // 別フィルターがREST応答を先に作っていても保護ゲートは迂回させない。
                    if (current_user_can('manage_options')) {
                        return $result;
                    }
                    // 保護パスあり・認可フック未登録中は匿名RESTで内容を公開しない。
                    if ($paths) {
                        return new WP_Error('esp_protection_unavailable', $message(), ['status' => 503]);
                    }
                    // パス保護なしならメディアAPIだけ限定拒否。無関係なRESTは維持。
                    if ($media_enabled && is_object($request) && method_exists($request, 'get_route') &&
                        preg_match('#^/wp/v2/media(?:/|$)#', (string) $request->get_route())) {
                        return new WP_Error('esp_media_unavailable', $message(), ['status' => 503]);
                    }
                    return $result;
                }, -1000, 3);

                // 保護パスがあるときだけ、不明な公開AJAX応答の安全性を推測しない。
                if ($paths) {
                    add_action('admin_init', static function () use ($message) {
                        if (function_exists('wp_doing_ajax') && wp_doing_ajax() &&
                            !current_user_can('manage_options')) {
                            self::deny_public_content($message());
                        }
                    }, -1000);
                }
            }
        }

        add_action('admin_notices', static function () use ($message) {
            if (current_user_can('manage_options')) {
                echo '<div class="notice notice-error"><p>' . esc_html($message()) . '</p></div>';
            }
        });
    }

    /** 同じ設定破損で毎アクセス大量ログを吐くことを避ける（記録が不能なら通知優先）。 */
    private static function log_configuration_failure() {
        $key = 'esp_protection_settings_failure_logged';
        if (function_exists('get_transient') && get_transient($key)) {
            return;
        }
        error_log('ESP: protection settings unavailable or invalid; protected content cannot be classified');
        if (function_exists('set_transient')) {
            set_transient($key, 1, 300);
        }
    }

    private static function deny_public_content($message) {
        nocache_headers();
        status_header(503);
        wp_die($message, '', ['response' => 503]);
        exit;
    }

    /** 現存RewriteのPHP入口・直接クエリ入口を、非READY中に配信させない。 */
    private static function is_media_php_request() {
        if (array_key_exists(ESP_Media_Protection::REWRITE_ENDPOINT, $_GET)) {
            return true;
        }
        if (function_exists('get_query_var') &&
            get_query_var(ESP_Media_Protection::REWRITE_ENDPOINT, null) !== null) {
            return true;
        }
        global $wp;
        if (is_object($wp) && isset($wp->query_vars) && is_array($wp->query_vars) &&
            array_key_exists(ESP_Media_Protection::REWRITE_ENDPOINT, $wp->query_vars)) {
            return true;
        }
        $uri = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        return is_string($uri) && strpos($uri, '/wp-content/uploads/') !== false;
    }

    /**
     * 保護ページの通常フックがない時は、既知の保護URLと集約表示を拒否。
     * 集約表示（トップの投稿一覧、検索、フィード、404等）は保護情報を含み得る。
     * 単体の公開投稿もリクエストパスと正規パーマリンクの両方を確認する。
     */
    private static function must_block_unverified_page($paths) {
        global $wp;
        if (!is_object($wp) || !isset($wp->request) ||
            self::matches_unverified_path($paths, $wp->request)) {
            return true;
        }
        if (!function_exists('is_singular') || !is_singular() ||
            (function_exists('is_front_page') && is_front_page()) ||
            (function_exists('is_home') && is_home()) ||
            (function_exists('is_attachment') && is_attachment())) {
            return true;
        }
        if (!function_exists('get_queried_object_id') || !function_exists('get_permalink') ||
            !function_exists('home_url')) {
            return true;
        }
        $id = (int) get_queried_object_id();
        if ($id <= 0) {
            return true;
        }
        $url = get_permalink($id);
        $home = parse_url(home_url('/'), PHP_URL_PATH);
        $url_path = is_string($url) ? parse_url($url, PHP_URL_PATH) : false;
        if (!is_string($home) || !is_string($url_path)) {
            return true;
        }
        $base = trim($home, '/');
        $relative = trim($url_path, '/');
        if ($base !== '') {
            if ($relative === $base) {
                $relative = '';
            } elseif (strpos($relative, $base . '/') === 0) {
                $relative = substr($relative, strlen($base) + 1);
            } else {
                return true;
            }
        }
        return self::matches_unverified_path($paths, $relative);
    }

    private static function matches_unverified_path($paths, $path) {
        if (!is_string($path)) {
            return true;
        }
        for ($i = 0; $i < 3; $i++) {
            $decoded = rawurldecode($path);
            if ($decoded === $path) {
                break;
            }
            $path = $decoded;
        }
        // 正規化不能・不審なパスは非保護と断定しない。
        if (strpos($path, '%') !== false || strpos($path, '\\') !== false ||
            preg_match('/[\x00-\x1F\x7F]/', $path)) {
            return true;
        }
        foreach (explode('/', trim($path, '/')) as $part) {
            if ($part === '.' || $part === '..') {
                return true;
            }
        }
        $path = strtolower(trim($path, '/'));
        foreach ($paths as $item) {
            $protected = strtolower(trim($item['path'], '/'));
            if ($path === $protected || strpos($path, $protected . '/') === 0) {
                return true;
            }
        }
        return false;
    }
}
