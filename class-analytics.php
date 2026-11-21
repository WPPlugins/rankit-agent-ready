<?php
/**
 * ============================================================================
 *  MARKDOWN FOR AGENTS : ANALYTICS IA
 * ============================================================================
 *
 * Logging asynchrone des hits des bots IA pour fournir des statistiques d'usage
 * dans le tableau de bord (Activité IA des 30 derniers jours).
 *
 * Architecture hybride :
 *  - Compteurs horaires en option WordPress (rankagre_hourly_stats) pour les graphiques
 *  - Table custom légère ({prefix}rankagre_post_hits) pour le top articles : seulement
 *    post_id + bot + count + last_hit, pas une ligne par hit (économie massive)
 *
 * Logging synchrone protégé par rate limiting (depuis v2.15.3) :
 *  - Avant 2.15.3, l'écriture passait par wp_schedule_single_event (cron WP) pour
 *    être asynchrone. Mais ça créait une vulnérabilité : un attaquant pouvait
 *    planifier des milliers d'events cron en bouclant des requêtes avec User-Agent
 *    falsifié, saturant la table wp_options.
 *  - Depuis 2.15.3, l'écriture est synchrone (incrément option + INSERT INDEX) mais
 *    précédée par 3 niveaux de rate limiting : par IP (60/min), global (10000/h),
 *    et endpoint rankagre_track_md (200/min/IP). Les opérations DB ne sont déclenchées
 *    que pour les hits qui passent ces 3 filtres.
 *  - Performance : l'écriture en DB après rate limiting prend moins de 5ms, négligeable
 *    devant la durée totale de la requête HTTP du bot.
 *
 * Rétention configurable par l'utilisateur :
 *  - 7, 30, 90, 365 jours, ou jamais (configurable dans Réglages > Configuration)
 *  - Cron quotidien purge les données plus anciennes que la rétention
 *
 * Conformité GDPR : aucune donnée personnelle (pas d'IP, pas de User-Agent complet,
 * juste le nom du bot identifié et l'URL de la page consultée).
 *
 * @package RankitAgentReady
 * @since 2.14.0
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) exit;

/**
 * Nom de la table custom pour le top articles.
 *
 * v0.9.999 — Durcissement de défense en profondeur :
 * On ne se contente pas de faire confiance à `$wpdb->prefix` (qui vient de
 * wp-config.php, donc admin-controlled et hors modèle de menace réaliste).
 * On valide quand même que le préfixe respecte la grammaire MySQL des
 * identifiants de table (alphanumérique + underscore uniquement) avant
 * d'interpoler dans des requêtes SQL.
 *
 * Si un préfixe corrompu était détecté (ce qui ne peut arriver qu'avec
 * accès en écriture à wp-config.php, situation où le plugin n'est plus
 * la cible utile), on déclenche une erreur PHP visible plutôt que
 * d'interpoler silencieusement une chaîne potentiellement dangereuse.
 *
 * @return string Nom complet de la table, garantie d'identifiant SQL safe.
 */
function get_post_hits_table(): string
{
    global $wpdb;
    $prefix = (string) $wpdb->prefix;
    // Grammaire stricte des identifiants MySQL : [a-zA-Z0-9_]
    // On exclut volontairement '$' (caractère valide MySQL mais inhabituel
    // dans WordPress et source potentielle de confusion).
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $prefix)) {
        // Cas pathologique : wp-config.php compromis ou mal configuré.
        // wp_die() plutôt qu'interpolation silencieuse d'une chaîne dangereuse.
        wp_die(
            esc_html__('Configuration WordPress invalide : $table_prefix doit contenir uniquement des caractères alphanumériques et underscore.', 'rankit-agent-ready'),
            '',
            ['response' => 500]
        );
    }
    return $prefix . 'rankagre_post_hits';
}

/**
 * Activation hook : crée la table custom analytics et planifie le cron de purge.
 *
 * v0.9.95 : extrait en fonction nommée (au lieu d'une closure register_activation_hook)
 * pour permettre l'orchestration centralisée depuis rankit-agent-ready.php (cf. F-009).
 * Le hook unique de rankit-agent-ready.php garantit l'ordre déterministe d'exécution
 * entre les différentes routines d'activation des modules.
 *
 * Idempotente : dbDelta gère les tables existantes (CREATE TABLE IF NOT EXISTS
 * sémantique sur le schéma), wp_next_scheduled évite la double-planification.
 * Utilise dbDelta pour gérer la création et les évolutions futures du schéma.
 */
function activate_analytics(): void
{
    global $wpdb;
    /* v0.9.999 — Helper blindé avec validation regex du préfixe. */
    $table = get_post_hits_table();
    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE $table (
        id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        post_id bigint(20) UNSIGNED NOT NULL,
        bot varchar(64) NOT NULL,
        hits bigint(20) UNSIGNED NOT NULL DEFAULT 1,
        last_hit datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY post_bot (post_id, bot),
        KEY last_hit (last_hit),
        KEY hits (hits)
    ) $charset_collate;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    // Planifier le cron de purge quotidien
    if (!wp_next_scheduled('rankagre_analytics_purge')) {
        wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', 'rankagre_analytics_purge');
    }
}

/**
 * Deactivation hook : on ne supprime PAS la table ni les données par défaut.
 * L'utilisateur peut le faire explicitement via Réglages > Tests & Outils > Supprimer les données analytics.
 * Cohérent avec le comportement WordPress standard (les options ne sont pas supprimées à la désactivation).
 *
 * v0.9.95 : extrait en fonction nommée pour orchestration centralisée (cf. F-009).
 */
function deactivate_analytics(): void
{
    // Désactiver le cron de purge (mais garder la table et les données)
    $timestamp = wp_next_scheduled('rankagre_analytics_purge');
    if ($timestamp) {
        wp_unschedule_event($timestamp, 'rankagre_analytics_purge');
    }
}

/**
 * Fonction publique : log un hit IA dans le système de stats.
 *
 * Conçue pour être appelable depuis n'importe quel point du plugin :
 *  - Hook template_redirect (pages dynamiques WP non-cachées)
 *  - send_markdown_headers (négociation HTTP qui sert du MD)
 *  - output_markdown_feed (route /feed/markdown/)
 *  - output_llms_txt (route /llms.txt)
 *  - output_web_bot_auth_directory (route Web Bot Auth)
 *  - Endpoint rankagre-track.php (fichiers .md statiques servis par Apache)
 *
 * SÉCURITÉ ANTI-DOS (durcie en v2.15.3) :
 *  Un attaquant pourrait spoofer User-Agent: ClaudeBot et boucler des requêtes
 *  pour saturer la base de données (cron WP, table rankagre_post_hits, option rankagre_hourly_stats).
 *  Trois protections empilées :
 *    1) Rate limit par IP : max 60 logs/minute par IP (transient WP, fenêtre glissante)
 *    2) Cap absolu global : max 10000 hits/heure tous IPs confondus (transient WP)
 *    3) Cap dur sur la taille de l'option rankagre_hourly_stats (déjà 720 entrées max)
 *
 * Vérifie automatiquement :
 *  - Le tracking est activé dans les settings
 *  - Le User-Agent courant est bien un bot IA reconnu
 *  - Pas en contexte admin / ajax / cron
 *  - L'IP n'a pas dépassé son quota
 *  - Le système global n'a pas dépassé son quota
 *
 * Anti-doublon : utilise une variable static pour ne logger qu'une fois par requête,
 * même si plusieurs hooks appellent cette fonction (cas où template_redirect ET
 * send_markdown_headers sont appelés sur la même requête).
 *
 * @param int $post_id ID du post concerné (0 si inconnu ou si requête home)
 * @param string $content_type 'html' ou 'markdown' pour distinguer le type servi
 * @return bool true si loggé avec succès, false sinon (rate-limited ou autre raison)
 */
function log_ai_hit(int $post_id = 0, string $content_type = 'unknown'): bool
{
    static $already_logged = false;
    if ($already_logged) return false;

    if (is_admin() || wp_doing_ajax() || wp_doing_cron()) return false;

    $settings = get_plugin_settings();
    if (empty($settings['analytics_enabled'])) return false;

    /* v1.0.0-rc22 : les requêtes loopback du self-check .htaccess portent un
       User-Agent de bot IA (nécessaire pour traverser les règles testées)
       mais ne sont PAS du trafic bot réel. Sans cette garde, chaque
       self-check créerait 1-2 hits GPTBot fantômes dans les stats locales
       ET le payload observatoire. */
    if (!empty($_SERVER['HTTP_X_RANKAGRE_SELF_CHECK'])) {
        return false;
    }

    /* v1.0.0-rc19 : garde 'detect_by_user_agent' CIBLÉE au lieu de globale.

       Avant rc19, ce toggle décoché court-circuitait TOUT le tracking IA,
       y compris les hits de VRAIE négociation (Accept: text/markdown,
       URL .md, ?format=markdown) et les accès aux ressources agent-ready
       dédiées (llms.txt, api-catalog, agent-skills…). Or ces hits ne
       dépendent PAS de la détection par User-Agent : le bot a explicitement
       demandé la ressource. Les perdre créait un angle mort sur la mesure
       d'adoption du standard Accept — précisément la métrique que le toggle
       décoché est censé rendre plus honnête.

       Désormais la garde ne s'applique qu'aux types PASSIFS ('html' et
       'homepage') : le bot n'a rien demandé de spécial, seule son
       identification passive par UA le trahit. Quand le toggle est décoché,
       ces hits sont pris en charge par log_ai_html_silent_hit() qui les
       route vers le bucket dédié 'html-silent' (angle mort mesuré, pas
       ignoré). Tous les autres content_types sont loggés normalement. */
    if (empty($settings['detect_by_user_agent'])
        && ($content_type === 'html' || $content_type === 'homepage')) {
        return false;
    }

    $bot_name = detect_ai_bot_name();
    if ($bot_name === null) return false;

    /* === Sampling configurable (v0.6.5, option UI v0.6.6) ===
       Permet aux sites avec un trafic IA très élevé de logger seulement 1 hit sur N
       au lieu de tous les tracker. Le filtre prend une valeur entre 0.0 et 1.0 :
        - 1.0 (défaut) : 100% des hits loggés (comportement historique)
        - 0.5          : 50% des hits loggés (1 sur 2)
        - 0.1          : 10% des hits loggés (1 sur 10)
        - 0.0          : 0% des hits loggés (équivalent à désactiver l'analytics)

       Implémentation : tirage random uniforme [0,1[ comparé au taux. Cohérent
       avec la pratique des plateformes de telemetry (Datadog, New Relic, Sentry).

       Avantage vs simple désactivation : préserve les TENDANCES statistiques
       (ratios par bot, distribution dans le temps, top articles) avec
       une charge réduite proportionnellement.

       v0.6.6 : la valeur par défaut du filtre vient maintenant de l'option BDD
       analytics_sampling_rate (stockée en int 0-100 pour lisibilité, convertie
       ici en float 0.0-1.0). Le filtre PHP custom garde la priorité, ce qui
       permet aux devs de forcer une valeur hors whitelist (ex: 0.25). */
    $rate_int = (int) ($settings['analytics_sampling_rate'] ?? 100);
    if ($rate_int < 0) $rate_int = 100;
    if ($rate_int > 100) $rate_int = 100;
    $default_rate = $rate_int / 100;
    $sampling_rate = (float) apply_filters('rankagre_analytics_sampling_rate', $default_rate);
    if ($sampling_rate <= 0.0) {
        return false;
    }
    if ($sampling_rate < 1.0) {
        // wp_rand : équivalent WP de mt_rand, requis par WPCS pour la review wp.org.
        $rand = wp_rand(0, PHP_INT_MAX) / PHP_INT_MAX;
        if ($rand >= $sampling_rate) {
            increment_rejected_counter('sampling');
            return false;
        }
    }

    /* === Rate limit par IP : max 5 logs/minute par IP ===
       Calibration v2.15.5 : 5 req/min couvre largement les bots IA légitimes
       (ClaudeBot, GPTBot, PerplexityBot crawlent à 1-3 req/min par site en moyenne)
       et bloque agressivement tout flooder. Filtrable via le filtre dédié pour
       les sites qui ont besoin d'assouplir (gros trafic légitime). */
    $rate_limit_per_ip = (int) apply_filters('rankagre_analytics_rate_limit_per_ip', 5);
    if ($rate_limit_per_ip > 0) {
        $ip_hash = get_client_ip_hash();
        if ($ip_hash !== null) {
            $key = 'rankagre_rl_ip_' . $ip_hash;
            $count = (int) get_transient($key);
            if ($count >= $rate_limit_per_ip) {
                /* IP a dépassé son quota minute. On rejette silencieusement
                   sans cas d'erreur (le bot reçoit toujours sa réponse, juste
                   pas loggée). C'est la bonne UX : ne pas signaler à l'attaquant
                   qu'il est rate-limité. */
                increment_rejected_counter('rate_limit_ip');
                return false;
            }
            set_transient($key, $count + 1, MINUTE_IN_SECONDS);
        }
    }

    /* === Cap global : max 1000 logs/heure tous IPs confondus ===
       Filet de sécurité ultime contre les attaques distribuées (botnet avec
       plusieurs IPs). 1000/h = ~16/min de hits réels logués au global, ce qui
       est cohérent avec un site recevant 10-30 bots IA distincts par jour. */
    $rate_limit_global = (int) apply_filters('rankagre_analytics_rate_limit_global', 1000);
    if ($rate_limit_global > 0) {
        $global_key = 'rankagre_rl_global';
        $global_count = (int) get_transient($global_key);
        if ($global_count >= $rate_limit_global) {
            increment_rejected_counter('rate_limit_global');
            return false;
        }
        set_transient($global_key, $global_count + 1, HOUR_IN_SECONDS);
    }

    $already_logged = true;

    /* Au lieu de wp_schedule_single_event() à chaque hit (qui écrit dans wp_options
       à chaque appel et peut saturer le cron WP), on écrit directement en synchrone.
       Les protections rate-limit en amont garantissent qu'on ne sera pas saturé.

       === Optim v0.6.5 : shutdown defer ===
       On déplace les 3 écritures BDD (increment_hourly_counter, increment_route_counter,
       increment_post_hit) du chemin synchrone vers le hook shutdown. Si fastcgi_finish_request
       est disponible (PHP-FPM standard), la réponse HTTP est envoyée au bot AVANT que les
       écritures BDD ne s'effectuent. Le bot ne « voit » plus le coût des écritures dans
       sa latence perçue.

       Filtrable via rankagre_analytics_defer_writes (défaut true) : un admin peut
       repasser en synchrone pour debug ou si son hébergeur a un comportement bizarre
       sur shutdown (rare mais possible). */
    $bot = sanitize_text_field($bot_name);
    $timestamp = time();

    if (apply_filters('rankagre_analytics_defer_writes', true)) {
        // Enqueue les paramètres pour traitement différé
        enqueue_deferred_hit($bot, $content_type, $post_id, $timestamp);
    } else {
        // Mode synchrone (legacy, accessible via filtre)
        increment_hourly_counter($bot, $timestamp);
        increment_route_counter($bot, $content_type, $timestamp);
        if ($post_id > 0) {
            increment_post_hit($post_id, $bot, $timestamp);
        }
    }

    return true;
}

/**
 * Enqueue un hit IA pour traitement différé via le hook shutdown.
 *
 * Stocke les paramètres en mémoire (variable static) sans toucher la BDD.
 * À la fin de la requête, le hook shutdown registered ci-dessous viendra
 * dépiler la queue et faire les écritures BDD réelles.
 *
 * @since 0.6.5
 *
 * @param string $bot          Nom du bot (sanitisé)
 * @param string $content_type Type de route ('markdown', 'llms-txt', 'web-bot-auth', etc.)
 * @param int    $post_id      ID du post si applicable, 0 sinon
 * @param int    $timestamp    Timestamp Unix du hit
 * @return void
 */
function enqueue_deferred_hit(string $bot, string $content_type, int $post_id, int $timestamp): void
{
    static $queue = [];
    static $hook_registered = false;

    $queue[] = [
        'bot'          => $bot,
        'content_type' => $content_type,
        'post_id'      => $post_id,
        'timestamp'    => $timestamp,
    ];

    // Enregistre le hook shutdown la 1re fois seulement (idempotent)
    if (!$hook_registered) {
        $hook_registered = true;
        add_action('shutdown', function () use (&$queue) {
            // Termine la réponse HTTP AVANT les écritures BDD si possible.
            // fastcgi_finish_request() est disponible sur PHP-FPM (configuration
            // moderne standard chez les hébergeurs sérieux : o2switch, OVH, etc.).
            // Sur mod_php (vieux setup), la fonction n'existe pas, on fait quand
            // même les écritures (synchrone effectif).
            if (function_exists('fastcgi_finish_request')) {
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
                @fastcgi_finish_request();
            }

            // Dépile et écrit (en pratique 1 seul élément à cause du static $already_logged
            // dans log_ai_hit, mais on défend contre les futurs cas d'usage)
            foreach ($queue as $hit) {
                try {
                    increment_hourly_counter($hit['bot'], $hit['timestamp']);
                    increment_route_counter($hit['bot'], $hit['content_type'], $hit['timestamp']);
                    if ($hit['post_id'] > 0) {
                        increment_post_hit($hit['post_id'], $hit['bot'], $hit['timestamp']);
                    }
                } catch (\Throwable $e) {
                    /* On avale les exceptions ici car shutdown est le dernier hook
                       et toute exception non gérée polluerait les logs serveur sans
                       que l'admin puisse rien y faire. Le pire cas est un hit perdu,
                       ce qui est acceptable pour des analytics (pas critique). */
                }
            }
            $queue = [];
        }, 99);
    }
}

/* ============================================================================
 *  v0.9.912 : TRACKING ÉTENDU À 3 CATÉGORIES DE CRAWLERS NON-IA
 *
 *  La v0.9.911 introduisait le tracking SEO (BLEXBot, Ahrefs, Semrush...).
 *  La v0.9.912 étend ce système à 3 catégories totales avec opt-in granulaire :
 *
 *    1. CATEGORY_SEO        : SEO commerciaux (Ahrefs, Semrush, BLEXBot, MJ12bot…)
 *                             → rankagre_other_route_stats.seo + setting track_seo_bots
 *    2. CATEGORY_SCRAPER    : Scrapers commerciaux & bots gourmands
 *                             (PetalBot, Sogou, Linguee, Zoominfo, Zyte, Seznam…)
 *                             → rankagre_other_route_stats.scraper + track_scraper_bots
 *    3. CATEGORY_SEARCH     : Search engines legit (Googlebot, Bingbot, Yandex,
 *                             Baidu, Applebot, BraveSearch, Mojeek, DuckDuckBot…)
 *                             → rankagre_other_route_stats.search + track_search_bots
 *
 *  Architecture pivot v0.9.912 :
 *   - L'option `rankagre_seo_route_stats` (v0.9.911) est MIGRÉE vers
 *     `rankagre_other_route_stats['seo']` automatiquement au boot si présente.
 *   - Un seul tableau d'options { day_key : { category : { bot : count } } }
 *     stocke les 3 catégories — réduit le nombre d'options BDD et simplifie
 *     les requêtes d'agrégation cross-catégorie.
 *   - Détection unifiée via detect_other_bot_name() qui retourne un tuple
 *     [category, bot_name] ou null. Permet de logger dans la bonne case dès
 *     la détection sans repasser sur les listes.
 *
 *  Garanties identiques à v0.9.911 :
 *   - Opt-in obligatoire (3 settings séparées pour granularité)
 *   - L'observatoire communautaire ne reçoit JAMAIS ces données non-IA
 *   - Stockage strictement séparé de rankagre_route_stats (stats IA)
 *   - Whitelist respectée : bots whitelistés non trackés (= search engines legit
 *     par défaut, sauf si l'admin a coché track_search_bots explicitement)
 * ============================================================================
 */

/**
 * v0.9.912 — Constantes des catégories de tracking non-IA.
 *
 * Préfixées RANKAGRE_BOT_CAT_ pour éviter toute collision avec d'autres plugins.
 * Valeurs choisies courtes pour réduire la taille de l'option BDD.
 */
const RANKAGRE_CAT_SEO     = 'seo';
const RANKAGRE_CAT_SCRAPER = 'scraper';
const RANKAGRE_CAT_SEARCH  = 'search';

/**
 * v0.9.912 — Liste exhaustive des catégories trackables non-IA.
 *
 * Source unique pour les boucles d'UI / settings / sanitization. Si un nouveau
 * type de bot émerge (ex: bots de fact-checking, bots de monitoring legal,
 * etc.), il suffit d'ajouter une entrée ici et de créer la fonction
 * bot_filter_xxx_list() correspondante.
 *
 * @return array<string, array{label:string,description:string,setting_key:string,list_fn:string}>
 * @since 0.9.912
 */
function tracking_categories(): array
{
    return [
        RANKAGRE_CAT_SEO => [
            'label'       => __('Crawlers SEO commerciaux', 'rankit-agent-ready'),
            'description' => __('Outils SEO payants (Ahrefs, Semrush, BLEXBot, MJ12bot, etc.)', 'rankit-agent-ready'),
            'setting_key' => 'track_seo_bots',
            'list_fn'     => __NAMESPACE__ . '\\bot_filter_seo_list',
        ],
        RANKAGRE_CAT_SCRAPER => [
            'label'       => __('Scrapers commerciaux et bots gourmands', 'rankit-agent-ready'),
            'description' => __('Bots qui consomment des ressources sans apporter de valeur (Petal, Sogou, Linguee, Zoominfo, Zyte, etc.)', 'rankit-agent-ready'),
            'setting_key' => 'track_scraper_bots',
            'list_fn'     => __NAMESPACE__ . '\\bot_filter_commercial_list',
        ],
        RANKAGRE_CAT_SEARCH => [
            'label'       => __('Search engines legit (lecture seule)', 'rankit-agent-ready'),
            'description' => __('Moteurs de recherche majeurs (Googlebot, Bingbot, Yandex, Baidu, Apple, Brave, etc.) — protégés contre tout blocage accidentel', 'rankit-agent-ready'),
            'setting_key' => 'track_search_bots',
            'list_fn'     => __NAMESPACE__ . '\\bot_filter_whitelist',
        ],
    ];
}

/**
 * v0.9.912 — Détecte le bot non-IA et sa catégorie depuis le User-Agent courant.
 *
 * Symétrique unifiée de detect_seo_bot_name() (v0.9.911) mais retourne aussi
 * la catégorie de bot. Permet de logger dans la bonne case sans re-scanner.
 *
 * Ordre de priorité : SEO → SCRAPER → SEARCH. Pourquoi cet ordre :
 *  - SEO en premier car ce sont les plus fréquents et les plus surveillés
 *  - SEARCH en dernier car la whitelist contient des patterns génériques
 *    (Bingbot match aussi BingPreview) — on veut d'abord matcher les plus
 *    spécifiques.
 *
 * Le filtre `rankagre_detect_other_bot_categories_order` (défaut
 * ['seo', 'scraper', 'search']) permet aux devs avancés de réordonner.
 *
 * @return array{0:string,1:string}|null [category, bot_name] ou null si non détecté
 * @since 0.9.912
 */
function detect_other_bot_name(): ?array
{
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
    if ($ua === '') return null;

    $order = (array) apply_filters(
        'rankagre_detect_other_bot_categories_order',
        [RANKAGRE_CAT_SEO, RANKAGRE_CAT_SCRAPER, RANKAGRE_CAT_SEARCH]
    );

    $cats = tracking_categories();
    foreach ($order as $cat) {
        if (!isset($cats[$cat])) continue;
        $list_fn = $cats[$cat]['list_fn'];
        if (!function_exists($list_fn)) continue;
        $patterns = array_keys(call_user_func($list_fn));
        foreach ($patterns as $bot_pattern) {
            if (stripos($ua, $bot_pattern) !== false) {
                return [$cat, $bot_pattern];
            }
        }
    }
    return null;
}

/**
 * v0.9.912 — Vérifie si le tracking d'une catégorie spécifique est activé.
 *
 * Cache statique par catégorie pour zéro coût supplémentaire à chaque appel
 * pendant la même requête HTTP. Symétrique de is_seo_tracking_enabled().
 *
 * @param string $category Une des constantes RANKAGRE_CAT_SEO, RANKAGRE_CAT_SCRAPER, RANKAGRE_CAT_SEARCH
 * @return bool true si le tracking de cette catégorie est activé
 * @since 0.9.912
 */
function is_other_tracking_enabled(string $category): bool
{
    static $cached = [];
    if (isset($cached[$category])) return $cached[$category];

    $cats = tracking_categories();
    if (!isset($cats[$category])) {
        $cached[$category] = false;
        return false;
    }

    if (!function_exists(__NAMESPACE__ . '\\get_plugin_setting')) {
        $cached[$category] = false;
        return false;
    }

    $cached[$category] = (bool) get_plugin_setting($cats[$category]['setting_key'], false);
    return $cached[$category];
}

/**
 * v0.9.912 — Helper de compat : l'ancien is_seo_tracking_enabled() de v0.9.911
 * pointe maintenant vers is_other_tracking_enabled(RANKAGRE_CAT_SEO). Préserve la
 * compatibilité avec tout code tiers qui aurait pu se brancher dessus.
 *
 * @return bool
 * @since 0.9.911
 * @deprecated 0.9.912 Use is_other_tracking_enabled(RANKAGRE_CAT_SEO) instead.
 */
function is_seo_tracking_enabled(): bool
{
    return is_other_tracking_enabled(RANKAGRE_CAT_SEO);
}

/**
 * v0.9.912 — Log un hit de crawler non-IA (toutes catégories).
 *
 * Remplace log_seo_hit() de v0.9.911. Le pattern reste identique :
 *  - Inerte en contexte admin/ajax/cron
 *  - Inerte si la catégorie détectée n'a pas son opt-in activé
 *  - Whitelist respectée (sauf pour RANKAGRE_CAT_SEARCH qui est la whitelist elle-même)
 *  - Écriture différée via shutdown hook si possible
 *
 * @return bool true si un hit a été loggé, false sinon
 * @since 0.9.912
 */
function log_other_hit(): bool
{
    static $already_logged = false;
    if ($already_logged) return false;

    if (is_admin() || wp_doing_ajax() || wp_doing_cron()) return false;

    $detected = detect_other_bot_name();
    if ($detected === null) return false;

    [$category, $bot_name] = $detected;

    /* Opt-in par catégorie : si l'admin n'a pas coché cette catégorie
       spécifique, on ne log pas. Permet à un admin de tracker uniquement
       les SEO sans payer le coût des Search engines (volume bien plus
       élevé pour les majors). */
    if (!is_other_tracking_enabled($category)) return false;

    /* Whitelist : si l'admin a explicitement whitelisté ce bot ET qu'on
       n'est pas en train de tracker la catégorie SEARCH (qui EST la
       whitelist), on skip. Cas pratique : un admin qui utilise Ahrefs
       pour son propre site coche Ahrefs en whitelist pour ne pas le
       voir comme "bot suspect" dans les stats SEO. */
    if ($category !== RANKAGRE_CAT_SEARCH &&
        function_exists(__NAMESPACE__ . '\\bot_filter_is_whitelisted') &&
        bot_filter_is_whitelisted($bot_name)) {
        return false;
    }

    $already_logged = true;
    $bot = sanitize_text_field($bot_name);
    $timestamp = time();

    if (apply_filters('rankagre_analytics_defer_writes', true)) {
        enqueue_deferred_other_hit($category, $bot, $timestamp);
    } else {
        increment_other_route_counter($category, $bot, $timestamp);
    }

    return true;
}

/**
 * v0.9.912 — Helper de compat : l'ancien log_seo_hit() de v0.9.911 pointe
 * maintenant vers log_other_hit() qui détecte automatiquement la catégorie.
 *
 * @return bool
 * @since 0.9.911
 * @deprecated 0.9.912 Use log_other_hit() instead.
 */
function log_seo_hit(): bool
{
    return log_other_hit();
}

/**
 * v0.9.912 — Enqueue un hit non-IA pour traitement différé via shutdown hook.
 * Symétrique de enqueue_deferred_seo_hit() étendu aux 3 catégories.
 *
 * @param string $category Une des constantes RANKAGRE_CAT_SEO, RANKAGRE_CAT_SCRAPER, RANKAGRE_CAT_SEARCH
 * @param string $bot      Nom du bot détecté
 * @param int    $timestamp Timestamp Unix du hit
 * @since 0.9.912
 */
function enqueue_deferred_other_hit(string $category, string $bot, int $timestamp): void
{
    static $queue = [];
    static $hook_registered = false;

    $queue[] = ['category' => $category, 'bot' => $bot, 'timestamp' => $timestamp];

    if (!$hook_registered) {
        $hook_registered = true;
        add_action('shutdown', function () use (&$queue) {
            if (function_exists('fastcgi_finish_request')) {
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
                @fastcgi_finish_request();
            }
            foreach ($queue as $item) {
                increment_other_route_counter($item['category'], $item['bot'], $item['timestamp']);
            }
            $queue = [];
        }, 99999);
    }
}

/**
 * v0.9.912 — Incrémente le compteur journalier pour un bot non-IA.
 *
 * Stockage en option BDD `rankagre_other_route_stats`, structure 3D :
 *   {
 *     '2026-06-04' : {
 *       'seo'     : { 'AhrefsBot' : 23, 'BLEXBot' : 12 },
 *       'scraper' : { 'PetalBot' : 5 },
 *       'search'  : { 'Googlebot' : 234, 'Bingbot' : 89 }
 *     }
 *   }
 *
 * Auto-pruning à 90 jours. Filet bytes 384 Ko (3x la limite v0.9.911 vu
 * qu'on stocke maintenant 3 catégories au lieu d'une).
 *
 * @param string $category Une des constantes RANKAGRE_CAT_SEO, RANKAGRE_CAT_SCRAPER, RANKAGRE_CAT_SEARCH
 * @param string $bot      Nom du bot
 * @param int    $timestamp Timestamp Unix du hit
 * @since 0.9.912
 */
function increment_other_route_counter(string $category, string $bot, int $timestamp): void
{
    $day_key = gmdate('Y-m-d', $timestamp);
    $stats = get_option('rankagre_other_route_stats', []);
    if (!is_array($stats)) $stats = [];

    if (!isset($stats[$day_key])) $stats[$day_key] = [];
    if (!isset($stats[$day_key][$category])) $stats[$day_key][$category] = [];
    if (!isset($stats[$day_key][$category][$bot])) $stats[$day_key][$category][$bot] = 0;
    $stats[$day_key][$category][$bot]++;

    /* Rétention 90 jours. */
    $cutoff_day = gmdate('Y-m-d', $timestamp - 90 * DAY_IN_SECONDS);
    foreach (array_keys($stats) as $key) {
        if ($key < $cutoff_day) unset($stats[$key]);
    }

    /* Filet bytes : 384 Ko (3x la limite v0.9.911 vu qu'on stocke 3 cats). */
    $max_bytes = (int) apply_filters('rankagre_other_route_stats_max_bytes', 393216);
    if ($max_bytes > 0 && strlen(maybe_serialize($stats)) > $max_bytes) {
        ksort($stats);
        $stats = array_slice($stats, -45, null, true);
    }

    update_option('rankagre_other_route_stats', $stats, false);
}

/**
 * v0.9.912 — Retourne les stats non-IA agrégées sur N jours pour une catégorie.
 *
 * Format de retour identique à get_seo_analytics_data() :
 *   [
 *     'total' => int,
 *     'by_bot' => ['AhrefsBot' => 234, ...],   // trié desc
 *     'daily' => ['2026-06-04' => ['AhrefsBot' => 23, ...]],
 *     'days_with_activity' => int,
 *   ]
 *
 * @param string $category Une des constantes RANKAGRE_CAT_SEO, RANKAGRE_CAT_SCRAPER, RANKAGRE_CAT_SEARCH
 * @param int    $days     Nombre de jours à inclure (défaut 30)
 * @return array
 * @since 0.9.912
 */
function get_other_analytics_data(string $category, int $days = 30): array
{
    $stats = get_option('rankagre_other_route_stats', []);
    if (!is_array($stats)) $stats = [];

    $cutoff_day = gmdate('Y-m-d', time() - $days * DAY_IN_SECONDS);

    $total = 0;
    $by_bot = [];
    $daily = [];
    $days_with_activity = 0;

    foreach ($stats as $day_key => $categories) {
        if (!is_string($day_key) || strlen($day_key) !== 10) continue;
        if ($day_key < $cutoff_day) continue;
        if (!is_array($categories)) continue;
        if (!isset($categories[$category]) || !is_array($categories[$category])) continue;

        $day_has_activity = false;
        foreach ($categories[$category] as $bot => $count) {
            $count = (int) $count;
            if ($count <= 0) continue;
            $total += $count;
            if (!isset($by_bot[$bot])) $by_bot[$bot] = 0;
            $by_bot[$bot] += $count;
            if (!isset($daily[$day_key])) $daily[$day_key] = [];
            $daily[$day_key][$bot] = $count;
            $day_has_activity = true;
        }
        if ($day_has_activity) $days_with_activity++;
    }

    arsort($by_bot);

    return [
        'total' => $total,
        'by_bot' => $by_bot,
        'daily' => $daily,
        'days_with_activity' => $days_with_activity,
    ];
}

/**
 * v0.9.912 — Compat : l'ancien get_seo_analytics_data() pointe maintenant vers
 * get_other_analytics_data(RANKAGRE_CAT_SEO). Préserve l'API publique de v0.9.911.
 *
 * @param int $days
 * @return array
 * @since 0.9.911
 * @deprecated 0.9.912 Use get_other_analytics_data(RANKAGRE_CAT_SEO, $days) instead.
 */
function get_seo_analytics_data(int $days = 30): array
{
    return get_other_analytics_data(RANKAGRE_CAT_SEO, $days);
}

/**
 * v0.9.912 — Migration automatique depuis rankagre_seo_route_stats (v0.9.911) vers
 * la nouvelle option rankagre_other_route_stats sous la clé 'seo'.
 *
 * Idempotente : safe d'appeler à chaque boot. Une fois la migration faite,
 * l'option rankagre_seo_route_stats est supprimée et un flag rankagre_v912_migrated
 * empêche les exécutions futures.
 *
 * Garantie zéro perte de données : on merge avec les données existantes
 * dans rankagre_other_route_stats (si présentes pour ce jour) plutôt que d'écraser.
 *
 * @since 0.9.912
 */
function migrate_v911_seo_stats(): void
{
    if (get_option('rankagre_v912_migrated', false)) return;

    $old_seo = get_option('rankagre_seo_route_stats', null);
    if (!is_array($old_seo) || empty($old_seo)) {
        // Pas de données legacy à migrer, on flag direct pour skipper au futur.
        update_option('rankagre_v912_migrated', true, false);
        return;
    }

    $new_other = get_option('rankagre_other_route_stats', []);
    if (!is_array($new_other)) $new_other = [];

    foreach ($old_seo as $day_key => $bots) {
        if (!is_string($day_key) || strlen($day_key) !== 10) continue;
        if (!is_array($bots)) continue;

        if (!isset($new_other[$day_key])) $new_other[$day_key] = [];
        if (!isset($new_other[$day_key][RANKAGRE_CAT_SEO])) $new_other[$day_key][RANKAGRE_CAT_SEO] = [];

        foreach ($bots as $bot => $count) {
            if (!isset($new_other[$day_key][RANKAGRE_CAT_SEO][$bot])) {
                $new_other[$day_key][RANKAGRE_CAT_SEO][$bot] = 0;
            }
            $new_other[$day_key][RANKAGRE_CAT_SEO][$bot] += (int) $count;
        }
    }

    update_option('rankagre_other_route_stats', $new_other, false);
    delete_option('rankagre_seo_route_stats'); // cleanup de l'ancienne option
    update_option('rankagre_v912_migrated', true, false);
}
add_action('init', __NAMESPACE__ . '\\migrate_v911_seo_stats', 1);

/**
 * Retourne un hash court de l'IP du client courant pour le rate limiting.
 * On hash plutôt que de stocker l'IP en clair pour la conformité RGPD :
 * l'IP elle-même n'est jamais persistée, seul le hash sert de clé de transient.
 *
 * L'empreinte est calculée par wp_hash() (clé propre au site) pour empêcher la corrélation entre sites.
 *
 * @return string|null Hash hex 16 caractères, ou null si l'IP n'est pas détectable
 */
function get_client_ip_hash(): ?string
{
    /* Détection de l'IP réelle. On considère REMOTE_ADDR uniquement par défaut.
       Si le site est derrière un reverse proxy (Cloudflare, nginx), l'admin peut
       activer la prise en compte de X-Forwarded-For via :
         - L'option settings 'trust_proxy_ip' (case à cocher dans Configuration)
         - OU le filtre programmatique rankagre_trust_x_forwarded_for */
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';

    $settings = get_plugin_settings();
    $trust_proxy = !empty($settings['trust_proxy_ip']);
    $trust_proxy = apply_filters('rankagre_trust_x_forwarded_for', $trust_proxy);

    if ($trust_proxy) {
        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $ip = sanitize_text_field(wp_unslash($_SERVER['HTTP_CF_CONNECTING_IP']));
        } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            /* X-Forwarded-For peut contenir plusieurs IPs séparées par des virgules.
               v1.0.0-rc35 (audit sécurité) : on prend la DERNIÈRE (celle ajoutée
               par le proxy de confiance qui nous précède). La première est
               librement choisie par le client et survit à tout proxy qui
               AJOUTE l'en-tête (nginx proxy_add_x_forwarded_for, Cloudflare) :
               elle permettait de faire tourner la clé du rate-limit à chaque
               requête et de multiplier les transients rankagre_rl_*. */
            $xff = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR']));
            $parts = array_values(array_filter(array_map('trim', explode(',', $xff))));
            $ip = $parts !== [] ? end($parts) : '';
        }
    }

    if (empty($ip)) return null;
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return null;

    /* === Empreinte d'IP via wp_hash() (HMAC avec une clé propre au site,
       fournie par l'API WordPress ; aucune constante d'authentification
       n'est lue directement par le plugin). Historique ci-dessous. ===
       Historique : md5 puis HMAC SHA-256 avec une clé du site ; remplacé
       par wp_hash(), qui fournit le même HMAC via l'API WordPress.
       Le tronquage à 16 hex chars (64 bits utiles) reste suffisant pour
       distinguer ~4 milliards d'IPs sans collision, tout en limitant la taille
       des clés transient (rankagre_rl_<hash> est utilisé comme clé d'option WP).
       
       Migration : les anciennes clés transient md5() expireront naturellement
       sous 60s à 1h selon le contexte, donc pas de désynchronisation visible.
       Ne pas changer le format de tronquage sans réinitialiser les analytics. */
    return substr(wp_hash($ip), 0, 16);
}

/**
 * Incrémente le compteur de rejets pour le motif donné.
 *
 * Stocké dans une option WP `rankagre_rejected_stats` au format :
 *   {
 *     'rate_limit_ip': { '2026-04-29 14': 23 },
 *     'rate_limit_global': { '2026-04-29 14': 5 },
 *     'rate_limit_endpoint': { '2026-04-29 14': 12 }
 *   }
 *
 * Permet de détecter visuellement une attaque dans le dashboard : si vous voyez
 * 200 rejets en une heure, quelqu'un a essayé de flooder le tracking.
 *
 * Cap à 720 heures (30 jours) en mémoire pour limiter la taille de l'option.
 *
 * @param string $reason 'rate_limit_ip', 'rate_limit_global', ou 'rate_limit_endpoint'
 */
function increment_rejected_counter(string $reason): void
{
    $valid_reasons = ['rate_limit_ip', 'rate_limit_global', 'rate_limit_endpoint'];
    if (!in_array($reason, $valid_reasons, true)) return;

    $hour_key = gmdate('Y-m-d H');
    $stats = get_option('rankagre_rejected_stats', []);
    if (!is_array($stats)) $stats = [];

    if (!isset($stats[$reason])) $stats[$reason] = [];
    if (!isset($stats[$reason][$hour_key])) $stats[$reason][$hour_key] = 0;
    $stats[$reason][$hour_key]++;

    /* Cap à 720 heures (30 jours) par motif pour limiter la taille de l'option.
       Tri puis slice pour garder uniquement les 720 entrées les plus récentes. */
    foreach ($stats as $key => $hourly) {
        if (count($hourly) > 720) {
            ksort($stats[$key]);
            $stats[$key] = array_slice($stats[$key], -720, null, true);
        }
    }

    update_option('rankagre_rejected_stats', $stats, false); // autoload=false (option lourde)
}

/**
 * Récupère les stats de rejets pour la période demandée.
 *
 * @param int $hours Nombre d'heures à inclure (default 24h)
 * @return array{total: int, by_reason: array<string,int>, last_hour: int}
 */
function get_rejected_stats(int $hours = 24): array
{
    $stats = get_option('rankagre_rejected_stats', []);
    if (!is_array($stats)) $stats = [];

    $cutoff_hour = gmdate('Y-m-d H', time() - $hours * HOUR_IN_SECONDS);
    $current_hour = gmdate('Y-m-d H');

    $total = 0;
    $by_reason = [
        'rate_limit_ip' => 0,
        'rate_limit_global' => 0,
        'rate_limit_endpoint' => 0,
    ];
    $last_hour = 0;

    foreach ($stats as $reason => $hourly) {
        if (!is_array($hourly)) continue;
        if (!isset($by_reason[$reason])) continue; // motif inconnu, on ignore

        foreach ($hourly as $hour_key => $count) {
            if ($hour_key < $cutoff_hour) continue;
            $count = (int) $count;
            $total += $count;
            $by_reason[$reason] += $count;
            if ($hour_key === $current_hour) {
                $last_hour += $count;
            }
        }
    }

    return [
        'total' => $total,
        'by_reason' => $by_reason,
        'last_hour' => $last_hour,
    ];
}

/**
 * Endpoint léger : tracking des .md statiques accédés par des bots IA.
 *
 * Déclenché via .htaccess uniquement quand un bot IA reconnu accède à un .md.
 * Les visiteurs humains continuent d'accéder au .md en direct (zéro PHP).
 *
 * Workflow :
 *  1. Apache reçoit GET /article.md avec User-Agent ClaudeBot
 *  2. .htaccess détecte UA bot IA + .md + fichier existant → rewrite vers index.php?rankagre_track_md=/article.md
 *  3. WordPress charge ce hook tôt (init priorité 1)
 *  4. On log le hit, puis on lit et renvoie le .md original (avec bons headers)
 *  5. Le bot reçoit son Markdown, on a notre log
 *
 * Sécurité :
 *  - Validation stricte du path (pas de path traversal)
 *  - Le path doit pointer dans ABSPATH
 *  - Le fichier doit avoir l'extension .md
 *  - Le fichier doit exister et être readable
 *  - Si validation échoue : 404 silencieux
 */
add_action('init', function () {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public front-end URL parameter requested by anonymous visitors and crawlers (set by the plugin rewrite rules or typed in the URL): no user session, so no nonce can exist, and no user data is changed.
    if (!isset($_GET['rankagre_track_md']) || !is_string($_GET['rankagre_track_md'])) return;

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public front-end URL parameter requested by anonymous visitors and crawlers (set by the plugin rewrite rules or typed in the URL): no user session, so no nonce can exist, and no user data is changed.
    $requested_path = sanitize_text_field(wp_unslash($_GET['rankagre_track_md']));

    /* === Sécurité (v0.6.2, durcissement I2) ===
       Validation CHEAP du path AVANT le rate limit, pour deux raisons :
        1) Un attaquant qui spoof User-Agent: ClaudeBot et envoie des paths bidons
           (?rankagre_track_md=../../etc/passwd) ne doit pas consommer le quota IP des
           bots légitimes : on rejette immédiatement avec 404 sans toucher au
           transient de rate limit.
        2) Les checks ci-dessous sont O(1) en strpos/preg_match, donc même un flood
           de 1000 requêtes/sec coûte moins qu'une seule lecture realpath/transient. */

    // Sécurité 1 : pas de path traversal
    if (strpos($requested_path, '..') !== false) {
        status_header(404);
        exit;
    }
    if (strpos($requested_path, "\0") !== false) {
        status_header(404);
        exit;
    }
    // Refus aussi des caractères de contrôle (CR/LF d'injection header, etc.)
    if (preg_match('#[\x00-\x1f\x7f]#', $requested_path)) {
        status_header(404);
        exit;
    }

    // Sécurité 2 : extension .md obligatoire
    if (!preg_match('/\.md$/i', $requested_path)) {
        status_header(404);
        exit;
    }

    // Sécurité 3 : longueur raisonnable (un permalink WordPress dépasse rarement 200 chars)
    if (strlen($requested_path) > 500) {
        status_header(404);
        exit;
    }

    /* Rate limit APRÈS la validation cheap, AVANT l'I/O coûteuse (realpath, file_exists).
       Empêche un attaquant de saturer le serveur avec des requêtes ?rankagre_track_md=...
       passant la validation. Quota séparé du log_ai_hit pour permettre un quota plus
       serré sur cet endpoint sensible (15 req/min/IP par défaut, soit 3x le palier IP
       standard pour absorber les pics légitimes de crawl). */
    $endpoint_limit = (int) apply_filters('rankagre_track_md_rate_limit', 15);
    if ($endpoint_limit > 0) {
        $ip_hash = get_client_ip_hash();
        if ($ip_hash !== null) {
            $key = 'rankagre_rl_track_' . $ip_hash;
            $count = (int) get_transient($key);
            if ($count >= $endpoint_limit) {
                increment_rejected_counter('rate_limit_endpoint');
                status_header(429); // Too Many Requests
                header('Retry-After: 60');
                exit;
            }
            set_transient($key, $count + 1, MINUTE_IN_SECONDS);
        }
    }

    /* Sécurité 4 (1.0.0) : l'URL demandée est convertie en chemin disque à
       partir de wp_upload_dir() (et non d'ABSPATH) : fonctionne même quand
       uploads est hors de la racine WordPress ou sur une autre URL. Seuls les
       fichiers générés par le plugin (dossier du plugin dans uploads) et un
       llms.txt racine peuvent être servis par ce point d'entrée. */
    $requested_path = '/' . ltrim($requested_path, '/');
    $real_path = false;
    $rankagre_static_dir = static_root_dir();
    $rankagre_static_url_path = (string) wp_parse_url((string) static_root_url(), PHP_URL_PATH);
    if ($rankagre_static_dir !== null && $rankagre_static_url_path !== '' && strpos($requested_path, $rankagre_static_url_path) === 0) {
        $real_path = realpath($rankagre_static_dir . substr($requested_path, strlen($rankagre_static_url_path)));
        $rankagre_static_real = realpath($rankagre_static_dir);
        if ($real_path !== false && ($rankagre_static_real === false
            || strpos($real_path, rtrim($rankagre_static_real, '/\\') . DIRECTORY_SEPARATOR) !== 0)) {
            $real_path = false; // hors du dossier du plugin : tentative de traversal
        }
    } else {
        $rankagre_home_path = trailingslashit((string) wp_parse_url(home_url('/'), PHP_URL_PATH));
        if ($requested_path === $rankagre_home_path . 'llms.txt') {
            $real_path = realpath(rankagre_root_path('llms.txt'));
        }
    }
    if ($real_path === false) {
        status_header(404);
        exit;
    }
    if (!is_file($real_path) || !is_readable($real_path)) {
        status_header(404);
        exit;
    }

    // Tout est bon : log le hit
    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        // Tenter d'identifier le post_id à partir du path (ex: /article.md → post slug "article")
        $post_id = 0;
        $slug = basename($requested_path, '.md');
        if ($slug !== '' && $slug !== 'index') {
            $post = get_page_by_path($slug, OBJECT, ['post', 'page']);
            if ($post instanceof \WP_Post) {
                $post_id = $post->ID;
            }
        }
        log_ai_hit($post_id, 'markdown-static');
    }

    // Sert le .md avec les bons headers
    header('Content-Type: text/markdown; charset=UTF-8');
    header('Content-Disposition: inline');
    header('X-Rankagre-Tracked: 1');
    if (!apply_filters('rankagre_index_md_files', false)) {
        header('X-Robots-Tag: noindex, nofollow');
    }
    header('Content-Length: ' . filesize($real_path));

    fs_readfile($real_path);
    exit;
}, 1);

/**
 * Endpoint léger : tracking des llms.txt physiques accédés par des bots IA.
 *
 * Déclenché via .htaccess uniquement quand un bot IA reconnu accède à un llms.txt
 * physique existant. Les visiteurs humains continuent d'accéder au fichier en direct
 * (zéro PHP). Si aucun fichier physique n'existe, cette règle .htaccess ne se déclenche
 * pas et c'est la rewrite WordPress standard qui prend le relais (output_llms_txt).
 *
 * Workflow :
 *  1. Apache reçoit GET /llms.txt avec User-Agent ClaudeBot
 *  2. Le fichier llms.txt physique existe à la racine (RewriteCond -f matche)
 *  3. .htaccess rewrite vers index.php?rankagre_track_llms=1
 *  4. WordPress charge ce hook tôt (init priorité 1)
 *  5. On log le hit, puis on lit et renvoie le fichier physique avec les bons headers
 *
 * Sécurité :
 *  - Rate limit prioritaire (15 req/min/IP par défaut) AVANT l'I/O fichier
 *  - Le fichier doit exister physiquement (sinon 404)
 *  - Pas de path traversal possible (le path est figé sur ABSPATH/llms.txt)
 */
add_action('init', function () {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public front-end URL parameter requested by anonymous visitors and crawlers (set by the plugin rewrite rules or typed in the URL): no user session, so no nonce can exist, and no user data is changed.
    if (!isset($_GET['rankagre_track_llms'])) return;

    /* Rate limit prioritaire AVANT l'I/O fichier. Réutilise le même quota que
       l'endpoint rankagre_track_md (15 req/min/IP) car c'est le même type d'attaque
       potentielle (saturation par flood). */
    $endpoint_limit = (int) apply_filters('rankagre_track_md_rate_limit', 15);
    if ($endpoint_limit > 0) {
        $ip_hash = get_client_ip_hash();
        if ($ip_hash !== null) {
            $key = 'rankagre_rl_track_' . $ip_hash;
            $count = (int) get_transient($key);
            if ($count >= $endpoint_limit) {
                increment_rejected_counter('rate_limit_endpoint');
                status_header(429); // Too Many Requests
                header('Retry-After: 60');
                exit;
            }
            set_transient($key, $count + 1, MINUTE_IN_SECONDS);
        }
    }

    $llms_path = rankagre_root_path('llms.txt');
    if (!is_file($llms_path) || !is_readable($llms_path)) {
        status_header(404);
        exit;
    }

    // Tout est bon : log le hit (post_id=0 car llms.txt n'est pas un article)
    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        log_ai_hit(0, 'llms-txt');
    }

    // Sert le fichier llms.txt avec les bons headers
    header('Content-Type: text/plain; charset=UTF-8');
    header('Content-Disposition: inline');
    header('X-Rankagre-Tracked: 1');
    header('X-Content-Type: llms-txt', false);
    rankagre_signature_header(); // v1.0.0-rc27 : signature du plugin sur les reponses qu'il faconne
    header('Vary: Accept', false);
    header('Content-Length: ' . filesize($llms_path));

    fs_readfile($llms_path);
    exit;
}, 1);

/*
 * v0.9.901 : tracking des fichiers physiques llms-full.txt et sitemap-md.xml.
 * Mêmes contraintes que rankagre_track_llms : Apache sert le fichier directement
 * pour les visiteurs humains (zéro PHP, le .htaccess WP standard avec !-f le
 * permet) ; pour les bots IA reconnus, le .htaccess (section 3d et 3e) route
 * vers ces endpoints qui logguent puis readfile() le fichier physique.
 */
add_action('init', function () {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public front-end URL parameter requested by anonymous visitors and crawlers (set by the plugin rewrite rules or typed in the URL): no user session, so no nonce can exist, and no user data is changed.
    if (!isset($_GET['rankagre_track_llms_full'])) return;

    // Rate limit (mutualisé avec rankagre_track_md)
    $endpoint_limit = (int) apply_filters('rankagre_track_md_rate_limit', 15);
    if ($endpoint_limit > 0) {
        $ip_hash = get_client_ip_hash();
        if ($ip_hash !== null) {
            $key = 'rankagre_rl_track_' . $ip_hash;
            $count = (int) get_transient($key);
            if ($count >= $endpoint_limit) {
                increment_rejected_counter('rate_limit_endpoint');
                status_header(429);
                header('Retry-After: 60');
                exit;
            }
            set_transient($key, $count + 1, MINUTE_IN_SECONDS);
        }
    }

    $path = rankagre_root_path('llms-full.txt');
    if (!is_file($path) || !is_readable($path)) {
        status_header(404);
        exit;
    }

    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        log_ai_hit(0, 'llms-full-txt');
    }

    header('Content-Type: text/plain; charset=UTF-8');
    header('Content-Disposition: inline');
    header('X-Rankagre-Tracked: 1');
    header('X-Content-Type: llms-full-txt', false);
    rankagre_signature_header(); // v1.0.0-rc27 : signature du plugin sur les reponses qu'il faconne
    header('Vary: Accept', false);
    header('Content-Length: ' . filesize($path));
    fs_readfile($path);
    exit;
}, 1);

add_action('init', function () {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public front-end URL parameter requested by anonymous visitors and crawlers (set by the plugin rewrite rules or typed in the URL): no user session, so no nonce can exist, and no user data is changed.
    if (!isset($_GET['rankagre_track_sitemap_md'])) return;

    $endpoint_limit = (int) apply_filters('rankagre_track_md_rate_limit', 15);
    if ($endpoint_limit > 0) {
        $ip_hash = get_client_ip_hash();
        if ($ip_hash !== null) {
            $key = 'rankagre_rl_track_' . $ip_hash;
            $count = (int) get_transient($key);
            if ($count >= $endpoint_limit) {
                increment_rejected_counter('rate_limit_endpoint');
                status_header(429);
                header('Retry-After: 60');
                exit;
            }
            set_transient($key, $count + 1, MINUTE_IN_SECONDS);
        }
    }

    $path = rankagre_root_path('sitemap-md.xml');
    if (!is_file($path) || !is_readable($path)) {
        status_header(404);
        exit;
    }

    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        log_ai_hit(0, 'sitemap-md');
    }

    header('Content-Type: application/xml; charset=UTF-8');
    header('Content-Disposition: inline');
    header('X-Rankagre-Tracked: 1');
    header('X-Content-Type: sitemap-md', false);
    rankagre_signature_header(); // v1.0.0-rc27 : signature du plugin sur les reponses qu'il faconne
    header('Content-Length: ' . filesize($path));
    fs_readfile($path);
    exit;
}, 1);

add_action('template_redirect', function () {
    if (is_feed()) return; // les feeds ont leur propre hook (output_markdown_feed)

    $post_id = 0;
    $is_homepage = false;
    if (is_singular()) {
        $post_id = (int) get_queried_object_id();
    } elseif (is_front_page()) {
        $post_id = (int) get_option('page_on_front', 0);
        $is_homepage = true;
    }

    /* v0.9.964 : DÉTECTION DU CAS MARKDOWN — ne PLUS logger ici.
       Avant v0.9.964 ce hook loguait un hit générique 'markdown' pour
       chaque requête Markdown, créant un DOUBLE COMPTAGE avec le hook
       plus fin send_markdown_headers() qui distingue cache-hit/rebuild.
       Conséquence visible : ligne "[markdown] (non catégorisé)" dans
       la matrice avec 193 hits, alors que cache-hit/rebuild n'en
       avaient que quelques uns.

       Désormais on log uniquement les hits HTML (qui n'ont pas de
       pipeline downstream dédié). Les hits Markdown sont loggués
       par le pipeline détaillé (cache-hit, rebuild, static). */
    $is_markdown_request =
        (function_exists(__NAMESPACE__ . '\\is_markdown_requested') && is_markdown_requested())
        || (function_exists(__NAMESPACE__ . '\\is_md_url_request') && is_md_url_request());

    if ($is_markdown_request) {
        // Le pipeline Markdown loguera plus loin avec le bon content_type.
        // On loggue quand même log_other_hit() pour le tracking non-IA.
        log_other_hit();
        return;
    }

    $content_type = $is_homepage ? 'homepage' : 'html';

    /* v0.9.924 : la home HTML est traquée avec son propre content_type
       ('homepage') pour alimenter le bucket "homepage_html" de l'observatoire
       communautaire. */

    log_ai_hit($post_id, $content_type);

    /* v1.0.0-rc5 : tracker dédié au cas "HTML silencieux" — bot IA reconnu
       par UA qui passe en HTML parce que l'admin a décoché "Détection par
       User-Agent". log_ai_hit() retourne false dans ce cas, donc le hit ne
       remonte ni au tracking local ni à l'observatoire. Sans ce tracker
       dédié, l'angle mort serait total : le site est crawlé en HTML par des
       bots IA, l'admin ne le sait pas. Découplé de log_ai_hit() pour ne PAS
       affecter le comportement par défaut (UA toggle ON = inchangé). */
    if (function_exists(__NAMESPACE__ . '\\log_ai_html_silent_hit')) {
        log_ai_html_silent_hit($post_id, $is_homepage);
    }

    /* v0.9.912 : tracking étendu à 3 catégories de bots non-IA (SEO, scraper,
       search engines legit). log_other_hit() détecte la catégorie depuis le
       UA et écrit dans la bonne sous-clé de rankagre_other_route_stats si l'opt-in
       de cette catégorie est activé. Inerte si aucun des 3 opt-in n'est coché.
       Aucun risque sur les stats IA existantes (stockage strictement séparé). */
    log_other_hit();
}, 99);

/**
 * Détecte si le User-Agent courant est un bot IA reconnu et retourne son nom court.
 * Retourne null si ce n'est pas un bot IA.
 *
 * @return string|null Nom court du bot (ex: "ClaudeBot", "GPTBot") ou null
 */
function detect_ai_bot_name(): ?string
{
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
    if ($ua === '') return null;

    if (!function_exists(__NAMESPACE__ . '\\ai_user_agents')) return null;
    $bots = ai_user_agents();

    foreach ($bots as $bot_pattern) {
        if (stripos($ua, $bot_pattern) !== false) {
            return $bot_pattern;
        }
    }
    return null;
}
/**
 * Tracker dédié au cas "HTML silencieux" — bot IA reconnu PAR UA qui a reçu
 * du HTML parce que l'option "Détection par User-Agent" est désactivée.
 *
 * Sémantique : ce hit ne serait JAMAIS tracké par log_ai_hit() (qui retourne
 * false si detect_by_user_agent OFF), créant un angle mort dans Analytics.
 * Ce tracker bouche ce trou — mais SEULEMENT pour ce cas précis. Si l'option
 * UA est ON, ce tracker ne s'allume pas (le hit est servi en Markdown ou
 * tracké par le flux normal selon l'Accept reçu).
 *
 * Conditions d'enregistrement :
 *  1. Option `detect_by_user_agent` est OFF (sinon, le bot recevrait du MD
 *     et serait déjà tracké par send_markdown_headers, ou ce serait un bot
 *     non-IA et on ne veut pas le tracker)
 *  2. Le bot est reconnu comme IA par son UA (detect_ai_bot_name() != null)
 *  3. La sortie est HTML pure (pas une requête Markdown négociée)
 *
 * Sécurité : mêmes garde-fous que log_ai_hit (sampling, rate-limit IP,
 * analytics_enabled). On utilise un content_type dédié 'html-silent' qui
 * est mappé vers le nouveau bucket observatoire 'html_silent'.
 *
 * @since 1.0.0-rc5
 *
 * @param int  $post_id     ID de l'article HTML servi (0 pour homepage)
 * @param bool $is_homepage true si la requête est sur la page d'accueil
 * @return bool true si un hit a été enregistré, false sinon
 */
function log_ai_html_silent_hit(int $post_id = 0, bool $is_homepage = false): bool
{
    static $already_logged = false;
    if ($already_logged) return false;

    if (is_admin() || wp_doing_ajax() || wp_doing_cron()) return false;

    $settings = get_plugin_settings();
    if (empty($settings['analytics_enabled'])) return false;

    /* v1.0.0-rc22 : les requêtes loopback du self-check .htaccess portent un
       User-Agent de bot IA (nécessaire pour traverser les règles testées)
       mais ne sont PAS du trafic bot réel. Sans cette garde, chaque
       self-check créerait 1-2 hits GPTBot fantômes dans les stats locales
       ET le payload observatoire. */
    if (!empty($_SERVER['HTTP_X_RANKAGRE_SELF_CHECK'])) {
        return false;
    }

    // Condition spécifique : ce tracker ne s'allume QUE si UA est OFF.
    // Si UA est ON, le flux normal (log_ai_hit ou send_markdown_headers) gère.
    if (!empty($settings['detect_by_user_agent'])) return false;

    // Le bot doit être reconnu comme IA par son UA, même si l'option UA est OFF
    // (la détection elle-même reste possible, c'est juste le forçage MD qui ne
    // se fait pas quand UA est OFF).
    $bot_name = detect_ai_bot_name();
    if ($bot_name === null) return false;

    // Sampling cohérent avec log_ai_hit
    $rate_int = (int) ($settings['analytics_sampling_rate'] ?? 100);
    if ($rate_int < 0) $rate_int = 100;
    if ($rate_int > 100) $rate_int = 100;
    $default_rate = $rate_int / 100;
    $sampling_rate = (float) apply_filters('rankagre_analytics_sampling_rate', $default_rate);
    if ($sampling_rate <= 0.0) return false;
    if ($sampling_rate < 1.0) {
        $rand = wp_rand(0, PHP_INT_MAX) / PHP_INT_MAX;
        if ($rand >= $sampling_rate) {
            if (function_exists(__NAMESPACE__ . '\\increment_rejected_counter')) {
                increment_rejected_counter('sampling');
            }
            return false;
        }
    }

    // Rate-limit IP cohérent avec log_ai_hit
    $rate_limit_per_ip = (int) apply_filters('rankagre_analytics_rate_limit_per_ip', 5);
    if ($rate_limit_per_ip > 0 && function_exists(__NAMESPACE__ . '\\get_client_ip_hash')) {
        $ip_hash = get_client_ip_hash();
        if ($ip_hash !== null) {
            $key = 'rankagre_rl_ip_' . $ip_hash;
            $count = (int) get_transient($key);
            if ($count >= $rate_limit_per_ip) {
                if (function_exists(__NAMESPACE__ . '\\increment_rejected_counter')) {
                    increment_rejected_counter('rate_limit');
                }
                return false;
            }
            set_transient($key, $count + 1, MINUTE_IN_SECONDS);
        }
    }

    // Content-type dédié : permettra au mapping observatoire de router
    // ces hits vers le nouveau bucket 'html_silent', distinct de 'html_fallback'.
    // 'homepage' vs 'html' n'a pas d'incidence ici car les 2 sont des HTML silencieux,
    // mais on garde la distinction pour l'affichage admin (cohérence avec log_ai_hit).
    $content_type = 'html-silent';

    /* v1.0.0-rc18 : correction du bug de destination d'écriture.
       Avant rc18, ce bloc appelait write_ai_hit_low_level() qui N'EXISTE PAS,
       tombant systématiquement dans un fallback qui écrivait dans la table SQL
       rankagre_post_hits AU LIEU de l'option rankagre_route_stats. Conséquence : ces
       hits n'étaient jamais lus par get_route_stats() → invisibles dans le
       panneau Activité IA ET dans le payload observatoire (double angle mort).

       Correction : on écrit exactement dans les mêmes structures que
       log_ai_hit(), via les fonctions canoniques increment_*_counter().
       Le content_type reste 'html-silent' pour que le mapping observatoire
       route ces hits vers le bucket html_silent (distinct de html_served). */
    $timestamp = time();
    $bot_clean = sanitize_text_field($bot_name);
    if (function_exists(__NAMESPACE__ . '\\increment_hourly_counter')) {
        increment_hourly_counter($bot_clean, $timestamp);
    }
    if (function_exists(__NAMESPACE__ . '\\increment_route_counter')) {
        increment_route_counter($bot_clean, $content_type, $timestamp);
    }
    if ($post_id > 0 && function_exists(__NAMESPACE__ . '\\increment_post_hit')) {
        increment_post_hit($post_id, $bot_clean, $timestamp);
    }

    $already_logged = true;
    return true;
}



/**
 * Incrémente le compteur horaire pour un bot donné.
 * Format de l'option : { '2026-04-29 14': { 'ClaudeBot': 23, 'GPTBot': 15 } }
 * On garde max 720 heures (30 jours) en mémoire pour limiter la taille.
 */
function increment_hourly_counter(string $bot, int $timestamp): void
{
    $hour_key = gmdate('Y-m-d H', $timestamp);
    $stats = get_option('rankagre_hourly_stats', []);
    if (!is_array($stats)) $stats = [];

    if (!isset($stats[$hour_key])) $stats[$hour_key] = [];
    if (!isset($stats[$hour_key][$bot])) $stats[$hour_key][$bot] = 0;
    $stats[$hour_key][$bot]++;

    // Cap à 720 heures (30 jours) pour limiter la taille de l'option
    if (count($stats) > 720) {
        ksort($stats);
        $stats = array_slice($stats, -720, null, true);
    }

    /* === Sécurité (v0.6.2, durcissement I3) : cap en bytes ===
       Le cap par nombre d'entrées (720 heures) suppose que chaque entrée est petite.
       Mais si ai_user_agents est étendu via le filtre par un autre plugin à des
       centaines d'entrées, OU si une attaque distribuée spoof des dizaines de bots
       différents par heure, la taille de l'option peut exploser sans dépasser 720
       entrées. Ce filet en bytes (1 Mo par défaut) coupe agressivement dans ce cas
       limite : on garde uniquement les 360 dernières heures (15 jours).
       Filtrable pour les sites qui veulent un seuil différent. */
    $max_bytes = (int) apply_filters('rankagre_hourly_stats_max_bytes', 1048576);
    if ($max_bytes > 0 && strlen(maybe_serialize($stats)) > $max_bytes) {
        ksort($stats);
        $stats = array_slice($stats, -360, null, true);
    }

    update_option('rankagre_hourly_stats', $stats, false); // autoload=false (option lourde)
}

/**
 * Incrémente le compteur de la matrice bot × content_type pour répondre à la
 * question "qui (quel bot) lit quoi (quelle route) ?".
 *
 * Format de l'option rankagre_route_stats :
 * {
 *   '2026-04-29': {
 *     'ClaudeBot': { 'llms-txt': 8, 'markdown-static': 50, 'markdown': 12 },
 *     'GPTBot':    { 'markdown': 3 }
 *   }
 * }
 *
 * Granularité quotidienne (vs horaire pour rankagre_hourly_stats) car la card affiche
 * un total 24h, pas un graphique temporel. Permet d'économiser 24x la taille.
 *
 * Cap à 90 jours pour limiter la croissance de l'option.
 *
 * @param string $bot Nom court du bot (ex: 'ClaudeBot')
 * @param string $content_type 'markdown-cache-hit', 'markdown-rebuild',
 *                             'markdown-static', 'llms-txt', 'web-bot-auth',
 *                             'html', 'md-archive-*', 'unknown'
 * @param int $timestamp Timestamp Unix du hit
 */
function increment_route_counter(string $bot, string $content_type, int $timestamp): void
{
    if ($bot === '' || $content_type === '') return;

    $day_key = gmdate('Y-m-d', $timestamp);
    $stats = get_option('rankagre_route_stats', []);
    if (!is_array($stats)) $stats = [];

    if (!isset($stats[$day_key])) $stats[$day_key] = [];
    if (!isset($stats[$day_key][$bot])) $stats[$day_key][$bot] = [];
    if (!isset($stats[$day_key][$bot][$content_type])) $stats[$day_key][$bot][$content_type] = 0;
    $stats[$day_key][$bot][$content_type]++;

    // Cap à 90 jours pour limiter la taille de l'option
    if (count($stats) > 90) {
        ksort($stats);
        $stats = array_slice($stats, -90, null, true);
    }

    /* === Sécurité (v0.6.2, durcissement I3) : cap en bytes ===
       Idem que increment_hourly_counter : le cap par nombre d'entrées suppose que
       chaque entrée est petite. Si le nombre de bots distincts explose, la taille
       sérialisée peut dépasser plusieurs Mo et ralentir get_option/update_option.
       Filet à 512 Ko (route_stats est 24x moins granulaire que hourly_stats car
       quotidien au lieu d'horaire, donc seuil plus serré). */
    $max_bytes = (int) apply_filters('rankagre_route_stats_max_bytes', 524288);
    if ($max_bytes > 0 && strlen(maybe_serialize($stats)) > $max_bytes) {
        ksort($stats);
        $stats = array_slice($stats, -45, null, true);
    }

    update_option('rankagre_route_stats', $stats, false);
}

/**
 * Récupère la matrice agrégée bot × content_type pour la période demandée.
 *
 * @param int $days Nombre de jours à inclure (default 30)
 * @return array{
 *   matrix: array<string, array<string, int>>,
 *   bots: array<string>,
 *   types: array<string>,
 *   totals_by_type: array<string, int>,
 *   totals_by_bot: array<string, int>,
 *   grand_total: int
 * }
 */
function get_route_stats(int $days = 30): array
{
    $stats = get_option('rankagre_route_stats', []);
    if (!is_array($stats)) $stats = [];

    $cutoff_day = gmdate('Y-m-d', time() - $days * DAY_IN_SECONDS);

    $matrix = []; // matrix[bot][type] = count
    $totals_by_type = [];
    $totals_by_bot = [];
    $grand_total = 0;

    foreach ($stats as $day_key => $bots) {
        if ($day_key < $cutoff_day) continue;
        if (!is_array($bots)) continue;

        foreach ($bots as $bot => $types) {
            if (!is_array($types)) continue;

            foreach ($types as $type => $count) {
                $count = (int) $count;
                if ($count <= 0) continue;

                if (!isset($matrix[$bot])) $matrix[$bot] = [];
                if (!isset($matrix[$bot][$type])) $matrix[$bot][$type] = 0;
                $matrix[$bot][$type] += $count;

                if (!isset($totals_by_type[$type])) $totals_by_type[$type] = 0;
                $totals_by_type[$type] += $count;

                if (!isset($totals_by_bot[$bot])) $totals_by_bot[$bot] = 0;
                $totals_by_bot[$bot] += $count;

                $grand_total += $count;
            }
        }
    }

    // Tri par volume décroissant
    arsort($totals_by_bot);
    arsort($totals_by_type);

    return [
        'matrix' => $matrix,
        'bots' => array_keys($totals_by_bot),
        'types' => array_keys($totals_by_type),
        'totals_by_type' => $totals_by_type,
        'totals_by_bot' => $totals_by_bot,
        'grand_total' => $grand_total,
    ];
}

/**
 * Incrémente le compteur de hits pour un article donné.
 * Utilise INSERT ... ON DUPLICATE KEY UPDATE pour éviter le SELECT préalable.
 */
function increment_post_hit(int $post_id, string $bot, int $timestamp): void
{
    global $wpdb;
    $table = get_post_hits_table();

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own statistics table; the table name goes through the %i identifier placeholder.
    $wpdb->query($wpdb->prepare(
        'INSERT INTO %i (post_id, bot, hits, last_hit) VALUES (%d, %s, 1, %s)
         ON DUPLICATE KEY UPDATE hits = hits + 1, last_hit = VALUES(last_hit)',
        $table,
        $post_id,
        $bot,
        gmdate('Y-m-d H:i:s', $timestamp)
    ));
}

/**
 * Cron de purge quotidien : supprime les données plus anciennes que la rétention.
 */
add_action('rankagre_analytics_purge', function () {
    $settings = get_plugin_settings();
    $retention_days = (int) ($settings['analytics_retention_days'] ?? 30);

    // 0 = pas de purge (l'utilisateur a choisi "Jamais purger")
    if ($retention_days <= 0) return;

    // Purge des compteurs horaires
    $cutoff = gmdate('Y-m-d H', time() - $retention_days * DAY_IN_SECONDS);
    $stats = get_option('rankagre_hourly_stats', []);
    if (is_array($stats)) {
        foreach (array_keys($stats) as $hour_key) {
            if ($hour_key < $cutoff) {
                unset($stats[$hour_key]);
            }
        }
        update_option('rankagre_hourly_stats', $stats, false);
    }

    // Purge de la matrice route (granularité quotidienne)
    $cutoff_day = gmdate('Y-m-d', time() - $retention_days * DAY_IN_SECONDS);
    $route_stats = get_option('rankagre_route_stats', []);
    if (is_array($route_stats)) {
        foreach (array_keys($route_stats) as $day_key) {
            if ($day_key < $cutoff_day) {
                unset($route_stats[$day_key]);
            }
        }
        update_option('rankagre_route_stats', $route_stats, false);
    }

    // Purge de la table top articles (entrées dont last_hit > rétention)
    global $wpdb;
    $table = get_post_hits_table();
    $cutoff_date = gmdate('Y-m-d H:i:s', time() - $retention_days * DAY_IN_SECONDS);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own statistics table; the table name goes through the %i identifier placeholder.
    $wpdb->query($wpdb->prepare(
        'DELETE FROM %i WHERE last_hit < %s',
        $table,
        $cutoff_date
    ));
});

/**
 * Récupère les stats agrégées pour l'affichage dans le dashboard.
 *
 * @param int $days Nombre de jours à inclure (default 30)
 * @return array{total: int, by_bot: array<string,int>, daily: array<string,array<string,int>>, top_posts: array, coverage: array}
 */
function get_analytics_data(int $days = 30): array
{
    /* v0.9.903 : refonte de la source de données pour garantir la cohérence
       absolue entre les indicateurs du dashboard. Avant cette version, le total
       des hits était calculé depuis rankagre_hourly_stats tandis que la matrice
       routes utilisait rankagre_route_stats — deux systèmes de stockage parallèles
       qui pouvaient dériver (typiquement écart de quelques dizaines de hits
       entre "Hits IA Total" en haut et "TOTAL" de la matrice en bas).

       Désormais, get_route_stats() (déjà cohérente avec la matrice) sert de
       source unique pour : total des hits, ventilation par bot, et série
       journalière. rankagre_hourly_stats reste écrit (compatibilité avec d'éventuels
       outils externes) mais n'est plus lu pour l'affichage. Si vos chiffres
       semblent avoir bougé après la mise à jour, c'est attendu : ils sont
       maintenant strictement cohérents entre toutes les vues du dashboard. */

    $route_stats = get_route_stats($days);

    $total = (int) ($route_stats['grand_total'] ?? 0);
    $by_bot = $route_stats['totals_by_bot'] ?? [];

    // Calcul de la série journalière depuis rankagre_route_stats (déjà structurée par day_key)
    $route_stats_raw = get_option('rankagre_route_stats', []);
    if (!is_array($route_stats_raw)) $route_stats_raw = [];

    $cutoff_timestamp = time() - $days * DAY_IN_SECONDS;
    $cutoff_day = gmdate('Y-m-d', $cutoff_timestamp);

    $daily = []; // { '2026-04-29': { 'ClaudeBot': 23, 'GPTBot': 15 } }
    foreach ($route_stats_raw as $day_key => $bots) {
        if (!is_string($day_key) || strlen($day_key) !== 10) continue;
        if ($day_key < $cutoff_day) continue;
        if (!is_array($bots)) continue;

        if (!isset($daily[$day_key])) $daily[$day_key] = [];

        foreach ($bots as $bot => $types) {
            if (!is_array($types)) continue;
            $day_bot_total = 0;
            foreach ($types as $type => $count) {
                $day_bot_total += (int) $count;
            }
            if ($day_bot_total > 0) {
                if (!isset($daily[$day_key][$bot])) $daily[$day_key][$bot] = 0;
                $daily[$day_key][$bot] += $day_bot_total;
            }
        }
    }

    // Top articles (10 plus consultés sur la période)
    global $wpdb;
    $table = get_post_hits_table();
    $cutoff_date = gmdate('Y-m-d H:i:s', $cutoff_timestamp);
    /* === v0.6.8 : Top articles avec ventilation par bot ===
       Au lieu de retourner uniquement le total par article, on retourne aussi
       la matrice {post_id => {bot1 => hits, bot2 => hits, ...}} pour permettre
       l'affichage d'une matrice article × bot dans le dashboard.

       Étape 1 : identifier les 10 posts les plus consultés (tous bots confondus)
       Étape 2 : récupérer toutes les lignes (post_id, bot, hits) pour ces 10 posts
       en une seule requête. Plus efficace que de boucler N+1 fois. */
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own statistics table; the table name goes through the %i identifier placeholder.
    $top_post_ids_raw = $wpdb->get_results($wpdb->prepare(
        'SELECT post_id, SUM(hits) AS total_hits
         FROM %i
         WHERE last_hit >= %s
         GROUP BY post_id
         ORDER BY total_hits DESC
         LIMIT 10',
        $table,
        $cutoff_date
    ), ARRAY_A);

    $top_posts = [];
    if (is_array($top_post_ids_raw) && !empty($top_post_ids_raw)) {
        // Préserver l'ordre exact donné par la 1re requête
        $ordered_post_ids = array_map(fn($r) => (int) $r['post_id'], $top_post_ids_raw);
        $totals_by_post   = [];
        foreach ($top_post_ids_raw as $r) {
            $totals_by_post[(int) $r['post_id']] = (int) $r['total_hits'];
        }

        // 2e requête : ventilation par bot pour les 10 posts identifiés
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own statistics table; the table name goes through the %i identifier placeholder.
        $detail_rows = $wpdb->get_results($wpdb->prepare(
            sprintf(
                'SELECT post_id, bot, hits FROM %%i WHERE post_id IN (%s) AND last_hit >= %%s',
                implode(',', array_fill(0, count($ordered_post_ids), '%d'))
            ),
            array_merge([$table], $ordered_post_ids, [$cutoff_date])
        ), ARRAY_A);

        // Construction du mapping post_id → bot → hits
        $by_post_bot = [];
        if (is_array($detail_rows)) {
            foreach ($detail_rows as $row) {
                $pid = (int) $row['post_id'];
                $b   = (string) $row['bot'];
                $h   = (int) $row['hits'];
                if (!isset($by_post_bot[$pid])) $by_post_bot[$pid] = [];
                $by_post_bot[$pid][$b] = $h;
            }
        }

        // Assemblage final dans l'ordre du top
        foreach ($ordered_post_ids as $post_id) {
            $title = get_the_title($post_id);
            $url = get_permalink($post_id);
            /* translators: %d: numeric post ID */
            if (empty($title)) $title = sprintf(__('Article #%d', 'rankit-agent-ready'), $post_id);
            $top_posts[] = [
                'post_id' => $post_id,
                'title'   => $title,
                'url'     => $url ?: '',
                'hits'    => (int) ($totals_by_post[$post_id] ?? 0),
                'by_bot'  => $by_post_bot[$post_id] ?? [],
            ];
        }
    }

    // Couverture : combien d'articles ont été touchés par au moins un bot
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own statistics table; the table name goes through the %i identifier placeholder.
    $covered_count = (int) $wpdb->get_var($wpdb->prepare(
        'SELECT COUNT(DISTINCT post_id) FROM %i WHERE last_hit >= %s',
        $table,
        $cutoff_date
    ));
    $total_published = (int) wp_count_posts('post')->publish + (int) wp_count_posts('page')->publish;

    arsort($by_bot);

    return [
        'total' => $total,
        'by_bot' => $by_bot,
        'daily' => $daily,
        'top_posts' => $top_posts,
        'coverage' => [
            'covered' => $covered_count,
            'total' => $total_published,
            'percent' => $total_published > 0 ? round(($covered_count / $total_published) * 100, 1) : 0,
        ],
    ];
}

/**
 * Handler : export CSV des hits par article.
 */
add_action('admin_init', function () {
    if (!isset($_GET['action']) || $_GET['action'] !== 'rankagre_analytics_export') return;
    if (!isset($_GET['page']) || $_GET['page'] !== 'rankit-agent-ready') return;
    if (!current_user_can('manage_options')) return;
    if (!check_admin_referer('rankagre_analytics_export')) return;

    global $wpdb;
    $table = get_post_hits_table();
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own statistics table; the table name goes through the %i identifier placeholder.
    $rows = $wpdb->get_results($wpdb->prepare('SELECT post_id, bot, hits, last_hit FROM %i ORDER BY last_hit DESC', $table), ARRAY_A);

    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="rankit-agent-ready-analytics-' . gmdate('Y-m-d-His') . '.csv"');

    $out = fopen('php://output', 'w');
    fputcsv($out, ['post_id', 'post_title', 'post_url', 'bot', 'hits', 'last_hit'], ',', '"', '');
    if (is_array($rows)) {
        /* v1.0.0-rc35 (audit sécurité) : neutralisation des cellules
           « formule » (CSV/DDE injection). Un titre d'article — saisi par
           n'importe quel rédacteur — commençant par = + - @ ou un caractère
           de tabulation/retour serait interprété comme une formule par
           Excel/LibreOffice à l'ouverture de l'export. On préfixe d'une
           apostrophe (convention tableur : cellule texte). */
        $rankagre_csv_cell = static function ($value): string {
            $value = (string) $value;
            return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
        };
        foreach ($rows as $row) {
            $post_id = (int) $row['post_id'];
            fputcsv($out, [
                $post_id,
                $post_id > 0 ? $rankagre_csv_cell(get_the_title($post_id)) : '',
                $post_id > 0 ? (get_permalink($post_id) ?: '') : '',
                $row['bot'],
                $row['hits'],
                $row['last_hit'],
            ], ',', '"', '');
        }
    }
    // Le flux php://output est fermé par PHP à la fin de la requête.
    exit;
});

/**
 * Handler : reset complet des données analytics.
 */
add_action('admin_init', function () {
    if (!isset($_GET['action']) || $_GET['action'] !== 'rankagre_analytics_reset') return;
    if (!isset($_GET['page']) || $_GET['page'] !== 'rankit-agent-ready') return;
    if (!current_user_can('manage_options')) return;
    if (!check_admin_referer('rankagre_analytics_reset')) return;

    global $wpdb;
    $table = get_post_hits_table();
    /* DELETE FROM plutôt que TRUNCATE TABLE (durcissement I6, v0.6.2) :
        - Transactionnel (annulable en cas d'erreur dans un trigger tiers)
        - Ne nécessite que le privilège DELETE (TRUNCATE exige DROP, indispo
          chez certains hébergeurs mutualisés à privilèges restreints)
        - Pas de réinitialisation de l'AUTO_INCREMENT, donc continuité des IDs
        - Échec verbeux (au lieu d'un échec silencieux de TRUNCATE) */
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own statistics table; the table name goes through the %i identifier placeholder.
    $wpdb->query($wpdb->prepare('DELETE FROM %i', $table));
    delete_option('rankagre_hourly_stats');
    delete_option('rankagre_rejected_stats');
    delete_option('rankagre_route_stats');

    set_transient('rankagre_admin_notice', [
        'type' => 'success',
        'message' => __('Données analytics effacées.', 'rankit-agent-ready'),
    ], 60);
    wp_safe_redirect(admin_url('admin.php?page=rankit-agent-ready#dashboard'));
    exit;
});

/**
 * Charge Chart.js uniquement sur la page de réglages du plugin, en defer pour
 * ne pas bloquer le rendu du dashboard. Le defer permet au navigateur d'afficher
 * la page complète avant de parser/exécuter Chart.js (~200 Ko).
 *
 * v0.9.94 : Chart.js est désormais BUNDLÉ LOCALEMENT dans assets/js/ au lieu
 * d'être chargé depuis cdn.jsdelivr.net. Justifications :
 *   - Conformité WordPress.org Plugin Review (les guidelines interdisent les
 *     scripts depuis CDN externe — risque supply-chain).
 *   - Pas de leak d'IP des admins vers Cloudflare/jsDelivr (RGPD).
 *   - Robustesse : si jsDelivr est down ou compromis, le dashboard continue
 *     de fonctionner.
 *   - Le coût en bande passante est marginal : Chart.js n'est servi que sur
 *     la page de réglages du plugin (toplevel_page_rankit-agent-ready) ET seulement
 *     si analytics_enabled, jamais sur le frontend.
 *
 * Source : tarball npm officiel chart.js@4.6.1, minifié
 * via terser 5.46.x lors du build du plugin.
 */
add_action('admin_enqueue_scripts', function ($hook) {
    /* La page de réglages du plugin est sous Settings > Rankit Agent Ready
       donc le hook admin sera 'toplevel_page_rankit-agent-ready'. */
    if ($hook !== 'toplevel_page_rankit-agent-ready') return;

    $settings = get_plugin_settings();
    if (empty($settings['analytics_enabled'])) return;

    wp_enqueue_script(
        'rankagre-chart-js',
        plugins_url('assets/js/chart.umd.min.js', RANKAGRE_PLUGIN_FILE),
        [],
        '4.6.1',
        ['strategy' => 'defer', 'in_footer' => true]
    );
});

/**
 * Affiche le bloc analytics dans le tableau de bord.
 */
function render_analytics_block(): void
{
    $settings = get_plugin_settings();
    if (empty($settings['analytics_enabled'])) {
        // Bloc d'invitation à activer les analytics
        ?>
        <div class="rankagre-analytics-disabled">
            <h3 class="rankagre-analytics-title">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0;vertical-align:-3px;margin-right:6px"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg>
                <?php esc_html_e('Activité IA', 'rankit-agent-ready'); ?>
            </h3>
            <p style="margin:0 0 10px;font-size:13px;color:#50575e">
                <?php esc_html_e('Activez le suivi des hits IA pour voir combien de fois ClaudeBot, GPTBot, PerplexityBot et 20 autres bots IA visitent votre site, sur quels articles, et avec quelle fréquence.', 'rankit-agent-ready'); ?>
            </p>
            <p style="margin:0;font-size:12px;color:#787c82">
                <?php esc_html_e('Activable dans', 'rankit-agent-ready'); ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=rankit-agent-ready#config')); ?>" class="rankagre-tab-link" data-target-tab="config"><?php esc_html_e('Configuration', 'rankit-agent-ready'); ?></a>
                <?php esc_html_e('> Activité IA.', 'rankit-agent-ready'); ?>
            </p>
        </div>
        <?php
        return;
    }

    $data = get_analytics_data(30);

    // Si pas de données du tout, afficher un message d'attente
    if ($data['total'] === 0) {
        ?>
        <div class="rankagre-analytics-empty">
            <h3 class="rankagre-analytics-title">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0;vertical-align:-3px;margin-right:6px"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg>
                <?php esc_html_e('Activité IA des 30 derniers jours', 'rankit-agent-ready'); ?>
            </h3>
            <p style="margin:0 0 16px;font-size:13px;color:#50575e;font-style:italic">
                <?php esc_html_e('Aucun hit IA enregistré pour le moment. Le suivi est actif. Les données apparaîtront ici dès que ClaudeBot, GPTBot ou un autre bot IA visitera votre site.', 'rankit-agent-ready'); ?>
            </p>
            <?php render_tracking_explanation(); ?>
        </div>
        <?php
        return;
    }

    // Préparer les données pour Chart.js (encodées en JSON sûrement)
    $bot_labels = array_keys($data['by_bot']);
    $bot_counts = array_values($data['by_bot']);

    // Stats de rejets (sécurité) sur les 24 dernières heures
    $rejected = get_rejected_stats(24);

    // Matrice bot × content_type sur 30 jours (pour la card Routes)
    $route_stats = get_route_stats(30);

    // Préparer la timeline quotidienne (30 derniers jours)
    $daily_labels = [];
    $daily_total = [];
    for ($i = 29; $i >= 0; $i--) {
        $day = gmdate('Y-m-d', time() - $i * DAY_IN_SECONDS);
        $daily_labels[] = gmdate('d/m', strtotime($day));
        $count = 0;
        if (isset($data['daily'][$day])) {
            $count = array_sum($data['daily'][$day]);
        }
        $daily_total[] = $count;
    }

    $export_url = wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_analytics_export'), 'rankagre_analytics_export');
    $reset_url = wp_nonce_url(admin_url('admin.php?page=rankit-agent-ready&action=rankagre_analytics_reset'), 'rankagre_analytics_reset');
    ?>
    <div class="rankagre-analytics-block">
        <div class="rankagre-analytics-header">
            <h3 class="rankagre-analytics-title">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0;vertical-align:-3px;margin-right:6px"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg>
                <?php esc_html_e('Activité IA des 30 derniers jours', 'rankit-agent-ready'); ?>
            </h3>
            <div class="rankagre-analytics-actions">
                <a href="<?php echo esc_url($export_url); ?>" class="button button-small">
                    <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:12px;height:12px;vertical-align:-2px;margin-right:3px"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    <?php esc_html_e('Exporter CSV', 'rankit-agent-ready'); ?>
                </a>
                <a href="<?php echo esc_url($reset_url); ?>" class="rankagre-link-destructive" data-rankagre-confirm="<?php echo esc_attr(__('Effacer toutes les données analytics ? Cette action est irréversible.', 'rankit-agent-ready')); ?>">
                    <?php esc_html_e('Réinitialiser', 'rankit-agent-ready'); ?>
                </a>
            </div>
        </div>

        <div class="rankagre-analytics-stats">
            <div class="rankagre-analytics-stat">
                <span class="rankagre-analytics-stat-value"><?php echo esc_html(number_format_i18n($data['total'])); ?></span>
                <span class="rankagre-analytics-stat-label"><?php esc_html_e('hits IA total', 'rankit-agent-ready'); ?></span>
            </div>
            <div class="rankagre-analytics-stat">
                <span class="rankagre-analytics-stat-value"><?php echo esc_html(count($data['by_bot'])); ?></span>
                <span class="rankagre-analytics-stat-label"><?php esc_html_e('bots distincts', 'rankit-agent-ready'); ?></span>
            </div>
            <div class="rankagre-analytics-stat">
                <span class="rankagre-analytics-stat-value"><?php echo esc_html($data['coverage']['covered']); ?> / <?php echo esc_html($data['coverage']['total']); ?></span>
                <span class="rankagre-analytics-stat-label"><?php esc_html_e('articles touchés', 'rankit-agent-ready'); ?> (<?php echo esc_html($data['coverage']['percent']); ?>%)</span>
            </div>
            <div class="rankagre-analytics-stat <?php echo $rejected['total'] > 100 ? 'rankagre-analytics-stat-warning' : ''; ?>" title="<?php esc_attr_e('Hits rejetés par le rate limiting (anti-DoS) sur les 24 dernières heures.', 'rankit-agent-ready'); ?>">
                <span class="rankagre-analytics-stat-value"><?php echo esc_html(number_format_i18n($rejected['total'])); ?></span>
                <span class="rankagre-analytics-stat-label"><?php esc_html_e('rejets 24h (sécurité)', 'rankit-agent-ready'); ?></span>
            </div>
        </div>

        <?php if ($rejected['total'] > 100) : ?>
        <div class="rankagre-analytics-alert">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:20px;height:20px;flex-shrink:0">
                <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/>
                <line x1="12" y1="9" x2="12" y2="13"/>
                <line x1="12" y1="17" x2="12.01" y2="17"/>
            </svg>
            <div>
                <strong><?php esc_html_e('Activité de rate limiting élevée détectée', 'rankit-agent-ready'); ?></strong>
                <p>
                    <?php
                    printf(
                        /* translators: %d: number of hits rejected by rate limiting in the last 24 hours */
                        esc_html__('%d hits ont été rejetés par le rate limiting sur les dernières 24h. Détail :', 'rankit-agent-ready'),
                        (int) $rejected['total']
                    );
                    ?>
                    <span class="rankagre-rejected-detail"><?php
                        $detail_parts = [];
                        if ($rejected['by_reason']['rate_limit_ip'] > 0) {
                            $detail_parts[] = sprintf('%d %s', $rejected['by_reason']['rate_limit_ip'], __('par IP', 'rankit-agent-ready'));
                        }
                        if ($rejected['by_reason']['rate_limit_global'] > 0) {
                            $detail_parts[] = sprintf('%d %s', $rejected['by_reason']['rate_limit_global'], __('quota global', 'rankit-agent-ready'));
                        }
                        if ($rejected['by_reason']['rate_limit_endpoint'] > 0) {
                            $detail_parts[] = sprintf('%d %s', $rejected['by_reason']['rate_limit_endpoint'], __('endpoint .md', 'rankit-agent-ready'));
                        }
                        echo esc_html(implode(' · ', $detail_parts));
                    ?></span>
                </p>
                <p class="rankagre-rejected-help">
                    <?php esc_html_e('Cela peut indiquer une tentative de flooder le tracking, ou un bot IA légitime qui crawle agressivement. Vérifiez vos logs serveur si suspect.', 'rankit-agent-ready'); ?>
                </p>
            </div>
        </div>
        <?php endif; ?>

        <div class="rankagre-analytics-charts">
            <div class="rankagre-analytics-chart-wrap">
                <h4><?php esc_html_e('Hits par jour', 'rankit-agent-ready'); ?></h4>
                <div class="rankagre-analytics-chart-canvas-wrap">
                    <canvas id="rankagre-analytics-daily"></canvas>
                </div>
            </div>
            <div class="rankagre-analytics-chart-wrap">
                <h4><?php esc_html_e('Répartition par bot', 'rankit-agent-ready'); ?></h4>
                <div class="rankagre-analytics-chart-canvas-wrap">
                    <canvas id="rankagre-analytics-bots"></canvas>
                </div>
            </div>
        </div>

        <?php
        /* v1.0.0-rc6 : section "Bots détectés" remise au propre.
           Cohérence visuelle avec les tableaux Crawlers IA / SEO / Scrapers de
           la fonction render_seo_analytics_block() : box card avec border-left
           coloré, header avec icône loupe + titre, description "X hits sur 30j
           par Y bots distincts", table `wp-list-table widefat striped` avec 3
           colonnes (Bot détecté + description / Vendor / Hits 30j).

           Suppression des colonnes Statut + Action de rc5 (cf. rc6 : ce tableau
           redirigeait vers Configuration avec un rankagre_precheck_ai qui modifiait
           silencieusement le .htaccess, dangereux et incohérent avec la décision
           rc4 "Analytics = lecture seule").

           Lien direct "Pour bloquer ou autoriser un bot : Configuration → Filtrage
           robots" en bas, comme les 3 autres tableaux. */
        if (!empty($data['by_bot'])):
            $bots_total      = array_sum($data['by_bot']);
            $top_bots_to_show = array_slice($data['by_bot'], 0, 10, true);
            $bot_filter_config_url = admin_url('admin.php?page=rankit-agent-ready#rankagre-bot-filter-section');

            // Catalogue des bots IA (vendor, service, description)
            $catalog_ai = function_exists(__NAMESPACE__ . '\\ai_user_agents_categorized')
                ? ai_user_agents_categorized()
                : [];
        ?>
        <div class="rankagre-seo-analytics" style="margin-top:24px;background:#fff;border:1px solid #dcdcde;border-left:3px solid #1d4ed8;border-radius:8px;padding:20px 24px;box-shadow:0 1px 2px rgba(0,0,0,0.04)">
            <h3 class="rankagre-analytics-title" style="margin:0 0 4px;font-size:15px;font-weight:600;color:#1d2327;display:flex;align-items:center;gap:6px">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#1d4ed8" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                <?php esc_html_e('Bots IA détectés', 'rankit-agent-ready'); ?>
            </h3>
            <p style="margin:0 0 16px;font-size:12px;color:#787c82">
                <?php
                printf(
                    /* translators: 1: total hits, 2: nombre de bots distincts */
                    esc_html__('%1$s hits sur 30 jours par %2$s bot(s) distinct(s).', 'rankit-agent-ready'),
                    '<strong>' . esc_html(number_format_i18n($bots_total)) . '</strong>',
                    '<strong>' . esc_html((string) count($data['by_bot'])) . '</strong>'
                );
                ?>
            </p>

            <table class="wp-list-table widefat striped" style="margin-top:8px">
                <thead>
                    <tr>
                        <th style="width:40%"><?php esc_html_e('Bot détecté', 'rankit-agent-ready'); ?></th>
                        <th style="width:35%"><?php esc_html_e('Vendor', 'rankit-agent-ready'); ?></th>
                        <th style="width:25%;text-align:right"><?php esc_html_e('Hits 30j', 'rankit-agent-ready'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($top_bots_to_show as $bot_name => $hits):
                        $bot_info = $catalog_ai[$bot_name] ?? null;
                        $vendor   = $bot_info['vendor']      ?? '—';
                        $service  = $bot_info['service']     ?? '';
                        $description = rankagre_i18n_bot_text((string) ($bot_info['description'] ?? ''));
                    ?>
                        <tr>
                            <td>
                                <strong><?php echo esc_html($bot_name); ?></strong>
                                <?php if ($description !== ''): ?>
                                    <p style="margin:2px 0 0;font-size:11px;color:#787c82"><?php echo esc_html($description); ?></p>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($service !== ''): ?>
                                    <a href="<?php echo esc_url('https://' . $service); ?>" target="_blank" rel="noopener noreferrer" style="color:#50575e"><?php echo esc_html($vendor); ?></a>
                                <?php else: ?>
                                    <?php echo esc_html($vendor); ?>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:right;font-family:Consolas,monospace;font-size:13px">
                                <?php echo esc_html(number_format_i18n((int) $hits)); ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <?php if (count($data['by_bot']) > 10): ?>
                <p style="margin:8px 0 0;font-size:11px;color:#787c82;font-style:italic">
                    <?php
                    $remaining = count($data['by_bot']) - 10;
                    echo esc_html(sprintf(
                        /* translators: %d: nombre de bots supplémentaires non affichés */
                        _n(
                            '+ %d autre bot moins actif (longue traîne, non affiché ici)',
                            '+ %d autres bots moins actifs (longue traîne, non affichés ici)',
                            $remaining,
                            'rankit-agent-ready'
                        ),
                        $remaining
                    ));
                    ?>
                </p>
            <?php endif; ?>

            <p style="margin:14px 0 0;font-size:12px;color:#50575e;line-height:1.5">
                <strong><?php esc_html_e('Pour bloquer ou autoriser un bot IA :', 'rankit-agent-ready'); ?></strong>
                <a href="<?php echo esc_url($bot_filter_config_url); ?>" style="color:#1d4ed8;text-decoration:underline"><?php esc_html_e('Configuration → Filtrage robots', 'rankit-agent-ready'); ?></a>.
                <?php esc_html_e('Vous y trouverez les cases à cocher du bloc .htaccess de filtrage par bot IA.', 'rankit-agent-ready'); ?>
            </p>
        </div>
        <?php endif; ?>

        <?php if (!empty($data['top_posts'])):
            /* === v0.6.8 : Top articles avec ventilation par bot ===
               Matrice article × bot pour répondre à la question "quel bot a vu
               quel article ?". Cohérent visuellement avec la matrice routes
               plus bas (réutilise les mêmes classes CSS). */

            // Top 5 bots les plus actifs (sur l'ensemble des données, tous articles confondus).
            // Cohérent avec la limite de la matrice routes pour éviter une table trop large.
            $top_bots_for_posts = array_slice(array_keys($data['by_bot']), 0, 5);
        ?>
            <h4 class="rankagre-analytics-subtitle"><?php esc_html_e('Top 10 articles consultés par les IA', 'rankit-agent-ready'); ?></h4>
            <p class="rankagre-analytics-route-help">
                <?php esc_html_e('Quel bot a consulté quel article. Les colonnes affichent les 5 bots les plus actifs sur la période ; le total à droite couvre tous les bots (y compris ceux non affichés).', 'rankit-agent-ready'); ?>
            </p>
            <div class="rankagre-analytics-route-table-wrap">
                <table class="rankagre-analytics-route-table">
                    <thead>
                        <tr>
                            <th class="rankagre-route-th-route"><?php esc_html_e('Article', 'rankit-agent-ready'); ?></th>
                            <?php foreach ($top_bots_for_posts as $bot): ?>
                                <th class="rankagre-route-th-bot"><?php echo esc_html($bot); ?></th>
                            <?php endforeach; ?>
                            <th class="rankagre-route-th-total"><?php esc_html_e('Total', 'rankit-agent-ready'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($data['top_posts'] as $idx => $post):
                            $by_bot = $post['by_bot'] ?? [];
                        ?>
                            <tr>
                                <td class="rankagre-route-td-route">
                                    <a href="<?php echo esc_url($post['url']); ?>" target="_blank" rel="noopener" class="rankagre-analytics-top-title"><?php echo esc_html($post['title']); ?></a>
                                </td>
                                <?php foreach ($top_bots_for_posts as $bot):
                                    $cell = isset($by_bot[$bot]) ? (int) $by_bot[$bot] : 0;
                                ?>
                                    <td class="rankagre-route-td-cell <?php echo esc_attr($cell === 0 ? 'rankagre-route-zero' : ''); ?>">
                                        <?php echo $cell === 0 ? '·' : esc_html(number_format_i18n($cell)); ?>
                                    </td>
                                <?php endforeach; ?>
                                <td class="rankagre-route-td-total">
                                    <?php echo esc_html(number_format_i18n($post['hits'])); ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <?php
        /* v0.9.9997 — Indicateur brut "Mode de service du Markdown".
           Affiche en une ligne combien de hits Markdown sont venus d'une vraie
           négociation Accept: text/markdown vs combien sont issus du forçage
           par User-Agent. Permet de mesurer l'adoption du standard par les bots IA.
           Affiché uniquement si on a au moins 1 hit Markdown avec suffix de source. */
        $md_accept_count = 0;
        $md_ua_count = 0;
        $md_url_count = 0;
        $md_query_count = 0;
        if (!empty($route_stats['matrix']) && is_array($route_stats['matrix'])) {
            foreach ($route_stats['matrix'] as $bot_name => $types) {
                if (!is_array($types)) continue;
                foreach ($types as $type => $count) {
                    if (!is_string($type)) continue;
                    $count = (int) $count;
                    if ($count <= 0) continue;
                    if (strpos($type, 'markdown-cache-hit-') !== 0
                        && strpos($type, 'markdown-rebuild-') !== 0) continue;
                    $source = '';
                    if (substr($type, -strlen('-accept')) === '-accept') {
                        $source = 'accept';
                    } elseif (substr($type, -strlen('-user-agent')) === '-user-agent') {
                        $source = 'user-agent';
                    } elseif (substr($type, -strlen('-md-url')) === '-md-url') {
                        $source = 'md-url';
                    } elseif (substr($type, -strlen('-query')) === '-query') {
                        $source = 'query';
                    }
                    if ($source === 'accept')     $md_accept_count += $count;
                    if ($source === 'user-agent') $md_ua_count     += $count;
                    if ($source === 'md-url')     $md_url_count    += $count;
                    if ($source === 'query')      $md_query_count  += $count;
                }
            }
        }
        $md_total_tagged = $md_accept_count + $md_ua_count + $md_url_count + $md_query_count;
        if ($md_total_tagged > 0):
            $md_accept_pct = (int) round(100 * $md_accept_count / $md_total_tagged);
        ?>
            <div class="rankagre-md-source-summary" style="margin: 16px 0 8px; padding: 10px 14px; background: #f6f7f7; border-left: 3px solid #2271b1; font-size: 13px; line-height: 1.6;">
                <strong><?php esc_html_e('Mode de service du Markdown (30 derniers jours)', 'rankit-agent-ready'); ?></strong> :
                <?php
                printf(
                    /* translators: %1$d = hits via Accept, %2$d = hits via User-Agent, %3$d = pourcentage Accept */
                    esc_html__('%1$d via négociation Accept | %2$d via détection User-Agent (soit %3$d%% d\'adoption du standard)', 'rankit-agent-ready'),
                    (int) $md_accept_count,
                    (int) $md_ua_count,
                    (int) $md_accept_pct
                );
                if ($md_url_count > 0 || $md_query_count > 0) {
                    echo ' &middot; ' . esc_html(sprintf(
                        /* translators: %1$d = hits URL .md directe, %2$d = hits ?format=markdown */
                        __('autres : %1$d URL .md directe, %2$d ?format=markdown', 'rankit-agent-ready'),
                        $md_url_count,
                        $md_query_count
                    ));
                }
                ?>
            </div>
        <?php endif; ?>

        <?php
        /* === Card "Routes lues par les IA" : matrice bot × content_type ===
           Répond à la question essentielle : quels bots IA lisent vraiment quelles
           routes (llms.txt, .md, articles HTML, web-bot-auth) ? */
        if (!empty($route_stats['matrix'])):
            // v0.9.158 : libellés humains des routes (matrice bot × content_type).
            // Split du label 'markdown' en deux : cache-hit (servi depuis disque,
            // rapide) vs rebuild (régénéré à la volée, plus lent). Permet à
            // l'utilisateur de mesurer son ratio cache. Renommage de
            // 'markdown-static' en libellé plus honnête ("Téléchargement direct .md")
            // car ce content_type correspond aux bots qui tapent directement l'URL
            // du fichier .md (via .htaccess + endpoint init priorité 1), pas du
            // "static" au sens Apache pur sans PHP.
            // v0.9.964 : libellé explicite pour l'ancien slug 'markdown' legacy
            // (utilisé avant le split v0.9.158 en cache-hit / rebuild / static).
            // Plutôt que d'afficher "[markdown] (non catégorisé)" qui est cryptique,
            // on indique clairement que ce sont des hits historiques d'avant la
            // catégorisation. Ces hits sont auto-purgés après 30 jours (cf. ci-dessous).
            $route_labels = [
                'markdown-cache-hit' => __('Markdown servi depuis cache disque', 'rankit-agent-ready'),
                'markdown-rebuild' => __('Markdown régénéré à la volée', 'rankit-agent-ready'),
                // v0.9.9997 : libellés pour les variantes suffixées (par source de négociation)
                'markdown-cache-hit-accept'      => __('Markdown cache · via Accept', 'rankit-agent-ready'),
                'markdown-cache-hit-user-agent'  => __('Markdown cache · via User-Agent', 'rankit-agent-ready'),
                'markdown-cache-hit-md-url'      => __('Markdown cache · via URL .md', 'rankit-agent-ready'),
                'markdown-cache-hit-query'       => __('Markdown cache · via ?format=md', 'rankit-agent-ready'),
                'markdown-rebuild-accept'        => __('Markdown rebuild · via Accept', 'rankit-agent-ready'),
                'markdown-rebuild-user-agent'    => __('Markdown rebuild · via User-Agent', 'rankit-agent-ready'),
                'markdown-rebuild-md-url'        => __('Markdown rebuild · via URL .md', 'rankit-agent-ready'),
                'markdown-rebuild-query'         => __('Markdown rebuild · via ?format=md', 'rankit-agent-ready'),
                'markdown-static' => __('Téléchargement direct .md', 'rankit-agent-ready'),
                'markdown' => __('Markdown (avant catégorisation, historique)', 'rankit-agent-ready'),
                'llms-txt' => __('/llms.txt', 'rankit-agent-ready'),
                'llms-full-txt' => __('/llms-full.txt (index complet)', 'rankit-agent-ready'),
                'sitemap-md' => __('/sitemap-md.xml (liste des .md)', 'rankit-agent-ready'),
                'homepage' => __('Page d\'accueil (Markdown)', 'rankit-agent-ready'),
                'web-bot-auth' => __('Web Bot Auth', 'rankit-agent-ready'),
                'api-catalog' => __('/.well-known/api-catalog', 'rankit-agent-ready'),
                'agent-skills-index' => __('/.well-known/agent-skills/ (index)', 'rankit-agent-ready'),
                'auth-md' => __('/auth.md', 'rankit-agent-ready'),
                'html-silent' => __('HTML servi (UA off — angle mort)', 'rankit-agent-ready'),
                'unknown' => __('Autres', 'rankit-agent-ready'),
            ];
            /* v0.9.964 : ajout du préfixe 'agent-skill-' (dynamique : chaque skill a son slug).
               Détection au runtime et mapping vers un libellé propre. */
            /* v0.9.903 : afficher TOUS les content_types présents en BDD avec
               au moins 1 hit, pas seulement ceux référencés dans $route_labels.
               Évite la disparition de hits historiques quand des content_types
               sont renommés/dépréciés entre versions (cas typique : ancien
               'markdown' avant le split v0.9.158 qui n'a plus de libellé).
               Ces content_types orphelins sont affichés avec leur slug brut +
               mention "(non catégorisé)" pour transparence utilisateur. */
            $types_with_hits = [];
            $all_types_in_db = array_keys($route_stats['totals_by_type'] ?? []);
            foreach ($all_types_in_db as $type) {
                if ((int) ($route_stats['totals_by_type'][$type] ?? 0) > 0) {
                    $types_with_hits[] = $type;
                }
            }
            // Limite à 5 bots maximum (les plus actifs) pour ne pas surcharger la card
            $top_bots = array_slice($route_stats['bots'], 0, 5);
        ?>
            <h4 class="rankagre-analytics-subtitle">
                <?php esc_html_e('Routes lues par les IA (30 derniers jours)', 'rankit-agent-ready'); ?>
            </h4>
            <p class="rankagre-analytics-route-help">
                <?php esc_html_e('Vérifiez quels bots IA visitent réellement chaque route. Particulièrement utile pour mesurer si /llms.txt est consulté ou non.', 'rankit-agent-ready'); ?>
            </p>

            <?php /* v0.9.904 : callout pédagogique en collapsible. Fermé par défaut
                     pour ne pas alourdir le dashboard pour les utilisateurs experts,
                     mais reste accessible pour ceux qui veulent comprendre. Pattern
                     <details>/<summary> cohérent avec les autres collapsibles du plugin
                     (genre "Caches secondaires (avancé)"). */ ?>
            <details class="rankagre-callout rankagre-callout-collapsible" style="max-width:840px;margin:12px 0 18px;cursor:pointer">
                <summary style="display:flex;align-items:center;gap:10px;list-style:none;padding:4px 0">
                    <span style="display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;flex-shrink:0;color:#2271b1">
                        <?php echo wp_kses(\RankitAgentReady\icon('info', ['size' => 22]), \RankitAgentReady\kses_svg()); ?>
                    </span>
                    <span class="rankagre-callout-title" style="flex:1;font-weight:600;color:#1d2327;text-transform:uppercase;font-size:12px;letter-spacing:0.4px"><?php esc_html_e('Comprendre les 3 routes Markdown', 'rankit-agent-ready'); ?></span>
                    <span style="color:#646970;font-size:18px;line-height:1" class="rankagre-collapsible-chevron-fallback">▸</span>
                </summary>
                <div style="padding:12px 0 4px 32px">
                    <ul style="margin:0;padding:0;list-style:none;font-size:13px;line-height:1.65;color:#1d2327">
                        <li style="margin-bottom:10px">
                            <strong><?php esc_html_e('Téléchargement direct .md', 'rankit-agent-ready'); ?></strong> —
                            <?php esc_html_e('Le bot demande directement l\'URL du fichier .md (ex. /wp-content/uploads/rankit-agent-ready/posts/article.html.md). Cas le plus rapide : Apache sert le fichier sans charger WordPress. Les bots IA reconnus passent par un endpoint PHP minimal pour le tracking, mais le pipeline WordPress reste à l\'écart.', 'rankit-agent-ready'); ?>
                        </li>
                        <li style="margin-bottom:10px">
                            <strong><?php esc_html_e('Markdown servi depuis cache disque', 'rankit-agent-ready'); ?></strong> —
                            <?php esc_html_e('Le bot demande l\'URL canonique de l\'article (ex. /mon-article/) avec l\'en-tête HTTP', 'rankit-agent-ready'); ?>
                            <code>Accept: text/markdown</code>
                            <?php esc_html_e('(ou via son User-Agent IA reconnu). WordPress charge, puis sert le fichier .md jumeau s\'il existe sur disque. Rapide (~10 ms) car juste un readfile().', 'rankit-agent-ready'); ?>
                        </li>
                        <li>
                            <strong><?php esc_html_e('Markdown régénéré à la volée', 'rankit-agent-ready'); ?></strong> —
                            <?php esc_html_e('Même requête que ci-dessus mais le fichier .md jumeau n\'existe pas sur disque. WordPress reconstruit le Markdown via PHP (~150-500 ms). Si vous voyez beaucoup de hits ici, lancez la régénération depuis l\'onglet Cache & Statique pour décharger le serveur.', 'rankit-agent-ready'); ?>
                        </li>
                    </ul>
                </div>
            </details>
            <div class="rankagre-analytics-route-table-wrap">
                <table class="rankagre-analytics-route-table">
                    <thead>
                        <tr>
                            <th class="rankagre-route-th-route"><?php esc_html_e('Route', 'rankit-agent-ready'); ?></th>
                            <?php foreach ($top_bots as $bot): ?>
                                <th class="rankagre-route-th-bot"><?php echo esc_html($bot); ?></th>
                            <?php endforeach; ?>
                            <th class="rankagre-route-th-total"><?php esc_html_e('Total', 'rankit-agent-ready'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        /* v0.9.964 : helper pour libellé d'un content_type avec
                           fallback amical si pas de libellé connu. Détecte les
                           slugs dynamiques 'agent-skill-<name>' et les mappe vers
                           un libellé explicite. Pour les autres slugs inconnus,
                           affiche le slug entre crochets — version moins cryptique
                           que "(non catégorisé)" qui inquiétait l'utilisateur. */
                        $get_route_label = function ($type) use ($route_labels) {
                            if (isset($route_labels[$type])) return $route_labels[$type];
                            // Skills dynamiques : agent-skill-<name> → libellé propre
                            if (strpos($type, 'agent-skill-') === 0) {
                                $skill_name = substr($type, strlen('agent-skill-'));
                                return sprintf(
                                    /* translators: %s: nom du skill */
                                    __('Agent Skill : %s', 'rankit-agent-ready'),
                                    $skill_name
                                );
                            }
                            return sprintf(
                                /* translators: %s: slug technique du content_type, généralement legacy */
                                __('Route %s (legacy)', 'rankit-agent-ready'),
                                $type
                            );
                        };

                        /* v0.9.901 : refactor du rendu de la matrice routes.
                           On groupe les routes markdown-* (cache-hit, rebuild,
                           téléchargement direct, legacy) et on affiche une ligne
                           "Total HTTP" agrégée pour donner un sous-total clair. */
                        $markdown_route_types = ['markdown-cache-hit', 'markdown-rebuild', 'markdown-static', 'markdown'];

                        // Étape 1 : afficher les routes markdown-* (cache-hit + rebuild + direct + legacy)
                        $markdown_total_by_bot = array_fill_keys($top_bots, 0);
                        $markdown_grand_total = 0;
                        $markdown_rows_shown = 0;

                        foreach ($types_with_hits as $type):
                            if (!in_array($type, $markdown_route_types, true)) continue;
                            $type_total = (int) $route_stats['totals_by_type'][$type];
                            $markdown_grand_total += $type_total;
                            $markdown_rows_shown++;
                        ?>
                            <tr>
                                <td class="rankagre-route-td-route">
                                    <?php echo esc_html($get_route_label($type)); ?>
                                </td>
                                <?php foreach ($top_bots as $bot):
                                    $cell = isset($route_stats['matrix'][$bot][$type]) ? (int) $route_stats['matrix'][$bot][$type] : 0;
                                    $markdown_total_by_bot[$bot] += $cell;
                                ?>
                                    <td class="rankagre-route-td-cell <?php echo esc_attr($cell === 0 ? 'rankagre-route-zero' : ''); ?>">
                                        <?php echo esc_html(number_format_i18n($cell)); ?>
                                    </td>
                                <?php endforeach; ?>
                                <td class="rankagre-route-td-total">
                                    <strong><?php echo esc_html(number_format_i18n($type_total)); ?></strong>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                        <?php if ($markdown_rows_shown > 1): /* Affiche Total HTTP seulement s'il y a au moins 2 lignes markdown-* à agréger */ ?>
                            <tr class="rankagre-route-subtotal">
                                <td class="rankagre-route-td-route" style="font-style:italic;border-top:1px solid #dcdcde;padding-top:10px">
                                    <?php esc_html_e('Total HTTP (dynamique + statique)', 'rankit-agent-ready'); ?>
                                </td>
                                <?php foreach ($top_bots as $bot): ?>
                                    <td class="rankagre-route-td-cell <?php echo esc_attr($markdown_total_by_bot[$bot] === 0 ? 'rankagre-route-zero' : ''); ?>" style="border-top:1px solid #dcdcde;padding-top:10px">
                                        <strong><?php echo esc_html(number_format_i18n($markdown_total_by_bot[$bot])); ?></strong>
                                    </td>
                                <?php endforeach; ?>
                                <td class="rankagre-route-td-total" style="border-top:1px solid #dcdcde;padding-top:10px">
                                    <strong><?php echo esc_html(number_format_i18n($markdown_grand_total)); ?></strong>
                                </td>
                            </tr>
                        <?php endif; ?>

                        <?php
                        // Étape 2 : afficher les autres routes (llms-txt, llms-full-txt, sitemap-md, html, web-bot-auth, etc.)
                        foreach ($types_with_hits as $type):
                            if (in_array($type, $markdown_route_types, true)) continue;
                            $type_total = (int) $route_stats['totals_by_type'][$type];
                            $is_llms = ($type === 'llms-txt');
                        ?>
                            <tr class="<?php echo esc_attr($is_llms ? 'rankagre-route-highlight' : ''); ?>">
                                <td class="rankagre-route-td-route">
                                    <?php echo esc_html($get_route_label($type)); ?>
                                </td>
                                <?php foreach ($top_bots as $bot):
                                    $cell = isset($route_stats['matrix'][$bot][$type]) ? (int) $route_stats['matrix'][$bot][$type] : 0;
                                ?>
                                    <td class="rankagre-route-td-cell <?php echo esc_attr($cell === 0 ? 'rankagre-route-zero' : ''); ?>">
                                        <?php echo esc_html(number_format_i18n($cell)); ?>
                                    </td>
                                <?php endforeach; ?>
                                <td class="rankagre-route-td-total">
                                    <strong><?php echo esc_html(number_format_i18n($type_total)); ?></strong>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <?php
                    /* v0.9.903 : tfoot TOTAL. Itère sur TOUS les content_types
                       en BDD (totals_by_type), donc inclut les hits orphelins
                       sans libellé connu — préserve cohérence avec "Hits IA Total"
                       qui utilise désormais la même source (route_stats). */
                    $grand_total_by_bot = array_fill_keys($top_bots, 0);
                    $grand_total_all = 0;
                    $all_types_in_db = array_keys($route_stats['totals_by_type'] ?? []);
                    foreach ($all_types_in_db as $type) {
                        $grand_total_all += (int) ($route_stats['totals_by_type'][$type] ?? 0);
                        foreach ($top_bots as $bot) {
                            $grand_total_by_bot[$bot] += isset($route_stats['matrix'][$bot][$type]) ? (int) $route_stats['matrix'][$bot][$type] : 0;
                        }
                    }
                    ?>
                    <tfoot>
                        <tr style="font-weight:700;border-top:2px solid #1d2327">
                            <td class="rankagre-route-td-route" style="padding-top:14px">
                                <strong><?php esc_html_e('TOTAL', 'rankit-agent-ready'); ?></strong>
                            </td>
                            <?php foreach ($top_bots as $bot): ?>
                                <td class="rankagre-route-td-cell <?php echo esc_attr($grand_total_by_bot[$bot] === 0 ? 'rankagre-route-zero' : ''); ?>" style="padding-top:14px">
                                    <strong><?php echo esc_html(number_format_i18n($grand_total_by_bot[$bot])); ?></strong>
                                </td>
                            <?php endforeach; ?>
                            <td class="rankagre-route-td-total" style="padding-top:14px">
                                <strong><?php echo esc_html(number_format_i18n($grand_total_all)); ?></strong>
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <?php
            // Petit insight sur llms.txt si pertinent
            $llms_total = (int) ($route_stats['totals_by_type']['llms-txt'] ?? 0);
            if ($llms_total === 0 && $route_stats['grand_total'] > 10):
            ?>
                <p class="rankagre-analytics-route-insight rankagre-route-insight-empty">
                    <strong><?php esc_html_e('Insight :', 'rankit-agent-ready'); ?></strong>
                    <?php esc_html_e('Sur les 30 derniers jours, aucun bot IA n\'a consulté /llms.txt malgré son activité sur d\'autres routes. Le fichier reste utile pour les futurs crawlers, mais son adoption actuelle est faible.', 'rankit-agent-ready'); ?>
                </p>
            <?php elseif ($llms_total > 0): ?>
                <p class="rankagre-analytics-route-insight rankagre-route-insight-positive">
                    <strong><?php esc_html_e('Insight :', 'rankit-agent-ready'); ?></strong>
                    <?php
                    printf(
                        /* translators: %d: total number of /llms.txt requests over the last 30 days */
                        esc_html__('/llms.txt a été consulté %d fois sur les 30 derniers jours. Le fichier a une utilité mesurable.', 'rankit-agent-ready'),
                        absint($llms_total)
                    );
                    ?>
                </p>
            <?php endif; ?>
        <?php endif; ?>


        <?php render_tracking_explanation(); ?>
    </div>

    <?php rankagre_js_open(); ?>
    /* Initialisation des graphiques Chart.js. Chart.js est chargé via wp_enqueue_script
       avec defer pour ne pas bloquer le rendu. On attend qu'il soit dispo avant d'instancier. */
    (function() {
        var palette = ['#1d4ed8', '#16a34a', '#dc2626', '#d97706', '#7c3aed', '#0891b2', '#db2777', '#65a30d', '#ea580c', '#0e7490'];
        var dailyData = <?php echo wp_json_encode($daily_total); ?>;
        var dailyLabels = <?php echo wp_json_encode($daily_labels); ?>;
        var botLabels = <?php echo wp_json_encode($bot_labels); ?>;
        var botCounts = <?php echo wp_json_encode($bot_counts); ?>;

        function initCharts() {
            if (typeof Chart === 'undefined') {
                /* Chart.js pas encore chargé, on retente dans 50ms (max 40 tentatives = 2s).
                   Si toujours pas chargé après 2s, on abandonne silencieusement. */
                if (initCharts.tries === undefined) initCharts.tries = 0;
                if (initCharts.tries++ < 40) {
                    setTimeout(initCharts, 50);
                }
                return;
            }

            var dailyCtx = document.getElementById('rankagre-analytics-daily');
            if (dailyCtx) {
                new Chart(dailyCtx, {
                    type: 'bar',
                    data: {
                        labels: dailyLabels,
                        datasets: [{
                            label: '<?php echo esc_js(__('Hits IA', 'rankit-agent-ready')); ?>',
                            data: dailyData,
                            backgroundColor: '#1d4ed8',
                            borderRadius: 3,
                            barThickness: 'flex',
                            maxBarThickness: 14,
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        animation: { duration: 200 },
                        plugins: { legend: { display: false } },
                        scales: {
                            x: { grid: { display: false }, ticks: { font: { size: 10 } } },
                            y: { beginAtZero: true, ticks: { font: { size: 10 }, precision: 0 } }
                        }
                    }
                });
            }

            var botsCtx = document.getElementById('rankagre-analytics-bots');
            if (botsCtx) {
                new Chart(botsCtx, {
                    type: 'bar',
                    data: {
                        labels: botLabels,
                        datasets: [{
                            label: '<?php echo esc_js(__('Hits', 'rankit-agent-ready')); ?>',
                            data: botCounts,
                            backgroundColor: palette,
                            borderRadius: 3,
                        }]
                    },
                    options: {
                        indexAxis: 'y',
                        responsive: true,
                        maintainAspectRatio: false,
                        animation: { duration: 200 },
                        plugins: { legend: { display: false } },
                        scales: {
                            x: { beginAtZero: true, ticks: { font: { size: 10 }, precision: 0 } },
                            y: { grid: { display: false }, ticks: { font: { size: 11 } } }
                        }
                    }
                });
            }
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initCharts);
        } else {
            initCharts();
        }
    })();
    <?php rankagre_js_close(); ?>
    <?php
}

/**
 * v0.9.912 — Rend l'onglet "Activité des crawlers non-IA" du dashboard admin.
 *
 * Wrapper qui boucle sur les 3 catégories (RANKAGRE_CAT_SEO, RANKAGRE_CAT_SCRAPER, RANKAGRE_CAT_SEARCH)
 * et appelle render_other_category_block() pour chacune. Architecture en
 * sections empilées sous le bloc Analytics IA principal.
 *
 * Conserve le nom render_seo_analytics_block() pour compat ascendante avec
 * v0.9.911 (appelé depuis class-settings.php).
 *
 * @since 0.9.911 (v0.9.912 : étendu à 3 catégories)
 */
function render_seo_analytics_block(): void
{
    foreach (tracking_categories() as $category => $info) {
        render_other_category_block($category, $info);
    }
}

/**
 * v0.9.912 — Rend une section "Activité des crawlers" pour une catégorie donnée.
 *
 * 3 états possibles, identiques au pattern v0.9.911 :
 *   1. Opt-in désactivé pour cette catégorie → bloc d'invitation à activer
 *   2. Opt-in activé mais aucune donnée encore → message d'attente
 *   3. Opt-in activé + données → tableau récap avec hits par bot
 *
 * Pour RANKAGRE_CAT_SEARCH spécifiquement : pas de bouton "Bloquer ce bot" (la
 * whitelist est en lecture seule par sécurité, cf. image 3 de l'admin
 * Filtrage de robots). À la place, badge "Whitelist permanente".
 *
 * @param string $category L'identifiant de la catégorie (RANKAGRE_CAT_SEO, RANKAGRE_CAT_SCRAPER, RANKAGRE_CAT_SEARCH)
 * @param array  $info     Métadonnées de la catégorie (label, description, setting_key, list_fn)
 * @since 0.9.912
 */
function render_other_category_block(string $category, array $info): void
{
    $settings = get_plugin_settings();
    $setting_key = $info['setting_key'];
    $cat_label = $info['label'];
    $cat_description = $info['description'];

    // === État 1 : option désactivée pour cette catégorie ===
    if (empty($settings[$setting_key])) {
        ?>
        <div class="rankagre-analytics-disabled" style="margin-top:20px">
            <h3 class="rankagre-analytics-title">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0;vertical-align:-3px;margin-right:6px"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                <?php echo esc_html($cat_label); ?>
            </h3>
            <p style="margin:0 0 10px;font-size:13px;color:#50575e">
                <?php echo esc_html($cat_description); ?>
            </p>
            <p style="margin:0;font-size:12px;color:#787c82">
                <?php esc_html_e('Activable dans', 'rankit-agent-ready'); ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=rankit-agent-ready#config')); ?>" class="rankagre-tab-link" data-target-tab="config"><?php esc_html_e('Configuration', 'rankit-agent-ready'); ?></a>
                <?php esc_html_e('> Crawlers non-IA.', 'rankit-agent-ready'); ?>
            </p>
        </div>
        <?php
        return;
    }

    $data = get_other_analytics_data($category, 30);

    // === État 2 : option activée mais aucune donnée encore ===
    if ($data['total'] === 0) {
        ?>
        <div class="rankagre-analytics-empty" style="margin-top:20px">
            <h3 class="rankagre-analytics-title">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0;vertical-align:-3px;margin-right:6px"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                <?php echo esc_html($cat_label); ?>
            </h3>
            <p style="margin:0;font-size:13px;color:#50575e">
                <?php esc_html_e('Le suivi est activé mais aucun bot de cette catégorie n\'a encore visité votre site sur les 30 derniers jours. Les données apparaîtront ici dès qu\'un bot reconnu crawlera une de vos pages.', 'rankit-agent-ready'); ?>
            </p>
        </div>
        <?php
        return;
    }

    // === État 3 : option activée + données disponibles ===
    $bot_filter_url = admin_url('admin.php?page=rankit-agent-ready#bots');
    $is_search = ($category === RANKAGRE_CAT_SEARCH);
    /* Couleur d'accent par catégorie pour visualisation rapide. */
    $accent_colors = [
        RANKAGRE_CAT_SEO     => '#7c3aed', // violet
        RANKAGRE_CAT_SCRAPER => '#dc2626', // rouge
        RANKAGRE_CAT_SEARCH  => '#16a34a', // vert
    ];
    $accent = $accent_colors[$category] ?? '#1d4ed8';

    /* Récupère la liste de référence pour les métadonnées (vendor, description) */
    $list_fn = $info['list_fn'];
    $known_bots = function_exists($list_fn) ? call_user_func($list_fn) : [];
    ?>
    <div class="rankagre-seo-analytics" style="margin-top:24px;background:#fff;border:1px solid #dcdcde;border-left:3px solid <?php echo esc_attr($accent); ?>;border-radius:8px;padding:20px 24px;box-shadow:0 1px 2px rgba(0,0,0,0.04)">
        <h3 class="rankagre-analytics-title" style="margin:0 0 4px;font-size:15px;font-weight:600;color:#1d2327;display:flex;align-items:center;gap:6px">
            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="<?php echo esc_attr($accent); ?>" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:18px;height:18px;flex-shrink:0"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
            <?php echo esc_html($cat_label); ?>
        </h3>
        <p style="margin:0 0 16px;font-size:12px;color:#787c82">
            <?php
            printf(
                /* translators: 1: total hits, 2: nombre de bots distincts, 3: jours avec activité */
                esc_html__('%1$s hits sur 30 jours par %2$s bot(s) distinct(s) — %3$s jour(s) avec activité.', 'rankit-agent-ready'),
                '<strong>' . esc_html(number_format_i18n((int) $data['total'])) . '</strong>',
                '<strong>' . esc_html((string) count($data['by_bot'])) . '</strong>',
                '<strong>' . esc_html((string) $data['days_with_activity']) . '</strong>'
            );
            ?>
        </p>

        <table class="wp-list-table widefat striped" style="margin-top:8px">
            <thead>
                <tr>
                    <th style="width:40%"><?php esc_html_e('Bot détecté', 'rankit-agent-ready'); ?></th>
                    <th style="width:35%"><?php esc_html_e('Vendor', 'rankit-agent-ready'); ?></th>
                    <th style="width:25%;text-align:right"><?php esc_html_e('Hits 30j', 'rankit-agent-ready'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php
                /* v1.0.0-rc4 : Analytics en lecture seule. Le blocage des bots se gère
                   exclusivement depuis Configuration → Filtrage robots (3 mécanismes
                   complémentaires). Cette page ne porte plus de logique d'action. */
                foreach ($data['by_bot'] as $bot => $hits) :
                    $bot_info = $known_bots[$bot] ?? null;
                    $vendor = $bot_info['vendor'] ?? '—';
                    $service = $bot_info['service'] ?? '';
                ?>
                    <tr>
                        <td>
                            <strong><?php echo esc_html($bot); ?></strong>
                            <?php if ($bot_info && !empty($bot_info['description'])) : ?>
                                <p style="margin:2px 0 0;font-size:11px;color:#787c82"><?php echo esc_html(rankagre_i18n_bot_text((string) $bot_info['description'])); ?></p>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($service) : ?>
                                <a href="<?php echo esc_url('https://' . $service); ?>" target="_blank" rel="noopener noreferrer" style="color:#50575e"><?php echo esc_html($vendor); ?></a>
                            <?php else : ?>
                                <?php echo esc_html($vendor); ?>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:right;font-family:Consolas,monospace;font-size:13px">
                            <?php echo esc_html(number_format_i18n((int) $hits)); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php if ($is_search) : ?>
            <p style="margin:14px 0 0;font-size:11px;color:#787c82;line-height:1.5">
                <strong><?php esc_html_e('Lecture seule :', 'rankit-agent-ready'); ?></strong>
                <?php esc_html_e('Ces moteurs de recherche sont protégés contre tout blocage accidentel (un mauvais clic sur Googlebot peut coûter des milliers d\'euros en revenu publicitaire). Pour les bloquer malgré tout, modifiez manuellement votre .htaccess.', 'rankit-agent-ready'); ?>
            </p>
        <?php else : ?>
            <?php
            /* v1.0.0-rc4 : redirection vers Configuration pour toute action de blocage.
               Analytics est en lecture seule depuis cette version. */
            $bot_filter_config_url = admin_url('admin.php?page=rankit-agent-ready#rankagre-bot-filter-section');
            ?>
            <p style="margin:14px 0 0;font-size:12px;color:#50575e;line-height:1.5">
                <strong><?php esc_html_e('Pour bloquer ou autoriser un bot :', 'rankit-agent-ready'); ?></strong>
                <a href="<?php echo esc_url($bot_filter_config_url); ?>" style="color:#1d4ed8;text-decoration:underline"><?php esc_html_e('Configuration → Filtrage robots', 'rankit-agent-ready'); ?></a>.
                <?php esc_html_e('Vous y trouverez les cases à cocher du bloc .htaccess de filtrage et le pattern cadenas double (robots.txt + .htaccess) par bot.', 'rankit-agent-ready'); ?>
            </p>
            <p style="margin:8px 0 0;font-size:11px;color:#787c82;line-height:1.5">
                <strong><?php esc_html_e('Note confidentialité :', 'rankit-agent-ready'); ?></strong>
                <?php esc_html_e('Ces données sont stockées localement uniquement (option rankagre_other_route_stats) et ne sont JAMAIS envoyées à l\'observatoire communautaire wp-agent-ready.com. Seules les statistiques des bots IA sont partagées (et uniquement si vous avez activé l\'opt-in).', 'rankit-agent-ready'); ?>
            </p>
        <?php endif; ?>
    </div>
    <?php
}

/**
 * Affiche un panneau "Que tracke ce dashboard ?" en transparence totale.
 *
 * Affiché en permanence en bas du dashboard analytics (que ce soit l'état initial
 * sans données ou l'état actif avec hits enregistrés). Liste les 5 routes
 * surveillées, les données effectivement collectées, et surtout les données
 * NON collectées pour rassurer sur la conformité RGPD.
 *
 * Pattern transparence radicale : c'est un argument commercial fort (utilisateurs
 * prudents) ET une condition de passage de la review WordPress.org (politique
 * stricte sur la collecte de données depuis 2024).
 *
 * Aucun JavaScript : le panneau utilise simplement des sections statiques.
 */
function render_tracking_explanation(): void
{
    ?>
    <div class="rankagre-tracking-explanation">
        <h4 class="rankagre-tracking-explanation-title">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:16px;height:16px;flex-shrink:0;vertical-align:-2px;margin-right:6px">
                <circle cx="12" cy="12" r="10"/>
                <line x1="12" y1="16" x2="12" y2="12"/>
                <line x1="12" y1="8" x2="12.01" y2="8"/>
            </svg>
            <?php esc_html_e('Que tracke ce dashboard ?', 'rankit-agent-ready'); ?>
        </h4>

        <div class="rankagre-tracking-explanation-grid">

            <div class="rankagre-tracking-explanation-col">
                <h5><?php esc_html_e('Routes surveillées', 'rankit-agent-ready'); ?></h5>
                <ul class="rankagre-tracking-list">
                    <li>
                        <strong><?php esc_html_e('Pages HTML', 'rankit-agent-ready'); ?></strong>
                        <span><?php esc_html_e('vos articles, pages et accueil consultés par un bot IA', 'rankit-agent-ready'); ?></span>
                    </li>
                    <li>
                        <strong><?php esc_html_e('Markdown via négociation HTTP', 'rankit-agent-ready'); ?></strong>
                        <span><?php esc_html_e('même URLs, mais avec header Accept: text/markdown', 'rankit-agent-ready'); ?></span>
                    </li>
                    <li>
                        <strong><?php esc_html_e('Fichiers .md statiques', 'rankit-agent-ready'); ?></strong>
                        <span><?php esc_html_e('vos articles servis en .md (ex: /mon-article.md, /index.md)', 'rankit-agent-ready'); ?></span>
                    </li>
                    <li>
                        <strong><?php esc_html_e('/llms.txt', 'rankit-agent-ready'); ?></strong>
                        <span><?php esc_html_e('physique ou dynamique, le tracking fonctionne dans les deux cas', 'rankit-agent-ready'); ?></span>
                    </li>
                    <li>
                        <strong><?php esc_html_e('Annuaire Web Bot Auth', 'rankit-agent-ready'); ?></strong>
                        <span><?php esc_html_e('routes /.well-known/web-bot-auth/ pour authentification cryptographique', 'rankit-agent-ready'); ?></span>
                    </li>
                </ul>
            </div>

            <div class="rankagre-tracking-explanation-col">
                <h5 class="rankagre-tracking-h5-on">
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;vertical-align:-2px;margin-right:4px">
                        <polyline points="20 6 9 17 4 12"/>
                    </svg>
                    <?php esc_html_e('Données collectées', 'rankit-agent-ready'); ?>
                </h5>
                <ul class="rankagre-tracking-list rankagre-tracking-list-on">
                    <li><?php esc_html_e('Nom court du bot identifié (ex: ClaudeBot, GPTBot)', 'rankit-agent-ready'); ?></li>
                    <li><?php esc_html_e('URL de la page consultée', 'rankit-agent-ready'); ?></li>
                    <li><?php esc_html_e('Date et heure du hit (UTC)', 'rankit-agent-ready'); ?></li>
                    <li><?php esc_html_e('Type de contenu servi (HTML, Markdown, llms.txt, etc.)', 'rankit-agent-ready'); ?></li>
                </ul>

                <h5 class="rankagre-tracking-h5-off">
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width:14px;height:14px;vertical-align:-2px;margin-right:4px">
                        <line x1="18" y1="6" x2="6" y2="18"/>
                        <line x1="6" y1="6" x2="18" y2="18"/>
                    </svg>
                    <?php esc_html_e('Données NON collectées (RGPD)', 'rankit-agent-ready'); ?>
                </h5>
                <ul class="rankagre-tracking-list rankagre-tracking-list-off">
                    <li><?php esc_html_e('Aucune adresse IP en clair (juste un hash temporaire pour rate-limiting, expire en 1 minute)', 'rankit-agent-ready'); ?></li>
                    <li><?php esc_html_e('Aucun User-Agent complet (juste le nom court du bot)', 'rankit-agent-ready'); ?></li>
                    <li><?php esc_html_e('Aucun visiteur humain (uniquement les bots IA reconnus)', 'rankit-agent-ready'); ?></li>
                    <li><?php esc_html_e('Aucun cookie ; aucun envoi externe, sauf si vous activez vous-même l\'observatoire (statistiques anonymes)', 'rankit-agent-ready'); ?></li>
                </ul>
            </div>

        </div>
    </div>
    <?php
}

/* === v1.0.0-rc4 : suppression du handler AJAX rankagre_toggle_bot_block ===========
   Analytics est désormais en lecture seule. Le blocage de bots se gère
   exclusivement depuis Configuration → Filtrage robots. Le handler, son nonce
   `rankagre_toggle_bot_block`, ses CSS et son JS ont été retirés en bloc.
   La cle `rankagre_settings.bot_block_list` reste consommee par
   resolve_access_policy_bots() pour piloter robots.txt et n'est PAS touchee
   par cette livraison (preservation comportement existant sur sites en prod).
   ============================================================================ */

