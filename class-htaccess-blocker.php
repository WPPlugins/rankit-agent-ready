<?php
/**
 * .htaccess Bot Blocking Engine
 *
 * Gère le blocage hard via Apache/LiteSpeed mod_rewrite, en complément du
 * blocage robots.txt poli existant. Distinction sémantique majeure :
 *
 *   - robots.txt → "demande au bot de ne pas crawler" (politesse)
 *   - .htaccess  → "refuse la requête au niveau HTTP" (force)
 *
 * Architecture :
 *
 *   Option WP `rankagre_blocked_htaccess` = ['AhrefsBot', 'SemrushBot', ...]
 *
 *   Quand l'option change (via hook update_option), on régénère le bloc
 *   inséré dans le .htaccess racine via insert_with_markers(). Marqueurs :
 *
 *     # BEGIN WP Agent Ready - Blocked Bots
 *     <IfModule mod_rewrite.c>
 *         RewriteEngine On
 *         RewriteCond %{HTTP_USER_AGENT} (AhrefsBot|SemrushBot|...) [NC]
 *         RewriteRule .* - [F,L]
 *     </IfModule>
 *     # END WP Agent Ready - Blocked Bots
 *
 * Garde-fous :
 *
 *   1. Whitelist stricte des UA bloquables (constante en dur, pas d'input
 *      libre) pour éviter de bloquer Mozilla, Chrome, Googlebot, etc.
 *   2. Detection mod_rewrite + .htaccess writable avant tentative
 *   3. Hook on plugin uninstall : nettoyage automatique du bloc
 *   4. Capability check : seul `manage_options` peut toggle
 *   5. Nonce sur toute requête AJAX
 *
 * @package RankitAgentReady
 * @since 1.0.0-rc3
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Whitelist STRICTE des User-Agents qu'on autorise à bloquer via .htaccess.
 *
 * Cette liste est dérivée des helpers `bot_filter_seo_list()` et
 * `bot_filter_commercial_list()` à chaque appel, donc se met à jour
 * automatiquement si on ajoute des bots SEO/commerciaux au catalogue.
 *
 * On NE bloque JAMAIS les bots IA (catégorie séparée gérée par robots.txt
 * exclusivement, car le hard-block .htaccess d'un bot IA casserait les
 * promesses des LLMs envers les sites participants à l'écosystème).
 *
 * @return array<string> Liste des User-Agents bloquables
 */
function htaccess_blockable_uas(): array
{
    $uas = [];
    if (function_exists(__NAMESPACE__ . '\\bot_filter_seo_list')) {
        $uas = array_merge($uas, array_keys(bot_filter_seo_list()));
    }
    if (function_exists(__NAMESPACE__ . '\\bot_filter_commercial_list')) {
        $uas = array_merge($uas, array_keys(bot_filter_commercial_list()));
    }
    // Defense-in-depth : filtrer pour ne garder QUE les UA composés de
    // caractères ASCII alphanumériques + tirets/underscores. Empêche
    // toute injection de méta-caractères regex/Apache dans le .htaccess.
    $uas = array_filter($uas, static function ($ua) {
        return is_string($ua) && preg_match('/^[A-Za-z0-9_\- ]+$/', $ua); // rc35 : espace accepté
    });
    return array_values(array_unique($uas));
}

/**
 * Détecte si le serveur supporte les directives .htaccess.
 *
 * Apache, LiteSpeed et OpenLiteSpeed honorent .htaccess.
 * Nginx pur ne le lit JAMAIS (configuration via nginx.conf uniquement).
 * Certains hébergeurs mutualisés avec Apache désactivent AllowOverride.
 *
 * @return bool true si .htaccess est probablement actif sur ce serveur
 */
function htaccess_server_supported(): bool
{
    // Apache, LiteSpeed et dérivés exposent ces strings dans SERVER_SOFTWARE
    $server = isset($_SERVER['SERVER_SOFTWARE'])
        ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE']))
        : '';
    if ($server === '') return true; // fallback prudent : on tente

    $server_lower = strtolower($server);
    if (strpos($server_lower, 'apache') !== false) return true;
    if (strpos($server_lower, 'litespeed') !== false) return true;
    if (strpos($server_lower, 'nginx') !== false) return false;
    return true; // serveur inconnu : on tente, l'écriture peut échouer
}

/**
 * Renvoie le chemin du .htaccess racine ABSPATH.
 *
 * @return string|null Path absolu, ou null si introuvable / hors ABSPATH
 */
function htaccess_file_path(): ?string
{
    $path = rankagre_root_path('.htaccess');
    // Defense-in-depth : on s'assure que le chemin résolu reste dans ABSPATH
    // (anti-traversal au cas où ABSPATH serait étrangement défini).
    $real = @realpath(dirname($path));
    $real_abspath = @realpath(rankagre_root_path());
    if ($real && $real_abspath && strpos($real, $real_abspath) !== 0) {
        return null;
    }
    return $path;
}

/**
 * Vérifie si .htaccess est inscriptible (existant et writable, ou créable).
 *
 * @return bool
 */
function htaccess_is_writable(): bool
{
    $path = htaccess_file_path();
    if ($path === null) return false;
    if (file_exists($path)) {
        return wp_is_writable($path);
    }
    // Le fichier n'existe pas encore : on vérifie que le dossier est writable
    return wp_is_writable(dirname($path));
}

/**
 * Construit le bloc Apache à insérer dans .htaccess.
 *
 * @param array<string> $uas Liste des UA à bloquer (déjà filtrée whitelist)
 * @return array<string> Lignes à passer à insert_with_markers()
 */
function htaccess_build_rules(array $uas): array
{
    /* v1.0.0-rc35 : la whitelist accepte désormais l'espace (noms du
       catalogue SEO « Screaming Frog SEO Spider », « Sogou web spider »,
       « Linguee Bot » qui étaient silencieusement ignorés, donc jamais
       bloqués) ; l'espace est converti en \s pour Apache. */
    $uas = array_filter($uas, static function ($ua) {
        return is_string($ua) && preg_match('/^[A-Za-z0-9_\- ]+$/', $ua);
    });
    if (empty($uas)) {
        return []; // bloc vide = WordPress retire automatiquement les marqueurs
    }
    // Pipe-separated pour le pattern regex Apache. La whitelist garantit
    // l'absence de méta-caractères regex ; seul l'espace demande un échappement.
    $pattern = implode('|', array_map(static function ($ua) {
        return str_replace(' ', '\\s', $ua);
    }, $uas));
    return [
        '<IfModule mod_rewrite.c>',
        '    RewriteEngine On',
        '    RewriteCond %{HTTP_USER_AGENT} (' . $pattern . ') [NC]',
        '    RewriteRule .* - [F,L]',
        '</IfModule>',
    ];
}

/**
 * Régénère le bloc .htaccess à partir de l'option `rankagre_blocked_htaccess`.
 *
 * Appelée automatiquement quand l'option change (hook update_option).
 * Utilise la fonction officielle WordPress `insert_with_markers()` qui :
 *  - Gère le file locking nativement
 *  - Préserve toutes les autres règles du .htaccess
 *  - Ajoute / met à jour / retire le bloc selon que la liste est vide ou non
 *
 * @return bool true si écriture réussie, false sinon
 */
function htaccess_rebuild_rules(): bool
{
    if (function_exists(__NAMESPACE__ . '\\rankagre_root_files_allowed') && !rankagre_root_files_allowed()) return false; // rc35 : multisite, sous-site
    $path = htaccess_file_path();
    if ($path === null) return false;
    if (!htaccess_is_writable()) return false;

    $blocked = get_option('rankagre_blocked_htaccess', []);
    if (!is_array($blocked)) $blocked = [];

    // Defense-in-depth : on filtre encore contre la whitelist au moment
    // de l'écriture, même si la sauvegarde de l'option l'a déjà fait.
    $allowed_uas = htaccess_blockable_uas();
    $blocked = array_values(array_intersect($blocked, $allowed_uas));

    $rules = htaccess_build_rules($blocked);

    // insert_with_markers nécessite ce fichier (peut ne pas être chargé hors admin)
    if (!function_exists('insert_with_markers')) {
        require_once ABSPATH . 'wp-admin/includes/misc.php';
    }

    /* v1.0.0-rc23 : sauvegarde horodatée avant l'écriture du bloc de
       blocage (voir rankagre_htaccess_backup dans rankit-agent-ready.php). */
    if (function_exists(__NAMESPACE__ . '\\rankagre_htaccess_backup')) {
        rankagre_htaccess_backup();
    }
    $written = (bool) insert_with_markers($path, 'WP Agent Ready - Blocked Bots', $rules);

    /* v1.0.0-rc22 : self-check auto-réparant après écriture du bloc de
       blocage. Ces règles sont des RewriteCond conditionnelles par
       User-Agent — exactement la catégorie qui peut produire un 500 serveur
       si un pattern est mal formé. Coût : 1-2 loopbacks, uniquement au
       moment où l'admin (dé)verrouille un cadenas, jamais en trafic normal.
       Note : le self-check teste avec un UA de bot IA (GPTBot), pas les UA
       SEO/scrapers bloqués ici, mais une erreur de SYNTAXE .htaccess casse
       toutes les requêtes — elle sera donc détectée quel que soit l'UA. */
    if ($written && function_exists(__NAMESPACE__ . '\\rankagre_htaccess_self_check')) {
        rankagre_htaccess_self_check();
    }
    return $written;
}

/**
 * Hook : régénère automatiquement le .htaccess quand l'option change.
 */
add_action('update_option_rankagre_blocked_htaccess', static function ($old, $new) {
    htaccess_rebuild_rules();
}, 10, 2);

/**
 * Hook : régénère aussi lors de l'AJOUT initial de l'option (premier toggle).
 */
add_action('add_option_rankagre_blocked_htaccess', static function ($name, $value) {
    htaccess_rebuild_rules();
}, 10, 2);

/**
 * Hook : nettoyage du bloc .htaccess à la désactivation du plugin.
 * Évite de laisser des règles orphelines en cas de désinstallation.
 */
register_deactivation_hook(__DIR__ . '/rankit-agent-ready.php', static function () {
    $path = htaccess_file_path();
    if ($path === null || !file_exists($path) || !wp_is_writable($path)) return;
    /* v1.0.0-rc34 : si le plugin n'a jamais écrit son bloc, ne rien faire —
       insert_with_markers() avec une liste vide AJOUTAIT un bloc BEGIN/END
       vide à chaque désactivation sur un .htaccess qui ne le contenait pas. */
    $current = fs_read($path);
    if ($current === false || strpos($current, '# BEGIN WP Agent Ready - Blocked Bots') === false) return;
    if (!function_exists('insert_with_markers')) {
        require_once ABSPATH . 'wp-admin/includes/misc.php';
    }
    insert_with_markers($path, 'WP Agent Ready - Blocked Bots', []);
});

/**
 * AJAX endpoint pour toggle un cadenas (robots ou htaccess).
 *
 * Payload attendu :
 *   nonce  : rankagre_lock_toggle nonce
 *   bot    : nom du UA
 *   target : 'robots' ou 'htaccess'
 *   state  : 1 (bloquer) ou 0 (autoriser)
 *
 * Réponse JSON :
 *   { success: true, state: 1, message?: 'optionnel' }
 *   { success: false, message: 'raison' }
 */
add_action('wp_ajax_rankagre_toggle_bot_lock', static function () {
    // 1. Capability check
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => __('Insufficient permissions.', 'rankit-agent-ready')], 403);
    }
    // 2. Nonce check
    $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
    if (!wp_verify_nonce($nonce, 'rankagre_lock_toggle')) {
        wp_send_json_error(['message' => __('Invalid token.', 'rankit-agent-ready')], 403);
    }
    // 3. Parsing des inputs avec defense-in-depth
    $bot    = isset($_POST['bot'])    ? sanitize_text_field(wp_unslash($_POST['bot']))    : '';
    $target = isset($_POST['target']) ? sanitize_text_field(wp_unslash($_POST['target'])) : '';
    $state  = isset($_POST['state'])  ? (int) $_POST['state'] : 0;
    $state  = $state ? 1 : 0;

    if (!in_array($target, ['robots', 'htaccess'], true)) {
        wp_send_json_error(['message' => __('Invalid target.', 'rankit-agent-ready')], 400);
    }
    // 4. Whitelist UA stricte : on ne peut toggler QUE des bots reconnus
    $allowed_uas = htaccess_blockable_uas();
    if (!in_array($bot, $allowed_uas, true)) {
        wp_send_json_error(['message' => __('Unrecognized bot.', 'rankit-agent-ready')], 400);
    }

    if ($target === 'robots') {
        // Pour robots.txt, on touche aux options existantes du plugin.
        // Format : on déduit dans quelle liste appartient le bot (SEO ou commercial)
        $is_seo = function_exists(__NAMESPACE__ . '\\bot_filter_seo_list')
            && isset(bot_filter_seo_list()[$bot]);
        $option_key_base = RANKAGRE_OPTION_KEY;
        $sub_key = $is_seo ? 'bot_filter_seo_blocked' : 'bot_filter_commercial_blocked';

        $settings = get_option($option_key_base, []);
        if (!is_array($settings)) $settings = [];
        $list = isset($settings[$sub_key]) && is_array($settings[$sub_key]) ? $settings[$sub_key] : [];

        if ($state === 1) {
            if (!in_array($bot, $list, true)) $list[] = $bot;
        } else {
            $list = array_values(array_filter($list, static function ($v) use ($bot) {
                return $v !== $bot;
            }));
        }
        $settings[$sub_key] = $list;
        update_option($option_key_base, $settings);
    } else {
        // .htaccess : option dédiée
        $list = get_option('rankagre_blocked_htaccess', []);
        if (!is_array($list)) $list = [];

        if ($state === 1) {
            if (!in_array($bot, $list, true)) $list[] = $bot;
        } else {
            $list = array_values(array_filter($list, static function ($v) use ($bot) {
                return $v !== $bot;
            }));
        }
        update_option('rankagre_blocked_htaccess', $list);
        // La régénération du .htaccess est déclenchée automatiquement
        // via le hook update_option_rankagre_blocked_htaccess ci-dessus.
    }
    wp_send_json_success([
        'state' => $state,
        'bot'   => $bot,
        'target'=> $target,
    ]);
});

/**
 * Helper : retourne l'état "bloqué" d'un bot pour les 2 mécanismes.
 *
 * @param string $ua Le User-Agent
 * @return array{robots: bool, htaccess: bool}
 */
function bot_lock_state(string $ua): array
{
    $settings = get_option(RANKAGRE_OPTION_KEY, []);
    if (!is_array($settings)) $settings = [];
    $seo_blocked = isset($settings['bot_filter_seo_blocked']) && is_array($settings['bot_filter_seo_blocked'])
        ? $settings['bot_filter_seo_blocked'] : [];
    $com_blocked = isset($settings['bot_filter_commercial_blocked']) && is_array($settings['bot_filter_commercial_blocked'])
        ? $settings['bot_filter_commercial_blocked'] : [];
    $htaccess_blocked = get_option('rankagre_blocked_htaccess', []);
    if (!is_array($htaccess_blocked)) $htaccess_blocked = [];

    return [
        'robots'   => in_array($ua, $seo_blocked, true) || in_array($ua, $com_blocked, true),
        'htaccess' => in_array($ua, $htaccess_blocked, true),
    ];
}
