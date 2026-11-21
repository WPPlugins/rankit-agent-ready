<?php
/**
 * Reprise des données enregistrées sous l'ancien préfixe.
 *
 * Avant sa publication sur WordPress.org, l'extension (et sa devancière
 * « WP Agent Ready », distribuée depuis wp-agent-ready.com) enregistrait ses données sous le
 * préfixe historique « wpar_ » : options, métadonnées d'articles et
 * d'utilisateurs, table de statistiques, dossier dans uploads. Le préfixe
 * actuel est « rankagre_ ».
 *
 * Cette reprise s'exécute une seule fois par site. Elle copie les données de
 * la base (options, métadonnées, statistiques) sans modifier l'ancien jeu,
 * déplace le dossier de fichiers générés dans uploads, puis rejoue l'activation
 * pour régénérer les règles de réécriture, le bloc .htaccess et les tâches
 * planifiées sous les nouveaux noms.
 *
 * Les seules mentions de l'ancien préfixe dans le code sont dans ce fichier
 * (lecture pour migration) et dans l'alias de shortcode ci-dessous.
 *
 * @package RankitAgentReady
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) {
    exit;
}

/** Ancien préfixe, lu uniquement pour la reprise des données. */
const RANKAGRE_LEGACY_PREFIX = 'wpar_';

/** Ancien dossier dans wp-content/uploads/. */
const RANKAGRE_LEGACY_UPLOADS_DIR = 'wp-agent-ready';

/**
 * Lance la reprise si elle n'a pas encore eu lieu sur ce site.
 *
 * @return void
 */
function rankagre_maybe_migrate_legacy_prefix(): void
{
    if (get_option('rankagre_legacy_migration') === 'done') {
        return;
    }
    // Une seule exécution à la fois ; en cas d'échec, nouvel essai après le verrou.
    if (get_transient('rankagre_legacy_migration_lock')) {
        return;
    }
    set_transient('rankagre_legacy_migration_lock', 1, 5 * MINUTE_IN_SECONDS);

    try {
        $copied = rankagre_migrate_legacy_options();
        if ($copied === 0) {
            update_option('rankagre_legacy_migration', 'done', true);
            return; // Nouvelle installation : rien à reprendre.
        }
        rankagre_migrate_reset_consents();
        rankagre_migrate_legacy_meta();
        rankagre_migrate_legacy_table();
        rankagre_migrate_legacy_uploads();
        rankagre_migrate_legacy_cron();
        rankagre_detect_legacy_shortcode();
        // Rejoue l'activation au prochain init (règles de réécriture, .htaccess, cron).
        update_option('rankit_agent_ready_run_activation', 1, false);
        // Toutes les étapes sont idempotentes (copie si absent) : marqueur posé à la fin.
        update_option('rankagre_legacy_migration', 'done', true);
        delete_transient('rankagre_legacy_migration_lock');
    } catch (\Throwable $e) {
        if (function_exists(__NAMESPACE__ . '\\rankagre_log_error')) {
            rankagre_log_error('legacy_migration', $e->getMessage(), $e->getFile(), (int) $e->getLine());
        }
    }
}

/**
 * Copie les options wpar_* vers rankagre_* (sans écraser une valeur existante).
 * Le jeton anonyme de l'observatoire n'est pas repris : un nouveau est généré.
 *
 * @return int Nombre d'options copiées.
 */
function rankagre_migrate_legacy_options(): int
{
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time migration read of the legacy option names; no API lists options by prefix.
    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like(RANKAGRE_LEGACY_PREFIX) . '%'
        ),
        ARRAY_A
    );
    if (empty($rows)) {
        return 0;
    }
    $skip = ['community_site_token', 'community_site_token_v2'];
    $copied = 0;
    foreach ($rows as $row) {
        $suffix = substr((string) $row['option_name'], strlen(RANKAGRE_LEGACY_PREFIX));
        if ($suffix === '' || in_array($suffix, $skip, true)) {
            continue;
        }
        $new = 'rankagre_' . $suffix;
        if (get_option($new, null) !== null) {
            continue;
        }
        $autoload = in_array((string) $row['autoload'], ['yes', 'on', 'auto-on', 'auto'], true);
        add_option($new, maybe_unserialize($row['option_value']), '', $autoload);
        $copied++;
    }
    return $copied;
}

/**
 * Les consentements ne se reprennent pas : la version directe activait par
 * défaut le partage avec l'observatoire et le crédit public. Après la reprise,
 * ces choix repartent désactivés ; l'administrateur les réactive s'il le
 * souhaite (WordPress.org : opt-in explicite).
 *
 * @return void
 */
function rankagre_migrate_reset_consents(): void
{
    $settings = get_option('rankagre_settings');
    if (is_array($settings)) {
        foreach (['community_stats_enabled', 'credit_md_footer', 'credit_html_comment'] as $key) {
            if (array_key_exists($key, $settings)) {
                $settings[$key] = 0;
            }
        }
        update_option('rankagre_settings', $settings);
    }
    $summarize = get_option('rankagre_summarize_settings');
    if (is_array($summarize) && array_key_exists('show_branding', $summarize)) {
        $summarize['show_branding'] = 0;
        update_option('rankagre_summarize_settings', $summarize);
    }
    delete_option('rankagre_audit_consent');
}

/**
 * Copie les métadonnées d'articles (_wpar_*) et d'utilisateurs (wpar_*).
 *
 * @return void
 */
function rankagre_migrate_legacy_meta(): void
{
    global $wpdb;
    $post_prefix = '_' . RANKAGRE_LEGACY_PREFIX;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time migration read; post meta API cannot select by key prefix.
    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
            $wpdb->esc_like($post_prefix) . '%'
        ),
        ARRAY_A
    );
    foreach ((array) $rows as $row) {
        $new = '_rankagre_' . substr((string) $row['meta_key'], strlen($post_prefix));
        if (metadata_exists('post', (int) $row['post_id'], $new)) {
            continue;
        }
        add_post_meta((int) $row['post_id'], $new, maybe_unserialize($row['meta_value']));
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time migration read; user meta API cannot select by key prefix.
    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
            $wpdb->esc_like(RANKAGRE_LEGACY_PREFIX) . '%'
        ),
        ARRAY_A
    );
    foreach ((array) $rows as $row) {
        $new = 'rankagre_' . substr((string) $row['meta_key'], strlen(RANKAGRE_LEGACY_PREFIX));
        if (metadata_exists('user', (int) $row['user_id'], $new)) {
            continue;
        }
        add_user_meta((int) $row['user_id'], $new, maybe_unserialize($row['meta_value']));
    }
}

/**
 * Copie la table de statistiques {prefix}wpar_post_hits vers {prefix}rankagre_post_hits.
 *
 * @return void
 */
function rankagre_migrate_legacy_table(): void
{
    global $wpdb;
    $old = $wpdb->prefix . RANKAGRE_LEGACY_PREFIX . 'post_hits';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time migration: checks whether the legacy statistics table exists.
    $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($old)));
    if ($exists !== $old || !function_exists(__NAMESPACE__ . '\\activate_analytics')) {
        return;
    }
    activate_analytics(); // Crée la nouvelle table si besoin (dbDelta).
    $new = get_post_hits_table();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time migration copy between the plugin's own tables; both names go through the %i identifier placeholder.
    $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (post_id, bot, hits, last_hit) SELECT post_id, bot, hits, last_hit FROM %i', $new, $old));
}

/**
 * Déplace wp-content/uploads/wp-agent-ready/ vers uploads/rankit-agent-ready/
 * (fichiers Markdown générés, sauvegardes .htaccess, cache OKF). Si le
 * déplacement est impossible, les fichiers Markdown seront simplement
 * régénérés à la demande dans le nouveau dossier.
 *
 * @return void
 */
function rankagre_migrate_legacy_uploads(): void
{
    $up = wp_upload_dir(null, false);
    if (!empty($up['error'])) {
        return;
    }
    $base = trailingslashit(wp_normalize_path($up['basedir']));
    $old  = $base . RANKAGRE_LEGACY_UPLOADS_DIR;
    $new  = $base . 'rankit-agent-ready';
    if (!is_dir($old)) {
        return;
    }
    if (!file_exists($new)) {
        global $wp_filesystem;
        if (!function_exists('WP_Filesystem')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if (WP_Filesystem(false, $base) && $wp_filesystem && $wp_filesystem->method === 'direct'
            && $wp_filesystem->move($old, $new)) {
            return;
        }
    }
    /* Déplacement impossible : les copies Markdown publiques de l'ancien
       dossier ne seraient plus jamais mises à jour. On les supprime (elles
       sont régénérées dans le nouveau dossier) ; les sauvegardes .htaccess,
       privées, restent en place. */
    try {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($old, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            if ($file->isFile() && !$file->isLink()
                && in_array(strtolower($file->getExtension()), ['md', 'json', 'txt', 'html'], true)) {
                fs_delete($file->getPathname());
            }
        }
    } catch (\Throwable $e) {
        return;
    }
}

/**
 * Retire les tâches planifiées enregistrées sous l'ancien préfixe
 * (l'activation rejouée les recrée sous les nouveaux noms).
 *
 * @return void
 */
function rankagre_migrate_legacy_cron(): void
{
    foreach (['analytics_purge', 'community_stats_weekly', 'purge_stale_excluded_md', 'refresh_root_static_files'] as $hook) {
        wp_clear_scheduled_hook(RANKAGRE_LEGACY_PREFIX . $hook);
    }
}

/**
 * Le shortcode s'appelait [wpar_summarize_with_ai]. S'il figure dans des
 * contenus existants, on garde un alias pour ne pas l'afficher en clair.
 *
 * @return void
 */
function rankagre_detect_legacy_shortcode(): void
{
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time migration check for the legacy shortcode in post content.
    $found = (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_content LIKE %s",
            '%' . $wpdb->esc_like('[' . RANKAGRE_LEGACY_PREFIX . 'summarize_with_ai') . '%'
        )
    );
    update_option('rankagre_legacy_shortcode', $found > 0 ? 1 : 0, true);
}

add_action('init', function () {
    if (get_option('rankagre_legacy_shortcode') && function_exists(__NAMESPACE__ . '\\summarize_shortcode_handler')) {
        add_shortcode(RANKAGRE_LEGACY_PREFIX . 'summarize_with_ai', __NAMESPACE__ . '\\summarize_shortcode_handler');
    }
});

/* Après le chargement des fonctions « pluggable » de WordPress (wp_rand,
   wp_generate_password…), utilisées par les réglages et le .htaccess. */
add_action('plugins_loaded', __NAMESPACE__ . '\\rankagre_maybe_migrate_legacy_prefix', 1);
