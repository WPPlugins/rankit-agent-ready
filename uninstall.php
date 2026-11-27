<?php
/**
 * ============================================================================
 *  Rankit Agent Ready : Uninstall handler
 * ============================================================================
 *
 * Exécuté UNIQUEMENT quand l'utilisateur clique « Supprimer » sur la page
 * Extensions de WordPress (pas à la simple désactivation, qui passe par
 * register_deactivation_hook dans rankit-agent-ready.php).
 *
 * Comportement par défaut : NE RIEN supprimer. Cohérent avec le standard
 * WordPress (la désinstallation préserve les données pour permettre une
 * réinstallation sans perte de configuration). C'est aussi le comportement
 * que la plupart des utilisateurs attendent.
 *
 * Si l'admin a activé l'option `delete_data_on_uninstall` dans les réglages
 * du plugin (Configuration > section avancée), TOUTES les données sont
 * effacées proprement :
 *
 *   1. Table analytics :     {$wpdb->prefix}rankagre_post_hits
 *   2. Options du plugin :   rankagre_settings, rankagre_hourly_stats, rankagre_route_stats,
 *                             rankagre_seo_route_stats (v0.9.911), rankagre_rejected_stats, ...
 *                            rankagre_rejected_stats, rankagre_installed_version,
 *                            rankagre_last_seen_version, rankagre_audit_launched,
 *                            rankagre_wizard_completed, rankagre_wizard_skipped,
 *                            rankagre_wizard_setup_results, rankagre_v060_migration_done,
 *                            rankagre_v090_migrated, rankagre_autoload_migrated_v065,
 *                            rankagre_autoload_migrated_v094
 *   3. Tous les transients :  _transient_rankagre_* et _transient_timeout_rankagre_*
 *   4. Cron jobs :            rankagre_analytics_purge déprogrammé
 *   5. Dossier .md complet :  wp-content/uploads/rankit-agent-ready/ supprimé
 *                            récursivement (jumeaux articles, homepage, feed,
 *                            archives, .htaccess et index.php de protection).
 *                            v0.9.101+ : un seul dossier identifié au lieu d'un
 *                            scan global d'ABSPATH avec exclusions, donc plus sûr.
 *                            Cas spécial : llms.txt à la racine si mode physique
 *                            opt-in et signature plugin détectée.
 *   6. Bloc .htaccess :       retiré entre les marqueurs # BEGIN/END WP Agent-Ready
 *   7. Bloc robots.txt :      retiré entre les marqueurs (Directives Robots ET
 *                            ancien Content-Signal)
 *
 * === Conformité RGPD ===
 * Le hash IP stocké dans la table analytics est pseudonymisé (wp_hash() de
 * l'IP, tronqué à 16 chars) — ce n'est pas une donnée
 * personnelle au sens strict de l'article 4 RGPD. Mais l'effacement reste
 * disponible via cette option pour les sites qui veulent appliquer le droit
 * à l'effacement (article 17 RGPD) à toutes leurs données dérivées.
 *
 * @package RankitAgentReady
 * @since 0.9.94
 */

// Garde-fou : ce fichier n'est exécuté que par WordPress lors de la suppression
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// v0.9.909 — Conformité WordPress.org : defense-in-depth supplémentaire.
// WP_UNINSTALL_PLUGIN seul devrait suffire (WordPress le définit avant
// d'inclure ce fichier), mais on ajoute ABSPATH comme garde-fou pour les
// cas pathologiques d'accès direct au fichier via URL.
if (!defined('ABSPATH')) {
    exit;
}

// Pas de test de capacité ici : WordPress (ou WP-CLI) ne charge ce fichier
// qu'au terme de sa propre procédure de suppression, déjà contrôlée.

/* v1.0.0-rc38 : tout le traitement vit dans une fonction préfixée, pour ne
   déclarer aucune variable globale (Plugin Check : PrefixAllGlobals). Les
   « return » ci-dessous sortent de la fonction, comme avant du fichier. */
function rankagre_uninstall_run(): void
{
    /* Drapeaux techniques (migration depuis WP Agent Ready, ordre du .htaccess) :
       toujours retirés, quel que soit le choix de conservation des données. */
    delete_option('rankit_agent_ready_run_activation');
    delete_option('rankagre_htaccess_order_sig');
    delete_option('rankagre_prefix_migrated');
    delete_option('rankagre_legacy_migration');
    delete_option('rankagre_flush_rewrite_pending');
    delete_option('rankagre_legacy_shortcode');
    delete_transient('rankit_agent_ready_migrated');

    global $wpdb;

    /* v1.0.0-rc33 : charge les wrappers filesystem du plugin (fs_delete,
       fs_rmdir…). WordPress ne charge QUE ce fichier lors d'une désinstallation ;
       sans ce require, les appels fs_* plus bas (suppression du dossier uploads,
       du cache /okf/, du llms.txt physique) résolvent vers l'espace de noms
       global où ils n'existent pas → fatal silencieux si l'utilisateur a opté
       pour la suppression des données. Ces helpers appliquent la stratégie
       recommandée par WordPress.org (WP_Filesystem d'abord, fallback natif),
       contrairement à un @unlink/@rmdir nu. Ils vivent dans le namespace
       RankitAgentReady : on les appelle donc préfixés (\RankitAgentReady\fs_*). */
    if (file_exists(__DIR__ . '/class-filesystem.php')) {
        require_once __DIR__ . '/class-filesystem.php';
    }

    /* === Lecture de l'opt-in ===
       On lit DIRECTEMENT l'option (pas via get_plugin_settings() qui dépendrait du chargement
       du plugin lui-même, ce qui n'est PAS garanti dans le contexte uninstall.php).
       Si l'option n'existe pas ou ne contient pas la clé, on retombe sur 0 (= ne rien
       supprimer). Comportement safe-by-default. */
    $rankagre_settings = get_option('rankagre_settings', []);
    if (!is_array($rankagre_settings)) {
        $rankagre_settings = [];
    }
    $delete_data = !empty($rankagre_settings['delete_data_on_uninstall']);

    /* v1.0.0-rc33 : le cache de publication /okf/ est du contenu RÉGÉNÉRABLE
       (pas des données utilisateur). Il est donc supprimé INCONDITIONNELLEMENT à
       la désinstallation, même si l'utilisateur n'a pas coché « supprimer les
       données » — un cache n'a aucune raison de survivre au plugin. Utilise des
       fonctions PHP natives autonomes pour ne dépendre d'aucun helper du plugin
       (non garanti chargé en contexte uninstall). Le reste du dossier
       uploads/rankit-agent-ready/ (jumeaux .md, etc.) reste soumis à l'opt-in
       delete_data plus bas. */
    $rankagre_okf_upload = wp_upload_dir();
    if (is_array($rankagre_okf_upload) && empty($rankagre_okf_upload['error']) && !empty($rankagre_okf_upload['basedir'])) {
        $rankagre_okf_cache = rtrim((string) $rankagre_okf_upload['basedir'], '/\\') . '/rankit-agent-ready/okf-cache';
        if (is_dir($rankagre_okf_cache)) {
            $rankagre_okf_real = realpath($rankagre_okf_cache);
            $rankagre_okf_base = realpath(rtrim((string) $rankagre_okf_upload['basedir'], '/\\'));
            // Sécurité : ne supprimer que si le chemin résolu est bien sous uploads.
            if ($rankagre_okf_real !== false && $rankagre_okf_base !== false
                && strpos($rankagre_okf_real, $rankagre_okf_base) === 0) {
                /* Suppression récursive (le cache a une arborescence content/,
                   metrics/…), CHILD_FIRST pour vider avant de retirer les dossiers.
                   Utilise les wrappers fs_* du plugin (WP_Filesystem d'abord,
                   fallback natif) — cohérence avec le reste de l'uninstall et
                   conformité WordPress.org. */
                try {
                    $rankagre_okf_it = new \RecursiveIteratorIterator(
                        new \RecursiveDirectoryIterator($rankagre_okf_real, \FilesystemIterator::SKIP_DOTS),
                        \RecursiveIteratorIterator::CHILD_FIRST
                    );
                    foreach ($rankagre_okf_it as $rankagre_okf_f) {
                        if ($rankagre_okf_f->isFile() || $rankagre_okf_f->isLink()) {
                            \RankitAgentReady\fs_delete($rankagre_okf_f->getPathname());
                        } elseif ($rankagre_okf_f->isDir()) {
                            \RankitAgentReady\fs_rmdir($rankagre_okf_f->getPathname());
                        }
                    }
                } catch (\Throwable $rankagre_okf_e) {
                    // best-effort
                }
                \RankitAgentReady\fs_rmdir($rankagre_okf_real);
            }
        }
    }

    /* Copies Markdown publiques (jumeaux .md, index.md, feed.md, archives,
       api-catalog.json) : régénérables, et servies directement par le serveur
       web. Elles sont supprimées dans tous les cas, sinon des contenus dépubliés
       ou exclus plus tard resteraient en ligne après la suppression du plugin.
       Le sous-dossier privé backups/ (sauvegardes .htaccess) suit le choix
       « supprimer les données » ci-dessous. */
    $up = wp_upload_dir(null, false);
    if (is_array($up) && empty($up['error']) && !empty($up['basedir'])) {
        $public_root = realpath(rtrim((string) $up['basedir'], '/\\') . '/rankit-agent-ready');
        $uploads     = realpath(rtrim((string) $up['basedir'], '/\\'));
        if ($public_root !== false && $uploads !== false && strpos($public_root, $uploads) === 0) {
            try {
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($public_root, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($it as $f) {
                    $path = $f->getPathname();
                    if (strpos(str_replace('\\', '/', $path), '/backups/') !== false) {
                        continue;
                    }
                    if (($f->isFile() || $f->isLink())
                        && in_array(strtolower($f->getExtension()), ['md', 'json', 'txt'], true)) {
                        \RankitAgentReady\fs_delete($path);
                    }
                }
            } catch (\Throwable $e) {
                // best-effort
            }
        }
    }

    if (!$delete_data) {
        // L'utilisateur n'a pas opt-in. On laisse les données intactes pour permettre
        // une réinstallation sans perte. C'est le comportement par défaut WordPress.
        return;
    }


    /* ============================================================================
     *  1. Suppression de la table analytics
     * ============================================================================
     */
    /* v0.9.999 — Validation stricte du préfixe MySQL avant interpolation SQL.
       Le helper get_post_hits_table() de class-analytics.php n'est pas chargé
       dans le contexte uninstall (WordPress charge UNIQUEMENT ce fichier),
       donc validation inline ici. Défense en profondeur : même si $wpdb->prefix
       est admin-controlled (wp-config.php), on refuse les valeurs sortant de
       la grammaire MySQL standard pour éviter toute interpolation hasardeuse. */
    $rankagre_prefix = (string) $wpdb->prefix;
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $rankagre_prefix)) {
        // Préfixe non-conforme : on abandonne proprement l'uninstall plutôt que
        // de risquer une requête SQL malformée ou dangereuse. WordPress retentera
        // au prochain uninstall (idempotence garantie).
        return;
    }
    $analytics_table = $rankagre_prefix . 'rankagre_post_hits';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drops the plugin's own table on uninstall, only when the user chose to delete data; identifier passed through %i.
    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $analytics_table));

    /* ============================================================================
     *  2. Suppression des options du plugin
     * ============================================================================
     *
     * Liste complète des options créées par le plugin au cours des versions
     * successives. delete_option() est idempotent (no-op si l'option n'existe pas)
     * donc safe d'appeler sur tout.
     */
    $options_to_delete = [
        'rankagre_settings',
        'rankagre_hourly_stats',
        'rankagre_route_stats',
        'rankagre_seo_route_stats',         // v0.9.911 : stats SEO crawlers (opt-in)
        'rankagre_other_route_stats',       // v0.9.912 : stats crawlers non-IA 3 catégories
        'rankagre_v912_migrated',           // v0.9.912 : flag de migration des données v911
        'rankagre_rejected_stats',
        'rankagre_installed_version',
        'rankagre_last_seen_version',
        'rankagre_audit_launched',
        'rankagre_wizard_completed',
        'rankagre_wizard_skipped',
        'rankagre_wizard_setup_results',
        'rankagre_v060_migration_done',
        'rankagre_v090_migrated',
        'rankagre_autoload_migrated_v065',
        'rankagre_autoload_migrated_v094',
        'rankagre_ai_usage_prefs',          // v1.0.0-rc34 : préférences d'usage IA (signal partagé + Bing)
        'rankagre_branding_link_migrated_rc34', // v1.0.0-rc34 : drapeau de migration du lien de crédit
        'rankagre_observatory_migrated_rc34',   // v1.0.0-rc34 : drapeau de migration observatoire
        /* v1.0.0-rc34 : options créées par des modules plus récents et absentes
           jusqu'ici de cette liste (audit complet des get/update_option du code). */
        'rankagre_summarize_settings',          // widget « Résumer avec une IA »
        'rankagre_error_log',                   // journal d'erreurs interne
        'rankagre_md_skip_log',                 // 1.1.0 : contenus restés sans fichier .md lors de la dernière régénération
        'rankagre_agent_search_stats',          // 1.1.0 : statistiques locales de la recherche pour les agents
        'rankagre_audit_last_result',           // dernier audit isitagentready.com
        'rankagre_audit_history',               // historique des audits
        'rankagre_blocked_htaccess',            // état du bloqueur .htaccess
        'rankagre_community_last_send',         // observatoire : dernier envoi
        'rankagre_community_site_token',        // observatoire : jeton anonyme du site
        'rankagre_funding_notice_state',        // notice de soutien
        'rankagre_installed_at',                // date d'installation
        'rankagre_observatory_last_visit',      // observatoire : dernière visite
        'rankagre_flush_rewrites_pending',      // drapeau technique
        'rankagre_v0154_cache_compat_done',     // drapeau de migration
        'rankagre_v0901_htaccess_routes_done',  // drapeau de migration
    ];
    foreach ($options_to_delete as $option_name) {
        delete_option($option_name);
    }

    /* v1.0.0-rc34 : post meta des préférences d'usage IA page par page (Bing). */
    delete_post_meta_by_key('_rankagre_aiu_training');
    delete_post_meta_by_key('_rankagre_aiu_grounding');
    delete_post_meta_by_key('_rankagre_static_md_path'); // rc35 : chemin mémorisé du jumeau statique
    // Réglages par article de la boîte « Agents IA ».
    foreach (['exclude', 'custom_md', 'excluded_bots', 'exclude_summarize', 'custom_summarize_label', 'hide_google_source'] as $meta) {
        delete_post_meta_by_key('_rankagre_' . $meta);
    }
    foreach (['audit_consent', 'community_site_token_v2', 'cache_gen', 'legacy_shortcode', 'legacy_migration'] as $opt) {
        delete_option('rankagre_' . $opt);
    }

    /* v1.0.0-rc34 : user meta des notices masquées (jamais nettoyées jusqu'ici). */
    delete_metadata('user', 0, 'rankagre_branding_card_dismissed', '', true);
    delete_metadata('user', 0, 'rankagre_dismiss_uninstall_notice', '', true);

    /* ============================================================================
     *  3. Suppression de tous les transients du plugin
     * ============================================================================
     *
     * Pattern : _transient_rankagre_* (valeurs) et _transient_timeout_rankagre_* (TTLs).
     * On utilise esc_like + prepare pour la requête LIKE (cohérent avec le code du
     * plugin lui-même qui suit ce pattern aux lignes class-settings.php:7895
     * et rankit-agent-ready.php:1957).
     */
    $like_normal  = $wpdb->esc_like('_transient_rankagre_') . '%';
    $like_timeout = $wpdb->esc_like('_transient_timeout_rankagre_') . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table or controlled query: no user input reaches the interpolated identifiers; caching/preparation do not apply (write, migration, cleanup, or table-name identifier).
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
        $like_normal,
        $like_timeout
    ));

    // Multisite : sur les installs multisite, les transients peuvent aussi être
    // stockés dans wp_sitemeta (transients réseau). On nettoie aussi.
    if (is_multisite()) {
        $like_site_normal  = $wpdb->esc_like('_site_transient_rankagre_') . '%';
        $like_site_timeout = $wpdb->esc_like('_site_transient_timeout_rankagre_') . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table or controlled query: no user input reaches the interpolated identifiers; caching/preparation do not apply (write, migration, cleanup, or table-name identifier).
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s",
            $like_site_normal,
            $like_site_timeout
        ));
    }

    /* ============================================================================
     *  4. Désinscription du cron de purge analytics
     * ============================================================================
     *
     * Note : register_deactivation_hook fait déjà ça, mais l'utilisateur peut avoir
     * supprimé le plugin sans le désactiver d'abord (c'est rare mais possible via
     * suppression manuelle du dossier puis « Supprimer » via l'UI). On le refait
     * ici pour être complet.
     */
    $timestamp = wp_next_scheduled('rankagre_analytics_purge');
    if ($timestamp) {
        wp_unschedule_event($timestamp, 'rankagre_analytics_purge');
    }
    /* v1.0.0-rc34 : les deux autres crons du plugin n'étaient pas déprogrammés ici. */
    wp_clear_scheduled_hook('rankagre_community_stats_weekly');
    wp_clear_scheduled_hook('rankagre_purge_stale_excluded_md');
    wp_clear_scheduled_hook('rankagre_refresh_root_static_files'); // rc35

    /* ============================================================================
     *  5. Suppression du dossier de stockage des .md
     * ============================================================================
     *
     * v0.9.101+ : tous les .md générés par le plugin sont centralisés dans
     * wp-content/uploads/rankit-agent-ready/. La désinstallation supprime ce dossier
     * complet (avec son contenu et ses fichiers de protection .htaccess / index.php).
     *
     * v0.9.105 : durcissement de la suppression — deux passes (RecursiveIterator
     * + fallback scandir) pour gérer les cas où l'iterator rate des fichiers
     * (filesystems exotiques, race conditions, permissions partielles).
     *
     * Sécurité :
     *  - Utilise wp_upload_dir() pour récupérer le path uploads correct
     *  - realpath() pour résoudre les symlinks
     *  - rejet explicite des fichiers/dossiers symlinks
     *  - vérification que realpath de chaque fichier reste sous le dossier upload
     *  - cap à 50 000 fichiers scannés (anti-DoS sur sites énormes)
     *
     * Cohérence avec llms.txt : si le plugin générait un fichier physique llms.txt
     * à la racine ABSPATH (mode physique opt-in), on le supprime aussi à la
     * désinstallation pour ne laisser aucune trace.
     */

    // 5a. Suppression récursive du dossier upload du plugin (deux passes)
    $upload_dir = wp_upload_dir();
    if (is_array($upload_dir) && empty($upload_dir['error']) && !empty($upload_dir['basedir'])) {
        $static_root = rtrim((string) $upload_dir['basedir'], '/\\') . '/rankit-agent-ready/';

        if (is_dir($static_root)) {
            $upload_real = realpath(rtrim($static_root, '/\\'));
            if ($upload_real !== false) {
                $upload_real_norm = rtrim($upload_real, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
                $max_scan = 50000;

                // ===== PASSE 1 : RecursiveIteratorIterator (CHILD_FIRST)
                // Méthode propre qui gère bien les sous-dossiers profonds.
                $scanned = 0;
                try {
                    $iterator = new \RecursiveIteratorIterator(
                        new \RecursiveDirectoryIterator($static_root, \FilesystemIterator::SKIP_DOTS),
                        \RecursiveIteratorIterator::CHILD_FIRST // fichiers avant dossiers parents
                    );
                    foreach ($iterator as $file) {
                        if (++$scanned > $max_scan) break;
                        if ($file->isLink()) continue;
                        $real = realpath($file->getPathname());
                        if ($real === false) continue;
                        if (strpos($real, $upload_real_norm) !== 0) continue;
                        if ($file->isFile()) {
                            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
                            \RankitAgentReady\fs_delete($file->getPathname());
                        } elseif ($file->isDir()) {
                            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
                            \RankitAgentReady\fs_rmdir($file->getPathname());
                        }
                    }
                } catch (\Throwable $e) {
                    // skip silencieusement
                }

                // ===== PASSE 2 : fallback scandir récursif manuel
                // Au cas où la passe 1 aurait raté des fichiers (race condition,
                // iterator buggué sur certains filesystems, etc.). Approche plus
                // simple mais plus robuste pour les cas edge.
                if (is_dir($static_root)) {
                    $stack = [$static_root];
                    $scanned = 0;

                    // Phase 2a : collecte tous les paths (en remontant les profondeurs)
                    $all_files = [];
                    $all_dirs = [];
                    while (!empty($stack) && $scanned < $max_scan) {
                        $current_dir = array_pop($stack);
                        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
                        $entries = @scandir($current_dir);
                        if ($entries === false) continue;
                        foreach ($entries as $entry) {
                            if (++$scanned > $max_scan) break 2;
                            if ($entry === '.' || $entry === '..') continue;
                            $full_path = rtrim($current_dir, '/\\') . '/' . $entry;
                            if (is_link($full_path)) continue; // jamais suivre un symlink
                            $real = realpath($full_path);
                            if ($real === false) continue;
                            if (strpos($real, $upload_real_norm) !== 0) continue;
                            if (is_file($full_path)) {
                                $all_files[] = $full_path;
                            } elseif (is_dir($full_path)) {
                                $all_dirs[] = $full_path;
                                $stack[] = $full_path;
                            }
                        }
                    }

                    // Phase 2b : suppression des fichiers
                    foreach ($all_files as $f) {
                        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
                        \RankitAgentReady\fs_delete($f);
                    }

                    // Phase 2c : suppression des dossiers (les plus profonds en premier)
                    usort($all_dirs, function ($a, $b) {
                        return strlen($b) - strlen($a); // plus long path = plus profond = en premier
                    });
                    foreach ($all_dirs as $d) {
                        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
                        \RankitAgentReady\fs_rmdir($d);
                    }
                }

                // ===== Suppression finale du dossier racine du plugin
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
                \RankitAgentReady\fs_rmdir($static_root);
            }
        }
    }

    // 5b. (1.0.0) Le plugin n'écrit plus aucun fichier à la racine du site :
    //     rien à supprimer ici en dehors du bloc .htaccess ci-dessous.

    /* ============================================================================
     *  6. Retrait des blocs .htaccess
     * ============================================================================
     *
     * Reproduit la logique de rankit-agent-ready.php:remove_htaccess_rules() et
     * remove_bot_filter_htaccess() (v0.9.98). Deux blocs distincts à nettoyer :
     *  - "# BEGIN/END WP Agent-Ready"                     (bloc principal)
     *  - "# BEGIN/END WP Agent-Ready · Filtrage Robots"   (bloc filtrage v0.9.98)
     *
     * Ordre important : retirer d'abord le bloc filtrage (préfixe identique au
     * bloc principal mais marqueur plus long) pour éviter qu'un match approximatif
     * du bloc principal n'avale aussi le bloc filtrage.
     */
    $htaccess_path = \RankitAgentReady\rankagre_root_path('.htaccess');
    if (file_exists($htaccess_path) && \RankitAgentReady\fs_is_writable($htaccess_path)) {
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
        $current = \RankitAgentReady\fs_read($htaccess_path);
        if ($current !== false && $current !== '') {
            $marker_pairs = [
                // v0.9.98 : retirer en premier le bloc filtrage (marqueur plus spécifique)
                ['# BEGIN WP Agent-Ready · Filtrage Robots', '# END WP Agent-Ready · Filtrage Robots'],
                /* v1.0.0-rc26 : le bloc du cadenas de blocage (insert_with_markers)
                   manquait aux paires — ses marqueurs, même vides, survivaient à la
                   désinstallation (observé en production). */
                ['# BEGIN WP Agent Ready - Blocked Bots', '# END WP Agent Ready - Blocked Bots'],
                // Puis le bloc principal
                ['# BEGIN WP Agent-Ready', '# END WP Agent-Ready'],
            ];
            $new = $current;
            $changed = false;
            foreach ($marker_pairs as $pair) {
                list($marker_start, $marker_end) = $pair;
                if (strpos($new, $marker_start) === false) continue;
                /* v1.0.0-rc26 : marqueurs ANCRÉS en fin de ligne ([ \t]*\n).
                   Sans ancrage, le marqueur COURT du bloc principal matchait le
                   début du marqueur LONG du sub-bloc « · Filtrage Robots » et
                   l'amputait en laissant le suffixe orphelin — le mécanisme
                   exact qui a pollué des .htaccess en production. L'ordre
                   long-d'abord protégeait déjà en pratique ; l'ancrage rend la
                   protection intrinsèque (defense-in-depth). */
                $pattern = '#\n?' . preg_quote($marker_start, '#') . '[ \t]*\n.*?' . preg_quote($marker_end, '#') . '[ \t]*(?:\n|$)#s';
                $tmp = preg_replace($pattern, '', $new);
                if ($tmp !== null && $tmp !== $new) {
                    $new = $tmp;
                    $changed = true;
                }
            }
            /* v1.0.0-rc26 : purge des débris « · Filtrage Robots » laissés par les
               retraits non ancrés des versions anciennes (lignes orphelines et
               suffixes fusionnés sur des lignes étrangères). Même logique
               chirurgicale que la purge de inject_htaccess_rules(). */
            $tmp = preg_replace('/^[ \t]*· Filtrage Robots[ \t]*$\n?/m', '', $new);
            if ($tmp !== null && $tmp !== $new) { $new = $tmp; $changed = true; }
            $tmp = preg_replace('/^(?!# (?:BEGIN|END) WP Agent-Ready)([^\n]*?)[ \t]+· Filtrage Robots[ \t]*$/m', '$1', $new);
            if ($tmp !== null && $tmp !== $new) { $new = $tmp; $changed = true; }
            if ($changed) {
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
                \RankitAgentReady\fs_write($htaccess_path, $new);
            }
        }
    }

    /* 7. (1.0.0) robots.txt : le plugin ne modifie plus le fichier physique
       (il propose le texte à coller) ; son robots.txt virtuel disparaît avec
       lui. Rien à nettoyer. */

    /* ============================================================================
     *  8. Flush du cache options pour que la prochaine requête voie les changements
     * ============================================================================
     */
    // Pas de wp_cache_flush() : delete_option() et delete_transient() tiennent
    // déjà le cache objet à jour, inutile de vider celui des autres extensions.
}

rankagre_uninstall_run();
