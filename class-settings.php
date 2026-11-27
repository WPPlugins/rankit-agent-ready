<?php
/**
 * Page de réglages WordPress pour Rankit Agent Ready.
 * Réglages → Rankit Agent Ready
 *
 * Toutes les options sont stockées dans une seule entrée wp_options
 * (rankagre_settings) sous forme de tableau associatif.
 *
 * Les filtres PHP (rankagre_*) gardent la priorité absolue
 * sur les valeurs de l'admin : un développeur peut toujours forcer une
 * configuration depuis le code via wp-config.php ou un mu-plugin.
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('ABSPATH')) exit;

const RANKAGRE_OPTION_KEY = 'rankagre_settings';

/**
 * Valeurs par défaut, source de vérité pour la migration et le reset.
 */
function default_settings(): array
{
    return [
        // Détection
        'detect_by_user_agent' => 1,
        'strict_accept' => 1,

        // Types de posts
        'post_types' => ['post', 'page'],

        // URLs
        'md_url_enabled' => 1,
        'cache_md_urls' => 0,
        'emit_vary' => 1,
        'index_md_files' => 0,

        // Génération statique
        'static_generation' => 1,

        // robots.txt
        'extend_robots_txt' => 1,
        'content_signal_search' => 'yes',     // legacy v0.5.x, conservé pour rétrocompatibilité
        'content_signal_ai_train' => 'no',    // legacy v0.5.x, conservé pour rétrocompatibilité
        // Politique Content-Signal granulaire (v0.6.0)
        // Modes : 'maximum' (tout autorisé), 'geo_selective' (5 majeurs autorisés, autres en search-only),
        //         'citation_only' (search=yes, ai-train=no pour tous), 'custom' (table per_bot)
        'content_signal_mode' => 'citation_only',
        // Si mode = 'custom', tableau par bot : ['ClaudeBot' => ['search' => 'yes', 'ai_train' => 'no'], ...]
        'content_signal_per_bot' => [],

        // Signal ai-input (RAG, grounding, AI Overviews) : autorisation par défaut (v0.7.2)
        // 'yes' = autoriser l'utilisation du contenu en temps réel dans les réponses IA (recommandé : apporte du trafic via citations)
        // 'no'  = refuser l'utilisation en temps réel (ex: sites de presse haut de gamme qui ne veulent pas être cannibalisés par AI Overviews)
        // Ce signal est INDÉPENDANT de ai-train. Cf. spec Cloudflare Content-Signal.
        'content_signal_ai_input' => 'yes',

        // v0.9.936 : toggle global d'émission de la directive Content-Signal.
        // 1 = émission active (comportement par défaut, préserve la rétrocompatibilité)
        // 0 = aucune directive ni commentaire Content-Signal dans le robots.txt
        // Permet aux éditeurs qui ne veulent PAS exprimer de préférence sur l'usage IA
        // de leur contenu (cas légitime : attendre la stabilisation IETF AIPREF avant
        // de déclarer quoi que ce soit) de désactiver complètement la directive sans
        // pour autant désactiver le tracking ou les autres fonctions du plugin.
        'content_signal_enabled' => 1,

        // Feed Markdown et llms.txt (différenciateurs Rankit Agent Ready)
        'markdown_feed_enabled' => 1,
        'llms_txt_enabled' => 1,
        // v0.9.904 : nouveaux endpoints livrés en v0.9.900, désormais togglables via l'UI admin.
        // Standard de facto adopté par Anthropic, Cloudflare, Pinecone, etc.
        'llms_full_txt_enabled' => 1,  // /llms-full.txt : index complet concaténant tous les .md
        'sitemap_md_enabled' => 1,     // /sitemap-md.xml : sitemap XML listant toutes les URLs .md

        // === v0.9.99 : Archives Markdown pour les IA =====================
        // Génération dynamique de versions .md des pages d'archive WordPress
        // (catégorie, tag, auteur). Toutes désactivées par défaut (opt-in)
        // car ces routes ne sont pas dans le standard llmstxt.org de base et
        // la valeur ajoutée dépend du type de site (éditorial multi-auteurs vs
        // blog perso). L'utilisateur active explicitement ce dont il a besoin.
        // Format servi : conforme llmstxt.org (H1 + blockquote + liste de
        // liens vers les .md des articles).
        'md_archives_category_enabled' => 0,
        'md_archives_tag_enabled'      => 0,
        'md_archives_author_enabled'   => 0,

        // === v0.9.966 : Contrôle d'accès Markdown (exclusions) ====================
        // Permet aux éditeurs de retirer certains posts de l'exposition Markdown
        // pour les agents IA. Cas d'usage : contenu premium/payant, articles d'un
        // auteur freelance, taxonomies réservées aux membres, etc.
        //
        // Critères stockés ici (tous des arrays d'ID/slugs, vides par défaut) :
        //   - excluded_categories : term IDs de catégories à exclure
        //   - excluded_tags       : term IDs de tags à exclure
        //   - excluded_authors    : user IDs d'auteurs à exclure
        //   - excluded_roles      : rôles WordPress (slug) dont les auteurs sont exclus
        //   - excluded_post_types : slugs de CPT à exclure (en plus de 'post' et 'page'
        //                           qui restent toujours actifs)
        //
        // Comportement quand un post est exclu (excluded_behavior) :
        //   - '404' (défaut) : status 404 Not Found, sobre, ne révèle pas l'existence
        //   - '410'          : 410 Gone, signale clairement l'exclusion
        //   - 'redirect'     : 301 redirect vers l'URL HTML canonique
        //   - 'md_short'     : Markdown court (frontmatter + titre + URL, pas de body)
        //
        // Tout est vide par défaut : comportement actuel préservé (zéro exclusion)
        // pour les installations existantes — opt-in strict.
        'excluded_categories' => [],
        'excluded_tags'       => [],
        'excluded_authors'    => [],
        'excluded_roles'      => [],
        'excluded_post_types' => [],
        'excluded_behavior'   => '404',

        // User-Agents IA personnalisés (vide = défauts du plugin)
        'custom_user_agents' => '',

        // Bots à bloquer via Disallow dans le robots.txt (v0.6.12)
        // Liste séparée par retours à la ligne. Googlebot et Bingbot sont protégés
        // en dur dans le sanitizer (jamais bloquables, même si tapés ici).
        'blocked_bots' => '',

        // Politique d'accès aux crawlers IA (v0.7.0, livraison 3/3)
        // Modes : 'maximum' (rien bloqué), 'search_only' (training bloqués, sauf CCBot),
        //         'strict' (tous bots IA bloqués sauf moteurs de recherche), 'custom' (textarea libre).
        // Défaut : 'maximum' pour les nouveaux installs (zéro blocage automatique, principe de
        // moindre surprise). Les installations existantes en v0.6.12 sont migrées vers 'custom'
        // si elles ont du contenu dans blocked_bots (préserve leur configuration).
        'access_policy_mode' => 'maximum',

        // === v0.9.0 : séparation Content-Signal vs Politique d'accès ===
        // Liste plate des bots bloqués (Disallow), totalement indépendante du mode Content-Signal.
        // Chaque entrée doit être un nom de user-agent reconnu par ai_user_agents_categorized().
        // Googlebot/Bingbot sont protégés en dur (jamais ajoutés à cette liste, même si forcés).
        // Cette clé remplace progressivement 'access_policy_mode' + 'blocked_bots' qui étaient liés.
        'bot_block_list' => [],

        // Conversion
        'header_style' => 'atx',
        'hard_break' => 1,
        'strip_tags' => 1,
        'remove_nodes' => 'script style',
        'cache_duration_minutes' => 60,

        // v0.9.148 : Caches secondaires (optionnel, mappés sur les filtres dév)
        //  - feed_cache_minutes        → rankagre_feed_cache_duration
        //  - feed_static_ttl_minutes   → rankagre_feed_static_ttl
        //  - llms_txt_cache_minutes    → rankagre_llms_txt_cache_duration
        //  - md_archives_cache_minutes → rankagre_md_archives_cache_duration
        // Tous à 60 min par défaut, modifiables par l'admin dans l'onglet
        // Cache & Statique → section repliable "Caches secondaires".
        // Les filtres dév gardent priorité (un add_filter override le réglage admin).
        'feed_cache_minutes' => 60,
        'feed_static_ttl_minutes' => 60,
        'llms_txt_cache_minutes' => 60,
        'md_archives_cache_minutes' => 60,

        // Crédits (opt-in, décochés par défaut, conformes WordPress.org guidelines)
        // Voir https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/
        'credit_html_comment' => 0,
        'credit_md_footer' => 0,

        // Analytics IA (logging des hits).
        // Activé par défaut : journal LOCAL uniquement (rien n'est envoyé hors
        // du site). v1.0.0-rc37 : le partage observatoire, lui, est opt-in.
        'analytics_enabled' => 1,
        'analytics_retention_days' => 30,
        'analytics_sampling_rate' => 100, // Pourcentage entier 0-100 (100 = tous les hits, défaut)
        'trust_proxy_ip' => 0,

        /* v1.0.0-rc33 : publication OKF dynamique à /okf/. OPT-IN STRICT
           (défaut 0) : rien n'est exposé publiquement tant que l'admin ne
           l'active pas en connaissance de cause. Le cache disque est actif
           par défaut quand la publication l'est (perf), désactivable via
           okf_cache_disabled. */
        'okf_publish' => 0,
        // Statistiques des bots IA dans /okf/ : opt-in séparé (données d'audience).
        'okf_publish_metrics' => 0,
        // 1.1.0 : recherche pour les agents (/.well-known/search). Opt-in.
        'agent_search_enabled' => 0,

        /* v0.9.911 : tracking des crawlers SEO (BLEXBot, AhrefsBot, SemrushBot,
           MJ12bot, DotBot, etc.) en plus des bots IA. Opt-in pour préserver
           les performances des sites qui n'en ont pas besoin. Quand activé,
           écrit dans rankagre_seo_route_stats (stockage strictement séparé des
           stats IA). L'observatoire communautaire ne reçoit JAMAIS les hits
           SEO — il continue de partager uniquement les stats IA. */
        'track_seo_bots' => 0,

        /* v0.9.912 : tracking des scrapers commerciaux et bots gourmands
           (PetalBot Huawei, Sogou, Linguee, ZoominfoBot, ZyteBot, SeznamBot,
           360Spider, YisouSpider, Crawlspider…). Bots qui consomment des
           ressources sans apporter de valeur (pas de visibilité SEO ni IA,
           juste de l'extraction pour bases de données commerciales tierces).
           Stockage : rankagre_other_route_stats[scraper] (séparé des SEO et IA). */
        'track_scraper_bots' => 0,

        /* v0.9.912 : tracking des search engines majeurs whitelistés
           (Googlebot, Bingbot, Yandex, Baidu, Applebot, BraveSearch, Mojeek,
           DuckDuckBot, Slurp, etc.). Ces bots ne peuvent PAS être bloqués via
           l'interface (whitelist permanente côté blocage), mais on peut quand
           même les tracker pour visualiser leur activité de crawl. Très utile
           pour comprendre la fréquence de re-indexation par les moteurs.
           Volume potentiel ÉLEVÉ : Googlebot peut représenter 30-50% des
           hits totaux d'un site moyen. Stockage : rankagre_other_route_stats[search]. */
        'track_search_bots' => 0,

        // Mode Reader (v0.6.7) : lecture épurée Markdown pour humains, opt-in
        'reader_mode_enabled' => 0,

        // v0.9.94 : opt-in pour supprimer toutes les données du plugin à la
        // désinstallation (uninstall.php). Désactivé par défaut (comportement
        // WP standard : la désinstallation préserve les données pour permettre
        // une réinstallation sans perte). À activer pour conformité RGPD ou
        // lors d'une désinstallation définitive.
        'delete_data_on_uninstall' => 0,

        // === v0.9.98 : Filtrage HTTP des robots ===========================
        // Master switch global : si 0, le bloc .htaccess de filtrage n'est PAS
        // injecté quel que soit le contenu des autres listes ci-dessous. Permet
        // à l'admin de désactiver toute la feature en un clic sans perdre sa
        // configuration.
        'bot_filter_enabled' => 0,

        // Liste des UAs IA à bloquer (issus de ai_user_agents_categorized()).
        // Format : array de strings (les patterns UA exacts). Vide par défaut
        // car bloquer un crawler IA est une décision business à risque
        // (perte de visibilité dans Claude/ChatGPT/Perplexity/etc.).
        'bot_filter_ai_blocked' => [],

        // Liste des UAs SEO à bloquer (issus de bot_filter_seo_list()).
        // Format identique. Vide par défaut.
        'bot_filter_seo_blocked' => [],

        // Liste des UAs commerciaux/scrapers à bloquer (issus de
        // bot_filter_commercial_list()). Format identique. Vide par défaut.
        'bot_filter_commercial_blocked' => [],

        // Patterns custom ajoutés par l'admin (un par ligne dans la textarea).
        // Stocké comme string multiligne pour cohérence avec custom_user_agents
        // et blocked_bots. Sanitizé strictement : whitelist charset, cap 50
        // lignes, cap 100 chars/ligne, rejet silencieux des patterns matchant
        // la whitelist permanente (Googlebot, Brave, etc.).
        'bot_filter_custom_patterns' => '',

        // v0.9.142 : partage anonyme de statistiques avec l'observatoire
        // wp-agent-ready.com. v1.0.0-rc37 : opt-in explicite (désactivé par
        // défaut, exigence WordPress.org). Aucun envoi tant que
        // l'administrateur n'a pas coché la case.
        'community_stats_enabled' => 0,

        // v0.9.142 : indicateur facultatif du type de site, pour agrégation
        // par catégorie côté observatoire. Liste fermée (choix dans le select
        // admin). Vide par défaut.
        // Valeurs autorisées : 'restaurant', 'blog', 'ecommerce', 'corporate',
        // 'media', 'portfolio', 'association', 'gov', 'edu', 'other'.
        'community_category_hint' => '',
    ];
}

/**
 * Récupère les réglages courants (avec fallback sur les défauts).
 */
function get_plugin_settings(): array
{
    $stored = get_option(RANKAGRE_OPTION_KEY, []);
    if (!is_array($stored)) $stored = [];
    return array_merge(default_settings(), $stored);
}

/* v1.0.0-rc37 : migration rc34 (activation forcée de l'observatoire sur les
   sites existants) retirée : le partage est opt-in. */

/**
 * Helper : récupère un réglage avec fallback.
 */
function get_plugin_setting(string $key, $default = null)
{
    $settings = get_plugin_settings();
    return $settings[$key] ?? $default;
}

/**
 * ============================================================================
 *  BRANCHEMENT DES RÉGLAGES SUR LES FILTRES DU PLUGIN
 *  Les filtres PHP gardent priorité 10. L'admin agit en priorité 5
 *  (donc un add_filter en priorité 10+ depuis un mu-plugin écrase l'admin).
 * ============================================================================
 */

add_filter('rankagre_detect_by_user_agent', function ($default) {
    return (bool) get_plugin_setting('detect_by_user_agent', $default ? 1 : 0);
}, 5);

add_filter('rankagre_strict_accept', function ($default) {
    return (bool) get_plugin_setting('strict_accept', $default ? 1 : 0);
}, 5);

add_filter('rankagre_post_types', function ($default) {
    $types = get_plugin_setting('post_types', $default);
    if (!is_array($types) || empty($types)) return $default;
    return array_values($types);
}, 5);

add_filter('rankagre_md_url_enabled', function ($default) {
    return (bool) get_plugin_setting('md_url_enabled', $default ? 1 : 0);
}, 5);

add_filter('rankagre_cache_md_urls', function ($default) {
    return (bool) get_plugin_setting('cache_md_urls', $default ? 1 : 0);
}, 5);

add_filter('rankagre_emit_vary', function ($default) {
    return (bool) get_plugin_setting('emit_vary', $default ? 1 : 0);
}, 5);

add_filter('rankagre_index_md_files', function ($default) {
    // Par défaut : 0 (bloquer l'indexation Google = X-Robots-Tag noindex émis)
    return (bool) get_plugin_setting('index_md_files', $default ? 1 : 0);
}, 5);

add_filter('rankagre_static_generation', function ($default) {
    return (bool) get_plugin_setting('static_generation', $default ? 1 : 0);
}, 5);

add_filter('rankagre_extend_robots_txt', function ($default) {
    return (bool) get_plugin_setting('extend_robots_txt', $default ? 1 : 0);
}, 5);

add_filter('rankagre_markdown_feed_enabled', function ($default) {
    return (bool) get_plugin_setting('markdown_feed_enabled', $default ? 1 : 0);
}, 5);

add_filter('rankagre_llms_txt_enabled', function ($default) {
    return (bool) get_plugin_setting('llms_txt_enabled', $default ? 1 : 0);
}, 5);

/**
 * Liste canonique des 5 bots du préset "GEO sélectif".
 * Les User-Agents commerciaux majeurs des LLM grand public, pour lesquels
 * autoriser l'entraînement maximise la visibilité sans diluer significativement.
 */
function geo_selective_bots(): array
{
    return apply_filters('rankagre_geo_selective_bots', [
        'ClaudeBot',       // Anthropic / Claude
        'GPTBot',          // OpenAI / ChatGPT
        'PerplexityBot',   // Perplexity
        'Google-Extended', // Google / Gemini
        'MistralAI-User',  // Mistral / Le Chat
    ]);
}

/**
 * Résout la politique Content-Signal pour un bot donné, selon le mode actif.
 *
 * Renvoie un tableau ['search' => 'yes'|'no', 'ai_train' => 'yes'|'no'].
 *
 * Modes :
 *  - maximum       : tout le monde a search=yes, ai-train=yes
 *  - geo_selective : les 5 du préset ont search=yes, ai-train=yes ; les autres search=yes, ai-train=no
 *  - citation_only : tout le monde a search=yes, ai-train=no
 *  - custom        : lit content_signal_per_bot[bot], fallback sur citation_only
 */
function resolve_content_signal_for_bot(string $bot): array
{
    $mode = get_plugin_setting('content_signal_mode', 'citation_only');

    switch ($mode) {
        case 'maximum':
            return ['search' => 'yes', 'ai_train' => 'yes'];

        case 'geo_selective':
            $favored = geo_selective_bots();
            if (in_array($bot, $favored, true)) {
                return ['search' => 'yes', 'ai_train' => 'yes'];
            }
            return ['search' => 'yes', 'ai_train' => 'no'];

        case 'custom':
            $per_bot = get_plugin_setting('content_signal_per_bot', []);
            if (is_array($per_bot) && isset($per_bot[$bot]) && is_array($per_bot[$bot])) {
                $entry = $per_bot[$bot];
                return [
                    'search'   => isset($entry['search']) && $entry['search'] === 'no' ? 'no' : 'yes',
                    'ai_train' => isset($entry['ai_train']) && $entry['ai_train'] === 'yes' ? 'yes' : 'no',
                ];
            }
            // Bot non configuré explicitement en mode custom : repli citation_only
            return ['search' => 'yes', 'ai_train' => 'no'];

        case 'citation_only':
        default:
            return ['search' => 'yes', 'ai_train' => 'no'];
    }
}

add_filter('rankagre_content_signal_policy', function ($default) {
    // Politique "globale" exposée via ce filtre (legacy) : on la calcule pour le wildcard *.
    // En mode custom et geo_selective, le User-agent: * a une politique séparée.
    $mode = get_plugin_setting('content_signal_mode', 'citation_only');

    // Migration silencieuse v0.5.x → v0.6.0 : si le mode n'est pas explicitement défini
    // mais que les anciennes options simples le sont, on déduit le mode.
    $stored = get_option(RANKAGRE_OPTION_KEY, []);
    if (is_array($stored) && !isset($stored['content_signal_mode'])) {
        $legacy_search = $stored['content_signal_search'] ?? 'yes';
        $legacy_train  = $stored['content_signal_ai_train'] ?? 'no';
        if ($legacy_search === 'yes' && $legacy_train === 'yes') $mode = 'maximum';
        elseif ($legacy_search === 'no')                          $mode = 'citation_only';
        else                                                       $mode = 'citation_only';
    }

    if ($mode === 'maximum') {
        return 'search=yes, ai-train=yes';
    }
    // Tous les autres modes laissent le wildcard sur citation_only par défaut
    return 'search=yes, ai-train=no';
}, 5);

/**
 * Migration v0.5.x → v0.6.0 : matérialise content_signal_mode en BDD.
 *
 * Sans cette migration, l'option content_signal_mode reste absente de la BDD tant que
 * l'utilisateur n'a pas re-cliqué « Enregistrer » dans Configuration. Le filtre
 * de runtime (content_signal_policy) sait s'en accommoder, mais l'export JSON et
 * l'inspection en BDD direct (phpMyAdmin) montreraient un état incohérent.
 *
 * Stratégie : exécutée une seule fois, marquée par l'option `rankagre_v060_migration_done`.
 * Lit les anciennes clés content_signal_search / content_signal_ai_train, en déduit
 * le mode équivalent, l'écrit en BDD. Ne supprime pas les anciennes clés (rétrocompatibilité).
 */
/**
 * Message d'état à usage unique, propre à l'utilisateur : posé par une action
 * déjà vérifiée (nonce + capacité), lu une fois par l'écran suivant. Remplace
 * les drapeaux passés dans l'URL, qu'il aurait fallu lire sans nonce.
 */
function rankagre_flash_set(string $key): void
{
    set_transient('rankagre_flash_' . get_current_user_id() . '_' . $key, 1, 2 * MINUTE_IN_SECONDS);
}

function rankagre_flash_take(string $key): bool
{
    $name = 'rankagre_flash_' . get_current_user_id() . '_' . $key;
    if (!get_transient($name)) {
        return false;
    }
    delete_transient($name);
    return true;
}

add_action('admin_init', function () {
    if (get_option('rankagre_v060_migration_done', false)) return;

    $stored = get_option(RANKAGRE_OPTION_KEY, []);
    if (!is_array($stored)) $stored = [];

    // Si le mode est déjà défini explicitement, pas de migration nécessaire
    if (isset($stored['content_signal_mode']) && $stored['content_signal_mode'] !== '') {
        update_option('rankagre_v060_migration_done', true, false);
        return;
    }

    $legacy_search = $stored['content_signal_search'] ?? 'yes';
    $legacy_train  = $stored['content_signal_ai_train'] ?? 'no';
    $deduced_mode = ($legacy_search === 'yes' && $legacy_train === 'yes') ? 'maximum' : 'citation_only';

    $stored['content_signal_mode'] = $deduced_mode;
    if (!isset($stored['content_signal_per_bot']) || !is_array($stored['content_signal_per_bot'])) {
        $stored['content_signal_per_bot'] = [];
    }

    update_option(RANKAGRE_OPTION_KEY, $stored);
    update_option('rankagre_v060_migration_done', true, false);
}, 1);

add_filter('rankagre_ai_user_agents', function ($defaults) {
    $custom = get_plugin_setting('custom_user_agents', '');
    if (empty($custom)) return $defaults;

    $additions = array_filter(array_map('trim', explode("\n", $custom)));
    if (empty($additions)) return $defaults;

    return array_unique(array_merge($defaults, $additions));
}, 5);

add_filter('rankagre_converter_options', function ($defaults) {
    return [
        'header_style' => get_plugin_setting('header_style', 'atx'),
        'strip_tags'   => (bool) get_plugin_setting('strip_tags', 1),
        'remove_nodes' => get_plugin_setting('remove_nodes', 'script style'),
        'hard_break'   => (bool) get_plugin_setting('hard_break', 1),
    ];
}, 5);

add_filter('rankagre_conversion_cache_duration', function ($default) {
    $minutes = (int) get_plugin_setting('cache_duration_minutes', 60);
    if ($minutes < 1) $minutes = 60;
    return $minutes * MINUTE_IN_SECONDS;
}, 5);

/**
 * ============================================================================
 *  PAGE DE RÉGLAGES (Settings API standard)
 * ============================================================================
 */

/* v1.0.0-rc35 : compatibilité des anciennes adresses (favoris, liens dans des
   e-mails, journal) : options-general.php?page=rankit-agent-ready|rankagre-okf-export|
   rankagre-ai-usage → nouveau menu. */
/* Hook admin_menu (et non admin_init) : WordPress vérifie l'accès à la page
   demandée dans wp-admin/includes/menu.php, AVANT admin_init — un slug inconnu
   y meurt en 403 avant toute redirection. admin_menu, lui, s'exécute dans ce
   même fichier, avant la vérification et avant toute sortie. */
add_action('admin_menu', function () {
    global $pagenow, $plugin_page;
    if (empty($plugin_page) || !in_array($pagenow, ['admin.php', 'options-general.php'], true)) {
        return;
    }
    $rankagre_page = sanitize_key((string) $plugin_page);
    $rankagre_map = [
        'rankagre-okf-export' => 'admin.php?page=rankit-agent-ready-okf',      // rc35 → rc36
        'rankagre-ai-usage'   => 'admin.php?page=rankit-agent-ready#rankagre-aiu', // rc34 (page séparée)
    ];
    if ($pagenow === 'options-general.php') {
        $rankagre_map['rankit-agent-ready'] = 'admin.php?page=rankit-agent-ready';  // ≤ rc34
    }
    if (isset($rankagre_map[$rankagre_page])) {
        wp_safe_redirect(admin_url($rankagre_map[$rankagre_page]));
        exit;
    }
}, 999);

/* Vrai sur les écrans du plugin (réglages, assistant, export OKF). */
function rankagre_is_plugin_admin_screen(): bool
{
    if (!function_exists('get_current_screen')) return false;
    $screen = get_current_screen();
    if (!$screen) return false;
    /* rc41 : le préfixe des sous-pages (« xxx_page_ ») dépend du titre du menu,
       qui change avec le nom ou la langue. On se fie au seul slug. */
    $id = (string) $screen->id;
    return $id === 'toplevel_page_rankit-agent-ready'
        || (bool) preg_match('/_page_rankit-agent-ready(?:-[a-z0-9-]+)?$/', $id);
}

/* 1.0.0 : le plugin ne masque plus les notices des autres extensions sur ses
   propres écrans (avertissements de sécurité ou de compatibilité qui doivent
   rester visibles). rankagre_is_plugin_admin_screen() reste utilisée ailleurs. */

add_action('admin_menu', function () {
    /* v1.0.0-rc35 : menu de premier niveau « Rankit Agent Ready » avec sous-menus
       (Réglages, Assistant, Export OKF) au lieu de trois entrées dispersées
       sous Réglages (« Agent Ready · OKF », « Agent Ready · Usage IA ») que
       l'on prenait pour d'autres extensions. Icône SVG monochrome (le menu
       WordPress la colorise lui-même). URL : admin.php?page=rankit-agent-ready ;
       l'ancienne admin.php?page=rankit-agent-ready redirige. */
    /* Icône : le logo du plugin (globe + coche, assets/img/logo.png) vectorisé
       en monochrome ; WordPress le colorise selon le schéma admin de l'utilisateur. */
    $rankagre_menu_icon = 'data:image/svg+xml;base64,' . base64_encode(
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="#a7aaad" fill-rule="evenodd" d="M17.31 17.16 L17.21 17.16 L17.16 17.31Z M1.30 15.43 L1.15 15.53 L1.15 15.72 L1.30 15.67Z M6.73 11.20 L6.73 11.49 L6.88 11.54 L6.97 11.39 L6.83 11.20Z M3.17 8.89 L2.88 9.09 L2.79 9.33 L3.03 9.18 L3.03 9.04Z M18.51 8.51 L18.22 8.56 L18.12 8.75 L18.32 8.75 L18.51 8.61Z M19.62 7.98 L19.57 8.17 L19.71 8.22 L19.76 8.08Z M16.11 7.84 L16.01 7.84 L15.77 8.12 L15.82 8.22 L16.11 8.03Z M6.15 7.60 L6.01 7.64 L6.11 7.69Z M13.17 7.02 L13.22 7.12 L13.41 7.07 L13.41 6.97Z M12.60 6.39 L12.55 6.49 L12.74 6.63Z M18.37 5.67 L18.17 5.87 L18.32 5.82Z M0.87 4.76 L0.77 4.81 L0.77 4.95 L0.91 4.90Z M14.90 4.66 L14.81 4.62 L14.71 4.76Z M15.82 3.85 L15.77 3.94 L15.91 3.99Z M14.13 4.13 L13.89 3.85 L13.46 3.89 L13.37 3.99 L13.41 4.13Z M15.00 2.45 L14.95 2.60 L15.14 2.64 L15.19 2.50Z M9.09 2.36 L8.85 2.50 L8.89 2.69Z M2.74 2.16 L2.98 2.45 L3.12 2.40 L3.12 2.31Z M19.13 1.83 L18.70 1.83 L17.98 2.31 L17.74 2.16 L17.84 2.40 L17.45 2.88 L17.21 2.98 L16.39 3.99 L15.10 5.29 L14.90 5.38 L13.94 4.42 L13.37 4.42 L13.12 4.62 L12.98 4.62 L12.69 4.90 L12.69 5.87 L12.93 6.20 L13.12 6.30 L14.04 7.21 L14.04 7.40 L14.38 7.69 L14.71 7.74 L14.86 7.88 L15.10 7.88 L15.53 7.69 L16.25 6.97 L16.35 6.97 L16.39 6.78 L17.02 6.25 L17.16 6.01 L19.76 3.46 L19.76 2.60Z M18.22 1.59 L18.32 1.68 L18.56 1.63 L18.51 1.54Z M3.70 1.39 L3.65 1.59 L3.80 1.68 L3.80 1.44Z M8.99 0.00 L8.85 0.19 L7.93 0.19 L7.74 0.34 L7.36 0.34 L6.83 0.58 L6.44 0.62 L6.01 0.91 L5.53 1.01 L5.05 1.39 L4.57 1.59 L4.33 1.83 L4.13 1.88 L3.94 2.12 L3.75 2.12 L2.12 3.70 L1.68 4.47 L1.35 4.66 L1.35 4.95 L1.11 5.48 L0.77 5.87 L0.77 6.11 L0.58 6.39 L0.58 6.68 L0.29 7.16 L0.34 7.45 L0.14 7.79 L0.19 8.37 L0.00 8.51 L0.00 11.73 L0.19 11.88 L0.14 12.16 L0.34 12.50 L0.29 12.79 L0.43 13.03 L0.43 13.32 L0.62 13.56 L0.58 13.75 L0.77 13.94 L1.39 15.38 L1.78 15.72 L1.92 16.06 L2.12 16.20 L2.16 16.44 L2.69 16.92 L2.93 17.31 L3.17 17.40 L3.51 17.79 L3.75 17.84 L4.13 18.22 L4.33 18.27 L4.62 18.56 L5.10 18.75 L5.34 18.99 L5.62 18.99 L6.25 19.38 L6.39 19.33 L7.02 19.66 L7.36 19.62 L7.79 19.81 L8.08 19.76 L8.22 19.95 L11.73 19.95 L11.88 19.76 L12.16 19.81 L12.40 19.66 L13.12 19.52 L13.37 19.33 L13.65 19.33 L14.09 19.04 L14.42 18.94 L14.86 18.61 L15.24 18.51 L15.72 18.03 L16.78 17.26 L17.07 16.97 L17.07 16.83 L17.60 16.30 L17.84 16.44 L17.64 16.30 L18.12 15.48 L18.41 15.29 L18.41 15.05 L18.89 14.33 L18.89 14.09 L19.18 13.61 L19.18 13.32 L19.33 13.22 L19.33 12.98 L19.52 12.64 L19.47 12.40 L19.66 12.02 L19.62 11.39 L19.76 11.25 L19.81 9.76 L19.76 9.47 L19.52 9.09 L19.52 8.75 L19.52 8.89 L19.38 9.04 L19.13 8.85 L18.51 8.85 L18.37 9.04 L17.98 9.13 L17.50 9.42 L17.21 9.42 L17.02 9.62 L16.73 9.62 L16.01 9.95 L15.72 9.90 L15.38 10.10 L14.81 10.05 L14.47 10.24 L11.25 10.24 L11.01 10.05 L10.67 10.10 L10.48 9.95 L9.90 9.95 L9.71 9.81 L9.38 9.76 L9.23 9.57 L9.23 8.70 L9.42 8.37 L9.38 7.79 L9.57 7.55 L9.57 7.12 L9.76 6.83 L9.76 6.59 L9.90 6.44 L9.86 6.25 L10.00 6.06 L10.05 5.67 L10.19 5.38 L10.53 5.05 L10.48 4.86 L10.82 4.13 L11.11 3.85 L11.11 3.70 L11.68 2.98 L11.73 2.79 L12.64 1.83 L12.79 1.54 L12.79 0.82 L12.55 0.43 L12.40 0.43 L12.02 0.19 L11.11 0.19 L10.96 0.00Z M17.55 11.68 L17.55 11.92 L17.26 12.60 L17.26 12.84 L16.92 13.37 L16.63 14.09 L16.01 14.90 L16.01 15.05 L15.48 15.58 L15.29 15.62 L15.24 15.82 L14.90 16.15 L14.66 16.20 L14.33 16.59 L13.17 17.26 L12.60 17.40 L12.40 17.55 L11.97 17.55 L11.68 17.31 L11.20 16.49 L10.91 16.20 L10.87 15.96 L10.34 15.14 L10.34 14.86 L10.14 14.66 L10.00 14.33 L10.00 14.09 L9.86 13.89 L9.90 13.70 L9.57 12.98 L9.57 12.55 L9.38 12.36 L9.38 11.97 L9.47 11.88 L9.66 12.02 L10.29 12.02 L10.43 12.16 L11.15 12.16 L11.39 12.31 L14.33 12.31 L14.62 12.16 L15.29 12.16 L15.48 12.02 L16.06 12.02 L16.20 11.88 L16.63 11.88 L16.83 11.73 L17.21 11.68 L17.36 11.54Z M2.36 7.84 L2.55 7.79 L3.75 8.99 L3.89 8.99 L5.05 10.00 L5.29 10.05 L5.82 10.48 L6.59 10.77 L7.12 11.11 L7.12 11.39 L7.31 11.63 L7.31 12.55 L7.50 12.74 L7.50 13.37 L7.64 13.51 L7.64 13.75 L7.79 13.94 L7.79 14.38 L7.93 14.62 L7.93 14.86 L8.41 15.62 L8.41 15.91 L8.70 16.54 L8.99 16.83 L9.23 17.36 L9.47 17.64 L9.33 17.88 L8.51 17.88 L8.22 17.69 L7.84 17.69 L7.64 17.55 L7.36 17.55 L7.21 17.40 L6.97 17.40 L5.91 16.88 L5.58 16.59 L5.29 16.54 L4.57 15.82 L4.57 15.72 L4.04 15.24 L4.13 15.05 L3.94 15.14 L3.46 14.71 L2.55 13.03 L2.55 12.74 L2.40 12.60 L2.40 12.31 L2.26 12.12 L2.26 11.68 L2.07 11.44 L2.07 8.65 L2.26 8.41 L2.26 7.93Z M9.52 2.07 L9.62 2.16 L9.62 2.36 L9.33 2.64 L8.70 3.70 L8.41 4.47 L8.27 4.62 L8.27 4.90 L7.88 5.48 L7.93 5.67 L7.79 5.87 L7.79 6.11 L7.64 6.35 L7.64 6.73 L7.50 6.92 L7.50 7.36 L7.31 7.55 L7.26 8.65 L6.88 8.65 L6.54 8.32 L5.43 7.69 L5.10 7.31 L4.71 7.12 L4.18 6.59 L3.89 6.20 L3.75 5.82 L3.51 5.77 L3.37 5.62 L3.37 5.48 L3.80 5.05 L3.80 4.90 L4.90 3.80 L5.38 3.61 L5.77 3.22 L6.63 2.84 L6.88 2.64 L7.36 2.55 L7.55 2.40 L7.79 2.40 L7.98 2.26 L8.56 2.26 L8.80 2.07Z"/></svg>'
    );
    $hook = add_menu_page(
        __('Rankit Agent Ready', 'rankit-agent-ready'),
        __('Rankit Agent Ready', 'rankit-agent-ready'),
        'manage_options',
        'rankit-agent-ready',
        __NAMESPACE__ . '\\render_settings_page',
        $rankagre_menu_icon,
        81 // juste après Réglages (80)
    );
    add_submenu_page(
        'rankit-agent-ready',
        __('Rankit Agent Ready — Settings', 'rankit-agent-ready'),
        __('Settings', 'rankit-agent-ready'),
        'manage_options',
        'rankit-agent-ready',
        __NAMESPACE__ . '\\render_settings_page'
    );

    /* Page d'aide contextuelle WordPress (onglet "Aide" en haut à droite).
       Affichée uniquement sur la page de réglages du plugin via le hook retourné
       par add_menu_page. Standard WordPress utilisé par tous les plugins pro
       (Yoast, RankMath, WooCommerce). */
    if ($hook) {
        add_action('load-' . $hook, __NAMESPACE__ . '\\register_help_tabs');
    }
});

/**
 * Enqueue le CSS dédié à la politique d'accès (livraison v0.7.1).
 *
 * Chargé uniquement sur la page de réglages du plugin pour ne pas peser ailleurs.
 * Le CSS utilise --wp-admin-theme-color (variable WordPress native) pour s'adapter
 * au schéma de couleurs admin choisi par l'utilisateur dans son profil.
 *
 * @since 0.7.1
 */
add_action('admin_enqueue_scripts', function ($hook) {
    if ($hook !== 'toplevel_page_rankit-agent-ready') return;

    $css_path = __DIR__ . '/assets/css/admin-policy.css';
    if (!file_exists($css_path)) return; // Defensive : si le fichier manque, on continue sans (pas d'erreur)

    wp_enqueue_style(
        'rankagre-admin-policy',
        plugins_url('assets/css/admin-policy.css', __FILE__),
        [],
        defined('RANKAGRE_VERSION') ? RANKAGRE_VERSION : '0.7.1'
    );

    /* v0.9.986 : enqueue dédiés au sous-bloc Observatoire (CSS + JS couplage live).
       Le JS est chargé en footer (in_footer=true) pour ne pas bloquer le rendu. */
    $obs_css_path = __DIR__ . '/assets/css/admin-observatory.css';
    if (file_exists($obs_css_path)) {
        wp_enqueue_style(
            'rankagre-admin-observatory',
            plugins_url('assets/css/admin-observatory.css', __FILE__),
            ['rankagre-admin-policy'],
            defined('RANKAGRE_VERSION') ? RANKAGRE_VERSION : '0.9.986'
        );
    }

    $obs_js_path = __DIR__ . '/assets/js/admin-observatory.js';
    if (file_exists($obs_js_path)) {
        wp_enqueue_script(
            'rankagre-admin-observatory',
            plugins_url('assets/js/admin-observatory.js', __FILE__),
            [],
            defined('RANKAGRE_VERSION') ? RANKAGRE_VERSION : '0.9.986',
            true // in_footer
        );
    }
});

/**
 * Anti-FOUC SVG global (v0.7.14).
 *
 * Tous les SVG du plugin sans attributs `width` et `height` explicites tombent sur
 * les valeurs par défaut SVG (300×150 px) avant que le CSS ne les redimensionne.
 * Cela crée un flash visible (icônes géantes pendant ~50 ms au chargement).
 *
 * Solution : on injecte une règle CSS directement dans le <head>, AVANT toute autre
 * feuille de style externe, qui plafonne par défaut tous les SVG du plugin sans
 * dimensions explicites à 16×16 px. Le CSS spécifique ensuite chargé peut affiner
 * (par exemple `.rankagre-donate-link svg` ou autre) sans être bloqué.
 *
 * Sélecteur `:not([width]):not([height])` : ne s'applique qu'aux SVG SANS dimensions
 * HTML, donc ne casse pas les SVG déjà bien configurés (jauge, helper icon(), etc.).
 *
 * Cette règle est injectée sur TOUTES les pages admin (pas seulement la page de
 * réglages), pour couvrir aussi la metabox article et les notices de mise à jour.
 *
 * Coût : ~250 octets en inline CSS dans le <head>. Négligeable.
 */
add_action('admin_enqueue_scripts', function ($hook) {
    $url = plugins_url('assets/css/', RANKAGRE_PLUGIN_FILE);
    $ver = defined('RANKAGRE_VERSION') ? RANKAGRE_VERSION : '1';

    // Règles critiques (icônes SVG, lignes de la politique d'accès) : toutes les pages admin.
    wp_enqueue_style('rankagre-admin-base', $url . 'admin-base.css', [], $ver);
    // Boutons de confirmation, fenêtres modales… (attributs data-rankagre-*).
    wp_enqueue_script('rankagre-admin-ui', plugins_url('assets/js/admin-ui.js', RANKAGRE_PLUGIN_FILE), [], $ver, true);

    // Meta box article/page.
    if ($hook === 'post.php' || $hook === 'post-new.php') {
        wp_enqueue_style('rankagre-admin-meta-box', $url . 'admin-meta-box.css', [], $ver);
    }

    // Widget du tableau de bord WordPress.
    if ($hook === 'index.php') {
        wp_enqueue_style('rankagre-admin-dashboard-widget', $url . 'admin-dashboard-widget.css', [], $ver);
    }

    if (!rankagre_is_plugin_admin_screen()) {
        return;
    }
    $screen_id = (string) (get_current_screen()->id ?? '');
    if (substr($screen_id, -strlen('_page_rankit-agent-ready-wizard')) === '_page_rankit-agent-ready-wizard') {
        wp_enqueue_style('rankagre-admin-wizard', $url . 'admin-wizard.css', [], $ver);
        return;
    }
    // Pages de réglages : styles des onglets, de l'audit, des statistiques et de l'observatoire.
    /* Ces styles étaient auparavant imprimés dans la page, donc après
       admin-policy.css et admin-observatory.css : on garde cet ordre de cascade. */
    $deps = ['rankagre-admin-base'];
    foreach (['rankagre-admin-policy', 'rankagre-admin-observatory'] as $h) {
        if (wp_style_is($h, 'registered')) {
            $deps[] = $h;
        }
    }
    wp_enqueue_style('rankagre-admin-settings', $url . 'admin-settings.css', $deps, $ver);
    // 1.1.0 : sélecteur de couleur de WordPress pour les réglages d'apparence du widget.
    wp_enqueue_style('wp-color-picker');
    wp_enqueue_script('wp-color-picker');
    wp_add_inline_script('wp-color-picker', 'jQuery(function($){$(".rankagre-color-field").wpColorPicker();});');
}, 20);

/**
 * v0.7.9 → v0.7.11 : le hook admin_footer pour afficher un footer custom
 * a été retiré. Il créait des conflits visuels avec le footer WordPress natif
 * et celui des thèmes (GeneratePress, etc.) qui se superposaient. La sollicitation
 * de don reste présente via 3 emplacements propres :
 *  - Pill banner sur la page de réglages du plugin
 *  - Pill dans le titre de la metabox article
 *  - Bloc « Soutenir le plugin » en bas de la page d'accueil du plugin
 */


/**
 * Enregistre les 5 onglets de la page d'aide contextuelle WordPress.
 * Affichée quand l'utilisateur clique sur "Aide" en haut à droite de la page
 * de réglages du plugin.
 *
 * Onglets :
 *  1. Aperçu      : description rapide du plugin et de son intérêt
 *  2. Démarrage   : 4 étapes pour démarrer
 *  3. Configuration : que faire dans chaque section de l'admin
 *  4. FAQ         : 6 questions fréquentes
 *  5. Support     : documentation, github, contact
 *
 * Et une "Sidebar" à droite avec les liens utiles.
 */
function register_help_tabs(): void
{
    $screen = get_current_screen();
    if (!$screen) return;

    /* Onglet 1 : Aperçu */
    $screen->add_help_tab([
        'id' => 'rankagre_help_overview',
        'title' => __('Preview', 'rankit-agent-ready'),
        'content' =>
            '<h2>' . esc_html__('Rankit Agent Ready', 'rankit-agent-ready') . '</h2>' .
            '<p>' . esc_html__('This plugin automatically serves a clean Markdown version of each post to modern AI crawlers (ClaudeBot, GPTBot, PerplexityBot, and 20 other bots), using the standard HTTP content negotiation mechanism defined in RFC 9110.', 'rankit-agent-ready') . '</p>' .
            '<p><strong>' . esc_html__('Main benefits:', 'rankit-agent-ready') . '</strong></p>' .
            '<ul>' .
            '<li>' . esc_html__('Your posts are indexed correctly by AI tools, with no loss of context from the HTML → Markdown conversion that bots otherwise perform themselves (with errors).', 'rankit-agent-ready') . '</li>' .
            '<li>' . esc_html__('Reaches 100/100 on Cloudflare\'s isitagentready.com audit thanks to hybrid strategy 3 (HTTP negotiation + static .md files).', 'rankit-agent-ready') . '</li>' .
            '<li>' . esc_html__('Real-time analytics dashboard showing who (ClaudeBot, GPTBot, etc.) reads what (your posts, /llms.txt, static .md files).', 'rankit-agent-ready') . '</li>' .
            '<li>' . esc_html__('GDPR compliant (no personal data collected) and compatible with WordPress.org strict mode.', 'rankit-agent-ready') . '</li>' .
            '</ul>' .
            '<p>' . esc_html__('The plugin handles everything: HTML → Markdown conversion via the league/html-to-markdown library, static .md generation, HTTP negotiation headers, and robots.txt enrichment with Content-Signal directives.', 'rankit-agent-ready') . '</p>',
    ]);

    /* Onglet 2 : Démarrage rapide */
    $screen->add_help_tab([
        'id' => 'rankagre_help_quickstart',
        'title' => __('Quick start', 'rankit-agent-ready'),
        'content' =>
            '<h2>' . esc_html__('Quick start in 4 steps', 'rankit-agent-ready') . '</h2>' .
            '<p>' . esc_html__('If this is a fresh install, the setup wizard launched automatically and has already covered these steps. Otherwise, here is the manual procedure:', 'rankit-agent-ready') . '</p>' .
            '<ol>' .
            '<li><strong>' . esc_html__('Activate the plugin (already done).', 'rankit-agent-ready') . '</strong> ' . esc_html__('You\'re here, so this step is done.', 'rankit-agent-ready') . '</li>' .
            '<li><strong>' . esc_html__('Configure AI bot detection.', 'rankit-agent-ready') . '</strong> ' . esc_html__('Go to the "Configuration" tab and make sure "Detect AI User-Agents" is checked. This is what triggers Markdown negotiation.', 'rankit-agent-ready') . '</li>' .
            '<li><strong>' . esc_html__('Enable analytics tracking.', 'rankit-agent-ready') . '</strong> ' . esc_html__('Still in Configuration, in the "AI activity" section, check "Log visits from recognized AI bots". This is what feeds the dashboard.', 'rankit-agent-ready') . '</li>' .
            '<li><strong>' . esc_html__('Update the .htaccess file.', 'rankit-agent-ready') . '</strong> ' . esc_html__('In the "Cache & Static" tab, click the "Update .htaccess rules" button. This is what allows tracking of static .md files and the physical llms.txt served directly by Apache.', 'rankit-agent-ready') . '</li>' .
            '</ol>' .
            '<p><strong>' . esc_html__('Validation test:', 'rankit-agent-ready') . '</strong> ' . esc_html__('From your terminal, run: ', 'rankit-agent-ready') . '<code>curl -A "ClaudeBot/1.0" -I ' . esc_url(home_url('/')) . '</code>. ' . esc_html__('You should see Vary, Link rel=alternate and negotiated Content-Type headers.', 'rankit-agent-ready') . '</p>',
    ]);

    /* Onglet 3 : Configuration détaillée */
    $screen->add_help_tab([
        'id' => 'rankagre_help_configuration',
        'title' => __('Configuration', 'rankit-agent-ready'),
        'content' =>
            '<h2>' . esc_html__('What to do in each section', 'rankit-agent-ready') . '</h2>' .
            '<h3>' . esc_html__('Dashboard tab', 'rankit-agent-ready') . '</h3>' .
            '<p>' . esc_html__('Agent Ready score calculated in real time from your enabled options (the plugin\'s own score, separate from the Cloudflare isitagentready.com audit). Checklist of recommended actions with direct links. Once tracking is on: AI analytics dashboard with hits per day, breakdown by bot, top 10 articles read, and a "Routes read by AI" card crossing bot × content type to measure real /llms.txt adoption.', 'rankit-agent-ready') . '</p>' .
            '<h3>' . esc_html__('Configuration tab', 'rankit-agent-ready') . '</h3>' .
            '<p>' . esc_html__('All plugin options: User-Agent detection, strict Accept mode, post types to expose as Markdown, robots.txt Content-Signal options, enabling the Markdown feed and llms.txt, league/html-to-markdown library options. The defaults cover 95% of cases; only change them if you know what you\'re doing.', 'rankit-agent-ready') . '</p>' .
            '<h3>' . esc_html__('Cache & Static tab', 'rankit-agent-ready') . '</h3>' .
            '<p>' . esc_html__('Bulk generation of static .md files (one per published post), an "Update .htaccess rules" button to enable Apache-side tracking, and a "Regenerate rewrite rules" button if the /llms.txt URL redirects to the home page.', 'rankit-agent-ready') . '</p>' .
            '<h3>' . esc_html__('Tests tab', 'rankit-agent-ready') . '</h3>' .
            '<p>' . esc_html__('4 automated server-side tests (curl) that check HTTP negotiation, .md generation, the enriched robots.txt, and llms.txt accessibility. A "Run the Cloudflare isitagentready.com audit" button opens the tool with your URL pre-filled.', 'rankit-agent-ready') . '</p>' .
            '<h3>' . esc_html__('AI Discovery tab', 'rankit-agent-ready') . '</h3>' .
            '<p>' . esc_html__('Configuration of discovery endpoints (Markdown feed, llms.txt) and robots.txt enrichment with Content-Signal directives (search yes/no, ai-train yes/no). Recommended: search=yes + ai-train=no for visibility without dilution.', 'rankit-agent-ready') . '</p>',
    ]);

    /* Onglet 4 : FAQ */
    $screen->add_help_tab([
        'id' => 'rankagre_help_faq',
        'title' => __('FAQ', 'rankit-agent-ready'),
        'content' =>
            '<h2>' . esc_html__('Frequently asked questions', 'rankit-agent-ready') . '</h2>' .
            '<h3>' . esc_html__('Will the plugin slow down my site?', 'rankit-agent-ready') . '</h3>' .
            '<p>' . esc_html__('No. For human visitors there is no overhead: your site keeps serving normal HTML. For AI bots, Markdown is generated on the fly (fast) or served from pre-generated static .md files (even faster). Analytics database writes are rate-limited (5 hits/min/IP) to prevent any overload.', 'rankit-agent-ready') . '</p>' .
            '<h3>' . esc_html__('What happens on a site with a pre-existing physical llms.txt file?', 'rankit-agent-ready') . '</h3>' .
            '<p>' . esc_html__('Apache keeps serving your physical file first (natural priority in .htaccess). The plugin automatically detects this case and shows a green notice in Configuration > Markdown feed and llms.txt. AI tracking still works through a dedicated .htaccess rewrite rule that routes requests through PHP for AI bots only.', 'rankit-agent-ready') . '</p>' .
            '<h3>' . esc_html__('Does the plugin collect personal data?', 'rankit-agent-ready') . '</h3>' .
            '<p>' . esc_html__('No. Only the short name of the identified bot (e.g. "ClaudeBot") and the URL of the page viewed are recorded. No IP address, no full User-Agent, no data about human visitors. For rate limiting, IP addresses are replaced by a fingerprint (wp_hash) and kept in temporary transients (1 minute to 1 hour at most). GDPR-friendly by default, no extra cookie banner needed.', 'rankit-agent-ready') . '</p>' .
            '<h3>' . esc_html__('How can I check that the plugin is working?', 'rankit-agent-ready') . '</h3>' .
            '<p>' . esc_html__('Go to the "Tests" tab and click "Run the 4 tests". All 4 tests should pass (green ✓). You can also run the official Cloudflare audit (isitagentready.com) to see your site\'s Cloudflare score and level, which measures different and stricter criteria than the plugin\'s internal score.', 'rankit-agent-ready') . '</p>' .
            '<h3>' . esc_html__('Is the plugin compatible with WP Fastest Cache, WP Rocket, LiteSpeed?', 'rankit-agent-ready') . '</h3>' .
            '<p>' . esc_html__('Yes, under 3 conditions: (1) exclude AI User-Agents from the HTML cache (otherwise bots receive cached HTML even when they request Markdown), (2) exclude .md URLs from caching, (3) Vary: Accept directives must be preserved. The plugin automatically adds the necessary directives to .htaccess for LSCache and most caches.', 'rankit-agent-ready') . '</p>' .
            '<h3>' . esc_html__('How do I uninstall the plugin cleanly?', 'rankit-agent-ready') . '</h3>' .
            '<p>' . esc_html__('Deactivate and delete it from WordPress Plugins. The plugin automatically removes its block from .htaccess, deletes its options from the database, and drops its custom rankagre_post_hits table. Nothing is left behind.', 'rankit-agent-ready') . '</p>',
    ]);

    /* Onglet 5 : Support */
    $screen->add_help_tab([
        'id' => 'rankagre_help_support',
        'title' => __('Support', 'rankit-agent-ready'),
        'content' =>
            '<h2>' . esc_html__('Get help', 'rankit-agent-ready') . '</h2>' .
            '<p>' . esc_html__('Several resources are available depending on your question:', 'rankit-agent-ready') . '</p>' .
            '<h3>' . esc_html__('Full documentation', 'rankit-agent-ready') . '</h3>' .
            '<p><a href="https://www.rankit.fr/geo-markdown-content-negotiation-apache-gratuit" target="_blank" rel="noopener">' . esc_html__('In-depth article on Rankit.fr', 'rankit-agent-ready') . '</a> ' . esc_html__('explaining the concepts (content negotiation, RFC 9110, WordPress strategies, common pitfalls) and the plugin\'s philosophy.', 'rankit-agent-ready') . '</p>' .
            '<h3>' . esc_html__('WordPress.org support forum', 'rankit-agent-ready') . '</h3>' .
            '<p>' . esc_html__('For public technical questions. Answers benefit the whole community.', 'rankit-agent-ready') . '</p>' .
            '<p><a href="https://wordpress.org/support/plugin/rankit-agent-ready/" target="_blank" rel="noopener">https://wordpress.org/support/plugin/rankit-agent-ready/</a></p>' .
            '<h3>' . esc_html__('GitHub issues (bugs and suggestions)', 'rankit-agent-ready') . '</h3>' .
            '<p>' . esc_html__('To report a reproducible bug or suggest a feature. The source code is at:', 'rankit-agent-ready') . '</p>' .
            '<p><a href="https://github.com/fjezegou/rankit-agent-ready" target="_blank" rel="noopener">https://github.com/fjezegou/rankit-agent-ready</a></p>' .
            '<h3>' . esc_html__('Direct contact', 'rankit-agent-ready') . '</h3>' .
            '<p>' . esc_html__('For confidential questions or consulting needs:', 'rankit-agent-ready') . '</p>' .
            '<p><a href="mailto:contact@wp-agent-ready.com">contact@wp-agent-ready.com</a></p>' .
            '<h3>' . esc_html__('Support us', 'rankit-agent-ready') . '</h3>' .
            '<p>' . esc_html__('The plugin is 100% free, GPL, and will stay that way. If you\'d like to support its development:', 'rankit-agent-ready') . '</p>' .
            '<p><a href="' . esc_url(defined('RANKAGRE_DONATE_URL') ? RANKAGRE_DONATE_URL : 'https://wp-agent-ready.com/donate') . '" target="_blank" rel="noopener">' . esc_html__('Support us', 'rankit-agent-ready') . '</a></p>',
    ]);

    /* Sidebar à droite (toujours visible peu importe l'onglet sélectionné).
       Concentre les liens essentiels en accès rapide. */
    $screen->set_help_sidebar(
        '<p><strong>' . esc_html__('Useful links', 'rankit-agent-ready') . '</strong></p>' .
        '<p><a href="https://wp-agent-ready.com/" target="_blank" rel="noopener">' . esc_html__('Documentation', 'rankit-agent-ready') . '</a></p>' .
        '<p><a href="https://wordpress.org/support/plugin/rankit-agent-ready/" target="_blank" rel="noopener">' . esc_html__('Support forum', 'rankit-agent-ready') . '</a></p>' .
        '<p><a href="https://github.com/fjezegou/rankit-agent-ready" target="_blank" rel="noopener">' . esc_html__('GitHub', 'rankit-agent-ready') . '</a></p>' .
        '<p><a href="https://www.isitagentready.com" target="_blank" rel="noopener">' . esc_html__('Test your site', 'rankit-agent-ready') . '</a></p>' .
        '<p><a href="https://llmstxt.org" target="_blank" rel="noopener">' . esc_html__('llmstxt.org standard', 'rankit-agent-ready') . '</a></p>'
    );
}

add_action('admin_init', function () {
    register_setting(
        'rankagre_group',
        RANKAGRE_OPTION_KEY,
        [
            'type' => 'array',
            'sanitize_callback' => __NAMESPACE__ . '\\sanitize_settings',
            'default' => default_settings(),
        ]
    );
});

/**
 * v0.9.4 : Auto-régénération du robots.txt physique au save settings.
 *
 * Avant cette version, l'utilisateur devait cliquer manuellement sur le bouton
 * "Mettre à jour le bloc plugin" après chaque modif de la Politique d'accès
 * pour que le fichier robots.txt physique reflète les changements. Comportement
 * source de bugs (UI mensongère, régression silencieuse).
 *
 * Désormais, dès qu'une option du plugin change, on appelle automatiquement
 * enrich_physical_robots_txt() en mode silencieux. Si ça échoue (file not
 * writable, etc.), on stocke un transient pour afficher un avertissement à
 * la prochaine page admin, sans bloquer le save.
 *
 * Hook update_option_rankagre_settings : se déclenche APRÈS update_option(),
 * uniquement si la valeur a réellement changé (WP fait la diff lui-même).
 */
add_action('update_option_' . RANKAGRE_OPTION_KEY, function ($old_value, $new_value) {
    /* v1.0.0-rc33 : quand la publication /okf/ est (dés)activée, les
       rewrite rules doivent être régénérées, sinon /okf/ renvoie 404 (règle
       absente) ou reste actif après désactivation. On flush aussi le cache
       OKF pour repartir propre. */
    /* 1.1.0 : la recherche pour les agents est annoncée dans llms.txt ; on vide
       les caches de listing quand elle est (dés)activée. */
    if (!empty($old_value['agent_search_enabled']) !== !empty($new_value['agent_search_enabled'])
        && function_exists('\\RankitAgentReady\\rankagre_flush_listing_caches')) {
        \RankitAgentReady\rankagre_flush_listing_caches();
    }
    $was = !empty($old_value['okf_publish']);
    $now = !empty($new_value['okf_publish']);
    if ($was !== $now) {
        if (function_exists('flush_rewrite_rules')) {
            // Les rewrite rules du module sont ajoutées sur 'init' ; on
            // flush après que WP les ait (ré)enregistrées au prochain load.
            // Un flush différé garantit la prise en compte immédiate.
            flush_rewrite_rules(false);
        }
        if (function_exists('\\RankitAgentReady\\rankagre_okf_cache_flush')) {
            \RankitAgentReady\rankagre_okf_cache_flush();
        }
        /* v1.0.0-rc33 (fix testé en WP réel) : le llms.txt racine annonce
           /okf/ conditionnellement. Quand okf_publish change par n'importe
           quel chemin (réglages, import, wp-cli, wizard), on invalide son
           cache ici — sinon l'annonce persiste (ou manque) jusqu'à
           l'expiration du transient. Le handler AJAX du toggle le fait déjà
           de son côté ; ceci couvre tous les autres chemins. */
        if (function_exists('home_url')) {
            delete_transient('rankagre_llms_txt_' . md5(home_url()));
        }
    }

    // Si pas de robots.txt physique → rien à faire, le filtre virtuel WP s'en occupe.
    $robots_path = rankagre_root_path('robots.txt');
    if (!file_exists($robots_path)) {
        return;
    }

    if (!function_exists('\\RankitAgentReady\\enrich_physical_robots_txt')) {
        return;
    }

    /* 1.0.0 : le plugin n'écrit plus dans le robots.txt physique. Il calcule
       le contenu attendu et, s'il diffère du fichier, affiche un rappel sur
       ses propres écrans pour que l'administrateur le copie lui-même. */
    $diag = \RankitAgentReady\enrich_physical_robots_txt();

    if (!empty($diag['manual']) && empty($diag['up_to_date'])) {
        set_transient('rankagre_robots_autosync_error', [
            'error' => '',
            'time'  => time(),
        ], 60 * 60);
    } else {
        delete_transient('rankagre_robots_autosync_error');
    }
}, 10, 2);

/**
 * v0.9.967 : hook spécifique pour purger les .md résiduels quand les
 * exclusions changent.
 *
 * Scenario : l'admin coche une catégorie "Premium" dans excluded_categories.
 * Les articles déjà publiés dans cette catégorie ont leur .md jumeau sur
 * disque. Sans cette purge, le fichier reste (le pipeline serveur refusera
 * de le servir, OK, mais c'est moche d'avoir des fichiers obsolètes).
 *
 * On compare l'ancien et le nouveau value des 5 clés d'exclusion. Si une
 * d'elles a changé, on planifie une purge en background (wp_schedule_single_event
 * à +1s pour ne pas bloquer le save de l'admin).
 *
 * @since 0.9.967
 */
add_action('update_option_' . RANKAGRE_OPTION_KEY, function ($old_value, $new_value) {
    if (!is_array($old_value)) $old_value = [];
    if (!is_array($new_value)) $new_value = [];

    /* Clés à surveiller. Une seule différence sur l'une déclenche la purge. */
    $exclusion_keys = [
        'excluded_categories',
        'excluded_tags',
        'excluded_authors',
        'excluded_roles',
        'excluded_post_types',
    ];

    $changed = false;
    foreach ($exclusion_keys as $key) {
        $old_set = isset($old_value[$key]) && is_array($old_value[$key]) ? $old_value[$key] : [];
        $new_set = isset($new_value[$key]) && is_array($new_value[$key]) ? $new_value[$key] : [];

        /* Comparaison ensembliste (l'ordre ne compte pas) : on convertit en string-keyed
           pour pouvoir comparer avec count(array_diff) + count(array_diff_inverse). */
        sort($old_set);
        sort($new_set);
        if ($old_set != $new_set) {
            $changed = true;
            break;
        }
    }

    if (!$changed) return;

    /* Purge immédiate des jumeaux .md devenus exclus : elle ne dépend pas de
       WP-Cron (qui peut être désactivé sans tâche système de remplacement). */
    do_action('rankagre_purge_stale_excluded_md');
}, 10, 2);

/**
 * v0.9.967 : cron handler — purge les .md résiduels des posts maintenant exclus.
 *
 * Itère sur tous les posts publiés (cap 10000), check chaque post via le helper
 * rankagre_should_expose_markdown(). Si le post est maintenant exclu ET qu'un .md
 * jumeau existe sur disque, on supprime le fichier.
 *
 * Cap dur sur 10000 posts pour éviter timeouts cron : sur les sites énormes,
 * la purge se fera progressivement au save_post naturel.
 *
 * @since 0.9.967
 */
add_action('rankagre_purge_stale_excluded_md', function () {
    if (!function_exists('\\RankitAgentReady\\rankagre_should_expose_markdown')) return;
    if (!function_exists('\\RankitAgentReady\\static_md_path_for_post')) return;
    if (!function_exists('\\RankitAgentReady\\fs_delete')) return;

    $post_types = apply_filters('rankagre_post_types', ['post', 'page']);
    $posts = get_posts([
        'post_type'      => $post_types,
        'post_status'    => 'publish',
        // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Intentional hard cap for one-shot cron purge; oversized sites fallback to per-save_post cleanup.
        'posts_per_page' => 10000,
        'fields'         => 'all',
        'orderby'        => 'ID',
        'order'          => 'ASC',
        'suppress_filters' => false,
    ]);

    $purged_count = 0;
    foreach ($posts as $post) {
        if (\RankitAgentReady\rankagre_should_expose_markdown($post)) continue;
        $path = \RankitAgentReady\static_md_path_for_post($post);
        if ($path === null) continue;
        if (!file_exists($path)) continue;
        if (is_link($path)) continue; // refuse symlinks (cohérent avec serve_static_md)
        if (\RankitAgentReady\fs_delete($path)) {
            $purged_count++;
        }
    }

    /* v1.0.0-rc35 (audit sécurité) : balayage des ORPHELINS. Avant rc35 rien
       ne supprimait le jumeau d'un article dépublié / privé / à la corbeille /
       supprimé ; des fichiers peuvent donc traîner sur les sites mis à jour.
       On lit l'en-tête (url:) de chaque jumeau, on résout le post et on
       supprime le fichier si le post n'existe plus, n'est plus publié, est
       protégé par mot de passe ou exclu. Borné à 2000 fichiers par passage. */
    if (function_exists('\\RankitAgentReady\\static_root_dir')) {
        $root = \RankitAgentReady\static_root_dir();
        $posts_dir = $root !== null ? rtrim($root, '/\\') . '/posts' : null;
        if ($posts_dir !== null && is_dir($posts_dir)) {
            $seen = 0;
            try {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($posts_dir, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $file) {
                    if (++$seen > 2000) break;
                    if (!$file->isFile() || $file->isLink() || substr($file->getFilename(), -3) !== '.md') continue;
                    $head = substr((string) \RankitAgentReady\fs_read($file->getPathname()), 0, 4096);
                    if (!preg_match('/^url:\s*"?([^"\r\n]+)"?\s*$/m', $head, $m)) continue;
                    $pid = url_to_postid(trim($m[1]));
                    $post = $pid > 0 ? get_post($pid) : null;
                    $keep = $post instanceof \WP_Post
                        && $post->post_status === 'publish'
                        && !\RankitAgentReady\is_protected_post($post)
                        && \RankitAgentReady\rankagre_should_expose_markdown($post);
                    if (!$keep && \RankitAgentReady\fs_delete($file->getPathname())) {
                        $purged_count++;
                    }
                }
            } catch (\Throwable $e) {
                // Balayage best-effort : jamais bloquant.
            }
        }
    }

    if ($purged_count > 0 && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
        debug_log(sprintf('[Rankit Agent Ready] Purged %d stale .md files after exclusion settings change.', $purged_count));
    }
    if ($purged_count > 0 && function_exists('\\RankitAgentReady\\regenerate_homepage_md')) {
        \RankitAgentReady\regenerate_homepage_md();
    }
});

/**
 * v0.9.4 : affiche un avertissement admin si l'auto-régénération du robots.txt
 * a échoué lors du dernier save.
 */
add_action('admin_notices', function () {
    if (!current_user_can('manage_options')) return;
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    // N'affiche que sur la page de réglages du plugin
    if (!$screen || strpos($screen->id, 'rankit-agent-ready') === false) return;

    $err = get_transient('rankagre_robots_autosync_error');
    if (!is_array($err)) return;

    echo '<div class="notice notice-warning is-dismissible"><p><strong>'
        . esc_html__('Rankit Agent Ready:', 'rankit-agent-ready') . ' '
        . '</strong>'
        . esc_html__('your physical robots.txt file does not reflect your latest settings. Copy the suggested content from the AI Discovery tab (robots.txt section) and replace your file\'s content with it.', 'rankit-agent-ready')
        . '</p></div>';
});

/* v1.0.0-rc37 : /llms.txt fourni par une autre extension (Yoast SEO, Rank Math,
   All in One SEO). Avertissement sur les écrans du plugin uniquement ; aucune
   action automatique (option A). */
add_action('admin_notices', function () {
    if (!current_user_can('manage_options')) return;
    if (!rankagre_is_plugin_admin_screen()) return;
    if (!function_exists(__NAMESPACE__ . '\\detect_llms_txt_owner')) return;
    $owner = detect_llms_txt_owner();
    if (!in_array($owner['owner'], ['yoast', 'rankmath', 'aioseo'], true)) return;

    echo '<div class="notice notice-warning"><p><strong>'
        . esc_html__('Rankit Agent Ready:', 'rankit-agent-ready')
        . '</strong> '
        . esc_html(sprintf(
            /* translators: 1: nom de l'extension SEO, 2: chemin du réglage */
            __('/llms.txt is currently provided by %1$s, not by Rankit Agent Ready. AI agents therefore receive the %1$s list, without links to your Markdown versions. To use the Rankit Agent Ready one, turn off the llms.txt feature in %2$s.', 'rankit-agent-ready'),
            $owner['label'],
            $owner['where']
        ))
        . '</p></div>';
});

/**
 * Lien "Réglages" dans la liste des extensions.
 */
add_filter('plugin_action_links_' . plugin_basename(RANKAGRE_PLUGIN_FILE), function ($links) {
    $url = admin_url('admin.php?page=rankit-agent-ready');
    array_unshift(
        $links,
        '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'rankit-agent-ready') . '</a>'
    );
    return $links;
});

/**
 * v0.9.107 : Notice admin sur la page Extensions (plugins.php) qui informe
 * l'utilisateur du comportement par défaut de la désinstallation.
 *
 * Pourquoi : par défaut, WordPress (et notre plugin) PRÉSERVENT les données
 * à la désinstallation. C'est cohérent avec le standard WordPress et permet
 * une réinstallation sans perte de configuration. Mais c'est contre-intuitif
 * pour beaucoup d'utilisateurs qui s'attendent à ce que "Supprimer" efface tout.
 *
 * La notice s'affiche UNIQUEMENT si :
 *  - L'utilisateur est admin (manage_options)
 *  - On est sur la page plugins.php (cible précise, pas de chargement inutile)
 *  - L'option delete_data_on_uninstall est désactivée (sinon la notice est inutile)
 *  - L'utilisateur ne l'a pas déjà dismissée pour la config courante (v0.9.941)
 *
 * Décision UX (v0.9.107 → v0.9.941) :
 *  - v0.9.107 : pas de dismiss, notice persistante par design.
 *  - v0.9.941 : ajout du dismiss persistant PAR UTILISATEUR via user_meta.
 *    Auto-reset si la valeur de l'option delete_data_on_uninstall change
 *    (l'admin a peut-être cliqué quelque part et la décision a changé, on veut
 *    qu'il revoie l'info pour confirmer). On hash la valeur de l'option et on
 *    stocke le hash avec le dismiss : si à l'affichage suivant le hash a changé,
 *    on ré-affiche la notice.
 */
add_action('admin_notices', function () {
    if (!current_user_can('manage_options')) return;

    // Ciblage strict : page plugins.php uniquement
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || $screen->id !== 'plugins') return;

    // Ne pas afficher si l'option est déjà cochée (notice inutile)
    $settings = get_option(RANKAGRE_OPTION_KEY, []);
    if (!is_array($settings)) $settings = [];
    if (!empty($settings['delete_data_on_uninstall'])) return;

    // v0.9.941 : check du dismiss persistant par utilisateur, avec auto-reset
    // si la config sous-jacente a changé depuis le dismiss (cf. docblock).
    $user_id = get_current_user_id();
    $current_hash = rankagre_uninstall_notice_state_hash($settings);
    $dismissed_hash = $user_id > 0 ? (string) get_user_meta($user_id, 'rankagre_dismiss_uninstall_notice', true) : '';
    if ($dismissed_hash !== '' && hash_equals($dismissed_hash, $current_hash)) {
        // Déjà dismissée pour cette config exacte, on ne ré-affiche pas
        return;
    }

    // URL vers la section Désinstallation (onglet Configuration, ancre dédiée)
    $config_url = admin_url('admin.php?page=rankit-agent-ready#rankagre-uninstall-section');

    // v0.9.941 : nonce et URL ajax pour le bouton × (WordPress ajoute le bouton
    // automatiquement quand la classe `is-dismissible` est présente).
    $dismiss_nonce = wp_create_nonce('rankagre_dismiss_uninstall_notice');
    $ajax_url = admin_url('admin-ajax.php');

    ?>
    <div class="notice notice-info is-dismissible rankagre-uninstall-notice"
         style="border-left-color:#2271b1"
         data-rankagre-dismiss-hash="<?php echo esc_attr($current_hash); ?>"
         data-rankagre-dismiss-nonce="<?php echo esc_attr($dismiss_nonce); ?>"
         data-rankagre-dismiss-ajax="<?php echo esc_url($ajax_url); ?>">
        <p style="margin:8px 0">
            <strong><?php esc_html_e('Rankit Agent Ready:', 'rankit-agent-ready'); ?></strong>
            <?php esc_html_e('by default, uninstalling keeps your settings, the folder', 'rankit-agent-ready'); ?>
            <code>wp-content/uploads/rankit-agent-ready/</code>
            <?php esc_html_e('and the analytics table. To erase everything permanently, enable', 'rankit-agent-ready'); ?>
            <strong><?php esc_html_e('“Delete all plugin data on uninstall”', 'rankit-agent-ready'); ?></strong>
            <?php esc_html_e('in', 'rankit-agent-ready'); ?>
            <a href="<?php echo esc_url($config_url); ?>"><?php esc_html_e('Configuration → Uninstall', 'rankit-agent-ready'); ?></a>
            <?php esc_html_e('before clicking “Delete”.', 'rankit-agent-ready'); ?>
        </p>
    </div>
    <?php rankagre_js_open(); ?>
    (function () {
        var notice = document.querySelector('.rankagre-uninstall-notice');
        if (!notice) return;
        /* WordPress crée le bouton .notice-dismiss au moment où la notice apparaît
           dans le DOM. On attache un listener qui POST notre hash en AJAX.
           Le bouton peut être injecté de façon synchrone ou via un MutationObserver
           selon les versions de WP, donc on essaie tout de suite puis on retry. */
        function attachHandler() {
            var btn = notice.querySelector('.notice-dismiss');
            if (!btn || btn.dataset.rankagreBound) return;
            btn.dataset.rankagreBound = '1';
            btn.addEventListener('click', function () {
                var hash  = notice.getAttribute('data-rankagre-dismiss-hash')  || '';
                var nonce = notice.getAttribute('data-rankagre-dismiss-nonce') || '';
                var url   = notice.getAttribute('data-rankagre-dismiss-ajax')  || '';
                if (!hash || !nonce || !url) return;
                var body = new URLSearchParams();
                body.append('action', 'rankagre_dismiss_uninstall_notice');
                body.append('_wpnonce', nonce);
                body.append('hash', hash);
                fetch(url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: body.toString()
                }).catch(function () { /* silent fail : pas critique si le dismiss côté serveur échoue */ });
            });
        }
        attachHandler();
        if (!notice.querySelector('.notice-dismiss')) {
            setTimeout(attachHandler, 50);
            setTimeout(attachHandler, 200);
        }
    })();
    <?php rankagre_js_close(); ?>
    <?php
});

/**
 * ============================================================================
 *  v0.9.986 — Notice persistante : auto-désactivation Observatoire
 * ============================================================================
 *
 * Affichée en haut de toutes les pages d'admin Rankit Agent Ready quand le
 * transient 'rankagre_observatory_auto_disabled' est présent. Ce transient est
 * posé par sanitize_settings() quand l'utilisateur décoche analytics_enabled
 * alors que community_stats_enabled était actif (auto-décochage du couplage
 * descendant — cf. cas 2 du couplage).
 *
 * La notice propose :
 *   - "Réactiver le suivi" : action GET nonce-protégée qui remet analytics_enabled
 *     ET community_stats_enabled à 1 en un clic
 *   - "Masquer" : suppression du transient (dismiss persistant)
 *
 * Affichage : uniquement sur les écrans Rankit Agent Ready (page settings + plugins).
 * Pas d'affichage global pour ne pas polluer les autres plugins.
 *
 * @since 0.9.986
 */
add_action('admin_notices', function () {
    if (!current_user_can('manage_options')) return;

    // Ciblage : page settings du plugin
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || $screen->id !== 'toplevel_page_rankit-agent-ready') return;

    $notice = get_transient('rankagre_observatory_auto_disabled');
    if (!is_array($notice)) return;

    $timestamp = (int) ($notice['timestamp'] ?? 0);
    $time_ago  = $timestamp > 0 ? human_time_diff($timestamp, current_time('U', true)) : __('a few moments', 'rankit-agent-ready');

    $reactivate_url = wp_nonce_url(
        admin_url('admin.php?page=rankit-agent-ready&action=rankagre_observatory_reactivate'),
        'rankagre_observatory_reactivate'
    );
    $dismiss_url = wp_nonce_url(
        admin_url('admin.php?page=rankit-agent-ready&action=rankagre_observatory_dismiss_notice'),
        'rankagre_observatory_dismiss_notice'
    );
    ?>
    <div class="notice notice-warning" style="border-left-color:#b26200;padding:12px 16px">
        <div style="display:flex;align-items:flex-start;gap:12px">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#b26200" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink:0;margin-top:1px"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
            <div style="flex-grow:1">
                <p style="margin:0 0 6px;font-size:13.5px;color:#1d2327">
                    <strong><?php esc_html_e('Observatory sharing automatically disabled.', 'rankit-agent-ready'); ?></strong>
                </p>
                <p style="margin:0 0 10px;font-size:13px;color:#50575e;line-height:1.55">
                    <?php
                    /* translators: %s: time elapsed (e.g. "2 hours") */
                    printf(
                        /* translators: %s: time elapsed (e.g. "2 hours") */
                        esc_html__('%s ago, you disabled AI bot tracking. Without local tracking, your contributions to the observatory would be empty — so your sharing was disabled at the same time. No new data will be sent while tracking remains disabled.', 'rankit-agent-ready'),
                        esc_html($time_ago)
                    );
                    ?>
                </p>
                <div style="display:flex;gap:8px">
                    <a href="<?php echo esc_url($reactivate_url); ?>"
                       class="button button-primary"
                       style="display:inline-flex;align-items:center;gap:5px">
                        <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                        <?php esc_html_e('Re-enable tracking (and sharing)', 'rankit-agent-ready'); ?>
                    </a>
                    <a href="<?php echo esc_url($dismiss_url); ?>"
                       class="button button-secondary">
                        <?php esc_html_e('Dismiss this message', 'rankit-agent-ready'); ?>
                    </a>
                </div>
            </div>
        </div>
    </div>
    <?php
});

/**
 * Handler des actions GET de la notice observatoire (réactivation + dismiss).
 * Sécurité : nonce obligatoire, manage_options requis, redirection avec sanitize_url.
 *
 * @since 0.9.986
 */
add_action('admin_init', function () {
    if (!current_user_can('manage_options')) return;
    if (!isset($_GET['action']) || !isset($_GET['_wpnonce'])) return;
    if (!isset($_GET['page']) || $_GET['page'] !== 'rankit-agent-ready') return;

    $action = sanitize_text_field(wp_unslash($_GET['action']));
    $nonce  = sanitize_text_field(wp_unslash($_GET['_wpnonce']));

    if ($action === 'rankagre_observatory_reactivate') {
        if (!wp_verify_nonce($nonce, 'rankagre_observatory_reactivate')) {
            wp_die(esc_html__('Invalid nonce. Reload the page and try again.', 'rankit-agent-ready'), '', ['response' => 403]);
        }
        $settings = get_option(RANKAGRE_OPTION_KEY, []);
        if (!is_array($settings)) $settings = [];
        $settings['analytics_enabled']       = 1;
        $settings['community_stats_enabled'] = 1;
        update_option(RANKAGRE_OPTION_KEY, $settings);
        delete_transient('rankagre_observatory_auto_disabled');
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready&rankagre_observatory_reactivated=1#observatory'));
        exit;
    }

    if ($action === 'rankagre_observatory_dismiss_notice') {
        if (!wp_verify_nonce($nonce, 'rankagre_observatory_dismiss_notice')) {
            wp_die(esc_html__('Invalid nonce. Reload the page and try again.', 'rankit-agent-ready'), '', ['response' => 403]);
        }
        delete_transient('rankagre_observatory_auto_disabled');
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }
});

/**
 * ============================================================================
 *  v0.9.991 — Helper : détection meta robots noindex sur la homepage
 * ============================================================================
 *
 * Sonde HTTP locale qui fetch la homepage du site et inspecte le <head> pour
 * détecter un <meta name="robots" content="noindex"> (ou équivalents).
 *
 * Pourquoi c'est utile : blog_public=0 et le mode maintenance couvrent les
 * cas les plus fréquents, mais il reste plein de causes possibles d'un
 * noindex injecté :
 *   - Plugin SEO mal configuré (Yoast/Rank Math/SEOPress avec "Toggle noindex" coché)
 *   - Thème custom qui injecte le meta dans header.php
 *   - Plugin de maintenance custom non couvert par notre Top 5
 *   - Plugin de privacy/cookies qui force noindex
 *   - Fichier functions.php avec add_filter qui injecte le tag
 *
 * Cette sonde est le filet de sécurité ultime : on regarde ce que voient
 * vraiment les bots IA et les moteurs sur la homepage.
 *
 * Mécanisme :
 *  1. Cache transient 6h pour éviter de hammer le site (max 4 fetch/jour)
 *  2. Timeout 5s : si la home est lente, on n'attend pas plus
 *  3. Skippé si blog_public=0 ou maintenance détectée (déjà signalés ailleurs)
 *  4. Skippé en cas d'environnement particulier (loopback désactivé, etc.)
 *
 * Détection des patterns :
 *  - <meta name="robots" content="noindex">               → DÉTECTÉ
 *  - <meta name="robots" content="noindex,nofollow">      → DÉTECTÉ
 *  - <meta name="robots" content="noindex, follow">       → DÉTECTÉ
 *  - <meta name="robots" content="none">                  → DÉTECTÉ (synonyme noindex+nofollow)
 *  - <meta name="googlebot" content="noindex">            → DÉTECTÉ (variante targeted)
 *  - Présence de "noindex" seul dans une autre balise meta → DÉTECTÉ
 *
 * @since 0.9.991
 * @param bool $force_refresh Si true, ignore le cache et refait la sonde
 * @return array|null Résultat ['detected' => bool, 'reason' => str, 'source' => str] ou null si sonde impossible
 */
function rankagre_detect_homepage_noindex(bool $force_refresh = false): ?array
{
    // Skip si blog_public=0 (déjà détecté par sa propre notice)
    if ((int) get_option('blog_public', 1) === 0) {
        return null;
    }

    // Skip si maintenance détectée (déjà signalée par sa propre notice)
    if (function_exists(__NAMESPACE__ . '\\rankagre_detect_maintenance_state')) {
        if (rankagre_detect_maintenance_state() !== null) {
            return null;
        }
    }

    // Cache : 6h. Force refresh si demandé explicitement.
    $cache_key = 'rankagre_homepage_noindex_check';
    if (!$force_refresh) {
        $cached = get_transient($cache_key);
        if ($cached !== false && is_array($cached)) {
            return $cached;
        }
    }

    // Sonde HTTP locale : on récupère la homepage
    $home_url = home_url('/');

    /* v0.9.991 : protections diverses contre les boucles et timeouts.
       - timeout 5s : si la home est très lente, on coupe net
       - blocking true (synchrone) : on a besoin du body
       - sslverify : on accepte les certs auto-signés en dev/staging
       - user-agent : on s'identifie pour ne pas être pris pour un bot suspect
         et pour ne pas trigger notre propre logging analytics */
    $response = wp_remote_get($home_url, [
        'timeout'     => 5,
        'redirection' => 3,
        'blocking'    => true,
        'sslverify'   => apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
        'user-agent'  => 'WP-Agent-Ready/' . (defined('RANKAGRE_VERSION') ? RANKAGRE_VERSION : '0.9.991') . '; self-check',
        'headers'     => [
            'Accept'          => 'text/html',
            'Accept-Language' => get_locale(),
        ],
    ]);

    if (is_wp_error($response)) {
        // Sonde impossible : on ne cache pas le résultat (on retentera la prochaine fois)
        // C'est fréquent en local avec loopback désactivé, ou pendant l'install
        return null;
    }

    $code = wp_remote_retrieve_response_code($response);
    $body = wp_remote_retrieve_body($response);

    // Si la home retourne autre chose que 200 (404, 503, 500...) c'est un autre
    // problème mais pas un noindex. On cache "OK" pour ne pas retenter sans cesse.
    if ($code !== 200 || empty($body)) {
        $result = [
            'detected' => false,
            'reason'   => sprintf(/* translators: %d: HTTP status code */ __('Home page responds with HTTP %d (probe not usable)', 'rankit-agent-ready'), (int) $code),
            'source'   => 'http_status',
        ];
        set_transient($cache_key, $result, 6 * HOUR_IN_SECONDS);
        return $result;
    }

    // On limite l'analyse au <head> pour rester rapide.
    // Le <head> fait rarement plus de 20-30 ko. On prend les 50 premiers ko par sécurité.
    $head_chunk = substr($body, 0, 50000);

    // Extraction du <head> proprement dit si possible
    if (preg_match('#<head[^>]*>(.+?)</head>#is', $head_chunk, $head_match)) {
        $head_chunk = $head_match[1];
    }

    /* Détection des patterns noindex.
       On cherche toutes les balises <meta name="robots"> ou <meta name="googlebot">
       et on inspecte leur content. Plus une fallback simple pour les cas
       inhabituels (meta sans name, ou avec property au lieu de name). */
    $detected = false;
    $reason = '';

    // Pattern 1 : meta name="robots|googlebot|bingbot" avec noindex/none dans content
    if (preg_match_all(
        '#<meta\s+name=["\'](?:robots|googlebot|bingbot)["\']\s+content=["\']([^"\']*)["\']#is',
        $head_chunk,
        $meta_matches
    )) {
        foreach ($meta_matches[1] as $content) {
            $content_lower = strtolower($content);
            if (strpos($content_lower, 'noindex') !== false || strpos($content_lower, 'none') !== false) {
                $detected = true;
                $reason = sprintf(/* translators: %s: content attribute value */ __('<meta name="robots"> tag detected with content="%s"', 'rankit-agent-ready'), esc_html($content));
                break;
            }
        }
    }

    // Pattern 2 : variante avec content avant name (ordre inversé)
    if (!$detected && preg_match_all(
        '#<meta\s+content=["\']([^"\']*)["\']\s+name=["\'](?:robots|googlebot|bingbot)["\']#is',
        $head_chunk,
        $meta_matches_inv
    )) {
        foreach ($meta_matches_inv[1] as $content) {
            $content_lower = strtolower($content);
            if (strpos($content_lower, 'noindex') !== false || strpos($content_lower, 'none') !== false) {
                $detected = true;
                $reason = sprintf(/* translators: %s: content attribute value */ __('<meta name="robots"> tag (reversed attribute order) with content="%s"', 'rankit-agent-ready'), esc_html($content));
                break;
            }
        }
    }

    $result = [
        'detected' => $detected,
        'reason'   => $detected ? $reason : __('No noindex detected on the home page', 'rankit-agent-ready'),
        'source'   => 'meta_robots_head',
    ];

    set_transient($cache_key, $result, 6 * HOUR_IN_SECONDS);
    return $result;
}

/**
 * ============================================================================
 *  v0.9.991 — Notice critique : meta robots noindex détecté
 * ============================================================================
 *
 * Affiche une notice rouge si la sonde rankagre_detect_homepage_noindex() retourne
 * detected=true. Le déclenchement est passif : la sonde n'est PAS exécutée à
 * chaque chargement admin, mais seulement quand le cache est vide ou après
 * un refresh manuel.
 *
 * Pour éviter de hammer le serveur, on déclenche la sonde uniquement sur la
 * page settings du plugin, et avec cache transient 6h.
 *
 * @since 0.9.991
 */
add_action('admin_notices', function () {
    if (!current_user_can('manage_options')) return;

    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || $screen->id !== 'toplevel_page_rankit-agent-ready') return;

    if (get_transient('rankagre_noindex_notice_dismissed')) return;

    // Force refresh si l'utilisateur clique "Re-tester maintenant" : déclenché par ?rankagre_recheck_noindex=1
    $force = current_user_can('manage_options') && rankagre_flash_take('recheck_noindex');
    $result = rankagre_detect_homepage_noindex($force);

    // Pas de résultat (sonde impossible, ou skippée car autre alerte active) : on n'affiche rien
    if ($result === null) return;
    if (empty($result['detected'])) return;

    $recheck_url = wp_nonce_url(
        admin_url('admin.php?page=rankit-agent-ready&action=rankagre_recheck_noindex_now'),
        'rankagre_recheck_noindex_now'
    );
    $dismiss_url = wp_nonce_url(
        admin_url('admin.php?page=rankit-agent-ready&action=rankagre_dismiss_noindex_notice'),
        'rankagre_dismiss_noindex_notice'
    );
    ?>
    <div class="notice notice-error" style="border-left-color:#d63638;padding:14px 18px">
        <div style="display:flex;align-items:flex-start;gap:14px">
            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#d63638" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink:0;margin-top:1px"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
            <div style="flex-grow:1">
                <p style="margin:0 0 6px;font-size:14px;color:#1d2327;font-weight:600">
                    <?php esc_html_e('<meta name="robots" content="noindex"> tag detected on your home page.', 'rankit-agent-ready'); ?>
                </p>
                <p style="margin:0 0 8px;font-size:13px;color:#50575e;line-height:1.55">
                    <?php
                    /* translators: %s: detected meta tag content, already escaped via esc_html */
                    printf(
                        /* translators: %s: detected meta tag content */
                        esc_html__('Detection: %s', 'rankit-agent-ready'),
                        '<code>' . esc_html($result['reason']) . '</code>'
                    );
                    ?>
                </p>
                <p style="margin:0 0 12px;font-size:13px;color:#50575e;line-height:1.55">
                    <?php
                    echo wp_kses(
                        __('This tag is injected by a plugin, a theme or custom code — not by the WordPress settings (which we already checked). As a result, Claude, ChatGPT, Perplexity, Gemini, Google and Bing are explicitly told not to index your home page. <strong>For bots that respect this signal, it is a dealbreaker.</strong>', 'rankit-agent-ready'),
                        ['strong' => []]
                    );
                    ?>
                </p>
                <p style="margin:0 0 12px;font-size:12px;color:#646970;font-style:italic;line-height:1.5">
                    <?php esc_html_e('Likely causes to investigate: an SEO plugin (Yoast / Rank Math / SEOPress) with a "noindex" toggle checked, a maintenance or custom privacy plugin, the theme\'s functions.php file, or a mu-plugin. Find where the tag is injected and disable the source.', 'rankit-agent-ready'); ?>
                </p>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <a href="<?php echo esc_url($recheck_url); ?>"
                       class="button button-primary"
                       style="display:inline-flex;align-items:center;gap:5px">
                        <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/></svg>
                        <?php esc_html_e('Test again now', 'rankit-agent-ready'); ?>
                    </a>
                    <a href="<?php echo esc_url($dismiss_url); ?>"
                       class="button button-link"
                       style="color:#646970;font-size:12px;text-decoration:underline">
                        <?php esc_html_e('Hide for 7 days', 'rankit-agent-ready'); ?>
                    </a>
                </div>
            </div>
        </div>
    </div>
    <?php
});

/**
 * Handlers pour les actions de la notice noindex.
 * @since 0.9.991
 */
add_action('admin_init', function () {
    if (!current_user_can('manage_options')) return;
    if (!isset($_GET['action']) || !isset($_GET['_wpnonce'])) return;
    if (!isset($_GET['page']) || $_GET['page'] !== 'rankit-agent-ready') return;

    $action = sanitize_text_field(wp_unslash($_GET['action']));
    $nonce  = sanitize_text_field(wp_unslash($_GET['_wpnonce']));

    if ($action === 'rankagre_recheck_noindex_now') {
        if (!wp_verify_nonce($nonce, 'rankagre_recheck_noindex_now')) {
            wp_die(esc_html__('Invalid nonce. Reload the page and try again.', 'rankit-agent-ready'), '', ['response' => 403]);
        }
        // Invalider le cache pour forcer une nouvelle sonde au prochain admin_notices
        delete_transient('rankagre_homepage_noindex_check');
        // Aussi nettoyer le dismiss (si l'utilisateur a dismissé puis veut re-tester)
        delete_transient('rankagre_noindex_notice_dismissed');
        rankagre_flash_set('recheck_noindex');
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }

    if ($action === 'rankagre_dismiss_noindex_notice') {
        if (!wp_verify_nonce($nonce, 'rankagre_dismiss_noindex_notice')) {
            wp_die(esc_html__('Invalid nonce. Reload the page and try again.', 'rankit-agent-ready'), '', ['response' => 403]);
        }
        // Dismiss 7 jours (même logique que maintenance : on attend pas trop)
        set_transient('rankagre_noindex_notice_dismissed', 1, 7 * DAY_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }

    /* v0.9.992 : handler du toggle "Partage actif" du hero membre observatoire.
       Le clic sur ce toggle (avec confirmation window.confirm côté JS) appelle
       cette URL nonce-protégée qui désactive UNIQUEMENT le partage observatoire
       (community_stats_enabled = 0).
       
       Important : ne touche PAS au tracking analytics local (analytics_enabled).
       Cohérent avec le couplage v0.9.986 :
        - décocher le partage ne désactive pas le tracking
        - décocher le tracking force la désactivation du partage (couplage strict serveur)
       
       v0.9.993 : retrait de window.confirm côté client (jugé trop agressif).
       Remplacé par pattern "Gmail undo" : désactivation immédiate + notice
       avec lien "Réactiver" pendant 10s après rechargement de page.
       
       Après l'action, on redirige vers l'onglet Observatoire avec un flag de
       confirmation pour afficher la notice undo. */
    if ($action === 'rankagre_disable_community_sharing') {
        if (!wp_verify_nonce($nonce, 'rankagre_disable_community_sharing')) {
            wp_die(esc_html__('Invalid nonce. Reload the page and try again.', 'rankit-agent-ready'), '', ['response' => 403]);
        }
        $current = get_option(RANKAGRE_OPTION_KEY, []);
        if (!is_array($current)) $current = [];
        $current['community_stats_enabled'] = 0;
        update_option(RANKAGRE_OPTION_KEY, $current);
        /* Redirection vers l'onglet Observatoire pour que l'utilisateur voie le nouvel état.
           v0.9.996 : le fragment #observatory est ESSENTIEL pour que le JS d'activation
           d'onglets reste sur le bon onglet. Le paramètre ?tab=observatory seul ne suffit
           pas car activateTabFromHash() lit window.location.hash, pas les query params. */
        rankagre_flash_set('share_disabled');
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready#observatory'));
        exit;
    }

    /* v0.9.993 : handler de réactivation du partage observatoire ("undo").
       Appelé depuis le lien "Réactiver" de la notice qui s'affiche après une
       désactivation. URL nonce-protégée.
       
       Comme la désactivation, ne touche PAS au tracking analytics. Le tracking
       doit déjà être actif pour que la réactivation du partage soit cohérente
       (sinon le couplage v0.9.986 désactiverait immédiatement le partage à la
       prochaine sauvegarde). On vérifie donc analytics_enabled = 1 par
       précaution ; si ce n'est pas le cas, on le force aussi à 1. */
    if ($action === 'rankagre_reenable_community_sharing') {
        if (!wp_verify_nonce($nonce, 'rankagre_reenable_community_sharing')) {
            wp_die(esc_html__('Invalid nonce. Reload the page and try again.', 'rankit-agent-ready'), '', ['response' => 403]);
        }
        $current = get_option(RANKAGRE_OPTION_KEY, []);
        if (!is_array($current)) $current = [];
        $current['community_stats_enabled'] = 1;
        // Garde-fou : si l'utilisateur a entre-temps désactivé analytics, le
        // couplage strict v0.9.986 désactiverait le partage immédiatement.
        // On force analytics_enabled = 1 pour que la réactivation soit cohérente.
        if (empty($current['analytics_enabled'])) {
            $current['analytics_enabled'] = 1;
        }
        update_option(RANKAGRE_OPTION_KEY, $current);
        /* v0.9.996 : ajout du fragment #observatory pour rester sur le bon onglet. */
        rankagre_flash_set('share_reenabled');
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready#observatory'));
        exit;
    }

    /* v0.9.994 : handler d'activation initiale du partage observatoire.
       Appelé depuis le toggle "Activer le partage" du hero non-membre.
       
       Distinct de rankagre_reenable_community_sharing qui est pour le pattern
       "Gmail undo" (annulation rapide après désactivation). Ici c'est une
       activation initiale ou une réactivation à froid (utilisateur qui
       décide de devenir contributeur depuis la vitrine).
       
       Couplage strict v0.9.986 géré : si tracking inactif, on l'active aussi
       automatiquement et sans demander (l'utilisateur a été prévenu via le
       hint "+ suivi local" affiché à côté du toggle). */
    if ($action === 'rankagre_enable_community_sharing') {
        if (!wp_verify_nonce($nonce, 'rankagre_enable_community_sharing')) {
            wp_die(esc_html__('Invalid nonce. Reload the page and try again.', 'rankit-agent-ready'), '', ['response' => 403]);
        }
        $current = get_option(RANKAGRE_OPTION_KEY, []);
        if (!is_array($current)) $current = [];
        $current['community_stats_enabled'] = 1;
        // Forcer analytics_enabled = 1 pour respecter le couplage strict.
        // L'utilisateur a été prévenu via le hint "+ suivi local" si analytics
        // était inactif (rendu côté serveur dans render_observatory_panel_nonmember).
        if (empty($current['analytics_enabled'])) {
            $current['analytics_enabled'] = 1;
        }
        update_option(RANKAGRE_OPTION_KEY, $current);
        /* v0.9.996 : ajout du fragment #observatory pour rester sur le bon onglet
           après activation (l'utilisateur veut voir son hero membre tout neuf). */
        rankagre_flash_set('share_activated');
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready#observatory'));
        exit;
    }
});

/**
 * v0.9.992 / v0.9.993 : notice informative après désactivation du partage.
 *
 * Pattern "Gmail undo" : pas de message défensif "êtes-vous sûr", mais une
 * notice informative qui explique ce que l'utilisateur perd (médianes
 * communautaires, baromètre des bots émergents, insights vs catégorie) ET
 * propose un lien "Réactiver" pour annuler facilement dans les ~10 secondes.
 *
 * La notice est auto-dismissable (classe WP is-dismissible) ET disparaît
 * automatiquement après 10 secondes via setTimeout JS. L'utilisateur a donc
 * une fenêtre confortable pour cliquer "Réactiver" s'il regrette le clic,
 * sans pression mentale (pas de countdown visible qui stresse).
 *
 * Si le compteur expire sans clic sur "Réactiver", la désactivation est
 * définitive (mais reste réversible par les contrôles normaux dans
 * Configuration → Activité IA).
 *
 * @since 0.9.992
 */
add_action('admin_notices', function () {
    if (!current_user_can('manage_options')) return;
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || $screen->id !== 'toplevel_page_rankit-agent-ready') return;

    // Notice de désactivation : "ce que vous perdez" + lien "Réactiver"
    if (rankagre_flash_take('share_disabled')) {
        $reenable_url = wp_nonce_url(
            admin_url('admin.php?page=rankit-agent-ready&action=rankagre_reenable_community_sharing&tab=observatory'),
            'rankagre_reenable_community_sharing'
        );
        ?>
        <div class="notice notice-info is-dismissible rankagre-share-undo-notice" style="border-left-color:#2271b1">
            <p style="display:flex;align-items:center;gap:16px;flex-wrap:wrap">
                <span style="flex:1;min-width:300px">
                    <strong><?php esc_html_e('Observatory sharing disabled.', 'rankit-agent-ready'); ?></strong>
                    <?php esc_html_e('You lose access to your category\'s medians, the emerging bots barometer and personalized community insights. Your local analytics tracking remains active.', 'rankit-agent-ready'); ?>
                </span>
                <a href="<?php echo esc_url($reenable_url); ?>"
                   class="button button-primary rankagre-share-undo-link">
                    <?php esc_html_e('Re-enable', 'rankit-agent-ready'); ?>
                </a>
            </p>
        </div>
        <?php rankagre_js_open(); ?>
        // Auto-dismiss après 10 secondes (pattern Gmail undo)
        (function(){
            var notice = document.querySelector('.rankagre-share-undo-notice');
            if (!notice) return;
            setTimeout(function() {
                notice.style.transition = 'opacity 0.4s';
                notice.style.opacity = '0';
                setTimeout(function() {
                    if (notice.parentNode) notice.parentNode.removeChild(notice);
                }, 400);
            }, 10000);
        })();
        <?php rankagre_js_close(); ?>
        <?php
        return;
    }

    // Notice de réactivation : "vous êtes de retour"
    if (rankagre_flash_take('share_reenabled')) {
        ?>
        <div class="notice notice-success is-dismissible">
            <p>
                <strong><?php esc_html_e('Observatory sharing re-enabled.', 'rankit-agent-ready'); ?></strong>
                <?php esc_html_e('Welcome back! Your anonymous statistics will be shared with the community again in the next weekly submission.', 'rankit-agent-ready'); ?>
            </p>
        </div>
        <?php
    }

    /* v0.9.994 : notice de bienvenue après activation initiale du partage.
       Distincte de la notice de réactivation (qui suit un undo) : ici on
       accueille un nouveau contributeur et on explique ce qui se passe
       maintenant (premier envoi sous 24h, insights communautaires affichés
       dès le prochain cycle d'agrégation). */
    if (rankagre_flash_take('share_activated')) {
        ?>
        <div class="notice notice-success is-dismissible">
            <p>
                <strong><?php esc_html_e('Welcome to the observatory!', 'rankit-agent-ready'); ?></strong>
                <?php esc_html_e('Your site is now a contributor. Your first anonymous contribution will be sent within 24 hours, and your personalized community insights will appear here after the next aggregation cycle. Thanks for helping the project grow.', 'rankit-agent-ready'); ?>
            </p>
        </div>
        <?php
    }
});

/**
 * ============================================================================
 *  v0.9.990 — Helper : détection de l'état maintenance
 * ============================================================================
 *
 * Détecte si le site est en mode maintenance, deux scénarios couverts :
 *
 *  A. Fichier .maintenance du core WP (généré pendant une update WP qui plante).
 *     Si présent depuis plus de 10 minutes, c'est probablement bloqué.
 *     WordPress retourne un HTTP 503 à tous les visiteurs (y compris bots IA).
 *     Google interprète un 503 prolongé (>3 jours) comme désindexation.
 *
 *  B. Plugin de maintenance tiers ACTIF avec son mode "maintenance ON".
 *     Top 5 des plugins les plus installés :
 *      - SeedProd (coming-soon/coming-soon.php) — 1M+ installs
 *      - WP Maintenance Mode by Designmodo (wp-maintenance-mode/wp-maintenance-mode.php) — 500K+ installs
 *      - LightStart (wp-maintenance/wp-maintenance.php) — 100K+ installs
 *      - CMP (cmp-coming-soon-maintenance/cmp-coming-soon-maintenance.php) — 100K+ installs
 *      - Maintenance by WebFactory (maintenance/maintenance.php) — 100K+ installs
 *
 *     Pour chacun on vérifie : plugin actif + option DB qui indique le mode ON.
 *
 * @since 0.9.990
 * @return array|null Tableau ['type' => 'core|plugin', 'detail' => str, 'plugin_name' => str|null] si détection, null sinon
 */
function rankagre_detect_maintenance_state(): ?array
{
    // === Scénario A : fichier .maintenance du core WP ===
    $core_file = ABSPATH . '.maintenance';
    if (file_exists($core_file) && is_readable($core_file)) {
        $mtime = (int) filemtime($core_file);
        $age = time() - $mtime;
        // Une update normale dure quelques minutes max. 10 minutes = suspect.
        if ($age > 600) {
            return [
                'type'        => 'core',
                'detail'      => sprintf(/* translators: %d: number of minutes */ __('.maintenance file stuck for %d minutes', 'rankit-agent-ready'), (int) ($age / 60)),
                'plugin_name' => null,
            ];
        }
    }

    // === Scénario B : plugin de maintenance tiers actif + en mode ON ===

    /* Mapping des plugins maintenance courants : slug → fonction de check.
       Chaque fonction lit l'option DB du plugin et retourne true si le mode
       maintenance est ACTIVÉ. Les noms d'options sont vérifiés depuis le code
       source de chaque plugin (versions récentes 2024-2026). */
    $maintenance_plugins = [
        // SeedProd (le plus installé : 1M+ installations)
        'coming-soon/coming-soon.php' => [
            'name'  => 'SeedProd',
            'check' => function() {
                // SeedProd stocke son état dans seed_csp4_settings_content['status']
                $opts = get_option('seed_csp4_settings_content');
                if (is_array($opts) && !empty($opts['status'])) {
                    // status = 1 → maintenance, status = 2 → coming soon (les deux servent une landing)
                    $status = (int) $opts['status'];
                    return $status === 1 || $status === 2;
                }
                return false;
            },
        ],
        // WP Maintenance Mode by Designmodo (500K+ installations)
        'wp-maintenance-mode/wp-maintenance-mode.php' => [
            'name'  => 'WP Maintenance Mode',
            'check' => function() {
                // Stocke son état dans wpmm_general_status (array avec 'status' => 'activated'|'deactivated')
                $opts = get_option('wpmm_general');
                if (is_array($opts) && isset($opts['status'])) {
                    return $opts['status'] === 'activated' || $opts['status'] === 1 || $opts['status'] === '1';
                }
                return false;
            },
        ],
        // LightStart (anciennement WP Maintenance) (100K+ installations)
        'wp-maintenance/wp-maintenance.php' => [
            'name'  => 'LightStart',
            'check' => function() {
                // Stocke dans wp-maintenance/options-pages
                $opts = get_option('wp-maintenance');
                if (is_array($opts) && !empty($opts['general']['status'])) {
                    return (bool) $opts['general']['status'];
                }
                return false;
            },
        ],
        // CMP - Coming Soon & Maintenance (100K+ installations)
        'cmp-coming-soon-maintenance/cmp-coming-soon-maintenance.php' => [
            'name'  => 'CMP - Coming Soon & Maintenance',
            'check' => function() {
                // CMP active = niteo_cmp_active
                return (bool) get_option('niteo_cmp_active', false);
            },
        ],
        // Maintenance by WebFactory (100K+ installations)
        'maintenance/maintenance.php' => [
            'name'  => 'Maintenance by WebFactory',
            'check' => function() {
                // Stocke dans webfactory_maintenance avec 'state' => 1
                $opts = get_option('webfactory_maintenance');
                if (is_array($opts) && !empty($opts['state'])) {
                    return (int) $opts['state'] === 1;
                }
                // Variante : option simple
                return (bool) get_option('wf_maintenance_active', false);
            },
        ],
    ];

    foreach ($maintenance_plugins as $plugin_file => $config) {
        if (!rankagre_plugin_is_active($plugin_file)) continue;
        try {
            $is_on = (bool) call_user_func($config['check']);
            if ($is_on) {
                return [
                    'type'        => 'plugin',
                    'detail'      => sprintf('Plugin %s actif en mode maintenance', $config['name']),
                    'plugin_name' => $config['name'],
                ];
            }
        } catch (\Throwable $e) {
            // Si la lecture échoue (option DB malformée), on ignore et continue.
            // Pas la peine de logger : le plugin pourrait juste avoir changé sa structure.
            continue;
        }
    }

    return null;
}

/**
 * ============================================================================
 *  v0.9.990 — Notice critique : site en mode maintenance
 * ============================================================================
 *
 * Affichage en tête des pages Rankit Agent Ready quand rankagre_detect_maintenance_state()
 * retourne un résultat non-null. Notice ROUGE comme blog_public, pour les mêmes
 * raisons : c'est un blocage critique de l'indexation IA.
 *
 * Dismiss persistant 7 jours seulement (vs 30 pour blog_public) : le mode
 * maintenance est censé être TEMPORAIRE, donc on rappelle plus vite si oublié.
 *
 * Pas de bouton "Corriger en un clic" car la résolution dépend du scénario :
 *  - Fichier .maintenance : il faut le supprimer manuellement par FTP/SSH
 *  - Plugin tiers : il faut désactiver le mode dans le plugin (UI différente)
 *
 * @since 0.9.990
 */
add_action('admin_notices', function () {
    if (!current_user_can('manage_options')) return;

    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || $screen->id !== 'toplevel_page_rankit-agent-ready') return;

    if (get_transient('rankagre_maintenance_notice_dismissed')) return;

    $state = rankagre_detect_maintenance_state();
    if ($state === null) return;

    $dismiss_url = wp_nonce_url(
        admin_url('admin.php?page=rankit-agent-ready&action=rankagre_dismiss_maintenance_notice'),
        'rankagre_dismiss_maintenance_notice'
    );
    ?>
    <div class="notice notice-error" style="border-left-color:#d63638;padding:14px 18px">
        <div style="display:flex;align-items:flex-start;gap:14px">
            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#d63638" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink:0;margin-top:1px"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>
            <div style="flex-grow:1">
                <p style="margin:0 0 6px;font-size:14px;color:#1d2327;font-weight:600">
                    <?php esc_html_e('Your site is in maintenance mode.', 'rankit-agent-ready'); ?>
                </p>
                <p style="margin:0 0 8px;font-size:13px;color:#50575e;line-height:1.55">
                    <strong><?php echo esc_html($state['detail']); ?></strong>
                </p>
                <?php if ($state['type'] === 'core') : ?>
                    <p style="margin:0 0 12px;font-size:13px;color:#50575e;line-height:1.55">
                        <?php
                        echo wp_kses(
                            __('WordPress returns an <code>HTTP 503 Service Unavailable</code> to all visitors, including AI bots and search engines. If this lasts more than 3 days, Google and others start deindexing your pages. Likely cause: a WordPress update that crashed midway and left an orphaned <code>.maintenance</code> file at the site root.', 'rankit-agent-ready'),
                            ['code' => []]
                        );
                        ?>
                    </p>
                    <p style="margin:0 0 12px;font-size:12px;color:#646970;font-style:italic;line-height:1.5">
                        <?php
                        echo wp_kses(
                            __('<strong>To fix it</strong>: delete the <code>.maintenance</code> file at the root of your WordPress installation (via FTP, SSH, or your host\'s file manager).', 'rankit-agent-ready'),
                            ['code' => [], 'strong' => []]
                        );
                        ?>
                    </p>
                <?php else : ?>
                    <p style="margin:0 0 12px;font-size:13px;color:#50575e;line-height:1.55">
                        <?php
                        echo wp_kses(
                            __('The maintenance plugin displays a holding page instead of your content. Depending on its configuration, it may return an <code>HTTP 503</code> or an <code>HTTP 200</code> with placeholder content. Either way, AI bots don\'t see your real pages — you are invisible to Claude, ChatGPT, Perplexity and the others.', 'rankit-agent-ready'),
                            ['code' => []]
                        );
                        ?>
                    </p>
                    <p style="margin:0 0 12px;font-size:12px;color:#646970;font-style:italic;line-height:1.5">
                        <?php
                        printf(
                            /* translators: %s: plugin name */
                            esc_html__('To fix it: open the settings of the %s plugin and turn off maintenance mode, or deactivate the plugin entirely if you no longer need it.', 'rankit-agent-ready'),
                            '<strong>' . esc_html($state['plugin_name']) . '</strong>'
                        );
                        ?>
                    </p>
                <?php endif; ?>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <?php if ($state['type'] === 'plugin') : ?>
                        <a href="<?php echo esc_url(admin_url('plugins.php')); ?>"
                           class="button button-primary"
                           style="display:inline-flex;align-items:center;gap:5px;background:#d63638;border-color:#d63638">
                            <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 11a7 7 0 0 1-7 7m0 0a7 7 0 0 1-7-7m7 7v4m0 0H8m4 0h4"/></svg>
                            <?php esc_html_e('Open the plugins list', 'rankit-agent-ready'); ?>
                        </a>
                    <?php endif; ?>
                    <a href="<?php echo esc_url($dismiss_url); ?>"
                       class="button button-link"
                       style="color:#646970;font-size:12px;text-decoration:underline">
                        <?php esc_html_e('I know, I\'m working on it — hide for 7 days', 'rankit-agent-ready'); ?>
                    </a>
                </div>
            </div>
        </div>
    </div>
    <?php
});

/**
 * Handler dismiss notice maintenance.
 * @since 0.9.990
 */
add_action('admin_init', function () {
    if (!current_user_can('manage_options')) return;
    if (!isset($_GET['action']) || !isset($_GET['_wpnonce'])) return;
    if (!isset($_GET['page']) || $_GET['page'] !== 'rankit-agent-ready') return;

    $action = sanitize_text_field(wp_unslash($_GET['action']));
    $nonce  = sanitize_text_field(wp_unslash($_GET['_wpnonce']));

    if ($action === 'rankagre_dismiss_maintenance_notice') {
        if (!wp_verify_nonce($nonce, 'rankagre_dismiss_maintenance_notice')) {
            wp_die(esc_html__('Invalid nonce. Reload the page and try again.', 'rankit-agent-ready'), '', ['response' => 403]);
        }
        // Dismiss 7 jours (plus court que blog_public car maintenance = temporaire)
        set_transient('rankagre_maintenance_notice_dismissed', 1, 7 * DAY_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }
});

/**
 * ============================================================================
 *  v0.9.989 — Notice critique : site non-indexable (blog_public = 0)
 * ============================================================================
 *
 * Détecte si l'option WP `blog_public` est à 0, ce qui correspond à la case
 * cochée "Demander aux moteurs de recherche de ne pas indexer ce site" dans
 * Réglages → Lecture (wp-admin/options-reading.php).
 *
 * Quand cette option est à 0, WordPress :
 *   1. Ajoute <meta name="robots" content="noindex,nofollow"> dans le <head>
 *   2. Génère un robots.txt qui dit Disallow: /
 *   3. Bloque la génération de sitemaps WP
 *   4. Les bots IA (Claude, ChatGPT, Perplexity, etc.) respectent ces signaux
 *
 * Conséquence : le site est complètement invisible pour les LLMs, ce qui est
 * l'opposé de la mission du plugin. C'est typiquement un réglage activé en
 * développement et oublié au passage en production.
 *
 * Affichage : notice ROUGE (notice-error), persistante, en tête de toutes
 * les pages Rankit Agent Ready. Deux actions :
 *   - "Corriger en un clic" : passe blog_public à 1
 *   - "Je l'assume" : pose un transient de dismiss valide 30 jours
 *
 * Si l'utilisateur change blog_public manuellement à 1 plus tard, le dismiss
 * est automatiquement nettoyé (puisque la notice ne s'affiche plus).
 *
 * @since 0.9.989
 */
add_action('admin_notices', function () {
    if (!current_user_can('manage_options')) return;

    // Ciblage : page settings du plugin uniquement
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || $screen->id !== 'toplevel_page_rankit-agent-ready') return;

    // L'option WP standard : blog_public = 0 signifie "demander aux moteurs de ne pas indexer"
    if ((int) get_option('blog_public', 1) !== 0) return;

    // Dismiss persistant : si l'utilisateur a cliqué "Je l'assume" récemment, on respecte
    if (get_transient('rankagre_blog_public_notice_dismissed')) return;

    $fix_url = wp_nonce_url(
        admin_url('admin.php?page=rankit-agent-ready&action=rankagre_fix_blog_public'),
        'rankagre_fix_blog_public'
    );
    $dismiss_url = wp_nonce_url(
        admin_url('admin.php?page=rankit-agent-ready&action=rankagre_dismiss_blog_public_notice'),
        'rankagre_dismiss_blog_public_notice'
    );
    ?>
    <div class="notice notice-error" style="border-left-color:#d63638;padding:14px 18px">
        <div style="display:flex;align-items:flex-start;gap:14px">
            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#d63638" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex-shrink:0;margin-top:1px"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <div style="flex-grow:1">
                <p style="margin:0 0 6px;font-size:14px;color:#1d2327;font-weight:600">
                    <?php esc_html_e('Your site is invisible to AI tools and search engines.', 'rankit-agent-ready'); ?>
                </p>
                <p style="margin:0 0 12px;font-size:13px;color:#50575e;line-height:1.55">
                    <?php
                    echo wp_kses(
                        __('In <strong>Settings → Reading</strong>, the <em>“Discourage search engines from indexing this site”</em> box is checked. WordPress therefore adds <code>noindex,nofollow</code> to all your pages and blocks robots.txt + sitemaps. AI bots (Claude, ChatGPT, Perplexity, Gemini) respect this signal and ignore your site. That\'s the exact opposite of what Rankit Agent Ready does.', 'rankit-agent-ready'),
                        ['strong' => [], 'em' => [], 'code' => []]
                    );
                    ?>
                </p>
                <p style="margin:0 0 12px;font-size:12px;color:#646970;font-style:italic;line-height:1.5">
                    <?php esc_html_e('This option is often enabled during development and then forgotten when going live. If that\'s the case, fix it in one click below. If you really need your site to stay invisible (intranet, public test site), you can hide this message.', 'rankit-agent-ready'); ?>
                </p>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <a href="<?php echo esc_url($fix_url); ?>"
                       class="button button-primary"
                       style="display:inline-flex;align-items:center;gap:5px;background:#d63638;border-color:#d63638">
                        <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                        <?php esc_html_e('Fix in one click (make the site indexable)', 'rankit-agent-ready'); ?>
                    </a>
                    <a href="<?php echo esc_url(admin_url('options-reading.php')); ?>"
                       class="button button-secondary">
                        <?php esc_html_e('Open Settings → Reading', 'rankit-agent-ready'); ?>
                    </a>
                    <a href="<?php echo esc_url($dismiss_url); ?>"
                       class="button button-link"
                       style="color:#646970;font-size:12px;text-decoration:underline">
                        <?php esc_html_e('I\'m aware, hide this message', 'rankit-agent-ready'); ?>
                    </a>
                </div>
            </div>
        </div>
    </div>
    <?php
});

/**
 * Handler des actions GET pour la notice blog_public (fix + dismiss).
 * Sécurité : nonce obligatoire, manage_options requis, redirection avec safe_redirect.
 *
 * @since 0.9.989
 */
add_action('admin_init', function () {
    if (!current_user_can('manage_options')) return;
    if (!isset($_GET['action']) || !isset($_GET['_wpnonce'])) return;
    if (!isset($_GET['page']) || $_GET['page'] !== 'rankit-agent-ready') return;

    $action = sanitize_text_field(wp_unslash($_GET['action']));
    $nonce  = sanitize_text_field(wp_unslash($_GET['_wpnonce']));

    if ($action === 'rankagre_fix_blog_public') {
        if (!wp_verify_nonce($nonce, 'rankagre_fix_blog_public')) {
            wp_die(esc_html__('Invalid nonce. Reload the page and try again.', 'rankit-agent-ready'), '', ['response' => 403]);
        }
        // Bascule blog_public à 1 (= site indexable)
        update_option('blog_public', 1);
        // Nettoyer le transient de dismiss au cas où
        delete_transient('rankagre_blog_public_notice_dismissed');
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready&rankagre_blog_public_fixed=1'));
        exit;
    }

    if ($action === 'rankagre_dismiss_blog_public_notice') {
        if (!wp_verify_nonce($nonce, 'rankagre_dismiss_blog_public_notice')) {
            wp_die(esc_html__('Invalid nonce. Reload the page and try again.', 'rankit-agent-ready'), '', ['response' => 403]);
        }
        // Dismiss persistant 30 jours : si l'utilisateur recoche blog_public=0 ailleurs
        // plus tard, le transient empêchera quand même la notice de revenir pendant 30 jours.
        // C'est volontaire : si l'utilisateur assume vraiment, on ne le re-harcèle pas.
        set_transient('rankagre_blog_public_notice_dismissed', 1, 30 * DAY_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }
});

/**
 * Helper v0.9.941 : calcule un hash court de l'état actuel qui détermine
 * si la notice de désinstallation doit s'afficher. Le hash est utilisé pour
 * détecter si la config a changé depuis le dismiss d'un user, et donc s'il
 * faut ré-afficher la notice (auto-reset).
 *
 * Actuellement le hash dépend uniquement de `delete_data_on_uninstall`, mais
 * la fonction est extensible si on veut ajouter d'autres critères à l'avenir.
 *
 * @param array $settings Le tableau de settings courant.
 * @return string Hash court (10 caractères, dérivé de hash_hmac).
 */
function rankagre_uninstall_notice_state_hash(array $settings): string
{
    $relevant_state = [
        'delete_data_on_uninstall' => !empty($settings['delete_data_on_uninstall']) ? 1 : 0,
    ];
    $serialized = wp_json_encode($relevant_state);
    if ($serialized === false) $serialized = '';
    // wp_hash() (API WordPress, clé propre au site) : un dismiss d'un site A
    // n'est pas valide sur un site B.
    return substr(wp_hash($serialized), 0, 10);
}

/**
 * Handler AJAX v0.9.941 : enregistre le dismiss de la notice de désinstallation
 * pour l'utilisateur courant. Stocké en user_meta avec le hash de la config
 * courante, pour qu'un changement de config force le ré-affichage.
 *
 * Sécurité :
 *  - Capability check : seul un admin (manage_options) peut dismisser
 *  - Nonce check (action 'rankagre_dismiss_uninstall_notice')
 *  - Le hash reçu n'est pas la source de vérité ; on recalcule le hash actuel
 *    côté serveur à partir des settings réels avant de stocker. Empêche
 *    qu'un client malveillant stocke un hash forgé qui matcherait une config
 *    qu'il n'a pas vue.
 */
add_action('wp_ajax_rankagre_dismiss_uninstall_notice', function () {
    // v0.9.943 : wp_die() explicite après wp_send_json_error pour défense-in-depth.
    // Depuis WP 5.6 wp_send_json_error termine déjà via wp_die() implicite, mais le
    // plugin supporte WP 5.0+. Sur les anciennes versions, sans wp_die() explicite,
    // le script continuerait après l'erreur (sans risque réel ici car le flow ne
    // permet pas d'élévation de privilèges, mais propre et explicite).
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['error' => 'forbidden'], 403);
        wp_die();
    }
    check_ajax_referer('rankagre_dismiss_uninstall_notice', '_wpnonce');

    $user_id = get_current_user_id();
    if ($user_id <= 0) {
        wp_send_json_error(['error' => 'no_user'], 400);
        wp_die();
    }

    // Recalcul du hash côté serveur (source de vérité, jamais celui du client)
    $settings = get_option(RANKAGRE_OPTION_KEY, []);
    if (!is_array($settings)) $settings = [];
    $hash = rankagre_uninstall_notice_state_hash($settings);

    update_user_meta($user_id, 'rankagre_dismiss_uninstall_notice', $hash);
    wp_send_json_success(['hash' => $hash]);
});

/**
 * Sanitize tout l'array de settings.
 */
function sanitize_settings($input): array
{
    /* v1.0.0-rc35 : champ miroir « Lien vers wp-agent-ready.com » (Crédits du
       plugin) → écrit show_branding dans rankagre_summarize_settings. Non stocké
       dans rankagre_settings. Absent du POST (ancien formulaire, WP-CLI) : inchangé. */
    if (is_array($input) && array_key_exists('branding_link', $input)) {
        $rankagre_sum = get_option(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY, []);
        if (!is_array($rankagre_sum)) $rankagre_sum = [];
        $rankagre_sum['show_branding'] = !empty($input['branding_link']) ? 1 : 0;
        update_option(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY, $rankagre_sum);
        unset($input['branding_link']);
    }
    if (!is_array($input)) return default_settings();

    $defaults = default_settings();
    $output = [];

    // Booléens (cases à cocher et radios 0/1)
    foreach ([
        'detect_by_user_agent', 'strict_accept', 'md_url_enabled',
        'cache_md_urls', 'emit_vary', 'static_generation',
        'extend_robots_txt', 'hard_break', 'strip_tags',
        'markdown_feed_enabled', 'llms_txt_enabled', 'index_md_files',
        // v0.9.904 : nouveaux endpoints togglables depuis l'admin
        'llms_full_txt_enabled', 'sitemap_md_enabled',
        'credit_html_comment', 'credit_md_footer',
        'analytics_enabled', 'trust_proxy_ip',
        'reader_mode_enabled',
        'delete_data_on_uninstall', // v0.9.94
        'bot_filter_enabled',       // v0.9.98 : master switch du filtrage de robots
        'md_archives_category_enabled', // v0.9.99 : archives md par catégorie
        'md_archives_tag_enabled',      // v0.9.99 : archives md par tag
        'md_archives_author_enabled',   // v0.9.99 : archives md par auteur
        'track_seo_bots',           // v0.9.911 : tracking crawlers SEO opt-in
        'track_scraper_bots',       // v0.9.912 : tracking scrapers commerciaux opt-in
        'track_search_bots',        // v0.9.912 : tracking search engines legit opt-in
        'okf_publish',              // v1.0.0-rc33 : publication OKF /okf/ (opt-in)
        'okf_cache_disabled',       // v1.0.0-rc33 : désactiver le cache disque /okf/
        'okf_publish_metrics',      // 1.0.0 : statistiques IA publiées dans /okf/ (opt-in)
        'agent_search_enabled',     // 1.1.0 : recherche pour les agents (opt-in)
    ] as $key) {
        $output[$key] = !empty($input[$key]) ? 1 : 0;
    }
    /* Réglages /okf/ : modifiés uniquement depuis la page Export OKF (AJAX).
       Absents du formulaire principal, ils gardent alors leur valeur. */
    $existing = get_option('rankagre_settings', []);
    foreach (['okf_publish', 'okf_cache_disabled', 'okf_publish_metrics'] as $key) {
        if (!array_key_exists($key, $input)) {
            $output[$key] = !empty($existing[$key]) ? 1 : 0;
        }
    }

    // Rétention analytics : entier dans liste blanche (0, 7, 30, 90, 365)
    $allowed_retentions = [0, 7, 30, 90, 365];
    $retention = isset($input['analytics_retention_days']) ? (int) $input['analytics_retention_days'] : 30;
    $output['analytics_retention_days'] = in_array($retention, $allowed_retentions, true) ? $retention : 30;

    /* Taux d'échantillonnage analytics (v0.6.6) : pourcentage entier dans liste blanche.
       100 = tous les hits (défaut), 50 = 1 sur 2, 10 = 1 sur 10, 1 = 1 sur 100.
       Stocké en int pour simplicité (plus lisible en BDD/export JSON que des floats).
       La conversion en float pour le filtre apply_filters('analytics_sampling_rate')
       se fait au runtime dans class-analytics.php. */
    $allowed_sampling_rates = [100, 50, 10, 1];
    $sampling = isset($input['analytics_sampling_rate']) ? (int) $input['analytics_sampling_rate'] : 100;
    $output['analytics_sampling_rate'] = in_array($sampling, $allowed_sampling_rates, true) ? $sampling : 100;

    // Post types (multi-select)
    $public_types = array_keys(get_post_types(['public' => true]));
    if (!empty($input['post_types']) && is_array($input['post_types'])) {
        $output['post_types'] = array_values(array_intersect($input['post_types'], $public_types));
    } else {
        $output['post_types'] = $defaults['post_types'];
    }

    /* === v0.9.966 : sanitization des exclusions Markdown ====================
       Chaque liste est un tableau d'int (IDs) ou string (slugs). On filtre
       strictement contre la liste blanche correspondante pour empêcher
       l'injection via POST. */

    // Catégories exclues : array de term IDs existants
    if (!empty($input['excluded_categories']) && is_array($input['excluded_categories'])) {
        $cleaned_cats = array_map('intval', $input['excluded_categories']);
        $cleaned_cats = array_filter($cleaned_cats, function ($id) {
            return $id > 0 && term_exists($id, 'category') !== null;
        });
        $output['excluded_categories'] = array_values(array_unique($cleaned_cats));
    } else {
        $output['excluded_categories'] = [];
    }

    // Tags exclus : array de term IDs existants
    if (!empty($input['excluded_tags']) && is_array($input['excluded_tags'])) {
        $cleaned_tags = array_map('intval', $input['excluded_tags']);
        $cleaned_tags = array_filter($cleaned_tags, function ($id) {
            return $id > 0 && term_exists($id, 'post_tag') !== null;
        });
        $output['excluded_tags'] = array_values(array_unique($cleaned_tags));
    } else {
        $output['excluded_tags'] = [];
    }

    // Auteurs exclus : array de user IDs existants
    if (!empty($input['excluded_authors']) && is_array($input['excluded_authors'])) {
        $cleaned_authors = array_map('intval', $input['excluded_authors']);
        $cleaned_authors = array_filter($cleaned_authors, function ($id) {
            return $id > 0 && get_userdata($id) !== false;
        });
        $output['excluded_authors'] = array_values(array_unique($cleaned_authors));
    } else {
        $output['excluded_authors'] = [];
    }

    // Rôles exclus : array de slugs de rôles WordPress existants
    if (!empty($input['excluded_roles']) && is_array($input['excluded_roles'])) {
        $all_roles = array_keys(wp_roles()->roles);
        $cleaned_roles = array_intersect(
            array_map('sanitize_key', $input['excluded_roles']),
            $all_roles
        );
        $output['excluded_roles'] = array_values(array_unique($cleaned_roles));
    } else {
        $output['excluded_roles'] = [];
    }

    // Post types exclus : array de slugs de CPT public (mais on ne permet jamais
    // d'exclure 'post' et 'page' via cette liste — UX safety, c'est l'usage 99% du
    // temps de Rankit Agent Ready). Si l'admin veut désactiver complètement, il a déjà
    // d'autres toggles pour ça.
    $excludable_post_types = array_diff($public_types, ['post', 'page', 'attachment']);
    if (!empty($input['excluded_post_types']) && is_array($input['excluded_post_types'])) {
        $cleaned_cpts = array_intersect(
            array_map('sanitize_key', $input['excluded_post_types']),
            $excludable_post_types
        );
        $output['excluded_post_types'] = array_values(array_unique($cleaned_cpts));
    } else {
        $output['excluded_post_types'] = [];
    }

    // Comportement quand exclu : enum strict
    $allowed_behaviors = ['404', '410', 'redirect', 'md_short'];
    $behavior_input = isset($input['excluded_behavior']) ? (string) $input['excluded_behavior'] : '404';
    $output['excluded_behavior'] = in_array($behavior_input, $allowed_behaviors, true) ? $behavior_input : '404';

    // Content-Signal search (legacy v0.5.x, gardé pour rétrocompatibilité)
    $search = $input['content_signal_search'] ?? 'yes';
    $output['content_signal_search'] = in_array($search, ['yes', 'no'], true) ? $search : 'yes';

    // Content-Signal ai-train (legacy v0.5.x, gardé pour rétrocompatibilité)
    $train = $input['content_signal_ai_train'] ?? 'no';
    $output['content_signal_ai_train'] = in_array($train, ['yes', 'no'], true) ? $train : 'no';

    // Content-Signal mode v0.6.0 : 4 modes
    // Migration legacy v0.5.x → v0.6.0 : si l'input ne fournit pas content_signal_mode
    // explicitement (cas typique d'un import JSON exporté avant la v0.6.0), on le déduit
    // depuis les anciennes clés content_signal_search / content_signal_ai_train.
    //
    // v0.9.938 : si le toggle global content_signal_enabled est à 0, les radios
    // content_signal_mode sont HTML-disabled dans l'UI (pour empêcher la sélection
    // d'un mode incohérent avec un toggle OFF). Conséquence : la valeur du mode
    // n'est PAS envoyée dans le POST (comportement standard des inputs disabled).
    // Dans ce cas on PRÉSERVE la valeur précédemment stockée en BDD plutôt que de
    // la laisser retomber au défaut, pour que si l'admin réactive le toggle plus
    // tard il retrouve son choix précédent (cf. validation UX option B précédente).
    $valid_modes = ['maximum', 'geo_selective', 'citation_only', 'custom'];
    $is_cs_disabled_in_form = empty($input['content_signal_enabled']);
    $mode_in_input = isset($input['content_signal_mode']) && $input['content_signal_mode'] !== '';

    if (!$mode_in_input && $is_cs_disabled_in_form) {
        // Toggle OFF + mode absent du POST → on préserve l'ancienne valeur en BDD
        $existing_settings = get_option(RANKAGRE_OPTION_KEY, []);
        $preserved_mode = isset($existing_settings['content_signal_mode'])
            ? (string) $existing_settings['content_signal_mode']
            : 'citation_only';
        $output['content_signal_mode'] = in_array($preserved_mode, $valid_modes, true)
            ? $preserved_mode
            : 'citation_only';
    } elseif (!$mode_in_input) {
        // Toggle ON mais mode absent du POST (cas legacy v0.5.x → v0.6.0 import JSON)
        $legacy_search = $output['content_signal_search'] ?? 'yes';
        $legacy_train  = $output['content_signal_ai_train'] ?? 'no';
        if ($legacy_search === 'yes' && $legacy_train === 'yes') {
            $output['content_signal_mode'] = 'maximum';
        } else {
            // search=yes/ai-train=no et search=no retombent tous deux sur citation_only
            // par sécurité (search=no n'a pas d'équivalent strict dans les 4 modes v0.6.0).
            $output['content_signal_mode'] = 'citation_only';
        }
    } else {
        $mode = $input['content_signal_mode'];
        $output['content_signal_mode'] = in_array($mode, $valid_modes, true) ? $mode : 'citation_only';
    }

    /* === ai-input setting (v0.7.2) ===
       Toggle binaire : 'yes' ou 'no'. Toute autre valeur retombe sur 'yes' (le défaut).
       Indépendant de content_signal_mode : la politique ai-input s'applique au wildcard
       quel que soit le mode. */
    $ai_input_input = isset($input['content_signal_ai_input']) ? (string) $input['content_signal_ai_input'] : 'yes';
    $output['content_signal_ai_input'] = ($ai_input_input === 'no') ? 'no' : 'yes';

    /* === Toggle global Content-Signal (v0.9.936, fix v0.9.947) ===
       Setting binaire 0/1 : si 0, aucune directive ni commentaire Content-Signal
       n'est émis dans le robots.txt (virtuel ou physique). Si 1, comportement normal.

       v0.9.947 — Fix du bug "impossible de décocher" :
       Une case à cocher HTML décochée n'envoie RIEN dans le POST. Avant le fix,
       on testait juste array_key_exists('content_signal_enabled', $input) — ce qui
       retournait false quand on décochait → on tombait dans la branche "préserver
       la valeur en BDD" → la valeur 1 restait en BDD → la case se re-cochait
       toute seule.

       Solution : on ajoute un champ caché __content_signal_enabled_present dans
       le formulaire qui contient ce toggle. Sa présence prouve que ce POST inclut
       intentionnellement le toggle. Si le marker est là :
         - case cochée  → content_signal_enabled présent dans POST → 1
         - case décochée → content_signal_enabled absent du POST → 0
       Si le marker est absent : on est dans un autre formulaire qui n'a pas le
       droit de toucher à ce setting → on préserve la valeur en BDD (comportement
       d'avant). */
    $cs_marker_present = !empty($input['__content_signal_enabled_present']);
    if ($cs_marker_present) {
        // Le formulaire contient le toggle : cochée = 1, décochée = 0
        $output['content_signal_enabled'] = !empty($input['content_signal_enabled']) ? 1 : 0;
    } else {
        // Marker absent : on est dans un autre formulaire, préserver la valeur existante
        $existing = get_option(RANKAGRE_OPTION_KEY, []);
        $output['content_signal_enabled'] = isset($existing['content_signal_enabled'])
            ? (int) (bool) $existing['content_signal_enabled']
            : 1;
    }
    // Le marker lui-même n'est pas une vraie option, on le retire de l'output
    unset($output['__content_signal_enabled_present']);

    // Content-Signal par bot v0.6.0 : tableau filtré
    $per_bot_input = $input['content_signal_per_bot'] ?? [];
    $output['content_signal_per_bot'] = [];
    if (is_array($per_bot_input)) {
        $known_bots = function_exists(__NAMESPACE__ . '\\ai_user_agents') ? ai_user_agents() : [];
        $known_bots_lookup = array_flip($known_bots);
        /* Durcissement I4 (v0.6.2) : cap dur à 50 entrées max sur content_signal_per_bot.
           Le filtre array_intersect avec les bots connus protège déjà contre les noms
           inventés (ai_user_agents() est cappé à 200 entrées via I8), mais on garde un
           cap explicite ici pour éviter qu'un POST forgé avec 10 000 entrées n'épuise
           le temps PHP avant le filtrage. Le robots.txt servi aux crawlers n'a de
           toute façon aucune utilité au-delà de quelques dizaines d'entrées. */
        $per_bot_cap = (int) apply_filters('rankagre_content_signal_per_bot_cap', 50);
        $entries_kept = 0;
        foreach ($per_bot_input as $bot_name => $entry) {
            if ($entries_kept >= $per_bot_cap) break;
            // Sanitiser le nom du bot pour éviter toute injection
            $bot_clean = sanitize_text_field((string) $bot_name);
            // Ne garder que les bots connus du plugin
            if (!isset($known_bots_lookup[$bot_clean])) continue;
            if (!is_array($entry)) continue;
            $output['content_signal_per_bot'][$bot_clean] = [
                'search'   => (isset($entry['search'])   && $entry['search']   === 'yes') ? 'yes' : 'no',
                'ai_train' => (isset($entry['ai_train']) && $entry['ai_train'] === 'yes') ? 'yes' : 'no',
            ];
            $entries_kept++;
        }
    }

    // Custom user agents (textarea, 1 par ligne)
    // sanitize_textarea_field : retire toutes les balises HTML, normalise les caractères de contrôle
    // (plus strict que wp_kses_post qui autorise certaines balises HTML alors qu'un User-Agent
    //  est forcément du texte plat).
    $custom = isset($input['custom_user_agents']) ? sanitize_textarea_field($input['custom_user_agents']) : '';
    /* Durcissement I1 (v0.6.2) : whitelist regex stricte ligne par ligne.
       Sans validation, une saisie comme MyBot"\n# RewriteRule etc. est injectée telle
       quelle dans inject_htaccess_rules() qui construit une regex Apache à partir des
       UAs. Un caractère " (guillemet) casse la directive HTTP_USER_AGENT et permet
       d'injecter des règles .htaccess arbitraires (RCE potentielle si l'attaquant a
       déjà accès admin pour ouvrir cette page).
       Whitelist : ASCII alphanumérique + . _ - + / espace, longueur 1-64 chars,
       max 50 lignes. Les lignes invalides sont silencieusement ignorées. */
    $custom_clean_lines = [];
    if ($custom !== '') {
        $custom_lines_cap = (int) apply_filters('rankagre_custom_user_agents_cap', 50);
        $lines = preg_split('/\r\n|\n|\r/', $custom);
        $kept = 0;
        foreach ($lines as $line) {
            if ($kept >= $custom_lines_cap) break;
            $line = trim($line);
            if ($line === '') continue;
            if (strlen($line) > 64) continue;
            // Whitelist stricte : pas de guillemets, pas de \, pas de chars HTML, pas de NUL
            if (!preg_match('/^[A-Za-z0-9._\-+\/ ]+$/', $line)) continue;
            $custom_clean_lines[] = $line;
            $kept++;
        }
    }
    $output['custom_user_agents'] = implode("\n", $custom_clean_lines);

    /* === Bots à bloquer (v0.6.12) ===
       Liste de User-Agent à interdire via "Disallow: /" dans le robots.txt.
       Protection en dur : Googlebot et Bingbot (et leurs variantes) sont silencieusement
       filtrés du résultat même si l'admin les tape. Cette protection ne peut pas être
       contournée par filtre PHP : c'est une garantie absolue pour ne jamais détruire
       le SEO du site par accident.
       Mêmes règles de validation que custom_user_agents (charset strict, longueur max,
       cap sur le nombre de lignes). */
    $blocked = isset($input['blocked_bots']) ? sanitize_textarea_field($input['blocked_bots']) : '';
    $blocked_clean_lines = [];
    $blocked_rejected = []; // Pour message admin si rejet
    if ($blocked !== '') {
        // Liste hardcodée des bots de moteurs de recherche classiques NEVER block
        // Match insensible à la casse et matching par préfixe (Googlebot-Image, etc.)
        $protected_prefixes = [
            'googlebot',
            'bingbot',
            'msnbot',
            'slurp',          // Yahoo legacy
            'duckduckbot',    // Note : DuckDuckBot ≠ DuckAssistBot (qui est un bot IA et bloquable)
            'baiduspider',
            'yandex',
        ];
        $blocked_lines_cap = (int) apply_filters('rankagre_blocked_bots_cap', 50);
        $lines = preg_split('/\r\n|\n|\r/', $blocked);
        $kept = 0;
        foreach ($lines as $line) {
            if ($kept >= $blocked_lines_cap) break;
            $line = trim($line);
            if ($line === '') continue;
            if (strlen($line) > 64) continue;
            // Whitelist stricte : même charset que custom_user_agents
            if (!preg_match('/^[A-Za-z0-9._\-+\/ ]+$/', $line)) continue;

            // Protection en dur : refuse si match un préfixe protégé (insensible à la casse)
            $line_lower = strtolower($line);
            $is_protected = false;
            foreach ($protected_prefixes as $prefix) {
                if (strpos($line_lower, $prefix) === 0) {
                    $is_protected = true;
                    break;
                }
            }
            if ($is_protected) {
                $blocked_rejected[] = $line;
                continue;
            }

            $blocked_clean_lines[] = $line;
            $kept++;
        }

        // Si des bots ont été rejetés, on stocke un transient pour afficher
        // un avis admin au prochain affichage de la page de réglages
        if (!empty($blocked_rejected)) {
            set_transient(
                'rankagre_blocked_bots_rejected',
                $blocked_rejected,
                30 // visible 30 secondes, juste pour l'affichage du redirect post-save
            );
        }
    }
    $output['blocked_bots'] = implode("\n", $blocked_clean_lines);

    /* === Politique d'accès (v0.7.0) ===
       Whitelist stricte des 4 modes valides. Tout autre valeur retombe sur 'maximum'
       (le mode le plus permissif, zéro risque côté SEO). */
    $valid_modes = ['maximum', 'search_only', 'strict', 'custom'];
    $mode_input = isset($input['access_policy_mode']) ? (string) $input['access_policy_mode'] : 'maximum';
    $output['access_policy_mode'] = in_array($mode_input, $valid_modes, true) ? $mode_input : 'maximum';

    /* === v0.9.0 : Content-Signal mode (3 valeurs supportées par la nouvelle UI) ===
       'maximum' (search=yes, ai-train=yes, ai-input=yes)
       'citation_only' (search=yes, ai-train=no, ai-input=yes) - DÉFAUT
       'strict_no_ai' (search=yes, ai-train=no, ai-input=no)
       Pour rétrocompat, on accepte aussi les anciennes valeurs ('geo_selective', 'custom')
       qui restent dans le code mais ne sont plus exposées dans l'UI v0.9.0. */
    $valid_cs_modes = ['maximum', 'citation_only', 'strict_no_ai', 'geo_selective', 'custom'];
    $cs_mode_input = isset($input['content_signal_mode']) ? (string) $input['content_signal_mode'] : 'citation_only';
    $output['content_signal_mode'] = in_array($cs_mode_input, $valid_cs_modes, true) ? $cs_mode_input : 'citation_only';

    /* === v0.9.0 : bot_block_list (liste plate des bots bloqués via cases à cocher) ===
       On filtre strictement :
       - chaque entrée doit être une string
       - longueur entre 1 et 64
       - regex stricte sur le format des User-Agents
       - jamais Googlebot/Bingbot (defense-in-depth, doublé par resolve_access_policy_bots)
       - jamais un bot inconnu de la matrice (évite l'injection de strings arbitraires)
       Si rien n'est coché ou si l'input est invalide, on retourne un tableau vide. */
    $bot_list_input = isset($input['bot_block_list']) ? $input['bot_block_list'] : [];
    if (!is_array($bot_list_input)) $bot_list_input = [];

    $known_bots = [];
    if (function_exists(__NAMESPACE__ . '\\ai_user_agents_categorized')) {
        $catalog = \RankitAgentReady\ai_user_agents_categorized();
        foreach ($catalog as $bot_name => $meta) {
            // Exclure les bots de catégorie 'search' (Googlebot, Bingbot) : jamais bloquables
            if (($meta['category'] ?? '') === 'search') continue;
            $known_bots[] = $bot_name;
        }
    }

    $protected_prefixes = ['googlebot', 'bingbot', 'msnbot', 'slurp', 'duckduckbot', 'baiduspider', 'yandex'];
    $cleaned_block_list = [];
    foreach ($bot_list_input as $bot) {
        if (!is_string($bot)) continue;
        $bot = trim($bot);
        if ($bot === '' || strlen($bot) > 64) continue;
        if (!preg_match('/^[A-Za-z0-9._\-+\/ ]+$/', $bot)) continue;
        // Defense-in-depth runtime
        $bot_lower = strtolower($bot);
        $is_protected = false;
        foreach ($protected_prefixes as $prefix) {
            if (strpos($bot_lower, $prefix) === 0) { $is_protected = true; break; }
        }
        if ($is_protected) continue;
        // Bot doit être dans la liste connue (évite injection de strings arbitraires)
        if (!empty($known_bots) && !in_array($bot, $known_bots, true)) continue;
        $cleaned_block_list[] = $bot;
    }
    $output['bot_block_list'] = array_values(array_unique($cleaned_block_list));

    // Header style
    $style = $input['header_style'] ?? 'atx';
    $output['header_style'] = in_array($style, ['atx', 'setext'], true) ? $style : 'atx';

    // Remove nodes (texte simple)
    /* v0.9.96 : durcissement (F-018, defense-in-depth) :
       - Cap dur à 256 caractères (largement suffisant pour une liste de noms
         de tags HTML séparés par espaces ; les tags HTML standards font 1-15
         chars et il y en a une centaine au total).
       - Whitelist charset stricte : seuls les caractères de noms de tags HTML
         valides (alphanum + tiret pour les custom elements) + espace séparateur.
         Tout autre caractère (guillemet, antislash, < >, etc.) est rejeté en
         bloc, plus strict que sanitize_text_field qui ne fait qu'échapper.
       Risque fermé : un admin compromis aurait pu y mettre 1 Mo de données
       arbitraires (ralentissement du parser HTML→Markdown à chaque conversion,
       voire injection d'une string interprétée en regex DOMDocument). Aucun
       cas d'usage légitime ne nécessite plus que ce cap. */
    $remove = isset($input['remove_nodes']) ? sanitize_text_field($input['remove_nodes']) : 'script style';
    if (strlen($remove) > 256) {
        $remove = substr($remove, 0, 256);
    }
    if (!preg_match('/^[A-Za-z0-9\- ]*$/', $remove)) {
        // Charset invalide : reset au défaut sûr (rejet plutôt que filtrage partiel
        // pour éviter de garder une string corrompue partiellement nettoyée).
        $remove = 'script style';
    }
    $output['remove_nodes'] = $remove;

    // Cache duration
    $duration = isset($input['cache_duration_minutes']) ? (int) $input['cache_duration_minutes'] : 60;
    if ($duration < 1) $duration = 60;
    if ($duration > 10080) $duration = 10080; // Max 1 semaine
    $output['cache_duration_minutes'] = $duration;

    // v0.9.148 : Caches secondaires
    // Même range et même validation que cache_duration_minutes (1 min à 10080 min).
    // Les 4 options pilotent les filtres dév correspondants :
    //  - feed_cache_minutes        → rankagre_feed_cache_duration
    //  - feed_static_ttl_minutes   → rankagre_feed_static_ttl
    //  - llms_txt_cache_minutes    → rankagre_llms_txt_cache_duration
    //  - md_archives_cache_minutes → rankagre_md_archives_cache_duration
    foreach (['feed_cache_minutes', 'feed_static_ttl_minutes', 'llms_txt_cache_minutes', 'md_archives_cache_minutes'] as $cache_key) {
        $val = isset($input[$cache_key]) ? (int) $input[$cache_key] : 60;
        if ($val < 1) $val = 60;
        if ($val > 10080) $val = 10080;
        $output[$cache_key] = $val;
    }

    // === Auto-régénération du .htaccess si nécessaire ===
    // Si l'option index_md_files a changé ET qu'un bloc .htaccess est déjà actif,
    // on régénère automatiquement le bloc pour que le changement prenne effet
    // au niveau Apache (sans demander à l'utilisateur de cliquer un bouton).
    $previous = get_option(RANKAGRE_OPTION_KEY, []);
    $previous_index = (int) ($previous['index_md_files'] ?? 0);
    $new_index = (int) ($output['index_md_files'] ?? 0);

    if ($previous_index !== $new_index) {
        $htaccess_path = rankagre_root_path('.htaccess');
        if (file_exists($htaccess_path) && fs_is_writable($htaccess_path)) {
            $current_htaccess = function_exists(__NAMESPACE__ . '\\safe_read_file') ? safe_read_file($htaccess_path) : null;
            // v0.9.139 : détection précise via rankagre_htaccess_has_main_block().
            // Auparavant un simple strpos donnait un faux positif sur le bloc
            // "Filtrage Robots" (faisait régénérer le bloc principal alors qu'il
            // n'existait pas et écrasait potentiellement le bloc Filtrage).
            $has_main_block = $current_htaccess !== null
                && function_exists(__NAMESPACE__ . '\\rankagre_htaccess_has_main_block')
                && rankagre_htaccess_has_main_block($current_htaccess);
            if ($has_main_block) {
                // Le bloc existe déjà → on le régénère silencieusement avec la nouvelle valeur de index_md_files.
                // On doit d'abord persister $output pour que apply_filters() lise la NOUVELLE valeur,
                // pas l'ancienne. Comme on est dans sanitize_settings (donc avant que update_option
                // n'écrive), on contourne avec un filter override temporaire.
                $bots = function_exists(__NAMESPACE__ . '\\ai_user_agents') ? ai_user_agents() : [];
                if (function_exists(__NAMESPACE__ . '\\inject_htaccess_rules') && !empty($bots)) {
                    $override = function () use ($new_index) { return (bool) $new_index; };
                    add_filter('rankagre_index_md_files', $override, 99);
                    inject_htaccess_rules($bots);
                    remove_filter('rankagre_index_md_files', $override, 99);
                }
            }
        }
    }

    /* === v0.9.98 : Sanitize des settings de filtrage de robots ===========
       Pattern de sanitize cohérent avec le reste du plugin :
        1) Whitelist stricte : on n'accepte QUE les patterns connus dans les
           listes hardcodées (ai_user_agents_categorized, bot_filter_seo_list,
           bot_filter_commercial_list). Toute valeur inconnue est rejetée.
        2) Liste blanche permanente : même si un admin construit une requête
           POST manuellement pour ajouter "Googlebot" à la liste IA bloquée,
           bot_filter_is_whitelisted() le rejette silencieusement.
        3) Patterns custom : sanitize charset + cap longueur + cap nombre +
           rejet whitelist permanente. Cohérent avec le pattern utilisé pour
           custom_user_agents (lignes 765+) et blocked_bots.
       Garde-fous :
        - Cap 50 patterns par catégorie (anti-explosion BDD/regex Apache)
        - Cap 100 chars par pattern (anti-DoS sur match Apache)
        - Whitelist charset [A-Za-z0-9._\-+/ ] uniquement (cohérent avec
          ai_user_agents() qui utilise déjà cette regex)
        - Rejet silencieux des entrées en double (array_unique)
        - Rejet silencieux des entrées matchant la whitelist permanente
       Pas de message d'erreur visible si l'admin tente d'ajouter Googlebot
       en custom : le pattern est juste retiré silencieusement. C'est
       intentionnel pour éviter qu'un attaquant XSS qui réussit à modifier
       le payload puisse détecter le rejet et adapter son attaque. */

    // Helper interne au sanitize : applique le pipeline standard à un array de UAs
    $sanitize_ua_array = function (array $input_array, array $whitelist_keys, int $cap = 50): array {
        $clean = [];
        foreach ($input_array as $ua) {
            if (!is_string($ua)) continue;
            $ua = trim($ua);
            if ($ua === '' || strlen($ua) > 100) continue;
            // Charset whitelist (cohérent avec ai_user_agents())
            if (!preg_match('/^[A-Za-z0-9._\-+\/ ]+$/', $ua)) continue;
            // Doit faire partie de la liste hardcodée correspondante
            if (!in_array($ua, $whitelist_keys, true)) continue;
            // Garde-fou whitelist permanente (defense-in-depth, ne devrait pas
            // arriver si l'UI est bien faite mais on protège contre les POST
            // manipulés)
            if (function_exists(__NAMESPACE__ . '\\bot_filter_is_whitelisted')
                && bot_filter_is_whitelisted($ua)) continue;
            $clean[] = $ua;
        }
        $clean = array_values(array_unique($clean));
        if (count($clean) > $cap) {
            $clean = array_slice($clean, 0, $cap);
        }
        return $clean;
    };

    // Sanitize liste IA bloquée
    if (function_exists(__NAMESPACE__ . '\\ai_user_agents_categorized')) {
        $ai_keys = array_keys(ai_user_agents_categorized());
        $output['bot_filter_ai_blocked'] = $sanitize_ua_array(
            isset($input['bot_filter_ai_blocked']) && is_array($input['bot_filter_ai_blocked'])
                ? $input['bot_filter_ai_blocked'] : [],
            $ai_keys
        );
    } else {
        $output['bot_filter_ai_blocked'] = [];
    }

    // Sanitize liste SEO bloquée
    if (function_exists(__NAMESPACE__ . '\\bot_filter_seo_list')) {
        $seo_keys = array_keys(bot_filter_seo_list());
        $output['bot_filter_seo_blocked'] = $sanitize_ua_array(
            isset($input['bot_filter_seo_blocked']) && is_array($input['bot_filter_seo_blocked'])
                ? $input['bot_filter_seo_blocked'] : [],
            $seo_keys
        );
    } else {
        $output['bot_filter_seo_blocked'] = [];
    }

    // Sanitize liste commerciale bloquée
    if (function_exists(__NAMESPACE__ . '\\bot_filter_commercial_list')) {
        $commercial_keys = array_keys(bot_filter_commercial_list());
        $output['bot_filter_commercial_blocked'] = $sanitize_ua_array(
            isset($input['bot_filter_commercial_blocked']) && is_array($input['bot_filter_commercial_blocked'])
                ? $input['bot_filter_commercial_blocked'] : [],
            $commercial_keys
        );
    } else {
        $output['bot_filter_commercial_blocked'] = [];
    }

    // Sanitize patterns custom (textarea, un par ligne)
    $custom_raw = isset($input['bot_filter_custom_patterns'])
        ? (string) $input['bot_filter_custom_patterns']
        : '';
    // Cap dur initial sur le texte brut (anti-DoS sur le sanitize lui-même)
    if (strlen($custom_raw) > 10000) {
        $custom_raw = substr($custom_raw, 0, 10000);
    }
    $custom_lines = preg_split('/\r\n|\r|\n/', $custom_raw);
    $custom_clean = [];
    foreach ($custom_lines as $line) {
        $line = trim($line);
        if ($line === '' || strlen($line) > 100) continue;
        if (!preg_match('/^[A-Za-z0-9._\-+\/ ]+$/', $line)) continue;
        // Rejet silencieux des patterns whitelistés en permanence
        if (function_exists(__NAMESPACE__ . '\\bot_filter_is_whitelisted')
            && bot_filter_is_whitelisted($line)) continue;
        $custom_clean[] = $line;
    }
    $custom_clean = array_values(array_unique($custom_clean));
    if (count($custom_clean) > 50) {
        $custom_clean = array_slice($custom_clean, 0, 50);
    }
    $output['bot_filter_custom_patterns'] = implode("\n", $custom_clean);

    /* === v0.9.142 : sanitize des options community stats =====================
       - community_stats_enabled : booléen 0/1 (opt-in pour partage anonyme)
       - community_category_hint : valeur dans liste fermée (whitelist stricte) */
    $output['community_stats_enabled'] = !empty($input['community_stats_enabled']) ? 1 : 0;

    $category_allowed = [
        '', 'restaurant', 'blog', 'ecommerce', 'corporate',
        'media', 'portfolio', 'association', 'gov', 'edu', 'other',
    ];
    $category_raw = isset($input['community_category_hint'])
        ? trim((string) $input['community_category_hint'])
        : '';
    $output['community_category_hint'] = in_array($category_raw, $category_allowed, true)
        ? $category_raw
        : '';

    /* === v0.9.986 : Couplage automatique tracking ↔ observatoire ============
       Règle métier : un site ne peut pas être contributeur à l'observatoire
       sans avoir activé le tracking analytics local. Sans tracking, il
       contribuerait des zéros (problème historique : 3 sites sur 5 dans la
       semaine W23 envoyaient du vide).

       Trois cas gérés ici :
        1. L'utilisateur a coché community_stats sans cocher analytics
           → on FORCE analytics_enabled à 1 (couplage ascendant : pour
              contribuer il faut tracker)
        2. L'utilisateur décoche analytics alors que community_stats était
           ON → on décoche community_stats et on pose un transient qui
              affichera la notice persistante (couplage descendant)
        3. L'utilisateur décoche les deux ou laisse tout cohérent → rien à faire

       Le transient 'rankagre_observatory_auto_disabled' est lu par la notice
       admin et affiché en haut de toutes les pages Rankit Agent Ready jusqu'à
       ce que l'utilisateur clique sur "Réactiver" ou "Masquer". */
    $previous_for_coupling = get_option(RANKAGRE_OPTION_KEY, []);
    $was_analytics  = !empty($previous_for_coupling['analytics_enabled'] ?? null);
    $was_community  = !empty($previous_for_coupling['community_stats_enabled'] ?? null);
    $new_analytics  = !empty($output['analytics_enabled']);
    $new_community  = !empty($output['community_stats_enabled']);

    // Cas 1 : on active community_stats mais analytics est OFF → force analytics ON
    if ($new_community && !$new_analytics) {
        $output['analytics_enabled'] = 1;
        $new_analytics = true;
    }

    // Cas 2 : on désactive analytics alors que community_stats était ON
    //         → désactiver aussi community_stats + transient pour notice
    if ($was_community && $was_analytics && !$new_analytics) {
        $output['community_stats_enabled'] = 0;
        set_transient(
            'rankagre_observatory_auto_disabled',
            [
                'timestamp' => time(),
                'reason'    => 'analytics_disabled',
            ],
            14 * DAY_IN_SECONDS // 14 jours max, l'utilisateur peut masquer avant
        );
    }
    // Cas 3 : pas d'incohérence, on laisse en l'état. La notice transient
    //         est conservée si elle existe, jusqu'à clic explicite utilisateur.

    /* === v0.9.98 : Régénération automatique du .htaccess de filtrage =====
       Si le master switch bot_filter_enabled change, OU si une des listes
       change, on régénère le bloc .htaccess séparé. Logique cohérente avec
       celle de index_md_files plus haut dans cette même fonction.
       La régénération est silencieuse : pas de notice admin, pas d'erreur
       affichée, pour éviter de polluer le flux normal de save_settings.
       Si l'inject échoue (permissions, etc.), c'est l'admin qui le verra
       au prochain affichage de la section "Filtrage des robots". */
    $filter_changed = false;
    $tracked_filter_keys = [
        'bot_filter_enabled',
        'bot_filter_ai_blocked',
        'bot_filter_seo_blocked',
        'bot_filter_commercial_blocked',
        'bot_filter_custom_patterns',
    ];
    foreach ($tracked_filter_keys as $key) {
        $prev = $previous[$key] ?? null;
        $new = $output[$key] ?? null;
        if (is_array($prev) && is_array($new)) {
            sort($prev);
            sort($new);
            if ($prev !== $new) { $filter_changed = true; break; }
        } elseif ($prev !== $new) {
            $filter_changed = true; break;
        }
    }
    /* === v0.9.135 : auto-réparation systématique du bloc filtrage =========
       Avant cette version, l'injection n'était déclenchée QUE si l'un des
       5 tracked_filter_keys avait changé depuis l'état précédent. Conséquence
       du bug : si un plugin de cache (LiteSpeed Cache, WP Fastest Cache,
       W3 Total Cache) avait effacé le bloc .htaccess entre deux saves, et
       que l'utilisateur cliquait "Enregistrer la configuration" sans modifier
       les options, $filter_changed restait false → inject jamais appelée →
       bloc jamais restauré. L'utilisateur pouvait cliquer "Enregistrer" 100
       fois sans aucun effet sur le fichier .htaccess.

       Solution : à chaque save settings, vérifier l'état réel du .htaccess
       en complément du diff. Si master switch ON ET bloc absent du fichier
       → forcer l'injection (auto-réparation).

       Comportement préservé pour les autres cas :
        - Diff détecté → inject (comportement existant, inchangé)
        - Master switch OFF → la fonction inject_bot_filter_htaccess gère
          elle-même le retrait du bloc (comportement existant, inchangé)
        - Master switch ON + bloc déjà présent → on rappelle inject quand
          même pour s'assurer que le contenu est à jour (idempotent : la
          fonction interne ne réécrit que si nécessaire). */
    $should_inject_filter = $filter_changed;
    if (!$should_inject_filter && !empty($output['bot_filter_enabled'])) {
        // Pas de diff dans les settings, mais master switch ON.
        // Vérifie si le bloc est absent du .htaccess (cas LiteSpeed effacé).
        $rankagre_htaccess_path_check = rankagre_root_path('.htaccess');
        if (is_file($rankagre_htaccess_path_check) && is_readable($rankagre_htaccess_path_check)) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
            $rankagre_htaccess_current_check = fs_read($rankagre_htaccess_path_check);
            if (!is_string($rankagre_htaccess_current_check)
                || strpos($rankagre_htaccess_current_check, '# BEGIN WP Agent-Ready · Filtrage Robots') === false) {
                $should_inject_filter = true; // auto-réparation
            }
        }
    }
    if ($should_inject_filter
        && function_exists(__NAMESPACE__ . '\\inject_bot_filter_htaccess')) {
        // L'option n'est pas encore écrite à ce stade (le sanitize tourne
        // pendant le filter pre_update_option). On passe explicitement les
        // nouvelles valeurs à la fonction d'injection.
        inject_bot_filter_htaccess($output);
    }

    /* === v0.9.135 : auto-réparation du bloc principal .htaccess ============
       Le bloc principal (MIME types .md, headers HTTP de protection, cache
       exclusions bots IA) est le coeur du plugin : sans lui, Apache sert les
       .md en application/octet-stream et tout casse pour les crawlers IA.

       Avant cette version, ce bloc n'était réinjecté au save settings QUE si
       l'option index_md_files avait changé (cf. logique conditionnelle plus
       haut dans cette fonction). Si LiteSpeed effaçait le bloc et que
       l'utilisateur cliquait "Enregistrer" sans toucher à index_md_files,
       rien ne se passait.

       Auto-réparation : à chaque save settings, on vérifie que le bloc
       principal est présent. Si absent → on l'injecte. Idempotent : si le
       bloc est présent, on ne fait rien (la fonction inject_htaccess_rules
       ne réécrit que si nécessaire de toute façon).

       v0.9.139 : détection précise via rankagre_htaccess_has_main_block(), helper
       partagé avec inject_htaccess_rules() et remove_htaccess_rules(). La regex
       interne `/^# BEGIN WP Agent-Ready\s*$/m` matche le marker seul sur sa
       ligne, excluant tout sous-bloc comme "· Filtrage Robots", "· Directives
       Robots" (ancien historique), ou "· Content-Signal" (très ancien). */
    $rankagre_htaccess_path_main = rankagre_root_path('.htaccess');
    if (is_file($rankagre_htaccess_path_main)
        && is_readable($rankagre_htaccess_path_main)
        && fs_is_writable($rankagre_htaccess_path_main)) {

        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
        $rankagre_htaccess_current_main = fs_read($rankagre_htaccess_path_main);
        $rankagre_has_main_block = is_string($rankagre_htaccess_current_main)
            && function_exists(__NAMESPACE__ . '\\rankagre_htaccess_has_main_block')
            && rankagre_htaccess_has_main_block($rankagre_htaccess_current_main);

        if (!$rankagre_has_main_block
            && function_exists(__NAMESPACE__ . '\\ai_user_agents')
            && function_exists(__NAMESPACE__ . '\\inject_htaccess_rules')) {

            $rankagre_bots_main = ai_user_agents();
            if (!empty($rankagre_bots_main)) {
                inject_htaccess_rules($rankagre_bots_main);
            }
        }
    }

    /* === v0.9.138 : auto-régénération du linkset api-catalog.json au save ===
       Cohérent avec les auto-réparations .htaccess ci-dessus : à chaque save
       settings, on s'assure que le fichier api-catalog.json existe et reflète
       l'état désiré. Idempotent : si le contenu est identique, pas de write. */
    if (function_exists(__NAMESPACE__ . '\\generate_api_catalog_linkset')) {
        /* v0.9.141 : invalider le cache de détection REST API avant régénération.
           Cohérent avec le hook init priority 999. Permet à l'utilisateur de
           forcer une nouvelle détection en re-sauvegardant les settings après
           un changement de config de sécurité externe. */
        delete_transient('rankagre_rest_api_public_check');

        generate_api_catalog_linkset();
    }

    /* === v0.9.99 / v0.9.100 : Flush rewrite rules si une archive Markdown change
       Quand l'admin active/désactive une option md_archives_*_enabled, les
       rewrite rules WordPress doivent être régénérées pour que les nouvelles
       routes /category-{slug}.md, /tag-{slug}.md, /author-{slug}.md soient
       reconnues (ou retirées si désactivation).
       Le flush est déclenché à la prochaine requête via rankagre_flush_rewrites_pending,
       pas en synchrone (flush synchrone dans sanitize peut causer des bugs si
       d'autres plugins s'enregistrent encore après). */
    $archive_keys = ['md_archives_category_enabled', 'md_archives_tag_enabled', 'md_archives_author_enabled'];
    $archive_changed = false;
    foreach ($archive_keys as $key) {
        if (($previous[$key] ?? null) !== ($output[$key] ?? null)) {
            $archive_changed = true;
            break;
        }
    }
    if ($archive_changed) {
        // Marqueur lu au prochain init. Le flush se fait alors proprement.
        update_option('rankagre_flush_rewrites_pending', 1, false);

        // Quand on désactive une archive, les transients deviennent obsolètes :
        // on les vide pour ne pas servir d'ancien cache au cas où l'option
        // est réactivée plus tard avec un autre slug entre-temps.
        global $wpdb;
        \RankitAgentReady\rankagre_bump_cache_gen(); // cache objet persistant
        $like = $wpdb->esc_like('_transient_rankagre_md_archive_') . '%';
        $like_to = $wpdb->esc_like('_transient_timeout_rankagre_md_archive_') . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table or controlled query: no user input reaches the interpolated identifiers; caching/preparation do not apply (write, migration, cleanup, or table-name identifier).
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
            $like,
            $like_to
        ));
    }

    return $output;
}

/**
 * Rendu de la page de réglages.
 */
/**
 * Affiche la notice éditoriale de mise à jour (Pattern Yoast / RankMath).
 *
 * Comportement :
 *  - Affichée uniquement sur la page de réglages du plugin
 *  - Visible jusqu'à dismiss par l'utilisateur (croix ou bouton "Plus tard")
 *  - Le dismiss est mémorisé par version : la notice ne réapparaît pas tant que la version
 *    actuelle est égale à la dernière version vue (option rankagre_last_seen_version)
 *  - À chaque update du plugin, RANKAGRE_VERSION change → la notice réapparaît une fois
 *
 * Le changelog affiché est extrait dynamiquement de readme.txt (premier bloc de version).
 * Si readme.txt est absent ou illisible, un texte générique est affiché.
 *
 * @return void
 */
function render_version_update_notice(): void
{
    $current_version = defined('RANKAGRE_VERSION') ? RANKAGRE_VERSION : '0.0.0';
    $last_seen = get_option('rankagre_last_seen_version', '');

    // Si la version vue par l'utilisateur est la même que l'actuelle, ne rien afficher
    if ($last_seen === $current_version) {
        return;
    }

    // Première installation : marquer comme vue silencieusement (pas de notice "merci d'avoir installé")
    if ($last_seen === '') {
        update_option('rankagre_last_seen_version', $current_version, false);
        return;
    }

    // Extraire le titre du dernier changelog depuis readme.txt
    $changelog_title = '';
    $changelog_intro = '';
    /* v1.0.0-rc39 : l'historique détaillé (FR) vit dans changelog.txt ;
       readme.txt (anglais, format WordPress.org) sert de repli. */
    $readme_path = plugin_dir_path(__FILE__) . 'changelog.txt';
    if (!file_exists($readme_path)) {
        $readme_path = plugin_dir_path(__FILE__) . 'readme.txt';
    }
    /* 1.1.0 : changelog.txt est en français. Pour toute autre langue, on lit
       la première ligne de la version dans readme.txt (anglais), au format
       WordPress.org : « = X.Y.Z = » suivi d'une liste à puces. */
    $rankagre_notice_locale = function_exists('determine_locale') ? determine_locale() : get_locale();
    if (strpos((string) $rankagre_notice_locale, 'fr') !== 0) {
        $readme_path = '';
        $rankagre_readme_en = safe_read_file(plugin_dir_path(__FILE__) . 'readme.txt');
        if (is_string($rankagre_readme_en)
            && preg_match('/^=\s*' . preg_quote($current_version, '/') . '\s*=\s*\n+\*\s*([^\n]+)/m', $rankagre_readme_en, $matches)) {
            $changelog_intro = trim($matches[1]);
        }
    }
    if ($readme_path !== '' && file_exists($readme_path) && is_readable($readme_path)) {
        $readme_content = safe_read_file($readme_path);
        if ($readme_content !== null) {
            // Pattern : = X.Y.Z (date) : Titre =
            // On capture le 1er match (le plus récent du changelog)
            if (preg_match('/^=\s*' . preg_quote($current_version, '/') . '\s*\([^)]+\)\s*:\s*([^=\n]+?)\s*=\s*$/m', $readme_content, $matches)) {
                $changelog_title = trim($matches[1]);
            }
            // Récupérer aussi le 1er paragraphe d'introduction du bloc (entre le titre et la liste à puces)
            $section_pattern = '/^=\s*' . preg_quote($current_version, '/') . '\s*\([^)]+\)\s*:[^=]+=\s*\n\n([^\n]+)/m';
            if (preg_match($section_pattern, $readme_content, $matches)) {
                $changelog_intro = trim($matches[1]);
            }
        }
    }

    // Fallback si parsing échoue
    if ($changelog_title === '') {
        /* translators: %s: dynamic value injected at runtime */
        $changelog_title = sprintf(__('Update to version %s', 'rankit-agent-ready'), $current_version);
    }
    if ($changelog_intro === '') {
        $changelog_intro = __('This new version brings improvements and fixes. See the full changelog for details.', 'rankit-agent-ready');
    }

    // URL pour dismiss : ajouter ?rankagre_dismiss_update_notice=1 + nonce
    $dismiss_url = wp_nonce_url(
        add_query_arg('rankagre_dismiss_update_notice', '1', admin_url('admin.php?page=rankit-agent-ready')),
        'rankagre_dismiss_update_notice'
    );

    // URL changelog : la page Extensions de WordPress avec view-details qui affiche le readme.txt
    $changelog_url = self_admin_url('plugin-install.php?tab=plugin-information&plugin=rankit-agent-ready&section=changelog&TB_iframe=true&width=600&height=550');

    // URL ancre vers Tableau de bord (par défaut on est dessus, mais au cas où)
    $dashboard_url = admin_url('admin.php?page=rankit-agent-ready#dashboard');

    // Comparaison sémantique pour adapter le ton
    // Si majeure (X.0.0) ou mineure (X.Y.0) → "nouvelles fonctionnalités"
    // Si patch (X.Y.Z) → "corrections et améliorations"
    $is_patch = false;
    $last_parts = explode('.', $last_seen);
    $cur_parts = explode('.', $current_version);
    if (count($last_parts) >= 3 && count($cur_parts) >= 3) {
        $is_patch = ($last_parts[0] === $cur_parts[0]) && ($last_parts[1] === $cur_parts[1]);
    }

    ?>
    <div class="rankagre-update-notice">
        <button type="button" class="rankagre-update-notice-close" data-rankagre-href="<?php echo esc_url($dismiss_url); ?>" aria-label="<?php esc_attr_e('Close this notification', 'rankit-agent-ready'); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
        </button>

        <div class="rankagre-update-notice-head">
            <div class="rankagre-update-notice-icon">
                <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:22px;height:22px"><path d="M20 6 9 17l-5-5"/></svg>
            </div>
            <div class="rankagre-update-notice-titles">
                <h3 class="rankagre-update-notice-title">
                    <?php echo esc_html(sprintf(
                        $is_patch
                            /* translators: %s: dynamic value injected at runtime */
                            ? __('Rankit Agent Ready updated to version %s', 'rankit-agent-ready')
                            /* translators: %s: dynamic value injected at runtime */
                            : __('Rankit Agent Ready has been updated to version %s', 'rankit-agent-ready'),
                        $current_version
                    )); ?>
                </h3>
                <p class="rankagre-update-notice-subtitle">
                    <?php echo esc_html(sprintf(
                        /* translators: %s: dynamic value injected at runtime */
                        __('Previously installed version: %s', 'rankit-agent-ready'),
                        $last_seen
                    )); ?>
                </p>
            </div>
        </div>

        <p class="rankagre-update-notice-changelog-title">
            <strong><?php echo esc_html($changelog_title); ?></strong>
        </p>
        <p class="rankagre-update-notice-body">
            <?php echo esc_html($changelog_intro); ?>
        </p>

        <div class="rankagre-update-notice-actions">
            <a href="<?php /* translators: %s: dynamic value injected at runtime */ echo esc_url($changelog_url); ?>" class="thickbox button button-primary rankagre-update-notice-btn-primary" title="<?php echo esc_attr(sprintf(__('Rankit Agent Ready %s changelog', 'rankit-agent-ready'), $current_version)); ?>">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;flex-shrink:0"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M16 13H8"/><path d="M16 17H8"/><path d="M10 9H8"/></svg>
                <?php esc_html_e('View the full changelog', 'rankit-agent-ready'); ?>
            </a>
            <a href="<?php echo esc_url($dashboard_url); ?>" class="button rankagre-update-notice-btn-secondary">
                <?php esc_html_e('Go to the dashboard', 'rankit-agent-ready'); ?>
            </a>
            <a href="<?php echo esc_url($dismiss_url); ?>" class="rankagre-update-notice-btn-link">
                <?php esc_html_e('Later', 'rankit-agent-ready'); ?>
            </a>
        </div>
    </div>
    <?php

    // Charger le JS de Thickbox WordPress pour l'affichage du changelog en lightbox
    add_thickbox();
}

function render_settings_page(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Access denied.', 'rankit-agent-ready'));
    }

    $settings = get_plugin_settings();
    $public_post_types = get_post_types(['public' => true], 'objects');

    // Notice après save (Settings API)
    if (in_array('settings_updated', wp_list_pluck(get_settings_errors(), 'code'), true)) {
        echo '<div class="notice notice-success is-dismissible"><p><strong>' .
             esc_html__('Settings saved.', 'rankit-agent-ready') .
             '</strong></p></div>';
    }

    // Notice après action custom (autoconfig, regen homepage, clean)
    $notice = get_transient('rankagre_admin_notice');
    if (is_array($notice) && !empty($notice['message'])) {
        delete_transient('rankagre_admin_notice');
        $type = in_array($notice['type'] ?? '', ['success', 'error', 'warning', 'info'], true) ? $notice['type'] : 'info';
        $is_html = !empty($notice['is_html']);
        echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible" style="margin-top:12px"><div style="padding:8px 0">';
        echo $is_html ? wp_kses_post($notice['message']) : '<p><strong>' . esc_html($notice['message']) . '</strong></p>';
        echo '</div></div>';
    }

    // Notice de mise à jour version (Pattern B éditorial type Yoast)
    // Affichée uniquement sur la page de réglages du plugin, dismissable par version
    render_version_update_notice();

    ?>
    <div class="wrap rankagre-admin">

        <!-- =========================================================== -->
        <!-- Banner Rankit                                                -->
        <!-- =========================================================== -->
        <div class="rankagre-rankit-banner">
            <div class="rankagre-rankit-banner-logo" style="width:52px;height:52px;flex:0 0 52px">
                <?php /* v1.0.0-rc38 : logo vectoriel (assets/img/logo.svg, net sur
                       tous les écrans). logo.png (176×176) reste fourni en secours. */ ?>
                <img src="<?php echo esc_url(plugins_url('assets/img/logo.svg', __FILE__)); ?>"
                     alt="Rankit Agent Ready"
                     width="44" height="44"
                     style="width:44px;height:44px;display:block"/>
            </div>
            <div class="rankagre-rankit-banner-text">
                <h1 class="rankagre-rankit-banner-title">
                    <?php esc_html_e('Rankit Agent Ready', 'rankit-agent-ready'); ?>
                    <span class="rankagre-rankit-banner-version">v<?php echo esc_html(RANKAGRE_VERSION); ?></span>
                </h1>
                <p class="rankagre-rankit-banner-subtitle">
                    <?php esc_html_e('Cited, controlled, measured: your site, agent ready.', 'rankit-agent-ready'); ?>
                </p>
                <p class="rankagre-rankit-banner-tagline">
                    <em><?php esc_html_e('The LLM-friendly WordPress plugin for ChatGPT, Claude, Gemini, Mistral and Perplexity.', 'rankit-agent-ready'); ?></em>
                </p>
                <p class="rankagre-rankit-banner-donate">
                    <a href="<?php echo esc_url(defined('RANKAGRE_DONATE_URL') ? RANKAGRE_DONATE_URL : 'https://wp-agent-ready.com/donate'); ?>" target="_blank" rel="noopener" class="rankagre-donate-link">
                        <?php echo wp_kses(\RankitAgentReady\icon('coffee', ['size' => 15]), \RankitAgentReady\kses_svg()); ?>
                        <?php esc_html_e('Support us', 'rankit-agent-ready'); ?>
                        <?php echo wp_kses(\RankitAgentReady\icon('arrow-up-right', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                    </a>
                </p>
                <p class="rankagre-rankit-banner-meta">
                    <?php esc_html_e('by', 'rankit-agent-ready'); ?>
                    <a href="https://www.rankit.fr" target="_blank" rel="noopener"><?php esc_html_e('Frédéric Jézégou, Rankit.fr', 'rankit-agent-ready'); ?></a>
                    · <?php esc_html_e('senior SEO/GEO consultant', 'rankit-agent-ready'); ?>
                </p>
            </div>
            <div class="rankagre-rankit-banner-actions">
                <a href="https://wp-agent-ready.com/support" target="_blank" rel="noopener" class="rankagre-btn rankagre-btn-secondary">
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;flex-shrink:0"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                    <?php esc_html_e('Support', 'rankit-agent-ready'); ?>
                </a>
            </div>
        </div>

        <?php
        // ===========================================================
        // v0.9.9 : Encart de divergence robots.txt
        // Déplacé du top de la page vers le panel Configuration, juste
        // avant la section "Politique d'accès" — c'est l'endroit naturel
        // où l'utilisateur règle ses bots et où la divergence est
        // pertinente. Avant, il s'affichait sur tous les onglets, ce qui
        // était trop intrusif sur Tableau de bord, Cache, Tests, etc.
        // ===========================================================
        ?>

        <!-- =========================================================== -->
        <!-- Onglets de navigation                                        -->
        <!-- =========================================================== -->
        <nav class="rankagre-tabs">
            <a href="#dashboard" class="rankagre-tab is-active" data-rankagre-tab="dashboard">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/></svg>
                <?php esc_html_e('Dashboard', 'rankit-agent-ready'); ?>
            </a>
            <a href="#observatory" class="rankagre-tab" data-rankagre-tab="observatory">
                <?php /* v0.9.986 : icône Lucide "telescope", aligné avec la maquette */ ?>
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><path d="m10.065 12.493-6.18 1.318a.934.934 0 0 1-1.108-.702l-.537-2.15a1.07 1.07 0 0 1 .691-1.265l13.504-4.44"/><path d="m13.56 11.747 4.332-.924"/><path d="m16 21-3.105-6.21"/><path d="M16.485 5.94a2 2 0 0 1 1.455-2.425l1.09-.272a1 1 0 0 1 1.212.727l1.515 6.06a1 1 0 0 1-.727 1.213l-1.09.272a2 2 0 0 1-2.425-1.455z"/><path d="m6.158 8.633 1.114 4.456"/><path d="m8 21 3.105-6.21"/><circle cx="12" cy="13" r="2"/></svg>
                <?php esc_html_e('Observatory', 'rankit-agent-ready'); ?>
                <?php
                /* Badge "nouveautés" si transient présent ou si l'utilisateur n'a
                   jamais visité l'onglet. La logique fine est dans render_observatory_panel(). */
                $obs_badge = get_transient('rankagre_observatory_badge_count');
                if (is_numeric($obs_badge) && (int) $obs_badge > 0) :
                    ?>
                    <span style="display:inline-flex;align-items:center;justify-content:center;background:#d63638;color:#fff;font-size:9px;font-weight:700;min-width:16px;height:16px;padding:0 4px;border-radius:8px;margin-left:4px;line-height:1"><?php echo esc_html((int) $obs_badge); ?></span>
                <?php endif; ?>
            </a>
            <a href="#config" class="rankagre-tab" data-rankagre-tab="config">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                <?php esc_html_e('Configuration', 'rankit-agent-ready'); ?>
            </a>
            <a href="#cache" class="rankagre-tab" data-rankagre-tab="cache">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5V19A9 3 0 0 0 21 19V5"/><path d="M3 12A9 3 0 0 0 21 12"/></svg>
                <?php esc_html_e('Cache &amp; Static', 'rankit-agent-ready'); ?>
            </a>
            <a href="#discovery" class="rankagre-tab" data-rankagre-tab="discovery">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><circle cx="12" cy="12" r="10"/><path d="M2 12h20"/><path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"/></svg>
                <?php esc_html_e('AI Discovery', 'rankit-agent-ready'); ?>
            </a>
            <a href="#mcp" class="rankagre-tab" data-rankagre-tab="mcp">
                <?php echo wp_kses(\RankitAgentReady\icon('plug', ['size' => 16]), \RankitAgentReady\kses_svg()); ?>
                <?php esc_html_e('MCP &amp; Agents', 'rankit-agent-ready'); ?>
            </a>
            <a href="#tools" class="rankagre-tab" data-rankagre-tab="tools">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
                <?php esc_html_e('Tests &amp; Tools', 'rankit-agent-ready'); ?>
            </a>
        </nav>

        <!-- =========================================================== -->
        <!-- ONGLET 1 : TABLEAU DE BORD (hors form, lecture seule)        -->
        <!-- =========================================================== -->
        <div class="rankagre-tab-panel" data-rankagre-panel="dashboard" style="padding-top:20px">
            <?php render_dashboard_panel($settings); ?>
        </div><!-- /panel dashboard -->

        <!-- =========================================================== -->
        <!-- ONGLET 2 : OBSERVATOIRE (v0.9.986) — hors form, lecture seule -->
        <!-- =========================================================== -->
        <div class="rankagre-tab-panel" data-rankagre-panel="observatory" style="display:none;padding-top:20px">
            <?php render_observatory_panel($settings); ?>
        </div><!-- /panel observatory -->

        <!-- v0.9.114 : Modales déplacées hors du panel dashboard car elles sont
             déclenchées depuis des boutons situés dans le panel "cache" (Cache &
             Statique). Quand elles étaient à l'intérieur de render_dashboard_panel,
             le panel parent était display:none lors de l'utilisation, ce qui
             masquait visuellement les modales malgré le style.display='flex' posé
             sur leur élément racine (effet en cascade). En les rendant ici, au
             niveau du wrap principal de la page admin, hors de tout panel à
             visibilité conditionnelle, elles fonctionnent quel que soit l'onglet
             actif. -->

        <!-- Modal : Supprimer tous les .md d'articles et de pages (ouverte depuis le panel "cache") -->
        <div id="rankagre-modal-clean" class="rankagre-modal" style="display:none">
            <div class="rankagre-modal-backdrop" data-rankagre-hide="rankagre-modal-clean"></div>
            <div class="rankagre-modal-content">
                <h2 class="rankagre-modal-title">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:20px;height:20px"><path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                    <?php esc_html_e('Delete all post and page .md files', 'rankit-agent-ready'); ?>
                </h2>
                <div class="rankagre-modal-warning">
                    <strong><?php esc_html_e('This action cannot be undone.', 'rankit-agent-ready'); ?></strong>
                    <?php esc_html_e('This will delete all generated Markdown twins of posts and pages from disk.', 'rankit-agent-ready'); ?>
                </div>
                <p class="rankagre-modal-intro"><?php esc_html_e('The following files will be deleted:', 'rankit-agent-ready'); ?></p>
                <ul class="rankagre-modal-list">
                    <li><strong><?php esc_html_e('All post and page .md files', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('Including those generated through batch regeneration', 'rankit-agent-ready'); ?></span></li>
                    <li><strong><?php esc_html_e('The index.md file at the site root', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php
                        /* v0.9.118 : URL réelle du site au lieu de l'ancien placeholder
                           "https://votre-site.com/index.md". home_url('index.md') retourne
                           l'URL complète avec le domaine actif. */
                        /* translators: %s: dynamic value injected at runtime */
                        printf(esc_html__('Served at %s', 'rankit-agent-ready'), esc_html(home_url('index.md')));
                    ?></span></li>
                </ul>
                <p class="rankagre-modal-footnote"><?php esc_html_e('Archive .md files (categories, tags, authors) are NOT affected by this action — use the dedicated buttons in the “WordPress archives” section below.', 'rankit-agent-ready'); ?></p>
                <p class="rankagre-modal-footnote"><?php esc_html_e('Plugin settings remain unchanged. If static generation is enabled, .md files will be regenerated automatically each time a post is saved.', 'rankit-agent-ready'); ?></p>
                <div class="rankagre-modal-actions">
                    <button type="button" class="button" data-rankagre-hide="rankagre-modal-clean"><?php esc_html_e('Cancel', 'rankit-agent-ready'); ?></button>
                    <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_clean'), 'rankagre_clean')); ?>" class="rankagre-btn-reset-confirm">
                        <?php esc_html_e('Confirm and delete', 'rankit-agent-ready'); ?>
                    </a>
                </div>
            </div>
        </div>

        <?php
        /* === v0.9.118 : Modales dédiées pour la suppression des .md d'archives
           (catégories, tags, auteurs)
           Avant 0.9.118 : un simple confirm() JS ("Supprimer tous les fichiers .md
           de ce type ?"), insuffisant pour expliquer la portée de l'action.
           Maintenant : 3 modales stylées sur le même modèle que la modale principale,
           avec un message qui rassure sur le fallback dynamique 0.9.117 (les .md
           continueront à être servis via le fallback même si les fichiers physiques
           sont supprimés, tant que l'archive existe en BDD et que l'option est on).
           Architecture : on conserve l'AJAX existant (rankagre_archives_cleanup côté
           handler) ; la modale remplace juste le confirm() JS. Le bouton « Confirmer
           et supprimer » de chaque modale délègue au JS qui appelle l'AJAX. */
        $rankagre_archive_modal_specs = [
            'category' => [
                'title'    => __('Delete all category .md files', 'rankit-agent-ready'),
                'warning'  => __('This will delete all generated Markdown twins of categories from disk.', 'rankit-agent-ready'),
                'item'     => __('All category .md files', 'rankit-agent-ready'),
                'detail'   => __('Including those generated through batch regeneration', 'rankit-agent-ready'),
                'btn'      => __('Regenerate category .md files', 'rankit-agent-ready'),
            ],
            'tag' => [
                'title'    => __('Delete all tag .md files', 'rankit-agent-ready'),
                'warning'  => __('This will delete all generated Markdown twins of tags from disk.', 'rankit-agent-ready'),
                'item'     => __('All tag .md files', 'rankit-agent-ready'),
                'detail'   => __('Including those generated through batch regeneration', 'rankit-agent-ready'),
                'btn'      => __('Regenerate tag .md files', 'rankit-agent-ready'),
            ],
            'author' => [
                'title'    => __('Delete all author .md files', 'rankit-agent-ready'),
                'warning'  => __('This will delete all generated Markdown twins of authors from disk.', 'rankit-agent-ready'),
                'item'     => __('All author .md files', 'rankit-agent-ready'),
                'detail'   => __('Including those generated through batch regeneration', 'rankit-agent-ready'),
                'btn'      => __('Regenerate author .md files', 'rankit-agent-ready'),
            ],
        ];
        foreach ($rankagre_archive_modal_specs as $rankagre_atype => $rankagre_aspec) :
            $rankagre_modal_id = 'rankagre-modal-clean-archives-' . $rankagre_atype;
        ?>
        <div id="<?php echo esc_attr($rankagre_modal_id); ?>" class="rankagre-modal" style="display:none">
            <div class="rankagre-modal-backdrop" data-rankagre-hide="<?php echo esc_attr($rankagre_modal_id); ?>"></div>
            <div class="rankagre-modal-content">
                <h2 class="rankagre-modal-title">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:20px;height:20px"><path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                    <?php echo esc_html($rankagre_aspec['title']); ?>
                </h2>
                <div class="rankagre-modal-warning">
                    <strong><?php esc_html_e('This action cannot be undone.', 'rankit-agent-ready'); ?></strong>
                    <?php echo esc_html($rankagre_aspec['warning']); ?>
                </div>
                <p class="rankagre-modal-intro"><?php esc_html_e('The following files will be deleted:', 'rankit-agent-ready'); ?></p>
                <ul class="rankagre-modal-list">
                    <li>
                        <strong><?php echo esc_html($rankagre_aspec['item']); ?></strong><br>
                        <span class="rankagre-modal-list-detail"><?php echo esc_html($rankagre_aspec['detail']); ?></span>
                    </li>
                </ul>
                <p class="rankagre-modal-footnote"><?php
                    printf(
                        /* translators: %s: dynamic value injected at runtime */
                        esc_html__('Plugin settings remain unchanged. You can regenerate the files at any time with the “%s” button.', 'rankit-agent-ready'),
                        esc_html($rankagre_aspec['btn'])
                    );
                ?></p>
                <p class="rankagre-modal-footnote"><?php esc_html_e('Note: since v0.9.117, the dynamic fallback stays active. As long as the archive exists in the database and the matching option is enabled, the .md URL will keep returning Markdown generated on the fly, even without a physical file.', 'rankit-agent-ready'); ?></p>
                <div class="rankagre-modal-actions">
                    <button type="button" class="button" data-rankagre-hide="<?php echo esc_attr($rankagre_modal_id); ?>"><?php esc_html_e('Cancel', 'rankit-agent-ready'); ?></button>
                    <button type="button" class="rankagre-btn-reset-confirm rankagre-archive-cleanup-confirm" data-archive-type="<?php echo esc_attr($rankagre_atype); ?>" data-modal-id="<?php echo esc_attr($rankagre_modal_id); ?>">
                        <?php esc_html_e('Confirm and delete', 'rankit-agent-ready'); ?>
                    </button>
                </div>
            </div>
        </div>
        <?php endforeach; ?>

        <!-- Modal : Retirer le bloc .htaccess (ouverte depuis le panel "cache") -->
        <div id="rankagre-modal-remove-htaccess" class="rankagre-modal" style="display:none">
            <div class="rankagre-modal-backdrop" data-rankagre-hide="rankagre-modal-remove-htaccess"></div>
            <div class="rankagre-modal-content">
                <h2 class="rankagre-modal-title">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:20px;height:20px"><path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                    <?php esc_html_e('Remove the .htaccess block', 'rankit-agent-ready'); ?>
                </h2>
                <p class="rankagre-modal-intro"><?php esc_html_e('The .htaccess block managed by the plugin will be removed from the root .htaccess file. Consequences:', 'rankit-agent-ready'); ?></p>
                <ul class="rankagre-modal-list">
                    <li><strong><?php esc_html_e('No more MIME type for .md files', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('Apache will serve .md files as application/octet-stream (forced download)', 'rankit-agent-ready'); ?></span></li>
                    <li><strong><?php esc_html_e('No more Content-Disposition: inline', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('Browsers will download .md files instead of displaying them', 'rankit-agent-ready'); ?></span></li>
                    <li><strong><?php esc_html_e('No more X-Robots-Tag: noindex on static .md files', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('Google may index .md files served directly by Apache (risk of duplicate content)', 'rankit-agent-ready'); ?></span></li>
                    <li><strong><?php esc_html_e('No more cache exclusions for AI bots', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('Requests from ClaudeBot, GPTBot, etc. will receive cached HTML instead of Markdown', 'rankit-agent-ready'); ?></span></li>
                    <li><strong><?php esc_html_e('No more Apache-level RFC 8288 Link headers', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('isitagentready.com score may drop from 100/100 to 83-92/100', 'rankit-agent-ready'); ?></span></li>
                </ul>
                <p class="rankagre-modal-footnote"><?php esc_html_e('Removal is clean: only the lines between the # BEGIN/END WP Agent-Ready markers are deleted. No permanent change is made to .htaccess. You can re-inject it at any time.', 'rankit-agent-ready'); ?></p>
                <div class="rankagre-modal-actions">
                    <button type="button" class="button" data-rankagre-hide="rankagre-modal-remove-htaccess"><?php esc_html_e('Cancel', 'rankit-agent-ready'); ?></button>
                    <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_remove_htaccess'), 'rankagre_remove_htaccess')); ?>" class="rankagre-btn-reset-confirm">
                        <?php esc_html_e('Confirm and remove', 'rankit-agent-ready'); ?>
                    </a>
                </div>
            </div>
        </div>

        <form method="post" action="options.php">
            <?php settings_fields('rankagre_group'); ?>

            <!-- =========================================================== -->
            <!-- ONGLET 2 : CONFIGURATION (Détection + Types + URLs)          -->
            <!-- =========================================================== -->
            <div class="rankagre-tab-panel" data-rankagre-panel="config" style="display:none;padding-top:20px">

            <?php
            /* === v0.9.98 : Pré-cochage depuis le dashboard analytics =========
               Le bouton "Bloquer" du dashboard passe ?rankagre_precheck_ai=BotName
               dans l'URL pour pré-cocher automatiquement ce bot dans la liste
               Crawlers IA de la section Filtrage.
               Sécurité (defense-in-depth) :
                - capability check global déjà fait par WordPress avant d'arriver ici
                  (la page de réglages exige manage_options pour être affichée)
                - sanitize_text_field() en première barrière sur la valeur GET
                - whitelist ai_user_agents() : on ne pré-coche QUE des bots qui
                  existent dans la liste hardcodée. Empêche un attaquant qui aurait
                  réussi à déposer un lien crafté de pré-cocher n'importe quoi
                  (par exemple un bot whitelisté permanent type Googlebot).
                - Vérification supplémentaire bot_filter_is_whitelisted() : refuse
                  de pré-cocher un bot dans la whitelist permanente (Brave, Google,
                  Bing, etc.). Garde-fou si un futur ai_user_agents() est étendu
                  pour inclure des search engines.
                - Le pré-cochage NE persiste PAS en BDD. C'est juste un état UI.
                  L'utilisateur doit cliquer "Enregistrer la configuration" pour
                  appliquer. Donc même si un attaquant arrivait à passer la
                  whitelist, il ne pourrait pas modifier la BDD sans nonce.
               Le résultat est passé au JS via un attribut data- sur le wrapper. */
            $rankagre_precheck_bot = '';
            ?>

            <!-- Section : Détection des crawlers IA -->
            <h2 class="title"><?php esc_html_e('AI crawler detection', 'rankit-agent-ready'); ?></h2>
            <p class="description"><?php esc_html_e('How the plugin recognizes that a request comes from an AI crawler and should receive Markdown instead of HTML.', 'rankit-agent-ready'); ?></p>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Detection methods', 'rankit-agent-ready'); ?></th>
                    <td>
                        <fieldset>
                            <label>
                                <input type="checkbox" disabled checked>
                                <?php esc_html_e('HTTP header', 'rankit-agent-ready'); ?> <code>Accept: text/markdown</code>
                                <span class="description" style="color:#646970"> <?php esc_html_e('(always active, RFC 9110 compliant)', 'rankit-agent-ready'); ?></span>
                            </label><br>
                            <label>
                                <input type="checkbox" disabled checked>
                                <?php esc_html_e('URL suffix', 'rankit-agent-ready'); ?> <code>/your-post.md</code>
                                <span class="description" style="color:#646970"> <?php esc_html_e('(always active when the “.md URLs” option is enabled)', 'rankit-agent-ready'); ?></span>
                                <span class="rankagre-help" data-rankagre-help="md-url-suffix">
                                    <button type="button" class="rankagre-help-trigger" aria-label="<?php esc_attr_e('Learn more about .md URLs', 'rankit-agent-ready'); ?>" aria-expanded="false">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <circle cx="12" cy="12" r="10"></circle>
                                            <path d="M12 16v-4"></path>
                                            <path d="M12 8h.01"></path>
                                        </svg>
                                    </button>
                                    <span class="rankagre-help-popover" role="dialog" aria-label="<?php esc_attr_e('.md URLs: details', 'rankit-agent-ready'); ?>">
                                        <span class="rankagre-help-popover-header">
                                            <span class="rankagre-help-popover-title">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z"></path>
                                                </svg>
                                                <?php esc_html_e('The fastest and most indexable route', 'rankit-agent-ready'); ?>
                                            </span>
                                            <button type="button" class="rankagre-help-close" aria-label="<?php esc_attr_e('Close', 'rankit-agent-ready'); ?>">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <line x1="18" y1="6" x2="6" y2="18"></line>
                                                    <line x1="6" y1="6" x2="18" y2="18"></line>
                                                </svg>
                                            </button>
                                        </span>
                                        <p class="rankagre-help-popover-intro">
                                            <?php
                                            // v0.9.93 : pattern sécurisé wp_kses(sprintf(__())) avec whitelist <code>
                                            // au lieu de printf(esc_html__(), '<code>') qui injectait du HTML brut
                                            // après que esc_html__ ait été appliqué — vecteur XSS si la traduction
                                            // est compromise ou si l'argument %s devient dynamique.
                                            echo wp_kses(
                                                sprintf(
                                                    /* translators: %s: balise <code> contenant ".md" */
                                                    __('Appending %s to a post URL exposes a canonical URL for the Markdown version. This is the standard web convention (the extension indicates the format) and the most efficient on the server side: Apache serves the file directly, without loading PHP or WordPress.', 'rankit-agent-ready'),
                                                    '<code>.md</code>'
                                                ),
                                                ['code' => []]
                                            );
                                            ?>
                                        </p>
                                        <p class="rankagre-help-more-hint">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M9 5l7 7-7 7"></path>
                                            </svg>
                                            <?php esc_html_e('Click for more details', 'rankit-agent-ready'); ?>
                                        </p>

                                        <span class="rankagre-help-perf-grid">
                                            <span class="rankagre-help-perf-card is-good">
                                                <span class="rankagre-help-perf-label">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                        <path d="M20 6 9 17l-5-5"></path>
                                                    </svg>
                                                    <?php esc_html_e('Visitor or non-AI bot traffic', 'rankit-agent-ready'); ?>
                                                </span>
                                                <span class="rankagre-help-perf-value-row">
                                                    <span class="rankagre-help-perf-value">~5 ms</span>
                                                    <span class="rankagre-help-perf-time"><?php esc_html_e('0 SQL, 0 PHP', 'rankit-agent-ready'); ?></span>
                                                </span>
                                                <p class="rankagre-help-perf-desc"><?php esc_html_e('Apache serves the static file. WordPress is never loaded.', 'rankit-agent-ready'); ?></p>
                                            </span>
                                            <span class="rankagre-help-perf-card is-good">
                                                <span class="rankagre-help-perf-label">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                        <path d="M20 6 9 17l-5-5"></path>
                                                    </svg>
                                                    <?php esc_html_e('Recognized AI bot', 'rankit-agent-ready'); ?>
                                                </span>
                                                <span class="rankagre-help-perf-value-row">
                                                    <span class="rankagre-help-perf-value">~50-150 ms</span>
                                                    <span class="rankagre-help-perf-time"><?php esc_html_e('with analytics', 'rankit-agent-ready'); ?></span>
                                                </span>
                                                <p class="rankagre-help-perf-desc"><?php esc_html_e('PHP is loaded to log the hit, then serves the .md file.', 'rankit-agent-ready'); ?></p>
                                            </span>
                                        </span>

                                        <p class="rankagre-help-paths-title"><?php esc_html_e('How AI bots find these URLs', 'rankit-agent-ready'); ?></p>

                                        <span class="rankagre-help-path">
                                            <span class="rankagre-help-path-icon">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                                    <path d="M14 2v6h6"></path>
                                                </svg>
                                            </span>
                                            <span class="rankagre-help-path-text">
                                                <p class="rankagre-help-path-title">
                                                    <?php
                                                    echo wp_kses(
                                                        sprintf(
                                                            /* translators: %s: balise <code> contenant ".md" */
                                                            __('%1$s tag in the HTML %2$s', 'rankit-agent-ready'),
                                                            '<code>&lt;link rel="alternate" type="text/markdown"&gt;</code>',
                                                            '<code>&lt;head&gt;</code>'
                                                        ),
                                                        ['code' => []]
                                                    );
                                                    ?>
                                                </p>
                                                <p class="rankagre-help-path-desc"><?php esc_html_e('When a bot scrapes the HTML version, it discovers the link to the .md file and can follow it next time.', 'rankit-agent-ready'); ?></p>
                                            </span>
                                        </span>

                                        <span class="rankagre-help-path">
                                            <span class="rankagre-help-path-icon">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <path d="M22 12h-4l-3 9L9 3l-3 9H2"></path>
                                                </svg>
                                            </span>
                                            <span class="rankagre-help-path-text">
                                                <p class="rankagre-help-path-title">
                                                    <?php
                                                    echo wp_kses(
                                                        sprintf(
                                                            /* translators: %s: balise <code> contenant le header HTTP */
                                                            __('%s HTTP header (RFC 8288)', 'rankit-agent-ready'),
                                                            '<code>Link: rel="alternate"</code>'
                                                        ),
                                                        ['code' => []]
                                                    );
                                                    ?>
                                                </p>
                                                <p class="rankagre-help-path-desc"><?php esc_html_e('Sent with every HTML response. Bots that parse HTTP headers (without loading the HTML) find the information here.', 'rankit-agent-ready'); ?></p>
                                            </span>
                                        </span>

                                        <span class="rankagre-help-path">
                                            <span class="rankagre-help-path-icon">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                                    <path d="M14 2v6h6"></path>
                                                    <line x1="9" y1="13" x2="15" y2="13"></line>
                                                    <line x1="9" y1="17" x2="15" y2="17"></line>
                                                </svg>
                                            </span>
                                            <span class="rankagre-help-path-text">
                                                <p class="rankagre-help-path-title">
                                                    <?php
                                                    echo wp_kses(
                                                        sprintf(
                                                            /* translators: %s: balise <code> contenant le nom du fichier llms.txt */
                                                            __('%s file at the site root', 'rankit-agent-ready'),
                                                            '<code>/llms.txt</code>'
                                                        ),
                                                        ['code' => []]
                                                    );
                                                    ?>
                                                </p>
                                                <p class="rankagre-help-path-desc"><?php esc_html_e('llmstxt.org standard: a Markdown index listing every post directly as .md. Modern AI bots check this file first.', 'rankit-agent-ready'); ?></p>
                                            </span>
                                        </span>

                                        <span class="rankagre-help-footer">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <circle cx="12" cy="12" r="10"></circle>
                                                <path d="M12 16v-4"></path>
                                                <path d="M12 8h.01"></path>
                                            </svg>
                                            <span><?php esc_html_e('For this route to work, the .md twin file must exist on disk. It is generated automatically each time a post is saved. If your posts existed before the plugin was installed, run “Regenerate .md files” in the Cache & Static tab.', 'rankit-agent-ready'); ?></span>
                                        </span>
                                    </span>
                                </span>
                            </label><br>
                            <label>
                                <input type="checkbox" disabled checked>
                                <?php esc_html_e('Query parameter', 'rankit-agent-ready'); ?> <code>?format=markdown</code>
                                <span class="description" style="color:#646970"> <?php esc_html_e('(always active, handy for sharing from a browser)', 'rankit-agent-ready'); ?></span>
                                <span class="rankagre-help" data-rankagre-help="query-format">
                                    <button type="button" class="rankagre-help-trigger" aria-label="<?php esc_attr_e('Learn more about the ?format=markdown parameter', 'rankit-agent-ready'); ?>" aria-expanded="false">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <circle cx="12" cy="12" r="10"></circle>
                                            <path d="M12 16v-4"></path>
                                            <path d="M12 8h.01"></path>
                                        </svg>
                                    </button>
                                    <span class="rankagre-help-popover" role="dialog" aria-label="<?php esc_attr_e('?format=markdown: details', 'rankit-agent-ready'); ?>">
                                        <span class="rankagre-help-popover-header">
                                            <span class="rankagre-help-popover-title">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <circle cx="11" cy="11" r="8"></circle>
                                                    <path d="m21 21-4.3-4.3"></path>
                                                </svg>
                                                <?php esc_html_e('Why this URL exists', 'rankit-agent-ready'); ?>
                                            </span>
                                            <button type="button" class="rankagre-help-close" aria-label="<?php esc_attr_e('Close', 'rankit-agent-ready'); ?>">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <line x1="18" y1="6" x2="6" y2="18"></line>
                                                    <line x1="6" y1="6" x2="18" y2="18"></line>
                                                </svg>
                                            </button>
                                        </span>
                                        <p class="rankagre-help-popover-intro">
                                            <?php
                                            echo wp_kses(
                                                sprintf(
                                                    /* translators: %s: balise <code> contenant ".md" */
                                                    __('This query string is mainly for humans who want to view, share or test the Markdown version without guessing the %s URL. It is a manual-use route, not a primary channel for AI traffic.', 'rankit-agent-ready'),
                                                    '<code>.md</code>'
                                                ),
                                                ['code' => []]
                                            );
                                            ?>
                                        </p>
                                        <p class="rankagre-help-more-hint">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M9 5l7 7-7 7"></path>
                                            </svg>
                                            <?php esc_html_e('Click for more details', 'rankit-agent-ready'); ?>
                                        </p>

                                        <p class="rankagre-help-paths-title"><?php esc_html_e('Typical use cases', 'rankit-agent-ready'); ?></p>

                                        <span class="rankagre-help-path">
                                            <span class="rankagre-help-path-icon">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path>
                                                </svg>
                                            </span>
                                            <span class="rankagre-help-path-text">
                                                <p class="rankagre-help-path-title"><?php esc_html_e('Sharing on Slack, Discord, email', 'rankit-agent-ready'); ?></p>
                                                <p class="rankagre-help-path-desc"><?php esc_html_e('The .md suffix can be truncated or misread by some clients. The query string works everywhere.', 'rankit-agent-ready'); ?></p>
                                            </span>
                                        </span>

                                        <span class="rankagre-help-path">
                                            <span class="rankagre-help-path-icon">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <polyline points="16 18 22 12 16 6"></polyline>
                                                    <polyline points="8 6 2 12 8 18"></polyline>
                                                </svg>
                                            </span>
                                            <span class="rankagre-help-path-text">
                                                <p class="rankagre-help-path-title"><?php esc_html_e('Quick testing or debugging', 'rankit-agent-ready'); ?></p>
                                                <p class="rankagre-help-path-desc"><?php esc_html_e('Adding ?format=markdown to an existing URL lets you instantly compare the HTML version with the Markdown version served to AI.', 'rankit-agent-ready'); ?></p>
                                            </span>
                                        </span>

                                        <span class="rankagre-help-path">
                                            <span class="rankagre-help-path-icon">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <circle cx="12" cy="12" r="10"></circle>
                                                    <path d="M12 6v6l4 2"></path>
                                                </svg>
                                            </span>
                                            <span class="rankagre-help-path-text">
                                                <p class="rankagre-help-path-title"><?php esc_html_e('Reading by a human who prefers Markdown', 'rankit-agent-ready'); ?></p>
                                                <p class="rankagre-help-path-desc"><?php esc_html_e('Some readers (developers, technical writers) find Markdown easier to read than the HTML rendered by the theme.', 'rankit-agent-ready'); ?></p>
                                            </span>
                                        </span>

                                        <p class="rankagre-help-paths-title" style="margin-top:14px"><?php esc_html_e('Performance', 'rankit-agent-ready'); ?></p>

                                        <span class="rankagre-help-path is-current">
                                            <span class="rankagre-help-path-icon">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z"></path>
                                                </svg>
                                            </span>
                                            <span class="rankagre-help-path-text">
                                                <p class="rankagre-help-path-title"><?php esc_html_e('The static .md file is served as is if it exists', 'rankit-agent-ready'); ?></p>
                                                <p class="rankagre-help-path-desc"><?php esc_html_e('No on-the-fly regeneration: the plugin reads the .md twin generated on save_post or through batch generation directly. Same optimization as for the other access routes.', 'rankit-agent-ready'); ?></p>
                                            </span>
                                        </span>

                                        <span class="rankagre-help-footer">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <circle cx="12" cy="12" r="10"></circle>
                                                <path d="M12 16v-4"></path>
                                                <path d="M12 8h.01"></path>
                                            </svg>
                                            <span><?php esc_html_e('This route cannot be disabled because it consumes nothing when nobody uses it. The checkbox is checked and grayed out as a reminder.', 'rankit-agent-ready'); ?></span>
                                        </span>
                                    </span>
                                </span>
                            </label><br>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[detect_by_user_agent]" value="1" <?php checked($settings['detect_by_user_agent'], 1); ?>>
                                <?php esc_html_e('User-Agent detection', 'rankit-agent-ready'); ?>
                                <span class="description" style="color:#646970"> <?php esc_html_e('(safety net for bots that do not send Accept: text/markdown)', 'rankit-agent-ready'); ?></span>
                                <span class="rankagre-help" data-rankagre-help="ua-detection">
                                    <button type="button" class="rankagre-help-trigger" aria-label="<?php esc_attr_e('Learn more about User-Agent detection', 'rankit-agent-ready'); ?>" aria-expanded="false">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <circle cx="12" cy="12" r="10"></circle>
                                            <path d="M12 16v-4"></path>
                                            <path d="M12 8h.01"></path>
                                        </svg>
                                    </button>
                                    <span class="rankagre-help-popover" role="dialog" aria-label="<?php esc_attr_e('User-Agent detection: details', 'rankit-agent-ready'); ?>">
                                        <span class="rankagre-help-popover-header">
                                            <span class="rankagre-help-popover-title">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z"></path>
                                                </svg>
                                                <?php esc_html_e('Why this option matters', 'rankit-agent-ready'); ?>
                                            </span>
                                            <button type="button" class="rankagre-help-close" aria-label="<?php esc_attr_e('Close', 'rankit-agent-ready'); ?>">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <line x1="18" y1="6" x2="6" y2="18"></line>
                                                    <line x1="6" y1="6" x2="18" y2="18"></line>
                                                </svg>
                                            </button>
                                        </span>
                                        <p class="rankagre-help-popover-intro">
                                            <?php
                                            echo wp_kses(
                                                sprintf(
                                                    /* translators: %s: balise <code> contenant ".md" */
                                                    __('When an AI crawler is recognized, the plugin serves it the clean %s file directly instead of the full HTML page. Benefits: cleaner content for the AI, bandwidth divided by 10 to 30, and less server load if no page cache is installed.', 'rankit-agent-ready'),
                                                    '<code>.md</code>'
                                                ),
                                                ['code' => []]
                                            );
                                            ?>
                                        </p>
                                        <p class="rankagre-help-more-hint">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M9 5l7 7-7 7"></path>
                                            </svg>
                                            <?php esc_html_e('Click for more details', 'rankit-agent-ready'); ?>
                                        </p>
                                        <span class="rankagre-help-perf-grid">
                                            <span class="rankagre-help-perf-card is-good">
                                                <span class="rankagre-help-perf-label">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                        <path d="M20 6 9 17l-5-5"></path>
                                                    </svg>
                                                    <?php esc_html_e('With detection', 'rankit-agent-ready'); ?>
                                                </span>
                                                <span class="rankagre-help-perf-value-row">
                                                    <span class="rankagre-help-perf-value">5-30 Ko</span>
                                                    <span class="rankagre-help-perf-time">~5-15 ms</span>
                                                </span>
                                                <p class="rankagre-help-perf-desc"><?php esc_html_e('Clean Markdown. No menus, scripts or trackers. Served as is.', 'rankit-agent-ready'); ?></p>
                                            </span>
                                            <span class="rankagre-help-perf-card is-warn">
                                                <span class="rankagre-help-perf-label">
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                        <circle cx="12" cy="12" r="10"></circle>
                                                        <line x1="12" y1="8" x2="12" y2="12"></line>
                                                        <line x1="12" y1="16" x2="12.01" y2="16"></line>
                                                    </svg>
                                                    <?php esc_html_e('Without detection', 'rankit-agent-ready'); ?>
                                                </span>
                                                <span class="rankagre-help-perf-value-row">
                                                    <span class="rankagre-help-perf-value">200-800 Ko</span>
                                                    <span class="rankagre-help-perf-time"><?php esc_html_e('~5-20 ms (cached) / ~150-500 ms (uncached)', 'rankit-agent-ready'); ?></span>
                                                </span>
                                                <p class="rankagre-help-perf-desc"><?php esc_html_e('Full HTML page. The bot has to guess the useful content.', 'rankit-agent-ready'); ?></p>
                                            </span>
                                        </span>
                                        <p class="rankagre-help-paths-title"><?php esc_html_e('How an AI bot reaches the Markdown version', 'rankit-agent-ready'); ?></p>
                                        <span class="rankagre-help-path">
                                            <span class="rankagre-help-path-icon">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                                    <path d="M14 2v6h6"></path>
                                                </svg>
                                            </span>
                                            <span class="rankagre-help-path-text">
                                                <p class="rankagre-help-path-title">
                                                    <?php
                                                    echo wp_kses(
                                                        sprintf(
                                                            /* translators: %s: balise <code> contenant ".md" */
                                                            __('It requests the %s URL directly', 'rankit-agent-ready'),
                                                            '<code>.md</code>'
                                                        ),
                                                        ['code' => []]
                                                    );
                                                    ?>
                                                </p>
                                                <p class="rankagre-help-path-desc"><?php esc_html_e('Fastest case. Apache serves the file without loading WordPress.', 'rankit-agent-ready'); ?></p>
                                            </span>
                                        </span>
                                        <span class="rankagre-help-path">
                                            <span class="rankagre-help-path-icon">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <path d="M22 12h-4l-3 9L9 3l-3 9H2"></path>
                                                </svg>
                                            </span>
                                            <span class="rankagre-help-path-text">
                                                <p class="rankagre-help-path-title">
                                                    <?php
                                                    echo wp_kses(
                                                        sprintf(
                                                            /* translators: %s: balise <code> contenant l'en-tête HTTP Accept */
                                                            __('It sends the %s HTTP header', 'rankit-agent-ready'),
                                                            '<code>Accept: text/markdown</code>'
                                                        ),
                                                        ['code' => []]
                                                    );
                                                    ?>
                                                </p>
                                                <p class="rankagre-help-path-desc"><?php esc_html_e('Standard HTTP negotiation. The plugin serves the .md content at the same URL.', 'rankit-agent-ready'); ?></p>
                                            </span>
                                        </span>
                                        <span class="rankagre-help-path is-current">
                                            <span class="rankagre-help-path-icon">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
                                                </svg>
                                            </span>
                                            <span class="rankagre-help-path-text">
                                                <p class="rankagre-help-path-title"><?php esc_html_e('It has a recognized User-Agent (this option)', 'rankit-agent-ready'); ?></p>
                                                <p class="rankagre-help-path-desc"><?php esc_html_e('Safety net for the 23 known AI bots (ClaudeBot, GPTBot, PerplexityBot, etc.) that support neither .md URLs nor the Accept header.', 'rankit-agent-ready'); ?></p>
                                            </span>
                                        </span>
                                        <span class="rankagre-help-footer">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <circle cx="12" cy="12" r="10"></circle>
                                                <path d="M12 16v-4"></path>
                                                <path d="M12 8h.01"></path>
                                            </svg>
                                            <span><?php esc_html_e('If you already use a page cache (WP Rocket, LiteSpeed, WP Fastest Cache), the HTML served is cached and therefore fast too. The real gain is then the quality of the content the AI receives, and bandwidth.', 'rankit-agent-ready'); ?></span>
                                        </span>
                                    </span>
                                </span>
                            </label>
                        </fieldset>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="custom_user_agents"><?php esc_html_e('Additional AI User-Agents', 'rankit-agent-ready'); ?></label></th>
                    <td>
                        <textarea
                            id="custom_user_agents"
                            name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[custom_user_agents]"
                            rows="4"
                            cols="60"
                            class="large-text code"
                            placeholder="Qwen-Bot&#10;BaichuanBot&#10;My-Custom-Crawler"
                        ><?php echo esc_textarea($settings['custom_user_agents']); ?></textarea>
                        <p class="description"><?php
                            /* v1.0.0-rc37 : nombre calculé (était codé en dur « 32 »). */
                            echo esc_html(sprintf(
                                /* translators: %d: nombre de bots IA reconnus par défaut */
                                __('One User-Agent name per line. These names are added to the default list (%d recognized AI bots: GPTBot, ClaudeBot, PerplexityBot, etc. — see the table below).', 'rankit-agent-ready'),
                                count(ai_user_agents())
                            ));
                        ?></p>
                    </td>
                </tr>
                <?php /* v0.9.0 : Politique d'accès - emplacement nouvelle UI (insérée juste après) */ ?>
                <?php
                /* ============================================================
                 * v0.9.0 : 2 sections Indication Content-Signal + Politique d'accès
                 * ============================================================
                 *
                 * Ces 2 sections remplacent l'ancien sélecteur de mode unique qui
                 * mélangeait Content-Signal (déclaratif, expérimental) avec la
                 * politique d'accès (Disallow, RFC 9309).
                 *
                 * Section 1 - Indication Content-Signal : modes radio (maximum, citation_only, strict)
                 *   pour la déclaration d'intention dans le bloc Content-Signal du robots.txt.
                 *
                 * Section 2 - Politique d'accès : checkboxes individuelles par bot reconnu, avec
                 *   indicateurs visuels cadenas ouvert (autorisé) / cadenas fermé (bloqué).
                 *   Stocke la liste plate dans rankagre_settings.bot_block_list (v0.9.0).
                 *   Googlebot et Bingbot sont protégés en dur (jamais bloquables).
                 */
                $cs_mode = $settings['content_signal_mode'] ?? 'citation_only';
                if (!in_array($cs_mode, ['maximum', 'citation_only', 'strict_no_ai'], true)) $cs_mode = 'citation_only';

                // v0.9.936 : toggle global d'émission de la directive Content-Signal.
                // 1 = directive émise (défaut), 0 = aucune directive dans le robots.txt.
                $cs_enabled = !empty($settings['content_signal_enabled']) ? 1 : 0;
                // Compat : si la clé n'existe pas du tout (sites pré-v0.9.936), default = 1
                if (!isset($settings['content_signal_enabled'])) {
                    $cs_enabled = 1;
                }

                $bot_block_list = isset($settings['bot_block_list']) && is_array($settings['bot_block_list'])
                    ? $settings['bot_block_list']
                    : [];

                $catalog = function_exists(__NAMESPACE__ . '\\ai_user_agents_categorized')
                    ? \RankitAgentReady\ai_user_agents_categorized()
                    : [];

                // Compteurs par catégorie
                $count_blocked_total = 0;
                $count_total_blockable = 0;
                foreach ($catalog as $bot_name => $meta) {
                    if (($meta['category'] ?? '') === 'search') continue;
                    $count_total_blockable++;
                    if (in_array($bot_name, $bot_block_list, true)) $count_blocked_total++;
                }

                // Labels de catégorie (utilisés dans le rendu)
                $category_labels = [
                    'training'     => __('AI training', 'rankit-agent-ready'),
                    'rag'          => __('Real-time RAG citation', 'rankit-agent-ready'),
                    'hybrid'       => __('Hybrid (training + RAG)', 'rankit-agent-ready'),
                    'user-request' => __('User request (triggered by a human)', 'rankit-agent-ready'),
                    'search'       => __('Search engines — protected', 'rankit-agent-ready'),
                ];
                $category_icons = [
                    'training'     => 'box',
                    'rag'          => 'search',
                    'hybrid'       => 'cpu',
                    'user-request' => 'heart',
                    'search'       => 'shield',
                ];
                // Ordre pédagogique : entraînement (le plus à risque) → RAG → hybrid → user-request (le plus légitime) → search (protégé)
                $category_order = ['training', 'rag', 'hybrid', 'user-request', 'search'];
                ?>
                </tbody></table>

                <!-- ============================================================ -->
                <!-- SECTION 1 : INDICATION CONTENT-SIGNAL                       -->
                <!-- ============================================================ -->
                <div class="rankagre-cs-section">
                    <h2 class="rankagre-cs-title">
                        <?php echo wp_kses(\RankitAgentReady\icon('lightbulb', ['size' => 18]), \RankitAgentReady\kses_svg()); ?>
                        <?php esc_html_e('Content-Signal indication', 'rankit-agent-ready'); ?>
                        <span class="rankagre-cs-badge rankagre-cs-badge-experimental">
                            <?php echo wp_kses(\RankitAgentReady\icon('flag', ['size' => 11]), \RankitAgentReady\kses_svg()); ?>
                            <?php esc_html_e('experimental', 'rankit-agent-ready'); ?>
                        </span>
                    </h2>
                    <p class="rankagre-cs-lead">
                        <?php esc_html_e('Statement of intent emitted in robots.txt as a Content-Signal directive. Tells AI bots which uses of your content you allow.', 'rankit-agent-ready'); ?>
                    </p>

                    <div class="rankagre-cs-note">
                        <?php echo wp_kses(\RankitAgentReady\icon('info', ['size' => 16]), \RankitAgentReady\kses_svg()); ?>
                        <span>
                            <strong><?php esc_html_e('Good to know:', 'rankit-agent-ready'); ?></strong>
                            <?php esc_html_e('Content-Signal is a convention proposed by Cloudflare and being standardized at the IETF (AIPREF working group). It is purely', 'rankit-agent-ready'); ?>
                            <strong><?php esc_html_e('declarative', 'rankit-agent-ready'); ?></strong><?php esc_html_e('; bots are under no obligation to respect it. For actual blocking, use the “Access policy” below.', 'rankit-agent-ready'); ?>
                        </span>
                    </div>

                    <!-- v0.9.936 : Toggle global d'émission de la directive Content-Signal -->
                    <div class="rankagre-cs-toggle">
                        <?php
                        /* v0.9.947 : champ caché "marker" qui prouve que ce formulaire inclut
                           le toggle content_signal_enabled. Sans ce marker, une case décochée
                           n'envoie strictement rien dans le POST (comportement HTML standard),
                           ce qui rendait impossible de désactiver le toggle (la sanitization
                           retombait sur "préserve la valeur en BDD" et ré-écrivait 1).
                           Le marker est lu par sanitize_settings_array() pour distinguer :
                           - marker présent + case cochée  → 1 (enabled)
                           - marker présent + case décochée → 0 (disabled)
                           - marker absent → on est dans un autre formulaire qui ne touche pas
                             à ce setting → préserver la valeur en BDD. */
                        ?>
                        <input type="hidden"
                               name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[__content_signal_enabled_present]"
                               value="1">
                        <label class="rankagre-cs-toggle-label">
                            <input type="checkbox"
                                   name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[content_signal_enabled]"
                                   value="1"
                                   <?php checked($cs_enabled, 1); ?>>
                            <span class="rankagre-cs-toggle-text">
                                <strong><?php esc_html_e('Emit the Content-Signal directive in robots.txt', 'rankit-agent-ready'); ?></strong>
                                <em><?php esc_html_e('Uncheck this box if you prefer not to state a preference on AI use of your content (for example while waiting for the IETF AIPREF spec to stabilize).', 'rankit-agent-ready'); ?></em>
                            </span>
                        </label>
                    </div>

                    <div class="rankagre-cs-modes <?php echo esc_attr($cs_enabled ? '' : 'is-disabled'); ?>"
                         <?php echo esc_attr($cs_enabled ? '' : 'aria-disabled="true"'); ?>>
                        <?php
                        // v0.9.938 : si le toggle global est décoché, on désactive RÉELLEMENT
                        // les 3 radios (attribut HTML `disabled`) pour empêcher toute interaction.
                        // L'opacity CSS seule n'est pas suffisante : un utilisateur pouvait encore
                        // cliquer dessus et sauvegarder une valeur, et le clavier (Tab) pouvait
                        // toujours naviguer dedans. Avec `disabled`, le navigateur empêche
                        // le clic, n'envoie pas la valeur au POST, et les lecteurs d'écran
                        // annoncent correctement l'état désactivé.
                        $radio_disabled_attr = $cs_enabled ? '' : ' disabled';
                        ?>
                        <label class="rankagre-cs-mode <?php echo esc_attr($cs_mode === 'maximum' ? 'is-selected' : ''); ?>">
                            <input type="radio" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[content_signal_mode]" value="maximum" <?php checked($cs_mode, 'maximum'); ?><?php echo esc_attr($radio_disabled_attr); ?>>
                            <div>
                                <div class="rankagre-cs-mode-title"><?php esc_html_e('Maximum visibility', 'rankit-agent-ready'); ?></div>
                                <div class="rankagre-cs-mode-desc">
                                    <code>search=yes, ai-train=yes, ai-input=yes</code> ·
                                    <?php esc_html_e('I allow all uses', 'rankit-agent-ready'); ?>
                                </div>
                            </div>
                        </label>

                        <label class="rankagre-cs-mode <?php echo esc_attr($cs_mode === 'citation_only' ? 'is-selected' : ''); ?>">
                            <input type="radio" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[content_signal_mode]" value="citation_only" <?php checked($cs_mode, 'citation_only'); ?><?php echo esc_attr($radio_disabled_attr); ?>>
                            <div>
                                <div class="rankagre-cs-mode-title">
                                    <?php esc_html_e('Citation only', 'rankit-agent-ready'); ?>
                                    <span class="rankagre-cs-recommended"><?php esc_html_e('recommended', 'rankit-agent-ready'); ?></span>
                                </div>
                                <div class="rankagre-cs-mode-desc">
                                    <code>search=yes, ai-train=no, ai-input=yes</code> ·
                                    <?php esc_html_e('I allow SEO and citation, I refuse training', 'rankit-agent-ready'); ?>
                                </div>
                            </div>
                        </label>

                        <label class="rankagre-cs-mode <?php echo esc_attr($cs_mode === 'strict_no_ai' ? 'is-selected' : ''); ?>">
                            <input type="radio" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[content_signal_mode]" value="strict_no_ai" <?php checked($cs_mode, 'strict_no_ai'); ?><?php echo esc_attr($radio_disabled_attr); ?>>
                            <div>
                                <div class="rankagre-cs-mode-title"><?php esc_html_e('Strict, no AI', 'rankit-agent-ready'); ?></div>
                                <div class="rankagre-cs-mode-desc">
                                    <code>search=yes, ai-train=no, ai-input=no</code> ·
                                    <?php esc_html_e('SEO only, I refuse all AI use', 'rankit-agent-ready'); ?>
                                </div>
                            </div>
                        </label>
                    </div>

                    <?php
                    // Aperçu Content-Signal émis
                    $cs_preview_search   = 'yes';
                    $cs_preview_ai_train = 'no';
                    $cs_preview_ai_input = 'yes';
                    if ($cs_mode === 'maximum') {
                        $cs_preview_ai_train = 'yes';
                        $cs_preview_ai_input = 'yes';
                    } elseif ($cs_mode === 'strict_no_ai') {
                        $cs_preview_ai_train = 'no';
                        $cs_preview_ai_input = 'no';
                    }
                    ?>
                    <?php
                    // v0.9.939 : on rend TOUJOURS l'aperçu dans le DOM (pour que le JS
                    // puisse le ré-afficher si l'utilisateur recoche le toggle sans recharger
                    // la page). Mais on lui applique une classe rankagre-is-hidden si le toggle
                    // est décoché au chargement initial. Si décoché, l'utilisateur ne le voit
                    // jamais (sauf à recocher).
                    $preview_hidden_class = $cs_enabled ? '' : ' rankagre-is-hidden';
                    ?>
                    <?php
                    // v0.9.948 : aperçu construit dynamiquement pour refléter EXACTEMENT
                    // ce qui sera émis dans le robots.txt (incluant le bloc "AI-friendly
                    // content locations" conditionnel selon les toggles llms_*).
                    $preview_locations = [];
                    if ((int) ($settings['llms_txt_enabled'] ?? 1) === 1) {
                        $preview_locations[] = '# - /llms.txt - Curated overview for AI/LLMs (markdown)';
                    }
                    if ((int) ($settings['llms_full_txt_enabled'] ?? 1) === 1) {
                        $preview_locations[] = '# - /llms-full.txt - Full expanded content for larger context windows';
                    }
                    $preview_locations[] = '# - /*.md - Markdown versions of all pages (append .md to any URL)';
                    $preview_locations[] = '# - /.well-known/api-catalog - API catalog per RFC 9727';
                    ?>
                    <div class="rankagre-cs-preview rankagre-cs-preview-blue<?php echo esc_attr($preview_hidden_class); ?>">
                        <div class="rankagre-cs-preview-label"><?php echo wp_kses(\RankitAgentReady\icon('eye', ['size' => 20]), \RankitAgentReady\kses_svg()); ?><span><?php esc_html_e('Preview of the Content-Signal emitted in robots.txt', 'rankit-agent-ready'); ?></span></div>
                        <pre class="rankagre-cs-preview-content"># Content Signals &mdash; declare AI content usage preferences
# See https://contentsignals.org/ and https://datatracker.ietf.org/doc/draft-romm-aipref-contentsignals/
Content-Signal: ai-train=<?php echo esc_html($cs_preview_ai_train); ?>, search=<?php echo esc_html($cs_preview_search); ?>, ai-input=<?php echo esc_html($cs_preview_ai_input); ?>

# AI-friendly content locations
<?php foreach ($preview_locations as $loc) : ?>
<?php echo esc_html($loc); ?>

<?php endforeach; ?></pre>
                    </div>

                    <?php rankagre_js_open(); ?>
                    /* v0.9.938 : Live-toggle de l'état disabled des radios Content-Signal mode
                       quand le toggle global est coché/décoché. Évite que l'utilisateur clique
                       sur un mode tout en ayant désactivé l'émission Content-Signal globale.
                       Sans ce JS, l'utilisateur devait sauvegarder + recharger la page pour
                       voir le grisage prendre effet.
                       v0.9.939 : étendu pour cacher/afficher aussi l'aperçu Content-Signal
                       en live, conformément à la décision UX "rien d'affiché si décoché". */
                    (function () {
                        var section = document.querySelector('.rankagre-cs-section');
                        if (!section) return;
                        var toggle = section.querySelector('.rankagre-cs-toggle input[type="checkbox"]');
                        var modesContainer = section.querySelector('.rankagre-cs-modes');
                        if (!toggle || !modesContainer) return;
                        var radios = modesContainer.querySelectorAll('input[type="radio"]');
                        var preview = section.querySelector('.rankagre-cs-preview-blue');

                        function applyState() {
                            var enabled = toggle.checked;
                            if (enabled) {
                                modesContainer.classList.remove('is-disabled');
                                modesContainer.removeAttribute('aria-disabled');
                            } else {
                                modesContainer.classList.add('is-disabled');
                                modesContainer.setAttribute('aria-disabled', 'true');
                            }
                            radios.forEach(function (r) {
                                r.disabled = !enabled;
                            });
                            if (preview) {
                                if (enabled) {
                                    preview.classList.remove('rankagre-is-hidden');
                                } else {
                                    preview.classList.add('rankagre-is-hidden');
                                }
                            }
                        }

                        toggle.addEventListener('change', applyState);
                        // Pas besoin d'appel initial : le PHP a déjà rendu l'état correct au chargement.
                    })();
                    <?php rankagre_js_close(); ?>
                </div>

                <?php
                /* v1.0.0-rc35 : préférences d'usage IA (signal partagé
                   __usage_ai-training + grounding Bing), juste sous Content-Signal
                   et dans le même formulaire (option enregistrée dans rankagre_group). */
                if (function_exists('\\RankitAgentReady\\rankagre_aiu_render_section')) {
                    \RankitAgentReady\rankagre_aiu_render_section();
                }
                ?>

                <!-- ============================================================ -->
                <!-- v0.9.9 : Encart de divergence robots.txt                    -->
                <!-- Affiché juste avant la Politique d'accès, dans l'onglet      -->
                <!-- Configuration. Avant v0.9.9 il s'affichait sur tous les      -->
                <!-- onglets, ce qui était trop intrusif.                         -->
                <!-- ============================================================ -->
                <?php
                if (function_exists('\\RankitAgentReady\\detect_robots_bot_divergences')) {
                    $rankagre_div_check = \RankitAgentReady\detect_robots_bot_divergences();
                    if (!empty($rankagre_div_check['has_divergences'])) {
                        if (\RankitAgentReady\rankagre_flash_take('synced')) {
                            echo '<div class="notice notice-success is-dismissible" style="margin:14px 0"><p><strong>' . esc_html__('Plugin synchronized.', 'rankit-agent-ready') . '</strong> ' . esc_html__('The Access policy has been aligned with the manual directives in your physical robots.txt.', 'rankit-agent-ready') . '</p></div>';
                        }

                        $rankagre_to_add    = $rankagre_div_check['divergences_to_add']    ?? [];
                        $rankagre_to_remove = $rankagre_div_check['divergences_to_remove'] ?? [];
                        $rankagre_div_count_total = count($rankagre_to_add) + count($rankagre_to_remove);

                        $rankagre_sync_url = wp_nonce_url(
                            admin_url('admin.php?page=rankit-agent-ready&action=rankagre_sync_bot_list'),
                            'rankagre_sync_bot_list'
                        );

                        // Hash pour la fermeture en sessionStorage (v0.9.5+v0.9.8).
                        $rankagre_div_hash = substr(md5(
                            'add:' . implode('|', $rankagre_to_add)
                            . '##remove:' . implode('|', $rankagre_to_remove)
                        ), 0, 12);
                        ?>
                        <div class="rankagre-divergence-notice" id="rankagre-divergence-notice" data-rankagre-div-hash="<?php echo esc_attr($rankagre_div_hash); ?>">
                            <button type="button" class="rankagre-divergence-dismiss" aria-label="<?php esc_attr_e('Dismiss this notice', 'rankit-agent-ready'); ?>">
                                <?php echo wp_kses(\RankitAgentReady\icon('x', ['size' => 16]), \RankitAgentReady\kses_svg()); ?>
                            </button>
                            <div class="rankagre-divergence-icon">
                                <?php echo wp_kses(\RankitAgentReady\icon('alert-triangle', ['size' => 22]), \RankitAgentReady\kses_svg()); ?>
                            </div>
                            <div class="rankagre-divergence-body">
                                <h3 class="rankagre-divergence-title">
                                    <?php esc_html_e('Mismatch detected in your robots.txt', 'rankit-agent-ready'); ?>
                                </h3>

                                <?php if (!empty($rankagre_to_add)) : ?>
                                    <p class="rankagre-divergence-desc">
                                        <?php
                                        $count_add = count($rankagre_to_add);
                                        $msg_add = sprintf(
                                            /* translators: %1$d = nombre de bots, %2$s = directive code */
                                            _n(
                                                'The following %1$d bot is blocked by a %2$s directive outside the plugin-managed block, but is not checked in the “Access policy”. The UI shows it as allowed while it is actually blocked by your old directive.',
                                                'The following %1$d bots are blocked by a %2$s directive outside the plugin-managed block, but are not checked in the “Access policy”. The UI shows them as allowed while they are actually blocked by your old directives.',
                                                $count_add,
                                                'rankit-agent-ready'
                                            ),
                                            $count_add,
                                            '<code>Disallow: /</code>'
                                        );
                                        echo wp_kses($msg_add, ['code' => []]);
                                        ?>
                                    </p>
                                    <ul class="rankagre-divergence-list">
                                        <?php foreach ($rankagre_to_add as $bot) : ?>
                                            <li><code><?php echo esc_html($bot); ?></code></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>

                                <?php if (!empty($rankagre_to_remove)) : ?>
                                    <p class="rankagre-divergence-desc">
                                        <?php
                                        $count_rm = count($rankagre_to_remove);
                                        $msg_rm = sprintf(
                                            /* translators: %1$d = nombre de bots, %2$s = directive code */
                                            _n(
                                                'The following %1$d bot is explicitly allowed by a %2$s directive outside the plugin block, but checked as blocked in the “Access policy”. Your two directives contradict each other in the same file.',
                                                'The following %1$d bots are explicitly allowed by a %2$s directive outside the plugin block, but checked as blocked in the “Access policy”. Your two directives contradict each other in the same file.',
                                                $count_rm,
                                                'rankit-agent-ready'
                                            ),
                                            $count_rm,
                                            '<code>Disallow:</code>'
                                        );
                                        echo wp_kses($msg_rm, ['code' => []]);
                                        ?>
                                    </p>
                                    <ul class="rankagre-divergence-list">
                                        <?php foreach ($rankagre_to_remove as $bot) : ?>
                                            <li><code><?php echo esc_html($bot); ?></code></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>

                                <p class="rankagre-divergence-actions">
                                    <a href="<?php echo esc_url($rankagre_sync_url); ?>" class="button button-primary rankagre-divergence-btn-sync">
                                        <?php echo wp_kses(\RankitAgentReady\icon('check', ['size' => 14]), \RankitAgentReady\kses_svg()); ?>
                                        <?php
                                        printf(
                                            /* translators: %d = nombre total de bots à synchroniser */
                                            esc_html(_n(
                                                'Sync the plugin (%d bot)',
                                                'Sync the plugin (%d bots)',
                                                $rankagre_div_count_total,
                                                'rankit-agent-ready'
                                            )),
                                            absint($rankagre_div_count_total)
                                        );
                                        ?>
                                    </a>
                                    <span class="rankagre-divergence-help">
                                        <?php esc_html_e('Aligns the Access policy with your manual directives. Your robots.txt file is not modified.', 'rankit-agent-ready'); ?>
                                    </span>
                                </p>
                            </div>
                        </div>
                        <?php rankagre_js_open(); ?>
                        (function () {
                            var n = document.getElementById('rankagre-divergence-notice');
                            if (!n) return;
                            var hash = n.getAttribute('data-rankagre-div-hash') || '';
                            var key = 'rankagre_divergence_dismissed_v1';
                            try {
                                if (sessionStorage.getItem(key) === hash) {
                                    n.classList.add('is-dismissed');
                                }
                            } catch (e) {}
                            var btn = n.querySelector('.rankagre-divergence-dismiss');
                            if (btn) {
                                btn.addEventListener('click', function () {
                                    n.classList.add('is-dismissed');
                                    try { sessionStorage.setItem(key, hash); } catch (e) {}
                                });
                            }
                        })();
                        <?php rankagre_js_close(); ?>
                        <?php
                    }
                }
                ?>

                <?php
                /* === v0.9.122 : Encart pédagogique comparatif robots.txt vs .htaccess
                   Le plugin propose deux mécanismes distincts de contrôle d'accès :
                   (a) la consigne robots.txt — déclarative, polie, RFC 9309
                   (b) le filtrage .htaccess — verrou serveur, HTTP 403, Apache
                   Avant 0.9.122, l'UI les présentait comme deux sections sans
                   expliquer leur différence fondamentale, ce qui créait une
                   confusion : « pourquoi y a-t-il deux sections de blocage ? ».
                   Cet encart pose le décor une fois pour toutes, avant les deux
                   sections, avec un schéma comparatif et un mémo. */
                ?>
                <div style="
                    max-width: 980px;
                    margin: 24px 0;
                    background: linear-gradient(135deg, #f0f9ff 0%, #e0f2fe 100%);
                    border: 1px solid #bae6fd;
                    border-left: 4px solid #0284c7;
                    border-radius: 6px;
                    padding: 18px 22px;
                    font-size: 13px;
                    line-height: 1.55;
                    color: #0c4a6e;
                ">
                    <h3 style="margin:0 0 12px;font-size:15px;font-weight:600;color:#075985;display:flex;align-items:center;gap:8px">
                        <?php echo wp_kses(\RankitAgentReady\icon('layers', ['size' => 18]), \RankitAgentReady\kses_svg()); ?>
                        <?php esc_html_e('Two complementary levels of access control', 'rankit-agent-ready'); ?>
                    </h3>

                    <p style="margin:0 0 14px;color:#0c4a6e">
                        <?php esc_html_e('Both sections below are used to “prevent access”, but they do not work at the same level:', 'rankit-agent-ready'); ?>
                    </p>

                    <!-- Tableau comparatif côte à côte (grid responsive) -->
                    <div style="
                        display: grid;
                        grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
                        gap: 14px;
                        margin: 14px 0;
                    ">
                        <!-- Carte 1 : robots.txt -->
                        <div style="background:#ffffff;border:1.5px solid #bae6fd;border-radius:6px;padding:14px 16px">
                            <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
                                <span style="display:inline-flex;color:#0284c7"><?php echo wp_kses(\RankitAgentReady\icon('file-text', ['size' => 18]), \RankitAgentReady\kses_svg()); ?></span>
                                <strong style="font-size:14px;color:#075985"><?php esc_html_e('robots.txt', 'rankit-agent-ready'); ?></strong>
                                <span style="font-size:10px;font-weight:600;background:#e0f2fe;color:#075985;padding:2px 7px;border-radius:10px;letter-spacing:0.3px;text-transform:uppercase"><?php esc_html_e('Polite request', 'rankit-agent-ready'); ?></span>
                            </div>
                            <p style="margin:0 0 8px;font-size:12.5px;color:#334155">
                                <?php esc_html_e('A text file that bots read voluntarily. It asks them not to crawl certain areas.', 'rankit-agent-ready'); ?>
                            </p>
                            <ul style="margin:6px 0 0;padding-left:18px;font-size:12px;color:#475569;line-height:1.6">
                                <li><strong style="color:#1a7e3f"><?php esc_html_e('Well-behaved bot:', 'rankit-agent-ready'); ?></strong> <?php esc_html_e('follows the instruction', 'rankit-agent-ready'); ?></li>
                                <li><strong style="color:#b07900"><?php esc_html_e('Malicious bot:', 'rankit-agent-ready'); ?></strong> <?php esc_html_e('ignores the file', 'rankit-agent-ready'); ?></li>
                            </ul>
                        </div>

                        <!-- Carte 2 : .htaccess -->
                        <div style="background:#ffffff;border:1.5px solid #bae6fd;border-radius:6px;padding:14px 16px">
                            <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
                                <span style="display:inline-flex;color:#0284c7"><?php echo wp_kses(\RankitAgentReady\icon('lock', ['size' => 18]), \RankitAgentReady\kses_svg()); ?></span>
                                <strong style="font-size:14px;color:#075985"><?php esc_html_e('.htaccess', 'rankit-agent-ready'); ?></strong>
                                <span style="font-size:10px;font-weight:600;background:#dbeafe;color:#1e40af;padding:2px 7px;border-radius:10px;letter-spacing:0.3px;text-transform:uppercase"><?php esc_html_e('Server lock', 'rankit-agent-ready'); ?></span>
                            </div>
                            <p style="margin:0 0 8px;font-size:12.5px;color:#334155">
                                <?php esc_html_e('An Apache/LiteSpeed rule that returns HTTP 403 Forbidden before WordPress is loaded.', 'rankit-agent-ready'); ?>
                            </p>
                            <ul style="margin:6px 0 0;padding-left:18px;font-size:12px;color:#475569;line-height:1.6">
                                <li><strong style="color:#1a7e3f"><?php esc_html_e('Well-behaved bot:', 'rankit-agent-ready'); ?></strong> <?php esc_html_e('blocked', 'rankit-agent-ready'); ?></li>
                                <li><strong style="color:#1a7e3f"><?php esc_html_e('Malicious bot:', 'rankit-agent-ready'); ?></strong> <?php esc_html_e('blocked too', 'rankit-agent-ready'); ?></li>
                            </ul>
                        </div>
                    </div>

                    <!-- Mémo en bas -->
                    <p style="margin:14px 0 0;padding:10px 14px;background:rgba(255,255,255,0.6);border-radius:4px;font-size:12.5px;color:#0c4a6e">
                        <strong><?php esc_html_e('Key takeaway:', 'rankit-agent-ready'); ?></strong>
                        <?php esc_html_e('robots.txt politely asks bots not to enter (useful to signal intent, essential for SEO since Google respects it). .htaccess locks the door (effective against all bots, but requires Apache/LiteSpeed). The two are complementary and can be used together.', 'rankit-agent-ready'); ?>
                    </p>
                </div>

                <!-- ============================================================ -->
                <!-- SECTION 2 : POLITIQUE D'ACCÈS (RFC 9309) — robots.txt        -->
                <!-- v0.9.122 : titre et intro reformulés pour bien différencier  -->
                <!-- ce mécanisme (consigne polie, déclarative, écrite dans       -->
                <!-- robots.txt) du « Filtrage HTTP 403 (.htaccess) » plus bas    -->
                <!-- qui est un verrou serveur effectif. Avant 0.9.122, les deux -->
                <!-- sections étaient titrées de façon ambiguë (« Politique      -->
                <!-- d'accès » d'un côté, « Filtrage des robots » de l'autre)    -->
                <!-- ce qui créait une confusion : l'utilisateur ne comprenait   -->
                <!-- pas pourquoi il y a DEUX sections de « blocage ».           -->
                <!-- ============================================================ -->
                <div class="rankagre-policy-section">
                    <h2 class="rankagre-cs-title">
                        <?php echo wp_kses(\RankitAgentReady\icon('file-text', ['size' => 18]), \RankitAgentReady\kses_svg()); ?>
                        <?php esc_html_e('robots.txt instruction — Declarative access policy', 'rankit-agent-ready'); ?>
                        <span class="rankagre-cs-badge rankagre-cs-badge-standard">
                            <?php echo wp_kses(\RankitAgentReady\icon('check', ['size' => 11]), \RankitAgentReady\kses_svg()); ?>
                            <?php esc_html_e('RFC 9309 standard', 'rankit-agent-ready'); ?>
                        </span>
                    </h2>
                    <p class="rankagre-cs-lead">
                        <?php esc_html_e('Writes rules to your site\'s robots.txt file — a public instruction that well-behaved bots read voluntarily before crawling.', 'rankit-agent-ready'); ?>
                    </p>
                    <p class="rankagre-cs-lead" style="margin-top:8px;font-size:13px;color:#5a6068">
                        <strong style="color:#1a7e3f"><?php esc_html_e('✓ Effect:', 'rankit-agent-ready'); ?></strong>
                        <?php esc_html_e('ethical bots (ChatGPT-User, ClaudeBot, Googlebot, Bingbot, etc.) read these rules and comply with them. RFC 9309 standard since 1994.', 'rankit-agent-ready'); ?>
                        <br>
                        <strong style="color:#b07900"><?php esc_html_e('⚠ Limitation:', 'rankit-agent-ready'); ?></strong>
                        <?php esc_html_e('purely declarative. A malicious or misconfigured bot can ignore the file. To block access at the server level, see “HTTP 403 filtering (.htaccess)” below.', 'rankit-agent-ready'); ?>
                        <em><?php esc_html_e('Independent of Content-Signal above.', 'rankit-agent-ready'); ?></em>
                    </p>

                    <div class="rankagre-policy-quick-actions">
                        <button type="button" class="rankagre-policy-quick" data-action="unblock-all">
                            <?php echo wp_kses(\RankitAgentReady\icon('lock-open', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                            <?php esc_html_e('Unblock all', 'rankit-agent-ready'); ?>
                        </button>
                        <button type="button" class="rankagre-policy-quick is-danger" data-action="block-training">
                            <?php echo wp_kses(\RankitAgentReady\icon('lock', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                            <?php esc_html_e('Block all training', 'rankit-agent-ready'); ?>
                        </button>
                        <button type="button" class="rankagre-policy-quick is-danger" data-action="block-rag">
                            <?php echo wp_kses(\RankitAgentReady\icon('lock', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                            <?php esc_html_e('Block all RAG citation', 'rankit-agent-ready'); ?>
                        </button>
                        <button type="button" class="rankagre-policy-quick is-danger" data-action="block-all-ai">
                            <?php echo wp_kses(\RankitAgentReady\icon('lock', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                            <?php esc_html_e('Block all AI bots', 'rankit-agent-ready'); ?>
                        </button>
                    </div>

                    <div class="rankagre-policy-counter">
                        <?php echo wp_kses(\RankitAgentReady\icon('lock', ['size' => 14]), \RankitAgentReady\kses_svg()); ?>
                        <strong id="rankagre-counter-blocked"><?php echo esc_attr((int) $count_blocked_total); ?></strong>
                        <span><?php
                            printf(
                                /* translators: %d: total number of blockable bots */
                                esc_html__('bots blocked out of %d', 'rankit-agent-ready'),
                                (int) $count_total_blockable
                            );
                        ?></span>
                    </div>

                    <!-- v0.9.98 Phase 2 : Toolbar Tout déplier / Tout replier pour la Politique d'accès -->
                    <div class="rankagre-collapsible-toolbar" data-rankagre-collapsible-toolbar="policy-cat">
                        <button type="button" data-rankagre-collapsible-action="expand-all">
                            <?php echo wp_kses(\RankitAgentReady\icon('chevrons-down', ['size' => 13, 'class' => 'rankagre-toolbar-icon']), \RankitAgentReady\kses_svg()); ?>
                            <span><?php esc_html_e('Expand all', 'rankit-agent-ready'); ?></span>
                        </button>
                        <button type="button" data-rankagre-collapsible-action="collapse-all">
                            <?php echo wp_kses(\RankitAgentReady\icon('chevrons-up', ['size' => 13, 'class' => 'rankagre-toolbar-icon']), \RankitAgentReady\kses_svg()); ?>
                            <span><?php esc_html_e('Collapse all', 'rankit-agent-ready'); ?></span>
                        </button>
                    </div>

                    <?php
                    // v0.9.98 : Phase 2 — Sections dépliables par catégorie
                    // Mapping catégorie → variant visuel cohérent avec rankagre-collapsible
                    $category_variants = [
                        'training'      => 'warning',  // action à risque business
                        'rag'           => 'info',     // recherche en temps réel
                        'hybrid'        => 'info',     // mixte
                        'user-request'  => 'info',     // déclenché par humain
                        'search'        => 'success',  // protégés (Googlebot, Bingbot)
                    ];
                    ?>
                    <?php foreach ($category_order as $cat) :
                        $cat_bots = array_filter($catalog, function ($m) use ($cat) {
                            return ($m['category'] ?? '') === $cat;
                        });
                        if (empty($cat_bots)) continue;
                        $cat_count = count($cat_bots);
                        $is_search = ($cat === 'search');

                        // Compteur des bots bloqués dans cette catégorie (hors search où c'est lock)
                        $cat_blocked_count = 0;
                        if (!$is_search) {
                            foreach ($cat_bots as $bn => $bm) {
                                if (in_array($bn, $bot_block_list, true)) $cat_blocked_count++;
                            }
                        }

                        $variant = $category_variants[$cat] ?? 'info';
                    ?>
                    <details class="rankagre-collapsible"
                             data-rankagre-collapsible-variant="<?php echo esc_attr($variant); ?>"
                             data-rankagre-collapsible-id="policy-cat-<?php echo esc_attr($cat); ?>"
                             data-category="<?php echo esc_attr($cat); ?>"
                             data-rankagre-policy-cat="1"
                             open>
                        <summary>
                            <span class="rankagre-collapsible-summary-icon"><?php echo wp_kses(\RankitAgentReady\icon($category_icons[$cat], ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                            <span class="rankagre-collapsible-summary-title"><?php echo esc_html($category_labels[$cat] ?? $cat); ?></span>
                            <span class="rankagre-collapsible-summary-meta">
                                <?php
                                if ($is_search) {
                                    echo esc_html(sprintf(
                                        /* translators: %d: nombre de bots protégés */
                                        _n('%d protected bot', '%d protected bots', $cat_count, 'rankit-agent-ready'),
                                        $cat_count
                                    ));
                                } elseif ($cat_blocked_count > 0) {
                                    echo esc_html(sprintf(
                                        /* translators: %1$d: nombre bloqués, %2$d: total */
                                        __('%1$d blocked out of %2$d', 'rankit-agent-ready'),
                                        $cat_blocked_count,
                                        $cat_count
                                    ));
                                } else {
                                    echo esc_html(sprintf(
                                        /* translators: %d: nombre total de bots */
                                        _n('%d bot', '%d bots', $cat_count, 'rankit-agent-ready'),
                                        $cat_count
                                    ));
                                }
                                ?>
                            </span>
                            <?php echo wp_kses(\RankitAgentReady\icon('chevron-down', ['class' => 'rankagre-collapsible-chevron', 'size' => 18]), \RankitAgentReady\kses_svg()); ?>
                        </summary>
                        <div class="rankagre-collapsible-body">

                        <?php if ($cat === 'user-request') : ?>
                        <p class="rankagre-policy-category-hint">
                            <?php echo wp_kses(\RankitAgentReady\icon('info', ['size' => 12]), \RankitAgentReady\kses_svg()); ?>
                            <span><?php esc_html_e('These bots access your site only when a human explicitly asks them to (“read this article for me”). Blocking them breaks the user experience in Claude, ChatGPT, Gemini, Perplexity and Mistral. Recommendation: leave them allowed.', 'rankit-agent-ready'); ?></span>
                        </p>
                        <?php endif; ?>

                        <?php foreach ($cat_bots as $bot_name => $bot_meta) :
                            $is_blocked = in_array($bot_name, $bot_block_list, true);
                            $is_locked = $is_search; // Googlebot/Bingbot non bloquables
                            $is_aggregator = !empty($bot_meta['is_aggregator']);
                            $row_class = 'rankagre-bot-row';
                            if ($is_locked) $row_class .= ' is-locked';
                            elseif ($is_blocked) $row_class .= ' is-blocked';
                        ?>
                        <label class="<?php echo esc_attr($row_class); ?>" data-bot="<?php echo esc_attr($bot_name); ?>" data-category="<?php echo esc_attr($cat); ?>"<?php echo $is_aggregator ? ' data-aggregator="1"' : ''; ?>>
                            <input type="checkbox"
                                name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[bot_block_list][]"
                                value="<?php echo esc_attr($bot_name); ?>"
                                class="rankagre-bot-checkbox"
                                <?php checked($is_blocked && !$is_locked, true); ?>
                                <?php disabled($is_locked, true); ?>>
                            <span class="rankagre-bot-lock-icon">
                                <span class="lock-open"><?php echo wp_kses(\RankitAgentReady\icon('lock-open', ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                                <span class="lock-closed"><?php echo wp_kses(\RankitAgentReady\icon('lock', ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                            </span>
                            <span class="rankagre-bot-status">
                                <span class="status-allowed"><?php esc_html_e('Allowed', 'rankit-agent-ready'); ?></span>
                                <span class="status-blocked"><?php esc_html_e('Blocked', 'rankit-agent-ready'); ?></span>
                                <span class="status-locked"><?php esc_html_e('Protected', 'rankit-agent-ready'); ?></span>
                            </span>
                            <span class="rankagre-bot-name"><?php echo esc_html($bot_name); ?></span>
                            <?php if ($is_aggregator) : ?>
                            <span class="rankagre-bot-aggregator-badge" title="<?php esc_attr_e('Multi-purpose aggregator: spared by bulk blocking actions', 'rankit-agent-ready'); ?>">
                                <?php echo wp_kses(\RankitAgentReady\icon('database', ['size' => 11]), \RankitAgentReady\kses_svg()); ?>
                                <?php esc_html_e('aggregator', 'rankit-agent-ready'); ?>
                            </span>
                            <?php endif; ?>
                            <span class="rankagre-bot-vendor"><?php echo esc_html($bot_meta['vendor'] ?? ''); ?></span>
                            <span class="rankagre-bot-desc"><?php echo esc_html(rankagre_i18n_bot_text((string) ($bot_meta['description'] ?? ''))); ?></span>
                        </label>
                        <?php endforeach; ?>
                        </div>
                    </details>
                    <?php endforeach; ?>

                    <?php
                    // Aperçu live des Disallow émis
                    $current_blocked = array_filter($bot_block_list, function ($b) use ($catalog) {
                        if (!isset($catalog[$b])) return false;
                        if (($catalog[$b]['category'] ?? '') === 'search') return false;
                        return true;
                    });
                    $disallow_count = count($current_blocked);
                    ?>
                    <details class="rankagre-collapsible"
                             data-rankagre-collapsible-variant="warning"
                             data-rankagre-collapsible-id="policy-disallow-preview"
                             id="rankagre-disallow-preview">
                        <summary>
                            <span class="rankagre-collapsible-summary-icon"><?php echo wp_kses(icon('eye', ['size' => 18]), \RankitAgentReady\kses_svg()); ?></span>
                            <span class="rankagre-collapsible-summary-title"><?php esc_html_e('Preview of the Disallow rules emitted in robots.txt', 'rankit-agent-ready'); ?></span>
                            <span class="rankagre-collapsible-summary-meta">
                                <?php
                                if ($disallow_count > 0) {
                                    echo esc_html(sprintf(
                                        /* translators: %d: nombre de directives Disallow émises */
                                        _n('%d directive', '%d directives', $disallow_count, 'rankit-agent-ready'),
                                        $disallow_count
                                    ));
                                } else {
                                    esc_html_e('no bots blocked', 'rankit-agent-ready');
                                }
                                ?>
                            </span>
                            <?php echo wp_kses(icon('chevron-down', ['class' => 'rankagre-collapsible-chevron', 'size' => 18]), \RankitAgentReady\kses_svg()); ?>
                        </summary>
                        <div class="rankagre-collapsible-body">
                            <pre class="rankagre-cs-preview-content" style="margin:0"><?php
                            if (empty($current_blocked)) {
                                esc_html_e('# No bots currently blocked', 'rankit-agent-ready');
                            } else {
                                foreach ($current_blocked as $b) {
                                    echo "User-agent: " . esc_html($b) . "\nDisallow: /\n\n";
                                }
                            }
                            ?></pre>
                        </div>
                    </details>
                </div>

                <?php rankagre_js_open(); ?>
                (function() {
                    'use strict';

                    // Refs
                    var rows = document.querySelectorAll('.rankagre-bot-row');
                    var counter = document.getElementById('rankagre-counter-blocked');
                    var preview = document.getElementById('rankagre-disallow-preview');
                    var quickBtns = document.querySelectorAll('.rankagre-policy-quick');
                    var modeRadios = document.querySelectorAll('input[name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[content_signal_mode]"]');
                    var modeCards = document.querySelectorAll('.rankagre-cs-mode');

                    if (!rows.length) return;

                    // ============================================================
                    // TOGGLE individuel d'une ligne bot
                    // ============================================================
                    function toggleBot(row) {
                        if (row.classList.contains('is-locked')) return;
                        var cb = row.querySelector('.rankagre-bot-checkbox');
                        if (!cb) return;
                        cb.checked = !cb.checked;
                        if (cb.checked) {
                            row.classList.add('is-blocked');
                        } else {
                            row.classList.remove('is-blocked');
                        }
                        updateCounter();
                        updatePreview();
                    }

                    rows.forEach(function(row) {
                        // Click sur la ligne entière (sauf si on clique directement sur la checkbox elle-même)
                        row.addEventListener('click', function(e) {
                            // Évite double-toggle si on clique pile sur la checkbox native
                            if (e.target && e.target.classList && e.target.classList.contains('rankagre-bot-checkbox')) {
                                // La checkbox a déjà géré son toggle natif, on synchronise juste l'UI
                                if (e.target.checked) row.classList.add('is-blocked');
                                else row.classList.remove('is-blocked');
                                updateCounter();
                                updatePreview();
                                return;
                            }
                            // Sinon on toggle programmatiquement
                            e.preventDefault();
                            toggleBot(row);
                        });
                    });

                    // ============================================================
                    // Update du compteur global
                    // ============================================================
                    function updateCounter() {
                        if (!counter) return;
                        var count = 0;
                        rows.forEach(function(row) {
                            if (row.classList.contains('is-blocked') && !row.classList.contains('is-locked')) {
                                count++;
                            }
                        });
                        counter.textContent = count;
                    }

                    // ============================================================
                    // Update de l'aperçu Disallow
                    // ============================================================
                    function updatePreview() {
                        if (!preview) return;
                        var pre = preview.querySelector('.rankagre-cs-preview-content');
                        if (!pre) return;
                        var blockedBots = [];
                        rows.forEach(function(row) {
                            if (row.classList.contains('is-blocked') && !row.classList.contains('is-locked')) {
                                blockedBots.push(row.getAttribute('data-bot') || '');
                            }
                        });
                        var content = '';
                        if (blockedBots.length === 0) {
                            content = '# <?php echo esc_js(__('No bots currently blocked', 'rankit-agent-ready')); ?>';
                        } else {
                            blockedBots.forEach(function(b) {
                                content += 'User-agent: ' + b + '\nDisallow: /\n\n';
                            });
                            // retire le dernier \n\n
                            content = content.replace(/\n\n$/, '');
                        }
                        pre.textContent = content;

                        // v0.9.98 : maj compteur du summary collapsible
                        var summaryMeta = preview.querySelector('summary .rankagre-collapsible-summary-meta');
                        if (summaryMeta) {
                            var n = blockedBots.length;
                            if (n === 0) {
                                summaryMeta.textContent = '<?php echo esc_js(__('no bots blocked', 'rankit-agent-ready')); ?>';
                            } else if (n === 1) {
                                summaryMeta.textContent = '1 <?php echo esc_js(__('directive', 'rankit-agent-ready')); ?>';
                            } else {
                                summaryMeta.textContent = n + ' <?php echo esc_js(__('directives', 'rankit-agent-ready')); ?>';
                            }
                        }

                        // v0.9.98 Phase 2 : maj des compteurs des sections catégorie
                        updateCategoryCounters();
                    }

                    /* v0.9.98 Phase 2 : recalcule et met à jour les compteurs affichés
                       dans le summary de chaque catégorie de la Politique d'accès.
                       Pour chaque catégorie :
                        - count total = nombre de rows dans la section
                        - blocked count = nombre de rows is-blocked (hors search/locked)
                        - search/locked → "X bots protégés" (jamais bloquables)
                       Cohérent avec le rendu PHP au load (utilise les mêmes formats). */
                    function updateCategoryCounters() {
                        var categoryDetails = document.querySelectorAll('details[data-rankagre-policy-cat="1"][data-category]');
                        categoryDetails.forEach(function(d) {
                            var cat = d.getAttribute('data-category') || '';
                            var isSearch = (cat === 'search');
                            var meta = d.querySelector(':scope > summary .rankagre-collapsible-summary-meta');
                            if (!meta) return;
                            var rowsInCat = d.querySelectorAll('label.rankagre-bot-row');
                            var total = rowsInCat.length;
                            if (total === 0) return;

                            if (isSearch) {
                                // Pluriel/singulier (cas peu probable mais propre)
                                if (total === 1) {
                                    meta.textContent = '1 <?php echo esc_js(__('protected bot', 'rankit-agent-ready')); ?>';
                                } else {
                                    meta.textContent = total + ' <?php echo esc_js(__('protected bots', 'rankit-agent-ready')); ?>';
                                }
                                return;
                            }

                            var blocked = 0;
                            rowsInCat.forEach(function(r) {
                                if (r.classList.contains('is-blocked') && !r.classList.contains('is-locked')) blocked++;
                            });
                            if (blocked > 0) {
                                meta.textContent = blocked + ' <?php echo esc_js(__('blocked out of', 'rankit-agent-ready')); ?> ' + total;
                            } else if (total === 1) {
                                meta.textContent = '1 <?php echo esc_js(__('bot', 'rankit-agent-ready')); ?>';
                            } else {
                                meta.textContent = total + ' <?php echo esc_js(__('bots', 'rankit-agent-ready')); ?>';
                            }
                        });
                    }

                    // ============================================================
                    // Boutons quick-action
                    // ============================================================
                    quickBtns.forEach(function(btn) {
                        btn.addEventListener('click', function(e) {
                            e.preventDefault();
                            var action = btn.getAttribute('data-action');

                            rows.forEach(function(row) {
                                if (row.classList.contains('is-locked')) return;
                                var cb = row.querySelector('.rankagre-bot-checkbox');
                                if (!cb) return;
                                var cat = row.getAttribute('data-category') || '';
                                var isAggregator = row.getAttribute('data-aggregator') === '1';

                                var shouldBlock = false;
                                if (action === 'unblock-all') {
                                    shouldBlock = false;
                                } else if (action === 'block-training' && cat === 'training') {
                                    // CCBot et autres agrégateurs : épargnés du blocage massif training.
                                    // Ce sont des sources multi-usages (recherche, archive, projets open),
                                    // pas seulement des bots d'entraînement. L'utilisateur peut toujours
                                    // les bloquer individuellement s'il le souhaite.
                                    if (isAggregator) return;
                                    shouldBlock = true;
                                } else if (action === 'block-rag' && cat === 'rag') {
                                    shouldBlock = true;
                                } else if (action === 'block-all-ai' && cat !== 'search') {
                                    // Pareil pour "Bloquer tous IA" : on épargne les agrégateurs.
                                    if (isAggregator) return;
                                    shouldBlock = true;
                                } else {
                                    return; // Aucun changement pour cette ligne
                                }

                                cb.checked = shouldBlock;
                                if (shouldBlock) row.classList.add('is-blocked');
                                else row.classList.remove('is-blocked');
                            });

                            updateCounter();
                            updatePreview();
                        });
                    });

                    // ============================================================
                    // Synchroniser la classe is-selected des modes Content-Signal
                    // ============================================================
                    modeRadios.forEach(function(radio) {
                        radio.addEventListener('change', function() {
                            modeCards.forEach(function(card) {
                                card.classList.remove('is-selected');
                            });
                            var parent = radio.closest('.rankagre-cs-mode');
                            if (parent) parent.classList.add('is-selected');
                        });
                    });

                })();
                <?php rankagre_js_close(); ?>
                <table class="form-table"><tbody>
                <?php /* On rouvre la table pour la suite des champs (preview robots.txt) */ ?>
                <?php
                /* === Aperçu live du robots.txt généré (v0.7.0) ===
                   Génération locale via apply_filters('robots_txt') pour montrer exactement
                   ce que le plugin va contribuer. Plus rapide qu'un fetch HTTP et toujours à jour
                   avec les réglages courants (même non encore enregistrés ne sont pas reflétés ici,
                   c'est un aperçu de l'état actuellement sauvegardé en BDD). */
                $preview_local = '';
                if (function_exists('apply_filters')) {
                    // Simule le robots.txt par défaut WordPress + le passage par tous les filtres robots_txt
                    $base_robots = "User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n";
                    $preview_local = (string) apply_filters('robots_txt', $base_robots, true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
                }
                ?>
                <tr>
                    <th scope="row"><?php esc_html_e('robots.txt preview', 'rankit-agent-ready'); ?></th>
                    <td>
                        <p class="description" style="margin:0 0 8px">
                            <?php esc_html_e('Locally generated preview of what the plugin contributes to robots.txt, based on the currently saved configuration. If you change the options above, click “Save Changes” before reviewing this preview again.', 'rankit-agent-ready'); ?>
                        </p>

                        <?php
                        // Compte les lignes pour le compteur du summary
                        $preview_lines = $preview_local !== '' ? substr_count($preview_local, "\n") + 1 : 0;
                        ?>
                        <details class="rankagre-collapsible"
                                 data-rankagre-collapsible-variant="info"
                                 data-rankagre-collapsible-id="robots-preview-local">
                            <summary>
                                <span class="rankagre-collapsible-summary-icon"><?php echo wp_kses(icon('eye', ['size' => 18]), \RankitAgentReady\kses_svg()); ?></span>
                                <span class="rankagre-collapsible-summary-title"><?php esc_html_e('robots.txt preview', 'rankit-agent-ready'); ?></span>
                                <span class="rankagre-collapsible-summary-meta">
                                    <?php
                                    if ($preview_lines > 0) {
                                        echo esc_html(sprintf(
                                            /* translators: %d: nombre de lignes dans l'aperçu */
                                            _n('%d line', '%d lines', $preview_lines, 'rankit-agent-ready'),
                                            $preview_lines
                                        ));
                                    } else {
                                        esc_html_e('empty', 'rankit-agent-ready');
                                    }
                                    ?>
                                </span>
                                <?php echo wp_kses(icon('chevron-down', ['class' => 'rankagre-collapsible-chevron', 'size' => 18]), \RankitAgentReady\kses_svg()); ?>
                            </summary>
                            <div class="rankagre-collapsible-body">
                                <div class="rankagre-preview-card" style="margin-top:0">
                                    <div class="rankagre-preview-card-header">
                                        <?php echo wp_kses(\RankitAgentReady\icon('eye', ['size' => 16, 'class' => 'rankagre-preview-card-icon']), \RankitAgentReady\kses_svg()); ?>
                                        <span class="rankagre-preview-card-title"><?php esc_html_e('Generated content', 'rankit-agent-ready'); ?></span>
                                        <span class="rankagre-preview-card-action">
                                            <button type="button" class="rankagre-robots-copy-btn" id="rankagre-robots-copy-btn" data-target="rankagre-robots-preview-local">
                                                <?php echo wp_kses(\RankitAgentReady\icon('copy', ['size' => 12]), \RankitAgentReady\kses_svg()); ?>
                                                <span class="rankagre-robots-copy-label"><?php esc_html_e('Copy', 'rankit-agent-ready'); ?></span>
                                            </button>
                                        </span>
                                    </div>
                                    <pre class="rankagre-robots-preview" id="rankagre-robots-preview-local" data-raw="<?php echo esc_attr($preview_local); ?>"><?php
                                        if (function_exists('RankitAgentReady\\highlight_robots_txt')) {
                                            echo wp_kses(\RankitAgentReady\highlight_robots_txt($preview_local), \RankitAgentReady\kses_robots_preview());
                                        } else {
                                            echo esc_html($preview_local);
                                        }
                                    ?></pre>
                                </div>
                            </div>
                        </details>

                        <p style="margin:10px 0 0;max-width:760px">
                            <button type="button"
                                    class="button button-secondary"
                                    id="rankagre-fetch-live-robots-txt">
                                <?php esc_html_e('View the current robots.txt (HTTP fetch)', 'rankit-agent-ready'); ?>
                            </button>
                            <span style="margin-left:8px;font-size:12px;color:#50575e">
                                <?php esc_html_e('Fetches the actual robots.txt from your server. Useful if Yoast, Rank Math or another SEO plugin also modifies the file.', 'rankit-agent-ready'); ?>
                            </span>
                        </p>

                        <div class="rankagre-preview-card" id="rankagre-fetched-card" style="display:none;margin-top:12px">
                            <div class="rankagre-preview-card-header">
                                <?php echo wp_kses(\RankitAgentReady\icon('eye', ['size' => 16, 'class' => 'rankagre-preview-card-icon']), \RankitAgentReady\kses_svg()); ?>
                                <span class="rankagre-preview-card-title"><?php esc_html_e('Current robots.txt (live HTTP)', 'rankit-agent-ready'); ?></span>
                            </div>
                            <pre id="rankagre-fetched-robots-txt" class="rankagre-robots-preview"></pre>
                        </div>

                        <?php /* v0.9.0 : JS legacy de pilotage de la matrice de bots retiré, remplacé par le nouveau JS plus bas */ ?>
                        <?php rankagre_js_open(); ?>
                        (function() {
                            'use strict';

                            /* ============================================================
                             * v0.9.0 : Handlers résiduels conservés depuis le JS legacy
                             *
                             * Ces 2 handlers ne pilotent PAS la matrice de bots (qui est
                             * remplacée par la nouvelle UI v0.9.0). Ils gèrent uniquement
                             * l'aperçu robots.txt :
                             *  - bouton « Voir le robots.txt actuel (fetch HTTP) »
                             *  - bouton « Copier » de l'aperçu local
                             * ============================================================ */

                            // ============================================================
                            // Bouton fetch HTTP du robots.txt réel
                            // ============================================================
                            var fetchBtn = document.getElementById('rankagre-fetch-live-robots-txt');
                            var output   = document.getElementById('rankagre-fetched-robots-txt');
                            var fetchCard = document.getElementById('rankagre-fetched-card');
                            if (fetchBtn && output) {
                                fetchBtn.addEventListener('click', function (e) {
                                    e.preventDefault();
                                    fetchBtn.disabled = true;
                                    var originalText = fetchBtn.textContent;
                                    fetchBtn.textContent = '<?php echo esc_js(__('Loading...', 'rankit-agent-ready')); ?>';
                                    if (fetchCard) fetchCard.style.display = 'block';
                                    output.textContent = '';

                                    var controller = new AbortController();
                                    var timeoutId = setTimeout(function () { controller.abort(); }, 5000);

                                    fetch('<?php echo esc_url(home_url('/robots.txt')); ?>?_t=' + Date.now(), {
                                        method: 'GET',
                                        cache: 'no-store',
                                        signal: controller.signal
                                    }).then(function (resp) {
                                        clearTimeout(timeoutId);
                                        if (!resp.ok) throw new Error('HTTP ' + resp.status);
                                        return resp.text();
                                    }).then(function (text) {
                                        output.textContent = text;
                                        fetchBtn.disabled = false;
                                        fetchBtn.textContent = originalText;
                                    }).catch(function (err) {
                                        clearTimeout(timeoutId);
                                        var msg = '! ';
                                        if (err.name === 'AbortError') {
                                            msg += '<?php echo esc_js(__('Timed out after 5 seconds. Check that /robots.txt is publicly accessible.', 'rankit-agent-ready')); ?>';
                                        } else {
                                            msg += '<?php echo esc_js(__('Error:', 'rankit-agent-ready')); ?> ' + err.message;
                                        }
                                        msg += '\n\n<?php echo esc_js(__('The local preview above reflects the plugin\'s expected output.', 'rankit-agent-ready')); ?>';
                                        output.textContent = msg;
                                        fetchBtn.disabled = false;
                                        fetchBtn.textContent = originalText;
                                    });
                                });
                            }

                            // ============================================================
                            // Bouton Copier pour l'aperçu robots.txt local
                            // ============================================================
                            var copyBtn = document.getElementById('rankagre-robots-copy-btn');
                            var copyTarget = document.getElementById('rankagre-robots-preview-local');
                            if (copyBtn && copyTarget) {
                                copyBtn.addEventListener('click', function (e) {
                                    e.preventDefault();
                                    var raw = copyTarget.getAttribute('data-raw') || copyTarget.textContent || '';
                                    var label = copyBtn.querySelector('.rankagre-robots-copy-label');
                                    var originalLabel = label ? label.textContent : '';

                                    var doCopy = function (text) {
                                        if (navigator.clipboard && navigator.clipboard.writeText) {
                                            return navigator.clipboard.writeText(text);
                                        }
                                        var ta = document.createElement('textarea');
                                        ta.value = text;
                                        ta.style.position = 'fixed';
                                        ta.style.opacity = '0';
                                        document.body.appendChild(ta);
                                        ta.select();
                                        try { document.execCommand('copy'); } catch (err) {}
                                        document.body.removeChild(ta);
                                        return Promise.resolve();
                                    };

                                    doCopy(raw).then(function () {
                                        copyBtn.classList.add('is-copied');
                                        if (label) label.textContent = '<?php echo esc_js(__('Copied', 'rankit-agent-ready')); ?>';
                                        setTimeout(function () {
                                            copyBtn.classList.remove('is-copied');
                                            if (label) label.textContent = originalLabel;
                                        }, 1800);
                                    }).catch(function () {
                                        if (label) label.textContent = '<?php echo esc_js(__('Error', 'rankit-agent-ready')); ?>';
                                        setTimeout(function () {
                                            if (label) label.textContent = originalLabel;
                                        }, 1800);
                                    });
                                });
                            }
                        })();
                        <?php rankagre_js_close(); ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Strict mode (RFC 9110)', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[strict_accept]" value="1" <?php checked($settings['strict_accept'], 1); ?>>
                            <?php esc_html_e('Return 406 Not Acceptable when the client explicitly refuses both HTML and Markdown', 'rankit-agent-ready'); ?>
                        </label>
                        <p class="description"><?php esc_html_e('Spec-compliant behavior. Disable if you prefer to always serve HTML by default.', 'rankit-agent-ready'); ?></p>
                    </td>
                </tr>
            </table>
            <!-- =========================================================== -->
            <!-- v0.9.98 : Filtrage des robots                                -->
            <!-- =========================================================== -->
            <?php if ($rankagre_precheck_bot !== ''): ?>
            <!-- v0.9.98 : Bannière pré-cochage depuis le dashboard
                 Apparaît si rankagre_precheck_ai=... est passé en URL et a passé la
                 sanitize. Le bot est nommé en clair pour confirmer à l'utilisateur
                 ce qui va être pré-coché. La case sera cochée par le JS au load. -->
            <div class="rankagre-precheck-banner"
                 data-rankagre-precheck-banner
                 data-rankagre-precheck-bot="<?php echo esc_attr($rankagre_precheck_bot); ?>"
                 style="margin-top:32px;padding:14px 18px;background:#fef9e7;border-left:4px solid #d97706;border-radius:3px;display:flex;align-items:flex-start;gap:12px;font-size:13px;line-height:1.55;color:#92400e">
                <span style="flex-shrink:0;display:inline-flex;align-items:center"><?php echo wp_kses(icon('alert-triangle', ['size' => 18]), \RankitAgentReady\kses_svg()); ?></span>
                <div style="flex:1 1 auto">
                    <strong><?php esc_html_e('Bot pre-checked from the dashboard', 'rankit-agent-ready'); ?></strong>
                    <p style="margin:4px 0 0">
                        <?php
                        printf(
                            /* translators: %s: nom du bot pré-coché (ex. Meta-ExternalAgent) */
                            esc_html__('“%s” has been pre-checked in the AI crawlers list below. Click “Save configuration” at the bottom of the page to apply the block.', 'rankit-agent-ready'),
                            '<code style="background:rgba(217,119,6,0.15);padding:1px 6px;border-radius:3px">' . esc_html($rankagre_precheck_bot) . '</code>'
                        );
                        ?>
                    </p>
                    <?php if (empty($settings['bot_filter_enabled'])): ?>
                    <p style="margin:6px 0 0;font-size:12px">
                        <strong><?php esc_html_e('Note:', 'rankit-agent-ready'); ?></strong>
                        <?php esc_html_e('the “Enable filtering” master switch is currently off. You will also need to check it for the block to take effect.', 'rankit-agent-ready'); ?>
                    </p>
                    <?php endif; ?>
                </div>
                <button type="button"
                        class="rankagre-precheck-banner-close"
                        title="<?php esc_attr_e('Close', 'rankit-agent-ready'); ?>"
                        aria-label="<?php esc_attr_e('Close', 'rankit-agent-ready'); ?>"
                        style="flex-shrink:0;background:transparent;border:none;cursor:pointer;color:#92400e;padding:0;display:inline-flex;align-items:center">
                    <?php echo wp_kses(icon('x', ['size' => 18]), \RankitAgentReady\kses_svg()); ?>
                </button>
            </div>
            <?php endif; ?>

            <div id="rankagre-bot-filter-section" style="<?php echo esc_attr($rankagre_precheck_bot !== '' ? 'margin-top:24px;' : 'margin-top:32px;'); ?>padding-top:24px;border-top:1px solid #dcdcde"> <!-- v0.9.123 : déplacée après robots.txt, séparateur allégé -->
                <!-- v0.9.122 : titre et intro reformulés pour bien différencier
                     ce mécanisme (verrou serveur .htaccess, blocage HTTP 403
                     effectif) de la « Consigne robots.txt » plus haut qui est
                     déclarative. Avant 0.9.122, les deux sections étaient
                     titrées de façon ambiguë (« Politique d'accès » vs
                     « Filtrage des robots ») ce qui ne disait pas explicitement
                     que l'une est polie et l'autre est un verrou technique. -->
                <h2 class="title" style="margin-top:0;display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    <?php echo wp_kses(icon('lock', ['size' => 18]), \RankitAgentReady\kses_svg()); ?>
                    <?php esc_html_e('HTTP 403 filtering — Server lock (.htaccess)', 'rankit-agent-ready'); ?>
                    <span style="font-size:11px;font-weight:600;background:#dbeafe;color:#1e40af;padding:3px 9px;border-radius:12px;letter-spacing:0.3px;text-transform:uppercase">
                        <?php esc_html_e('Apache / LiteSpeed', 'rankit-agent-ready'); ?>
                    </span>
                </h2>
                <p class="description" style="max-width:760px">
                    <?php esc_html_e('Writes a block to your Apache site\'s .htaccess file that returns an HTTP 403 Forbidden error as soon as a targeted User-Agent tries to access it. The request is rejected BEFORE WordPress is loaded.', 'rankit-agent-ready'); ?>
                </p>
                <p class="description" style="max-width:760px;margin-top:8px;font-size:13px">
                    <strong style="color:#1a7e3f"><?php esc_html_e('✓ Effect:', 'rankit-agent-ready'); ?></strong>
                    <?php esc_html_e('physically blocks access, whether the bot is ethical or not. Typical savings: 30 to 50 ms of CPU and the entire database cost per blocked request.', 'rankit-agent-ready'); ?>
                    <br>
                    <strong style="color:#b07900"><?php esc_html_e('⚠ Limitation:', 'rankit-agent-ready'); ?></strong>
                    <?php esc_html_e('only works on Apache and LiteSpeed servers (~85% of WordPress hosting, including o2switch). On pure Nginx, this section has no effect.', 'rankit-agent-ready'); ?>
                </p>
                <?php
                /* v0.9.124 : note discrète remplaçant l'ancien encart ambre de 0.9.122
                   qui pointait vers la section « Détection des bots IA » en haut d'onglet.
                   Justification : depuis la réorganisation 0.9.123 (déplacement de la
                   section .htaccess juste après robots.txt), l'utilisateur lit trois
                   encarts pédagogiques en cascade — l'encart bleu comparatif, l'intro
                   robots.txt, l'intro .htaccess. Un quatrième encart (ambre) qui
                   réintroduit un troisième mécanisme distant créait une surcharge
                   cognitive. Le contenu reste utile (avertir d'un éventuel conflit
                   si le même bot est coché en détection ET en filtrage) mais ne
                   mérite pas le poids visuel d'un encart : une ligne italique
                   discrète suffit. */ ?>
                <p class="description" style="max-width:760px;margin-top:6px;font-size:12.5px;color:#646970;font-style:italic">
                    <?php esc_html_e('Note: not to be confused with “AI bot detection” at the top of the tab, which identifies AI crawlers to serve them Markdown (the opposite behavior).', 'rankit-agent-ready'); ?>
                </p>

                <details style="margin-top:14px;background:#f6f7f7;border-radius:4px;padding:10px 14px">
                    <summary style="cursor:pointer;font-weight:600"><?php esc_html_e('What is a web robot?', 'rankit-agent-ready'); ?></summary>
                    <p style="margin:10px 0 0;font-size:13px;line-height:1.55">
                        <?php esc_html_e('On the web, a robot (or “bot”, “crawler”) is an automated program that visits your site without human intervention. Some are useful (Googlebot, which indexes for its search engine), others are neutral (SEO tools like Ahrefs or Semrush that analyze the web), and others are resource-hungry or unwanted (content scrapers, bots that ignore standards). This section lets you block the ones you do not want consuming your server resources.', 'rankit-agent-ready'); ?>
                    </p>
                </details>

                <table class="form-table" role="presentation" style="margin-top:24px">
                    <tr>
                        <th scope="row"><?php esc_html_e('Enable filtering', 'rankit-agent-ready'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox"
                                       id="rankagre-bot-filter-master"
                                       class="rankagre-bot-filter-master"
                                       name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[bot_filter_enabled]"
                                       value="1" <?php checked($settings['bot_filter_enabled'] ?? 0, 1); ?>>
                                <strong><?php esc_html_e('Enable the .htaccess bot filtering block', 'rankit-agent-ready'); ?></strong>
                            </label>
                            <p class="description">
                                <?php esc_html_e('Global master switch. When disabled, the .htaccess filtering block is removed, regardless of the lists below. Lets you turn off the whole feature in one click without losing your configuration.', 'rankit-agent-ready'); ?>
                            </p>

                            <!-- v0.9.98 : Aperçu inline du bloc .htaccess généré ============
                                 Permet à l'admin de voir EXACTEMENT ce que le plugin écrit
                                 dans son .htaccess à la racine, sans accès FTP. Lecture
                                 à la demande via AJAX (pas de rendu PHP côté serveur dans
                                 la page admin pour ne pas leak le contenu via les outils de
                                 monitoring qui peuvent logger le DOM source).

                                 Sécurité :
                                  - nonce wp_create_nonce('rankagre_fetch_htaccess_block')
                                  - capability check côté endpoint AJAX
                                  - whitelist hardcodée des block_id valides
                                  - readonly sur le <pre> (pas de modification client)
                                  - textContent côté JS (jamais innerHTML) pour le contenu fetché -->
                            <div class="rankagre-htaccess-preview-wrap" style="margin-top:10px">
                                <button type="button"
                                        class="button button-secondary rankagre-htaccess-preview-toggle"
                                        data-rankagre-block-id="filter"
                                        data-rankagre-nonce="<?php echo esc_attr(wp_create_nonce('rankagre_fetch_htaccess_block')); ?>"
                                        aria-expanded="false"
                                        aria-controls="rankagre-htaccess-preview-filter"
                                        style="display:inline-flex;align-items:center;gap:6px;font-size:12px;padding:4px 10px;height:auto;line-height:1.4">
                                    <?php echo wp_kses(icon('eye', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                                    <span class="rankagre-htaccess-preview-label"><?php esc_html_e('View generated content', 'rankit-agent-ready'); ?></span>
                                    <?php echo wp_kses(icon('chevron-down', ['class' => 'rankagre-htaccess-preview-chevron', 'size' => 13]), \RankitAgentReady\kses_svg()); ?>
                                </button>
                                <span class="rankagre-htaccess-preview-meta" style="margin-left:10px;font-size:12px;color:#646970"></span>

                                <div id="rankagre-htaccess-preview-filter"
                                     class="rankagre-htaccess-preview-body"
                                     data-rankagre-block-id="filter"
                                     hidden
                                     style="margin-top:10px">
                                    <!-- État loading -->
                                    <div class="rankagre-htaccess-preview-loading" style="padding:14px 16px;background:#f6f7f7;border:1px dashed #c3c4c7;border-radius:4px;font-size:12px;color:#646970;font-style:italic">
                                        <?php esc_html_e('Loading…', 'rankit-agent-ready'); ?>
                                    </div>
                                    <!-- État content (rempli par JS) -->
                                    <div class="rankagre-htaccess-preview-content" hidden>
                                        <div class="rankagre-preview-card" style="margin:0">
                                            <div class="rankagre-preview-card-header">
                                                <?php echo wp_kses(icon('eye', ['size' => 16, 'class' => 'rankagre-preview-card-icon']), \RankitAgentReady\kses_svg()); ?>
                                                <span class="rankagre-preview-card-title"><?php esc_html_e('.htaccess filtering block', 'rankit-agent-ready'); ?></span>
                                                <span class="rankagre-preview-card-action" style="display:flex;gap:6px">
                                                    <button type="button" class="rankagre-htaccess-preview-refresh button-link" title="<?php esc_attr_e('Refresh', 'rankit-agent-ready'); ?>">
                                                        <?php echo wp_kses(icon('refresh-cw', ['size' => 12]), \RankitAgentReady\kses_svg()); ?>
                                                        <span><?php esc_html_e('Refresh', 'rankit-agent-ready'); ?></span>
                                                    </button>
                                                    <button type="button" class="rankagre-htaccess-preview-copy button-link" title="<?php esc_attr_e('Copy', 'rankit-agent-ready'); ?>">
                                                        <?php echo wp_kses(icon('copy', ['size' => 12]), \RankitAgentReady\kses_svg()); ?>
                                                        <span class="rankagre-htaccess-preview-copy-label"><?php esc_html_e('Copy', 'rankit-agent-ready'); ?></span>
                                                    </button>
                                                </span>
                                            </div>
                                            <pre class="rankagre-htaccess-preview-pre" readonly style="margin:0;max-height:340px;overflow:auto"></pre>
                                        </div>
                                        <p class="rankagre-htaccess-preview-footer description" style="margin:6px 0 0;font-size:11px"></p>
                                    </div>
                                    <!-- État absent (pas de bloc dans le fichier) -->
                                    <div class="rankagre-htaccess-preview-absent" hidden style="padding:14px 16px;background:#f0f6fc;border-left:4px solid #2271b1;border-radius:3px;font-size:12px;color:#1d3557">
                                        <strong><?php esc_html_e('No block currently injected', 'rankit-agent-ready'); ?></strong>
                                        <p class="rankagre-htaccess-preview-absent-msg" style="margin:4px 0 0"></p>
                                    </div>
                                    <!-- État no_file (pas de .htaccess du tout) -->
                                    <div class="rankagre-htaccess-preview-nofile" hidden style="padding:14px 16px;background:#f9f9f9;border:1px solid #dcdcde;border-radius:3px;font-size:12px;color:#50575e">
                                        <strong><?php esc_html_e('No .htaccess file at the root', 'rankit-agent-ready'); ?></strong>
                                        <p style="margin:4px 0 0"><?php esc_html_e('Your server probably does not use Apache (Nginx, native LiteSpeed), or the file has not been created yet. Filtering cannot be applied in this configuration.', 'rankit-agent-ready'); ?></p>
                                    </div>
                                    <!-- État error -->
                                    <div class="rankagre-htaccess-preview-error" hidden style="padding:14px 16px;background:#fee2e2;border-left:4px solid #dc2626;border-radius:3px;font-size:12px;color:#991b1b">
                                        <strong><?php esc_html_e('Error', 'rankit-agent-ready'); ?> : </strong>
                                        <span class="rankagre-htaccess-preview-error-msg"></span>
                                    </div>
                                </div>
                            </div>
                        </td>
                    </tr>
                </table>

                <!-- v0.9.98 : bandeau pédagogique affiché tant que le master switch est désactivé.
                     L'attribut data-rankagre-master-disabled-banner permet au JS de l'afficher/masquer
                     dynamiquement quand l'utilisateur coche/décoche le master switch.
                     L'état initial est piloté par PHP (style display) selon la valeur courante,
                     pour que l'affichage soit correct dès le premier rendu sans dépendre du JS. -->
                <div class="rankagre-bot-filter-master-disabled-banner"
                     data-rankagre-master-disabled-banner
                     style="<?php echo esc_attr(empty($settings['bot_filter_enabled']) ? '' : 'display:none;'); ?>margin:14px 0;padding:14px 18px;background:#fef9e7;border-left:4px solid #d97706;border-radius:3px;font-size:13px;line-height:1.55;color:#92400e">
                    <strong><?php echo wp_kses(icon('alert-triangle', ['class' => 'rankagre-bot-filter-banner-icon', 'size' => 14]), \RankitAgentReady\kses_svg()); ?>
                        <?php esc_html_e('Filtering disabled', 'rankit-agent-ready'); ?></strong>
                    <p style="margin:4px 0 0">
                        <?php esc_html_e('Check “Enable filtering” above to select bots to block. The lists below can be viewed, but their checkboxes cannot be changed while the master switch is off.', 'rankit-agent-ready'); ?>
                    </p>
                </div>

                <!-- Toolbar : Tout déplier / Tout replier -->
                <div class="rankagre-collapsible-toolbar" data-rankagre-collapsible-toolbar="bot-filter">
                    <button type="button" data-rankagre-collapsible-action="expand-all">
                        <?php echo wp_kses(\RankitAgentReady\icon('chevrons-down', ['size' => 13, 'class' => 'rankagre-toolbar-icon']), \RankitAgentReady\kses_svg()); ?>
                        <span><?php esc_html_e('Expand all', 'rankit-agent-ready'); ?></span>
                    </button>
                    <button type="button" data-rankagre-collapsible-action="collapse-all">
                        <?php echo wp_kses(\RankitAgentReady\icon('chevrons-up', ['size' => 13, 'class' => 'rankagre-toolbar-icon']), \RankitAgentReady\kses_svg()); ?>
                        <span><?php esc_html_e('Collapse all', 'rankit-agent-ready'); ?></span>
                    </button>
                </div>

                <!-- Sous-bloc 1 : Crawlers IA (warning ambre) -->
                <?php
                $ai_blocked = is_array($settings['bot_filter_ai_blocked'] ?? null) ? $settings['bot_filter_ai_blocked'] : [];
                $ai_bots = function_exists(__NAMESPACE__ . '\\ai_user_agents_categorized') ? ai_user_agents_categorized() : [];
                // Filtrer les non-IA (search engines)
                $ai_bots_filtered = array_filter($ai_bots, function ($meta) {
                    return ($meta['category'] ?? '') !== 'search';
                });
                $ai_count_total   = count($ai_bots_filtered);
                $ai_count_blocked = count($ai_blocked);
                // Trier par vendor pour un affichage cohérent
                uasort($ai_bots_filtered, function ($a, $b) {
                    return strcmp($a['vendor'] ?? '', $b['vendor'] ?? '');
                });
                ?>
                <details class="rankagre-collapsible"
                         data-rankagre-collapsible-variant="warning"
                         data-rankagre-collapsible-id="bot-filter-ai">
                    <summary>
                        <span class="rankagre-collapsible-summary-icon"><?php echo wp_kses(icon('alert-triangle', ['class' => 'rankagre-collapsible-summary-svg', 'size' => 18]), \RankitAgentReady\kses_svg()); ?></span>
                        <span class="rankagre-collapsible-summary-title"><?php esc_html_e('AI crawlers', 'rankit-agent-ready'); ?></span>
                        <span class="rankagre-collapsible-summary-meta">
                            <?php
                            if ($ai_count_blocked > 0) {
                                echo esc_html(sprintf(
                                    /* translators: %1$d: nombre bloqués, %2$d: total */
                                    __('%1$d blocked out of %2$d', 'rankit-agent-ready'),
                                    $ai_count_blocked,
                                    $ai_count_total
                                ));
                            } else {
                                echo esc_html(sprintf(
                                    /* translators: %d: nombre total de bots */
                                    _n('%d bot', '%d bots', $ai_count_total, 'rankit-agent-ready'),
                                    $ai_count_total
                                ));
                            }
                            ?>
                        </span>
                        <?php echo wp_kses(icon('chevron-down', ['class' => 'rankagre-collapsible-chevron', 'size' => 18]), \RankitAgentReady\kses_svg()); ?>
                    </summary>
                    <div class="rankagre-collapsible-body">
                        <p style="margin:0 0 12px">
                            <strong><?php esc_html_e('Blocking an AI crawler prevents your site from appearing in that AI\'s answers.', 'rankit-agent-ready'); ?></strong>
                            <?php esc_html_e('If your strategy is to be cited by AI (Claude, ChatGPT, Perplexity, Mistral, Gemini), do not check any box here. Only enable blocking for the AIs you explicitly want to prevent from reading and training on your content.', 'rankit-agent-ready'); ?>
                        </p>
                        <?php if (!empty($ai_bots_filtered)) : ?>
                        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:8px 14px;margin-top:8px">
                            <?php foreach ($ai_bots_filtered as $ua => $meta) :
                                $is_checked = in_array($ua, $ai_blocked, true);
                            ?>
                            <label style="display:flex;align-items:flex-start;gap:8px;padding:6px 8px;background:#fff;border:1px solid #e5e7eb;border-radius:3px;font-size:13px;cursor:pointer">
                                <input type="checkbox"
                                       name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[bot_filter_ai_blocked][]"
                                       value="<?php echo esc_attr($ua); ?>"
                                       <?php checked($is_checked); ?>
                                       data-bot-name="<?php echo esc_attr($ua); ?>"
                                       data-bot-vendor="<?php echo esc_attr($meta['vendor'] ?? ''); ?>"
                                       class="rankagre-bot-filter-ai-checkbox rankagre-bot-filter-input"
                                       style="margin-top:2px;flex-shrink:0">
                                <span>
                                    <strong><?php echo esc_html($ua); ?></strong>
                                    <span style="color:#646970"> — <?php echo esc_html($meta['vendor'] ?? ''); ?></span>
                                    <br><span style="color:#646970;font-size:12px"><?php echo esc_html(rankagre_i18n_bot_text((string) ($meta['description'] ?? ''))); ?></span>
                                </span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </details>

                <!-- Sous-bloc 2 : Crawlers SEO et commerciaux (sans warning) -->
                <?php
                $seo_blocked = is_array($settings['bot_filter_seo_blocked'] ?? null) ? $settings['bot_filter_seo_blocked'] : [];
                $seo_bots = function_exists(__NAMESPACE__ . '\\bot_filter_seo_list') ? bot_filter_seo_list() : [];
                $seo_count_total = count($seo_bots);
                $seo_count_blocked = count($seo_blocked);
                ?>
                <details class="rankagre-collapsible"
                         data-rankagre-collapsible-variant="info"
                         data-rankagre-collapsible-id="bot-filter-seo">
                    <summary>
                        <span class="rankagre-collapsible-summary-title"><?php esc_html_e('Commercial SEO crawlers', 'rankit-agent-ready'); ?></span>
                        <span class="rankagre-collapsible-summary-meta">
                            <?php
                            if ($seo_count_blocked > 0) {
                                echo esc_html(sprintf(
                                    /* translators: %1$d: nombre bloqués, %2$d: total */
                                    __('%1$d blocked out of %2$d', 'rankit-agent-ready'),
                                    $seo_count_blocked,
                                    $seo_count_total
                                ));
                            } else {
                                echo esc_html(sprintf(
                                    /* translators: %d: nombre total de bots */
                                    _n('%d bot', '%d bots', $seo_count_total, 'rankit-agent-ready'),
                                    $seo_count_total
                                ));
                            }
                            ?>
                        </span>
                        <?php echo wp_kses(icon('chevron-down', ['class' => 'rankagre-collapsible-chevron', 'size' => 18]), \RankitAgentReady\kses_svg()); ?>
                    </summary>
                    <div class="rankagre-collapsible-body">
                        <p style="margin:0 0 12px">
                            <?php esc_html_e('Commercial SEO tools. If you do NOT use their paid services (backlink analysis, SEO audits, competitor monitoring), blocking them saves bandwidth and CPU with no impact on your business or your SEO.', 'rankit-agent-ready'); ?>
                        </p>
                        <?php if (!empty($seo_bots)) :
                            // v1.0.0-rc3 : refactor visuel + ajout du toggle .htaccess.
                            // Pattern rankagre-bot-row aligné avec la section Crawlers IA.
                            // Chaque ligne porte 2 cadenas indépendants : robots.txt + .htaccess.
                            $htaccess_blocked = get_option('rankagre_blocked_htaccess', []);
                            if (!is_array($htaccess_blocked)) $htaccess_blocked = [];
                            $htaccess_supported = function_exists(__NAMESPACE__ . '\\htaccess_server_supported')
                                ? htaccess_server_supported() : false;
                            $htaccess_writable  = function_exists(__NAMESPACE__ . '\\htaccess_is_writable')
                                ? htaccess_is_writable() : false;
                        ?>
                        <?php if (!$htaccess_supported || !$htaccess_writable) : ?>
                        <p class="rankagre-bot-row-htaccess-warn" style="margin:0 0 12px;padding:8px 12px;background:#fef3c7;border-left:3px solid #d97706;font-size:12px;color:#92400e">
                            <?php
                            if (!$htaccess_supported) {
                                esc_html_e('Your server does not seem to support .htaccess directives (Nginx?). The .htaccess toggle is disabled.', 'rankit-agent-ready');
                            } else {
                                esc_html_e('The .htaccess file is not writable. The .htaccess toggle is disabled. Check the permissions of the ABSPATH/.htaccess file.', 'rankit-agent-ready');
                            }
                            ?>
                        </p>
                        <?php endif; ?>
                        <div class="rankagre-bot-rows-list" data-rankagre-bot-list="seo">
                            <?php foreach ($seo_bots as $ua => $meta) :
                                $is_robots_blocked   = in_array($ua, $seo_blocked, true);
                                $is_htaccess_blocked = in_array($ua, $htaccess_blocked, true);
                                $row_class = 'rankagre-bot-row rankagre-bot-row-dual';
                                if ($is_robots_blocked || $is_htaccess_blocked) $row_class .= ' is-any-blocked';
                            ?>
                            <div class="<?php echo esc_attr($row_class); ?>" data-bot="<?php echo esc_attr($ua); ?>">
                                <?php /* Cadenas 1 : robots.txt */ ?>
                                <button type="button"
                                        class="rankagre-lock-toggle rankagre-lock-robots <?php echo esc_attr($is_robots_blocked ? 'is-blocked' : 'is-allowed'); ?>"
                                        data-rankagre-master-controlled="1"
                                        data-bot="<?php echo esc_attr($ua); ?>"
                                        data-target="robots"
                                        data-state="<?php echo esc_attr($is_robots_blocked ? '1' : '0'); ?>"
                                        aria-label="<?php echo esc_attr($is_robots_blocked
                                            ? esc_attr__('Unblock via robots.txt', 'rankit-agent-ready')
                                            : esc_attr__('Block via robots.txt', 'rankit-agent-ready')); ?>"
                                        title="<?php esc_attr_e('robots.txt — politely asks the bot not to crawl', 'rankit-agent-ready'); ?>">
                                    <span class="lock-icon-open"><?php echo wp_kses(icon('lock-open', ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                                    <span class="lock-icon-closed"><?php echo wp_kses(icon('lock', ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                                    <span class="lock-target-label">robots.txt</span>
                                </button>

                                <?php /* Cadenas 2 : .htaccess */ ?>
                                <button type="button"
                                        class="rankagre-lock-toggle rankagre-lock-htaccess <?php echo esc_attr($is_htaccess_blocked ? 'is-blocked' : 'is-allowed'); ?>"
                                        data-rankagre-master-controlled="1"
                                        data-bot="<?php echo esc_attr($ua); ?>"
                                        data-target="htaccess"
                                        data-state="<?php echo esc_attr($is_htaccess_blocked ? '1' : '0'); ?>"
                                        <?php disabled(!$htaccess_supported || !$htaccess_writable, true); ?>
                                        aria-label="<?php echo esc_attr($is_htaccess_blocked
                                            ? esc_attr__('Unblock via .htaccess', 'rankit-agent-ready')
                                            : esc_attr__('Block via .htaccess', 'rankit-agent-ready')); ?>"
                                        title="<?php esc_attr_e('.htaccess — hard HTTP 403 block, cannot be bypassed by the bot', 'rankit-agent-ready'); ?>">
                                    <span class="lock-icon-open"><?php echo wp_kses(icon('lock-open', ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                                    <span class="lock-icon-closed"><?php echo wp_kses(icon('lock', ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                                    <span class="lock-target-label">.htaccess</span>
                                </button>

                                <span class="rankagre-bot-name"><?php echo esc_html($ua); ?></span>
                                <span class="rankagre-bot-vendor"><?php echo esc_html($meta['vendor'] ?? ''); ?></span>
                                <span class="rankagre-bot-desc"><?php echo esc_html(rankagre_i18n_bot_text((string) ($meta['description'] ?? ''))); ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </details>

                <!-- Sous-bloc 3 : Scrapers commerciaux divers -->
                <?php
                $commercial_blocked = is_array($settings['bot_filter_commercial_blocked'] ?? null) ? $settings['bot_filter_commercial_blocked'] : [];
                $commercial_bots = function_exists(__NAMESPACE__ . '\\bot_filter_commercial_list') ? bot_filter_commercial_list() : [];
                $commercial_count_total = count($commercial_bots);
                $commercial_count_blocked = count($commercial_blocked);
                ?>
                <details class="rankagre-collapsible"
                         data-rankagre-collapsible-variant="info"
                         data-rankagre-collapsible-id="bot-filter-commercial">
                    <summary>
                        <span class="rankagre-collapsible-summary-title"><?php esc_html_e('Commercial scrapers and resource-hungry bots', 'rankit-agent-ready'); ?></span>
                        <span class="rankagre-collapsible-summary-meta">
                            <?php
                            if ($commercial_count_blocked > 0) {
                                echo esc_html(sprintf(
                                    /* translators: %1$d: nombre bloqués, %2$d: total */
                                    __('%1$d blocked out of %2$d', 'rankit-agent-ready'),
                                    $commercial_count_blocked,
                                    $commercial_count_total
                                ));
                            } else {
                                echo esc_html(sprintf(
                                    /* translators: %d: nombre total de bots */
                                    _n('%d bot', '%d bots', $commercial_count_total, 'rankit-agent-ready'),
                                    $commercial_count_total
                                ));
                            }
                            ?>
                        </span>
                        <?php echo wp_kses(icon('chevron-down', ['class' => 'rankagre-collapsible-chevron', 'size' => 18]), \RankitAgentReady\kses_svg()); ?>
                    </summary>
                    <div class="rankagre-collapsible-body">
                        <p style="margin:0 0 12px">
                            <?php esc_html_e('Bots that consume resources without providing any value (no SEO visibility, no AI, just content extraction for third-party commercial databases).', 'rankit-agent-ready'); ?>
                        </p>
                        <?php if (!empty($commercial_bots)) :
                            // v1.0.0-rc3 : refactor visuel + ajout du toggle .htaccess.
                            // Même pattern que la boîte SEO ci-dessus.
                            // On réutilise $htaccess_blocked / $htaccess_supported / $htaccess_writable
                            // calculés plus haut dans la même fonction.
                            if (!isset($htaccess_blocked)) {
                                $htaccess_blocked = get_option('rankagre_blocked_htaccess', []);
                                if (!is_array($htaccess_blocked)) $htaccess_blocked = [];
                            }
                            if (!isset($htaccess_supported)) {
                                $htaccess_supported = function_exists(__NAMESPACE__ . '\\htaccess_server_supported')
                                    ? htaccess_server_supported() : false;
                            }
                            if (!isset($htaccess_writable)) {
                                $htaccess_writable = function_exists(__NAMESPACE__ . '\\htaccess_is_writable')
                                    ? htaccess_is_writable() : false;
                            }
                        ?>
                        <div class="rankagre-bot-rows-list" data-rankagre-bot-list="commercial">
                            <?php foreach ($commercial_bots as $ua => $meta) :
                                $is_robots_blocked   = in_array($ua, $commercial_blocked, true);
                                $is_htaccess_blocked = in_array($ua, $htaccess_blocked, true);
                                $row_class = 'rankagre-bot-row rankagre-bot-row-dual';
                                if ($is_robots_blocked || $is_htaccess_blocked) $row_class .= ' is-any-blocked';
                            ?>
                            <div class="<?php echo esc_attr($row_class); ?>" data-bot="<?php echo esc_attr($ua); ?>">
                                <?php /* Cadenas 1 : robots.txt */ ?>
                                <button type="button"
                                        class="rankagre-lock-toggle rankagre-lock-robots <?php echo esc_attr($is_robots_blocked ? 'is-blocked' : 'is-allowed'); ?>"
                                        data-rankagre-master-controlled="1"
                                        data-bot="<?php echo esc_attr($ua); ?>"
                                        data-target="robots"
                                        data-state="<?php echo esc_attr($is_robots_blocked ? '1' : '0'); ?>"
                                        aria-label="<?php echo esc_attr($is_robots_blocked
                                            ? esc_attr__('Unblock via robots.txt', 'rankit-agent-ready')
                                            : esc_attr__('Block via robots.txt', 'rankit-agent-ready')); ?>"
                                        title="<?php esc_attr_e('robots.txt — politely asks the bot not to crawl', 'rankit-agent-ready'); ?>">
                                    <span class="lock-icon-open"><?php echo wp_kses(icon('lock-open', ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                                    <span class="lock-icon-closed"><?php echo wp_kses(icon('lock', ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                                    <span class="lock-target-label">robots.txt</span>
                                </button>

                                <?php /* Cadenas 2 : .htaccess */ ?>
                                <button type="button"
                                        class="rankagre-lock-toggle rankagre-lock-htaccess <?php echo esc_attr($is_htaccess_blocked ? 'is-blocked' : 'is-allowed'); ?>"
                                        data-rankagre-master-controlled="1"
                                        data-bot="<?php echo esc_attr($ua); ?>"
                                        data-target="htaccess"
                                        data-state="<?php echo esc_attr($is_htaccess_blocked ? '1' : '0'); ?>"
                                        <?php disabled(!$htaccess_supported || !$htaccess_writable, true); ?>
                                        aria-label="<?php echo esc_attr($is_htaccess_blocked
                                            ? esc_attr__('Unblock via .htaccess', 'rankit-agent-ready')
                                            : esc_attr__('Block via .htaccess', 'rankit-agent-ready')); ?>"
                                        title="<?php esc_attr_e('.htaccess — hard HTTP 403 block, cannot be bypassed by the bot', 'rankit-agent-ready'); ?>">
                                    <span class="lock-icon-open"><?php echo wp_kses(icon('lock-open', ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                                    <span class="lock-icon-closed"><?php echo wp_kses(icon('lock', ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                                    <span class="lock-target-label">.htaccess</span>
                                </button>

                                <span class="rankagre-bot-name"><?php echo esc_html($ua); ?></span>
                                <span class="rankagre-bot-vendor"><?php echo esc_html($meta['vendor'] ?? ''); ?></span>
                                <span class="rankagre-bot-desc"><?php echo esc_html(rankagre_i18n_bot_text((string) ($meta['description'] ?? ''))); ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </details>

                <!-- Sous-bloc 4 : Patterns custom -->
                <?php
                $custom_raw_for_count = (string) ($settings['bot_filter_custom_patterns'] ?? '');
                $custom_count = $custom_raw_for_count === ''
                    ? 0
                    : count(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $custom_raw_for_count))));
                ?>
                <details class="rankagre-collapsible"
                         data-rankagre-collapsible-variant="neutral"
                         data-rankagre-collapsible-id="bot-filter-custom">
                    <summary>
                        <span class="rankagre-collapsible-summary-title"><?php esc_html_e('Custom patterns', 'rankit-agent-ready'); ?></span>
                        <span class="rankagre-collapsible-summary-meta">
                            <?php
                            if ($custom_count > 0) {
                                echo esc_html(sprintf(
                                    /* translators: %d: nombre de patterns custom définis */
                                    _n('%d pattern defined', '%d patterns defined', $custom_count, 'rankit-agent-ready'),
                                    $custom_count
                                ));
                            } else {
                                esc_html_e('no patterns', 'rankit-agent-ready');
                            }
                            ?>
                        </span>
                        <?php echo wp_kses(icon('chevron-down', ['class' => 'rankagre-collapsible-chevron', 'size' => 18]), \RankitAgentReady\kses_svg()); ?>
                    </summary>
                    <div class="rankagre-collapsible-body">
                        <p style="margin:0 0 10px">
                            <?php esc_html_e('Add your own User-Agent patterns to block (one per line). Case-insensitive partial match: “botlapeste” will block “botlapeste/1.0”, “EvilBotLaPeste”, etc.', 'rankit-agent-ready'); ?>
                        </p>
                        <textarea name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[bot_filter_custom_patterns]"
                                  class="large-text code rankagre-bot-filter-input"
                                  rows="6"
                                  cols="60"
                                  placeholder="botlapeste&#10;SuperScrap/&#10;EvilCrawler"><?php echo esc_textarea($settings['bot_filter_custom_patterns'] ?? ''); ?></textarea>
                        <p class="description" style="margin-top:6px;font-size:12px">
                            <?php esc_html_e('Limits: 50 patterns max, 100 characters per line, alphanumeric + . _ - + / space only. Bots on the permanent allowlist (Googlebot, Bingbot, Brave, etc.) are filtered out automatically and cannot be added here, for safety.', 'rankit-agent-ready'); ?>
                        </p>
                        <details style="margin-top:10px">
                            <summary style="cursor:pointer;font-size:12px;color:#2271b1"><?php esc_html_e('How do you identify the bots hammering your site?', 'rankit-agent-ready'); ?></summary>
                            <p style="margin:8px 0 0;font-size:12px;color:#50575e">
                                <?php esc_html_e('If you have SSH access to your server, run this command to see the most active User-Agents in your Apache logs over the last 24 hours:', 'rankit-agent-ready'); ?>
                            </p>
                            <pre style="margin:6px 0 0;padding:8px 10px;background:#23282d;color:#c9d1d9;border-radius:3px;font-size:11px;overflow-x:auto"><code>tail -10000 /var/log/apache2/access.log | awk -F\" '{print $6}' | sort | uniq -c | sort -rn | head -20</code></pre>
                            <p style="margin:6px 0 0;font-size:12px;color:#50575e">
                                <?php esc_html_e('The exact log path varies by host (cPanel, OVH, o2switch, etc.). Check your hosting control panel to find it.', 'rankit-agent-ready'); ?>
                            </p>
                        </details>
                    </div>
                </details>

                <!-- Liste blanche permanente (lecture seule, pédagogique) -->
                <?php
                $whitelist = function_exists(__NAMESPACE__ . '\\bot_filter_whitelist') ? bot_filter_whitelist() : [];
                $whitelist_count = count($whitelist);
                ?>
                <details class="rankagre-collapsible"
                         data-rankagre-collapsible-variant="success"
                         data-rankagre-collapsible-id="bot-filter-whitelist">
                    <summary>
                        <span class="rankagre-collapsible-summary-icon"><?php echo wp_kses(icon('shield', ['class' => 'rankagre-collapsible-summary-svg', 'size' => 18]), \RankitAgentReady\kses_svg()); ?></span>
                        <span class="rankagre-collapsible-summary-title"><?php esc_html_e('Permanent allowlist (protected bots)', 'rankit-agent-ready'); ?></span>
                        <span class="rankagre-collapsible-summary-meta">
                            <?php
                            echo esc_html(sprintf(
                                /* translators: %d: nombre de robots protégés */
                                _n('%d protected bot', '%d protected bots', $whitelist_count, 'rankit-agent-ready'),
                                $whitelist_count
                            ));
                            ?>
                        </span>
                        <?php echo wp_kses(icon('chevron-down', ['class' => 'rankagre-collapsible-chevron', 'size' => 18]), \RankitAgentReady\kses_svg()); ?>
                    </summary>
                    <div class="rankagre-collapsible-body">
                        <p style="margin:0 0 12px">
                            <?php esc_html_e('The following bots CANNOT be blocked through this interface, for safety. One wrong click on Googlebot can cost thousands of euros in ad revenue; blocking Brave simultaneously cuts visibility in Mistral, Perplexity and Claude.', 'rankit-agent-ready'); ?>
                        </p>
                        <?php if (!empty($whitelist)) : ?>
                        <table class="widefat striped" style="background:#fff;font-size:12px">
                            <thead>
                                <tr>
                                    <th style="width:25%"><?php esc_html_e('Bot', 'rankit-agent-ready'); ?></th>
                                    <th style="width:35%"><?php esc_html_e('Protection reason', 'rankit-agent-ready'); ?></th>
                                    <th><?php esc_html_e('Impact if blocked', 'rankit-agent-ready'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($whitelist as $bot => $meta) : ?>
                                    <tr>
                                        <td><code><?php echo esc_html($bot); ?></code></td>
                                        <td><?php echo esc_html(rankagre_i18n_bot_text((string) ($meta['reason'] ?? ''))); ?></td>
                                        <td style="color:#92400e"><?php echo esc_html(rankagre_i18n_bot_text((string) ($meta['impact'] ?? ''))); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php endif; ?>
                        <p style="margin:10px 0 0;font-size:12px;color:#50575e">
                            <?php esc_html_e('To block one of these bots anyway, you must edit your .htaccess file manually. Be sure of your strategy first.', 'rankit-agent-ready'); ?>
                        </p>
                    </div>
                </details>

                <!-- Modale de confirmation IA + script -->
                <?php rankagre_js_open(); ?>
                /* === Gestion des collapsibles : persistance localStorage et toolbar === */
                (function() {
                    var STORAGE_PREFIX = 'rankagre_collapsible_';
                    var collapsibles = document.querySelectorAll('details.rankagre-collapsible[data-rankagre-collapsible-id]');
                    if (!collapsibles.length) return;

                    // Restaurer l'état au chargement (si entrée localStorage existe)
                    collapsibles.forEach(function(d) {
                        var id = d.getAttribute('data-rankagre-collapsible-id');
                        if (!id) return;
                        try {
                            var stored = window.localStorage.getItem(STORAGE_PREFIX + id);
                            if (stored === '1') d.setAttribute('open', '');
                            else if (stored === '0') d.removeAttribute('open');
                        } catch (e) { /* localStorage indispo (private browsing, etc.) : on ignore */ }
                    });

                    // Persister à chaque ouverture/fermeture
                    collapsibles.forEach(function(d) {
                        d.addEventListener('toggle', function() {
                            var id = d.getAttribute('data-rankagre-collapsible-id');
                            if (!id) return;
                            try {
                                window.localStorage.setItem(STORAGE_PREFIX + id, d.open ? '1' : '0');
                            } catch (e) { /* idem */ }
                        });
                    });

                    // Toolbar "Tout déplier / Tout replier" (scopée au container parent)
                    document.querySelectorAll('[data-rankagre-collapsible-toolbar]').forEach(function(toolbar) {
                        var scope = toolbar.getAttribute('data-rankagre-collapsible-toolbar');
                        toolbar.querySelectorAll('button[data-rankagre-collapsible-action]').forEach(function(btn) {
                            btn.addEventListener('click', function() {
                                var action = btn.getAttribute('data-rankagre-collapsible-action');
                                var open = (action === 'expand-all');
                                // Cible toutes les details qui ont un data-rankagre-collapsible-id matchant le scope
                                // (pour 'bot-filter', tous les ids commençant par 'bot-filter-')
                                var targets = document.querySelectorAll('details.rankagre-collapsible[data-rankagre-collapsible-id^="' + scope + '"]');
                                targets.forEach(function(d) {
                                    if (open) d.setAttribute('open', '');
                                    else d.removeAttribute('open');
                                    // Déclencher manuellement l'event toggle pour persister
                                    d.dispatchEvent(new Event('toggle'));
                                });
                            });
                        });
                    });
                })();
                <?php rankagre_js_close(); ?>
                <!-- v0.9.98 : Master switch — désactive les inputs filtrage tant que pas coché -->
                <?php rankagre_js_open(); ?>
                (function() {
                    var master = document.getElementById('rankagre-bot-filter-master');
                    if (!master) return;

                    var inputs = document.querySelectorAll('.rankagre-bot-filter-input');
                    var banner = document.querySelector('[data-rankagre-master-disabled-banner]');

                    /* v1.0.0-rc16 : les boutons cadenas (rankagre-lock-toggle) des sections
                       "Crawlers SEO commerciaux" et "Scrapers commerciaux divers" doivent
                       aussi réagir au master switch. On les marque avec
                       data-rankagre-master-controlled="1" pour les sélectionner sans
                       embarquer les autres .rankagre-lock-toggle (ex. ceux du dashboard).
                       On mémorise leur état disabled initial (posé par le serveur si
                       Nginx ou htaccess non writable) pour ne pas l'écraser quand on
                       réactive le master. */
                    var lockButtons = document.querySelectorAll('.rankagre-lock-toggle[data-rankagre-master-controlled="1"]');
                    var lockInitialDisabled = new WeakMap();
                    lockButtons.forEach(function(btn) {
                        lockInitialDisabled.set(btn, btn.disabled);
                    });

                    /* applyMasterState : reflète l'état du master switch sur :
                        - le `disabled` de chaque input filtrage (case ou textarea)
                        - le `style.opacity` du label parent (feedback visuel grisé)
                        - le `cursor` du label parent (interdit visuellement)
                        - l'affichage du bandeau pédagogique
                       Note : on NE TOUCHE PAS aux valeurs cochées (`checked`).
                       Si l'admin avait coché des cases puis désactive le master switch,
                       les valeurs restent en BDD au save, et seront réactivées telles
                       quelles au prochain cochage du master. C'est volontaire pour
                       préserver la configuration entre activations/désactivations. */
                    function applyMasterState() {
                        var enabled = master.checked;
                        inputs.forEach(function(input) {
                            input.disabled = !enabled;
                            // Style visuel sur le parent (label ou textarea wrapper)
                            var label = input.closest('label');
                            if (label) {
                                label.style.opacity = enabled ? '1' : '0.5';
                                label.style.cursor = enabled ? 'pointer' : 'not-allowed';
                            } else {
                                // Cas textarea : pas de label parent, on style l'élément directement
                                input.style.opacity = enabled ? '1' : '0.5';
                                input.style.cursor = enabled ? '' : 'not-allowed';
                            }
                        });
                        /* v1.0.0-rc16 : boutons cadenas. Si master ON, on restaure le
                           disabled initial (peut être true si serveur Nginx ou non writable
                           pour les boutons .htaccess). Si master OFF, on force disabled. */
                        lockButtons.forEach(function(btn) {
                            if (enabled) {
                                btn.disabled = lockInitialDisabled.get(btn) === true;
                            } else {
                                btn.disabled = true;
                            }
                        });
                        if (banner) {
                            banner.style.display = enabled ? 'none' : '';
                        }
                    }

                    master.addEventListener('change', applyMasterState);
                    // État initial au chargement (cohérent avec la valeur server-side)
                    applyMasterState();
                })();
                <?php rankagre_js_close(); ?>
                <!-- v0.9.98 : Pré-cochage depuis le dashboard analytics
                     Si la bannière de pré-cochage est présente, on récupère le nom du bot
                     depuis son data-attribute (déjà sanitizé côté serveur via whitelist
                     ai_user_agents) et on coche automatiquement la case correspondante
                     dans la liste Crawlers IA.

                     Comportement :
                      1. Trouver la checkbox correspondant au bot (data-bot-name="...")
                      2. La cocher si pas déjà cochée
                      3. Déclencher l'event 'change' pour que la confirmation modale IA
                         habituelle s'affiche (elle est gérée par un autre script).
                      4. Le focus visuel : faire briller brièvement la case pour signaler
                         où c'est dans la longue liste.

                     Sécurité :
                      - Le nom du bot vient d'un data-attribute écrit par PHP avec esc_attr,
                        après triple validation côté serveur (whitelist ai_user_agents +
                        whitelist permanente bot_filter_is_whitelisted + cap longueur).
                      - JS utilise getAttribute() puis match strict sur data-bot-name dans
                        le DOM. Pas d'injection possible. -->
                <?php rankagre_js_open(); ?>
                (function() {
                    var banner = document.querySelector('[data-rankagre-precheck-banner]');
                    if (!banner) return;
                    var bot = banner.getAttribute('data-rankagre-precheck-bot') || '';
                    if (!bot) return;

                    // Bouton de fermeture de la bannière
                    var closeBtn = banner.querySelector('.rankagre-precheck-banner-close');
                    if (closeBtn) {
                        closeBtn.addEventListener('click', function() {
                            banner.style.display = 'none';
                        });
                    }

                    // Trouve la checkbox correspondante par data-bot-name (attribut hardcodé serveur)
                    var checkbox = document.querySelector(
                        'input.rankagre-bot-filter-ai-checkbox[data-bot-name="' + CSS.escape(bot) + '"]'
                    );
                    if (!checkbox) return;

                    // Déplie le details parent (Crawlers IA) si replié
                    var details = checkbox.closest('details.rankagre-collapsible');
                    if (details && !details.open) {
                        details.open = true;
                    }

                    // Si pas déjà cochée, cocher et déclencher la modale de confirmation IA
                    // (gérée par le script suivant dans cette page).
                    // Si déjà cochée, ne rien faire (déjà bloqué).
                    if (!checkbox.checked) {
                        // Délai de 200ms : laisse le navigateur peindre la page d'abord,
                        // sinon la modale natif window.confirm() apparaît avant que
                        // l'utilisateur ait vu où on est sur la page.
                        setTimeout(function() {
                            checkbox.checked = true;
                            // Dispatch 'change' pour déclencher la modale de confirmation IA
                            checkbox.dispatchEvent(new Event('change', { bubbles: true }));
                            // Focus visuel : encadrer brièvement la ligne pour repérage
                            var label = checkbox.closest('label');
                            if (label) {
                                var origBg = label.style.background;
                                var origTransition = label.style.transition;
                                label.style.transition = 'background 800ms ease-out';
                                label.style.background = '#fef3c7';
                                setTimeout(function() {
                                    label.style.background = origBg;
                                    setTimeout(function() {
                                        label.style.transition = origTransition;
                                    }, 850);
                                }, 50);
                            }
                            // Scroll vers la checkbox après que la modale soit fermée
                            // (on attend un peu car window.confirm bloque le thread JS)
                            setTimeout(function() {
                                if (checkbox.checked) {
                                    checkbox.scrollIntoView({ behavior: 'smooth', block: 'center' });
                                }
                            }, 100);
                        }, 200);
                    } else {
                        // Le bot était déjà coché — focus visuel quand même
                        var label = checkbox.closest('label');
                        if (label) {
                            label.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        }
                    }
                })();
                <?php rankagre_js_close(); ?>
                <!-- v0.9.98 : Aperçu inline du bloc .htaccess généré (AJAX à la demande) -->
                <?php rankagre_js_open(); ?>
                (function() {
                    var ajaxUrl = '<?php echo esc_js(admin_url('admin-ajax.php')); ?>';
                    var toggle = document.querySelector('.rankagre-htaccess-preview-toggle[data-rankagre-block-id="filter"]');
                    if (!toggle) return;
                    var blockId = toggle.getAttribute('data-rankagre-block-id') || '';
                    var nonce = toggle.getAttribute('data-rankagre-nonce') || '';
                    var body = document.getElementById('rankagre-htaccess-preview-' + blockId);
                    if (!body) return;

                    // Récupération des sous-éléments (états)
                    var loading = body.querySelector('.rankagre-htaccess-preview-loading');
                    var content = body.querySelector('.rankagre-htaccess-preview-content');
                    var pre = body.querySelector('.rankagre-htaccess-preview-pre');
                    var footer = body.querySelector('.rankagre-htaccess-preview-footer');
                    var absent = body.querySelector('.rankagre-htaccess-preview-absent');
                    var absentMsg = body.querySelector('.rankagre-htaccess-preview-absent-msg');
                    var nofile = body.querySelector('.rankagre-htaccess-preview-nofile');
                    var error = body.querySelector('.rankagre-htaccess-preview-error');
                    var errorMsg = body.querySelector('.rankagre-htaccess-preview-error-msg');
                    var refreshBtn = body.querySelector('.rankagre-htaccess-preview-refresh');
                    var copyBtn = body.querySelector('.rankagre-htaccess-preview-copy');
                    var copyLabel = body.querySelector('.rankagre-htaccess-preview-copy-label');
                    var chevron = toggle.querySelector('.rankagre-htaccess-preview-chevron');
                    var labelEl = toggle.querySelector('.rankagre-htaccess-preview-label');
                    var metaEl = toggle.parentElement.querySelector('.rankagre-htaccess-preview-meta');

                    // Cache des résultats pour éviter de spammer l'AJAX
                    var lastFetchTimestamp = 0;
                    var FETCH_THROTTLE_MS = 1500;

                    function showState(stateName) {
                        // Masque tous les états par défaut, puis affiche celui demandé
                        [loading, content, absent, nofile, error].forEach(function(el) {
                            if (el) el.hidden = true;
                        });
                        var target = body.querySelector('.rankagre-htaccess-preview-' + stateName);
                        if (target) target.hidden = false;
                    }

                    function formatRelativeTime(unixTimestamp) {
                        if (!unixTimestamp) return '';
                        var diff = Math.floor((Date.now() / 1000) - unixTimestamp);
                        if (diff < 60) return '<?php echo esc_js(__('just now', 'rankit-agent-ready')); ?>';
                        if (diff < 3600) {
                            var min = Math.floor(diff / 60);
                            return '<?php echo esc_js(__('ago', 'rankit-agent-ready')); ?> ' + min + ' min';
                        }
                        if (diff < 86400) {
                            var h = Math.floor(diff / 3600);
                            return '<?php echo esc_js(__('ago', 'rankit-agent-ready')); ?> ' + h + ' h';
                        }
                        var d = new Date(unixTimestamp * 1000);
                        return d.toLocaleString();
                    }

                    function renderResponse(data) {
                        if (!data) {
                            showState('error');
                            if (errorMsg) errorMsg.textContent = '<?php echo esc_js(__('Invalid response.', 'rankit-agent-ready')); ?>';
                            return;
                        }
                        var state = data.state || '';
                        if (state === 'present') {
                            showState('content');
                            // textContent = sécurité maximale, jamais innerHTML
                            if (pre) pre.textContent = data.block || '';
                            if (footer) {
                                var lines = data.lines || 0;
                                var when = data.mtime ? formatRelativeTime(data.mtime) : '';
                                var msg = lines + ' <?php echo esc_js(__('lines', 'rankit-agent-ready')); ?>';
                                if (when) msg += ' · <?php echo esc_js(__('last modified:', 'rankit-agent-ready')); ?> ' + when;
                                footer.textContent = msg;
                            }
                            if (metaEl) metaEl.textContent = (data.lines || 0) + ' <?php echo esc_js(__('lines', 'rankit-agent-ready')); ?>';
                        } else if (state === 'absent') {
                            showState('absent');
                            if (absentMsg) absentMsg.textContent = data.message || '';
                            if (metaEl) metaEl.textContent = '<?php echo esc_js(__('not injected', 'rankit-agent-ready')); ?>';
                        } else if (state === 'no_file') {
                            showState('nofile');
                            if (metaEl) metaEl.textContent = '<?php echo esc_js(__('no .htaccess', 'rankit-agent-ready')); ?>';
                        } else {
                            showState('error');
                            if (errorMsg) errorMsg.textContent = '<?php echo esc_js(__('Unknown status.', 'rankit-agent-ready')); ?>';
                        }
                    }

                    function fetchBlock() {
                        // Throttle : évite les multiples clics rapides
                        var now = Date.now();
                        if (now - lastFetchTimestamp < FETCH_THROTTLE_MS) return;
                        lastFetchTimestamp = now;

                        showState('loading');

                        var fd = new FormData();
                        fd.append('action', 'rankagre_fetch_htaccess_block');
                        fd.append('_ajax_nonce', nonce);
                        fd.append('block_id', blockId);

                        fetch(ajaxUrl, {
                            method: 'POST',
                            body: fd,
                            credentials: 'same-origin'
                        })
                        .then(function(r) { return r.json(); })
                        .then(function(json) {
                            if (json && json.success && json.data) {
                                renderResponse(json.data);
                            } else if (json && !json.success && json.data) {
                                showState('error');
                                if (errorMsg) errorMsg.textContent = json.data.message || '<?php echo esc_js(__('Unknown error.', 'rankit-agent-ready')); ?>';
                            } else {
                                showState('error');
                                if (errorMsg) errorMsg.textContent = '<?php echo esc_js(__('Unexpected response.', 'rankit-agent-ready')); ?>';
                            }
                        })
                        .catch(function() {
                            showState('error');
                            if (errorMsg) errorMsg.textContent = '<?php echo esc_js(__('Network request failed.', 'rankit-agent-ready')); ?>';
                        });
                    }

                    // Toggle du bouton principal
                    toggle.addEventListener('click', function(e) {
                        e.preventDefault();
                        var isOpen = !body.hidden;
                        if (isOpen) {
                            body.hidden = true;
                            toggle.setAttribute('aria-expanded', 'false');
                            if (chevron) chevron.style.transform = '';
                            if (labelEl) labelEl.textContent = '<?php echo esc_js(__('View generated content', 'rankit-agent-ready')); ?>';
                            if (metaEl) metaEl.textContent = '';
                        } else {
                            body.hidden = false;
                            toggle.setAttribute('aria-expanded', 'true');
                            if (chevron) chevron.style.transform = 'rotate(180deg)';
                            if (labelEl) labelEl.textContent = '<?php echo esc_js(__('Hide', 'rankit-agent-ready')); ?>';
                            fetchBlock();
                        }
                    });

                    // Bouton refresh
                    if (refreshBtn) {
                        refreshBtn.addEventListener('click', function(e) {
                            e.preventDefault();
                            fetchBlock();
                        });
                    }

                    // Bouton copier
                    if (copyBtn) {
                        copyBtn.addEventListener('click', function(e) {
                            e.preventDefault();
                            if (!pre || !pre.textContent) return;
                            var text = pre.textContent;
                            // Utilise l'API moderne, fallback sur execCommand
                            if (navigator.clipboard && navigator.clipboard.writeText) {
                                navigator.clipboard.writeText(text).then(function() {
                                    if (copyLabel) {
                                        var original = copyLabel.textContent;
                                        copyLabel.textContent = '<?php echo esc_js(__('Copied!', 'rankit-agent-ready')); ?>';
                                        setTimeout(function() {
                                            copyLabel.textContent = original;
                                        }, 1500);
                                    }
                                }).catch(function() {
                                    fallbackCopy(text);
                                });
                            } else {
                                fallbackCopy(text);
                            }
                        });
                    }

                    function fallbackCopy(text) {
                        var ta = document.createElement('textarea');
                        ta.value = text;
                        ta.style.position = 'fixed';
                        ta.style.left = '-9999px';
                        document.body.appendChild(ta);
                        ta.select();
                        try { document.execCommand('copy'); } catch (e) {}
                        document.body.removeChild(ta);
                        if (copyLabel) {
                            var original = copyLabel.textContent;
                            copyLabel.textContent = '<?php echo esc_js(__('Copied!', 'rankit-agent-ready')); ?>';
                            setTimeout(function() { copyLabel.textContent = original; }, 1500);
                        }
                    }
                })();
                <?php rankagre_js_close(); ?>
                <!-- Modale de confirmation IA + script -->
                <?php rankagre_js_open(); ?>
                (function() {
                    var checkboxes = document.querySelectorAll('.rankagre-bot-filter-ai-checkbox');
                    if (!checkboxes.length) return;

                    checkboxes.forEach(function(cb) {
                        cb.addEventListener('change', function(e) {
                            // Confirmation uniquement au COCHAGE (pas au décochage)
                            if (!e.target.checked) return;
                            var botName = e.target.getAttribute('data-bot-name') || '';
                            var vendor = e.target.getAttribute('data-bot-vendor') || '';
                            var msg = '\u26a0 ' + <?php echo wp_json_encode(__('Confirmation required', 'rankit-agent-ready')); ?> + '\n\n'
                                    + <?php echo wp_json_encode(__('You are about to block:', 'rankit-agent-ready')); ?> + ' ' + botName + ' (' + vendor + ')\n\n'
                                    + <?php echo wp_json_encode(__('This block will prevent your site from appearing in this AI\'s answers.', 'rankit-agent-ready')); ?> + '\n'
                                    + <?php echo wp_json_encode(__('This action can be undone (uncheck the box to restore access).', 'rankit-agent-ready')); ?> + '\n\n'
                                    + <?php echo wp_json_encode(__('Confirm the block?', 'rankit-agent-ready')); ?>;
                            if (!window.confirm(msg)) {
                                e.target.checked = false;
                            }
                        });
                    });
                })();
                <?php rankagre_js_close(); ?>
            </div>

            <?php /* v0.9.0 : section « Crawlers IA reconnus par le plugin » supprimée car redondante avec la nouvelle UI Politique d'accès qui affiche déjà tous les bots groupés par catégorie */ ?>

            <?php
            /* === v0.9.119 : Encart pédagogique global sur le mécanisme de génération
               Markdown, valable pour les deux sections suivantes (post types ET archives).

               Avant 0.9.119 : pas d'explication explicite. Les utilisateurs avancés
               se demandaient ce que cocher fait vraiment, et notamment si le simple
               fait de cocher pré-générait des fichiers physiques (réponse : non).

               Maintenant : un encart `rankagre-callout` (pattern existant dans le plugin,
               icône Lucide « info », bordure gauche bleue, fond gris très clair)
               qui clarifie en 3 points :
                ① Balise <link rel="alternate"> dans le <head> HTML (annonce aux IA)
                ② Fallback dynamique (génération à la volée si pas de fichier)
                ③ Pré-génération physique optionnelle pour décharger le serveur

               Placé entre les anciennes sections (Détection) et les nouvelles
               (Types de contenus + Archives), pour que l'utilisateur lise
               l'explication AVANT de cocher quoi que ce soit. Pas collapsible :
               c'est de l'info structurante, qui doit rester sous les yeux.

               Cohérent visuellement avec les autres `rankagre-callout` du plugin
               (cf. l'onglet Tests & Outils, ligne 5381+). */
            ?>
            <div class="rankagre-callout" style="max-width:760px;margin:18px 0 24px">
                <div class="rankagre-callout-icon">
                    <?php echo wp_kses(\RankitAgentReady\icon('info', ['size' => 22]), \RankitAgentReady\kses_svg()); ?>
                </div>
                <div class="rankagre-callout-body">
                    <span class="rankagre-callout-title"><?php esc_html_e('How Rankit Agent Ready serves Markdown', 'rankit-agent-ready'); ?></span>
                    <p>
                        <?php esc_html_e('For each content type checked below (post, page, category, tag, author), WP Agent Ready:', 'rankit-agent-ready'); ?>
                    </p>
                    <ol style="margin:8px 0 12px 20px;padding:0;font-size:13px;line-height:1.7">
                        <li>
                            <strong><?php esc_html_e('Announces the Markdown version to AI', 'rankit-agent-ready'); ?></strong> —
                            <?php esc_html_e('a', 'rankit-agent-ready'); ?>
                            <code>&lt;link rel="alternate" type="text/markdown"&gt;</code>
                            <?php esc_html_e('tag is added to the HTML <head> of each relevant page.', 'rankit-agent-ready'); ?>
                        </li>
                        <li>
                            <strong><?php esc_html_e('Enables the dynamic fallback', 'rankit-agent-ready'); ?></strong> —
                            <?php esc_html_e('if the physical .md file does not exist on disk, the Markdown is generated on the fly via PHP. Always up to date, but uses CPU on every request.', 'rankit-agent-ready'); ?>
                        </li>
                    </ol>
                    <p style="margin-top:0">
                        <strong><?php esc_html_e('To reduce server load', 'rankit-agent-ready'); ?></strong> —
                        <?php esc_html_e('you can pre-generate physical .md files using the “Regenerate” buttons in the “Cache & Static” tab. Apache then serves them directly without starting PHP — responses in a few milliseconds, near-zero server load. Recommended for high-traffic sites or sites with many categories / tags.', 'rankit-agent-ready'); ?>
                    </p>
                </div>
            </div>

            <!-- Section : Types de contenus -->
            <h2 class="title"><?php esc_html_e('Content types served as Markdown', 'rankit-agent-ready'); ?></h2>
            <p class="description"><?php esc_html_e('Which post types offer a Markdown twin to AI crawlers. For most editorial WordPress sites, posts and pages are enough.', 'rankit-agent-ready'); ?></p>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Allowed post types', 'rankit-agent-ready'); ?></th>
                    <td>
                        <fieldset>
                            <?php foreach ($public_post_types as $type) : ?>
                                <?php if ($type->name === 'attachment') continue; ?>
                                <label>
                                    <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[post_types][]" value="<?php echo esc_attr($type->name); ?>" <?php checked(in_array($type->name, $settings['post_types'], true)); ?>>
                                    <?php echo esc_html($type->label); ?> <code><?php echo esc_html($type->name); ?></code>
                                </label><br>
                            <?php endforeach; ?>
                        </fieldset>
                        <p class="description"><?php esc_html_e('Check the content types the plugin should also serve as Markdown. Includes WooCommerce (“product”) if that plugin is active.', 'rankit-agent-ready'); ?></p>
                    </td>
                </tr>
            </table>

            <!-- =========================================================== -->
            <!-- v0.9.99 / v0.9.100 : Archives WordPress servies en Markdown -->
            <!-- v0.9.112 : UI simplifiée à l'extrême — alignement sur le pattern   -->
            <!--   "Post types autorisés" : juste les checkboxes + description.   -->
            <!--   Plus aucune URL annoncée, plus de liens "Tester" qui pouvaient -->
            <!--   être trompeurs (404 si pas de fichier physique généré).        -->
            <!--   La génération physique se fait depuis Cache & Statique.        -->
            <!-- =========================================================== -->
            <h2 class="title"><?php esc_html_e('WordPress archives served as Markdown', 'rankit-agent-ready'); ?></h2>
            <p class="description"><?php esc_html_e('Generates Markdown versions of WordPress archive pages (categories, tags, authors) to help AI understand your site\'s editorial structure. All disabled by default; enable as needed.', 'rankit-agent-ready'); ?></p>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Archives to expose', 'rankit-agent-ready'); ?></th>
                    <td>
                        <fieldset>
                            <label style="display:block;margin-bottom:8px">
                                <input type="checkbox"
                                       name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[md_archives_category_enabled]"
                                       value="1"
                                       <?php checked($settings['md_archives_category_enabled'] ?? 0, 1); ?>>
                                <strong><?php esc_html_e('Categories', 'rankit-agent-ready'); ?></strong>
                            </label>

                            <label style="display:block;margin-bottom:8px">
                                <input type="checkbox"
                                       name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[md_archives_tag_enabled]"
                                       value="1"
                                       <?php checked($settings['md_archives_tag_enabled'] ?? 0, 1); ?>>
                                <strong><?php esc_html_e('Tags', 'rankit-agent-ready'); ?></strong>
                            </label>

                            <label style="display:block;margin-bottom:8px">
                                <input type="checkbox"
                                       name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[md_archives_author_enabled]"
                                       value="1"
                                       <?php checked($settings['md_archives_author_enabled'] ?? 0, 1); ?>>
                                <strong><?php esc_html_e('Authors', 'rankit-agent-ready'); ?></strong>
                            </label>
                        </fieldset>
                    </td>
                </tr>
            </table>

            <!-- =========================================================== -->
            <!-- v0.9.966 : SECTION "CONTRÔLE D'ACCÈS MARKDOWN"               -->
            <!-- Permet d'exclure certains posts de l'exposition Markdown,    -->
            <!-- par catégorie / tag / auteur / rôle / CPT.                   -->
            <!-- Cas d'usage : contenu premium, paywalls, articles freelance. -->
            <!-- v0.9.985 : section enveloppée dans <details> pour replier par   -->
            <!-- défaut. La majorité des sites n'exclut rien — pas la peine de  -->
            <!-- noyer l'utilisateur sous 200+ checkboxes au premier abord.     -->
            <!-- Si des exclusions sont déjà configurées (cas migration ou      -->
            <!-- modif antérieure), la section s'ouvre automatiquement.         -->
            <!-- =========================================================== -->
            <?php
            /* Calcul du nombre d'exclusions actives pour l'afficher en summary
               et décider si on déplie par défaut. */
            $rankagre_exclusions_count = 0;
            foreach (['excluded_categories', 'excluded_tags', 'excluded_authors', 'excluded_roles', 'excluded_post_types'] as $rankagre_excl_key) {
                if (!empty($settings[$rankagre_excl_key]) && is_array($settings[$rankagre_excl_key])) {
                    $rankagre_exclusions_count += count($settings[$rankagre_excl_key]);
                }
            }
            $rankagre_excl_open = $rankagre_exclusions_count > 0;
            ?>
            <details class="rankagre-collapsible-section" <?php echo esc_attr($rankagre_excl_open ? 'open' : ''); ?>>
                <summary class="rankagre-collapsible-summary">
                    <span class="rankagre-collapsible-title"><?php esc_html_e('Markdown access control', 'rankit-agent-ready'); ?></span>
                    <span class="rankagre-collapsible-meta">
                        <?php
                        echo esc_html(sprintf(
                            /* translators: %d = nombre d'exclusions actives (categories+tags+auteurs+roles+CPTs cumulés) */
                            _n('%d active exclusion', '%d active exclusions', $rankagre_exclusions_count, 'rankit-agent-ready'),
                            $rankagre_exclusions_count
                        ));
                        ?>
                    </span>
                </summary>
                <div class="rankagre-collapsible-body">
            <p class="description">
                <?php esc_html_e('By default, the plugin exposes ALL your published posts as Markdown. If you have paid content, members-only content, or content written by a freelancer that must not leave the site, use these filters to exclude specific categories, tags, authors, roles or Custom Post Types.', 'rankit-agent-ready'); ?>
            </p>
            <p class="description">
                <em><?php esc_html_e('Note: WordPress password protection (post_password) is already handled automatically — these settings apply on top of it.', 'rankit-agent-ready'); ?></em>
            </p>

            <table class="form-table" role="presentation">
                <?php /* Récupération des catégories existantes pour la liste à cocher.
                         get_categories() avec hide_empty=false pour inclure les catégories
                         vides (l'admin peut vouloir préparer une exclusion en amont). */ ?>
                <?php
                $all_categories = get_categories([
                    'hide_empty' => false,
                    'orderby'    => 'name',
                    'order'      => 'ASC',
                    'number'     => 200, // cap raisonnable pour ne pas exploser la page si milliers de catégories
                ]);
                $excluded_cats_current = isset($settings['excluded_categories']) && is_array($settings['excluded_categories'])
                    ? array_map('intval', $settings['excluded_categories'])
                    : [];
                ?>
                <tr>
                    <th scope="row"><?php esc_html_e('Excluded categories', 'rankit-agent-ready'); ?></th>
                    <td>
                        <?php if (empty($all_categories)) : ?>
                            <p><em><?php esc_html_e('No categories on this site.', 'rankit-agent-ready'); ?></em></p>
                        <?php else : ?>
                            <fieldset style="max-height:200px;overflow-y:auto;border:1px solid #dcdcde;padding:10px 14px;background:#fff;max-width:600px">
                                <?php foreach ($all_categories as $cat) : ?>
                                    <label style="display:block;margin-bottom:4px;font-size:13px">
                                        <input type="checkbox"
                                               name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[excluded_categories][]"
                                               value="<?php echo esc_attr((string) $cat->term_id); ?>"
                                               <?php checked(in_array((int) $cat->term_id, $excluded_cats_current, true)); ?>>
                                        <?php echo esc_html($cat->name); ?>
                                        <span style="color:#646970;font-size:11px">(<?php echo esc_html((string) $cat->count); ?>)</span>
                                    </label>
                                <?php endforeach; ?>
                            </fieldset>
                            <p class="description"><?php esc_html_e('Posts in these categories will not be served as Markdown to AI agents. Numbers in parentheses: number of posts in the category.', 'rankit-agent-ready'); ?></p>
                        <?php endif; ?>
                    </td>
                </tr>

                <?php
                $all_tags = get_tags([
                    'hide_empty' => false,
                    'orderby'    => 'name',
                    'order'      => 'ASC',
                    'number'     => 200,
                ]);
                $excluded_tags_current = isset($settings['excluded_tags']) && is_array($settings['excluded_tags'])
                    ? array_map('intval', $settings['excluded_tags'])
                    : [];
                ?>
                <tr>
                    <th scope="row"><?php esc_html_e('Excluded tags', 'rankit-agent-ready'); ?></th>
                    <td>
                        <?php if (empty($all_tags)) : ?>
                            <p><em><?php esc_html_e('No tags on this site.', 'rankit-agent-ready'); ?></em></p>
                        <?php else : ?>
                            <fieldset style="max-height:200px;overflow-y:auto;border:1px solid #dcdcde;padding:10px 14px;background:#fff;max-width:600px">
                                <?php foreach ($all_tags as $tag) : ?>
                                    <label style="display:block;margin-bottom:4px;font-size:13px">
                                        <input type="checkbox"
                                               name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[excluded_tags][]"
                                               value="<?php echo esc_attr((string) $tag->term_id); ?>"
                                               <?php checked(in_array((int) $tag->term_id, $excluded_tags_current, true)); ?>>
                                        <?php echo esc_html($tag->name); ?>
                                        <span style="color:#646970;font-size:11px">(<?php echo esc_html((string) $tag->count); ?>)</span>
                                    </label>
                                <?php endforeach; ?>
                            </fieldset>
                            <p class="description"><?php esc_html_e('Posts with these tags will not be served as Markdown.', 'rankit-agent-ready'); ?></p>
                        <?php endif; ?>
                    </td>
                </tr>

                <?php
                /* Auteurs : on liste les users qui ont au moins le rôle 'author' ou au-dessus
                   (capability edit_published_posts) pour éviter de lister des centaines de
                   subscribers sur les sites e-commerce. Cap à 100 — au-delà, c'est un site
                   avec beaucoup d'éditeurs et il vaut mieux utiliser "rôles" ou un filtre dev. */
                $all_authors = get_users([
                    'capability__in' => ['edit_published_posts'],
                    'number'         => 100,
                    'orderby'        => 'display_name',
                    'order'          => 'ASC',
                ]);
                $excluded_authors_current = isset($settings['excluded_authors']) && is_array($settings['excluded_authors'])
                    ? array_map('intval', $settings['excluded_authors'])
                    : [];
                ?>
                <tr>
                    <th scope="row"><?php esc_html_e('Excluded authors (by ID)', 'rankit-agent-ready'); ?></th>
                    <td>
                        <?php if (empty($all_authors)) : ?>
                            <p><em><?php esc_html_e('No author has published on this site.', 'rankit-agent-ready'); ?></em></p>
                        <?php else : ?>
                            <fieldset style="max-height:200px;overflow-y:auto;border:1px solid #dcdcde;padding:10px 14px;background:#fff;max-width:600px">
                                <?php foreach ($all_authors as $author) : ?>
                                    <label style="display:block;margin-bottom:4px;font-size:13px">
                                        <input type="checkbox"
                                               name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[excluded_authors][]"
                                               value="<?php echo esc_attr((string) $author->ID); ?>"
                                               <?php checked(in_array((int) $author->ID, $excluded_authors_current, true)); ?>>
                                        <?php echo esc_html($author->display_name); ?>
                                        <span style="color:#646970;font-size:11px">(<?php echo esc_html($author->user_login); ?>)</span>
                                    </label>
                                <?php endforeach; ?>
                            </fieldset>
                            <p class="description"><?php esc_html_e('Posts by these authors will not be served as Markdown. Useful for a freelancer whose content is under embargo.', 'rankit-agent-ready'); ?></p>
                        <?php endif; ?>
                    </td>
                </tr>

                <?php
                /* Rôles : plus large que author-by-ID. Liste tous les rôles WordPress
                   (et ceux créés par d'autres plugins comme WooCommerce 'customer'). */
                $wp_roles = wp_roles();
                $all_roles = $wp_roles->roles;
                $excluded_roles_current = isset($settings['excluded_roles']) && is_array($settings['excluded_roles'])
                    ? $settings['excluded_roles']
                    : [];
                ?>
                <tr>
                    <th scope="row"><?php esc_html_e('Excluded roles (in bulk)', 'rankit-agent-ready'); ?></th>
                    <td>
                        <fieldset>
                            <?php foreach ($all_roles as $role_slug => $role_data) : ?>
                                <label style="display:inline-block;margin-right:14px;margin-bottom:6px;font-size:13px">
                                    <input type="checkbox"
                                           name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[excluded_roles][]"
                                           value="<?php echo esc_attr($role_slug); ?>"
                                           <?php checked(in_array($role_slug, $excluded_roles_current, true)); ?>>
                                    <?php echo esc_html($role_data['name'] ?? $role_slug); ?>
                                    <code style="font-size:11px;color:#646970"><?php echo esc_html($role_slug); ?></code>
                                </label>
                            <?php endforeach; ?>
                        </fieldset>
                        <p class="description"><?php esc_html_e('Excludes ALL posts whose author has one of these roles. Broader than the per-author ID list. Typical use: exclude "Subscriber" or "Customer" (WooCommerce).', 'rankit-agent-ready'); ?></p>
                    </td>
                </tr>

                <?php
                /* Custom Post Types : on liste les CPT publics hors 'post', 'page', 'attachment'
                   (les 3 toujours actifs/jamais exposés selon les cas). */
                $all_cpts = get_post_types(['public' => true], 'objects');
                $excludable_cpts = array_diff(array_keys($all_cpts), ['post', 'page', 'attachment']);
                $excluded_cpts_current = isset($settings['excluded_post_types']) && is_array($settings['excluded_post_types'])
                    ? $settings['excluded_post_types']
                    : [];
                ?>
                <?php if (!empty($excludable_cpts)) : ?>
                <tr>
                    <th scope="row"><?php esc_html_e('Excluded Custom Post Types', 'rankit-agent-ready'); ?></th>
                    <td>
                        <fieldset>
                            <?php foreach ($excludable_cpts as $cpt_slug) : ?>
                                <?php $cpt_obj = $all_cpts[$cpt_slug]; ?>
                                <label style="display:inline-block;margin-right:14px;margin-bottom:6px;font-size:13px">
                                    <input type="checkbox"
                                           name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[excluded_post_types][]"
                                           value="<?php echo esc_attr($cpt_slug); ?>"
                                           <?php checked(in_array($cpt_slug, $excluded_cpts_current, true)); ?>>
                                    <?php echo esc_html($cpt_obj->labels->name ?? $cpt_slug); ?>
                                    <code style="font-size:11px;color:#646970"><?php echo esc_html($cpt_slug); ?></code>
                                </label>
                            <?php endforeach; ?>
                        </fieldset>
                        <p class="description"><?php esc_html_e('Check to prevent Markdown exposure for this Custom Post Type. Checked CPTs generate no .md twin, and their .md URLs return the behavior selected below.', 'rankit-agent-ready'); ?></p>
                    </td>
                </tr>
                <?php endif; ?>

                <?php
                $current_behavior = isset($settings['excluded_behavior']) && is_string($settings['excluded_behavior'])
                    ? $settings['excluded_behavior']
                    : '404';
                ?>
                <tr>
                    <th scope="row"><?php esc_html_e('Behavior when a post is excluded', 'rankit-agent-ready'); ?></th>
                    <td>
                        <fieldset>
                            <label style="display:block;margin-bottom:6px">
                                <input type="radio"
                                       name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[excluded_behavior]"
                                       value="404"
                                       <?php checked($current_behavior, '404'); ?>>
                                <strong>404 Not Found</strong> — <?php esc_html_e('Minimal; does not reveal that the post exists. Recommended.', 'rankit-agent-ready'); ?>
                            </label>
                            <label style="display:block;margin-bottom:6px">
                                <input type="radio"
                                       name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[excluded_behavior]"
                                       value="410"
                                       <?php checked($current_behavior, '410'); ?>>
                                <strong>410 Gone</strong> — <?php esc_html_e('Clearly tells AI "this resource will never be available as Markdown".', 'rankit-agent-ready'); ?>
                            </label>
                            <label style="display:block;margin-bottom:6px">
                                <input type="radio"
                                       name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[excluded_behavior]"
                                       value="redirect"
                                       <?php checked($current_behavior, 'redirect'); ?>>
                                <strong><?php esc_html_e('301 redirect to HTML', 'rankit-agent-ready'); ?></strong> — <?php esc_html_e('Points the AI to the public HTML page (the AI decides what to do).', 'rankit-agent-ready'); ?>
                            </label>
                            <label style="display:block">
                                <input type="radio"
                                       name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[excluded_behavior]"
                                       value="md_short"
                                       <?php checked($current_behavior, 'md_short'); ?>>
                                <strong><?php esc_html_e('Short Markdown', 'rankit-agent-ready'); ?></strong> — <?php esc_html_e('Frontmatter + title + canonical URL, no body. Similar to the behavior for password-protected posts.', 'rankit-agent-ready'); ?>
                            </label>
                        </fieldset>
                    </td>
                </tr>
            </table>
                </div>
            </details>

            <!-- Section : URLs et headers -->
            <h2 class="title"><?php esc_html_e('.md URLs and HTTP headers', 'rankit-agent-ready'); ?></h2>
            <p class="description"><?php esc_html_e('How Markdown twins are exposed to crawlers: clean /post.md URLs, RFC 8288 Link headers, and content negotiation via the Accept header.', 'rankit-agent-ready'); ?></p>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Clean .md URLs', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[md_url_enabled]" value="1" <?php checked($settings['md_url_enabled'], 1); ?>>
                            <?php esc_html_e('Enable URLs', 'rankit-agent-ready'); ?> <code>/your-post.md</code>
                        </label>
                        <p class="description"><?php esc_html_e('Standard format for AI agents and sharing. Recommended to reach the Cloudflare 100/100 score.', 'rankit-agent-ready'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Vary header', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[emit_vary]" value="1" <?php checked($settings['emit_vary'], 1); ?>>
                            <?php esc_html_e('Send', 'rankit-agent-ready'); ?> <code>Vary: Accept, User-Agent</code> <?php esc_html_e('on all responses', 'rankit-agent-ready'); ?>
                        </label>
                        <p class="description"><?php esc_html_e('Prevents CDN caches from serving HTML and Markdown interchangeably. Recommended unless you have a specific reason.', 'rankit-agent-ready'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('MD-compatible cache plugin', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[cache_md_urls]" value="1" <?php checked($settings['cache_md_urls'], 1); ?>>
                            <?php esc_html_e('Allow cache plugins (WP Super Cache, etc.) to cache .md URLs', 'rankit-agent-ready'); ?>
                        </label>
                        <p class="description"><?php esc_html_e('Enable only if your cache plugin does not inject a footer or gzip into non-HTML responses. Disabled by default for safety.', 'rankit-agent-ready'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Google indexing of .md files', 'rankit-agent-ready'); ?></th>
                    <td>
                        <fieldset>
                            <label>
                                <input type="radio" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[index_md_files]" value="0" <?php checked((int) ($settings['index_md_files'] ?? 0), 0); ?>>
                                <?php esc_html_e('Block Google indexing (recommended)', 'rankit-agent-ready'); ?>
                                <span class="description" style="color:#646970"> <?php esc_html_e('(sends X-Robots-Tag: noindex, nofollow on .md files)', 'rankit-agent-ready'); ?></span>
                            </label><br>
                            <label>
                                <input type="radio" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[index_md_files]" value="1" <?php checked((int) ($settings['index_md_files'] ?? 0), 1); ?>>
                                <?php esc_html_e('Allow Google indexing', 'rankit-agent-ready'); ?>
                                <span class="description" style="color:#646970"> <?php esc_html_e('(no X-Robots-Tag; Google may index .md files)', 'rankit-agent-ready'); ?></span>
                            </label>
                        </fieldset>
                        <p class="description">
                            <?php esc_html_e('Blocked by default to avoid duplicate content between the HTML and Markdown versions of the same post. AI crawlers (ClaudeBot, GPTBot, PerplexityBot) ignore X-Robots-Tag by design, so they keep reading .md files even when Google is blocked. The .htaccess block (if active) is regenerated automatically when you change this setting.', 'rankit-agent-ready'); ?>
                        </p>

                        <!-- Note pédagogique : pourquoi X-Robots-Tag plutôt que robots.txt Disallow -->
                        <div style="margin-top:14px;padding:12px 14px;background:#f0f6fc;border-left:4px solid #2271b1;border-radius:3px;font-size:13px;line-height:1.55;color:#1d2327">
                            <p style="margin:0 0 6px;font-weight:600;color:#2271b1">
                                <span aria-hidden="true">ⓘ</span>
                                <?php esc_html_e('Why X-Robots-Tag (HTTP header) and not robots.txt?', 'rankit-agent-ready'); ?>
                            </p>
                            <p style="margin:0 0 6px">
                                <?php esc_html_e('Indexing of .md files is controlled through the X-Robots-Tag HTTP header rather than a Disallow directive in robots.txt. It is more effective:', 'rankit-agent-ready'); ?>
                            </p>
                            <ul style="margin:6px 0 6px 22px;padding:0;list-style:disc">
                                <li style="margin-bottom:4px">
                                    <strong><?php esc_html_e('Disallow prevents crawling, not indexing.', 'rankit-agent-ready'); ?></strong>
                                    <?php esc_html_e('If Google discovers the URL through an external link or a sitemap, it can index it WITHOUT crawling it — the URL then shows up in the SERPs with the message “No information is available for this page”. That is the worst of both worlds: polluted SERPs with no control over the content.', 'rankit-agent-ready'); ?>
                                </li>
                                <li>
                                    <strong><?php esc_html_e('X-Robots-Tag: noindex actually prevents the URL from appearing in the SERPs.', 'rankit-agent-ready'); ?></strong>
                                    <?php esc_html_e('Google receives the HTTP header and knows the resource must never appear in its index, however it discovered it.', 'rankit-agent-ready'); ?>
                                </li>
                            </ul>
                            <p style="margin:0;color:#50575e;font-size:12px">
                                <?php esc_html_e('Consistent with Google\'s recommendations since 2018: use robots.txt Disallow only to save crawl budget on useless paths (admin, carts, internal search), and X-Robots-Tag (or meta robots noindex) for actual indexing control.', 'rankit-agent-ready'); ?>
                            </p>
                        </div>
                    </td>
                </tr>
            </table>

            <h2 class="title" style="margin-top:32px"><?php esc_html_e('Reader mode (lightweight reading for humans)', 'rankit-agent-ready'); ?></h2>
            <p class="description" style="margin-bottom:14px;max-width:760px">
                <?php esc_html_e('Lets humans read your posts in a clean Medium/Substack-style view, with the Markdown loaded client-side. Ultra-light pages (~30 KB instead of ~200-800 KB) with no WordPress on the server side. Optional: disabled by default.', 'rankit-agent-ready'); ?>
            </p>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">
                        <?php esc_html_e('Enable Reader mode', 'rankit-agent-ready'); ?>
                        <span class="rankagre-help" data-rankagre-help="reader-mode">
                            <button type="button" class="rankagre-help-trigger" aria-label="<?php esc_attr_e('Learn more about Reader mode', 'rankit-agent-ready'); ?>" aria-expanded="false">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="12" cy="12" r="10"></circle>
                                    <path d="M12 16v-4"></path>
                                    <path d="M12 8h.01"></path>
                                </svg>
                            </button>
                            <span class="rankagre-help-popover" role="dialog" aria-label="<?php esc_attr_e('Reader mode: details', 'rankit-agent-ready'); ?>">
                                <span class="rankagre-help-popover-header">
                                    <span class="rankagre-help-popover-title">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"></path>
                                            <path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"></path>
                                        </svg>
                                        <?php esc_html_e('A clean reading view for your posts', 'rankit-agent-ready'); ?>
                                    </span>
                                    <button type="button" class="rankagre-help-close" aria-label="<?php esc_attr_e('Close', 'rankit-agent-ready'); ?>">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <line x1="18" y1="6" x2="6" y2="18"></line>
                                            <line x1="6" y1="6" x2="18" y2="18"></line>
                                        </svg>
                                    </button>
                                </span>
                                <p class="rankagre-help-popover-intro">
                                    <?php esc_html_e('When a human adds ?reader=1 to a post\'s .md URL, the plugin serves a tiny HTML shell that loads the Markdown client-side and renders it with reading-friendly typography (Medium/Substack style). Ultra-light page, automatic dark mode, comfortable reading on mobile.', 'rankit-agent-ready'); ?>
                                </p>
                                <p class="rankagre-help-more-hint">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M9 5l7 7-7 7"></path>
                                    </svg>
                                    <?php esc_html_e('Click for more details', 'rankit-agent-ready'); ?>
                                </p>

                                <span class="rankagre-help-perf-grid">
                                    <span class="rankagre-help-perf-card is-good">
                                        <span class="rankagre-help-perf-label">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M20 6 9 17l-5-5"></path>
                                            </svg>
                                            <?php esc_html_e('Reader page', 'rankit-agent-ready'); ?>
                                        </span>
                                        <span class="rankagre-help-perf-value-row">
                                            <span class="rankagre-help-perf-value">~30 Ko</span>
                                            <span class="rankagre-help-perf-time"><?php esc_html_e('shell + libs + .md', 'rankit-agent-ready'); ?></span>
                                        </span>
                                        <p class="rankagre-help-perf-desc"><?php esc_html_e('Apache serves the static HTML shell. WordPress is never loaded.', 'rankit-agent-ready'); ?></p>
                                    </span>
                                    <span class="rankagre-help-perf-card is-warn">
                                        <span class="rankagre-help-perf-label">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <line x1="12" y1="5" x2="12" y2="19"></line>
                                                <line x1="5" y1="12" x2="19" y2="12"></line>
                                            </svg>
                                            <?php esc_html_e('Regular WordPress page', 'rankit-agent-ready'); ?>
                                        </span>
                                        <span class="rankagre-help-perf-value-row">
                                            <span class="rankagre-help-perf-value">~200-800 Ko</span>
                                            <span class="rankagre-help-perf-time"><?php esc_html_e('full theme', 'rankit-agent-ready'); ?></span>
                                        </span>
                                        <p class="rankagre-help-perf-desc"><?php esc_html_e('Theme + scripts + CSS + images + all of WordPress.', 'rankit-agent-ready'); ?></p>
                                    </span>
                                </span>

                                <p class="rankagre-help-paths-title"><?php esc_html_e('When is it useful?', 'rankit-agent-ready'); ?></p>

                                <span class="rankagre-help-path">
                                    <span class="rankagre-help-path-icon">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <rect x="5" y="2" width="14" height="20" rx="2" ry="2"></rect>
                                            <line x1="12" y1="18" x2="12" y2="18"></line>
                                        </svg>
                                    </span>
                                    <span class="rankagre-help-path-text">
                                        <p class="rankagre-help-path-title"><?php esc_html_e('Reading on a phone, tablet or old computer', 'rankit-agent-ready'); ?></p>
                                        <p class="rankagre-help-path-desc"><?php esc_html_e('3G connection, subway, tunnel: the Reader version loads almost instantly even on a poor network.', 'rankit-agent-ready'); ?></p>
                                    </span>
                                </span>

                                <span class="rankagre-help-path">
                                    <span class="rankagre-help-path-icon">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <circle cx="12" cy="12" r="3"></circle>
                                            <path d="M12 1v6m0 8v6"></path>
                                            <path d="M4.22 4.22l4.24 4.24m7.08 7.08l4.24 4.24"></path>
                                        </svg>
                                    </span>
                                    <span class="rankagre-help-path-text">
                                        <p class="rankagre-help-path-title"><?php esc_html_e('Comfortable long-form reading', 'rankit-agent-ready'); ?></p>
                                        <p class="rankagre-help-path-desc"><?php esc_html_e('Polished typography (Charter/Georgia), optimal reading width, automatic dark mode based on system preferences.', 'rankit-agent-ready'); ?></p>
                                    </span>
                                </span>

                                <span class="rankagre-help-path">
                                    <span class="rankagre-help-path-icon">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M4 19h16M5 19V5h14v14M9 11h6"></path>
                                        </svg>
                                    </span>
                                    <span class="rankagre-help-path-text">
                                        <p class="rankagre-help-path-title"><?php esc_html_e('Quickly sharing a draft or a note', 'rankit-agent-ready'); ?></p>
                                        <p class="rankagre-help-path-desc"><?php esc_html_e('A Reader URL looks nicer than a raw .md file when sharing with a colleague or on social media.', 'rankit-agent-ready'); ?></p>
                                    </span>
                                </span>

                                <span class="rankagre-help-footer">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <circle cx="12" cy="12" r="10"></circle>
                                        <path d="M12 16v-4"></path>
                                        <path d="M12 8h.01"></path>
                                    </svg>
                                    <span><?php esc_html_e('Reader mode does not replace your WordPress site: it is an alternative URL for anyone who wants a lightweight reading experience. AI bots still receive the raw .md file. The regular HTML version remains the canonical version for SEO.', 'rankit-agent-ready'); ?></span>
                                </span>
                            </span>
                        </span>
                    </th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[reader_mode_enabled]" value="1" <?php checked($settings['reader_mode_enabled'] ?? 0, 1); ?>>
                            <?php esc_html_e('Allow Reader mode on .md URLs via ?reader=1', 'rankit-agent-ready'); ?>
                        </label>
                        <p class="description">
                            <?php
                            echo wp_kses(
                                sprintf(
                                    /* translators: %s: balise <code> contenant l'URL exemple */
                                    __('Once enabled, your readers can add %s to any .md URL to get a clean reading view. A “View in Reader mode” button also appears in the post editor so you can quickly test or share it.', 'rankit-agent-ready'),
                                    '<code>?reader=1</code>'
                                ),
                                ['code' => []]
                            );
                            ?>
                        </p>
                    </td>
                </tr>
            </table>

            <h2 class="title" style="margin-top:32px"><?php esc_html_e('AI activity (analytics)', 'rankit-agent-ready'); ?></h2>
            <p class="description" style="margin-bottom:14px;max-width:760px">
                <?php esc_html_e('Track how often AI bots visit your site, which posts they read, and how frequently. Data is logged asynchronously (no slowdown) and without personal data (no IP, no full User-Agent, no visitor tracking). GDPR compliant.', 'rankit-agent-ready'); ?>
            </p>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Enable tracking', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" id="rankagre-analytics-checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[analytics_enabled]" value="1" <?php checked($settings['analytics_enabled'] ?? 0, 1); ?>>
                            <?php esc_html_e('Log visits from recognized AI bots', 'rankit-agent-ready'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('When a User-Agent identified as an AI bot visits your site (ClaudeBot, GPTBot, PerplexityBot and 20 others), a counter is incremented asynchronously. Charts will appear in the Dashboard.', 'rankit-agent-ready'); ?>
                        </p>

                        <?php
                        /* === v0.9.986 : Sous-bloc "Et partager anonymement" =================
                           Exposé directement sous la checkbox analytics_enabled, à
                           l'endroit où l'utilisateur configure son tracking. C'est
                           le moment psychologique optimal pour proposer la contribution
                           à l'observatoire : il vient de comprendre la valeur du
                           tracking, il est ouvert à l'extension naturelle.

                           Le sous-bloc est toujours visible mais grisé/désactivé si
                           analytics_enabled est OFF (le JS admin-observatory.js gère
                           le couplage live sans rechargement). */
                        $share_active     = !empty($settings['community_stats_enabled']);
                        $tracking_active  = !empty($settings['analytics_enabled']);
                        $suboption_class  = $tracking_active ? '' : ' rankagre-suboption-disabled';
                        ?>
                        <div class="rankagre-share-suboption<?php echo esc_attr($suboption_class); ?>" id="rankagre-share-suboption">
                            <span class="rankagre-share-flag"><?php echo $tracking_active ? esc_html__('Community extension', 'rankit-agent-ready') : esc_html__('Unavailable', 'rankit-agent-ready'); ?></span>

                            <label class="rankagre-share-label">
                                <input type="checkbox"
                                       id="rankagre-community-checkbox"
                                       name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[community_stats_enabled]"
                                       value="1"
                                       <?php checked($share_active, true); ?>
                                       <?php disabled(!$tracking_active); ?>>
                                <span class="rankagre-share-label-text"><?php esc_html_e('And share anonymously with the Observatory', 'rankit-agent-ready'); ?></span>
                            </label>

                            <p class="rankagre-share-desc">
                                <?php
                                echo wp_kses(
                                    __('Your counters (no URLs, no content, just the <strong>totals per bot and per resource</strong>) will join the community. In return, you get comparisons that are otherwise impossible: how do you compare with other sites in your category? Which bots are emerging?', 'rankit-agent-ready'),
                                    ['strong' => []]
                                );
                                ?>
                            </p>

                            <?php
                            /* Chiffre dynamique : nombre de contributeurs actuels.
                               Lu depuis un transient mis à jour par le cron qui fetch
                               wp-agent-ready.com/data/current.json. Fallback : 5 (valeur
                               communiquée publiquement à l'heure de sortie v0.9.986). */
                            $contributors_count = (int) get_transient('rankagre_observatory_contributors_count');
                            if ($contributors_count <= 0) {
                                $contributors_count = 5;
                            }
                            if ($tracking_active) : ?>
                                <div class="rankagre-share-stats">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                                    <?php
                                    /* translators: %d: dynamic number of community contributors */
                                    echo esc_html(sprintf(
                                        /* translators: %d: dynamic number of community contributors */
                                        _n(
                                            '%d contributing site already active this week',
                                            '%d contributing sites already active this week',
                                            $contributors_count,
                                            'rankit-agent-ready'
                                        ),
                                        $contributors_count
                                    ));
                                    ?>
                                </div>
                            <?php else : ?>
                                <div class="rankagre-share-locked">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                                    <span><?php esc_html_e('First enable AI bot tracking above to be able to contribute: without logged data, your contribution would be empty.', 'rankit-agent-ready'); ?></span>
                                </div>
                            <?php endif; ?>

                            <?php if ($tracking_active) : ?>
                                <a href="#observatory" class="rankagre-share-link" data-rankagre-goto-tab="observatory">
                                    <?php esc_html_e('Discover the Observatory', 'rankit-agent-ready'); ?>
                                    <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                                </a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>

                <tr>
                    <th scope="row"><?php esc_html_e('Non-AI crawlers', 'rankit-agent-ready'); ?></th>
                    <td>
                        <p class="description" style="margin:0 0 12px;font-size:13px;color:#1d2327">
                            <?php
                            /* v0.9.912 : intro qui contextualise les 3 catégories trackables
                               et pourquoi c'est opt-in granulaire (perfs + utilité variable). */
                            esc_html_e('The plugin can also track non-AI crawlers. Each category is opt-in separately to preserve performance: enable only the ones you care about. The community Observatory NEVER receives this data — only AI stats (and only if you have enabled the Observatory opt-in).', 'rankit-agent-ready'); ?>
                        </p>

                        <label style="display:block;margin-bottom:10px">
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[track_seo_bots]" value="1" <?php checked($settings['track_seo_bots'] ?? 0, 1); ?>>
                            <strong><?php esc_html_e('Commercial SEO crawlers', 'rankit-agent-ready'); ?></strong>
                            <span style="color:#787c82">— <?php esc_html_e('AhrefsBot, SemrushBot, BLEXBot, MJ12bot, DotBot, DataForSEO, Screaming Frog, etc. (13 bots)', 'rankit-agent-ready'); ?></span>
                        </label>

                        <label style="display:block;margin-bottom:10px">
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[track_scraper_bots]" value="1" <?php checked($settings['track_scraper_bots'] ?? 0, 1); ?>>
                            <strong><?php esc_html_e('Commercial scrapers and resource-hungry bots', 'rankit-agent-ready'); ?></strong>
                            <span style="color:#787c82">— <?php esc_html_e('PetalBot, Sogou, Linguee, Zoominfo, ZyteBot, SeznamBot, etc. (9 bots)', 'rankit-agent-ready'); ?></span>
                        </label>

                        <label style="display:block;margin-bottom:6px">
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[track_search_bots]" value="1" <?php checked($settings['track_search_bots'] ?? 0, 1); ?>>
                            <strong><?php esc_html_e('Search engines (read-only)', 'rankit-agent-ready'); ?></strong>
                            <span style="color:#787c82">— <?php esc_html_e('Googlebot, Bingbot, Yandex, Baidu, Applebot, BraveSearch, Mojeek, DuckDuckBot, etc. (15 bots)', 'rankit-agent-ready'); ?></span>
                        </label>
                        <p class="description" style="font-size:12px;color:#787c82;margin:6px 0 0 22px">
                            <?php
                            /* Avertissement volume + clarté sur le statut "lecture seule" */
                            esc_html_e('⚠ Potentially high volume (Googlebot can account for 30-50% of total hits). These bots CANNOT be blocked from the interface (permanent allowlist), only viewed.', 'rankit-agent-ready'); ?>
                        </p>
                        <?php
                        /* v0.9.940 : note conditionnelle si plugin de cache HTML détecté.
                           Explique pourquoi le compteur peut rester à 0 même si Googlebot
                           crawle activement (HTML cacheé servi par Apache sans charger PHP). */
                        if (function_exists('\\RankitAgentReady\\detect_html_cache_plugins')) {
                            $rankagre_html_caches = \RankitAgentReady\detect_html_cache_plugins();
                            if (!empty($rankagre_html_caches)) {
                                ?>
                                <p class="description" style="font-size:12px;color:#787c82;margin:6px 0 0 22px;font-style:italic">
                                    <?php
                                    printf(
                                        /* translators: %s: comma-separated list of detected HTML cache plugin names */
                                        esc_html__('Note: with an active HTML cache (%s), Googlebot/Bingbot hits often go under our radar because they are served directly from the static cache without loading PHP. Use Google Search Console and Bing Webmaster Tools for these metrics.', 'rankit-agent-ready'),
                                        esc_html(implode(', ', $rankagre_html_caches))
                                    );
                                    ?>
                                </p>
                                <?php
                            }
                        }
                        ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Data retention', 'rankit-agent-ready'); ?></th>
                    <td>
                        <select name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[analytics_retention_days]">
                            <option value="7" <?php selected($settings['analytics_retention_days'] ?? 30, 7); ?>><?php esc_html_e('7 days', 'rankit-agent-ready'); ?></option>
                            <option value="30" <?php selected($settings['analytics_retention_days'] ?? 30, 30); ?>><?php esc_html_e('30 days (recommended)', 'rankit-agent-ready'); ?></option>
                            <option value="90" <?php selected($settings['analytics_retention_days'] ?? 30, 90); ?>><?php esc_html_e('90 days', 'rankit-agent-ready'); ?></option>
                            <option value="365" <?php selected($settings['analytics_retention_days'] ?? 30, 365); ?>><?php esc_html_e('1 year', 'rankit-agent-ready'); ?></option>
                            <option value="0" <?php selected($settings['analytics_retention_days'] ?? 30, 0); ?>><?php esc_html_e('Never (keep indefinitely)', 'rankit-agent-ready'); ?></option>
                        </select>
                        <p class="description">
                            <?php esc_html_e('Data older than the selected period is automatically deleted every day. The longer the retention, the larger the database grows.', 'rankit-agent-ready'); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <?php esc_html_e('Sampling', 'rankit-agent-ready'); ?>
                        <span class="rankagre-help" data-rankagre-help="sampling-rate">
                            <button type="button" class="rankagre-help-trigger" aria-label="<?php esc_attr_e('Learn more about analytics sampling', 'rankit-agent-ready'); ?>" aria-expanded="false">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="12" cy="12" r="10"></circle>
                                    <path d="M12 16v-4"></path>
                                    <path d="M12 8h.01"></path>
                                </svg>
                            </button>
                            <span class="rankagre-help-popover" role="dialog" aria-label="<?php esc_attr_e('Sampling: details', 'rankit-agent-ready'); ?>">
                                <span class="rankagre-help-popover-header">
                                    <span class="rankagre-help-popover-title">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <line x1="18" y1="20" x2="18" y2="10"></line>
                                            <line x1="12" y1="20" x2="12" y2="4"></line>
                                            <line x1="6" y1="20" x2="6" y2="14"></line>
                                        </svg>
                                        <?php esc_html_e('Reduce load without losing trends', 'rankit-agent-ready'); ?>
                                    </span>
                                    <button type="button" class="rankagre-help-close" aria-label="<?php esc_attr_e('Close', 'rankit-agent-ready'); ?>">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <line x1="18" y1="6" x2="6" y2="18"></line>
                                            <line x1="6" y1="6" x2="18" y2="18"></line>
                                        </svg>
                                    </button>
                                </span>
                                <p class="rankagre-help-popover-intro">
                                    <?php esc_html_e('On sites with very high AI traffic (more than 10,000 hits/day), recording every single hit becomes costly for the database. Sampling logs only a fraction of hits while preserving overall statistics.', 'rankit-agent-ready'); ?>
                                </p>
                                <p class="rankagre-help-more-hint">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M9 5l7 7-7 7"></path>
                                    </svg>
                                    <?php esc_html_e('Click for more details', 'rankit-agent-ready'); ?>
                                </p>

                                <p class="rankagre-help-paths-title"><?php esc_html_e('How to choose', 'rankit-agent-ready'); ?></p>

                                <span class="rankagre-help-path is-current">
                                    <span class="rankagre-help-path-icon">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M20 6 9 17l-5-5"></path>
                                        </svg>
                                    </span>
                                    <span class="rankagre-help-path-text">
                                        <p class="rankagre-help-path-title"><?php esc_html_e('100% — All hits (default, recommended)', 'rankit-agent-ready'); ?></p>
                                        <p class="rankagre-help-path-desc"><?php esc_html_e('Exact count. A good choice for most sites (up to ~5,000 AI hits/day).', 'rankit-agent-ready'); ?></p>
                                    </span>
                                </span>

                                <span class="rankagre-help-path">
                                    <span class="rankagre-help-path-icon">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <line x1="18" y1="20" x2="18" y2="10"></line>
                                            <line x1="12" y1="20" x2="12" y2="14"></line>
                                            <line x1="6" y1="20" x2="6" y2="16"></line>
                                        </svg>
                                    </span>
                                    <span class="rankagre-help-path-text">
                                        <p class="rankagre-help-path-title"><?php esc_html_e('50% — 1 hit in 2', 'rankit-agent-ready'); ?></p>
                                        <p class="rankagre-help-path-desc"><?php esc_html_e('Moderate reduction. For sites with ~5,000-15,000 AI hits/day.', 'rankit-agent-ready'); ?></p>
                                    </span>
                                </span>

                                <span class="rankagre-help-path">
                                    <span class="rankagre-help-path-icon">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <line x1="18" y1="20" x2="18" y2="14"></line>
                                            <line x1="12" y1="20" x2="12" y2="16"></line>
                                            <line x1="6" y1="20" x2="6" y2="18"></line>
                                        </svg>
                                    </span>
                                    <span class="rankagre-help-path-text">
                                        <p class="rankagre-help-path-title"><?php esc_html_e('10% — 1 hit in 10', 'rankit-agent-ready'); ?></p>
                                        <p class="rankagre-help-path-desc"><?php esc_html_e('Strong reduction. For sites with 15,000+ AI hits/day.', 'rankit-agent-ready'); ?></p>
                                    </span>
                                </span>

                                <span class="rankagre-help-path">
                                    <span class="rankagre-help-path-icon">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <line x1="18" y1="20" x2="18" y2="18"></line>
                                            <line x1="12" y1="20" x2="12" y2="19"></line>
                                            <line x1="6" y1="20" x2="6" y2="19"></line>
                                        </svg>
                                    </span>
                                    <span class="rankagre-help-path-text">
                                        <p class="rankagre-help-path-title"><?php esc_html_e('1% — 1 hit in 100 (extreme)', 'rankit-agent-ready'); ?></p>
                                        <p class="rankagre-help-path-desc"><?php esc_html_e('Trends only, very approximate counts. Intended for sites with industrial-scale crawling.', 'rankit-agent-ready'); ?></p>
                                    </span>
                                </span>

                                <span class="rankagre-help-footer">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <circle cx="12" cy="12" r="10"></circle>
                                        <path d="M12 16v-4"></path>
                                        <path d="M12 8h.01"></path>
                                    </svg>
                                    <span><?php esc_html_e('Rate-limit protections (5 hits/min/IP, 1000 hits/h globally) always remain active. Sampling acts upstream to reduce server load on very high-traffic sites, while preserving the shape of the distributions (per-bot ratios, hourly peaks, top posts).', 'rankit-agent-ready'); ?></span>
                                </span>
                            </span>
                        </span>
                    </th>
                    <td>
                        <select name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[analytics_sampling_rate]">
                            <option value="100" <?php selected($settings['analytics_sampling_rate'] ?? 100, 100); ?>><?php esc_html_e('100% — All hits (recommended)', 'rankit-agent-ready'); ?></option>
                            <option value="50" <?php selected($settings['analytics_sampling_rate'] ?? 100, 50); ?>><?php esc_html_e('50% — 1 hit in 2', 'rankit-agent-ready'); ?></option>
                            <option value="10" <?php selected($settings['analytics_sampling_rate'] ?? 100, 10); ?>><?php esc_html_e('10% — 1 hit in 10', 'rankit-agent-ready'); ?></option>
                            <option value="1" <?php selected($settings['analytics_sampling_rate'] ?? 100, 1); ?>><?php esc_html_e('1% — 1 hit in 100 (extreme)', 'rankit-agent-ready'); ?></option>
                        </select>
                        <p class="description">
                            <?php esc_html_e('On sites with very high AI traffic, logging only a fraction of hits reduces database load while preserving statistical trends. Keep 100% sampling if your site receives fewer than ~5,000 AI hits/day.', 'rankit-agent-ready'); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('IP detection behind a proxy', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[trust_proxy_ip]" value="1" <?php checked($settings['trust_proxy_ip'] ?? 0, 1); ?>>
                            <?php esc_html_e('My site is behind Cloudflare or a reverse proxy', 'rankit-agent-ready'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('Check this if your site goes through Cloudflare, nginx, Varnish or any other reverse proxy. The plugin will then read the visitor\'s real IP from the CF-Connecting-IP or X-Forwarded-For headers to apply rate limiting correctly (60 hits/min per real IP, not per proxy IP).', 'rankit-agent-ready'); ?>
                        </p>
                        <p class="description" style="margin-top:8px;color:#92400e">
                            <strong><?php esc_html_e('Important:', 'rankit-agent-ready'); ?></strong>
                            <?php esc_html_e('Enabling this option if you are NOT behind a proxy would let an attacker spoof their IP via the X-Forwarded-For header to bypass rate limiting. If in doubt, leave it unchecked.', 'rankit-agent-ready'); ?>
                        </p>
                    </td>
                </tr>
            </table>

            <?php /* v0.9.142 : Observatoire communautaire (squelette, opt-in)
                    v0.9.150 : Activation réelle (envoi HTTP fonctionnel) */ ?>
            <h2 class="title" style="margin-top:32px">
                <?php esc_html_e('Community Observatory', 'rankit-agent-ready'); ?>
                <?php
                // v0.9.150 : badge dynamique selon le statut de la dernière transmission
                $last_send = get_option('rankagre_community_last_send', null);
                $community_active = !empty($settings['community_stats_enabled']);
                if ($community_active && is_array($last_send) && ($last_send['status'] ?? 0) === 204) :
                    ?>
                    <span style="display:inline-block;margin-left:8px;padding:2px 8px;background:#dcfce7;color:#166534;border-radius:4px;font-size:11px;font-weight:600;vertical-align:middle">
                        <?php esc_html_e('Active', 'rankit-agent-ready'); ?>
                    </span>
                <?php elseif ($community_active) : ?>
                    <span style="display:inline-block;margin-left:8px;padding:2px 8px;background:#dbeafe;color:#1e40af;border-radius:4px;font-size:11px;font-weight:600;vertical-align:middle">
                        <?php esc_html_e('Opt-in enabled', 'rankit-agent-ready'); ?>
                    </span>
                <?php else : ?>
                    <span style="display:inline-block;margin-left:8px;padding:2px 8px;background:#e5e7eb;color:#374151;border-radius:4px;font-size:11px;font-weight:600;vertical-align:middle">
                        <?php esc_html_e('Disabled', 'rankit-agent-ready'); ?>
                    </span>
                <?php endif; ?>
            </h2>
            <div class="rankagre-callout" style="background:#eff6ff;border-left:3px solid #3b82f6;padding:12px 16px;margin:12px 0 18px;max-width:760px">
                <p style="margin:0 0 8px;font-size:13px">
                    <?php esc_html_e('Help build the first independent observatory of agent-ready adoption by AI bots. When you enable this option, your site will send 100% anonymous statistics once a week to wp-agent-ready.com, which aggregates data from the whole community and publishes a public dashboard.', 'rankit-agent-ready'); ?>
                </p>
                <?php
                /* v0.9.150 : statut du dernier envoi (si déjà eu lieu) */
                if (is_array($last_send) && !empty($last_send['timestamp'])) :
                    $ts        = (int) $last_send['timestamp'];
                    $status    = (int) ($last_send['status'] ?? 0);
                    $bytes     = (int) ($last_send['bytes'] ?? 0);
                    $error     = (string) ($last_send['error'] ?? '');
                    $time_ago  = human_time_diff($ts, current_time('U', true));
                    if ($status === 204) {
                        $status_label = '✓ ' . esc_html__('Last successful send', 'rankit-agent-ready');
                        $color = '#16a34a';
                    } elseif ($status === 429) {
                        $status_label = '⏱ ' . esc_html__('Rate-limited (1 send every 6 days, normal)', 'rankit-agent-ready');
                        $color = '#0284c7';
                    } elseif ($status === 0) {
                        $status_label = '✗ ' . esc_html__('Network error', 'rankit-agent-ready');
                        $color = '#dc2626';
                    } else {
                        /* translators: %d: HTTP status code (4xx, 5xx) */
                        $status_label = '✗ ' . esc_html(sprintf(__('HTTP error %d', 'rankit-agent-ready'), $status));
                        $color = '#dc2626';
                    }
                    ?>
                    <p style="margin:0;font-size:12px;color:#475569">
                        <strong><?php esc_html_e('Status:', 'rankit-agent-ready'); ?></strong>
                        <span style="color:<?php echo esc_attr($color); ?>"><?php echo wp_kses_post($status_label); ?></span>
                        ·
                        <?php /* translators: %s: time elapsed since last send (e.g. "2 hours") */
                        echo esc_html(sprintf(__('%s ago', 'rankit-agent-ready'), $time_ago)); ?>
                        <?php if ($bytes > 0) : ?>
                            · <?php /* translators: %d: dynamic value injected at runtime */ echo esc_html(sprintf(__('%d bytes sent', 'rankit-agent-ready'), $bytes)); ?>
                        <?php endif; ?>
                        <?php if ($error !== '' && $status !== 204 && $status !== 429) : ?>
                            <br><span style="font-size:11px;color:#7c2d12;font-family:monospace"><?php echo esc_html($error); ?></span>
                        <?php endif; ?>
                    </p>
                <?php else : ?>
                    <p style="margin:0;font-size:12px;color:#475569">
                        <strong><?php esc_html_e('Status:', 'rankit-agent-ready'); ?></strong>
                        <?php esc_html_e('Nothing sent yet. The weekly cron will send the data every Sunday at 3:00 UTC. You can test sending manually below.', 'rankit-agent-ready'); ?>
                    </p>
                <?php endif; ?>
            </div>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Share anonymous statistics', 'rankit-agent-ready'); ?></th>
                    <td>
                        <?php
                        /* v0.9.986 : la checkbox de contribution est maintenant rendue
                           dans la section "Activité IA" ci-dessus (sous-bloc "Et partager"),
                           pour respecter le couplage tracking ↔ observatoire. Ici on
                           affiche uniquement l'ÉTAT actuel + le lien vers les deux
                           emplacements de configuration possibles. */
                        $tracking_active = !empty($settings['analytics_enabled']);
                        $community_on    = !empty($settings['community_stats_enabled']);
                        ?>
                        <?php if ($community_on) : ?>
                            <p style="margin:0 0 8px;font-size:13px;color:#16a34a;font-weight:500">
                                <span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#16a34a;vertical-align:middle;margin-right:6px"></span>
                                <?php esc_html_e('Sharing active. Your site contributes to the Observatory.', 'rankit-agent-ready'); ?>
                            </p>
                            <p class="description" style="margin:0 0 12px;max-width:680px">
                                <?php
                                /* Lien hash vers l'onglet Observatoire (le JS data-rankagre-tab gère le switch) */
                                printf(
                                    /* translators: %s: link to observatory tab */
                                    esc_html__('See how you compare with the community: %s', 'rankit-agent-ready'),
                                    '<a href="#observatory" data-rankagre-goto-tab="observatory">' .
                                    esc_html__('open the Observatory tab', 'rankit-agent-ready') .
                                    ' →</a>'
                                );
                                ?>
                            </p>
                        <?php elseif (!$tracking_active) : ?>
                            <p style="margin:0 0 8px;font-size:13px;color:#b26200;font-weight:500">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align:-2px"><rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                                <?php esc_html_e('Sharing unavailable: first enable local AI bot tracking.', 'rankit-agent-ready'); ?>
                            </p>
                            <p class="description" style="margin:0 0 12px;max-width:680px">
                                <?php esc_html_e('Local tracking is what counts AI bot visits on your site. Without it, your contribution would be empty. Enable it in the “AI activity” section above.', 'rankit-agent-ready'); ?>
                            </p>
                        <?php else : ?>
                            <p style="margin:0 0 8px;font-size:13px;color:#50575e">
                                <?php esc_html_e('Sharing inactive. You log bots locally but you do not (yet) contribute to the community Observatory.', 'rankit-agent-ready'); ?>
                            </p>
                            <p class="description" style="margin:0 0 12px;max-width:680px">
                                <?php
                                printf(
                                    /* translators: %s: link to enable in observatory tab */
                                    esc_html__('To contribute: check “And share anonymously” in the AI activity section above, or %s.', 'rankit-agent-ready'),
                                    '<a href="#observatory" data-rankagre-goto-tab="observatory">' .
                                    esc_html__('discover the Observatory first', 'rankit-agent-ready') .
                                    ' →</a>'
                                );
                                ?>
                            </p>
                        <?php endif; ?>

                        <p class="description" style="margin:6px 0 4px;max-width:680px">
                            <?php esc_html_e('Data sent: number of hits per AI bot (ChatGPT, Claude, Perplexity, etc.) for each resource type (llms.txt, .md, api-catalog.json, homepage). Aggregated weekly.', 'rankit-agent-ready'); ?>
                        </p>
                        <p class="description" style="margin-top:6px;max-width:680px;color:#16a34a;font-weight:500">
                            <?php esc_html_e('Data NEVER sent: URLs, page paths, titles, content, IPs, user data, site identifiers.', 'rankit-agent-ready'); ?>
                        </p>
                        <p class="description" style="margin-top:6px;max-width:680px;font-size:11px">
                            <?php esc_html_e('Site identifier: a random code generated once, unrelated to the site\'s address or keys. It is only used to avoid duplicates on the observatory side, not to identify the site.', 'rankit-agent-ready'); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Site category (optional)', 'rankit-agent-ready'); ?></th>
                    <td>
                        <select name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[community_category_hint]" style="max-width:280px">
                            <?php
                            $cat_current = (string) ($settings['community_category_hint'] ?? '');
                            $cat_options = [
                                ''            => __('— Do not specify —', 'rankit-agent-ready'),
                                'restaurant'  => __('Restaurant / Hospitality', 'rankit-agent-ready'),
                                'blog'        => __('Personal / editorial blog', 'rankit-agent-ready'),
                                'ecommerce'   => __('E-commerce / Shop', 'rankit-agent-ready'),
                                'corporate'   => __('Corporate / business site', 'rankit-agent-ready'),
                                'media'       => __('Media / Press', 'rankit-agent-ready'),
                                'portfolio'   => __('Portfolio / Freelance', 'rankit-agent-ready'),
                                'association' => __('Nonprofit / NGO', 'rankit-agent-ready'),
                                'gov'         => __('Government / Public sector', 'rankit-agent-ready'),
                                'edu'         => __('Education / Research', 'rankit-agent-ready'),
                                'other'       => __('Other', 'rankit-agent-ready'),
                            ];
                            foreach ($cat_options as $val => $label) :
                                ?>
                                <option value="<?php echo esc_attr($val); ?>" <?php selected($cat_current, $val); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description" style="margin-top:8px;max-width:680px">
                            <?php esc_html_e('Lets the Observatory aggregate statistics by site type (restaurants, blogs and e-commerce sites do not have the same crawl patterns). No personal data.', 'rankit-agent-ready'); ?>
                        </p>
                    </td>
                </tr>
                <?php if ($community_active) : ?>
                <tr>
                    <th scope="row"><?php esc_html_e('Test send', 'rankit-agent-ready'); ?></th>
                    <td>
                        <?php /* v0.9.150 : bouton de test manuel pour déclencher
                                un envoi immédiat (utile pour debug et premier
                                test après activation, sans attendre le cron
                                hebdomadaire qui ne s'exécute que le dimanche). */ ?>
                        <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_community_test_send'), 'rankagre_community_test_send')); ?>"
                           class="button button-secondary">
                            <?php esc_html_e('Send now (test)', 'rankit-agent-ready'); ?>
                        </a>
                        <p class="description" style="margin-top:8px;max-width:680px">
                            <?php esc_html_e('Forces an immediate send without waiting for the weekly cron. The status will appear in the blue banner above after you click. Note: the server enforces a 6-day rate limit between 2 sends from the same site. A second click on the same day will return HTTP 429 (normal).', 'rankit-agent-ready'); ?>
                        </p>
                    </td>
                </tr>
                <?php endif; ?>
            </table>

            <h2 class="title" style="margin-top:32px"><?php esc_html_e('Plugin credits', 'rankit-agent-ready'); ?></h2>
            <p class="description" style="margin-bottom:14px;max-width:760px">
                <?php esc_html_e('Optional settings to add a discreet mention that your site uses WP Agent Ready. Compliant with WordPress.org guidelines: unchecked by default; enable them manually if you want to support the plugin.', 'rankit-agent-ready'); ?>
            </p>

            <table class="form-table" role="presentation">
                <?php $rankagre_branding_now = get_option(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY, []); $rankagre_branding_now = is_array($rankagre_branding_now) ? !empty($rankagre_branding_now['show_branding']) : false; ?>
                <tr>
                    <th scope="row"><?php esc_html_e('Share widget credit', 'rankit-agent-ready'); ?></th>
                    <td>
                        <input type="hidden" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[branding_link]" value="0">
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[branding_link]" value="1" <?php checked($rankagre_branding_now); ?>>
                            <?php esc_html_e('Show the "Powered by Rankit Agent Ready" credit under the sharing widget', 'rankit-agent-ready'); ?>
                        </label>
                        <p class="description"><?php esc_html_e('Unchecked by default: nothing is added to your site without your consent. When checked, a discreet credit with a link to wp-agent-ready.com appears next to the "Summarize with AI" widget.', 'rankit-agent-ready'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Invisible HTML comment', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[credit_html_comment]" value="1" <?php checked($settings['credit_html_comment'] ?? 0, 1); ?>>
                            <?php esc_html_e('Add an invisible HTML comment in the site\'s <head>', 'rankit-agent-ready'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('A simple HTML comment, completely invisible to human visitors. No visual impact, no design change.', 'rankit-agent-ready'); ?>
                        </p>
                        <p class="description" style="margin-top:8px">
                            <?php esc_html_e('Preview of what will be added:', 'rankit-agent-ready'); ?>
                        </p>
                        <pre style="background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px;padding:8px 10px;font-size:11px;color:#50575e;margin:4px 0 0;display:inline-block"><code>&lt;!-- Markdown negotiated by Rankit Agent Ready · https://wp-agent-ready.com --&gt;</code></pre>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Mention in .md files served to AI', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[credit_md_footer]" value="1" <?php checked($settings['credit_md_footer'] ?? 0, 1); ?>>
                            <?php esc_html_e('Add a credit at the bottom of the Markdown served to AI agents', 'rankit-agent-ready'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('A signature line at the end of the Markdown file, separated by a horizontal rule. Visible only to AI crawlers that parse the Markdown (ClaudeBot, GPTBot, PerplexityBot). No impact on human visitors, who receive HTML.', 'rankit-agent-ready'); ?>
                        </p>
                        <p class="description" style="margin-top:8px">
                            <?php esc_html_e('Preview of what will be added at the bottom of the .md file:', 'rankit-agent-ready'); ?>
                        </p>
                        <pre style="background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px;padding:8px 10px;font-size:11px;color:#50575e;margin:4px 0 0;display:inline-block"><code>---
Servi par Rankit Agent Ready (https://wp-agent-ready.com)</code></pre>
                    </td>
                </tr>

                <!-- ========================================================
                     v0.9.97 : Désinstallation (déplacée depuis Découverte IA)
                     ========================================================
                     Opt-in pour supprimer toutes les données du plugin lors
                     de la désinstallation (Extensions → Supprimer). Désactivé
                     par défaut : la désinstallation préserve les données pour
                     permettre une réinstallation sans perte (comportement WP
                     standard). À activer pour conformité RGPD ou désinstal-
                     lation définitive. Géré par uninstall.php à la racine.
                     v0.9.97 : placée dans l'onglet Configuration (cycle de vie
                     du plugin) plutôt que Découverte IA (qui concerne les
                     formats d'exposition aux moteurs IA). -->
                <tr id="rankagre-uninstall-section">
                    <th scope="row" style="border-top:2px solid #dcdcde;padding-top:24px"><?php esc_html_e('Uninstall', 'rankit-agent-ready'); ?></th>
                    <td style="border-top:2px solid #dcdcde;padding-top:24px">
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[delete_data_on_uninstall]" value="1" <?php checked($settings['delete_data_on_uninstall'] ?? 0, 1); ?>>
                            <strong><?php esc_html_e('Delete all plugin data on uninstall', 'rankit-agent-ready'); ?></strong>
                        </label>
                        <p class="description" style="margin-top:8px">
                            <?php esc_html_e('If enabled, deleting the plugin from the Plugins page will permanently erase:', 'rankit-agent-ready'); ?>
                        </p>
                        <ul style="margin:6px 0 0 24px;font-size:13px;color:#50575e;list-style:disc">
                            <li><?php esc_html_e('The analytics table (logged AI hits) and all counters', 'rankit-agent-ready'); ?></li>
                            <li><?php esc_html_e('All plugin options (configuration, wizard state, migration markers)', 'rankit-agent-ready'); ?></li>
                            <li><?php esc_html_e('All .md files generated in wp-content/uploads/rankit-agent-ready/ (Markdown twins of posts in the posts/ subfolder, author/category/tag archives, homepage, feed)', 'rankit-agent-ready'); ?></li>
                            <li><?php esc_html_e('The injected .htaccess block', 'rankit-agent-ready'); ?></li>
                            <li><?php esc_html_e('The daily analytics data purge cron', 'rankit-agent-ready'); ?></li>
                        </ul>
                        <p class="description" style="margin-top:10px">
                            <?php esc_html_e('Disabled by default (recommended): uninstalling keeps the data so you can reinstall without losing your configuration. Consistent with standard WordPress behavior. Enable it for GDPR compliance (right to erasure) or a permanent uninstall.', 'rankit-agent-ready'); ?>
                        </p>
                        <p class="description" style="margin-top:6px;color:#996800">
                            <strong><?php esc_html_e('Note:', 'rankit-agent-ready'); ?></strong>
                            <?php esc_html_e('this option does NOTHING as long as the plugin stays installed. It is only read by uninstall.php at the exact moment you click “Delete” on the WordPress Plugins page.', 'rankit-agent-ready'); ?>
                        </p>
                    </td>
                </tr>
            </table>

            <?php submit_button(__('Save configuration', 'rankit-agent-ready')); ?>

            </div><!-- /panel config -->

            <!-- =========================================================== -->
            <!-- ONGLET 3 : CACHE & STATIQUE                                  -->
            <!-- =========================================================== -->
            <div class="rankagre-tab-panel" data-rankagre-panel="cache" style="display:none;padding-top:20px">

            <!-- Section : Génération statique -->
            <h2 class="title"><?php esc_html_e('Static generation of .md files', 'rankit-agent-ready'); ?></h2>
            <p class="description"><?php esc_html_e('Pre-generates Markdown twins on disk to bypass HTML cache plugins. Essential with WP Fastest Cache, WP Rocket or LiteSpeed.', 'rankit-agent-ready'); ?></p>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Strategy 3 (hybrid)', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[static_generation]" value="1" <?php checked($settings['static_generation'], 1); ?>>
                            <?php esc_html_e('Generate a .md twin file every time a post is saved', 'rankit-agent-ready'); ?>
                        </label>
                        <p class="description"><?php esc_html_e('The .md twin file lets Apache serve the Markdown directly without going through PHP — reducing server load when an AI crawler visits. If disabled, the plugin generates it on the fly for every hit (PHP load).', 'rankit-agent-ready'); ?></p>

                        <?php
                        /* v0.9.120 : compteur filtré par post_type + libellé adaptatif.
                           Avant : count_md_files() ratissait tout le dossier (articles +
                           pages + archives + index.md), ce qui produisait des affichages
                           trompeurs comme « 14 / 10 articles » quand on décochait Articles
                           mais gardait Pages. Maintenant : on ne compte que les .md
                           correspondant aux post_types cochés, et le libellé reflète
                           strictement ce qu'on compte (« articles », « pages »,
                           « articles et pages », ou « publications » au-delà). */
                        $allowed_types = $settings['post_types'] ?: ['post', 'page'];
                        $md_stats = md_generation_stats($allowed_types);
                        $count_md = $md_stats['generated'];
                        $expected_count = $md_stats['eligible'];

                        // Libellé adaptatif. Whitelist stricte sur les types connus pour
                        // éviter une mauvaise traduction si un post_type custom est ajouté
                        // par filtre. En cas de mix exotique → terme générique « publications ».
                        $has_post = in_array('post', $allowed_types, true);
                        $has_page = in_array('page', $allowed_types, true);
                        $only_known = !array_diff($allowed_types, ['post', 'page']);
                        if ($only_known && $has_post && $has_page) {
                            $count_label_singular_plural = _n('post and page', 'posts and pages', max($expected_count, 2), 'rankit-agent-ready');
                        } elseif ($only_known && $has_post) {
                            $count_label_singular_plural = _n('post', 'posts', max($expected_count, 2), 'rankit-agent-ready');
                        } elseif ($only_known && $has_page) {
                            $count_label_singular_plural = _n('page', 'pages', max($expected_count, 2), 'rankit-agent-ready');
                        } else {
                            $count_label_singular_plural = _n('item', 'items', max($expected_count, 2), 'rankit-agent-ready');
                        }
                        ?>
                        <p style="margin-top:14px">
                            <strong><?php
                                printf(
                                    /* translators: 1: nombre de .md générés, 2: nombre attendu, 3: type de contenu (articles/pages/etc.) */
                                    esc_html__('%1$d / %2$d %3$s have their .md file generated.', 'rankit-agent-ready'),
                                    (int) $count_md,
                                    (int) $expected_count,
                                    esc_html($count_label_singular_plural)
                                );
                            ?></strong>
                        </p>

                        <?php
                        /* 1.1.0 : dire pourquoi des contenus n'ont pas leur fichier. */
                        $rankagre_md_skips = function_exists(__NAMESPACE__ . '\\rankagre_md_skip_items_for_display') ? rankagre_md_skip_items_for_display() : [];
                        if ($rankagre_md_skips) : ?>
                            <details id="rankagre-md-skips" style="margin-top:10px;max-width:680px;background:#fff8e5;border:1px solid #dba617;border-radius:6px;padding:10px 14px" open>
                                <summary style="cursor:pointer"><strong><?php
                                    /* translators: %d: number of contents */
                                    printf(esc_html__('Contents left without a .md file by the last regeneration: %d', 'rankit-agent-ready'), count($rankagre_md_skips));
                                ?></strong></summary>
                                <ul style="margin:10px 0 4px 18px;list-style:disc">
                                    <?php foreach (array_slice($rankagre_md_skips, 0, 50) as $rankagre_md_skip) :
                                        $rankagre_skip_title = get_the_title($rankagre_md_skip['post']);
                                        if ($rankagre_skip_title === '') $rankagre_skip_title = '#' . $rankagre_md_skip['post']->ID;
                                        $rankagre_skip_edit = get_edit_post_link($rankagre_md_skip['post']->ID, 'raw');
                                        ?>
                                        <li>
                                            <?php if ($rankagre_skip_edit) : ?>
                                                <a href="<?php echo esc_url($rankagre_skip_edit); ?>"><?php echo esc_html($rankagre_skip_title); ?></a>
                                            <?php else : ?>
                                                <?php echo esc_html($rankagre_skip_title); ?>
                                            <?php endif; ?>
                                            : <?php echo esc_html($rankagre_md_skip['reason']); ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                                <?php if (count($rankagre_md_skips) > 50) : ?>
                                    <p class="description"><?php
                                        /* translators: %d: number of contents not listed */
                                        printf(esc_html__('…and %d more.', 'rankit-agent-ready'), count($rankagre_md_skips) - 50);
                                    ?></p>
                                <?php endif; ?>
                            </details>
                        <?php elseif ($count_md < $expected_count) : ?>
                            <p class="description" style="margin-top:6px"><?php esc_html_e('Some files are missing. Run the regeneration below: it creates them, and lists here any content it could not process, with the reason.', 'rankit-agent-ready'); ?></p>
                        <?php endif; ?>

                        <!-- Génération progressive par lots (non-bloquante) -->
                        <div id="rankagre-batch-runner" style="margin-top:14px;background:#f6f7f7;border:1px solid #c3c4c7;border-radius:6px;padding:14px;max-width:680px">
                            <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap">
                                <button type="button" class="button button-primary" id="rankagre-batch-start" data-total="<?php echo esc_attr((int) $expected_count); ?>">
                                    <?php esc_html_e('Regenerate .md files (in batches of 10)', 'rankit-agent-ready'); ?>
                                </button>
                                <button type="button" class="button" id="rankagre-batch-stop" disabled>
                                    <?php esc_html_e('Stop', 'rankit-agent-ready'); ?>
                                </button>
                            </div>

                            <p class="rankagre-destructive-link-wrap" style="text-align:left;margin-top:8px">
                                <button type="button" class="rankagre-link-destructive" data-rankagre-show="rankagre-modal-clean">
                                    <?php esc_html_e('Delete all .md files', 'rankit-agent-ready'); ?>
                                </button>
                            </p>

                            <div id="rankagre-batch-status" style="margin-top:12px;display:none">
                                <div class="rankagre-progress-track">
                                    <div id="rankagre-batch-bar" class="rankagre-progress-fill"></div>
                                    <div class="rankagre-progress-label rankagre-progress-label--dark">
                                        <span id="rankagre-batch-percent-dark">0 %</span>
                                    </div>
                                    <div id="rankagre-batch-percent-light-wrap" class="rankagre-progress-label rankagre-progress-label--light" style="--rankagre-progress-fill:0%">
                                        <span id="rankagre-batch-percent-light">0 %</span>
                                    </div>
                                </div>
                                <p id="rankagre-batch-log" class="rankagre-progress-log"></p>
                            </div>

                            <p style="margin:10px 0 0;font-size:12px;color:#646970">
                                <?php esc_html_e('Processing runs in batches of 10 posts, with a pause between batches to avoid overloading the server. You can leave this page: progress resumes where it stopped when you come back.', 'rankit-agent-ready'); ?>
                            </p>
                        </div>

                        <?php rankagre_js_open(); ?>
                        (function() {
                            var startBtn = document.getElementById('rankagre-batch-start');
                            var stopBtn = document.getElementById('rankagre-batch-stop');
                            var statusDiv = document.getElementById('rankagre-batch-status');
                            var bar = document.getElementById('rankagre-batch-bar');
                            // v0.9.923 : double label (dark visible sur blanc, light clipped à la zone bleue)
                            var pctDark = document.getElementById('rankagre-batch-percent-dark');
                            var pctLight = document.getElementById('rankagre-batch-percent-light');
                            var pctLightWrap = document.getElementById('rankagre-batch-percent-light-wrap');
                            var log = document.getElementById('rankagre-batch-log');

                            // Helper qui synchronise les 3 vues (barre + 2 labels)
                            function updateProgress(percent) {
                                bar.style.width = percent + '%';
                                pctDark.textContent = percent + ' %';
                                pctLight.textContent = percent + ' %';
                                pctLightWrap.style.setProperty('--rankagre-progress-fill', percent + '%');
                            }

                            var stopped = false;
                            var ajaxUrl = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
                            var nonce = <?php echo wp_json_encode(wp_create_nonce('rankagre_batch')); ?>;

                            startBtn.addEventListener('click', function() {
                                stopped = false;
                                startBtn.disabled = true;
                                stopBtn.disabled = false;
                                statusDiv.style.display = 'block';
                                singleLeft = 0;
                                crashSkips = 0;
                                networkRetries = 0;
                                runBatch(0, 10, true, null);
                            });

                            stopBtn.addEventListener('click', function() {
                                stopped = true;
                                stopBtn.disabled = true;
                                startBtn.disabled = false;
                                log.textContent += ' ' + <?php echo wp_json_encode(__('[STOP requested by the user]', 'rankit-agent-ready')); ?>;
                            });

                            /* v0.9.155 : extraction robuste du message d'erreur.
                               wp_send_json_error() peut renvoyer un string OU un objet
                               (notamment {message, limit, retry_after_seconds} pour le 429).
                               L'ancienne concaténation directe affichait "[object Object]"
                               quand le payload était un objet, masquant la vraie cause. */
                            function rankagreExtractError(d) {
                                if (typeof d === 'string') return d;
                                if (d && typeof d === 'object') {
                                    if (typeof d.message === 'string') return d.message;
                                    try { return JSON.stringify(d); } catch (e) { return <?php echo wp_json_encode(__('unknown error', 'rankit-agent-ready')); ?>; }
                                }
                                return <?php echo wp_json_encode(__('unknown', 'rankit-agent-ready')); ?>;
                            }

                            /* v0.9.155 : compteur de retries réseau (max 2) pour éviter
                               la boucle infinie si le serveur est définitivement down. */
                            var networkRetries = 0;
                            var MAX_NETWORK_RETRIES = 2;

                            /* 1.1.0 : reprise automatique quand un lot fait tomber le serveur.
                               Le lot fautif est rejoué contenu par contenu (singleLeft) ; un
                               contenu qui ne répond toujours pas est sauté et signalé au
                               serveur (crashedOffset), qui l'inscrit dans la liste affichée
                               sous le compteur. Au-delà de 5 contenus sautés d'affilée, le
                               serveur lui-même ne répond plus : on s'arrête. */
                            var singleLeft = 0;
                            var crashSkips = 0;
                            var MAX_CRASH_SKIPS = 5;
                            var lastStatus = 0;

                            function runBatch(offset, size, fresh, crashedOffset) {
                                if (stopped) return;
                                size = size || 10;
                                var formData = new FormData();
                                formData.append('action', 'rankagre_batch_generate');
                                formData.append('_ajax_nonce', nonce);
                                formData.append('offset', offset);
                                formData.append('batch_size', size);
                                if (fresh) formData.append('fresh', 1);
                                if (crashedOffset !== null && crashedOffset !== undefined) formData.append('crashed_offset', crashedOffset);

                                fetch(ajaxUrl, { method: 'POST', body: formData, credentials: 'same-origin' })
                                    .then(function(r) { lastStatus = r.status; return r.json(); })
                                    .then(function(data) {
                                        if (!data.success) {
                                            /* v0.9.155 : gestion spécifique du 429 rate-limit.
                                               Le plugin renvoie {message: 'rate_limit_exceeded',
                                               limit, retry_after_seconds}. Au lieu d'abandonner,
                                               on attend retry_after_seconds + 1s puis on reprend
                                               automatiquement depuis le même offset. */
                                            if (data.data && data.data.message === 'rate_limit_exceeded') {
                                                var retryIn = (data.data.retry_after_seconds || 60) + 1;
                                                var countdown = retryIn;
                                                log.textContent = <?php echo wp_json_encode(/* translators: %d: seconds left */ __('Host anti-spam pause (%ds left), resuming automatically…', 'rankit-agent-ready')); ?>.replace('%d', countdown);
                                                var tickId = setInterval(function() {
                                                    countdown--;
                                                    if (countdown <= 0 || stopped) {
                                                        clearInterval(tickId);
                                                    } else {
                                                        log.textContent = <?php echo wp_json_encode(/* translators: %d: seconds left */ __('Host anti-spam pause (%ds left), resuming automatically…', 'rankit-agent-ready')); ?>.replace('%d', countdown);
                                                    }
                                                }, 1000);
                                                setTimeout(function() {
                                                    clearInterval(tickId);
                                                    if (!stopped) {
                                                        log.textContent = <?php echo wp_json_encode(/* translators: %d: position in the batch */ __('Resuming processing at position %d…', 'rankit-agent-ready')); ?>.replace('%d', offset);
                                                        runBatch(offset, size, false, null);
                                                    }
                                                }, retryIn * 1000);
                                                return;
                                            }

                                            log.textContent = <?php echo wp_json_encode(__('Error:', 'rankit-agent-ready')); ?> + ' ' + rankagreExtractError(data.data);
                                            startBtn.disabled = false;
                                            stopBtn.disabled = true;
                                            return;
                                        }

                                        // Reset du compteur de retry réseau dès qu'un appel réussit
                                        networkRetries = 0;
                                        crashSkips = 0;
                                        var nextSize = 10;
                                        if (singleLeft > 0) {
                                            singleLeft--;
                                            if (singleLeft > 0) nextSize = 1;
                                        }

                                        var processed = data.data.processed_total;
                                        var total = data.data.total;
                                        var percent = total > 0 ? Math.round((processed / total) * 100) : 0;
                                        updateProgress(percent);
                                        log.innerHTML = '<strong>' + processed + ' / ' + total + '</strong> ' + <?php echo wp_json_encode(__('items processed', 'rankit-agent-ready')); ?> + ' &middot; <strong>' + data.data.last_batch_count + '</strong> ' + <?php echo wp_json_encode(__('in this batch', 'rankit-agent-ready')); ?>;

                                        if (data.data.skipped > 0) {
                                            log.textContent += ' · ' + <?php echo wp_json_encode(/* translators: %d: number of contents */ __('without a file: %d', 'rankit-agent-ready')); ?>.replace('%d', data.data.skipped);
                                        }

                                        if (data.data.done) {
                                            log.textContent += ' · ' + <?php echo wp_json_encode(__('DONE ✓', 'rankit-agent-ready')); ?>;
                                            startBtn.disabled = false;
                                            stopBtn.disabled = true;
                                            // Recharge la page après 2 secondes pour rafraîchir les compteurs
                                            setTimeout(function() { window.location.reload(); }, 2000);
                                        } else {
                                            // Pause de 500ms entre chaque lot pour ne pas saturer le serveur
                                            setTimeout(function() { runBatch(processed, nextSize, false, null); }, 500);
                                        }
                                    })
                                    .catch(function(err) {
                                        /* v0.9.155 : retry réseau auto (max 2 fois) avec backoff
                                           3s. Couvre les déconnexions brèves, timeouts hébergeur,
                                           erreurs 502/503/504 transitoires. Au-delà : stop. */
                                        if (stopped) return;
                                        // Contenu traité seul : une seule nouvelle tentative suffit avant de le sauter.
                                        var maxRetries = size > 1 ? MAX_NETWORK_RETRIES : 1;
                                        if (networkRetries < maxRetries) {
                                            networkRetries++;
                                            log.textContent = <?php echo wp_json_encode(/* translators: 1: attempt number, 2: maximum number of attempts */ __('Connection interrupted (attempt %1$d of %2$d), retrying in 3 seconds…', 'rankit-agent-ready')); ?>.replace('%1$d', networkRetries).replace('%2$d', maxRetries);
                                            setTimeout(function() {
                                                if (!stopped) runBatch(offset, size, fresh, crashedOffset);
                                            }, 3000);
                                            return;
                                        }
                                        networkRetries = 0;
                                        if (size > 1) {
                                            // Le lot ne passe pas : on le rejoue contenu par contenu.
                                            singleLeft = size;
                                            log.textContent = <?php echo wp_json_encode(__('This batch makes the server fail: processing its contents one by one…', 'rankit-agent-ready')); ?>;
                                            setTimeout(function() { if (!stopped) runBatch(offset, 1, fresh, crashedOffset); }, 1500);
                                            return;
                                        }
                                        if (crashSkips < MAX_CRASH_SKIPS) {
                                            // Ce contenu fait tomber le serveur : on le saute et on le signale.
                                            crashSkips++;
                                            if (singleLeft > 0) singleLeft--;
                                            log.textContent = <?php echo wp_json_encode(__('One content makes the server fail: skipped, continuing…', 'rankit-agent-ready')); ?>;
                                            setTimeout(function() { if (!stopped) runBatch(offset + 1, singleLeft > 0 ? 1 : 10, false, offset); }, 1500);
                                            return;
                                        }
                                        log.textContent = <?php echo wp_json_encode(__('Network error:', 'rankit-agent-ready')); ?> + ' ' + (lastStatus >= 400 ? 'HTTP ' + lastStatus + ' · ' : '') + err.message + ' ' + <?php echo wp_json_encode(__('(your host may have throttled the request, try again later)', 'rankit-agent-ready')); ?>;
                                        startBtn.disabled = false;
                                        stopBtn.disabled = true;
                                    });
                            }
                        })();
                        <?php rankagre_js_close(); ?>
                    </td>
                </tr>

                <!-- Page d'accueil Markdown -->
                <tr>
                    <th scope="row"><?php esc_html_e('Markdown homepage', 'rankit-agent-ready'); ?></th>
                    <td>
                        <?php
                        // v0.9.101+ : index.md vit dans uploads/rankit-agent-ready/
                        $static_root_path = function_exists('\\RankitAgentReady\\static_root_dir')
                            ? \RankitAgentReady\static_root_dir()
                            : null;
                        $static_root_url = function_exists('\\RankitAgentReady\\static_root_url')
                            ? \RankitAgentReady\static_root_url()
                            : null;
                        $homepage_md_path = $static_root_path !== null
                            ? $static_root_path . 'index.md'
                            : null;
                        $homepage_md_exists = $homepage_md_path !== null && file_exists($homepage_md_path);
                        $homepage_md_size = $homepage_md_exists ? filesize($homepage_md_path) : 0;
                        $homepage_md_url = $static_root_url !== null ? $static_root_url . 'index.md' : '';
                        $show_on_front = get_option('show_on_front');
                        $front_page_id = (int) get_option('page_on_front');
                        ?>
                        <p style="margin:0 0 8px">
                            <strong><?php esc_html_e('Current status:', 'rankit-agent-ready'); ?></strong>
                            <?php if ($homepage_md_exists) : ?>
                                <span style="color:#16a34a">✓ <?php /* translators: %s: dynamic value injected at runtime */ printf(esc_html__('index.md present (%s bytes)', 'rankit-agent-ready'), number_format($homepage_md_size)); ?></span>
                            <?php else : ?>
                                <span style="color:#dc2626">✗ <?php esc_html_e('index.md not generated yet', 'rankit-agent-ready'); ?></span>
                            <?php endif; ?>
                        </p>

                        <p style="margin:0 0 8px;font-size:13px;color:#646970">
                            <?php if ($show_on_front === 'page' && $front_page_id > 0) :
                                $fp = get_post($front_page_id);
                                ?>
                                <?php esc_html_e('Detected WordPress configuration:', 'rankit-agent-ready'); ?>
                                <strong><?php esc_html_e('static homepage', 'rankit-agent-ready'); ?></strong>
                                (<?php echo $fp ? esc_html($fp->post_title) : '?'; ?>).
                                <?php esc_html_e('The index.md file will be the Markdown twin of this page.', 'rankit-agent-ready'); ?>
                            <?php else : ?>
                                <?php esc_html_e('Detected WordPress configuration:', 'rankit-agent-ready'); ?>
                                <strong><?php esc_html_e('latest posts list', 'rankit-agent-ready'); ?></strong>.
                                <?php esc_html_e('The index.md file will be a structured Markdown index listing recent posts and main pages.', 'rankit-agent-ready'); ?>
                            <?php endif; ?>
                        </p>

                        <p style="margin:8px 0 0">
                            <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_regen_homepage'), 'rankagre_regen_homepage')); ?>" class="button">
                                <?php esc_html_e('Regenerate index.md now', 'rankit-agent-ready'); ?>
                            </a>
                            <?php if ($homepage_md_exists && $homepage_md_url !== '') : ?>
                                <a href="<?php echo esc_url($homepage_md_url); ?>" target="_blank" rel="noopener" class="button">
                                    <?php esc_html_e('View file', 'rankit-agent-ready'); ?>
                                </a>
                            <?php endif; ?>
                        </p>

                        <p style="margin:8px 0 0;font-size:12px;color:#646970">
                            <?php esc_html_e('The file is served at the URL', 'rankit-agent-ready'); ?>
                            <code><?php echo esc_html($homepage_md_url ?: '(uploads inaccessible)'); ?></code>.
                            <?php esc_html_e('This URL is announced to AI crawlers via the <link rel="alternate" type="text/markdown"> tag in the <head> of the HTML homepage. v0.9.101+: centralized in uploads/rankit-agent-ready/ for a clean uninstall.', 'rankit-agent-ready'); ?>
                        </p>
                    </td>
                </tr>
            </table>

            <?php
            // ========================================================================
            // v0.9.111 : Section ARCHIVES WordPress (statique)
            // ========================================================================
            // L'admin peut générer manuellement les .md des archives (catégories,
            // tags, auteurs) via 3 boutons batch. Pas de génération automatique au
            // save_post (retiré en v0.9.111 pour éviter les pénalités de perf sur
            // les sites avec beaucoup de tags par article).
            //
            // Le fallback Accept Markdown sur les pages d'archives (template_redirect)
            // garantit que les crawlers IA reçoivent toujours un markdown à jour,
            // même si les fichiers physiques ne sont pas régénérés. Les fichiers
            // physiques sont une optimisation cache (score 100/100 sur l'audit
            // Cloudflare isitagentready.com, crawlers
            // naïfs sans Accept Markdown).
            //
            // Les sections n'apparaissent QUE si l'option correspondante est activée
            // dans Configuration → Archives WordPress servies en Markdown.

            $archives_enabled_any = !empty($settings['md_archives_category_enabled'])
                || !empty($settings['md_archives_tag_enabled'])
                || !empty($settings['md_archives_author_enabled']);

            if ($archives_enabled_any) :
                // Récupération des compteurs pour affichage
                $static_root_for_arch = function_exists('\\RankitAgentReady\\static_root_dir')
                    ? \RankitAgentReady\static_root_dir()
                    : null;

                // Compte les catégories/tags/auteurs avec un .md généré (filtre par préfixe)
                $count_cat_files = 0;
                $count_tag_files = 0;
                $count_author_files = 0;
                if ($static_root_for_arch !== null && is_dir($static_root_for_arch)) {
                    try {
                        $it = new \DirectoryIterator($static_root_for_arch);
                        foreach ($it as $f) {
                            if ($f->isDot() || !$f->isFile() || $f->getExtension() !== 'md' || $f->isLink()) continue;
                            $base = $f->getBasename();
                            if (strpos($base, 'category-') === 0) $count_cat_files++;
                            elseif (strpos($base, 'tag-') === 0) $count_tag_files++;
                            elseif (strpos($base, 'author-') === 0) $count_author_files++;
                        }
                    } catch (\Throwable $e) {
                        // skip silencieusement
                    }
                }

                // Total attendu : nombre de catégories/tags avec articles + auteurs publiants
                $expected_cat = (int) wp_count_terms(['taxonomy' => 'category', 'hide_empty' => true]);
                $expected_tag = (int) wp_count_terms(['taxonomy' => 'post_tag', 'hide_empty' => true]);
                $expected_author = count(get_users([
                    'has_published_posts' => ['post'],
                    'fields'              => 'ID',
                    'number'              => 500,
                ]));
            ?>

            <h2 class="title"><?php esc_html_e('WordPress archives (static)', 'rankit-agent-ready'); ?></h2>
            <p class="description">
                <?php esc_html_e('Manual generation of static .md files for archives (categories, tags, authors). These files serve AI crawlers with no PHP load (ideal for a 100/100 score on the Cloudflare isitagentready.com audit). If they are missing, the plugin serves the Markdown on the fly via Accept Markdown — your crawlers will never see a 404.', 'rankit-agent-ready'); ?>
            </p>

            <table class="form-table" role="presentation">

                <?php if (!empty($settings['md_archives_category_enabled'])) : ?>
                <!-- === CATÉGORIES === -->
                <tr>
                    <th scope="row"><?php esc_html_e('Categories', 'rankit-agent-ready'); ?></th>
                    <td>
                        <p style="margin:0 0 10px">
                            <strong><?php /* translators: %d: dynamic value injected at runtime */ printf(esc_html__('%1$d / %2$d categories have their .md file generated.', 'rankit-agent-ready'), absint($count_cat_files), absint($expected_cat)); ?></strong>
                        </p>
                        <div class="rankagre-archive-batch" data-archive-type="category" data-total="<?php echo esc_attr((int) $expected_cat); ?>" style="background:#f6f7f7;border:1px solid #c3c4c7;border-radius:6px;padding:14px;max-width:680px">
                            <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap">
                                <button type="button" class="button button-primary rankagre-archive-start">
                                    <?php esc_html_e('Regenerate category .md files (in batches of 10)', 'rankit-agent-ready'); ?>
                                </button>
                                <button type="button" class="button rankagre-archive-stop" disabled>
                                    <?php esc_html_e('Stop', 'rankit-agent-ready'); ?>
                                </button>
                            </div>
                            <p style="text-align:left;margin-top:8px">
                                <button type="button" class="rankagre-link-destructive rankagre-archive-cleanup">
                                    <?php esc_html_e('Delete all category .md files', 'rankit-agent-ready'); ?>
                                </button>
                            </p>
                            <div class="rankagre-archive-status" style="margin-top:12px;display:none">
                                <div class="rankagre-progress-track">
                                    <div class="rankagre-archive-bar rankagre-progress-fill"></div>
                                    <div class="rankagre-progress-label rankagre-progress-label--dark">
                                        <span class="rankagre-archive-percent-dark">0 %</span>
                                    </div>
                                    <div class="rankagre-archive-percent-light-wrap rankagre-progress-label rankagre-progress-label--light" style="--rankagre-progress-fill:0%">
                                        <span class="rankagre-archive-percent-light">0 %</span>
                                    </div>
                                </div>
                                <p class="rankagre-archive-log rankagre-progress-log"></p>
                            </div>
                        </div>
                    </td>
                </tr>
                <?php endif; ?>

                <?php if (!empty($settings['md_archives_tag_enabled'])) : ?>
                <!-- === TAGS === -->
                <tr>
                    <th scope="row"><?php esc_html_e('Tags', 'rankit-agent-ready'); ?></th>
                    <td>
                        <p style="margin:0 0 10px">
                            <strong><?php /* translators: %d: dynamic value injected at runtime */ printf(esc_html__('%1$d / %2$d tags have their .md file generated.', 'rankit-agent-ready'), absint($count_tag_files), absint($expected_tag)); ?></strong>
                        </p>
                        <div class="rankagre-archive-batch" data-archive-type="tag" data-total="<?php echo esc_attr((int) $expected_tag); ?>" style="background:#f6f7f7;border:1px solid #c3c4c7;border-radius:6px;padding:14px;max-width:680px">
                            <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap">
                                <button type="button" class="button button-primary rankagre-archive-start">
                                    <?php esc_html_e('Regenerate tag .md files (in batches of 10)', 'rankit-agent-ready'); ?>
                                </button>
                                <button type="button" class="button rankagre-archive-stop" disabled>
                                    <?php esc_html_e('Stop', 'rankit-agent-ready'); ?>
                                </button>
                            </div>
                            <p style="text-align:left;margin-top:8px">
                                <button type="button" class="rankagre-link-destructive rankagre-archive-cleanup">
                                    <?php esc_html_e('Delete all tag .md files', 'rankit-agent-ready'); ?>
                                </button>
                            </p>
                            <div class="rankagre-archive-status" style="margin-top:12px;display:none">
                                <div class="rankagre-progress-track">
                                    <div class="rankagre-archive-bar rankagre-progress-fill"></div>
                                    <div class="rankagre-progress-label rankagre-progress-label--dark">
                                        <span class="rankagre-archive-percent-dark">0 %</span>
                                    </div>
                                    <div class="rankagre-archive-percent-light-wrap rankagre-progress-label rankagre-progress-label--light" style="--rankagre-progress-fill:0%">
                                        <span class="rankagre-archive-percent-light">0 %</span>
                                    </div>
                                </div>
                                <p class="rankagre-archive-log rankagre-progress-log"></p>
                            </div>
                        </div>
                    </td>
                </tr>
                <?php endif; ?>

                <?php if (!empty($settings['md_archives_author_enabled'])) : ?>
                <!-- === AUTEURS === -->
                <tr>
                    <th scope="row"><?php esc_html_e('Authors', 'rankit-agent-ready'); ?></th>
                    <td>
                        <p style="margin:0 0 10px">
                            <strong><?php /* translators: %d: dynamic value injected at runtime */ printf(esc_html__('%1$d / %2$d authors have their .md file generated.', 'rankit-agent-ready'), absint($count_author_files), absint($expected_author)); ?></strong>
                        </p>
                        <div class="rankagre-archive-batch" data-archive-type="author" data-total="<?php echo esc_attr((int) $expected_author); ?>" style="background:#f6f7f7;border:1px solid #c3c4c7;border-radius:6px;padding:14px;max-width:680px">
                            <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap">
                                <button type="button" class="button button-primary rankagre-archive-start">
                                    <?php esc_html_e('Regenerate author .md files (in batches of 10)', 'rankit-agent-ready'); ?>
                                </button>
                                <button type="button" class="button rankagre-archive-stop" disabled>
                                    <?php esc_html_e('Stop', 'rankit-agent-ready'); ?>
                                </button>
                            </div>
                            <p style="text-align:left;margin-top:8px">
                                <button type="button" class="rankagre-link-destructive rankagre-archive-cleanup">
                                    <?php esc_html_e('Delete all author .md files', 'rankit-agent-ready'); ?>
                                </button>
                            </p>
                            <div class="rankagre-archive-status" style="margin-top:12px;display:none">
                                <div class="rankagre-progress-track">
                                    <div class="rankagre-archive-bar rankagre-progress-fill"></div>
                                    <div class="rankagre-progress-label rankagre-progress-label--dark">
                                        <span class="rankagre-archive-percent-dark">0 %</span>
                                    </div>
                                    <div class="rankagre-archive-percent-light-wrap rankagre-progress-label rankagre-progress-label--light" style="--rankagre-progress-fill:0%">
                                        <span class="rankagre-archive-percent-light">0 %</span>
                                    </div>
                                </div>
                                <p class="rankagre-archive-log rankagre-progress-log"></p>
                            </div>
                        </div>
                    </td>
                </tr>
                <?php endif; ?>

            </table>

            <?php rankagre_js_open(); ?>
            // === v0.9.111 : Logique commune des 3 batches archives ===
            // On gère les 3 sections (catégorie, tag, auteur) via délégation pour
            // partager le même code JS. Chaque section porte data-archive-type.
            (function() {
                var ajaxUrl = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
                var archivesNonce = <?php echo wp_json_encode(wp_create_nonce('rankagre_batch_archives')); ?>;

                /* v0.9.118 : fonction AJAX partagée pour la suppression d'un type
                   d'archive. Centralisée pour être réutilisée par :
                    - le handler du bouton « Confirmer et supprimer » de la modale
                      (rankagre-archive-cleanup-confirm)
                    - le fallback confirm() en cas de modale non rendue
                   Le côté serveur reste inchangé : action AJAX rankagre_archives_cleanup
                   avec le même nonce rankagre_batch_archives. */
                function rankagreArchivesCleanupAjax(type) {
                    var formData = new FormData();
                    formData.append('action', 'rankagre_archives_cleanup');
                    formData.append('_ajax_nonce', archivesNonce);
                    formData.append('type', type);
                    return fetch(ajaxUrl, { method: 'POST', body: formData, credentials: 'same-origin' })
                        .then(function(r) { return r.json(); })
                        .then(function(data) {
                            if (data.success) {
                                setTimeout(function() { window.location.reload(); }, 500);
                            } else {
                                alert(<?php echo wp_json_encode(__('Error:', 'rankit-agent-ready')); ?> + ' ' + (data.data || <?php echo wp_json_encode(__('unknown', 'rankit-agent-ready')); ?>));
                            }
                        })
                        .catch(function(err) { alert(<?php echo wp_json_encode(__('Network error:', 'rankit-agent-ready')); ?> + ' ' + err.message); });
                }

                /* v0.9.118 : handler des boutons « Confirmer et supprimer » des
                   modales d'archives (rankagre-modal-clean-archives-{category|tag|author}).
                   Chaque bouton porte data-archive-type et data-modal-id. On ferme
                   la modale, on désactive le bouton pour empêcher le double-clic,
                   puis on délègue à rankagreArchivesCleanupAjax(). */
                document.querySelectorAll('.rankagre-archive-cleanup-confirm').forEach(function(btn) {
                    btn.addEventListener('click', function() {
                        var type = btn.getAttribute('data-archive-type');
                        var modalId = btn.getAttribute('data-modal-id');
                        if (!type) return;
                        // Whitelist defense-in-depth (le serveur revérifie côté
                        // rankagre_archives_cleanup, mais autant ne pas envoyer de garbage)
                        if (type !== 'category' && type !== 'tag' && type !== 'author') return;
                        btn.disabled = true;
                        var modal = document.getElementById(modalId);
                        if (modal) modal.style.display = 'none';
                        rankagreArchivesCleanupAjax(type);
                    });
                });

                document.querySelectorAll('.rankagre-archive-batch').forEach(function(container) {
                    var type = container.getAttribute('data-archive-type');
                    var total = parseInt(container.getAttribute('data-total'), 10) || 0;
                    var startBtn = container.querySelector('.rankagre-archive-start');
                    var stopBtn = container.querySelector('.rankagre-archive-stop');
                    var cleanupBtn = container.querySelector('.rankagre-archive-cleanup');
                    var statusDiv = container.querySelector('.rankagre-archive-status');
                    var bar = container.querySelector('.rankagre-archive-bar');
                    // v0.9.923 : double label (dark visible sur blanc, light clipped à la zone bleue)
                    var pctDark = container.querySelector('.rankagre-archive-percent-dark');
                    var pctLight = container.querySelector('.rankagre-archive-percent-light');
                    var pctLightWrap = container.querySelector('.rankagre-archive-percent-light-wrap');
                    var log = container.querySelector('.rankagre-archive-log');
                    var stopped = false;

                    // Helper qui synchronise les 3 vues (barre + 2 labels)
                    function updateProgress(percent) {
                        bar.style.width = percent + '%';
                        pctDark.textContent = percent + ' %';
                        pctLight.textContent = percent + ' %';
                        pctLightWrap.style.setProperty('--rankagre-progress-fill', percent + '%');
                    }
                    /* v0.9.155 : compteur retry réseau (max 2), scope par container
                       pour ne pas mélanger les 3 batches archives qui tournent
                       potentiellement en parallèle. */
                    var networkRetries = 0;
                    var MAX_NETWORK_RETRIES = 2;

                    startBtn.addEventListener('click', function() {
                        stopped = false;
                        startBtn.disabled = true;
                        stopBtn.disabled = false;
                        statusDiv.style.display = 'block';
                        runBatch(0);
                    });

                    stopBtn.addEventListener('click', function() {
                        stopped = true;
                        stopBtn.disabled = true;
                        startBtn.disabled = false;
                        log.textContent += ' ' + <?php echo wp_json_encode(__('[STOP requested]', 'rankit-agent-ready')); ?>;
                    });

                    cleanupBtn.addEventListener('click', function() {
                        /* v0.9.118 : ouverture de la modale dédiée au lieu d'un
                           confirm() JS standard. La modale (rankagre-modal-clean-archives-{type})
                           est rendue côté PHP au niveau du wrap principal. Le bouton
                           "Confirmer et supprimer" de la modale déclenche l'AJAX
                           via un handler partagé (rankagre-archive-cleanup-confirm),
                           qui réutilise exactement la même logique fetch que ci-dessous. */
                        var modalId = 'rankagre-modal-clean-archives-' + type;
                        var modal = document.getElementById(modalId);
                        if (modal) {
                            modal.style.display = 'flex';
                        } else {
                            /* Fallback de defense-in-depth : si la modale n'est pas rendue
                               (cas extrême type override de template), on retombe sur l'ancien
                               confirm() pour ne pas perdre la fonctionnalité. */
                            if (!confirm(<?php echo wp_json_encode(__('Delete all .md files of this type?', 'rankit-agent-ready')); ?>)) return;
                            rankagreArchivesCleanupAjax(type);
                        }
                    });

                    function runBatch(offset) {
                        if (stopped) return;
                        var formData = new FormData();
                        formData.append('action', 'rankagre_batch_archives_' + type);
                        formData.append('_ajax_nonce', archivesNonce);
                        formData.append('offset', offset);
                        formData.append('batch_size', 10);

                        fetch(ajaxUrl, { method: 'POST', body: formData, credentials: 'same-origin' })
                            .then(function(r) { return r.json(); })
                            .then(function(data) {
                                if (!data.success) {
                                    /* v0.9.155 : gestion 429 rate-limit identique au batch articles.
                                       Voir Fix #2 plus haut pour le raisonnement complet. */
                                    if (data.data && data.data.message === 'rate_limit_exceeded') {
                                        var retryIn = (data.data.retry_after_seconds || 60) + 1;
                                        var countdown = retryIn;
                                        log.textContent = <?php echo wp_json_encode(/* translators: %d: seconds left */ __('Host anti-spam pause (%ds left), resuming automatically…', 'rankit-agent-ready')); ?>.replace('%d', countdown);
                                        var tickId = setInterval(function() {
                                            countdown--;
                                            if (countdown <= 0 || stopped) {
                                                clearInterval(tickId);
                                            } else {
                                                log.textContent = <?php echo wp_json_encode(/* translators: %d: seconds left */ __('Host anti-spam pause (%ds left), resuming automatically…', 'rankit-agent-ready')); ?>.replace('%d', countdown);
                                            }
                                        }, 1000);
                                        setTimeout(function() {
                                            clearInterval(tickId);
                                            if (!stopped) {
                                                log.textContent = <?php echo wp_json_encode(/* translators: %d: position in the batch */ __('Resuming processing at position %d…', 'rankit-agent-ready')); ?>.replace('%d', offset);
                                                runBatch(offset);
                                            }
                                        }, retryIn * 1000);
                                        return;
                                    }

                                    /* v0.9.155 : extraction robuste du message d'erreur
                                       (string ou objet). Avant : '[object Object]'. */
                                    var errMsg = (typeof data.data === 'string')
                                        ? data.data
                                        : (data.data && typeof data.data.message === 'string')
                                            ? data.data.message
                                            : (function() { try { return JSON.stringify(data.data); } catch (e) { return <?php echo wp_json_encode(__('unknown', 'rankit-agent-ready')); ?>; } })();
                                    log.textContent = <?php echo wp_json_encode(__('Error:', 'rankit-agent-ready')); ?> + ' ' + errMsg;
                                    startBtn.disabled = false;
                                    stopBtn.disabled = true;
                                    return;
                                }

                                // Reset compteur retry réseau dès qu'un appel réussit
                                networkRetries = 0;

                                var processed = data.data.processed_total;
                                var t = data.data.total;
                                var percent = t > 0 ? Math.round((processed / t) * 100) : 0;
                                updateProgress(percent);
                                log.innerHTML = '<strong>' + processed + ' / ' + t + '</strong> ' + <?php echo wp_json_encode(__('processed', 'rankit-agent-ready')); ?> + ' &middot; <strong>' + data.data.last_batch_count + '</strong> ' + <?php echo wp_json_encode(__('in this batch', 'rankit-agent-ready')); ?>;

                                if (data.data.done) {
                                    log.textContent += ' · ' + <?php echo wp_json_encode(__('DONE ✓', 'rankit-agent-ready')); ?>;
                                    startBtn.disabled = false;
                                    stopBtn.disabled = true;
                                    setTimeout(function() { window.location.reload(); }, 2000);
                                } else {
                                    setTimeout(function() { runBatch(processed); }, 500);
                                }
                            })
                            .catch(function(err) {
                                /* v0.9.155 : retry réseau auto max 2 fois. */
                                if (networkRetries < MAX_NETWORK_RETRIES && !stopped) {
                                    networkRetries++;
                                    log.textContent = <?php echo wp_json_encode(/* translators: 1: attempt number, 2: maximum number of attempts */ __('Connection interrupted (attempt %1$d of %2$d), retrying in 3 seconds…', 'rankit-agent-ready')); ?>.replace('%1$d', networkRetries).replace('%2$d', MAX_NETWORK_RETRIES);
                                    setTimeout(function() {
                                        if (!stopped) runBatch(offset);
                                    }, 3000);
                                    return;
                                }
                                log.textContent = <?php echo wp_json_encode(__('Network error:', 'rankit-agent-ready')); ?> + ' ' + err.message + ' ' + <?php echo wp_json_encode(__('(your host may have throttled the request, try again later)', 'rankit-agent-ready')); ?>;
                                startBtn.disabled = false;
                                stopBtn.disabled = true;
                            });
                    }
                });
            })();
            <?php rankagre_js_close(); ?>
            <?php endif; // archives_enabled_any ?>

            <?php
            // === RÈGLES .HTACCESS APACHE (section toujours visible) ===
            // Le .htaccess est complémentaire de la stratégie hybride : il garantit
            // que les MIME types, X-Robots-Tag, Content-Disposition et Link headers
            // sont émis au niveau Apache, donc présents même quand un .md statique
            // est servi sans passer par PHP.
            $htaccess_writable_cache = file_exists(rankagre_root_path('.htaccess')) && fs_is_writable(rankagre_root_path('.htaccess'));
            $htaccess_block_content_cache = $htaccess_writable_cache ? safe_read_file(rankagre_root_path('.htaccess')) : null;
            // v0.9.139 : détection précise via rankagre_htaccess_has_main_block().
            $htaccess_has_block_cache = $htaccess_block_content_cache !== null
                && function_exists(__NAMESPACE__ . '\\rankagre_htaccess_has_main_block')
                && \RankitAgentReady\rankagre_htaccess_has_main_block($htaccess_block_content_cache);
            ?>

            <h2 class="title"><?php esc_html_e('Apache .htaccess rules', 'rankit-agent-ready'); ?></h2>
            <p class="description"><?php esc_html_e('The .htaccess block adds MIME types for .md files (otherwise Apache serves application/octet-stream), protective HTTP headers (X-Robots-Tag noindex, Content-Disposition inline), RFC 8288 Link headers, and cache exclusions for AI bots. Recommended on Apache and LiteSpeed.', 'rankit-agent-ready'); ?></p>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('.htaccess block', 'rankit-agent-ready'); ?></th>
                    <td>
                        <?php if (!$htaccess_writable_cache) : ?>
                            <div style="background:#fef2f2;border-left:3px solid #dc2626;padding:8px 12px;font-size:13px">
                                <strong style="color:#dc2626"><?php esc_html_e('.htaccess file is not writable.', 'rankit-agent-ready'); ?></strong><br>
                                <?php esc_html_e('Ask your host to change the permissions, or add the block manually (see documentation).', 'rankit-agent-ready'); ?>
                            </div>
                        <?php else : ?>
                            <p style="margin:0 0 8px">
                                <?php if ($htaccess_has_block_cache) : ?>
                                    <span style="color:#16a34a;font-size:13px;font-weight:600">✓ <?php esc_html_e('.htaccess block active', 'rankit-agent-ready'); ?></span>
                                <?php else : ?>
                                    <span style="color:#646970;font-size:13px">○ <?php esc_html_e('.htaccess block not injected', 'rankit-agent-ready'); ?></span>
                                <?php endif; ?>
                            </p>
                            <p style="margin:0">
                                <?php if ($htaccess_has_block_cache) : ?>
                                    <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_inject_htaccess'), 'rankagre_inject_htaccess')); ?>" class="button button-primary"><?php esc_html_e('Update .htaccess rules', 'rankit-agent-ready'); ?></a>
                                <?php else : ?>
                                    <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_inject_htaccess'), 'rankagre_inject_htaccess')); ?>" class="button button-primary">
                                        <?php esc_html_e('Inject .htaccess rules', 'rankit-agent-ready'); ?>
                                    </a>
                                <?php endif; ?>
                            </p>
                            <?php if ($htaccess_has_block_cache) : ?>
                                <p class="rankagre-destructive-link-wrap" style="text-align:left;margin-top:8px">
                                    <button type="button" class="rankagre-link-destructive" data-rankagre-show="rankagre-modal-remove-htaccess">
                                        <?php esc_html_e('Remove the .htaccess block', 'rankit-agent-ready'); ?>
                                    </button>
                                </p>
                            <?php endif; ?>
                            <p style="font-size:12px;color:#646970;margin:8px 0 0">
                                <?php esc_html_e('The block is added between # BEGIN/END WP Agent-Ready markers so it can be removed cleanly. No permanent change to .htaccess. The block is regenerated automatically when you change certain settings (for example the Google indexing of .md files option).', 'rankit-agent-ready'); ?>
                            </p>
                        <?php endif; ?>
                    </td>
                </tr>
            </table>

            <?php submit_button(__('Save Cache &amp; Static', 'rankit-agent-ready')); ?>

            </div><!-- /panel cache -->

            <!-- =========================================================== -->
            <!-- ONGLET 4 : DÉCOUVERTE IA (robots.txt + feed + llms.txt)      -->
            <!-- =========================================================== -->
            <div class="rankagre-tab-panel" data-rankagre-panel="discovery" style="display:none;padding-top:20px">

            <?php
            /* v0.9.904 : récapitulatif des endpoints exposés aux LLMs en haut
               de l'onglet Découverte IA. Centralise les URLs et leur état (route
               active / fichier physique / désactivé) pour que l'utilisateur ait
               une vue d'ensemble avant de plonger dans la config détaillée des
               différents standards. */
            $endpoints_summary = [
                'robots.txt' => [
                    'url' => home_url('/robots.txt'),
                    'description' => __('Directives for crawlers (including Content-Signal for AI bots)', 'rankit-agent-ready'),
                    'enabled' => true, // toujours actif (WP natif)
                ],
                'llms.txt' => [
                    'url' => home_url('/llms.txt'),
                    'description' => __('Structured Markdown index (llmstxt.org standard)', 'rankit-agent-ready'),
                    'enabled' => (bool) ($settings['llms_txt_enabled'] ?? 1),
                ],
                'llms-full.txt' => [
                    'url' => home_url('/llms-full.txt'),
                    'description' => __('Full index: all Markdown content in one file (adopted by Anthropic, Cloudflare, Pinecone)', 'rankit-agent-ready'),
                    'enabled' => (bool) ($settings['llms_full_txt_enabled'] ?? 1),
                    'new_badge' => true,
                ],
                'sitemap.xml' => [
                    'url' => home_url('/sitemap.xml'),
                    'description' => __('Standard XML sitemap of the site (generated by WordPress or an SEO plugin)', 'rankit-agent-ready'),
                    'enabled' => true,
                ],
                '/.well-known/search' => [
                    'url' => home_url('/.well-known/search?q=wordpress'),
                    'description' => __('Search for AI agents: relevant passages in Markdown ("Search for Agents" convention)', 'rankit-agent-ready'),
                    'enabled' => !empty($settings['agent_search_enabled']),
                    'new_badge' => true,
                ],
                'sitemap-md.xml' => [
                    'url' => home_url('/sitemap-md.xml'),
                    'description' => __('XML sitemap dedicated to Markdown URLs (announced in robots.txt)', 'rankit-agent-ready'),
                    'enabled' => (bool) ($settings['sitemap_md_enabled'] ?? 1),
                    'new_badge' => true,
                ],
            ];
            ?>
            <h2 class="title"><?php esc_html_e('Endpoints exposed to LLMs', 'rankit-agent-ready'); ?></h2>
            <p class="description" style="margin-bottom:14px"><?php esc_html_e('Overview of the routes AI crawlers can discover on your site. Each line can be disabled or configured further down in the dedicated sections.', 'rankit-agent-ready'); ?></p>

            <table class="wp-list-table widefat striped" style="max-width:920px;margin-bottom:24px">
                <thead>
                    <tr>
                        <th style="width:160px"><?php esc_html_e('Endpoint', 'rankit-agent-ready'); ?></th>
                        <th><?php esc_html_e('URL', 'rankit-agent-ready'); ?></th>
                        <th style="width:150px;text-align:center"><?php esc_html_e('Status', 'rankit-agent-ready'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($endpoints_summary as $name => $info): ?>
                        <tr>
                            <td>
                                <strong><code><?php echo esc_html($name); ?></code></strong>
                                <?php if (!empty($info['new_badge'])): ?>
                                    <span style="display:inline-block;background:#dcefff;color:#2271b1;padding:1px 7px;border-radius:3px;font-size:10px;font-weight:600;margin-left:6px;vertical-align:middle">NEW</span>
                                <?php endif; ?>
                                <br>
                                <span style="font-size:12px;color:#646970;line-height:1.45"><?php echo esc_html($info['description']); ?></span>
                            </td>
                            <td>
                                <a href="<?php echo esc_url($info['url']); ?>" target="_blank" rel="noopener" style="font-size:12px">
                                    <code style="background:transparent;padding:0"><?php echo esc_html($info['url']); ?></code>
                                </a>
                            </td>
                            <td style="text-align:center">
                                <?php
                                /* v1.0.0-rc37 : llms.txt fourni par une autre extension. */
                                $rankagre_llms_owner = ($name === 'llms.txt' && function_exists(__NAMESPACE__ . '\\detect_llms_txt_owner'))
                                    ? detect_llms_txt_owner()
                                    : ['owner' => ''];
                                ?>
                                <?php if ($rankagre_llms_owner['owner'] !== ''): ?>
                                    <span style="display:inline-block;background:#fff7e6;color:#8a5300;padding:3px 10px;border-radius:3px;font-size:12px;font-weight:600"><?php
                                        /* translators: %s: nom de l'extension qui fournit llms.txt */
                                        echo esc_html(sprintf(__('Provided by %s', 'rankit-agent-ready'), $rankagre_llms_owner['owner'] === 'other' ? __('a third-party file', 'rankit-agent-ready') : $rankagre_llms_owner['label']));
                                    ?></span>
                                <?php elseif ($info['enabled']): ?>
                                    <span style="display:inline-block;background:#edf8f0;color:#00674f;padding:3px 10px;border-radius:3px;font-size:12px;font-weight:600">✓ <?php esc_html_e('Active', 'rankit-agent-ready'); ?></span>
                                <?php else: ?>
                                    <span style="display:inline-block;background:#fef0f0;color:#a3262c;padding:3px 10px;border-radius:3px;font-size:12px;font-weight:600">✗ <?php esc_html_e('Disabled', 'rankit-agent-ready'); ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <!-- Section : robots.txt -->
            <h2 class="title"><?php esc_html_e('robots.txt enrichment (Content-Signal)', 'rankit-agent-ready'); ?></h2>
            <p class="description"><?php esc_html_e('Declares usage permissions to AI crawlers: indexing for answers (search), model training (ai-train), and real-time inference (ai-input).', 'rankit-agent-ready'); ?></p>

            <div class="notice notice-info inline" style="margin:14px 0 18px;padding:10px 14px;border-left-width:4px;max-width:760px">
                <p style="margin:0;font-size:13px;line-height:1.5">
                    <strong><?php esc_html_e('Good to know:', 'rankit-agent-ready'); ?></strong>
                    <?php esc_html_e('Content-Signal is a proposed standard initiated by Cloudflare (published under the CC0 license) and taken up by the IETF AIPREF (AI Preferences) working group, which is working on official standardization. Google Search Console may show “Unknown directive” on these lines: this is a cosmetic warning with no impact on SEO crawling or on how AI bots process the file. Cloudflare, which deploys these directives on 3.8 million domains, explicitly recommends ignoring this warning.', 'rankit-agent-ready'); ?>
                    <a href="https://contentsignals.org/" target="_blank" rel="noopener noreferrer">contentsignals.org</a>
                </p>
            </div>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Enable Content-Signal', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[extend_robots_txt]" value="1" <?php checked($settings['extend_robots_txt'], 1); ?>>
                            <?php esc_html_e('Add Content-Signal directives to robots.txt', 'rankit-agent-ready'); ?>
                        </label>
                        <p class="description"><?php esc_html_e('Step 67→83 on the isitagentready.com audit. View robots.txt after enabling.', 'rankit-agent-ready'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('robots.txt diagnostics', 'rankit-agent-ready'); ?></th>
                    <td>
                        <?php
                        $robots_info = detect_physical_robots_txt();
                        ?>
                        <?php if ($robots_info['exists']) : ?>
                            <div class="rankagre-callout rankagre-callout--accent" id="rankagre-physical-robots" style="max-width:760px">
                                <div class="rankagre-callout-icon">
                                    <?php echo wp_kses(\RankitAgentReady\icon('alert-triangle', ['size' => 22]), \RankitAgentReady\kses_svg()); ?>
                                </div>
                                <div class="rankagre-callout-body">
                                    <span class="rankagre-callout-title"><?php esc_html_e('Physical robots.txt file detected', 'rankit-agent-ready'); ?></span>
                                    <p>
                                        <?php esc_html_e('A robots.txt file exists at the site root (', 'rankit-agent-ready'); ?><code><?php echo esc_html($robots_info['path']); ?></code><?php esc_html_e('). WordPress CANNOT add Content-Signal to it because it bypasses the virtual robots.txt.', 'rankit-agent-ready'); ?>
                                    </p>
                                    <p>
                                        <strong><?php esc_html_e('Content-Signal status:', 'rankit-agent-ready'); ?></strong>
                                        <?php if (!empty($robots_info['has_content_signal'])) : ?>
                                            <span style="color:#16a34a">✓ <?php
                                                printf(
                                                    /* translators: %d: number of directives */
                                                    esc_html__('Present in the physical file (%d Content-Signal directives)', 'rankit-agent-ready'),
                                                    (int) ($robots_info['signal_count'] ?? 0)
                                                );
                                            ?></span>
                                            <?php if (!empty($robots_info['has_rankagre_block'])) : ?>
                                                <br><span style="color:#16a34a;font-size:12px">✓ <?php esc_html_e('Block managed by the plugin (between # BEGIN/END markers)', 'rankit-agent-ready'); ?></span>
                                            <?php endif; ?>
                                        <?php else : ?>
                                            <span style="color:#dc2626">✗ <?php esc_html_e('MISSING: Content-Signal is not in your robots.txt', 'rankit-agent-ready'); ?></span>
                                        <?php endif; ?>
                                    </p>
                                    <?php
                                    /* 1.0.0 : le plugin ne modifie pas ce fichier. Il propose le
                                       contenu complet à jour, à copier par l'administrateur. */
                                    $rankagre_robots_proposal = enrich_physical_robots_txt();
                                    ?>
                                    <?php if (!empty($rankagre_robots_proposal['proposed_content'])) : ?>
                                        <p style="margin-top:10px">
                                            <?php if (!empty($rankagre_robots_proposal['up_to_date'])) : ?>
                                                <span style="color:#16a34a">✓ <?php esc_html_e('Your file is up to date with the plugin settings.', 'rankit-agent-ready'); ?></span>
                                            <?php else : ?>
                                                <strong><?php esc_html_e('Suggested content: replace your robots.txt file\'s content with the text below (your existing content is kept, the plugin\'s rules are added between markers).', 'rankit-agent-ready'); ?></strong>
                                            <?php endif; ?>
                                        </p>
                                        <?php if (empty($rankagre_robots_proposal['up_to_date'])) : ?>
                                            <textarea readonly rows="12" class="large-text code" data-rankagre-select><?php echo esc_textarea($rankagre_robots_proposal['proposed_content']); ?></textarea>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <p style="margin-top:10px">
                                        <a href="<?php echo esc_url(home_url('/robots.txt')); ?>" target="_blank" rel="noopener" class="button">
                                            <?php esc_html_e('View current robots.txt', 'rankit-agent-ready'); ?>
                                        </a>
                                    </p>
                                    <details style="margin-top:8px">
                                        <summary style="cursor:pointer;font-size:12px;color:#646970"><?php esc_html_e('Preview of current content', 'rankit-agent-ready'); ?></summary>
                                        <pre style="background:#fff;padding:10px;border:1px solid #ddd;font-size:11px;overflow:auto;max-height:200px;margin-top:6px"><?php echo esc_html($robots_info['content_preview']); ?><?php if ($robots_info['size'] > 500) echo "\n… " . esc_html(sprintf(/* translators: %s: total size in bytes */ __('(truncated, %s bytes in total)', 'rankit-agent-ready'), number_format_i18n($robots_info['size']))); ?></pre>
                                    </details>
                                </div>
                            </div>
                        <?php else : ?>
                            <p style="color:#16a34a">✓ <?php esc_html_e('No physical robots.txt file detected.', 'rankit-agent-ready'); ?> <?php esc_html_e('WordPress serves the virtual robots.txt with Content-Signal automatically.', 'rankit-agent-ready'); ?></p>
                            <p style="margin:6px 0 0">
                                <a href="<?php echo esc_url(home_url('/robots.txt')); ?>" target="_blank" rel="noopener" class="button">
                                    <?php esc_html_e('View current robots.txt', 'rankit-agent-ready'); ?>
                                </a>
                            </p>
                        <?php endif; ?>
                    </td>
                </tr>
            </table>

            <!-- Section : Feed Markdown et llms.txt -->
            <h2 class="title"><?php esc_html_e('Markdown feed and llms.txt', 'rankit-agent-ready'); ?></h2>
            <p class="description"><?php esc_html_e('Standard discovery endpoints for AI agents: a Markdown RSS feed at /feed/markdown/ and an llms.txt file at the root listing the available content.', 'rankit-agent-ready'); ?></p>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Rewrite rules', 'rankit-agent-ready'); ?></th>
                    <td>
                        <p style="margin:0 0 8px;font-size:13px">
                            <?php esc_html_e('If /feed/markdown/ or /llms.txt redirects to the homepage instead of returning Markdown, the WordPress rewrite rules were not regenerated after the plugin update.', 'rankit-agent-ready'); ?>
                        </p>
                        <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_flush_rewrite'), 'rankagre_flush_rewrite')); ?>" class="button button-primary">
                            <?php esc_html_e('Regenerate WordPress rewrite rules', 'rankit-agent-ready'); ?>
                        </a>
                        <p style="margin:6px 0 0;font-size:12px;color:#646970">
                            <?php esc_html_e('Same as: Settings → Permalinks → Save (without changing anything).', 'rankit-agent-ready'); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Markdown feed', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[markdown_feed_enabled]" value="1" <?php checked($settings['markdown_feed_enabled'] ?? 1, 1); ?>>
                            <?php esc_html_e('Enable the Markdown feed of latest posts', 'rankit-agent-ready'); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e('URL:', 'rankit-agent-ready'); ?>
                            <a href="<?php echo esc_url(get_feed_link('markdown')); ?>" target="_blank" rel="noopener"><code><?php echo esc_html(get_feed_link('markdown')); ?></code></a>
                            <br>
                            <?php esc_html_e('Lists the 10 latest published posts in Markdown. Announced automatically in the standard RSS feed via &lt;atom:link&gt;.', 'rankit-agent-ready'); ?>
                            <br>
                            <strong><?php esc_html_e('If the URL above redirects to the homepage', 'rankit-agent-ready'); ?></strong>
                            <?php esc_html_e('→ click “Regenerate rewrite rules” above.', 'rankit-agent-ready'); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('llms.txt (llmstxt.org standard)', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[llms_txt_enabled]" value="1" <?php checked($settings['llms_txt_enabled'] ?? 1, 1); ?>>
                            <?php esc_html_e('Enable the /llms.txt route', 'rankit-agent-ready'); ?>
                            <em style="color:#646970;font-size:12px;font-weight:normal"> <?php esc_html_e('(enabled by default)', 'rankit-agent-ready'); ?></em>
                        </label>
                        <p class="description">
                            <?php esc_html_e('URL:', 'rankit-agent-ready'); ?>
                            <a href="<?php echo esc_url(home_url('/llms.txt')); ?>" target="_blank" rel="noopener"><code><?php echo esc_html(home_url('/llms.txt')); ?></code></a>
                            <br>
                            <?php esc_html_e('Content discovery standard for LLMs (proposed by Jeremy Howard, llmstxt.org). A structured Markdown index pointing to the .md versions of posts — the modern equivalent of sitemap.xml for AI agents. Announced in the HTTP Link header.', 'rankit-agent-ready'); ?>
                        </p>

                        <?php
                        /* === Détection automatique de l'état du llms.txt ===
                           Affiche à l'utilisateur si un fichier physique existe à la racine
                           du site (ce qui est servi en priorité par Apache, indépendamment
                           de la rewrite WordPress) ou si c'est WordPress qui génère
                           dynamiquement le contenu. */
                        $llms_state = detect_llms_txt_state();
                        ?>

                        <?php if ($llms_state['serving_mode'] === 'physical'): ?>
                            <div class="rankagre-llms-state rankagre-llms-state-physical">
                                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0">
                                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                                    <polyline points="22 4 12 14.01 9 11.01"/>
                                </svg>
                                <div class="rankagre-llms-state-body">
                                    <strong><?php esc_html_e('Physical file detected at the site root', 'rankit-agent-ready'); ?></strong>
                                    <p class="rankagre-llms-state-detail">
                                        <?php
                                        // v0.9.93 : pattern sécurisé wp_kses(sprintf(__())). La variable
                                        // $physical_file_path passe par esc_html AVANT le wrap <code>, et
                                        // wp_kses re-vérifie en sortie en ne gardant que <code>.
                                        echo wp_kses(
                                            sprintf(
                                                /* translators: %1$s: chemin fichier dans <code>, %2$s: taille, %3$s: date */
                                                __('Apache serves %1$s directly (takes priority over WordPress generation). Size: %2$s. Last modified: %3$s.', 'rankit-agent-ready'),
                                                '<code>' . esc_html($llms_state['physical_file_path']) . '</code>',
                                                esc_html(size_format($llms_state['physical_file_size'])),
                                                esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $llms_state['physical_file_modified']))
                                            ),
                                            ['code' => []]
                                        );
                                        ?>
                                    </p>
                                    <p class="rankagre-llms-state-tracking">
                                        <?php if ($llms_state['tracking_active']): ?>
                                            <span class="rankagre-llms-tracking-on">
                                                <?php esc_html_e('✓ Tracking active via .htaccess for AI bots (human visitors access it directly, with no PHP overhead)', 'rankit-agent-ready'); ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="rankagre-llms-tracking-off">
                                                <?php esc_html_e('Tracking disabled. Enable "Log visits from AI bots" in Configuration > AI activity to measure who reads this file.', 'rankit-agent-ready'); ?>
                                            </span>
                                        <?php endif; ?>
                                    </p>
                                    <?php
                                    /* v1.0.0-rc37 : on nomme l'extension qui a écrit le fichier et on
                                       indique où la désactiver. Option A : avertissement seulement,
                                       Rankit Agent Ready ne touche ni au fichier ni aux réglages du tiers. */
                                    $rankagre_llms_owner = detect_llms_txt_owner();
                                    ?>
                                    <?php if (in_array($rankagre_llms_owner['owner'], ['yoast', 'rankmath', 'aioseo'], true)): ?>
                                        <p class="rankagre-llms-state-note">
                                            <strong><?php
                                                /* translators: %s: nom de l'extension SEO */
                                                echo esc_html(sprintf(__('This file is generated by %s.', 'rankit-agent-ready'), $rankagre_llms_owner['label']));
                                            ?></strong>
                                            <?php
                                            if ($rankagre_llms_owner['regenerates']) {
                                                echo ' ' . esc_html__('Deleting it is not enough: that plugin recreates it.', 'rankit-agent-ready');
                                            }
                                            echo ' ' . esc_html(sprintf(
                                                /* translators: %s: chemin du réglage dans l'autre extension */
                                                __('To serve the Rankit Agent Ready llms.txt (with links to the .md versions), turn off the llms.txt feature in %s. Rankit Agent Ready never changes another plugin\'s settings.', 'rankit-agent-ready'),
                                                $rankagre_llms_owner['where']
                                            ));
                                            ?>
                                        </p>
                                    <?php else: ?>
                                        <p class="rankagre-llms-state-note">
                                            <em>
                                                <?php esc_html_e('Note: the "Enable the route" checkbox above has no effect as long as this physical file exists. The content served is the file\'s, not the version generated by WordPress. To use the plugin\'s dynamic version, delete the physical file.', 'rankit-agent-ready'); ?>
                                            </em>
                                        </p>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php elseif ($llms_state['serving_mode'] === 'dynamic'): ?>
                            <div class="rankagre-llms-state rankagre-llms-state-dynamic">
                                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0">
                                    <circle cx="12" cy="12" r="10"/>
                                    <line x1="12" y1="16" x2="12" y2="12"/>
                                    <line x1="12" y1="8" x2="12.01" y2="8"/>
                                </svg>
                                <div class="rankagre-llms-state-body">
                                    <strong><?php esc_html_e('No physical file at the root', 'rankit-agent-ready'); ?></strong>
                                    <p class="rankagre-llms-state-detail">
                                        <?php esc_html_e('WordPress generates /llms.txt dynamically on each request (with a 12-hour transient cache to reduce server load).', 'rankit-agent-ready'); ?>
                                    </p>
                                    <p class="rankagre-llms-state-tracking">
                                        <?php if ($llms_state['tracking_active']): ?>
                                            <span class="rankagre-llms-tracking-on">
                                                <?php esc_html_e('✓ Tracking active: every AI hit is recorded in the analytics dashboard', 'rankit-agent-ready'); ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="rankagre-llms-tracking-off">
                                                <?php esc_html_e('Tracking disabled. Enable "Log visits from AI bots" in Configuration > AI activity to measure who reads this file.', 'rankit-agent-ready'); ?>
                                            </span>
                                        <?php endif; ?>
                                    </p>
                                </div>
                            </div>
                        <?php else: /* serving_mode === 'disabled' */ ?>
                            <div class="rankagre-llms-state rankagre-llms-state-disabled">
                                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0">
                                    <circle cx="12" cy="12" r="10"/>
                                    <line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/>
                                </svg>
                                <div class="rankagre-llms-state-body">
                                    <strong><?php esc_html_e('/llms.txt route disabled', 'rankit-agent-ready'); ?></strong>
                                    <p class="rankagre-llms-state-detail">
                                        <?php esc_html_e('No physical file and the box above is unchecked: the /llms.txt URL returns 404. Check the box to enable dynamic generation by WordPress, or create a physical llms.txt file at the root.', 'rankit-agent-ready'); ?>
                                    </p>
                                </div>
                            </div>
                        <?php endif; ?>
                    </td>
                </tr>

                <?php
                /* v0.9.904 : section UI dédiée /llms-full.txt (livré en v0.9.900,
                   togglable depuis cette interface). Pattern identique à celui
                   de /llms.txt ci-dessus : toggle + URL + état physique vs
                   dynamique + tracking actif. Cohérent visuellement avec le
                   reste du plugin. */
                $llms_full_state = function_exists(__NAMESPACE__ . '\\detect_llms_full_txt_state')
                    ? \RankitAgentReady\detect_llms_full_txt_state()
                    : ['serving_mode' => 'dynamic', 'physical_file_path' => '', 'physical_file_size' => 0, 'physical_file_modified' => 0];
                ?>
                <tr>
                    <th scope="row"><?php esc_html_e('llms-full.txt (full index)', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[llms_full_txt_enabled]" value="1" <?php checked($settings['llms_full_txt_enabled'] ?? 1, 1); ?>>
                            <?php esc_html_e('Enable the /llms-full.txt route', 'rankit-agent-ready'); ?>
                            <em style="color:#646970;font-size:12px;font-weight:normal"> <?php esc_html_e('(enabled by default)', 'rankit-agent-ready'); ?></em>
                        </label>
                        <p class="description">
                            <?php esc_html_e('URL:', 'rankit-agent-ready'); ?>
                            <a href="<?php echo esc_url(home_url('/llms-full.txt')); ?>" target="_blank" rel="noopener"><code><?php echo esc_html(home_url('/llms-full.txt')); ?></code></a>
                            <br>
                            <?php esc_html_e('Full index concatenating all of the site\'s Markdown content into a single file. De facto standard adopted by Anthropic, Cloudflare, Pinecone, etc. Lets an LLM ingest the entire site in one GET.', 'rankit-agent-ready'); ?>
                        </p>

                        <?php if ($llms_full_state['serving_mode'] === 'physical'): ?>
                            <div class="rankagre-llms-state rankagre-llms-state-physical">
                                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0">
                                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                                    <polyline points="22 4 12 14.01 9 11.01"/>
                                </svg>
                                <div class="rankagre-llms-state-body">
                                    <strong><?php esc_html_e('Physical file detected at the site root', 'rankit-agent-ready'); ?></strong>
                                    <p class="rankagre-llms-state-detail">
                                        <?php
                                        echo wp_kses(
                                            sprintf(
                                                /* translators: %1$s: chemin fichier, %2$s: taille, %3$s: date */
                                                __('Apache serves %1$s directly (takes priority over WordPress generation). Size: %2$s. Last modified: %3$s.', 'rankit-agent-ready'),
                                                '<code>' . esc_html($llms_full_state['physical_file_path']) . '</code>',
                                                esc_html(size_format($llms_full_state['physical_file_size'])),
                                                esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $llms_full_state['physical_file_modified']))
                                            ),
                                            ['code' => []]
                                        );
                                        ?>
                                    </p>
                                    <p class="rankagre-llms-state-tracking" style="color:#00674f;margin:6px 0 0;font-size:12px">
                                        ✓ <?php esc_html_e('Tracking active via .htaccess for AI bots (human visitors get direct access, with no PHP overhead)', 'rankit-agent-ready'); ?>
                                    </p>
                                    <p class="rankagre-llms-state-note" style="color:#646970;margin:6px 0 0;font-size:12px;font-style:italic">
                                        <?php esc_html_e('Note: the "Enable route" box above has no effect as long as this physical file exists. The content served is the file\'s, not the version generated by WordPress. To use the dynamic version, delete the physical file.', 'rankit-agent-ready'); ?>
                                    </p>
                                </div>
                            </div>
                        <?php elseif ($llms_full_state['serving_mode'] === 'dynamic'): ?>
                            <div class="rankagre-llms-state rankagre-llms-state-dynamic">
                                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0">
                                    <circle cx="12" cy="12" r="10"/>
                                    <path d="M12 16v-4"/>
                                    <path d="M12 8h.01"/>
                                </svg>
                                <div class="rankagre-llms-state-body">
                                    <strong><?php esc_html_e('Dynamic generation by WordPress', 'rankit-agent-ready'); ?></strong>
                                    <p class="rankagre-llms-state-detail">
                                        <?php esc_html_e('The file is generated on the fly by WordPress (24-hour transient cache, cleared automatically on every publication or exclusion).', 'rankit-agent-ready'); ?>
                                    </p>
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="rankagre-llms-state rankagre-llms-state-disabled">
                                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0">
                                    <circle cx="12" cy="12" r="10"/>
                                    <line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/>
                                </svg>
                                <div class="rankagre-llms-state-body">
                                    <strong><?php esc_html_e('/llms-full.txt route disabled', 'rankit-agent-ready'); ?></strong>
                                    <p class="rankagre-llms-state-detail">
                                        <?php esc_html_e('No physical file and the box above is unchecked: the /llms-full.txt URL returns 404.', 'rankit-agent-ready'); ?>
                                    </p>
                                </div>
                            </div>
                        <?php endif; ?>
                    </td>
                </tr>

                <?php
                /* v0.9.904 : section UI dédiée /sitemap-md.xml (livré en v0.9.900). */
                $sitemap_md_state = function_exists(__NAMESPACE__ . '\\detect_sitemap_md_state')
                    ? \RankitAgentReady\detect_sitemap_md_state()
                    : ['serving_mode' => 'dynamic', 'physical_file_path' => '', 'physical_file_size' => 0, 'physical_file_modified' => 0];
                ?>
                <tr id="rankagre-agent-search-row">
                    <th scope="row"><?php esc_html_e('Search for AI agents', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[agent_search_enabled]" value="1" <?php checked($settings['agent_search_enabled'] ?? 0, 1); ?>>
                            <?php esc_html_e('Enable the /.well-known/search endpoint', 'rankit-agent-ready'); ?>
                            <em style="color:#646970;font-size:12px;font-weight:normal"> <?php esc_html_e('(disabled by default)', 'rankit-agent-ready'); ?></em>
                        </label>
                        <p class="description">
                            <?php esc_html_e('URL:', 'rankit-agent-ready'); ?>
                            <a href="<?php echo esc_url(home_url('/.well-known/search?q=wordpress')); ?>" target="_blank" rel="noopener"><code><?php echo esc_html(home_url('/.well-known/search?q={query}')); ?></code></a>
                            <br>
                            <?php esc_html_e('An AI agent asks a question and gets the most relevant passages of your site in Markdown, instead of crawling your pages one by one. The plugin advertises this address in your pages ("agent:" meta tags), in Markdown responses and in llms.txt, following the "Search for Agents" convention launched by Cloudflare in November 2026. Everything runs on your site, with no external service.', 'rankit-agent-ready'); ?>
                            <br>
                            <?php esc_html_e('The search covers the content already exposed in Markdown (same exclusions, never private or protected content) and follows your bot access policy. It matches the words of the question, not their meaning. If your site is behind Cloudflare with "Search for Agents" enabled, leave this option off: Cloudflare already answers at this address. After enabling it, click "Regenerate .md files" (Cache & Static tab) so that the .md files already generated carry the announcement too.', 'rankit-agent-ready'); ?>
                        </p>
                        <?php
                        if (!empty($settings['agent_search_enabled']) && function_exists(__NAMESPACE__ . '\\rankagre_agent_search_summary')) :
                            $rankagre_as = \RankitAgentReady\rankagre_agent_search_summary();
                            ?>
                            <div class="rankagre-llms-state" style="margin-top:10px">
                                <div class="rankagre-llms-state-body">
                                    <strong><?php
                                        /* translators: 1: number of searches over the last 30 days, 2: number of searches today */
                                        echo esc_html(sprintf(__('%1$d agent searches over 30 days, including %2$d today', 'rankit-agent-ready'), absint($rankagre_as['total_30']), absint($rankagre_as['today'])));
                                    ?></strong>
                                    <?php if (!empty($rankagre_as['top'])) : ?>
                                        <p class="rankagre-llms-state-detail" style="margin:6px 0 2px"><?php esc_html_e('Most frequent questions:', 'rankit-agent-ready'); ?></p>
                                        <ul style="margin:0 0 0 18px;list-style:disc">
                                            <?php foreach ($rankagre_as['top'] as $rankagre_q => $rankagre_n) : ?>
                                                <li><code><?php echo esc_html((string) $rankagre_q); ?></code> × <?php echo absint($rankagre_n); ?></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                    <?php if (!empty($rankagre_as['empty'])) : ?>
                                        <p class="rankagre-llms-state-detail" style="margin:8px 0 2px"><?php esc_html_e('Questions that returned no result (ideas for content to write):', 'rankit-agent-ready'); ?></p>
                                        <ul style="margin:0 0 0 18px;list-style:disc">
                                            <?php foreach ($rankagre_as['empty'] as $rankagre_q => $rankagre_n) : ?>
                                                <li><code><?php echo esc_html((string) $rankagre_q); ?></code> × <?php echo absint($rankagre_n); ?></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php endif; ?>
                                    <p class="rankagre-llms-state-detail" style="margin:8px 0 0"><?php esc_html_e('These statistics stay on your site: no IP address is kept and nothing is sent anywhere.', 'rankit-agent-ready'); ?></p>
                                </div>
                            </div>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('sitemap-md.xml (sitemap dedicated to .md files)', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[sitemap_md_enabled]" value="1" <?php checked($settings['sitemap_md_enabled'] ?? 1, 1); ?>>
                            <?php esc_html_e('Enable the /sitemap-md.xml route', 'rankit-agent-ready'); ?>
                            <em style="color:#646970;font-size:12px;font-weight:normal"> <?php esc_html_e('(enabled by default)', 'rankit-agent-ready'); ?></em>
                        </label>
                        <p class="description">
                            <?php esc_html_e('URL:', 'rankit-agent-ready'); ?>
                            <a href="<?php echo esc_url(home_url('/sitemap-md.xml')); ?>" target="_blank" rel="noopener"><code><?php echo esc_html(home_url('/sitemap-md.xml')); ?></code></a>
                            <br>
                            <?php esc_html_e('XML sitemap compliant with the sitemaps.org protocol, listing every .md URL on the site with its last modified date. Lets AI bots discover and crawl each .md individually. Announced in /robots.txt.', 'rankit-agent-ready'); ?>
                        </p>

                        <?php if ($sitemap_md_state['serving_mode'] === 'physical'): ?>
                            <div class="rankagre-llms-state rankagre-llms-state-physical">
                                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0">
                                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                                    <polyline points="22 4 12 14.01 9 11.01"/>
                                </svg>
                                <div class="rankagre-llms-state-body">
                                    <strong><?php esc_html_e('Physical file detected at the site root', 'rankit-agent-ready'); ?></strong>
                                    <p class="rankagre-llms-state-detail">
                                        <?php
                                        echo wp_kses(
                                            sprintf(
                                                /* translators: %1$s: file path in <code>, %2$s: size, %3$s: last modified date */
                                                __('Apache serves %1$s directly. Size: %2$s. Last modified: %3$s.', 'rankit-agent-ready'),
                                                '<code>' . esc_html($sitemap_md_state['physical_file_path']) . '</code>',
                                                esc_html(size_format($sitemap_md_state['physical_file_size'])),
                                                esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $sitemap_md_state['physical_file_modified']))
                                            ),
                                            ['code' => []]
                                        );
                                        ?>
                                    </p>
                                    <p class="rankagre-llms-state-tracking" style="color:#00674f;margin:6px 0 0;font-size:12px">
                                        ✓ <?php esc_html_e('Tracking active via .htaccess for AI bots', 'rankit-agent-ready'); ?>
                                    </p>
                                </div>
                            </div>
                        <?php elseif ($sitemap_md_state['serving_mode'] === 'dynamic'): ?>
                            <div class="rankagre-llms-state rankagre-llms-state-dynamic">
                                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0">
                                    <circle cx="12" cy="12" r="10"/>
                                    <path d="M12 16v-4"/>
                                    <path d="M12 8h.01"/>
                                </svg>
                                <div class="rankagre-llms-state-body">
                                    <strong><?php esc_html_e('Dynamic generation by WordPress', 'rankit-agent-ready'); ?></strong>
                                    <p class="rankagre-llms-state-detail">
                                        <?php esc_html_e('The sitemap is generated on the fly by WordPress (24-hour transient cache, cleared automatically on every publication or exclusion).', 'rankit-agent-ready'); ?>
                                    </p>
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="rankagre-llms-state rankagre-llms-state-disabled">
                                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0">
                                    <circle cx="12" cy="12" r="10"/>
                                    <line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/>
                                </svg>
                                <div class="rankagre-llms-state-body">
                                    <strong><?php esc_html_e('/sitemap-md.xml route disabled', 'rankit-agent-ready'); ?></strong>
                                    <p class="rankagre-llms-state-detail">
                                        <?php esc_html_e('No physical file and the box above is unchecked: the /sitemap-md.xml URL returns 404.', 'rankit-agent-ready'); ?>
                                    </p>
                                </div>
                            </div>
                        <?php endif; ?>
                    </td>
                </tr>


            </table>
            <p class="description"><?php esc_html_e('Options for the bundled league/html-to-markdown library. Only change these if you know what you are doing.', 'rankit-agent-ready'); ?></p>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="header_style"><?php esc_html_e('Heading style', 'rankit-agent-ready'); ?></label></th>
                    <td>
                        <select id="header_style" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[header_style]">
                            <option value="atx" <?php selected($settings['header_style'], 'atx'); ?>><?php esc_html_e('ATX (# Heading), recommended', 'rankit-agent-ready'); ?></option>
                            <option value="setext" <?php selected($settings['header_style'], 'setext'); ?>><?php esc_html_e('Setext (Heading followed by === or ---)', 'rankit-agent-ready'); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Conversion options', 'rankit-agent-ready'); ?></th>
                    <td>
                        <fieldset>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[hard_break]" value="1" <?php checked($settings['hard_break'], 1); ?>>
                                <?php esc_html_e('Convert <br> to hard line breaks', 'rankit-agent-ready'); ?>
                            </label><br>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[strip_tags]" value="1" <?php checked($settings['strip_tags'], 1); ?>>
                                <?php esc_html_e('Strip HTML tags with no Markdown equivalent', 'rankit-agent-ready'); ?>
                            </label>
                        </fieldset>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="remove_nodes"><?php esc_html_e('DOM nodes to remove', 'rankit-agent-ready'); ?></label></th>
                    <td>
                        <input type="text" id="remove_nodes" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[remove_nodes]" value="<?php echo esc_attr($settings['remove_nodes']); ?>" class="regular-text" placeholder="script style">
                        <p class="description"><?php esc_html_e('Space-separated list. Recommended: “script style”.', 'rankit-agent-ready'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="cache_duration_minutes"><?php esc_html_e('Cache duration (minutes)', 'rankit-agent-ready'); ?></label></th>
                    <td>
                        <input type="number" id="cache_duration_minutes" name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[cache_duration_minutes]" value="<?php echo esc_attr((int) $settings['cache_duration_minutes']); ?>" min="1" max="10080" class="small-text">
                        <p class="description"><?php esc_html_e('Cache for the HTML → Markdown conversion (Redis/Memcached compatible via wp_cache). Default: 60 minutes.', 'rankit-agent-ready'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row" colspan="2" style="padding:0">
                        <?php /* v0.9.148 : Caches secondaires (collapsible, optionnel)
                                ================================================================
                                4 champs supplémentaires pour piloter les autres durées de cache
                                qui sont actuellement hardcodées à 1h. Les filtres dév
                                (add_filter) gardent priorité, mais l'admin peut désormais
                                ajuster ces valeurs depuis l'UI sans toucher au code.

                                Pourquoi un collapsible : ces réglages sont des optimisations
                                avancées pour 5% des utilisateurs. On les rend visibles mais
                                fermés par défaut pour ne pas surcharger l'UI des débutants.
                        */ ?>
                        <details class="rankagre-collapsible"
                                 data-rankagre-collapsible-variant="neutral"
                                 data-rankagre-collapsible-id="secondary-caches"
                                 style="margin-top:16px">
                            <summary>
                                <span class="rankagre-collapsible-summary-icon"><?php echo wp_kses(\RankitAgentReady\icon('settings', ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                                <span class="rankagre-collapsible-summary-title"><?php esc_html_e('Secondary caches (advanced)', 'rankit-agent-ready'); ?></span>
                                <span class="rankagre-collapsible-summary-meta"><?php esc_html_e('4 optional settings', 'rankit-agent-ready'); ?></span>
                                <?php echo wp_kses(\RankitAgentReady\icon('chevron-down', ['class' => 'rankagre-collapsible-chevron', 'size' => 18]), \RankitAgentReady\kses_svg()); ?>
                            </summary>
                            <div class="rankagre-collapsible-body">
                                <p class="description" style="margin:0 0 16px"><?php esc_html_e('These durations control the secondary caches (Markdown feed, llms.txt, category/tag/author archives). The default is 60 minutes, which suits most sites (95% never need to change it). Increase them if your content rarely changes (longer cache = less server load); reduce them if your posts change often and you want changes to show up quickly.', 'rankit-agent-ready'); ?></p>
                                <table class="form-table" style="margin-top:0">
                                    <tr>
                                        <th scope="row" style="width:280px;font-weight:400">
                                            <label for="feed_cache_minutes"><?php esc_html_e('Markdown feed (/feed/markdown/)', 'rankit-agent-ready'); ?></label>
                                        </th>
                                        <td>
                                            <input type="number"
                                                   id="feed_cache_minutes"
                                                   name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[feed_cache_minutes]"
                                                   value="<?php echo esc_attr((int) ($settings['feed_cache_minutes'] ?? 60)); ?>"
                                                   min="1" max="10080" class="small-text">
                                            <span class="description"><?php esc_html_e('min', 'rankit-agent-ready'); ?></span>
                                            <p class="description"><?php esc_html_e('Transient cache for the generated Markdown feed. Dev filter: rankagre_feed_cache_duration', 'rankit-agent-ready'); ?></p>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="font-weight:400">
                                            <label for="feed_static_ttl_minutes"><?php esc_html_e('Static on-disk feed TTL', 'rankit-agent-ready'); ?></label>
                                        </th>
                                        <td>
                                            <input type="number"
                                                   id="feed_static_ttl_minutes"
                                                   name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[feed_static_ttl_minutes]"
                                                   value="<?php echo esc_attr((int) ($settings['feed_static_ttl_minutes'] ?? 60)); ?>"
                                                   min="1" max="10080" class="small-text">
                                            <span class="description"><?php esc_html_e('min', 'rankit-agent-ready'); ?></span>
                                            <p class="description"><?php esc_html_e('Past this duration, the feed.md file on disk is regenerated. Dev filter: rankagre_feed_static_ttl', 'rankit-agent-ready'); ?></p>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="font-weight:400">
                                            <label for="llms_txt_cache_minutes"><?php esc_html_e('llms.txt', 'rankit-agent-ready'); ?></label>
                                        </th>
                                        <td>
                                            <input type="number"
                                                   id="llms_txt_cache_minutes"
                                                   name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[llms_txt_cache_minutes]"
                                                   value="<?php echo esc_attr((int) ($settings['llms_txt_cache_minutes'] ?? 60)); ?>"
                                                   min="1" max="10080" class="small-text">
                                            <span class="description"><?php esc_html_e('min', 'rankit-agent-ready'); ?></span>
                                            <p class="description"><?php esc_html_e('Cache for the llms.txt table of contents. Its structure is stable: you can go up to 720 min (12 h) or more. Dev filter: rankagre_llms_txt_cache_duration', 'rankit-agent-ready'); ?></p>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="font-weight:400">
                                            <label for="md_archives_cache_minutes"><?php esc_html_e('Markdown archives (category / tag / author)', 'rankit-agent-ready'); ?></label>
                                        </th>
                                        <td>
                                            <input type="number"
                                                   id="md_archives_cache_minutes"
                                                   name="<?php echo esc_attr(RANKAGRE_OPTION_KEY); ?>[md_archives_cache_minutes]"
                                                   value="<?php echo esc_attr((int) ($settings['md_archives_cache_minutes'] ?? 60)); ?>"
                                                   min="1" max="10080" class="small-text">
                                            <span class="description"><?php esc_html_e('min', 'rankit-agent-ready'); ?></span>
                                            <p class="description"><?php esc_html_e('Cache for /category/slug.md, /tag/slug.md and /author/slug.md pages. Dev filter: rankagre_md_archives_cache_duration', 'rankit-agent-ready'); ?></p>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        </details>
                    </th>
                </tr>
            </table>

            <?php submit_button(__('Save AI Discovery', 'rankit-agent-ready')); ?>

            </form>

            <?php
            /* ============================================================
               v0.9.125 : Section « Partage de résumé via LLMs »
               --------------------------------------------------------------
               Section indépendante DANS le panel discovery (cohérent avec la
               thématique « comment les IA découvrent votre contenu ») mais
               avec son propre <form> car les settings sont gérés par une
               option dédiée (rankagre_summarize_settings) avec son propre
               register_setting + sanitize_callback côté class-summarize-with-ai.php

               Architecture : le form principal du panel discovery a été
               fermé juste au-dessus (après son submit_button). Ici on ouvre
               un nouveau form indépendant. Tout reste à l'intérieur du
               <div class="rankagre-tab-panel" data-rankagre-panel="discovery"> qui
               sera fermé après cette section.
               ============================================================ */
            $rankagre_summarize_settings   = \RankitAgentReady\get_summarize_settings();
            $rankagre_summarize_llms       = \RankitAgentReady\get_llms_config();
            $rankagre_summarize_public_pts = get_post_types(['public' => true], 'objects');
            ?>

            <div style="max-width:980px;margin-top:48px;padding-top:32px;border-top:3px solid #c3c4c7">
                <h2 class="title" style="margin-top:0;display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    <?php echo wp_kses(\RankitAgentReady\icon('sparkles', ['size' => 20]), \RankitAgentReady\kses_svg()); ?>
                    <?php esc_html_e('Summary sharing via LLMs', 'rankit-agent-ready'); ?>
                    <span style="font-size:11px;font-weight:600;background:#ede9fe;color:#5b21b6;padding:3px 9px;border-radius:12px;letter-spacing:0.3px;text-transform:uppercase">
                        <?php esc_html_e('New', 'rankit-agent-ready'); ?>
                    </span>
                </h2>
                <p class="description" style="max-width:760px">
                    <?php esc_html_e('Displays a box at the end of each post offering readers an instant summary from their favorite AI assistant (ChatGPT, Claude, Perplexity, Google AI Mode, Gemini, Le Chat). Each logo links to the LLM with a pre-filled prompt asking it to summarize the post.', 'rankit-agent-ready'); ?>
                </p>
                <p class="description" style="max-width:760px;margin-top:8px;font-size:13px">
                    <strong style="color:#1a7e3f"><?php esc_html_e('✓ Double benefit:', 'rankit-agent-ready'); ?></strong>
                    <?php esc_html_e('readers save time (instant summary), and the AI is invited to crawl the page (the user explicitly asks it to read it), which increases the chances of future citations in its answers.', 'rankit-agent-ready'); ?>
                </p>

                <form method="post" action="options.php" style="margin-top:24px">
                    <?php settings_fields('rankagre_summarize_group'); ?>

                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><?php esc_html_e('Enable the widget', 'rankit-agent-ready'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[enabled]" value="1" <?php checked(!empty($rankagre_summarize_settings['enabled'])); ?>>
                                    <?php esc_html_e('Display the “Summarize with AI” widget', 'rankit-agent-ready'); ?>
                                </label>
                                <p class="description"><?php esc_html_e('Global master switch. Disable to remove the widget everywhere without losing its configuration.', 'rankit-agent-ready'); ?></p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><?php esc_html_e('Placement', 'rankit-agent-ready'); ?></th>
                            <td>
                                <fieldset>
                                    <label style="display:block;margin-bottom:4px">
                                        <input type="radio" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[placement]" value="after_content" <?php checked(($rankagre_summarize_settings['placement'] ?? 'after_content'), 'after_content'); ?>>
                                        <?php esc_html_e('At the end of every post (automatic)', 'rankit-agent-ready'); ?>
                                    </label>
                                    <label style="display:block;margin-bottom:4px">
                                        <input type="radio" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[placement]" value="before_content" <?php checked(($rankagre_summarize_settings['placement'] ?? 'after_content'), 'before_content'); ?>>
                                        <?php esc_html_e('At the beginning of each post (automatic)', 'rankit-agent-ready'); ?>
                                    </label>
                                    <label style="display:block;margin-bottom:4px">
                                        <input type="radio" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[placement]" value="both" <?php checked(($rankagre_summarize_settings['placement'] ?? 'after_content'), 'both'); ?>>
                                        <?php esc_html_e('At the beginning and at the end of each post (automatic)', 'rankit-agent-ready'); ?>
                                    </label>
                                    <label style="display:block;margin-bottom:4px">
                                        <input type="radio" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[placement]" value="shortcode_only" <?php checked(($rankagre_summarize_settings['placement'] ?? 'after_content'), 'shortcode_only'); ?>>
                                        <?php esc_html_e('Shortcode only', 'rankit-agent-ready'); ?>
                                        <code style="font-size:12px">[rankagre_summarize_with_ai]</code>
                                    </label>
                                </fieldset>
                                <p class="description"><?php esc_html_e('The shortcode is always available. The "automatic" modes also insert the widget before or after the content, without changing anything in your posts.', 'rankit-agent-ready'); ?></p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><?php esc_html_e('Post types', 'rankit-agent-ready'); ?></th>
                            <td>
                                <fieldset>
                                    <?php
                                    $current_pts = is_array($rankagre_summarize_settings['post_types'] ?? null)
                                        ? $rankagre_summarize_settings['post_types']
                                        : ['post'];
                                    foreach ($rankagre_summarize_public_pts as $pt_slug => $pt_obj):
                                        if ($pt_slug === 'attachment') continue;
                                    ?>
                                        <label style="display:block;margin-bottom:4px">
                                            <input type="checkbox" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[post_types][]" value="<?php echo esc_attr($pt_slug); ?>" <?php checked(in_array($pt_slug, $current_pts, true)); ?>>
                                            <?php echo esc_html($pt_obj->labels->singular_name ?? $pt_slug); ?>
                                            <code style="font-size:11px;color:#646970"><?php echo esc_html($pt_slug); ?></code>
                                        </label>
                                    <?php endforeach; ?>
                                </fieldset>
                                <p class="description"><?php esc_html_e('Which content types display the widget. Posts by default.', 'rankit-agent-ready'); ?></p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><?php esc_html_e('Offered LLMs', 'rankit-agent-ready'); ?></th>
                            <td>
                                <fieldset>
                                    <?php
                                    $current_llms = is_array($rankagre_summarize_settings['enabled_llms'] ?? null)
                                        ? $rankagre_summarize_settings['enabled_llms']
                                        : [];
                                    foreach ($rankagre_summarize_llms as $llm_key => $llm):
                                    ?>
                                        <label style="display:inline-flex;align-items:center;gap:6px;margin:0 16px 8px 0;padding:6px 10px;background:#fff;border:1px solid #dcdcde;border-radius:6px">
                                            <input type="checkbox" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[enabled_llms][]" value="<?php echo esc_attr($llm_key); ?>" <?php checked(in_array($llm_key, $current_llms, true)); ?>>
                                            <span style="color:<?php echo esc_attr($llm['color']); ?>;display:inline-flex"><?php echo wp_kses($llm['svg'], \RankitAgentReady\kses_svg()); ?></span>
                                            <span><?php echo esc_html($llm['name']); ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </fieldset>
                                <p class="description"><?php esc_html_e('Check the LLMs to offer in the widget. At least one must be checked for the widget to display.', 'rankit-agent-ready'); ?></p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><label for="rankagre_summarize_language"><?php esc_html_e('Prompt language', 'rankit-agent-ready'); ?></label></th>
                            <td>
                                <select id="rankagre_summarize_language" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[language]">
                                    <option value="auto" <?php selected($rankagre_summarize_settings['language'] ?? 'auto', 'auto'); ?>><?php esc_html_e('Auto-detect from site language', 'rankit-agent-ready'); ?></option>
                                    <option value="fr" <?php selected($rankagre_summarize_settings['language'] ?? 'auto', 'fr'); ?>><?php esc_html_e('Force French', 'rankit-agent-ready'); ?></option>
                                    <option value="en" <?php selected($rankagre_summarize_settings['language'] ?? 'auto', 'en'); ?>><?php esc_html_e('Force English', 'rankit-agent-ready'); ?></option>
                                </select>
                                <p class="description"><?php esc_html_e('“Auto”: the prompt is generated in French if the WordPress locale starts with “fr”, otherwise in English.', 'rankit-agent-ready'); ?></p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><label for="rankagre_summarize_prompt_fr"><?php esc_html_e('Custom prompt (French)', 'rankit-agent-ready'); ?></label></th>
                            <td>
                                <textarea id="rankagre_summarize_prompt_fr" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[custom_prompt_fr]" rows="15" cols="80" class="large-text code" placeholder="<?php echo esc_attr(\RankitAgentReady\get_default_prompt_template('fr')); ?>"><?php echo esc_textarea((string) ($rankagre_summarize_settings['custom_prompt_fr'] ?? '')); ?></textarea>
                                <p class="description">
                                    <?php esc_html_e('Leave empty to use the default prompt (shown as a placeholder). Supported placeholders:', 'rankit-agent-ready'); ?>
                                    <code>{TITLE}</code>, <code>{URL}</code>, <code>{EXCERPT}</code>, <code>{SITE_NAME}</code>
                                </p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><label for="rankagre_summarize_prompt_en"><?php esc_html_e('Custom prompt (English)', 'rankit-agent-ready'); ?></label></th>
                            <td>
                                <textarea id="rankagre_summarize_prompt_en" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[custom_prompt_en]" rows="15" cols="80" class="large-text code" placeholder="<?php echo esc_attr(\RankitAgentReady\get_default_prompt_template('en')); ?>"><?php echo esc_textarea((string) ($rankagre_summarize_settings['custom_prompt_en'] ?? '')); ?></textarea>
                                <p class="description">
                                    <?php esc_html_e('Leave empty to use the default prompt. Same placeholders supported.', 'rankit-agent-ready'); ?>
                                </p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><label for="rankagre_summarize_label_fr"><?php esc_html_e('Introductory sentence (French)', 'rankit-agent-ready'); ?></label></th>
                            <td>
                                <input type="text"
                                       id="rankagre_summarize_label_fr"
                                       name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[custom_label_fr]"
                                       value="<?php echo esc_attr((string) ($rankagre_summarize_settings['custom_label_fr'] ?? '')); ?>"
                                       maxlength="200"
                                       class="regular-text"
                                       placeholder="<?php esc_attr_e('Summarize this post with:', 'rankit-agent-ready'); ?>">
                                <p class="description">
                                    <?php esc_html_e('Leave empty to use the default text (“Summarize this post with:”). You can override it post by post in the meta box.', 'rankit-agent-ready'); ?>
                                </p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><label for="rankagre_summarize_label_en"><?php esc_html_e('Introductory sentence (English)', 'rankit-agent-ready'); ?></label></th>
                            <td>
                                <input type="text"
                                       id="rankagre_summarize_label_en"
                                       name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[custom_label_en]"
                                       value="<?php echo esc_attr((string) ($rankagre_summarize_settings['custom_label_en'] ?? '')); ?>"
                                       maxlength="200"
                                       class="regular-text"
                                       placeholder="<?php esc_attr_e('Summarize with AI:', 'rankit-agent-ready'); ?>">
                                <p class="description">
                                    <?php esc_html_e('Same logic for English. Leave empty to use the default text.', 'rankit-agent-ready'); ?>
                                </p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><?php esc_html_e('Google preferred sources', 'rankit-agent-ready'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox"
                                           name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[enable_google_source]"
                                           value="1"
                                           <?php checked(!empty($rankagre_summarize_settings['enable_google_source'])); ?>>
                                    <?php esc_html_e('Display an “Add this site to your Google preferred sources” button', 'rankit-agent-ready'); ?>
                                </label>
                                <p class="description">
                                    <?php esc_html_e('Adds a button next to the LLMs in the widget that opens the Google "Preferred sources" page pre-filled with your domain. Lets your readers add your site as a preferred source for their Google AI Mode and Discover searches. Can be disabled post by post in the meta box.', 'rankit-agent-ready'); ?>
                                </p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><?php esc_html_e('Appearance', 'rankit-agent-ready'); ?></th>
                            <td>
                                <p class="description" style="margin:0 0 12px"><?php esc_html_e('Optional: match the block to your branding without writing CSS. An empty field lets your theme decide.', 'rankit-agent-ready'); ?></p>
                                <p style="margin:0 0 10px">
                                    <label for="rankagre_summarize_style_accent" style="display:inline-block;min-width:170px"><?php esc_html_e('Main color', 'rankit-agent-ready'); ?></label>
                                    <input type="text" class="rankagre-color-field" id="rankagre_summarize_style_accent" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[style_accent]" value="<?php echo esc_attr((string) ($rankagre_summarize_settings['style_accent'] ?? '')); ?>" placeholder="#" maxlength="7" style="width:110px">
                                    <span class="description"><?php esc_html_e('Block border and Google button.', 'rankit-agent-ready'); ?></span>
                                </p>
                                <p style="margin:0 0 10px">
                                    <label for="rankagre_summarize_style_text" style="display:inline-block;min-width:170px"><?php esc_html_e('Text color', 'rankit-agent-ready'); ?></label>
                                    <input type="text" class="rankagre-color-field" id="rankagre_summarize_style_text" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[style_text]" value="<?php echo esc_attr((string) ($rankagre_summarize_settings['style_text'] ?? '')); ?>" placeholder="#" maxlength="7" style="width:110px">
                                    <span class="description"><?php esc_html_e('Introduction sentence.', 'rankit-agent-ready'); ?></span>
                                </p>
                                <p style="margin:0 0 10px">
                                    <label for="rankagre_summarize_style_bg" style="display:inline-block;min-width:170px"><?php esc_html_e('Background color', 'rankit-agent-ready'); ?></label>
                                    <input type="text" class="rankagre-color-field" id="rankagre_summarize_style_bg" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[style_bg]" value="<?php echo esc_attr((string) ($rankagre_summarize_settings['style_bg'] ?? '')); ?>" placeholder="#" maxlength="7" style="width:110px">
                                    <span class="description"><?php esc_html_e('Block background.', 'rankit-agent-ready'); ?></span>
                                </p>
                                <p style="margin:0 0 10px">
                                    <label for="rankagre_summarize_style_radius" style="display:inline-block;min-width:170px"><?php esc_html_e('Corner radius', 'rankit-agent-ready'); ?></label>
                                    <input type="number" id="rankagre_summarize_style_radius" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[style_radius]" value="<?php echo esc_attr((string) ($rankagre_summarize_settings['style_radius'] ?? '')); ?>" min="0" max="30" step="1" placeholder="8" style="width:80px"> px
                                </p>
                                <p style="margin:0">
                                    <label for="rankagre_summarize_style_align" style="display:inline-block;min-width:170px"><?php esc_html_e('Alignment', 'rankit-agent-ready'); ?></label>
                                    <select id="rankagre_summarize_style_align" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[style_align]">
                                        <option value="left" <?php selected($rankagre_summarize_settings['style_align'] ?? 'left', 'left'); ?>><?php esc_html_e('Left', 'rankit-agent-ready'); ?></option>
                                        <option value="center" <?php selected($rankagre_summarize_settings['style_align'] ?? 'left', 'center'); ?>><?php esc_html_e('Centered', 'rankit-agent-ready'); ?></option>
                                        <option value="right" <?php selected($rankagre_summarize_settings['style_align'] ?? 'left', 'right'); ?>><?php esc_html_e('Right', 'rankit-agent-ready'); ?></option>
                                    </select>
                                </p>
                            </td>
                        </tr>

                        <?php /* rc35 : la case « Lien vers wp-agent-ready.com » est déplacée dans
                                 Réglages → Crédits du plugin (option show_branding conservée, champ miroir
                                 rankagre_settings[branding_link] synchronisé dans sanitize_settings()). Le
                                 champ caché ci-dessous préserve la valeur courante quand ce formulaire
                                 (groupe rankagre_summarize_group) est enregistré. */ ?>
                        <input type="hidden" name="<?php echo esc_attr(\RankitAgentReady\RANKAGRE_SUMMARIZE_OPTION_KEY); ?>[show_branding]" value="<?php echo !empty($rankagre_summarize_settings['show_branding']) ? '1' : '0'; ?>">
                    </table>

                    <?php submit_button(__('Save Summarize with AI widget', 'rankit-agent-ready')); ?>
                </form>
            </div>

            </div><!-- /panel discovery -->

        <!-- =========================================================== -->
        <!-- ONGLET 5 : TESTS & OUTILS (hors form)                        -->
        <!-- =========================================================== -->
        <div class="rankagre-tab-panel" data-rankagre-panel="tools" style="display:none;padding-top:20px">

        <!-- Section : Tests de configuration -->
        <h2 style="margin-top:0"><?php esc_html_e('Check that everything works', 'rankit-agent-ready'); ?></h2>

        <div class="rankagre-callout" style="max-width:760px">
            <div class="rankagre-callout-icon">
                <?php echo wp_kses(\RankitAgentReady\icon('check-circle', ['size' => 22]), \RankitAgentReady\kses_svg()); ?>
            </div>
            <div class="rankagre-callout-body">
                <span class="rankagre-callout-title"><?php esc_html_e('Before running the tests', 'rankit-agent-ready'); ?></span>
                <p>
                    <strong><?php esc_html_e('Cache checklist.', 'rankit-agent-ready'); ?></strong>
                    <?php esc_html_e('If you have an active caching plugin, the tests may return old HTML responses cached before the plugin was activated. Follow these steps in order:', 'rankit-agent-ready'); ?>
                </p>
                <ol style="margin:8px 0 0 20px;padding:0;font-size:13px;line-height:1.7">
                    <li><?php esc_html_e('Cache & Static tab → click "Update .htaccess rules" (Apache or LiteSpeed server)', 'rankit-agent-ready'); ?></li>
                    <li><?php esc_html_e('Cache & Static tab → click "Regenerate .md files (batches of 10)"', 'rankit-agent-ready'); ?></li>
                    <li><?php esc_html_e('If a cache plugin is detected, the test results page offers "Automatically configure cache plugin(s)": click it', 'rankit-agent-ready'); ?></li>
                    <li><strong><?php esc_html_e('Manually purge your caching plugin\'s cache', 'rankit-agent-ready'); ?></strong> <?php esc_html_e('from its admin screen (WP Fastest Cache / WP Rocket / LiteSpeed Cache → “Delete cache” button)', 'rankit-agent-ready'); ?></li>
                    <li><?php esc_html_e('Run the tests below', 'rankit-agent-ready'); ?></li>
                </ol>
            </div>
        </div>

        <div class="rankagre-callout rankagre-callout--accent" style="max-width:760px">
            <div class="rankagre-callout-icon">
                <?php echo wp_kses(\RankitAgentReady\icon('alert-triangle', ['size' => 22]), \RankitAgentReady\kses_svg()); ?>
            </div>
            <div class="rankagre-callout-body">
                <span class="rankagre-callout-title"><?php esc_html_e('Important', 'rankit-agent-ready'); ?></span>
                <p>
                    <strong><?php esc_html_e('Internal tests may report false failures.', 'rankit-agent-ready'); ?></strong>
                    <?php esc_html_e('The tests below use', 'rankit-agent-ready'); ?> <code>wp_remote_get()</code> <?php esc_html_e('which makes an HTTP request from your server to itself (loopback). On many hosts (o2switch PowerBoost, OVH, LiteSpeed hosts with server-level caching), this loopback does not go through the same stack as an external request: it may hit a local cache, bypass the caching plugin, or use a rewritten User-Agent. Result: tests that fail here even though everything works perfectly for real AI crawlers.', 'rankit-agent-ready'); ?>
                </p>
                <p>
                    <strong><?php esc_html_e('To validate under real-world conditions', 'rankit-agent-ready'); ?></strong>
                    <?php esc_html_e('(what really matters), use the PowerShell script or the official scan below, from your own computer.', 'rankit-agent-ready'); ?>
                </p>
            </div>
        </div>

        <p style="margin:14px 0 8px;font-weight:600"><?php esc_html_e('Internal tests (loopback, for reference only)', 'rankit-agent-ready'); ?></p>
        <p>
            <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_test'), 'rankagre_test')); ?>" class="button"><?php esc_html_e('Run the 5 internal tests', 'rankit-agent-ready'); ?></a>
            <a href="<?php echo esc_url(get_audit_url()); ?>" target="_blank" rel="noopener" class="button button-primary"><?php esc_html_e('Run the official scan (recommended)', 'rankit-agent-ready'); ?></a>
        </p>

        <div class="rankagre-tests-grid-wrap">
            <div class="rankagre-tests-url-row">
                <label for="rankagre-test-article-url" class="rankagre-tests-url-label">
                    <?php esc_html_e('URL to test', 'rankit-agent-ready'); ?>
                </label>
                <input
                    type="url"
                    id="rankagre-test-article-url"
                    class="rankagre-tests-url-input"
                    value="<?php echo esc_attr(home_url('/')); ?>"
                    placeholder="https://example.com/your-post"
                    aria-describedby="rankagre-test-url-help"
                >
                <span id="rankagre-test-url-help" class="rankagre-tests-url-help">
                    <?php esc_html_e('Change this URL to test a specific post. The commands below will update automatically.', 'rankit-agent-ready'); ?>
                </span>
            </div>

            <div class="rankagre-tests-grid">

                <div class="rankagre-test-card" data-test-num="1">
                    <div class="rankagre-test-card-head">
                        <span class="rankagre-test-num">1</span>
                        <div class="rankagre-test-title-block">
                            <p class="rankagre-test-title"><?php esc_html_e('Human visitor', 'rankit-agent-ready'); ?></p>
                            <p class="rankagre-test-purpose"><?php esc_html_e('Should return HTML', 'rankit-agent-ready'); ?></p>
                        </div>
                    </div>
                    <div class="rankagre-test-cmd-wrap">
                        <pre class="rankagre-test-cmd" data-test-cmd="1" data-template='curl.exe -I -A "Mozilla/5.0" {URL}'></pre>
                        <button type="button" class="rankagre-test-copy" data-test-num="1" aria-label="<?php esc_attr_e('Copy test 1 command', 'rankit-agent-ready'); ?>">
                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:12px;height:12px;flex-shrink:0"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg>
                            <span class="rankagre-test-copy-label"><?php esc_html_e('Copy', 'rankit-agent-ready'); ?></span>
                        </button>
                    </div>
                </div>

                <div class="rankagre-test-card" data-test-num="2">
                    <div class="rankagre-test-card-head">
                        <span class="rankagre-test-num">2</span>
                        <div class="rankagre-test-title-block">
                            <p class="rankagre-test-title">ClaudeBot</p>
                            <p class="rankagre-test-purpose"><?php esc_html_e('Should return Markdown', 'rankit-agent-ready'); ?></p>
                        </div>
                    </div>
                    <div class="rankagre-test-cmd-wrap">
                        <pre class="rankagre-test-cmd" data-test-cmd="2" data-template='curl.exe -I -A "ClaudeBot/1.0" {URL}'></pre>
                        <button type="button" class="rankagre-test-copy" data-test-num="2" aria-label="<?php esc_attr_e('Copy test 2 command', 'rankit-agent-ready'); ?>">
                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:12px;height:12px;flex-shrink:0"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg>
                            <span class="rankagre-test-copy-label"><?php esc_html_e('Copy', 'rankit-agent-ready'); ?></span>
                        </button>
                    </div>
                </div>

                <div class="rankagre-test-card" data-test-num="3">
                    <div class="rankagre-test-card-head">
                        <span class="rankagre-test-num">3</span>
                        <div class="rankagre-test-title-block">
                            <p class="rankagre-test-title"><?php esc_html_e('Accept text/markdown', 'rankit-agent-ready'); ?></p>
                            <p class="rankagre-test-purpose"><?php esc_html_e('Should return Markdown', 'rankit-agent-ready'); ?></p>
                        </div>
                    </div>
                    <div class="rankagre-test-cmd-wrap">
                        <pre class="rankagre-test-cmd" data-test-cmd="3" data-template='curl.exe -I -H "Accept: text/markdown" {URL}'></pre>
                        <button type="button" class="rankagre-test-copy" data-test-num="3" aria-label="<?php esc_attr_e('Copy test 3 command', 'rankit-agent-ready'); ?>">
                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:12px;height:12px;flex-shrink:0"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg>
                            <span class="rankagre-test-copy-label"><?php esc_html_e('Copy', 'rankit-agent-ready'); ?></span>
                        </button>
                    </div>
                </div>

                <div class="rankagre-test-card" data-test-num="4">
                    <div class="rankagre-test-card-head">
                        <span class="rankagre-test-num">4</span>
                        <div class="rankagre-test-title-block">
                            <p class="rankagre-test-title"><?php esc_html_e('Direct .md URL', 'rankit-agent-ready'); ?></p>
                            <p class="rankagre-test-purpose"><?php esc_html_e('Should return Markdown', 'rankit-agent-ready'); ?></p>
                        </div>
                    </div>
                    <div class="rankagre-test-cmd-wrap">
                        <pre class="rankagre-test-cmd" data-test-cmd="4" data-template='curl.exe -I {URL_MD}'></pre>
                        <button type="button" class="rankagre-test-copy" data-test-num="4" aria-label="<?php esc_attr_e('Copy test 4 command', 'rankit-agent-ready'); ?>">
                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:12px;height:12px;flex-shrink:0"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg>
                            <span class="rankagre-test-copy-label"><?php esc_html_e('Copy', 'rankit-agent-ready'); ?></span>
                        </button>
                    </div>
                </div>

                <div class="rankagre-test-card" data-test-num="5">
                    <div class="rankagre-test-card-head">
                        <span class="rankagre-test-num">5</span>
                        <div class="rankagre-test-title-block">
                            <p class="rankagre-test-title"><?php esc_html_e('Markdown feed', 'rankit-agent-ready'); ?></p>
                            <p class="rankagre-test-purpose"><?php esc_html_e('Should return Markdown', 'rankit-agent-ready'); ?></p>
                        </div>
                    </div>
                    <div class="rankagre-test-cmd-wrap">
                        <pre class="rankagre-test-cmd" data-test-cmd="5" data-template='curl.exe -I {BASE}feed/markdown/'></pre>
                        <button type="button" class="rankagre-test-copy" data-test-num="5" aria-label="<?php esc_attr_e('Copy test 5 command', 'rankit-agent-ready'); ?>">
                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:12px;height:12px;flex-shrink:0"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg>
                            <span class="rankagre-test-copy-label"><?php esc_html_e('Copy', 'rankit-agent-ready'); ?></span>
                        </button>
                    </div>
                </div>

                <div class="rankagre-test-card" data-test-num="6">
                    <div class="rankagre-test-card-head">
                        <span class="rankagre-test-num">6</span>
                        <div class="rankagre-test-title-block">
                            <p class="rankagre-test-title">llms.txt</p>
                            <p class="rankagre-test-purpose"><?php esc_html_e('Should return 200 OK', 'rankit-agent-ready'); ?></p>
                        </div>
                    </div>
                    <div class="rankagre-test-cmd-wrap">
                        <pre class="rankagre-test-cmd" data-test-cmd="6" data-template='curl.exe -I {BASE}llms.txt'></pre>
                        <button type="button" class="rankagre-test-copy" data-test-num="6" aria-label="<?php esc_attr_e('Copy test 6 command', 'rankit-agent-ready'); ?>">
                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:12px;height:12px;flex-shrink:0"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg>
                            <span class="rankagre-test-copy-label"><?php esc_html_e('Copy', 'rankit-agent-ready'); ?></span>
                        </button>
                    </div>
                </div>

                <div class="rankagre-test-card" data-test-num="7">
                    <div class="rankagre-test-card-head">
                        <span class="rankagre-test-num">7</span>
                        <div class="rankagre-test-title-block">
                            <p class="rankagre-test-title">Web Bot Auth</p>
                            <p class="rankagre-test-purpose"><?php esc_html_e('404 acceptable (optional feature)', 'rankit-agent-ready'); ?></p>
                        </div>
                    </div>
                    <div class="rankagre-test-cmd-wrap">
                        <pre class="rankagre-test-cmd" data-test-cmd="7" data-template='curl.exe -I {BASE}.well-known/http-message-signatures-directory'></pre>
                        <button type="button" class="rankagre-test-copy" data-test-num="7" aria-label="<?php esc_attr_e('Copy test 7 command', 'rankit-agent-ready'); ?>">
                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:12px;height:12px;flex-shrink:0"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg>
                            <span class="rankagre-test-copy-label"><?php esc_html_e('Copy', 'rankit-agent-ready'); ?></span>
                        </button>
                    </div>
                </div>

            </div>

            <p class="rankagre-tests-tip">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;flex-shrink:0;vertical-align:-2px"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>
                <?php esc_html_e('The commands use', 'rankit-agent-ready'); ?>
                <code>curl.exe</code>
                <?php esc_html_e('(the real Windows cURL). On Linux/macOS/WSL, replace', 'rankit-agent-ready'); ?>
                <code>curl.exe</code> <?php esc_html_e('by', 'rankit-agent-ready'); ?> <code>curl</code>.
            </p>
        </div>

        <?php rankagre_js_open(); ?>
        (function() {
            var urlInput = document.getElementById('rankagre-test-article-url');
            if (!urlInput) return;
            var cmdEls = document.querySelectorAll('.rankagre-test-cmd');

            function buildCmd(template, url) {
                if (!url) url = '';
                url = url.trim();
                // BASE = la racine (jusqu'au premier / après le host)
                var base = url;
                try {
                    var u = new URL(url);
                    base = u.protocol + '//' + u.host + '/';
                } catch (e) {
                    if (base.indexOf('/') > 0) {
                        var idx = base.indexOf('/', base.indexOf('://') + 3);
                        if (idx > 0) base = base.substring(0, idx + 1);
                    }
                    if (base.charAt(base.length - 1) !== '/') base += '/';
                }
                // URL_MD = url avec .md ajouté (si pas déjà .md)
                var urlMd = url;
                if (urlMd.charAt(urlMd.length - 1) === '/') {
                    urlMd = urlMd + 'index.md';
                } else if (urlMd.indexOf('.md') === -1) {
                    urlMd = urlMd + '.md';
                }
                return template
                    .replace(/\{URL_MD\}/g, urlMd)
                    .replace(/\{URL\}/g, url)
                    .replace(/\{BASE\}/g, base);
            }

            function refresh() {
                var url = urlInput.value;
                cmdEls.forEach(function(el) {
                    var tpl = el.getAttribute('data-template');
                    el.textContent = buildCmd(tpl, url);
                });
            }

            urlInput.addEventListener('input', refresh);
            refresh();

            // Copy buttons
            document.querySelectorAll('.rankagre-test-copy').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    var num = btn.getAttribute('data-test-num');
                    var cmdEl = document.querySelector('.rankagre-test-cmd[data-test-cmd="' + num + '"]');
                    if (!cmdEl) return;
                    var text = cmdEl.textContent;
                    var labelEl = btn.querySelector('.rankagre-test-copy-label');
                    var origLabel = labelEl ? labelEl.textContent : '';
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(text).then(function() {
                            if (labelEl) labelEl.textContent = '<?php echo esc_js(__('Copied!', 'rankit-agent-ready')); ?>';
                            btn.classList.add('is-copied');
                            setTimeout(function() {
                                if (labelEl) labelEl.textContent = origLabel;
                                btn.classList.remove('is-copied');
                            }, 1500);
                        });
                    } else {
                        // Fallback : sélectionner le texte
                        var range = document.createRange();
                        range.selectNode(cmdEl);
                        window.getSelection().removeAllRanges();
                        window.getSelection().addRange(range);
                        try { document.execCommand('copy'); } catch (e) {}
                        window.getSelection().removeAllRanges();
                        if (labelEl) labelEl.textContent = '<?php echo esc_js(__('Copied!', 'rankit-agent-ready')); ?>';
                        btn.classList.add('is-copied');
                        setTimeout(function() {
                            if (labelEl) labelEl.textContent = origLabel;
                            btn.classList.remove('is-copied');
                        }, 1500);
                    }
                });
            });
        })();
        <?php rankagre_js_close(); ?>
        <hr style="margin:32px 0;border:none;border-top:1px solid #dcdcde">

        <!-- ================================================================ -->
        <!-- Export / Import des réglages                                    -->
        <!-- ================================================================ -->
        <h2 class="title"><?php esc_html_e('Settings export / import', 'rankit-agent-ready'); ?></h2>
        <p class="description" style="margin-bottom:16px">
            <?php esc_html_e('Back up your configuration or replicate it on another WordPress site. The exported file is in JSON format and contains all plugin options (excluding generated .md files and the .htaccess block, which are specific to each site).', 'rankit-agent-ready'); ?>
        </p>

        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Export settings', 'rankit-agent-ready'); ?></th>
                <td>
                    <p style="margin:0 0 8px;font-size:13px;color:#1d2327">
                        <?php esc_html_e('Download a JSON file containing the plugin\'s current configuration (custom AI User-Agents, cache options, discovery options, etc.).', 'rankit-agent-ready'); ?>
                    </p>
                    <p style="margin:0">
                        <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_export_settings'), 'rankagre_export_settings')); ?>" class="button button-primary">
                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;flex-shrink:0;vertical-align:-2px;margin-right:4px"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                            <?php esc_html_e('Download settings (.json)', 'rankit-agent-ready'); ?>
                        </a>
                    </p>
                    <p style="margin:8px 0 0;font-size:12px;color:#646970">
                        <?php esc_html_e('The file includes the plugin version number and export date for easier tracking.', 'rankit-agent-ready'); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Import settings', 'rankit-agent-ready'); ?></th>
                <td>
                    <p style="margin:0 0 8px;font-size:13px;color:#1d2327">
                        <?php esc_html_e('Upload a JSON file exported from another site (or from this site at an earlier state).', 'rankit-agent-ready'); ?>
                    </p>
                    <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin.php?page=rankit-agent-ready')); ?>" style="margin:0">
                        <?php wp_nonce_field('rankagre_import_settings', 'rankagre_import_nonce'); ?>
                        <input type="hidden" name="action" value="rankagre_import_settings">
                        <p style="margin:0">
                            <input type="file" name="rankagre_import_file" accept=".json,application/json" required style="margin-right:8px;font-size:13px">
                            <button type="submit" class="button button-primary" data-rankagre-confirm="<?php echo esc_attr(__('Replace the current configuration with the one from the imported file?', 'rankit-agent-ready')); ?>">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;flex-shrink:0;vertical-align:-2px;margin-right:4px"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                                <?php esc_html_e('Import file', 'rankit-agent-ready'); ?>
                            </button>
                        </p>
                    </form>
                    <p style="margin:8px 0 0;font-size:12px;color:#646970">
                        <?php esc_html_e('Accepted format: .json (max 1 MB). The import replaces the current configuration. The .htaccess block will be regenerated automatically if the configuration requires it.', 'rankit-agent-ready'); ?>
                    </p>
                </td>
            </tr>
        </table>

        <hr style="margin:32px 0;border:none;border-top:1px solid #dcdcde">

        <!-- ================================================================ -->
        <!-- v0.9.106 : Relancer le wizard d'installation                     -->
        <!-- ================================================================ -->
        <h2 class="title"><?php esc_html_e('Configuration wizard', 'rankit-agent-ready'); ?></h2>
        <p class="description" style="margin-bottom:16px">
            <?php esc_html_e('The setup wizard walks you through the plugin\'s essential settings (AI filtering, Content-Signal, .md generation). You can run it again at any time to start over from a clean configuration or rediscover the available options.', 'rankit-agent-ready'); ?>
        </p>

        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Run the wizard again', 'rankit-agent-ready'); ?></th>
                <td>
                    <p style="margin:0 0 8px;font-size:13px;color:#1d2327">
                        <?php esc_html_e('Resets the "wizard completed" flag and redirects you to the first step of the wizard. Does not touch current settings — the wizard itself may change them based on your choices.', 'rankit-agent-ready'); ?>
                    </p>
                    <p style="margin:0">
                        <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_relaunch_wizard'), 'rankagre_relaunch_wizard')); ?>" class="button">
                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;flex-shrink:0;vertical-align:-2px;margin-right:4px"><path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M3 21v-5h5"/></svg>
                            <?php esc_html_e('Run the setup wizard again', 'rankit-agent-ready'); ?>
                        </a>
                    </p>
                    <p style="margin:8px 0 0;font-size:12px;color:#646970">
                        <em><?php esc_html_e('Note: this button does not reset your current settings. It simply takes you through the wizard steps again, which may overwrite some options depending on your choices in the wizard.', 'rankit-agent-ready'); ?></em>
                    </p>
                </td>
            </tr>
        </table>

        </div><!-- /panel tools -->

        <!-- =========================================================== -->
        <!-- ONGLET 6 : MCP & AGENTS (v0.8.2 — documentation utilisateur) -->
        <!-- =========================================================== -->
        <div class="rankagre-tab-panel" data-rankagre-panel="mcp" style="display:none;padding-top:20px">
            <?php render_mcp_panel(); ?>
        </div><!-- /panel mcp -->

        <!-- =========================================================== -->
        <!-- CSS et JS pour le système d'onglets                          -->
        <!-- =========================================================== -->

        <?php rankagre_js_open(); ?>
        (function() {
            var tabs = document.querySelectorAll('.rankagre-tab[data-rankagre-tab]');
            var panels = document.querySelectorAll('.rankagre-tab-panel[data-rankagre-panel]');

            function activateTab(name, pushHistory) {
                tabs.forEach(function(t) {
                    if (t.dataset.rankagreTab === name) {
                        t.classList.add('is-active');
                    } else {
                        t.classList.remove('is-active');
                    }
                });
                panels.forEach(function(p) {
                    p.style.display = (p.dataset.rankagrePanel === name) ? '' : 'none';
                });
                if (pushHistory && history.replaceState) {
                    history.replaceState(null, '', '#' + name);
                }
            }

            tabs.forEach(function(tab) {
                tab.addEventListener('click', function(e) {
                    e.preventDefault();
                    activateTab(tab.dataset.rankagreTab, true);
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                });
            });

            // Liens de la checklist du dashboard qui pointent vers un onglet
            document.querySelectorAll('.rankagre-tab-link[data-target-tab]').forEach(function(link) {
                link.addEventListener('click', function(e) {
                    e.preventDefault();
                    var target = link.dataset.targetTab;
                    if (target && document.querySelector('[data-rankagre-tab="' + target + '"]')) {
                        activateTab(target, true);
                        window.scrollTo({ top: 0, behavior: 'smooth' });
                    }
                });
            });

            // Active l'onglet correspondant au hash de l'URL au chargement.
            // v0.9.98 : support des ancres pointant vers un id à l'intérieur d'un onglet
            // (exemple : #rankagre-bot-filter-section dans l'onglet config). Le JS détecte
            // l'élément cible, remonte au panel parent, active l'onglet correspondant
            // et scrolle vers la section après une courte temporisation pour laisser
            // l'onglet s'afficher.
            function activateTabFromHash(hash) {
                if (!hash) return;
                // Cas 1 : hash matche directement un onglet (#config, #dashboard...)
                if (document.querySelector('[data-rankagre-tab="' + hash + '"]')) {
                    activateTab(hash, false);
                    return;
                }
                // Cas 2 : hash matche un id à l'intérieur d'un onglet
                var target;
                try {
                    target = document.getElementById(hash);
                } catch (e) { target = null; }
                if (!target) return;
                var panel = target.closest('[data-rankagre-panel]');
                if (!panel) return;
                var panelName = panel.getAttribute('data-rankagre-panel');
                if (panelName && document.querySelector('[data-rankagre-tab="' + panelName + '"]')) {
                    activateTab(panelName, false);
                    // Scroll vers la section après que l'onglet soit affiché
                    setTimeout(function() {
                        target.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    }, 100);
                }
            }

            var hash = window.location.hash.replace('#', '');
            activateTabFromHash(hash);

            // Réagit aux changements de hash après le chargement initial.
            // Couvre les liens internes <a href="#xxx"> et <a href="...page=rankit-agent-ready#xxx">
            // qui n'auraient pas la classe rankagre-tab-link mais pointent vers un onglet existant.
            window.addEventListener('hashchange', function() {
                var newHash = window.location.hash.replace('#', '');
                activateTabFromHash(newHash);
            });

            // Marque l'audit comme lancé quand l'utilisateur clique sur un lien isitagentready.com
            // Durcissement M8 (v0.6.2) : matching strict sur le hostname plutôt que sur la
            // substring du href. Sans ce check, n'importe quel <a href="https://evil.com/?ref=isitagentready.com">
            // déclencherait l'AJAX au clic (impact mineur : marquer l'audit comme lancé,
            // mais c'est sale).
            var auditNonce = '<?php echo esc_js(wp_create_nonce('rankagre_mark_audit_launched')); ?>';
            var ajaxUrl = '<?php echo esc_js(admin_url('admin-ajax.php')); ?>';
            document.querySelectorAll('a[href]').forEach(function(link) {
                try {
                    var u = new URL(link.href, window.location.href);
                    if (u.hostname !== 'www.isitagentready.com' && u.hostname !== 'isitagentready.com') return;
                } catch (e) {
                    return;
                }
                link.addEventListener('click', function() {
                    // Fire-and-forget : pas besoin d'attendre la réponse
                    var fd = new FormData();
                    fd.append('action', 'rankagre_mark_audit_launched');
                    fd.append('_ajax_nonce', auditNonce);
                    fetch(ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
                });
            });

            // Boutons "Copier" sur les blocs de code
            document.querySelectorAll('.rankagre-copy-btn').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    var target = btn.closest('.rankagre-codeblock');
                    if (!target) return;
                    var pre = target.querySelector('pre');
                    if (!pre) return;
                    var text = pre.textContent || pre.innerText || '';
                    var origLabel = btn.dataset.origLabel || btn.textContent.trim();
                    btn.dataset.origLabel = origLabel;

                    var finishCopy = function(success) {
                        if (success) {
                            btn.classList.add('is-copied');
                            btn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg> ' + <?php echo wp_json_encode(__('Copied', 'rankit-agent-ready')); ?>;
                        } else {
                            btn.innerHTML = '⚠ ' + <?php echo wp_json_encode(__('Failed', 'rankit-agent-ready')); ?>;
                        }
                        setTimeout(function() {
                            btn.classList.remove('is-copied');
                            btn.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg> ' + origLabel;
                        }, 1800);
                    };

                    if (navigator.clipboard && window.isSecureContext) {
                        navigator.clipboard.writeText(text).then(function() { finishCopy(true); }, function() { finishCopy(false); });
                    } else {
                        // Fallback : selection + execCommand pour HTTP non-sécurisé
                        var textarea = document.createElement('textarea');
                        textarea.value = text;
                        textarea.style.position = 'fixed'; textarea.style.opacity = 0;
                        document.body.appendChild(textarea);
                        textarea.select();
                        try {
                            var ok = document.execCommand('copy');
                            finishCopy(ok);
                        } catch(e) { finishCopy(false); }
                        document.body.removeChild(textarea);
                    }
                });
            });

            /* ===== Help popover (hover + clic) =====
               Comportement v0.6.5 :
                - Hover sur l'icône → ouverture compacte (titre + intro court, état is-open)
                - Souris quitte → fermeture (sauf si verrouillé)
                - Clic sur l'icône → bascule l'état verrouillé (is-locked) avec contenu détaillé.
                  Si un autre popover est déjà verrouillé, il est fermé d'abord (1 à la fois).
                - Clic sur la croix × du popover → ferme ce popover
                - Clic en dehors d'un popover verrouillé → ferme
                - Touche Échap → ferme tout popover verrouillé
               Le verrouillage permet de garder le popover ouvert pour lire/copier
               son contenu sans que la souris doive rester sur l'icône. */

            // Helper : ferme tous les popovers verrouillés (sauf optionnellement un à exclure)
            function closeAllLockedPopovers(except) {
                document.querySelectorAll('.rankagre-help.is-locked').forEach(function(help) {
                    if (except && help === except) return;
                    help.classList.remove('is-locked', 'is-open');
                    var trigger = help.querySelector('.rankagre-help-trigger');
                    if (trigger) trigger.setAttribute('aria-expanded', 'false');
                });
            }

            var helps = document.querySelectorAll('.rankagre-help');
            helps.forEach(function(help) {
                var trigger = help.querySelector('.rankagre-help-trigger');
                if (!trigger) return;

                help.addEventListener('mouseenter', function() {
                    if (!help.classList.contains('is-locked')) {
                        help.classList.add('is-open');
                    }
                });
                help.addEventListener('mouseleave', function() {
                    if (!help.classList.contains('is-locked')) {
                        help.classList.remove('is-open');
                    }
                });

                trigger.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();

                    var wasLocked = help.classList.contains('is-locked');

                    if (wasLocked) {
                        // Désactiver le verrouillage de ce popover
                        help.classList.remove('is-locked');
                        help.classList.remove('is-open');
                        trigger.setAttribute('aria-expanded', 'false');
                    } else {
                        // Fermer tous les autres popovers verrouillés (1 à la fois)
                        closeAllLockedPopovers(help);
                        // Verrouiller celui-ci
                        help.classList.add('is-locked');
                        help.classList.add('is-open');
                        trigger.setAttribute('aria-expanded', 'true');
                    }
                });

                // Bouton croix × dans le popover : ferme ce popover spécifique
                var closeBtn = help.querySelector('.rankagre-help-close');
                if (closeBtn) {
                    closeBtn.addEventListener('click', function(e) {
                        e.preventDefault();
                        e.stopPropagation();
                        help.classList.remove('is-locked', 'is-open');
                        trigger.setAttribute('aria-expanded', 'false');
                        // Rendre le focus à l'icône trigger pour la continuité a11y
                        trigger.focus();
                    });
                }

                // Focus clavier ouvre aussi le popover (accessibilité)
                trigger.addEventListener('focus', function() {
                    if (!help.classList.contains('is-locked')) {
                        help.classList.add('is-open');
                    }
                });
                trigger.addEventListener('blur', function() {
                    if (!help.classList.contains('is-locked')) {
                        help.classList.remove('is-open');
                    }
                });
            });

            // Clic en dehors → ferme tout popover verrouillé
            document.addEventListener('click', function(e) {
                document.querySelectorAll('.rankagre-help.is-locked').forEach(function(help) {
                    if (!help.contains(e.target)) {
                        help.classList.remove('is-locked', 'is-open');
                        var trigger = help.querySelector('.rankagre-help-trigger');
                        if (trigger) trigger.setAttribute('aria-expanded', 'false');
                    }
                });
            });

            // Échap → ferme tout popover verrouillé
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape' || e.keyCode === 27) {
                    closeAllLockedPopovers();
                }
            });
        })();
        <?php rankagre_js_close(); ?>
    </div>
    <?php
}

/**
 * Rend le contenu du panel Tableau de bord.
 * Vue synthétique : stats, état système, actions rapides.
 */
/**
 * Construit l'URL d'audit isitagentready.com avec les checks pertinents
 * pour un site éditorial WordPress pré-sélectionnés.
 *
 * Sans paramètre `checks`, isitagentready.com lance ses 17 checks par défaut,
 * dont MCP, OAuth, Agent Skills et Commerce qui sont hors scope d'un plugin
 * WordPress généraliste, ce qui plafonne mécaniquement le score à ~50/100.
 *
 * Avec ces checks ciblés (robots.txt, sitemap, link headers, markdown
 * negotiation, robots.txt AI rules, content signals, web bot auth), on mesure
 * exactement ce que le plugin couvre, et un site bien configuré atteint 100/100.
 */
function get_audit_url(): string
{
    $host = wp_parse_url(home_url(), PHP_URL_HOST);
    $checks = 'robotsTxt,sitemap,linkHeaders,markdownNegotiation,robotsTxtAiRules,contentSignals,webBotAuth';
    return 'https://isitagentready.com/' . $host . '?checks=' . rawurlencode($checks);
}

/**
 * Affiche le panel "MCP & Agents" (onglet de documentation utilisateur).
 *
 * Ce panel guide l'utilisateur dans la connexion d'agents IA (Claude Desktop,
 * Cursor, ChatGPT, etc.) au site WordPress via le standard MCP (Model Context
 * Protocol). Il documente les 6 abilities exposées par le plugin et fournit
 * un statut en temps réel des pré-requis MCP.
 *
 * Structure :
 *  1. Encart Statut MCP (détection auto des pré-requis)
 *  2. Liste des 6 abilities avec descriptions et exemples de prompts
 *  3. Bouton "Tester" sur les 4 read-only (AJAX vers REST natif)
 *  4. Guide de connexion Claude Desktop en 3 étapes
 *  5. Liens "Pour aller plus loin"
 *
 * @since 0.8.2
 */
function render_mcp_panel(): void
{
    /* === PHASE 1 : DÉTECTION DES PRÉ-REQUIS ====================== */

    // Pré-requis 1 : WordPress 6.9 ou supérieur
    $wp_version = get_bloginfo('version');
    $wp_69_ok   = version_compare($wp_version, '6.9', '>=');

    // Pré-requis 2 : Abilities API native (fonction wp_register_ability disponible)
    $abilities_api_ok = function_exists('wp_register_ability');

    // Pré-requis 3 : Plugin officiel mcp-adapter installé/actif
    // Détection par la présence de la classe McpAdapter (provient du plugin Composer)
    $mcp_adapter_active = class_exists('\WP\MCP\Core\McpAdapter');

    // Pré-requis 4 : nombre d'abilities du plugin enregistrées
    $rankagre_abilities_count = 0;
    if ($abilities_api_ok && function_exists('wp_get_abilities')) {
        $all_abilities = wp_get_abilities();
        if (is_array($all_abilities) || $all_abilities instanceof \Traversable) {
            foreach ($all_abilities as $ab) {
                $name = is_object($ab) && method_exists($ab, 'get_name') ? $ab->get_name() : '';
                if (strpos($name, 'rankit-agent-ready/') === 0) {
                    $rankagre_abilities_count++;
                }
            }
        }
    }

    // URL du profil utilisateur courant (pour création App Password)
    $profile_url = admin_url('profile.php#application-passwords-section');

    // URL REST de base du site (pour le guide de connexion Claude Desktop)
    $rest_base_url = rest_url('wp-abilities/v1');

    /* === PHASE 2 : RENDU HTML ===================================== */
    ?>
    <div class="rankagre-mcp-panel">

        <!-- ============================================================ -->
        <!-- INTRODUCTION                                                 -->
        <!-- ============================================================ -->
        <div class="rankagre-mcp-intro">
            <h2><?php esc_html_e('Connect an AI to your WordPress site', 'rankit-agent-ready'); ?></h2>
            <p class="rankagre-mcp-lead">
                <?php esc_html_e('The Rankit Agent Ready plugin exposes 10 structured capabilities (“abilities”) via the MCP (Model Context Protocol) standard. Once connected, an AI agent such as Claude Desktop, Cursor or ChatGPT can read your AI crawl statistics, check your bot policy, audit the “Summarize with AI” widget configuration, change your configuration or regenerate a Markdown file — in natural language, from its own interface.', 'rankit-agent-ready'); ?>
            </p>
        </div>

        <!-- ============================================================ -->
        <!-- ENCART STATUT MCP (détection auto des pré-requis)           -->
        <!-- ============================================================ -->
        <div class="rankagre-mcp-status">
            <h3 class="rankagre-mcp-status-title">
                <?php echo wp_kses(\RankitAgentReady\icon('check-circle', ['size' => 18]), \RankitAgentReady\kses_svg()); ?>
                <?php esc_html_e('Site MCP status', 'rankit-agent-ready'); ?>
            </h3>

            <ul class="rankagre-mcp-checks">
                <li class="rankagre-mcp-check <?php echo esc_attr($wp_69_ok ? 'is-ok' : 'is-ko'); ?>">
                    <span class="rankagre-mcp-check-icon"><?php echo wp_kses($wp_69_ok ? \RankitAgentReady\icon('check', ['size' => 16]) : \RankitAgentReady\icon('alert-triangle', ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                    <span class="rankagre-mcp-check-label">
                        <?php
                        if ($wp_69_ok) {
                            printf(
                                /* translators: %s: WordPress version */
                                esc_html__('WordPress %s detected (6.9+ required)', 'rankit-agent-ready'),
                                esc_html($wp_version)
                            );
                        } else {
                            printf(
                                /* translators: %s: WordPress version */
                                esc_html__('WordPress %s installed. An update to 6.9 or later is required to enable abilities.', 'rankit-agent-ready'),
                                esc_html($wp_version)
                            );
                        }
                        ?>
                    </span>
                </li>

                <li class="rankagre-mcp-check <?php echo esc_attr($abilities_api_ok ? 'is-ok' : 'is-ko'); ?>">
                    <span class="rankagre-mcp-check-icon"><?php echo wp_kses($abilities_api_ok ? \RankitAgentReady\icon('check', ['size' => 16]) : \RankitAgentReady\icon('alert-triangle', ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                    <span class="rankagre-mcp-check-label">
                        <?php
                        echo $abilities_api_ok
                            ? esc_html__('Native Abilities API available (wp_register_ability)', 'rankit-agent-ready')
                            : esc_html__('Abilities API not available. Check your WordPress version.', 'rankit-agent-ready');
                        ?>
                    </span>
                </li>

                <li class="rankagre-mcp-check <?php echo esc_attr(($rankagre_abilities_count >= 10) ? 'is-ok' : 'is-warn'); ?>">
                    <span class="rankagre-mcp-check-icon"><?php echo wp_kses(($rankagre_abilities_count >= 10) ? \RankitAgentReady\icon('check', ['size' => 16]) : \RankitAgentReady\icon('alert-triangle', ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                    <span class="rankagre-mcp-check-label">
                        <?php
                        printf(
                            /* translators: %d: number of abilities exposed */
                            esc_html__('%d Rankit Agent Ready abilities exposed (10 expected)', 'rankit-agent-ready'),
                            (int) $rankagre_abilities_count
                        );
                        ?>
                    </span>
                </li>

                <li class="rankagre-mcp-check <?php echo esc_attr($mcp_adapter_active ? 'is-ok' : 'is-warn'); ?>">
                    <span class="rankagre-mcp-check-icon"><?php echo wp_kses($mcp_adapter_active ? \RankitAgentReady\icon('check', ['size' => 16]) : \RankitAgentReady\icon('info', ['size' => 16]), \RankitAgentReady\kses_svg()); ?></span>
                    <span class="rankagre-mcp-check-label">
                        <?php
                        if ($mcp_adapter_active) {
                            esc_html_e('MCP Adapter plugin active (abilities are visible to MCP clients)', 'rankit-agent-ready');
                        } else {
                            esc_html_e('MCP Adapter plugin not detected. Optional: only needed to expose abilities to MCP clients such as Claude Desktop. Without this plugin, abilities remain accessible via the native REST API.', 'rankit-agent-ready');
                            echo ' ';
                            echo '<a href="https://github.com/WordPress/mcp-adapter/releases" target="_blank" rel="noopener">' . esc_html__('Download the plugin', 'rankit-agent-ready') . ' →</a>';
                        }
                        ?>
                    </span>
                </li>
            </ul>
        </div>

        <!-- ============================================================ -->
        <!-- LISTE DES 10 ABILITIES                                       -->
        <!-- ============================================================ -->
        <h3 class="rankagre-mcp-section-title">
            <?php echo wp_kses(\RankitAgentReady\icon('database', ['size' => 18]), \RankitAgentReady\kses_svg()); ?>
            <?php esc_html_e('The 10 exposed capabilities', 'rankit-agent-ready'); ?>
        </h3>
        <p class="rankagre-mcp-section-lead">
            <?php esc_html_e('Each ability is a typed endpoint that an AI agent can discover and invoke. The 7 read-only abilities are marked “readonly” and can be called without user confirmation. The 3 write abilities trigger a confirmation prompt in the MCP client before running.', 'rankit-agent-ready'); ?>
        </p>

        <!-- ABILITY 1 -->
        <div class="rankagre-mcp-ability rankagre-mcp-ability-readonly">
            <div class="rankagre-mcp-ability-head">
                <h4>
                    <code>rankit-agent-ready/get-readiness-score</code>
                    <span class="rankagre-mcp-badge rankagre-mcp-badge-readonly"><?php esc_html_e('read-only', 'rankit-agent-ready'); ?></span>
                </h4>
            </div>
            <p class="rankagre-mcp-ability-desc">
                <?php esc_html_e('Returns the current Agent Ready score (points passed out of the dashboard checklist total), the percentage and the detail of each point. The plugin\'s own score, not comparable to the Cloudflare isitagentready.com audit.', 'rankit-agent-ready'); ?>
            </p>
            <p class="rankagre-mcp-ability-prompt">
                <strong><?php esc_html_e('Example:', 'rankit-agent-ready'); ?></strong>
                <span class="rankagre-mcp-prompt-quote">« <?php esc_html_e('What is my site\'s agent-ready score?', 'rankit-agent-ready'); ?> »</span>
            </p>
            <button type="button" class="button rankagre-mcp-test-btn" data-ability="get-readiness-score">
                <?php echo wp_kses(\RankitAgentReady\icon('arrow-up-right', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                <?php esc_html_e('Test now', 'rankit-agent-ready'); ?>
            </button>
            <pre class="rankagre-mcp-test-result" data-result-for="get-readiness-score" style="display:none"></pre>
        </div>

        <!-- ABILITY 2 -->
        <div class="rankagre-mcp-ability rankagre-mcp-ability-readonly">
            <div class="rankagre-mcp-ability-head">
                <h4>
                    <code>rankit-agent-ready/get-crawler-stats</code>
                    <span class="rankagre-mcp-badge rankagre-mcp-badge-readonly"><?php esc_html_e('read-only', 'rankit-agent-ready'); ?></span>
                </h4>
            </div>
            <p class="rankagre-mcp-ability-desc">
                <?php esc_html_e('Returns AI crawl statistics for the last N days (1-90, default 30): total hits, breakdown by bot, and Markdown coverage rate.', 'rankit-agent-ready'); ?>
            </p>
            <p class="rankagre-mcp-ability-prompt">
                <strong><?php esc_html_e('Example:', 'rankit-agent-ready'); ?></strong>
                <span class="rankagre-mcp-prompt-quote">« <?php esc_html_e('How many times did GPTBot visit my site this month?', 'rankit-agent-ready'); ?> »</span>
            </p>
            <button type="button" class="button rankagre-mcp-test-btn" data-ability="get-crawler-stats">
                <?php echo wp_kses(\RankitAgentReady\icon('arrow-up-right', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                <?php esc_html_e('Test now', 'rankit-agent-ready'); ?>
            </button>
            <pre class="rankagre-mcp-test-result" data-result-for="get-crawler-stats" style="display:none"></pre>
        </div>

        <!-- ABILITY 3 -->
        <div class="rankagre-mcp-ability rankagre-mcp-ability-readonly">
            <div class="rankagre-mcp-ability-head">
                <h4>
                    <code>rankit-agent-ready/get-top-articles</code>
                    <span class="rankagre-mcp-badge rankagre-mcp-badge-readonly"><?php esc_html_e('read-only', 'rankit-agent-ready'); ?></span>
                </h4>
            </div>
            <p class="rankagre-mcp-ability-desc">
                <?php esc_html_e('Returns the top N posts attracting the most AI traffic (1-50, default 10), with a per-bot breakdown for each post.', 'rankit-agent-ready'); ?>
            </p>
            <p class="rankagre-mcp-ability-prompt">
                <strong><?php esc_html_e('Example:', 'rankit-agent-ready'); ?></strong>
                <span class="rankagre-mcp-prompt-quote">« <?php esc_html_e('Which posts attract the most AI bots?', 'rankit-agent-ready'); ?> »</span>
            </p>
            <button type="button" class="button rankagre-mcp-test-btn" data-ability="get-top-articles">
                <?php echo wp_kses(\RankitAgentReady\icon('arrow-up-right', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                <?php esc_html_e('Test now', 'rankit-agent-ready'); ?>
            </button>
            <pre class="rankagre-mcp-test-result" data-result-for="get-top-articles" style="display:none"></pre>
        </div>

        <!-- ABILITY 4 -->
        <div class="rankagre-mcp-ability rankagre-mcp-ability-readonly">
            <div class="rankagre-mcp-ability-head">
                <h4>
                    <code>rankit-agent-ready/get-content-signal-status</code>
                    <span class="rankagre-mcp-badge rankagre-mcp-badge-readonly"><?php esc_html_e('read-only', 'rankit-agent-ready'); ?></span>
                </h4>
            </div>
            <p class="rankagre-mcp-ability-desc">
                <?php esc_html_e('Returns the current Content-Signal configuration (mode, search, ai_train, ai_input) with a preview of the emitted robots.txt block.', 'rankit-agent-ready'); ?>
            </p>
            <p class="rankagre-mcp-ability-prompt">
                <strong><?php esc_html_e('Example:', 'rankit-agent-ready'); ?></strong>
                <span class="rankagre-mcp-prompt-quote">« <?php esc_html_e('What is my current Content-Signal config?', 'rankit-agent-ready'); ?> »</span>
            </p>
            <button type="button" class="button rankagre-mcp-test-btn" data-ability="get-content-signal-status">
                <?php echo wp_kses(\RankitAgentReady\icon('arrow-up-right', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                <?php esc_html_e('Test now', 'rankit-agent-ready'); ?>
            </button>
            <pre class="rankagre-mcp-test-result" data-result-for="get-content-signal-status" style="display:none"></pre>
        </div>

        <!-- ABILITY 5 -->
        <div class="rankagre-mcp-ability rankagre-mcp-ability-readonly">
            <div class="rankagre-mcp-ability-head">
                <h4>
                    <code>rankit-agent-ready/get-bot-policy</code>
                    <span class="rankagre-mcp-badge rankagre-mcp-badge-readonly"><?php esc_html_e('read-only', 'rankit-agent-ready'); ?></span>
                </h4>
            </div>
            <p class="rankagre-mcp-ability-desc">
                <?php esc_html_e('Returns the full view of the access policy applied on the site: all recognized bots grouped by category (training, RAG, search, hybrid), with their effective status (allowed, citation_only, blocked) and the global policy mode. Includes a preview of the robots.txt block currently emitted.', 'rankit-agent-ready'); ?>
            </p>
            <p class="rankagre-mcp-ability-prompt">
                <strong><?php esc_html_e('Example:', 'rankit-agent-ready'); ?></strong>
                <span class="rankagre-mcp-prompt-quote">« <?php esc_html_e('Which AI bots are blocked on my site?', 'rankit-agent-ready'); ?> »</span>
            </p>
            <button type="button" class="button rankagre-mcp-test-btn" data-ability="get-bot-policy">
                <?php echo wp_kses(\RankitAgentReady\icon('arrow-up-right', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                <?php esc_html_e('Test now', 'rankit-agent-ready'); ?>
            </button>
            <pre class="rankagre-mcp-test-result" data-result-for="get-bot-policy" style="display:none"></pre>
        </div>

        <!-- ABILITY 6 -->
        <div class="rankagre-mcp-ability rankagre-mcp-ability-readonly">
            <div class="rankagre-mcp-ability-head">
                <h4>
                    <code>rankit-agent-ready/is-bot-allowed</code>
                    <span class="rankagre-mcp-badge rankagre-mcp-badge-readonly"><?php esc_html_e('read-only', 'rankit-agent-ready'); ?></span>
                </h4>
            </div>
            <p class="rankagre-mcp-ability-desc">
                <?php esc_html_e('Checks the status of a specific bot by name. Returns whether the plugin recognizes it, its category, its provider, and its effective access status (allowed, citation_only, blocked, or unknown).', 'rankit-agent-ready'); ?>
            </p>
            <p class="rankagre-mcp-ability-prompt">
                <strong><?php esc_html_e('Example:', 'rankit-agent-ready'); ?></strong>
                <span class="rankagre-mcp-prompt-quote">« <?php esc_html_e('Does GPTBot have access to my site?', 'rankit-agent-ready'); ?> »</span>
            </p>
            <p class="rankagre-mcp-ability-note">
                <?php echo wp_kses(\RankitAgentReady\icon('info', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                <?php esc_html_e('This ability requires a "bot" input (name of the bot to check), so there is no direct test button. It can be invoked via PowerShell, cURL, or an MCP client.', 'rankit-agent-ready'); ?>
            </p>
        </div>

        <!-- ABILITY 7 -->
        <div class="rankagre-mcp-ability rankagre-mcp-ability-write">
            <div class="rankagre-mcp-ability-head">
                <h4>
                    <code>rankit-agent-ready/set-bot-policy</code>
                    <span class="rankagre-mcp-badge rankagre-mcp-badge-write"><?php esc_html_e('write', 'rankit-agent-ready'); ?></span>
                </h4>
            </div>
            <p class="rankagre-mcp-ability-desc">
                <?php esc_html_e('Blocks or unblocks a specific AI bot in the robots.txt block. Validated inputs: the bot must be one of the 32 user agents recognized by the plugin, and the action must be “block” or “unblock”.', 'rankit-agent-ready'); ?>
            </p>
            <p class="rankagre-mcp-ability-prompt">
                <strong><?php esc_html_e('Example:', 'rankit-agent-ready'); ?></strong>
                <span class="rankagre-mcp-prompt-quote">« <?php esc_html_e('Block GPTBot temporarily', 'rankit-agent-ready'); ?> »</span>
            </p>
            <p class="rankagre-mcp-ability-note">
                <?php echo wp_kses(\RankitAgentReady\icon('info', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                <?php esc_html_e('Write action: cannot be tested from this page. The MCP client shows a confirmation before running it.', 'rankit-agent-ready'); ?>
            </p>
        </div>

        <!-- ABILITY 8 -->
        <div class="rankagre-mcp-ability rankagre-mcp-ability-write">
            <div class="rankagre-mcp-ability-head">
                <h4>
                    <code>rankit-agent-ready/regenerate-markdown</code>
                    <span class="rankagre-mcp-badge rankagre-mcp-badge-write"><?php esc_html_e('write', 'rankit-agent-ready'); ?></span>
                </h4>
            </div>
            <p class="rankagre-mcp-ability-desc">
                <?php esc_html_e('Regenerates the static Markdown file for a specific post (by ID). Useful after a content change that did not trigger automatic regeneration.', 'rankit-agent-ready'); ?>
            </p>
            <p class="rankagre-mcp-ability-prompt">
                <strong><?php esc_html_e('Example:', 'rankit-agent-ready'); ?></strong>
                <span class="rankagre-mcp-prompt-quote">« <?php esc_html_e('Regenerate the markdown for post 1234', 'rankit-agent-ready'); ?> »</span>
            </p>
            <p class="rankagre-mcp-ability-note">
                <?php echo wp_kses(\RankitAgentReady\icon('info', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                <?php esc_html_e('Write action: cannot be tested from this page. The MCP client shows a confirmation before running it.', 'rankit-agent-ready'); ?>
            </p>
        </div>

        <!-- ABILITY 9 (v0.9.126) -->
        <div class="rankagre-mcp-ability rankagre-mcp-ability-readonly">
            <div class="rankagre-mcp-ability-head">
                <h4>
                    <code>rankit-agent-ready/get-summarize-config</code>
                    <span class="rankagre-mcp-badge rankagre-mcp-badge-readonly"><?php esc_html_e('read-only', 'rankit-agent-ready'); ?></span>
                </h4>
            </div>
            <p class="rankagre-mcp-ability-desc">
                <?php esc_html_e('Returns the configuration of the “Summarize with AI” widget (introduced in 0.9.125): LLMs offered to readers, placement, effective language, preview of the prompt sent. Useful for auditing the site\'s GEO configuration.', 'rankit-agent-ready'); ?>
            </p>
            <p class="rankagre-mcp-ability-prompt">
                <strong><?php esc_html_e('Example:', 'rankit-agent-ready'); ?></strong>
                <span class="rankagre-mcp-prompt-quote">« <?php esc_html_e('How is my AI sharing widget configured?', 'rankit-agent-ready'); ?> »</span>
            </p>
        </div>

        <!-- ABILITY 10 (v0.9.126) -->
        <div class="rankagre-mcp-ability rankagre-mcp-ability-write">
            <div class="rankagre-mcp-ability-head">
                <h4>
                    <code>rankit-agent-ready/update-summarize-config</code>
                    <span class="rankagre-mcp-badge rankagre-mcp-badge-write"><?php esc_html_e('write', 'rankit-agent-ready'); ?></span>
                </h4>
            </div>
            <p class="rankagre-mcp-ability-desc">
                <?php esc_html_e('Updates the configuration of the “Summarize with AI” widget (patch semantics: only the fields passed are changed). Lets you enable / disable it, change the offered LLMs, or change the language or prompt from a natural-language command.', 'rankit-agent-ready'); ?>
            </p>
            <p class="rankagre-mcp-ability-prompt">
                <strong><?php esc_html_e('Example:', 'rankit-agent-ready'); ?></strong>
                <span class="rankagre-mcp-prompt-quote">« <?php esc_html_e('Add Mistral to the sharing widget and disable branding', 'rankit-agent-ready'); ?> »</span>
            </p>
            <p class="rankagre-mcp-ability-note">
                <?php echo wp_kses(\RankitAgentReady\icon('info', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                <?php esc_html_e('Write action: cannot be tested from this page. The MCP client shows a confirmation before running it.', 'rankit-agent-ready'); ?>
            </p>
        </div>

        <!-- ============================================================ -->
        <!-- GUIDE DE CONNEXION CLAUDE DESKTOP                            -->
        <!-- ============================================================ -->
        <h3 class="rankagre-mcp-section-title">
            <?php echo wp_kses(\RankitAgentReady\icon('plug', ['size' => 18]), \RankitAgentReady\kses_svg()); ?>
            <?php esc_html_e('Connect Claude Desktop in 3 steps', 'rankit-agent-ready'); ?>
        </h3>

        <ol class="rankagre-mcp-steps">
            <li class="rankagre-mcp-step">
                <h4><?php esc_html_e('1. Create an Application Password', 'rankit-agent-ready'); ?></h4>
                <p>
                    <?php esc_html_e('An Application Password is a dedicated password for authenticating API requests without using your main password. WordPress has supported them natively since 5.6.', 'rankit-agent-ready'); ?>
                </p>
                <p>
                    <a href="<?php echo esc_url($profile_url); ?>" class="button">
                        <?php echo wp_kses(\RankitAgentReady\icon('arrow-up-right', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                        <?php esc_html_e('Go to my profile to create an App Password', 'rankit-agent-ready'); ?>
                    </a>
                </p>
                <p class="rankagre-mcp-step-tip">
                    <?php esc_html_e('Suggested name: “Claude Desktop”. Write down the password shown: it will never be displayed again.', 'rankit-agent-ready'); ?>
                </p>
            </li>

            <li class="rankagre-mcp-step">
                <h4><?php esc_html_e('2. Install the MCP Adapter plugin (optional but recommended)', 'rankit-agent-ready'); ?></h4>
                <p>
                    <?php esc_html_e('The official WordPress/mcp-adapter plugin exposes Rankit Agent Ready abilities to MCP clients such as Claude Desktop. Without this plugin, your abilities remain accessible only via the native REST API.', 'rankit-agent-ready'); ?>
                </p>
                <p>
                    <a href="https://github.com/WordPress/mcp-adapter/releases" target="_blank" rel="noopener" class="button">
                        <?php echo wp_kses(\RankitAgentReady\icon('arrow-up-right', ['size' => 13]), \RankitAgentReady\kses_svg()); ?>
                        <?php esc_html_e('Download from GitHub', 'rankit-agent-ready'); ?>
                    </a>
                </p>
            </li>

            <li class="rankagre-mcp-step">
                <h4><?php esc_html_e('3. Add your site to Claude Desktop', 'rankit-agent-ready'); ?></h4>
                <p>
                    <?php esc_html_e('Open the Claude Desktop configuration file and add your WordPress site. On macOS, the file is located at ~/Library/Application Support/Claude/claude_desktop_config.json. On Windows, at %APPDATA%\\Claude\\claude_desktop_config.json.', 'rankit-agent-ready'); ?>
                </p>
                <p>
                    <strong><?php esc_html_e('Configuration to add:', 'rankit-agent-ready'); ?></strong>
                </p>
                <?php // phpcs:disable WordPress.WP.CapitalPDangit.MisspelledInText -- The JSON config snippet below contains lowercase "wordpress" as an MCP server identifier key (convention is lowercase for these keys, not a misspelling of the WordPress project name). ?>
                <pre class="rankagre-mcp-config-snippet">{
  "mcpServers": {
    "wordpress": {
      "command": "npx",
      "args": ["-y", "mcp-wp-abilities"],
      "env": {
        "WORDPRESS_URL": "<?php echo esc_html(home_url()); ?>",
        "WORDPRESS_USERNAME": "votre_login",
        "WORDPRESS_APP_PASSWORD": "xxxx xxxx xxxx xxxx xxxx xxxx"
      }
    }
  }
}</pre>
                <?php // phpcs:enable WordPress.WP.CapitalPDangit.MisspelledInText ?>
                <p class="rankagre-mcp-step-tip">
                    <?php esc_html_e('Replace “votre_login” with your WordPress username and the App Password created in step 1. Restart Claude Desktop for the configuration to take effect.', 'rankit-agent-ready'); ?>
                </p>
            </li>
        </ol>

        <!-- ============================================================ -->
        <!-- POUR ALLER PLUS LOIN                                         -->
        <!-- ============================================================ -->
        <h3 class="rankagre-mcp-section-title">
            <?php echo wp_kses(\RankitAgentReady\icon('book-open', ['size' => 18]), \RankitAgentReady\kses_svg()); ?>
            <?php esc_html_e('Learn more', 'rankit-agent-ready'); ?>
        </h3>

        <ul class="rankagre-mcp-links">
            <li>
                <a href="https://developer.wordpress.org/apis/abilities-api/" target="_blank" rel="noopener">
                    <?php esc_html_e('Official documentation: WordPress Abilities API', 'rankit-agent-ready'); ?>
                    <?php echo wp_kses(\RankitAgentReady\icon('arrow-up-right', ['size' => 12]), \RankitAgentReady\kses_svg()); ?>
                </a>
            </li>
            <li>
                <a href="https://github.com/WordPress/mcp-adapter" target="_blank" rel="noopener">
                    <?php esc_html_e('Repository: WordPress MCP Adapter', 'rankit-agent-ready'); ?>
                    <?php echo wp_kses(\RankitAgentReady\icon('arrow-up-right', ['size' => 12]), \RankitAgentReady\kses_svg()); ?>
                </a>
            </li>
            <li>
                <a href="https://modelcontextprotocol.io" target="_blank" rel="noopener">
                    <?php esc_html_e('Official spec: Model Context Protocol (Anthropic)', 'rankit-agent-ready'); ?>
                    <?php echo wp_kses(\RankitAgentReady\icon('arrow-up-right', ['size' => 12]), \RankitAgentReady\kses_svg()); ?>
                </a>
            </li>
            <li>
                <a href="<?php echo esc_url($rest_base_url); ?>" target="_blank" rel="noopener">
                    <?php esc_html_e('Your site\'s REST endpoint: /wp-json/wp-abilities/v1', 'rankit-agent-ready'); ?>
                    <?php echo wp_kses(\RankitAgentReady\icon('arrow-up-right', ['size' => 12]), \RankitAgentReady\kses_svg()); ?>
                </a>
            </li>
        </ul>

    </div>

    <?php
    // Encoder le nonce REST pour le bouton "Tester" en JS
    $rest_nonce = wp_create_nonce('wp_rest');
    ?>

    <!-- ============================================================ -->
    <!-- JAVASCRIPT : Bouton "Tester" sur les 4 abilities read-only   -->
    <!-- ============================================================ -->
    <?php rankagre_js_open(); ?>
    (function () {
        var restBase = <?php echo wp_json_encode(rest_url('wp-abilities/v1/abilities/rankit-agent-ready/')); ?>;
        var nonce = <?php echo wp_json_encode($rest_nonce); ?>;
        var buttons = document.querySelectorAll('.rankagre-mcp-test-btn');

        buttons.forEach(function (btn) {
            btn.addEventListener('click', function () {
                var ability = btn.getAttribute('data-ability');
                var result = document.querySelector('[data-result-for="' + ability + '"]');
                if (!result) return;

                btn.disabled = true;
                btn.classList.add('is-loading');
                result.style.display = 'block';
                result.textContent = '<?php echo esc_js(__('Invoking...', 'rankit-agent-ready')); ?>';

                fetch(restBase + ability + '/run', {
                    method: 'GET',
                    headers: {
                        'Accept': 'application/json',
                        'X-WP-Nonce': nonce
                    },
                    credentials: 'same-origin'
                })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('HTTP ' + response.status + ' ' + response.statusText);
                    }
                    return response.json();
                })
                .then(function (data) {
                    result.textContent = JSON.stringify(data, null, 2);
                    result.classList.remove('is-error');
                    result.classList.add('is-success');
                })
                .catch(function (err) {
                    result.textContent = '<?php echo esc_js(__('Error:', 'rankit-agent-ready')); ?> ' + err.message;
                    result.classList.remove('is-success');
                    result.classList.add('is-error');
                })
                .finally(function () {
                    btn.disabled = false;
                    btn.classList.remove('is-loading');
                });
            });
        });

        /* === v1.0.0-rc3 : Handler des cadenas dual robots/htaccess === */
        (function () {
            var lockNonce = <?php echo wp_json_encode(wp_create_nonce('rankagre_lock_toggle')); ?>;
            var ajaxUrl  = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;

            document.addEventListener('click', function (e) {
                var btn = e.target.closest('.rankagre-lock-toggle');
                if (!btn || btn.disabled || btn.classList.contains('is-loading')) return;

                e.preventDefault();
                var bot    = btn.getAttribute('data-bot');
                var target = btn.getAttribute('data-target');
                var state  = btn.getAttribute('data-state') === '1' ? 0 : 1; // toggle

                if (!bot || !target) return;

                btn.classList.add('is-loading');

                var formData = new FormData();
                formData.append('action', 'rankagre_toggle_bot_lock');
                formData.append('nonce',  lockNonce);
                formData.append('bot',    bot);
                formData.append('target', target);
                formData.append('state',  String(state));

                fetch(ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: formData
                })
                .then(function (r) { return r.json(); })
                .then(function (response) {
                    if (response && response.success && response.data) {
                        var newState = parseInt(response.data.state, 10) === 1;
                        btn.setAttribute('data-state', newState ? '1' : '0');
                        btn.classList.toggle('is-blocked', newState);
                        btn.classList.toggle('is-allowed', !newState);

                        // Met à jour aussi l'apparence de la ligne parente (rouge si l'un des deux est bloqué)
                        var row = btn.closest('.rankagre-bot-row-dual');
                        if (row) {
                            var anyBlocked = row.querySelector('.rankagre-lock-toggle.is-blocked') !== null;
                            row.classList.toggle('is-any-blocked', anyBlocked);
                        }
                    } else {
                        var msg = (response && response.data && response.data.message) || <?php echo wp_json_encode(__('Error', 'rankit-agent-ready')); ?>;
                        window.alert(msg);
                    }
                })
                .catch(function () {
                    window.alert(<?php echo wp_json_encode(__('Error communicating with the server.', 'rankit-agent-ready')); ?>);
                })
                .finally(function () {
                    btn.classList.remove('is-loading');
                });
            });
        })();
    })();
    <?php rankagre_js_close(); ?>
    <?php
}
function render_dashboard_panel(array $settings): void
{
    // === Phase 1 : Calculs ===
    /* v0.9.156 : compteur filtré par post_type pour éviter d'afficher
       des nombres incohérents type "182 / 178 articles" (104%). Avant ce fix,
       count_md_files() comptait TOUS les .md du dossier rankit-agent-ready/ :
       articles, pages, mais aussi index.md (homepage) + category-*.md +
       tag-*.md + author-*.md (archives), ce qui faisait dépasser le total
       d'articles+pages éligibles. La fonction count_md_files_by_post_type()
       (introduite en v0.9.120 pour la Stratégie 3) compte uniquement les
       .md correspondant aux post_types autorisés. */
    $allowed_types = apply_filters('rankagre_post_types', ['post', 'page']);
    $md_stats = md_generation_stats($allowed_types);
    $md_files_count = $md_stats['generated'];
    $total_posts = $md_stats['eligible'];

    $bots_list = function_exists(__NAMESPACE__ . '\\ai_user_agents') ? ai_user_agents() : [];
    $bots_count = count($bots_list);

    $server_software = isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : 'Inconnu';
    $is_litespeed = stripos($server_software, 'litespeed') !== false;
    $modules = function_exists('apache_get_modules') ? apache_get_modules() : [];
    $has_mod_rewrite = empty($modules) || in_array('mod_rewrite', $modules, true);
    $has_mod_headers = empty($modules) || in_array('mod_headers', $modules, true);
    $has_mod_mime = empty($modules) || in_array('mod_mime', $modules, true);
    $modules_ok = $has_mod_rewrite && $has_mod_headers && $has_mod_mime;

    $active_caches = [];
    if (defined('WPFC_MAIN_PATH') || class_exists('\\WpFastestCache')) $active_caches[] = 'WP Fastest Cache';
    if (defined('WP_ROCKET_VERSION')) $active_caches[] = 'WP Rocket';
    if (defined('LSCWP_V')) $active_caches[] = 'LiteSpeed Cache';
    if (defined('WPCACHEHOME')) $active_caches[] = 'WP Super Cache';
    if (defined('W3TC')) $active_caches[] = 'W3 Total Cache';

    $htaccess_path = rankagre_root_path('.htaccess');
    $htaccess_exists = file_exists($htaccess_path);
    $htaccess_has_block = false;
    if ($htaccess_exists && is_readable($htaccess_path)) {
        $content = safe_read_file($htaccess_path);
        // v0.9.139 : détection précise via rankagre_htaccess_has_main_block().
        $htaccess_has_block = $content !== null
            && function_exists('\\RankitAgentReady\\rankagre_htaccess_has_main_block')
            && \RankitAgentReady\rankagre_htaccess_has_main_block($content);
    }

    $robots_info = function_exists(__NAMESPACE__ . '\\detect_physical_robots_txt')
        ? detect_physical_robots_txt()
        : ['exists' => false, 'has_content_signal' => false, 'signal_count' => 0];

    $is_cloudflare = !empty($_SERVER['HTTP_CF_RAY']) || !empty($_SERVER['HTTP_CF_CONNECTING_IP']);

    $checklist = compute_readiness_checklist($settings);
    ?>

    <!-- ===== Boutons One-click Setup / Reset ===== -->
    <?php
    // Détection de l'état pour adapter le libellé
    $has_options_set = !empty($settings['md_url_enabled']) || !empty($settings['static_generation']) || !empty($settings['extend_robots_txt']);
    $is_pristine = !$has_options_set && !$htaccess_has_block && !$robots_info['has_content_signal'];
    ?>

    <div class="rankagre-quick-actions">
        <div class="rankagre-quick-actions-text">
            <strong class="rankagre-quick-actions-title"><?php esc_html_e('One-click setup', 'rankit-agent-ready'); ?></strong>
            <p class="rankagre-quick-actions-desc">
                <?php if ($is_pristine) : ?>
                    <?php esc_html_e('First installation detected. Click “Apply all recommendations” to enable the optimal configuration in one go.', 'rankit-agent-ready'); ?>
                <?php else : ?>
                    <?php esc_html_e('Resets all options to their recommended values, injects the .htaccess rules and generates index.md. Ideal after a reset or to standardize several sites.', 'rankit-agent-ready'); ?>
                <?php endif; ?>
            </p>
        </div>
        <div class="rankagre-quick-actions-buttons">
            <button type="button" class="rankagre-btn-apply-recos" data-rankagre-show="rankagre-modal-apply">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px"><path d="M20 6 9 17l-5-5"/></svg>
                <?php esc_html_e('Apply all recommendations', 'rankit-agent-ready'); ?>
            </button>
        </div>
    </div>

    <p class="rankagre-destructive-link-wrap">
        <button type="button" class="rankagre-link-destructive" data-rankagre-show="rankagre-modal-reset">
            <?php esc_html_e('Reset the plugin to its pre-installation state', 'rankit-agent-ready'); ?>
        </button>
    </p>

    <?php
    /* v1.0.0-rc12 : carte de demande d'opt-in pour la mention « Propulsé par ».
       Affichage conditionnel sur 3 états :
        - État 1 (grande carte rose) : show_branding == 0 ET dismissed != later/forever
        - État 2 (carte verte merci) : affichée transiently après clic Activer
        - État 3 (petite carte dans la grille) : dismissed == 'later'
        - Jamais affichée : show_branding == 1 (utilisateurs qui l'ont déjà activée,
          y compris les anciens installs pré-rc11 où le default était 1) OU
          dismissed == 'forever'.

       Conforme guideline 10 WordPress.org : l'opt-in est explicite (clic volontaire),
       et la carte respecte une mécanique de dismiss persistante. */
    $rankagre_summarize_settings_for_branding = function_exists(__NAMESPACE__ . '\\get_summarize_settings')
        ? \RankitAgentReady\get_summarize_settings()
        : ['show_branding' => 0];
    $rankagre_branding_active = !empty($rankagre_summarize_settings_for_branding['show_branding']);

    $rankagre_branding_user_id = get_current_user_id();
    $rankagre_branding_dismiss_state = $rankagre_branding_user_id > 0
        ? (string) get_user_meta($rankagre_branding_user_id, 'rankagre_branding_card_dismissed', true)
        : '';
    /* valeurs possibles de $rankagre_branding_dismiss_state :
       - '' (vide)   : jamais dismissé, État 1 affiché
       - 'later'     : État 3 (petite carte)
       - 'forever'   : jamais réafficher
       - 'thanks'    : transient (juste après Activer, État 2 affiché 1 fois) */

    $rankagre_show_branding_card_state1 = !$rankagre_branding_active && $rankagre_branding_dismiss_state === '';
    $rankagre_show_branding_card_state2 = $rankagre_branding_active && $rankagre_branding_dismiss_state === 'thanks';
    /* État 2 : seulement quand show_branding=1 (utilisateur vient de cocher via le bouton
       Activer) ET dismiss_state == 'thanks' (vient de cliquer). On l'affiche 1 fois puis
       on passe à 'forever' pour ne plus jamais réafficher de carte branding. */
    if ($rankagre_show_branding_card_state2 && $rankagre_branding_user_id > 0) {
        update_user_meta($rankagre_branding_user_id, 'rankagre_branding_card_dismissed', 'forever');
    }
    /* État 3 est affiché plus bas dans la grille des recommandations, géré par
       compute_readiness_checklist() ou directement par un test sur dismiss_state == 'later'. */

    $rankagre_branding_nonce = wp_create_nonce('rankagre_branding_card_action');
    ?>

    <?php if ($rankagre_show_branding_card_state1): ?>
    <!-- v1.0.0-rc12 : Carte État 1 — Opt-in branding grande largeur -->
    <div class="rankagre-branding-card rankagre-branding-card-state1"
         data-rankagre-branding-nonce="<?php echo esc_attr($rankagre_branding_nonce); ?>"
         data-rankagre-branding-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>">
        <div class="rankagre-branding-card-icon">
            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M12 3l1.9 5.8a2 2 0 0 0 1.3 1.3L21 12l-5.8 1.9a2 2 0 0 0-1.3 1.3L12 21l-1.9-5.8a2 2 0 0 0-1.3-1.3L3 12l5.8-1.9a2 2 0 0 0 1.3-1.3L12 3z"/>
                <path d="M5 3v4"/>
                <path d="M19 17v4"/>
                <path d="M3 5h4"/>
                <path d="M17 19h4"/>
            </svg>
        </div>
        <div class="rankagre-branding-card-body">
            <h3 class="rankagre-branding-card-title"><?php esc_html_e('Enjoying Rankit Agent Ready?', 'rankit-agent-ready'); ?></h3>
            <p class="rankagre-branding-card-desc">
                <?php esc_html_e('Free, open-source plugin. No tracking, no ads. Help spread the word by showing a discreet "Powered by Rankit Agent Ready" mention under the AI summary widget.', 'rankit-agent-ready'); ?>
            </p>
            <div class="rankagre-branding-card-actions">
                <button type="button" class="rankagre-branding-btn-primary" data-rankagre-branding-action="activate">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>
                    <?php esc_html_e('Enable the credit', 'rankit-agent-ready'); ?>
                </button>
                <button type="button" class="rankagre-branding-btn-secondary" data-rankagre-show="rankagre-branding-preview-modal">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/></svg>
                    <?php esc_html_e('Preview', 'rankit-agent-ready'); ?>
                </button>
                <span class="rankagre-branding-card-spacer"></span>
                <button type="button" class="rankagre-branding-btn-link" data-rankagre-branding-action="later">
                    <?php esc_html_e('Later', 'rankit-agent-ready'); ?>
                </button>
                <button type="button" class="rankagre-branding-btn-link" data-rankagre-branding-action="forever">
                    <?php esc_html_e('Don\'t show again', 'rankit-agent-ready'); ?>
                </button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($rankagre_show_branding_card_state2): ?>
    <!-- v1.0.0-rc12 : Carte État 2 — Message de remerciement post-activation -->
    <div class="rankagre-branding-card rankagre-branding-card-state2">
        <div class="rankagre-branding-card-icon">
            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                <path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>
            </svg>
        </div>
        <div class="rankagre-branding-card-body">
            <h3 class="rankagre-branding-card-title"><?php esc_html_e('Thank you for your support!', 'rankit-agent-ready'); ?></h3>
            <p class="rankagre-branding-card-desc" style="margin-bottom:0">
                <?php esc_html_e('The “Powered by Rankit Agent Ready” credit now appears below your AI summary widget.', 'rankit-agent-ready'); ?>
            </p>
        </div>
    </div>
    <?php endif; ?>

    <?php /* État 3 (petite carte dans grille des recommandations) géré ailleurs dans
             le dashboard via test sur $rankagre_branding_dismiss_state == 'later'. Pour
             rester non-invasif sur l'existant et garantir la non-régression du dashboard,
             rc12 affiche État 3 comme une bande compacte juste sous la grande carte
             État 1 (zone vide ici). Le pattern de grille est conservé pour rc13 si
             besoin. */ ?>

    <?php if ($rankagre_branding_dismiss_state === 'later' && !$rankagre_branding_active): ?>
    <!-- v1.0.0-rc12 : Carte État 3 — Mode compact (après Plus tard) -->
    <div class="rankagre-branding-card rankagre-branding-card-state3"
         data-rankagre-branding-nonce="<?php echo esc_attr($rankagre_branding_nonce); ?>"
         data-rankagre-branding-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>">
        <span class="rankagre-branding-card-icon-small">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M12 3l1.9 5.8a2 2 0 0 0 1.3 1.3L21 12l-5.8 1.9a2 2 0 0 0-1.3 1.3L12 21l-1.9-5.8a2 2 0 0 0-1.3-1.3L3 12l5.8-1.9a2 2 0 0 0 1.3-1.3L12 3z"/>
            </svg>
        </span>
        <span class="rankagre-branding-card-compact-text">
            <?php esc_html_e('Support the project: enable the “Powered by” credit below the AI widget.', 'rankit-agent-ready'); ?>
        </span>
        <button type="button" class="rankagre-branding-btn-primary rankagre-branding-btn-small" data-rankagre-branding-action="activate">
            <?php esc_html_e('Enable', 'rankit-agent-ready'); ?>
        </button>
        <button type="button" class="rankagre-branding-btn-link rankagre-branding-btn-small" data-rankagre-branding-action="forever">
            <?php esc_html_e('Hide', 'rankit-agent-ready'); ?>
        </button>
    </div>
    <?php endif; ?>

    <?php if ($rankagre_show_branding_card_state1 || ($rankagre_branding_dismiss_state === 'later' && !$rankagre_branding_active)): ?>
    <!-- v1.0.0-rc12 : Modale d'aperçu du widget avec mention -->
    <div id="rankagre-branding-preview-modal" class="rankagre-modal" style="display:none">
        <div class="rankagre-modal-content rankagre-branding-preview-modal-content">
            <button type="button" class="rankagre-modal-close" data-rankagre-hide="rankagre-branding-preview-modal" aria-label="<?php esc_attr_e('Close', 'rankit-agent-ready'); ?>">×</button>
            <h2 style="margin:0 0 12px;font-size:18px"><?php esc_html_e('Preview of the credit below the widget', 'rankit-agent-ready'); ?></h2>
            <p style="font-size:13px;color:#646970;margin:0 0 16px;font-style:italic">
                <?php esc_html_e('Here is how the credit will appear below your “Summarize with AI” widget:', 'rankit-agent-ready'); ?>
            </p>
            <div style="background:#f9f9f9;border:1px dashed #ccc;border-radius:6px;padding:16px">
                <p style="margin:0 0 12px;font-size:13px;font-weight:600;color:#1d2327">
                    <?php esc_html_e('Summarize this post with:', 'rankit-agent-ready'); ?>
                </p>
                <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">
                    <?php
                    $rankagre_llms_for_preview = function_exists(__NAMESPACE__ . '\\get_llms_config')
                        ? \RankitAgentReady\get_llms_config()
                        : [];
                    $rankagre_preview_llms_order = ['chatgpt', 'claude', 'perplexity', 'gemini', 'mistral'];
                    foreach ($rankagre_preview_llms_order as $rankagre_llm_key):
                        if (!isset($rankagre_llms_for_preview[$rankagre_llm_key])) continue;
                        $rankagre_llm = $rankagre_llms_for_preview[$rankagre_llm_key];
                    ?>
                        <span style="display:inline-flex;align-items:center;gap:6px;background:#fff;border:1px solid #e5e5e5;padding:6px 12px;border-radius:6px;font-size:12px;color:#1d2327">
                            <span style="color:<?php echo esc_attr($rankagre_llm['color']); ?>;width:14px;height:14px;display:inline-flex;align-items:center;justify-content:center">
                                <?php

                                echo wp_kses(str_replace(['width="24"', 'height="24"'], ['width="14"', 'height="14"'], $rankagre_llm['svg']), \RankitAgentReady\kses_svg());
                                ?>
                            </span>
                            <?php echo esc_html($rankagre_llm['name']); ?>
                        </span>
                    <?php endforeach; ?>
                </div>
                <p style="margin:0;padding-top:10px;border-top:1px solid #e5e5e5;font-size:11px;color:#888;text-align:center">
                    <?php esc_html_e('Powered by', 'rankit-agent-ready'); ?>
                    <a href="https://wp-agent-ready.com" style="color:#2271b1;text-decoration:none" target="_blank" rel="noopener noreferrer">Rankit Agent Ready</a>
                </p>
            </div>
            <p style="margin:14px 0 0;font-size:12px;color:#646970;line-height:1.5">
                <?php esc_html_e('The credit is small, discreet and matches the widget\'s design. No tracking on the wp-agent-ready.com side.', 'rankit-agent-ready'); ?>
            </p>
        </div>
    </div>

    <?php rankagre_js_open(); ?>
    /* v1.0.0-rc12 : handler JS minimal pour les actions des cartes branding.
       AJAX vers rankagre_branding_card_action avec action = activate|later|forever.
       Au succès : reload de la page (pour refléter le nouvel état server-side). */
    (function() {
        var cards = document.querySelectorAll('.rankagre-branding-card[data-rankagre-branding-nonce]');
        cards.forEach(function(card) {
            var nonce = card.getAttribute('data-rankagre-branding-nonce');
            var ajaxUrl = card.getAttribute('data-rankagre-branding-ajax');
            var buttons = card.querySelectorAll('[data-rankagre-branding-action]');
            buttons.forEach(function(btn) {
                btn.addEventListener('click', function(e) {
                    e.preventDefault();
                    var action = btn.getAttribute('data-rankagre-branding-action');
                    btn.disabled = true;
                    btn.style.opacity = '0.6';
                    var fd = new FormData();
                    fd.append('action', 'rankagre_branding_card_action');
                    fd.append('_wpnonce', nonce);
                    fd.append('rankagre_action', action);
                    fetch(ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                        .then(function(r) { return r.json(); })
                        .then(function(json) {
                            if (json && json.success) {
                                window.location.reload();
                            } else {
                                btn.disabled = false;
                                btn.style.opacity = '1';
                            }
                        })
                        .catch(function() {
                            btn.disabled = false;
                            btn.style.opacity = '1';
                        });
                });
            });
        });
    })();
    <?php rankagre_js_close(); ?>
    <?php endif; ?>

    <!-- Modal : Appliquer recommandations -->
    <div id="rankagre-modal-apply" class="rankagre-modal" style="display:none">
        <div class="rankagre-modal-backdrop" data-rankagre-hide="rankagre-modal-apply"></div>
        <div class="rankagre-modal-content">
            <h2 class="rankagre-modal-title">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#16a34a" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:20px;height:20px"><path d="M20 6 9 17l-5-5"/></svg>
                <?php esc_html_e('Apply all recommendations', 'rankit-agent-ready'); ?>
            </h2>
            <p class="rankagre-modal-intro"><?php esc_html_e('The following actions will be performed:', 'rankit-agent-ready'); ?></p>
            <ul class="rankagre-modal-list">
                <li><strong><?php esc_html_e('Re-enable all default options', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('User-Agent detection, strict mode, clean .md URLs, Vary, static generation, robots.txt Content-Signal, Markdown feed, llms.txt, posts + pages', 'rankit-agent-ready'); ?></span></li>
                <li><strong><?php esc_html_e('Block Google indexing of .md files', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('Sends X-Robots-Tag: noindex, nofollow to avoid duplicate content', 'rankit-agent-ready'); ?></span></li>
                <li><strong><?php esc_html_e('Inject .htaccess rules', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('Block between # BEGIN/END WP Agent-Ready markers (reversible). HTTP bot filtering is re-injected only if enabled.', 'rankit-agent-ready'); ?></span></li>
                <li><strong><?php esc_html_e('Generate the index.md file', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('Structured Markdown index in wp-content/uploads/rankit-agent-ready/, publicly accessible at /index.md', 'rankit-agent-ready'); ?></span></li>
                <li><strong><?php esc_html_e('Generate the API catalog (linkset+json)', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('Regenerates api-catalog.json (RFC 9264 + RFC 9727) served at /.well-known/api-catalog for discovery by AI agents', 'rankit-agent-ready'); ?></span></li>
            </ul>
            <p class="rankagre-modal-footnote"><?php esc_html_e('No post .md files are generated here. To do so, go to Cache & Static → Regenerate .md files (in batches of 10) after this operation. Agent Skills (3 SKILL.md files under /.well-known/agent-skills/) are served dynamically by the plugin, so no generation is needed.', 'rankit-agent-ready'); ?></p>
            <div class="rankagre-modal-actions">
                <button type="button" class="button" data-rankagre-hide="rankagre-modal-apply"><?php esc_html_e('Cancel', 'rankit-agent-ready'); ?></button>
                <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_apply_recos'), 'rankagre_apply_recos')); ?>" class="rankagre-btn-apply-recos">
                    <?php esc_html_e('Confirm and apply', 'rankit-agent-ready'); ?>
                </a>
            </div>
        </div>
    </div>

    <!-- Modal : Réinitialiser -->
    <div id="rankagre-modal-reset" class="rankagre-modal" style="display:none">
        <div class="rankagre-modal-backdrop" data-rankagre-hide="rankagre-modal-reset"></div>
        <div class="rankagre-modal-content">
            <h2 class="rankagre-modal-title">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:20px;height:20px"><path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                <?php esc_html_e('Reset to pre-installation state', 'rankit-agent-ready'); ?>
            </h2>
            <div class="rankagre-modal-warning">
                <strong><?php esc_html_e('This action cannot be undone.', 'rankit-agent-ready'); ?></strong>
                <?php esc_html_e('This operation will remove every trace of the plugin from your site.', 'rankit-agent-ready'); ?>
            </div>
            <p class="rankagre-modal-intro"><?php esc_html_e('The following actions will be performed:', 'rankit-agent-ready'); ?></p>
            <ul class="rankagre-modal-list">
                <li><strong><?php esc_html_e('Delete all generated .md files', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('Including index.md at the root and the Markdown twins of posts', 'rankit-agent-ready'); ?></span></li>
                <li><strong><?php esc_html_e('Remove the .htaccess block', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('Everything between the # BEGIN/END WP Agent-Ready markers', 'rankit-agent-ready'); ?></span></li>
                <li><strong><?php esc_html_e('Remove the Content-Signal block from robots.txt', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('If a physical robots.txt file exists at the root', 'rankit-agent-ready'); ?></span></li>
                <li><strong><?php esc_html_e('Disable all plugin options', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('.md URLs, static generation, Content-Signal, Markdown feed, llms.txt, etc.', 'rankit-agent-ready'); ?></span></li>
                <li><strong><?php esc_html_e('Clear all plugin transients', 'rankit-agent-ready'); ?></strong><br><span class="rankagre-modal-list-detail"><?php esc_html_e('Batch state, rate limits, admin notices', 'rankit-agent-ready'); ?></span></li>
            </ul>
            <p class="rankagre-modal-footnote"><?php esc_html_e('The plugin remains active. To uninstall it completely, then deactivate it from the WordPress Plugins page.', 'rankit-agent-ready'); ?></p>
            <div class="rankagre-modal-actions">
                <button type="button" class="button" data-rankagre-hide="rankagre-modal-reset"><?php esc_html_e('Cancel', 'rankit-agent-ready'); ?></button>
                <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_full_reset'), 'rankagre_full_reset')); ?>" class="rankagre-btn-reset-confirm">
                    <?php esc_html_e('Confirm and reset everything', 'rankit-agent-ready'); ?>
                </a>
            </div>
        </div>
    </div>

    <!-- v0.9.114 : Les modales rankagre-modal-clean et rankagre-modal-remove-htaccess sont
         maintenant rendues hors du panel dashboard, juste après la fermeture du
         panel dashboard dans le rendu principal. Raison : elles sont déclenchées
         depuis des boutons dans le panel "cache", et tant qu'elles étaient à
         l'intérieur du panel "dashboard" (display:none quand panel cache actif),
         le effet en cascade les rendait invisibles au clic. -->

    <!-- ===== Checklist de readiness ===== -->
    <?php
    // Calcul du gauge SVG (arc semi-circulaire)
    // L'arc complet du semi-cercle a un périmètre de π × r ≈ 251.3 pour r=80.
    // On positionne le stroke-dasharray à 251 et on ajuste l'offset selon le %.
    $arc_total = 251;
    $arc_offset = (int) round($arc_total * (1 - ($checklist['percent'] / 100)));
    // v0.9.3 : suppression du pill "Niveau N" et du label "Agent-Native".
    // Notre échelle interne 1-5 prêtait à confusion avec l'échelle Cloudflare
    // officielle (Level 1-5 sur isitagentready.com), qui mesure des choses
    // différentes (paliers stricts vs % de complétude plugin). On ne garde
    // que "Agent Ready" comme label propriétaire neutre, plus le score X/12.
    ?>

    <div class="rankagre-checklist-card">
        <div class="rankagre-gauge" role="img" aria-label="<?php
            printf(
                /* translators: %1$d = critères validés, %2$d = total, %3$d = pourcentage */
                esc_attr__('Agent Ready score: %1$d out of %2$d (%3$d%%)', 'rankit-agent-ready'),
                (int) $checklist['done'],
                (int) $checklist['total'],
                (int) $checklist['percent']
            );
        ?>">
            <svg class="rankagre-gauge-svg" width="180" height="110" viewBox="0 0 200 130" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" style="width:180px;height:110px;flex-shrink:0">
                <path class="rankagre-gauge-track" d="M 20 110 A 80 80 0 0 1 180 110" fill="none" stroke="#f0f0f1" stroke-width="14" stroke-linecap="round"/>
                <path class="rankagre-gauge-fill"
                      d="M 20 110 A 80 80 0 0 1 180 110"
                      fill="none"
                      stroke="#22c55e"
                      stroke-width="14"
                      stroke-linecap="round"
                      stroke-dasharray="<?php echo esc_attr((int) $arc_total); ?>"
                      stroke-dashoffset="<?php echo esc_attr((int) $arc_offset); ?>"/>
                <text x="100" y="100" text-anchor="middle" class="rankagre-gauge-num">
                    <?php echo esc_attr((int) $checklist['done']); ?>
                </text>
                <text x="<?php echo esc_attr($checklist['done'] >= 10 ? 124 : 118); ?>" y="100" text-anchor="start" class="rankagre-gauge-num-total">
                    /<?php echo esc_attr((int) $checklist['total']); ?>
                </text>
            </svg>

            <div class="rankagre-gauge-info">
                <p class="rankagre-gauge-level-name"><?php esc_html_e('Agent Ready', 'rankit-agent-ready'); ?></p>
                <p class="rankagre-gauge-level-meta">
                    <?php
                    // v0.9.91 : sous-légende actionnable - on liste les critères manquants
                    // au lieu d'afficher des compteurs abstraits qui prêtent à confusion
                    // (ex: "9/10" + "8 critiques sur 9" donnait l'impression qu'il manquait
                    // 2 trucs alors qu'un seul critère manquait, qui se trouvait être critique).
                    $missing_labels = [];
                    foreach ($checklist['items'] as $item) {
                        if (empty($item['done']) && !empty($item['label'])) {
                            $missing_labels[] = (string) $item['label'];
                        }
                    }
                    $missing_count = count($missing_labels);

                    if ($missing_count === 0) {
                        // Tout est fait, on félicite
                        echo '<strong style="color:#15803d">'
                            . esc_html__('All steps are complete', 'rankit-agent-ready')
                            . '</strong>';
                    } else {
                        // 1, 2 ou 3+ manquants : on construit le message proprement
                        // puis on l'échappe en bloc via wp_kses(em).
                        if ($missing_count <= 2) {
                            // Liste tous les labels (1 ou 2)
                            $labels_html = array_map(function ($l) {
                                return '<em>' . esc_html($l) . '</em>';
                            }, $missing_labels);
                            $msg = esc_html__('Remaining:', 'rankit-agent-ready') . ' '
                                . implode(', ', $labels_html);
                        } else {
                            // 3+ manquants : 2 premiers + "et N autres"
                            $first_two = array_slice($missing_labels, 0, 2);
                            $rest_count = $missing_count - 2;
                            $labels_html = array_map(function ($l) {
                                return '<em>' . esc_html($l) . '</em>';
                            }, $first_two);
                            $msg = sprintf(
                                /* translators: %1$s = liste des 2 premiers labels, %2$d = nombre d'autres */
                                _n(
                                    'Remaining: %1$s and %2$d other',
                                    'Remaining: %1$s and %2$d others',
                                    $rest_count,
                                    'rankit-agent-ready'
                                ),
                                implode(', ', $labels_html),
                                $rest_count
                            );
                        }
                        echo wp_kses($msg, ['em' => []]);
                    }
                    ?>
                </p>
            </div>
        </div>
        <hr style="border:none;border-top:1px solid #f0f0f1;margin:14px 0">

        <ul class="rankagre-checklist-list">
            <?php foreach ($checklist['items'] as $item) :
                if ($item['done']) {
                    $icon_class = 'ok';
                    $icon_svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>';
                } elseif (!empty($item['critical'])) {
                    $icon_class = 'warn';
                    $icon_svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>';
                } else {
                    $icon_class = 'skip';
                    $icon_svg = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><circle cx="12" cy="12" r="10"/></svg>';
                }
                ?>
                <li class="rankagre-checklist-item <?php echo esc_attr($item['done'] ? 'done' : 'todo'); ?>">
                    <span class="rankagre-check-icon <?php echo esc_attr($icon_class); ?>"><?php echo wp_kses($icon_svg, \RankitAgentReady\kses_svg()); ?></span>
                    <span class="rankagre-checklist-label" title="<?php echo esc_attr($item['label']); ?>"><?php echo esc_html($item['label']); ?></span>
                    <?php if (!$item['done']) : ?>
                        <span class="rankagre-checklist-action">
                            <?php if (!empty($item['action_url'])) : ?>
                                <a href="<?php echo esc_url($item['action_url']); ?>" target="<?php echo strpos($item['action_url'], 'isitagentready') !== false ? '_blank' : '_self'; ?>">
                                    <?php echo esc_html($item['action_label']); ?>
                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                                </a>
                            <?php else : ?>
                                <a href="#<?php echo esc_attr($item['tab']); ?>" class="rankagre-tab-link" data-target-tab="<?php echo esc_attr($item['tab']); ?>">
                                    <?php echo esc_html($item['action_label']); ?>
                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                                </a>
                            <?php endif; ?>
                        </span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>

        <p class="rankagre-checklist-note">
            <?php esc_html_e('Steps are calculated in real time based on the site\'s state. The “Run audit” button in the banner opens isitagentready.com with the relevant checks preselected.', 'rankit-agent-ready'); ?>
        </p>
    </div>

    <!-- ===== Stats cards ===== -->
    <p class="rankagre-section-title"><?php esc_html_e('Overview', 'rankit-agent-ready'); ?></p>
    <div class="rankagre-dashboard-grid">
        <div class="rankagre-stat-card">
            <div class="rankagre-stat-head">
                <span class="rankagre-stat-label"><?php esc_html_e('Posts in Markdown', 'rankit-agent-ready'); ?></span>
                <span class="rankagre-stat-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
                </span>
            </div>
            <p class="rankagre-stat-value"><?php echo esc_attr((int) $md_files_count); ?> <span style="font-size:14px;color:#787c82;font-weight:400">/ <?php echo esc_attr((int) $total_posts); ?></span></p>
            <p class="rankagre-stat-sub <?php echo esc_attr(($total_posts > 0 && $md_files_count >= $total_posts) ? 'ok' : ($total_posts > 0 ? 'warn' : '')); ?>">
                <?php if ($total_posts > 0 && $md_files_count >= $total_posts) : ?>
                    <?php esc_html_e('All generated', 'rankit-agent-ready'); ?>
                <?php elseif ($total_posts > 0) : ?>
                    <?php /* translators: %d: dynamic value injected at runtime */ printf(esc_html__('%d to regenerate', 'rankit-agent-ready'), absint($total_posts - $md_files_count)); ?>
                <?php else : ?>
                    <?php esc_html_e('No published posts', 'rankit-agent-ready'); ?>
                <?php endif; ?>
            </p>
        </div>

        <div class="rankagre-stat-card">
            <div class="rankagre-stat-head">
                <span class="rankagre-stat-label"><?php esc_html_e('AI User-Agents', 'rankit-agent-ready'); ?></span>
                <span class="rankagre-stat-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><rect width="18" height="11" x="3" y="11" rx="2"/><circle cx="12" cy="5" r="2"/><path d="M12 7v4"/><line x1="8" y1="16" x2="8" y2="16"/><line x1="16" y1="16" x2="16" y2="16"/></svg>
                </span>
            </div>
            <p class="rankagre-stat-value"><?php echo esc_attr((int) $bots_count); ?></p>
            <p class="rankagre-stat-sub">ClaudeBot, GPTBot, PerplexityBot…</p>
        </div>

        <div class="rankagre-stat-card">
            <div class="rankagre-stat-head">
                <span class="rankagre-stat-label"><?php esc_html_e('Caching plugins', 'rankit-agent-ready'); ?></span>
                <span class="rankagre-stat-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><path d="m12 3-1.912 5.813a2 2 0 0 1-1.275 1.275L3 12l5.813 1.912a2 2 0 0 1 1.275 1.275L12 21l1.912-5.813a2 2 0 0 1 1.275-1.275L21 12l-5.813-1.912a2 2 0 0 1-1.275-1.275Z"/></svg>
                </span>
            </div>
            <p class="rankagre-stat-value"><?php echo esc_html(count($active_caches)); ?></p>
            <p class="rankagre-stat-sub <?php echo esc_attr(empty($active_caches) ? 'ok' : ($htaccess_has_block ? 'ok' : 'warn')); ?>">
                <?php if (empty($active_caches)) : ?>
                    <?php esc_html_e('No conflicts', 'rankit-agent-ready'); ?>
                <?php else : ?>
                    <?php echo esc_html(implode(', ', $active_caches)); ?><?php if (!$htaccess_has_block) : ?> · <?php esc_html_e('action required', 'rankit-agent-ready'); ?><?php endif; ?>
                <?php endif; ?>
            </p>
        </div>
    </div>

    <!-- ===== État du système ===== -->
    <div class="rankagre-card">
        <div class="rankagre-card-head">
            <span class="rankagre-card-head-icon">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><rect width="20" height="14" x="2" y="3" rx="2"/><path d="M8 21h8"/><path d="M12 17v4"/></svg>
            </span>
            <h3 class="rankagre-card-title"><?php esc_html_e('System status', 'rankit-agent-ready'); ?></h3>
        </div>
        <table class="rankagre-recap-table">
            <tr>
                <td class="rankagre-recap-key">
                    <span class="rankagre-recap-key-inner">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><rect width="20" height="8" x="2" y="2" rx="2"/><rect width="20" height="8" x="2" y="14" rx="2"/><line x1="6" y1="6" x2="6.01" y2="6"/><line x1="6" y1="18" x2="6.01" y2="18"/></svg>
                        <?php esc_html_e('HTTP server', 'rankit-agent-ready'); ?>
                    </span>
                </td>
                <td class="rankagre-recap-val"><code><?php echo esc_html($server_software); ?></code></td>
            </tr>
            <tr>
                <td class="rankagre-recap-key">
                    <span class="rankagre-recap-key-inner">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>
                        <?php esc_html_e('Apache modules', 'rankit-agent-ready'); ?>
                    </span>
                </td>
                <td class="rankagre-recap-val">
                    <?php if ($modules_ok) : ?>
                        <span class="ok"><?php esc_html_e('mod_rewrite, mod_headers, mod_mime', 'rankit-agent-ready'); ?></span>
                    <?php else : ?>
                        <span class="err">
                            <?php echo esc_attr($has_mod_rewrite ? '✓' : '✗'); ?> mod_rewrite ·
                            <?php echo esc_attr($has_mod_headers ? '✓' : '✗'); ?> mod_headers ·
                            <?php echo esc_attr($has_mod_mime ? '✓' : '✗'); ?> mod_mime
                        </span>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <td class="rankagre-recap-key">
                    <span class="rankagre-recap-key-inner">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M9 13h6"/><path d="M9 17h6"/></svg>
                        <?php esc_html_e('.htaccess', 'rankit-agent-ready'); ?>
                    </span>
                </td>
                <td class="rankagre-recap-val">
                    <?php if (!$htaccess_exists) : ?>
                        <span class="err"><?php esc_html_e('File not found at the root', 'rankit-agent-ready'); ?></span>
                    <?php elseif (!$htaccess_has_block) : ?>
                        <span class="warn"><?php esc_html_e('Rankit Agent Ready block not injected', 'rankit-agent-ready'); ?></span>
                    <?php else : ?>
                        <span class="ok"><?php esc_html_e('Rankit Agent Ready block active', 'rankit-agent-ready'); ?></span>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <td class="rankagre-recap-key">
                    <span class="rankagre-recap-key-inner">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><rect width="18" height="11" x="3" y="11" rx="2"/><circle cx="12" cy="5" r="2"/><path d="M12 7v4"/></svg>
                        <?php esc_html_e('robots.txt', 'rankit-agent-ready'); ?>
                    </span>
                </td>
                <td class="rankagre-recap-val">
                    <?php if (!$robots_info['exists']) : ?>
                        <span class="ok"><?php esc_html_e('WordPress virtual (Content-Signal managed by the plugin)', 'rankit-agent-ready'); ?></span>
                    <?php elseif (!empty($robots_info['has_content_signal'])) : ?>
                        <span class="ok"><?php /* translators: %d: dynamic value injected at runtime */ printf(esc_html__('Physical file with %d Content-Signal directives', 'rankit-agent-ready'), (int) ($robots_info['signal_count'] ?? 0)); ?></span>
                    <?php else : ?>
                        <span class="warn"><?php esc_html_e('Physical file without Content-Signal', 'rankit-agent-ready'); ?></span>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <td class="rankagre-recap-key">
                    <span class="rankagre-recap-key-inner">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/></svg>
                        <?php esc_html_e('Cloudflare', 'rankit-agent-ready'); ?>
                    </span>
                </td>
                <td class="rankagre-recap-val">
                    <?php if ($is_cloudflare) : ?>
                        <span class="ok"><?php esc_html_e('Detected in front of the site', 'rankit-agent-ready'); ?></span>
                    <?php else : ?>
                        <span style="color:#787c82"><?php esc_html_e('Not detected', 'rankit-agent-ready'); ?></span>
                    <?php endif; ?>
                </td>
            </tr>
        </table>
    </div>

    <!-- ===== Ressources et accompagnement Rankit ===== -->
    <p class="rankagre-section-title"><?php esc_html_e('Resources and support', 'rankit-agent-ready'); ?></p>
    <div class="rankagre-resources-grid">
        <a href="https://www.rankit.fr/geo-markdown-content-negotiation-apache-gratuit" target="_blank" rel="noopener" class="rankagre-resource-card">
            <div class="rankagre-resource-icon">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg>
            </div>
            <div class="rankagre-resource-info">
                <p class="rankagre-resource-title"><?php esc_html_e('Full article on the method', 'rankit-agent-ready'); ?></p>
                <p class="rankagre-resource-sub"><?php esc_html_e('3 WordPress strategies to reach 100/100, by Frédéric Jézégou', 'rankit-agent-ready'); ?></p>
            </div>
            <span class="rankagre-resource-arrow">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><path d="M7 7h10v10"/><path d="M7 17 17 7"/></svg>
            </span>
        </a>

        <a href="https://www.rankit.fr/md/" target="_blank" rel="noopener" class="rankagre-resource-card">
            <div class="rankagre-resource-icon">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><path d="M13 2 3 14h9l-1 8 10-12h-9z"/></svg>
            </div>
            <div class="rankagre-resource-info">
                <p class="rankagre-resource-title"><?php esc_html_e('HTML → Markdown converter', 'rankit-agent-ready'); ?></p>
                <p class="rankagre-resource-sub"><?php esc_html_e('Quick tool to test the conversion of a page without installing the plugin', 'rankit-agent-ready'); ?></p>
            </div>
            <span class="rankagre-resource-arrow">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><path d="M7 7h10v10"/><path d="M7 17 17 7"/></svg>
            </span>
        </a>

        <a href="https://www.rankit.fr/contact" target="_blank" rel="noopener" class="rankagre-resource-card">
            <div class="rankagre-resource-icon">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
            </div>
            <div class="rankagre-resource-info">
                <p class="rankagre-resource-title"><?php esc_html_e('Tailored GEO consulting', 'rankit-agent-ready'); ?></p>
                <p class="rankagre-resource-sub"><?php esc_html_e('Audit, strategy and implementation by a senior SEO/GEO consultant', 'rankit-agent-ready'); ?></p>
            </div>
            <span class="rankagre-resource-arrow">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0"><path d="M7 7h10v10"/><path d="M7 17 17 7"/></svg>
            </span>
        </a>
    </div>

    <!-- ===== Bloc Analytics IA (graphiques Chart.js) ===== -->
    <?php if (function_exists(__NAMESPACE__ . '\\render_analytics_block')) : ?>
        <?php render_analytics_block(); ?>
    <?php endif; ?>

    <!-- ===== v0.9.911 : Bloc Crawlers SEO (opt-in) ===== -->
    <?php if (function_exists(__NAMESPACE__ . '\\render_seo_analytics_block')) : ?>
        <?php render_seo_analytics_block(); ?>
    <?php endif; ?>

    <!-- ===== v0.9.949 : Audit Agent Readiness (Cloudflare isitagentready.com) ===== -->
    <?php if (function_exists(__NAMESPACE__ . '\\render_audit_section')) : ?>
        <?php render_audit_section(); ?>
    <?php endif; ?>

    <!-- ===== Soutenir le plugin (donate + review) ===== -->
    <div class="rankagre-support-block">
        <div class="rankagre-support-head">
            <div class="rankagre-support-icon">
                <?php echo wp_kses(\RankitAgentReady\icon('coffee', ['size' => 22]), \RankitAgentReady\kses_svg()); ?>
            </div>
            <div>
                <h3 class="rankagre-support-title"><?php esc_html_e('Support the plugin', 'rankit-agent-ready'); ?></h3>
                <p class="rankagre-support-subtitle"><?php esc_html_e('Rankit Agent Ready is 100% free and open source. No Pro upgrade to buy, no ads in the admin.', 'rankit-agent-ready'); ?></p>
            </div>
        </div>
        <p class="rankagre-support-body">
            <?php esc_html_e('If you find the plugin useful, there are several ways you can support its development.', 'rankit-agent-ready'); ?>
        </p>
        <div class="rankagre-support-actions">
            <a href="<?php echo esc_url(defined('RANKAGRE_DONATE_URL') ? RANKAGRE_DONATE_URL : 'https://wp-agent-ready.com/donate'); ?>" target="_blank" rel="noopener" class="rankagre-support-btn rankagre-support-btn-primary">
                <?php echo wp_kses(\RankitAgentReady\icon('coffee', ['size' => 14]), \RankitAgentReady\kses_svg()); ?>
                <?php esc_html_e('Support us', 'rankit-agent-ready'); ?>
                <svg xmlns="http://www.w3.org/2000/svg" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:11px;height:11px;flex-shrink:0;opacity:0.7"><path d="M7 17 17 7"/><path d="M7 7h10v10"/></svg>
            </a>
            <a href="https://wordpress.org/support/plugin/rankit-agent-ready/reviews/#new-post" target="_blank" rel="noopener" class="rankagre-support-btn rankagre-support-btn-secondary">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;flex-shrink:0"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
                <?php esc_html_e('Leave a 5-star review', 'rankit-agent-ready'); ?>
            </a>
            <a href="https://wp-agent-ready.com" target="_blank" rel="noopener" class="rankagre-support-btn rankagre-support-btn-tertiary">
                <?php esc_html_e('Full documentation', 'rankit-agent-ready'); ?>
            </a>
        </div>
        <p class="rankagre-support-footnote">
            <?php esc_html_e('A 5-star review on WordPress.org goes a long way toward spreading the word about the plugin. It\'s free and takes 2 minutes.', 'rankit-agent-ready'); ?>
        </p>
    </div>

    <p style="margin-top:14px;font-size:11px;color:#787c82;font-style:italic">
        <?php esc_html_e('Plugin developed by Frédéric Jézégou, Rankit.fr (senior SEO/GEO consultant, Pornichet, France).', 'rankit-agent-ready'); ?>
    </p>

    <?php
}

/**
 * Calcule la checklist de readiness (10 étapes critiques pour un site agent-ready).
 *
 * Pour chaque étape, retourne :
 *   - id: identifiant unique
 *   - label: libellé visible
 *   - done: bool
 *   - critical: bool (true = manquer cette étape pénalise vraiment le score)
 *   - action_url: URL pour effectuer l'action manquante (ou null si déjà faite)
 *   - action_label: libellé du bouton d'action
 *   - tab: onglet où aller pour finir cette étape (#dashboard, #config, #cache, #discovery, #tools)
 *
 * Retourne aussi un résumé : total, done, percent, level.
 */

/**
 * ============================================================================
 *  RENDER : Onglet OBSERVATOIRE (v0.9.986)
 * ============================================================================
 *
 * Affiche le panel de l'onglet "Observatoire" dans la page de réglages.
 * Deux états distincts selon que l'utilisateur est contributeur ou non :
 *
 *   - État NON-MEMBRE (community_stats_enabled = 0) :
 *       Hero vitrine + preview cards démontrant la valeur + zone d'activation
 *       (couplée au tracking analytics local) + bloc confiance.
 *
 *   - État MEMBRE (community_stats_enabled = 1) :
 *       Hero participation valorisé + "quoi de neuf cette semaine" + carte
 *       d'identité IA + tableau comparatif "vous vs communauté".
 *
 * Données mockées (Option A validée) : les comparaisons "vous vs communauté"
 * (médianes, percentiles, bots émergents) utilisent des valeurs d'exemple
 * tant que aggregate.php côté serveur n'expose pas ces champs dans
 * current.json. Disclaimer discret signalé dans le bloc concerné.
 *
 * Sécurité : aucune entrée utilisateur n'est traitée ici (lecture seule
 * depuis l'option RANKAGRE_OPTION_KEY). Tout le rendu est échappé via
 * esc_html_e() / esc_attr() / wp_kses(). Pas de nonces nécessaires
 * puisque pas de formulaire submit.
 *
 * @since 0.9.986
 * @param array $settings Configuration courante du plugin
 * @return void
 */
function render_observatory_panel(array $settings): void
{
    $tracking_active = !empty($settings['analytics_enabled']);
    $community_on    = !empty($settings['community_stats_enabled']);
    $category_hint   = (string) ($settings['community_category_hint'] ?? '');

    // Chiffres publics de l'observatoire (lus depuis transient mis à jour
    // périodiquement par cron qui fetch wp-agent-ready.com/data/current.json)
    $public_stats = get_transient('rankagre_observatory_public_stats');
    $contributors = is_array($public_stats) && isset($public_stats['total_sites'])
        ? (int) $public_stats['total_sites']
        : 5;
    $total_hits = is_array($public_stats) && isset($public_stats['total_hits'])
        ? (int) $public_stats['total_hits']
        : 255;
    $active_bots = is_array($public_stats) && isset($public_stats['active_bots'])
        ? (int) $public_stats['active_bots']
        : 10;

    // Marquer la visite : reset du badge "nouveautés"
    delete_transient('rankagre_observatory_badge_count');
    update_option('rankagre_observatory_last_visit', time(), false);

    if ($community_on) {
        render_observatory_panel_member($settings, $contributors, $total_hits, $active_bots);
    } else {
        render_observatory_panel_nonmember($settings, $tracking_active, $contributors, $total_hits, $active_bots);
    }
}

/**
 * Rendu de l'onglet Observatoire pour un site NON-CONTRIBUTEUR.
 * Vitrine + démonstration de valeur + redirection vers activation.
 *
 * @since 0.9.986
 * @internal Helper de render_observatory_panel()
 */
function render_observatory_panel_nonmember(
    array $settings,
    bool $tracking_active,
    int $contributors,
    int $total_hits,
    int $active_bots
): void {
    ?>

    <!-- Hero vitrine -->
    <section class="obs-hero-public">
        <div class="obs-hero-icon">
            <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m10.065 12.493-6.18 1.318a.934.934 0 0 1-1.108-.702l-.537-2.15a1.07 1.07 0 0 1 .691-1.265l13.504-4.44"/><path d="m13.56 11.747 4.332-.924"/><path d="m16 21-3.105-6.21"/><path d="M16.485 5.94a2 2 0 0 1 1.455-2.425l1.09-.272a1 1 0 0 1 1.212.727l1.515 6.06a1 1 0 0 1-.727 1.213l-1.09.272a2 2 0 0 1-2.425-1.455z"/><path d="m6.158 8.633 1.114 4.456"/><path d="m8 21 3.105-6.21"/><circle cx="12" cy="13" r="2"/></svg>
        </div>
        <div class="obs-hero-body">
            <h2>
                <?php
                printf(
                    wp_kses(
                        /* translators: 1: site count, 2: total hits, 3: active bots count */
                        __('This week, the observatory is tracking <strong>%1$d contributing sites</strong>, <strong>%2$d AI hits</strong> and <strong>%3$d active bots</strong>.', 'rankit-agent-ready'),
                        ['strong' => []]
                    ),
                    absint($contributors),
                    absint($total_hits),
                    absint($active_bots)
                );
                ?>
            </h2>
            <p><?php esc_html_e('An independent, community-driven and 100% transparent project. Your data stays yours: you choose whether to share, and what.', 'rankit-agent-ready'); ?></p>
            <div class="obs-hero-meta">
                <span>
                    <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align:-2px;margin-right:3px"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    <?php
                    /* translators: %s: date when observatory was last updated */
                    echo esc_html(sprintf(__('Updated %s', 'rankit-agent-ready'), date_i18n('j F Y')));
                    ?>
                </span>
                <span>
                    <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align:-2px;margin-right:3px"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
                    <a href="https://wp-agent-ready.com/dashboard" target="_blank" rel="noopener"><?php esc_html_e('View the public dashboard', 'rankit-agent-ready'); ?></a>
                </span>
            </div>
        </div>
        <?php
        /* v0.9.994 : toggle "Activer le partage" dans le hero non-membre.
           Remplace les anciens boutons CTA qui redirigeaient vers Configuration.
           
           Pattern symétrique au toggle de désactivation du hero membre :
            - hero membre = toggle ON, clic = désactive (en un clic)
            - hero non-membre = toggle OFF, clic = active (en un clic)
           
           Le couplage strict v0.9.986 (community → exige analytics) est géré
           côté serveur dans le handler PHP : si tracking inactif, on l'active
           aussi automatiquement. Un texte d'info sous le toggle prévient
           l'utilisateur dans ce cas.
           
           Notice de bienvenue après activation pour expliquer la valeur
           reçue : "Bienvenue ! Première contribution d'ici 24h, vos insights
           communautaires apparaîtront ici dès le prochain cycle d'agrégation." */
        $enable_share_url = wp_nonce_url(
            admin_url('admin.php?page=rankit-agent-ready&action=rankagre_enable_community_sharing&tab=observatory'),
            'rankagre_enable_community_sharing'
        );
        ?>
        <a href="<?php echo esc_url($enable_share_url); ?>"
           class="obs-share-row obs-share-row--inactive"
           role="button"
           aria-label="<?php esc_attr_e('Enable observatory sharing', 'rankit-agent-ready'); ?>">
            <span class="obs-share-row-icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 9.9-1"/></svg>
            </span>
            <span class="obs-share-row-badge"><?php esc_html_e('INACTIVE', 'rankit-agent-ready'); ?></span>
            <span class="obs-share-row-label"><?php esc_html_e('Enable sharing with the community', 'rankit-agent-ready'); ?></span>
            <?php if (!$tracking_active) : ?>
                <span class="obs-share-row-hint" title="<?php esc_attr_e('Sharing with the community requires local AI bot tracking. Both will be enabled at the same time.', 'rankit-agent-ready'); ?>">
                    <?php esc_html_e('+ local tracking', 'rankit-agent-ready'); ?>
                </span>
            <?php endif; ?>
        </a>
    </section>

    <!-- Preview cards : ce que les membres voient -->
    <h2 class="obs-section-title">
        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
        <?php esc_html_e('What you will see as a contributor', 'rankit-agent-ready'); ?>
    </h2>

    <div class="obs-preview-grid">
        <article class="obs-preview-card">
            <div class="obs-preview-icon">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="22 7 13.5 15.5 8.5 10.5 2 17"/><polyline points="16 7 22 7 22 13"/></svg>
            </div>
            <h3><?php esc_html_e('How you compare to the community', 'rankit-agent-ready'); ?></h3>
            <p><?php esc_html_e('How many AI hits do you get compared to other sites in your category? Are you above the median?', 'rankit-agent-ready'); ?></p>
            <div class="obs-preview-example">
                <?php
                echo wp_kses(
                    __('Example: <strong>“Your site receives 148 AI hits, which puts you in the top 25% of contributing personal blogs.”</strong>', 'rankit-agent-ready'),
                    ['strong' => []]
                );
                ?>
            </div>
        </article>

        <article class="obs-preview-card">
            <div class="obs-preview-icon">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            </div>
            <h3><?php esc_html_e('Emerging bots you are missing', 'rankit-agent-ready'); ?></h3>
            <p><?php esc_html_e('When a new AI bot starts crawling the community, you get notified — even if it hasn\'t found your site yet.', 'rankit-agent-ready'); ?></p>
            <div class="obs-preview-example">
                <?php
                echo wp_kses(
                    __('Example: <strong>“Grok started crawling 3 community sites this week. Not yours yet.”</strong>', 'rankit-agent-ready'),
                    ['strong' => []]
                );
                ?>
            </div>
        </article>

        <article class="obs-preview-card">
            <div class="obs-preview-icon">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="M12 8v4"/><path d="M12 16h.01"/></svg>
            </div>
            <h3><?php esc_html_e('Unintentional blocks detected', 'rankit-agent-ready'); ?></h3>
            <p><?php esc_html_e('If your server, Cloudflare or another plugin is blocking an AI bot without your knowledge, our HTTP probe detects it.', 'rankit-agent-ready'); ?></p>
            <div class="obs-preview-example">
                <?php
                echo wp_kses(
                    __('Example: <strong>“Your server returns 403 to ChatGPT-User even though you haven\'t configured that in the plugin.”</strong>', 'rankit-agent-ready'),
                    ['strong' => []]
                );
                ?>
            </div>
        </article>
    </div>

    <!-- Bloc confiance -->
    <div class="obs-trust">
        <h3>
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="color:#007a39"><rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
            <?php esc_html_e('Why you can trust us', 'rankit-agent-ready'); ?>
        </h3>
        <ul>
            <li><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg> <?php esc_html_e('Full source code available: you can audit the exact payload in contribute.php', 'rankit-agent-ready'); ?></li>
            <li><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg> <?php esc_html_e('GDPR compliant: no personal data ever leaves your server', 'rankit-agent-ready'); ?></li>
            <li><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg> <?php esc_html_e('Can be disabled at any time, with no impact on the plugin', 'rankit-agent-ready'); ?></li>
            <li><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg> <?php esc_html_e('Your data is used only for the public, anonymous observatory', 'rankit-agent-ready'); ?></li>
            <li><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg> <?php esc_html_e('No individual tracking, no reselling, no advertising, ever', 'rankit-agent-ready'); ?></li>
            <li><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg> <?php esc_html_e('6-day server rate limit: at most 1 submission per week', 'rankit-agent-ready'); ?></li>
        </ul>
    </div>
    <?php
}

/**
 * Rendu de l'onglet Observatoire pour un site CONTRIBUTEUR ACTIF.
 * Hero participation valorisé + quoi de neuf + carte d'identité + tableau bots.
 *
 * @since 0.9.986
 * @internal Helper de render_observatory_panel()
 */
function render_observatory_panel_member(
    array $settings,
    int $contributors,
    int $total_hits,
    int $active_bots
): void {
    $category_hint = (string) ($settings['community_category_hint'] ?? '');
    $last_send     = get_option('rankagre_community_last_send', null);
    $last_send_ts  = is_array($last_send) ? (int) ($last_send['timestamp'] ?? 0) : 0;
    $last_send_ago = $last_send_ts > 0 ? human_time_diff($last_send_ts, current_time('U', true)) : __('never', 'rankit-agent-ready');
    ?>

    <!-- Hero participation -->
    <section class="obs-hero-member">
        <div class="obs-hero-member-icon">
            <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        </div>
        <div>
            <h2><?php esc_html_e('You contribute to the observatory', 'rankit-agent-ready'); ?></h2>
            <p>
                <?php
                printf(
                    wp_kses(
                        /* translators: %1$d: contributors count, %2$s: last send time ago */
                        __('Thanks to you and <strong>%1$d other sites</strong>, these comparisons exist. <em>The bigger the community, the more reliable the numbers: spread the word.</em> Last submission: %2$s ago.', 'rankit-agent-ready'),
                        ['strong' => [], 'em' => []]
                    ),
                    absint(max(0, $contributors - 1)),
                    esc_html($last_send_ago)
                );
                ?>
            </p>
        </div>
        <?php
        /* v0.9.992 : toggle "Partage actif" + lien Détails.
           Le toggle désactive UNIQUEMENT community_stats_enabled (partage),
           pas analytics_enabled (tracking local). Cohérent avec le couplage
           v0.9.986 : décocher le partage ne touche pas au tracking, seul
           décocher le tracking force la désactivation du partage.
           Confirmation native via window.confirm() en JS. */
        $disable_share_url = wp_nonce_url(
            admin_url('admin.php?page=rankit-agent-ready&action=rankagre_disable_community_sharing&tab=observatory'),
            'rankagre_disable_community_sharing'
        );
        ?>
        <div class="obs-share-row-wrapper">
            <a href="<?php echo esc_url($disable_share_url); ?>"
               class="obs-share-row obs-share-row--active"
               role="button"
               aria-label="<?php esc_attr_e('Disable observatory sharing', 'rankit-agent-ready'); ?>">
                <span class="obs-share-row-icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                </span>
                <span class="obs-share-row-badge"><?php esc_html_e('ACTIVE', 'rankit-agent-ready'); ?></span>
                <span class="obs-share-row-label"><?php esc_html_e('You contribute to the observatory', 'rankit-agent-ready'); ?></span>
            </a>
            <a href="#rankagre-tab-config" class="obs-share-row-details" data-rankagre-goto-tab="config">
                <?php esc_html_e('Details', 'rankit-agent-ready'); ?>
            </a>
        </div>
    </section>

    <!-- Quoi de neuf -->
    <section class="obs-news-card">
        <div class="obs-news-label">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 3-1.912 5.813a2 2 0 0 1-1.275 1.275L3 12l5.813 1.912a2 2 0 0 1 1.275 1.275L12 21l1.912-5.813a2 2 0 0 1 1.275-1.275L21 12l-5.813-1.912a2 2 0 0 1-1.275-1.275L12 3Z"/></svg>
            <?php esc_html_e('This week in the observatory', 'rankit-agent-ready'); ?>
        </div>
        <h2 class="obs-news-title"><?php esc_html_e('Comparative data being calibrated', 'rankit-agent-ready'); ?></h2>
        <p class="obs-news-detail"><?php esc_html_e('The "you vs. community" insights will refine automatically as more sites in your category join the observatory. No action needed on your part.', 'rankit-agent-ready'); ?></p>
    </section>

    <!-- Carte d'identité IA -->
    <section class="obs-card">
        <header class="obs-card-header">
            <h2 class="obs-card-title">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m10.065 12.493-6.18 1.318a.934.934 0 0 1-1.108-.702l-.537-2.15a1.07 1.07 0 0 1 .691-1.265l13.504-4.44"/><circle cx="12" cy="13" r="2"/></svg>
                <?php esc_html_e('Your site and AI', 'rankit-agent-ready'); ?>
            </h2>
        </header>
        <div class="obs-card-body">
            <p class="obs-signature">
                <em><?php esc_html_e('“A contributing site of the Rankit Agent Ready observatory. Your personal stats will gradually enrich this ID card as community aggregates are calibrated.”', 'rankit-agent-ready'); ?></em>
            </p>
            <p class="obs-mock-notice"><?php esc_html_e('Preview: the values below will be calculated from your real data and your category\'s data at the next aggregation cycle.', 'rankit-agent-ready'); ?></p>
            <div class="obs-kpi-row" style="margin-top:10px">
                <div class="obs-kpi positive">
                    <div class="obs-kpi-icon"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="22 7 13.5 15.5 8.5 10.5 2 17"/><polyline points="16 7 22 7 22 13"/></svg></div>
                    <div class="obs-kpi-value"><?php esc_html_e('To be calibrated', 'rankit-agent-ready'); ?></div>
                    <div class="obs-kpi-label"><?php esc_html_e('Your AI volume vs. median', 'rankit-agent-ready'); ?></div>
                </div>
                <div class="obs-kpi">
                    <div class="obs-kpi-icon"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/></svg></div>
                    <div class="obs-kpi-value">—</div>
                    <div class="obs-kpi-label"><?php esc_html_e('Intentionally blocked bots', 'rankit-agent-ready'); ?></div>
                </div>
                <div class="obs-kpi warning">
                    <div class="obs-kpi-icon"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="M12 8v4"/><path d="M12 16h.01"/></svg></div>
                    <div class="obs-kpi-value">—</div>
                    <div class="obs-kpi-label"><?php esc_html_e('Unintentionally blocked bots', 'rankit-agent-ready'); ?></div>
                </div>
                <div class="obs-kpi">
                    <div class="obs-kpi-icon"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"/><path d="M2 12h20"/></svg></div>
                    <div class="obs-kpi-value"><?php echo esc_html((string) $contributors); ?></div>
                    <div class="obs-kpi-label"><?php esc_html_e('Total contributing sites', 'rankit-agent-ready'); ?></div>
                </div>
            </div>
        </div>
    </section>

    <!-- Tableau bots (placeholder data) -->
    <section class="obs-card">
        <header class="obs-card-header">
            <h2 class="obs-card-title">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 8V4H8"/><rect width="16" height="12" x="4" y="8" rx="2"/><path d="M2 14h2"/><path d="M20 14h2"/><path d="M15 13v2"/><path d="M9 13v2"/></svg>
                <?php esc_html_e('AI bots · you and the community', 'rankit-agent-ready'); ?>
            </h2>
            <p class="obs-mock-notice" style="margin:0 0 0 22px">
                <?php esc_html_e('Preview: the “Community median” column will be filled in at the next aggregation cycle.', 'rankit-agent-ready'); ?>
            </p>
        </header>
        <table class="obs-bots">
            <thead>
                <tr>
                    <th><?php esc_html_e('Bot', 'rankit-agent-ready'); ?></th>
                    <th class="num"><?php esc_html_e('You', 'rankit-agent-ready'); ?></th>
                    <th class="num"><?php esc_html_e('Median', 'rankit-agent-ready'); ?></th>
                    <th><?php esc_html_e('Status', 'rankit-agent-ready'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php
                // Données mockées Option A : placeholders explicites, signalés par —
                $mock_bots = [
                    ['name' => 'ClaudeBot',         'you' => '—', 'median' => '—'],
                    ['name' => 'GPTBot',            'you' => '—', 'median' => '—'],
                    ['name' => 'ChatGPT-User',      'you' => '—', 'median' => '—'],
                    ['name' => 'PerplexityBot',     'you' => '—', 'median' => '—'],
                    ['name' => 'Meta-ExternalAgent','you' => '—', 'median' => '—'],
                ];
                foreach ($mock_bots as $bot) :
                    ?>
                    <tr>
                        <td><?php echo esc_html($bot['name']); ?></td>
                        <td class="num"><?php echo esc_html($bot['you']); ?></td>
                        <td class="num"><?php echo esc_html($bot['median']); ?></td>
                        <td>
                            <span class="obs-status active">
                                <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                                <?php esc_html_e('To be calibrated', 'rankit-agent-ready'); ?>
                            </span>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <p style="margin-top:20px;color:#646970;font-size:12px;font-style:italic">
        <?php
        printf(
            /* translators: %s: link to dashboard */
            esc_html__('To view the full community dashboard: %s', 'rankit-agent-ready'),
            '<a href="https://wp-agent-ready.com/dashboard" target="_blank" rel="noopener" style="color:#2271b1">wp-agent-ready.com/dashboard ↗</a>'
        );
        ?>
    </p>
    <?php
}

function compute_readiness_checklist(array $settings): array
{
    $items = [];

    /* v0.9.989 : PRÉREQUIS ABSOLU — site indexable.
       Si blog_public = 0, WordPress ajoute noindex partout et bloque
       robots.txt + sitemaps. Tout le reste du plugin est inutile dans
       ce cas. Cette entrée doit être visible AVANT les autres : c'est
       le premier truc à vérifier. */
    $is_indexable = (int) get_option('blog_public', 1) === 1;
    $items[] = [
        'id' => 'site_indexable',
        'label' => __('Site indexable by search engines and AI', 'rankit-agent-ready'),
        'done' => $is_indexable,
        'critical' => true,
        'tab' => 'config',
        'action_label' => __('Settings → Reading', 'rankit-agent-ready'),
        'action_url' => $is_indexable ? null : admin_url('options-reading.php'),
    ];

    /* v0.9.990 : 2e PRÉREQUIS — pas en mode maintenance.
       Si le site est en mode maintenance (fichier .maintenance core OU plugin
       de maintenance tiers actif avec mode ON), les bots IA voient soit un 503
       soit une landing page de remplacement. Dans les deux cas, le contenu
       réel n'est pas accessible. */
    $maint_state = rankagre_detect_maintenance_state();
    $no_maintenance = ($maint_state === null);
    $maint_action_url = null;
    $maint_action_label = __('Exit maintenance mode', 'rankit-agent-ready');
    if (!$no_maintenance) {
        if ($maint_state['type'] === 'core') {
            $maint_action_label = __('Delete .maintenance via FTP', 'rankit-agent-ready');
            $maint_action_url = null; // pas d'URL admin pour gérer ça
        } else {
            $maint_action_label = __('Plugins list', 'rankit-agent-ready');
            $maint_action_url = admin_url('plugins.php');
        }
    }
    $items[] = [
        'id' => 'no_maintenance_mode',
        'label' => __('Site not in maintenance mode', 'rankit-agent-ready'),
        'done' => $no_maintenance,
        'critical' => true,
        'tab' => 'config',
        'action_label' => $maint_action_label,
        'action_url' => $maint_action_url,
    ];

    /* v0.9.991 : 3e PRÉREQUIS — pas de noindex injecté sur la homepage.
       Sonde HTTP qui regarde ce que voient vraiment les bots IA et moteurs.
       Couvre tous les cas restants : plugins SEO mal configurés, thèmes
       custom avec meta robots noindex dans header.php, mu-plugins, etc.
       La sonde est cachée 6h donc pas de pénalité perf à l'usage. */
    $noindex_check = rankagre_detect_homepage_noindex();
    if ($noindex_check === null) {
        // Sonde impossible (loopback désactivé, etc.) ou skippée car autre alerte active
        // On affiche l'item comme "done" pour ne pas créer de faux négatif
        $items[] = [
            'id' => 'no_homepage_noindex',
            'label' => __('No noindex on the homepage', 'rankit-agent-ready'),
            'done' => true,
            'critical' => true,
            'tab' => 'config',
            'action_label' => __('Probe not applicable', 'rankit-agent-ready'),
        ];
    } else {
        $no_noindex = !$noindex_check['detected'];
        $items[] = [
            'id' => 'no_homepage_noindex',
            'label' => __('No noindex on the homepage', 'rankit-agent-ready'),
            'done' => $no_noindex,
            'critical' => true,
            'tab' => 'config',
            'action_label' => __('Identify the noindex source', 'rankit-agent-ready'),
        ];
    }

    // === Configuration de base (3 étapes) ===
    $items[] = [
        'id' => 'detect_user_agent',
        'label' => __('Automatic AI User-Agent detection', 'rankit-agent-ready'),
        'done' => !empty($settings['detect_by_user_agent']),
        'critical' => true,
        'tab' => 'config',
        'action_label' => __('Enable in Configuration', 'rankit-agent-ready'),
    ];

    $items[] = [
        'id' => 'md_urls',
        'label' => __('Clean .md URLs enabled', 'rankit-agent-ready'),
        'done' => !empty($settings['md_url_enabled']),
        'critical' => true,
        'tab' => 'config',
        'action_label' => __('Enable in Configuration', 'rankit-agent-ready'),
    ];

    /* v0.9.978 : l'item "Génération statique des .md activée" a été retiré
       de la checklist car redondant avec "Fichiers .md générés (X sur Y)" qui
       mesure le résultat opérationnel. Le toggle static_generation reste actif
       dans Settings et est toujours activé par défaut + par le wizard "Apply
       Recos" (ligne ~12219) — il ne disparaît pas de la config, juste du
       décompte visible de la checklist. Passage de 11 à 10 étapes. */

    // === Cache & génération .md (2 étapes restantes) ===
    /* v0.9.156 : même fix que render_dashboard_panel() ci-dessus. On compte
       les .md filtrés par post_type pour ne pas inclure index.md et les
       archives category-/tag-/author-, qui faisaient dépasser le total. */
    $allowed_types_md = apply_filters('rankagre_post_types', ['post', 'page']);
    $md_stats = md_generation_stats($allowed_types_md);
    $md_count = $md_stats['generated'];
    $total_posts = $md_stats['eligible'];
    $all_md_generated = ($total_posts > 0 && $md_count >= $total_posts) || $total_posts === 0;

    $items[] = [
        'id' => 'md_files_generated',
        'label' => $total_posts > 0
            /* translators: %d: dynamic value injected at runtime */
            ? sprintf(__('.md files generated (%1$d of %2$d items)', 'rankit-agent-ready'), $md_count, $total_posts)
            : __('.md files generated', 'rankit-agent-ready'),
        'done' => $all_md_generated,
        'critical' => true,
        'tab' => 'cache',
        'action_label' => __('Regenerate in Cache &amp; Static', 'rankit-agent-ready'),
    ];

    // Détection plugins de cache critiques
    $active_critical_caches = [];
    if (defined('WPFC_MAIN_PATH') || class_exists('\\WpFastestCache')) $active_critical_caches[] = 'WP Fastest Cache';
    if (defined('WP_ROCKET_VERSION')) $active_critical_caches[] = 'WP Rocket';
    if (defined('WPCACHEHOME')) $active_critical_caches[] = 'WP Super Cache';
    if (defined('W3TC')) $active_critical_caches[] = 'W3 Total Cache';

    $htaccess_path = rankagre_root_path('.htaccess');
    $htaccess_has_block = false;
    if (file_exists($htaccess_path) && is_readable($htaccess_path)) {
        $content = safe_read_file($htaccess_path);
        // v0.9.139 : détection précise via rankagre_htaccess_has_main_block().
        $htaccess_has_block = $content !== null
            && function_exists('\\RankitAgentReady\\rankagre_htaccess_has_main_block')
            && \RankitAgentReady\rankagre_htaccess_has_main_block($content);
    }

    if (!empty($active_critical_caches)) {
        $items[] = [
            'id' => 'htaccess_injected',
            'label' => sprintf(
                /* translators: %s: dynamic value injected at runtime */
                __('.htaccess rules injected (critical cache detected: %s)', 'rankit-agent-ready'),
                implode(', ', $active_critical_caches)
            ),
            'done' => $htaccess_has_block,
            'critical' => true,
            'tab' => 'cache',
            'action_label' => __('Inject in Cache &amp; Static', 'rankit-agent-ready'),
            'action_url' => wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_inject_htaccess'), 'rankagre_inject_htaccess'),
        ];
    } else {
        // Pas de cache critique : bloc .htaccess optionnel mais utile pour MIME .md
        $items[] = [
            'id' => 'htaccess_injected_optional',
            'label' => __('.htaccess rules injected (.md MIME type, recommended)', 'rankit-agent-ready'),
            'done' => $htaccess_has_block,
            'critical' => false,
            'tab' => 'cache',
            'action_label' => __('Inject (recommended)', 'rankit-agent-ready'),
            'action_url' => wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_inject_htaccess'), 'rankagre_inject_htaccess'),
        ];
    }

    // === Découverte IA (4 étapes) ===
    $robots_info = function_exists(__NAMESPACE__ . '\\detect_physical_robots_txt')
        ? detect_physical_robots_txt()
        : ['exists' => false, 'has_content_signal' => false];

    // 3 cas possibles :
    //  1) Fichier physique absent → WordPress sert un robots.txt virtuel auquel le
    //     plugin a déjà injecté Content-Signal via le filtre `robots_txt`. OK.
    //  2) Fichier physique présent ET enrichi avec Content-Signal → OK.
    //  3) Fichier physique présent SANS Content-Signal → Apache sert le fichier
    //     physique avant que WordPress ne soit chargé, donc le filtre virtuel ne
    //     fonctionne pas. Il faut enrichir le fichier physique manuellement.
    $robots_ok = !$robots_info['exists'] || !empty($robots_info['has_content_signal']);

    if ($robots_ok) {
        // Cas 1 ou 2 : tout va bien
        $robots_label = __('robots.txt enriched with Content-Signal', 'rankit-agent-ready');
    } else {
        // Cas 3 : libellé explicite expliquant le problème
        $robots_label = __('Physical robots.txt present but without Content-Signal', 'rankit-agent-ready');
    }

    $items[] = [
        'id' => 'robots_content_signal',
        'label' => $robots_label,
        'done' => $robots_ok,
        'critical' => true,
        'tab' => 'discovery',
        'action_label' => __('See the content to copy', 'rankit-agent-ready'),
        'action_url' => $robots_info['exists']
            ? admin_url('admin.php?page=rankit-agent-ready#rankagre-physical-robots')
            : null,
    ];

    $items[] = [
        'id' => 'feed_markdown',
        'label' => __('Markdown feed /feed/markdown/ enabled', 'rankit-agent-ready'),
        'done' => !empty($settings['markdown_feed_enabled'] ?? 1),
        'critical' => false,
        'tab' => 'discovery',
        'action_label' => __('Enable in AI Discovery', 'rankit-agent-ready'),
    ];

    $items[] = [
        'id' => 'llms_txt',
        // v0.9.98 : on ajoute "(par défaut)" quand l'option est activée pour
        // signaler à l'utilisateur que cette feature est activée par défaut
        // sans action de sa part. Cohérent avec le label dans Découverte IA
        // qui affiche aussi "(activé par défaut)" sur la case.
        /* v1.0.0-rc37 : si /llms.txt est fourni par une autre extension
           (fichier physique Yoast SEO, module Rank Math…), on le dit au lieu
           d'afficher « activé » alors que c'est le fichier d'un tiers qui est
           servi. Le point reste coché : le site expose bien un llms.txt. */
        'label' => (function () use ($settings) {
            $owner = function_exists(__NAMESPACE__ . '\\detect_llms_txt_owner') ? detect_llms_txt_owner() : ['owner' => ''];
            if ($owner['owner'] !== '') {
                /* translators: %s: nom de l'extension ou de l'outil qui fournit le fichier */
                return sprintf(__('/llms.txt available, provided by %s (the Rankit Agent Ready one is hidden)', 'rankit-agent-ready'), $owner['label']);
            }
            return !empty($settings['llms_txt_enabled'] ?? 1)
                ? __('/llms.txt endpoint enabled (default)', 'rankit-agent-ready')
                : __('/llms.txt endpoint enabled', 'rankit-agent-ready');
        })(),
        'done' => !empty($settings['llms_txt_enabled'] ?? 1),
        'critical' => true,
        'tab' => 'discovery',
        'action_label' => __('Enable in AI Discovery', 'rankit-agent-ready'),
    ];

    $items[] = [
        'id' => 'web_bot_auth',
        'label' => __('Web Bot Auth directory (/.well-known/...)', 'rankit-agent-ready'),
        'done' => apply_filters('rankagre_web_bot_auth_enabled', true),
        'critical' => true,
        'tab' => 'discovery',
        'action_label' => __('Enable in AI Discovery', 'rankit-agent-ready'),
    ];

    // === Robots.txt directives AI rules (1 étape) ===
    $items[] = [
        'id' => 'robots_ai_rules',
        'label' => __('robots.txt lists AI User-Agents', 'rankit-agent-ready'),
        'done' => !empty($settings['extend_robots_txt']),
        'critical' => true,
        'tab' => 'discovery',
        'action_label' => __('Enable in AI Discovery', 'rankit-agent-ready'),
    ];

    // === Sitemap (1 étape) ===
    // On ne teste PAS via wp_remote_head (loopback foireux sur o2switch et autres mutualisés).
    // À la place : on vérifie la présence d'au moins une source de sitemap fiable :
    //   - Sitemap physique sitemap.xml ou sitemap_index.xml à la racine
    //   - Plugin SEO majeur actif (Yoast, Rank Math, AIOSEO, SEOPress)
    //   - Sitemap natif WordPress (5.5+)
    $sitemap_ok = false;
    if (file_exists(rankagre_root_path('sitemap.xml')) || file_exists(rankagre_root_path('sitemap_index.xml'))) {
        $sitemap_ok = true;
    } elseif (defined('WPSEO_VERSION') || defined('RANK_MATH_VERSION') || defined('AIOSEO_VERSION') || defined('SEOPRESS_VERSION')) {
        $sitemap_ok = true;
    } elseif (function_exists('get_sitemap_url') && wp_sitemaps_get_server() && wp_sitemaps_get_server()->sitemaps_enabled()) {
        $sitemap_ok = true;
    }

    $items[] = [
        'id' => 'sitemap',
        'label' => __('XML sitemap accessible', 'rankit-agent-ready'),
        'done' => $sitemap_ok,
        'critical' => false,
        'tab' => 'tools',
        'action_label' => __('Check: the sitemap is handled by WordPress or an SEO plugin', 'rankit-agent-ready'),
    ];

    /* v0.9.977 : la 12ème étape "Audit officiel isitagentready.com lancé" a été
       retirée pour ne pas dépendre d'un service externe Cloudflare (changements
       de critères, downtime, etc.). Le plugin présente désormais 11 checks
       internes qui couvrent ce qu'on contrôle réellement côté WordPress. */

    // === Calcul du résumé ===
    $total = count($items);
    $done = 0;
    $critical_done = 0;
    $critical_total = 0;
    foreach ($items as $item) {
        if ($item['done']) $done++;
        if (!empty($item['critical'])) {
            $critical_total++;
            if ($item['done']) $critical_done++;
        }
    }

    $percent = $total > 0 ? (int) round(($done / $total) * 100) : 0;

    // Niveau (couleur du chiffre + border-left) basé sur les étapes critiques
    if ($critical_done === $critical_total && $done === $total) {
        $level = 'complete';
        $level_label = __('Fully agent-native site', 'rankit-agent-ready');
        $color = '#16a34a';
    } elseif ($critical_done === $critical_total) {
        $level = 'good';
        $level_label = __('All critical steps completed', 'rankit-agent-ready');
        $color = '#16a34a';
    } elseif ($critical_done >= $critical_total * 0.75) {
        $level = 'warn';
        $level_label = __('Partial configuration, critical steps remaining', 'rankit-agent-ready');
        $color = '#d97706';
    } else {
        $level = 'todo';
        $level_label = __('Initial configuration to complete', 'rankit-agent-ready');
        $color = '#dc2626';
    }

    // Couleur de la barre de progression : vraie progression rouge → vert
    // Paliers calibrés pour donner un signal visuel encourageant : à 75%+ on est déjà
    // dans le vert (pas encore plein, mais clairement « presque arrivé »).
    if ($percent >= 100) {
        $bar_color = '#16a34a'; // Vert plein (mission accomplie)
    } elseif ($percent >= 90) {
        $bar_color = '#22c55e'; // Vert moyen (dernière ligne droite)
    } elseif ($percent >= 75) {
        $bar_color = '#65a30d'; // Vert lime (3/4 fait, on touche au but)
    } elseif ($percent >= 60) {
        $bar_color = '#ca8a04'; // Ambre (à mi-chemin de la fin)
    } elseif ($percent >= 40) {
        $bar_color = '#d97706'; // Orange (moitié)
    } elseif ($percent >= 20) {
        $bar_color = '#ea580c'; // Rouge-orange
    } else {
        $bar_color = '#dc2626'; // Rouge (début)
    }

    // v0.9.3 : suppression du calcul iar_level_num/iar_level_name.
    // Notre échelle interne 1-5 ("Bot-Hostile" → "Agent-Native") prêtait à
    // confusion avec l'échelle Cloudflare officielle sur isitagentready.com,
    // qui mesure des choses différentes (paliers stricts vs % plugin).
    // Le dashboard affiche désormais "Agent Ready" + score X/12, sans niveau.

    return [
        'items' => $items,
        'total' => $total,
        'done' => $done,
        'critical_total' => $critical_total,
        'critical_done' => $critical_done,
        'percent' => $percent,
        'level' => $level,
        'level_label' => $level_label,
        'color' => $color,
        'bar_color' => $bar_color,
    ];
}

/**
 * Estime le score agent-readiness selon les options activées.
 * Logique simplifiée mais corrélée à l'audit réel.
 */
function estimate_cloudflare_score(array $settings): array
{
    $score = 50; // Base : un site WordPress standard
    $reasons = [];

    // Service Markdown actif
    if (!empty($settings['md_url_enabled']) || !empty($settings['detect_by_user_agent'])) {
        $score += 17;
        $reasons[] = 'service Markdown actif';
    }

    // robots.txt enrichi
    if (!empty($settings['extend_robots_txt'])) {
        $score += 16;
        $reasons[] = 'robots.txt Content-Signal';
    }

    // Génération statique
    if (!empty($settings['static_generation'])) {
        $score += 8;
        $reasons[] = __('static generation', 'rankit-agent-ready');
    }

    // Vary header
    if (!empty($settings['emit_vary'])) {
        $score += 5;
        $reasons[] = 'Vary header';
    }

    // Bonus si tout est activé (Link headers + URLs .md propres)
    if (!empty($settings['md_url_enabled']) && !empty($settings['emit_vary']) && !empty($settings['extend_robots_txt'])) {
        $score += 4;
    }

    if ($score > 100) $score = 100;

    if ($score >= 100) {
        $level = 'Level 5 Agent-Native';
        $color = '#16a34a';
        $note = __('Highest possible score. Add the .htaccess block as well (shared Apache hosting).', 'rankit-agent-ready');
    } elseif ($score >= 92) {
        $level = 'Level 5';
        $color = '#16a34a';
        $note = __('Excellent. Add the .htaccess block to go further.', 'rankit-agent-ready');
    } elseif ($score >= 83) {
        $level = 'Level 4';
        $color = '#ca8a04';
        $note = __('Very good. Turn on static generation to gain points.', 'rankit-agent-ready');
    } elseif ($score >= 67) {
        $level = 'Level 3';
        $color = '#ca8a04';
        $note = __('Turn on Content-Signal in robots.txt to reach the next level.', 'rankit-agent-ready');
    } else {
        $level = 'Level 1-2';
        $color = '#dc2626';
        $note = __('Check more options to improve your score.', 'rankit-agent-ready');
    }

    return [
        'score' => $score,
        'level' => $level,
        'color' => $color,
        'note' => $note,
        'reasons' => $reasons,
    ];
}

/**
 * ============================================================================
 *  HANDLERS DES ACTIONS ADMIN (régénération, nettoyage, tests)
 * ============================================================================
 */

/**
 * One-click setup : applique toutes les recommandations en une opération.
 *
 * Scope :
 *  - Réactive toutes les options par défaut
 *  - Bloque l'indexation Google des .md (X-Robots-Tag)
 *  - Injecte les règles .htaccess
 *  - Génère le fichier index.md à la racine
 *
 * Ne génère PAS les .md de tous les articles : c'est volontaire (ça peut
 * être très long, et le bouton "Régénérer les .md (par lots de 10)" gère ça
 * proprement avec progress bar JS).
 *
 * @return array{success:bool, message:string, steps:array<string,bool>}
 */
function apply_all_recommendations(bool $preserve_user_choices = true): array
{
    $steps = [];
    $errors = [];

    // ÉTAPE 1 : Réactiver toutes les options par défaut SAUF les choix éditoriaux
    //
    // v0.9.0 : "Appliquer toutes les recommandations" ne doit PAS écraser :
    //  - bot_block_list (la liste de bots que l'utilisateur a explicitement bloqués)
    //  - content_signal_mode (la déclaration Content-Signal choisie)
    //
    // v0.9.145 : on ajoute aussi à la préservation :
    //  - bot_filter_enabled (le master switch du filtrage HTTP robots)
    //  - bot_filter_ai_blocked, bot_filter_seo_blocked, bot_filter_commercial_blocked,
    //    bot_filter_custom_patterns (les listes de patterns associées)
    //  - community_stats_enabled (opt-in observatoire communautaire)
    //  - community_category_hint (catégorie de site choisie)
    //
    // Ces réglages sont des CHOIX ÉDITORIAUX personnels (qui voulez-vous laisser
    // crawler votre site, quel signal voulez-vous émettre, voulez-vous bloquer
    // certains bots avec un 403, voulez-vous contribuer aux stats anonymes).
    // Ils ne relèvent pas de la "recommandation technique" du plugin. On préserve
    // donc les valeurs courantes.
    //
    // Exception : le wizard de premier lancement passe $preserve_user_choices=false
    // pour démarrer sur une configuration vierge (pas de bot bloqué + Citation only).
    try {
        $defaults = default_settings();
        $current  = get_option(RANKAGRE_OPTION_KEY, []);
        if (!is_array($current)) $current = [];

        // Forcer index_md_files à 0 (bloquer Google par défaut, recommandé)
        $defaults['index_md_files'] = 0;

        // v0.9.913 : refonte de la logique de préservation en whitelist inversée.
        //
        // Avant v0.9.913, on listait explicitement les clés à PRÉSERVER. Cette
        // approche ne tient pas dans le temps : chaque nouveau setting ajouté au
        // plugin doit être ajouté manuellement à la liste, sinon "Appliquer toutes
        // les recommandations" l'écrase silencieusement (bug observé sur
        // analytics_enabled, track_seo_bots, track_scraper_bots, etc.).
        //
        // Nouvelle approche : on liste explicitement les RÉGLAGES TECHNIQUES
        // (détection bots, mécanisme URLs Markdown, conversion HTML→MD, durées
        // de cache) que "Appliquer les recommandations" remet aux défauts. Tout
        // le reste — choix éditoriaux, branding, analytics, tracking, content-signal,
        // bot-blocking, community, RGPD — est PRÉSERVÉ par défaut.
        //
        // Conséquence : tout nouveau setting ajouté au plugin est protégé par
        // défaut. Pour qu'il soit considéré "technique recommandé", il faut
        // l'ajouter explicitement à $technical_recommended_keys ci-dessous.
        //
        // Exception : le wizard de premier lancement passe $preserve_user_choices=false
        // pour démarrer sur une configuration vierge (tout écrasé).
        if ($preserve_user_choices) {
            $technical_recommended_keys = [
                // Détection bots IA
                'detect_by_user_agent', 'strict_accept',

                // Mécanisme URLs Markdown (techniques pures)
                'md_url_enabled', 'cache_md_urls', 'emit_vary',

                // Génération statique (mécanisme technique)
                'static_generation',

                // robots.txt (recommandation : enrichir avec Content-Signal + Disallow)
                'extend_robots_txt',

                // Conversion HTML → Markdown (paramètres techniques de conversion)
                'header_style', 'hard_break', 'strip_tags', 'remove_nodes',

                // Durées de cache (techniques)
                'cache_duration_minutes',
                'feed_cache_minutes',
                'feed_static_ttl_minutes',
                'llms_txt_cache_minutes',
                'md_archives_cache_minutes',

                // Note : 'index_md_files' n'est pas dans cette liste car il est
                // forcé à 0 plus haut (ligne ci-dessus, recommandation forte).
                //
                // Note : 'post_types' (choix éditorial : quels CPT exposer),
                // 'markdown_feed_enabled', 'llms_txt_enabled', 'llms_full_txt_enabled',
                // 'sitemap_md_enabled' (endpoints individuellement togglables),
                // 'md_archives_category/tag/author_enabled' (archives opt-in),
                // 'content_signal_*', 'bot_*', 'analytics_*', 'track_*',
                // 'community_*', 'reader_mode_enabled', 'delete_data_on_uninstall',
                // 'credit_*' sont TOUS préservés par défaut (choix éditoriaux).
            ];

            // On part de la config CURRENT (préservée intégralement) et on
            // n'écrase que les clés techniques recommandées avec les défauts.
            $new_settings = $current;
            foreach ($technical_recommended_keys as $tech_key) {
                if (array_key_exists($tech_key, $defaults)) {
                    $new_settings[$tech_key] = $defaults[$tech_key];
                }
            }
            // Conserver la règle forte : index_md_files toujours à 0 (recommandation).
            $new_settings['index_md_files'] = 0;

            $defaults = $new_settings;
        }

        update_option(RANKAGRE_OPTION_KEY, $defaults);
        $steps['options'] = true;
    } catch (\Throwable $e) {
        $steps['options'] = false;
        $errors[] = __('Unable to update options.', 'rankit-agent-ready');
    }

    // ÉTAPE 2 : Injecter les règles .htaccess (bloc principal)
    $bots = function_exists(__NAMESPACE__ . '\\ai_user_agents') ? ai_user_agents() : [];
    if (function_exists(__NAMESPACE__ . '\\inject_htaccess_rules') && !empty($bots)) {
        $diag = inject_htaccess_rules($bots);
        $steps['htaccess'] = !empty($diag['success']);
        if (empty($diag['success'])) {
            $errors[] = sprintf(
                /* translators: %s: dynamic value injected at runtime */
                __('.htaccess: %s', 'rankit-agent-ready'),
                $diag['error'] ?? __('unknown error', 'rankit-agent-ready')
            );
        }
    } else {
        $steps['htaccess'] = false;
        $errors[] = __('.htaccess: injection function unavailable.', 'rankit-agent-ready');
    }

    // ÉTAPE 3 : Générer index.md
    if (function_exists(__NAMESPACE__ . '\\regenerate_homepage_md')) {
        $steps['index_md'] = regenerate_homepage_md();
        if (!$steps['index_md']) {
            $errors[] = __('index.md: unable to generate the file (permissions?).', 'rankit-agent-ready');
        }
    } else {
        $steps['index_md'] = false;
    }

    // ÉTAPE 4 : Régénérer les rewrite rules (pour activer /feed/markdown/, /llms.txt, etc.)
    if (function_exists('flush_rewrite_rules')) {
        flush_rewrite_rules(false);
        $steps['rewrite'] = true;
    }

    // ÉTAPE 5 : Enrichir le robots.txt physique avec Content-Signal + bots bloqués
    // v0.9.105 : sans cette étape, l'audit isitagentready.com échouait sur le critère
    // "Content Signals in robots.txt" car le bloc n'était écrit que dans le robots.txt
    // virtuel (filter robots_txt) et pas dans le fichier physique. Apache servait
    // donc le fichier brut sans le bloc.
    /* 1.0.0 : aucune écriture dans le robots.txt physique. Si le fichier
       existe et diffère du contenu attendu, rappel de copie manuelle. */
    if (function_exists(__NAMESPACE__ . '\\enrich_physical_robots_txt')) {
        $diag = enrich_physical_robots_txt();
        $steps['robots_txt'] = !empty($diag['up_to_date']) || empty($diag['manual']);
        if (!empty($diag['manual']) && empty($diag['up_to_date'])) {
            set_transient('rankagre_robots_autosync_error', ['error' => '', 'time' => time()], HOUR_IN_SECONDS);
        }
    } else {
        $steps['robots_txt'] = false;
    }

    // ÉTAPE 6 (v0.9.145) : Régénérer le linkset api-catalog.json (RFC 9264/9727)
    //
    // Sans cette étape, après un reset ou sur une installation fraîche, le fichier
    // /wp-content/uploads/rankit-agent-ready/api-catalog.json n'existerait pas. Conséquence :
    // le handler PHP serve_api_catalog_handler() retournerait 404 (file_get_contents
    // échouerait), et le check `apiCatalog` d'isitagentready.com échouerait également.
    //
    // On invalide d'abord le transient de détection REST API (v0.9.141) pour s'assurer
    // qu'on redétecte l'état actuel de /wp-json/ (avec ou sans plugin Disable REST API).
    if (function_exists(__NAMESPACE__ . '\\generate_api_catalog_linkset')) {
        delete_transient('rankagre_rest_api_public_check');
        $diag = generate_api_catalog_linkset();
        $steps['api_catalog'] = !empty($diag['success']);
        if (empty($diag['success']) && !empty($diag['error'])) {
            $errors[] = sprintf(
                /* translators: %s: dynamic value injected at runtime */
                __('api-catalog.json: %s', 'rankit-agent-ready'),
                $diag['error']
            );
        }
    } else {
        $steps['api_catalog'] = false;
    }

    // ÉTAPE 7 (v0.9.145) : Réinjecter le bloc .htaccess de filtrage HTTP des robots
    //                       SI le master switch bot_filter_enabled est activé.
    //
    // Le bloc principal injecté à l'étape 2 ne touche pas au bloc filtrage robots
    // (qui est séparé, avec ses propres marqueurs # BEGIN/END WP Agent-Ready ·
    // Filtrage Robots). Si l'utilisateur a explicitement activé le filtrage (ce
    // choix est préservé à l'étape 1 grâce à v0.9.145), on appelle l'injection
    // pour s'assurer que le bloc est présent et à jour.
    //
    // Si le master switch est OFF (cas par défaut), la fonction retire le bloc
    // s'il existait (master switch = killswitch global), ce qui est le bon
    // comportement.
    if (function_exists(__NAMESPACE__ . '\\inject_bot_filter_htaccess')) {
        $final_settings = get_option(RANKAGRE_OPTION_KEY, []);
        if (is_array($final_settings) && !empty($final_settings['bot_filter_enabled'])) {
            $diag = inject_bot_filter_htaccess($final_settings);
            $steps['bot_filter_htaccess'] = !empty($diag['success']);
            if (empty($diag['success']) && !empty($diag['error'])) {
                $errors[] = sprintf(
                    /* translators: %s: dynamic value injected at runtime */
                    __('.htaccess robots filtering: %s', 'rankit-agent-ready'),
                    $diag['error']
                );
            }
        }
        // Si bot_filter_enabled=0, on ne fait rien (le bloc est retiré naturellement
        // par les hooks de sauvegarde des settings, ou n'a jamais été créé)
    }

    $success_count = count(array_filter($steps));
    $total_count = count($steps);
    $success = $success_count === $total_count;

    if ($success) {
        $message = '<strong>' . esc_html__('Configuration applied successfully.', 'rankit-agent-ready') . '</strong><br>';
        $message .= esc_html__('All recommended options are active, the .htaccess block is injected, and index.md is generated.', 'rankit-agent-ready') . ' ';
        $message .= '<a href="' . esc_url(admin_url('admin.php?page=rankit-agent-ready&tab=cache')) . '">';
        $message .= esc_html__('Click here to generate .md files for all your posts', 'rankit-agent-ready') . '</a>.';
    } else {
        $message = '<strong>' . esc_html__('Configuration partially applied.', 'rankit-agent-ready') . '</strong> ';
        $message .= sprintf(
            /* translators: %d: dynamic value injected at runtime */
            esc_html__('%1$d of %2$d step(s) succeeded.', 'rankit-agent-ready'),
            $success_count,
            $total_count
        );
        if (!empty($errors)) {
            $message .= '<br><span style="font-size:12px">' . esc_html(implode(' · ', $errors)) . '</span>';
        }
    }

    return [
        'success' => $success,
        'message' => $message,
        'steps' => $steps,
    ];
}

/**
 * Reset complet : remet le site dans l'état d'avant installation.
 *
 * Scope :
 *  - Supprime tous les .md générés (y compris index.md)
 *  - Retire le bloc .htaccess
 *  - Retire le bloc Content-Signal du robots.txt physique
 *  - Désactive toutes les options du plugin
 *  - Vide tous les transients du plugin
 *
 * Le plugin reste activé. Pour le désinstaller complètement, l'utilisateur
 * doit ensuite le désactiver via la page Extensions de WordPress.
 *
 * @return array{message:string}
 */
function perform_full_reset(): array
{
    $cleaned_md = 0;
    $htaccess_removed = false;
    $robots_removed = false;
    $transients_cleared = 0;

    // ÉTAPE 1 : Supprimer tous les .md (du dossier upload du plugin)
    if (function_exists(__NAMESPACE__ . '\\clean_all_md')) {
        $cleaned_md = clean_all_md();
    }

    // ÉTAPE 2 : Retirer le bloc .htaccess
    if (function_exists(__NAMESPACE__ . '\\remove_htaccess_rules')) {
        $htaccess_removed = (bool) remove_htaccess_rules();
    }

    // ÉTAPE 3 : (1.0.0) le plugin ne modifie plus le robots.txt physique :
    // rien à retirer.

    // ÉTAPE 4 : Désactiver toutes les options (ramener aux valeurs par défaut "off")
    $reset_settings = default_settings();
    foreach ([
        'detect_by_user_agent', 'strict_accept', 'md_url_enabled',
        'cache_md_urls', 'emit_vary', 'static_generation',
        'extend_robots_txt', 'markdown_feed_enabled', 'llms_txt_enabled',
        'index_md_files',
    ] as $key) {
        $reset_settings[$key] = 0;
    }
    $reset_settings['custom_user_agents'] = '';
    update_option(RANKAGRE_OPTION_KEY, $reset_settings);

    // ÉTAPE 5 : Vider tous les transients du plugin
    global $wpdb;
    $like_normal = $wpdb->esc_like('_transient_rankagre_') . '%';
    $like_timeout = $wpdb->esc_like('_transient_timeout_rankagre_') . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table or controlled query: no user input reaches the interpolated identifiers; caching/preparation do not apply (write, migration, cleanup, or table-name identifier).
    $deleted = $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
        $like_normal,
        $like_timeout
    ));
    $transients_cleared = is_int($deleted) ? $deleted : 0;

    // ÉTAPE 6 : Flush rewrite rules pour désactiver /feed/markdown/, /llms.txt
    if (function_exists('flush_rewrite_rules')) {
        flush_rewrite_rules(false);
    }

    // Message récapitulatif
    $message = '<strong>' . esc_html__('Site reset.', 'rankit-agent-ready') . '</strong> ';
    $details = [];
    $details[] = sprintf(
        /* translators: %d: dynamic value injected at runtime */
        _n('%d .md file deleted', '%d .md files deleted', $cleaned_md, 'rankit-agent-ready'),
        $cleaned_md
    );
    if ($htaccess_removed) {
        $details[] = esc_html__('.htaccess block removed', 'rankit-agent-ready');
    }
    if ($robots_removed) {
        $details[] = esc_html__('Content-Signal removed from robots.txt', 'rankit-agent-ready');
    }
    $details[] = esc_html__('options reset', 'rankit-agent-ready');
    if ($transients_cleared > 0) {
        $details[] = sprintf(
            /* translators: %d: dynamic value injected at runtime */
            esc_html__('%d transient(s) cleared', 'rankit-agent-ready'),
            $transients_cleared
        );
    }
    $message .= esc_html(implode(' · ', $details)) . '.';
    $message .= '<br><span style="font-size:12px">' . esc_html__('The plugin is now functionally disabled. You can uninstall it from Plugins, or click “Apply all recommendations” to restore the optimal configuration.', 'rankit-agent-ready') . '</span>';

    return ['message' => $message];
}

/**
 * Exporte la configuration du plugin sous forme de fichier .json téléchargeable.
 *
 * Le fichier inclut :
 *  - meta : version du plugin source, date d'export, URL du site source
 *  - settings : toutes les options du plugin (sauf les transients et caches)
 *
 * Les .md générés et le bloc .htaccess ne sont PAS exportés (propres à chaque site).
 *
 * @return void  (sort directement la réponse HTTP avec headers + JSON)
 */
function export_plugin_settings(): void
{
    // Utilise get_plugin_settings() (au lieu de get_option direct) pour bénéficier du merge avec
    // les defaults : on exporte ainsi TOUTES les clés réellement actives au runtime, y compris
    // les nouveautés v0.6.0 (content_signal_mode, content_signal_per_bot) qui ne sont pas
    // forcément présentes dans la BDD si l'utilisateur a installé une version antérieure
    // sans avoir re-sauvegardé Configuration depuis la mise à jour.
    $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : (array) get_option(RANKAGRE_OPTION_KEY, []);

    // Retire les clés legacy v0.5.x qui ne pilotent plus rien depuis la v0.6.0.
    // Le mode est désormais résolu via content_signal_mode et content_signal_per_bot.
    // Garder ces clés dans l'export créerait l'illusion qu'elles ont un effet.
    unset($settings['content_signal_search']);
    unset($settings['content_signal_ai_train']);

    $payload = [
        'meta' => [
            'plugin' => 'rankit-agent-ready',
            'plugin_version' => defined('RANKAGRE_VERSION') ? RANKAGRE_VERSION : 'unknown',
            'exported_at' => gmdate('c'),
            'source_site_url' => home_url('/'),
            'wp_version' => function_exists('get_bloginfo') ? get_bloginfo('version') : 'unknown',
        ],
        'settings' => $settings,
    ];

    $json = wp_json_encode($payload, JSON_PRETTY_PRINT);
    if ($json === false) {
        wp_die(esc_html__('Error while serializing settings.', 'rankit-agent-ready'));
    }

    // Filename incluant le host et la date pour identification facile
    $host = wp_parse_url(home_url('/'), PHP_URL_HOST) ?? 'site';
    $host = preg_replace('/[^a-z0-9.-]/i', '', (string) $host); // sanitize
    $filename = sprintf(
        'rankit-agent-ready-settings-%s-%s.json',
        $host,
        gmdate('Y-m-d-His')
    );

    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($json));
    \RankitAgentReady\send_body($json);
}

/**
 * Importe la configuration du plugin depuis un fichier .json uploadé.
 *
 * Validations :
 *  - Type MIME (.json uniquement)
 *  - Taille (< 1 Mo)
 *  - Structure JSON (clé "settings" présente)
 *  - sanitize_settings() appliqué pour nettoyer les valeurs
 *
 * @return array{success:bool, message:string, is_html:bool}
 */
function import_plugin_settings(): array
{
    check_admin_referer('rankagre_import_settings', 'rankagre_import_nonce');
    if (empty($_FILES['rankagre_import_file']) || !is_array($_FILES['rankagre_import_file'])) {
        return [
            'success' => false,
            'message' => __('No file received.', 'rankit-agent-ready'),
            'is_html' => false,
        ];
    }

    // wp_unslash sur le tableau $_FILES (WPCS exige sanitization de toute superglobale).
    // Sanitization fine appliquée champ par champ ci-dessous (sanitize_file_name, sanitize_mime_type, is_uploaded_file).
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- $_FILES array: each member is validated and sanitized individually just below.
    $raw  = $_FILES['rankagre_import_file'];
    /* $_FILES n'est jamais « slashé » : wp_unslash() effacerait les antislashs
       d'un chemin temporaire Windows. Chaque champ est validé séparément. */
    $file = [
        'name'     => isset($raw['name']) ? sanitize_file_name((string) $raw['name']) : '',
        'type'     => isset($raw['type']) ? sanitize_mime_type((string) $raw['type']) : '',
        'tmp_name' => isset($raw['tmp_name']) ? (string) $raw['tmp_name'] : '',
        'error'    => isset($raw['error']) ? (int) $raw['error'] : UPLOAD_ERR_NO_FILE,
        'size'     => isset($raw['size']) ? (int) $raw['size'] : 0,
    ];

    // Validation : erreurs upload
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return [
            'success' => false,
            'message' => sprintf(
                /* translators: %d: PHP upload error code (UPLOAD_ERR_*) */
                __('Upload error: code %d.', 'rankit-agent-ready'),
                (int) ($file['error'] ?? 0)
            ),
            'is_html' => false,
        ];
    }

    // Validation : taille (1 Mo max)
    $max_size = 1024 * 1024; // 1 Mo
    if (($file['size'] ?? 0) > $max_size) {
        return [
            'success' => false,
            'message' => __('File too large (max 1 MB).', 'rankit-agent-ready'),
            'is_html' => false,
        ];
    }

    // Validation : extension .json
    $name = isset($file['name']) ? sanitize_file_name($file['name']) : '';
    if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'json') {
        return [
            'success' => false,
            'message' => __('The file must have a .json extension.', 'rankit-agent-ready'),
            'is_html' => false,
        ];
    }

    // Validation : MIME (whitelist large pour compatibilité serveurs)
    $mime = isset($file['type']) ? sanitize_mime_type($file['type']) : '';
    $allowed_mimes = ['application/json', 'text/json', 'text/plain', 'application/octet-stream'];
    if ($mime !== '' && !in_array($mime, $allowed_mimes, true)) {
        return [
            'success' => false,
            'message' => sprintf(
                /* translators: %s: rejected MIME type detected on the uploaded file */
                __('MIME type not allowed: %s.', 'rankit-agent-ready'),
                esc_html($mime)
            ),
            'is_html' => false,
        ];
    }

    // Lecture sécurisée (max 1 Mo)
    $tmp = isset($file['tmp_name']) ? (string) $file['tmp_name'] : '';
    if (!is_uploaded_file($tmp)) {
        return [
            'success' => false,
            'message' => __('Invalid temporary file.', 'rankit-agent-ready'),
            'is_html' => false,
        ];
    }

    $raw = fs_read($tmp, false, null, 0, $max_size);
    if ($raw === false || $raw === '') {
        return [
            'success' => false,
            'message' => __('Unable to read the imported file.', 'rankit-agent-ready'),
            'is_html' => false,
        ];
    }

    // Décodage JSON
    $data = json_decode($raw, true);
    if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
        return [
            'success' => false,
            /* translators: %s: dynamic value injected at runtime */
            'message' => sprintf(__('Invalid JSON: %s.', 'rankit-agent-ready'), json_last_error_msg()),
            'is_html' => false,
        ];
    }

    // Validation structure
    if (!isset($data['settings']) || !is_array($data['settings'])) {
        return [
            'success' => false,
            'message' => __('Invalid format: the "settings" key is missing.', 'rankit-agent-ready'),
            'is_html' => false,
        ];
    }

    // Vérification meta (optionnelle, pour informer l'utilisateur si versions différentes)
    $source_version = isset($data['meta']['plugin_version']) ? (string) $data['meta']['plugin_version'] : 'inconnue';
    $source_url = isset($data['meta']['source_site_url']) ? (string) $data['meta']['source_site_url'] : '';
    $current_version = defined('RANKAGRE_VERSION') ? RANKAGRE_VERSION : 'unknown';

    // Sanitize les settings importés via la fonction de sanitize standard du plugin
    // (ça garantit que toutes les valeurs respectent les contraintes : booléens 0/1, etc.)
    $sanitized = sanitize_settings($data['settings']);
    update_option(RANKAGRE_OPTION_KEY, $sanitized);

    // Régénérer le .htaccess si déjà présent (pour appliquer la nouvelle config)
    $htaccess_path = rankagre_root_path('.htaccess');
    $htaccess_regenerated = false;
    if (file_exists($htaccess_path) && fs_is_writable($htaccess_path)) {
        $current_htaccess = function_exists(__NAMESPACE__ . '\\safe_read_file') ? safe_read_file($htaccess_path) : null;
        // v0.9.139 : détection précise via rankagre_htaccess_has_main_block().
        $has_main_block = $current_htaccess !== null
            && function_exists(__NAMESPACE__ . '\\rankagre_htaccess_has_main_block')
            && rankagre_htaccess_has_main_block($current_htaccess);
        if ($has_main_block) {
            $bots = function_exists(__NAMESPACE__ . '\\ai_user_agents') ? ai_user_agents() : [];
            if (!empty($bots) && function_exists(__NAMESPACE__ . '\\inject_htaccess_rules')) {
                inject_htaccess_rules($bots);
                $htaccess_regenerated = true;
            }
        }
    }

    /* v0.9.146 : régénération du linkset api-catalog.json après import.
     *
     * Pourquoi : les settings importés peuvent affecter ce qui est annoncé dans le
     * linkset (par exemple, le statut public de /wp-json/ qui dépend des plugins
     * de sécurité tiers, ou d'autres conditions). On invalide d'abord le transient
     * de détection REST API (v0.9.141) pour forcer la re-détection, puis on
     * régénère le linkset à partir de l'état actuel.
     *
     * Sans cette étape, l'utilisateur qui importait des settings sur un site
     * fraîchement installé se retrouvait avec /.well-known/api-catalog en 404. */
    $linkset_regenerated = false;
    if (function_exists(__NAMESPACE__ . '\\generate_api_catalog_linkset')) {
        delete_transient('rankagre_rest_api_public_check');
        $linkset_diag = generate_api_catalog_linkset();
        $linkset_regenerated = !empty($linkset_diag['success']);
    }

    /* v0.9.146 : réinjection conditionnelle du bloc filtrage HTTP des robots.
     *
     * Si les settings importés contiennent bot_filter_enabled=1, on appelle
     * inject_bot_filter_htaccess() pour s'assurer que le bloc .htaccess de
     * filtrage est présent (entre marqueurs # BEGIN/END WP Agent-Ready ·
     * Filtrage Robots). Si bot_filter_enabled=0, le bloc est retiré par la
     * fonction (master switch = killswitch global). */
    $bot_filter_applied = null;
    if (function_exists(__NAMESPACE__ . '\\inject_bot_filter_htaccess')) {
        if (!empty($sanitized['bot_filter_enabled'])) {
            $bot_filter_diag = inject_bot_filter_htaccess($sanitized);
            $bot_filter_applied = !empty($bot_filter_diag['success']);
        }
        // Si bot_filter_enabled=0 dans l'import : on ne fait rien (le bloc sera
        // retiré naturellement par les hooks de sauvegarde des settings, ou n'a
        // jamais été créé)
    }

    // Flush rewrite rules pour activer/désactiver les routes selon les nouvelles options
    if (function_exists('flush_rewrite_rules')) {
        flush_rewrite_rules(false);
    }

    // Message de succès avec détails
    // v0.9.93 : suppression du double-échappement. Chaque entrée de $details est déjà
    // construite via sprintf(esc_html__()) avec esc_html() sur la valeur dynamique :
    // chaque entrée est donc déjà du HTML safe. Re-passer le résultat dans esc_html()
    // produisait un double-escape (& → &amp;amp;) cosmétiquement gênant à l'affichage.
    // Le rendu final passe de toute façon par wp_kses_post() à la ligne 1119.
    $message = '<strong>' . esc_html__('Settings imported successfully.', 'rankit-agent-ready') . '</strong>';
    $details = [];
    /* translators: %s: dynamic value injected at runtime */
    $details[] = sprintf(esc_html__('source version: %s', 'rankit-agent-ready'), esc_html($source_version));
    if ($source_url !== '') {
        /* translators: %s: dynamic value injected at runtime */
        $details[] = sprintf(esc_html__('exported from: %s', 'rankit-agent-ready'), esc_html($source_url));
    }
    if ($source_version !== $current_version && $source_version !== 'inconnue') {
        /* translators: %s: dynamic value injected at runtime */
        $details[] = sprintf(esc_html__('current version: %s', 'rankit-agent-ready'), esc_html($current_version));
    }
    $message .= '<br><span style="font-size:12px">' . implode(' · ', $details) . '</span>';

    /* v0.9.146 : récapitulatif des artefacts régénérés (transparence utilisateur) */
    $actions_taken = [];
    if ($htaccess_regenerated) {
        $actions_taken[] = esc_html__('Main .htaccess block re-injected', 'rankit-agent-ready');
    }
    if ($linkset_regenerated) {
        $actions_taken[] = esc_html__('API catalog (linkset+json) regenerated', 'rankit-agent-ready');
    }
    if ($bot_filter_applied === true) {
        $actions_taken[] = esc_html__('.htaccess robots filtering block re-injected', 'rankit-agent-ready');
    } elseif ($bot_filter_applied === false) {
        $actions_taken[] = esc_html__('.htaccess robots filtering block: failed (see logs)', 'rankit-agent-ready');
    }
    if (!empty($actions_taken)) {
        $message .= '<br><span style="font-size:12px;color:#646970">';
        $message .= esc_html__('Automatic actions:', 'rankit-agent-ready') . ' ';
        $message .= implode(' · ', $actions_taken);
        $message .= '</span>';
    }

    return [
        'success' => true,
        'message' => $message,
        'is_html' => true,
    ];
}

add_action('admin_init', function () {
    if (!isset($_GET['page']) || $_GET['page'] !== 'rankit-agent-ready') return;
    if (!isset($_GET['action'])) return;
    if (!current_user_can('manage_options')) return;

    $action = sanitize_text_field(wp_unslash($_GET['action']));

    if ($action === 'rankagre_clean' && check_admin_referer('rankagre_clean')) {
        $count = clean_all_md();
        set_transient('rankagre_admin_notice', [
            'type' => 'success',
            /* translators: %d: dynamic value injected at runtime */
            'message' => sprintf(__('%d .md files deleted.', 'rankit-agent-ready'), $count),
        ], 60);
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }

    if ($action === 'rankagre_regen_homepage' && check_admin_referer('rankagre_regen_homepage')) {
        $ok = regenerate_homepage_md();
        set_transient('rankagre_admin_notice', [
            'type' => $ok ? 'success' : 'error',
            'message' => $ok
                ? __('index.md file regenerated successfully.', 'rankit-agent-ready')
                : __('Error while regenerating index.md (permissions?).', 'rankit-agent-ready'),
        ], 60);
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }


    /* v0.9.150 : Handler pour le bouton "Envoyer maintenant (test)" de la
       section Observatoire communautaire. Déclenche immédiatement un envoi
       vers wp-agent-ready.com/api/contribute.php (sans attendre le cron
       hebdomadaire) et redirige avec une notice qui montre le résultat. */
    if ($action === 'rankagre_community_test_send' && check_admin_referer('rankagre_community_test_send')) {

        // Doublon de sécurité : vérifier que l'opt-in est activé
        $current = get_option(RANKAGRE_OPTION_KEY, []);
        if (empty($current['community_stats_enabled'])) {
            set_transient('rankagre_admin_notice', [
                'type'    => 'error',
                'message' => esc_html__('Error: observatory opt-in is not enabled. Check the “Share anonymous statistics” box before testing the submission.', 'rankit-agent-ready'),
                'is_html' => false,
            ], 120);
            wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
            exit;
        }

        // Déclenche le cron hook directement (idempotent)
        if (function_exists(__NAMESPACE__ . '\\rankagre_community_cron_hook')) {
            \RankitAgentReady\rankagre_community_cron_hook();
        }

        // Récupérer le statut résultant pour la notice
        $last_send = get_option('rankagre_community_last_send', null);
        $status    = is_array($last_send) ? (int) ($last_send['status'] ?? 0) : 0;
        $bytes     = is_array($last_send) ? (int) ($last_send['bytes'] ?? 0)  : 0;
        $error     = is_array($last_send) ? (string) ($last_send['error'] ?? '') : '';

        if ($status === 204) {
            $html = '<strong>✓ ' . esc_html__('Successfully sent to the community observatory.', 'rankit-agent-ready') . '</strong>';
            $html .= '<br><span style="font-size:12px">' . esc_html(sprintf(
                /* translators: %d: nombre d'octets */
                __('Payload sent: %d bytes · HTTP status: 204 No Content', 'rankit-agent-ready'),
                $bytes
            )) . '</span>';
            $notice_type = 'success';
        } elseif ($status === 429) {
            $html = '<strong>⏱ ' . esc_html__('Rate limit triggered (HTTP 429).', 'rankit-agent-ready') . '</strong>';
            $html .= '<br><span style="font-size:12px">' . esc_html__('This is the expected behavior: the server only accepts one submission every 6 days per site. Your next automatic submission is scheduled in 7 days via the weekly cron.', 'rankit-agent-ready') . '</span>';
            $notice_type = 'info';
        } elseif ($status === 0) {
            $html = '<strong>✗ ' . esc_html__('Network error.', 'rankit-agent-ready') . '</strong>';
            $html .= '<br><span style="font-size:12px">' . esc_html(sprintf(
                /* translators: %s: message d'erreur */
                __('Details: %s', 'rankit-agent-ready'),
                $error
            )) . '</span>';
            $notice_type = 'error';
        } else {
            $html = '<strong>✗ ' . esc_html(sprintf(
                /* translators: %d: code HTTP */
                __('HTTP error %d returned by the endpoint.', 'rankit-agent-ready'),
                $status
            )) . '</strong>';
            if ($error !== '') {
                $html .= '<br><span style="font-size:12px;font-family:monospace">' . esc_html($error) . '</span>';
            }
            $notice_type = 'error';
        }

        set_transient('rankagre_admin_notice', [
            'type'    => $notice_type,
            'message' => $html,
            'is_html' => true,
        ], 120);

        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }

    if ($action === 'rankagre_inject_htaccess' && check_admin_referer('rankagre_inject_htaccess')) {
        $bots = ai_user_agents();
        $diag = inject_htaccess_rules($bots);

        /* v0.9.145 : régénération du linkset api-catalog en parallèle.
         *
         * Pourquoi : le bloc .htaccess injecté ci-dessus contient les Link headers
         * `rel=api-catalog` et `rel=linkset` qui annoncent l'URL canonique
         * /.well-known/api-catalog. Si le fichier physique api-catalog.json n'existe
         * pas (cas après reset ou installation fraîche), le handler PHP retournerait
         * 404 alors qu'on vient d'annoncer la ressource. Pour éviter cette incohérence
         * (Link header pointant vers une ressource manquante), on régénère le linkset
         * en même temps que les règles .htaccess. */
        $linkset_diag = null;
        if (function_exists(__NAMESPACE__ . '\\generate_api_catalog_linkset')) {
            delete_transient('rankagre_rest_api_public_check');
            $linkset_diag = generate_api_catalog_linkset();
        }

        $html = '<strong>' . esc_html__('.htaccess rules:', 'rankit-agent-ready') . '</strong><br>';
        if ($diag['success']) {
            $action_label = match($diag['action']) {
                'inserted_before_wp' => __('Block inserted BEFORE # BEGIN WordPress (highest execution priority).', 'rankit-agent-ready'),
                'replaced' => __('Existing block replaced with the current version.', 'rankit-agent-ready'),
                'prepended' => __('Block added at the top of the file.', 'rankit-agent-ready'),
                default => __('Block written.', 'rankit-agent-ready'),
            };
            $html .= '✓ ' . esc_html($action_label);
            // Durcissement I9 (v0.6.2) : on n'expose que le path RELATIF à ABSPATH
            // dans la notice admin, pas le chemin absolu serveur. Évite que le path
            // complet (ex: /home/userrankit/public_html/.htaccess) ne fuite via
            // screenshots ou copier-coller dans des forums support publics.
            $rel_path = str_replace(rankagre_root_path(), '', wp_normalize_path((string) $diag['path']));
            if ($rel_path === (string) $diag['path']) {
                // Si le path n'est pas sous ABSPATH (cas rare), on ne montre que le basename
                $rel_path = basename((string) $diag['path']);
            }
            $html .= '<br><span style="font-size:11px;color:#646970">' . esc_html__('File:', 'rankit-agent-ready') . ' <code>' . esc_html($rel_path) . '</code></span>';

            /* v0.9.145 : ligne supplémentaire pour le statut du linkset */
            if ($linkset_diag !== null) {
                if (!empty($linkset_diag['success'])) {
                    $html .= '<br><br><strong>Catalogue API (linkset+json) :</strong><br>';
                    $html .= '✓ ' . esc_html__('api-catalog.json file regenerated for /.well-known/api-catalog', 'rankit-agent-ready');
                } else {
                    $html .= '<br><br><strong>Catalogue API (linkset+json) :</strong><br>';
                    $html .= '✗ ' . esc_html($linkset_diag['error'] ?? __('unknown error', 'rankit-agent-ready'));
                }
            }

            $html .= '<p style="margin:10px 0 0;font-size:13px">→ <strong>' . esc_html__('Next step:', 'rankit-agent-ready') . '</strong> ' . esc_html__('clear all caches (cache plugin and LSCache if present), then run the tests again.', 'rankit-agent-ready') . '</p>';
        } else {
            $html .= '✗ ' . esc_html__('Failed:', 'rankit-agent-ready') . ' ' . esc_html($diag['error']);
        }

        set_transient('rankagre_admin_notice', [
            'type' => $diag['success'] ? 'success' : 'error',
            'message' => $html,
            'is_html' => true,
        ], 120);

        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }

    if ($action === 'rankagre_remove_htaccess' && check_admin_referer('rankagre_remove_htaccess')) {
        $ok = remove_htaccess_rules();
        set_transient('rankagre_admin_notice', [
            'type' => $ok ? 'success' : 'error',
            'message' => $ok
                ? __('Rankit Agent Ready .htaccess block removed successfully.', 'rankit-agent-ready')
                : __('Error while removing the .htaccess block (permissions?).', 'rankit-agent-ready'),
        ], 60);
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }

    /* 1.0.0 : l'ancien bouton « Enrichir le robots.txt physique » mène
       désormais au contenu proposé, à copier (aucune écriture). */
    if ($action === 'rankagre_enrich_robots' && check_admin_referer('rankagre_enrich_robots')) {
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready#rankagre-physical-robots'));
        exit;
    }

    if ($action === 'rankagre_flush_rewrite' && check_admin_referer('rankagre_flush_rewrite')) {
        /* Durcissement M14 (v0.6.2) : flush_rewrite_rules(false) au lieu de true.
           Le paramètre `true` force WordPress à RÉÉCRIRE le bloc # BEGIN WordPress
           du .htaccess racine, ce qui peut écraser des règles personnalisées mal
           positionnées sur certains sites. La régénération .htaccess (pour les
           règles Rankit Agent Ready) est gérée par le bouton dédié rankagre_inject_htaccess,
           donc ici on se contente de flusher le cache des rewrite rules sans toucher
           au fichier. */
        flush_rewrite_rules(false);

        // Vérifie si /feed/markdown/ répond bien après le flush
        $feed_url = get_feed_link('markdown');
        // Durcissement C2 (v0.6.2) : sslverify=true par défaut (loopback HTTPS).
        // Filtrable pour les environnements de dev avec certificat self-signed,
        // mais le défaut sécurisé est de vérifier le certificat.
        // v0.9.96 : User-Agent identifiable pour faciliter le debug côté admin.
        // Permet aux administrateurs de filtrer/exclure ce loopback dans les logs
        // serveur ou de l'identifier dans les outils de monitoring (vs les hits
        // visiteurs réels).
        $response = wp_remote_get($feed_url, [
            'timeout' => 10,
            'redirection' => 0,
            'headers' => [
                'Accept' => 'text/markdown',
                'User-Agent' => 'WP-Agent-Ready/' . RANKAGRE_VERSION . '; LoopbackTest; ' . home_url('/'),
            ],
            'sslverify' => (bool) apply_filters('rankagre_loopback_sslverify', true),
        ]);

        $feed_works = !is_wp_error($response)
            && (int) wp_remote_retrieve_response_code($response) === 200
            && stripos((string) wp_remote_retrieve_header($response, 'content-type'), 'text/markdown') !== false;

        $html = '<strong>' . esc_html__('Rewrite rules regenerated.', 'rankit-agent-ready') . '</strong><br>';
        $html .= '<span style="font-size:12px">';
        if ($feed_works) {
            $html .= '✓ ' . esc_html__('The Markdown feed responds correctly:', 'rankit-agent-ready') . ' <a href="' . esc_url($feed_url) . '" target="_blank" rel="noopener">' . esc_html($feed_url) . '</a>';
        } else {
            $html .= '⚠ ' . esc_html__('The Markdown feed still does not respond correctly. Check: (1) that WordPress permalinks are set to something other than "Plain", (2) that no cache intercepts this URL. Tested URL:', 'rankit-agent-ready') . ' <code>' . esc_html($feed_url) . '</code>';
        }
        $html .= '</span>';

        set_transient('rankagre_admin_notice', [
            'type' => $feed_works ? 'success' : 'warning',
            'message' => $html,
            'is_html' => true,
        ], 120);

        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }

    if ($action === 'rankagre_test' && check_admin_referer('rankagre_test')) {
        run_self_tests();
        exit;
    }

    // ====================================================================
    // v0.9.106 : RELANCER LE WIZARD D'INSTALLATION
    // Supprime les marqueurs rankagre_wizard_completed / rankagre_wizard_skipped /
    // rankagre_wizard_setup_results, puis redirige vers la première étape du wizard.
    // Ne touche pas aux réglages actuels (rankagre_settings) — c'est l'assistant
    // qui pourra les modifier selon les choix de l'admin.
    // ====================================================================
    if ($action === 'rankagre_relaunch_wizard' && check_admin_referer('rankagre_relaunch_wizard')) {
        // Sécurité : seuls les admins peuvent relancer le wizard
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have the required permissions.', 'rankit-agent-ready'));
        }

        delete_option('rankagre_wizard_completed');
        delete_option('rankagre_wizard_skipped');
        delete_option('rankagre_wizard_setup_results');

        // Redirection directe vers la 1re étape du wizard
        // Note : le wizard est enregistré avec parent_slug vide, donc accessible via
        // admin.php?page=... (et pas options-general.php?page=...)
        wp_safe_redirect(admin_url('admin.php?page=' . RANKAGRE_WIZARD_PAGE_SLUG));
        exit;
    }

    // ====================================================================
    // ONE-CLICK SETUP : applique toutes les recommandations
    // ====================================================================
    if ($action === 'rankagre_apply_recos' && check_admin_referer('rankagre_apply_recos')) {
        $results = apply_all_recommendations();
        set_transient('rankagre_admin_notice', [
            'type' => $results['success'] ? 'success' : 'warning',
            'message' => $results['message'],
            'is_html' => true,
        ], 120);
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }

    // ====================================================================
    // RESET COMPLET : remet le site dans l'état d'avant installation
    // ====================================================================
    if ($action === 'rankagre_full_reset' && check_admin_referer('rankagre_full_reset')) {
        $results = perform_full_reset();
        set_transient('rankagre_admin_notice', [
            'type' => 'success',
            'message' => $results['message'],
            'is_html' => true,
        ], 120);
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }

    // ====================================================================
    // EXPORT : télécharge un .json avec la config courante
    // ====================================================================
    if ($action === 'rankagre_export_settings' && check_admin_referer('rankagre_export_settings')) {
        export_plugin_settings();
        exit;
    }

    // ====================================================================
    // v0.9.2 : SYNC BOT LIST
    // Aligne bot_block_list sur les directives Disallow présentes en dehors
    // du bloc plugin dans le robots.txt physique.
    // v0.9.8 : sync bidirectionnelle. Ajoute les bots bloqués hors-bloc
    // mais pas cochés UI (Disallow: /), et retire ceux explicitement
    // autorisés hors-bloc mais cochés UI (Disallow: vide).
    // Aucune modification du fichier robots.txt lui-même : on aligne
    // seulement l'UI sur les directives manuelles existantes.
    // ====================================================================
    if ($action === 'rankagre_sync_bot_list' && check_admin_referer('rankagre_sync_bot_list')) {
        if (function_exists('\\RankitAgentReady\\detect_robots_bot_divergences')) {
            $div_check = \RankitAgentReady\detect_robots_bot_divergences();
            $to_add    = isset($div_check['divergences_to_add'])    && is_array($div_check['divergences_to_add'])    ? $div_check['divergences_to_add']    : [];
            $to_remove = isset($div_check['divergences_to_remove']) && is_array($div_check['divergences_to_remove']) ? $div_check['divergences_to_remove'] : [];

            if (!empty($to_add) || !empty($to_remove)) {
                $settings = get_option(RANKAGRE_OPTION_KEY, []);
                if (!is_array($settings)) $settings = [];
                $current_list = (isset($settings['bot_block_list']) && is_array($settings['bot_block_list']))
                    ? $settings['bot_block_list']
                    : [];

                // 1. Ajout des bots bloqués hors-bloc et absents de l'UI
                $current_list = array_merge($current_list, $to_add);

                // 2. Retrait des bots autorisés hors-bloc mais présents en UI
                if (!empty($to_remove)) {
                    $current_list = array_filter($current_list, function ($b) use ($to_remove) {
                        return is_string($b) && !in_array($b, $to_remove, true);
                    });
                }

                $merged = array_values(array_unique($current_list));
                $settings['bot_block_list'] = $merged;
                update_option(RANKAGRE_OPTION_KEY, $settings);
            }
        }
        rankagre_flash_set('synced');
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }
});

/**
 * Handler IMPORT : POST avec fichier .json
 * Géré séparément (pas via $_GET['action']) car le formulaire est en multipart/form-data POST.
 */
add_action('admin_init', function () {
    if (!isset($_POST['action']) || $_POST['action'] !== 'rankagre_import_settings') return;
    if (!current_user_can('manage_options')) return;
    /* v0.9.92 : wp_unslash + sanitize_key avant wp_verify_nonce (cohérence
       avec class-wizard.php et durcissement WordPress.org Plugin Review). */
    if (!isset($_POST['rankagre_import_nonce'])
        || !wp_verify_nonce(sanitize_key(wp_unslash($_POST['rankagre_import_nonce'])), 'rankagre_import_settings')) {
        set_transient('rankagre_admin_notice', [
            'type' => 'error',
            'message' => __('Invalid nonce. Restart the import from the page.', 'rankit-agent-ready'),
        ], 60);
        wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
        exit;
    }

    $result = import_plugin_settings();
    set_transient('rankagre_admin_notice', [
        'type' => $result['success'] ? 'success' : 'error',
        'message' => $result['message'],
        'is_html' => !empty($result['is_html']),
    ], 120);
    wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
    exit;
});

/**
 * Handler : dismiss de la notice de mise à jour version.
 * Met à jour `rankagre_last_seen_version` avec la version actuelle pour ne plus afficher la notice
 * tant qu'aucune nouvelle version n'est installée.
 */
add_action('admin_init', function () {
    if (!isset($_GET['rankagre_dismiss_update_notice'])) return;
    if (!isset($_GET['page']) || $_GET['page'] !== 'rankit-agent-ready') return;
    if (!current_user_can('manage_options')) return;
    /* v0.9.92 : wp_unslash + sanitize_key avant wp_verify_nonce. */
    if (!isset($_GET['_wpnonce'])
        || !wp_verify_nonce(sanitize_key(wp_unslash($_GET['_wpnonce'])), 'rankagre_dismiss_update_notice')) return;

    $current_version = defined('RANKAGRE_VERSION') ? RANKAGRE_VERSION : '0.0.0';
    update_option('rankagre_last_seen_version', $current_version, false);

    // Redirect propre pour retirer le ?rankagre_dismiss_update_notice=1&_wpnonce=... de l'URL
    wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready'));
    exit;
});

/**
 * AJAX handler : génère un lot de N articles à partir d'un offset.
 * Permet une génération progressive non-bloquante côté JS.
 *
 * Reçoit : offset (int), batch_size (int, max 50)
 * Retourne : processed_total, total, last_batch_count, done (bool)
 */
add_action('wp_ajax_rankagre_batch_generate', function () {
    check_ajax_referer('rankagre_batch');

    if (!current_user_can('manage_options')) {
        wp_send_json_error('insufficient_permissions', 403);
    }

    /* v0.9.157 : éviter les OOM sur sites avec WP Rocket + page-builder
       (Elementor, Divi, Bricks, etc.). Le batch exécute do_blocks() +
       do_shortcode() sur chaque article, ce qui peut consommer 50-200 Mo
       par lot de 10 articles selon les plugins actifs. Cas observé :
       nouvelouest.com plantait avec WP Rocket + page-builder à 1249 articles
       jusqu'à ce qu'on force 512M. Le @ silence les warnings si l'hébergeur
       bloque l'override (cas rare mais existant). */
    wp_raise_memory_limit('rankagre_static_gen');
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    @set_time_limit(120);

    // === Sécurité : rate limiting anti-spam ===
    // Une regen complète sur 200 articles = ~20 appels (batch_size=10).
    // On autorise large : 60 appels par minute par user. Au-delà : 429.
    $user_id = get_current_user_id();
    $rl_key = 'rankagre_rl_' . $user_id;
    $rl_count = (int) get_transient($rl_key);
    $rl_limit = (int) apply_filters('rankagre_batch_rate_limit_per_minute', 600);
    if ($rl_count >= $rl_limit) {
        wp_send_json_error([
            'message' => 'rate_limit_exceeded',
            'limit' => $rl_limit,
            'retry_after_seconds' => 60,
        ], 429);
    }
    set_transient($rl_key, $rl_count + 1, 60);

    $offset = isset($_POST['offset']) ? absint(wp_unslash($_POST['offset'])) : 0;
    $batch_size = isset($_POST['batch_size']) ? max(1, min(50, absint(wp_unslash($_POST['batch_size'])))) : 10;

    $post_types = apply_filters('rankagre_post_types', ['post', 'page']);

    // Compte total une seule fois (au premier appel)
    $total = 0;
    foreach ($post_types as $pt) {
        $total += (int) wp_count_posts($pt)->publish;
    }

    $rankagre_batch_query = [
        'post_type' => $post_types,
        'post_status' => 'publish',
        'numberposts' => $batch_size,
        'offset' => $offset,
        'orderby' => 'ID',
        'order' => 'ASC',
        'no_found_rows' => true,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
    ];

    /* 1.1.0 : journal des contenus restés sans fichier. Remis à zéro au
       lancement d'une régénération (fresh=1, envoyé par le bouton uniquement). */
    if (!empty($_POST['fresh'])) {
        rankagre_md_skip_log_reset();
    }

    /* 1.1.0 : reprise après un plantage. Quand une requête traitant un seul
       contenu n'a jamais répondu, la page passe au suivant et signale ici la
       position du contenu fautif, pour qu'il figure dans le journal. */
    if (isset($_POST['crashed_offset'])) {
        $rankagre_crashed = get_posts(array_merge($rankagre_batch_query, [
            'numberposts' => 1,
            'offset'      => absint(wp_unslash($_POST['crashed_offset'])),
            'fields'      => 'ids',
        ]));
        if ($rankagre_crashed) {
            $rankagre_crashed_id = (int) $rankagre_crashed[0];
            if (!isset(rankagre_md_skip_log_get()[$rankagre_crashed_id])) {
                rankagre_md_skip_log_add($rankagre_crashed_id, 'crash');
            }
        }
    }

    $posts = get_posts($rankagre_batch_query);

    /* 1.1.0 : si PHP s'arrête sur une erreur fatale (mémoire, temps), on note
       le contenu en cours et le message, pour pouvoir l'afficher ensuite. */
    $rankagre_current_id = 0;
    register_shutdown_function(function () use (&$rankagre_current_id) {
        if ($rankagre_current_id <= 0) return;
        $error = error_get_last();
        if (!is_array($error) || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) return;
        rankagre_md_skip_log_add($rankagre_current_id, 'crash', (string) $error['message']);
    });
    $rankagre_front_id = (get_option('show_on_front') === 'page') ? (int) get_option('page_on_front', 0) : 0;

    $batch_count = 0;
    foreach ($posts as $post) {
        $rankagre_current_id = (int) $post->ID;
        /* generate_md_for_post() applique toutes les règles : exclusions
           (article, catégorie, rôle, type), contenus protégés, collisions de
           chemin ; il supprime le jumeau existant d'un contenu exclu. */
        try {
            if (generate_md_for_post((int) $post->ID)) {
                $batch_count++;
            } elseif ((int) $post->ID !== $rankagre_front_id) {
                // La page d'accueil a son propre fichier (index.md), généré en fin de traitement.
                $rankagre_fail = rankagre_md_fail();
                if ($rankagre_fail['code'] !== '') {
                    rankagre_md_skip_log_add((int) $post->ID, $rankagre_fail['code'], $rankagre_fail['detail']);
                }
            }
        } catch (\Throwable $e) {
            // Skip cet article mais continue le batch (un échec ne doit pas tout bloquer)
            rankagre_md_skip_log_add((int) $post->ID, 'build', $e->getMessage());
        }

        /* Durcissement C4 (v0.6.2) : on remplace wp_cache_flush() par clean_post_cache().
           wp_cache_flush() vidait le cache GLOBAL WordPress (Redis/Memcached/cache objet)
           à CHAQUE post. Sur 1 000 articles, cela faisait 1 000 flushs globaux qui
           cassaient le cache de TOUS les autres plugins/thèmes/requêtes utilisateur
           pendant la durée du batch. C'était un DoS auto-infligé.
           clean_post_cache() libère uniquement la mémoire du post courant, sans toucher
           au cache des autres entités. */
        clean_post_cache($post->ID);
    }
    $rankagre_current_id = 0;

    $processed_total = $offset + count($posts);
    $done = count($posts) < $batch_size || $processed_total >= $total;

    // Au dernier batch, génère aussi l'index.md homepage
    // v0.9.101+ : écriture dans uploads/rankit-agent-ready/ via regenerate_homepage_md()
    // qui gère déjà le bon emplacement et la création du dossier avec ses protections.
    $homepage_generated = false;
    if ($done) {
        if (function_exists(__NAMESPACE__ . '\\regenerate_homepage_md')) {
            $homepage_generated = (bool) regenerate_homepage_md();
        }
    }

    wp_send_json_success([
        'processed_total' => $processed_total,
        'total' => $total,
        'last_batch_count' => $batch_count,
        'done' => $done,
        'skipped' => count(rankagre_md_skip_items_for_display()),
        'homepage_generated' => $homepage_generated,
    ]);
});

/* ============================================================================
 * v0.9.111 : Handlers AJAX batch pour les archives (catégorie / tag / auteur)
 * ============================================================================
 *
 * Réplique du pattern rankagre_batch_generate (qui régénère les .md d'articles),
 * adapté aux 3 types d'archives. Chaque handler :
 * - Vérifie nonce + capability + rate limit
 * - Lit offset + batch_size du POST
 * - Récupère le total (cap 500 pour respecter le filter rankagre_*_static_regen_cap)
 * - Itère sur le batch et appelle regenerate_*_static_md
 * - Retourne progression JSON pour le JS frontend
 *
 * Pourquoi 3 handlers distincts plutôt qu'un seul avec un paramètre 'type' :
 * granularité du nonce + lisibilité côté JS + facilité d'audit sécurité.
 */

add_action('wp_ajax_rankagre_batch_archives_category', function () {
    check_ajax_referer('rankagre_batch_archives');

    if (!current_user_can('manage_options')) {
        wp_send_json_error('insufficient_permissions', 403);
    }

    // v0.9.157 : voir rankagre_batch_generate ci-dessus pour le raisonnement.
    wp_raise_memory_limit('rankagre_static_gen');
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    @set_time_limit(120);

    // Rate limit : même règle que rankagre_batch_generate
    $user_id = get_current_user_id();
    $rl_key = 'rankagre_rl_arch_cat_' . $user_id;
    $rl_count = (int) get_transient($rl_key);
    $rl_limit = (int) apply_filters('rankagre_batch_rate_limit_per_minute', 600);
    if ($rl_count >= $rl_limit) {
        wp_send_json_error([
            'message' => 'rate_limit_exceeded',
            'limit' => $rl_limit,
            'retry_after_seconds' => 60,
        ], 429);
    }
    set_transient($rl_key, $rl_count + 1, 60);

    $offset = isset($_POST['offset']) ? absint(wp_unslash($_POST['offset'])) : 0;
    $batch_size = isset($_POST['batch_size']) ? max(1, min(50, absint(wp_unslash($_POST['batch_size'])))) : 10;

    $cap = (int) apply_filters('rankagre_categories_static_regen_cap', 500);
    if ($cap < 1) $cap = 1;

    // Récupération du total (capped) au premier appel
    $all_terms = get_terms([
        'taxonomy'   => 'category',
        'hide_empty' => true,
        'number'     => $cap,
        'orderby'    => 'term_id',
        'order'      => 'ASC',
    ]);
    if (is_wp_error($all_terms)) $all_terms = [];
    $total = count($all_terms);

    // Slice le batch demandé
    $batch_terms = array_slice($all_terms, $offset, $batch_size);

    $batch_count = 0;
    foreach ($batch_terms as $term) {
        try {
            if (regenerate_category_static_md($term)) {
                $batch_count++;
            }
        } catch (\Throwable $e) {
            // Skip cette catégorie mais continue le batch
        }
    }

    $processed_total = $offset + count($batch_terms);
    $done = count($batch_terms) < $batch_size || $processed_total >= $total;

    wp_send_json_success([
        'processed_total' => $processed_total,
        'total' => $total,
        'last_batch_count' => $batch_count,
        'done' => $done,
    ]);
});

add_action('wp_ajax_rankagre_batch_archives_tag', function () {
    check_ajax_referer('rankagre_batch_archives');

    if (!current_user_can('manage_options')) {
        wp_send_json_error('insufficient_permissions', 403);
    }

    // v0.9.157 : voir rankagre_batch_generate plus haut pour le raisonnement.
    wp_raise_memory_limit('rankagre_static_gen');
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    @set_time_limit(120);

    $user_id = get_current_user_id();
    $rl_key = 'rankagre_rl_arch_tag_' . $user_id;
    $rl_count = (int) get_transient($rl_key);
    $rl_limit = (int) apply_filters('rankagre_batch_rate_limit_per_minute', 600);
    if ($rl_count >= $rl_limit) {
        wp_send_json_error([
            'message' => 'rate_limit_exceeded',
            'limit' => $rl_limit,
            'retry_after_seconds' => 60,
        ], 429);
    }
    set_transient($rl_key, $rl_count + 1, 60);

    $offset = isset($_POST['offset']) ? absint(wp_unslash($_POST['offset'])) : 0;
    $batch_size = isset($_POST['batch_size']) ? max(1, min(50, absint(wp_unslash($_POST['batch_size'])))) : 10;

    $cap = (int) apply_filters('rankagre_tags_static_regen_cap', 500);
    if ($cap < 1) $cap = 1;

    $all_terms = get_terms([
        'taxonomy'   => 'post_tag',
        'hide_empty' => true,
        'number'     => $cap,
        'orderby'    => 'term_id',
        'order'      => 'ASC',
    ]);
    if (is_wp_error($all_terms)) $all_terms = [];
    $total = count($all_terms);

    $batch_terms = array_slice($all_terms, $offset, $batch_size);

    $batch_count = 0;
    foreach ($batch_terms as $term) {
        try {
            if (regenerate_tag_static_md($term)) {
                $batch_count++;
            }
        } catch (\Throwable $e) {
            // Skip mais continue
        }
    }

    $processed_total = $offset + count($batch_terms);
    $done = count($batch_terms) < $batch_size || $processed_total >= $total;

    wp_send_json_success([
        'processed_total' => $processed_total,
        'total' => $total,
        'last_batch_count' => $batch_count,
        'done' => $done,
    ]);
});

add_action('wp_ajax_rankagre_batch_archives_author', function () {
    check_ajax_referer('rankagre_batch_archives');

    if (!current_user_can('manage_options')) {
        wp_send_json_error('insufficient_permissions', 403);
    }

    // v0.9.157 : voir rankagre_batch_generate plus haut pour le raisonnement.
    wp_raise_memory_limit('rankagre_static_gen');
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    @set_time_limit(120);

    $user_id = get_current_user_id();
    $rl_key = 'rankagre_rl_arch_author_' . $user_id;
    $rl_count = (int) get_transient($rl_key);
    $rl_limit = (int) apply_filters('rankagre_batch_rate_limit_per_minute', 600);
    if ($rl_count >= $rl_limit) {
        wp_send_json_error([
            'message' => 'rate_limit_exceeded',
            'limit' => $rl_limit,
            'retry_after_seconds' => 60,
        ], 429);
    }
    set_transient($rl_key, $rl_count + 1, 60);

    $offset = isset($_POST['offset']) ? absint(wp_unslash($_POST['offset'])) : 0;
    $batch_size = isset($_POST['batch_size']) ? max(1, min(50, absint(wp_unslash($_POST['batch_size'])))) : 10;

    $cap = (int) apply_filters('rankagre_authors_static_regen_cap', 500);
    if ($cap < 1) $cap = 1;

    $all_authors = get_users([
        'has_published_posts' => ['post'],
        'number'              => $cap,
        'fields'              => 'all',
        'orderby'             => 'ID',
        'order'               => 'ASC',
    ]);
    $total = count($all_authors);

    $batch_authors = array_slice($all_authors, $offset, $batch_size);

    $batch_count = 0;
    foreach ($batch_authors as $author) {
        try {
            if (regenerate_author_static_md($author)) {
                $batch_count++;
            }
        } catch (\Throwable $e) {
            // Skip mais continue
        }
    }

    $processed_total = $offset + count($batch_authors);
    $done = count($batch_authors) < $batch_size || $processed_total >= $total;

    wp_send_json_success([
        'processed_total' => $processed_total,
        'total' => $total,
        'last_batch_count' => $batch_count,
        'done' => $done,
    ]);
});

/* === v0.9.111 : Handler AJAX pour supprimer tous les .md d'archives d'un type === */
add_action('wp_ajax_rankagre_archives_cleanup', function () {
    check_ajax_referer('rankagre_batch_archives');

    if (!current_user_can('manage_options')) {
        wp_send_json_error('insufficient_permissions', 403);
    }

    $type = sanitize_key((string) ($_POST['type'] ?? ''));
    if (!in_array($type, ['category', 'tag', 'author'], true)) {
        wp_send_json_error('invalid_type', 400);
    }

    $count = 0;
    if ($type === 'category') {
        $count = cleanup_all_categories_static_md();
    } elseif ($type === 'tag') {
        $count = cleanup_all_tags_static_md();
    } elseif ($type === 'author') {
        $count = cleanup_all_authors_static_md();
    }

    wp_send_json_success([
        'type' => $type,
        'deleted' => $count,
    ]);
});

/**
 * AJAX route : marque l'audit comme lancé.
 * Appelée par le JS quand l'utilisateur clique sur un lien isitagentready.com
 * dans l'admin. Utilise un nonce simple, pas de check de permissions strict
 * (tous les utilisateurs peuvent marquer cette option, c'est purement informatif).
 */
add_action('wp_ajax_rankagre_mark_audit_launched', function () {
    check_ajax_referer('rankagre_mark_audit_launched');

    if (!current_user_can('manage_options')) {
        wp_send_json_error('insufficient_permissions', 403);
    }

    update_option('rankagre_audit_launched', time(), false);
    wp_send_json_success(['marked' => true, 'timestamp' => time()]);
});

/**
 * v0.9.98 : Endpoint AJAX pour récupérer le contenu d'un bloc .htaccess injecté
 * par le plugin. Lecture seule, à la demande, pour l'aperçu UI.
 *
 * Sécurité (defense-in-depth) :
 *  1. check_ajax_referer : nonce obligatoire pour bloquer CSRF
 *  2. current_user_can('manage_options') : seul l'admin peut consulter
 *  3. block_id whitelist stricte : on ne lit que les marqueurs hardcodés
 *     du plugin, jamais des paths arbitraires fournis par le client
 *  4. Lecture via safe_read_file() : cap 5 Mo, vérifie existence/lisibilité
 *  5. Extraction par regex sur les marqueurs : on ne renvoie QUE le bloc
 *     du plugin, jamais le reste du .htaccess (autres plugins, blocs WP,
 *     règles custom de l'admin)
 *  6. wp_send_json : output échappé pour JSON safe, pas de risque XSS au render
 *
 * Pourquoi un endpoint séparé plutôt qu'un rendu PHP direct dans la page ?
 *  - Le contenu n'est PAS dans le HTML source de la page admin (pas leakable
 *    via les outils de monitoring/proxy qui peuvent logger le DOM source)
 *  - Permet un rafraîchissement à la demande sans recharger la page
 *  - Pattern cohérent avec rankagre_fetch_live_robots_txt qui fait un fetch HTTP
 */
add_action('wp_ajax_rankagre_fetch_htaccess_block', function () {
    check_ajax_referer('rankagre_fetch_htaccess_block');

    if (!current_user_can('manage_options')) {
        wp_send_json_error('insufficient_permissions', 403);
    }

    // Whitelist stricte des blocs lisibles. Pas de paths arbitraires.
    // Les marqueurs sont les MÊMES que ceux utilisés par inject_*() ci-dessus,
    // donc en synchro automatique si on en ajoute/renomme.
    $block_id = isset($_POST['block_id']) ? sanitize_key((string) $_POST['block_id']) : '';
    $known_blocks = [
        'main' => [
            'marker_start' => '# BEGIN WP Agent-Ready',
            'marker_end'   => '# END WP Agent-Ready',
            // Note : on doit exclure le marqueur "Filtrage Robots" qui partage
            // le préfixe "WP Agent-Ready". Géré par regex non-greedy + check.
        ],
        'filter' => [
            'marker_start' => '# BEGIN WP Agent-Ready · Filtrage Robots',
            'marker_end'   => '# END WP Agent-Ready · Filtrage Robots',
        ],
    ];

    if (!isset($known_blocks[$block_id])) {
        wp_send_json_error([
            'code'    => 'unknown_block',
            'message' => __('Unknown block identifier.', 'rankit-agent-ready'),
        ], 400);
    }

    $marker_start = $known_blocks[$block_id]['marker_start'];
    $marker_end   = $known_blocks[$block_id]['marker_end'];
    $path = rankagre_root_path('.htaccess');

    if (!file_exists($path)) {
        wp_send_json_success([
            'state'   => 'no_file',
            'message' => __('No .htaccess file at the site root.', 'rankit-agent-ready'),
            'path'    => '.htaccess',
        ]);
    }

    if (!is_readable($path)) {
        wp_send_json_error([
            'code'    => 'not_readable',
            'message' => __('.htaccess file is not readable (check permissions).', 'rankit-agent-ready'),
        ], 403);
    }

    if (!function_exists(__NAMESPACE__ . '\\safe_read_file')) {
        wp_send_json_error([
            'code'    => 'helper_missing',
            'message' => __('Internal helper unavailable.', 'rankit-agent-ready'),
        ], 500);
    }

    $content = safe_read_file($path);
    if ($content === null) {
        wp_send_json_error([
            'code'    => 'read_failed',
            'message' => __('Unable to read .htaccess (file unreadable or abnormally large).', 'rankit-agent-ready'),
        ], 500);
    }

    // Extraction du bloc demandé. Regex non-greedy pour ne capturer QUE le bloc
    // entre ses marqueurs spécifiques (le bloc "main" ne capture pas "Filtrage Robots"
    // grâce à `.*?` non-greedy qui s'arrête au premier "# END WP Agent-Ready" exact).
    $pattern = '#' . preg_quote($marker_start, '#') . '\R(.*?)\R' . preg_quote($marker_end, '#') . '#s';
    if (!preg_match($pattern, $content, $matches)) {
        wp_send_json_success([
            'state'   => 'absent',
            'message' => $block_id === 'filter'
                ? __('No filtering block currently injected. The master switch is probably disabled, or no bot is selected for blocking.', 'rankit-agent-ready')
                : __('No plugin block currently injected.', 'rankit-agent-ready'),
            'block_id' => $block_id,
        ]);
    }

    // Reconstruit le bloc complet (marqueurs inclus) pour affichage authentique
    $block_full = $marker_start . "\n" . $matches[1] . "\n" . $marker_end;

    // Stat le fichier pour donner un timestamp informatif (mtime, pas régénération réelle)
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    $mtime = @filemtime($path);

    wp_send_json_success([
        'state'    => 'present',
        'block'    => $block_full,
        'lines'    => substr_count($block_full, "\n") + 1,
        'mtime'    => $mtime ? (int) $mtime : null,
        'block_id' => $block_id,
    ]);
});

/**
 * Régénère tous les fichiers .md jumeaux pour les articles publiés.
 *
 * Durcissement v0.6.2 (C4 + M9) :
 *  - LOCK_EX sur file_put_contents (cohérence avec le reste du plugin)
 *  - Anti-récursion (static $running) au cas où un filtre tiers déclencherait save_post
 *    pendant l'exécution → boucle infinie évitée
 *  - Cap dur sur le nombre de posts (filtrable via rankagre_regenerate_max_posts,
 *    défaut 5000) pour éviter l'OOM sur sites > 10 000 articles
 *  - clean_post_cache après chaque post pour libérer la mémoire sans flush global
 *
 * Note : cette fonction n'est pas appelée par le plugin lui-même (l'AJAX batch est
 * utilisé à la place). Elle est exposée pour les développeurs qui voudraient
 * scripter une régénération via WP-CLI ou un cron custom.
 */
function regenerate_all_md(): int
{
    static $running = false;
    if ($running) return 0;
    $running = true;

    try {
        $post_types = apply_filters('rankagre_post_types', ['post', 'page']);
        $max_posts = (int) apply_filters('rankagre_regenerate_max_posts', 5000);
        if ($max_posts < 1) $max_posts = 5000;

        $posts = get_posts([
            'post_type' => $post_types,
            'post_status' => 'publish',
            'numberposts' => $max_posts,
            'orderby' => 'ID',
            'order' => 'ASC',
            'no_found_rows' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ]);

        $count = 0;
        foreach ($posts as $post) {
            try {
                // Mêmes règles que partout ailleurs (exclusions, contenus protégés).
                if (generate_md_for_post((int) $post->ID)) {
                    $count++;
                }
            } catch (\Throwable $e) {
                // Skip cet article mais continue (un échec ne doit pas tout bloquer)
            }
            clean_post_cache($post->ID);
        }
        return $count;
    } finally {
        $running = false;
    }
}

/**
 * Supprime tous les fichiers .md générés par le plugin.
 *
 * v0.9.101+ : ne scanne QUE le dossier wp-content/uploads/rankit-agent-ready/ qui
 * centralise désormais tous les .md du plugin (jumeaux articles dans posts/,
 * homepage index.md, feed.md, archives category-*.md). Plus de scan global
 * d'ABSPATH avec exclusions wp-admin/wp-includes/wp-content : on ne touche
 * QUE notre dossier dédié, ce qui garantit l'absence de suppression accidentelle
 * de .md légitimes d'autres plugins ou de l'utilisateur.
 *
 * Sécurité (héritée de la v0.6.2 + v0.9.101) :
 *  - Confinement strict dans le dossier upload du plugin
 *  - Rejet explicite des symlinks (protection escalade)
 *  - Vérification realpath qui reste dans le dossier upload
 *  - Cap anti-DoS (50 000 fichiers max scannés)
 */
function clean_all_md(): int
{
    if (!function_exists('\\RankitAgentReady\\static_root_dir')) return 0;
    $static_root = \RankitAgentReady\static_root_dir();
    if ($static_root === null) return 0;
    if (!is_dir($static_root)) return 0;

    $upload_real = realpath(rtrim($static_root, '/\\'));
    if ($upload_real === false) return 0;
    $upload_real_norm = rtrim($upload_real, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    $count = 0;
    $scanned = 0;
    $max_scan = (int) apply_filters('rankagre_iterator_max_files', 50000);
    try {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($static_root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            // Limite anti-DoS : on n'inspecte jamais plus de N fichiers (par défaut 50 000)
            if (++$scanned > $max_scan) break;

            if ($file->getExtension() !== 'md' || !$file->isFile()) continue;

            // Refuse les symlinks (protection escalade)
            if ($file->isLink()) continue;
            // Vérifie que le realpath reste sous le dossier upload du plugin
            $real = realpath($file->getPathname());
            if ($real === false) continue;
            if (strpos($real, $upload_real_norm) !== 0) continue;

            if (fs_delete($file->getPathname())) $count++;
        }
    } catch (\Throwable $e) {
        // Skip si erreur d'accès
    }
    return $count;
}

/**
 * Compte les .md générés par le plugin.
 *
 * v0.9.101+ : ne scanne QUE le dossier upload du plugin
 * (wp-content/uploads/rankit-agent-ready/), pas l'ensemble d'ABSPATH.
 */
function count_md_files(): int
{
    if (!function_exists('\\RankitAgentReady\\static_root_dir')) return 0;
    $static_root = \RankitAgentReady\static_root_dir();
    if ($static_root === null) return 0;
    if (!is_dir($static_root)) return 0;

    $upload_real = realpath(rtrim($static_root, '/\\'));
    if ($upload_real === false) return 0;
    $upload_real_norm = rtrim($upload_real, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    $count = 0;
    $scanned = 0;
    $max_scan = (int) apply_filters('rankagre_iterator_max_files', 50000);
    try {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($static_root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (++$scanned > $max_scan) break;

            if ($file->getExtension() !== 'md' || !$file->isFile()) continue;
            // Refuse les symlinks et les paths qui sortent du dossier upload
            if ($file->isLink()) continue;
            $real = realpath($file->getPathname());
            if ($real === false) continue;
            if (strpos($real, $upload_real_norm) !== 0) continue;

            $count++;
        }
    } catch (\Throwable $e) {}
    return $count;
}

/**
 * v0.9.120 : compte les .md correspondant aux post_types passés en argument.
 *
 * Contexte : avant 0.9.120, le compteur de la section « Stratégie 3 (hybride) »
 * affichait `count_md_files() / wp_count_posts(allowed_types)`. Comme
 * `count_md_files()` ratisse l'ensemble du dossier `rankit-agent-ready/`
 * (articles + pages + archives + index.md), le numérateur était trompeur
 * dès qu'on cochait/décochait un post_type. Exemple : décocher Articles
 * mais garder Pages laissait apparaître « 14 / 10 » alors que les 14 sont
 * en grande partie des articles déjà générés et 10 le compte des pages.
 *
 * Cette fonction filtre par type :
 *  - 'post'  → compte tous les .md du sous-dossier `posts/` (récursif),
 *              car la convention v0.9.101+ stocke les articles à
 *              `rankit-agent-ready/posts/{slug}.html.md` (cf. static_md_path_for_post).
 *  - 'page'  → compte les .md à plat à la racine de `rankit-agent-ready/`,
 *              en EXCLUANT :
 *                  • `index.md` (homepage, géré séparément)
 *                  • les préfixes `category-/tag-/author-` (archives)
 *                  • les .md du sous-dossier `posts/`
 *  - autres post_types : non comptés (pas de support pour custom post types
 *              dans cette version — à étendre si besoin futur).
 *
 * Les sécurités du pattern existant `count_md_files()` sont reproduites :
 *  - realpath() lock à l'upload dir → empêche les chemins qui sortent du dossier
 *  - SKIP_DOTS sur RecursiveDirectoryIterator
 *  - Refus des symlinks
 *  - Cap iterator_max_files filtrable (50000 par défaut)
 *
 * Aucun side-effect : lecture seule du filesystem.
 *
 * @param array $allowed_types Liste des post_types cochés par l'utilisateur.
 * @return int Nombre de .md correspondant strictement à ces types.
 */
function count_md_files_by_post_type(array $allowed_types): int
{
    $stats = md_generation_stats($allowed_types);
    return $stats['generated'];
}

/**
 * Statistiques de génération des .md statiques (v1.0.0-rc37).
 *
 * Avant : on comptait les fichiers présents sur disque (posts/ récursif +
 * index.md). Les pages étant elles aussi rangées dans posts/, la page
 * d'accueil statique était comptée deux fois (son .md + index.md), et les
 * .md orphelins (article dépublié, slug modifié) gonflaient le total :
 * « 179 / 178 ». On part désormais des contenus publiés éligibles et on
 * vérifie pour chacun que SON fichier existe. Le numérateur ne peut donc
 * jamais dépasser le dénominateur.
 *
 * Éligible = publié, du bon type, non protégé par mot de passe, non exclu
 * (meta box, taxonomie, rôle). La page d'accueil statique est servie par
 * index.md.
 *
 * @param array<int,string> $allowed_types Types de contenu servis en Markdown.
 * @return array{generated:int,eligible:int}
 */
function md_generation_stats(array $allowed_types): array
{
    static $memo = [];
    $key = implode(',', $allowed_types);
    if (isset($memo[$key])) return $memo[$key];

    $result = ['generated' => 0, 'eligible' => 0];
    if (!function_exists('\\RankitAgentReady\\static_root_dir')) return $result;
    $static_root = \RankitAgentReady\static_root_dir();
    if ($static_root === null) return $result;

    $allowed_types = array_values(array_filter(array_map('strval', $allowed_types)));
    if ($allowed_types === []) return $result;

    $ids = get_posts([
        'post_type'              => $allowed_types,
        'post_status'            => 'publish',
        'posts_per_page'         => -1,
        'fields'                 => 'ids',
        'no_found_rows'          => true,
        'update_post_term_cache' => false,
    ]);

    $front_id   = (get_option('show_on_front') === 'page') ? (int) get_option('page_on_front', 0) : 0;
    $index_path = rtrim($static_root, '/\\') . DIRECTORY_SEPARATOR . 'index.md';

    foreach ($ids as $id) {
        $post = get_post((int) $id);
        if (!$post instanceof \WP_Post) continue;
        if (get_post_meta($post->ID, '_rankagre_exclude', true)) continue;
        if (function_exists('\\RankitAgentReady\\is_protected_post') && \RankitAgentReady\is_protected_post($post)) continue;
        if (function_exists('\\RankitAgentReady\\rankagre_should_expose_markdown') && !\RankitAgentReady\rankagre_should_expose_markdown($post)) continue;

        $result['eligible']++;

        if ($front_id > 0 && $post->ID === $front_id) {
            if (is_file($index_path) && !is_link($index_path)) $result['generated']++;
            continue;
        }
        $path = \RankitAgentReady\static_md_path_for_post($post);
        if ($path !== null && is_file($path) && !is_link($path)) $result['generated']++;
    }

    $memo[$key] = $result;
    return $result;
}

/**
 * Lance les 4 tests de configuration et affiche un rapport diagnostique
 * détaillé (headers complets, premiers octets de la réponse, conseils).
 */
function run_self_tests(): void
{
    /* Durcissement M12 (v0.6.2) : headers de sécurité sur la page de tests.
       Cette page sort du HTML complet directement (pas via wp-admin/admin.php),
       donc WordPress n'applique pas ses headers admin. On envoie manuellement :
        - X-Frame-Options: SAMEORIGIN  → empêche le clickjacking via iframe
        - X-Content-Type-Options: nosniff → empêche le MIME-sniffing par le browser
        - Cache-Control no-store via nocache_headers() → empêche le cache navigateur
          ET les caches HTTP intermédiaires de stocker les résultats de tests
          (ils peuvent contenir l'URL de l'admin, des nonces, etc.) */
    nocache_headers();
    if (!headers_sent()) {
        header('X-Frame-Options: SAMEORIGIN');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
    }

    $home = home_url('/');
    $sample_post_url = '';
    /* 1.1.0 : on prend l'article publié le plus récent QUI est réellement servi
       en Markdown. Avant, un dernier article exclu ou protégé par mot de passe
       faisait échouer les tests 2 à 5 alors que tout fonctionnait. */
    $latest = get_posts(['numberposts' => 20, 'post_status' => 'publish', 'has_password' => false]);
    foreach ($latest as $rankagre_candidate) {
        if (function_exists(__NAMESPACE__ . '\\rankagre_should_expose_markdown')
            && !\RankitAgentReady\rankagre_should_expose_markdown($rankagre_candidate)) {
            continue;
        }
        $sample_post_url = get_permalink($rankagre_candidate);
        $rankagre_sample_post = $rankagre_candidate;
        break;
    }
    // La suite de la page (chemin du .md attendu, test 5) porte sur ce même article.
    $latest = isset($rankagre_sample_post) ? [$rankagre_sample_post] : [];
    $test_url = $sample_post_url ?: $home;

    // Pour la version .md, on ajoute .md à l'URL en gérant le cas .html
    if (preg_match('#\.html$#i', $test_url)) {
        $md_url = $test_url . '.md';
    } else {
        $md_url = rtrim($test_url, '/') . '.md';
    }

    $tests = [
        [
            'label' => __('Test 1: a human receives HTML', 'rankit-agent-ready'),
            'url' => $test_url,
            'headers' => ['User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15'],
            'expected_content_type' => 'text/html',
            'tip_fail' => __('If this test fails, your WordPress site is in a very unusual state. Check that the site responds normally to visitors.', 'rankit-agent-ready'),
        ],
        [
            'label' => __('Test 2: ClaudeBot receives Markdown (served as text/plain)', 'rankit-agent-ready'),
            'url' => $test_url,
            'headers' => ['User-Agent' => 'Mozilla/5.0 (compatible; ClaudeBot/1.0; +claudebot@anthropic.com)'],
            /* v1.0.0-rc28 : le forçage par User-Agent est servi en text/plain
               (contenu markdown identique) car certains pipelines de fetch
               (ChatGPT) rejettent un text/markdown non demandé. Seule la
               négociation EXPLICITE (Accept, .md, ?format) reçoit text/markdown. */
            'expected_content_type' => 'text/plain',
            'tip_fail' => __('User-Agent detection is not working. Check: (1) that the "User-Agent detection" option is checked, (2) that no cache plugin (WP Rocket, LiteSpeed Cache, etc.) serves a cached HTML version regardless of the User-Agent, (3) that your server does not filter User-Agents at Apache/Nginx level (mod_security, fail2ban), (4) that an anti-bot module (SecuPress "Block fake SEO bots" / "bad User-Agents", Wordfence) does not block this test. NOTE: this loopback test simulates a bot from your own server, so an anti-fake-bot module may legitimately block it WITHOUT affecting real AI bots (which come from the right IP addresses). Final check: ask ChatGPT or Perplexity to read a post from its URL.', 'rankit-agent-ready'),
        ],
        [
            'label' => __('Test 3: Accept: text/markdown works', 'rankit-agent-ready'),
            'url' => $test_url,
            'headers' => ['Accept' => 'text/markdown'],
            'expected_content_type' => 'text/markdown',
            'tip_fail' => __('Accept negotiation is not working. Check: (1) that WordPress permalinks are set to something other than "Plain" (Settings → Permalinks), (2) that no cache plugin caches the HTML version regardless of the Accept header, (3) that the "Clean .md URLs" and "Vary header" options are enabled.', 'rankit-agent-ready'),
        ],
        [
            'label' => __('Test 4: direct .md URL (HTTP)', 'rankit-agent-ready'),
            'url' => $md_url,
            'headers' => [],
            'expected_content_type' => 'text/markdown',
            'expected_status' => 200,
            'tip_fail' => __('The .md URL does not answer with 200. Possible causes: (1) a redirect (redirect_canonical from another plugin), (2) your .htaccess intercepts .md URLs BEFORE WordPress, (3) permalinks have not been refreshed. Fix: Settings → Permalinks → Save.', 'rankit-agent-ready'),
        ],
    ];

    ?>
    <!DOCTYPE html>
    <html <?php language_attributes(); ?>>
    <head>
        <meta charset="UTF-8">
        <title><?php esc_html_e('Rankit Agent Ready tests', 'rankit-agent-ready'); ?></title>
        <?php
        wp_register_style('rankagre-admin-tests', plugins_url('assets/css/admin-tests.css', RANKAGRE_PLUGIN_FILE), [], RANKAGRE_VERSION);
        wp_print_styles(['rankagre-admin-tests']);
        ?>
    </head>
    <body>
        <h1><?php esc_html_e('Rankit Agent Ready diagnostics', 'rankit-agent-ready'); ?></h1>
        <p><?php esc_html_e('5 tests: 4 HTTP requests sent from your server to itself to check content negotiation, then a check that the .md file exists on disk.', 'rankit-agent-ready'); ?></p>

        <!-- Environnement -->
        <div class="env-info">
            <h3><?php esc_html_e('Detected environment', 'rankit-agent-ready'); ?></h3>
            <dl>
                <dt><?php esc_html_e('Site URL', 'rankit-agent-ready'); ?></dt><dd><?php echo esc_html($home); ?></dd>
                <dt><?php esc_html_e('Test URL', 'rankit-agent-ready'); ?></dt><dd><?php echo esc_html($test_url); ?></dd>
                <dt><?php esc_html_e('Expected .md URL (test 4)', 'rankit-agent-ready'); ?></dt><dd><?php echo esc_html($md_url); ?></dd>
                <dt><?php esc_html_e('Permalink structure', 'rankit-agent-ready'); ?></dt><dd><code><?php echo esc_html(get_option('permalink_structure') ?: __('(plain, may cause problems)', 'rankit-agent-ready')); ?></code></dd>
                <dt><?php esc_html_e('Active plugin', 'rankit-agent-ready'); ?></dt><dd>v<?php echo esc_html(RANKAGRE_VERSION); ?></dd>
                <dt><?php esc_html_e('Request diagnostics', 'rankit-agent-ready'); ?></dt><dd><a href="<?php echo esc_url(wp_nonce_url(home_url('/?rankagre_debug=1'), 'rankagre_debug')); ?>" target="_blank" rel="noopener"><?php esc_html_e('Open the JSON diagnostics (administrators only)', 'rankit-agent-ready'); ?></a></dd>
                <dt>PHP</dt><dd><?php echo esc_html(PHP_VERSION); ?></dd>
                <dt>WordPress</dt><dd><?php echo esc_html(get_bloginfo('version')); ?></dd>
                <dt><?php esc_html_e('Static generation enabled', 'rankit-agent-ready'); ?></dt><dd><?php echo esc_html(get_plugin_setting('static_generation') ? __('Yes', 'rankit-agent-ready') : __('No', 'rankit-agent-ready')); ?></dd>
                <dt><?php esc_html_e('User-Agent detection enabled', 'rankit-agent-ready'); ?></dt><dd><?php echo esc_html(get_plugin_setting('detect_by_user_agent') ? __('Yes', 'rankit-agent-ready') : __('No', 'rankit-agent-ready')); ?></dd>
                <dt><?php esc_html_e('.md files generated', 'rankit-agent-ready'); ?></dt><dd><?php echo absint(count_md_files()); ?></dd>
                <?php if (!empty($latest)) :
                    $expected_md_path = static_md_path_for_post($latest[0]);
                    $md_exists = $expected_md_path && file_exists($expected_md_path);
                    ?>
                <dt><?php esc_html_e('.md of the latest post', 'rankit-agent-ready'); ?></dt>
                <dd>
                    <?php if ($expected_md_path) : ?>
                        <code><?php echo esc_html(str_replace(wp_normalize_path(WP_CONTENT_DIR), '/wp-content', wp_normalize_path($expected_md_path))); ?></code>
                        <span style="color: <?php echo esc_attr($md_exists ? '#16a34a' : '#dc2626'); ?>; font-weight:600">
                            <?php echo esc_html($md_exists ? __('✓ exists', 'rankit-agent-ready') : __('✗ MISSING (click "Regenerate")', 'rankit-agent-ready')); ?>
                        </span>
                    <?php endif; ?>
                </dd>
                <?php endif; ?>
            </dl>
        </div>

        <!-- Diagnostic serveur -->
        <div class="env-info">
            <h3><?php esc_html_e('Server diagnostics', 'rankit-agent-ready'); ?></h3>
            <dl>
                <?php
                $server_software = isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : __('(unknown)', 'rankit-agent-ready');
                ?>
                <dt><?php esc_html_e('HTTP server', 'rankit-agent-ready'); ?></dt><dd><code><?php echo esc_html($server_software); ?></code></dd>

                <?php if (function_exists('apache_get_modules')) :
                    $modules = apache_get_modules();
                    $needed = ['mod_rewrite', 'mod_headers', 'mod_mime'];
                    ?>
                <dt><?php esc_html_e('Required Apache modules', 'rankit-agent-ready'); ?></dt>
                <dd>
                    <?php foreach ($needed as $mod) :
                        $present = in_array($mod, $modules, true);
                        ?>
                        <span style="color: <?php echo esc_attr($present ? '#16a34a' : '#dc2626'); ?>;">
                            <?php echo $present ? '✓' : '✗'; ?> <?php echo esc_html($mod); ?>
                        </span>&nbsp;
                    <?php endforeach; ?>
                </dd>
                <?php else : ?>
                <dt><?php esc_html_e('Apache modules', 'rankit-agent-ready'); ?></dt><dd><?php esc_html_e('(apache_get_modules unavailable, probably nginx, LiteSpeed or PHP-FPM)', 'rankit-agent-ready'); ?></dd>
                <?php endif; ?>

                <?php
                // Délègue la détection au plugin principal qui gère 7 plugins de cache connus
                $detected_caches = detect_cache_plugins();
                $has_critical = false;
                $has_configurable = false;
                foreach ($detected_caches as $p) {
                    if ($p['level'] === 'critical') $has_critical = true;
                    if ($p['level'] === 'configurable') $has_configurable = true;
                }
                ?>
                <dt><?php esc_html_e('Active cache plugins', 'rankit-agent-ready'); ?></dt>
                <dd>
                    <?php if (empty($detected_caches)) : ?>
                        <span style="color: #16a34a;">✓ <?php esc_html_e('No cache plugin detected', 'rankit-agent-ready'); ?></span>
                    <?php else : ?>
                        <?php foreach ($detected_caches as $p) :
                            $color = match($p['level']) {
                                'critical' => '#dc2626',
                                'configurable' => '#ca8a04',
                                'compatible' => '#16a34a',
                                default => '#646970',
                            };
                            $icon = match($p['level']) {
                                'critical' => '⚠ ' . __('INCOMPATIBLE', 'rankit-agent-ready'),
                                'configurable' => '⚙ ' . __('Configurable', 'rankit-agent-ready'),
                                'compatible' => '✓ ' . __('Compatible', 'rankit-agent-ready'),
                                default => '·',
                            };
                            ?>
                            <div style="margin-bottom:4px;color:<?php echo esc_attr($color); ?>;font-weight:<?php echo esc_attr($p['level'] === 'critical' ? '600' : '400'); ?>">
                                <?php echo esc_html($icon); ?> : <?php echo esc_html($p['name']); ?>
                            </div>
                        <?php endforeach; ?>

                        <?php if ($has_critical || $has_configurable) : ?>
                            <div style="font-size:12px;color:#1d2327;background:#fff8e1;border-left:3px solid #ca8a04;padding:10px 14px;margin-top:10px;border-radius:0 4px 4px 0">
                                <?php echo wp_kses(__('<strong>Why it matters.</strong> HTML cache plugins, by nature, serve a pre-generated version of the content without looking at the User-Agent or the Accept header. This is what typically makes tests 2 and 3 fail (ClaudeBot and Accept: text/markdown receive cached HTML).', 'rankit-agent-ready'), ['code' => [], 'strong' => [], 'br' => []]); ?>
                                <br><br>
                                <?php echo wp_kses(__('<strong>Solution.</strong> Exclude AI User-Agents (GPTBot, ClaudeBot, PerplexityBot, etc.) from caching, so these requests go through the cache and are handled by PHP.', 'rankit-agent-ready'), ['code' => [], 'strong' => [], 'br' => []]); ?>
                                <br><br>
                                <?php echo wp_kses(__('<strong>Good to know.</strong> Even if tests 2 and 3 fail because of a cache, the direct <code>.md</code> URL (test 4) works, because it is a different, uncached URL. AI crawlers find it through the <code>&lt;link rel="alternate"&gt;</code> tag placed in the <code>&lt;head&gt;</code>.', 'rankit-agent-ready'), ['code' => [], 'strong' => [], 'br' => []]); ?>
                            </div>

                            <?php
                            /* 1.0.0 : le plugin n'écrit plus dans les réglages des
                               extensions de cache. Il indique où ajouter les
                               User-Agents IA, avec la liste prête à copier. */
                            $rankagre_cache_notes = array_filter($detected_caches, static function ($p) {
                                return !empty($p['manual_note']);
                            });
                            ?>
                            <?php if (!empty($rankagre_cache_notes)) : ?>
                                <ul style="margin:10px 0 0 18px;list-style:disc;font-size:12px">
                                    <?php foreach ($rankagre_cache_notes as $p) : ?>
                                        <li><strong><?php echo esc_html($p['name']); ?></strong> : <?php echo esc_html($p['manual_note']); ?></li>
                                    <?php endforeach; ?>
                                </ul>
                                <p style="margin:8px 0 4px;font-size:12px"><strong><?php esc_html_e('AI User-Agents to exclude from the cache (one per line):', 'rankit-agent-ready'); ?></strong></p>
                                <textarea readonly rows="6" class="large-text code" data-rankagre-select><?php echo esc_textarea(implode("\n", ai_user_agents())); ?></textarea>
                            <?php endif; ?>

                            <?php
                            // Détection LiteSpeed serveur (cache niveau serveur, indépendant du plugin)
                            $rankagre_ss = isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : '';
                            $is_litespeed_server = stripos($rankagre_ss, 'litespeed') !== false;
                            $htaccess_writable = file_exists(rankagre_root_path('.htaccess')) && fs_is_writable(rankagre_root_path('.htaccess'));
                            $htaccess_block_content = $htaccess_writable ? safe_read_file(rankagre_root_path('.htaccess')) : null;
                            // v0.9.139 : détection précise via rankagre_htaccess_has_main_block().
                            $htaccess_has_block = $htaccess_block_content !== null
                                && function_exists('\\RankitAgentReady\\rankagre_htaccess_has_main_block')
                                && \RankitAgentReady\rankagre_htaccess_has_main_block($htaccess_block_content);
                            ?>

                            <div style="margin-top:14px;border-top:1px solid #ddd;padding-top:14px">
                                <strong style="font-size:13px"><?php esc_html_e('Apache .htaccess rules (recommended)', 'rankit-agent-ready'); ?></strong>
                                <p style="font-size:12px;color:#646970;margin:6px 0 8px">
                                    <?php if ($is_litespeed_server) : ?>
                                        <strong style="color:#dc2626"><?php esc_html_e('LiteSpeed server detected.', 'rankit-agent-ready'); ?></strong>
                                        <?php esc_html_e('LSCache (LiteSpeed\'s server-level cache) runs BEFORE PHP, so the WP Fastest Cache and LiteSpeed Cache plugin exclusions are not enough. An .htaccess directive is required for LSCache to ignore AI bot requests.', 'rankit-agent-ready'); ?>
                                    <?php elseif ($has_critical) : ?>
                                        <?php esc_html_e('If the cache plugin configuration is not enough (typical case: server-level cache), an .htaccess block forces all caches to ignore AI bots.', 'rankit-agent-ready'); ?>
                                    <?php else : ?>
                                        <?php esc_html_e('The .htaccess block injects MIME types for .md files, protective HTTP headers (X-Robots-Tag, Content-Disposition), RFC 8288 Link headers, and cache exclusions for AI bots. Recommended even without a cache plugin, as it ensures all headers are sent at the Apache level (so they are present even when a static .md file is served without going through PHP).', 'rankit-agent-ready'); ?>
                                    <?php endif; ?>
                                </p>

                                <?php if (!$htaccess_writable) : ?>
                                    <div style="background:#fef2f2;border-left:3px solid #dc2626;padding:8px 12px;font-size:12px">
                                        <?php esc_html_e('The root .htaccess file is not writable. Ask your host to change the permissions, or add the block manually (see documentation).', 'rankit-agent-ready'); ?>
                                    </div>
                                <?php else : ?>
                                    <p style="margin:8px 0">
                                        <?php if ($htaccess_has_block) : ?>
                                            <span style="color:#16a34a;font-size:12px;font-weight:600">✓ <?php esc_html_e('.htaccess block active', 'rankit-agent-ready'); ?></span><br>
                                            <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_inject_htaccess'), 'rankagre_inject_htaccess')); ?>" class="button"><?php esc_html_e('Update .htaccess rules', 'rankit-agent-ready'); ?></a>
                                        <?php else : ?>
                                            <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_inject_htaccess'), 'rankagre_inject_htaccess')); ?>" class="button button-primary">
                                                <?php esc_html_e('Inject .htaccess rules', 'rankit-agent-ready'); ?>
                                            </a>
                                        <?php endif; ?>
                                    </p>
                                    <?php if ($htaccess_has_block) : ?>
                                        <p class="rankagre-destructive-link-wrap" style="text-align:left;margin-top:6px">
                                            <button type="button" class="rankagre-link-destructive" data-rankagre-show="rankagre-modal-remove-htaccess">
                                                <?php esc_html_e('Remove the .htaccess block', 'rankit-agent-ready'); ?>
                                            </button>
                                        </p>
                                    <?php endif; ?>
                                    <p style="font-size:11px;color:#646970;margin:6px 0 0">
                                        <?php esc_html_e('The block is added between # BEGIN / # END markers so it can be removed cleanly. No permanent change to .htaccess.', 'rankit-agent-ready'); ?>
                                    </p>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </dd>

                <?php
                // Statut .htaccess (référence visuelle seulement, l'action est dans Cache & Statique)
                $htaccess_writable_2 = file_exists(rankagre_root_path('.htaccess')) && fs_is_writable(rankagre_root_path('.htaccess'));
                $htaccess_block_content_2 = $htaccess_writable_2 ? safe_read_file(rankagre_root_path('.htaccess')) : null;
                // v0.9.139 : détection précise via rankagre_htaccess_has_main_block().
                $htaccess_has_block_2 = $htaccess_block_content_2 !== null
                    && function_exists('\\RankitAgentReady\\rankagre_htaccess_has_main_block')
                    && \RankitAgentReady\rankagre_htaccess_has_main_block($htaccess_block_content_2);
                ?>
                <dt><?php esc_html_e('Rankit Agent Ready .htaccess block', 'rankit-agent-ready'); ?></dt>
                <dd>
                    <?php if (!$htaccess_writable_2) : ?>
                        <span style="color:#dc2626">⚠ <?php esc_html_e('.htaccess file not writable', 'rankit-agent-ready'); ?></span>
                    <?php elseif ($htaccess_has_block_2) : ?>
                        <span style="color:#16a34a">✓ <?php esc_html_e('Block active', 'rankit-agent-ready'); ?></span>
                        <span style="font-size:12px;color:#646970"> · <?php esc_html_e('Manage in the Cache & Static tab', 'rankit-agent-ready'); ?></span>
                    <?php else : ?>
                        <span style="color:#646970">○ <?php esc_html_e('Not injected', 'rankit-agent-ready'); ?></span>
                        <span style="font-size:12px;color:#646970"> · <?php esc_html_e('To be injected in the Cache & Static tab', 'rankit-agent-ready'); ?></span>
                    <?php endif; ?>
                </dd>

                <?php
                // Détection Cloudflare via headers ou DNS
                $is_cloudflare = !empty($_SERVER['HTTP_CF_RAY']) || !empty($_SERVER['HTTP_CF_CONNECTING_IP']);
                ?>
                <dt><?php esc_html_e('Cloudflare in front of the site', 'rankit-agent-ready'); ?></dt>
                <dd>
                    <?php if ($is_cloudflare) : ?>
                        <span style="color: #ca8a04;">⚠ <?php esc_html_e('Detected: check that Cache Rules do not hide Accept negotiation', 'rankit-agent-ready'); ?></span>
                    <?php else : ?>
                        <span style="color: #16a34a;">✓ <?php esc_html_e('Not detected (on this admin request)', 'rankit-agent-ready'); ?></span>
                    <?php endif; ?>
                </dd>

                <?php
                // Test rapide de présence du .htaccess
                $htaccess_path = rankagre_root_path('.htaccess');
                $htaccess_exists = file_exists($htaccess_path);
                $htaccess_writable = $htaccess_exists && fs_is_writable($htaccess_path);
                ?>
                <dt><?php esc_html_e('Root .htaccess', 'rankit-agent-ready'); ?></dt>
                <dd>
                    <?php if ($htaccess_exists) : ?>
                        <span style="color: #16a34a;">✓ <?php esc_html_e('Present', 'rankit-agent-ready'); ?></span>
                        <?php if ($htaccess_writable) : ?><span style="color: #16a34a;"> · <?php esc_html_e('writable', 'rankit-agent-ready'); ?></span><?php else : ?><span style="color: #ca8a04;"> · <?php esc_html_e('read-only (normal on some hosts)', 'rankit-agent-ready'); ?></span><?php endif; ?>
                    <?php else : ?>
                        <span style="color: #ca8a04;"><?php esc_html_e('Missing (probably nginx or managed hosting without .htaccess)', 'rankit-agent-ready'); ?></span>
                    <?php endif; ?>
                </dd>
            </dl>

            <?php
            /* v1.0.0-rc30 : section connecteur plugins de sécurité. Ne rend
               rien si aucun plugin de sécurité connu n'est actif. */
            if (function_exists('\\RankitAgentReady\\rankagre_render_security_plugins_section')) {
                \RankitAgentReady\rankagre_render_security_plugins_section();
            }
            ?>
        </div>

        <?php
        $passed = 0;
        $results = [];

        foreach ($tests as $i => $t) {
            // Durcissement C2 (v0.6.2) : sslverify=true par défaut (loopback HTTPS).
            // Filtrable via rankagre_loopback_sslverify pour les sites en dev
            // avec certificats self-signed.
            $args = [
                'timeout' => 15,
                'redirection' => 0, // Important : ne PAS suivre les redirects pour voir le 301 du test 4
                'headers' => $t['headers'],
                'sslverify' => (bool) apply_filters('rankagre_loopback_sslverify', true),
            ];
            $response = wp_remote_get($t['url'], $args);
            $is_error = is_wp_error($response);
            $status = $is_error ? 0 : (int) wp_remote_retrieve_response_code($response);
            $headers_response = $is_error ? [] : wp_remote_retrieve_headers($response)->getAll();
            $content_type = isset($headers_response['content-type']) ? strtolower((string) $headers_response['content-type']) : '';
            $body = $is_error ? '' : wp_remote_retrieve_body($response);
            $body_preview = mb_substr($body, 0, 300);

            // Critère de succès : Content-Type contient le type attendu ET status 200
            $expected_status = $t['expected_status'] ?? 200;
            $passed_test = !$is_error
                && $status === $expected_status
                && strpos($content_type, $t['expected_content_type']) !== false;

            if ($passed_test) $passed++;
            $results[] = compact('t', 'is_error', 'status', 'headers_response', 'content_type', 'body_preview', 'passed_test', 'response');
        }

        // === Test 5 : vérification disque du .md jumeau ===
        // Test crucial : si le fichier existe mais le test 4 HTTP échoue,
        // c'est un problème de routing serveur (pas de génération).
        // Si le fichier n'existe pas, c'est un problème de génération statique.
        $disk_test_passed = false;
        $disk_test_message = '';
        $disk_test_path = '';
        $disk_test_size = 0;
        $disk_test_preview = '';
        if (!empty($latest)) {
            $expected_md = static_md_path_for_post($latest[0]);
            if ($expected_md) {
                $disk_test_path = $expected_md;
                if (file_exists($expected_md)) {
                    $disk_test_size = filesize($expected_md);
                    if ($disk_test_size > 100) {
                        $disk_test_passed = true;
                        $content = fs_read($expected_md, false, null, 0, 250);
                        $disk_test_preview = $content ?: '';
                        $disk_test_message = sprintf(
                            /* translators: %s: file size in bytes */
                            __('File present and readable (%s bytes).', 'rankit-agent-ready'),
                            number_format($disk_test_size)
                        );
                    } else {
                        $disk_test_message = sprintf(/* translators: %d: file size in bytes */ __('File present but suspicious (size = %d bytes, probably empty or corrupted). Regenerate the .md files (Cache & Static tab) to recreate it.', 'rankit-agent-ready'), (int) $disk_test_size);
                    }
                } else {
                    $disk_test_message = __('.md file MISSING at the expected location. Static generation did not write the file. Possible causes: (1) generation disabled in the settings, (2) insufficient permissions on the folder, (3) the "Regenerate" button was never clicked.', 'rankit-agent-ready');
                }
            } else {
                $disk_test_message = __('Cannot compute the expected disk path (post without a valid permalink).', 'rankit-agent-ready');
            }
        } else {
            $disk_test_message = __('No published post to test.', 'rankit-agent-ready');
        }

        if ($disk_test_passed) $passed++;

        // Résumé global (4 tests HTTP + 1 test disque = 5 tests)
        $total = count($tests) + 1;
        $summary_class = $passed === $total ? 'pass' : ($passed > 0 ? 'partial' : 'fail');
        ?>

        <div class="summary <?php echo esc_attr($summary_class); ?>">
            <strong><?php echo esc_html(sprintf(/* translators: 1: number of passed tests, 2: total number of tests */ __('Result: %1$d / %2$d tests passed', 'rankit-agent-ready'), (int) $passed, (int) $total)); ?></strong>
            <?php
            // Test 4 (URL .md HTTP) est l'index 3 dans $results
            $test4_passed = isset($results[3]) && $results[3]['passed_test'];
            $test1_passed = isset($results[0]) && $results[0]['passed_test'];
            ?>
            <?php if ($passed === $total) : ?>
                <p style="margin: 8px 0 0"><?php esc_html_e('Your installation is correctly configured. AI crawlers receive Markdown.', 'rankit-agent-ready'); ?></p>
            <?php elseif ($test4_passed && $test1_passed) : ?>
                <p style="margin: 8px 0 0">
                    <?php echo wp_kses(__('<strong>Good news:</strong> the most important tests (1 and 4) pass. Your site correctly serves HTML to humans and Markdown through <code>.md</code> URLs. Tests 2 and 3 probably fail because a cache plugin serves the static HTML version before Rankit Agent Ready can step in. This is not blocking: the <code>&lt;link rel="alternate" type="text/markdown"&gt;</code> tag in the <code>&lt;head&gt;</code> tells AI crawlers which <code>.md</code> URL to use.', 'rankit-agent-ready'), ['code' => [], 'strong' => [], 'br' => []]); ?>
                </p>
            <?php elseif ($passed === 0) : ?>
                <p style="margin: 8px 0 0"><?php esc_html_e('No test passes. The plugin is not serving Markdown at all. Check the tips under each test below.', 'rankit-agent-ready'); ?></p>
            <?php else : ?>
                <p style="margin: 8px 0 0"><?php esc_html_e('Partial configuration. Follow the tips under the failed tests below.', 'rankit-agent-ready'); ?></p>
            <?php endif; ?>
        </div>

        <?php
        foreach ($results as $r) :
            $t = $r['t'];
            $passed_test = $r['passed_test'];
            $class = $passed_test ? 'pass' : 'fail';
            $badge = $passed_test ? 'PASS' : 'FAIL';
        ?>
            <div class="test <?php echo esc_attr($class); ?>">
                <h3><?php echo esc_html($t['label']); ?> <span class="badge <?php echo esc_attr($class); ?>"><?php echo esc_html($badge); ?></span></h3>

                <div class="meta"><strong><?php esc_html_e('URL:', 'rankit-agent-ready'); ?></strong> <code><?php echo esc_html($t['url']); ?></code></div>

                <?php if (!empty($t['headers'])) : ?>
                <div class="meta"><strong><?php esc_html_e('Headers sent:', 'rankit-agent-ready'); ?></strong>
                    <?php foreach ($t['headers'] as $k => $v) : ?>
                        <code><?php echo esc_html($k . ': ' . $v); ?></code>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <div class="meta"><strong><?php esc_html_e('Expected:', 'rankit-agent-ready'); ?></strong> <code>HTTP <?php echo esc_attr((int) ($t['expected_status'] ?? 200)); ?> · Content-Type: <?php echo esc_html($t['expected_content_type']); ?></code></div>

                <div class="meta"><strong><?php esc_html_e('Received:', 'rankit-agent-ready'); ?></strong>
                    <?php if ($r['is_error']) : ?>
                        <code><?php esc_html_e('ERROR:', 'rankit-agent-ready'); ?> <?php echo esc_html($r['response']->get_error_message()); ?></code>
                    <?php else : ?>
                        <code>HTTP <?php echo esc_attr((int) $r['status']); ?> · Content-Type: <?php echo esc_html($r['content_type'] ?: __('(missing)', 'rankit-agent-ready')); ?></code>
                    <?php endif; ?>
                </div>

                <?php if (!$passed_test && !empty($t['tip_fail'])) : ?>
                    <div class="tip"><strong><?php esc_html_e('Tip:', 'rankit-agent-ready'); ?></strong> <?php echo esc_html($t['tip_fail']); ?></div>
                <?php endif; ?>

                <?php if (!$r['is_error']) : ?>
                <details>
                    <summary><?php esc_html_e('Show all response headers + start of the body', 'rankit-agent-ready'); ?></summary>
                    <pre><?php
                        echo esc_html("HTTP/{$r['status']}\n");
                        foreach ($r['headers_response'] as $k => $v) {
                            if (is_array($v)) $v = implode(', ', $v);
                            echo esc_html($k . ': ' . $v) . "\n";
                        }
                        echo "\n--- " . esc_html__('START OF BODY (first 300 characters)', 'rankit-agent-ready') . " ---\n";
                        echo esc_html($r['body_preview']);
                    ?></pre>
                </details>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

        <!-- Test 5 : vérification disque du .md jumeau -->
        <div class="test <?php echo esc_attr($disk_test_passed ? 'pass' : 'fail'); ?>">
            <h3><?php esc_html_e('Test 5: .md file present on disk', 'rankit-agent-ready'); ?> <span class="badge <?php echo esc_attr($disk_test_passed ? 'pass' : 'fail'); ?>"><?php echo esc_attr($disk_test_passed ? 'PASS' : 'FAIL'); ?></span></h3>

            <?php if ($disk_test_path) : ?>
            <div class="meta"><strong><?php esc_html_e('Expected path:', 'rankit-agent-ready'); ?></strong> <code><?php echo esc_html($disk_test_path); ?></code></div>
            <?php endif; ?>

            <div class="meta"><strong><?php esc_html_e('Result:', 'rankit-agent-ready'); ?></strong> <?php echo esc_html($disk_test_message); ?></div>

            <?php if ($disk_test_passed && $disk_test_preview) : ?>
            <details>
                <summary><?php esc_html_e('Show the first 250 characters of the .md file', 'rankit-agent-ready'); ?></summary>
                <pre><?php echo esc_html($disk_test_preview); ?></pre>
            </details>
            <?php endif; ?>

            <?php if (!$disk_test_passed) : ?>
                <div class="tip"><strong><?php esc_html_e('Tip:', 'rankit-agent-ready'); ?></strong> <?php esc_html_e('This test checks the file directly on disk (without HTTP). If test 4 fails BUT this test 5 passes, the file exists but Apache/nginx does not serve it correctly (server routing or .htaccess). If this test 5 fails, static generation did not run: regenerate the .md files in the Cache & Static tab.', 'rankit-agent-ready'); ?></div>
            <?php endif; ?>
        </div>

        <a class="back" href="<?php echo esc_url(admin_url('admin.php?page=rankit-agent-ready')); ?>">← <?php esc_html_e('Back to settings', 'rankit-agent-ready'); ?></a>
    </body>
    </html>
    <?php
}
