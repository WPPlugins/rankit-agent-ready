<?php
/**
 * ============================================================================
 *  MARKDOWN FOR AGENTS : ONBOARDING WIZARD
 * ============================================================================
 *
 * Wizard de configuration affiché au premier lancement du plugin.
 *
 * Architecture :
 *  - 4 étapes : Bienvenue, Diagnostic serveur, Préférences, Setup final
 *  - Redirection automatique après activation du plugin (pattern Yoast / RankMath)
 *  - Détection des activations bulk / WP-CLI : pas de redirection dans ces cas
 *  - Skippable à tout moment via lien "Plus tard"
 *  - Mémorise l'état (option rankagre_wizard_completed) pour ne pas réafficher
 *  - Page admin séparée (admin.php?page=rankit-agent-ready-wizard)
 *
 * Conformité WordPress.org guidelines :
 *  - Pas de constants nags : wizard apparaît une fois, pas de relance forcée
 *  - Pas de hijack admin : si l'utilisateur skip, il accède normalement aux réglages
 *  - Detection bulk activate : on ne redirige pas si plusieurs plugins sont activés en même temps
 *
 * @package RankitAgentReady
 * @since 2.13.0
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) exit;

/**
 * Identifiant de la page wizard (utilisé dans admin.php?page=...).
 */
const RANKAGRE_WIZARD_PAGE_SLUG = 'rankit-agent-ready-wizard';

/**
 * Hook : redirection automatique vers le wizard après activation du plugin.
 *
 * Mécanisme :
 *  1. À l'activation, on stocke un flag transient rankagre_activation_redirect=1
 *  2. Au prochain admin_init, on lit ce flag et redirige vers la page wizard
 *  3. On supprime le flag pour ne pas rediriger plusieurs fois
 *
 * Détection des activations problématiques pour ne PAS rediriger :
 *  - Activation bulk (plusieurs plugins en même temps via case à cocher)
 *  - Activation via WP-CLI (`wp plugin activate`)
 *  - Activation network (multisite)
 *  - Wizard déjà complété par le passé
 */
/**
 * URL d'une étape du wizard, signée par un nonce.
 */
function rankagre_wizard_step_url(string $step): string
{
    return add_query_arg(
        ['page' => RANKAGRE_WIZARD_PAGE_SLUG, 'step' => $step, '_wpnonce' => wp_create_nonce('rankagre_wizard_step')],
        admin_url('admin.php')
    );
}

/**
 * Activation hook : déclenche la redirection vers le wizard d'onboarding au
 * premier lancement. Skip si activation bulk, WP-CLI, network multisite, ou
 * wizard déjà complété.
 *
 * v0.9.95 : extrait en fonction nommée pour orchestration centralisée (F-009).
 * Le hook unique dans rankit-agent-ready.php appelle cette fonction APRÈS
 * activate_core() (pour que les rewrite rules soient flushées) et APRÈS
 * activate_analytics() (pour que la table existe avant que l'utilisateur
 * arrive sur la page admin).
 */
function activate_wizard(): void
{
    // Détecter activation bulk : la query string contient action=activate-selected
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WordPress core's own bulk-activation request (nonce checked by core in plugins.php); only read to skip the welcome redirect.
    if (isset($_REQUEST['action']) && $_REQUEST['action'] === 'activate-selected') {
        return;
    }
    // Détecter activation via WP-CLI : constante WP_CLI définie pendant l'activation
    if (defined('WP_CLI') && WP_CLI) {
        return;
    }
    // Détecter activation network sur multisite : ne pas rediriger
    if (is_multisite() && function_exists('is_network_admin') && is_network_admin()) {
        return;
    }
    // Détecter wizard déjà complété : pas de relance
    if (get_option('rankagre_wizard_completed')) {
        return;
    }
    // Stocker le flag de redirection (expire dans 30s pour éviter une redirection
    // si l'utilisateur active puis quitte tout de suite l'admin)
    set_transient('rankagre_activation_redirect', 1, 30);
}

/**
 * Hook : effectue la redirection vers le wizard si le flag d'activation est présent.
 */
add_action('admin_init', function () {
    if (!get_transient('rankagre_activation_redirect')) return;
    delete_transient('rankagre_activation_redirect');
    // Sécurité : ne rediriger que pour les admins, pas en AJAX, pas pendant l'activation elle-même
    if (!current_user_can('manage_options')) return;
    if (wp_doing_ajax()) return;
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WordPress core flag set after a bulk activation; only read to skip the welcome redirect.
    if (isset($_GET['activate-multi'])) return;
    wp_safe_redirect(admin_url('admin.php?page=' . RANKAGRE_WIZARD_PAGE_SLUG));
    exit;
});

/**
 * Enregistrement de la page admin du wizard.
 *
 * On utilise add_submenu_page avec un parent_slug null pour la rendre invisible
 * dans le menu (on ne veut pas qu'elle apparaisse comme un onglet permanent).
 * La page n'est accessible que via redirection ou lien direct.
 */
add_action('admin_menu', function () {
    /* v1.0.0-rc15 : fix critique du parent_slug.
       Auparavant : parent_slug vide ('') pour cacher la page du menu visible.
       Problème : WordPress moderne (5.3+) rejette les pages avec parent_slug vide
       avec "Désolé, vous n'avez pas l'autorisation d'accéder à cette page" même
       pour les admins. Le pattern n'est plus supporté par le core (cf. doc officielle
       add_submenu_page : "Passing null is not supported by core and may lead to
       undefined behavior").

       Nouvelle approche : on rattache la page au menu "Options" (options.php) qui
       est techniquement un menu valide mais qui n'apparaît pas dans le menu admin
       de premier niveau. On retire ensuite l'item du sous-menu avec
       remove_submenu_page pour qu'il n'apparaisse nulle part dans le menu. */
    /* v1.0.0-rc35 : l'assistant est un sous-menu visible du menu Rankit Agent Ready
       (l'URL admin.php?page=rankit-agent-ready-wizard est inchangée). */
    $rankagre_wizard_hook = add_submenu_page(
        'rankit-agent-ready',
        __('Rankit Agent Ready setup', 'rankit-agent-ready'),
        __('Setup wizard', 'rankit-agent-ready'),
        'manage_options',
        RANKAGRE_WIZARD_PAGE_SLUG,
        __NAMESPACE__ . '\\render_wizard_page'
    );
    /* v1.0.0-rc34 : la page étant retirée du sous-menu, WordPress ne retrouve
       plus son titre et admin-header.php passait null à strip_tags()
       (dépréciation PHP 8.1+ dans debug.log à chaque ouverture de l'assistant).
       On fournit le titre explicitement au chargement de la page. */
    if ($rankagre_wizard_hook) {
        add_action('load-' . $rankagre_wizard_hook, function () {
            $GLOBALS['title'] = __('Rankit Agent Ready setup', 'rankit-agent-ready');
        });
    }
    // Retire l'item du sous-menu Options pour qu'il n'apparaisse pas
    // rc35 : plus de remove_submenu_page — l'assistant est volontairement visible.
}, 15); /* rc35 : après le menu principal (10), avant Export OKF (20) */

/**
 * Handler des actions POST du wizard (passage à l'étape suivante, skip).
 */
add_action('admin_init', function () {
    if (!isset($_POST['rankagre_wizard_action'])) return;
    if (!current_user_can('manage_options')) return;
    /* Durcissement (v0.6.2) : wp_unslash avant wp_verify_nonce.
       WordPress applique magic_quotes-style escaping aux superglobales POST/GET ;
       sans wp_unslash, le nonce reçu peut contenir des slashes ajoutés et la
       vérification échoue de manière intermittente selon la config PHP. */
    if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_key(wp_unslash($_POST['_wpnonce'])), 'rankagre_wizard_step')) {
        wp_die(esc_html__('Invalid nonce. Please try again.', 'rankit-agent-ready'));
    }

    $action = sanitize_text_field(wp_unslash($_POST['rankagre_wizard_action']));

    // Skip total du wizard
    if ($action === 'skip') {
        // v0.9.94 : autoload=false sur les options du wizard (lues uniquement
        // au boot d'admin_init pour décider d'afficher le wizard, pas besoin
        // d'être chargées sur le frontend ni à chaque requête).
        update_option('rankagre_wizard_completed', 1, false);
        update_option('rankagre_wizard_skipped', 1, false);
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }

    // Étape 3 : sauvegarder les préférences puis passer à l'étape 4
    if ($action === 'save_preferences') {
        $settings = get_plugin_settings();
        // Détection User-Agent
        $settings['detect_by_user_agent'] = !empty($_POST['detect_ua']) ? 1 : 0;

        // v0.9.0 : Content-Signal en mode unifié (cohérent avec la nouvelle UI)
        // 3 modes supportés : 'maximum', 'citation_only' (défaut recommandé), 'strict_no_ai'
        $cs_mode = isset($_POST['cs_mode']) ? sanitize_text_field(wp_unslash($_POST['cs_mode'])) : 'citation_only';
        $valid_cs_modes = ['maximum', 'citation_only', 'strict_no_ai'];
        $settings['content_signal_mode'] = in_array($cs_mode, $valid_cs_modes, true) ? $cs_mode : 'citation_only';

        // Indexation Google
        $settings['index_md_files'] = !empty($_POST['index_md']) ? 1 : 0;

        /* v1.0.0-rc33 : publication OKF à /okf/ (opt-in via le wizard,
           désactivé par défaut). Si activé, on régénère les rewrite rules
           pour que /okf/ réponde dès la fin du wizard. */
        // 1.1.0 : recherche pour les agents (opt-in).
        $settings['agent_search_enabled'] = !empty($_POST['agent_search_enabled']) ? 1 : 0;
        $okf_was = !empty($settings['okf_publish']);
        $settings['okf_publish'] = !empty($_POST['okf_publish']) ? 1 : 0;
        $okf_now = (bool) $settings['okf_publish'];

        update_option(RANKAGRE_OPTION_KEY, $settings);

        if ($okf_was !== $okf_now && function_exists('flush_rewrite_rules')) {
            if ($okf_now) {
                add_rewrite_rule('^okf/?$', 'index.php?rankagre_okf_route=index', 'top');
                add_rewrite_rule('^okf/(.+?)/?$', 'index.php?rankagre_okf_route=$matches[1]', 'top');
            }
            flush_rewrite_rules(false);
        }

        /* v1.0.0-rc11 : préférences du widget « Résumer avec IA » (bloc 4 du wizard).
           Stockées dans rankagre_summarize_settings (option dédiée), pas dans rankagre_settings.
           - summarize_google_source : bouton Google preferred sources (recommandé : ON)
           - summarize_show_branding : mention « Propulsé par Rankit Agent Ready »
             (v1.0.0-rc37 : opt-in, case décochée par défaut, rien d'affiché sinon).
           On fusionne avec les settings existants pour ne pas écraser les autres clés
           (enabled, placement, post_types, enabled_llms, etc.) du même array. */
        if (function_exists(__NAMESPACE__ . '\\get_summarize_settings')) {
            $summarize_settings = get_summarize_settings();
            $summarize_settings['enable_google_source'] = !empty($_POST['summarize_google_source']) ? 1 : 0;
            $summarize_settings['show_branding']        = !empty($_POST['summarize_show_branding']) ? 1 : 0;
            update_option(RANKAGRE_SUMMARIZE_OPTION_KEY, $summarize_settings);
        }

        wp_safe_redirect(rankagre_wizard_step_url('4'));
        exit;
    }

    // Étape 4 : lancer le setup complet
    if ($action === 'run_setup') {
        // Premier lancement : on démarre sur une configuration vierge (pas de bot bloqué,
        // Content-Signal en mode 'citation_only' par défaut). On passe donc false pour
        // que apply_all_recommendations() applique tous les defaults sans préserver les
        // valeurs courantes (qui sont les valeurs vierges juste après installation).
        /* 1.1.0 : les choix faits à l'étape précédente du wizard sont mis de
           côté puis réappliqués. apply_all_recommendations(false) repart des
           valeurs par défaut : sans cela, ces choix (détection par User-Agent,
           Content-Signal, indexation des .md, /okf/, recherche pour les agents)
           étaient écrasés juste après avoir été enregistrés. */
        $rankagre_wizard_keys = ['detect_by_user_agent', 'content_signal_mode', 'index_md_files', 'okf_publish', 'agent_search_enabled'];
        $rankagre_before = get_option(RANKAGRE_OPTION_KEY, []);
        $rankagre_choices = is_array($rankagre_before) ? array_intersect_key($rankagre_before, array_flip($rankagre_wizard_keys)) : [];
        $results = apply_all_recommendations(false);
        if ($rankagre_choices) {
            $rankagre_after = get_option(RANKAGRE_OPTION_KEY, []);
            if (is_array($rankagre_after)) {
                update_option(RANKAGRE_OPTION_KEY, array_merge($rankagre_after, $rankagre_choices));
            }
        }
        // v0.9.94 : autoload=false (cf. justification ci-dessus pour skip).
        update_option('rankagre_wizard_completed', 1, false);
        update_option('rankagre_wizard_setup_results', $results, false);
        wp_safe_redirect(rankagre_wizard_step_url('done'));
        exit;
    }
});

/**
 * Rendu de la page wizard (routing par étape via $_GET['step']).
 */
function render_wizard_page(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Access denied.', 'rankit-agent-ready'));
    }

    /* v0.9.96 : nocache_headers + X-Frame-Options.
       WordPress émet déjà des headers anti-cache sur la majorité de l'admin via
       send_admin_referrer_headers(), mais le wizard est une page admin custom
       (rendue via add_submenu_page) qui peut traverser certains caches edge
       (CDN avec cache-on-cookie agressif, plugins de cache mal configurés,
       proxys d'entreprise) si aucun header explicite n'est posé.
       Risque fermé : un admin partageant son écran ou utilisant un poste
       partagé pourrait voir l'état "step 4" servi en cache (avec ses choix
       précédents) à un autre admin qui ouvre le wizard juste après. Bénin
       (le wizard utilise wp_create_nonce pour les actions) mais cosmétique.
       X-Frame-Options : protection anti-clickjacking déjà appliquée par WP
       core sur les pages admin standard, mais ré-affirmée explicitement ici
       pour cohérence (defense-in-depth). */
    if (!headers_sent()) {
        nocache_headers();
        header('X-Frame-Options: SAMEORIGIN');
    }

    /* L'étape demandée n'est prise en compte que si le lien porte le nonce du
       wizard (tous les liens internes le portent) ; sinon retour à l'étape 1. */
    $step = '1';
    if (isset($_GET['step'], $_GET['_wpnonce'])
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'rankagre_wizard_step')) {
        $step = sanitize_text_field(wp_unslash($_GET['step']));
    }
    $valid_steps = ['1', '2', '3', '4', 'done'];
    if (!in_array($step, $valid_steps, true)) {
        $step = '1';
    }

    /* Durcissement M10 (v0.6.2) : l'étape "done" ne doit être visible que si le
       setup a réellement été exécuté. Sinon un admin qui forge l'URL ?step=done
       voit l'écran final avec rankagre_wizard_setup_results vide, ce qui donne une
       fausse confirmation de configuration ("Tout est prêt") sans qu'aucune
       action n'ait été appliquée. On retombe sur l'étape 1 dans ce cas. */
    if ($step === 'done' && !get_option('rankagre_wizard_completed')) {
        $step = '1';
    }

    render_wizard_header($step);

    switch ($step) {
        case '1': render_wizard_step_1(); break;
        case '2': render_wizard_step_2(); break;
        case '3': render_wizard_step_3(); break;
        case '4': render_wizard_step_4(); break;
        case 'done': render_wizard_step_done(); break;
    }

    render_wizard_footer();
}

/**
 * Header commun à toutes les étapes : logo, breadcrumb numéroté.
 */
function render_wizard_header(string $current_step): void
{
    $steps = [
        '1' => __('Welcome', 'rankit-agent-ready'),
        '2' => __('Diagnostics', 'rankit-agent-ready'),
        '3' => __('Preferences', 'rankit-agent-ready'),
        '4' => __('Start setup', 'rankit-agent-ready'),
    ];
    $current_num = $current_step === 'done' ? 5 : (int) $current_step;

    ?>
    <div class="rankagre-wizard-wrap">

        <div class="rankagre-wizard-header">
            <div class="rankagre-wizard-logo">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                    <path d="M14 2v6h6"/>
                    <path d="M9 13h6"/>
                    <path d="M9 17h6"/>
                </svg>
                <span class="rankagre-wizard-logo-text">Rankit Agent Ready</span>
            </div>
            <p class="rankagre-wizard-tagline"><?php esc_html_e('Serve clean Markdown to AI agents in just a few clicks.', 'rankit-agent-ready'); ?></p>
        </div>

        <ul class="rankagre-wizard-progress">
            <?php foreach ($steps as $num => $label):
                $class = '';
                if ((int) $num < $current_num) $class = 'is-done';
                elseif ((string) $num === $current_step) $class = 'is-active';
            ?>
                <li class="rankagre-wizard-progress-item <?php echo esc_attr($class); ?>">
                    <span class="rankagre-wizard-progress-num"><?php echo esc_html($num); ?></span>
                    <span class="rankagre-wizard-progress-label"><?php echo esc_html($label); ?></span>
                </li>
            <?php endforeach; ?>
        </ul>

        <div class="rankagre-wizard-card">
    <?php
}

function render_wizard_footer(): void
{
    ?>
        </div>
    </div>
    <?php
}

/**
 * Étape 1 : Bienvenue.
 */
function render_wizard_step_1(): void
{
    $next_url = rankagre_wizard_step_url('2');
    ?>
    <h1><?php esc_html_e('Welcome to Rankit Agent Ready.', 'rankit-agent-ready'); ?></h1>
    <p class="lead">
        <?php esc_html_e('This plugin serves your WordPress content in two forms: HTML for your visitors and Markdown for AI agents. In practice:', 'rankit-agent-ready'); ?>
    </p>

    <ul class="rankagre-wizard-summary-list">
        <li>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <span><strong><?php esc_html_e('A human gets HTML', 'rankit-agent-ready'); ?></strong>, <?php esc_html_e('as before. No visible change for visitors.', 'rankit-agent-ready'); ?></span>
        </li>
        <li>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <span><strong><?php esc_html_e('ClaudeBot, GPTBot, PerplexityBot get Markdown', 'rankit-agent-ready'); ?></strong>, <?php esc_html_e('perfectly structured, on the same URLs.', 'rankit-agent-ready'); ?></span>
        </li>
        <li>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <span><strong><?php esc_html_e('Your robots.txt is enriched', 'rankit-agent-ready'); ?></strong>, <?php esc_html_e('with next-generation Content-Signal directives.', 'rankit-agent-ready'); ?></span>
        </li>
        <li>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <span><strong><?php esc_html_e('Everything follows the standards', 'rankit-agent-ready'); ?></strong> <?php esc_html_e('(RFC 9110 negotiation, llmstxt.org, Web Bot Auth).', 'rankit-agent-ready'); ?></span>
        </li>
    </ul>

    <p class="lead" style="margin-top:18px">
        <?php esc_html_e('This wizard takes 2 minutes. It will check your server, ask you 5 questions, then run the automatic setup.', 'rankit-agent-ready'); ?>
    </p>

    <div class="rankagre-wizard-actions">
        <a href="<?php echo esc_url($next_url); ?>" class="rankagre-wizard-btn-primary">
            <?php esc_html_e('Get started', 'rankit-agent-ready'); ?>
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;flex-shrink:0"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
        </a>
        <form method="post" action="" style="margin:0;display:inline">
            <?php wp_nonce_field('rankagre_wizard_step'); ?>
            <input type="hidden" name="rankagre_wizard_action" value="skip">
            <button type="submit" class="rankagre-wizard-btn-skip"><?php esc_html_e('Skip this wizard', 'rankit-agent-ready'); ?></button>
        </form>
    </div>
    <?php
}

/**
 * Étape 2 : Diagnostic serveur.
 */
function render_wizard_step_2(): void
{
    // Détection serveur
    $server_software = isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : 'Inconnu';
    $is_apache = stripos($server_software, 'apache') !== false;
    $is_litespeed = stripos($server_software, 'litespeed') !== false;
    $is_nginx = stripos($server_software, 'nginx') !== false;

    // Modules Apache
    $modules = function_exists('apache_get_modules') ? apache_get_modules() : [];
    $has_mod_rewrite = empty($modules) || in_array('mod_rewrite', $modules, true);
    $has_mod_headers = empty($modules) || in_array('mod_headers', $modules, true);
    $has_mod_mime = empty($modules) || in_array('mod_mime', $modules, true);

    // .htaccess writable
    $htaccess_path = rankagre_root_path('.htaccess');
    $htaccess_writable = file_exists($htaccess_path) && fs_is_writable($htaccess_path);

    // robots.txt physique
    $robots_path = rankagre_root_path('robots.txt');
    $robots_physical = file_exists($robots_path);

    // PHP version
    $php_version = PHP_VERSION;
    $php_ok = version_compare($php_version, '7.4', '>=');

    // Plugins de cache détectés
    $caches = [];
    if (defined('WP_ROCKET_VERSION')) $caches[] = 'WP Rocket';
    if (defined('LSCWP_V')) $caches[] = 'LiteSpeed Cache';
    if (defined('WPFC_MAIN_PATH') || class_exists('\\WpFastestCache')) $caches[] = 'WP Fastest Cache';
    if (defined('WPCACHEHOME')) $caches[] = 'WP Super Cache';
    if (defined('W3TC')) $caches[] = 'W3 Total Cache';

    // Cloudflare
    $is_cloudflare = !empty($_SERVER['HTTP_CF_RAY']);

    $next_url = rankagre_wizard_step_url('3');
    $back_url = rankagre_wizard_step_url('1');
    ?>
    <h1><?php esc_html_e('Server diagnostics.', 'rankit-agent-ready'); ?></h1>
    <p class="lead">
        <?php esc_html_e('Here is what we detected on your installation. Everything should be green for optimal operation.', 'rankit-agent-ready'); ?>
    </p>

    <div class="rankagre-wizard-diag-grid">
        <?php
        // Serveur web
        $server_label = $is_apache ? 'Apache' : ($is_litespeed ? 'LiteSpeed' : ($is_nginx ? 'nginx' : 'Inconnu'));
        $server_status = ($is_apache || $is_litespeed) ? 'ok' : 'warn';
        ?>
        <div class="rankagre-wizard-diag-item">
            <span class="rankagre-wizard-diag-icon <?php echo esc_attr($server_status); ?>"><?php echo $server_status === 'ok' ? '✓' : '!'; ?></span>
            <span class="rankagre-wizard-diag-label"><?php esc_html_e('Web server', 'rankit-agent-ready'); ?></span>
            <span class="rankagre-wizard-diag-value"><?php echo esc_html($server_label); ?></span>
        </div>

        <div class="rankagre-wizard-diag-item">
            <span class="rankagre-wizard-diag-icon <?php echo esc_attr($php_ok ? 'ok' : 'error'); ?>"><?php echo esc_attr($php_ok ? '✓' : '✗'); ?></span>
            <span class="rankagre-wizard-diag-label"><?php esc_html_e('PHP version', 'rankit-agent-ready'); ?></span>
            <span class="rankagre-wizard-diag-value"><?php echo esc_html($php_version); ?></span>
        </div>

        <?php if (!empty($modules)): ?>
            <div class="rankagre-wizard-diag-item">
                <span class="rankagre-wizard-diag-icon <?php echo esc_attr($has_mod_rewrite ? 'ok' : 'error'); ?>"><?php echo esc_attr($has_mod_rewrite ? '✓' : '✗'); ?></span>
                <span class="rankagre-wizard-diag-label">mod_rewrite</span>
                <span class="rankagre-wizard-diag-value"><?php echo $has_mod_rewrite ? esc_html__('active', 'rankit-agent-ready') : esc_html__('missing', 'rankit-agent-ready'); ?></span>
            </div>
            <div class="rankagre-wizard-diag-item">
                <span class="rankagre-wizard-diag-icon <?php echo esc_attr($has_mod_headers ? 'ok' : 'warn'); ?>"><?php echo esc_attr($has_mod_headers ? '✓' : '!'); ?></span>
                <span class="rankagre-wizard-diag-label">mod_headers</span>
                <span class="rankagre-wizard-diag-value"><?php echo $has_mod_headers ? esc_html__('active', 'rankit-agent-ready') : esc_html__('missing', 'rankit-agent-ready'); ?></span>
            </div>
            <div class="rankagre-wizard-diag-item">
                <span class="rankagre-wizard-diag-icon <?php echo esc_attr($has_mod_mime ? 'ok' : 'warn'); ?>"><?php echo esc_attr($has_mod_mime ? '✓' : '!'); ?></span>
                <span class="rankagre-wizard-diag-label">mod_mime</span>
                <span class="rankagre-wizard-diag-value"><?php echo $has_mod_mime ? esc_html__('active', 'rankit-agent-ready') : esc_html__('missing', 'rankit-agent-ready'); ?></span>
            </div>
        <?php endif; ?>

        <div class="rankagre-wizard-diag-item">
            <span class="rankagre-wizard-diag-icon <?php echo esc_attr($htaccess_writable ? 'ok' : 'warn'); ?>"><?php echo esc_attr($htaccess_writable ? '✓' : '!'); ?></span>
            <span class="rankagre-wizard-diag-label">.htaccess <?php esc_html_e('writable', 'rankit-agent-ready'); ?></span>
            <span class="rankagre-wizard-diag-value"><?php echo $htaccess_writable ? esc_html__('yes', 'rankit-agent-ready') : esc_html__('no', 'rankit-agent-ready'); ?></span>
        </div>

        <div class="rankagre-wizard-diag-item">
            <span class="rankagre-wizard-diag-icon <?php echo esc_attr($robots_physical ? 'warn' : 'ok'); ?>"><?php echo esc_attr($robots_physical ? '!' : '✓'); ?></span>
            <span class="rankagre-wizard-diag-label">robots.txt physique</span>
            <span class="rankagre-wizard-diag-value"><?php echo $robots_physical ? esc_html__('present (will be enriched)', 'rankit-agent-ready') : esc_html__('missing (WP serves a virtual one)', 'rankit-agent-ready'); ?></span>
        </div>

        <?php if (!empty($caches)): ?>
            <div class="rankagre-wizard-diag-item">
                <span class="rankagre-wizard-diag-icon ok">i</span>
                <span class="rankagre-wizard-diag-label"><?php esc_html_e('Cache plugin detected', 'rankit-agent-ready'); ?></span>
                <span class="rankagre-wizard-diag-value"><?php echo esc_html(implode(', ', $caches)); ?></span>
            </div>
        <?php endif; ?>

        <?php if ($is_cloudflare): ?>
            <div class="rankagre-wizard-diag-item">
                <span class="rankagre-wizard-diag-icon ok">i</span>
                <span class="rankagre-wizard-diag-label">Cloudflare</span>
                <span class="rankagre-wizard-diag-value"><?php esc_html_e('detected', 'rankit-agent-ready'); ?></span>
            </div>
        <?php endif; ?>
    </div>

    <p class="lead" style="font-size:12px;color:#787c82;margin-top:12px">
        <?php esc_html_e('Legend:', 'rankit-agent-ready'); ?>
        <span style="display:inline-flex;align-items:center;gap:4px;margin:0 8px"><span class="rankagre-wizard-diag-icon ok" style="width:14px;height:14px;font-size:9px">✓</span> <?php esc_html_e('OK', 'rankit-agent-ready'); ?></span>
        <span style="display:inline-flex;align-items:center;gap:4px;margin:0 8px"><span class="rankagre-wizard-diag-icon warn" style="width:14px;height:14px;font-size:9px">!</span> <?php esc_html_e('Warning', 'rankit-agent-ready'); ?></span>
        <span style="display:inline-flex;align-items:center;gap:4px;margin:0 8px"><span class="rankagre-wizard-diag-icon error" style="width:14px;height:14px;font-size:9px">✗</span> <?php esc_html_e('Blocking', 'rankit-agent-ready'); ?></span>
    </p>

    <div class="rankagre-wizard-actions">
        <a href="<?php echo esc_url($back_url); ?>" class="rankagre-wizard-btn-secondary">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;flex-shrink:0"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
            <?php esc_html_e('Back', 'rankit-agent-ready'); ?>
        </a>
        <a href="<?php echo esc_url($next_url); ?>" class="rankagre-wizard-btn-primary">
            <?php esc_html_e('Next', 'rankit-agent-ready'); ?>
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;flex-shrink:0"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
        </a>
        <form method="post" action="" style="margin:0;display:inline">
            <?php wp_nonce_field('rankagre_wizard_step'); ?>
            <input type="hidden" name="rankagre_wizard_action" value="skip">
            <button type="submit" class="rankagre-wizard-btn-skip"><?php esc_html_e('Skip this wizard', 'rankit-agent-ready'); ?></button>
        </form>
    </div>
    <?php
}

/**
 * Étape 3 : Préférences (5 questions).
 */
function render_wizard_step_3(): void
{
    $back_url = rankagre_wizard_step_url('2');
    ?>
    <h1><?php esc_html_e('5 questions to tailor your setup.', 'rankit-agent-ready'); ?></h1>
    <p class="lead">
        <?php esc_html_e('All other options will keep their recommended default values. You can change them later on the settings page.', 'rankit-agent-ready'); ?>
    </p>

    <form method="post" action="" style="margin-top:20px">
        <?php wp_nonce_field('rankagre_wizard_step'); ?>
        <input type="hidden" name="rankagre_wizard_action" value="save_preferences">

        <div class="rankagre-wizard-pref-block">
            <h3 class="rankagre-wizard-pref-title"><?php esc_html_e('1. Detect AI bots and serve them Markdown?', 'rankit-agent-ready'); ?></h3>
            <p class="rankagre-wizard-pref-desc"><?php
                echo esc_html(sprintf(
                    /* translators: %d: nombre d'autres bots IA reconnus */
                    __('The plugin automatically recognizes ClaudeBot, GPTBot, PerplexityBot and %d other AI User-Agents. When an identified bot visits your site, it receives Markdown instead of HTML.', 'rankit-agent-ready'),
                    max(0, count(ai_user_agents()) - 3)
                ));
            ?></p>
            <div class="rankagre-wizard-pref-options">
                <label>
                    <input type="checkbox" name="detect_ua" value="1" checked>
                    <span><?php esc_html_e('Yes, detect AI bots and serve them Markdown', 'rankit-agent-ready'); ?> <span class="rankagre-wizard-pref-recommended"><?php esc_html_e('(recommended)', 'rankit-agent-ready'); ?></span></span>
                </label>
            </div>
        </div>

        <div class="rankagre-wizard-pref-block">
            <h3 class="rankagre-wizard-pref-title"><?php esc_html_e('2. Content-Signal preference', 'rankit-agent-ready'); ?></h3>
            <p class="rankagre-wizard-pref-desc"><?php esc_html_e('Statement of intent published in robots.txt as a Content-Signal directive. Tells AI bots which uses you allow for your content (purely declarative, experimental).', 'rankit-agent-ready'); ?></p>
            <div class="rankagre-wizard-pref-options">
                <label>
                    <input type="radio" name="cs_mode" value="maximum">
                    <span><strong><?php esc_html_e('Maximum visibility', 'rankit-agent-ready'); ?></strong> — <?php esc_html_e('I allow all uses (search, ai-train, ai-input)', 'rankit-agent-ready'); ?></span>
                </label>
                <label>
                    <input type="radio" name="cs_mode" value="citation_only" checked>
                    <span><strong><?php esc_html_e('Citation only', 'rankit-agent-ready'); ?></strong> <span class="rankagre-wizard-pref-recommended"><?php esc_html_e('(recommended)', 'rankit-agent-ready'); ?></span> — <?php esc_html_e('I allow SEO and citation, I refuse training', 'rankit-agent-ready'); ?></span>
                </label>
                <label>
                    <input type="radio" name="cs_mode" value="strict_no_ai">
                    <span><strong><?php esc_html_e('Strict, no AI', 'rankit-agent-ready'); ?></strong> — <?php esc_html_e('SEO only, I refuse all AI use', 'rankit-agent-ready'); ?></span>
                </label>
            </div>
        </div>

        <div class="rankagre-wizard-pref-block">
            <h3 class="rankagre-wizard-pref-title"><?php esc_html_e('3. Google indexing of .md files', 'rankit-agent-ready'); ?></h3>
            <p class="rankagre-wizard-pref-desc"><?php esc_html_e('The plugin can prevent Google from indexing .md files (X-Robots-Tag noindex). Recommended to avoid duplicate content between HTML and Markdown. AI bots ignore X-Robots-Tag by design, so they keep reading the .md files.', 'rankit-agent-ready'); ?></p>
            <div class="rankagre-wizard-pref-options">
                <label>
                    <input type="radio" name="index_md" value="0" checked>
                    <span><strong><?php esc_html_e('Block Google indexing of .md files', 'rankit-agent-ready'); ?></strong> <span class="rankagre-wizard-pref-recommended"><?php esc_html_e('(recommended)', 'rankit-agent-ready'); ?></span></span>
                </label>
                <label>
                    <input type="radio" name="index_md" value="1">
                    <span><?php esc_html_e('Allow Google to index .md files', 'rankit-agent-ready'); ?></span>
                </label>
            </div>
        </div>

        <div class="rankagre-wizard-pref-block">
            <h3 class="rankagre-wizard-pref-title"><?php esc_html_e('4. “Summarize with AI” widget below your posts', 'rankit-agent-ready'); ?></h3>
            <p class="rankagre-wizard-pref-desc"><?php esc_html_e('A small widget at the bottom of each post invites your readers to send a summary of the post to ChatGPT, Claude, Perplexity, Gemini or Mistral. Enabled by default on posts (post).', 'rankit-agent-ready'); ?></p>
            <div class="rankagre-wizard-pref-options">
                <label>
                    <input type="checkbox" name="summarize_google_source" value="1" checked>
                    <span><strong><?php esc_html_e('Add an “Add this site to your Google preferred sources” button', 'rankit-agent-ready'); ?></strong> <span class="rankagre-wizard-pref-recommended"><?php esc_html_e('(recommended)', 'rankit-agent-ready'); ?></span><br><span style="font-size:12px;color:#646970"><?php esc_html_e('Lets your readers add your site as a preferred source for their Google AI Mode and Discover searches.', 'rankit-agent-ready'); ?></span></span>
                </label>
                <label>
                    <input type="checkbox" name="summarize_show_branding" value="1">
                    <span><?php esc_html_e('Show the "Powered by Rankit Agent Ready" credit under the sharing widget', 'rankit-agent-ready'); ?><br><span style="font-size:12px;color:#646970"><?php esc_html_e('Optional. Helps spread the word about this free plugin; nothing is shown if the box stays unchecked.', 'rankit-agent-ready'); ?></span></span>
                </label>
            </div>
        </div>

        <div class="rankagre-wizard-pref-block">
            <h3 class="rankagre-wizard-pref-title"><?php esc_html_e('5. Publish a knowledge base at /okf/?', 'rankit-agent-ready'); ?></h3>
            <p class="rankagre-wizard-pref-desc"><?php esc_html_e('The plugin can expose your published content in Open Knowledge Format (Google\'s OKF) at your site\'s /okf/ address, generated on the fly and always up to date. Useful for feeding AI agents or delivering a knowledge base. You can also download this bundle privately at any time without publishing it.', 'rankit-agent-ready'); ?></p>
            <div class="rankagre-wizard-pref-options">
                <label>
                    <input type="checkbox" name="okf_publish" value="1">
                    <span><?php esc_html_e('Publish the OKF bundle at /okf/ (public)', 'rankit-agent-ready'); ?><br><span style="font-size:12px;color:#8a1f11"><?php esc_html_e('Warning: this publicly exposes your published content (already visible on the site, but gathered together and easy to retrieve). Disabled by default — you can enable it later from the OKF Export page.', 'rankit-agent-ready'); ?></span></span>
                </label>
            </div>
        </div>

        <div class="rankagre-wizard-pref-block">
            <h3 class="rankagre-wizard-pref-title"><?php esc_html_e('6. Open a search to AI agents?', 'rankit-agent-ready'); ?></h3>
            <p class="rankagre-wizard-pref-desc"><?php esc_html_e('An AI agent asks a question at /.well-known/search and gets the most relevant passages of your site in Markdown, instead of crawling your pages one by one. Everything runs on your site, with no external service. You can change this at any time in the AI Discovery tab.', 'rankit-agent-ready'); ?></p>
            <div class="rankagre-wizard-pref-options">
                <label>
                    <input type="checkbox" name="agent_search_enabled" value="1" <?php checked(!empty(\RankitAgentReady\get_plugin_settings()['agent_search_enabled'])); ?>>
                    <span><?php esc_html_e('Enable search for AI agents', 'rankit-agent-ready'); ?></span>
                </label>
            </div>
        </div>

        <div class="rankagre-wizard-actions">
            <a href="<?php echo esc_url($back_url); ?>" class="rankagre-wizard-btn-secondary">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;flex-shrink:0"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
                <?php esc_html_e('Back', 'rankit-agent-ready'); ?>
            </a>
            <button type="submit" class="rankagre-wizard-btn-primary">
                <?php esc_html_e('Continue', 'rankit-agent-ready'); ?>
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;flex-shrink:0"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
            </button>
            <button type="button" class="rankagre-wizard-btn-skip" data-rankagre-confirm="<?php echo esc_attr(__('Skip this wizard without saving your preferences?', 'rankit-agent-ready')); ?>" data-rankagre-submit="rankagre-wizard-skip-form"><?php esc_html_e('Skip this wizard', 'rankit-agent-ready'); ?></button>
        </div>
    </form>

    <form method="post" action="" id="rankagre-wizard-skip-form" style="display:none">
        <?php wp_nonce_field('rankagre_wizard_step'); ?>
        <input type="hidden" name="rankagre_wizard_action" value="skip">
    </form>
    <?php
}

/**
 * Étape 4 : Confirmation et lancement du setup.
 */
function render_wizard_step_4(): void
{
    $back_url = rankagre_wizard_step_url('3');
    ?>
    <h1><?php esc_html_e('All set. Let\'s run the setup.', 'rankit-agent-ready'); ?></h1>
    <p class="lead">
        <?php esc_html_e('Click the button below to apply the configuration. Here is what will happen:', 'rankit-agent-ready'); ?>
    </p>

    <ul class="rankagre-wizard-summary-list">
        <li>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <span><?php esc_html_e('Enable all recommended options (.md URLs, Vary, static generation, Markdown feed, llms.txt)', 'rankit-agent-ready'); ?></span>
        </li>
        <li>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <span><?php esc_html_e('Inject the .htaccess rules (reversible, between # BEGIN/END markers)', 'rankit-agent-ready'); ?></span>
        </li>
        <li>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <span><?php esc_html_e('Enrich robots.txt with Content-Signal according to your preferences', 'rankit-agent-ready'); ?></span>
        </li>
        <li>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <span><?php esc_html_e('Generate the index.md file in wp-content/uploads/rankit-agent-ready/ (publicly accessible via /index.md)', 'rankit-agent-ready'); ?></span>
        </li>
        <li>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <span><?php esc_html_e('Regenerate WordPress rewrite rules (to enable /feed/markdown/ and /llms.txt)', 'rankit-agent-ready'); ?></span>
        </li>
    </ul>

    <p class="lead" style="font-size:12px;color:#787c82;margin-top:14px">
        <?php esc_html_e('This usually takes less than 5 seconds. No permanent changes: everything can be reverted with the “Reset” button on the dashboard.', 'rankit-agent-ready'); ?>
    </p>

    <form method="post" action="" style="margin-top:0">
        <?php wp_nonce_field('rankagre_wizard_step'); ?>
        <input type="hidden" name="rankagre_wizard_action" value="run_setup">

        <div class="rankagre-wizard-actions">
            <a href="<?php echo esc_url($back_url); ?>" class="rankagre-wizard-btn-secondary">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;flex-shrink:0"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
                <?php esc_html_e('Back', 'rankit-agent-ready'); ?>
            </a>
            <button type="submit" class="rankagre-wizard-btn-primary" style="background:#16a34a;border-color:#15803d">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;flex-shrink:0"><path d="M20 6 9 17l-5-5"/></svg>
                <?php esc_html_e('Start setup', 'rankit-agent-ready'); ?>
            </button>
        </div>
    </form>
    <?php
}

/**
 * Étape finale : confirmation du setup réussi.
 */
function render_wizard_step_done(): void
{
    $results = get_option('rankagre_wizard_setup_results', []);
    $settings_url = admin_url('admin.php?page=rankit-agent-ready');
    $batch_url = admin_url('admin.php?page=rankit-agent-ready&tab=cache');
    ?>
    <div class="rankagre-wizard-success">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
        <strong><?php esc_html_e('Setup complete. Your site is ready to serve Markdown to AI.', 'rankit-agent-ready'); ?></strong>
    </div>

    <h1><?php esc_html_e('What\'s next?', 'rankit-agent-ready'); ?></h1>
    <p class="lead">
        <?php esc_html_e('A few recommended steps to get the most out of the plugin:', 'rankit-agent-ready'); ?>
    </p>

    <ul class="rankagre-wizard-summary-list">
        <li>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <span><strong><?php esc_html_e('Generate .md files for all your posts', 'rankit-agent-ready'); ?></strong> <?php esc_html_e(': in Cache & Static, click “Regenerate .md files (in batches of 10)”', 'rankit-agent-ready'); ?></span>
        </li>
        <li>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <span><strong><?php esc_html_e('Test your configuration', 'rankit-agent-ready'); ?></strong> <?php esc_html_e(': in Tests & Tools, run the official scan on isitagentready.com to validate the 12 criteria', 'rankit-agent-ready'); ?></span>
        </li>
        <li>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <span><strong><?php esc_html_e('Check that it works', 'rankit-agent-ready'); ?></strong> <?php esc_html_e(': in Tests & Tools, the 7 test cards give you ready-to-paste commands', 'rankit-agent-ready'); ?></span>
        </li>
        <li>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <span><strong><?php esc_html_e('Track your AI activity', 'rankit-agent-ready'); ?></strong> <?php
            /* v0.9.910 : nouvelle mention du widget dashboard pour découvrir
               la nouvelle feature dès la fin du wizard. */
            esc_html_e(': a widget on your WordPress dashboard summarizes AI hits over the last 7 days, your top crawlers and your most viewed posts', 'rankit-agent-ready'); ?></span>
        </li>
        <li>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <span><strong><?php esc_html_e('Compare with the community', 'rankit-agent-ready'); ?></strong> <?php
            esc_html_e(': enable anonymous sharing in the settings to contribute to the public observatory ', 'rankit-agent-ready'); ?><a href="https://wp-agent-ready.com/dashboard.html" target="_blank" rel="noopener">wp-agent-ready.com/dashboard.html</a></span>
        </li>
    </ul>

    <div class="rankagre-wizard-actions">
        <a href="<?php echo esc_url($batch_url); ?>" class="rankagre-wizard-btn-primary">
            <?php esc_html_e('Generate .md files for my posts', 'rankit-agent-ready'); ?>
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;flex-shrink:0"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
        </a>
        <a href="<?php echo esc_url($settings_url); ?>" class="rankagre-wizard-btn-secondary">
            <?php esc_html_e('Go to the dashboard', 'rankit-agent-ready'); ?>
        </a>
    </div>

    <div style="margin-top:30px;padding:18px 22px;background:linear-gradient(135deg,#fef3c7 0%,#fde68a 100%);border:1px solid #fcd34d;border-radius:10px">
        <h3 style="margin:0 0 8px;font-size:14px;color:#78350f">
            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;vertical-align:-3px;margin-right:4px"><path d="M12 2v4"/><path d="M12 18v4"/><path d="m4.93 4.93 2.83 2.83"/><path d="m16.24 16.24 2.83 2.83"/><path d="M2 12h4"/><path d="M18 12h4"/><path d="m4.93 19.07 2.83-2.83"/><path d="m16.24 7.76 2.83-2.83"/></svg>
            <?php esc_html_e('Support the plugin', 'rankit-agent-ready'); ?>
        </h3>
        <p style="margin:0 0 10px;font-size:13px;color:#92400e;line-height:1.5">
            <?php esc_html_e('Rankit Agent Ready is a 100% free and open-source project, maintained by Frédéric Jézégou (Rankit.fr). If the plugin is useful to you, you can support it in several ways:', 'rankit-agent-ready'); ?>
        </p>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px">
            <a href="<?php echo esc_url(get_donate_url()); ?>" target="_blank" rel="noopener" style="display:inline-flex;align-items:center;gap:6px;padding:7px 14px;background:#fff;color:#92400e;border:1px solid #fcd34d;border-radius:5px;font-size:12px;font-weight:600;text-decoration:none">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px"><path d="M17 8h1a4 4 0 1 1 0 8h-1"/><path d="M3 8h14v9a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4Z"/><line x1="6" y1="2" x2="6" y2="4"/><line x1="10" y1="2" x2="10" y2="4"/><line x1="14" y1="2" x2="14" y2="4"/></svg>
                <?php esc_html_e('Buy me a coffee', 'rankit-agent-ready'); ?>
            </a>
            <a href="https://wordpress.org/support/plugin/rankit-agent-ready/reviews/#new-post" target="_blank" rel="noopener" style="display:inline-flex;align-items:center;gap:6px;padding:7px 14px;background:#fff;color:#92400e;border:1px solid #fcd34d;border-radius:5px;font-size:12px;font-weight:600;text-decoration:none">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
                <?php esc_html_e('Leave a 5-star review', 'rankit-agent-ready'); ?>
            </a>
        </div>
    </div>
    <?php
}

/**
 * URL de la page de soutien (page neutre qui présente les options de don sans
 * être un lien commercial direct).
 *
 * v0.9.910 : aligné sur l'URL canonique /donate utilisée partout dans le
 * plugin (cohérent avec class-funding-notice.php v0.9.909). Filtrable pour
 * permettre à l'utilisateur de personnaliser ou de désactiver.
 *
 * @return string
 */
function get_donate_url(): string
{
    return apply_filters(
        'rankagre_donate_url',
        'https://wp-agent-ready.com/donate'
    );
}
