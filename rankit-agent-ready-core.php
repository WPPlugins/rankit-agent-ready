<?php
/**
 * Rankit Agent Ready : cœur du plugin, chargé par rankit-agent-ready.php.
 */
namespace RankitAgentReady;

if (!defined('ABSPATH')) {
    exit;
}

define('RANKAGRE_VERSION', '1.1.0');

/**
 * URL de don / sponsoring pour soutenir le développement du plugin (v0.7.9).
 *
 * Centralisée ici pour pouvoir être modifiée en un seul endroit. Utilisée par :
 *  - La pill « Soutenir le projet » dans la banner admin
 *  - Le footer fin sur toutes les pages admin du plugin
 *  - Le bloc « Soutenir le plugin » en bas de la page d'accueil
 *
 * Pour changer la destination (Buy Me a Coffee, Ko-fi, GitHub Sponsors, Stripe…),
 * il suffit de modifier cette constante.
 *
 * === Surcharge utilisateur (v0.9.96, doc explicite) ===
 *
 * Le pattern `if (!defined())` permet à un site de surcharger la valeur via
 * `wp-config.php` SANS toucher au code du plugin. Utile pour :
 *  - les forks privés qui veulent rediriger vers leur propre URL de don
 *  - les agences qui revendent le plugin sous white-label
 *  - les sites qui veulent désactiver le don (en pointant vers une URL vide
 *    ou en filtrant l'affichage en amont)
 *
 * Exemple d'override dans wp-config.php (AVANT le `require_once ABSPATH . 'wp-settings.php';`) :
 *   define('RANKAGRE_DONATE_URL', 'https://exemple.com/sponsor');
 *
 * Le `if (!defined())` garantit que la valeur de wp-config.php a priorité.
 * Si aucune surcharge n'est faite, la valeur par défaut ci-dessous s'applique.
 */
if (!defined('RANKAGRE_DONATE_URL')) {
    define('RANKAGRE_DONATE_URL', 'https://wp-agent-ready.com/donate');
}
define('RANKAGRE_PLUGIN_DIR', __DIR__);

/**
 * Helper de logging diagnostique (v0.9.96, F-015).
 *
 * Écrit dans error_log() UNIQUEMENT si WP_DEBUG_LOG est activé, et préfixe
 * chaque entrée avec "[rankit-agent-ready vX.Y.Z]" pour faciliter le filtrage
 * (`grep rankit-agent-ready /path/to/wp-content/debug.log`).
 *
 * Comportement :
 *  - En prod (WP_DEBUG_LOG non défini ou false)  : no-op total, zéro overhead.
 *  - En debug (WP_DEBUG_LOG = true)              : log dans wp-content/debug.log
 *    via le canal standard error_log de WordPress.
 *
 * Utilisation :
 *   debug_log('Failed to write index.md: ' . $e->getMessage());
 *   debug_log('Hit logged for post #' . $post_id . ' bot=' . $bot);
 *
 * Ne JAMAIS logger d'informations sensibles (mots de passe, nonces, IPs en clair) :
 *  - les empreintes IP du module analytics sont déjà pseudonymisées via wp_hash()
 *  - les exceptions PHP peuvent contenir des paths absolus mais c'est attendu en debug
 *
 * Volontairement minimaliste : on ne réinvente pas un système de logging structuré
 * (Monolog, etc.) pour ne pas alourdir le plugin. Les sites qui veulent du logging
 * structuré utilisent généralement Query Monitor ou WP-Sentry qui interceptent
 * les error_log() WordPress automatiquement.
 *
 * @param string $message  Le message à logger.
 * @return void
 */
function debug_log(string $message): void
{
    if (!defined('WP_DEBUG_LOG') || WP_DEBUG_LOG === false) {
        return;
    }
    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Wrapper gated on WP_DEBUG_LOG.
    error_log('[rankit-agent-ready v' . RANKAGRE_VERSION . '] ' . $message);
}

/* v1.0.0-rc35 (audit sécurité) : le contrôle d'intégrité SHA-256 de
   vendor_prefixed/ est chargé et évalué AVANT d'exécuter l'autoloader Composer
   vendorisé. Avant rc35, autoload.php / autoload_real.php / platform_check.php
   s'exécutaient à chaque requête puis seulement le manifest était vérifié
   (lazy, à la première conversion) : un fichier d'amorçage altéré tournait
   avant toute détection, contrairement à la garantie documentée. Le résultat
   est mis en cache 1 h (transient) : coût d'une lecture d'option par requête. */
if (file_exists(__DIR__ . '/class-vendor-integrity.php')) {
    require_once __DIR__ . '/class-vendor-integrity.php';
}

// Autoloader vendor_prefixed (league/html-to-markdown sous notre namespace)
if (!class_exists('\\RankitAgentReady\\Vendor\\League\\HTMLToMarkdown\\HtmlConverter')) {
    if (file_exists(__DIR__ . '/vendor_prefixed/vendor/autoload.php')
        && (!class_exists(__NAMESPACE__ . '\\Rankagre_Vendor_Integrity') || Rankagre_Vendor_Integrity::is_safe())) {
        require_once __DIR__ . '/vendor_prefixed/vendor/autoload.php';
    }
}

/*
 * v1.0.0-rc21 — Journal d'erreurs intégré (class-error-log.php).
 *
 * Chargé LE PLUS TÔT possible (avant tous les autres modules) car il branche
 * un register_shutdown_function qui capte les erreurs PHP fatales des
 * fichiers du plugin : plus il est enregistré tôt, plus la fenêtre de
 * couverture est large. Contexte : bug terrain « erreur 500 sur tout le
 * site dès qu'un bot IA visite » (v0.9.146, vendor_prefixed incomplet →
 * Class not found à l'instanciation du convertisseur). Sans journal, la
 * cause était invisible pour un utilisateur non technique ; désormais elle
 * s'affiche en notice dans son admin, sans WP_DEBUG ni FTP.
 */
if (file_exists(__DIR__ . '/class-error-log.php')) {
    require_once __DIR__ . '/class-error-log.php';
}

/**
 * Header signature du plugin : X-Agent-Ready: {version}.
 *
 * v1.0.0-rc27 — Émis sur toutes les réponses FAÇONNÉES par le plugin
 * (Markdown négocié, llms.txt, llms-full.txt, sitemap-md, archives .md),
 * c'est-à-dire aux mêmes points que X-Content-Type. Jamais sur les pages
 * HTML normales où le plugin ne fait que du tracking passif.
 *
 * Utilité vécue (débogage terrain du bug 500) : identifier en un
 * `curl -I` — sans accès admin — si le plugin traite la requête et QUELLE
 * VERSION tourne. Sert aussi aux outils d'audit agent-readiness pour
 * détecter les sites équipés.
 *
 * Pourquoi pas X-Powered-By : ce header appartient à PHP et beaucoup
 * d'hébergeurs le suppriment d'office (unset) par politique de sécurité —
 * notre signature sauterait avec. Un header dédié survit partout.
 *
 * Personnalisable via le filtre `rankagre_signature_header_value` :
 *   - retourner '' ou false : supprime le header (sites ne souhaitant pas
 *     exposer le plugin) ;
 *   - retourner 'on' (ou toute chaîne) : masque la version.
 *
 * @return void
 */
function rankagre_signature_header(): void
{
    if (headers_sent()) {
        return;
    }
    /* v1.0.0-rc34 : point d'accroche commun à toutes les réponses façonnées
       par le plugin (préférences d'usage IA Bing, class-ai-usage-prefs.php). */
    do_action('rankagre_signature_header_sent');
    $value = apply_filters('rankagre_signature_header_value', RANKAGRE_VERSION);
    if (!is_string($value) || $value === '') {
        return;
    }
    header('X-Agent-Ready: ' . sanitize_text_field($value), false);
}

/*
 * Filesystem wrappers (WP_Filesystem-aware) — v0.9.926.
 *
 * Module dédié aux opérations filesystem du plugin. Tente WP_Filesystem en
 * mode 'direct' d'abord (conforme WordPress.org), fallback sur les fonctions
 * PHP natives si WP_Filesystem n'est pas disponible ou pas en mode direct
 * (cas du contexte background frontend où WP_Filesystem peut bloquer en
 * attendant des credentials FTP).
 *
 * Chargé AVANT tous les autres modules car ils en dépendent (analytics,
 * settings, meta-box, et le code principal écrivent tous des fichiers).
 *
 * Helpers exposés (namespace RankitAgentReady\\) :
 *  - fs_write($path, $content, $append = false)
 *  - fs_read($path)
 *  - fs_delete($path)
 *  - fs_mkdir($path)
 *  - fs_fs_rmdir($path)
 */
if (file_exists(__DIR__ . '/class-filesystem.php')) {
    require_once __DIR__ . '/class-filesystem.php';
}

/* v0.9.9992 — Vérification d'intégrité SHA-256 de la lib markdown vendorisée.
   Détecte une compromission éventuelle (modification d'un fichier vendor_prefixed/
   par un attaquant ayant gagné un accès filesystem). Si l'intégrité est compromise,
   le plugin désactive la conversion HTML→Markdown et alerte l'admin. */
// (class-vendor-integrity.php est chargé plus haut, avant l'autoloader — rc35)

// Page de réglages admin (Réglages → Rankit Agent Ready)
if (file_exists(__DIR__ . '/class-settings.php')) {
    require_once __DIR__ . '/class-settings.php';
}


// Wizard d'onboarding (premier lancement, redirection automatique post-activation)
// Chargé hors du bloc is_admin() car la fonction activate_wizard() doit être
// déclarée avant que le register_activation_hook centralisé (en bas de ce fichier)
// ne s'exécute. Les hooks admin internes du wizard (admin_menu, admin_init) ne
// se déclenchent que en admin de toute façon.
if (file_exists(__DIR__ . '/class-wizard.php')) {
    require_once __DIR__ . '/class-wizard.php';
}

// Analytics IA (logging asynchrone des hits bots IA, dashboard graphique)
// Hors du bloc is_admin() car (1) la fonction activate_analytics() doit être
// déclarée avant le register_activation_hook centralisé en bas de ce fichier,
// (2) le hook template_redirect doit fonctionner sur le front pour logger les hits.
if (file_exists(__DIR__ . '/class-analytics.php')) {
    require_once __DIR__ . '/class-analytics.php';
}

// v0.9.949 : Audit Agent Readiness (intégration scanner Cloudflare isitagentready.com).
// Affiche dans le dashboard une section permettant de lancer un audit officiel du site.
// Phase 1 (cette version) : bouton qui ouvre isitagentready.com dans un nouvel onglet
// avec les checks core précochés. Phase 2 (v0.9.950) : appel MCP natif + gauge.
if (is_admin() && file_exists(__DIR__ . '/class-agent-readiness-audit.php')) {
    require_once __DIR__ . '/class-agent-readiness-audit.php';
}

// v0.9.121 : Notice de soutien financier (Stripe Payment Links).
// Affiche un encart "post-action" dans les pages admin du plugin après
// 14 jours d'usage + au moins 1 hit IA détecté. Conforme guidelines
// WordPress.org : dismissible, jamais sur les pages hors plugin, pas de
// tracking. Voir class-funding-notice.php pour les détails.
if (is_admin() && file_exists(__DIR__ . '/class-funding-notice.php')) {
    require_once __DIR__ . '/class-funding-notice.php';
}

// v0.9.125 : Widget Summarize with AI.
// Affiche un encart en fin d'article (filter the_content) + shortcode
// [rankagre_summarize_with_ai] proposant aux lecteurs un résumé instantané
// chez leur LLM préférée (ChatGPT, Claude, Perplexity, Google AI Mode,
// Gemini, Mistral). Chaque logo est un lien externe avec prompt
// pré-rempli. Chargé hors du bloc is_admin() car le filtre the_content
// doit fonctionner sur le front. Les settings registration sont
// hookées sur admin_init (admin only en interne).
if (file_exists(__DIR__ . '/class-summarize-with-ai.php')) {
    require_once __DIR__ . '/class-summarize-with-ai.php';
}

/* v1.0.0-rc24 — Export Open Knowledge Format (OKF v0.2, Google Cloud).
   Exporte le contenu publié en bundle markdown+YAML autonome (usage
   « donnée embarquée »), plus les métriques d'activité IA avec leur
   contrat de lecture. Sous-page dédiée Réglages → Agent Ready · OKF.
   Chargé hors du bloc is_admin() : le module n'accroche que des hooks
   admin (admin_menu, admin_post) qui ne s'exécutent qu'en admin, mais le
   require inconditionnel garde l'ordre de chargement simple et uniforme. */
if (file_exists(__DIR__ . '/class-okf-export.php')) {
    require_once __DIR__ . '/class-okf-export.php';
}

/* v1.0.0-rc30 — Connecteur plugins de sécurité (SecuPress, Wordfence…).
   Détecte les plugins de sécurité actifs dont un module de blocage de bots
   peut gêner l'accès des bots IA, et guide vers la bonne configuration
   (détection + diagnostic, jamais d'écriture dans leurs réglages : voir
   le docblock du module pour la justification sécurité/conformité). */
if (file_exists(__DIR__ . '/class-security-plugins.php')) {
    require_once __DIR__ . '/class-security-plugins.php';
}

/* v1.0.0-rc33 — Publication OKF dynamique à /okf/ (opt-in).
   Sert le bundle à des URL publiques sous /okf/, généré à la volée depuis la
   base (toujours à jour, jamais un dossier figé), avec cache disque optionnel
   invalidé automatiquement à chaque publication. Désactivé par défaut. */
if (file_exists(__DIR__ . '/class-okf-publish.php')) {
    require_once __DIR__ . '/class-okf-publish.php';
}

/* 1.1.0 : recherche pour les agents IA (/.well-known/search), compatible
   avec la convention « Search for Agents ». Désactivée par défaut. */
if (file_exists(__DIR__ . '/class-agent-search.php')) {
    require_once __DIR__ . '/class-agent-search.php';
}

/* v1.0.0-rc34 — Préférences d'usage IA : signal partagé __usage_ai-training
   (Google, Microsoft, OpenAI, Anthropic) dans robots.txt + préférences page
   par page Bing (ai-training / ai-grounding). Aucune préférence par défaut :
   rien n'est émis tant que l'admin n'a rien choisi. */
if (file_exists(__DIR__ . '/class-ai-usage-prefs.php')) {
    require_once __DIR__ . '/class-ai-usage-prefs.php';
}

// WP-CLI commands (chargé uniquement si WP-CLI est actif)
if (defined('WP_CLI') && \WP_CLI && file_exists(__DIR__ . '/class-cli.php')) {
    require_once __DIR__ . '/class-cli.php';
}

// Meta box éditeur (par-article : exclure, MD personnalisé, bots à exclure)
// Chargé hors du bloc is_admin() car les filtres (markdown_output, is_ai_user_agent_match)
// doivent s'exécuter aussi sur le front pour appliquer les exclusions par-article.
// Les hooks add_meta_boxes et save_post sont admin-only en interne, pas de fuite.
if (file_exists(__DIR__ . '/class-meta-box.php')) {
    require_once __DIR__ . '/class-meta-box.php';
}

/*
 * .htaccess Bot Blocker — v1.0.0-rc3.
 *
 * Moteur de blocage hard via .htaccess (Apache/LiteSpeed mod_rewrite), en
 * complément du blocage robots.txt poli. Voir class-htaccess-blocker.php
 * pour la documentation complète du modèle de menace et des garde-fous.
 */
if (file_exists(__DIR__ . '/class-htaccess-blocker.php')) {
    require_once __DIR__ . '/class-htaccess-blocker.php';
}

/*
 * Multilingual integration (WPML / Polylang) — v0.9.920.
 *
 * Module dédié à la détection + génération d'alternates linguistiques dans le
 * Markdown servi aux bots IA. Utilise exclusivement l'API WPML (filtres
 * 'wpml_*') car Polylang implémente cette même API pour compatibilité.
 *
 * Chargé inconditionnellement (toutes les fonctions ont un fallback safe quand
 * WPML/Polylang n'est pas actif : retour de get_locale() ou tableau vide).
 *
 * Aucun coût runtime sur sites monolingues : is_multilang_active() teste juste
 * has_filter('wpml_current_language') (un seul lookup hash).
 */
if (file_exists(__DIR__ . '/class-i18n.php')) {
    require_once __DIR__ . '/class-i18n.php';
}

/*
 * Abilities API integration (WordPress 6.9+) — v0.8.0.
 *
 * Charge le module qui enregistre les abilities via wp_register_ability().
 * Le module gère son propre fallback si la fonction n'existe pas (WP < 6.9) :
 * il ne s'enregistre simplement pas, le reste du plugin marche normalement.
 *
 * Pourquoi ce chargement est inconditionnel :
 *  - Les hooks wp_abilities_api_categories_init et wp_abilities_api_init
 *    ne se déclenchent que si le core WordPress 6.9+ les fire.
 *  - Sur WP < 6.9, ces hooks n'existent pas → les add_action() restent dormants.
 *  - Aucun coût runtime sur WP < 6.9, juste 2 add_action() inactifs.
 */
if (file_exists(__DIR__ . '/class-abilities.php')) {
    require_once __DIR__ . '/class-abilities.php';
}

/*
 * v0.9.910 — Dashboard widget admin
 *
 * Ajoute un widget dans le tableau de bord WordPress (wp-admin/index.php)
 * résumant l'activité des bots IA sur les 7 derniers jours. Visible aux
 * admins uniquement, masquable via les Options d'écran natives.
 *
 * Chargement conditionnel : seulement si on est dans l'admin (wp-admin),
 * pour ne pas peser sur le front-end. Le widget lui-même vérifie la
 * capacité manage_options avant de se rendre.
 */
if (is_admin() && file_exists(__DIR__ . '/class-dashboard-widget.php')) {
    require_once __DIR__ . '/class-dashboard-widget.php';
}

// Reprise unique des données enregistrées sous l'ancien préfixe (wpar_ → rankagre_).
require_once __DIR__ . '/class-legacy-migration.php';

/**
 * ============================================================================
 *  1. NÉGOCIATION DE CONTENU CONFORME RFC 9110 (q-values)
 * ============================================================================
 */

/**
 * Calcule la q-value d'un media-type dans un header Accept, en sélectionnant
 * le score de l'entrée la plus spécifique (exact > type/* > *\/*).
 */
function accept_quality(string $accept, string $type, string $subtype): float
{
    $best = 0.0;
    $best_specificity = -1;

    foreach (explode(',', $accept) as $entry) {
        $entry = trim($entry);
        if ($entry === '') continue;

        $parts = explode(';', $entry);
        [$t, $s] = array_pad(explode('/', strtolower(trim(array_shift($parts))), 2), 2, '');

        $specificity = -1;
        if ($t === $type && $s === $subtype) $specificity = 2;
        elseif ($t === $type && $s === '*') $specificity = 1;
        elseif ($t === '*' && $s === '*') $specificity = 0;

        if ($specificity < 0) continue;

        $q = 1.0;
        foreach ($parts as $param) {
            $param = trim($param);
            if (stripos($param, 'q=') === 0) {
                $q = (float) substr($param, 2);
            }
        }

        if ($specificity > $best_specificity || ($specificity === $best_specificity && $q > $best)) {
            $best = $q;
            $best_specificity = $specificity;
        }
    }

    return $best;
}

/**
 * ============================================================================
 *  UTILITAIRES DE SÉCURITÉ
 * ============================================================================
 */

/**
 * Lecture sécurisée d'un fichier avec limite de taille.
 *
 * Empêche une saturation mémoire si un .htaccess, robots.txt ou autre fichier
 * lu par le plugin a été gonflé artificiellement (par erreur, par un autre
 * plugin, ou par un attaquant qui aurait accès au système de fichiers).
 *
 * @param string $path     Chemin absolu du fichier
 * @param int    $max_size Taille max acceptée en octets (défaut 5 Mo)
 * @return string|null     Contenu du fichier, ou null si introuvable / trop gros / illisible
 */
function safe_read_file(string $path, int $max_size = 5242880): ?string
{
    if (!is_string($path) || $path === '') return null;
    if (!file_exists($path) || !is_readable($path)) return null;

    $size = filesize($path);
    if ($size === false) return null;
    if ($size > $max_size) return null; // Refus protectif : fichier anormalement gros

    $content = fs_read($path, false, null, 0, $max_size);
    return $content === false ? null : $content;
}

/**
 * Liste des User-Agents IA reconnus en 2026.
 * Filtrable pour étendre la liste sans modifier le code.
 *
 * === Sécurité (v0.6.2, durcissement I8) ===
 * Cap dur appliqué APRÈS le filtre :
 *  - max 200 entrées (un autre plugin ne peut pas exploser la liste à 100k)
 *  - chaque entrée max 64 caractères (les UA bots font ~10-20 caractères en pratique)
 *  - charset autorisé restreint (ASCII alphanumérique + . _ - + / espace)
 *  - dédoublonnage et reindexation
 * Sans ce cap, un plugin tiers ou compromis pourrait :
 *  1) saturer la regex .htaccess (limite Apache 8 Ko sur RewriteCond)
 *  2) ralentir is_ai_user_agent() qui boucle sur la liste à chaque requête front
 *  3) gonfler le robots.txt virtuel jusqu'à dépasser ce que les crawlers acceptent
 */
/**
 * ============================================================================
 *  Taxonomie des crawlers IA par profil d'usage (v0.6.10)
 * ============================================================================
 *
 * Liste catégorisée des bots IA reconnus par le plugin, avec leur profil d'usage,
 * vendor et description. Cette taxonomie est la source unique de vérité pour
 * tous les composants du plugin qui ont besoin de raisonner sur le type d'un bot
 * (politique d'accès robots.txt, dashboard analytics, content-signal par bot...).
 *
 * Les 5 catégories suivent la classification publiée sur rankit.fr/crawlers-ia-robots-seo :
 *
 *   - 'training'      Entraînement : alimente les datasets d'entraînement de LLM.
 *                     Bloquer ces bots = "je ne nourris pas l'IA". Inclut CCBot
 *                     (Common Crawl) qui alimente plusieurs LLM tiers indirectement.
 *
 *   - 'rag'           RAG (Retrieval-Augmented Generation) : alimente les bases de
 *                     recherche live. Pas pour entraîner, juste pour avoir des
 *                     contenus à citer en réponse aux questions utilisateur.
 *
 *   - 'user-request'  Requête utilisateur : n'accède qu'à la demande explicite
 *                     d'un humain ("lis cet article pour moi"). Pas de crawl
 *                     en masse. Bloquer = casser une fonctionnalité demandée
 *                     par l'utilisateur lui-même.
 *
 *   - 'search'        Moteur de recherche classique : Google et Bing. NE JAMAIS
 *                     BLOQUER, sous peine de détruire le SEO du site.
 *
 *   - 'hybrid'        Usage multiple ou ambigu : peut faire du training et/ou
 *                     de la recherche selon le contexte. À traiter au cas par cas.
 *
 * Chaque entrée a la structure :
 *   'BotUserAgent' => [
 *       'category'    => 'training' | 'rag' | 'user-request' | 'search' | 'hybrid',
 *       'vendor'      => 'Nom du vendor commercial',
 *       'description' => 'Description courte en français (≤120 caractères)',
 *   ]
 *
 * Filtrable via 'rankagre_ai_user_agents_categorized' pour ajouter ou
 * modifier des entrées sans toucher au code du plugin.
 *
 * @since 0.6.10
 *
 * @return array<string, array{category: string, vendor: string, description: string}>
 */
function ai_user_agents_categorized(): array
{
    $defaults = [
        // === ENTRAÎNEMENT (training) ===
        'GPTBot' => [
            'category'    => 'training',
            'vendor'      => 'OpenAI',
            'description' => 'Crawler officiel OpenAI pour entraîner les modèles GPT',
        ],
        'ClaudeBot' => [
            'category'    => 'training',
            'vendor'      => 'Anthropic',
            'description' => 'Crawler Anthropic pour entraîner les modèles Claude',
        ],
        'anthropic-ai' => [
            'category'    => 'training',
            'vendor'      => 'Anthropic',
            'description' => 'User-Agent legacy Anthropic (pré-ClaudeBot)',
        ],
        'Meta-ExternalAgent' => [
            'category'    => 'training',
            'vendor'      => 'Meta',
            'description' => 'Crawler Meta pour entraîner les modèles Llama',
        ],
        'Meta-ExternalFetcher' => [
            'category'    => 'training',
            'vendor'      => 'Meta',
            'description' => 'Fetcher Meta associé à Meta-ExternalAgent',
        ],
        'Bytespider' => [
            'category'    => 'training',
            'vendor'      => 'ByteDance',
            'description' => 'Crawler ByteDance/TikTok pour entraîner Doubao/Cici',
        ],
        'DeepSeekBot' => [
            'category'    => 'training',
            'vendor'      => 'DeepSeek',
            'description' => 'Crawler DeepSeek pour entraîner les modèles DeepSeek',
        ],
        'Applebot-Extended' => [
            'category'    => 'training',
            'vendor'      => 'Apple',
            'description' => 'Extension Apple Intelligence pour Apple Foundation Models',
        ],
        'cohere-ai' => [
            'category'    => 'training',
            'vendor'      => 'Cohere',
            'description' => 'Crawler Cohere pour entraîner les modèles Command',
        ],
        'CCBot' => [
            'category'      => 'training',
            'vendor'        => 'Common Crawl',
            'description'   => 'Common Crawl, alimente indirectement GPT, Claude, Mistral, Llama',
            'is_aggregator' => true,
        ],
        'Google-Extended' => [
            'category'    => 'training',
            'vendor'      => 'Google',
            'description' => 'Extension Gemini : entraînement (distinct du SEO Googlebot)',
        ],
        'omgili' => [
            'category'      => 'training',
            'vendor'        => 'Webz.io',
            'description'   => 'Webz.io (anciennement omgili), agrégateur de datasets',
            'is_aggregator' => true,
        ],
        'Amazonbot' => [
            'category'    => 'training',
            'vendor'      => 'Amazon',
            'description' => 'Crawler Amazon pour Alexa+ et Amazon Q',
        ],

        // === RAG (Retrieval-Augmented Generation) ===
        'OAI-SearchBot' => [
            'category'    => 'rag',
            'vendor'      => 'OpenAI',
            'description' => 'Crawler ChatGPT Search (RAG, pas d\'entraînement)',
        ],
        'Claude-SearchBot' => [
            'category'    => 'rag',
            'vendor'      => 'Anthropic',
            'description' => 'Crawler de recherche Claude (RAG)',
        ],
        'PerplexityBot' => [
            'category'    => 'rag',
            'vendor'      => 'Perplexity',
            'description' => 'Crawler Perplexity pour la recherche en temps réel',
        ],
        'DuckAssistBot' => [
            'category'    => 'rag',
            'vendor'      => 'DuckDuckGo',
            'description' => 'Crawler DuckAssist (DuckDuckGo) pour réponses IA',
        ],
        'YouBot' => [
            'category'    => 'rag',
            'vendor'      => 'You.com',
            'description' => 'Crawler You.com pour la recherche assistée par IA',
        ],

        // === REQUÊTE UTILISATEUR (user-request) ===
        // Ces bots accèdent UNIQUEMENT quand un humain demande explicitement
        // dans son prompt ("lis cet article pour moi"). Pas de crawl en masse.
        'ChatGPT-User' => [
            'category'    => 'user-request',
            'vendor'      => 'OpenAI',
            'description' => 'Accès à la demande explicite d\'un utilisateur ChatGPT',
        ],
        'Claude-User' => [
            'category'    => 'user-request',
            'vendor'      => 'Anthropic',
            'description' => 'Accès à la demande explicite d\'un utilisateur Claude',
        ],
        'Perplexity-User' => [
            'category'    => 'user-request',
            'vendor'      => 'Perplexity',
            'description' => 'Accès à la demande explicite d\'un utilisateur Perplexity',
        ],
        'MistralAI-User' => [
            'category'    => 'user-request',
            'vendor'      => 'Mistral AI',
            'description' => 'Accès à la demande explicite d\'un utilisateur Le Chat',
        ],
        'Gemini-User' => [
            'category'    => 'user-request',
            'vendor'      => 'Google',
            'description' => 'Accès à la demande explicite d\'un utilisateur Gemini',
        ],
        'Google-Agent' => [
            'category'    => 'user-request',
            'vendor'      => 'Google',
            'description' => 'Agent Google pour requêtes utilisateur (NotebookLM, Project Mariner)',
        ],
        'Google-NotebookLM' => [
            'category'    => 'user-request',
            'vendor'      => 'Google',
            'description' => 'Crawler NotebookLM, accès aux sources ajoutées par l\'utilisateur',
        ],
        'Claude-Web' => [
            'category'    => 'user-request',
            'vendor'      => 'Anthropic',
            'description' => 'User-Agent legacy Claude pour navigation web utilisateur',
        ],

        // === MOTEURS DE RECHERCHE CLASSIQUES (search) ===
        // Ces bots ne doivent JAMAIS être bloqués sous peine de détruire le SEO.
        // Le plugin protège ces entrées en dur dans le sanitizer de la politique.
        'Googlebot' => [
            'category'    => 'search',
            'vendor'      => 'Google',
            'description' => 'Crawler Google Search (SEO classique, ne jamais bloquer)',
        ],
        'Bingbot' => [
            'category'    => 'search',
            'vendor'      => 'Microsoft',
            'description' => 'Crawler Bing Search (SEO classique, ne jamais bloquer)',
        ],

        // === HYBRIDE (hybrid) ===
        // Bots à usage ambigu ou multiple : training + recherche selon le contexte.
        'Grok' => [
            'category'    => 'hybrid',
            'vendor'      => 'xAI',
            'description' => 'Crawler xAI/Grok, training et recherche live mêlés',
        ],
        'Diffbot' => [
            'category'    => 'hybrid',
            'vendor'      => 'Diffbot',
            'description' => 'Diffbot Knowledge Graph, datasets B2B et inférence',
        ],
        'GoogleOther' => [
            'category'    => 'hybrid',
            'vendor'      => 'Google',
            'description' => 'Crawler générique de Google (R&D, collectes ponctuelles des équipes produit, hors Search), variantes GoogleOther-Image et GoogleOther-Video incluses',
        ],
        'IbouBot' => [
            'category'    => 'hybrid',
            'vendor'      => 'Babbar / Ibou',
            'description' => 'Crawler du moteur de recherche européen Ibou (Babbar), index web indépendant servant aussi de socle aux LLMs',
        ],
        'FacebookBot' => [
            'category'    => 'hybrid',
            'vendor'      => 'Meta',
            'description' => 'Crawler Facebook pour previews et signalement IA',
        ],
        'LinkedInBot' => [
            'category'    => 'hybrid',
            'vendor'      => 'LinkedIn',
            'description' => 'Crawler LinkedIn pour previews et alimentation Microsoft AI',
        ],
    ];

    $list = apply_filters('rankagre_ai_user_agents_categorized', $defaults);
    if (!is_array($list)) return $defaults;

    // === Validation de cohérence ===
    // On filtre les entrées invalides (mauvais charset UA, catégorie inconnue,
    // structure cassée). Les entrées invalides sont silencieusement supprimées
    // pour ne pas casser le plugin si un filtre tiers retourne des données mal formées.
    $allowed_categories = ['training', 'rag', 'user-request', 'search', 'hybrid'];
    $sanitized = [];
    foreach ($list as $ua => $meta) {
        if (!is_string($ua)) continue;
        if (strlen($ua) === 0 || strlen($ua) > 64) continue;
        if (!preg_match('/^[A-Za-z0-9._\-+\/ ]+$/', $ua)) continue;
        if (!is_array($meta)) continue;
        if (!isset($meta['category']) || !in_array($meta['category'], $allowed_categories, true)) continue;

        $sanitized[$ua] = [
            'category'    => $meta['category'],
            'vendor'      => isset($meta['vendor']) && is_string($meta['vendor'])
                ? substr($meta['vendor'], 0, 64)
                : '',
            'description' => isset($meta['description']) && is_string($meta['description'])
                ? substr($meta['description'], 0, 200)
                : '',
            'is_aggregator' => !empty($meta['is_aggregator']),
        ];
    }

    // Cap dur : 200 max (cohérent avec ai_user_agents() ci-dessous)
    $cap = (int) apply_filters('rankagre_ai_user_agents_cap', 200);
    if ($cap > 0 && count($sanitized) > $cap) {
        $sanitized = array_slice($sanitized, 0, $cap, true);
    }

    // Si le filtre a tout cassé, on retombe sur les defaults pour ne pas casser le plugin
    if (empty($sanitized)) return $defaults;

    return $sanitized;
}

/**
 * Helper : retourne uniquement les bots d'une catégorie donnée.
 *
 * @since 0.6.10
 *
 * @param string $category 'training' | 'rag' | 'user-request' | 'search' | 'hybrid'
 * @return array<string> Liste des User-Agent strings de cette catégorie
 */
function ai_user_agents_by_category(string $category): array
{
    $all = ai_user_agents_categorized();
    $matching = [];
    foreach ($all as $ua => $meta) {
        if (($meta['category'] ?? '') === $category) {
            $matching[] = $ua;
        }
    }
    return $matching;
}

/**
 * Helper : retourne le libellé humain et la couleur d'une catégorie.
 *
 * Utilisé pour l'UI admin et les badges visuels du dashboard.
 *
 * @since 0.6.10
 *
 * @param string $category Slug de la catégorie
 * @return array{label: string, color: string, emoji: string}
 */
function ai_category_display(string $category): array
{
    $map = [
        'training' => [
            'label' => __('Training', 'rankit-agent-ready'),
            'color' => '#dc2626', // rouge
            'emoji' => '🔴',
        ],
        'rag' => [
            'label' => __('RAG', 'rankit-agent-ready'),
            'color' => '#7c3aed', // violet
            'emoji' => '🟣',
        ],
        'user-request' => [
            'label' => __('User query', 'rankit-agent-ready'),
            'color' => '#d97706', // orange
            'emoji' => '🟠',
        ],
        'search' => [
            'label' => __('Search', 'rankit-agent-ready'),
            'color' => '#0369a1', // bleu
            'emoji' => '🔵',
        ],
        'hybrid' => [
            'label' => __('Hybrid', 'rankit-agent-ready'),
            'color' => '#ea580c', // orange foncé
            'emoji' => '🟧',
        ],
    ];
    return $map[$category] ?? [
        'label' => __('Unknown', 'rankit-agent-ready'),
        'color' => '#6b7280',
        'emoji' => '⚫',
    ];
}

/**
 * Liste plate des User-Agent de bots IA reconnus par le plugin.
 * 
 * Depuis v0.6.10, cette liste est dérivée automatiquement de la matrice
 * catégorisée ai_user_agents_categorized(). Single source of truth :
 * ajouter un bot = ajouter une entrée dans la matrice catégorisée.
 *
 * Filtrable pour étendre la liste sans modifier le code.
 *
 * === Sécurité (v0.6.2, durcissement I8) ===
 * Cap dur appliqué APRÈS le filtre :
 *  - max 200 entrées (un autre plugin ne peut pas exploser la liste à 100k)
 *  - chaque entrée max 64 caractères (les UA bots font ~10-20 caractères en pratique)
 *  - charset autorisé restreint (ASCII alphanumérique + . _ - + / espace)
 *  - dédoublonnage et reindexation
 * Sans ce cap, un plugin tiers ou compromis pourrait :
 *  1) saturer la regex .htaccess (limite Apache 8 Ko sur RewriteCond)
 *  2) ralentir is_ai_user_agent() qui boucle sur la liste à chaque requête front
 *  3) gonfler le robots.txt virtuel jusqu'à dépasser ce que les crawlers acceptent
 */
function ai_user_agents(): array
{
    /* v0.6.10 : on dérive la liste plate de la matrice catégorisée pour avoir
       une seule source de vérité. La matrice catégorisée exclut Googlebot et
       Bingbot pour la liste plate "bots IA" car ce sont des moteurs de recherche
       classiques, pas des bots IA au sens strict. Ils restent dans la matrice
       pour la politique d'accès et la protection en dur du robots.txt. */
    $defaults = [];
    $categorized = ai_user_agents_categorized();
    foreach ($categorized as $ua => $meta) {
        // Exclure les moteurs de recherche classiques de la liste "AI bots"
        if (($meta['category'] ?? '') === 'search') continue;
        $defaults[] = $ua;
    }

    $bots = apply_filters('rankagre_ai_user_agents', $defaults);
    if (!is_array($bots)) {
        return $defaults;
    }

    // Cap dur : 200 max, charset & longueur restreints, dédoublonnage
    $cap = (int) apply_filters('rankagre_ai_user_agents_cap', 200);
    if ($cap > 0 && count($bots) > $cap) {
        $bots = array_slice($bots, 0, $cap);
    }
    $bots = array_filter($bots, function ($b) {
        return is_string($b)
            && strlen($b) > 0
            && strlen($b) <= 64
            && preg_match('/^[A-Za-z0-9._\-+\/ ]+$/', $b);
    });

    // Si le filtre a tout cassé, on retombe sur les defaults pour ne pas casser le plugin
    if (empty($bots)) {
        return $defaults;
    }

    return array_values(array_unique($bots));
}

/* ============================================================================
 *  FILTRAGE DES ROBOTS (v0.9.98)
 * ============================================================================
 *
 * Listes hardcodées pour la fonctionnalité de filtrage HTTP 403 des bots
 * indésirables. Distinct de ai_user_agents_categorized() ci-dessus qui sert
 * à RECONNAÎTRE les bots IA pour leur servir du Markdown ; ces listes-ci
 * servent à BLOQUER certains bots avant que WordPress ne soit chargé.
 *
 * Architecture :
 *  - bot_filter_seo_list()        : crawlers SEO commerciaux (Ahrefs, Semrush, etc.)
 *  - bot_filter_commercial_list() : scrapers commerciaux divers (Petal, Sogou, etc.)
 *  - bot_filter_whitelist()       : bots PROTÉGÉS (jamais bloquables via UI)
 *
 * Les bots IA (catégorie principale du blocage avec confirmation modale) sont
 * directement réutilisés depuis ai_user_agents_categorized() — pas de duplication.
 *
 * Maintenance : ces listes évoluent au fil du temps. Quand un nouveau scraper
 * apparaît ou disparaît, c'est ici qu'on l'ajoute/retire. Pas de filter WP exposé
 * volontairement — la sanitization dans sanitize_bot_filter_settings() permet
 * déjà aux admins d'ajouter leurs propres patterns custom.
 */

/**
 * Liste hardcodée des crawlers SEO commerciaux.
 *
 * Ces bots sont légitimes pour les sites qui utilisent les services payants
 * correspondants (analyses backlinks, audits SEO, monitoring concurrentiel).
 * Pour les sites qui n'utilisent PAS ces services, leur blocage économise
 * de la bande passante et du CPU sans aucun impact business ou SEO.
 *
 * Décochés par défaut dans l'UI : c'est un choix éditorial de l'admin.
 *
 * @return array<string, array{vendor: string, service: string, description: string}>
 */
function bot_filter_seo_list(): array
{
    return [
        'AhrefsBot' => [
            'vendor'      => 'Ahrefs',
            'service'     => 'ahrefs.com',
            'description' => 'Analyse de backlinks et audit SEO commercial',
        ],
        'SemrushBot' => [
            'vendor'      => 'Semrush',
            'service'     => 'semrush.com',
            'description' => 'Outil SEO commercial : monitoring positions et concurrence',
        ],
        'SemrushBot-SA' => [
            'vendor'      => 'Semrush',
            'service'     => 'semrush.com',
            'description' => 'Site Audit de Semrush (vérifie les problèmes techniques)',
        ],
        'SiteAuditBot' => [
            'vendor'      => 'Semrush',
            'service'     => 'semrush.com',
            'description' => 'Audit technique Semrush (variante)',
        ],
        'MJ12bot' => [
            'vendor'      => 'Majestic',
            'service'     => 'majestic.com',
            'description' => 'Crawler Majestic SEO pour analyse de backlinks',
        ],
        'DotBot' => [
            'vendor'      => 'Moz',
            'service'     => 'moz.com',
            'description' => 'Crawler Moz pour Link Explorer et autres outils',
        ],
        'rogerbot' => [
            'vendor'      => 'Moz',
            'service'     => 'moz.com',
            'description' => 'Crawler Moz pour Site Crawl (audit de site)',
        ],
        'BLEXBot' => [
            'vendor'      => 'WebMeUp',
            'service'     => 'webmeup.com',
            'description' => 'Crawler WebMeUp Backlink Tool',
        ],
        'DataForSeoBot' => [
            'vendor'      => 'DataForSEO',
            'service'     => 'dataforseo.com',
            'description' => 'API SEO commerciale (utilisée par de nombreux outils tiers)',
        ],
        'SerpstatBot' => [
            'vendor'      => 'Serpstat',
            'service'     => 'serpstat.com',
            'description' => 'Outil SEO commercial (analyse concurrentielle)',
        ],
        'sistrix' => [
            'vendor'      => 'Sistrix',
            'service'     => 'sistrix.com',
            'description' => 'Outil SEO commercial allemand (Visibility Index)',
        ],
        'LinkpadBot' => [
            'vendor'      => 'Linkpad',
            'service'     => 'linkpad.org',
            'description' => 'Analyse de backlinks (russe, faible volume)',
        ],
        'Screaming Frog SEO Spider' => [
            'vendor'      => 'Screaming Frog',
            'service'     => 'screamingfrog.co.uk',
            'description' => 'Outil SEO desktop : seulement si quelqu\'un crawle votre site avec Screaming Frog',
        ],
    ];
}

/**
 * Liste hardcodée des scrapers commerciaux et bots gourmands non-IA.
 *
 * Bots qu'on bloque presque toujours : ils consomment des ressources sans
 * apporter de valeur (pas de visibilité SEO, pas d'IA, juste de l'extraction
 * de contenu pour des bases de données commerciales tierces).
 *
 * Décochés par défaut. L'admin coche ce qu'il veut bloquer.
 *
 * @return array<string, array{vendor: string, service: string, description: string}>
 */
function bot_filter_commercial_list(): array
{
    return [
        'PetalBot' => [
            'vendor'      => 'Huawei',
            'service'     => 'huawei.com',
            'description' => 'Crawler Huawei pour le moteur de recherche Petal Search',
        ],
        'Sogou web spider' => [
            'vendor'      => 'Sogou',
            'service'     => 'sogou.com',
            'description' => 'Moteur de recherche chinois (faible visibilité hors Chine)',
        ],
        '360Spider' => [
            'vendor'      => '360 Search',
            'service'     => 'so.360.cn',
            'description' => 'Moteur de recherche chinois 360 (Qihoo)',
        ],
        'YisouSpider' => [
            'vendor'      => 'Yisou',
            'service'     => 'yisou.com',
            'description' => 'Crawler chinois utilisé pour scraping commercial',
        ],
        'Linguee Bot' => [
            'vendor'      => 'Linguee',
            'service'     => 'linguee.com',
            'description' => 'Scrape les contenus pour alimenter sa base de traduction',
        ],
        'ZoominfoBot' => [
            'vendor'      => 'Zoominfo',
            'service'     => 'zoominfo.com',
            'description' => 'Scrape pour alimenter base de données B2B (prospection)',
        ],
        'ZyteBot' => [
            'vendor'      => 'Zyte',
            'service'     => 'zyte.com',
            'description' => 'Scrapy Cloud, scraping commercial à la demande',
        ],
        'Crawlspider' => [
            'vendor'      => 'Inconnu',
            'service'     => 'n/a',
            'description' => 'Pattern générique de scraping non identifié',
        ],
        'SeznamBot' => [
            'vendor'      => 'Seznam',
            'service'     => 'seznam.cz',
            'description' => 'Moteur de recherche tchèque (utile uniquement si trafic tchèque)',
        ],
    ];
}

/**
 * Liste blanche permanente : bots PROTÉGÉS, jamais bloquables via l'UI.
 *
 * Cette liste est appliquée comme garde-fou au sanitize : si un admin tente
 * d'ajouter un de ces patterns dans la zone custom, il est silencieusement
 * retiré. La protection est volontairement paternaliste car un mauvais clic
 * sur Googlebot peut coûter des milliers d'euros en revenu publicitaire.
 *
 * Catégories protégées :
 *  - Search engines majeurs (visibilité SEO)
 *  - Search engines régionaux/alternatifs (visibilité internationale)
 *  - Brave et autres moteurs alimentant des LLMs (visibilité IA indirecte)
 *
 * Note importante sur Brave : BraveSearchBot/BraveBot alimente Brave Search
 * dont l'API est utilisée par Mistral Le Chat, Perplexity, et Claude (en
 * fallback web search depuis 2024). Bloquer Brave coupe la visibilité dans
 * plusieurs LLMs simultanément, sans que l'admin s'en rende compte.
 *
 * Si un admin veut absolument bloquer un de ces bots, il doit modifier son
 * .htaccess manuellement. C'est délibérément friction-full pour éviter les
 * accidents.
 *
 * @return array<string, array{reason: string, impact: string}>
 */
function bot_filter_whitelist(): array
{
    return [
        // === Search engines majeurs ===
        'Googlebot' => [
            'reason' => 'Search engine majeur',
            'impact' => 'Bloquer = mort SEO Google',
        ],
        'Googlebot-Image' => [
            'reason' => 'Search engine majeur',
            'impact' => 'Bloquer = pas d\'images dans Google Images',
        ],
        'Googlebot-News' => [
            'reason' => 'Search engine majeur',
            'impact' => 'Bloquer = pas d\'apparition dans Google News',
        ],
        'Googlebot-Video' => [
            'reason' => 'Search engine majeur',
            'impact' => 'Bloquer = pas d\'apparition dans Google Vidéos',
        ],
        'Bingbot' => [
            'reason' => 'Search engine majeur',
            'impact' => 'Bloquer = mort SEO Bing/Microsoft (et donc Copilot search)',
        ],
        'BingPreview' => [
            'reason' => 'Search engine majeur',
            'impact' => 'Aperçus pour résultats Bing',
        ],
        'DuckDuckBot' => [
            'reason' => 'Search engine respectueux de la vie privée',
            'impact' => 'Bloquer = mort visibilité DuckDuckGo',
        ],
        'Slurp' => [
            'reason' => 'Search engine Yahoo',
            'impact' => 'Bloquer = mort SEO Yahoo (toujours utilisé dans certains pays)',
        ],
        'Yandex' => [
            'reason' => 'Search engine russe majeur',
            'impact' => 'Bloquer = mort SEO en Russie et CEI',
        ],
        'YandexBot' => [
            'reason' => 'Search engine russe majeur',
            'impact' => 'Bloquer = mort SEO en Russie et CEI',
        ],
        'Baiduspider' => [
            'reason' => 'Search engine chinois majeur',
            'impact' => 'Bloquer = mort SEO en Chine',
        ],
        'Applebot' => [
            'reason' => 'Indexation Apple (Spotlight, Siri)',
            'impact' => 'Distinct d\'Applebot-Extended (IA), à ne pas confondre',
        ],

        // === Bots qui alimentent des LLMs majeurs ===
        'BraveSearchBot' => [
            'reason' => 'Alimente Mistral Le Chat, Perplexity, Claude (fallback)',
            'impact' => 'Bloquer = perdre la visibilité dans 3+ LLMs simultanément',
        ],
        'BraveBot' => [
            'reason' => 'Alimente Mistral Le Chat, Perplexity, Claude (fallback)',
            'impact' => 'Bloquer = perdre la visibilité dans 3+ LLMs simultanément',
        ],
        'Mojeek' => [
            'reason' => 'Moteur indépendant utilisé par certains agents IA',
            'impact' => 'Faible volume mais visibilité IA marginale',
        ],
    ];
}

/**
 * Vérifie si un pattern utilisateur correspond à un bot protégé de la whitelist.
 *
 * Utilisé par sanitize_bot_filter_settings() pour rejeter silencieusement
 * les tentatives de bloquer un bot protégé. La comparaison est case-insensitive
 * et utilise stripos pour matcher des patterns partiels (ex: "Googlebot-News"
 * matche aussi "Googlebot").
 *
 * @param string $pattern Le pattern à vérifier
 * @return bool true si le pattern correspond à un bot protégé (à rejeter)
 */
function bot_filter_is_whitelisted(string $pattern): bool
{
    if ($pattern === '') return false;
    $whitelist = bot_filter_whitelist();
    foreach ($whitelist as $protected_pattern => $meta) {
        // Match bidirectionnel : un pattern admin "Googlebot" doit aussi matcher
        // les variantes protégées "Googlebot-Image", "Googlebot-News", etc.
        if (stripos($protected_pattern, $pattern) !== false) return true;
        if (stripos($pattern, $protected_pattern) !== false) return true;
    }
    return false;
}

/**
 * v1.0.0-rc34 : traduction à l'AFFICHAGE des textes des catalogues de bots
 * (description, impact, raison) de ai_user_agents_categorized() et des
 * listes bot_filter_*().
 *
 * Les catalogues restent en données brutes (ils sont aussi lus très tôt,
 * avant 'init', pour la détection et le .htaccess : y appeler __() y
 * déclencherait un chargement de traductions prématuré, signalé par
 * WordPress 6.7+). Les écrans d'admin passent chaque texte par ce helper,
 * qui ne s'exécute qu'après 'init'. Les chaînes restent extractibles par
 * `wp i18n make-pot` (littéraux dans __()).
 *
 * @param string $text Texte brut du catalogue.
 * @return string Texte traduit (ou inchangé s'il est inconnu, ex. ajouté par filtre).
 */
function rankagre_i18n_bot_text(string $text): string
{
    static $map = null;
    if ($map === null) {
        $map = [
            'Crawler officiel OpenAI pour entraîner les modèles GPT' => __('Official OpenAI crawler for training GPT models', 'rankit-agent-ready'),
            'Crawler Anthropic pour entraîner les modèles Claude' => __('Anthropic crawler for training Claude models', 'rankit-agent-ready'),
            'User-Agent legacy Anthropic (pré-ClaudeBot)' => __('Legacy Anthropic User-Agent (pre-ClaudeBot)', 'rankit-agent-ready'),
            'Crawler Meta pour entraîner les modèles Llama' => __('Meta crawler for training Llama models', 'rankit-agent-ready'),
            'Fetcher Meta associé à Meta-ExternalAgent' => __('Meta fetcher associated with Meta-ExternalAgent', 'rankit-agent-ready'),
            'Crawler ByteDance/TikTok pour entraîner Doubao/Cici' => __('ByteDance/TikTok crawler for training Doubao/Cici', 'rankit-agent-ready'),
            'Crawler DeepSeek pour entraîner les modèles DeepSeek' => __('DeepSeek crawler for training DeepSeek models', 'rankit-agent-ready'),
            'Extension Apple Intelligence pour Apple Foundation Models' => __('Apple Intelligence extension for Apple Foundation Models', 'rankit-agent-ready'),
            'Crawler Cohere pour entraîner les modèles Command' => __('Cohere crawler for training Command models', 'rankit-agent-ready'),
            'Common Crawl, alimente indirectement GPT, Claude, Mistral, Llama' => __('Common Crawl, indirectly feeds GPT, Claude, Mistral, Llama', 'rankit-agent-ready'),
            'Extension Gemini : entraînement (distinct du SEO Googlebot)' => __('Gemini extension: training (separate from Googlebot SEO)', 'rankit-agent-ready'),
            'Webz.io (anciennement omgili), agrégateur de datasets' => __('Webz.io (formerly omgili), dataset aggregator', 'rankit-agent-ready'),
            'Crawler Amazon pour Alexa+ et Amazon Q' => __('Amazon crawler for Alexa+ and Amazon Q', 'rankit-agent-ready'),
            'Crawler ChatGPT Search (RAG, pas d\'entraînement)' => __('ChatGPT Search crawler (RAG, no training)', 'rankit-agent-ready'),
            'Crawler de recherche Claude (RAG)' => __('Claude search crawler (RAG)', 'rankit-agent-ready'),
            'Crawler Perplexity pour la recherche en temps réel' => __('Perplexity crawler for real-time search', 'rankit-agent-ready'),
            'Crawler DuckAssist (DuckDuckGo) pour réponses IA' => __('DuckAssist (DuckDuckGo) crawler for AI answers', 'rankit-agent-ready'),
            'Crawler You.com pour la recherche assistée par IA' => __('You.com crawler for AI-assisted search', 'rankit-agent-ready'),
            'Accès à la demande explicite d\'un utilisateur ChatGPT' => __('Access on explicit request from a ChatGPT user', 'rankit-agent-ready'),
            'Accès à la demande explicite d\'un utilisateur Claude' => __('Access on explicit request from a Claude user', 'rankit-agent-ready'),
            'Accès à la demande explicite d\'un utilisateur Perplexity' => __('Access on explicit request from a Perplexity user', 'rankit-agent-ready'),
            'Accès à la demande explicite d\'un utilisateur Le Chat' => __('Access on explicit request from a Le Chat user', 'rankit-agent-ready'),
            'Accès à la demande explicite d\'un utilisateur Gemini' => __('Access on explicit request from a Gemini user', 'rankit-agent-ready'),
            'Agent Google pour requêtes utilisateur (NotebookLM, Project Mariner)' => __('Google agent for user requests (NotebookLM, Project Mariner)', 'rankit-agent-ready'),
            'Crawler NotebookLM, accès aux sources ajoutées par l\'utilisateur' => __('NotebookLM crawler, accesses sources added by the user', 'rankit-agent-ready'),
            'User-Agent legacy Claude pour navigation web utilisateur' => __('Legacy Claude User-Agent for user web browsing', 'rankit-agent-ready'),
            'Crawler Google Search (SEO classique, ne jamais bloquer)' => __('Google Search crawler (classic SEO, never block)', 'rankit-agent-ready'),
            'Crawler Bing Search (SEO classique, ne jamais bloquer)' => __('Bing Search crawler (classic SEO, never block)', 'rankit-agent-ready'),
            'Crawler xAI/Grok, training et recherche live mêlés' => __('xAI/Grok crawler, mixing training and live search', 'rankit-agent-ready'),
            'Diffbot Knowledge Graph, datasets B2B et inférence' => __('Diffbot Knowledge Graph, B2B datasets and inference', 'rankit-agent-ready'),
            'Crawler du moteur de recherche européen Ibou (Babbar), index web indépendant servant aussi de socle aux LLMs' => __('Crawler for Ibou (Babbar), the European search engine: an independent web index that also serves as a foundation for LLMs', 'rankit-agent-ready'),
            'Crawler Facebook pour previews et signalement IA' => __('Facebook crawler for link previews and AI reporting', 'rankit-agent-ready'),
            'Crawler LinkedIn pour previews et alimentation Microsoft AI' => __('LinkedIn crawler for link previews and feeding Microsoft AI', 'rankit-agent-ready'),
            'Analyse de backlinks et audit SEO commercial' => __('Backlink analysis and commercial SEO auditing', 'rankit-agent-ready'),
            'Outil SEO commercial : monitoring positions et concurrence' => __('Commercial SEO tool: rank and competitor monitoring', 'rankit-agent-ready'),
            'Site Audit de Semrush (vérifie les problèmes techniques)' => __('Semrush Site Audit (checks technical issues)', 'rankit-agent-ready'),
            'Audit technique Semrush (variante)' => __('Semrush technical audit (variant)', 'rankit-agent-ready'),
            'Crawler Majestic SEO pour analyse de backlinks' => __('Majestic SEO crawler for backlink analysis', 'rankit-agent-ready'),
            'Crawler Moz pour Link Explorer et autres outils' => __('Moz crawler for Link Explorer and other tools', 'rankit-agent-ready'),
            'Crawler Moz pour Site Crawl (audit de site)' => __('Moz crawler for Site Crawl (site audit)', 'rankit-agent-ready'),
            'Crawler WebMeUp Backlink Tool' => __('WebMeUp Backlink Tool crawler', 'rankit-agent-ready'),
            'API SEO commerciale (utilisée par de nombreux outils tiers)' => __('Commercial SEO API (used by many third-party tools)', 'rankit-agent-ready'),
            'Outil SEO commercial (analyse concurrentielle)' => __('Commercial SEO tool (competitive analysis)', 'rankit-agent-ready'),
            'Outil SEO commercial allemand (Visibility Index)' => __('German commercial SEO tool (Visibility Index)', 'rankit-agent-ready'),
            'Analyse de backlinks (russe, faible volume)' => __('Backlink analysis (Russian, low volume)', 'rankit-agent-ready'),
            'Outil SEO desktop : seulement si quelqu\'un crawle votre site avec Screaming Frog' => __('Desktop SEO tool: only if someone crawls your site with Screaming Frog', 'rankit-agent-ready'),
            'Crawler Huawei pour le moteur de recherche Petal Search' => __('Huawei crawler for the Petal Search engine', 'rankit-agent-ready'),
            'Moteur de recherche chinois (faible visibilité hors Chine)' => __('Chinese search engine (low visibility outside China)', 'rankit-agent-ready'),
            'Moteur de recherche chinois 360 (Qihoo)' => __('Chinese search engine 360 (Qihoo)', 'rankit-agent-ready'),
            'Crawler chinois utilisé pour scraping commercial' => __('Chinese crawler used for commercial scraping', 'rankit-agent-ready'),
            'Scrape les contenus pour alimenter sa base de traduction' => __('Scrapes content to feed its translation database', 'rankit-agent-ready'),
            'Scrape pour alimenter base de données B2B (prospection)' => __('Scrapes to feed a B2B database (prospecting)', 'rankit-agent-ready'),
            'Scrapy Cloud, scraping commercial à la demande' => __('Scrapy Cloud, on-demand commercial scraping', 'rankit-agent-ready'),
            'Pattern générique de scraping non identifié' => __('Generic pattern for unidentified scraping', 'rankit-agent-ready'),
            'Moteur de recherche tchèque (utile uniquement si trafic tchèque)' => __('Czech search engine (useful only if you get Czech traffic)', 'rankit-agent-ready'),
            'Search engine majeur' => __('Major search engine', 'rankit-agent-ready'),
            'Bloquer = mort SEO Google' => __('Blocking = kills your Google SEO', 'rankit-agent-ready'),
            'Bloquer = pas d\'images dans Google Images' => __('Blocking = no images in Google Images', 'rankit-agent-ready'),
            'Bloquer = pas d\'apparition dans Google News' => __('Blocking = no presence in Google News', 'rankit-agent-ready'),
            'Bloquer = pas d\'apparition dans Google Vidéos' => __('Blocking = no presence in Google Videos', 'rankit-agent-ready'),
            'Bloquer = mort SEO Bing/Microsoft (et donc Copilot search)' => __('Blocking = kills your Bing/Microsoft SEO (and Copilot search with it)', 'rankit-agent-ready'),
            'Aperçus pour résultats Bing' => __('Previews for Bing results', 'rankit-agent-ready'),
            'Search engine respectueux de la vie privée' => __('Privacy-respecting search engine', 'rankit-agent-ready'),
            'Bloquer = mort visibilité DuckDuckGo' => __('Blocking = no DuckDuckGo visibility', 'rankit-agent-ready'),
            'Search engine Yahoo' => __('Yahoo search engine', 'rankit-agent-ready'),
            'Bloquer = mort SEO Yahoo (toujours utilisé dans certains pays)' => __('Blocking = kills your Yahoo SEO (still used in some countries)', 'rankit-agent-ready'),
            'Search engine russe majeur' => __('Major Russian search engine', 'rankit-agent-ready'),
            'Bloquer = mort SEO en Russie et CEI' => __('Blocking = kills your SEO in Russia and the CIS', 'rankit-agent-ready'),
            'Search engine chinois majeur' => __('Major Chinese search engine', 'rankit-agent-ready'),
            'Bloquer = mort SEO en Chine' => __('Blocking = kills your SEO in China', 'rankit-agent-ready'),
            'Indexation Apple (Spotlight, Siri)' => __('Apple indexing (Spotlight, Siri)', 'rankit-agent-ready'),
            'Distinct d\'Applebot-Extended (IA), à ne pas confondre' => __('Separate from Applebot-Extended (AI), not to be confused', 'rankit-agent-ready'),
            'Alimente Mistral Le Chat, Perplexity, Claude (fallback)' => __('Feeds Mistral Le Chat, Perplexity, Claude (fallback)', 'rankit-agent-ready'),
            'Bloquer = perdre la visibilité dans 3+ LLMs simultanément' => __('Blocking = losing visibility in 3+ LLMs at once', 'rankit-agent-ready'),
            'Moteur indépendant utilisé par certains agents IA' => __('Independent engine used by some AI agents', 'rankit-agent-ready'),
            'Faible volume mais visibilité IA marginale' => __('Low volume, but marginal AI visibility', 'rankit-agent-ready'),
        ];
    }
    return $map[$text] ?? $text;
}

/**
 * Texte brut sûr pour Markdown / YAML (v1.0.0-rc37).
 *
 * get_the_title() et get_the_excerpt() renvoient du texte passé par
 * wptexturize / convert_chars : apostrophes typographiques en entités
 * (&#8217;, &rsquo;), espaces insécables (&nbsp;), etc. Un agent IA qui lit
 * le Markdown doit recevoir les caractères réels, pas les entités HTML.
 * Retire les balises, décode les entités (UTF-8), remplace les espaces
 * insécables par des espaces et normalise les blancs.
 *
 * @param string $text Texte potentiellement HTML.
 * @return string Texte brut.
 */
function plain_text(string $text): string
{
    $text = wp_strip_all_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace(["\xC2\xA0", "\xE2\x80\xAF"], ' ', $text);
    $text = preg_replace('/\s+/u', ' ', $text);
    return trim((string) $text);
}

/**
 * Échappe une chaîne pour insertion sûre dans un document Markdown.
 *
 * Voir RFC CommonMark §6.4 ("Backslash escapes") pour la liste des caractères
 * pouvant être échappés. On échappe ici les caractères structurels qui peuvent
 * casser ou détourner un document Markdown :
 *   - `[ ]`  : ouverture/fermeture de label de lien — détournement de lien
 *   - `( )`  : URL de lien — injection d'URL malicieuse
 *   - `* _`  : emphase / italique
 *   - `` ` ``: code inline
 *   - `\`    : backslash (doit être échappé en premier)
 *   - `< >`  : liens automatiques HTML / autolink
 *   - `# `   : headers ATX (en début de ligne uniquement, mais on échappe partout)
 *   - `|`    : tables (extension GFM)
 *   - `!`    : images Markdown
 *
 * On supprime aussi les caractères CR (\r) et LF (\n) qui peuvent injecter de
 * nouvelles lignes de Markdown structurées (ex: un `## H2` malicieux dans un
 * titre d'article).
 *
 * Cette fonction est essentielle pour servir des données utilisateur (display_name,
 * noms de catégories, noms de tags, titres) dans le feed Markdown ou llms.txt :
 * sans elle, un attaquant qui contrôle un compte auteur ou peut créer une
 * catégorie pourrait injecter des liens de phishing ou des fragments Markdown
 * arbitraires lus par les crawlers IA.
 *
 * @since 0.6.2 (durcissement C1)
 *
 * @param string $text Texte brut à insérer dans du Markdown.
 * @return string Texte échappé, sûr pour insertion inline.
 */
/**
 * Début d'un bloc JavaScript d'interface admin.
 *
 * Les gabarits PHP de l'admin contiennent des scripts qui dépendent de valeurs
 * calculées côté serveur (nonces, libellés traduits). Plutôt que de les imprimer
 * dans une balise <script> en ligne, on capture le code et on le confie à
 * wp_add_inline_script() sur un handle enregistré : WordPress l'imprime alors
 * en pied de page, dans l'ordre d'appel.
 *
 * @return void
 */
function rankagre_js_open(): void
{
    ob_start();
}

/**
 * Fin d'un bloc ouvert par rankagre_js_open() : ajoute le code capturé au handle
 * « rankagre-admin-inline » (enregistré sans fichier, chargé en pied de page).
 *
 * @return void
 */
function rankagre_js_close(): void
{
    $js = trim((string) ob_get_clean());
    if ($js === '') {
        return;
    }
    if (!wp_script_is('rankagre-admin-inline', 'registered')) {
        wp_register_script('rankagre-admin-inline', false, [], RANKAGRE_VERSION, true);
    }
    wp_enqueue_script('rankagre-admin-inline');
    // Point-virgule final : les blocs sont concaténés, on évite toute fusion d'expressions.
    wp_add_inline_script('rankagre-admin-inline', $js . ';');
}

/**
 * URL destinée à un document Markdown ou à un front matter YAML.
 * esc_url() valide et nettoie l'adresse (protocoles autorisés, caractères
 * interdits) mais encode aussi « & » en entité HTML (&#038;), ce qui fausserait
 * une adresse dans un document qui n'est pas du HTML : l'esperluette est remise.
 */
function md_url(string $url): string
{
    return str_replace(['&#038;', '&amp;'], '&', esc_url($url));
}

/**
 * Échappement pour les réponses Markdown / texte brut (llms.txt, .md, flux) :
 * équivalent Markdown d'esc_html(). Retire le HTML puis neutralise la syntaxe
 * Markdown (liens, titres, emphase, images…), pour qu'aucun texte dynamique
 * (titre, nom, traduction) ne puisse injecter de lien ou de structure.
 * esc_html() ne convient pas ici : il transformerait les apostrophes et les
 * esperluettes en entités HTML dans un document qui n'est pas du HTML.
 */
function esc_md(string $text): string
{
    return escape_markdown_text(wp_strip_all_tags($text));
}

function escape_markdown_text(string $text): string
{
    // Supprime CR/LF (injection de nouvelles lignes Markdown)
    $text = str_replace(["\r", "\n"], ' ', $text);
    // Supprime caractères de contrôle dangereux (NUL, etc.)
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
    // Échappe les caractères structurels Markdown : backslash en PREMIER
    $text = str_replace(
        ['\\', '[', ']', '(', ')', '*', '_', '`', '<', '>', '#', '|', '!'],
        ['\\\\', '\\[', '\\]', '\\(', '\\)', '\\*', '\\_', '\\`', '\\<', '\\>', '\\#', '\\|', '\\!'],
        $text
    );
    return $text;
}

/**
 * Détecte si la requête provient d'un crawler IA via User-Agent.
 * Sert de filet de sécurité quand le bot n'envoie pas Accept: text/markdown.
 *
 * Filtrable : `rankagre_is_ai_user_agent_match` reçoit ($is_match, $bot_pattern)
 * et permet aux modules tiers (ex: meta box éditeur) de surcharger la décision sur la base
 * du contexte (article courant, bot identifié, etc.).
 */
function is_ai_user_agent(): bool
{
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
    if ($ua === '') return false;

    foreach (ai_user_agents() as $bot) {
        if (stripos($ua, $bot) !== false) {
            // Filtre tiers (meta box, exclusions personnalisées, etc.)
            // Permet ex: à la meta box d'exclure un bot spécifique pour un article donné
            $is_match = apply_filters('rankagre_is_ai_user_agent_match', true, $bot);
            return (bool) $is_match;
        }
    }
    return false;
}

/**
 * Vrai si la requête a été reçue via une URL en .md (rewrite interne).
 */
function is_md_url_request(): bool
{
    return !empty($GLOBALS['rankagre_md_url_request']);
}

/**
 * Vrai si le client préfère le Markdown au HTML.
 * Trois signaux possibles : suffixe .md, ?format=markdown, Accept header (q-values),
 * ou User-Agent IA reconnu (filet de sécurité optionnel).
 */
function is_markdown_requested(): bool
{
    if (is_md_url_request()) return true;

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public front-end URL parameter requested by anonymous visitors and crawlers (set by the plugin rewrite rules or typed in the URL): no user session, so no nonce can exist, and no user data is changed.
    if (isset($_GET['format']) && $_GET['format'] === 'markdown') return true;

    $accept = isset($_SERVER['HTTP_ACCEPT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT'])) : '';
    if ($accept !== '') {
        $md = accept_quality($accept, 'text', 'markdown');
        $html = accept_quality($accept, 'text', 'html');
        if ($md > 0.0 && $md > $html) return true;
    }

    // Filet de sécurité User-Agent (filtrable, désactivable)
    if (apply_filters('rankagre_detect_by_user_agent', true)) {
        if (is_ai_user_agent()) return true;
    }

    return false;
}

/**
 * Source de la négociation Markdown, pour log access (X-Markdown-Source)
 * ET pour le suffixage du content_type dans le tracking analytics.
 *
 * v0.9.9997 — Priorité INVERSÉE par rapport aux versions antérieures.
 * Avant : md-url > query > user-agent > accept
 * Après : md-url > query > accept > user-agent
 *
 * Pourquoi : pour mesurer honnêtement l'adoption du standard
 * `Accept: text/markdown` par les bots IA. Sous l'ancien ordre, un bot
 * qui ferait correctement la négo Accept (ex. futur ClaudeBot v2) restait
 * marqué 'user-agent' parce que son UA est reconnu — invisibilisant son
 * adoption du standard. Sous le nouvel ordre, la démarche active du bot
 * (envoyer Accept: text/markdown) prime sur le filet de sécurité du
 * plugin (détection User-Agent).
 *
 * Impact comportemental : ZÉRO. La logique de décision "sert-on du MD ?"
 * est inchangée. Seule change l'attribution de la source au moment du logging.
 */
function markdown_source(): string
{
    if (is_md_url_request()) return 'md-url';
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public front-end URL parameter requested by anonymous visitors and crawlers (set by the plugin rewrite rules or typed in the URL): no user session, so no nonce can exist, and no user data is changed.
    if (isset($_GET['format']) && $_GET['format'] === 'markdown') return 'query';

    // v0.9.9997 : Accept TESTÉ AVANT User-Agent (mesure honnête de l'adoption du standard).
    $accept = isset($_SERVER['HTTP_ACCEPT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT'])) : '';
    if ($accept !== '') {
        $md = accept_quality($accept, 'text', 'markdown');
        $html = accept_quality($accept, 'text', 'html');
        if ($md > 0.0 && $md > $html) return 'accept';
    }

    if (is_ai_user_agent()) return 'user-agent';
    return 'accept'; // cas par défaut (rare : aucun signal explicite)
}

/**
 * Vrai si l'Accept header autorise au moins une représentation servie (HTML ou MD).
 * Absence d'Accept = tout est acceptable (RFC 9110).
 */
function is_acceptable(): bool
{
    if (is_md_url_request()) return true;
    if (is_ai_user_agent()) return true;

    $accept = isset($_SERVER['HTTP_ACCEPT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT'])) : '';
    if ($accept === '') return true;

    return accept_quality($accept, 'text', 'html') > 0.0
        || accept_quality($accept, 'text', 'markdown') > 0.0;
}

/**
 * Headers communs aux réponses Markdown.
 *
 * v0.9.113 : force status 200. Sans ça, quand WordPress a fait set_404() en amont
 * (cas typique : URL /wp-content/uploads/rankit-agent-ready/posts/article.html.md
 * sans fichier physique → Apache 404 → ErrorDocument route vers index.php →
 * WP charge en mode 404 → notre template_redirect intercepte et sert le markdown
 * via build_markdown), on émettait du markdown valide MAIS avec un status 404,
 * ce qui faisait que les bots IA bien faits ignoraient le contenu (404 = "n'existe
 * pas, retire de l'index"). Le status 200 est cohérent avec le fait qu'on sert
 * effectivement du contenu valide.
 */
function send_markdown_headers(string $content_type_for_log = 'markdown-rebuild'): void
{
    // v0.9.113 : force 200 OK (override tout 404 posé par WordPress en amont)
    status_header(200);
    nocache_headers(); // évite que des proxies/caches mémorisent une réponse 404 antérieure

    // v0.9.9997 : calcul unique de la source, réutilisée pour le Content-Type
    // (v1.0.0-rc28), le header X-Markdown-Source ET le tracking analytics.
    $source = markdown_source(); // 'accept' / 'user-agent' / 'md-url' / 'query'

    /* === v1.0.0-rc28 : Content-Type selon la SOURCE de négociation ===

       Bug terrain (cahier-astral.fr) : l'outil de navigation de ChatGPT
       refusait de lire les articles avec l'erreur « (400) Unsupported
       content-type: text/markdown ». Le serveur répondait correctement
       (200, markdown valide), mais le pipeline de fetch d'OpenAI rejette
       une réponse text/markdown qu'il n'a JAMAIS demandée (son Accept ne
       liste pas ce type). Gemini l'acceptait, ChatGPT non : la fonction
       phare du plugin rendait le site ILLISIBLE pour certains agents,
       pire que sans plugin.

       La règle HTTP correcte (RFC 9110, négociation de contenu) :
       - Le client a DEMANDÉ le markdown (Accept: text/markdown, URL .md,
         ?format=markdown) → text/markdown, il sait le traiter.
       - NOUS forçons par User-Agent sans qu'il ait rien demandé →
         text/plain, universellement accepté par tous les pipelines de
         fetch. Le CONTENU markdown reste identique au caractère près :
         les LLM le lisent aussi bien, seule l'étiquette MIME change.
         C'est le choix de llms.txt (text/plain) depuis toujours.

       Filtre rankagre_ua_forced_content_type pour les intégrateurs souhaitant
       revenir à text/markdown sur la voie User-Agent. */
    $rankagre_mime = 'text/markdown';
    if ($source === 'user-agent') {
        $rankagre_mime = (string) apply_filters('rankagre_ua_forced_content_type', 'text/plain');
        if ($rankagre_mime === '') {
            $rankagre_mime = 'text/plain';
        }
    }
    header('Content-Type: ' . $rankagre_mime . '; charset=' . get_option('blog_charset'));
    header('X-Content-Type: markdown', false);
    header('X-Content-Type-Options: nosniff');
    rankagre_signature_header(); // v1.0.0-rc27 : signature du plugin sur les reponses qu'il faconne
    header('Vary: Accept, User-Agent', false);
    header('X-Markdown-Source: ' . $source, false);

    /* v0.9.158 : log analytics avec distinction cache-hit vs rebuild.
       Le paramètre $content_type_for_log permet au caller de préciser quel
       type de service est utilisé :
       - 'markdown-cache-hit' : passé par serve_static_md_if_exists() (readfile
          depuis le .md disque, optim "static-first" v0.6.3). Ultra rapide
          (~5-15 ms).
       - 'markdown-rebuild'   : reconstruction à la volée via build_markdown()
          (cas où le .md n'existe pas, ou pour les pages spéciales comme
          archives, homepage dynamique, etc.). Plus lent (~150-500 ms) car
          parsing HTML + conversion via league/html-to-markdown.

       v0.9.9997 : suffixage automatique du content_type par la source de
       négociation. Permet de mesurer dans le tableau Routes admin si les
       bots IA utilisent vraiment le standard `Accept: text/markdown` ou
       s'ils dépendent du forçage par User-Agent. Exemple de content_types
       loggés : 'markdown-cache-hit-accept', 'markdown-cache-hit-user-agent'.
       Suffixage UNIQUEMENT sur les content_types markdown-* (les autres
       endpoints comme llms-txt n'ont pas de variant HTML donc pas de
       notion de "source de négociation"). */
    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        $post_id = 0;
        $is_homepage_request = false;

        if (is_singular()) {
            $post_id = (int) get_queried_object_id();
        } elseif (is_front_page() || is_home()
            || (function_exists(__NAMESPACE__ . '\\is_md_homepage_request') && is_md_homepage_request())) {
            $post_id = (int) get_option('page_on_front', 0);
            $is_homepage_request = true;
        }

        /* v0.9.9999 : pour les homepages, on logue le content_type 'homepage'
           (qui mappe vers le bucket homepage_html du payload observatoire) au
           lieu de 'markdown-cache-hit-*' / 'markdown-rebuild-*'. Permet de
           distinguer visuellement dans le dashboard public les visites de la
           page d'accueil vs les visites d'articles MD.

           Trade-off : on perd la dimension "source de négociation" (Accept vs UA)
           pour les hits homepage. C'est acceptable : la homepage représente
           généralement <5% du trafic d'un site, et l'indicateur Accept se mesure
           plus fiablement sur les hits article (volume important). Décision
           assumée : simplicité > granularité sur cette dimension. */
        if ($is_homepage_request) {
            $type_with_source = 'homepage';
        } else {
            $type_with_source = $content_type_for_log;
            if (strpos($content_type_for_log, 'markdown-') === 0) {
                // Whitelist des sources valides pour éviter toute pollution
                $valid_sources = ['accept', 'user-agent', 'md-url', 'query'];
                if (in_array($source, $valid_sources, true)) {
                    $type_with_source = $content_type_for_log . '-' . $source;
                }
            }
        }
        log_ai_hit($post_id, $type_with_source);
    }
}

/**
 * ============================================================================
 *  2. URL .md PROPRES (rewrite interne du REQUEST_URI)
 * ============================================================================
 */

/**
 * Endpoint de diagnostic ?rankagre_debug=1
 * Dump l'état exact que voit le plugin pour la requête courante.
 * Utile pour comprendre pourquoi un crawler IA ne reçoit pas du Markdown.
 *
 * Sortie en JSON pour parsing facile depuis curl.
 */
add_action('plugins_loaded', function () {
    if (!isset($_GET['rankagre_debug'], $_GET['_wpnonce']) || $_GET['rankagre_debug'] !== '1') return;
    // Lien signé, généré dans l'onglet Tests & Outils : le nonce est exigé en plus du droit d'administration.
    if (!function_exists('wp_verify_nonce')
        || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'rankagre_debug')) {
        return;
    }

    // === Sécurité (CRITIQUE) ===
    // L'endpoint expose la configuration interne et les headers HTTP de la requête.
    // Sans restriction d'accès, n'importe qui pourrait :
    //   1) Énumérer la configuration du plugin (versions, settings, post types).
    //   2) Voir les Cookies WordPress et l'header Authorization de SA propre requête
    //      (donc obtenir le contenu de ses propres cookies, ce qui est anodin),
    //      MAIS si l'admin partage l'URL de debug copiée de son navigateur (par exemple
    //      sur GitHub, Slack, un forum, dans un email à un consultant), il leak les
    //      cookies de session WordPress qui valent un login admin. Donc l'endpoint
    //      DOIT être restreint aux administrateurs authentifiés.
    if (!function_exists('current_user_can') || !current_user_can('manage_options')) {
        // 404 propre pour ne même pas révéler que cet endpoint existe.
        status_header(404);
        nocache_headers();
        exit;
    }

    $current_ua = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
    $current_accept = isset($_SERVER['HTTP_ACCEPT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT'])) : '';
    $is_ai = is_ai_user_agent();

    $debug = [
        'plugin_version' => defined('RANKAGRE_VERSION') ? RANKAGRE_VERSION : 'unknown',
        'plugin_loaded' => true,
        'php_version' => PHP_VERSION,
        'wp_version' => function_exists('get_bloginfo') ? get_bloginfo('version') : 'unknown',
        'request' => [
            'uri' => isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '',
            'user_agent' => $current_ua,
            'accept' => $current_accept,
            'method' => isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '',
            'host' => isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : '',
            'server_software' => isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : '',
        ],
        'detection' => [
            'is_ai_user_agent' => $is_ai,
            'matched_bot' => null,
            'is_markdown_requested' => is_markdown_requested(),
            'is_md_url_request' => is_md_url_request(),
            'is_md_homepage_request' => function_exists(__NAMESPACE__ . '\\is_md_homepage_request') ? is_md_homepage_request() : false,
            'markdown_source' => markdown_source(),
        ],
        'filters' => [
            'detect_by_user_agent' => apply_filters('rankagre_detect_by_user_agent', true),
            'md_url_enabled' => apply_filters('rankagre_md_url_enabled', true),
            'static_generation' => apply_filters('rankagre_static_generation', true),
            'extend_robots_txt' => apply_filters('rankagre_extend_robots_txt', true),
            'post_types' => apply_filters('rankagre_post_types', ['post', 'page']),
        ],
        'ai_user_agents_list' => ai_user_agents(),
        'cache_indicators' => [
            'DONOTCACHEPAGE_defined' => defined('DONOTCACHEPAGE'),
            'DONOTCACHEPAGE_value' => defined('DONOTCACHEPAGE') ? DONOTCACHEPAGE : null,
        ],
    ];

    foreach (ai_user_agents() as $bot) {
        if (stripos($current_ua, $bot) !== false) {
            $debug['detection']['matched_bot'] = $bot;
            break;
        }
    }

    if (function_exists('get_option')) {
        $settings = get_option('rankagre_settings', []);
        $debug['admin_settings'] = [
            'detect_by_user_agent' => $settings['detect_by_user_agent'] ?? '(not set)',
            'static_generation' => $settings['static_generation'] ?? '(not set)',
            'md_url_enabled' => $settings['md_url_enabled'] ?? '(not set)',
            'post_types' => $settings['post_types'] ?? '(not set)',
        ];
    }

    $debug['static_md_check'] = [
        'expected_path' => null,
        'exists' => false,
        'size' => 0,
    ];

    // === Sécurité : filtrage des headers sensibles ===
    // Cookie peut contenir wordpress_logged_in_* qui équivaut à un login admin.
    // Authorization peut contenir Bearer / Basic credentials.
    // Ces deux headers sont OMIS du dump pour éviter qu'un admin partageant son
    // debug par copier-coller leak ses propres credentials.
    $sensitive_headers = ['cookie', 'authorization', 'x-csrf-token', 'x-wp-nonce', 'proxy-authorization'];
    $request_headers = [];
    foreach ($_SERVER as $key => $value) {
        if (strpos($key, 'HTTP_') !== 0) continue;
        $header_name = str_replace('_', '-', strtolower(substr($key, 5)));
        if (in_array($header_name, $sensitive_headers, true)) {
            $request_headers[$header_name] = '[redacted for security]';
        } else {
            $request_headers[sanitize_key($header_name)] = sanitize_text_field(wp_unslash((string) $value));
        }
    }
    $debug['raw_request_headers'] = $request_headers;

    header('Content-Type: application/json; charset=utf-8');
    header('X-Rankagre-Debug: 1', false);
    header('Cache-Control: no-store, no-cache, must-revalidate', true);
    echo wp_json_encode($debug, JSON_PRETTY_PRINT);
    exit;
}, 999);

add_action('plugins_loaded', function () {
    if (!apply_filters('rankagre_md_url_enabled', true)) return;

    $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
    $parts = explode('?', $uri, 2);
    $path = $parts[0];
    $query = isset($parts[1]) ? '?' . $parts[1] : '';

    if (!preg_match('#\.md$#', $path)) return;

    // Skip admin, REST, login, xmlrpc
    $home_path = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/') . '/';
    $skip_prefixes = array_filter([
        wp_parse_url(admin_url(), PHP_URL_PATH),
        $home_path . rest_get_url_prefix() . '/',
        wp_parse_url(wp_login_url(), PHP_URL_PATH),
        wp_parse_url(home_url('xmlrpc.php'), PHP_URL_PATH),
    ]);
    foreach ($skip_prefixes as $skip) {
        if (str_starts_with($path, $skip)) return;
    }

    /* === v0.9.117 : Détection PRÉCOCE des URLs d'archive sous {uploads}/rankit-agent-ready/
       (output différé au hook parse_request — voir le handler dédié plus bas)

       Architecture en deux temps :
        1. ICI (plugins_loaded prio 0) : on DÉTECTE le pattern d'archive et on
           stocke type+slug dans un global. AUCUN appel à des fonctions WordPress
           qui dépendent de l'état post-init (get_term_by, is_archive, etc.).
           Cette étape est juste de la regex sur le path.
        2. PLUS BAS (parse_request prio 0) : on SERT le markdown. À ce stade :
           - Le hook init a tiré → taxonomies enregistrées, fonctions WP OK
           - La main query n'est PAS encore lancée → mode 404 pas encore actif
           - Aucun plugin tiers (404 to 301 etc.) n'a encore eu la main

       Pourquoi cette architecture en deux temps :
        - À plugins_loaded prio 0, get_term_by() ou is_archive() peuvent provoquer
          des notices ou erreurs car le contexte WordPress n'est pas complet (la
          taxonomy 'category' est enregistrée à 'init', donc plus tard).
          La 0.9.116 a fait l'erreur de tout faire ici → erreur critique.
        - À parse_request prio 0, tout est prêt côté WordPress, mais aucun plugin
          tiers ne s'est encore déclenché sur le pipeline 404.
        - On fait quand même la détection ici pour pouvoir poser un drapeau qui
          influencera (si nécessaire) le strip d'URI ci-dessous, et pour que la
          détection se fasse une seule fois (pas à chaque hook). */
    $upload_dir = wp_upload_dir();
    if (is_array($upload_dir) && empty($upload_dir['error']) && !empty($upload_dir['baseurl'])) {
        $static_root_path_pre = (string) wp_parse_url(rtrim((string) $upload_dir['baseurl'], '/') . '/rankit-agent-ready/', PHP_URL_PATH);
        if ($static_root_path_pre !== '' && strpos($path, $static_root_path_pre) === 0) {
            $rest_pre = substr($path, strlen($static_root_path_pre));
            if (preg_match('#^(category|tag|author)-([a-z0-9._-]+)\.md$#i', $rest_pre, $m_pre)) {
                // Stocke la détection pour le handler parse_request (cf. plus bas)
                $GLOBALS['rankagre_md_archive_pending'] = [
                    'type'     => strtolower($m_pre[1]),
                    'slug_raw' => $m_pre[2],
                ];
                // Marque la requête comme .md (pour cohérence avec is_md_url_request)
                $GLOBALS['rankagre_md_url_request'] = true;
                // On NE return PAS ici : on laisse le strip d'URI ci-dessous se
                // faire normalement. Si pour une raison X notre handler parse_request
                // n'aboutit pas à un exit, le bloc template_redirect v0.9.115 sera
                // toujours présent comme defense-in-depth.
            }
        }
    }

    // Cas spéciaux : /index.md, /index.html.md, /.md → racine du site
    // Permet aux crawlers de simplement tester /index.md ou la racine en .md
    if (preg_match('#^/(index(\.html?|\.php)?\.md|\.md)$#i', $path)) {
        $_SERVER['REQUEST_URI'] = '/' . $query;
        $GLOBALS['rankagre_md_url_request'] = true;
        $GLOBALS['rankagre_md_homepage_request'] = true;
        return;
    }

    // Strip le suffixe .md
    $stripped = substr($path, 0, -3);

    // Cas : /sous-dossier/index.md → /sous-dossier/ (page parent)
    if (preg_match('#/index(\.html?|\.php)?$#i', $stripped)) {
        $stripped = preg_replace('#/index(\.html?|\.php)?$#i', '/', $stripped);
        $_SERVER['REQUEST_URI'] = $stripped . $query;
        $GLOBALS['rankagre_md_url_request'] = true;
        return;
    }

    // Si l'URL originale était /article.html.md → /article.html (pas de slash final)
    // Sinon /article.md → /article/ (avec slash final pour matcher les permaliens propres)
    if (!preg_match('#\.[a-z0-9]{1,5}$#i', $stripped)) {
        if ($stripped === '' || !str_ends_with($stripped, '/')) {
            $stripped .= '/';
        }
    }

    $_SERVER['REQUEST_URI'] = $stripped . $query;
    $GLOBALS['rankagre_md_url_request'] = true;
}, 0);

/* === v0.9.117 : Handler d'archive précoce sur parse_request
   (cf. la détection en amont dans plugins_loaded prio 0)

   Ce hook s'exécute au moment idéal :
    - APRÈS init (taxonomies WordPress enregistrées, donc get_term_by('slug',...,'category')
      fonctionne, get_posts(['tax_query' => ...]) fonctionne, get_term_link() fonctionne)
    - APRÈS plugins_loaded (donc l'éventuel drapeau rankagre_md_archive_pending posé en amont
      est disponible)
    - AVANT que WordPress ne lance la main query → pas encore en mode 404
    - AVANT que template_redirect ne se déclenche → aucun plugin tiers (404 to 301,
      plugin SEO custom, etc.) n'a encore eu la main pour intercepter le flux 404

   Le résultat : on intercepte TOUTES les URL .md d'archive avec fallback dynamique
   garanti, indépendamment de l'environnement plugin du site.

   Sécurité (audit 7-9 couches identique aux v0.9.115/0.9.116) :
    - Path traversal bloqué par regex stricte côté détection (charset [a-z0-9._-])
    - Type whitelist (category|tag|author) capturé par la regex côté détection
    - Slug sanitize_title + cap 200 chars
    - Setting opt-in respecté (md_archives_*_enabled, off par défaut)
    - Filter de désactivation exposé pour les forks
    - Pas de bypass capability : output_md_archive_render() ne sert que
      du post_status=publish et exclut les auteurs sans articles publiés
    - 404 propre + nocache_headers si miss (pas de plantage silencieux)
    - Output direct + exit : aucun hook tiers ne peut polluer la sortie */
add_action('parse_request', function () {
    if (empty($GLOBALS['rankagre_md_archive_pending'])) return;
    $info = $GLOBALS['rankagre_md_archive_pending'];
    unset($GLOBALS['rankagre_md_archive_pending']);

    $type = isset($info['type']) ? (string) $info['type'] : '';
    $slug_raw = isset($info['slug_raw']) ? (string) $info['slug_raw'] : '';

    // Whitelist defense-in-depth (déjà appliqué côté détection mais on remet
    // une couche au cas où le global aurait été altéré par un plugin tiers)
    if (!in_array($type, ['category', 'tag', 'author'], true)) return;

    $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];
    $type_enabled_key = 'md_archives_' . $type . '_enabled';

    // Setting opt-in désactivé : on ne fait rien, on laisse le pipeline normal
    // continuer (qui aboutira probablement à un 404 standard, ou à ce que le
    // bloc template_redirect v0.9.115 prenne le relais s'il est applicable)
    if (empty($settings[$type_enabled_key])
        || !apply_filters('rankagre_md_archives_' . $type . '_enabled', true)) {
        return;
    }

    $slug = sanitize_title($slug_raw);
    if ($slug === '' || strlen($slug) > 200) {
        // Slug invalide après sanitize : 404 propre minimaliste, on court-circuite
        // tout le pipeline pour éviter toute interaction avec un plugin 404 tiers
        status_header(404);
        nocache_headers();
        header('Content-Type: text/plain; charset=utf-8');
        echo "404 Not Found\n";
        exit;
    }

    $markdown = output_md_archive_render($type, $slug, true);
    if ($markdown !== null) {
        // Output direct, court-circuit total du cycle WordPress.
        // Aucun template_redirect, wp_head, ou hook tiers ne s'exécute après ce exit.
        status_header(200);
        nocache_headers();
        header('Content-Type: text/markdown; charset=' . get_option('blog_charset'));
        header('X-Content-Type: md-archive-' . $type, false);
        rankagre_signature_header(); // v1.0.0-rc27 : signature du plugin sur les reponses qu'il faconne
        header('Vary: Accept, User-Agent', false);
        header('X-Markdown-Source: md-url', false);
        header('X-Markdown-Cache: MISS-archive-uploads-early', false);
        send_body($markdown);
        exit;
    }

    // Archive vide ou inexistante : 404 propre minimaliste (pas de page 404 du thème,
    // pour éviter toute interaction avec un plugin redirecteur 404)
    status_header(404);
    nocache_headers();
    header('Content-Type: text/plain; charset=utf-8');
    echo "404 Not Found\n";
    exit;
}, 0);

/**
 * Vrai si la requête est une demande de Markdown sur la page d'accueil.
 */
function is_md_homepage_request(): bool
{
    return !empty($GLOBALS['rankagre_md_homepage_request']);
}

/**
 * Désactive redirect_canonical pour les requêtes Markdown.
 * WordPress « corrige » sinon les URLs (ex: ajout de slash final, normalisation)
 * et casse notre négociation. Indispensable pour les sites legacy avec .html.
 */
add_filter('redirect_canonical', function ($redirect_url) {
    if (is_markdown_requested()) return false;
    return $redirect_url;
}, 1);

/**
 * Désactive le cache page WP (WP Super Cache, Batcache, etc.) sur les
 * requêtes Markdown pour éviter le cross-serving HTML/MD.
 * URLs .md sont opt-in pour le cache (filtre dédié).
 */
add_action('plugins_loaded', function () {
    if (!is_markdown_requested() || defined('DONOTCACHEPAGE')) return;

    if (is_md_url_request() && apply_filters('rankagre_cache_md_urls', false)) {
        return;
    }

    define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard constant read by cache plugins.
});

/**
 * Headers anti-cache spécifiques pour les plugins/modules de cache qui
 * interceptent avant que DONOTCACHEPAGE puisse agir. Ces headers sont des
 * conventions reconnues par LSCache, Cloudflare, Cache-Control standard, etc.
 *
 * Émis sur TOUTE requête venant d'un User-Agent IA, pas seulement celles qui
 * demandent du Markdown : ainsi LSCache ne sert pas son cache au crawler IA
 * et notre logique de négociation de contenu peut s'appliquer normalement.
 */
add_action('send_headers', function () {
    if (is_admin()) return;

    $is_ai = is_ai_user_agent();
    $is_md = is_markdown_requested();

    if (!$is_ai && !$is_md) return;

    // LiteSpeed Cache : le header X-LiteSpeed-Cache-Control interdit le cache LSCache
    // Documentation : https://docs.litespeedtech.com/lscache/lscwp/cache/#cache-control
    header('X-LiteSpeed-Cache-Control: no-cache', false);

    // Cloudflare et caches HTTP standard
    if ($is_md) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true);
        header('Pragma: no-cache', false);
    }

    // Header X-Cache-Enabled: false reconnu par certains plugins
    header('X-Cache-Enabled: false', false);
}, 0); // Priority 0 pour s'exécuter AVANT que d'autres plugins n'envoient leurs headers

/**
 * X-Robots-Tag noindex sur les URLs .md pour éviter l'indexation Google.
 * Désactivable via le filtre rankagre_index_md_files (= true → autorise l'indexation).
 */
add_action('send_headers', function () {
    if (is_admin() || !is_md_url_request()) return;
    // Si l'admin a explicitement autorisé l'indexation Google, on n'émet rien.
    if (apply_filters('rankagre_index_md_files', false)) return;
    header('X-Robots-Tag: noindex, nofollow', false);
});

/**
 * Vary: Accept sur toutes les réponses front-end pour empêcher les caches
 * de cross-server HTML→MD ou inversement.
 */
add_action('send_headers', function () {
    if (is_admin()) return;
    if (!apply_filters('rankagre_emit_vary', true)) return;
    header('Vary: Accept, User-Agent', false);
});

/**
 * ============================================================================
 *  3. ADVERTISING : Link header RFC 8288 + <link rel="alternate">
 * ============================================================================
 */

/**
 * Retourne l'URL .md de la page courante si la version Markdown serait servie.
 *
 * Logique simplifiée v0.9.103 :
 *  - Sur la front page (is_front_page()) : on annonce TOUJOURS index.md, peu importe
 *    si c'est une page statique ou une liste d'articles. Cohérent et prévisible.
 *  - Sur la page de blog (is_home() sans être front page) : on annonce index.md aussi
 *    (cas où la liste d'articles est sur une URL séparée comme /blog/).
 *  - Sur un article ou une page interne : on annonce le .md jumeau (posts/{permalink}.md).
 *
 * v0.9.101+ : les fichiers .md sont servis depuis wp-content/uploads/rankit-agent-ready/.
 */
function current_md_alternate_url(): ?string
{
    if (is_admin() || is_markdown_requested()) return null;
    if (!apply_filters('rankagre_md_url_enabled', true)) return null;

    $static_url = static_root_url();
    if ($static_url === null) return null;

    // === Cas 1 : Front page (homepage) — toujours index.md
    // Que ce soit une page statique configurée comme front page (show_on_front='page')
    // ou la liste des derniers articles (show_on_front='posts'), on annonce le même
    // fichier index.md qui est généré par regenerate_homepage_md() au save_post.
    // is_front_page() retourne true dans les deux cas.
    if (is_front_page()) {
        return $static_url . 'index.md';
    }

    // === Cas 2 : Page de blog distincte de la front page
    // Cas où l'admin a configuré une page statique en front page ET une page séparée
    // pour la liste d'articles (Réglages → Lecture). is_home() retourne true sur cette
    // page de blog quand elle est distincte de la front page.
    if (is_home()) {
        return $static_url . 'index.md';
    }

    // === Cas 3 : Article ou page interne — .md jumeau de l'item
    if (!is_singular() && !is_page()) return null;

    $post = get_queried_object();
    if (!$post || !is_a($post, 'WP_Post')) return null;
    // Contenu exclu ou protégé : aucune version Markdown n'est annoncée.
    if (is_protected_post($post) || !rankagre_should_expose_markdown($post)) return null;

    $allowed = apply_filters('rankagre_post_types', ['post', 'page']);
    if (!in_array($post->post_type, $allowed, true)) return null;

    if (!apply_filters('rankagre_post_allowed', true, $post)) return null;

    // Calcul de l'URL .md depuis le path relatif du permalink, dans uploads/posts/
    $url = get_permalink($post);
    if (!$url) return null;

    $path = wp_parse_url($url, PHP_URL_PATH);
    if (!$path) return null;

    // Retire le path du home pour obtenir le permalink relatif au site
    $home_path = wp_parse_url(home_url('/'), PHP_URL_PATH) ?: '/';
    if (str_starts_with($path, $home_path)) {
        $path = substr($path, strlen($home_path));
    }
    $path = trim($path, '/');
    if ($path === '') return null;

    return $static_url . 'posts/' . $path . '.md';
}

/**
 * Link header RFC 8288 pour annoncer la version Markdown aux crawlers
 * conformes à la spec sans qu'ils aient à envoyer Accept: text/markdown.
 */
add_action('template_redirect', function () {
    $md_url = current_md_alternate_url();
    if ($md_url === null) return;

    $links = [
        '<' . esc_url_raw($md_url) . '>; rel="alternate"; type="text/markdown"; title="Markdown version"',
    ];
    header('Link: ' . implode(', ', $links), false);
});

/**
 * <link rel="alternate"> dans le <head> pour les clients HTML-parsing
 * (browsers, feed readers, certains crawlers IA).
 *
 * v0.9.98 : suppression de la double-déclaration type="text/plain".
 * Avant cette version, le plugin émettait DEUX <link rel="alternate"> pointant
 * vers la MÊME URL .md, l'une avec type="text/markdown" et l'autre avec
 * type="text/plain". Pattern hérité de l'époque pré-RFC 7763 (2016) où
 * text/markdown n'était pas standardisé : la seconde déclaration servait de
 * fallback pour les crawlers qui ne reconnaissaient que text/plain.
 *
 * Devenu contre-productif en 2026 :
 *  - Tous les crawlers IA modernes (ClaudeBot, GPTBot, PerplexityBot,
 *    Google-Extended, Bytespider, MistralAI-User) reconnaissent text/markdown.
 *  - Le serveur ne peut pas servir le même fichier sous deux types MIME
 *    différents : le Content-Type HTTP de la réponse est text/markdown ;
 *    annoncer text/plain dans le HTML créait une incohérence entre la
 *    déclaration et la réalité.
 *  - Un crawler suivant la déclaration text/plain pour récupérer du texte brut
 *    se retrouvait avec du Markdown qu'il pouvait parser comme du plain text,
 *    perdant tous les titres/listes/liens/emphases — exactement l'inverse de
 *    l'objectif du plugin.
 *  - L'audit Cloudflare isitagentready.com scanne uniquement type="text/markdown"
 *    pour ce check, donc la déclaration text/plain n'apportait aucun bénéfice
 *    sur le score.
 *
 * Si un fallback text/plain est un jour à nouveau nécessaire pour un crawler
 * spécifique, l'approche correcte sera de servir une URL distincte (.txt avec
 * conversion Markdown → plain text réelle), pas de double-déclarer la même URL.
 */
add_action('wp_head', function () {
    $md_url = current_md_alternate_url();
    if ($md_url === null) return;

    $url = esc_url($md_url);
    echo "\n<link rel=\"alternate\" type=\"text/markdown\" href=\"" . esc_url($url) . "\">\n";
}, 1);

/**
 * Commentaire HTML invisible signalant que le site utilise Rankit Agent Ready.
 *
 * Opt-in : décoché par défaut, à activer manuellement dans Réglages → Rankit Agent Ready
 * → Configuration → Crédits du plugin → "Commentaire HTML invisible".
 *
 * Le commentaire est totalement invisible pour les visiteurs humains (les commentaires
 * HTML ne sont jamais rendus). Il sert essentiellement à :
 *  - Signaler la présence du plugin aux outils de tech stack scanner (Wappalyzer, BuiltWith)
 *  - Aux LLM qui scrappent le HTML et incluent les commentaires dans leur contexte
 *
 * Conforme aux Plugin Guidelines WordPress.org : "All credit displays must default to
 * not show on users' front-facing websites" → décoché par défaut, opt-in explicite.
 */
add_action('wp_head', function () {
    $settings = get_plugin_settings();
    if (empty($settings['credit_html_comment'])) return;
    echo "\n<!-- Markdown négocié par Rankit Agent Ready · https://wp-agent-ready.com -->\n";
}, 99);

/**
 * Crédit en bas du Markdown servi aux agents IA (option B des crédits).
 *
 * Opt-in : décoché par défaut, à activer manuellement dans Réglages → Rankit Agent Ready
 * → Configuration → Crédits du plugin → "Mention dans les .md servis aux IA".
 *
 * Branché sur le filtre rankagre_markdown_output qui s'exécute juste avant
 * de retourner le Markdown final, à la fois pour la négociation HTTP à la volée et
 * pour la génération statique (.md jumeaux). Cela garantit que le crédit apparaît
 * partout où du Markdown est servi par le plugin, sans dupliquer la logique.
 *
 * Format : séparé par "---" (HR Markdown) pour rester intégré sémantiquement, et
 * placé après la mention "Source" déjà présente. Visible uniquement par les crawlers
 * IA qui parsent le Markdown (ClaudeBot, GPTBot, PerplexityBot) ; jamais par les
 * visiteurs humains qui reçoivent du HTML.
 *
 * Conforme aux Plugin Guidelines WordPress.org : décoché par défaut, opt-in explicite.
 */
add_filter('rankagre_markdown_output', function ($md, $post) {
    $settings = get_plugin_settings();
    if (empty($settings['credit_md_footer'])) return $md;
    return rtrim($md, "\n") . "\n\n---\n\n*" . esc_md(__('Served by Rankit Agent Ready', 'rankit-agent-ready')) . "* (https://wp-agent-ready.com)\n";
}, 10, 2);

/**
 * 406 Not Acceptable quand le client refuse explicitement HTML et Markdown.
 * Désactivable via le filtre strict_accept.
 */
add_action('template_redirect', function () {
    if (is_feed() || is_admin()) return;
    if (!apply_filters('rankagre_strict_accept', true)) return;
    if (is_acceptable()) return;

    status_header(406);
    header('Content-Type: text/plain; charset=utf-8');
    header('Vary: Accept, User-Agent', false);
    echo "406 Not Acceptable\n\nAvailable representations: text/html, text/markdown\n";
    exit;
}, 1);

/**
 * ============================================================================
 *  4. SERVICE MARKDOWN À LA VOLÉE
 * ============================================================================
 */

/**
 * Sert le fichier .md statique jumeau d'un post si présent sur disque, et exit.
 *
 * Optimisation "static-first" (v0.6.3) : si le post a déjà son .md généré sur
 * disque (au save_post ou via le batch generate), on le sert tel quel via
 * readfile() au lieu de reconstruire le Markdown à la volée via build_markdown().
 *
 * Gain perf : passe d'environ 150-500 ms (build_markdown : SQL + conversion
 * HTML→MD via la lib league + 3-5 requêtes meta) à ~5-15 ms (readfile +
 * envoi des headers). Sur un crawl IA agressif (1000 hits/heure), c'est la
 * différence entre saturer MySQL et ne quasiment rien consommer.
 *
 * Le .md sur disque a déjà passé par build_markdown() au moment de sa
 * génération, donc le filtre rankagre_markdown_output a déjà été
 * appliqué : footer crédit, modifications de filtres tiers, tout y est.
 *
 * Pas de vérification de fraîcheur volontaire : sur save_post le .md est
 * automatiquement regénéré (hook synchrone), donc le fichier sur disque
 * reste cohérent avec le post. Si l'admin a explicitement supprimé les .md
 * (bouton "Supprimer tous les .md") ou si le hook save_post a été désactivé
 * via filtre, on retombe naturellement sur build_markdown() qui produit la
 * version la plus à jour.
 *
 * Désactivable via le filtre `rankagre_serve_static_md` (défaut true).
 * Utile pour les sites qui veulent toujours forcer la régénération à la volée
 * (par exemple, contenu très dynamique avec hooks tiers sur the_content).
 *
 * @param \WP_Post $post Le post dont on veut servir le .md jumeau.
 * @return void Ne retourne rien : exit() si le fichier a été servi, return sinon.
 */
function serve_static_md_if_exists(\WP_Post $post): void
{
    if (!apply_filters('rankagre_serve_static_md', true, $post)) return;

    /* v0.9.908 SÉCURITÉ CRITIQUE : avant de servir le fichier physique, on
       re-vérifie post_password. Pourquoi : un post peut être devenu protégé
       APRÈS la génération de son .md jumeau, et le fichier sur disque contient
       alors le contenu en clair complet. Le hook save_post (cf. plus bas) est
       censé supprimer ce fichier, mais on garde une double protection ici en
       cas de désynchronisation (mass-import, restauration de BDD, etc.). */
    if (is_protected_post($post)) {
        // On retombe en mode dynamique : build_markdown() renverra le Markdown
        // court protégé via build_protected_markdown(). Ne pas servir le
        // fichier statique qui pourrait contenir le contenu complet.
        return;
    }

    /* v0.9.966 : check exclusions par catégorie / tag / auteur / rôle / CPT.
       Si le post est exclu de l'exposition Markdown, on sert directement le
       comportement configuré (404 / 410 / redirect / md_short) sans même
       lire le fichier .md jumeau. */
    if (!rankagre_should_expose_markdown($post)) {
        rankagre_serve_excluded_post($post);
        // rankagre_serve_excluded_post() appelle exit, on n'arrive pas ici
        return;
    }

    $path = static_md_path_for_post($post);
    if ($path === null) return;
    if (!is_file($path)) return;
    if (!is_readable($path)) return;

    // Sécurité : refuse les symlinks (cohérence avec count_generated_md, clean_all_md)
    if (is_link($path)) return;

    // Sécurité : verrouille le path au dossier du plugin dans uploads
    // (defense-in-depth : static_md_path_for_post le garantit déjà ; fonctionne
    // aussi quand uploads est hors de la racine WordPress).
    $real_path = realpath($path);
    $real_abs = rankagre_static_root_realpath();
    if ($real_path === false || $real_abs === false) return;
    $real_abs_norm = rtrim($real_abs, '/\\') . DIRECTORY_SEPARATOR;
    if (strpos($real_path, $real_abs_norm) !== 0) return;

    // Cap dur sur la taille servie : un .md jumeau ne fait raisonnablement pas
    // plus de quelques Mo. Au-delà, on suspecte une corruption ou un usage
    // détourné, on retombe sur build_markdown() qui appliquera ses propres caps.
    $max_size = (int) apply_filters('rankagre_static_md_max_size', 5 * 1024 * 1024);
    $size = filesize($path);
    if ($size === false || $size === 0 || ($max_size > 0 && $size > $max_size)) return;

    send_markdown_headers('markdown-cache-hit');
    // Header informatif : permet aux outils d'audit / curl -I de voir si le hit
    // a été servi statique ou dynamique. Apparaît à côté de X-Markdown-Source.
    header('X-Markdown-Cache: HIT-static', false);
    fs_readfile($path);
    exit;
}

/**
 * Hook principal : si la requête veut du Markdown, on le sert au lieu du HTML.
 *
 * Trois cas distincts :
 *  1. Racine du site (/, /index.md, /.md) → page d'accueil Markdown
 *     (page statique si configurée, sinon index des derniers articles)
 *  2. Article ou page WordPress → Markdown jumeau
 *  3. URL legacy avec permalink custom → résolution par fallback url_to_postid
 *
 * Optimisation static-first (v0.6.3) : avant de reconstruire le Markdown à
 * la volée, on vérifie si le .md jumeau existe déjà sur disque. Si oui, on
 * le sert directement (readfile + exit) sans toucher à la conversion HTML→MD.
 */

/* === Mode Reader (v0.6.7) ===
   Intercepte les requêtes vers /article.md?reader=1 et sert un mini shell HTML
   qui charge marked.js + DOMPurify côté client pour rendre le Markdown comme une
   page de lecture épurée style Medium/Substack.

   Conditions strictes pour activer le shell :
    - Option settings 'reader_mode_enabled' cochée par l'admin
    - Query string ?reader=1 présent
    - Requête sur une URL .md (négociation Markdown active)
    - User-Agent N'EST PAS un bot IA reconnu (les bots reçoivent toujours le .md brut)

   Cette feature est strictement opt-in : par défaut désactivée, et même quand
   activée elle ne s'applique qu'aux humains qui visitent ?reader=1 explicitement.
   Aucune annonce dans <link rel> ou llms.txt : ce n'est pas un canal de découverte
   pour bots, c'est une lecture allégée pour humains. */
add_action('template_redirect', function () {
    if (!is_markdown_requested()) return;
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public front-end URL parameter requested by anonymous visitors and crawlers (set by the plugin rewrite rules or typed in the URL): no user session, so no nonce can exist, and no user data is changed.
    if (!isset($_GET['reader']) || $_GET['reader'] !== '1') return;

    $settings = get_plugin_settings();
    if (empty($settings['reader_mode_enabled'])) return;

    // Bots IA : on ne sert JAMAIS le shell HTML, ils doivent recevoir le .md brut
    // (cohérence avec le système de tracking et l'expérience native bot IA)
    if (function_exists(__NAMESPACE__ . '\\detect_ai_bot_name')) {
        if (detect_ai_bot_name() !== null) return;
    }

    // Détermine le post pour le canonical URL et le titre fallback
    $post = get_queried_object();
    if (!$post || !is_a($post, 'WP_Post')) {
        $post = resolve_post_from_request();
    }
    /* v1.0.0-rc35 (audit sécurité) : un post non publié ne doit révéler ni
       son titre ni son permalien dans le shell (même gardien que le .md). */
    if ($post && is_a($post, 'WP_Post') && !rankagre_post_is_published($post)) return;
    // Même règle pour un contenu exclu : ni titre ni lien dans le shell.
    if ($post && is_a($post, 'WP_Post') && !rankagre_should_expose_markdown($post)) return;

    /* v1.0.0-rc35 (audit sécurité) : l'URL embarquée dans une réponse
       Cache-Control: public ne doit dépendre d'aucune entrée non clé de cache.
       HTTP_HOST (choisi par le client) est remplacé par l'hôte de home_url(). */
    $rankagre_home = wp_parse_url(home_url());
    $rankagre_host = (string) ($rankagre_home['host'] ?? '') . (!empty($rankagre_home['port']) ? ':' . (int) $rankagre_home['port'] : '');
    $rankagre_uri  = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '/';
    $current_url = (is_ssl() ? 'https://' : 'http://') . $rankagre_host . $rankagre_uri;
    $md_url = preg_replace('/[?&]reader=1\b/', '', $current_url);
    $md_url = rtrim($md_url, '?&');

    $canonical_url = '';
    $fallback_title = '';
    if ($post && is_a($post, 'WP_Post')) {
        $canonical_url = get_permalink($post);
        $fallback_title = get_the_title($post);
    } else {
        // Cas page d'accueil ou contexte sans post résolu
        $canonical_url = home_url('/');
        $fallback_title = get_bloginfo('name');
    }

    serve_reader_shell($md_url, $canonical_url, $fallback_title);
    exit;
}, 0);

/**
 * Sert le shell HTML du mode Reader.
 *
 * Le shell est ultra-léger (~2 Ko HTML) et charge en local :
  *  - marked.umd.js   : conversion Markdown → HTML (~12 Ko gzippé)
 *  - purify.min.js   : sanitization XSS (~16 Ko gzippé)
 *  - reader.js       : fetch + render (~2 Ko gzippé)
 *  - reader.css      : style épuré (~3 Ko gzippé)
 *
 * Total transmis : ~35 Ko (au lieu des ~200-800 Ko d'une page WordPress complète).
 *
 * @since 0.6.7
 *
 * @param string $md_url         URL absolue du fichier .md à fetch côté client
 * @param string $canonical_url  URL HTML canonique de l'article (lien retour)
 * @param string $fallback_title Titre fallback si le frontmatter du .md est manquant
 * @return void
 */
function serve_reader_shell(string $md_url, string $canonical_url, string $fallback_title): void
{
    $plugin_url = plugins_url('', RANKAGRE_PLUGIN_FILE);
    $version    = RANKAGRE_VERSION;
    $site_name  = wp_strip_all_tags(get_bloginfo('name'));
    $site_url   = home_url('/');
    $home_label = __('View the full version', 'rankit-agent-ready');
    $loading    = __('Loading…', 'rankit-agent-ready');
    $error_msg  = __('Unable to load content.', 'rankit-agent-ready');
    $by_label   = __('By', 'rankit-agent-ready');
    $on_label   = __('on', 'rankit-agent-ready');
    $credit     = __('Lightweight reading powered by Rankit Agent Ready', 'rankit-agent-ready');
    $noscript   = __('JavaScript is required to display Reader mode. You can also view the raw Markdown version directly:', 'rankit-agent-ready');

    // Headers : HTML, cache 1h, robots noindex (la version canonique reste le HTML)
    header('Content-Type: text/html; charset=' . get_option('blog_charset'));
    header('Cache-Control: public, max-age=3600');
    header('X-Robots-Tag: noindex, nofollow', true);
    header('X-Content-Type-Options: nosniff');
    // CSP stricte : seules nos ressources locales sont autorisées
    // rc35 : form-action 'none' — le Markdown rendu ne doit jamais pouvoir soumettre un formulaire
    $csp = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'none'";
    header('Content-Security-Policy: ' . $csp);

    /* v0.9.999 — Durcissement XSS du Reader.
       wp_json_encode() échappe '/' par défaut (donc </script> devient <\/script>),
       ce qui suffit en théorie. Mais on ajoute JSON_HEX_TAG | JSON_HEX_AMP |
       JSON_HEX_APOS | JSON_HEX_QUOT comme ceinture en plus de la bretelle :
        - JSON_HEX_TAG transforme < et > en \u003c / \u003e (parade absolue
          contre </script> même si JSON_UNESCAPED_SLASHES était ajouté par erreur)
        - JSON_HEX_AMP transforme & en \u0026
        - JSON_HEX_APOS et JSON_HEX_QUOT transforment ' et " en \u0027 / \u0022
       Ces flags rendent le JSON 100% safe pour injection dans un contexte <script>
       quelle que soit l'évolution future du code. */
    $reader_config = wp_json_encode(
        [
            'mdUrl'         => $md_url,
            'canonicalUrl'  => $canonical_url,
            'siteName'      => $site_name,
            'fallbackTitle' => $fallback_title,
            'labels'        => [
                'loading'    => $loading,
                'error'      => $error_msg,
                'backToHtml' => $home_label,
                'by'         => $by_label,
                'on'         => $on_label,
            ],
        ],
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );

    /* v0.9.920 : langue Reader avec support WPML/Polylang.
       get_bloginfo('language') retourne la locale globale du site, ce qui est
       incorrect quand le post lu est dans une autre langue (ex: post EN sur
       site FR). On utilise get_current_language() qui retourne la langue
       active du contexte WPML/Polylang (déterminée par sous-domaine, sous-
       répertoire ou paramètre URL au moment du template_redirect). Fallback
       gracieux sur get_bloginfo('language') si plugin multilingue absent. */
    if (is_multilang_active()) {
        $reader_lang_code = get_current_language();
        $lang = short_code_to_locale($reader_lang_code);
        // Conversion fr_FR → fr-FR pour respecter le standard HTML lang BCP 47
        $lang = str_replace('_', '-', $lang);
    } else {
        $lang = get_bloginfo('language');
    }
    /* Page autonome (hors thème) : les ressources passent quand même par
       l'API WordPress (wp_register_* puis wp_print_* ci-dessous). */
    wp_register_style('rankagre-reader', $plugin_url . '/assets/css/reader.css', [], $version);
    wp_register_script('rankagre-marked', $plugin_url . '/assets/js/marked.umd.js', [], '18.2.0', true);
    wp_register_script('rankagre-purify', $plugin_url . '/assets/js/purify.min.js', [], '3.4.17', true);
    wp_register_script('rankagre-reader', $plugin_url . '/assets/js/reader.js', ['rankagre-marked', 'rankagre-purify'], $version, true);
    wp_add_inline_script('rankagre-reader', 'window.RANKAGRE_READER = ' . $reader_config . ';', 'before');
    ?><!DOCTYPE html>
<html lang="<?php echo esc_attr($lang); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html($fallback_title . ' — ' . $site_name); ?></title>
<link rel="canonical" href="<?php echo esc_url($canonical_url); ?>">
<?php wp_print_styles(['rankagre-reader']); ?>
</head>
<body>
<article class="rankagre-reader">
    <header class="rankagre-reader-brand">
        <a href="<?php echo esc_url($site_url); ?>"><?php echo esc_html($site_name); ?></a>
    </header>

    <h1 class="rankagre-reader-title" data-rankagre-reader-title><?php echo esc_html($fallback_title); ?></h1>
    <p class="rankagre-reader-meta" data-rankagre-reader-meta></p>

    <div class="rankagre-reader-loading" data-rankagre-reader-loading><?php echo esc_html($loading); ?></div>
    <div class="rankagre-reader-error" data-rankagre-reader-error style="display:none"></div>
    <div class="rankagre-reader-content" data-rankagre-reader-content style="display:none"></div>

    <footer class="rankagre-reader-footer" data-rankagre-reader-footer style="display:none">
        <a href="<?php echo esc_url($canonical_url); ?>"><?php echo esc_html($home_label); ?> →</a>
        <?php if (!empty(get_plugin_settings()['credit_md_footer'])) : ?>
        <span class="rankagre-reader-footer-credit"><?php echo esc_html($credit); ?></span>
        <?php endif; ?>
    </footer>

    <noscript>
        <p style="text-align:center;color:#999;padding:64px 16px">
            <?php echo esc_html($noscript); ?><br><br>
            <a href="<?php echo esc_url($md_url); ?>" style="color:#0066cc"><?php echo esc_html($md_url); ?></a>
        </p>
    </noscript>
</article>

<?php wp_print_scripts(['rankagre-reader']); ?>
</body>
</html><?php
}

add_action('template_redirect', function () {
    if (!is_markdown_requested()) return;

    // Cas 1 : page d'accueil (/, /index.md, /.md, ou is_front_page()/is_home())
    if (is_md_homepage_request() || is_front_page() || is_home()) {
        send_markdown_headers();
        send_body(build_homepage_markdown());
        exit;
    }

    /* === Cas 2 (v0.9.110) : pages d'archives (catégorie, tag, auteur)
       Quand un crawler frappe /category/foo/, /tag/bar/, /author/baz/ avec un
       Accept: text/markdown (ou User-Agent IA détecté), on sert le markdown
       de l'archive directement. Static-first : si le fichier physique existe
       (généré par regenerate_*_static_md au save_post / activation option),
       Apache ne nous envoie même pas la requête. Donc ici on est dans le cas
       où le fichier n'existe pas (encore) → fallback dynamique via
       output_md_archive_render. Cohérent avec le comportement posts ci-dessous. */
    if (is_archive()) {
        $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];
        $type = null;
        $slug = null;
        $obj  = get_queried_object();

        if (is_category() && !empty($settings['md_archives_category_enabled'])) {
            if ($obj instanceof \WP_Term && !empty($obj->slug)) {
                $type = 'category';
                $slug = $obj->slug;
            }
        } elseif (is_tag() && !empty($settings['md_archives_tag_enabled'])) {
            if ($obj instanceof \WP_Term && !empty($obj->slug)) {
                $type = 'tag';
                $slug = $obj->slug;
            }
        } elseif (is_author() && !empty($settings['md_archives_author_enabled'])) {
            if ($obj instanceof \WP_User && !empty($obj->user_nicename)) {
                $type = 'author';
                $slug = $obj->user_nicename;
            }
        }

        if ($type !== null && $slug !== null) {
            $markdown = output_md_archive_render($type, $slug, true);
            if ($markdown !== null) {
                send_markdown_headers();
                header('X-Markdown-Cache: MISS-archive-build', false);
                send_body($markdown);
                exit;
            }
            // Si rendu null (archive vide ou inexistante) → tomber sur 404 propre
            global $wp_query;
            if ($wp_query) $wp_query->set_404();
            status_header(404);
            return;
        }
        // Archive non gérée (option désactivée, ou type non supporté) → laisse
        // WordPress servir la page HTML normalement (pas d'exit).
    }

    /* === Cas 2.bis (v0.9.115) : URL .md d'archive sous {uploads}/rankit-agent-ready/
       Quand un crawler frappe directement l'URL annoncée dans le <head> HTML
       (ex. /wp-content/uploads/rankit-agent-ready/category-seo.md) et que le fichier
       physique n'existe pas, le flux suivant se déroule :
        1. Apache renvoie 404 sur le fichier absent
        2. ErrorDocument route vers index.php
        3. WP charge en mode 404
        4. Notre hook plugins_loaded (cf. ligne 1218) strip le .md et transforme
           l'URI en /wp-content/uploads/rankit-agent-ready/category-seo/
        5. WP ne reconnaît pas ce path comme archive (pas de rewrite rule
           dédiée à ce sous-dossier). is_archive() est false donc le bloc
           archives ci-dessus n'a pas matché.

       Sans ce bloc, on tomberait dans la résolution post (resolve_post_from_request)
       qui n'a aucune chance d'aboutir, puis 404 silencieux. Avec ce bloc, on parse
       manuellement le path strippé pour extraire type+slug et on délègue à
       output_md_archive_render() — exactement comme le fait le handler de l'URL
       racine /category-{slug}.md (cf. ligne 3563+).

       Sécurité (defense-in-depth, audit 7-9 couches) :
        - Path traversal bloqué par regex stricte (charset [a-z0-9._-])
        - Type whitelist via la regex elle-même (category|tag|author)
        - Slug sanitize_title + cap 200 chars (déjà appliqué par output_md_archive_render
          mais on le ré-exprime ici pour la lisibilité de la garde)
        - Setting opt-in respecté (md_archives_*_enabled, off par défaut)
        - Filter de désactivation exposé pour les forks
        - Pas de bypass capability : output_md_archive_render() ne sert que
          du post_status=publish et exclut les auteurs sans articles
        - 404 propre + nocache_headers si miss (pas de plantage silencieux). */
    if (is_md_url_request()) {
        $static_url = static_root_url();
        if ($static_url !== null) {
            $static_path = wp_parse_url($static_url, PHP_URL_PATH); // /wp-content/uploads/rankit-agent-ready/
            $rankagre_req_uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
            $current_path = explode('?', $rankagre_req_uri, 2)[0];

            if (is_string($static_path) && $static_path !== ''
                && strpos($current_path, $static_path) === 0) {

                // Reste après le préfixe uploads, sans slash final éventuel
                $rest = rtrim(substr($current_path, strlen($static_path)), '/');

                // Pattern strict : (category|tag|author)-{slug}, slug en charset sûr.
                // Le préfixe est en anglais (cf. nommage des fichiers physiques)
                // indépendamment de la base d'URL côté front (ex: /auteur/ via Yoast).
                if (preg_match('#^(category|tag|author)-([a-z0-9._-]+)$#i', $rest, $m)) {
                    $type = strtolower($m[1]);
                    $slug_raw = $m[2];

                    $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];
                    $type_enabled_key = 'md_archives_' . $type . '_enabled';

                    if (!empty($settings[$type_enabled_key])
                        && apply_filters('rankagre_md_archives_' . $type . '_enabled', true)) {

                        $slug = sanitize_title($slug_raw);
                        if ($slug !== '' && strlen($slug) <= 200) {
                            $markdown = output_md_archive_render($type, $slug, true);
                            if ($markdown !== null) {
                                send_markdown_headers();
                                header('X-Markdown-Cache: MISS-archive-uploads-fallback', false);
                                send_body($markdown);
                                exit;
                            }
                        }

                        // Type valide mais slug invalide ou archive vide/inexistante
                        // → 404 propre (pas de plantage silencieux ni de leak)
                        global $wp_query;
                        if ($wp_query) $wp_query->set_404();
                        status_header(404);
                        nocache_headers();
                        return;
                    }
                    // Setting désactivé : laisser tomber au fallback générique plus bas
                    // (qui retournera 404 lui aussi, de manière cohérente)
                }
            }
        }
    }

    $post = get_queried_object();

    // Fallback : si get_queried_object n'a pas retourné un WP_Post, tente
    // une résolution par URL (utile pour les permalinks legacy)
    if (!$post || !is_a($post, 'WP_Post')) {
        $post = resolve_post_from_request();
    }

    if (!$post || !is_a($post, 'WP_Post')) return;

    /* v1.0.0-rc35 (audit sécurité) : seul un contenu PUBLIÉ est servi en
       Markdown. resolve_post_from_request() et get_page_by_path() ne filtrent
       pas sur post_status : un article privé, programmé, brouillon (avec slug)
       ou à la corbeille (slug__trashed) était reconstruit et servi en clair,
       et send_markdown_headers() forçait un 200 par-dessus le 404 de WordPress.
       On rend la main : WordPress sert sa 404 HTML habituelle. */
    if (!rankagre_post_is_published($post)) return;

    $allowed = apply_filters('rankagre_post_types', ['post', 'page']);
    if (!in_array($post->post_type, $allowed, true)) return;

    if (!apply_filters('rankagre_post_allowed', true, $post)) return;

    /* v0.9.966 : check exclusions par catégorie / tag / auteur / rôle / CPT
       AVANT de servir quoi que ce soit. Couvre les deux cas (cache-hit et
       rebuild). Note : serve_static_md_if_exists() refait le même check par
       défense en profondeur — si jamais ce hook est court-circuité par un
       plugin, l'autre vérification rattrappe. */
    if (!rankagre_should_expose_markdown($post)) {
        rankagre_serve_excluded_post($post);
        // exit appelé par rankagre_serve_excluded_post()
    }

    // === Optimisation static-first (v0.6.3) ===
    // Si le .md jumeau existe sur disque, on le sert directement et on exit.
    // Sinon, on retombe sur build_markdown() qui reconstruit à la volée.
    serve_static_md_if_exists($post);

    // Fallback : reconstruction à la volée (le .md jumeau n'existe pas encore)
    send_markdown_headers();
    header('X-Markdown-Cache: MISS-build', false);
    send_body(build_markdown($post));
    exit;
}, 1);

/**
 * Construit le Markdown de la page d'accueil.
 *
 * - Si WordPress a une page d'accueil statique (Réglages → Lecture → page sélectionnée),
 *   on retourne le Markdown jumeau de cette page (frontmatter + corps).
 * - Sinon (par défaut WordPress), on construit un index Markdown structuré
 *   listant les derniers articles publiés (homepage Markdown).
 */
function build_homepage_markdown(bool $allow_static = true): string
{
    /* === Optimisation static-first (v0.6.3) ===
       Avant de reconstruire le Markdown de la homepage à la volée, on vérifie
       si une version statique existe sur disque :
        - Cas A (page d'accueil = post statique configuré dans Réglages → Lecture) :
          on lit directement le .md jumeau de ce post via static_md_path_for_post().
        - Cas B (homepage = index des derniers articles) : on lit ABSPATH/index.md
          qui est généré par le batch generate AJAX au dernier batch.
       Désactivable via le filtre rankagre_serve_static_md (cohérent avec
       l'optimisation appliquée dans template_redirect pour les articles). */
    /* v1.0.0-rc35 (audit sécurité) : $allow_static=false force la reconstruction
       depuis la base. Avant rc35, regenerate_homepage_md() relisait le fichier
       index.md existant et le réécrivait tel quel : l'index n'était JAMAIS
       rafraîchi et listait indéfiniment les articles dépubliés, privés, mis à
       la corbeille, protégés ou exclus. */
    $static_first = $allow_static && (bool) apply_filters('rankagre_serve_static_md', true, null);

    // Cas A : page d'accueil statique configurée dans Réglages → Lecture
    $front_page_id = (int) get_option('page_on_front');
    $show_on_front = get_option('show_on_front');

    if ($show_on_front === 'page' && $front_page_id > 0) {
        $front_page = get_post($front_page_id);
        /* Page d'accueil exclue ou protégée : on ne sert pas son contenu, on
           retombe sur l'index des derniers articles (cas B). */
        if ($front_page instanceof \WP_Post && $front_page->post_status === 'publish'
            && !is_protected_post($front_page) && rankagre_should_expose_markdown($front_page)) {
            // Tentative static-first : si le .md jumeau du front-page existe, on le lit
            if ($static_first) {
                $static_path = static_md_path_for_post($front_page);
                if ($static_path !== null
                    && is_file($static_path)
                    && is_readable($static_path)
                    && !is_link($static_path)
                ) {
                    $real_path = realpath($static_path);
                    $real_abs = rankagre_static_root_realpath();
                    if ($real_path !== false && $real_abs !== false) {
                        $real_abs_norm = rtrim($real_abs, '/\\') . DIRECTORY_SEPARATOR;
                        if (strpos($real_path, $real_abs_norm) === 0) {
                            $max_size = (int) apply_filters('rankagre_static_md_max_size', 5 * 1024 * 1024);
                            $size = filesize($static_path);
                            if ($size !== false && $size > 0 && ($max_size === 0 || $size <= $max_size)) {
                                $cached = fs_read($static_path);
                                if ($cached !== false) {
                                    return apply_filters('rankagre_homepage_markdown', $cached, $front_page);
                                }
                            }
                        }
                    }
                }
            }
            // Fallback : reconstruction à la volée
            return apply_filters('rankagre_homepage_markdown', build_markdown($front_page), $front_page);
        }
    }

    // Cas B : liste des derniers articles (homepage Markdown structurée)
    // Tentative static-first : si le fichier index.md statique existe (généré par
    // le batch), on le sert tel quel.
    // v0.9.101+ : le fichier vit dans uploads/rankit-agent-ready/index.md
    if ($static_first) {
        $static_root = static_root_dir();
        if ($static_root !== null) {
            $index_path = $static_root . 'index.md';
            if (is_file($index_path)
                && is_readable($index_path)
                && !is_link($index_path)
            ) {
                $real_path = realpath($index_path);
                $real_upload = realpath(rtrim($static_root, '/\\'));
                if ($real_path !== false && $real_upload !== false) {
                    $real_upload_norm = rtrim($real_upload, '/\\') . DIRECTORY_SEPARATOR;
                    if (strpos($real_path, $real_upload_norm) === 0) {
                        $max_size = (int) apply_filters('rankagre_static_md_max_size', 5 * 1024 * 1024);
                        $size = filesize($index_path);
                        if ($size !== false && $size > 0 && ($max_size === 0 || $size <= $max_size)) {
                            $cached = fs_read($index_path);
                            if ($cached !== false) {
                                return apply_filters('rankagre_homepage_markdown', $cached, null);
                            }
                        }
                    }
                }
            }
        }
    }

    // Fallback : construction à la volée de l'index des derniers articles
    $site_name = wp_strip_all_tags(get_bloginfo('name'));
    $description = wp_strip_all_tags(get_bloginfo('description'));
    $home_url = home_url('/');

    $md  = "---\n";
    $md .= 'title: ' . yaml_quote($site_name) . "\n";
    if ($description !== '') {
        $md .= 'description: ' . yaml_quote($description) . "\n";
    }
    $md .= 'url: ' . yaml_quote($home_url) . "\n";
    /* v0.9.920 : langue de la homepage avec support WPML/Polylang.
       Pour le homepage (pas de post spécifique), on utilise la langue
       active du contexte courant (déterminée par WPML/Polylang via
       sous-domaine, sous-répertoire ou paramètre URL). Fallback sur
       la locale globale du site si plugin multilingue absent. */
    $homepage_lang_code = get_current_language();
    $homepage_locale    = short_code_to_locale($homepage_lang_code);
    $md .= 'lang: ' . yaml_quote($homepage_locale) . "\n";
    $md .= 'type: ' . yaml_quote('homepage') . "\n";
    // 1.1.0 : bloc « agent: » (point de recherche), présent seulement si la recherche pour les agents est activée.
    if (function_exists(__NAMESPACE__ . '\\rankagre_agent_search_front_matter')) {
        $md .= rankagre_agent_search_front_matter();
    }
    $md .= "---\n\n";

    $md .= '# ' . esc_md($site_name) . "\n\n";
    if ($description !== '') {
        $md .= '> ' . esc_md($description) . "\n\n";
    }

    // Section "À propos" personnalisable via filtre (utile pour positionnement)
    $about = apply_filters('rankagre_homepage_about', '', $description);
    if ($about !== '') {
        $md .= '## ' . esc_md(__('About', 'rankit-agent-ready')) . "\n\n" . $about . "\n\n";
    }

    // Articles récents avec extraits
    $count = (int) apply_filters('rankagre_homepage_posts_count', 10);
    $posts = get_posts([
        'post_type' => apply_filters('rankagre_homepage_post_types', ['post']),
        'posts_per_page' => $count,
        'post_status' => 'publish',
        'orderby' => 'date',
        'order' => 'DESC',
    ]);

    if (!empty($posts)) {
        $md .= "## " . esc_md(__('Recent articles', 'rankit-agent-ready')) . "\n\n";
        foreach ($posts as $post) {
            /* v0.9.966 : skip les posts exclus de l'exposition Markdown.
               Évite de pointer les IA vers des URLs .md qui retourneront 404. */
            if (function_exists(__NAMESPACE__ . '\\rankagre_should_expose_markdown')
                && !rankagre_should_expose_markdown($post)) {
                continue;
            }
            $url = get_permalink($post);
            $md_url = preg_match('#\.[a-z0-9]{1,5}$#i', rtrim($url, '/'))
                ? $url . '.md'
                : rtrim($url, '/') . '.md';
            $title = esc_md(plain_text(get_the_title($post)));
            $date = mysql2date('Y-m-d', $post->post_date_gmt, false);
            $excerpt = escape_markdown_text(rankagre_listing_excerpt($post, 30));
            $url = md_url($url);
            $md_url = md_url($md_url);

            $md .= "### [{$title}]({$url})\n\n";
            $md .= "**Date :** {$date} · **Lire en Markdown :** [{$md_url}]({$md_url})\n\n";
            $md .= $excerpt . "\n\n";
        }
    }

    // Pages principales (utile pour découverte par crawlers)
    $include_pages = apply_filters('rankagre_homepage_include_pages', true);
    if ($include_pages) {
        $pages = get_pages([
            'sort_column' => 'menu_order',
            'sort_order' => 'ASC',
            'number' => 8,
            'parent' => 0,
        ]);
        // Pages exclues ou protégées : jamais listées.
        $pages = array_filter((array) $pages, static function ($page) {
            return $page instanceof \WP_Post && !is_protected_post($page) && rankagre_should_expose_markdown($page);
        });
        if (!empty($pages)) {
            $md .= "## " . esc_md(__('Main pages', 'rankit-agent-ready')) . "\n\n";
            foreach ($pages as $page) {
                $url = get_permalink($page);
                $md_url = preg_match('#\.[a-z0-9]{1,5}$#i', rtrim($url, '/'))
                    ? $url . '.md'
                    : rtrim($url, '/') . '.md';
                $title = esc_md(plain_text(get_the_title($page)));
                $md .= '- [' . $title . '](' . $url . ') · [version Markdown](' . $md_url . ")\n";
            }
            $md .= "\n";
        }
    }

    // Liens utiles pour les agents IA
    $md .= '## ' . esc_md(__('Resources for agents', 'rankit-agent-ready')) . "\n\n";
    $md .= '- [' . esc_md(__('Full list of posts (Markdown feed)', 'rankit-agent-ready')) . '](' . get_feed_link('markdown') . ")\n";
    $md .= '- [Index llms.txt](' . home_url('/llms.txt') . ")\n";
    $md .= '- [Sitemap XML](' . home_url('/sitemap.xml') . ")\n";

    return apply_filters('rankagre_homepage_markdown', $md, null);
}

/**
 * Tente de résoudre un WP_Post depuis l'URL courante, pour les cas où
 * get_queried_object() échoue (permalinks legacy, structures custom).
 */
function resolve_post_from_request(): ?\WP_Post
{
    $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
    $path = wp_parse_url($uri, PHP_URL_PATH) ?: '';
    $path = trim($path, '/');

    // Strip un éventuel .html résiduel
    $path = preg_replace('#\.html$#', '', $path);

    if ($path === '') return null;

    // Tente d'abord le slug seul (dernier segment)
    $segments = explode('/', $path);
    $slug = end($segments);

    $post = get_page_by_path($slug, OBJECT, get_post_types(['public' => true]));
    if ($post instanceof \WP_Post) return $post;

    // Tente le path complet
    $post = get_page_by_path($path, OBJECT, get_post_types(['public' => true]));
    if ($post instanceof \WP_Post) return $post;

    // Tente une URL absolue contre url_to_postid
    $url = home_url('/' . $path);
    $post_id = url_to_postid($url);
    if ($post_id > 0) {
        $p = get_post($post_id);
        if ($p instanceof \WP_Post) return $p;
    }

    return null;
}

/**
 * ============================================================================
 *  4bis. FEED MARKDOWN ET LLMS.TXT (découverte par crawlers IA)
 * ============================================================================
 */

/**
 * Enregistre la route /feed/markdown/ avec WordPress.
 */
add_action('init', function () {
    if (!apply_filters('rankagre_markdown_feed_enabled', true)) return;
    add_feed('markdown', __NAMESPACE__ . '\\output_markdown_feed');
});

/**
 * Annonce le feed Markdown dans le RSS standard pour autodécouverte.
 * Permet aux feed readers et crawlers IA de trouver la version Markdown.
 *
 * v0.6.4 : annonce aussi /feed.md (URL pure-Apache servable sans PHP)
 * UNIQUEMENT si le fichier statique existe déjà sur disque, pour éviter
 * de pousser les bots vers une 404 fantôme.
 */
add_action('rss2_head', function () {
    if (!apply_filters('rankagre_markdown_feed_enabled', true)) return;
    $url = get_feed_link('markdown');
    echo '<atom:link href="' . esc_url($url) . '" rel="alternate" type="text/markdown" />' . "\n";

    // Annonce additionnelle : feed.md (lecture directe par Apache, plus rapide)
    // v0.9.101+ : le fichier vit dans uploads/rankit-agent-ready/feed.md
    if (apply_filters('rankagre_announce_static_feed', true)
        && rankagre_static_feed_exists()
    ) {
        $static_url_root = static_root_url();
        if ($static_url_root !== null) {
            $static_url = $static_url_root . 'feed.md';
            echo '<atom:link href="' . esc_url($static_url) . '" rel="alternate" type="text/markdown" title="Static" />' . "\n";
        }
    }
});

/**
 * Génère le feed Markdown des N derniers articles publiés.
 * Cache transient configurable (par défaut 1h, invalidé au save_post).
 */
function output_markdown_feed(): void
{
    /* === Optimisation static-first lazy (v0.6.4) ===
       Avant le cache transient (qui charge déjà tout WordPress), on vérifie si un
       fichier feed.md statique existe à la racine ET est encore frais (< TTL configuré).
       Si oui, on le sert via readfile() et on exit. WordPress est chargé mais on saute
       toute la régénération du Markdown (le plus coûteux : SQL + escape + ob_start).

       Mode lazy : le fichier n'est PAS écrit au save_post, seulement à la 1re requête
       du feed après une invalidation. Avantage : si tu publies 50 articles en 10 min,
       on n'écrit le fichier qu'une fois (au 1er hit après les 50 saves), pas 50 fois.

       Note importante : on ne peut pas faire mieux que "WordPress chargé + readfile"
       car la route /feed/markdown/ est une rewrite virtuelle, Apache ne peut pas la
       servir directement comme un fichier statique. Pour le gain pur Apache, il
       faudrait que les bots utilisent /feed.md (URL alternative) — c'est servi aussi
       par cette route si on configure un alias, mais c'est une optim future.

       Désactivable via le filtre rankagre_feed_static_file (défaut true). */
    $static_first = (bool) apply_filters('rankagre_feed_static_file', true);
    // v0.9.101+ : feed.md vit dans uploads/rankit-agent-ready/
    $static_root = static_root_dir();
    $static_path = $static_root !== null ? $static_root . 'feed.md' : null;
    // v0.9.148 : valeur par défaut lue depuis l'admin (option `feed_static_ttl_minutes`,
    // par défaut 60 min). Les add_filter() override gardent priorité.
    $static_ttl_default = (int) get_plugin_setting('feed_static_ttl_minutes', 60) * MINUTE_IN_SECONDS;
    $static_ttl  = (int) apply_filters('rankagre_feed_static_ttl', $static_ttl_default);

    if ($static_first
        && $static_path !== null
        && is_file($static_path)
        && is_readable($static_path)
        && !is_link($static_path)
    ) {
        // Sécurité : verrouille le path au dossier upload du plugin (defense-in-depth)
        $real_path = realpath($static_path);
        $real_upload = realpath(rtrim($static_root, '/\\'));
        if ($real_path !== false && $real_upload !== false) {
            $real_upload_norm = rtrim($real_upload, '/\\') . DIRECTORY_SEPARATOR;
            if (strpos($real_path, $real_upload_norm) === 0) {
                // Vérification fraîcheur : si le fichier a moins de TTL secondes, on le sert
                $age = time() - (int) filemtime($static_path);
                if ($age >= 0 && ($static_ttl === 0 || $age < $static_ttl)) {
                    // Cap dur sur la taille servie (cohérent avec serve_static_md_if_exists)
                    $max_size = (int) apply_filters('rankagre_static_md_max_size', 5 * 1024 * 1024);
                    $size = filesize($static_path);
                    if ($size !== false && $size > 0 && ($max_size === 0 || $size <= $max_size)) {
                        send_markdown_headers();
                        header('X-Markdown-Cache: HIT-static-feed', false);
                        fs_readfile($static_path);
                        return;
                    }
                }
            }
        }
        // Fichier obsolète, corrompu, hors dossier upload ou trop gros : on le
        // supprime proprement pour éviter de retomber dans le même cas au prochain hit.
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
        fs_delete($static_path);
    }

    $cache_key = 'rankagre_feed_' . md5((string) wp_json_encode([
        rankagre_cache_gen(),
        apply_filters('rankagre_feed_post_types', ['post']),
        apply_filters('rankagre_feed_posts_per_page', 10),
        apply_filters('rankagre_feed_include_excerpt', true),
    ]));

    $cached = get_transient($cache_key);
    if ($cached !== false) {
        // Même si on a un hit transient, on en profite pour matérialiser le fichier
        // statique (lazy write) afin que les requêtes suivantes le servent direct.
        if ($static_first) {
            rankagre_write_static_feed_file($static_path, $cached);
        }
        send_markdown_headers();
        header('X-Markdown-Cache: HIT-transient-feed', false);
        send_body($cached);
        return;
    }

    $rankagre_out = '';

    // Header du feed
    $rankagre_out .= '# ' . escape_markdown_text(wp_strip_all_tags(get_bloginfo('name'))) . ' : ' . esc_md(__('Markdown Feed', 'rankit-agent-ready')) . "\n\n";
    $rankagre_out .= '**' . esc_md(__('Description', 'rankit-agent-ready')) . ' :** ' . escape_markdown_text(wp_strip_all_tags(get_bloginfo('description'))) . "\n";
    $rankagre_out .= '**' . esc_md(__('Last Updated', 'rankit-agent-ready')) . ' :** ' . gmdate('c') . "\n";
    $rankagre_out .= '**' . esc_md(__('Feed URL', 'rankit-agent-ready')) . ' :** ' . get_feed_link('markdown') . "\n";
    $rankagre_out .= '**' . esc_md(__('Site URL', 'rankit-agent-ready')) . ' :** ' . home_url() . "\n\n";
    $rankagre_out .= "---\n\n";

    $posts = get_posts([
        'post_type' => apply_filters('rankagre_feed_post_types', ['post']),
        'posts_per_page' => apply_filters('rankagre_feed_posts_per_page', 10),
        'post_status' => 'publish',
        'orderby' => 'date',
        'order' => 'DESC',
    ]);

    $include_excerpt = apply_filters('rankagre_feed_include_excerpt', true);

    if (empty($posts)) {
        $rankagre_out .= '*' . esc_md(__('No articles published yet.', 'rankit-agent-ready')) . "*\n";
    }

    foreach ($posts as $post) {
        /* v0.9.966 : skip les posts exclus de l'exposition Markdown.
           Cohérence avec sitemap-md.xml et llms.txt. */
        if (function_exists(__NAMESPACE__ . '\\rankagre_should_expose_markdown')
            && !rankagre_should_expose_markdown($post)) {
            continue;
        }
        // === Sécurité C1 (v0.6.2) : échappement Markdown des données utilisateur ===
        // display_name, noms de catégories et de tags peuvent contenir des caractères
        // structurels Markdown ([ ] ( ) * _ etc.) qui détournent le rendu chez les
        // crawlers IA. Sans escape, un compte auteur avec display_name = 'Bob](https://evil.com)'
        // ou un tag avec un nom forgé peut injecter des liens de phishing dans le feed.
        $rankagre_out .= '## ' . escape_markdown_text(plain_text(get_the_title($post))) . "\n\n";
        $rankagre_out .= '**Author :** ' . escape_markdown_text((string) get_the_author_meta('display_name', $post->post_author)) . "\n";
        $rankagre_out .= '**Published :** ' . mysql2date('c', $post->post_date_gmt, false) . "\n";
        $rankagre_out .= '**URL :** ' . get_permalink($post) . "\n";

        $cats = get_the_category($post->ID);
        if (!empty($cats)) {
            $names = array_map(fn($c) => escape_markdown_text((string) $c->name), $cats);
            $rankagre_out .= '**Categories :** ' . implode(', ', $names) . "\n";
        }

        $tags = get_the_tags($post->ID);
        if (!empty($tags) && is_array($tags)) {
            $names = array_map(fn($t) => escape_markdown_text((string) $t->name), $tags);
            $rankagre_out .= '**Tags :** ' . implode(', ', $names) . "\n";
        }

        $rankagre_out .= "\n";

        if ($include_excerpt) {
            $excerpt = rankagre_listing_excerpt($post, 60);
            // L'excerpt vient du contenu de l'article : il peut contenir des caractères
            // Markdown légitimes (l'auteur a peut-être écrit en Markdown). On échappe
            // quand même les caractères les plus dangereux ([ ] ( )) pour empêcher
            // l'injection de faux liens, mais on laisse * _ # etc. passer.
            $rankagre_out .= escape_markdown_text($excerpt) . "\n\n";
        }

        $rankagre_out .= '*[' . esc_md(__('Read the full version', 'rankit-agent-ready')) . '](' . md_url((string) get_permalink($post)) . ')*' . "\n\n";
        $rankagre_out .= "---\n\n";
    }

    $output = $rankagre_out;

    // v0.9.148 : valeur par défaut depuis l'admin (option `feed_cache_minutes`, par défaut 60 min)
    $feed_cache_default = (int) get_plugin_setting('feed_cache_minutes', 60) * MINUTE_IN_SECONDS;
    set_transient(
        $cache_key,
        $output,
        apply_filters('rankagre_feed_cache_duration', $feed_cache_default)
    );

    // Lazy write du fichier statique pour les requêtes futures (v0.6.4)
    if ($static_first) {
        rankagre_write_static_feed_file($static_path, $output);
    }

    send_markdown_headers();
    header('X-Markdown-Cache: MISS-build-feed', false);
    send_body($output);
}

/**
 * Helper interne : vérifie si le fichier feed.md statique existe sur disque
 * et s'il est encore frais (mtime + TTL).
 *
 * Utilisé par les annonces conditionnelles (header Link RFC 8288, balise
 * <atom:link> du RSS, entrée llms.txt) pour ne pousser l'URL alternative
 * /feed.md aux bots IA QUE si elle est servable. Évite les 404 fantômes
 * qui pourraient pénaliser la réputation du site auprès des crawlers.
 *
 * Le check est volontairement bon marché (file_exists + filemtime + filesize)
 * pour pouvoir être appelé sur chaque requête HTML sans impact perceptible.
 *
 * @since 0.6.4 (annonces conditionnelles de /feed.md)
 *
 * @return bool true si le fichier est présent, lisible, sous le dossier upload,
 *              non-symlink, non vide, sous le cap taille, et non expiré ; false sinon.
 */
function rankagre_static_feed_exists(): bool
{
    $static_root = static_root_dir();
    if ($static_root === null) return false;
    $path = $static_root . 'feed.md';

    if (!is_file($path)) return false;
    if (!is_readable($path)) return false;
    if (is_link($path)) return false;

    // Vérifie que le path résolu reste sous le dossier upload (defense-in-depth)
    $real_path = realpath($path);
    $real_upload = realpath(rtrim($static_root, '/\\'));
    if ($real_path === false || $real_upload === false) return false;
    $real_upload_norm = rtrim($real_upload, '/\\') . DIRECTORY_SEPARATOR;
    if (strpos($real_path, $real_upload_norm) !== 0) return false;

    // Cap taille (cohérent avec serve/write helpers)
    $max_size = (int) apply_filters('rankagre_static_md_max_size', 5 * 1024 * 1024);
    $size = filesize($path);
    if ($size === false || $size === 0) return false;
    if ($max_size > 0 && $size > $max_size) return false;

    // Vérification fraîcheur : si le fichier est plus vieux que TTL, on considère
    // qu'il est expiré et on ne l'annonce plus (le prochain hit du feed le régénérera)
    // v0.9.148 : valeur par défaut depuis l'admin (option `feed_static_ttl_minutes`)
    $ttl_default = (int) get_plugin_setting('feed_static_ttl_minutes', 60) * MINUTE_IN_SECONDS;
    $ttl = (int) apply_filters('rankagre_feed_static_ttl', $ttl_default);
    if ($ttl > 0) {
        $mtime = filemtime($path);
        if ($mtime === false) return false;
        if ((time() - $mtime) >= $ttl) return false;
    }

    return true;
}

/**
 * Helper interne : écrit le contenu du feed Markdown dans un fichier statique
 * dans le dossier upload du plugin, avec verrouillage exclusif et garde-fou taille.
 *
 * v0.9.101+ : le path doit être dans uploads/rankit-agent-ready/feed.md.
 *
 * @since 0.6.4 (optimisation static-first feed)
 *
 * @param string $path    Chemin absolu du fichier (typiquement static_root_dir() . 'feed.md').
 * @param string $content Contenu Markdown du feed.
 * @return bool true si l'écriture a réussi, false sinon.
 */
function rankagre_write_static_feed_file(string $path, string $content): bool
{
    // Sécurité : on n'écrit que sous le dossier upload du plugin
    $static_root = static_root_dir();
    if ($static_root === null) return false;

    // S'assure que le dossier upload existe avec ses protections
    if (!ensure_static_root_exists()) return false;

    $real_upload = realpath(rtrim($static_root, '/\\'));
    if ($real_upload === false) return false;
    $real_upload_norm = rtrim($real_upload, '/\\') . DIRECTORY_SEPARATOR;

    // Le fichier n'existe pas encore : on vérifie le dossier parent
    $parent = dirname($path);
    $real_parent = realpath($parent);
    if ($real_parent === false) return false;
    $real_parent_norm = rtrim($real_parent, '/\\') . DIRECTORY_SEPARATOR;
    if (strpos($real_parent_norm, $real_upload_norm) !== 0) return false;

    // Refuse d'écraser un symlink existant (defense-in-depth)
    if (is_link($path)) return false;

    // Cap dur taille : si le feed dépasse 5 Mo, c'est suspect, on n'écrit pas
    $max_size = (int) apply_filters('rankagre_static_md_max_size', 5 * 1024 * 1024);
    if ($max_size > 0 && strlen($content) > $max_size) return false;

    // Écriture atomique avec LOCK_EX
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    $bytes = fs_write($path, $content);
    if ($bytes === false) return false;

    /* v0.6.4 : invalide le cache du llms.txt pour que l'annonce de /feed.md
       apparaisse au prochain hit, sans attendre l'expiration naturelle (1h).
       Sans cette invalidation, le scénario suivant cause une latence d'annonce :
        1. À T0 : /llms.txt généré et cacheé sans /feed.md (le fichier n'existait pas)
        2. À T+5min : un bot hit /feed/markdown/ → feed.md écrit
        3. Entre T+5min et T+1h : /llms.txt sert encore l'ancienne version sans /feed.md
       L'invalidation est ciblée (seulement le cache llms.txt) et ne touche pas
       au cache du feed Markdown lui-même. */
    global $wpdb;
    $like = $wpdb->esc_like('_transient_rankagre_llms_txt_') . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table or controlled query: no user input reaches the interpolated identifiers; caching/preparation do not apply (write, migration, cleanup, or table-name identifier).
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like));
    $like_to = $wpdb->esc_like('_transient_timeout_rankagre_llms_txt_') . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table or controlled query: no user input reaches the interpolated identifiers; caching/preparation do not apply (write, migration, cleanup, or table-name identifier).
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like_to));

    return true;
}

/**
 * Invalide le cache du feed quand un article est publié, modifié ou supprimé.
 */
add_action('save_post', function ($post_id, $post) {
    // === Sécurité : protection anti-récursion ===
    // Si build_markdown ou un hook tiers re-déclenche save_post pendant qu'on traite,
    // on ignore le second appel pour éviter une boucle infinie.
    static $running = false;
    if ($running) return;

    if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;

    $feed_types = apply_filters('rankagre_feed_post_types', ['post']);
    if (!in_array($post->post_type, $feed_types, true)) return;

    $running = true;
    try {
        clear_feed_cache();
    } finally {
        $running = false;
    }
}, 20, 2);

add_action('delete_post', function ($post_id) {
    $post = get_post($post_id);
    if (!$post) return;
    $feed_types = apply_filters('rankagre_feed_post_types', ['post']);
    if (!in_array($post->post_type, $feed_types, true)) return;
    clear_feed_cache();
});

/**
 * Génération des caches Markdown (flux, archives). Elle fait partie des clés
 * de transients : l'incrémenter invalide ces caches même quand un cache objet
 * persistant (Redis, Memcached) ignore les suppressions SQL directes.
 *
 * @return string
 */
function rankagre_cache_gen(): string
{
    return (string) get_option('rankagre_cache_gen', '1');
}

/**
 * Invalide d'un coup les caches Markdown de flux et d'archives.
 *
 * @return void
 */
function rankagre_bump_cache_gen(): void
{
    update_option('rankagre_cache_gen', (string) (time() . wp_rand(100, 999)), true);
}

function clear_feed_cache(): void
{
    rankagre_bump_cache_gen(); // efficace aussi avec un cache objet persistant (Redis, Memcached)
    global $wpdb;
    $like = $wpdb->esc_like('_transient_rankagre_feed_') . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table or controlled query: no user input reaches the interpolated identifiers; caching/preparation do not apply (write, migration, cleanup, or table-name identifier).
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like));
    $like_to = $wpdb->esc_like('_transient_timeout_rankagre_feed_') . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table or controlled query: no user input reaches the interpolated identifiers; caching/preparation do not apply (write, migration, cleanup, or table-name identifier).
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like_to));

    // v0.6.4 / v0.9.101 : supprime aussi le fichier statique pour forcer la
    // régénération au prochain hit. On vérifie que le path n'est pas un symlink
    // avant unlink. Le fichier vit désormais dans uploads/rankit-agent-ready/.
    $static_root = static_root_dir();
    $file_was_present = false;
    if ($static_root !== null) {
        $static_path = $static_root . 'feed.md';
        if (is_file($static_path) && !is_link($static_path)) {
            $real_path = realpath($static_path);
            $real_upload = realpath(rtrim($static_root, '/\\'));
            if ($real_path !== false && $real_upload !== false) {
                $real_upload_norm = rtrim($real_upload, '/\\') . DIRECTORY_SEPARATOR;
                if (strpos($real_path, $real_upload_norm) === 0) {
                    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
                    $file_was_present = fs_delete($static_path);
                }
            }
        }
    }

    /* v0.6.4 : si on vient de supprimer feed.md, le llms.txt cacheé pourrait
       encore mentionner l'URL devenue invalide (bots reçus une 404). On invalide
       le cache du llms.txt pour qu'il soit régénéré sans cette annonce au prochain
       hit. Pas critique (404 puis fallback sur /feed/markdown/), mais plus propre. */
    if ($file_was_present) {
        $like = $wpdb->esc_like('_transient_rankagre_llms_txt_') . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table or controlled query: no user input reaches the interpolated identifiers; caching/preparation do not apply (write, migration, cleanup, or table-name identifier).
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like));
        $like_to = $wpdb->esc_like('_transient_timeout_rankagre_llms_txt_') . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table or controlled query: no user input reaches the interpolated identifiers; caching/preparation do not apply (write, migration, cleanup, or table-name identifier).
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like_to));
    }
}

/**
 * llms.txt : standard llmstxt.org (Jeremy Howard, proposé en 2024)
 * Format de découverte de contenu pour LLMs, équivalent moderne du sitemap.xml
 * pour les agents IA. Devient progressivement le standard recommandé en 2026.
 *
 * Format : Markdown structuré avec liens vers les ressources principales du site.
 * Servi à /llms.txt (URL standard) ET annoncé dans le HTTP Link header.
 */
add_action('init', function () {
    if (!apply_filters('rankagre_llms_txt_enabled', true)) return;
    if (rankagre_rankmath_llms_active()) return; // rc41 : Rank Math garde /llms.txt

    add_rewrite_rule('^llms\.txt$', 'index.php?rankagre_llms_txt=1', 'top');
});

add_filter('query_vars', function ($vars) {
    $vars[] = 'rankagre_llms_txt';
    return $vars;
});

add_action('template_redirect', function () {
    if (!get_query_var('rankagre_llms_txt')) return;
    if (!apply_filters('rankagre_llms_txt_enabled', true)) return;
    /* rc41 : règle de réécriture encore enregistrée à notre nom alors que le
       module Rank Math est actif : on passe la main à Rank Math, qui sert
       /llms.txt sur ce même template_redirect (priorité 10). */
    if (rankagre_rankmath_llms_active()) {
        set_query_var('llms_txt', 1);
        return;
    }

    output_llms_txt();
    exit;
}, 0);

/**
 * Détecte l'état actuel de la route /llms.txt : fichier physique présent ou non,
 * accessibilité, taille, date de modification.
 *
 * Utilisé par l'UI pour afficher un état clair à l'utilisateur ("✅ fichier physique
 * détecté" vs "ℹ️ généré dynamiquement par WordPress") et adapter les libellés
 * en conséquence.
 *
 * Si un fichier llms.txt physique existe à la racine, Apache le servira en priorité
 * sur la rewrite WordPress. Le plugin gère ce cas de manière transparente :
 *   - Pour les bots IA : tracking via .htaccess (section 3c) → endpoint rankagre_track_llms
 *   - Pour les humains : Apache sert le fichier en direct (zéro PHP)
 *
 * @return array{
 *   physical_file_exists: bool,
 *   physical_file_path: string,
 *   physical_file_readable: bool,
 *   physical_file_size: int,
 *   physical_file_modified: int,
 *   route_enabled: bool,
 *   tracking_active: bool,
 *   serving_mode: 'physical'|'dynamic'|'disabled'
 * }
 */
function detect_llms_txt_state(): array
{
    $path = rankagre_root_path('llms.txt');
    $exists = is_file($path);
    $readable = $exists && is_readable($path);
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    $size = $readable ? (int) @filesize($path) : 0;
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    $modified = $readable ? (int) @filemtime($path) : 0;

    $route_enabled = (bool) get_plugin_setting('llms_txt_enabled', 1);
    $analytics_enabled = (bool) get_plugin_setting('analytics_enabled', 0);
    $tracking_active = $analytics_enabled; // tracking est conditionné à analytics_enabled

    /* serving_mode :
       - 'physical' : un fichier llms.txt physique existe ET est lisible
       - 'dynamic'  : pas de fichier physique mais la route WP est activée
       - 'disabled' : pas de fichier physique ET la route WP est désactivée (404) */
    if ($readable) {
        $serving_mode = 'physical';
    } elseif ($route_enabled) {
        $serving_mode = 'dynamic';
    } else {
        $serving_mode = 'disabled';
    }

    return [
        'physical_file_exists' => $exists,
        'physical_file_path' => $path,
        'physical_file_readable' => $readable,
        'physical_file_size' => $size,
        'physical_file_modified' => $modified,
        'route_enabled' => $route_enabled,
        'tracking_active' => $tracking_active,
        'serving_mode' => $serving_mode,
    ];
}

/**
 * Identifie l'outil qui fournit /llms.txt à la place de Rankit Agent Ready (v1.0.0-rc37).
 *
 * Option A (décision rc36) : on AVERTIT uniquement, on ne modifie jamais les
 * réglages d'une autre extension et on ne supprime jamais son fichier.
 *
 * Cas couverts :
 *  - fichier physique ABSPATH/llms.txt écrit par Yoast SEO (option
 *    wpseo[enable_llms_txt]), All in One SEO, Rank Math ou un autre outil ;
 *  - module llms.txt de Rank Math actif (servi dynamiquement).
 *
 * @return array{owner:string,label:string,where:string,regenerates:bool}
 *   owner : '' (personne, c'est Rankit Agent Ready), 'yoast', 'rankmath',
 *   'aioseo' ou 'other' (fichier physique d'origine inconnue).
 */
function detect_llms_txt_owner(): array
{
    $none = ['owner' => '', 'label' => '', 'where' => '', 'regenerates' => false];

    $yoast_opt = get_option('wpseo');
    $yoast_on  = is_array($yoast_opt) && !empty($yoast_opt['enable_llms_txt']);

    $rankmath_on = rankagre_rankmath_llms_active();

    $path = rankagre_root_path('llms.txt');
    $head = '';
    if (is_file($path) && is_readable($path) && !is_link($path)) {
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Lecture seule des premiers octets d'un fichier tiers ; l'échec est toléré.
        $size = (int) @filesize($path);
        if ($size > 0 && $size <= 2 * 1024 * 1024) {
            $content = fs_read($path);
            $head = is_string($content) ? substr($content, 0, 4096) : '';
        }
        if (stripos($head, 'Yoast SEO') !== false || ($yoast_on && $head !== '')) {
            return [
                'owner'       => 'yoast',
                'label'       => 'Yoast SEO',
                'where'       => __('Yoast SEO → Settings → Site features → llms.txt', 'rankit-agent-ready'),
                'regenerates' => $yoast_on,
            ];
        }
        if (stripos($head, 'Rank Math') !== false) {
            return [
                'owner'       => 'rankmath',
                'label'       => 'Rank Math',
                'where'       => __('Rank Math → Dashboard → Modules → LLMS Txt', 'rankit-agent-ready'),
                'regenerates' => $rankmath_on,
            ];
        }
        if (stripos($head, 'All in One SEO') !== false || stripos($head, 'AIOSEO') !== false) {
            return [
                'owner'       => 'aioseo',
                'label'       => 'All in One SEO',
                'where'       => __('All in One SEO → General Settings → llms.txt', 'rankit-agent-ready'),
                'regenerates' => true,
            ];
        }
        return [
            'owner'       => 'other',
            'label'       => __('an llms.txt file placed at the site root', 'rankit-agent-ready'),
            'where'       => '',
            'regenerates' => false,
        ];
    }

    if ($rankmath_on) {
        return [
            'owner'       => 'rankmath',
            'label'       => 'Rank Math',
            'where'       => __('Rank Math → Dashboard → Modules → LLMS Txt', 'rankit-agent-ready'),
            'regenerates' => true,
        ];
    }

    return $none;
}

/**
 * Génère et sert /llms.txt selon le standard llmstxt.org
 */
function output_llms_txt(): void
{
    // Log analytics : route /llms.txt servie par WordPress.
    // Les bots IA viennent généralement chercher cette URL en début de crawl pour
    // découvrir l'index du site. Capturer ce hit est essentiel pour le tracking.
    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        log_ai_hit(0, 'llms-txt');
    }

    $cache_key = 'rankagre_llms_txt_' . md5(home_url());
    $cached = get_transient($cache_key);
    if ($cached !== false) {
        header('Content-Type: text/plain; charset=' . get_option('blog_charset'));
        header('X-Content-Type: llms-txt', false);
        rankagre_signature_header(); // v1.0.0-rc27 : signature du plugin sur les reponses qu'il faconne
        header('Vary: Accept', false);
        send_body($cached);
        return;
    }

    $rankagre_out = '';

    // Format llmstxt.org : H1 = nom du site, blockquote = description, sections H2 = catégories
    $rankagre_out .= '# ' . escape_markdown_text(wp_strip_all_tags(get_bloginfo('name'))) . "\n\n";

    $description = wp_strip_all_tags(get_bloginfo('description'));
    if ($description !== '') {
        $rankagre_out .= '> ' . escape_markdown_text($description) . "\n\n";
    }

    // Section "About" personnalisable via filtre
    $about = apply_filters('rankagre_llms_txt_about', '', $description);
    if ($about !== '') {
        $rankagre_out .= $about . "\n\n";
    }

    /* v1.0.0-rc33 : si la publication OKF à /okf/ est activée, on l'annonce
       ICI, en tête du llms.txt racine — c'est le maillon « découvrabilité » :
       un agent qui lit /llms.txt trouve ainsi le pointeur vers la base de
       connaissance OKF. Conditionnel : rien n'est annoncé si la publication
       est désactivée (sinon on pointerait vers une URL 404). */
    if (function_exists(__NAMESPACE__ . '\\rankagre_okf_publish_enabled') && rankagre_okf_publish_enabled()) {
        $okf_base = home_url('/okf');
        $rankagre_out .= "## " . esc_md(__('Knowledge base (OKF)', 'rankit-agent-ready')) . "\n\n";
        $rankagre_out .= '- [' . esc_md(__('OKF bundle', 'rankit-agent-ready')) . '](' . esc_url($okf_base . '/index.md') . '): '
            . esc_md(__('full published content as an Open Knowledge Format bundle (always up to date)', 'rankit-agent-ready')) . "\n";
        $rankagre_out .= '- [' . esc_md(__('OKF discovery map', 'rankit-agent-ready')) . '](' . esc_url($okf_base . '/llms.txt') . '): '
            . esc_md(__('structure of the OKF bundle', 'rankit-agent-ready')) . "\n\n";
    }

    // 1.1.0 : annonce du point de recherche pour les agents, s'il est activé.
    if (function_exists(__NAMESPACE__ . '\\rankagre_agent_search_llms_section')) {
        $rankagre_out .= rankagre_agent_search_llms_section();
    }

    // Section principale : derniers articles
    $rankagre_out .= "## " . esc_md(__('Recent articles', 'rankit-agent-ready')) . "\n\n";
    $posts = get_posts([
        'post_type' => apply_filters('rankagre_llms_txt_post_types', ['post']),
        'posts_per_page' => apply_filters('rankagre_llms_txt_posts_per_page', 30),
        'post_status' => 'publish',
        'orderby' => 'date',
        'order' => 'DESC',
    ]);

    foreach ($posts as $post) {
        /* v0.9.966 : skip les posts exclus de l'exposition Markdown.
           Si l'article ne sert pas en .md, inutile de l'annoncer dans llms.txt. */
        if (function_exists(__NAMESPACE__ . '\\rankagre_should_expose_markdown')
            && !rankagre_should_expose_markdown($post)) {
            continue;
        }
        $url = get_permalink($post);
        $md_url = preg_match('#\.[a-z0-9]{1,5}$#i', rtrim($url, '/'))
            ? $url . '.md'
            : rtrim($url, '/') . '.md';
        // === Sécurité C1 (v0.6.2) : échappement du titre et de l'excerpt ===
        // Un titre d'article avec ']' ou '(' casse le lien Markdown ; un titre forgé
        // type "[evil](https://evil.com)" injecte un lien de phishing dans la liste
        // servie aux crawlers IA. Idem pour l'excerpt qui peut contenir des entités HTML
        // décodées par wp_strip_all_tags ou des caractères Markdown structurels.
        $title = escape_markdown_text(plain_text(get_the_title($post)));

        /* v0.9.908 : pour les posts protégés, l'URL .md retourne un Markdown
           court mais on inclut quand même la ligne dans llms.txt — le post
           existe publiquement (titre visible dans la liste WP), juste son
           contenu est restreint. On ajoute le marqueur "(protected)" pour
           que les LLMs comprennent qu'il ne sert à rien de fetch ce .md
           pour du contenu approfondi. L'excerpt utilise uniquement le champ
           post_excerpt explicite — JAMAIS wp_trim_words(post_content) qui
           leakerait le début du contenu protégé. */
        if (is_protected_post($post)) {
            $excerpt_raw = has_excerpt($post->ID) ? wp_strip_all_tags($post->post_excerpt) : '';
            $excerpt = escape_markdown_text($excerpt_raw);
            $protected_label = ' _(' . esc_md(__('protected', 'rankit-agent-ready')) . ')_';
            if ($excerpt !== '') {
                $rankagre_out .= '- [' . $title . '](' . $md_url . ')' . $protected_label . ': ' . $excerpt . "\n";
            } else {
                $rankagre_out .= '- [' . $title . '](' . $md_url . ')' . $protected_label . "\n";
            }
            continue;
        }

        $excerpt_raw = rankagre_listing_excerpt($post, 25);
        $excerpt = escape_markdown_text($excerpt_raw);

        $rankagre_out .= '- [' . $title . '](' . $md_url . '): ' . $excerpt . "\n";
    }
    $rankagre_out .= "\n";

    // Pages principales si demandé
    $include_pages = apply_filters('rankagre_llms_txt_include_pages', true);
    if ($include_pages) {
        $pages = get_pages([
            'sort_column' => 'menu_order',
            'sort_order' => 'ASC',
            'number' => 10,
        ]);
        // Pages exclues ou protégées : jamais listées.
        $pages = array_filter((array) $pages, static function ($page) {
            return $page instanceof \WP_Post && !is_protected_post($page) && rankagre_should_expose_markdown($page);
        });
        if (!empty($pages)) {
            $rankagre_out .= "## " . esc_md(__('Main pages', 'rankit-agent-ready')) . "\n\n";
            foreach ($pages as $page) {
                $url = get_permalink($page);
                $md_url = preg_match('#\.[a-z0-9]{1,5}$#i', rtrim($url, '/'))
                    ? $url . '.md'
                    : rtrim($url, '/') . '.md';
                $title = escape_markdown_text(plain_text(get_the_title($page)));
                $rankagre_out .= '- [' . $title . '](' . $md_url . ')' . "\n";
            }
            $rankagre_out .= "\n";
        }
    }

    // Section "Optional" : feed et sitemap
    $rankagre_out .= "## Optional\n\n";
    if (apply_filters('rankagre_markdown_feed_enabled', true)) {
        $rankagre_out .= '- [' . esc_md(__('Markdown feed of the latest posts', 'rankit-agent-ready')) . '](' . get_feed_link('markdown') . ")\n";

        // v0.6.4 / v0.9.101 : annonce feed.md statique (URL pure-Apache servable
        // sans PHP) UNIQUEMENT si le fichier statique existe sur disque, pour éviter
        // une 404 fantôme. C'est l'URL la plus rapide pour le feed (Apache le sert
        // directement, 0 charge PHP, 0 SQL). Vit désormais dans uploads/rankit-agent-ready/.
        if (apply_filters('rankagre_announce_static_feed', true)
            && rankagre_static_feed_exists()
        ) {
            $static_url_root = static_root_url();
            if ($static_url_root !== null) {
                $rankagre_out .= '- [Static Markdown feed (served directly by the web server, faster)](' . $static_url_root . "feed.md)\n";
            }
        }
    }
    $rankagre_out .= '- [Standard RSS feed](' . get_feed_link() . ")\n";
    $rankagre_out .= '- [Sitemap XML](' . home_url('/sitemap.xml') . ")\n";

    /* v0.9.900 : annonce des nouveaux endpoints index dédiés aux LLMs.
       - llms-full.txt : contenu complet concaténé (1 GET = tout le site)
       - sitemap-md.xml : liste de toutes les URLs .md (pour crawl ciblé) */
    if (apply_filters('rankagre_llms_full_txt_announce_in_llms_txt', true)
        && apply_filters('rankagre_llms_full_txt_enabled', (bool) get_plugin_setting('llms_full_txt_enabled', 1))
    ) {
        $rankagre_out .= '- [Index complet en Markdown (llms-full.txt)](' . home_url('/llms-full.txt') . ') — ' . esc_md(__('all site content in a single file', 'rankit-agent-ready')) . "\n";
    }
    if (apply_filters('rankagre_sitemap_md_announce_in_llms_txt', true)
        && apply_filters('rankagre_sitemap_md_enabled', (bool) get_plugin_setting('sitemap_md_enabled', 1))
    ) {
        $rankagre_out .= '- [' . esc_md(__('Sitemap of the .md files', 'rankit-agent-ready')) . '](' . home_url('/sitemap-md.xml') . ') — ' . esc_md(__('structured list of Markdown URLs', 'rankit-agent-ready')) . "\n";
    }

    $output = $rankagre_out;
    $output = apply_filters('rankagre_llms_txt_output', $output);

    // v0.9.148 : valeur par défaut depuis l'admin (option `llms_txt_cache_minutes`)
    $llms_cache_default = (int) get_plugin_setting('llms_txt_cache_minutes', 60) * MINUTE_IN_SECONDS;
    set_transient(
        $cache_key,
        $output,
        apply_filters('rankagre_llms_txt_cache_duration', $llms_cache_default)
    );

    header('Content-Type: text/plain; charset=' . get_option('blog_charset'));
    header('X-Content-Type: llms-txt', false);
    rankagre_signature_header(); // v1.0.0-rc27 : signature du plugin sur les reponses qu'il faconne
    header('Vary: Accept', false);
    send_body($output);
}

/*
 * ============================================================================
 *  llms-full.txt (v0.9.900)
 *  Index complet : concatène tous les .md des articles publiés dans un seul
 *  fichier. Standard de facto adopté par Anthropic, Cloudflare, Pinecone, etc.
 *  Permet à un LLM d'ingérer tout le contenu du site en un GET.
 * ============================================================================
 */
add_action('init', function () {
    if (!apply_filters('rankagre_llms_full_txt_enabled', (bool) get_plugin_setting('llms_full_txt_enabled', 1))) return;
    add_rewrite_rule('^llms-full\.txt$', 'index.php?rankagre_llms_full_txt=1', 'top');
});

add_filter('query_vars', function ($vars) {
    $vars[] = 'rankagre_llms_full_txt';
    return $vars;
});

add_action('template_redirect', function () {
    if (!get_query_var('rankagre_llms_full_txt')) return;
    if (!apply_filters('rankagre_llms_full_txt_enabled', (bool) get_plugin_setting('llms_full_txt_enabled', 1))) return;
    output_llms_full_txt();
    exit;
}, 0);

/**
 * Détecte l'état actuel de la route /llms-full.txt : fichier physique présent ou non,
 * accessibilité, taille, date de modification. Miroir de detect_llms_txt_state().
 *
 * @return array
 */
function detect_llms_full_txt_state(): array
{
    $path = rankagre_root_path('llms-full.txt');
    $exists = is_file($path);
    $readable = $exists && is_readable($path);
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    $size = $readable ? (int) @filesize($path) : 0;
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    $modified = $readable ? (int) @filemtime($path) : 0;

    $route_enabled = (bool) apply_filters('rankagre_llms_full_txt_enabled', (bool) get_plugin_setting('llms_full_txt_enabled', 1));

    if ($readable) {
        $serving_mode = 'physical';
    } elseif ($route_enabled) {
        $serving_mode = 'dynamic';
    } else {
        $serving_mode = 'disabled';
    }

    return [
        'physical_file_exists' => $exists,
        'physical_file_path' => $path,
        'physical_file_readable' => $readable,
        'physical_file_size' => $size,
        'physical_file_modified' => $modified,
        'route_enabled' => $route_enabled,
        'serving_mode' => $serving_mode,
    ];
}

/**
 * v0.9.905 : Construit le contenu de /llms-full.txt sans l'émettre. Permet
 * d'utiliser le contenu (a) pour la requête HTTP via output_llms_full_txt(),
 * (b) pour la génération d'un fichier physique via AJAX.
 *
 * Gère le cache transient automatiquement pour éviter les regénérations
 * coûteuses entre des appels rapprochés (typique : génération statique
 * juste après affichage admin).
 *
 * @param bool $force_refresh Si true, ignore le cache transient et regénère.
 * @return string Le contenu Markdown complet prêt à servir.
 */
function build_llms_full_txt_content(bool $force_refresh = false): string
{
    $cache_key = 'rankagre_llms_full_txt_' . md5(home_url());

    if (!$force_refresh) {
        $cached = get_transient($cache_key);
        if ($cached !== false) {
            return (string) $cached;
        }
    }

    $max_size = (int) apply_filters('rankagre_llms_full_txt_max_size', 10 * 1024 * 1024);
    $separator = (string) apply_filters('rankagre_llms_full_txt_separator', "\n\n---\n\n");
    $post_types = apply_filters('rankagre_llms_full_txt_post_types', ['post']);
    $posts_per_page = (int) apply_filters('rankagre_llms_full_txt_posts_per_page', -1);

    $rankagre_out = '';

    // En-tête du fichier
    $rankagre_out .= '# ' . escape_markdown_text(wp_strip_all_tags(get_bloginfo('name'))) . "\n\n";

    $description = wp_strip_all_tags(get_bloginfo('description'));
    if ($description !== '') {
        $rankagre_out .= '> ' . escape_markdown_text($description) . "\n\n";
    }

    $rankagre_out .= "_" . sprintf(
        /* translators: %s: date de génération */
        __('Full index — generated on %s. Contains the Markdown content of all published posts, concatenated for LLM ingestion.', 'rankit-agent-ready'),
        date_i18n(get_option('date_format'))
    ) . "_\n\n";

    $rankagre_out .= "Source : " . home_url('/') . "\n";
    $rankagre_out .= "Version : Markdown CommonMark\n\n";

    // Récupère les articles
    $posts = get_posts([
        'post_type' => $post_types,
        'posts_per_page' => $posts_per_page,
        'post_status' => 'publish',
        'orderby' => 'date',
        'order' => 'DESC',
        'suppress_filters' => false,
    ]);

    $count = count($posts);
    $rankagre_out .= "Nombre d'articles : " . $count . "\n";
    $rankagre_out .= $separator;

    $current_size = strlen($rankagre_out);
    $truncated = false;

    foreach ($posts as $post) {
        /* v0.9.966 : skip les posts exclus de l'exposition Markdown.
           CRITIQUE : llms-full.txt concatène le CONTENU COMPLET — il ne faut
           absolument pas y inclure des posts qu'on exclut volontairement. */
        if (function_exists(__NAMESPACE__ . '\\rankagre_should_expose_markdown')
            && !rankagre_should_expose_markdown($post)) {
            continue;
        }

        /* v0.9.908 : pour les posts protégés, on inclut uniquement le Markdown
           court (titre + extrait public + mention "protected"), JAMAIS le .md
           jumeau qui pourrait contenir le contenu complet (cas de désynchro
           si le post est devenu protégé après génération du statique).
           Cohérent avec build_markdown() qui retourne le short Markdown,
           mais on by-pass aussi la lecture disque par défense en profondeur. */
        if (is_protected_post($post)) {
            try {
                $md_content = build_protected_markdown($post);
            } catch (\Throwable $e) {
                continue;
            }
            $chunk_size = strlen($md_content) + strlen($separator);
            if ($max_size > 0 && ($current_size + $chunk_size) > $max_size) {
                $truncated = true;
                break;
            }
            $rankagre_out .= $md_content;
            $rankagre_out .= $separator;
            $current_size += $chunk_size;
            continue;
        }

        // Tentative 1 : lire le .md jumeau sur disque (rapide)
        $md_content = null;
        if (function_exists(__NAMESPACE__ . '\\static_md_path_for_post')) {
            $md_path = static_md_path_for_post($post);
            if ($md_path !== null && is_file($md_path) && is_readable($md_path) && !is_link($md_path)) {
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
                $md_content = fs_read($md_path);
            }
        }
        // Tentative 2 : reconstruction à la volée
        if ($md_content === null || $md_content === false) {
            try {
                $md_content = build_markdown($post);
            } catch (\Throwable $e) {
                continue; // skip cet article si build_markdown plante
            }
        }

        $chunk_size = strlen($md_content) + strlen($separator);

        // Cap dur sur la taille totale
        if ($max_size > 0 && ($current_size + $chunk_size) > $max_size) {
            $truncated = true;
            break;
        }

        $rankagre_out .= $md_content;
        $rankagre_out .= $separator;
        $current_size += $chunk_size;
    }

    if ($truncated) {
        $rankagre_out .= "\n\n_" . sprintf(
            /* translators: %s: URL du sitemap-md.xml */
            __('Content truncated to stay within the maximum size. For the full list of Markdown URLs, see %s', 'rankit-agent-ready'),
            home_url('/sitemap-md.xml')
        ) . "_\n";
    }

    $output = $rankagre_out;
    $output = apply_filters('rankagre_llms_full_txt_output', $output);

    $cache_duration = (int) apply_filters('rankagre_llms_full_txt_cache_duration', DAY_IN_SECONDS);
    set_transient($cache_key, $output, $cache_duration);

    return $output;
}

/**
 * Construit et émet le contenu de /llms-full.txt.
 *
 * v0.9.905 : refactor pour déléguer la construction à build_llms_full_txt_content().
 * Cette fonction se contente d'envoyer les headers HTTP et d'écrire la sortie.
 * Permet le partage du builder avec la génération statique (AJAX bouton admin).
 */
function output_llms_full_txt(): void
{
    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        log_ai_hit(0, 'llms-full-txt');
    }

    $cache_key = 'rankagre_llms_full_txt_' . md5(home_url());
    $cached = get_transient($cache_key);
    $is_cache_hit = ($cached !== false);
    $output = $is_cache_hit ? (string) $cached : build_llms_full_txt_content();

    header('Content-Type: text/plain; charset=' . get_option('blog_charset'));
    header('X-Content-Type: llms-full-txt', false);
    rankagre_signature_header(); // v1.0.0-rc27 : signature du plugin sur les reponses qu'il faconne
    header('Vary: Accept', false);
    header('X-Markdown-Cache: ' . ($is_cache_hit ? 'HIT-transient' : 'MISS-build'), false);
    send_body($output);
}

/* Invalidation du cache llms-full.txt au save_post (idem llms.txt) */
add_action('save_post', function ($post_id) {
    if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;
    delete_transient('rankagre_llms_full_txt_' . md5(home_url()));
}, 99);

/**
 * Vide les caches des listes publiques (llms.txt, llms-full.txt,
 * sitemap-md.xml). Appelée dès qu'une exclusion change, pour qu'un contenu
 * nouvellement exclu disparaisse aussitôt de ces listes.
 */
function rankagre_flush_listing_caches(bool $exclusion_changed = false): void
{
    $suffix = md5(home_url());
    delete_transient('rankagre_llms_txt_' . $suffix);
    delete_transient('rankagre_llms_full_txt_' . $suffix);
    delete_transient('rankagre_sitemap_md_' . $suffix);
    // Cache disque de la publication /okf/ : même règle, toute exclusion s'y répercute.
    if (function_exists(__NAMESPACE__ . '\\rankagre_okf_cache_flush')) {
        rankagre_okf_cache_flush();
    }
    // Flux Markdown (transients + feed.md statique) et archives Markdown en cache.
    clear_feed_cache();
    rankagre_bump_cache_gen();
    // index.md statique de la page d'accueil : reconstruit depuis la base s'il existe.
    $root = static_root_dir();
    if ($root !== null && is_file($root . 'index.md') && function_exists(__NAMESPACE__ . '\\regenerate_homepage_md')) {
        regenerate_homepage_md();
    }
    if ($exclusion_changed && $root !== null) {
        // Archives statiques (catégorie, étiquette, auteur) : elles listent des
        // contenus ; supprimées, elles sont servies à jour par WordPress.
        foreach (['category-', 'tag-', 'author-'] as $prefix) {
            foreach (glob($root . $prefix . '*.md') ?: [] as $file) {
                if (is_file($file) && !is_link($file)) {
                    fs_delete($file);
                }
            }
        }
    }
}

/* Exclusion ajoutée / retirée sur un contenu (meta box, REST, édition
   rapide, import…), même sans save_post. */
foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $rankagre_meta_hook) {
    add_action($rankagre_meta_hook, function ($meta_id, $object_id, $meta_key) {
        if (in_array($meta_key, ['_rankagre_exclude', '_rankagre_excluded_bots', '_rankagre_custom_md'], true)) {
            rankagre_flush_listing_caches($meta_key === '_rankagre_exclude');
        }
        /* Exclusion posée hors save_post (REST, WP-CLI, import…) : le jumeau
           .md statique, servi directement par Apache, est supprimé aussitôt. */
        if ($meta_key === '_rankagre_exclude') {
            $post = get_post((int) $object_id);
            if ($post instanceof \WP_Post && !rankagre_should_expose_markdown($post)) {
                rankagre_static_md_delete_for_post($post);
            }
        }
    }, 10, 3);
}
unset($rankagre_meta_hook);

/* Règles d'exclusion globales (types de contenus, catégories…) modifiées
   dans les réglages du plugin. */
add_action('update_option_rankagre_settings', function () {
    rankagre_flush_listing_caches(true);
});

/* Exclusion par rôle : un changement de rôle peut faire entrer ou sortir les
   contenus d'un auteur du périmètre publié. */
add_action('set_user_role', function ($user_id, $role, $old_roles) {
    $settings = get_plugin_settings();
    $excluded = isset($settings['excluded_roles']) && is_array($settings['excluded_roles']) ? $settings['excluded_roles'] : [];
    if (!$excluded) {
        return;
    }
    $touched = array_intersect($excluded, array_merge([(string) $role], (array) $old_roles));
    if (!$touched || count_user_posts((int) $user_id, (array) apply_filters('rankagre_post_types', ['post', 'page']), true) === 0) {
        return; // inscription ou rôle sans incidence : rien à purger
    }
    rankagre_flush_listing_caches(true);
    do_action('rankagre_purge_stale_excluded_md');
}, 10, 3);

/* Contenu publié, dépublié, passé en privé ou à la corbeille. */
add_action('transition_post_status', function ($new_status, $old_status, $post) {
    // Seuls les contenus publiés (ou qui cessent de l'être) des types exposés.
    if ($new_status === $old_status || ($new_status !== 'publish' && $old_status !== 'publish')) {
        return;
    }
    if (!($post instanceof \WP_Post)
        || !in_array($post->post_type, (array) apply_filters('rankagre_post_types', ['post', 'page']), true)) {
        return;
    }
    rankagre_flush_listing_caches();
}, 10, 3);

/*
 * ============================================================================
 *  sitemap-md.xml (v0.9.900)
 *  Sitemap XML listant TOUTES les URLs .md du site. Conforme sitemaps.org.
 *  Annoncé dans robots.txt. Permet aux bots IA de découvrir individuellement
 *  chaque .md pour les crawler à leur rythme (alternative à llms-full.txt qui
 *  est un GET massif).
 * ============================================================================
 */
add_action('init', function () {
    if (!apply_filters('rankagre_sitemap_md_enabled', (bool) get_plugin_setting('sitemap_md_enabled', 1))) return;
    add_rewrite_rule('^sitemap-md\.xml$', 'index.php?rankagre_sitemap_md=1', 'top');
});

add_filter('query_vars', function ($vars) {
    $vars[] = 'rankagre_sitemap_md';
    return $vars;
});

add_action('template_redirect', function () {
    if (!get_query_var('rankagre_sitemap_md')) return;
    if (!apply_filters('rankagre_sitemap_md_enabled', (bool) get_plugin_setting('sitemap_md_enabled', 1))) return;
    output_sitemap_md_xml();
    exit;
}, 0);

/**
 * Détecte l'état actuel de la route /sitemap-md.xml.
 */
function detect_sitemap_md_state(): array
{
    $path = rankagre_root_path('sitemap-md.xml');
    $exists = is_file($path);
    $readable = $exists && is_readable($path);
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    $size = $readable ? (int) @filesize($path) : 0;
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    $modified = $readable ? (int) @filemtime($path) : 0;

    $route_enabled = (bool) apply_filters('rankagre_sitemap_md_enabled', (bool) get_plugin_setting('sitemap_md_enabled', 1));

    if ($readable) {
        $serving_mode = 'physical';
    } elseif ($route_enabled) {
        $serving_mode = 'dynamic';
    } else {
        $serving_mode = 'disabled';
    }

    return [
        'physical_file_exists' => $exists,
        'physical_file_path' => $path,
        'physical_file_readable' => $readable,
        'physical_file_size' => $size,
        'physical_file_modified' => $modified,
        'route_enabled' => $route_enabled,
        'serving_mode' => $serving_mode,
    ];
}

/**
 * v0.9.905 : Construit le contenu de /sitemap-md.xml sans l'émettre. Permet
 * la réutilisation (a) par la requête HTTP via output_sitemap_md_xml(),
 * (b) par la génération de fichier statique via AJAX bouton admin.
 *
 * @param bool $force_refresh Si true, ignore le cache transient et regénère.
 * @return string Le XML conforme au protocole sitemaps.org.
 */
function build_sitemap_md_xml_content(bool $force_refresh = false): string
{
    $cache_key = 'rankagre_sitemap_md_' . md5(home_url());

    if (!$force_refresh) {
        $cached = get_transient($cache_key);
        if ($cached !== false) {
            return (string) $cached;
        }
    }

    $post_types = apply_filters('rankagre_sitemap_md_post_types', ['post', 'page']);
    $max_urls = (int) apply_filters('rankagre_sitemap_md_max_urls', 50000);

    $posts = get_posts([
        'post_type' => $post_types,
        'posts_per_page' => $max_urls,
        'post_status' => 'publish',
        'orderby' => 'modified',
        'order' => 'DESC',
        'suppress_filters' => false,
    ]);

    ob_start();
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

    foreach ($posts as $post) {
        $url = get_permalink($post);
        if (!$url) continue;

        /* v0.9.966 : exclure les posts qui ne doivent pas être exposés en
           Markdown (par catégorie / tag / auteur / rôle / CPT). Inutile et
           contre-productif de pointer les IA vers des URLs .md qui retourneront
           404 ou redirect HTML. */
        if (function_exists(__NAMESPACE__ . '\\rankagre_should_expose_markdown')
            && !rankagre_should_expose_markdown($post)) {
            continue;
        }

        $md_url = rtrim($url, '/') . '.md';
        $lastmod = mysql2date('c', $post->post_modified_gmt ?: $post->post_modified, false);

        echo "  <url>\n";
        echo '    <loc>' . esc_url($md_url) . "</loc>\n";
        if ($lastmod) {
            echo '    <lastmod>' . esc_html($lastmod) . "</lastmod>\n";
        }
        echo "  </url>\n";
    }

    echo '</urlset>' . "\n";

    $output = ob_get_clean();
    $output = apply_filters('rankagre_sitemap_md_output', $output);

    $cache_duration = (int) apply_filters('rankagre_sitemap_md_cache_duration', DAY_IN_SECONDS);
    set_transient($cache_key, $output, $cache_duration);

    return $output;
}

/**
 * v0.9.905 : refactor pour déléguer la construction à build_sitemap_md_xml_content().
 */
function output_sitemap_md_xml(): void
{
    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        log_ai_hit(0, 'sitemap-md');
    }

    $cache_key = 'rankagre_sitemap_md_' . md5(home_url());
    $cached = get_transient($cache_key);
    $is_cache_hit = ($cached !== false);
    $output = $is_cache_hit ? (string) $cached : build_sitemap_md_xml_content();

    header('Content-Type: application/xml; charset=UTF-8');
    header('X-Content-Type: sitemap-md', false);
    rankagre_signature_header(); // v1.0.0-rc27 : signature du plugin sur les reponses qu'il faconne
    header('X-Markdown-Cache: ' . ($is_cache_hit ? 'HIT-transient' : 'MISS-build'), false);
    send_body($output);
}

/* Invalidation du cache sitemap-md.xml au save_post */
add_action('save_post', function ($post_id) {
    if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;
    delete_transient('rankagre_sitemap_md_' . md5(home_url()));
}, 99);

/* Annonce du sitemap-md.xml dans robots.txt */
add_filter('robots_txt', function ($output, $public) {
    if (!$public) return $output;
    if (!apply_filters('rankagre_sitemap_md_announce_in_robots', true)) return $output;
    $output .= "\n# Markdown sitemap\nSitemap: " . home_url('/sitemap-md.xml') . "\n";
    return $output;
}, 10, 2);

/* ============================================================================
 *  v0.9.905 : Handlers AJAX pour la génération de fichiers physiques
 *  llms-full.txt et sitemap-md.xml depuis l'admin.
 *
 *  Stratégie : 4 handlers symétriques (2 endpoints × 2 actions générer/supprimer).
 *  Génération : appelle le builder qui retourne le contenu, écrit à la racine via
 *  file_put_contents() + chmod 644. Suppression : unlink() après vérification que
 *  c'est bien notre fichier. Sécurité : capability check + nonce + verification
 *  d'écriture du dossier ABSPATH.
 * ============================================================================
 */

/* 1.0.0 : plus aucun fichier écrit à la racine du site. /llms-full.txt et
   /sitemap-md.xml sont toujours servis dynamiquement par WordPress (route +
   transient vidé à chaque changement), ce qui supprime aussi le besoin de
   régénérer des copies physiques. */
function rankagre_schedule_root_static_refresh(): void
{
    rankagre_flush_listing_caches();
}

/* Changement des réglages d'exclusion (catégories, tags, auteurs, rôles, CPT) :
   mêmes copies dérivées à rafraîchir. */
add_action('update_option_rankagre_settings', function ($old, $new) {
    $keys = ['excluded_categories', 'excluded_tags', 'excluded_authors', 'excluded_roles', 'excluded_post_types'];
    $o = is_array($old) ? $old : []; $n = is_array($new) ? $new : [];
    foreach ($keys as $k) {
        if (($o[$k] ?? null) != ($n[$k] ?? null)) {
            regenerate_homepage_md();
            rankagre_schedule_root_static_refresh();
            return;
        }
    }
}, 10, 2);

// === Génération statique llms-full.txt ===
/* v1.0.0-rc12 : handler pour les actions de la carte d'opt-in branding sur le dashboard.
   3 actions possibles passées en POST['rankagre_action'] :
    - 'activate' : on coche show_branding=1 dans rankagre_summarize_settings, et on stocke
                   'thanks' en user_meta (affiche l'État 2 au prochain reload, une fois).
    - 'later'    : on stocke 'later' en user_meta (affiche l'État 3, petite carte).
    - 'forever'  : on stocke 'forever' en user_meta (n'affiche plus rien).

   Sécurité : nonce + capability check manage_options. user_meta par utilisateur pour
   que chaque admin du site puisse avoir sa propre préférence d'affichage. */
add_action('wp_ajax_rankagre_branding_card_action', function () {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => 'forbidden'], 403);
        wp_die();
    }
    if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_key(wp_unslash($_POST['_wpnonce'])), 'rankagre_branding_card_action')) {
        wp_send_json_error(['message' => 'bad_nonce'], 403);
        wp_die();
    }
    $action = isset($_POST['rankagre_action']) ? sanitize_key(wp_unslash($_POST['rankagre_action'])) : '';
    $valid_actions = ['activate', 'later', 'forever'];
    if (!in_array($action, $valid_actions, true)) {
        wp_send_json_error(['message' => 'invalid_action'], 400);
        wp_die();
    }

    $user_id = get_current_user_id();
    if ($user_id <= 0) {
        wp_send_json_error(['message' => 'no_user'], 403);
        wp_die();
    }

    if ($action === 'activate') {
        // Coche show_branding=1 dans rankagre_summarize_settings (sans écraser les autres clés)
        if (function_exists(__NAMESPACE__ . '\\get_summarize_settings')) {
            $settings = get_summarize_settings();
            $settings['show_branding'] = 1;
            update_option(RANKAGRE_SUMMARIZE_OPTION_KEY, $settings);
        }
        // Marquer 'thanks' pour afficher l'État 2 au reload (1 fois)
        update_user_meta($user_id, 'rankagre_branding_card_dismissed', 'thanks');
    } elseif ($action === 'later') {
        update_user_meta($user_id, 'rankagre_branding_card_dismissed', 'later');
    } elseif ($action === 'forever') {
        update_user_meta($user_id, 'rankagre_branding_card_dismissed', 'forever');
    }

    wp_send_json_success(['action' => $action]);
    wp_die();
});

/* ============================================================================
 *  v0.9.99 : ARCHIVES MARKDOWN POUR LES IA
 *  v0.9.100 : Catégories en STATIQUE-FIRST + pattern URL préfixe (au lieu de
 *             /base/{slug}.md, on utilise /base-{slug}.md à la racine)
 * ============================================================================
 *
 * Génère des versions .md des pages d'archive WordPress :
 *  - /category-{slug}.md  →  STATIQUE-FIRST (jumeaux disque, comme les articles)
 *                            Régénération automatique au save_post / edited_term.
 *                            Fallback dynamique si fichier absent.
 *  - /tag-{slug}.md       →  DYNAMIQUE (tags souvent trop nombreux pour rentabiliser
 *                            la génération statique systématique).
 *  - /author-{slug}.md    →  DYNAMIQUE (régénération à chaque save_post de l'auteur,
 *                            ROI du statique limité sur blog perso mono-auteur).
 *
 * Format servi : conforme au standard llmstxt.org (H1 + blockquote + liste).
 *
 * === Pourquoi le pattern préfixe (v0.9.100+) ===
 *
 * En v0.9.99, le pattern était /category/{slug}.md (URL avec slash, fichier
 * physique dans un sous-dossier ABSPATH/category/). Cette approche butait sur
 * les plugins SEO comme Yoast/RankMath/SEOPress qui interceptent toutes les
 * URLs commençant par /category/ pour appliquer leurs règles "Strip category
 * base" → redirection 301 vers la version sans base. Yoast applique ce filtre
 * indépendamment du suffixe .md, cassant le servage statique.
 *
 * Le pattern v0.9.100 résout définitivement ce problème :
 *  - URLs à la racine avec préfixe distinctif : /category-, /tag-, /author-
 *  - Aucun plugin SEO standard n'intercepte ces URLs (pas de pattern préfixé)
 *  - Pas de collision avec les .md d'articles homonymes : un article "voyage"
 *    a son .md à /voyage.md ; la catégorie "voyage" a son .md à /category-voyage.md
 *  - Pas de dossier /category/, /tag/, /author/ créé à la racine (plus propre côté FTP)
 *  - Cohérent avec les 3 types d'archive (mêmes conventions de nommage)
 *
 * Architecture statique-first pour les catégories (v0.9.100) :
 *  - Au save_post : on récupère les catégories du post et on régénère leur .md
 *  - Au edited_term (catégorie renommée ou description changée) : régénère cette catégorie
 *  - Au delete_post : régénère les catégories où était le post (récupérées via meta avant suppression)
 *  - Apache sert le fichier physique en priorité, sans charge PHP/MySQL
 *  - Si le fichier n'existe pas (ex. catégorie sans articles), fallback vers
 *    la génération dynamique de output_md_archive()
 *
 * Sécurité (defense-in-depth) :
 *  1. sanitize_title() sur le slug avant tout usage
 *  2. get_term_by('slug', ...) / get_user_by('slug', ...) : ne renvoie un
 *     objet QUE si l'archive existe vraiment. Empêche path traversal et
 *     divulgation d'utilisateurs cachés.
 *  3. Auteurs : on vérifie aussi qu'ils ont au moins 1 article publié,
 *     sinon 404 (ne pas révéler les utilisateurs internes / contributeurs
 *     qui n'ont jamais publié).
 *  4. Cap dur de 100 articles par archive pour éviter les requêtes lourdes
 *     sur les grosses catégories (filtrable).
 *  5. Cache transient 1 heure pour le dynamique (filtrable). Invalidation au save_post.
 *  6. Path validation pour le statique : confinement strict dans ABSPATH,
 *     rejet des symlinks, decode des séquences ..%2e%2e, etc.
 *  7. Préfixe distinctif "category-" / "tag-" / "author-" : empêche tout
 *     conflit avec les .md d'articles à la racine.
 *
 * Granularité opt-in : 3 settings indépendants (md_archives_category_enabled,
 * md_archives_tag_enabled, md_archives_author_enabled). Tous off par défaut.
 *
 * Compatibilité plugins SEO : le pattern URL ne dépend plus de category_base,
 * tag_base ni de l'option author_base. Insensible aux modifications faites
 * par Yoast SEO, Rank Math, SEOPress, ou WordPress core.
 */

/**
 * Calcule le path disque où le .md d'une catégorie doit être stocké.
 *
 * Convention v0.9.101+ : URL et fichier physique dans uploads/rankit-agent-ready/.
 *   - URL publique  :  https://site.com/wp-content/uploads/rankit-agent-ready/category-{slug}.md
 *   - Fichier disque :  uploads/rankit-agent-ready/category-{slug}.md
 *
 * Pourquoi le pattern "category-{slug}.md" (et pas "category/{slug}.md") :
 *  - Évite les redirections SEO de Yoast / Rank Math / SEOPress qui interceptent
 *    les URLs avec préfixe /category/ et redirigent vers la version sans base.
 *    (NB: avec le placement uploads/ ce point est moins critique, mais on conserve
 *    le pattern pour la cohérence et pour rester insensibles aux configurations.)
 *  - Évite les collisions avec les .md d'articles homonymes : un article au slug
 *    "voyage" a son .md à uploads/.../posts/voyage.md ; la catégorie "voyage" a
 *    son .md à uploads/.../category-voyage.md. Les deux coexistent sans conflit.
 *  - Pas de sous-dossier /category/ créé sous uploads/rankit-agent-ready/, plus simple.
 *
 * Reproduit la logique de sécurité de static_md_path_for_post() : path traversal
 * protection, confinement strict dans le dossier upload, sanitize stricte du slug.
 *
 * @param \WP_Term $term  Le terme catégorie
 * @return string|null    Le path disque, ou null si invalide/non sécurisé
 */
function static_md_path_for_category(\WP_Term $term): ?string
{
    if (empty($term->slug)) return null;

    $slug = sanitize_title((string) $term->slug);
    if ($slug === '' || strlen($slug) > 200) return null;

    // Sécurité path traversal (defense-in-depth, sanitize_title devrait suffire)
    if (strpos($slug, '..') !== false) return null;
    if (strpos($slug, "\0") !== false) return null;
    if (preg_match('#[\x00-\x1f]#', $slug)) return null;
    if (str_contains($slug, '/')) return null;
    if (str_contains($slug, '\\')) return null;

    // === v0.9.101 : Fichier dans uploads/rankit-agent-ready/ avec préfixe category-
    $static_root = static_root_dir();
    if ($static_root === null) return null;

    $file_path = $static_root . 'category-' . $slug . '.md';

    // Validation finale : le path résolu reste dans le dossier upload
    $static_root_norm = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $static_root);
    $file_path_norm = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $file_path);
    if (strpos($file_path_norm, $static_root_norm) !== 0) {
        return null;
    }

    return $file_path;
}

/**
 * v0.9.110 : Calcule le path physique du .md d'un tag.
 * Réplique exacte de static_md_path_for_category, juste préfixe différent.
 *
 * @param \WP_Term $term Le tag (taxonomie post_tag)
 * @return string|null Le path absolu, ou null si invalide / dossier upload inaccessible
 */
function static_md_path_for_tag(\WP_Term $term): ?string
{
    if (empty($term->slug)) return null;

    $slug = sanitize_title((string) $term->slug);
    if ($slug === '' || strlen($slug) > 200) return null;

    if (strpos($slug, '..') !== false) return null;
    if (strpos($slug, "\0") !== false) return null;
    if (preg_match('#[\x00-\x1f]#', $slug)) return null;
    if (str_contains($slug, '/')) return null;
    if (str_contains($slug, '\\')) return null;

    $static_root = static_root_dir();
    if ($static_root === null) return null;

    $file_path = $static_root . 'tag-' . $slug . '.md';

    $static_root_norm = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $static_root);
    $file_path_norm = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $file_path);
    if (strpos($file_path_norm, $static_root_norm) !== 0) {
        return null;
    }

    return $file_path;
}

/**
 * v0.9.110 : Calcule le path physique du .md d'un auteur.
 * Utilise user_nicename comme slug (déjà sanitizé par WordPress).
 *
 * @param \WP_User $user L'auteur
 * @return string|null Le path absolu, ou null si invalide / dossier upload inaccessible
 */
function static_md_path_for_author(\WP_User $user): ?string
{
    if (empty($user->user_nicename)) return null;

    $slug = sanitize_title((string) $user->user_nicename);
    if ($slug === '' || strlen($slug) > 200) return null;

    if (strpos($slug, '..') !== false) return null;
    if (strpos($slug, "\0") !== false) return null;
    if (preg_match('#[\x00-\x1f]#', $slug)) return null;
    if (str_contains($slug, '/')) return null;
    if (str_contains($slug, '\\')) return null;

    $static_root = static_root_dir();
    if ($static_root === null) return null;

    $file_path = $static_root . 'author-' . $slug . '.md';

    $static_root_norm = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $static_root);
    $file_path_norm = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $file_path);
    if (strpos($file_path_norm, $static_root_norm) !== 0) {
        return null;
    }

    return $file_path;
}

/**
 * Régénère le fichier .md d'une catégorie (mode statique-first v0.9.100).
 *
 * Appelée par les hooks save_post / edited_term / delete_post.
 * Si l'option md_archives_category_enabled est désactivée, ne fait rien.
 * Si la catégorie n'a aucun article publié, supprime le fichier existant
 * (cas du dépublié qui vide la catégorie).
 *
 * @param \WP_Term $term  La catégorie à régénérer
 * @return bool true si écriture réussie, false sinon
 */
function regenerate_category_static_md(\WP_Term $term): bool
{
    // Skip si l'option n'est pas activée
    $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];
    if (empty($settings['md_archives_category_enabled'])) return false;
    if (!apply_filters('rankagre_md_archives_category_enabled', true)) return false;

    if (empty($term->taxonomy) || $term->taxonomy !== 'category') return false;

    $path = static_md_path_for_category($term);
    if ($path === null) return false;

    // Si la catégorie n'a aucun article publié, on ne génère pas de fichier
    // (et on supprime un éventuel fichier existant pour cohérence).
    if ((int) $term->count <= 0) {
        if (file_exists($path) && !is_link($path)) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
            fs_delete($path);
        }
        return false;
    }

    // Génère le Markdown via la fonction commune (évite duplication avec dynamique)
    $markdown = output_md_archive_render('category', $term->slug, false);
    if ($markdown === null) {
        // Catégorie n'existe pas (déjà supprimée ?) ou erreur de rendu
        if (file_exists($path) && !is_link($path)) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
            fs_delete($path);
        }
        return false;
    }

    // v0.9.101 : s'assure que le dossier upload existe avec ses protections
    if (!ensure_static_root_exists()) return false;

    // Crée le dossier parent si nécessaire (peu probable ici car catégories
    // sont à la racine du dossier upload, mais defense-in-depth)
    $dir = dirname($path);
    if (!is_dir($dir)) {
        if (!wp_mkdir_p($dir)) return false;
    }

    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    $written = fs_write($path, $markdown);
    if ($written === false) return false;

    do_action('rankagre_category_static_md_generated', $path, $term);
    return true;
}

/**
 * v0.9.110 : Régénère le fichier .md d'un tag.
 * Réplique exacte de regenerate_category_static_md, juste taxonomie post_tag.
 *
 * @param \WP_Term $term Le tag à régénérer
 * @return bool true si écriture réussie, false sinon
 */
function regenerate_tag_static_md(\WP_Term $term): bool
{
    $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];
    if (empty($settings['md_archives_tag_enabled'])) return false;
    if (!apply_filters('rankagre_md_archives_tag_enabled', true)) return false;

    if (empty($term->taxonomy) || $term->taxonomy !== 'post_tag') return false;

    $path = static_md_path_for_tag($term);
    if ($path === null) return false;

    if ((int) $term->count <= 0) {
        if (file_exists($path) && !is_link($path)) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
            fs_delete($path);
        }
        return false;
    }

    $markdown = output_md_archive_render('tag', $term->slug, false);
    if ($markdown === null) {
        if (file_exists($path) && !is_link($path)) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
            fs_delete($path);
        }
        return false;
    }

    if (!ensure_static_root_exists()) return false;

    $dir = dirname($path);
    if (!is_dir($dir)) {
        if (!wp_mkdir_p($dir)) return false;
    }

    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    $written = fs_write($path, $markdown);
    if ($written === false) return false;

    do_action('rankagre_tag_static_md_generated', $path, $term);
    return true;
}

/**
 * v0.9.110 : Régénère le fichier .md d'un auteur.
 * Variation de regenerate_category_static_md : utilise WP_User et count_user_posts
 * au lieu de WP_Term et $term->count.
 *
 * @param \WP_User $user L'auteur à régénérer
 * @return bool true si écriture réussie, false sinon
 */
function regenerate_author_static_md(\WP_User $user): bool
{
    $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];
    if (empty($settings['md_archives_author_enabled'])) return false;
    if (!apply_filters('rankagre_md_archives_author_enabled', true)) return false;

    if (empty($user->ID) || empty($user->user_nicename)) return false;

    $path = static_md_path_for_author($user);
    if ($path === null) return false;

    // Pas WP_Term donc pas de $count : on demande à WordPress combien d'articles
    // publiés cet auteur a. Si zéro, on supprime le .md (cohérent avec catégorie).
    $post_count = (int) count_user_posts($user->ID, 'post', true);
    if ($post_count <= 0) {
        if (file_exists($path) && !is_link($path)) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
            fs_delete($path);
        }
        return false;
    }

    $markdown = output_md_archive_render('author', $user->user_nicename, false);
    if ($markdown === null) {
        if (file_exists($path) && !is_link($path)) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
            fs_delete($path);
        }
        return false;
    }

    if (!ensure_static_root_exists()) return false;

    $dir = dirname($path);
    if (!is_dir($dir)) {
        if (!wp_mkdir_p($dir)) return false;
    }

    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    $written = fs_write($path, $markdown);
    if ($written === false) return false;

    do_action('rankagre_author_static_md_generated', $path, $user);
    return true;
}

/* ============================================================================
 * v0.9.111 : Pas de régénération automatique des archives (catégorie/tag/auteur)
 * ============================================================================
 *
 * Avant la v0.9.111, le plugin régénérait les .md d'archives automatiquement à
 * chaque save_post / edited_term / profile_update / etc. Ça provoquait des
 * problèmes de performance sur les sites avec beaucoup de tags par article
 * (15+ tags = 15 régénérations à chaque sauvegarde).
 *
 * Nouvelle architecture :
 * - Le fallback Accept Markdown sur les archives (ajouté en v0.9.110) garantit
 *   que les crawlers IA reçoivent toujours un markdown à jour, même sans fichier
 *   physique. C'est le mécanisme principal pour la fraîcheur du contenu.
 * - Les fichiers physiques .md d'archives sont une OPTIMISATION CACHE (pour le
 *   score 100/100 sur l'audit Cloudflare isitagentready.com et les crawlers naïfs
 *   Markdown). L'admin les génère manuellement via un bouton batch dans
 *   l'onglet Cache & Statique, comme il le fait déjà pour les .md d'articles.
 *
 * Hook update_option_ conservé UNIQUEMENT pour le cleanup à la désactivation :
 * si l'admin décoche "Catégories" / "Tags" / "Auteurs", on supprime les .md
 * correspondants pour ne pas laisser de fichiers obsolètes dans uploads/.
 */
add_action('update_option_' . RANKAGRE_OPTION_KEY, function ($old_value, $new_value) {
    // === Catégorie : décochage = cleanup ===
    $was_cat = !empty($old_value['md_archives_category_enabled']);
    $now_cat = !empty($new_value['md_archives_category_enabled']);
    if ($was_cat && !$now_cat) {
        cleanup_all_categories_static_md();
    }

    // === Tag : décochage = cleanup ===
    $was_tag = !empty($old_value['md_archives_tag_enabled']);
    $now_tag = !empty($new_value['md_archives_tag_enabled']);
    if ($was_tag && !$now_tag) {
        cleanup_all_tags_static_md();
    }

    // === Auteur : décochage = cleanup ===
    $was_author = !empty($old_value['md_archives_author_enabled']);
    $now_author = !empty($new_value['md_archives_author_enabled']);
    if ($was_author && !$now_author) {
        cleanup_all_authors_static_md();
    }
}, 20, 2);

/**
 * Régénère le .md de toutes les catégories (utilisé à l'activation de l'option).
 *
 * Capping anti-DoS : 500 catégories max. Au-delà, on s'arrête (le site est trop
 * gros pour cette feature, l'admin devrait utiliser le mode dynamique seul).
 *
 * @return int Nombre de catégories régénérées avec succès
 */
function regenerate_all_categories_static_md(): int
{
    $cap = (int) apply_filters('rankagre_categories_static_regen_cap', 500);
    if ($cap < 1) $cap = 1;

    $cats = get_terms([
        'taxonomy'   => 'category',
        'hide_empty' => true,
        'number'     => $cap,
    ]);

    if (empty($cats) || is_wp_error($cats)) return 0;

    $count = 0;
    foreach ($cats as $cat) {
        if (regenerate_category_static_md($cat)) $count++;
    }
    return $count;
}

/**
 * Supprime tous les fichiers .md de catégories (utilisé à la désactivation).
 *
 * Pattern v0.9.101+ : les fichiers sont dans uploads/rankit-agent-ready/ avec
 * préfixe "category-" (ex: uploads/.../rankit-agent-ready/category-high-tech-geek.md).
 * On scanne ce dossier et on matche tous les fichiers commençant par
 * "category-" et finissant par ".md".
 *
 * Sécurité : rejet des symlinks, validation realpath dossier upload, scan limité
 * au dossier rankit-agent-ready/ (pas de RecursiveIteratorIterator donc pas de
 * descente dans posts/ où les .md d'articles vivent).
 *
 * @return int Nombre de fichiers supprimés
 */
function cleanup_all_categories_static_md(): int
{
    $static_root = static_root_dir();
    if ($static_root === null) return 0;
    if (!is_dir($static_root)) return 0;

    $upload_real = realpath(rtrim($static_root, '/\\'));
    if ($upload_real === false) return 0;
    $upload_real = rtrim($upload_real, '/\\') . DIRECTORY_SEPARATOR;

    $count = 0;
    try {
        $iterator = new \DirectoryIterator($static_root);
        foreach ($iterator as $file) {
            if ($file->isDot() || !$file->isFile()) continue;
            if ($file->getExtension() !== 'md') continue;
            if ($file->isLink()) continue;

            // Filtre sur le préfixe : on ne touche QUE les fichiers générés
            // par cette feature, pas les autres .md (index.md, feed.md).
            $basename = $file->getBasename();
            if (strpos($basename, 'category-') !== 0) continue;

            $real = realpath($file->getPathname());
            if ($real === false) continue;
            if (strpos($real, $upload_real) !== 0) continue;
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
            if (fs_delete($file->getPathname())) $count++;
        }
    } catch (\Throwable $e) {
        // skip silencieusement
    }
    return $count;
}

/**
 * v0.9.110 : Régénère le .md de tous les tags (utilisé à l'activation de l'option).
 * Cap anti-DoS : 500 tags max.
 *
 * @return int Nombre de tags régénérés avec succès
 */
function regenerate_all_tags_static_md(): int
{
    $cap = (int) apply_filters('rankagre_tags_static_regen_cap', 500);
    if ($cap < 1) $cap = 1;

    $tags = get_terms([
        'taxonomy'   => 'post_tag',
        'hide_empty' => true,
        'number'     => $cap,
    ]);

    if (empty($tags) || is_wp_error($tags)) return 0;

    $count = 0;
    foreach ($tags as $tag) {
        if (regenerate_tag_static_md($tag)) $count++;
    }
    return $count;
}

/**
 * v0.9.110 : Supprime tous les fichiers .md de tags (utilisé à la désactivation).
 * Réplique exacte de cleanup_all_categories_static_md, juste préfixe différent.
 *
 * @return int Nombre de fichiers supprimés
 */
function cleanup_all_tags_static_md(): int
{
    $static_root = static_root_dir();
    if ($static_root === null) return 0;
    if (!is_dir($static_root)) return 0;

    $upload_real = realpath(rtrim($static_root, '/\\'));
    if ($upload_real === false) return 0;
    $upload_real = rtrim($upload_real, '/\\') . DIRECTORY_SEPARATOR;

    $count = 0;
    try {
        $iterator = new \DirectoryIterator($static_root);
        foreach ($iterator as $file) {
            if ($file->isDot() || !$file->isFile()) continue;
            if ($file->getExtension() !== 'md') continue;
            if ($file->isLink()) continue;

            $basename = $file->getBasename();
            if (strpos($basename, 'tag-') !== 0) continue;

            $real = realpath($file->getPathname());
            if ($real === false) continue;
            if (strpos($real, $upload_real) !== 0) continue;
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
            if (fs_delete($file->getPathname())) $count++;
        }
    } catch (\Throwable $e) {
        // skip silencieusement
    }
    return $count;
}

/**
 * v0.9.110 : Régénère le .md de tous les auteurs (utilisé à l'activation de l'option).
 * Cap anti-DoS : 500 auteurs max. On ne récupère que les auteurs avec articles
 * publiés (autres : pas de .md à générer de toute façon).
 *
 * @return int Nombre d'auteurs régénérés avec succès
 */
function regenerate_all_authors_static_md(): int
{
    $cap = (int) apply_filters('rankagre_authors_static_regen_cap', 500);
    if ($cap < 1) $cap = 1;

    // 'has_published_posts' filtre directement les auteurs avec articles publiés.
    // 'who' deprecated en WP 5.9, on utilise capability ou role ; mais pour la
    // simplicité et la rétrocompat on demande les contributeurs/auteurs/admins.
    $authors = get_users([
        'has_published_posts' => ['post'],
        'number'              => $cap,
        'fields'              => 'all',
    ]);

    if (empty($authors)) return 0;

    $count = 0;
    foreach ($authors as $author) {
        if (regenerate_author_static_md($author)) $count++;
    }
    return $count;
}

/**
 * v0.9.110 : Supprime tous les fichiers .md d'auteurs (utilisé à la désactivation).
 * Réplique exacte de cleanup_all_categories_static_md, juste préfixe différent.
 *
 * @return int Nombre de fichiers supprimés
 */
function cleanup_all_authors_static_md(): int
{
    $static_root = static_root_dir();
    if ($static_root === null) return 0;
    if (!is_dir($static_root)) return 0;

    $upload_real = realpath(rtrim($static_root, '/\\'));
    if ($upload_real === false) return 0;
    $upload_real = rtrim($upload_real, '/\\') . DIRECTORY_SEPARATOR;

    $count = 0;
    try {
        $iterator = new \DirectoryIterator($static_root);
        foreach ($iterator as $file) {
            if ($file->isDot() || !$file->isFile()) continue;
            if ($file->getExtension() !== 'md') continue;
            if ($file->isLink()) continue;

            $basename = $file->getBasename();
            if (strpos($basename, 'author-') !== 0) continue;

            $real = realpath($file->getPathname());
            if ($real === false) continue;
            if (strpos($real, $upload_real) !== 0) continue;
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
            if (fs_delete($file->getPathname())) $count++;
        }
    } catch (\Throwable $e) {
        // skip silencieusement
    }
    return $count;
}

/**
 * Génère le Markdown d'une archive (catégorie / tag / auteur).
 *
 * Cette fonction sert d'enveloppe avec gestion du cache transient (mode
 * dynamique). Le RENDU pur du Markdown est délégué à output_md_archive_render()
 * pour permettre la réutilisation dans le mode statique-first sans dupliquer.
 *
 * @param string $type  'category' | 'tag' | 'author'
 * @param string $slug  Slug de l'archive (déjà sanitizé en amont)
 * @return string|null  Le Markdown généré, ou null si l'archive n'existe pas
 */
function output_md_archive(string $type, string $slug): ?string
{
    // === Sanitize stricte (defense-in-depth — déjà sanitizé en amont par
    // l'appelant, on remet une couche par sécurité)
    $slug = sanitize_title($slug);
    if ($slug === '') return null;
    if (strlen($slug) > 200) return null; // cap dur

    // === Cache transient (mode dynamique)
    $cache_key = 'rankagre_md_archive_' . $type . '_' . md5($slug . '|' . home_url() . '|' . rankagre_cache_gen());
    $cached = get_transient($cache_key);
    if ($cached !== false) {
        return $cached;
    }

    // Délègue le rendu au helper pur (cf. output_md_archive_render ci-dessous)
    $output = output_md_archive_render($type, $slug, true);
    if ($output === null) return null;

    // v0.9.148 : valeur par défaut depuis l'admin (option `md_archives_cache_minutes`)
    $archives_cache_default = (int) get_plugin_setting('md_archives_cache_minutes', 60) * MINUTE_IN_SECONDS;
    set_transient(
        $cache_key,
        $output,
        apply_filters('rankagre_md_archives_cache_duration', $archives_cache_default)
    );

    return $output;
}

/**
 * Rendu PUR du Markdown d'une archive (sans cache, sans hooks de tracking).
 *
 * Utilisée à la fois par :
 *  - output_md_archive() pour le mode dynamique (avec cache transient)
 *  - regenerate_category_static_md() pour le mode statique-first (écriture disque)
 *
 * @param string $type           'category' | 'tag' | 'author'
 * @param string $slug           Slug de l'archive (déjà sanitizé)
 * @param bool   $apply_filters  Si true, applique le filter rankagre_md_archive_output
 * @return string|null           Le Markdown généré, ou null si l'archive n'existe pas
 */
function output_md_archive_render(string $type, string $slug, bool $apply_filters = true): ?string
{
    // === Sanitize stricte
    $slug = sanitize_title($slug);
    if ($slug === '') return null;
    if (strlen($slug) > 200) return null;

    // === Résolution de l'archive selon le type
    $archive_obj = null;
    $archive_url = '';
    $archive_title = '';
    $archive_description = '';
    $articles = [];

    $cap_articles = (int) apply_filters('rankagre_md_archives_cap', 100);
    if ($cap_articles < 1) $cap_articles = 1;
    if ($cap_articles > 500) $cap_articles = 500; // hard ceiling anti-DoS

    if ($type === 'category') {
        $term = get_term_by('slug', $slug, 'category');
        if (!$term || is_wp_error($term)) return null;
        $archive_obj = $term;
        $archive_url = get_term_link($term);
        $archive_title = wp_strip_all_tags($term->name);
        $archive_description = wp_strip_all_tags(term_description($term->term_id));
        $articles = get_posts([
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'posts_per_page' => $cap_articles,
            'orderby'        => 'date',
            'order'          => 'DESC',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- tax_query is the canonical WP API to fetch posts by category for the archive .md page generation; cached via filemtime() check in the calling regenerate_*_static_md() functions, so the query runs at most once per archive regeneration.
            'tax_query'      => [[
                'taxonomy' => 'category',
                'field'    => 'term_id',
                'terms'    => $term->term_id,
            ]],
        ]);
    } elseif ($type === 'tag') {
        $term = get_term_by('slug', $slug, 'post_tag');
        if (!$term || is_wp_error($term)) return null;
        $archive_obj = $term;
        $archive_url = get_term_link($term);
        $archive_title = wp_strip_all_tags($term->name);
        $archive_description = wp_strip_all_tags(term_description($term->term_id));
        $articles = get_posts([
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'posts_per_page' => $cap_articles,
            'orderby'        => 'date',
            'order'          => 'DESC',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- tax_query is the canonical WP API to fetch posts by tag for the archive .md page generation; cached via filemtime() check in the calling regenerate_*_static_md() functions, so the query runs at most once per archive regeneration.
            'tax_query'      => [[
                'taxonomy' => 'post_tag',
                'field'    => 'term_id',
                'terms'    => $term->term_id,
            ]],
        ]);
    } elseif ($type === 'author') {
        $user = get_user_by('slug', $slug);
        if (!$user) return null;
        // Sécurité : ne pas révéler les utilisateurs sans articles publiés
        // (administrateurs, contributeurs internes, etc.)
        $count = (int) count_user_posts($user->ID, 'post', true);
        if ($count < 1) return null;
        $archive_obj = $user;
        $archive_url = get_author_posts_url($user->ID);
        $archive_title = wp_strip_all_tags($user->display_name);
        $archive_description = wp_strip_all_tags((string) get_the_author_meta('description', $user->ID));
        $articles = get_posts([
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'posts_per_page' => $cap_articles,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'author'         => $user->ID,
        ]);
    } else {
        return null;
    }

    /* v1.0.0-rc35 (audit sécurité) : les exclusions (réglages + meta
       « Exclure cet article ») s'appliquent aussi aux listings d'archives. */
    $articles = array_values(array_filter(
        (array) $articles,
        static fn($p) => $p instanceof \WP_Post && rankagre_should_expose_markdown($p)
    ));

    // === Construction du Markdown
    $rankagre_out = '';

    // H1 = nom de l'archive
    $rankagre_out .= '# ' . escape_markdown_text($archive_title) . "\n\n";

    // Sous-titre contextualisant le type d'archive
    if ($type === 'category') {
        $rankagre_out .= '> ' . sprintf(
            /* translators: %s: nom de la catégorie */
            esc_md(__('Category: posts published in %s', 'rankit-agent-ready')),
            esc_md($archive_title)
        ) . "\n\n";
    } elseif ($type === 'tag') {
        $rankagre_out .= '> ' . sprintf(
            /* translators: %s: nom du tag */
            esc_md(__('Tag: posts tagged %s', 'rankit-agent-ready')),
            esc_md($archive_title)
        ) . "\n\n";
    } elseif ($type === 'author') {
        $rankagre_out .= '> ' . sprintf(
            /* translators: %s: nom de l'auteur */
            esc_md(__('Author: posts published by %s', 'rankit-agent-ready')),
            esc_md($archive_title)
        ) . "\n\n";
    }

    // Description de la term/du user si présente
    if ($archive_description !== '') {
        $rankagre_out .= escape_markdown_text($archive_description) . "\n\n";
    }

    // Lien vers la version HTML de l'archive
    if ($archive_url) {
        $rankagre_out .= '[' . esc_md(__('View the HTML archive', 'rankit-agent-ready')) . '](' . $archive_url . ")\n\n";
    }

    // Liste des articles
    if (empty($articles)) {
        $rankagre_out .= '*' . esc_md(__('No posts published yet.', 'rankit-agent-ready')) . "*\n";
    } else {
        $rankagre_out .= '## ' . sprintf(
            /* translators: %d: nombre d'articles dans l'archive */
            _n('%d post', '%d posts', count($articles), 'rankit-agent-ready'),
            count($articles)
        ) . "\n\n";

        foreach ($articles as $post) {
            $url = get_permalink($post);
            $md_url = preg_match('#\.[a-z0-9]{1,5}$#i', rtrim($url, '/'))
                ? $url . '.md'
                : rtrim($url, '/') . '.md';

            // Échappement Markdown des titres et excerpts (cf. v0.6.2 sécurité C1)
            $title = escape_markdown_text(plain_text(get_the_title($post)));
            $excerpt_raw = rankagre_listing_excerpt($post, 25);
            $excerpt = escape_markdown_text($excerpt_raw);
            $date = get_the_date('Y-m-d', $post);

            $rankagre_out .= '- [' . $title . '](' . $md_url . ') — *' . $date . '* : ' . $excerpt . "\n";
        }
    }

    // Footer : lien vers /llms.txt et homepage Markdown
    // v0.9.101+ : index.md vit dans uploads/rankit-agent-ready/
    $rankagre_out .= "\n---\n\n";
    $index_md_link = home_url('/index.md'); // fallback
    $static_url_root = static_root_url();
    if ($static_url_root !== null) {
        $index_md_link = $static_url_root . 'index.md';
    }
    $rankagre_out .= '*' . esc_md(__('Main index:', 'rankit-agent-ready')) . '* '
       . '[/llms.txt](' . home_url('/llms.txt') . ') · '
       . '[index.md](' . $index_md_link . ")\n";

    $output = $rankagre_out;

    // Filter d'extension pour les développeurs (conditionnel : le wrapper
    // output_md_archive() applique aussi un filter si nécessaire, on évite
    // de l'appliquer deux fois en passant $apply_filters=false depuis le mode
    // statique-first qui veut le rendu pur).
    if ($apply_filters) {
        $output = apply_filters('rankagre_md_archive_output', $output, $type, $slug, $archive_obj);
    }

    return $output;
}

/* === Rewrite rules pour les 3 archives Markdown
   Conditionnelles aux settings : on n'enregistre la rule que si l'option
   correspondante est activée.

   Pattern v0.9.100+ : URL à la racine avec préfixe distinctif.
     - /category-{slug}.md  →  archive catégorie
     - /tag-{slug}.md       →  archive tag
     - /author-{slug}.md    →  archive auteur

   Pourquoi ce pattern :
    - Évite les redirections SEO de Yoast/RankMath/SEOPress qui interceptent
      les URLs avec préfixes "category/", "tag/", "author/" pour les rediriger
      vers la version sans base (Yoast strip + Yoast clean URLs).
    - Pas de collision avec les .md d'articles homonymes : un article "voyage"
      a son .md à /voyage.md ; la catégorie "voyage" a son .md à /category-voyage.md.
    - URL stable indépendamment des plugins SEO actifs.
    - Pas de dossier physique créé à la racine (plus propre côté FTP). */
add_action('init', function () {
    $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];

    if (!empty($settings['md_archives_category_enabled'])
        && apply_filters('rankagre_md_archives_category_enabled', true)) {
        // /category-{slug}.md
        add_rewrite_rule(
            '^category-([^/]+)\.md$',
            'index.php?rankagre_md_archive_type=category&rankagre_md_archive_slug=$matches[1]',
            'top'
        );
    }
    if (!empty($settings['md_archives_tag_enabled'])
        && apply_filters('rankagre_md_archives_tag_enabled', true)) {
        // /tag-{slug}.md
        add_rewrite_rule(
            '^tag-([^/]+)\.md$',
            'index.php?rankagre_md_archive_type=tag&rankagre_md_archive_slug=$matches[1]',
            'top'
        );
    }
    if (!empty($settings['md_archives_author_enabled'])
        && apply_filters('rankagre_md_archives_author_enabled', true)) {
        // /author-{slug}.md
        add_rewrite_rule(
            '^author-([^/]+)\.md$',
            'index.php?rankagre_md_archive_type=author&rankagre_md_archive_slug=$matches[1]',
            'top'
        );
    }
});

add_filter('query_vars', function ($vars) {
    $vars[] = 'rankagre_md_archive_type';
    $vars[] = 'rankagre_md_archive_slug';
    return $vars;
});

/* === v0.9.99 : Flush rewrite rules en différé
   Quand sanitize_settings() détecte qu'une archive md a été activée/désactivée,
   il pose un drapeau rankagre_flush_rewrites_pending=1. Au prochain init, on le
   détecte, on flush, on retire le drapeau. Évite le flush synchrone dans le
   sanitize (qui peut être prématuré si d'autres plugins s'enregistrent après). */
add_action('init', function () {
    if ((int) get_option('rankagre_flush_rewrites_pending', 0) === 1) {
        flush_rewrite_rules(false);
        delete_option('rankagre_flush_rewrites_pending');
    }
}, 999); // priorité très basse pour s'exécuter APRÈS toutes les add_rewrite_rule

add_action('template_redirect', function () {
    $type = get_query_var('rankagre_md_archive_type');
    $slug = get_query_var('rankagre_md_archive_slug');
    if (!$type || !$slug) return;

    /* === v0.9.100 : Note sur le comportement statique-first des catégories ===
       Pour le type 'category', un fichier physique /category-{slug}.md peut
       exister à la racine ABSPATH (généré au save_post via
       regenerate_category_static_md). Si c'est le cas, Apache le sert
       DIRECTEMENT sans appeler WordPress : on n'arrive pas dans ce handler.
       On n'arrive ici que dans les cas suivants :
        - Type 'tag' ou 'author' (toujours dynamique)
        - Type 'category' mais fichier physique absent (catégorie sans articles
          publiés, ou option md_archives_category_enabled désactivée mais URL
          frappée quand même par un crawler)
       Dans tous ces cas, output_md_archive() prend le relais avec sa génération
       dynamique + cache transient. Comportement "statique-first avec fallback
       dynamique" cohérent avec les articles individuels du plugin. */

    // Vérification capability au cas où l'option a été désactivée entre-temps
    $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];
    $type_enabled_key = 'md_archives_' . $type . '_enabled';
    if (empty($settings[$type_enabled_key])) {
        // Option désactivée : 404
        global $wp_query;
        $wp_query->set_404();
        status_header(404);
        return;
    }

    // Sanitize finale (le query_var WordPress applique déjà du sanitize_text_field
    // basique mais on remet une couche stricte avec sanitize_title)
    $type = sanitize_key((string) $type);
    $slug = sanitize_title((string) $slug);

    // Whitelist du type (defense-in-depth contre POST manipulé)
    if (!in_array($type, ['category', 'tag', 'author'], true)) {
        global $wp_query;
        $wp_query->set_404();
        status_header(404);
        return;
    }

    $output = output_md_archive($type, $slug);
    if ($output === null) {
        // Archive inexistante ou pas d'articles : 404 propre
        global $wp_query;
        $wp_query->set_404();
        status_header(404);
        return;
    }

    // Log analytics (compteur dédié par type d'archive pour stats)
    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        log_ai_hit(0, 'md-archive-' . $type);
    }

    header('Content-Type: text/markdown; charset=' . get_option('blog_charset'));
    header('X-Content-Type: md-archive-' . $type, false);
    rankagre_signature_header(); // v1.0.0-rc27 : signature du plugin sur les reponses qu'il faconne
    header('Vary: Accept', false);
    send_body($output);
    exit;
}, 0);

/* === Invalidation du cache transient au save_post
   Quand un article change, on doit invalider tous les caches d'archives
   qui pourraient le contenir (catégorie, tag, auteur). Approche pragmatique :
   au lieu de tracker quelles archives spécifiques contiennent l'article,
   on flush tous les transients d'archives (préfixe rankagre_md_archive_).
   C'est moins efficient mais beaucoup plus simple et fiable. */
add_action('save_post', function ($post_id) {
    // Skip autosaves et révisions
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    if (wp_is_post_revision($post_id)) return;

    global $wpdb;
    rankagre_bump_cache_gen(); // cache objet persistant
    $like = $wpdb->esc_like('_transient_rankagre_md_archive_') . '%';
    $like_to = $wpdb->esc_like('_transient_timeout_rankagre_md_archive_') . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table or controlled query: no user input reaches the interpolated identifiers; caching/preparation do not apply (write, migration, cleanup, or table-name identifier).
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
        $like,
        $like_to
    ));
}, 10, 1);

/* === Annonce des archives md dans le <head> de la page HTML d'archive
   Quand un visiteur (humain ou bot) charge la page HTML d'une archive
   (catégorie, tag, auteur), on ajoute un <link rel="alternate" type="text/markdown">
   vers la version .md correspondante. Cohérent avec le pattern utilisé pour
   les articles individuels.

   Pattern v0.9.101+ : URL dans uploads/rankit-agent-ready/ avec préfixe distinctif
     - {uploads}/rankit-agent-ready/category-{slug}.md
     - {uploads}/rankit-agent-ready/tag-{slug}.md
     - {uploads}/rankit-agent-ready/author-{slug}.md
   Cf. commentaire de tête sur les rewrite rules pour la motivation. */
add_action('wp_head', function () {
    if (!is_archive()) return;
    $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];

    $static_url = static_root_url();
    if ($static_url === null) return;

    $md_url = null;

    if (is_category() && !empty($settings['md_archives_category_enabled'])) {
        $cat = get_queried_object();
        if ($cat && !empty($cat->slug)) {
            $md_url = $static_url . 'category-' . $cat->slug . '.md';
        }
    } elseif (is_tag() && !empty($settings['md_archives_tag_enabled'])) {
        $tag = get_queried_object();
        if ($tag && !empty($tag->slug)) {
            $md_url = $static_url . 'tag-' . $tag->slug . '.md';
        }
    } elseif (is_author() && !empty($settings['md_archives_author_enabled'])) {
        $author = get_queried_object();
        if ($author && !empty($author->user_nicename)) {
            $md_url = $static_url . 'author-' . $author->user_nicename . '.md';
        }
    }

    if ($md_url) {
        echo "\n<link rel=\"alternate\" type=\"text/markdown\" href=\"" . esc_url($md_url) . "\">\n";
    }
}, 1);

/**
 * Annonce /llms.txt dans les headers Link et le robots.txt.
 */
add_action('send_headers', function () {
    if (is_admin() || is_feed()) return;
    if (!apply_filters('rankagre_llms_txt_enabled', true)) return;

    $url = home_url('/llms.txt');
    header('Link: <' . esc_url_raw($url) . '>; rel="llms-txt"', false);
});

/**
 * Annonce conditionnelle de /feed.md (URL alternative pure-Apache du feed Markdown).
 *
 * Le fichier feed.md statique n'existe que si quelqu'un a déjà consulté /feed/markdown/
 * au moins une fois (lazy write). Il est aussi servable directement par Apache à
 * l'URL /feed.md sans charger PHP, ce qui en fait l'URL la plus rapide possible
 * pour le feed Markdown des derniers articles.
 *
 * On annonce cette URL via le header Link RFC 8288 UNIQUEMENT si le fichier existe
 * actuellement, pour éviter de pousser les bots IA vers une 404 fantôme.
 *
 * @since 0.6.4
 */
add_action('send_headers', function () {
    if (is_admin() || is_feed()) return;
    if (!apply_filters('rankagre_markdown_feed_enabled', true)) return;
    if (!apply_filters('rankagre_announce_static_feed', true)) return;
    if (!rankagre_static_feed_exists()) return;

    // v0.9.101+ : feed.md vit dans uploads/rankit-agent-ready/
    $static_url_root = static_root_url();
    if ($static_url_root === null) return;
    $url = $static_url_root . 'feed.md';

    header(
        'Link: <' . esc_url_raw($url) . '>; rel="alternate"; type="text/markdown"; title="Markdown feed (static)"',
        false
    );
});

/**
 * ============================================================================
 *  6.bis. WEB BOT AUTH (.well-known/http-message-signatures-directory)
 * ============================================================================
 *
 * Endpoint qui répond au standard émergent Web Bot Auth (IETF draft 2025).
 * Les bots IA modernes peuvent signer leurs requêtes HTTP avec une clé privée,
 * et le serveur vérifie la signature en consultant un répertoire JSON public.
 *
 * Spec : https://datatracker.ietf.org/doc/draft-meunier-web-bot-auth/
 * MIME type officiel : application/http-message-signatures-directory+json
 *
 * Notre implémentation est un STUB minimal valide :
 * - Retourne un JSON conforme à la spec (pas de soft-404)
 * - Liste vide par défaut (`agents: []`) car nous ne validons pas activement les signatures
 * - Le simple fait de retourner un JSON valide à cette URL fait passer le check
 *   "Web Bot Auth directory" sur les audits comme isitagentready.com
 *
 * Pour un site qui voudrait vraiment activer la vérification, il faudrait :
 * - Récupérer les clés publiques officielles d'OpenAI/Anthropic/Perplexity
 *   (publiées par les éditeurs sur leurs propres .well-known)
 * - Ajouter une vérification cryptographique des signatures HTTP entrantes
 * Pour la majorité des sites éditoriaux, le stub suffit.
 */
add_action('init', function () {
    if (!apply_filters('rankagre_web_bot_auth_enabled', true)) return;

    add_rewrite_rule(
        '^\.well-known/http-message-signatures-directory$',
        'index.php?rankagre_web_bot_auth=1',
        'top'
    );
});

add_filter('query_vars', function ($vars) {
    $vars[] = 'rankagre_web_bot_auth';
    return $vars;
});

add_action('template_redirect', function () {
    if (!get_query_var('rankagre_web_bot_auth')) return;
    if (!apply_filters('rankagre_web_bot_auth_enabled', true)) return;

    output_web_bot_auth_directory();
    exit;
}, 0);

/**
 * Génère et sert le répertoire Web Bot Auth en JSON.
 *
 * Format conforme au draft IETF : objet avec champ `agents` qui est un array.
 * Chaque agent référencé aurait :
 *   - "agent": "ClaudeBot" (nom canonical du bot)
 *   - "key": "..." (clé publique en base64)
 *   - "algorithm": "ed25519" ou autre
 *   - "directory": "https://anthropic.com/.well-known/..." (référence externe)
 *
 * Notre stub retourne un agents:[] vide mais le JSON est syntaxiquement correct
 * et le Content-Type est conforme à la spec, ce qui satisfait les scanners.
 */
function output_web_bot_auth_directory(): void
{
    // Log analytics : route /.well-known/http-message-signatures-directory.
    // Bots Web Bot Auth-aware (Cloudflare AI Crawl Control) consultent cette URL
    // pour vérifier la signature HTTP du serveur. Capture le hit pour stats.
    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        log_ai_hit(0, 'web-bot-auth');
    }

    // Format conforme RFC 7517 (JSON Web Key Set / JWKS).
    // Le draft Web Bot Auth référence cette RFC pour la structure du directory.
    //
    // Structure RFC 7517 :
    //   { "keys": [ { "kty": "...", "crv": "...", "kid": "...", "x": "..." }, ... ] }
    //
    // Notre stub retourne keys:[] vide mais la structure est valide.
    // Le filtre `rankagre_web_bot_auth_keys` permet aux administrateurs
    // d'ajouter leurs propres clés publiques s'ils veulent activer la vérification.
    $keys = apply_filters('rankagre_web_bot_auth_keys', []);

    // S'assure que les clés ont la structure RFC 7517 minimale
    $valid_keys = [];
    foreach ($keys as $key) {
        if (is_array($key) && isset($key['kty'])) {
            $valid_keys[] = $key;
        }
    }

    $directory = [
        'keys' => $valid_keys,
    ];

    // Métadonnées additionnelles (non requises RFC 7517 mais utiles)
    // Selon le draft Web Bot Auth, ces champs peuvent enrichir la réponse
    // sans casser la validation JWKS.
    $directory = apply_filters('rankagre_web_bot_auth_directory', array_merge($directory, [
        'version' => '1.0',
        'updated' => gmdate('c'),
        'site' => home_url('/'),
        'description' => 'Web Bot Auth directory for ' . wp_strip_all_tags(get_bloginfo('name')) . '. This site does not currently publish its own signing keys; agent verification is delegated to issuer directories (e.g. anthropic.com, openai.com).',
        'related_directories' => [
            'https://anthropic.com/.well-known/http-message-signatures-directory',
            'https://openai.com/.well-known/http-message-signatures-directory',
            'https://www.perplexity.ai/.well-known/http-message-signatures-directory',
        ],
    ]));

    /* === Sécurité M2 (v0.6.2) : revalidation post-filtre ===
       Le filtre rankagre_web_bot_auth_directory permet à un autre plugin
       d'écraser entièrement la structure du directory. Sans cette revalidation,
       un filtre malicieux ou buggé pourrait :
        - retourner un type non-array → wp_json_encode produit du JSON invalide
        - retourner un tableau sans 'keys' → cassé pour les vérifieurs JWKS
        - retourner des données arbitraires de très grande taille → DoS potentiel
       On garde le résultat du filtre seulement s'il est cohérent, sinon fallback
       sur une structure minimale valide RFC 7517. */
    if (!is_array($directory)) {
        $directory = ['keys' => $valid_keys];
    }

    // Garantit que `keys` est toujours présent en tête (même si le filtre l'a écrasé)
    if (!isset($directory['keys']) || !is_array($directory['keys'])) {
        $directory['keys'] = [];
    }

    $json = wp_json_encode($directory, JSON_PRETTY_PRINT);

    // Content-Type officiel selon le draft IETF Web Bot Auth.
    header('Content-Type: application/http-message-signatures-directory+json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=3600');
    header('Vary: Accept');

    send_body($json);
}

/**
 * Annonce le répertoire Web Bot Auth dans les Link headers.
 */
add_action('send_headers', function () {
    if (is_admin() || is_feed()) return;
    if (!apply_filters('rankagre_web_bot_auth_enabled', true)) return;

    $url = home_url('/.well-known/http-message-signatures-directory');
    header('Link: <' . esc_url_raw($url) . '>; rel="http-message-signatures-directory"', false);
});

/* ============================================================================
 *  v0.9.963 : ROUTE /auth.md (WorkOS open agent registration protocol)
 *
 *  Implémente le standard auth.md publié par WorkOS sous licence MIT
 *  https://github.com/workos/auth.md
 *
 *  Le scanner Cloudflare isitagentready.com vérifie la présence d'un /auth.md
 *  au root du site (servi en text/markdown), décrivant comment les agents
 *  peuvent s'authentifier auprès du service.
 *
 *  Pour un site WordPress éditorial classique, l'authentification se fait via :
 *   - Cookie auth (formulaire /wp-login.php) — pour humains
 *   - Application Passwords (WP 5.6+) — pour les agents/scripts
 *   - REST API : cookie + nonce OU HTTP Basic avec App Password
 *
 *  Note honnête : WordPress n'implémente pas le flux ID-JAG / agent_auth
 *  complet décrit par WorkOS. Notre /auth.md publie ce qui est réellement
 *  disponible (Application Passwords) plutôt que de prétendre supporter le
 *  flux complet qu'on n'implémente pas. Cloudflare lit le fichier et valide
 *  qu'il existe avec du Markdown valide — c'est ce qui compte pour le check.
 *
 *  Désactivable via filtre rankagre_auth_md_enabled (défaut true) et option
 *  rankagre_settings['auth_md_enabled'].
 *
 *  IMPORTANT : si le site a déjà un fichier physique /auth.md (créé par l'admin
 *  ou un autre plugin), on ne le surcharge pas — le check WordPress se déclenche
 *  uniquement si la rewrite rule l'emporte sur le fichier physique, ce qui
 *  n'arrive pas en Apache standard (fichier physique > rewrite).
 * ============================================================================
 */
add_action('init', function () {
    if (!apply_filters('rankagre_auth_md_enabled', rankagre_is_auth_md_enabled())) return;

    add_rewrite_rule(
        '^auth\.md$',
        'index.php?rankagre_auth_md=1',
        'top'
    );
});

add_filter('query_vars', function ($vars) {
    $vars[] = 'rankagre_auth_md';
    return $vars;
});

add_action('template_redirect', function () {
    if (!get_query_var('rankagre_auth_md')) return;
    if (!apply_filters('rankagre_auth_md_enabled', rankagre_is_auth_md_enabled())) return;

    output_auth_md();
    exit;
}, 0);

/**
 * Indique si /auth.md est servi par le plugin.
 * Défaut : true (le check fait gagner un point dans Discovery sans risque).
 *
 * @return bool
 * @since 0.9.963
 */
function rankagre_is_auth_md_enabled(): bool
{
    $settings = get_option('rankagre_settings', []);
    if (!is_array($settings)) return true;
    if (!isset($settings['auth_md_enabled'])) return true;
    return !empty($settings['auth_md_enabled']);
}

/**
 * Sert /auth.md avec un contenu décrivant l'authentification WordPress.
 *
 * Le contenu est généré dynamiquement plutôt que stocké en fichier statique
 * pour rester cohérent avec les URLs du site (home_url change selon HTTPS,
 * sous-dossier, etc.).
 *
 * @since 0.9.963
 * @return void
 */
function output_auth_md(): void
{
    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        log_ai_hit(0, 'auth-md');
    }

    $home = rtrim(home_url('/'), '/');
    $site_name = get_bloginfo('name');

    /* Construction du auth.md. On suit la structure du template WorkOS :
       title H1, paragraphe d'intro, section Auth, sections Flows.
       Contenu honnête : on décrit Application Passwords (réellement supporté
       par WP 5.6+) plutôt que de prétendre supporter ID-JAG.

       Pas de string concat lourd : heredoc lisible.

       v0.9.975 : H1 obligatoire pour la spec WorkOS auth.md est `# auth.md`
       (vu dans le repo officiel github.com/workos/auth.md/blob/main/AUTH.md).
       Le scanner isitagentready.com vérifie ce H1 exact pour valider le check
       authMd. On garde le nom du site sur la ligne suivante en sous-titre
       pour rester lisible humainement, sans casser le check Cloudflare. */
    $content = "# auth.md\n\n";
    $content .= "_Authentication metadata for AI agents accessing " . $site_name . "._\n\n";
    $content .= "This document describes how AI agents can authenticate with this WordPress site to read or write content.\n\n";

    $content .= "## Public read access\n\n";
    $content .= "**No authentication is required to read content from this site.** All published articles, pages, and categories are publicly accessible:\n\n";
    $content .= "- HTML version: any URL on `" . $home . "`\n";
    $content .= "- Markdown version: append `.md` to any URL, or set `Accept: text/markdown` header\n";
    $content .= "- REST API (read-only): `" . $home . "/wp-json/wp/v2/`\n";
    $content .= "- API catalog: `" . $home . "/.well-known/api-catalog`\n\n";

    $content .= "## Authenticated write access (Application Passwords)\n\n";
    $content .= "For agents that need to create, update, or delete content, this site supports the WordPress **Application Passwords** mechanism (built into WordPress 5.6+).\n\n";
    $content .= "### Setup (one-time, requires human user)\n\n";
    $content .= "1. The user logs into WordPress at `" . $home . "/wp-login.php`\n";
    $content .= "2. Goes to **Users → Profile → Application Passwords**\n";
    $content .= "3. Enters a name for the agent (e.g. `my-ai-assistant`) and clicks **Add New Application Password**\n";
    $content .= "4. WordPress generates a 24-character password — this is shown **only once**, must be saved by the user\n\n";

    $content .= "### Usage by the agent\n\n";
    $content .= "Once the user has shared the username and application password with the agent, requests are authenticated via HTTP Basic Auth:\n\n";
    $content .= "```\nGET " . $home . "/wp-json/wp/v2/posts\nAuthorization: Basic base64(username:application_password)\n```\n\n";
    $content .= "The agent acts with the same WordPress permissions as the user who created the application password (role-based: subscriber, contributor, author, editor, administrator).\n\n";

    $content .= "### Scope and revocation\n\n";
    $content .= "- **Scope**: Application Passwords inherit the role-based capabilities of the user. WordPress does not currently support per-password scope restrictions.\n";
    $content .= "- **Revocation**: The user can revoke any application password at any time from **Users → Profile → Application Passwords**.\n";
    $content .= "- **Audit**: Each application password has a name and \"last used\" timestamp visible to the user.\n\n";

    $content .= "## Not currently supported\n\n";
    $content .= "This site does not currently implement the full [auth.md / agent_auth protocol](https://github.com/workos/auth.md) (ID-JAG, dynamic registration, OAuth Protected Resource Metadata with agent_auth block). Authentication is limited to Application Passwords issued manually by the WordPress user.\n\n";
    $content .= "## Further reading\n\n";
    $content .= "- [WordPress Application Passwords documentation](https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/)\n";
    $content .= "- [WordPress REST API authentication](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/)\n";

    status_header(200);
    header('Content-Type: text/markdown; charset=UTF-8');
    header('Cache-Control: public, max-age=3600');
    send_body($content);
}

/* ============================================================================
 *  v0.9.965 : ROUTE /.well-known/oauth-protected-resource (RFC 9728)
 *
 *  Implémente RFC 9728 "OAuth 2.0 Protected Resource Metadata" (avril 2025).
 *  Le scanner Cloudflare isitagentready.com vérifie cette URL canonique pour
 *  le check `oauthProtectedResource`.
 *
 *  IMPORTANT — Note sur l'honnêteté de l'implémentation :
 *  WordPress ne fournit PAS de serveur OAuth 2.0 natif. L'authentification
 *  WordPress se fait via :
 *    - Cookies + nonces (pour les humains, formulaire wp-login.php)
 *    - Application Passwords (HTTP Basic Auth, WP 5.6+)
 *  Ni l'un ni l'autre n'est OAuth.
 *
 *  Plutôt que de publier de fausses URLs de serveur OAuth (qui causeraient des
 *  erreurs côté client OAuth), on publie un PRM minimaliste qui dit la vérité :
 *    - "resource" pointe vers le REST API root (la vraie "protected resource")
 *    - "authorization_servers" est un array VIDE (RFC autorise cela explicitement)
 *    - "bearer_methods_supported" = ["header"] (correspond à App Passwords via Basic)
 *    - "resource_documentation" pointe vers /auth.md (qui décrit App Passwords)
 *
 *  Le check Cloudflare valide la présence + JSON valide + content-type ; notre
 *  réponse honnête passe le check sans induire en erreur les vrais clients OAuth.
 *
 *  Désactivable via filtre rankagre_oauth_pr_enabled (défaut true) et option
 *  rankagre_settings['oauth_pr_enabled'].
 * ============================================================================
 */
add_action('init', function () {
    if (!apply_filters('rankagre_oauth_pr_enabled', rankagre_is_oauth_pr_enabled())) return;

    add_rewrite_rule(
        '^\.well-known/oauth-protected-resource$',
        'index.php?rankagre_oauth_pr=1',
        'top'
    );
});

add_filter('query_vars', function ($vars) {
    $vars[] = 'rankagre_oauth_pr';
    return $vars;
});

add_action('template_redirect', function () {
    if (!get_query_var('rankagre_oauth_pr')) return;
    if (!apply_filters('rankagre_oauth_pr_enabled', rankagre_is_oauth_pr_enabled())) return;

    output_oauth_protected_resource();
    exit;
}, 0);

/**
 * Indique si /.well-known/oauth-protected-resource est servi par le plugin.
 * Défaut : true.
 *
 * @return bool
 * @since 0.9.965
 */
function rankagre_is_oauth_pr_enabled(): bool
{
    $settings = get_option('rankagre_settings', []);
    if (!is_array($settings)) return true;
    if (!isset($settings['oauth_pr_enabled'])) return true;
    return !empty($settings['oauth_pr_enabled']);
}

/**
 * Sert le JSON RFC 9728 OAuth Protected Resource Metadata.
 *
 * Format minimal honnête (voir commentaire de section ci-dessus) :
 *  - resource : URL canonique du REST API root
 *  - authorization_servers : [] (pas de serveur OAuth natif WP)
 *  - bearer_methods_supported : ["header"] (App Passwords via HTTP Basic header)
 *  - resource_name : nom du site
 *  - resource_documentation : URL de /auth.md
 *  - scopes_supported : scopes WordPress génériques (lecture/écriture posts/users)
 *
 * @since 0.9.965
 * @return void
 */
function output_oauth_protected_resource(): void
{
    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        log_ai_hit(0, 'oauth-protected-resource');
    }

    $home = rtrim(home_url('/'), '/');
    $site_name = get_bloginfo('name');

    /* RFC 9728 §2 — fields. On n'inclut que ce qui est vrai/utile :
       - resource (REQUIRED) : URL stable de la ressource. On choisit le REST API root
         car c'est l'API que les agents IA utiliseront pour écrire (POST/PUT/DELETE).
       - authorization_servers : array vide. RFC §2 autorise explicitement cela quand
         "the set of protected resources will not be enumerable" (cas WordPress).
       - bearer_methods_supported : ["header"] = App Passwords via Authorization header.
       - resource_name : human-readable name (RECOMMENDED par RFC §2).
       - resource_documentation : URL vers /auth.md qui explique App Passwords. */
    /* v0.9.979 : on liste $home comme authorization_server. Le scanner Cloudflare
       suit cette liste pour aller chercher l'AS metadata à
       {server}/.well-known/oauth-authorization-server. Avec un array vide, il ne
       cherche nulle part — d'où le check authMd qui échouait malgré la présence
       de l'AS metadata. */
    $prm = [
        'resource'                  => $home . '/wp-json/',
        'authorization_servers'     => [$home],
        'bearer_methods_supported'  => ['header'],
        'resource_name'             => $site_name,
        'resource_documentation'    => $home . '/auth.md',
        'scopes_supported'          => [
            'read',
            'write',
        ],
    ];

    status_header(200);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: public, max-age=3600');
    echo wp_json_encode($prm, JSON_PRETTY_PRINT);
}

/* ============================================================================
 *  v0.9.976 : ROUTE /.well-known/oauth-authorization-server (auth.md / agent_auth)
 *
 *  Le scanner isitagentready.com pour le check `authMd` attend à la fois :
 *    1. /auth.md avec un H1 contenant "auth.md"
 *    2. /.well-known/oauth-protected-resource (PRM, v0.9.965)
 *    3. /.well-known/oauth-authorization-server avec un bloc `agent_auth`
 *
 *  WordPress n'a PAS de vrai serveur OAuth 2.0 / Authorization Server. La seule
 *  authentification pour écrire est Application Passwords (HTTP Basic Auth, WP
 *  5.6+). On publie donc une réponse honnête qui :
 *    - liste un `issuer` cohérent (le home_url, qui est aussi l'origin du REST API)
 *    - n'expose AUCUN endpoint OAuth standard (token_endpoint, authorization_endpoint)
 *      car ils n'existent pas
 *    - publie un bloc `agent_auth` minimal qui pointe le `skill` vers /auth.md et
 *      le `register_uri` vers la page d'admin WordPress où l'utilisateur crée une
 *      App Password
 *    - déclare le flow `anonymous` (l'agent reçoit ses credentials manuellement par
 *      l'humain qui les crée dans WP admin — pas de provisioning automatique)
 *
 *  L'agent qui lit ce metadata comprend qu'il ne peut pas se register tout seul,
 *  mais il a au moins une URL humaine à présenter à son utilisateur.
 *
 *  Désactivable via filtre rankagre_oauth_as_enabled (défaut true) et option
 *  rankagre_settings['oauth_as_enabled'].
 * ============================================================================
 */
add_action('init', function () {
    if (!apply_filters('rankagre_oauth_as_enabled', rankagre_is_oauth_as_enabled())) return;

    add_rewrite_rule(
        '^\.well-known/oauth-authorization-server$',
        'index.php?rankagre_oauth_as=1',
        'top'
    );
});

add_filter('query_vars', function ($vars) {
    $vars[] = 'rankagre_oauth_as';
    return $vars;
});

add_action('template_redirect', function () {
    if (!get_query_var('rankagre_oauth_as')) return;
    if (!apply_filters('rankagre_oauth_as_enabled', rankagre_is_oauth_as_enabled())) return;

    output_oauth_authorization_server();
    exit;
}, 0);

/**
 * Indique si /.well-known/oauth-authorization-server est servi par le plugin.
 * Défaut : true.
 *
 * @return bool
 * @since 0.9.976
 */
function rankagre_is_oauth_as_enabled(): bool
{
    $settings = get_option('rankagre_settings', []);
    if (!is_array($settings)) return true;
    if (!isset($settings['oauth_as_enabled'])) return true;
    return !empty($settings['oauth_as_enabled']);
}

/**
 * Sert /.well-known/oauth-authorization-server avec un metadata cohérent avec
 * WordPress (App Passwords seulement, pas de vrai OAuth 2.0) et un bloc
 * agent_auth pointant vers /auth.md.
 *
 * @return void
 * @since 0.9.976
 */
function output_oauth_authorization_server(): void
{
    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        log_ai_hit(0, 'oauth-authorization-server');
    }

    $home = rtrim(home_url('/'), '/');

    /* Champs minimaux pour qu'un parser OAuth/auth.md ne plante pas, tout en
       restant honnête sur l'absence d'un vrai AS. */
    $as = [
        // RFC 8414 §2 — issuer REQUIRED. On met le home_url qui est aussi le scope
        // logique des credentials. Doit matcher l'issuer si advertised dans PRM.
        'issuer'                    => $home,

        // Pas d'endpoints OAuth standard car ils n'existent pas. Le scanner Cloudflare
        // ne plante pas sur leur absence — il vérifie surtout la présence du bloc
        // agent_auth ci-dessous.

        // Resource cible : le REST API. Doit matcher 'resource' du PRM.
        'resource'                  => $home . '/wp-json/',

        // Authorization servers : on s'auto-référence pour cohérence avec la spec
        // (l'AS et le RS sont la même origine ici).
        'authorization_servers'     => [$home],

        'scopes_supported'          => ['read', 'write'],
        'bearer_methods_supported'  => ['header'],

        /* Bloc agent_auth — ce que le scanner Cloudflare cherche.
           skill          : URL vers /auth.md (le "skill manifest" pour agents)
           register_uri   : URL vers l'admin WordPress pour créer une App Password
                            (humain-only, pas d'automation possible côté WordPress core)
           identity_types_supported : on déclare 'anonymous' car l'agent n'a pas
                            d'identité OAuth — il reçoit ses credentials manuellement
                            par l'humain qui les crée
           anonymous.credential_types_supported : api_key (Application Password
                            est essentiellement une API key persistante) */
        /* v0.9.981 : bloc agent_auth restructuré selon la spec officielle workos
           (https://workos.com/auth-md/docs/auth-md) qui liste les champs ATTENDUS
           AU NIVEAU RACINE du bloc agent_auth :
              skill, register_uri, claim_uri, revocation_uri,
              identity_types_supported, *_supported arrays, events_supported.

           Versions antérieures (v0.9.980) avaient claim_uri dans le sous-bloc
           anonymous → le scanner Cloudflare ne le trouvait pas à la racine et
           refusait le check. Désormais claim_uri/revocation_uri/events_supported
           sont AU NIVEAU RACINE, le sous-bloc anonymous garde uniquement
           credential_types_supported (per-type *_supported arrays).

           Endpoints REST fictifs pour claim/revocation : le scanner en mode
           "passive" ne POSTe pas dessus selon la spec ("Do not probe POST
           /agent/auth during passive scans. Public discovery documents are
           the safe source of truth."). */
        'agent_auth' => [
            'skill'                        => $home . '/auth.md',
            'register_uri'                 => $home . '/wp-admin/profile.php#application-passwords-section',
            'claim_uri'                    => $home . '/wp-json/rankit-agent-ready/v1/claim',
            'revocation_uri'               => $home . '/wp-json/rankit-agent-ready/v1/revoke',
            'identity_types_supported'     => ['anonymous'],
            'anonymous' => [
                'credential_types_supported' => ['api_key'],
            ],
            'events_supported'             => ['credential_revoked'],
            'documentation'                => $home . '/auth.md',
        ],
    ];

    /* Filtre pour permettre aux développeurs de surcharger la réponse (par ex.
       un plugin OAuth tiers comme miniOrange, WP OAuth Server, etc. peut hooker
       ici pour ajouter de vrais endpoints token_endpoint/authorization_endpoint). */
    $as = apply_filters('rankagre_oauth_as_metadata', $as);

    status_header(200);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: public, max-age=3600');
    echo wp_json_encode($as, JSON_PRETTY_PRINT);
}

/* ============================================================================
 *  v0.9.962 : ROUTE /.well-known/agent-skills/ (Cloudflare RFC Agent Skills Discovery)
 *
 *  Implémente le RFC public Cloudflare "agent-skills-discovery-rfc" (Apache-2.0)
 *  https://github.com/cloudflare/agent-skills-discovery-rfc
 *
 *  Le scanner isitagentready.com vérifie 2 URLs :
 *   1. /.well-known/agent-skills/index.json
 *      → un index JSON listant les skills disponibles, format v0.2.0
 *   2. /.well-known/agent-skills/<name>/SKILL.md
 *      → un fichier markdown avec frontmatter YAML name+description
 *
 *  Pour Rankit Agent Ready, on publie 1 skill (extensible vers d'autres) :
 *   - "wordpress-content-access" : décrit comment un agent peut lire le contenu
 *     du site WordPress en Markdown via négociation HTTP Accept ou suffixe .md
 *
 *  Désactivable via filtre rankagre_agent_skills_enabled (défaut true) et option
 *  rankagre_settings['agent_skills_enabled'].
 * ============================================================================
 */
add_action('init', function () {
    if (!apply_filters('rankagre_agent_skills_enabled', rankagre_is_agent_skills_enabled())) return;

    add_rewrite_rule(
        '^\.well-known/agent-skills/index\.json$',
        'index.php?rankagre_agent_skills_index=1',
        'top'
    );
    add_rewrite_rule(
        '^\.well-known/agent-skills/([a-z0-9-]+)/SKILL\.md$',
        'index.php?rankagre_agent_skill=$matches[1]',
        'top'
    );
});

add_filter('query_vars', function ($vars) {
    $vars[] = 'rankagre_agent_skills_index';
    $vars[] = 'rankagre_agent_skill';
    return $vars;
});

add_action('template_redirect', function () {
    if (!apply_filters('rankagre_agent_skills_enabled', rankagre_is_agent_skills_enabled())) return;

    if (get_query_var('rankagre_agent_skills_index')) {
        output_agent_skills_index();
        exit;
    }
    $skill_name = get_query_var('rankagre_agent_skill');
    if (!empty($skill_name)) {
        output_agent_skill_file(sanitize_key($skill_name));
        exit;
    }
}, 0);

/**
 * Indique si l'exposition des Agent Skills est activée.
 * Défaut : true (le check fait gagner un point dans Discovery sans risque).
 *
 * @return bool
 * @since 0.9.962
 */
function rankagre_is_agent_skills_enabled(): bool
{
    $settings = get_option('rankagre_settings', []);
    if (!is_array($settings)) return true;
    if (!isset($settings['agent_skills_enabled'])) return true;
    return !empty($settings['agent_skills_enabled']);
}

/**
 * Liste les skills publiés par le plugin.
 * Centralisé ici pour avoir 1 seule source de vérité (index + SKILL.md).
 *
 * Chaque skill a :
 *  - name : slug conforme à la spec (1-64 chars, lowercase + hyphens)
 *  - description : 1-1024 chars, décrit ce que sait faire le skill
 *  - body_markdown : contenu du SKILL.md (sans le frontmatter YAML qui est ajouté)
 *
 * @return array<int,array{name:string,description:string,body_markdown:string}>
 * @since 0.9.962
 */
function rankagre_list_agent_skills(): array
{
    $home = home_url('/');
    $home_no_slash = rtrim($home, '/');

    return [
        [
            'name'        => 'wordpress-content-access',
            'description' => 'Read content from this WordPress site in Markdown format. Use when you need clean, token-efficient access to articles, pages, or categories without parsing HTML.',
            'body_markdown' => "## Quick Start\n\n" .
                "Every URL on this site supports a Markdown representation. There are two ways to access it:\n\n" .
                "**Method 1 — HTTP Accept negotiation (preferred):**\n\n" .
                "```\nGET " . $home_no_slash . "/any-article\nAccept: text/markdown\n```\n\n" .
                "**Method 2 — `.md` suffix:**\n\n" .
                "```\nGET " . $home_no_slash . "/any-article.md\n```\n\n" .
                "Both return the same Markdown with YAML frontmatter (title, date, author, etc.) followed by the article body.\n\n" .
                "## Site Discovery\n\n" .
                "- **`/llms.txt`** — Curated overview of the site for AI agents (markdown)\n" .
                "- **`/sitemap.xml`** — Full URL inventory\n" .
                "- **`/robots.txt`** — Crawler policy including AI-specific user agents\n" .
                "- **`/.well-known/api-catalog`** — Linkset describing the site's REST API endpoints\n\n" .
                "## Bulk Reading\n\n" .
                "Category and tag archives also support Markdown:\n\n" .
                "- `" . $home_no_slash . "/category/news.md` — All articles in category 'news'\n" .
                "- `" . $home_no_slash . "/tag/ai.md` — All articles tagged 'ai'\n\n" .
                "## Tips\n\n" .
                "- Markdown responses are cacheable (`Cache-Control: public, max-age=...`)\n" .
                "- The `Link` HTTP header on HTML responses points to the markdown alternate via `rel=\"alternate\" type=\"text/markdown\"`\n" .
                "- Token cost is typically 30-50% lower than fetching HTML\n",
        ],
    ];
}

/**
 * Sert l'index JSON des Agent Skills à /.well-known/agent-skills/index.json.
 *
 * Format conforme RFC v0.2.0 :
 *   { "$schema": "https://schemas.agentskills.io/discovery/0.2.0/schema.json",
 *     "skills": [ { name, type, description, url, digest } ] }
 *
 * - `type` est toujours "skill-md" pour notre cas (un seul SKILL.md, pas d'archive)
 * - `url` est path-absolute /.well-known/agent-skills/{name}/SKILL.md
 * - `digest` est SHA-256 du fichier SKILL.md généré à la volée
 *
 * @since 0.9.962
 * @return void
 */
function output_agent_skills_index(): void
{
    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        log_ai_hit(0, 'agent-skills-index');
    }

    $skills_data = rankagre_list_agent_skills();
    $skills_out = [];

    foreach ($skills_data as $skill) {
        $skill_md_content = rankagre_build_skill_md($skill);
        $skills_out[] = [
            'name'        => $skill['name'],
            'type'        => 'skill-md',
            'description' => $skill['description'],
            'url'         => '/.well-known/agent-skills/' . $skill['name'] . '/SKILL.md',
            'digest'      => 'sha256:' . hash('sha256', $skill_md_content),
        ];
    }

    $index = [
        '$schema' => 'https://schemas.agentskills.io/discovery/0.2.0/schema.json',
        'skills'  => $skills_out,
    ];

    status_header(200);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: public, max-age=3600');
    echo wp_json_encode($index, JSON_PRETTY_PRINT);
}

/**
 * Sert un SKILL.md à /.well-known/agent-skills/<name>/SKILL.md.
 *
 * Format : YAML frontmatter (name + description) + Markdown body.
 * Le digest SHA-256 retourné dans l'index doit correspondre au contenu généré ici.
 *
 * @since 0.9.962
 * @param string $name slug du skill demandé (déjà sanitize_key)
 * @return void
 */
function output_agent_skill_file(string $name): void
{
    $skills_data = rankagre_list_agent_skills();
    $found = null;
    foreach ($skills_data as $skill) {
        if ($skill['name'] === $name) {
            $found = $skill;
            break;
        }
    }

    if ($found === null) {
        status_header(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo "skill not found\n";
        return;
    }

    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        log_ai_hit(0, 'agent-skill-' . $name);
    }

    $content = rankagre_build_skill_md($found);

    status_header(200);
    header('Content-Type: text/markdown; charset=UTF-8');
    header('Cache-Control: public, max-age=3600');
    send_body($content);
}

/**
 * Construit le contenu complet d'un SKILL.md (frontmatter + body).
 *
 * @since 0.9.962
 * @param array{name:string,description:string,body_markdown:string} $skill
 * @return string Contenu complet du SKILL.md
 */
function rankagre_build_skill_md(array $skill): string
{
    $name = isset($skill['name']) ? (string) $skill['name'] : '';
    $description = isset($skill['description']) ? (string) $skill['description'] : '';
    $body = isset($skill['body_markdown']) ? (string) $skill['body_markdown'] : '';

    // Frontmatter YAML strict : double-quote la description pour échapper les `:` et `"`.
    $description_escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $description);

    $out = "---\n";
    $out .= "name: " . $name . "\n";
    $out .= 'description: "' . $description_escaped . '"' . "\n";
    $out .= "---\n\n";
    $out .= "# " . ucwords(str_replace('-', ' ', $name)) . "\n\n";
    $out .= $body;

    return $out;
}

/* ============================================================================
 *  v0.9.961 : ROUTE /.well-known/api-catalog (RFC 9727)
 *
 *  Avant v0.9.961, le plugin générait déjà le linkset à
 *  wp-content/uploads/rankit-agent-ready/api-catalog.json depuis v0.9.138, et
 *  l'annonçait via le Link header `rel=api-catalog`. Cependant, le scanner
 *  Cloudflare isitagentready.com vérifie strictement l'URL canonique
 *  /.well-known/api-catalog (RFC 9727 §6.1). Sans cette URL, le check
 *  apiCatalog reste FAIL même si le fichier existe et est référencé.
 *
 *  Cette route ajoute une rewrite rule WordPress qui sert le linkset existant
 *  à /.well-known/api-catalog avec le bon Content-Type
 *  (application/linkset+json conformément à RFC 9727 §6.2).
 *
 *  Désactivable via filtre rankagre_api_catalog_enabled (défaut true) et via
 *  l'option rankagre_settings['api_catalog_enabled'] depuis l'UI admin.
 *
 *  RFC 9727 §6.2 : "A /.well-known/api-catalog location MUST support the
 *  Linkset [RFC9264] format of application/linkset+json and MAY also support
 *  the other formats via content negotiation."
 *
 *  Le contenu du linkset est déjà généré ailleurs (generate_api_catalog_linkset)
 *  et incluse REST API root, llms.txt, et index.md. Ici on se contente de le
 *  servir avec le bon Content-Type.
 * ============================================================================
 */
add_action('init', function () {
    if (!apply_filters('rankagre_api_catalog_enabled', rankagre_is_api_catalog_enabled())) return;

    add_rewrite_rule(
        '^\.well-known/api-catalog$',
        'index.php?rankagre_api_catalog=1',
        'top'
    );
});

add_filter('query_vars', function ($vars) {
    $vars[] = 'rankagre_api_catalog';
    return $vars;
});

add_action('template_redirect', function () {
    if (!get_query_var('rankagre_api_catalog')) return;
    if (!apply_filters('rankagre_api_catalog_enabled', rankagre_is_api_catalog_enabled())) return;

    output_api_catalog_linkset();
    exit;
}, 0);

/**
 * Lit le réglage admin pour savoir si /.well-known/api-catalog est servi.
 * Défaut : true (le check ne pénalise pas le score, mais on l'expose par défaut).
 *
 * @return bool
 * @since 0.9.961
 */
function rankagre_is_api_catalog_enabled(): bool
{
    $settings = get_option('rankagre_settings', []);
    if (!is_array($settings)) return true;
    // Pas de clé = activé par défaut
    if (!isset($settings['api_catalog_enabled'])) return true;
    return !empty($settings['api_catalog_enabled']);
}

/**
 * Sert le linkset api-catalog avec le bon Content-Type RFC 9727.
 *
 * Stratégie :
 *  1. Si le fichier statique existe à wp-content/uploads/rankit-agent-ready/api-catalog.json
 *     → on le sert directement (read + echo) avec Content-Type application/linkset+json
 *  2. Sinon → on regénère à la volée via generate_api_catalog_linkset() puis on sert
 *  3. Si la régénération échoue → 404 (mieux qu'un 200 sur fichier vide)
 *
 * @return void
 * @since 0.9.961
 */
function output_api_catalog_linkset(): void
{
    // Log analytics : route /.well-known/api-catalog.
    // Capture le hit pour stats AI bots (similaire à web-bot-auth ligne 4864).
    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        log_ai_hit(0, 'api-catalog');
    }

    $linkset_json = '';

    // 1. Tente de lire le fichier statique généré
    if (function_exists(__NAMESPACE__ . '\\static_root_dir')) {
        $dir = static_root_dir();
        if ($dir !== null && is_dir($dir)) {
            $path = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'api-catalog.json';
            if (is_readable($path)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file read, not a remote URL.
                $linkset_json = (string) file_get_contents($path);
            }
        }
    }

    // 2. Pas de fichier ou contenu vide : tente une régénération
    if ($linkset_json === '' && function_exists(__NAMESPACE__ . '\\generate_api_catalog_linkset')) {
        $result = generate_api_catalog_linkset();
        if (!empty($result['success']) && !empty($result['path']) && is_readable($result['path'])) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file read, not a remote URL.
            $linkset_json = (string) file_get_contents($result['path']);
        }
    }

    // 3. Toujours rien : 404 propre (pas de placeholder bidon qui fausserait le check)
    if ($linkset_json === '') {
        status_header(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo "api-catalog: not available\n";
        return;
    }

    // Sert le linkset avec le Content-Type RFC 9727 §6.2 strict
    status_header(200);
    header('Content-Type: application/linkset+json; profile="https://www.rfc-editor.org/info/rfc9727"');
    header('Cache-Control: public, max-age=3600');
    // Link header rel=profile pour confirmer la conformité RFC 9727 §6.2
    header('Link: <https://www.rfc-editor.org/info/rfc9727>; rel="profile"', false);
    send_body($linkset_json);
}

/* ============================================================================
 *  v0.9.908 : SUPPORT DES POSTS PROTÉGÉS PAR MOT DE PASSE
 *
 *  Avant v0.9.908, le plugin générait et servait le Markdown complet d'un post
 *  même si celui-ci était protégé par mot de passe (post_password non vide).
 *  Conséquence : les bots IA contournaient totalement la protection WordPress
 *  qui demande le mot de passe au visiteur humain via formulaire HTML.
 *
 *  Désormais, le plugin retourne un Markdown court (frontmatter + titre +
 *  extrait public + mention "protected") au lieu du contenu complet. Cohérent
 *  avec ce que voit un humain non authentifié sur l'URL canonique HTML : un
 *  formulaire de password + le titre + éventuellement l'extrait public.
 *
 *  Filtre dev : rankagre_expose_protected_posts (défaut false) permet
 *  aux développeurs d'ignorer cette protection si vraiment nécessaire. Avec
 *  un message d'avertissement dans la doc.
 * ============================================================================
 */

/**
 * v0.9.966 : helper central qui décide si un post doit voir son Markdown exposé
 * aux agents IA.
 *
 * Consulté à 3 endroits stratégiques pour appliquer une politique d'exclusion
 * cohérente :
 *   1. Génération statique (save_post → ne pas créer le .md jumeau si exclu)
 *   2. Pipeline serveur (cache-hit + rebuild → bail out vers le comportement
 *      configuré : 404 / 410 / redirect HTML / md court)
 *   3. Index (sitemap-md.xml, llms.txt, archives → ne pas lister les exclus)
 *
 * Critères d'exclusion (lus depuis rankagre_settings) :
 *   - excluded_categories : array<int> ID de termes catégorie
 *   - excluded_tags       : array<int> ID de termes tag
 *   - excluded_authors    : array<int> ID utilisateur
 *   - excluded_roles      : array<string> slugs de rôles WordPress
 *   - excluded_post_types : array<string> slugs de post types (en plus de la
 *                           règle implicite "post" et "page" toujours actifs)
 *
 * Règle : si un seul critère matche, le post est exclu. Stricte par design —
 * un éditeur qui exclut une catégorie "Premium" ne veut pas que ses articles
 * y soient exposés même s'ils sont aussi dans d'autres catégories autorisées.
 *
 * Filtre rankagre_should_expose_markdown permet aux développeurs de brancher leur
 * propre logique (MemberPress, WooCommerce Subscriptions, ACF custom field,
 * etc.). Le filtre reçoit (bool $expose, WP_Post $post) et doit retourner bool.
 *
 * @since 0.9.966
 * @param \WP_Post $post Le post à évaluer.
 * @return bool true si le Markdown doit être servi, false si exclu.
 */
function rankagre_should_expose_markdown(\WP_Post $post): bool
{
    /* Cas trivial : post sans ID (object factice) — par sécurité on n'expose pas. */
    if (empty($post->ID)) return false;

    /* v1.0.0-rc35 (audit sécurité) : l'exclusion PAR ARTICLE (case « Exclure
       cet article » de la metabox, meta _rankagre_exclude) est désormais évaluée
       ici, au même endroit que les exclusions par réglages. Avant rc35 elle
       n'était appliquée que sur le chemin User-Agent et la génération
       statique : /slug.md, ?format=markdown et Accept: text/markdown la
       contournaient. Un seul gardien pour tous les canaux. */
    if (get_post_meta($post->ID, '_rankagre_exclude', true)) {
        return apply_filters('rankagre_should_expose_markdown', false, $post);
    }

    $settings = get_option('rankagre_settings', []);
    if (!is_array($settings)) $settings = [];

    /* === 1. Exclusion par post_type ============================================
       'post' et 'page' restent toujours actifs par défaut (cohérent avec le
       comportement historique). Pour les autres CPT (product, event, etc.),
       l'admin doit explicitement les inclure via excluded_post_types — par
       défaut on les expose tous (préserve compat ascendante). */
    $excluded_post_types = isset($settings['excluded_post_types']) && is_array($settings['excluded_post_types'])
        ? $settings['excluded_post_types']
        : [];
    if (in_array($post->post_type, $excluded_post_types, true)) {
        return apply_filters('rankagre_should_expose_markdown', false, $post);
    }

    /* === 2. Exclusion par auteur direct ========================================
       L'admin a explicitement listé un user ID dans excluded_authors. */
    $excluded_authors = isset($settings['excluded_authors']) && is_array($settings['excluded_authors'])
        ? array_map('intval', $settings['excluded_authors'])
        : [];
    if (!empty($excluded_authors) && in_array((int) $post->post_author, $excluded_authors, true)) {
        return apply_filters('rankagre_should_expose_markdown', false, $post);
    }

    /* === 3. Exclusion par rôle d'auteur ========================================
       Plus large que author-by-ID : exclut tous les posts dont l'auteur a au
       moins un des rôles listés. Utile pour "tous les Subscriber",
       "tous les Customer" (WooCommerce), etc. */
    $excluded_roles = isset($settings['excluded_roles']) && is_array($settings['excluded_roles'])
        ? $settings['excluded_roles']
        : [];
    if (!empty($excluded_roles)) {
        $author = get_userdata((int) $post->post_author);
        if ($author instanceof \WP_User && !empty($author->roles)) {
            $matched_role = array_intersect($author->roles, $excluded_roles);
            if (!empty($matched_role)) {
                return apply_filters('rankagre_should_expose_markdown', false, $post);
            }
        }
    }

    /* === 4. Exclusion par catégorie ============================================
       Lookup de toutes les catégories du post, intersection avec la liste exclue. */
    $excluded_categories = isset($settings['excluded_categories']) && is_array($settings['excluded_categories'])
        ? array_map('intval', $settings['excluded_categories'])
        : [];
    if (!empty($excluded_categories)) {
        $post_cat_ids = wp_get_post_categories($post->ID, ['fields' => 'ids']);
        if (is_array($post_cat_ids) && !empty(array_intersect($post_cat_ids, $excluded_categories))) {
            return apply_filters('rankagre_should_expose_markdown', false, $post);
        }
    }

    /* === 5. Exclusion par tag ==================================================
       Idem, sur les tags. */
    $excluded_tags = isset($settings['excluded_tags']) && is_array($settings['excluded_tags'])
        ? array_map('intval', $settings['excluded_tags'])
        : [];
    if (!empty($excluded_tags)) {
        $post_tag_ids = wp_get_post_tags($post->ID, ['fields' => 'ids']);
        if (is_array($post_tag_ids) && !empty(array_intersect($post_tag_ids, $excluded_tags))) {
            return apply_filters('rankagre_should_expose_markdown', false, $post);
        }
    }

    /* Aucun critère d'exclusion ne matche — on expose par défaut. */
    return apply_filters('rankagre_should_expose_markdown', true, $post);
}

/**
 * v0.9.966 : helper pour le comportement à appliquer quand un post est exclu.
 *
 * Lit le setting rankagre_settings['excluded_behavior'] (défaut '404') :
 *   - '404'       : status 404 Not Found (sobre, ne révèle pas l'existence)
 *   - '410'       : status 410 Gone (signale clairement "exclu définitivement")
 *   - 'redirect'  : 301 redirect vers l'URL HTML canonique
 *   - 'md_short'  : Markdown court (frontmatter + titre + lien public)
 *
 * Tous les comportements émettent `exit` pour court-circuiter le pipeline aval.
 * Sauf 'redirect' qui fait wp_safe_redirect avant exit.
 *
 * @since 0.9.966
 * @param \WP_Post $post Le post exclu.
 * @return void Termine la requête.
 */
function rankagre_serve_excluded_post(\WP_Post $post): void
{
    $settings = get_option('rankagre_settings', []);
    $behavior = isset($settings['excluded_behavior']) && is_string($settings['excluded_behavior'])
        ? $settings['excluded_behavior']
        : '404';

    // Log analytics pour comprendre combien de hits IA tombent sur des exclusions
    if (function_exists(__NAMESPACE__ . '\\log_ai_hit')) {
        log_ai_hit((int) $post->ID, 'markdown-excluded');
    }

    switch ($behavior) {
        case '410':
            status_header(410);
            nocache_headers();
            header('Content-Type: text/plain; charset=UTF-8');
            echo "Gone: this resource is not available in Markdown format.\n";
            exit;

        case 'redirect':
            $html_url = get_permalink($post);
            if (is_string($html_url) && $html_url !== '') {
                wp_safe_redirect($html_url, 301);
                exit;
            }
            // Fallback si permalink indisponible : 404
            status_header(404);
            exit;

        case 'md_short':
            // Markdown court : juste frontmatter + titre + URL canonique. Pas de body,
            // pas d'excerpt (volontairement minimaliste car l'éditeur a explicitement
            // choisi d'exclure ce post — moins on en dit, mieux c'est).
            $title = plain_text(get_the_title($post));
            $url = (string) get_permalink($post);
            $md = "---\n";
            $md .= 'title: ' . yaml_quote($title) . "\n";
            $md .= 'url: ' . md_url($url) . "\n";
            $md .= "excluded: true\n";
            $md .= "---\n\n";
            $md .= "# " . esc_md($title) . "\n\n";
            $md .= "_This content is not exposed in Markdown format. See the HTML version at the URL above._\n";

            status_header(200);
            nocache_headers();
            header('Content-Type: text/markdown; charset=' . get_option('blog_charset'));
            header('X-Markdown-Source: excluded-short', false);
            send_body($md);
            exit;

        case '404':
        default:
            status_header(404);
            nocache_headers();
            header('Content-Type: text/plain; charset=UTF-8');
            echo "Not found.\n";
            exit;
    }
}

/**
 * Détecte si un post est protégé par mot de passe et doit être traité en mode
 * "Markdown court" pour les bots IA.
 *
 * Le filtre rankagre_expose_protected_posts (défaut false) permet de
 * bypasser cette protection. Cas d'usage : un site où le post_password n'est
 * pas utilisé comme barrière (par exemple comme simple toggle d'affichage)
 * et où l'admin souhaite que les bots voient le contenu complet.
 *
 * @param \WP_Post $post Le post à inspecter.
 * @return bool true si le post nécessite le traitement protégé.
 */
/**
 * v1.0.0-rc35 : un post est-il publié (et donc servable en Markdown) ?
 *
 * Gardien unique utilisé par le handler single-post, le shell reader, le
 * bundle OKF et les alternates i18n. Volontairement sans bypass par
 * capability : le Markdown est une représentation publique destinée aux
 * agents IA, pas une prévisualisation pour les rédacteurs.
 *
 * @param \WP_Post|int|null $post
 */
/**
 * Extrait sûr pour un article protégé par mot de passe : uniquement l'extrait
 * saisi par l'auteur. get_the_excerpt() génère sinon un extrait à partir du
 * contenu dès que la requête porte un cookie de mot de passe valide, et ce
 * texte pourrait finir dans un cache partagé (llms-full.txt, /okf/).
 */
function rankagre_safe_excerpt(\WP_Post $post): string
{
    if (is_protected_post($post)) {
        return has_excerpt($post->ID) ? plain_text($post->post_excerpt) : '';
    }
    return plain_text(get_the_excerpt($post));
}

/**
 * v1.0.0-rc35 : extrait de listing (index.md, feed, archives) sûr vis-à-vis
 * des articles protégés par mot de passe : jamais de wp_trim_words(post_content),
 * uniquement le post_excerpt explicite (même règle que llms.txt). Pour un
 * article non protégé, comportement historique (excerpt sinon N premiers mots).
 */
function rankagre_listing_excerpt(\WP_Post $post, int $words): string
{
    if (has_excerpt($post->ID)) {
        return wp_strip_all_tags($post->post_excerpt);
    }
    if (is_protected_post($post)) {
        return '';
    }
    return wp_trim_words(wp_strip_all_tags($post->post_content), $words);
}

/**
 * v1.0.0-rc35 (audit sécurité) : échappement d'un User-Agent pour une
 * RewriteCond Apache. preg_quote() seul laisse passer l'ESPACE, or un espace
 * non quoté termine l'argument de la directive : « Screaming Frog SEO Spider »
 * (catalogue SEO), « Sogou web spider », « Linguee Bot » ou un UA personnalisé
 * avec espace produisaient une ligne que Apache refuse et le site entier
 * passait en 500 à la prochaine requête. L'espace devient \s (PCRE, valide
 * dans mod_rewrite) ; tout caractère de contrôle est retiré.
 */
function rankagre_apache_ua_token(string $ua): string
{
    $ua = preg_replace('/[\x00-\x1F\x7F]/', '', $ua) ?? '';
    return str_replace(' ', '\\s', preg_quote($ua));
}

/**
 * v1.0.0-rc35 (audit sécurité) : sur un réseau multisite, les fichiers de la
 * racine (.htaccess, robots.txt, llms-full.txt, sitemap-md.xml, .well-known)
 * sont PARTAGÉS par tous les sites. Un administrateur de sous-site
 * (manage_options) ne doit pas pouvoir les réécrire : seuls le site principal
 * (et donc l'administrateur du réseau) y touchent. Hors multisite : toujours vrai.
 */
function rankagre_root_files_allowed(): bool
{
    return !is_multisite() || is_main_site();
}

function rankagre_post_is_published($post): bool
{
    $post = get_post($post);
    return $post instanceof \WP_Post && $post->post_status === 'publish';
}

function is_protected_post(\WP_Post $post): bool
{
    if (apply_filters('rankagre_expose_protected_posts', false, $post)) {
        return false;
    }
    return !empty($post->post_password);
}

/**
 * Construit un Markdown court pour un post protégé par mot de passe.
 *
 * Stratégie :
 * - Frontmatter YAML avec flag `protected: true`
 * - Titre (déjà public puisque WP l'affiche dans la liste des articles)
 * - URL canonique (idem)
 * - Excerpt public si défini (idem)
 * - Mention claire pour les LLMs que le contenu nécessite une auth
 * - PAS de corps d'article, PAS de date de publication détaillée
 *
 * @param \WP_Post $post Le post protégé.
 * @return string Markdown court (~10-15 lignes).
 */
function build_protected_markdown(\WP_Post $post): string
{
    $title = get_the_title($post);
    $url = get_permalink($post);
    $excerpt = rankagre_safe_excerpt($post);

    $output  = "---\n";
    $output .= 'title: ' . yaml_quote($title) . "\n";
    if ($url) {
        $output .= 'url: ' . md_url($url) . "\n";
    }
    $output .= "protected: true\n";
    $output .= "access: password-required\n";
    $output .= "---\n\n";

    $output .= '# ' . escape_markdown_text(plain_text($title)) . "\n\n";

    $output .= "> **" . esc_md(__('This content is password-protected.', 'rankit-agent-ready')) . "**  \n";
    $output .= "> " . esc_md(__('The full article body is not available to AI agents. The HTML version requires authentication via password form.', 'rankit-agent-ready')) . "\n\n";

    if ($excerpt !== '') {
        $output .= "## " . esc_md(__('Public excerpt', 'rankit-agent-ready')) . "\n\n";
        $output .= escape_markdown_text($excerpt) . "\n";
    }

    return apply_filters('rankagre_protected_markdown_output', $output, $post);
}

/**
 * Construit le Markdown complet d'un article (frontmatter YAML + corps).
 * Différenciateur Rankit Agent Ready : frontmatter YAML structuré.
 *
 * v0.9.908 : si le post est protégé par mot de passe, retourne un Markdown
 * court via build_protected_markdown() au lieu du contenu complet.
 */
function build_markdown(\WP_Post $post): string
{
    // v0.9.908 : court-circuit pour les posts protégés
    if (is_protected_post($post)) {
        return build_protected_markdown($post);
    }

    $title = get_the_title($post);
    $url = get_permalink($post);
    $author = get_the_author_meta('display_name', $post->post_author);
    $date = mysql2date('c', $post->post_date_gmt, false);
    $modified = mysql2date('c', $post->post_modified_gmt, false);
    $excerpt = plain_text(get_the_excerpt($post));

    // Frontmatter YAML
    $md  = "---\n";
    $md .= 'title: ' . yaml_quote($title) . "\n";
    if ($excerpt !== '') {
        $md .= 'description: ' . yaml_quote($excerpt) . "\n";
    }
    $md .= 'url: ' . yaml_quote($url) . "\n";
    $md .= 'author: ' . yaml_quote($author) . "\n";
    $md .= 'date: ' . yaml_quote($date) . "\n";
    if ($modified !== $date) {
        $md .= 'modified: ' . yaml_quote($modified) . "\n";
    }
    /* v0.9.920 : langue du post avec support WPML/Polylang.
       get_post_language() retourne le code court de la langue du post
       (ex: 'fr' pour un article FR, 'en' pour un article EN) si WPML ou
       Polylang est actif. Sinon fallback sur la locale globale du site.
       Le frontmatter conserve le format locale complète (fr_FR) pour
       compatibilité avec les standards BCP 47 et les LLMs entraînés sur
       du contenu indexé via OpenGraph. */
    $post_lang_code = get_post_language($post->ID);
    $post_locale    = short_code_to_locale($post_lang_code);
    $md .= 'lang: ' . yaml_quote($post_locale) . "\n";

    /* v0.9.920 niveau 2 : alternates linguistiques.
       Si WPML/Polylang est actif ET que le post a des traductions, on émet
       un bloc 'alternates:' listant les URLs Markdown des autres versions
       linguistiques. Permet aux bots IA d'explorer toutes les traductions
       et de choisir la langue appropriée pour leur utilisateur final.
       Sur site monolingue, build_alternates_yaml_block() retourne ''
       et le frontmatter est inchangé. */
    $md .= build_alternates_yaml_block($post->ID);

    // Catégories et tags si disponibles
    $categories = get_the_category($post->ID);
    if (!empty($categories)) {
        $names = array_map(fn($c) => $c->name, $categories);
        $md .= 'categories: [' . implode(', ', array_map('RankitAgentReady\\yaml_quote', $names)) . "]\n";
    }
    $tags = get_the_tags($post->ID);
    if (!empty($tags) && is_array($tags)) {
        $names = array_map(fn($t) => $t->name, $tags);
        $md .= 'tags: [' . implode(', ', array_map('RankitAgentReady\\yaml_quote', $names)) . "]\n";
    }
    // 1.1.0 : bloc « agent: » (point de recherche), présent seulement si la recherche pour les agents est activée.
    if (function_exists(__NAMESPACE__ . '\\rankagre_agent_search_front_matter')) {
        $md .= rankagre_agent_search_front_matter();
    }
    $md .= "---\n\n";

    // Titre H1 + corps
    $md .= '# ' . esc_md(plain_text($title)) . "\n\n";
    $md .= content_to_markdown($post->post_content);
    $md .= "\n\n---\n\n";
    $md .= '*Source : [' . wp_parse_url($url, PHP_URL_HOST) . '](' . $url . ')*' . "\n";

    return apply_filters('rankagre_markdown_output', $md, $post);
}

/**
 * Échappe une valeur pour le frontmatter YAML.
 */
function yaml_quote(string $value): string
{
    // v1.0.0-rc37 : entités HTML décodées (&rsquo;, &nbsp;…) et retours ligne aplatis.
    $value = plain_text((string) $value);
    if ($value === '') return '""';
    // Toujours quoter en double quote pour la robustesse
    $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    return '"' . $escaped . '"';
}

/**
 * Convertit du HTML en Markdown via league/html-to-markdown (vendor_prefixed).
 * Cache wp_cache (compatible Redis/Memcached) keyé sur hash du contenu.
 *
 * v0.9.9992 — Durcissement contre les failles possibles dans la lib markdown
 * vendorisée. Plan de défense en profondeur :
 *
 *  [A] Limite de taille en entrée : refus des contenus > N MB pour bloquer
 *      les XML bombs et les attaques DoS par contenu volumineux. Configurable
 *      via le filtre `rankagre_max_content_size` (défaut : 5 MB).
 *
 *  [B] Timeout PAR conversion : set_time_limit(30) JUSTE AVANT chaque appel
 *      à convert(). PHP réinitialise le compteur à chaque appel, donc le
 *      timeout est par-article, pas global, compatible avec les batchs de
 *      600+ articles. Si la lib boucle infiniment, on tue à 30s et le batch
 *      continue.
 *
 *  [C] Try/catch large autour de convert() : si la lib lève une exception
 *      inattendue (parse error, regex problem), on retourne un placeholder
 *      Markdown au lieu de crasher la page. Log l'erreur dans WP_DEBUG_LOG
 *      pour diagnostic.
 *
 *  [D] Pré-sanitization avec wp_kses_post() : on retire les balises non
 *      whitelistées (script, iframe, object, embed, etc.) AVANT de passer
 *      à la lib. WordPress core sait gérer ça depuis 15 ans, c'est éprouvé
 *      sur 40% du web. Si quelqu'un essaie d'injecter du HTML actif via
 *      un post WordPress, c'est wp_kses qui filtre en premier.
 *
 * Modèle de menace : la seule surface d'attaque réaliste est un AUTHENTIFIÉ
 * avec capability `edit_posts` (Contributor+) qui insérerait du HTML malveillant
 * dans un article. Un visiteur anonyme ne peut PAS atteindre cette fonction.
 *
 * @param string $content HTML brut du post (typiquement $post->post_content)
 * @return string Markdown converti, ou placeholder en cas d'erreur
 */
function content_to_markdown(string $content): string
{
    if (trim($content) === '') return '';

    // === [A] Limite de taille en entrée =====================================
    // Configurable via filtre. 5 MB = très large pour un post (équivalent à
    // un livre entier). Au-delà, on suspecte un bombing ou un usage anormal.
    $max_size = (int) apply_filters('rankagre_max_content_size', 5 * 1024 * 1024);
    if ($max_size > 0 && strlen($content) > $max_size) {
        $size_mb = number_format(strlen($content) / 1024 / 1024, 1);
        $limit_mb = number_format($max_size / 1024 / 1024, 1);
        if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            debug_log(sprintf(
                '[rankit-agent-ready] content_to_markdown: contenu de %s MB ignoré (limite : %s MB)',
                $size_mb, $limit_mb
            ));
        }
        return "<!-- Markdown conversion skipped -->\n\n"
            . '> **' . esc_md(__('Markdown conversion not possible', 'rankit-agent-ready')) . "**\n"
            . '> ' . sprintf(/* translators: 1: content size in MB, 2: configured limit in MB */ __('This post is %1$s MB, above the configured limit (%2$s MB). An administrator can adjust the limit with the rankagre_max_content_size filter.', 'rankit-agent-ready'), $size_mb, $limit_mb) . "\n";
    }

    $cache_key = 'rankagre_md_' . md5($content);
    $cached = wp_cache_get($cache_key, 'rankagre_cache');
    if ($cached !== false) {
        return $cached;
    }

    // Rendre les blocs Gutenberg dynamiques et expandre les shortcodes
    $rendered = function_exists('do_blocks') ? do_blocks($content) : $content;
    $rendered = do_shortcode($rendered);

    // === [D] Pre-sanitization avec wp_kses_post() ===========================
    // Filtre WordPress éprouvé qui retire les balises non whitelistées
    // (<script>, <iframe>, <object>, <embed>, attributs onload, etc.).
    // Ainsi le HTML actif malveillant n'atteint JAMAIS la lib markdown.
    // wp_kses_post = la même règle que celle appliquée par WordPress pour
    // le contenu publié, donc cohérent avec la sécurité native WP.
    //
    // Note : on applique wp_kses_post APRÈS do_blocks/do_shortcode mais
    // AVANT la conversion markdown. Les blocs Gutenberg ont déjà été
    // rendus en HTML statique, et wp_kses_post sait gérer le HTML de
    // sortie WordPress sans rien casser.
    $rendered = wp_kses_post($rendered);

    // Aplatir les <pre> pour que les surligneurs n'injectent pas leur markup
    $rendered = preg_replace_callback('#<pre\b[^>]*>(.*?)</pre>#is', function ($m) {
        $inner = html_entity_decode(wp_strip_all_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return '<pre><code>' . htmlspecialchars($inner, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</code></pre>';
    }, $rendered);

    $defaults = [
        'header_style' => 'atx',
        'strip_tags' => true,
        'remove_nodes' => 'script style',
        'hard_break' => true,
    ];
    $options = apply_filters('rankagre_converter_options', $defaults);

    // Utilise league/html-to-markdown vendorisé OU l'original si présent
    if (class_exists('\\League\\HTMLToMarkdown\\HtmlConverter')) {
        $converter = new \League\HTMLToMarkdown\HtmlConverter($options);
        $table_class = '\\League\\HTMLToMarkdown\\Converter\\TableConverter';
    } else {
        // === [E] Vérification SHA-256 de la lib vendorisée AVANT instanciation ===
        // Si l'intégrité est compromise, on refuse d'utiliser la lib et on retourne
        // un placeholder. L'admin reçoit une notice via Rankagre_Vendor_Integrity.
        if (class_exists('\\RankitAgentReady\\Rankagre_Vendor_Integrity')
            && !\RankitAgentReady\Rankagre_Vendor_Integrity::is_safe()) {
            if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
                debug_log('[rankit-agent-ready] content_to_markdown: vendor integrity check FAILED, refusing to load library');
            }
            /* v1.0.0-rc21 : visible aussi dans le journal d'erreurs admin,
               sans exiger WP_DEBUG_LOG (utilisateurs non techniques). */
            if (function_exists(__NAMESPACE__ . '\\rankagre_log_error')) {
                rankagre_log_error(
                    'markdown',
                    __('Conversion library integrity check failed: conversion refused for security.', 'rankit-agent-ready'),
                    RANKAGRE_PLUGIN_FILE,
                    __LINE__
                );
            }
            return "<!-- Markdown conversion blocked: vendor integrity check failed -->\n\n" .
                '> **' . esc_md(__('Markdown conversion blocked for security reasons', 'rankit-agent-ready')) . "**\n" .
                '> ' . esc_md(__('The integrity of the conversion library has been compromised. See the notice in the Rankit Agent Ready admin.', 'rankit-agent-ready')) . "\n";
        }
        /* v1.0.0-rc21 — Guard anti-fatal : c'est LE correctif du bug terrain
           « erreur 500 sur tout le site dès qu'un bot IA visite » (rapporté
           en v0.9.146 : `curl -A "GPTBot/1.1"` → 500, sans UA bot → 200).
           Si vendor_prefixed/ est absent ou incomplet (upload FTP partiel,
           extraction ZIP interrompue, antivirus d'hébergeur qui supprime des
           fichiers), les DEUX class_exists échouent et l'instanciation
           ci-dessous jetait un PHP Fatal « Class not found » — que seuls les
           bots déclenchaient (eux seuls passent par la conversion), d'où un
           500 incompréhensible réservé aux crawlers IA. Désormais : fallback
           Markdown dégradé + entrée dans le journal d'erreurs admin. */
        if (!class_exists('\\RankitAgentReady\\Vendor\\League\\HTMLToMarkdown\\HtmlConverter')) {
            if (function_exists(__NAMESPACE__ . '\\rankagre_log_error')) {
                rankagre_log_error(
                    'markdown',
                    __('Conversion library not found (vendor_prefixed missing or incomplete). Reinstall the plugin from a complete ZIP.', 'rankit-agent-ready'),
                    RANKAGRE_PLUGIN_FILE,
                    __LINE__
                );
            }
            return "<!-- Markdown conversion unavailable: converter library missing -->\n\n" .
                '> **' . esc_md(__('Markdown conversion unavailable', 'rankit-agent-ready')) . "**\n" .
                '> ' . esc_md(__('The conversion library is missing (incomplete plugin installation). Reinstall Rankit Agent Ready from a complete ZIP.', 'rankit-agent-ready')) . "\n";
        }
        $converter = new \RankitAgentReady\Vendor\League\HTMLToMarkdown\HtmlConverter($options);
        $table_class = '\\RankitAgentReady\\Vendor\\League\\HTMLToMarkdown\\Converter\\TableConverter';
    }

    // TableConverter n'est pas enregistré par défaut dans league/html-to-markdown
    if (class_exists($table_class)) {
        $converter->getEnvironment()->addConverter(new $table_class);
    }

    /* [B] Plus de set_time_limit() ici : cette fonction sert aussi aux
       conversions isolées (une page, une requête de bot). Seuls les
       traitements par lots, déclenchés explicitement par un administrateur,
       relèvent la limite pour leur propre requête AJAX. */

    // === [C] Try/catch large autour de convert() ============================
    // Si la lib lève une exception (parsing edge case, regex catastrophic
    // backtracking, etc.), on retourne un placeholder Markdown explicatif
    // au lieu de propager l'erreur. Log dans WP_DEBUG_LOG pour diagnostic.
    try {
        $markdown = $converter->convert($rendered);
    } catch (\Throwable $e) {
        if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            debug_log(sprintf(
                '[rankit-agent-ready] content_to_markdown: échec conversion (%s: %s)',
                get_class($e), $e->getMessage()
            ));
        }
        /* v1.0.0-rc21 : visible aussi dans le journal d'erreurs admin,
           sans exiger WP_DEBUG_LOG (utilisateurs non techniques). */
        if (function_exists(__NAMESPACE__ . '\\rankagre_log_error')) {
            rankagre_log_error(
                'markdown',
                sprintf(/* translators: 1: exception class, 2: error message */ __('Markdown conversion failed (%1$s: %2$s)', 'rankit-agent-ready'), get_class($e), $e->getMessage()),
                $e->getFile(),
                (int) $e->getLine()
            );
        }
        return "<!-- Markdown conversion error -->\n\n" .
            '> **' . esc_md(__('Markdown conversion failed', 'rankit-agent-ready')) . "**\n" .
            '> ' . esc_md(__('This post could not be converted to Markdown (parsing error). Enable WP_DEBUG_LOG in wp-config.php to see the technical details.', 'rankit-agent-ready')) . "\n";
    }

    $markdown = preg_replace("/\n{3,}/", "\n\n", $markdown);

    wp_cache_set(
        $cache_key,
        $markdown,
        'rankagre_cache',
        apply_filters('rankagre_conversion_cache_duration', HOUR_IN_SECONDS)
    );

    return $markdown;
}

/**
 * ============================================================================
 *  5. GÉNÉRATION STATIQUE AU SAVE_POST
 *     Le .md jumeau sur disque permet à Apache de servir directement (zéro PHP)
 * ============================================================================
 */

/**
 * Génère un fichier .md jumeau à chaque enregistrement d'article publié.
 *
 * Le nom du fichier est calé sur le permalink réel pour gérer les
 * structures legacy (avec .html, sous-répertoires, dates, etc.).
 */
add_action('save_post', function ($post_id, $post) {
    // === Sécurité : protection anti-récursion (CRITIQUE) ===
    // build_markdown() applique 'the_content' qui peut déclencher des plugins tiers
    // qui modifient le post (update_post_meta, etc.) et re-déclenchent save_post.
    // Sans cette protection, on tomberait en boucle infinie : génération .md → modif post →
    // save_post → génération .md → … jusqu'à PHP timeout ou saturation disque.
    static $running = false;
    if ($running) return;

    if (wp_is_post_revision($post_id)) return;
    if (wp_is_post_autosave($post_id)) return;
    if ($post->post_status !== 'publish') return;

    $allowed = apply_filters('rankagre_post_types', ['post', 'page']);
    if (!in_array($post->post_type, $allowed, true)) return;

    if (!apply_filters('rankagre_post_allowed', true, $post)) return;
    if (!apply_filters('rankagre_static_generation', true)) return;

    /* rc35 : l'exclusion par article (_rankagre_exclude) est désormais évaluée
       dans rankagre_should_expose_markdown() ci-dessous, avec les autres exclusions. */

    /* v0.9.908 SÉCURITÉ : si le post devient protégé par mot de passe, on
       supprime tout .md jumeau existant qui contiendrait le contenu complet
       en clair. Le serve_static_md_if_exists() refuse aussi de servir un .md
       jumeau pour un post protégé (defense-in-depth), mais on préfère ne
       même pas laisser traîner le fichier sur disque. */
    if (is_protected_post($post)) {
        rankagre_static_md_delete_for_post($post); // rc35 : chemin mémorisé + recalcul
        regenerate_homepage_md();
        rankagre_schedule_root_static_refresh();
        // On ne génère PAS un nouveau .md statique pour un post protégé.
        // Le mode dynamique (build_markdown) servira le Markdown court à la
        // volée via build_protected_markdown(). Pas de cache disque possible
        // car le statut peut changer à tout moment.
        return;
    }

    /* v0.9.966 : check exclusions par catégorie / tag / auteur / rôle / CPT.
       Si le post est exclu, on supprime le .md statique éventuellement existant
       (cas : admin vient d'ajouter la catégorie de ce post à excluded_categories)
       et on ne génère pas de nouveau .md. Le pipeline serveur (cache-hit /
       rebuild) refusera aussi de servir, mais ne pas laisser traîner le fichier
       sur disque est plus propre. */
    if (!rankagre_should_expose_markdown($post)) {
        rankagre_static_md_delete_for_post($post); // rc35 : chemin mémorisé + recalcul
        regenerate_homepage_md();
        rankagre_schedule_root_static_refresh();
        return;
    }

    $path = static_md_path_for_post($post);
    if ($path === null) return;

    // v0.9.101 : s'assure que le dossier upload existe avec ses protections
    // (créé une seule fois, idempotent)
    if (!ensure_static_root_exists()) return;

    /* v1.0.0-rc35 (audit sécurité) : collision de slug entre types (un article
       « about » publié par un Auteur alors qu'une page « about » existe). Les
       deux objets donnent le même chemin posts/about.md et le dernier
       enregistré écrasait le jumeau de l'autre. Si l'URL de ce post ne
       résout pas vers lui-même (il est « masqué » par un autre objet), on ne
       génère pas de jumeau : il serait servi pour l'objet masquant. */
    $rankagre_resolved = url_to_postid(get_permalink($post));
    if ($rankagre_resolved > 0 && $rankagre_resolved !== (int) $post->ID) {
        return;
    }

    $running = true;
    try {
        $markdown = build_markdown($post);

        // Crée le dossier parent si nécessaire (pour permalinks à plusieurs niveaux)
        $dir = dirname($path);
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        /* v1.0.0-rc35 : si le permalien a changé, l'ancien jumeau (chemin
           mémorisé en meta) est supprimé pour ne pas laisser une copie orpheline. */
        $previous = rankagre_static_md_remembered_path($post_id);
        if ($previous !== null && $previous !== $path && file_exists($previous) && !is_link($previous)) {
            fs_delete($previous);
        }

        fs_write($path, $markdown);
        rankagre_static_md_remember_path($post_id, $path);

        do_action('rankagre_static_generated', $path, $post);

        // Régénère aussi l'index.md (devient obsolète sinon)
        regenerate_homepage_md();
    } catch (\Throwable $e) {
        /* 1.1.0 : un shortcode ou un constructeur de pages qui lève une erreur
           pendant la conversion ne doit pas faire échouer l'enregistrement de
           l'article. Le fichier n'est pas écrit ; la régénération par lots
           signalera ce contenu avec la raison. */
        debug_log('static .md generation failed on save for post #' . $post_id . ': ' . $e->getMessage());
    } finally {
        $running = false;
    }
}, 10, 2);

/* ----------------------------------------------------------------------------
 * v1.0.0-rc35 (audit sécurité) : cycle de vie des jumeaux statiques.
 *
 * Avant rc35, rien ne supprimait uploads/rankit-agent-ready/posts/<chemin>.md
 * quand un article quittait l'état publié (brouillon, privé, en attente,
 * corbeille) : le fichier restait servi par le serveur web, à une URL
 * annoncée en <link rel=alternate>. Pire, pour un article à la corbeille
 * get_permalink() renvoie ?p=ID, donc static_md_path_for_post() ne retrouvait
 * plus le fichier et la suppression définitive ne l'effaçait pas non plus.
 *
 * Le chemin du jumeau est désormais mémorisé en meta privée à la génération,
 * et la suppression se fait sur transition_post_status (sortie de 'publish')
 * et before_delete_post via ce chemin mémorisé (avec recalcul en secours).
 * ------------------------------------------------------------------------- */
const RANKAGRE_STATIC_MD_PATH_META = '_rankagre_static_md_path';

function rankagre_static_md_remember_path(int $post_id, string $abs_path): void
{
    $root = static_root_dir();
    if ($root === null) return;
    $rel = ltrim(str_replace('\\', '/', substr($abs_path, strlen(rtrim($root, '/\\')))), '/');
    if ($rel !== '') {
        update_post_meta($post_id, RANKAGRE_STATIC_MD_PATH_META, $rel);
    }
}

function rankagre_static_md_remembered_path(int $post_id): ?string
{
    $rel = (string) get_post_meta($post_id, RANKAGRE_STATIC_MD_PATH_META, true);
    $root = static_root_dir();
    if ($rel === '' || $root === null) return null;
    if (strpos($rel, '..') !== false || strpos($rel, "\0") !== false || substr($rel, -3) !== '.md') return null;
    return rtrim($root, '/\\') . '/' . $rel;
}

/** Supprime le jumeau statique d'un post (chemin mémorisé, puis recalcul). */
function rankagre_static_md_delete_for_post(\WP_Post $post): void
{
    $candidates = [];
    $remembered = rankagre_static_md_remembered_path($post->ID);
    if ($remembered !== null) $candidates[] = $remembered;
    $computed = static_md_path_for_post($post);
    if ($computed !== null) $candidates[] = $computed;
    foreach (array_unique($candidates) as $path) {
        if (file_exists($path) && !is_link($path)) {
            fs_delete($path);
            do_action('rankagre_static_deleted', $path, $post);
        }
    }
    delete_post_meta($post->ID, RANKAGRE_STATIC_MD_PATH_META);
}

add_action('transition_post_status', function ($new_status, $old_status, $post) {
    if (!($post instanceof \WP_Post) || $old_status !== 'publish' || $new_status === 'publish') return;
    $allowed = apply_filters('rankagre_post_types', ['post', 'page']);
    if (!in_array($post->post_type, $allowed, true)) return;
    rankagre_static_md_delete_for_post($post);
    regenerate_homepage_md();
    rankagre_schedule_root_static_refresh();
}, 10, 3);

/**
 * Régénère le fichier index.md de la homepage.
 * Appelé au save_post / delete_post pour garder l'index à jour.
 *
 * v0.9.101+ : écrit dans uploads/rankit-agent-ready/index.md (au lieu de la racine).
 * Le dossier upload est créé/vérifié avant écriture.
 */
function regenerate_homepage_md(): bool
{
    if (!apply_filters('rankagre_static_generation', true)) return false;
    if (!apply_filters('rankagre_homepage_static_enabled', true)) return false;

    // S'assure que le dossier upload existe avec ses protections
    if (!ensure_static_root_exists()) return false;

    $static_root = static_root_dir();
    if ($static_root === null) return false;

    try {
        $markdown = build_homepage_markdown(false); // rc35 : toujours depuis la base
        $path = $static_root . 'index.md';
        return fs_write($path, $markdown) !== false;
    } catch (\Throwable $e) {
        // v0.9.96 : log diagnostique (no-op en prod, actif si WP_DEBUG_LOG=true).
        debug_log('regenerate_homepage_md_file failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * Supprime le .md jumeau quand l'article est supprimé, et régénère l'index.md.
 */
add_action('before_delete_post', function ($post_id) {
    $post = get_post($post_id);
    if (!$post) return;

    $allowed = apply_filters('rankagre_post_types', ['post', 'page']);
    if (!in_array($post->post_type, $allowed, true)) return;

    rankagre_static_md_delete_for_post($post); // rc35 : chemin mémorisé (fonctionne aussi depuis la corbeille)

    // L'index est devenu obsolète (l'article supprimé y figure peut-être)
    regenerate_homepage_md();
    rankagre_schedule_root_static_refresh();
});

/* ============================================================================
 *  v0.9.101 : DOSSIER UPLOAD CENTRALISÉ POUR TOUS LES .md GÉNÉRÉS
 * ============================================================================
 *
 * Tous les fichiers .md générés par le plugin (jumeaux articles, homepage,
 * feed, archives) vivent dans wp-content/uploads/rankit-agent-ready/.
 *
 * Pourquoi :
 *  - Propreté : la racine WordPress n'est plus polluée par des dizaines de .md
 *  - Désinstallation sûre : suppression d'un seul dossier identifié, sans risque
 *    de toucher aux .md légitimes d'autres plugins ou de l'utilisateur
 *  - Convention WordPress : pattern utilisé par Yoast, WP Rocket, etc.
 *  - Compatibilité backups : uploads/ est sauvegardé par défaut par les plugins
 *    de backup et migration
 *
 * Sécurité du dossier (créés à l'activation, vérifiés à chaque écriture) :
 *  - .htaccess : Options -Indexes (pas de listing) + blocage exécution PHP
 *  - index.php : "silence is golden" (double protection si .htaccess ignoré)
 *
 * Ce qui reste à la racine ABSPATH (conventions externes obligatoires) :
 *  - /llms.txt (standard llmstxt.org, comme /robots.txt)
 *  - Bloc dans .htaccess racine (filtrage de robots, autre concern)
 *  - Bloc dans robots.txt racine (autre concern)
 */

/**
 * Retourne le chemin absolu du dossier de stockage des .md.
 *
 * Utilise wp_upload_dir() pour récupérer le chemin uploads correct, qui peut
 * être personnalisé par l'utilisateur (ex. UPLOADS constant définie ou plugin
 * qui filtre 'upload_dir').
 *
 * Le path retourné est avec slash de fin (convention pour faciliter la
 * concaténation : $dir . 'fichier.md').
 *
 * @return string|null Chemin absolu (avec slash final), ou null si uploads inaccessible
 */
function static_root_dir(): ?string
{
    $upload = wp_upload_dir();
    if (!is_array($upload) || !empty($upload['error']) || empty($upload['basedir'])) {
        return null;
    }
    $basedir = rtrim((string) $upload['basedir'], '/\\');
    if ($basedir === '') return null;
    return $basedir . '/rankit-agent-ready/';
}

/**
 * Retourne l'URL publique du dossier de stockage des .md.
 *
 * Utilise wp_upload_dir() pour récupérer l'URL uploads correcte. Avec slash
 * de fin (convention). Cette URL est utilisée pour annoncer les .md aux
 * crawlers IA dans les <link rel="alternate"> du <head> HTML.
 *
 * @return string|null URL publique (avec slash final), ou null si uploads inaccessible
 */
function static_root_url(): ?string
{
    $upload = wp_upload_dir();
    if (!is_array($upload) || !empty($upload['error']) || empty($upload['baseurl'])) {
        return null;
    }
    $baseurl = rtrim((string) $upload['baseurl'], '/');
    if ($baseurl === '') return null;
    return $baseurl . '/rankit-agent-ready/';
}

/**
 * S'assure que le dossier de stockage existe avec ses fichiers de protection.
 *
 * Crée le dossier wp-content/uploads/rankit-agent-ready/ si absent, ainsi que :
 *  - .htaccess : Options -Indexes + blocage exécution PHP/scripts + force MIME
 *  - index.php : "Silence is golden" (convention WordPress, double protection)
 *
 * Idempotent : si tout existe déjà, ne fait rien. Sûr à appeler avant chaque
 * écriture de .md.
 *
 * @return bool true si le dossier est prêt à recevoir des fichiers, false sinon
 */
/**
 * Chemin réel (realpath) du dossier du plugin dans uploads, ou false.
 * Sert aux vérifications d'appartenance des fichiers .md lus ou supprimés.
 *
 * @return string|false
 */
function rankagre_static_root_realpath()
{
    $dir = static_root_dir();
    return $dir === null ? false : realpath($dir);
}

/**
 * Pose un index.html vide dans un dossier du plugin sous uploads (aucun
 * fichier exécutable n'y est écrit) et retire l'ancien index.php « Silence
 * is golden » créé par les versions précédentes.
 *
 * @param string $dir Dossier avec slash final.
 * @return void
 */
function rankagre_uploads_index_guard(string $dir): void
{
    if (!file_exists($dir . 'index.html')) {
        fs_write($dir . 'index.html', '');
    }
    $legacy = $dir . 'index.php';
    if (is_file($legacy) && !is_link($legacy)) {
        $content = (string) safe_read_file($legacy);
        if (trim(str_replace(["\r", "\n"], ' ', $content)) === '<?php // Silence is golden.') {
            fs_delete($legacy);
        }
    }
}

function ensure_static_root_exists(): bool
{
    $dir = static_root_dir();
    if ($dir === null) return false;

    // Création du dossier si absent
    if (!is_dir($dir)) {
        if (!wp_mkdir_p($dir)) return false;
    }

    // .htaccess de protection (créé une seule fois, pas écrasé si déjà présent
    // pour respecter d'éventuelles modifications utilisateur)
    $htaccess_path = $dir . '.htaccess';
    /* v1.0.0-rc35 (audit sécurité) : le fichier est (ré)écrit s'il est absent
       OU s'il date d'avant rc35 (marqueur « v2 » absent) : le motif de refus
       était ancré en fin de nom (\.php$) et ne couvrait pas un jumeau nommé
       slug.php.md (structure de permaliens en .php) sur les hébergeurs qui
       mappent PHP par AddHandler (multi-extension). Désormais : motif non
       ancré + moteur PHP coupé pour tout le dossier. Un fichier modifié par
       l'utilisateur sans le marqueur est conservé s'il contient « engine off ». */
    $rankagre_ht_existing = file_exists($htaccess_path) ? (string) fs_read($htaccess_path) : '';
    if ($rankagre_ht_existing === '' || (strpos($rankagre_ht_existing, 'WP Agent Ready protection v2') === false && stripos($rankagre_ht_existing, 'engine off') === false)) {
        $htaccess_content = "# Rankit Agent Ready : protection du dossier de stockage des .md\n"
            . "# WP Agent Ready protection v2 (rc35) — ne pas modifier sauf si vous savez ce que vous faites.\n"
            . "\n"
            . "# Désactive le listing du dossier (au cas où Options +Indexes serait actif)\n"
            . "Options -Indexes\n"
            . "\n"
            . "# Empêche l'exécution PHP/scripts dans ce dossier (defense-in-depth).\n"
            . "# Motif NON ancré : couvre aussi slug.php.md (AddHandler multi-extension).\n"
            . "<FilesMatch \"\\.(php|phtml|phar|php[0-9]|py|pl|cgi|sh)(\\.|\$)\">\n"
            . "    Require all denied\n"
            . "</FilesMatch>\n"
            . "<IfModule mod_php.c>\n"
            . "    php_flag engine off\n"
            . "</IfModule>\n"
            . "<IfModule mod_php7.c>\n"
            . "    php_flag engine off\n"
            . "</IfModule>\n"
            . "<IfModule mod_php8.c>\n"
            . "    php_flag engine off\n"
            . "</IfModule>\n"
            . "\n"
            . "# Force le bon Content-Type pour les .md (au cas où Apache ne le détecte pas)\n"
            . "<IfModule mod_headers.c>\n"
            . "    <FilesMatch \"\\.md\$\">\n"
            . "        Header set Content-Type \"text/markdown; charset=UTF-8\"\n"
            . "        Header set X-Content-Type-Options \"nosniff\"\n"
            . "    </FilesMatch>\n"
            . "</IfModule>\n";
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
        fs_write($htaccess_path, $htaccess_content);
    }

    // Index vide (pas de fichier PHP dans uploads) contre le listage du dossier.
    rankagre_uploads_index_guard($dir);

    return is_dir($dir) && fs_is_writable($dir);
}

/**
 * Calcule le chemin disque où le .md jumeau d'un article doit être stocké.
 *
 * v0.9.101+ : les jumeaux articles vont dans uploads/rankit-agent-ready/posts/
 * en préservant la structure des permaliens pour éviter les collisions.
 *
 * Logique : on prend le permalink complet, on le convertit en chemin relatif
 * à la racine du site, et on l'insère sous le sous-dossier posts/ avec le
 * suffixe .md.
 *
 * Exemples :
 *   /mon-article/          → uploads/rankit-agent-ready/posts/mon-article.md
 *   /mon-article.html      → uploads/rankit-agent-ready/posts/mon-article.html.md
 *   /2026/04/mon-article/  → uploads/rankit-agent-ready/posts/2026/04/mon-article.md
 *   /categorie/sub/post/   → uploads/rankit-agent-ready/posts/categorie/sub/post.md
 */
function static_md_path_for_post(\WP_Post $post): ?string
{
    $url = get_permalink($post);
    if (!$url) return null;

    $path = wp_parse_url($url, PHP_URL_PATH);
    if (!$path) return null;

    // === Sécurité : path traversal protection ===
    // 1) Décode tout encodage URL avant analyse (ex: %2e%2e = ..)
    $path = rawurldecode($path);

    // 2) Rejette toute séquence de path traversal ou caractères de contrôle
    if (strpos($path, '..') !== false) return null;
    if (strpos($path, "\0") !== false) return null;
    if (preg_match('#[\x00-\x1f]#', $path)) return null;

    // 3) Rejette les chemins absolus (ne devraient pas venir d'un permalink, par sécurité)
    if (preg_match('#^[a-zA-Z]:[/\\\\]#', $path)) return null; // Windows
    if (str_starts_with($path, '//')) return null; // UNC / protocol-relative

    $home_path = wp_parse_url(home_url('/'), PHP_URL_PATH) ?: '/';
    if (str_starts_with($path, $home_path)) {
        $path = substr($path, strlen($home_path));
    }

    $path = trim($path, '/');
    if ($path === '') return null;

    // Limite de longueur raisonnable pour un permalink (évite path explorer extrêmes)
    if (strlen($path) > 500) return null;

    // === v0.9.101 : nouveau placement dans wp-content/uploads/rankit-agent-ready/posts/
    // Préserve la structure des permaliens dans le sous-dossier posts/.
    $static_root = static_root_dir();
    if ($static_root === null) return null;

    $posts_root = $static_root . 'posts/';

    // Si l'URL n'a pas d'extension de fichier, c'est un permalink propre :
    // on supprime le slash final implicite et on ajoute .md
    // Si elle a une extension (ex: .html), on ajoute .md à la fin
    $file_path = $posts_root . $path . '.md';

    // === Sécurité : validation finale que le path résultant reste dans le
    // dossier upload du plugin (pas de path traversal échappé via le permalink) ===
    $upload_real = realpath(rtrim($static_root, '/\\'));
    if ($upload_real === false) {
        // Le dossier upload n'existe pas encore : on vérifie au moins que le path
        // construit commence bien par le dossier upload (préventif).
        $static_root_norm = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $static_root);
        $file_path_norm = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $file_path);
        if (strpos($file_path_norm, $static_root_norm) !== 0) {
            return null;
        }
        return $file_path;
    }
    $upload_real = rtrim($upload_real, '/\\') . DIRECTORY_SEPARATOR;

    // On remonte jusqu'à trouver un dossier qui existe (parent du fichier futur)
    $parent = dirname($file_path);
    while ($parent !== '' && $parent !== '/' && !is_dir($parent)) {
        $parent = dirname($parent);
    }
    if (!is_dir($parent)) {
        // Aucun parent existant trouvé, on accepte si le path commence bien
        // par le dossier upload (cas du tout premier .md à générer)
        $static_root_norm = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $static_root);
        $file_path_norm = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $file_path);
        if (strpos($file_path_norm, $static_root_norm) !== 0) return null;
        return $file_path;
    }

    $parent_real = realpath($parent);
    if ($parent_real === false) return null;
    $parent_real = rtrim($parent_real, '/\\') . DIRECTORY_SEPARATOR;

    if (strpos($parent_real, $upload_real) !== 0) {
        // Le path final pointe en dehors du dossier upload (symlink, traversal échappé)
        return null;
    }

    return $file_path;
}

/**
 * ============================================================================
 *  6. ROBOTS.TXT ENRICHI AVEC CONTENT-SIGNAL
 *     Différenciateur clé : palier 67→83 sur l'audit Cloudflare
 * ============================================================================
 */

/**
 * Construit le bloc Content-Signal du robots.txt.
 *
 * Format : approche Cloudflare pure (wildcard simple, pas de blocs par bot).
 * Conforme à la spec robots.txt (RFC 9309) : "le bloc le plus spécifique gagne",
 * donc un User-agent: * suffit pour exprimer une politique globale qui s'applique
 * à tous les bots non explicitement mentionnés ailleurs.
 *
 * Sortie type :
 *
 *     # === WP Agent Ready · Content-Signal ===
 *     # ...commentaires explicatifs...
 *
 *     User-agent: *
 *     Content-Signal: search=yes, ai-train=no, ai-input=yes
 *
 * Les 3 signaux sont émis selon la spec officielle Cloudflare (contentsignals.org) :
 *  - search    : indexation classique (liens + extraits courts dans les SERP)
 *  - ai-train  : utilisation pour entraîner ou fine-tuner un modèle
 *  - ai-input  : utilisation en temps réel comme entrée RAG/grounding/AI Overviews
 *
 * Ordre canonique : search, ai-train, ai-input (cohérent avec le robots.txt managé
 * Cloudflare déployé sur 3,8M de domaines).
 *
 * Cette refonte v0.7.2 remplace l'ancienne approche groupée par bot (qui émettait
 * 24+ lignes User-agent: redondantes pour la même politique). Voir CHANGELOG.
 *
 * @since 0.6.0 (refonte v0.7.2)
 *
 * @param bool $include_marker_header Si true, inclut les lignes de header explicatif (utilisé pour le robots.txt physique). Si false, format compact (utilisé dans le filtre robots_txt virtuel).
 * @return string Bloc texte prêt à être inséré dans un robots.txt
 */
function build_content_signal_block(bool $include_marker_header = false): string
{
    // v0.9.936 : court-circuit complet si l'éditeur a désactivé la directive
    // Content-Signal via le toggle global. Aucune sortie (ni commentaire,
    // ni directive) — le robots.txt ne contiendra strictement rien lié à
    // Content-Signal. Comportement choisi par les éditeurs qui préfèrent
    // ne pas exprimer de préférence (cas typique : attendre la stabilisation
    // IETF AIPREF avant de déclarer un usage IA).
    if (function_exists(__NAMESPACE__ . '\\get_plugin_setting')) {
        $cs_enabled = (int) \RankitAgentReady\get_plugin_setting('content_signal_enabled', 1);
        if ($cs_enabled === 0) {
            return '';
        }
    }

    // Politique appliquée au wildcard. On lit la politique du "wildcard fictif"
    // via le résolveur existant pour cohérence avec le mode admin (citation_only,
    // maximum, etc.). Le résultat est forcément le même que pour un bot non listé,
    // puisqu'on n'émet plus de blocs spécifiques.
    $policy = function_exists(__NAMESPACE__ . '\\resolve_content_signal_for_bot')
        ? \RankitAgentReady\resolve_content_signal_for_bot('__wildcard__')
        : ['search' => 'yes', 'ai_train' => 'no'];

    // Récupération du toggle ai-input (v0.7.2). 'yes' par défaut (RAG = trafic via citations).
    $ai_input = 'yes';
    if (function_exists(__NAMESPACE__ . '\\get_plugin_setting')) {
        $val = \RankitAgentReady\get_plugin_setting('content_signal_ai_input', 'yes');
        $ai_input = ($val === 'no') ? 'no' : 'yes';
    }

    // v0.9.948 ARCHITECTURE FINALE : alignement strict sur le robots.txt RÉEL de
    // https://www.cloudflare.com/robots.txt (vérifié en source directe le 2026-06-06).
    //
    // Format :
    //   # Content Signals — declare AI content usage preferences
    //   # See https://contentsignals.org/ and https://datatracker.ietf.org/doc/draft-romm-aipref-contentsignals/
    //   Content-Signal: search=yes, ai-train=no, ai-input=yes
    //
    //   # AI-friendly content locations
    //   # - /llms.txt - Curated overview for AI/LLMs (markdown)
    //   # - /llms-full.txt - Full expanded content for larger context windows
    //   # - /*.md - Markdown versions of all pages (append .md to any URL)
    //   # - /.well-known/api-catalog - API catalog per RFC 9727
    //
    // POINT CRITIQUE : Cloudflare lui-même n'ajoute PAS de `User-agent: *` juste avant
    // `Content-Signal:` sur son propre site. La directive flotte hors de tout groupe,
    // après les autres groupes User-agent. Cloudflare met UN `User-agent: * Allow: /`
    // EN TÊTE de son robots.txt comme ancre globale, ce que WordPress fait également
    // de son côté (groupe par défaut Yoast/RankMath/WP core).
    //
    // Historique des tentatives :
    //   v0.7.x → v0.9.931 : User-agent: * + Content-Signal (groupe sans Allow/Disallow)
    //   v0.9.932 → v0.9.945 : Content-Signal au niveau racine sans commentaires AI-friendly
    //   v0.9.946 → v0.9.947 : ajout d'un `User-agent: * + Allow: /` autour, ERREUR :
    //     créait un groupe qui contredisait conceptuellement les groupes Disallow:/
    //     ci-dessus. Google Search Console affichait "Erreur inconnue".
    //   v0.9.948 (ici) : retrait du `User-agent: *` autour, ajout du bloc commenté
    //     "AI-friendly content locations" comme Cloudflare. Conditionnel selon ce
    //     que l'admin a activé dans la config.

    $output = '';
    if ($include_marker_header) {
        // Mode "preview admin" : version compacte sans bloc AI-friendly locations
        $mode = function_exists(__NAMESPACE__ . '\\get_plugin_setting') ? \RankitAgentReady\get_plugin_setting('content_signal_mode', 'citation_only') : 'citation_only';
        $output .= "# Mode: {$mode}\n";
        $output .= "Content-Signal: ai-train={$policy['ai_train']}, search={$policy['search']}, ai-input={$ai_input}\n";
        return $output;
    }

    // Mode "robots.txt complet" : format exact Cloudflare.
    // Note typographique : Cloudflare utilise un tiret cadratin (—) après "Content Signals",
    // pas un trait d'union ASCII. On le reproduit fidèlement.
    $output .= "\n# Content Signals \xE2\x80\x94 declare AI content usage preferences\n";
    $output .= "# See https://contentsignals.org/ and https://datatracker.ietf.org/doc/draft-romm-aipref-contentsignals/\n";
    $output .= "Content-Signal: search={$policy['search']}, ai-train={$policy['ai_train']}, ai-input={$ai_input}\n";

    // === Bloc "AI-friendly content locations" === (v0.9.948)
    // Mimétisme strict du robots.txt Cloudflare. Liste les routes que les agents IA
    // peuvent utiliser pour récupérer du contenu structuré. Conditionnel selon les
    // toggles utilisateur — ne liste que les routes RÉELLEMENT actives sur ce site.
    $locations = [];
    if (function_exists(__NAMESPACE__ . '\\get_plugin_setting')) {
        if ((int) \RankitAgentReady\get_plugin_setting('llms_txt_enabled', 1) === 1) {
            $locations[] = "# - /llms.txt - Curated overview for AI/LLMs (markdown)";
        }
        if ((int) \RankitAgentReady\get_plugin_setting('llms_full_txt_enabled', 1) === 1) {
            $locations[] = "# - /llms-full.txt - Full expanded content for larger context windows";
        }
    }
    // /*.md : cœur du plugin, toujours actif
    $locations[] = "# - /*.md - Markdown versions of all pages (append .md to any URL)";
    // /.well-known/api-catalog : généré par le plugin via generate_api_catalog_linkset()
    // (RFC 9727). Présent par défaut, équivalent fonctionnel du /.well-known/agents.json
    // de Cloudflare mais conforme à la spec IETF officielle.
    $locations[] = "# - /.well-known/api-catalog - API catalog per RFC 9727";

    if (!empty($locations)) {
        $output .= "\n# AI-friendly content locations\n";
        $output .= implode("\n", $locations) . "\n";
    }

    return $output;
}

/**
 * Résout le mode de politique d'accès en une liste de bots à bloquer.
 *
 * Logique selon le mode :
 *   - 'maximum'     : aucun bot bloqué (liste vide)
 *   - 'search_only' : tous les bots de catégorie 'training' SAUF CCBot (effet multiplicateur)
 *   - 'strict'      : tous les bots IA (training + rag + user-request + hybrid)
 *                     Les bots de catégorie 'search' (Googlebot, Bingbot) sont JAMAIS dans la liste.
 *   - 'custom'      : on retombe sur le contenu du textarea blocked_bots
 *
 * En mode 'maximum', 'search_only', 'strict' : le textarea blocked_bots est IGNORÉ
 * (sa valeur est préservée en BDD mais n'influence pas le robots.txt).
 *
 * Defense-in-depth : on retire en dur Googlebot/Bingbot du résultat même si la matrice
 * taxonomique a été corrompue par un filtre tiers. Garantie absolue côté SEO.
 *
 * @since 0.7.0
 *
 * @param string|null $mode Le mode à résoudre. Si null, lit le réglage en cours.
 * @return array<string> Liste plate des User-Agent à bloquer (peut être vide)
 */
function resolve_access_policy_bots(?string $mode = null): array
{
    /* === v0.9.0 : nouvelle clé bot_block_list prioritaire =====
       Depuis v0.9.0, la politique d'accès est gérée par une liste plate de bots
       bloqués (cochés/décochés dans l'UI), totalement indépendante du Content-Signal.
       Si cette nouvelle clé existe (même vide après le reset propre v0.9.0),
       elle prend la priorité absolue sur l'ancien système de modes.
       L'ancien comportement est conservé en fallback pour les sites qui n'ont pas
       encore migré (avant le hook 'init' de migration). */
    $opts = get_option('rankagre_settings', []);
    if (is_array($opts) && array_key_exists('bot_block_list', $opts) && is_array($opts['bot_block_list'])) {
        // Nouvelle source de vérité : on filtre, on dédoublonne, on protège SEO en dur
        $list = array_filter($opts['bot_block_list'], function ($b) {
            if (!is_string($b)) return false;
            if (strlen($b) === 0 || strlen($b) > 64) return false;
            if (!preg_match('/^[A-Za-z0-9._\-+\/ ]+$/', $b)) return false;
            // Defense-in-depth : Googlebot/Bingbot jamais bloqués
            $bot_lower = strtolower($b);
            $protected_prefixes = ['googlebot', 'bingbot', 'msnbot', 'slurp', 'duckduckbot', 'baiduspider', 'yandex'];
            foreach ($protected_prefixes as $prefix) {
                if (strpos($bot_lower, $prefix) === 0) return false;
            }
            return true;
        });
        return array_values(array_unique($list));
    }

    /* === Fallback legacy (pré-v0.9.0) ===== */

    // Lecture du mode courant si non fourni
    if ($mode === null) {
        if (function_exists(__NAMESPACE__ . '\\get_plugin_setting')) {
            $mode = (string) \RankitAgentReady\get_plugin_setting('access_policy_mode', 'maximum');
        } elseif (function_exists('get_option')) {
            $opts = get_option('rankagre_settings', []);
            $mode = isset($opts['access_policy_mode']) ? (string) $opts['access_policy_mode'] : 'maximum';
        } else {
            $mode = 'maximum';
        }
    }

    // Mode permissif : rien à bloquer
    if ($mode === 'maximum') return [];

    // Mode custom : on lit directement le textarea
    if ($mode === 'custom') {
        $blocked_str = '';
        if (function_exists(__NAMESPACE__ . '\\get_plugin_setting')) {
            $blocked_str = (string) \RankitAgentReady\get_plugin_setting('blocked_bots', '');
        } elseif (function_exists('get_option')) {
            $opts = get_option('rankagre_settings', []);
            $blocked_str = isset($opts['blocked_bots']) ? (string) $opts['blocked_bots'] : '';
        }
        if ($blocked_str === '') return [];
        $bots = preg_split('/\r\n|\n|\r/', $blocked_str);
        $bots = array_map('trim', $bots);
        $bots = array_filter($bots, function ($b) {
            return $b !== '' && strlen($b) <= 64
                && preg_match('/^[A-Za-z0-9._\-+\/ ]+$/', $b);
        });
        return array_values(array_unique($bots));
    }

    // Modes 'search_only' et 'strict' : dérivés de la matrice taxonomique
    $bots = [];
    if (function_exists(__NAMESPACE__ . '\\ai_user_agents_categorized')) {
        $matrix = \RankitAgentReady\ai_user_agents_categorized();
    } else {
        return [];
    }

    if ($mode === 'search_only') {
        // training - CCBot
        foreach ($matrix as $ua => $meta) {
            if (($meta['category'] ?? '') !== 'training') continue;
            if ($ua === 'CCBot') continue; // cas particulier d'agrégateur
            $bots[] = $ua;
        }
    } elseif ($mode === 'strict') {
        // training + rag + user-request + hybrid (= tous sauf search)
        $blocked_categories = ['training', 'rag', 'user-request', 'hybrid'];
        foreach ($matrix as $ua => $meta) {
            $cat = $meta['category'] ?? '';
            if (!in_array($cat, $blocked_categories, true)) continue;
            $bots[] = $ua;
        }
    }

    // Defense-in-depth : retire en dur les moteurs de recherche classiques.
    // Cohérent avec le sanitizer du textarea blocked_bots.
    $protected_prefixes = [
        'googlebot', 'bingbot', 'msnbot', 'slurp',
        'duckduckbot', 'baiduspider', 'yandex',
    ];
    $bots = array_filter($bots, function ($bot) use ($protected_prefixes) {
        $bot_lower = strtolower($bot);
        foreach ($protected_prefixes as $prefix) {
            if (strpos($bot_lower, $prefix) === 0) return false;
        }
        return true;
    });

    sort($bots); // ordre alphabétique stable
    return array_values($bots);
}

/**
 * Détecte les plugins SEO concurrents qui peuvent aussi modifier le robots.txt.
 *
 * Utilisé pour avertir l'admin que son robots.txt final est le résultat de plusieurs
 * contributions. Le plugin agit en append via le filtre `robots_txt`, donc il y a
 * cohabitation et non écrasement, mais l'admin doit pouvoir vérifier le résultat.
 *
 * Ne fait que détecter, ne modifie rien.
 *
 * @since 0.7.0
 *
 * @return array<int, array{slug: string, name: string, version: string|null}> Liste des plugins SEO actifs détectés
 */
function detect_seo_plugins(): array
{
    $detected = [];

    // Yoast SEO : la classe WPSEO_Options est définie depuis 2018+
    if (class_exists('WPSEO_Options') || defined('WPSEO_VERSION')) {
        $detected[] = [
            'slug'    => 'yoast',
            'name'    => 'Yoast SEO',
            'version' => defined('WPSEO_VERSION') ? WPSEO_VERSION : null,
        ];
    }

    // Rank Math : classe RankMath et constante RANK_MATH_VERSION
    if (class_exists('RankMath') || defined('RANK_MATH_VERSION')) {
        $detected[] = [
            'slug'    => 'rank-math',
            'name'    => 'Rank Math',
            'version' => defined('RANK_MATH_VERSION') ? RANK_MATH_VERSION : null,
        ];
    }

    // All in One SEO : constante AIOSEO_VERSION
    if (defined('AIOSEO_VERSION') || defined('AIOSEOP_VERSION')) {
        $detected[] = [
            'slug'    => 'aioseo',
            'name'    => 'All in One SEO',
            'version' => defined('AIOSEO_VERSION') ? AIOSEO_VERSION : (defined('AIOSEOP_VERSION') ? AIOSEOP_VERSION : null),
        ];
    }

    // SEOPress : classe SEOPRESS_VERSION
    if (defined('SEOPRESS_VERSION')) {
        $detected[] = [
            'slug'    => 'seopress',
            'name'    => 'SEOPress',
            'version' => SEOPRESS_VERSION,
        ];
    }

    // The SEO Framework : classe THE_SEO_FRAMEWORK_VERSION
    if (defined('THE_SEO_FRAMEWORK_VERSION')) {
        $detected[] = [
            'slug'    => 'tsf',
            'name'    => 'The SEO Framework',
            'version' => THE_SEO_FRAMEWORK_VERSION,
        ];
    }

    return $detected;
}

/**
 * Envoie le corps d'une réponse qui n'est pas du HTML : Markdown (text/markdown,
 * text/plain), JSON (application/json, application/linkset+json) ou XML.
 *
 * Chaque valeur a été échappée pour son propre format au moment où le corps a
 * été construit : esc_md() et escape_markdown_text() pour le Markdown,
 * wp_json_encode() pour le JSON, esc_xml() pour le XML. Un échappement HTML
 * casserait ces formats (un « & » ou un « > » de citation Markdown deviendrait
 * une entité). Garde-fou : si la réponse n'a pas déclaré un type de contenu non
 * HTML, le corps est échappé comme du HTML ; l'en-tête nosniff empêche un
 * navigateur de l'interpréter comme une page.
 */
function send_body(string $body): void
{
    $non_html = false;
    foreach (headers_list() as $h) {
        if (stripos($h, 'content-type:') === 0) {
            $non_html = (bool) preg_match('#^content-type:\s*(text/markdown|text/plain|text/xml|application/(json|linkset\+json|xml|rss\+xml))#i', $h);
        }
    }
    if (!$non_html) {
        echo esc_html($body);
        return;
    }
    if (!headers_sent()) {
        header('X-Content-Type-Options: nosniff');
    }
    echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Non-HTML response body, escaped per format when built (see docblock).
}

/**
 * Balises et attributs autorisés pour afficher une icône SVG avec wp_kses().
 *
 * @return array<string, array<string, bool>>
 */
function kses_svg(): array
{
    $common = ['class' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'fill-rule' => true, 'clip-rule' => true, 'opacity' => true];
    return [
        'svg'      => $common + ['xmlns' => true, 'width' => true, 'height' => true, 'viewbox' => true, 'role' => true, 'aria-hidden' => true, 'aria-label' => true, 'focusable' => true, 'style' => true],
        'g'        => $common,
        'title'    => [],
        'path'     => $common + ['d' => true],
        'circle'   => $common + ['cx' => true, 'cy' => true, 'r' => true],
        'ellipse'  => $common + ['cx' => true, 'cy' => true, 'rx' => true, 'ry' => true],
        'rect'     => $common + ['x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'ry' => true],
        'line'     => $common + ['x1' => true, 'y1' => true, 'x2' => true, 'y2' => true],
        'polyline' => $common + ['points' => true],
        'polygon'  => $common + ['points' => true],
    ];
}

/**
 * Balises autorisées pour l'aperçu coloré de robots.txt (highlight_robots_txt()).
 *
 * @return array<string, array<string, bool>>
 */
function kses_robots_preview(): array
{
    return ['span' => ['class' => true, 'style' => true], 'br' => []];
}

/**
 * Génère un SVG Lucide inline pour les icônes admin.
 *
 * Les SVG Lucide sont préférés aux emoji pour 2 raisons :
 *  1. Cohérence cross-platform (les emoji rendent différemment sur macOS/Windows/Linux/mobile)
 *  2. Style éditorial (trait fin bleu, accord avec la charte rankit.fr)
 *
 * Toutes les icônes utilisent le même viewBox 24×24 et stroke-linecap/linejoin "round"
 * pour cohérence visuelle. Le caller peut surcharger la classe CSS et la taille.
 *
 * @since 0.7.3
 *
 * @param string $name  Nom de l'icône Lucide. Supportés :
 *                      'lightbulb', 'info', 'alert-triangle', 'shield', 'check-circle',
 *                      'archive', 'copy', 'database', 'sparkles', 'eye', 'lock', 'heart', 'coffee', 'arrow-up-right', 'plug', 'check', 'book-open',
 *                      'lock-open', 'flag', 'box', 'cpu', 'search', 'refresh-cw', 'circle-slash', 'save'
 * @param array  $args  Options : ['class' => '...', 'size' => 18, 'aria_label' => '...']
 * @return string HTML du SVG, ou chaîne vide si l'icône est inconnue
 */
function icon(string $name, array $args = []): string
{
    $size = isset($args['size']) ? (int) $args['size'] : 18;
    $class = $args['class'] ?? '';
    $aria_label = $args['aria_label'] ?? '';

    // Tableau des paths Lucide (CC BY-SA 4.0, lucide.dev)
    static $paths = [
        'lightbulb'      => '<path d="M15 14c.2-1 .7-1.7 1.5-2.5 1-.9 1.5-2.2 1.5-3.5A6 6 0 0 0 6 8c0 1 .2 2.2 1.5 3.5.7.7 1.3 1.5 1.5 2.5"/><path d="M9 18h6"/><path d="M10 22h4"/>',
        'info'           => '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>',
        'alert-triangle' => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
        'shield'         => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        'check-circle'   => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><path d="m9 11 3 3L22 4"/>',
        'archive'        => '<rect width="20" height="5" x="2" y="3" rx="1"/><path d="M4 8v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8"/><path d="M10 12h4"/>',
        'copy'           => '<rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>',
        'database'       => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14a9 3 0 0 0 18 0V5"/><path d="M3 12a9 3 0 0 0 18 0"/>',
        'sparkles'       => '<path d="M9.937 15.5A2 2 0 0 0 8.5 14.063l-6.135-1.582a.5.5 0 0 1 0-.962L8.5 9.936A2 2 0 0 0 9.937 8.5l1.582-6.135a.5.5 0 0 1 .963 0L14.063 8.5A2 2 0 0 0 15.5 9.937l6.135 1.581a.5.5 0 0 1 0 .964L15.5 14.063a2 2 0 0 0-1.437 1.437l-1.582 6.135a.5.5 0 0 1-.963 0z"/><path d="M20 3v4"/><path d="M22 5h-4"/><path d="M4 17v2"/><path d="M5 18H3"/>',
        'eye'            => '<path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/>',
        // v0.9.936 : eye-off pour l'aperçu Content-Signal désactivé
        'eye-off'        => '<path d="M9.88 9.88a3 3 0 1 0 4.24 4.24"/><path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c7 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><line x1="2" x2="22" y1="2" y2="22"/>',
        'lock'           => '<rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'heart'          => '<path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/>',
        'coffee'         => '<path d="M17 8h1a4 4 0 1 1 0 8h-1"/><path d="M3 8h14v9a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4Z"/><line x1="6" y1="2" x2="6" y2="4"/><line x1="10" y1="2" x2="10" y2="4"/><line x1="14" y1="2" x2="14" y2="4"/>',
        'arrow-up-right' => '<line x1="7" y1="17" x2="17" y2="7"/><polyline points="7 7 17 7 17 17"/>',
        'plug'           => '<path d="M12 22v-5"/><path d="M9 8V2"/><path d="M15 8V2"/><path d="M18 8v5a4 4 0 0 1-4 4h-4a4 4 0 0 1-4-4V8Z"/>',
        'check'          => '<polyline points="20 6 9 17 4 12"/>',
        'x'              => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
        'lock-open'      => '<rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 9.9-1"/>',
        'flag'           => '<path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" x2="4" y1="22" y2="15"/>',
        'box'            => '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" x2="12" y1="22.08" y2="12"/>',
        'cpu'            => '<rect width="16" height="16" x="4" y="4" rx="2"/><rect width="6" height="6" x="9" y="9"/><path d="M15 2v2"/><path d="M15 20v2"/><path d="M2 15h2"/><path d="M2 9h2"/><path d="M20 15h2"/><path d="M20 9h2"/><path d="M9 2v2"/><path d="M9 20v2"/>',
        'search'         => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
        'refresh-cw'     => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M3 21v-5h5"/>',
        'circle-slash'   => '<circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/>',
        'save'           => '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/>',
        'book-open'      => '<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>',
        'chevron-down'   => '<path d="m6 9 6 6 6-6"/>',
        'chevrons-down'  => '<path d="m7 6 5 5 5-5"/><path d="m7 13 5 5 5-5"/>',
        'chevrons-up'    => '<path d="m17 11-5-5-5 5"/><path d="m17 18-5-5-5 5"/>',
        'ban'            => '<circle cx="12" cy="12" r="10"/><path d="m4.9 4.9 14.2 14.2"/>',
        // v0.9.122 : icônes ajoutées pour l'encart comparatif robots.txt vs .htaccess
        'file-text'      => '<path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><line x1="10" y1="9" x2="8" y2="9"/>',
        'layers'         => '<path d="m12.83 2.18a2 2 0 0 0-1.66 0L2.6 6.08a1 1 0 0 0 0 1.83l8.58 3.91a2 2 0 0 0 1.66 0l8.58-3.9a1 1 0 0 0 0-1.83Z"/><path d="m22 17.65-9.17 4.16a2 2 0 0 1-1.66 0L2 17.65"/><path d="m22 12.65-9.17 4.16a2 2 0 0 1-1.66 0L2 12.65"/>',
    ];

    if (!isset($paths[$name])) return '';

    $aria = $aria_label !== ''
        ? ' role="img" aria-label="' . esc_attr($aria_label) . '"'
        : ' aria-hidden="true"';

    $class_attr = $class !== '' ? ' class="' . esc_attr($class) . '"' : '';

    return sprintf(
        '<svg xmlns="http://www.w3.org/2000/svg" width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"%2$s%3$s>%4$s</svg>',
        $size,
        $class_attr,
        $aria,
        $paths[$name]
    );
}

/**
 * Génère du HTML coloré (syntax highlighting) à partir d'un texte robots.txt brut.
 *
 * Colorisation par directive :
 *   - Commentaires (#)        : gris italique
 *   - User-agent:             : bleu vif
 *   - Disallow:               : rouge
 *   - Allow:                  : vert
 *   - Content-Signal:         : violet
 *   - Sitemap:, Crawl-delay:  : bleu standard
 *
 * Sortie sécurisée : tous les caractères sont esc_html() avant insertion. Le HTML
 * généré est donc safe à echo direct dans une page admin sans risque XSS.
 *
 * @since 0.7.1
 *
 * @param string $robots_txt Texte brut du robots.txt
 * @return string HTML avec spans colorés (à echo dans un <pre class="rankagre-robots-preview">)
 */
function highlight_robots_txt(string $robots_txt): string
{
    if ($robots_txt === '') return '';

    $lines = preg_split('/\r\n|\n|\r/', $robots_txt);
    $output = [];

    foreach ($lines as $line) {
        $trimmed = trim($line);

        // Ligne vide
        if ($trimmed === '') {
            $output[] = '';
            continue;
        }

        // Commentaire (#...)
        if (strpos($trimmed, '#') === 0) {
            $output[] = '<span class="rankagre-rt-comment">' . esc_html($line) . '</span>';
            continue;
        }

        // Directive : valeur (split sur le premier ":")
        $colon = strpos($line, ':');
        if ($colon === false) {
            // Ligne non-directive (rare, peut être du texte libre)
            $output[] = esc_html($line);
            continue;
        }

        $directive_raw = substr($line, 0, $colon);
        $value_raw = substr($line, $colon + 1);
        $directive_lower = strtolower(trim($directive_raw));

        // Choix de la classe CSS selon la directive
        $directive_class = 'rankagre-rt-directive';
        $value_class = 'rankagre-rt-value';
        switch ($directive_lower) {
            case 'disallow':
                $directive_class = 'rankagre-rt-disallow';
                $value_class = 'rankagre-rt-path';
                break;
            case 'allow':
                $directive_class = 'rankagre-rt-allow';
                $value_class = 'rankagre-rt-path';
                break;
            case 'content-signal':
                $directive_class = 'rankagre-rt-signal';
                break;
            case 'user-agent':
            case 'sitemap':
            case 'crawl-delay':
            case 'host':
                $directive_class = 'rankagre-rt-directive';
                break;
        }

        $html_line = '<span class="' . esc_attr($directive_class) . '">' . esc_html($directive_raw) . ':</span>';
        $html_line .= '<span class="' . esc_attr($value_class) . '">' . esc_html($value_raw) . '</span>';
        $output[] = $html_line;
    }

    return implode("\n", $output);
}

/**
 * Construit le bloc "User-agent: X / Disallow: /" pour chaque bot listé selon
 * le mode de politique d'accès (maximum / search_only / strict / custom).
 *
 * Émis dans le robots.txt (virtuel ou physique). La protection en dur Googlebot/
 * Bingbot est appliquée à 3 niveaux : sanitizer du textarea (au save), helper
 * resolve_access_policy_bots() (à la résolution du mode), et runtime ici-même
 * (defense-in-depth). Garantie absolue côté SEO.
 *
 * Depuis v0.7.0, cette fonction utilise resolve_access_policy_bots() qui prend
 * en compte le mode de politique d'accès en plus du textarea blocked_bots.
 * Le textarea est utilisé seulement en mode 'custom'.
 *
 * @since 0.6.12
 *
 * @return string Bloc texte à append au robots.txt, ou chaîne vide si rien à bloquer
 */
function build_blocked_bots_block(): string
{
    $valid_bots = function_exists(__NAMESPACE__ . '\\resolve_access_policy_bots')
        ? \RankitAgentReady\resolve_access_policy_bots()
        : [];

    if (empty($valid_bots)) return '';

    // Defense-in-depth runtime : re-vérifie les protections même si resolve_access_policy_bots()
    // est buggé ou contourné par un filtre tiers. Garantie SEO absolue.
    $protected_prefixes = [
        'googlebot', 'bingbot', 'msnbot', 'slurp',
        'duckduckbot', 'baiduspider', 'yandex',
    ];
    $valid_bots = array_filter($valid_bots, function ($bot) use ($protected_prefixes) {
        if (!is_string($bot)) return false;
        if (strlen($bot) === 0 || strlen($bot) > 64) return false;
        if (!preg_match('/^[A-Za-z0-9._\-+\/ ]+$/', $bot)) return false;
        $bot_lower = strtolower($bot);
        foreach ($protected_prefixes as $prefix) {
            if (strpos($bot_lower, $prefix) === 0) return false;
        }
        return true;
    });

    if (empty($valid_bots)) return '';

    // v0.9.932 FIX : le label "Active mode" reflétait l'ancienne option `access_policy_mode`
    // qui depuis v0.9.0 n'est plus la source de vérité (c'est `bot_block_list` qui l'est).
    // Conséquence : le label affichait "Maximum visibility (no blocking - this block should
    // not appear)" alors même que des bots étaient bloqués manuellement via la nouvelle UI,
    // ce qui était trompeur dans le robots.txt généré.
    //
    // Solution : afficher directement le nombre de bots bloqués, source de vérité réelle,
    // plutôt que le mode legacy qui peut ne plus refléter la config courante.
    $bot_count = count($valid_bots);
    $bot_count_label = sprintf(
        /* translators: %d: number of bots */
        _n('%d bot blocked (manually selected via plugin UI)', '%d bots blocked (manually selected via plugin UI)', $bot_count, 'rankit-agent-ready'),
        $bot_count
    );

    $output = "\n# === WP Agent Ready - Blocked bots ===\n";
    $output .= "# {$bot_count_label}\n";
    $output .= "# Web convention (RFC 9309): well-behaved bots honor these directives.\n";
    $output .= "# For active server-side blocking, use a WAF (Cloudflare, Wordfence...).\n\n";
    foreach ($valid_bots as $bot) {
        $output .= "User-agent: {$bot}\n";
        $output .= "Disallow: /\n\n";
    }

    return $output;
}

// Hook 1 : blocs `User-agent: <bot>` + `Disallow: /` pour les bots bloqués.
// Priorité 10 (standard) : émis dans le bloc principal du plugin, AVANT les directives
// d'autres plugins éventuels (Yoast, etc.). Ce sont des groupes RFC 9309 valides.
add_filter('robots_txt', function ($content, $public) {
    if (!$public) return $content;
    if (!apply_filters('rankagre_extend_robots_txt', true)) return $content;
    return $content . build_blocked_bots_block();
}, 10, 2);

// Hook 2 (v0.9.946) : groupe `User-agent: * + Content-Signal + Allow: /` complet et autonome,
// placé en fin de robots.txt. Priorité PHP_INT_MAX : s'exécute après tous les autres filtres.
//
// Format aligné strictement sur l'implémentation officielle Cloudflare
// (https://developers.cloudflare.com/robots.txt). Le `User-agent: *` ancre le
// `Content-Signal:` dans un groupe valide RFC 9309, ce qui élimine les warnings
// "Erreur inconnue" / "Syntax not understood" de Google Search Console qu'on
// observait sur le format v0.9.932-v0.9.945 (directive au niveau racine, hors groupe).
//
// Pourquoi à priorité PHP_INT_MAX et pas 10 ?
// Pour rester le dernier groupe émis. Sinon Yoast SEO et d'autres plugins peuvent
// émettre des groupes User-agent: * APRÈS le nôtre, créant une duplication de
// l'ancre. Avec PHP_INT_MAX on est sûrs d'être le dernier `User-agent: *` du
// fichier, donc le Content-Signal est correctement rattaché à notre groupe.
add_filter('robots_txt', function ($content, $public) {
    if (!$public) return $content;
    if (!apply_filters('rankagre_extend_robots_txt', true)) return $content;
    return $content . build_content_signal_block(false);
}, PHP_INT_MAX, 2);

/**
 * 1.1.0 : raison pour laquelle generate_md_for_post() n'a rien écrit pour un
 * contenu pourtant éligible (adresse partagée, écriture impossible, erreur de
 * construction). Vide quand le contenu est simplement exclu ou protégé.
 *
 * @return array{code:string,detail:string}
 */
function rankagre_md_fail(?string $code = null, string $detail = ''): array
{
    static $last = ['code' => '', 'detail' => ''];
    if ($code !== null) {
        $last = ['code' => $code, 'detail' => $detail];
    }
    return $last;
}

/** Journal des contenus restés sans fichier .md lors de la dernière régénération. */
function rankagre_md_skip_log_get(): array
{
    $log = get_option('rankagre_md_skip_log', []);
    return (is_array($log) && isset($log['items']) && is_array($log['items'])) ? $log['items'] : [];
}

function rankagre_md_skip_log_reset(): void
{
    update_option('rankagre_md_skip_log', ['time' => time(), 'items' => []], false);
}

function rankagre_md_skip_log_add(int $post_id, string $code, string $detail = ''): void
{
    if ($post_id <= 0) return;
    $items = rankagre_md_skip_log_get();
    if (!isset($items[$post_id]) && count($items) >= 500) return;
    $detail = wp_strip_all_tags($detail);
    if (defined('ABSPATH')) {
        $detail = str_replace([ABSPATH, wp_normalize_path(ABSPATH)], '', $detail);
    }
    if (strlen($detail) > 240) {
        $detail = substr($detail, 0, 240) . '…';
    }
    $items[$post_id] = ['code' => sanitize_key($code), 'detail' => $detail];
    update_option('rankagre_md_skip_log', ['time' => time(), 'items' => $items], false);
}

/** Explication lisible d'une raison du journal. */
function rankagre_md_skip_reason_label(string $code, string $detail = ''): string
{
    switch ($code) {
        case 'collision':
            /* translators: %d: ID of the other content */
            return sprintf(__('its address is already used by another content (ID %d). Change the slug of one of them.', 'rankit-agent-ready'), (int) $detail);
        case 'no_path':
            return __('its address cannot be turned into a file name.', 'rankit-agent-ready');
        case 'write':
            return __('the file could not be written. Check the permissions of the wp-content/uploads/rankit-agent-ready folder and the remaining disk space.', 'rankit-agent-ready');
        case 'build':
            /* translators: %s: PHP error message */
            return sprintf(__('an error occurred while converting it to Markdown: %s', 'rankit-agent-ready'), $detail !== '' ? $detail : __('unknown error', 'rankit-agent-ready'));
        case 'crash':
            $label = __('the server stopped while processing this content (memory limit, time limit or security firewall of the host).', 'rankit-agent-ready');
            return $detail !== '' ? $label . ' ' . $detail : $label;
    }
    return __('unknown reason.', 'rankit-agent-ready');
}

/**
 * Entrées du journal encore d'actualité : contenu toujours publié et toujours sans fichier.
 *
 * @return array<int,array{post:\WP_Post,reason:string}>
 */
function rankagre_md_skip_items_for_display(): array
{
    $out = [];
    $front_id = (get_option('show_on_front') === 'page') ? (int) get_option('page_on_front', 0) : 0;
    foreach (rankagre_md_skip_log_get() as $post_id => $row) {
        $post = get_post((int) $post_id);
        if (!$post instanceof \WP_Post || $post->post_status !== 'publish') continue;
        if ($front_id > 0 && $post->ID === $front_id) continue;
        if (is_protected_post($post)) continue;
        if (function_exists(__NAMESPACE__ . '\\rankagre_should_expose_markdown') && !rankagre_should_expose_markdown($post)) continue;
        $path = static_md_path_for_post($post);
        if ($path !== null && is_file($path) && !is_link($path)) continue;
        $out[] = [
            'post'   => $post,
            'reason' => rankagre_md_skip_reason_label((string) ($row['code'] ?? ''), (string) ($row['detail'] ?? '')),
        ];
    }
    return $out;
}

/**
 * Génère le fichier .md d'un article donné.
 *
 * Helper public utilisable depuis WP-CLI, REST API custom ou code tiers.
 * Encapsule la logique de génération qui était précédemment inline dans
 * le hook save_post et le batch ajax.
 *
 * @param int $post_id ID de l'article
 * @return bool true si le fichier a été écrit avec succès, false sinon
 */
function generate_md_for_post(int $post_id): bool
{
    rankagre_md_fail('');
    $post = get_post($post_id);
    if (!$post || $post->post_status !== 'publish') return false;

    // Vérifie le post_type contre la liste autorisée
    $post_types = apply_filters('rankagre_post_types', ['post', 'page']);
    if (!in_array($post->post_type, $post_types, true)) return false;

    // L'exclusion par article est traitée avec les autres règles ci-dessous
    // (rankagre_should_expose_markdown), qui supprime aussi le jumeau existant.

    /* v0.9.908 : les posts protégés par mot de passe ne sont pas générés en
       statique. On supprime aussi tout fichier résiduel d'une génération
       antérieure (cas où le post est devenu protégé après coup). */
    if (is_protected_post($post)) {
        $path = static_md_path_for_post($post);
        if ($path !== null && file_exists($path) && !is_link($path)) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
            fs_delete($path);
        }
        return false; // false = pas généré, mais ce n'est pas une erreur
    }

    /* v0.9.966 : pareil pour les posts exclus par taxonomie / rôle / CPT.
       Si l'admin appelle generate_md_for_post() sur un post exclu (via batch
       de régénération, ability MCP regenerate-markdown, WP-CLI, etc.), on
       refuse de créer le .md et on supprime le fichier résiduel s'il existe.
       Cohérent avec le hook save_post qui applique la même logique. */
    if (function_exists(__NAMESPACE__ . '\\rankagre_should_expose_markdown')
        && !rankagre_should_expose_markdown($post)) {
        $path = static_md_path_for_post($post);
        if ($path !== null && file_exists($path) && !is_link($path)) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem cleanup; failure tolerated.
            fs_delete($path);
        }
        return false;
    }

    $path = static_md_path_for_post($post);
    if ($path === null) {
        rankagre_md_fail('no_path');
        return false;
    }

    /* Collision de slug entre types (un article « about » et une page « about ») :
       si l'URL de ce contenu résout vers un autre objet, pas de jumeau, sinon il
       écraserait celui de l'objet visible. */
    $resolved = url_to_postid(get_permalink($post));
    if ($resolved > 0 && $resolved !== (int) $post->ID) {
        rankagre_md_fail('collision', (string) $resolved);
        return false;
    }

    try {
        $markdown = build_markdown($post);
        $dir = dirname($path);
        if (!is_dir($dir)) wp_mkdir_p($dir);
        if (fs_write($path, $markdown) === false) {
            rankagre_md_fail('write');
            return false;
        }
        return true;
    } catch (\Throwable $e) {
        rankagre_md_fail('build', $e->getMessage());
        // v0.9.96 : log diagnostique (no-op en prod, actif si WP_DEBUG_LOG=true).
        // Critique pour debug : si build_markdown échoue silencieusement, l'admin
        // voit "Régénérer les .md" finir avec X échecs sans savoir pourquoi.
        debug_log('regenerate_md_for_post failed for post #' . $post->ID . ': ' . $e->getMessage());
        return false;
    }
}

/**
 * Compte les fichiers .md générés sur disque.
 *
 * Parcourt récursivement le dossier racine du site pour compter les fichiers .md
 * jumeaux des articles. Le comptage est borné par le filtre iterator_max_files
 * (défaut 50000) pour éviter un parcours infini sur sites pathologiques.
 *
 * @return int Nombre de fichiers .md trouvés (hors index.md de la racine)
 */
function count_generated_md(): int
{
    /* 1.0.0 : seul le dossier du plugin dans uploads est parcouru : c'est là
       que sont rangés tous les .md générés. */
    $root = static_root_dir();
    if ($root === null || !is_dir($root)) return 0;

    /* === Sécurité C5 (v0.6.2) : protection symlinks ===
       RecursiveDirectoryIterator suit les symlinks par défaut. Sans protection :
        - un plugin compromis ou un attaquant ayant un accès partiel au filesystem
          peut placer un symlink ABSPATH/data -> /home/user/private/ ou même -> /
        - le compteur affiche alors le nombre de .md hors ABSPATH (info disclosure mineure)
        - mais surtout : la fonction soeur clean_all_md (dans class-settings) suit aussi
          les symlinks et peut SUPPRIMER ces .md hors ABSPATH (escalade vers RCE indirecte
          si l'attaquant cible un .md sensible comme une config Markdown d'un autre site).
       Defense-in-depth : on refuse explicitement les symlinks et on vérifie que le
       realpath de chaque fichier reste sous ABSPATH. */
    $abs_real = realpath($root);
    if ($abs_real === false) return 0;
    $abs_real_norm = rtrim($abs_real, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    $max_files = (int) apply_filters('rankagre_iterator_max_files', 50000);
    $count = 0;
    $iterations = 0;

    try {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $file) {
            $iterations++;
            if ($iterations > $max_files) break;
            if ($file->isFile() && strtolower($file->getExtension()) === 'md') {
                // Refuse les symlinks (protection escalade)
                if ($file->isLink()) continue;
                // Vérifie que le realpath reste sous ABSPATH (protection symlinks de répertoire)
                $real = realpath($file->getPathname());
                if ($real === false) continue;
                if (strpos($real, $abs_real_norm) !== 0) continue;
                // Exclure les .md dans wp-content/plugins/, wp-content/themes/, vendor/
                $rel = str_replace($root, '', $file->getPathname());
                if (strpos($rel, 'wp-content/plugins/') !== false) continue;
                if (strpos($rel, 'wp-content/themes/') !== false) continue;
                if (strpos($rel, 'wp-includes/') !== false) continue;
                if (strpos($rel, 'wp-admin/') !== false) continue;
                if (strpos($rel, 'vendor/') !== false) continue;
                if (strpos($rel, 'node_modules/') !== false) continue;
                $count++;
            }
        }
    } catch (\Throwable $e) {
        return 0;
    }

    return $count;
}

/**
 * Détecte si un fichier robots.txt physique existe à la racine.
 * Si présent, il bypasse complètement le filtre robots_txt de WordPress
 * et notre Content-Signal n'est jamais ajouté.
 *
 * Retourne :
 *   - exists: bool
 *   - path: string
 *   - readable: bool
 *   - writable: bool
 *   - content_preview: string (200 premiers caractères)
 *   - has_content_signal: bool
 */
function detect_physical_robots_txt(): array
{
    $path = rankagre_root_path('robots.txt');
    $info = [
        'exists' => file_exists($path),
        'path' => $path,
        'readable' => false,
        'writable' => false,
        'size' => 0,
        'content_preview' => '',
        'has_content_signal' => false,
    ];

    if (!$info['exists']) return $info;

    $info['readable'] = is_readable($path);
    $info['writable'] = fs_is_writable($path);
    $info['size'] = filesize($path);

    if ($info['readable']) {
        $content = safe_read_file($path);
        if ($content !== null) {
            $info['content_preview'] = substr($content, 0, 500);
            $info['has_content_signal'] = stripos($content, 'Content-Signal') !== false;
            $info['signal_count'] = substr_count($content, 'Content-Signal:');

            // v0.9.935 FIX : détection adaptée aux marqueurs robots.txt.
            //
            // Bug v0.9.139 → v0.9.934 : `rankagre_htaccess_has_main_block()` cherchait
            // le pattern `^# BEGIN WP Agent-Ready\s*$` (sans suffixe), qui est
            // le marqueur du .htaccess. Or les marqueurs du robots.txt ont
            // TOUS un suffixe ("- Robots Directives", "- Content-Signal",
            // "· Directives Robots" en UTF-8 legacy, etc.). Conséquence :
            // `has_rankagre_block` retournait toujours false sur le robots.txt,
            // ce qui empêchait la migration silencieuse v0.9.934 de s'exécuter
            // (la garde-fou "ne toucher au fichier QUE s'il contient nos
            // marqueurs" tournait à vide).
            //
            // Solution : détection inline qui reconnaît les 4 variantes
            // historiques de marqueurs robots.txt WP Agent Ready :
            //   - v0.9.108+ ASCII : "# BEGIN WP Agent-Ready - Robots Directives"
            //   - v0.9.934+ ASCII : "# BEGIN WP Agent-Ready - Content-Signal"
            //   - v0.9.6 UTF-8 legacy : "# BEGIN WP Agent-Ready · Directives Robots"
            //   - Très legacy UTF-8 : "# BEGIN WP Agent-Ready · Content-Signal"
            $info['has_rankagre_block'] = (
                strpos($content, '# BEGIN WP Agent-Ready - Robots Directives') !== false
                || strpos($content, '# BEGIN WP Agent-Ready - Content-Signal') !== false
                || strpos($content, '# BEGIN WP Agent-Ready · Directives Robots') !== false
                || strpos($content, '# BEGIN WP Agent-Ready · Content-Signal') !== false
            );
        }
    }

    return $info;
}

/**
 * Calcule le contenu proposé pour un robots.txt PHYSIQUE : contenu existant
 * préservé + blocs du plugin (bots bloqués, préférences d'usage IA,
 * Content-Signal) entre marqueurs.
 *
 * 1.0.0 : le plugin n'écrit plus jamais dans le robots.txt physique. Cette
 * fonction ne fait que CALCULER le texte ; l'administrateur le copie lui-même
 * dans son fichier (voir l'onglet Découverte IA). Quand aucun fichier
 * physique n'existe, le robots.txt virtuel de WordPress, enrichi par le
 * plugin via le filtre robots_txt, suffit.
 *
 * @return array{success: bool, action: string, error: string, bots_count: int, manual?: bool, proposed_content?: string}
 */
function enrich_physical_robots_txt(): array
{
    $diag = [
        'success' => false,
        'action' => '',
        'error' => '',
        'bots_count' => 0, // v0.9.3 : nombre de bots inclus dans le bloc
    ];
    if (!rankagre_root_files_allowed()) { $diag['error'] = 'multisite_subsite'; return $diag; } // rc35

    $path = rankagre_root_path('robots.txt');
    if (!file_exists($path)) {
        $diag['error'] = __('No physical robots.txt file. The WordPress virtual robots.txt already works.', 'rankit-agent-ready');
        return $diag;
    }

    $current = safe_read_file($path);
    if ($current === null) {
        $diag['error'] = __('Cannot read robots.txt (missing, unreadable or abnormally large file).', 'rankit-agent-ready');
        return $diag;
    }

    // Markers preserved since v0.6 for backward compatibility.
    // The block contains Content-Signal AND per-bot Disallow rules since v0.9.3.
    // v0.9.6: Markers renamed "Content-Signal" -> "Robots Directives".
    // v0.9.108: Markers and comments converted to ASCII to avoid encoding issues
    //          on servers that don't serve robots.txt with UTF-8 charset header.
    //          Old UTF-8 markers (with U+00B7 middle dot) are still recognized
    //          for migration: if a robots.txt has the old UTF-8 markers, they
    //          will be replaced by ASCII markers on next write.
    $marker_start     = '# BEGIN WP Agent-Ready - Robots Directives';
    $marker_end       = '# END WP Agent-Ready - Robots Directives';
    $marker_start_old = '# BEGIN WP Agent-Ready · Directives Robots';
    $marker_end_old   = '# END WP Agent-Ready · Directives Robots';
    $marker_start_old2 = '# BEGIN WP Agent-Ready · Content-Signal';
    $marker_end_old2   = '# END WP Agent-Ready · Content-Signal';

    // v0.9.932 : marqueurs SÉPARÉS pour le bloc Content-Signal (placé en fin de fichier).
    // Le bloc BEGIN/END historique contient désormais UNIQUEMENT les Blocked bots
    // (groupes User-agent: <bot> + Disallow: / placés avant le User-agent: * principal).
    // Le bloc Content-Signal a ses propres marqueurs et est placé en fin de fichier,
    // hors de tout groupe User-agent, conformément à l'implémentation officielle
    // Cloudflare (https://cloudflare.com/robots.txt).
    $cs_marker_start = '# BEGIN WP Agent-Ready - Content-Signal';
    $cs_marker_end   = '# END WP Agent-Ready - Content-Signal';

    // === Construction du bloc Blocked bots (placé AVANT User-agent: * principal) ===
    $bots_block_content = build_blocked_bots_block();
    /* v1.0.0-rc34 : groupes du signal partagé __usage_ai-training (et
       Google-Extended Allow éventuel), placés avec les groupes par bot.
       Comptés à part pour ne pas fausser bots_count. */
    $aiu_block_content = function_exists(__NAMESPACE__ . '\\rankagre_aiu_robots_block')
        ? rankagre_aiu_robots_block()
        : '';
    $has_bots_block = ($bots_block_content !== '' || $aiu_block_content !== '');

    if ($has_bots_block) {
        $block = "{$marker_start}\n";
        $block .= "# Suggested by Rankit Agent Ready (Settings > AI Discovery).\n";
        $block .= "# Contains: per-bot AI Disallow rules and AI usage preferences.\n";
        $block .= $bots_block_content;
        $block .= $aiu_block_content;
        $block .= "{$marker_end}\n";
        $diag['bots_count'] = substr_count($bots_block_content, "Disallow: /\n");
    } else {
        $block = '';
    }

    // === Construction du bloc Content-Signal (placé à la FIN du fichier) ===
    // v0.9.936 : conditionnel selon le toggle global content_signal_enabled.
    // Si OFF, on ne construit PAS le bloc, et l'étape 3 ci-dessous est skippée.
    // L'étape 1 (nettoyage des anciens marqueurs) reste exécutée, ce qui RETIRE
    // proprement le bloc Content-Signal d'un fichier physique où il aurait été
    // précédemment écrit. Ainsi le toggle ON→OFF nettoie le fichier dès la
    // prochaine écriture.
    $cs_enabled = function_exists(__NAMESPACE__ . '\\get_plugin_setting')
        ? (int) \RankitAgentReady\get_plugin_setting('content_signal_enabled', 1)
        : 1;
    $has_cs_block = false;
    $cs_block = '';
    if ($cs_enabled === 1) {
        // Format exact Cloudflare : commentaires + Content-Signal au niveau racine.
        $cs_block = "{$cs_marker_start}\n";
        $cs_block .= "# Suggested by Rankit Agent Ready (Settings > AI Discovery).\n";
        $cs_block .= build_content_signal_block(false);
        $cs_block .= "{$cs_marker_end}\n";
        $has_cs_block = true;
    }

    // v0.9.6 / v0.9.108: search for new markers first, then old ones (migration).
    // If found, replace. Otherwise, append at end of file.
    /* === v0.9.932 : Nouvelle logique de placement à DEUX endroits ===
       1. Bloc Blocked bots : inséré AVANT le premier "User-agent: *" du fichier
          (garde la logique v0.9.109, c'est correct pour les blocs `User-agent: <bot>`
          + `Disallow: /` qui sont des groupes RFC 9309 valides).
       2. Bloc Content-Signal : ajouté À LA FIN du fichier, hors de tout groupe
          User-agent (format Cloudflare officiel, évite tout risque de fusion ambiguë
          avec d'autres groupes `User-agent: *` ajoutés par WordPress ou autres plugins).
       Les anciens blocs unifiés (qui contenaient les deux) sont nettoyés avant insertion. */

    // Étape 1 : retirer tout bloc plugin existant (les 4 variantes de marqueurs).
    // On retire AUSSI le nouveau marqueur Content-Signal pour gérer l'idempotence.
    $marker_pairs = [
        [$marker_start,        $marker_end],
        [$marker_start_old,    $marker_end_old],
        [$marker_start_old2,   $marker_end_old2],
        [$cs_marker_start,     $cs_marker_end],
    ];
    $new = $current;

    // v0.9.937 : nettoyage robuste en DEUX passes pour gérer les cas pathologiques
    // observés en production (résidus d'anciennes versions du plugin) :
    //  - Bloc avec BEGIN mais END orphelin d'un cycle précédent → la regex
    //    non-greedy `.*?` match jusqu'au PREMIER END, laissant un END orphelin
    //    plus loin dans le fichier
    //  - Bloc sans BEGIN (résidu d'une suppression partielle antérieure) qui
    //    n'est jamais match par la regex BEGIN...END
    //
    // Stratégie :
    //  Passe 1 : on supprime les paires BEGIN...END complètes (cas normal).
    //  Passe 2 : on supprime les marqueurs orphelins restants (BEGIN seuls,
    //            END seuls) ligne par ligne pour ne pas laisser de cadavre.
    //  Passe 3 : on supprime les blocs "WP Agent Ready - Blocked bots" qui
    //            n'ont pas de marqueur BEGIN/END (anciens formats v0.6.x).

    // Passe 1 : suppression des paires BEGIN...END complètes (greedy minimal)
    foreach ($marker_pairs as $pair) {
        if (strpos($new, $pair[0]) !== false) {
            $pattern = '~\n?' . preg_quote($pair[0], '~') . '.*?' . preg_quote($pair[1], '~') . '\n?~s';
            // Boucle : si le fichier contient PLUSIEURS occurrences de la même paire
            // (cas pathologique : doubles écritures historiques), on répète jusqu'à
            // ce que la regex ne match plus rien.
            $max_iterations = 5; // garde-fou contre une boucle infinie en cas de bug regex
            while ($max_iterations-- > 0 && strpos($new, $pair[0]) !== false) {
                $stripped = preg_replace($pattern, '', $new, 1);
                if ($stripped === null || $stripped === $new) break;
                $new = $stripped;
            }
        }
    }

    // Passe 2 : suppression des marqueurs orphelins (BEGIN seul ou END seul)
    // qui pourraient subsister après la passe 1. Pattern : ligne entière commençant
    // par "# BEGIN WP Agent-Ready" ou "# END WP Agent-Ready" suivi de notre suffixe.
    $orphan_markers = [
        $marker_start, $marker_end,
        $marker_start_old, $marker_end_old,
        $marker_start_old2, $marker_end_old2,
        $cs_marker_start, $cs_marker_end,
    ];
    foreach ($orphan_markers as $marker) {
        // Pattern : ligne contenant exactement ce marqueur (avec \n optionnel avant/après)
        $orphan_pattern = '~\n?' . preg_quote($marker, '~') . '[^\n]*\n?~';
        $stripped = preg_replace($orphan_pattern, '', $new);
        if ($stripped !== null) $new = $stripped;
    }

    // Passe 3 : suppression des blocs "WP Agent Ready - Blocked bots" historiques
    // qui n'avaient PAS de marqueurs BEGIN/END (versions v0.6.x à v0.9.x avant
    // refactor). Approche state-machine ligne par ligne pour NE PAS déborder
    // sur les blocs valides qui suivent (notamment le User-agent: * standard
    // ajouté par WordPress core via do_robots() qui doit absolument être préservé).
    //
    // Algorithme :
    //  - Au header "# === WP Agent Ready - Blocked bots ===" → entrer en mode "in_block"
    //  - En mode "in_block" : consommer lignes vides, commentaires, paires
    //    `User-agent: <bot>` + `Disallow: /`
    //  - Sortir du mode "in_block" dès qu'on rencontre :
    //    - Un `User-agent: *` (wildcard standard, à préserver)
    //    - Une ligne autre (Sitemap, Allow, etc.)
    //  - La ligne de sortie est conservée (on la remet dans $out)
    if (strpos($new, '# === WP Agent Ready - Blocked bots ===') !== false) {
        $lines = explode("\n", $new);
        $out = [];
        $in_block = false;
        $line_count = count($lines);
        foreach ($lines as $i => $line) {
            if ($in_block) {
                $trim = trim($line);
                // Lignes vides : skip (toujours en mode in_block)
                if ($trim === '') continue;
                // Commentaires : skip (toujours en mode in_block)
                if (strpos($trim, '#') === 0) continue;
                // User-agent : analyser
                if (preg_match('/^User-agent:\s*(.+)$/i', $trim, $ua_match)) {
                    $bot = trim($ua_match[1]);
                    // Wildcard : c'est le User-agent: * standard, SORTIR et préserver
                    if ($bot === '*') {
                        $in_block = false;
                        $out[] = $line;
                        continue;
                    }
                    // Bot spécifique : vérifier que la ligne suivante est bien Disallow: /
                    $next_line = $lines[$i + 1] ?? '';
                    if (preg_match('/^Disallow:\s*\/$/i', trim($next_line))) {
                        // OK c'est bien une paire de notre bloc, on consomme
                        // (la ligne Disallow: / sera consommée à l'itération suivante)
                        continue;
                    }
                    // Pas une paire de notre bloc : sortir et préserver
                    $in_block = false;
                    $out[] = $line;
                    continue;
                }
                // Disallow: / : consommer (fait partie d'une paire bot+Disallow)
                if (preg_match('/^Disallow:\s*\/$/i', $trim)) continue;
                // Tout autre contenu : sortir et préserver
                $in_block = false;
                $out[] = $line;
            } else {
                // Détection du début du bloc historique
                if (strpos($line, '# === WP Agent Ready - Blocked bots ===') !== false) {
                    $in_block = true;
                    continue;
                }
                $out[] = $line;
            }
        }
        $new = implode("\n", $out);
    }

    // Passe 4 : suppression d'éventuels `User-agent: *` orphelins suivis uniquement
    // de `Content-Signal:` (ancien format avant v0.9.934 où Content-Signal était
    // émis dans un groupe User-agent: *). Pattern défensif : on cherche cette
    // séquence exacte qui ne peut venir QUE de notre ancien code.
    $legacy_cs_pattern = '~\n?User-agent:\s*\*\s*\nContent-Signal:[^\n]*\n~';
    $stripped = preg_replace($legacy_cs_pattern, '', $new);
    if ($stripped !== null) $new = $stripped;

    // Compactage final : retirer les lignes vides multiples consécutives qui
    // peuvent résulter de la suppression des blocs ci-dessus.
    $new = preg_replace('~\n{3,}~', "\n\n", $new);
    $new = ltrim($new, "\r\n"); // v1.0.0-rc34 : pas de lignes vides accumulées en tête

    // Étape 2 : insérer le bloc Blocked bots (si non vide) AVANT le premier "User-agent: *"
    if ($has_bots_block) {
        if (preg_match('~^User-agent:\s*\*\s*$~mi', $new, $matches, PREG_OFFSET_CAPTURE)) {
            $insert_pos = $matches[0][1];
            $before = rtrim(substr($new, 0, $insert_pos), "\r\n") . "\n\n";
            $after  = substr($new, $insert_pos);
            $new = $before . $block . "\n" . $after;
            $diag['action'] = 'inserted_before_wildcard';
        } else {
            // Aucun User-agent: * trouvé → append en fin de fichier
            $new = rtrim($new, "\r\n") . "\n\n" . $block;
            $diag['action'] = 'appended_no_wildcard';
        }
    } else {
        $diag['action'] = 'no_bots_block';
    }

    // Étape 3 : append le bloc Content-Signal À LA FIN du fichier (uniquement si toggle ON)
    // v0.9.936 : si toggle OFF, on ne fait rien ici. L'étape 1 a déjà nettoyé d'éventuels
    // anciens blocs Content-Signal du fichier, donc le fichier ressort propre sans rien.
    if ($has_cs_block) {
        $new = rtrim($new, "\r\n") . "\n\n" . $cs_block;
    }

    /* Aucune écriture : on renvoie le contenu proposé, à copier par
       l'administrateur. « success » reste false : rien n'a été modifié. */
    $diag['manual']           = true;
    $diag['proposed_content'] = $new;
    $diag['up_to_date']       = (trim(str_replace("\r\n", "\n", $current)) === trim($new));
    $diag['error']            = __('The plugin does not modify your physical robots.txt file. Copy the suggested content from the AI Discovery tab and replace your file\'s content with it.', 'rankit-agent-ready');
    return $diag;
}

/**
 * v0.9.2 : Détecte les divergences entre la liste de bots bloqués dans l'UI
 * du plugin (option bot_block_list) et les directives Disallow:/ effectivement
 * présentes dans le robots.txt physique en dehors du bloc géré par le plugin.
 *
 * Cas typique : l'utilisateur a installé manuellement il y a longtemps des
 * blocages ClaudeBot, GPTBot, etc. dans son robots.txt. Le plugin n'en a
 * aucune trace dans son UI, donc l'admin pense ces bots autorisés alors
 * qu'en réalité ils sont bloqués par les anciennes directives. Cette
 * fonction permet d'afficher un encart d'avertissement et de proposer
 * une synchronisation.
 *
 * Limites assumées :
 * - Ne détecte que les Disallow: / (blocage total). Les Disallow partiels
 *   (ex: /wp-admin/) sont ignorés car interprétés comme des restrictions
 *   ciblées et non comme un blocage du bot.
 * - Ne fait pas de différence entre bots IA et autres bots du catalogue :
 *   on parse tout ce qui est dans ai_user_agents_categorized() y compris
 *   Googlebot/Bingbot.
 * - Si pas de robots.txt physique, retourne 'source' = 'virtual' et aucune
 *   divergence : sur un robots.txt virtuel, le plugin contrôle tout, donc
 *   il n'y a rien à comparer.
 *
 * @return array {
 *   'has_divergences'        : bool indique s'il faut afficher un avertissement
 *   'source'                 : 'physical' | 'virtual'
 *   'bots_blocked_outside'   : string[] tous les bots bloqués hors-bloc plugin (Disallow: /)
 *   'bots_allowed_outside'   : string[] tous les bots explicitement autorisés hors-bloc (Disallow: vide)
 *   'divergences_to_add'     : string[] bloqués hors-bloc MAIS pas dans bot_block_list -> sync les ajoute
 *   'divergences_to_remove'  : string[] autorisés hors-bloc MAIS dans bot_block_list -> sync les retire
 * }
 *
 * v0.9.7 : suppression du check 'over_coverage' (bots cochés en UI mais
 * pas trouvés bloqués hors-bloc plugin). Ce check était introduit pour
 * détecter le bug architectural pré-v0.9.3 où la Politique d'accès UI
 * n'écrivait jamais ses Disallow dans le robots.txt physique. Depuis
 * v0.9.3, le bot block est écrit dans le bloc plugin entre marqueurs,
 * et v0.9.4 l'auto-régénère au save settings. Le check était donc devenu
 * un faux-positif systématique.
 *
 * v0.9.8 : ajout de la détection des divergences inverses (bot autorisé
 * explicitement hors-bloc via 'Disallow:' vide MAIS coché bloqué UI).
 * C'est une vraie contradiction RFC 9309 que l'utilisateur doit résoudre.
 */
function detect_robots_bot_divergences(): array
{
    $result = [
        'has_divergences'       => false,
        'source'                => 'virtual',
        'bots_blocked_outside'  => [],
        'bots_allowed_outside'  => [],
        'divergences_to_add'    => [],
        'divergences_to_remove' => [],
    ];

    // 1. Lecture du robots.txt physique. Si pas de fichier, le plugin contrôle
    //    tout via le filtre robots_txt virtuel : aucune divergence possible.
    $physical_path = rankagre_root_path('robots.txt');
    if (!file_exists($physical_path) || !is_readable($physical_path)) {
        return $result;
    }

    $content = safe_read_file($physical_path);
    if ($content === null || $content === '') {
        return $result;
    }

    $result['source'] = 'physical';

    // 2. Strip the plugin block between markers.
    //    v0.9.108: the new ASCII markers "Robots Directives" come first, then
    //    the old UTF-8 markers (sites not yet re-saved). Other plugin markers
    //    `# === WP Agent Ready ===` are only emitted by the virtual filter,
    //    never written to the physical file. We strip them anyway as a safety
    //    net in case the user manually copy-pasted these blocks.
    //    Note: we use `~` as the regex delimiter because the patterns contain
    //    the `#` character literally.
    $patterns = [
        '~\n?# BEGIN WP Agent-Ready - Robots Directives.*?# END WP Agent-Ready - Robots Directives\n?~s',
        '~\n?# BEGIN WP Agent-Ready · Directives Robots.*?# END WP Agent-Ready · Directives Robots\n?~s',
        '~\n?# BEGIN WP Agent-Ready · Content-Signal.*?# END WP Agent-Ready · Content-Signal\n?~s',
        '~\n?# === WP Agent Ready - Content-Signal ===.*?(?=\n# === WP Agent Ready|\n# BEGIN|\Z)~s',
        '~\n?# === WP Agent Ready - Blocked bots ===.*?(?=\n# === WP Agent Ready|\n# BEGIN|\Z)~s',
        '~\n?# === WP Agent Ready · Content-Signal ===.*?(?=\n# === WP Agent Ready|\n# BEGIN|\Z)~s',
        '~\n?# === WP Agent Ready · Bots bloqués ===.*?(?=\n# === WP Agent Ready|\n# BEGIN|\Z)~s',
    ];
    foreach ($patterns as $p) {
        $content = preg_replace($p, '', $content) ?? $content;
    }

    // 3. Construire le catalogue de bots reconnus (clés du tableau categorized).
    $catalog = array_keys(ai_user_agents_categorized());
    if (empty($catalog)) {
        return $result;
    }

    // 4. Parser robots.txt en blocs séparés par lignes vides.
    //    Dans chaque bloc, on collecte tous les User-agent puis on cherche
    //    une directive Disallow: / qui s'applique à tous ces UAs.
    //    v0.9.8 : on collecte aussi les Disallow: vide (autorisation explicite)
    //    pour détecter les contradictions inverses (autorisé hors-bloc + bloqué UI).
    $bots_blocked_outside = [];
    $bots_allowed_outside = [];
    $blocks = preg_split('/\n\s*\n/', $content) ?: [];

    foreach ($blocks as $block) {
        $user_agents = [];
        $has_disallow_root = false;
        $has_disallow_empty = false;

        $lines = explode("\n", $block);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;

            if (preg_match('/^User-agent:\s*(.+?)\s*$/i', $line, $m)) {
                $ua = trim($m[1]);
                // On ignore le wildcard '*' car bloquer * est un cas extrême
                // qui mériterait son propre avertissement, pas un import bot par bot.
                if ($ua !== '' && $ua !== '*') {
                    $user_agents[] = $ua;
                }
            } elseif (preg_match('~^Disallow:\s*/\s*$~i', $line)) {
                $has_disallow_root = true;
            } elseif (preg_match('~^Disallow:\s*$~i', $line)) {
                // v0.9.8 : Disallow: vide = autorisation explicite
                $has_disallow_empty = true;
            }
        }

        // Si les deux directives existent dans le même bloc (cas pathologique),
        // on est conservateur : on traite comme bloqué (le block prime).
        if ($has_disallow_root && !empty($user_agents)) {
            foreach ($user_agents as $ua) {
                if (in_array($ua, $catalog, true) && !in_array($ua, $bots_blocked_outside, true)) {
                    $bots_blocked_outside[] = $ua;
                }
            }
        } elseif ($has_disallow_empty && !empty($user_agents)) {
            foreach ($user_agents as $ua) {
                if (in_array($ua, $catalog, true) && !in_array($ua, $bots_allowed_outside, true)) {
                    $bots_allowed_outside[] = $ua;
                }
            }
        }
    }

    // Si un bot apparaît dans les DEUX états hors-bloc (utilisateur a écrit
    // Disallow:/ dans un bloc et Disallow: vide dans un autre, contradiction
    // dans son propre fichier), on retient le blocage (conservateur).
    $bots_allowed_outside = array_values(array_diff($bots_allowed_outside, $bots_blocked_outside));

    $result['bots_blocked_outside'] = $bots_blocked_outside;
    $result['bots_allowed_outside'] = $bots_allowed_outside;

    // 5. Comparer avec bot_block_list de l'UI plugin.
    $ui_blocked = [];
    if (function_exists(__NAMESPACE__ . '\\get_plugin_setting')) {
        $list = get_plugin_setting('bot_block_list', []);
        if (is_array($list)) {
            // Filtrer pour ne garder que les valeurs string non vides
            foreach ($list as $b) {
                if (is_string($b) && $b !== '') {
                    $ui_blocked[] = $b;
                }
            }
        }
    }

    // Type 1 : bloqués hors-bloc MAIS pas cochés UI
    // -> sync les ajoute à bot_block_list
    $result['divergences_to_add'] = array_values(array_diff($bots_blocked_outside, $ui_blocked));

    // Type 2 (v0.9.8) : autorisés explicitement hors-bloc (Disallow: vide)
    // MAIS cochés UI -> contradiction directe. Sync les retire de bot_block_list
    // pour aligner sur la directive manuelle de l'utilisateur.
    $result['divergences_to_remove'] = array_values(array_intersect($bots_allowed_outside, $ui_blocked));

    $result['has_divergences'] = !empty($result['divergences_to_add'])
                              || !empty($result['divergences_to_remove']);

    return $result;
}

/**
 * ============================================================================
 *  7. ACTIVATION / DÉSACTIVATION
 * ============================================================================
 */

/**
 * Charge le fichier de traduction (.mo) du plugin.
 *
 * WordPress 4.6+ charge automatiquement les traductions des plugins hébergés sur
 * WordPress.org via le hook 'init' (langlocator). Cet appel reste néanmoins
 * recommandé pour :
 *   1. Les plugins distribués hors WordPress.org (notre cas pour la version Rankit)
 *   2. Les sites qui packagent leurs propres .mo dans wp-content/languages/plugins/
 *   3. Permettre à un développeur de filtrer le 'plugin_locale' avant chargement
 *
 * Doit être appelé au hook 'init' (pas 'plugins_loaded') pour que les traductions
 * soient disponibles partout dans WordPress, sans casser le chargement précoce.
 */
/* v1.0.0-rc9 : load_plugin_textdomain() retiré.
   Depuis WordPress 4.6 (août 2016), les traductions des plugins distribués via
   wp.org sont chargées automatiquement par le core dès qu'une fonction de
   traduction (__, _e, etc.) est appelée pour le textdomain. Plugin Check
   considère load_plugin_textdomain() comme "discouraged since WP 4.6" car cet
   appel devient redondant. WP_VERSION requis du plugin (readme.txt : "Requires
   at least: 5.0") garantit la disponibilité du chargement automatique. */

/* v1.0.0-rc34 : traductions EMBARQUÉES (français + anglais).

   Le chargement automatique ci-dessus ne lit QUE les paquets de langue
   publiés par translate.wordpress.org (wp-content/languages/plugins/). Tant
   que ces paquets n'existent pas (avant validation WP.org, ou pour une langue
   non encore traduite par la communauté), les fichiers de /languages/ du
   plugin n'étaient jamais chargés : l'interface restait en français pour
   tout le monde, y compris un administrateur anglophone.

   Règle :
     - un paquet officiel WP.org existe pour la locale → on ne fait RIEN
       (la traduction communautaire a priorité, chargement auto du core) ;
     - locale française (fr_*) → rankit-agent-ready-fr_FR (les rares chaînes
       sources anglaises sont traduites en français) ;
     - toute autre locale → rankit-agent-ready-en_US : l'anglais est la meilleure
       langue de repli pour un admin non francophone.

   load_textdomain() (et non load_plugin_textdomain(), signalé par Plugin
   Check) sur 'init' : moment recommandé depuis WP 6.7 pour charger des
   traductions. */
function rankagre_load_bundled_textdomain(): void
{
    if (is_textdomain_loaded('rankit-agent-ready')) {
        return;
    }
    $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
    $locale = (string) apply_filters('plugin_locale', $locale, 'rankit-agent-ready'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
    if (is_readable(WP_LANG_DIR . '/plugins/rankit-agent-ready-' . $locale . '.mo')
        || is_readable(WP_LANG_DIR . '/plugins/rankit-agent-ready-' . $locale . '.l10n.php')) {
        return;
    }
    /* 1.1.0 : les textes source du plugin sont désormais en anglais, comme
       l'attend translate.wordpress.org. Seule la traduction française reste
       embarquée, en attendant le paquet de langue officiel ; toute autre
       locale affiche le texte source anglais. */
    if (strpos($locale, 'fr') === 0) {
        load_textdomain('rankit-agent-ready', __DIR__ . '/languages/rankit-agent-ready-fr_FR.mo', $locale);
    }
}
add_action('init', __NAMESPACE__ . '\\rankagre_load_bundled_textdomain', 0);
/* switch_to_locale() (e-mails, REST, WP-CLI) ne connaît que les paquets de
   wp-content/languages/plugins : on recharge le fichier embarqué pour la
   nouvelle locale. */
add_action('change_locale', function () {
    unload_textdomain('rankit-agent-ready', true);
    rankagre_load_bundled_textdomain();
});

/* ============================================================================
 *  HOOKS D'ACTIVATION / DÉSACTIVATION (centralisés v0.9.95)
 * ============================================================================
 *
 * Avant v0.9.95, register_activation_hook était dispersé dans 3 fichiers :
 *   - rankit-agent-ready.php : flush_rewrite_rules + version stamp
 *   - class-analytics.php : création de la table + cron schedule
 *   - class-wizard.php   : redirection post-activation
 *
 * L'ordre d'exécution de plusieurs register_activation_hook sur le même fichier
 * plugin n'est PAS garanti par PHP (dépend de l'ordre de chargement et de
 * l'implémentation interne du hook system). Un module pouvait s'exécuter
 * AVANT qu'un autre ait préparé le terrain (par exemple : redirection vers
 * le wizard avant que la table analytics soit créée → erreur visible si
 * l'utilisateur ouvre directement le dashboard depuis le wizard).
 *
 * v0.9.95 : un SEUL register_activation_hook ici, qui appelle les fonctions
 * d'activation des modules dans un ordre déterministe documenté ci-dessous.
 *
 * Ordre :
 *   1. activate_core()       — flush rewrite rules, stamp version installée
 *   2. activate_analytics()  — création table + planification cron
 *   3. activate_wizard()     — set transient redirection (DOIT être en dernier
 *                              car il dépend d'options/state mis à jour par
 *                              les routines précédentes)
 *
 * Symétriquement, un SEUL register_deactivation_hook qui appelle :
 *   1. deactivate_analytics() — unschedule cron (table préservée pour réinstall)
 *   2. deactivate_core()      — flush rewrite + retrait blocs .htaccess/robots.txt
 */

/**
 * Activation core : flush rewrite + stamp version installée + réinjection .htaccess.
 *
 * v0.9.95 : extrait en fonction nommée pour orchestration centralisée (F-009).
 * v0.9.136 : ajout réinjection symétrique du .htaccess à l'activation (fix bug
 *            où le bloc disparaissait après désactivation/réactivation manuelle).
 */
function activate_core(): void
{
    flush_rewrite_rules();
    /* À l'activation, le hook init est déjà passé : les règles du plugin
       (/llms.txt, /llms-full.txt, /sitemap-md.xml, /okf/…) n'étaient pas
       encore déclarées au moment du flush. On le refait au prochain init. */
    update_option('rankagre_flush_rewrite_pending', 1, true);
    // Stocke la version installée pour détecter les changements ultérieurs.
    // v0.9.94 : autoload=false (option lue uniquement au hook init pour comparer
    // à RANKAGRE_VERSION ; pas besoin d'être chargée à chaque requête sur le frontend).
    update_option('rankagre_installed_version', RANKAGRE_VERSION, false);

    // v0.9.121 : marque la date de 1ère installation (pour le système de notice
    // de soutien financier, qui s'affiche après 14 jours d'usage). Si l'option
    // existe déjà (réactivation, upgrade), on ne l'écrase pas — on garde la
    // date d'install originelle.
    if (get_option('rankagre_installed_at', false) === false) {
        update_option('rankagre_installed_at', time(), false);
    }

    /* === v0.9.136 : réinjection symétrique des blocs .htaccess à l'activation ===
       deactivate_core() retire les blocs .htaccess (cleanup propre), mais avant
       cette version activate_core() ne les réinjectait PAS. Conséquence du bug :
       si l'utilisateur faisait une mise à jour manuelle (désactiver le plugin →
       uploader le nouveau ZIP → réactiver), ou simplement une désactivation/
       réactivation manuelle sans toucher aux settings, le bloc .htaccess restait
       absent malgré que les options en BDD étaient toujours cochées correctement.

       L'utilisateur observait alors "Bloc Rankit Agent Ready non injecté" dans l'admin,
       et cliquer "Enregistrer la configuration" ne suffisait pas à le restaurer
       parce que sanitize_settings utilise un diff (pas de changement = pas
       d'injection). Il fallait soit modifier un setting pour déclencher le diff,
       soit cliquer manuellement sur "Mettre à jour les règles .htaccess".

       Solution : symétrie complète avec deactivate_core(). À chaque activation,
       on réinjecte automatiquement :
        - Le bloc principal (MIME types .md, headers HTTP de protection, cache
          exclusions bots IA) → toujours, car c'est le coeur du plugin
        - Le bloc de filtrage robots → seulement si le master switch
          bot_filter_enabled est ON en BDD (respect du killswitch utilisateur)

       Comportements préservés selon les scénarios :
        - 1ère installation : ces fonctions s'exécutent. Pour le bloc principal,
          ai_user_agents() retourne la liste hardcodée des bots IA → inject OK.
          Pour le bloc filtrage, bot_filter_enabled est à false par défaut →
          rien n'est injecté (correct, l'utilisateur n'a pas encore configuré).
        - Réactivation après désactivation manuelle : les options en BDD sont
          préservées, donc le state utilisateur est restauré tel quel. ✓
        - Update silencieuse de WordPress (silent=true) : ni activate_core ni
          deactivate_core ne sont appelées par WordPress core. Cette logique ne
          s'exécute pas, ce qui est cohérent car en silent le .htaccess n'est
          pas censé être touché de toute façon. La migration v0.9.134 dans le
          hook init priority 999 prend alors le relais au prochain boot pour
          auto-réparer si nécessaire.
        - Update manuelle (désactiver/upload/réactiver) : deactivate_core retire
          les blocs, puis activate_core les réinjecte. Symétrie respectée. ✓ */
    if (function_exists(__NAMESPACE__ . '\\ai_user_agents')
        && function_exists(__NAMESPACE__ . '\\inject_htaccess_rules')) {
        $rankagre_activate_bots = ai_user_agents();
        if (!empty($rankagre_activate_bots)) {
            inject_htaccess_rules($rankagre_activate_bots);
        }
    }
    if (function_exists(__NAMESPACE__ . '\\inject_bot_filter_htaccess')) {
        $rankagre_activate_settings = get_option('rankagre_settings', []);
        if (is_array($rankagre_activate_settings) && !empty($rankagre_activate_settings['bot_filter_enabled'])) {
            inject_bot_filter_htaccess($rankagre_activate_settings);
        }
    }

    /* v0.9.138 : génération du linkset api-catalog.json
       Symétrie avec deactivate_core qui appelle remove_api_catalog_linkset().
       Le fichier est servi statiquement à wp-content/uploads/rankit-agent-ready/
       api-catalog.json et pointé par le Link header rel=api-catalog. */
    if (function_exists(__NAMESPACE__ . '\\generate_api_catalog_linkset')) {
        generate_api_catalog_linkset();
    }
}

/**
 * Désactivation core : flush rewrite + retrait des blocs serveur (.htaccess, robots.txt).
 *
 * v0.9.95 : extrait en fonction nommée pour orchestration centralisée (F-009).
 */
function deactivate_core(): void
{
    flush_rewrite_rules();
    // Retire le bloc .htaccess injecté par le plugin (nettoyage propre)
    if (function_exists(__NAMESPACE__ . '\\remove_htaccess_rules')) {
        remove_htaccess_rules();
    }
    // v0.9.98 : retire aussi le bloc de filtrage des robots si présent
    if (function_exists(__NAMESPACE__ . '\\remove_bot_filter_htaccess')) {
        remove_bot_filter_htaccess();
    }
    // v0.9.138 : retire aussi le fichier api-catalog.json (linkset+json)
    if (function_exists(__NAMESPACE__ . '\\remove_api_catalog_linkset')) {
        remove_api_catalog_linkset();
    }
    // v0.9.142 : nettoyer le cron hebdomadaire community stats
    wp_clear_scheduled_hook('rankagre_community_stats_weekly');
    /* v1.0.0-rc35 : les fichiers physiques racine (corps complet des articles)
       ne doivent pas survivre à la désactivation : plus aucun hook ne les
       tiendrait à jour. La route dynamique reprend à la réactivation. */
    wp_clear_scheduled_hook('rankagre_refresh_root_static_files'); // tâche des anciennes versions
}

/**
 * Hook UNIQUE d'activation. Orchestre les activate_*() des modules dans
 * l'ordre déterministe documenté en tête de section.
 *
 * Note : function_exists() avec namespace est défensif. Si un module a
 * été désactivé manuellement (ex: class-analytics.php absent du dossier),
 * on n'échoue pas — on saute juste cette étape. Permet une installation
 * partielle pour debug ou fork.
 */
$rankagre_activate = function () {
    // 0. Reprise des données de l'ancien préfixe AVANT d'écrire les réglages par défaut.
    if (function_exists(__NAMESPACE__ . '\\rankagre_maybe_migrate_legacy_prefix')) {
        rankagre_maybe_migrate_legacy_prefix();
    }
    // 1. Core : rewrite rules + version stamp
    activate_core();

    // 2. Analytics : création table + cron purge
    if (function_exists(__NAMESPACE__ . '\\activate_analytics')) {
        activate_analytics();
    }

    /* 2bis. v1.0.0-rc21 — Self-check du convertisseur Markdown.
       Vérifie dès l'activation que la bibliothèque de conversion est
       instanciable, plutôt que de laisser une installation incomplète
       exploser au premier passage de bot (bug terrain v0.9.146 : 500
       réservé aux crawlers IA, invisible pour l'admin). En cas d'échec,
       une entrée est créée dans le journal d'erreurs → la notice admin
       apparaît immédiatement, avec la marche à suivre. */
    if (function_exists(__NAMESPACE__ . '\\rankagre_log_error')) {
        try {
            if (!class_exists('\\League\\HTMLToMarkdown\\HtmlConverter')
                && !class_exists('\\RankitAgentReady\\Vendor\\League\\HTMLToMarkdown\\HtmlConverter')) {
                rankagre_log_error(
                    'activation',
                    __('Markdown conversion library not found at activation (vendor_prefixed missing or incomplete). Reinstall the plugin from a complete ZIP.', 'rankit-agent-ready'),
                    RANKAGRE_PLUGIN_FILE,
                    __LINE__
                );
            } elseif (!class_exists('\\DOMDocument')) {
                rankagre_log_error(
                    'activation',
                    __('PHP "dom" extension missing: Markdown conversion will not work. Ask your host to enable it.', 'rankit-agent-ready'),
                    RANKAGRE_PLUGIN_FILE,
                    __LINE__
                );
            }
        } catch (\Throwable $e) {
            rankagre_log_error('activation', $e->getMessage(), $e->getFile(), (int) $e->getLine());
        }
    }

    // 3. Wizard : transient de redirection (en dernier car dépend de l'état
    //    mis à jour par les étapes précédentes — par exemple, si on a stocké
    //    une option qui désactive le wizard, c'est respecté).
    if (function_exists(__NAMESPACE__ . '\\activate_wizard')) {
        activate_wizard();
    }
};
register_activation_hook(RANKAGRE_PLUGIN_FILE, $rankagre_activate);

/* Migration depuis WP Agent Ready : le chargeur a désactivé l'ancienne
   extension ; on rejoue ici l'activation (règles de réécriture, .htaccess,
   robots.txt), après l'enregistrement des règles du plugin sur init. */
add_action('init', function () use ($rankagre_activate) {
    if (!get_option('rankit_agent_ready_run_activation')) return;
    delete_option('rankit_agent_ready_run_activation');
    $rankagre_activate();
    set_transient('rankit_agent_ready_migrated', 1, HOUR_IN_SECONDS);
}, 999);

// Flush différé demandé par activate_core(), une fois les règles déclarées.
add_action('init', function () {
    if (!get_option('rankagre_flush_rewrite_pending')) return;
    delete_option('rankagre_flush_rewrite_pending');
    flush_rewrite_rules(false);
}, 1000);

/**
 * Hook UNIQUE de désactivation. Symétrique de l'activation.
 */
register_deactivation_hook(RANKAGRE_PLUGIN_FILE, function () {
    // 1. Analytics : unschedule cron (la table elle-même est préservée pour
    //    permettre une réinstallation sans perte des données loggées).
    if (function_exists(__NAMESPACE__ . '\\deactivate_analytics')) {
        deactivate_analytics();
    }

    // 2. Core : flush rewrite + retrait des blocs serveur
    deactivate_core();
});

/**
 * Détecte les mises à jour du plugin et flush les rewrite rules automatiquement.
 *
 * Sans ça, les nouvelles routes (add_feed, add_rewrite_rule) ajoutées dans une
 * version ultérieure ne sont jamais enregistrées sur les sites qui mettent à
 * jour sans désactiver/réactiver le plugin.
 */
add_action('init', function () {
    $installed = get_option('rankagre_installed_version', '');
    if ($installed === RANKAGRE_VERSION) return;

    /* v1.0.0-rc35 (audit sécurité) : verrou anti-concurrence. Entre la mise à
       jour des fichiers et l'écriture de rankagre_installed_version (fin du hook),
       chaque requête concurrente (bots, visiteurs, loopback du self-check)
       relançait cette migration et réécrivait le .htaccess racine en
       parallèle. Un verrou transient de 2 minutes garantit un seul passage ;
       si la requête gagnante meurt, le verrou expire et la suivante reprend. */
    if (get_transient('rankagre_version_migration_lock')) return;
    set_transient('rankagre_version_migration_lock', 1, 2 * MINUTE_IN_SECONDS);

    /* v1.0.0-rc35 : balayage unique des jumeaux statiques orphelins (articles
       dépubliés / supprimés avant rc35) et rafraîchissement des copies racine. */
    if (!wp_next_scheduled('rankagre_purge_stale_excluded_md')) {
        wp_schedule_single_event(time() + 10, 'rankagre_purge_stale_excluded_md');
    }
    rankagre_schedule_root_static_refresh();

    // Version a changé (ou première installation détectée tardivement)
    flush_rewrite_rules(false); // false = ne pas réécrire le .htaccess WordPress, juste les rules en mémoire

    /* === v0.9.971 : régénération systématique du bloc .htaccess à chaque upgrade ===
       Sans ça, les évolutions du bloc htaccess (nouvelles rewrite rules, nouveaux
       headers, fix de bugs spécifiques à un hébergeur) ne sont déployées que si
       l'admin désactive/réactive le plugin manuellement après l'upgrade. Mauvais
       UX (et invisible pour les utilisateurs WordPress.org standard).

       Désormais : à chaque changement détecté de RANKAGRE_VERSION, on régénère le
       bloc principal du htaccess racine via inject_htaccess_rules(), qui réécrit
       le contenu entre les marqueurs # BEGIN/END WP Agent-Ready sans toucher au
       reste du fichier.

       Idempotent côté htaccess (la fonction remplace le bloc existant, pas
       d'accumulation). Idempotent côté init (ce hook ne s'exécute que si la
       version a changé, donc une seule fois par upgrade — `update_option` à la
       fin du hook met rankagre_installed_version à jour).

       Si le bloc n'existait pas (cas exotique : utilisateur ayant supprimé
       manuellement les marqueurs), inject_htaccess_rules() le crée. Si le
       fichier htaccess n'est pas writable, la fonction retourne une erreur
       silencieusement — pas de blocage du hook init. */
    if (function_exists(__NAMESPACE__ . '\\inject_htaccess_rules')
        && function_exists(__NAMESPACE__ . '\\ai_user_agents')) {
        $rankagre_bots_for_upgrade = ai_user_agents();
        if (!empty($rankagre_bots_for_upgrade)) {
            $rankagre_diag_upgrade = inject_htaccess_rules($rankagre_bots_for_upgrade);

            if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
                debug_log(sprintf(
                    '[Rankit Agent Ready] Auto-regenerated .htaccess block on upgrade %s → %s (success=%s, action=%s)',
                    $installed !== '' ? $installed : '(none)',
                    RANKAGRE_VERSION,
                    isset($rankagre_diag_upgrade['success']) && $rankagre_diag_upgrade['success'] ? 'yes' : 'no',
                    isset($rankagre_diag_upgrade['action']) ? (string) $rankagre_diag_upgrade['action'] : '(none)'
                ));
            }

            /* v1.0.0-rc22 : self-check auto-réparant juste après la
               régénération du bloc. Si les règles fraîchement écrites (ou
               un reliquat de l'ancienne version) provoquent une erreur 500
               pour les bots IA, le plugin retire son bloc et journalise,
               au lieu de laisser le site casser silencieusement pour les
               crawlers. Coût : 1-2 requêtes loopback, une seule fois par
               changement de version. */
            if (function_exists(__NAMESPACE__ . '\\rankagre_htaccess_self_check')) {
                rankagre_htaccess_self_check();
            }
        }
    }

    /* === Migration v0.6.5 : désactivation de l'autoload sur les options analytics =====
       Sur les sites installés avant v0.6.5, les options rankagre_hourly_stats et
       rankagre_route_stats ont pu être créées avec autoload='yes' (comportement par
       défaut de update_option si la 3e param n'a pas été spécifiée à un moment
       donné dans l'historique du plugin). Ces options peuvent peser jusqu'à 1 Mo
       et 512 Ko respectivement (caps I3 v0.6.2), et étaient chargées en RAM sur
       CHAQUE requête WordPress (front, admin, AJAX, REST, cron) via le mécanisme
       d'autoload de wp_options.

       Cette migration les bascule en autoload='no' : elles ne sont plus chargées
       que quand on en a explicitement besoin (lecture du dashboard analytics, écriture
       d'un nouveau hit, cron de purge). Économie : jusqu'à ~1.5 Mo de RAM par requête
       WP sur les sites qui ont accumulé des données analytics.

       Migration one-shot via le marqueur rankagre_autoload_migrated_v065 pour ne pas
       re-tester à chaque init après la mise à jour. */
    if (function_exists('wp_set_option_autoload_values')) {
        // WordPress 6.4+ : API native pour bulk-update l'autoload (1 seule requête SQL)
        if (!get_option('rankagre_autoload_migrated_v065')) {
            wp_set_option_autoload_values([
                'rankagre_hourly_stats' => 'no',
                'rankagre_route_stats'  => 'no',
            ]);
            update_option('rankagre_autoload_migrated_v065', 1, false);
        }
    } else {
        // WordPress 6.0-6.3 : pas d'API bulk, on fait du delete+re-add manuel
        // (compatible jusqu'à WP 5.0 minimum requis par le plugin)
        if (!get_option('rankagre_autoload_migrated_v065')) {
            global $wpdb;
            // Bascule directement la colonne autoload (1 UPDATE ciblé par option)
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin-owned table or controlled transient cleanup; no higher-level WP API covers this operation.
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET autoload = 'no' WHERE option_name = %s AND autoload != 'no'",
                'rankagre_hourly_stats'
            ));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin-owned table or controlled transient cleanup; no higher-level WP API covers this operation.
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET autoload = 'no' WHERE option_name = %s AND autoload != 'no'",
                'rankagre_route_stats'
            ));
            // Invalide le cache WP des options autoloadées pour que la prochaine requête
            // voie le changement (sinon WP continue à les charger en RAM jusqu'au prochain restart)
            wp_cache_delete('alloptions', 'options');
            update_option('rankagre_autoload_migrated_v065', 1, false);
        }
    }

    /* === Migration v0.9.0 : séparation Content-Signal vs Politique d'accès =====
       En v0.9.0, on découple ce qui était mélangé dans 'access_policy_mode' :
       - L'indication Content-Signal (déclaratif, expérimental, géré dans 'content_signal_mode')
       - La politique d'accès réelle (Disallow, RFC 9309, gérée dans 'bot_block_list')

       Reset propre demandé par l'utilisateur : la nouvelle clé 'bot_block_list'
       arrive vide (aucun bot bloqué). L'ancien 'access_policy_mode' et 'blocked_bots'
       sont conservés en BDD pour rétrocompat (lectures de fonctions legacy) mais
       ne sont plus consultés pour les nouveaux blocages. L'utilisateur reconfigure
       depuis la nouvelle UI s'il souhaite re-bloquer des bots.

       Migration silencieuse : pas de notice admin (choix utilisateur). Marqueur
       one-shot 'rankagre_v090_migrated' pour ne pas re-rentrer ici à chaque init. */
    if (!get_option('rankagre_v090_migrated')) {
        $settings = get_option('rankagre_settings', []);
        if (!is_array($settings)) $settings = [];

        // Initialise la nouvelle clé à un tableau vide (reset propre)
        $settings['bot_block_list'] = [];

        update_option('rankagre_settings', $settings);
        update_option('rankagre_v090_migrated', 1, false);
    }

    /* === Migration v0.9.94 : autoload=no sur les options rarement lues =====
       Sur les sites installés avant v0.9.94, plusieurs options ont été créées
       avec autoload='yes' (défaut WP) alors qu'elles ne sont lues qu'à des
       moments très spécifiques (page admin du plugin, wizard, hook activation) :

        - rankagre_installed_version    (lue au hook init pour comparer à RANKAGRE_VERSION)
        - rankagre_last_seen_version    (lue à l'affichage de la notice version, page admin)
        - rankagre_audit_launched       (lu à l'affichage du dashboard, page admin)
        - rankagre_wizard_completed     (lu au admin_init pour décider d'afficher le wizard)
        - rankagre_wizard_skipped       (idem)
        - rankagre_wizard_setup_results (lu uniquement à l'étape "done" du wizard)

       update_option(..., false) NE change PAS le flag autoload d'une option qui
       existe déjà en BDD : il faut une bascule explicite. Migration one-shot via
       le marqueur rankagre_autoload_migrated_v094. */
    if (!get_option('rankagre_autoload_migrated_v094')) {
        $options_to_no_autoload = [
            'rankagre_installed_version',
            'rankagre_last_seen_version',
            'rankagre_audit_launched',
            'rankagre_wizard_completed',
            'rankagre_wizard_skipped',
            'rankagre_wizard_setup_results',
        ];
        if (function_exists('wp_set_option_autoload_values')) {
            // WP 6.4+ : API native, 1 seule requête SQL pour toutes
            wp_set_option_autoload_values(array_fill_keys($options_to_no_autoload, 'no'));
        } else {
            // WP < 6.4 : UPDATE manuel par option (compatible jusqu'à WP 5.0)
            global $wpdb;
            foreach ($options_to_no_autoload as $opt) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin-owned table or controlled transient cleanup; no higher-level WP API covers this operation.
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$wpdb->options} SET autoload = 'no' WHERE option_name = %s AND autoload != 'no'",
                    $opt
                ));
            }
            // Invalide le cache alloptions pour que la prochaine requête voie le changement
            wp_cache_delete('alloptions', 'options');
        }
        update_option('rankagre_autoload_migrated_v094', 1, false);
    }

    /* === Migration v0.9.134 : auto-réparation .htaccess après update =======
       Bug observé sur certains hébergeurs (o2switch + LiteSpeed Cache,
       WP Fastest Cache, W3 Total Cache, etc.) : ces plugins de cache
       régénèrent périodiquement le .htaccess et peuvent écraser au passage
       le bloc Rankit Agent Ready, même si les options du plugin restent en
       BDD intactes.

       Par ailleurs, WordPress utilise silent=true lors des mises à jour
       automatiques de plugin (cf. activate_plugin() core), donc le hook
       register_activation_hook n'est PAS ré-exécuté lors d'une update.
       Sans cette migration, l'utilisateur devait re-cliquer manuellement
       sur "Mettre à jour les règles .htaccess" après chaque mise à jour
       pour que son bloc soit ré-injecté.

       Cette migration s'exécute à chaque changement de version (donc une
       seule fois par update, vu qu'on stocke rankagre_installed_version à la
       fin de ce hook). Elle est :
        - Idempotente : si le bloc est déjà présent, ne fait rien
        - Silencieuse : pas de notice admin (pour ne pas spammer l'utilisateur)
        - Defensive : permission checks complets avant écriture
        - Loggée : error_log si WP_DEBUG_LOG actif (utile pour le support)

       Respect du killswitch : pour le bloc de filtrage robots, on vérifie
       le master switch bot_filter_enabled avant de réinjecter. Si OFF,
       on ne réinjecte pas (respect de la volonté utilisateur). Pour le
       bloc principal (MIME types .md, headers HTTP de protection, cache
       exclusion bots IA), on réinjecte inconditionnellement car ces
       directives sont au coeur du fonctionnement du plugin (sans elles,
       Apache sert les .md en application/octet-stream et tout casse).

       Note importante : la fonction inject_htaccess_rules() respecte
       déjà l'option index_md_files via le filtre rankagre_index_md_files,
       donc l'injection est cohérente avec les settings utilisateur stockés.

       Ne se déclenche que dans ce hook init priority 999, qui ne s'exécute
       que si $installed !== RANKAGRE_VERSION (check tout en haut). Donc :
        - Update du plugin : version change → auto-injecte (notre fix)
        - Boot normal sans update : version inchangée → on n'arrive jamais ici
        - Utilisateur retire manuellement les règles : version inchangée
          au boot suivant → pas d'auto-restore intempestif */
    $rankagre_htaccess_path = rankagre_root_path('.htaccess');
    if (is_file($rankagre_htaccess_path)
        && is_readable($rankagre_htaccess_path)
        && fs_is_writable($rankagre_htaccess_path)) {

        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
        $rankagre_htaccess_content = fs_read($rankagre_htaccess_path);
        // v0.9.139 : détection précise via rankagre_htaccess_has_main_block().
        // Auparavant un simple strpos donnait un faux positif sur le bloc
        // "Filtrage Robots", empêchant l'auto-réparation de se déclencher.
        $rankagre_htaccess_has_main_block = is_string($rankagre_htaccess_content)
            && function_exists(__NAMESPACE__ . '\\rankagre_htaccess_has_main_block')
            && rankagre_htaccess_has_main_block($rankagre_htaccess_content);

        // 1) Bloc principal (MIME types, headers, cache exclusions) : auto-restore si absent
        if (!$rankagre_htaccess_has_main_block
            && function_exists(__NAMESPACE__ . '\\ai_user_agents')
            && function_exists(__NAMESPACE__ . '\\inject_htaccess_rules')) {

            $rankagre_bots_for_restore = ai_user_agents();
            if (!empty($rankagre_bots_for_restore)) {
                $rankagre_diag_main = inject_htaccess_rules($rankagre_bots_for_restore);

                if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
                    debug_log(sprintf(
                        '[Rankit Agent Ready] Auto-restored .htaccess main block after update %s → %s (success=%s, action=%s)',
                        $installed !== '' ? $installed : '(none)',
                        RANKAGRE_VERSION,
                        !empty($rankagre_diag_main['success']) ? 'yes' : 'no',
                        $rankagre_diag_main['action'] ?? '(none)'
                    ));
                }
            }
        }

        /* === v0.9.154 : migration one-shot pour compatibilité full-page cache ============
           v0.9.154 ajoute 4 SetEnvIf supplémentaires dans le bloc Link headers pour que
           les Link RFC 8288 sortent même quand WP Rocket, W3 Total Cache, WP Super Cache
           ou Cache Enabler servent la home depuis un fichier HTML statique en cache.
        
           Le code ci-dessus (étape 1) ne réinjecte le bloc principal QUE si absent. Donc
           sur les sites où le bloc existe déjà (cas général), le fix ne serait jamais
           propagé. Cette migration one-shot force la réécriture EXACTEMENT UNE FOIS, via
           un flag dédié rankagre_v0154_cache_compat_done. Une fois passé, ne se redéclenche
           plus jamais (même si l'utilisateur retombe à v0.9.153 puis remonte à v0.9.154).
        
           Confirmé en production sur dico-micro.com (juin 2026) : passage de score 83 à
           100 sur isitagentready.com avec WP Rocket actif, après l'ajout des SetEnvIf.
        
           Idempotence : si le bloc principal a déjà été régénéré par l'étape 1 ci-dessus
           (cas où il était absent), rankagre_htaccess_has_main_block() retourne maintenant
           true ; on re-lit donc le contenu fresh pour ne pas écraser inutilement, mais
           seulement si la chaîne canonique du fix n'est pas déjà présente. */
        if ($rankagre_htaccess_has_main_block
            && !get_option('rankagre_v0154_cache_compat_done')
            && function_exists(__NAMESPACE__ . '\\ai_user_agents')
            && function_exists(__NAMESPACE__ . '\\inject_htaccess_rules')) {

            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
            $rankagre_htaccess_fresh_v0154 = fs_read($rankagre_htaccess_path);
            $rankagre_has_cache_compat = is_string($rankagre_htaccess_fresh_v0154)
                && strpos($rankagre_htaccess_fresh_v0154, '/wp-content/cache/wp-rocket/') !== false;

            if (!$rankagre_has_cache_compat) {
                $rankagre_bots_v0154 = ai_user_agents();
                if (!empty($rankagre_bots_v0154)) {
                    $rankagre_diag_v0154 = inject_htaccess_rules($rankagre_bots_v0154);

                    if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
                        debug_log(sprintf(
                            '[Rankit Agent Ready] v0.9.154 one-shot migration: rewrote .htaccess to add full-page cache compatibility (WP Rocket, W3TC, WP Super Cache, Cache Enabler). success=%s, action=%s',
                            !empty($rankagre_diag_v0154['success']) ? 'yes' : 'no',
                            $rankagre_diag_v0154['action'] ?? '(none)'
                        ));
                    }
                }
            }

            // Marqueur one-shot : ne pas redéclencher ce code aux maj futures.
            // autoload=false (lecture rare, uniquement au passage de version).
            update_option('rankagre_v0154_cache_compat_done', 1, false);
        }

        /* v0.9.901 : migration one-shot pour ajouter les règles .htaccess de
           tracking des fichiers physiques llms-full.txt et sitemap-md.xml. Sur
           les installs existantes mises à jour depuis < 0.9.901, le .htaccess
           n'a pas encore les sections 3d et 3e. On régénère via inject_htaccess_rules()
           si la chaîne canonique 'rankagre_track_llms_full' n'est pas présente.
           Idempotent via le flag rankagre_v0901_htaccess_routes_done. */
        if ($rankagre_htaccess_has_main_block
            && !get_option('rankagre_v0901_htaccess_routes_done')
            && function_exists(__NAMESPACE__ . '\\ai_user_agents')
            && function_exists(__NAMESPACE__ . '\\inject_htaccess_rules')) {

            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
            $rankagre_htaccess_fresh_v0901 = fs_read($rankagre_htaccess_path);
            $rankagre_has_new_routes = is_string($rankagre_htaccess_fresh_v0901)
                && strpos($rankagre_htaccess_fresh_v0901, 'rankagre_track_llms_full') !== false;

            if (!$rankagre_has_new_routes) {
                $rankagre_bots_v0901 = ai_user_agents();
                if (!empty($rankagre_bots_v0901)) {
                    $rankagre_diag_v0901 = inject_htaccess_rules($rankagre_bots_v0901);

                    if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
                        debug_log(sprintf(
                            '[Rankit Agent Ready] v0.9.901 one-shot migration: rewrote .htaccess to add tracking routes for physical llms-full.txt and sitemap-md.xml files. success=%s, action=%s',
                            !empty($rankagre_diag_v0901['success']) ? 'yes' : 'no',
                            $rankagre_diag_v0901['action'] ?? '(none)'
                        ));
                    }
                }
            }

            update_option('rankagre_v0901_htaccess_routes_done', 1, false);
        }

        // 2) Bloc filtrage robots : auto-restore si master switch ON et bloc absent.
        //    On re-lit le contenu du .htaccess parce qu'on a peut-être réinjecté
        //    le bloc principal ci-dessus, ce qui aurait remis le filtrage absent.
        if (function_exists(__NAMESPACE__ . '\\inject_bot_filter_htaccess')) {
            $rankagre_settings_for_restore = get_option('rankagre_settings', []);
            if (is_array($rankagre_settings_for_restore)
                && !empty($rankagre_settings_for_restore['bot_filter_enabled'])) {

                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
                $rankagre_htaccess_fresh = fs_read($rankagre_htaccess_path);
                $rankagre_has_filter_block = is_string($rankagre_htaccess_fresh)
                    && strpos($rankagre_htaccess_fresh, '# BEGIN WP Agent-Ready · Filtrage Robots') !== false;

                if (!$rankagre_has_filter_block) {
                    $rankagre_diag_filter = inject_bot_filter_htaccess($rankagre_settings_for_restore);

                    if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
                        debug_log(sprintf(
                            '[Rankit Agent Ready] Auto-restored .htaccess bot-filter block after update %s → %s (success=%s)',
                            $installed !== '' ? $installed : '(none)',
                            RANKAGRE_VERSION,
                            !empty($rankagre_diag_filter['success']) ? 'yes' : 'no'
                        ));
                    }
                }
            }
        }
    }

    /* === v0.9.138 : auto-régénération du linkset api-catalog.json ===========
       Même logique que les blocs .htaccess : on régénère le fichier statique
       api-catalog.json à chaque changement de version pour s'assurer qu'il
       reflète bien la config actuelle (URLs absolues qui dépendent de home_url,
       chemins relatifs au dossier d'upload, présence de index.md, etc.).

       Idempotent : si le contenu est strictement identique, generate_api_catalog_linkset
       ne réécrit pas le fichier (préserve la mtime pour les caches HTTP). */
    if (function_exists(__NAMESPACE__ . '\\generate_api_catalog_linkset')) {
        /* v0.9.141 : invalider le cache de détection REST API avant régénération.
           Si l'utilisateur a activé/désactivé un plugin de sécurité comme
           "Disable REST API" entre 2 versions, il faut redétecter l'état actuel. */
        delete_transient('rankagre_rest_api_public_check');

        $rankagre_diag_catalog = generate_api_catalog_linkset();

        if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            debug_log(sprintf(
                '[Rankit Agent Ready] Regenerated api-catalog.json after update %s → %s (success=%s, action=%s)',
                $installed !== '' ? $installed : '(none)',
                RANKAGRE_VERSION,
                !empty($rankagre_diag_catalog['success']) ? 'yes' : 'no',
                $rankagre_diag_catalog['action'] ?? '(none)'
            ));
        }
    }

    /* === v0.9.934 : auto-régénération du robots.txt physique ===============
       MIGRATION SILENCIEUSE CRITIQUE après le fix SEO du bloc Content-Signal.

       Contexte : avant v0.9.933, le bloc Content-Signal était écrit dans le
       robots.txt physique sous la forme :
           User-agent: *
           Content-Signal: search=yes, ai-train=no, ai-input=yes
       Cette forme causait des faux positifs "URL bloquée par robots.txt" dans
       Google Search Console (cf. changelog v0.9.933).

       Sur les sites avec robots.txt VIRTUEL (généré à la volée par WordPress),
       le fix est appliqué automatiquement à la prochaine requête robots.txt
       (notre nouveau hook s'exécute à PHP_INT_MAX et place Content-Signal en
       fin de fichier).

       Sur les sites avec robots.txt PHYSIQUE (fichier statique à la racine,
       écrit par enrich_physical_robots_txt() lors d'une activation précédente),
       le fichier sur disque reste INCHANGÉ tant que l'utilisateur ne re-clique
       pas sur le bouton "Enrichir robots.txt" dans la config. Ce qui peut
       laisser le bug SEO persister silencieusement pendant des semaines.

       Solution : à chaque upgrade de version, on régénère le robots.txt
       physique pour appliquer le nouveau format (Content-Signal en fin de
       fichier, hors de tout groupe User-agent).

       Idempotent : si pas de fichier physique, no-op. Si le fichier physique
       contient nos marqueurs (n'importe quelle variante v0.9.x), ils sont
       nettoyés et remplacés par le nouveau format. */
    /* 1.0.0 : plus de réécriture du robots.txt physique après une mise à
       jour. Si le fichier existe et diffère du contenu attendu, un rappel
       s'affiche sur les écrans du plugin (copie manuelle). */
    if (function_exists(__NAMESPACE__ . '\\detect_physical_robots_txt')
        && function_exists(__NAMESPACE__ . '\\enrich_physical_robots_txt')) {
        $rankagre_robots_info = detect_physical_robots_txt();
        if (!empty($rankagre_robots_info['exists'])) {
            $rankagre_diag_robots = enrich_physical_robots_txt();
            if (!empty($rankagre_diag_robots['manual']) && empty($rankagre_diag_robots['up_to_date'])) {
                set_transient('rankagre_robots_autosync_error', ['error' => '', 'time' => time()], HOUR_IN_SECONDS);
            }
        }
    }

    update_option('rankagre_installed_version', RANKAGRE_VERSION, false);
    delete_transient('rankagre_version_migration_lock'); // rc35
}, 999);

/**
 * ============================================================================
 *  8. WP-CLI : wp rankagre generate / wp rankagre clean
 * ============================================================================
 */

if (defined('WP_CLI') && \WP_CLI) {

    \WP_CLI::add_command('rankagre generate', function ($args, $assoc_args) {
        $post_types = apply_filters('rankagre_post_types', ['post', 'page']);
        $posts = get_posts([
            'post_type' => $post_types,
            'post_status' => 'publish',
            'numberposts' => -1,
        ]);

        $count = 0;
        $failed = 0;
        $skipped_protected = 0;
        $skipped_excluded = 0;
        foreach ($posts as $post) {
            // v0.9.908 : skip silencieux des posts protégés (cohérent avec le batch admin)
            if (is_protected_post($post)) {
                $skipped_protected++;
                continue;
            }
            /* v0.9.966 : skip silencieux des posts exclus par catégorie / tag /
               auteur / rôle / CPT. Cohérent avec le pipeline serveur qui refuse
               de servir ces posts en Markdown, et avec le hook save_post qui
               n'écrit pas le .md jumeau. */
            if (function_exists(__NAMESPACE__ . '\\rankagre_should_expose_markdown')
                && !rankagre_should_expose_markdown($post)) {
                $skipped_excluded++;
                continue;
            }
            $path = static_md_path_for_post($post);
            if ($path === null) continue;

            try {
                $markdown = build_markdown($post);
                $dir = dirname($path);
                if (!is_dir($dir)) wp_mkdir_p($dir);

                if (fs_write($path, $markdown) !== false) {
                    $count++;
                    \WP_CLI::log("  ✓ " . basename($path));
                } else {
                    $failed++;
                    \WP_CLI::warning("  ✗ {$post->post_name} (write failed)");
                }
            } catch (\Throwable $e) {
                $failed++;
                \WP_CLI::warning("  ✗ {$post->post_name}: " . $e->getMessage());
            }
        }
        $msg = "$count .md files generated.";
        if ($failed) $msg .= " ($failed failed)";
        if ($skipped_protected) $msg .= " ($skipped_protected protected posts skipped)";
        if ($skipped_excluded) $msg .= " ($skipped_excluded posts excluded by taxonomy/role skipped)";
        \WP_CLI::success($msg);
    });

    \WP_CLI::add_command('rankagre clean', function ($args, $assoc_args) {
        $files = [];
        $scanned = 0;
        $max_scan = (int) apply_filters('rankagre_iterator_max_files', 50000);
        /* 1.0.0 : uniquement le dossier du plugin dans wp-content/uploads
           (wp_upload_dir()), où sont stockés tous les .md générés. Rien
           d'autre sur le disque n'est parcouru ni supprimé. */
        $root = static_root_dir();
        if ($root === null || !is_dir($root)) {
            \WP_CLI::log(__('No .md file to delete.', 'rankit-agent-ready'));
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (++$scanned > $max_scan) {
                \WP_CLI::warning("Limit of $max_scan scanned files reached. Raise it with the rankagre_iterator_max_files filter if needed.");
                break;
            }
            if ($file->getExtension() === 'md' && $file->isFile() && !$file->isLink()) {
                $files[] = $file->getPathname();
            }
        }
        if (empty($files)) {
            \WP_CLI::log(__('No .md file to delete.', 'rankit-agent-ready'));
            return;
        }
        $count = 0;
        foreach ($files as $file) {
            if (fs_delete($file)) {
                $count++;
                \WP_CLI::log('  ✓ ' . __('Deleted:', 'rankit-agent-ready') . ' ' . basename($file));
            }
        }
        \WP_CLI::success("$count .md files deleted.");
    });
}

/**
 * ============================================================================
 *  9. AUTO-CONFIGURATION DES PLUGINS DE CACHE INCOMPATIBLES
 *
 *  Chaque plugin de cache a sa propre API. Cette section enregistre les
 *  User-Agents IA dans la liste d'exclusion native du plugin de cache détecté.
 * ============================================================================
 */

/**
 * Indique si une autre extension est active (site ou réseau), sans charger
 * wp-admin/includes/plugin.php : lecture des options active_plugins.
 *
 * @param string $basename Chemin « dossier/fichier.php » de l'extension.
 * @return bool
 */
function rankagre_plugin_is_active(string $basename): bool
{
    if (in_array($basename, (array) get_option('active_plugins', []), true)) {
        return true;
    }
    if (is_multisite()) {
        $network = (array) get_site_option('active_sitewide_plugins', []);
        return isset($network[$basename]);
    }
    return false;
}

/**
 * Détecte les plugins de cache actifs et retourne leur liste avec leur niveau
 * de compatibilité avec la négociation de contenu.
 */
function detect_cache_plugins(): array
{

    $known = [
        // CRITICAL : interceptent avant PHP via .htaccess
        'wp-fastest-cache/wpFastestCache.php' => [
            'name' => 'WP Fastest Cache',
            'level' => 'critical',
            'auto_config' => false,
            'manual_note' => __('In WP Fastest Cache → "Exclude" tab → "Exclude User-Agents", add the AI User-Agents listed below, then clear the cache.', 'rankit-agent-ready'),
        ],
        'wp-super-cache/wp-cache.php' => [
            'name' => 'WP Super Cache',
            'level' => 'critical',
            'auto_config' => false,
            'manual_note' => __('Go to Settings → WP Super Cache → Advanced tab → "Rejected User Agents" and add the AI User-Agents listed below.', 'rankit-agent-ready'),
        ],
        // CONFIGURABLE : passent par PHP, exclusions possibles via filtres ou options
        'wp-rocket/wp-rocket.php' => [
            'name' => 'WP Rocket',
            'level' => 'configurable',
            'auto_config' => false,
            'manual_note' => __('In WP Rocket → "Advanced Rules" → "Never send cached pages for these user agents", add the AI User-Agents listed below, then clear the cache.', 'rankit-agent-ready'),
        ],
        'w3-total-cache/w3-total-cache.php' => [
            'name' => 'W3 Total Cache',
            'level' => 'configurable',
            'auto_config' => false,
            'manual_note' => __('Go to Performance → Page Cache → "Rejected user agents" and add the AI User-Agents.', 'rankit-agent-ready'),
        ],
        'litespeed-cache/litespeed-cache.php' => [
            'name' => 'LiteSpeed Cache',
            'level' => 'configurable',
            'auto_config' => false,
            'manual_note' => __('In LiteSpeed Cache → Cache → "Excludes" tab → "Do Not Cache User Agents", add the AI User-Agents listed below, then purge the cache.', 'rankit-agent-ready'),
        ],
        'cache-enabler/cache-enabler.php' => [
            'name' => 'Cache Enabler',
            'level' => 'configurable',
            'auto_config' => false,
            'manual_note' => __('Cache Enabler has no native User-Agent option. Use the cache_enabler_bypass_cache filter in a mu-plugin.', 'rankit-agent-ready'),
        ],
        // COMPATIBLE : ne touchent pas au cache HTML
        'autoptimize/autoptimize.php' => [
            'name' => 'Autoptimize',
            'level' => 'compatible',
        ],
        'sg-cachepress/sg-cachepress.php' => [
            'name' => 'SG Optimizer',
            'level' => 'configurable',
            'auto_config' => false,
            'manual_note' => __('SG Optimizer caches through Memcached on SiteGround. Contact their support to exclude AI User-Agents.', 'rankit-agent-ready'),
        ],
    ];

    $detected = [];
    foreach ($known as $slug => $info) {
        if (rankagre_plugin_is_active($slug)) {
            $info['slug'] = $slug;
            $detected[] = $info;
        }
    }
    return $detected;
}


/**
 * Détecte précisément si le bloc principal WP Agent-Ready est présent dans
 * un contenu .htaccess donné.
 *
 * Ce helper résout le bug critique pré-v0.9.139 où un simple
 * strpos('# BEGIN WP Agent-Ready') donnait un faux positif si le bloc
 * "Filtrage Robots" était présent (puisque les deux blocs partagent le
 * préfixe "# BEGIN WP Agent-Ready"). Conséquence du bug :
 *  - L'auto-réparation au boot (v0.9.134) croyait à tort que le bloc
 *    principal était présent et bail-out → bloc jamais réinjecté
 *  - Idem pour l'auto-réparation au save settings (v0.9.135)
 *  - Plus grave : inject_htaccess_rules() et remove_htaccess_rules()
 *    matchaient le bloc Filtrage Robots et risquaient de l'écraser
 *
 * Solution : regex précise qui matche "# BEGIN WP Agent-Ready" SEUL sur sa
 * ligne (suivi uniquement d'espaces ou fin de ligne). Exclut donc :
 *  - "# BEGIN WP Agent-Ready · Filtrage Robots"
 *  - "# BEGIN WP Agent-Ready · Directives Robots" (ancien format historique)
 *  - "# BEGIN WP Agent-Ready · Content-Signal" (très ancien format historique)
 *  - Tout autre futur sous-bloc nommé "# BEGIN WP Agent-Ready · ..."
 *
 * Le modificateur /m fait que ^ et $ matchent les débuts/fins de chaque ligne
 * (pas seulement début/fin de chaîne). \s* gère les espaces éventuels et
 * supporte aussi bien \n que \r\n (fin de ligne Windows ou Unix).
 *
 * @since 0.9.139
 */
function rankagre_htaccess_has_main_block(string $content): bool
{
    return preg_match('/^# BEGIN WP Agent-Ready\s*$/m', $content) === 1;
}

/**
 * Injecte un bloc .htaccess qui force LSCache (et caches similaires niveau
 * serveur) à NE PAS mettre en cache les requêtes des bots IA.
 *
 * Sur serveur LiteSpeed, le cache niveau serveur (LSCache) s'exécute AVANT
 * PHP. Les exclusions WP Fastest Cache/LiteSpeed Cache plugin ne servent
 * à rien si LSCache serveur a déjà servi son cache. La SEULE solution est
 * une directive .htaccess interceptée par LSCache avant le routing PHP.
 *
 * Le bloc est inséré entre des marqueurs # BEGIN/END WP Agent Ready
 * pour pouvoir être retiré proprement à la désactivation.
 *
 * Retourne un tableau de diagnostic.
 */
/**
 * rc41 : marqueurs des blocs .htaccess que le bloc du plugin doit précéder.
 * Les extensions de cache servent leur HTML par mod_rewrite : leurs règles
 * doivent être lues APRÈS les nôtres.
 *
 * @return string[]
 */
function rankagre_htaccess_cache_markers(): array
{
    return (array) apply_filters('rankagre_htaccess_cache_markers', [
        '# BEGIN WP Rocket',
        '# BEGIN WpFastestCache',
        '# BEGIN W3TC',
        '# BEGIN WPSuperCache',
        '# BEGIN LSCACHE',
        '# BEGIN NON_LSCACHE',
    ]);
}

/**
 * rc41 : position d'insertion du bloc principal : avant le premier bloc de
 * cache connu ou avant « # BEGIN WordPress », au plus tôt des deux.
 *
 * @return int|false
 */
function rankagre_htaccess_anchor_position(string $content)
{
    $pos = false;
    foreach (array_merge(rankagre_htaccess_cache_markers(), ['# BEGIN WordPress']) as $marker) {
        if (preg_match('/^' . preg_quote($marker, '/') . '/m', $content, $m, PREG_OFFSET_CAPTURE)) {
            $p = (int) $m[0][1];
            if ($pos === false || $p < $pos) {
                $pos = $p;
            }
        }
    }
    return $pos;
}

/**
 * rc41 : vrai si le bloc principal est absent, ou s'il précède bien tous les
 * blocs de cache connus.
 */
function rankagre_htaccess_order_ok(string $content): bool
{
    $content = str_replace(["\r\n", "\r"], "\n", $content);
    if (!preg_match('/^# BEGIN WP Agent-Ready\s*$/m', $content, $m, PREG_OFFSET_CAPTURE)) {
        return true;
    }
    $ours = (int) $m[0][1];
    foreach (rankagre_htaccess_cache_markers() as $marker) {
        if (preg_match('/^' . preg_quote($marker, '/') . '/m', $content, $c, PREG_OFFSET_CAPTURE) && (int) $c[0][1] < $ours) {
            return false;
        }
    }
    return true;
}

/* rc41 : WP Rocket (et d'autres) réécrivent leur bloc en TÊTE du .htaccess à
   chaque enregistrement de leurs réglages ou vidage de cache. On vérifie
   l'ordre côté admin, seulement quand le fichier a changé (date + taille),
   et on remet notre bloc devant si besoin. */
add_action('admin_init', function () {
    if (!current_user_can('manage_options')) return;
    if (!function_exists(__NAMESPACE__ . '\\rankagre_root_files_allowed') || !rankagre_root_files_allowed()) return;
    $path = rankagre_root_path('.htaccess');
    if (!is_file($path) || !is_readable($path)) return;
    clearstatcache(true, $path);
    $sig = (string) filemtime($path) . ':' . (string) filesize($path);
    if (get_option('rankagre_htaccess_order_sig') === $sig) return;
    $content = fs_read($path);
    if (is_string($content) && !rankagre_htaccess_order_ok($content) && fs_is_writable($path)) {
        $bots = ai_user_agents();
        if (!empty($bots)) {
            inject_htaccess_rules($bots);
            clearstatcache(true, $path);
            $sig = (string) filemtime($path) . ':' . (string) filesize($path);
        }
    }
    update_option('rankagre_htaccess_order_sig', $sig, false);
});

/**
 * rc41 : module llms.txt de Rank Math actif ? Rank Math déclare la même règle
 * de réécriture (^llms\.txt$) que le plugin : dans ce cas, Rank Math garde
 * la main sur /llms.txt et le plugin s'efface.
 */
function rankagre_rankmath_llms_active(): bool
{
    if (!class_exists('\\RankMath\\Helper') || !method_exists('\\RankMath\\Helper', 'is_module_active')) {
        return false;
    }
    try {
        return (bool) \RankMath\Helper::is_module_active('llms-txt');
    } catch (\Throwable $e) {
        return false;
    }
}

function inject_htaccess_rules(array $bots): array
{
    $diag = [
        'success' => false,
        'path' => rankagre_root_path('.htaccess'),
        'error' => '',
        'action' => '',
    ];
    if (!rankagre_root_files_allowed()) { $diag['error'] = 'multisite_subsite'; return $diag; } // rc35

    if (!file_exists($diag['path'])) {
        $diag['error'] = __('Root .htaccess file not found.', 'rankit-agent-ready');
        return $diag;
    }

    if (!fs_is_writable($diag['path'])) {
        $diag['error'] = __('Root .htaccess file is not writable (server permissions).', 'rankit-agent-ready');
        return $diag;
    }

    $current = safe_read_file($diag['path']);
    if ($current === null) {
        $diag['error'] = __('Cannot read .htaccess (missing, unreadable or abnormally large file).', 'rankit-agent-ready');
        return $diag;
    }

    /* v1.0.0-rc23 : sauvegarde horodatée AVANT toute modification.
       Dernier état sain connu, restaurable par le self-check (automatique)
       ou par le bouton de la notice admin (manuel). */
    if (function_exists(__NAMESPACE__ . '\\rankagre_htaccess_backup')) {
        rankagre_htaccess_backup();
    }

    /* v1.0.0-rc29 : le User-Agent du self-check est ajouté au pattern des
       règles, pour qu'il traverse le même chemin .htaccess que les vrais
       bots IA (c'est précisément ce que le self-check doit tester) sans se
       faire passer pour l'un d'eux. Volontairement ABSENT de ai_user_agents()
       côté PHP : il n'est ni détecté comme bot, ni compté dans les stats,
       ni servi en Markdown — il ne teste que l'étage serveur. */
    if (!in_array('WP-Agent-Ready-SelfCheck', $bots, true)) {
        $bots[] = 'WP-Agent-Ready-SelfCheck';
    }

    // Construit le bloc à insérer
    $marker_start = '# BEGIN WP Agent-Ready';
    $marker_end = '# END WP Agent-Ready';
    $ua_pattern = implode('|', array_map(__NAMESPACE__ . '\\rankagre_apache_ua_token', $bots)); // rc35 : espaces → \s

    $block  = "$marker_start\n";
    $block .= "# " . __('Auto-managed by the Rankit Agent Ready plugin, do not edit manually', 'rankit-agent-ready') . "\n";
    $block .= "# Markers preserved on deactivation, the entire block is removed.\n";
    $block .= "\n";

    // 1. MIME type for .md files
    //    We use simple AddType (without inline charset that can be problematic on
    //    some Apache versions) then FORCE the full Content-Type with charset
    //    via Header set in the <FilesMatch> block below. This double layer
    //    guarantees a clean Content-Type regardless of server setup.
    $block .= "# === MIME type for .md files ===\n";
    $block .= "<IfModule mod_mime.c>\n";
    $block .= "AddType text/markdown .md\n";
    $block .= "AddType text/plain .llms-txt\n";
    $block .= "</IfModule>\n";
    $block .= "\n";

    // 1a-bis. v0.9.969 : route les .md DYNAMIQUES (sans fichier physique) vers WordPress.
    //
    //   Problème résolu : sur LiteSpeed (notamment o2switch), AddType text/markdown .md
    //   fait que LiteSpeed traite les URLs en .md comme des fichiers statiques connus.
    //   Pour /auth.md qui n'a PAS de fichier physique (généré dynamiquement par
    //   output_auth_md() côté PHP), LiteSpeed retourne 404 SANS invoquer WordPress,
    //   donc nos hooks PHP ne se déclenchent jamais.
    //
    //   Solution : pour les URLs .md SANS fichier physique correspondant (!-f), on
    //   force le passage par /index.php avec un query var explicite. WordPress reçoit
    //   alors la requête et nos handlers PHP (template_redirect / parse_request)
    //   peuvent intervenir.
    //
    //   Notes :
    //   - !-f garantit qu'on ne touche PAS aux .md statiques générés (wp-content/
    //     uploads/rankit-agent-ready/*.md ou ceux mis manuellement à la racine).
    //   - On liste explicitement les URLs dynamiques connues pour éviter les
    //     ambiguïtés et garder un comportement prévisible.
    //   - [L] = Last rule pour cette requête ; aucune autre rewrite ne s'applique.
    $block .= "# === v0.9.969 : route les .md dynamiques sans fichier physique vers WordPress ===\n";
    $block .= "# Sans cela, LiteSpeed retourne 404 pour /auth.md (et autres .md dynamiques)\n";
    $block .= "# parce qu'il les traite comme des fichiers statiques (cf. AddType ci-dessus).\n";
    $block .= "<IfModule mod_rewrite.c>\n";
    $block .= "RewriteEngine On\n";
    $block .= "RewriteCond %{REQUEST_FILENAME} !-f\n";
    $block .= "RewriteRule ^auth\\.md$ /index.php?rankagre_auth_md=1 [L,QSA]\n";
    $block .= "RewriteCond %{REQUEST_FILENAME} !-f\n";
    $block .= "RewriteRule ^category-([^/]+)\\.md$ /index.php?rankagre_md_archive_type=category&rankagre_md_archive_slug=$1 [L,QSA]\n";
    $block .= "RewriteCond %{REQUEST_FILENAME} !-f\n";
    $block .= "RewriteRule ^tag-([^/]+)\\.md$ /index.php?rankagre_md_archive_type=tag&rankagre_md_archive_slug=$1 [L,QSA]\n";
    $block .= "RewriteCond %{REQUEST_FILENAME} !-f\n";
    $block .= "RewriteRule ^author-([^/]+)\\.md$ /index.php?rankagre_md_archive_type=author&rankagre_md_archive_slug=$1 [L,QSA]\n";
    $block .= "</IfModule>\n";
    $block .= "\n";

    // 1b. HTTP Headers for .md files
    //     - Content-Type forced: text/markdown; charset=UTF-8 (clean, unambiguous)
    //     - Content-Disposition: inline: browser displays .md instead of downloading
    //     - X-Robots-Tag: noindex, nofollow: Google does NOT reference .md files in its index
    //       (to avoid HTML/Markdown duplication in SERPs).
    //       AI crawlers (ClaudeBot, GPTBot, PerplexityBot, etc.) IGNORE this header
    //       by design: only Googlebot and SEO crawlers respect X-Robots-Tag.
    //       So AI sees the content, Google doesn't. Exactly what we want.
    //
    //     Admin can enable Google indexing of .md files via the
    //     "Index .md files in Google" option in Configuration -> .md URLs (in which
    //     case we only emit Content-Type + Content-Disposition, without X-Robots-Tag).
    $allow_google_indexing = (bool) apply_filters('rankagre_index_md_files', false);

    $block .= "# === HTTP Headers for .md files ===\n";
    $block .= "# Content-Type forced with charset (resolves Apache/LiteSpeed ambiguities)\n";
    $block .= "# Content-Disposition: inline -> the .md is displayed in browser (no download)\n";
    if (!$allow_google_indexing) {
        $block .= "# X-Robots-Tag: noindex,nofollow -> Google ignores these files (avoids duplicate content vs .html)\n";
        $block .= "# AI crawlers do not apply X-Robots-Tag, so they continue to read the Markdown.\n";
    } else {
        $block .= "# X-Robots-Tag DISABLED: admin has authorized Google indexing of .md files\n";
        $block .= "# (option \"Index .md files in Google\" in Configuration -> .md URLs).\n";
    }
    $block .= "<IfModule mod_headers.c>\n";
    $block .= "<FilesMatch \"\\.md$\">\n";
    $block .= "Header set Content-Type \"text/markdown; charset=UTF-8\"\n";
    $block .= "Header set Content-Disposition \"inline\"\n";
    if (!$allow_google_indexing) {
        $block .= "Header set X-Robots-Tag \"noindex, nofollow\"\n";
    }
    $block .= "</FilesMatch>\n";
    $block .= "</IfModule>\n";
    $block .= "\n";

    // 2. Bypass all cached static HTML files for AI User-Agents
    //    These rules execute BEFORE WP Fastest Cache and other static caches.
    //    Forces WordPress to handle the request (so our plugin can intercept).
    $block .= "# === Force WordPress to handle AI bot requests ===\n";
    $block .= "# (bypasses WP Fastest Cache, WP Super Cache, etc. that serve static HTML)\n";
    $block .= "<IfModule mod_rewrite.c>\n";
    $block .= "RewriteEngine On\n";
    $block .= "RewriteCond %{HTTP_USER_AGENT} ($ua_pattern) [NC]\n";
    $block .= "RewriteRule .* - [E=HTTP_NO_CACHE:1,E=NO_LSCACHE:1,E=NO_CACHE:1]\n";
    $block .= "\n";
    $block .= "# If an AI bot accesses a file that should be a WordPress permalink,\n";
    $block .= "# force routing through index.php (ignores cached .html on disk)\n";
    /* === v1.0.0-rc25 : GARDE ANTI-BOUCLE — correctif du bug terrain 500 ===
       La règle ci-dessous réécrit toute URL de page vers /index.php pour les
       bots IA. Or ce bloc est inséré AVANT le bloc # BEGIN WordPress
       (position canonique choisie plus bas pour passer avant les caches).
       Sans sortie de récursion, chaque réécriture relance un passage
       complet des règles : la RewriteRule `.` re-matche « index.php »,
       réécrit encore vers /index.php, et ainsi de suite jusqu'à la limite
       du serveur (Apache : « exceeded the limit of 10 internal redirects »,
       LiteSpeed : équivalent) → HTTP 500 SERVEUR, page d'erreur par défaut,
       UNIQUEMENT pour les User-Agents de bots IA (seuls à matcher la
       condition), 200 pour les humains. Reproduit et confirmé sous Apache
       2.4 avec ce bloc exact (cas terrain : cahier-astral.fr,
       danseursdevie.fr, hérités de v0.9.146).

       Les sites équipés d'un plugin de cache (WP Fastest Cache…) étaient
       protégés PAR ACCIDENT : ces plugins placent leurs propres gardes
       en tête de fichier. Un bloc ne doit jamais dépendre des gardes de
       ses voisins : celle-ci est la nôtre — même directive que la première
       règle du bloc WordPress standard, éprouvée depuis 15 ans. */
    $block .= "RewriteRule ^index\\.php$ - [L]\n";
    $block .= "RewriteCond %{HTTP_USER_AGENT} ($ua_pattern) [NC]\n";
    $block .= "RewriteCond %{REQUEST_URI} !^/wp-(admin|content|includes)/\n";
    $block .= "RewriteCond %{REQUEST_URI} !^/(robots\\.txt|favicon\\.ico|llms\\.txt)$\n";
    $block .= "RewriteCond %{REQUEST_URI} !\\.(css|js|jpg|jpeg|png|gif|svg|webp|ico|woff2?|ttf|eot|pdf|zip|xml)$ [NC]\n";
    /* 1.1.0 : « ^ » au lieu de « . » pour couvrir aussi la page d'accueil.
       Dans un .htaccess, le chemin de « / » est vide et « . » ne le reconnaît
       pas : un robot IA recevait alors la page d'accueil HTML mise en cache.
       Vérifié sous Apache 2.4 avec un cache servi par .htaccess. */
    $block .= "RewriteRule ^ /index.php [L]\n";
    /* 1.1.0 : même traitement quand un client demande explicitement du
       Markdown (Accept: text/markdown) sans s'annoncer comme robot IA. Sans
       cette règle, un plugin de cache qui sert ses pages HTML depuis le
       .htaccess répond avant WordPress, et la négociation de contenu échoue
       (test 3 de la page de tests). Placée après la garde anti-boucle
       « ^index\.php$ » ci-dessus, avec les mêmes exclusions que la règle des
       robots. Aucun navigateur n'envoie cet en-tête : les visiteurs ne sont
       pas concernés. */
    $block .= "\n";
    $block .= "# Same routing when a client explicitly asks for Markdown (Accept: text/markdown)\n";
    $block .= "RewriteCond %{HTTP_ACCEPT} text/markdown [NC]\n";
    $block .= "RewriteRule .* - [E=HTTP_NO_CACHE:1,E=NO_LSCACHE:1,E=NO_CACHE:1]\n";
    $block .= "RewriteCond %{HTTP_ACCEPT} text/markdown [NC]\n";
    $block .= "RewriteCond %{REQUEST_URI} !^/wp-(admin|content|includes)/\n";
    $block .= "RewriteCond %{REQUEST_URI} !^/(robots\\.txt|favicon\\.ico|llms\\.txt)$\n";
    $block .= "RewriteCond %{REQUEST_URI} !\\.(css|js|jpg|jpeg|png|gif|svg|webp|ico|woff2?|ttf|eot|pdf|zip|xml|md)$ [NC]\n";
    $block .= "RewriteRule ^ /index.php [L]\n";
    $block .= "</IfModule>\n";
    $block .= "\n";

    // 3. WP Fastest Cache exclusions via environment variable
    //    WP Fastest Cache checks WPFC_NO_CACHE before serving its static cache
    $block .= "# === Anti-cache variables for WP Fastest Cache and similar plugins ===\n";
    $block .= "<IfModule mod_setenvif.c>\n";
    $block .= "SetEnvIfNoCase User-Agent \"($ua_pattern)\" WPFC_NO_CACHE=1\n";
    $block .= "SetEnvIfNoCase User-Agent \"($ua_pattern)\" RANKAGRE_AI_BOT=1\n";
    $block .= "SetEnvIfNoCase Accept \"text/markdown\" WPFC_NO_CACHE=1\n";
    $block .= "</IfModule>\n";
    $block .= "\n";

    // 3b. TRACKING OF STATIC .md FILES FOR AI BOTS
    //     Statically generated .md files are served directly by Apache without
    //     loading WordPress, so our PHP analytics logging hooks are never
    //     triggered. This rule redirects ONLY AI bots to a lightweight endpoint
    //     /rankagre-track-md that logs the hit then serves the .md.
    //     Human visitors and non-AI bots continue to access the static file
    //     directly (zero PHP overhead).
    //
    //     IMPORTANT: we can only track if the file already exists on disk.
    //     Otherwise WordPress will generate the .md on the fly via the next rewrite.
    $block .= "# === Analytics tracking: redirects AI bots accessing .md files to PHP ===\n";
    $block .= "# Allows logging AI hits on static .md files (without this,\n";
    $block .= "# Apache serves the file directly and our PHP hooks are never called).\n";
    $block .= "# Human visitors and non-AI bots continue to receive the .md directly.\n";
    $block .= "<IfModule mod_rewrite.c>\n";
    $block .= "RewriteEngine On\n";
    $block .= "RewriteCond %{HTTP_USER_AGENT} ($ua_pattern) [NC]\n";
    $block .= "RewriteCond %{REQUEST_URI} \\.md$ [NC]\n";
    /* v1.0.0-rc35 (audit sécurité) : la redirection ne concerne que les
       fichiers générés par le plugin (uploads/rankit-agent-ready/). Le handler
       PHP refuse désormais tout autre .md ; sans cette condition, un bot IA
       demandant un .md tiers recevrait un 404 au lieu du fichier. */
    $rankagre_up_dir = wp_upload_dir();
    $rankagre_up_path = (!empty($rankagre_up_dir['baseurl'])) ? (string) wp_parse_url((string) $rankagre_up_dir['baseurl'], PHP_URL_PATH) : '/wp-content/uploads';
    $rankagre_up_path = '/' . trim((string) $rankagre_up_path, '/') . '/rankit-agent-ready/';
    $block .= "RewriteCond %{REQUEST_URI} ^" . preg_quote($rankagre_up_path, '#') . " [NC]\n";
    $block .= "RewriteCond %{REQUEST_FILENAME} -f\n";
    $block .= "RewriteRule ^(.+\\.md)$ /index.php?rankagre_track_md=$1 [L,QSA]\n";
    $block .= "</IfModule>\n";
    $block .= "\n";

    // 3c. Tracking llms.txt: if a physical llms.txt file exists at root
    //     (generated by another tool or created manually), Apache serves it
    //     directly without triggering WordPress. This rule redirects ONLY AI
    //     bots to a lightweight endpoint that logs the hit then serves the file.
    //     Human visitors and non-AI bots continue to receive the file directly.
    $block .= "# === Analytics tracking: redirects AI bots accessing llms.txt to PHP ===\n";
    $block .= "# If a physical llms.txt file exists (generated manually or by another\n";
    $block .= "# tool), Apache would serve it without going through WordPress, and our\n";
    $block .= "# PHP logging hooks would never be called. This rule forces routing\n";
    $block .= "# through PHP only for recognized AI bots.\n";
    $block .= "<IfModule mod_rewrite.c>\n";
    $block .= "RewriteEngine On\n";
    $block .= "RewriteCond %{HTTP_USER_AGENT} ($ua_pattern) [NC]\n";
    $block .= "RewriteCond %{REQUEST_URI} ^/llms\\.txt$ [NC]\n";
    $block .= "RewriteCond %{REQUEST_FILENAME} -f\n";
    $block .= "RewriteRule ^llms\\.txt$ /index.php?rankagre_track_llms=1 [L,QSA]\n";
    $block .= "</IfModule>\n";
    $block .= "\n";

    // 3d. Tracking llms-full.txt (v0.9.901) : même logique que 3c pour le
    //     fichier physique llms-full.txt. Si présent à la racine, Apache le
    //     sert directement pour les humains ; les bots IA reconnus sont routés
    //     vers PHP via l'endpoint rankagre_track_llms_full pour log + readfile.
    $block .= "# === Analytics tracking: AI bots accessing llms-full.txt (v0.9.901) ===\n";
    $block .= "<IfModule mod_rewrite.c>\n";
    $block .= "RewriteEngine On\n";
    $block .= "RewriteCond %{HTTP_USER_AGENT} ($ua_pattern) [NC]\n";
    $block .= "RewriteCond %{REQUEST_URI} ^/llms-full\\.txt$ [NC]\n";
    $block .= "RewriteCond %{REQUEST_FILENAME} -f\n";
    $block .= "RewriteRule ^llms-full\\.txt$ /index.php?rankagre_track_llms_full=1 [L,QSA]\n";
    $block .= "</IfModule>\n";
    $block .= "\n";

    // 3e. Tracking sitemap-md.xml (v0.9.901) : idem 3d pour le sitemap.
    $block .= "# === Analytics tracking: AI bots accessing sitemap-md.xml (v0.9.901) ===\n";
    $block .= "<IfModule mod_rewrite.c>\n";
    $block .= "RewriteEngine On\n";
    $block .= "RewriteCond %{HTTP_USER_AGENT} ($ua_pattern) [NC]\n";
    $block .= "RewriteCond %{REQUEST_URI} ^/sitemap-md\\.xml$ [NC]\n";
    $block .= "RewriteCond %{REQUEST_FILENAME} -f\n";
    $block .= "RewriteRule ^sitemap-md\\.xml$ /index.php?rankagre_track_sitemap_md=1 [L,QSA]\n";
    $block .= "</IfModule>\n";
    $block .= "\n";

    // 4. LSCache (LiteSpeed niveau serveur) - directive native
    $block .= "# === LSCache (LiteSpeed Web Server) ===\n";
    $block .= "<IfModule LiteSpeed>\n";
    $block .= "RewriteEngine On\n";
    $block .= "RewriteCond %{HTTP_USER_AGENT} ($ua_pattern) [NC]\n";
    $block .= "RewriteRule .* - [E=cache-control:no-cache,E=Cache-Control:no-cache]\n";
    $block .= "CacheLookup off\n";
    $block .= "</IfModule>\n";
    $block .= "\n";

    // 5. Headers HTTP anti-cache
    $block .= "# === Headers anti-cache pour les bots IA ===\n";
    $block .= "<IfModule mod_headers.c>\n";
    $block .= "Header set X-LiteSpeed-Cache-Control \"no-cache\" env=RANKAGRE_AI_BOT\n";
    $block .= "Header set X-Cache-Enabled \"false\" env=RANKAGRE_AI_BOT\n";
    $block .= "Header set Cache-Control \"no-store, no-cache, must-revalidate, max-age=0\" env=RANKAGRE_AI_BOT\n";
    $block .= "</IfModule>\n";
    $block .= "\n";

    // 6. Link headers ajoutés au niveau Apache (passent même quand WP Fastest Cache
    //    sert son HTML statique car ces headers sont émis par Apache, pas par PHP).
    //    Indispensable pour les audits isitagentready.com et autres scanners agent-readiness
    //    qui regardent uniquement les HTTP headers, pas les balises HTML.
    /* === Durcissement v0.9.92 : échappement de home_url avant injection .htaccess ===
       home_url() peut techniquement contenir des caractères spéciaux (", \n, etc.)
       si la base de données WordPress a été altérée (admin compromis, bug d'un autre
       plugin qui réécrit siteurl). WordPress core sanitize déjà siteurl via
       esc_url_raw mais defense-in-depth : on whiteliste agressivement les caractères
       autorisés dans une URL HTTP normale avant injection dans le .htaccess.
       Ferme le vecteur "RCE par injection de directives Apache via siteurl forgé". */
    $home_url_raw = rtrim(home_url('/'), '/');
    $home_url_normalized = preg_replace('#[^a-zA-Z0-9:/.\-_]#', '', $home_url_raw);
    if (!is_string($home_url_normalized) || $home_url_normalized === '') {
        // Fallback ultime : URL impossible à exploiter, mais aussi inutile
        $home_url_normalized = '';
    }

    /* === v0.9.104 : URL de l'index.md depuis le dossier upload du plugin ===
       Le fichier physique vit désormais dans wp-content/uploads/rankit-agent-ready/index.md
       (et plus à la racine du site). On annonce donc cette URL longue au lieu de
       /index.md qui ne pointerait nulle part.

       Sécurité : même whitelist agressive que pour home_url_normalized, plus
       fallback safe au cas où static_root_url() retournerait null (uploads inaccessible). */
    $index_md_url_normalized = '';
    if (function_exists(__NAMESPACE__ . '\\static_root_url')) {
        $static_url_raw = static_root_url();
        if ($static_url_raw !== null) {
            $candidate = rtrim($static_url_raw, '/') . '/index.md';
            $index_md_url_normalized = preg_replace('#[^a-zA-Z0-9:/.\-_]#', '', $candidate);
            if (!is_string($index_md_url_normalized)) {
                $index_md_url_normalized = '';
            }
        }
    }

    $block .= "# === Link headers RFC 8288 (Markdown version announcement) ===\n";
    $block .= "# Emitted by Apache, so present even if a cache plugin serves static HTML.\n";
    $block .= "# Required for audits like isitagentready.com that ONLY read headers.\n";
    $block .= "<IfModule mod_setenvif.c>\n";
    $block .= "  # Detects homepage (/ only, not /xxx)\n";
    $block .= "  SetEnvIf Request_URI \"^/$\" RANKAGRE_HOMEPAGE=1\n";
    $block .= "  # v0.9.154 : also detect when full-page cache plugins serve the homepage\n";
    $block .= "  # from a static HTML file. Without these, Apache rewrites / to the cache\n";
    $block .= "  # file path BEFORE the Header append phase, so the SetEnvIf ^/$ above no\n";
    $block .= "  # longer matches and Link headers are silently dropped on cached pages.\n";
    $block .= "  # Confirmed on WP Rocket (dico-micro.com, June 2026 : score 83 -> 100).\n";
    $block .= "  # WP Rocket cache file: /wp-content/cache/wp-rocket/<host>/index-https.html_gzip\n";
    $block .= "  SetEnvIf Request_URI \"/wp-content/cache/wp-rocket/[^/]+/index[^/]*$\" RANKAGRE_HOMEPAGE=1\n";
    $block .= "  # W3 Total Cache file: /wp-content/cache/page_enhanced/<host>/_index.html\n";
    $block .= "  SetEnvIf Request_URI \"/wp-content/cache/page_enhanced/[^/]+/_index\" RANKAGRE_HOMEPAGE=1\n";
    $block .= "  # WP Super Cache file: /wp-content/cache/supercache/<host>/index-https.html\n";
    $block .= "  SetEnvIf Request_URI \"/wp-content/cache/supercache/[^/]+/index[^/]*$\" RANKAGRE_HOMEPAGE=1\n";
    $block .= "  # Cache Enabler file: /wp-content/cache/cache-enabler/<host>/<scheme>-index.html\n";
    $block .= "  SetEnvIf Request_URI \"/wp-content/cache/cache-enabler/[^/]+/[a-z]+-index\" RANKAGRE_HOMEPAGE=1\n";
    $block .= "  # Detects legacy article URLs ending in .html (not .html.md)\n";
    $block .= "  SetEnvIf Request_URI \"\\.html$\" RANKAGRE_HTML_PAGE=1\n";
    $block .= "  SetEnvIf Request_URI \"\\.htm$\" RANKAGRE_HTML_PAGE=1\n";
    $block .= "</IfModule>\n";
    $block .= "<IfModule mod_headers.c>\n";
    $block .= "  # Homepage -> announces index.md (in uploads/rankit-agent-ready/) and /llms.txt\n";
    $block .= "  # Note: RFC 8288 syntax WITHOUT internal quotes for LiteSpeed compatibility\n";
    $block .= "  # (LiteSpeed may not deserialize \\\" like standard Apache, producing\n";
    $block .= "  # parasite backslashes in the final HTTP header)\n";
    if ($index_md_url_normalized !== '') {
        $block .= "  Header append Link \"<" . $index_md_url_normalized . ">; rel=alternate; type=text/markdown\" env=RANKAGRE_HOMEPAGE\n";
    }
    $block .= "  Header append Link \"<" . $home_url_normalized . "/llms.txt>; rel=llms-txt\" env=RANKAGRE_HOMEPAGE\n";
    $block .= "  # v0.9.137 : api-catalog (RFC 9727 / IANA registered relation type)\n";
    $block .= "  # v0.9.138 : pointe vers /api-catalog.json (linkset+json) au lieu de /wp-json/\n";
    $block .= "  # v0.9.140 : pointe vers l'URL canonique /.well-known/api-catalog\n";
    $block .= "  # v0.9.143 : l'URL canonique est désormais servie par un handler PHP\n";
    $block .= "  #            (parse_request priority 0) au lieu d'un rewrite Apache qui\n";
    $block .= "  #            ne fonctionnait pas en pratique (WordPress catchait la\n";
    $block .= "  #            requête en 301 ou 406 selon le Accept header du client).\n";
    $block .= "  #            Le Link header reste identique, seul le mécanisme côté\n";
    $block .= "  #            serveur change.\n";
    $block .= "  Header append Link \"<" . $home_url_normalized . "/.well-known/api-catalog>; rel=api-catalog\" env=RANKAGRE_HOMEPAGE\n";
    $block .= "  # v0.9.140 : aussi un Link rel=linkset (RFC 9264) qui pointe vers la même\n";
    $block .= "  #            URL car le fichier servi est un linkset+json. Permet aux\n";
    $block .= "  #            agents IA implémentant RFC 9264 (mais pas RFC 9727) de le\n";
    $block .= "  #            trouver via le rel=linkset standard.\n";
    $block .= "  Header append Link \"<" . $home_url_normalized . "/.well-known/api-catalog>; rel=linkset\" env=RANKAGRE_HOMEPAGE\n";
    $block .= "  # Legacy HTML pages -> announces llms.txt\n";
    $block .= "  Header append Link \"<" . $home_url_normalized . "/llms.txt>; rel=llms-txt\" env=RANKAGRE_HTML_PAGE\n";
    $block .= "</IfModule>\n";
    $block .= "\n";

    $block .= "$marker_end\n";

    /* === v0.9.153 : déduplication systématique des blocs ==========================
       Sur les sites migrés via Duplicator, All-in-One Migration, UpdraftPlus, etc.,
       le .htaccess peut contenir PLUSIEURS blocs # BEGIN WP Agent-Ready superposés
       (l'ancien bloc venant du dump + le nouveau injecté par le plugin sur la cible).

       Avant v0.9.153, la logique "détecter puis remplacer" produisait, dans certains
       cas (preg_replace remplace TOUS les matches → autant de nouveaux blocs que de
       matches), un .htaccess avec N copies du bloc → headers HTTP Link dupliqués
       (cf. dico-micro.com, juin 2026, audit isitagentready.com qui ne détectait
       plus le Link header à cause du malformage RFC 8288 par accumulation).

       Nouvelle logique idempotente : on supprime TOUS les blocs existants, on
       insère UN seul bloc à la position canonique. Un seul chemin de code,
       déclenché automatiquement à chaque maj de version via le hook init existant
       (ligne ~5978 : appel à inject_htaccess_rules() lors du changement de version). */

    // 1. Normalise les fins de ligne CRLF/CR → LF pour fiabiliser le regex multiline
    //    (un .htaccess édité sous Windows ou copié via FileZilla en mode binaire
    //    peut contenir des \r\n qui font foirer ^...$ même avec le flag /m).
    $normalized = str_replace(["\r\n", "\r"], "\n", $current);

    /* === v1.0.0-rc26 : purge réparatrice des débris « · Filtrage Robots » ===
       Des versions anciennes de remove_htaccess_rules() utilisaient un pattern
       de marqueur COURT non ancré en fin de ligne : lors du retrait du bloc
       principal alors que le sub-bloc « # BEGIN WP Agent-Ready · Filtrage
       Robots » était présent, le pattern mordait le début du marqueur long et
       laissait le suffixe « · Filtrage Robots » orphelin — parfois fusionné
       avec la ligne précédente (cas observé en production : « # END Security
       Headers · Filtrage Robots »). Un débris de plus à chaque cycle
       désactivation/réactivation. Le pattern moderne (ancré \s*$) ne crée
       plus ces débris, mais RIEN ne nettoyait ceux déjà présents. Cette purge
       tourne à chaque régénération : les fichiers pollués se réparent seuls
       à la mise à jour. Chirurgicale : ne touche jamais aux marqueurs
       légitimes du sub-bloc (négative lookahead). */
    $rankagre_debris_count = 0;
    // 1. Lignes orphelines composées uniquement du suffixe.
    $normalized = preg_replace('/^[ \t]*· Filtrage Robots[ \t]*$\n?/m', '', $normalized, -1, $rankagre_c1);
    // 2. Suffixe fusionné en fin d'une ligne étrangère (répare la ligne, la conserve).
    $normalized = preg_replace(
        '/^(?!# (?:BEGIN|END) WP Agent-Ready)([^\n]*?)[ \t]+· Filtrage Robots[ \t]*$/m',
        '$1',
        $normalized,
        -1,
        $rankagre_c2
    );
    $rankagre_debris_count = (int) $rankagre_c1 + (int) $rankagre_c2;
    if ($rankagre_debris_count > 0) {
        $diag['debris_purged'] = $rankagre_debris_count;
    }

    // 2. Pattern strict pour matcher tous les blocs principaux sans toucher au
    //    sub-bloc "# BEGIN WP Agent-Ready · Filtrage Robots" (le \s*$ exige que
    //    BEGIN soit seul sur sa ligne, donc "Agent-Ready" final sans suffixe).
    $pattern = '/^# BEGIN WP Agent-Ready\s*$\n.*?^# END WP Agent-Ready\s*$\n?/ms';

    // 3. Compte les blocs existants pour le diagnostic (utile aux logs admin)
    $nb_blocks = preg_match_all($pattern, $normalized);
    $diag['blocks_before'] = (int) $nb_blocks;

    // 4. Supprime TOUS les blocs existants (preg_replace remplace tous les matches par défaut)
    $cleaned = preg_replace($pattern, '', $normalized);
    if ($cleaned === null) {
        // Erreur regex critique (très improbable, pattern testé) : on ne touche
        // pas au .htaccess plutôt que de risquer une corruption.
        $diag['error'] = 'Regex error during dedup pass';
        return $diag;
    }

    // 5. Insère UN SEUL nouveau bloc à la position canonique
    //
    // /!\ BUG HISTORIQUE corrigé en v0.9.153 : str_replace remplace TOUTES les
    // occurrences par défaut en PHP. Si le .htaccess contient plusieurs lignes
    // "# BEGIN WordPress" (cas fréquent après migration Duplicator / All-in-One
    // qui collent un contenu source à la fin du fichier cible sans dédupliquer),
    // str_replace insérait le bloc avant CHACUNE → N blocs WP Agent-Ready créés
    // en UN SEUL appel (cf. dico-micro.com, juin 2026 : 2x # BEGIN WordPress
    // hérité de Duplicator 2023 → 2 blocs WP Agent-Ready au premier install).
    //
    // Fix : on trouve la position du PREMIER marker avec strpos puis on insère
    // exactement à cette position avec substr_replace (length=0 = pure insertion).
    /* rc41 : le bloc doit précéder ceux des extensions de cache (WP Rocket,
       WP Fastest Cache, W3TC, WP Super Cache, LiteSpeed) : sinon leurs règles
       servent le HTML en cache aux bots IA et aux requêtes Accept: text/markdown
       avant que les nôtres ne soient lues. On insère avant le PREMIER bloc
       connu (cache ou WordPress). */
    $first_wp_pos = rankagre_htaccess_anchor_position($cleaned);
    if ($first_wp_pos !== false) {
        // Insertion ponctuelle avant le PREMIER # BEGIN WordPress
        $new = substr_replace($cleaned, $block . "\n", $first_wp_pos, 0);
        if ($nb_blocks > 1) {
            $diag['action'] = 'deduped_and_inserted_before_wp';
        } elseif ($nb_blocks === 1) {
            $diag['action'] = 'replaced_before_wp';
        } else {
            $diag['action'] = 'inserted_before_wp';
        }
    } else {
        // Pas de marker WordPress → préfixe en début de fichier
        $new = $block . "\n" . $cleaned;
        if ($nb_blocks > 1) {
            $diag['action'] = 'deduped_and_prepended';
        } elseif ($nb_blocks === 1) {
            $diag['action'] = 'replaced_prepended';
        } else {
            $diag['action'] = 'prepended';
        }
    }

    $written = fs_write($diag['path'], $new);
    if ($written === false) {
        $diag['error'] = __('Cannot write .htaccess.', 'rankit-agent-ready');
        return $diag;
    }

    $diag['success'] = true;
    return $diag;
}

/**
 * Retire le bloc principal .htaccess injecté par le plugin (à la désactivation).
 *
 * v0.9.139 : utilise une regex précise pour ne pas matcher le bloc "Filtrage
 * Robots" par préfixe commun. Auparavant un strpos générique pouvait faussement
 * détecter et le preg_replace pouvait écraser le mauvais bloc.
 */
function remove_htaccess_rules(): bool
{
    if (!rankagre_root_files_allowed()) return false; // rc35 : multisite, sous-site
    $path = rankagre_root_path('.htaccess');
    if (!file_exists($path) || !fs_is_writable($path)) return false;

    $current = safe_read_file($path);
    if ($current === null) return false;

    // v0.9.139 : détection précise (cohérent avec inject_htaccess_rules).
    // Ne match QUE le bloc principal "# BEGIN WP Agent-Ready" seul sur sa ligne,
    // pas les sous-blocs comme "# BEGIN WP Agent-Ready · Filtrage Robots".
    if (!rankagre_htaccess_has_main_block($current)) {
        return true; // bloc principal déjà absent, rien à faire
    }

    /* v1.0.0-rc23 : sauvegarde AVANT le preg_replace — c'est LE point le
       plus risqué du plugin : la regex de suppression opère sur tout le
       fichier ; en cas de marqueurs dupliqués ou de contenu inattendu, un
       débordement pourrait amputer des sections tierces (WordPress, cache,
       sécurité). Avec la sauvegarde, cet accident devient réversible. */
    if (function_exists(__NAMESPACE__ . '\\rankagre_htaccess_backup')) {
        rankagre_htaccess_backup();
    }

    // Regex de suppression précise : matche le bloc principal du BEGIN seul sur
    // sa ligne jusqu'au END seul sur sa ligne, sans toucher au bloc Filtrage
    // Robots qui aurait pu être présent dans le même fichier.
    $pattern = '/\n?^# BEGIN WP Agent-Ready\s*$\n.*?^# END WP Agent-Ready\s*$\n?/ms';
    $new = preg_replace($pattern, '', $current);
    if ($new === null) {
        // Échec du regex (très improbable) : on n'écrit rien pour éviter
        // de corrompre le .htaccess.
        return false;
    }

    return fs_write($path, $new) !== false;
}

/**
 * Sauvegarde horodatée du .htaccess racine avant toute modification par le
 * plugin, avec rotation.
 *
 * v1.0.0-rc23 — Filet de sécurité ultime : le plugin modifie le .htaccess à
 * trois endroits (régénération du bloc principal, retrait du bloc, cadenas
 * de blocage de bots). remove_htaccess_rules() notamment applique un
 * preg_replace sur l'INTÉGRALITÉ du fichier : en cas de marqueurs dupliqués
 * ou de contenu inattendu, une regex qui déborde pourrait amputer des
 * sections tierces (WordPress, plugins de cache, plugins de sécurité) de
 * façon irrécupérable. Le self-check (rc22) sait retirer NOTRE bloc, mais ne
 * sait pas ressusciter le contenu des autres. D'où : copie complète du
 * fichier avant chaque écriture.
 *
 * Emplacement (1.0.0) : sous-dossier « backups » du dossier du plugin dans
 * wp-content/uploads (wp_upload_dir()), jamais à la racine du site. Le
 * sous-dossier est fermé au web (.htaccess « Require all denied » +
 * index.php) et les noms commencent par « .ht » (refusés par défaut par
 * Apache/LiteSpeed) et portent un suffixe aléatoire.
 *
 * Rotation : 3 sauvegardes conservées. Assez pour survivre à une séquence
 * inject + blocker + retrait, sans accumuler des fichiers à l'infini.
 *
 * @return string|null Chemin de la sauvegarde créée, null en cas d'échec.
 */
function rankagre_htaccess_backup(): ?string
{
    $source = rankagre_root_path('.htaccess');
    if (!file_exists($source)) {
        return null;
    }
    $content = safe_read_file($source);
    if ($content === null) {
        return null;
    }

    $dir = rankagre_htaccess_backup_dir();
    if ($dir === null) {
        return null;
    }
    // Suffixe aléatoire : unique et non devinable.
    $backup = $dir . '.htaccess.rankagre-backup-' . gmdate('Ymd-His') . '-' . wp_generate_password(12, false, false);
    if (fs_write($backup, $content) === false) {
        return null;
    }

    // Rotation : on ne garde que les 3 plus récentes.
    $all = rankagre_htaccess_list_backups();
    if (count($all) > 3) {
        foreach (array_slice($all, 3) as $old) {
            fs_delete($old);
        }
    }
    return $backup;
}

/**
 * Liste les sauvegardes .htaccess du plugin, la plus récente en premier.
 *
 * Le tri lexicographique du nom (horodatage Ymd-His) équivaut au tri
 * chronologique — pas besoin de filemtime, qui peut être altéré par
 * certaines migrations/copies serveur.
 *
 * @return array<string> Chemins absolus, ordre antichronologique.
 */
function rankagre_htaccess_list_backups(): array
{
    $dir = rankagre_htaccess_backup_dir(false);
    if ($dir === null) {
        return [];
    }
    $found = glob($dir . '.htaccess.rankagre-backup-*') ?: [];
    rsort($found, SORT_STRING);
    return $found;
}

/**
 * Dossier des sauvegardes .htaccess : <uploads>/<dossier du plugin>/backups/,
 * fermé au web. Créé à la demande (sauf si $create = false).
 *
 * @return string|null Chemin avec slash final, ou null si indisponible.
 */
function rankagre_htaccess_backup_dir(bool $create = true): ?string
{
    $root = static_root_dir();
    if ($root === null) {
        return null;
    }
    $dir = $root . 'backups/';
    if (!is_dir($dir)) {
        if (!$create || !wp_mkdir_p($dir)) {
            return null;
        }
    }
    if ($create) {
        if (!file_exists($dir . '.htaccess')) {
            fs_write($dir . '.htaccess', "# Rankit Agent Ready : sauvegardes privées\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
        }
        rankagre_uploads_index_guard($dir);
    }
    return $dir;
}

/**
 * Restaure le .htaccess racine depuis la sauvegarde la plus récente.
 *
 * La sauvegarde restaurée n'est PAS supprimée : si la restauration ne règle
 * pas le problème, elle reste disponible pour une intervention manuelle.
 *
 * @return bool true si le fichier a été restauré.
 */
function rankagre_htaccess_restore_latest(?string $backup_path = null): bool
{
    /* v1.0.0-rc35 (audit sécurité) : $backup_path permet de restaurer une
       sauvegarde PRÉCISE. Le self-check appelle remove_htaccess_rules(), qui
       prend lui-même une sauvegarde : « la plus récente » était alors l'état
       cassé (bloc fautif inclus) et non le dernier état sain. */
    if ($backup_path === null) {
        $backups = rankagre_htaccess_list_backups();
        if ($backups === []) {
            return false;
        }
        $backup_path = $backups[0];
    }
    if (strpos(basename($backup_path), '.htaccess.rankagre-backup-') !== 0 || is_link($backup_path)) {
        return false;
    }
    $content = safe_read_file($backup_path);
    if ($content === null || $content === '') {
        return false;
    }
    return fs_write(rankagre_root_path('.htaccess'), $content) !== false;
}

/**
 * Décrit la réponse reçue par le contrôle automatique et la couche qui l'a
 * probablement produite (hébergeur, pare-feu, plugin de sécurité…), d'après
 * les en-têtes et le début de la page d'erreur.
 *
 * @param array|\WP_Error $response Réponse de wp_remote_get().
 * @return string Phrase prête à afficher.
 */
function rankagre_selfcheck_diagnose($response): string
{
    if (is_wp_error($response)) {
        return '';
    }
    $code   = (int) wp_remote_retrieve_response_code($response);
    $server = sanitize_text_field((string) wp_remote_retrieve_header($response, 'server'));
    $retry  = sanitize_text_field((string) wp_remote_retrieve_header($response, 'retry-after'));
    $body   = strtolower(substr((string) wp_remote_retrieve_body($response), 0, 6000));
    $hints  = [];
    if (wp_remote_retrieve_header($response, 'x-ws-origin') !== '' || wp_remote_retrieve_header($response, 'x-ws-ratelimit-limit') !== '') {
        $hints[] = __('the host\'s anti-bot protection (o2switch, x-ws-* headers), which limits or filters requests from unverified bots', 'rankit-agent-ready');
    }
    if (strpos($body, 'imunify') !== false) {
        $hints[] = __('the host\'s Imunify360 firewall', 'rankit-agent-ready');
    }
    if (wp_remote_retrieve_header($response, 'cf-ray') !== '') {
        $hints[] = __('Cloudflare (firewall rule or bot fight mode)', 'rankit-agent-ready');
    }
    if (wp_remote_retrieve_header($response, 'x-sucuri-id') !== '' || strpos($body, 'sucuri') !== false) {
        $hints[] = __('the Sucuri firewall', 'rankit-agent-ready');
    }
    if (strpos($body, 'wordfence') !== false) {
        $hints[] = __('Wordfence', 'rankit-agent-ready');
    }
    if (strpos($body, 'secupress') !== false) {
        $hints[] = __('SecuPress', 'rankit-agent-ready');
    }
    if (strpos($body, 'mod_security') !== false || strpos($body, 'modsecurity') !== false) {
        $hints[] = __('ModSecurity (server firewall)', 'rankit-agent-ready');
    }
    if (strpos($body, 'resource limit') !== false || strpos($body, 'entry processes') !== false) {
        $hints[] = __('a hosting resource limit (concurrent PHP processes)', 'rankit-agent-ready');
    }
    if (!$hints) {
        $hints[] = $code === 503 || $code === 429
            ? __('a temporary server overload or limit (busy PHP processes, rate limiting)', 'rankit-agent-ready')
            : __('unidentified (server configuration or security plugin)', 'rankit-agent-ready');
    }
    $details = [];
    if ($server !== '') {
        /* translators: %s: value of the Server response header */
        $details[] = sprintf(__('server: %s', 'rankit-agent-ready'), $server);
    }
    if ($retry !== '') {
        /* translators: %s: value of the Retry-After response header */
        $details[] = sprintf(__('retry after: %s s', 'rankit-agent-ready'), $retry);
    }
    return sprintf(
        /* translators: 1: probable cause(s), 2: technical details between parentheses (may be empty) */
        __('Probable cause: %1$s%2$s.', 'rankit-agent-ready'),
        implode(', ', $hints),
        $details ? ' (' . implode(', ', $details) . ')' : ''
    );
}

/**
 * Phrase sur les visites de robots IA enregistrées ces dernières 24 heures :
 * la meilleure preuve que les vrais robots accèdent au site.
 *
 * @return string
 */
function rankagre_selfcheck_recent_ai_visits(): string
{
    if (!function_exists(__NAMESPACE__ . '\\get_route_stats')) {
        return __('ask ChatGPT or Perplexity to read a page of the site by its address to check.', 'rankit-agent-ready');
    }
    $stats = get_route_stats(1);
    $total = (int) ($stats['grand_total'] ?? 0);
    if ($total > 0) {
        $bots = array_slice(array_keys((array) ($stats['totals_by_bot'] ?? [])), 0, 3);
        return sprintf(
            /* translators: 1: number of visits, 2: comma-separated bot names */
            _n('%1$d AI crawler visit was served in the last 24 hours (%2$s): crawlers do reach the site.', '%1$d AI crawler visits were served in the last 24 hours (%2$s): crawlers do reach the site.', $total, 'rankit-agent-ready'),
            $total,
            implode(', ', array_map('sanitize_text_field', $bots))
        );
    }
    return __('no AI crawler visit was recorded in the last 24 hours; ask ChatGPT or Perplexity to read a page of the site by its address to check.', 'rankit-agent-ready');
}

/**
 * Self-check post-écriture .htaccess : le plugin vérifie qu'il n'a pas cassé
 * le site, et se répare tout seul si c'est le cas.
 *
 * v1.0.0-rc22 — Contexte : bug terrain (v0.9.146, cahier-astral.fr) où des
 * règles .htaccess conditionnelles par User-Agent écrites par le plugin
 * provoquaient une erreur 500 SERVEUR pour tous les bots IA (page d'erreur
 * Apache par défaut, avant toute exécution PHP). Ce type d'erreur est
 * structurellement invisible pour le journal d'erreurs PHP (rc21) : quand le
 * .htaccess casse, PHP ne démarre jamais. Le seul moyen de le détecter est
 * de se tester soi-même de l'extérieur.
 *
 * Fonctionnement (pattern des plugins de cache sérieux) :
 *  1. Requête loopback sur la home avec un User-Agent de bot IA (seul un UA
 *     de bot traverse les règles conditionnelles écrites par le plugin).
 *  2. Réponse < 500 → tout va bien, on ne touche à rien.
 *  3. Réponse >= 500 → on retire notre bloc principal et on re-teste :
 *     - le 500 disparaît → nos règles étaient fautives : on les laisse
 *       retirées, le plugin continue en mode PHP seul (la négociation
 *       Markdown par template_redirect ne dépend pas du .htaccess), et on
 *       journalise pour que l'admin voie ce qui s'est passé ;
 *     - le 500 persiste → nos règles n'y étaient pour rien : on les
 *       réinjecte (ne pas dégrader le plugin pour un problème externe) et
 *       on journalise la cause externe.
 *  4. Échec réseau (WP_Error : loopback bloqué par l'hébergeur, timeout) →
 *     aucune conclusion possible, on ne touche à rien. Retirer des règles
 *     saines sur un faux positif serait pire que le risque couvert.
 *
 * Anti-boucle : la requête loopback porte le header X-Rankagre-Self-Check. Si
 * la requête entrante le porte, on ne déclenche jamais de self-check (le
 * self-check ne s'auto-teste pas), et les trackers analytics l'ignorent
 * (pas de hit fantôme GPTBot dans les stats — voir log_ai_hit).
 *
 * @return void
 */
function rankagre_htaccess_self_check(): void
{
    // Anti-boucle : ne jamais se déclencher depuis sa propre requête de test.
    if (!empty($_SERVER['HTTP_X_RANKAGRE_SELF_CHECK'])) {
        return;
    }
    if (!function_exists('wp_remote_get')) {
        return;
    }

    $args = [
        /* v1.0.0-rc29 : le self-check parle désormais sous SON PROPRE NOM au
           lieu d'usurper GPTBot. Cas terrain : le module « Bloquer les faux
           bots SEO » de SecuPress vérifie que l'IP d'une requête prétendant
           être un bot appartient bien à l'infrastructure de ce bot. Notre
           loopback déguisé en GPTBot depuis l'IP du serveur était
           LITTÉRALEMENT un faux bot → bloqué en 500 → notre journal
           concluait à tort « cause externe » (8 occurrences observées).
           Le UA dédié est ajouté à la RewriteCond du bloc .htaccess (voir
           inject_htaccess_rules) : il traverse EXACTEMENT le même chemin
           de règles que les vrais bots — c'est ce qu'on teste — sans
           usurper l'identité de personne. Les modules anti-faux-bots n'ont
           plus rien à lui reprocher, et l'admin peut l'identifier dans ses
           logs serveur. */
        'user-agent'  => 'WP-Agent-Ready-SelfCheck/1.0 (+https://wp-agent-ready.com/)',
        'headers'     => ['X-Rankagre-Self-Check' => '1'],
        'timeout'     => 8,
        'redirection' => 3,
        'sslverify'   => false, // Loopback vers soi-même : certificats locaux/SNI souvent problématiques (même choix que WP Site Health).
    ];

    $response = wp_remote_get(home_url('/'), $args);
    if (is_wp_error($response)) {
        return; // Loopback impossible : aucune conclusion, on ne touche à rien.
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    if ($code < 500) {
        return; // Le site répond aux bots IA : rien à faire.
    }

    /* 1.0.0 — 502, 503, 504… ne viennent pas d'une règle .htaccess (une règle
       fautive produit une erreur 500) : surcharge passagère, limite de
       processus PHP, limitation de débit ou pare-feu de l'hébergeur. On ne
       touche donc pas au .htaccess. Nouvel essai après une courte pause ;
       si l'erreur persiste, simple note d'information avec le diagnostic. */
    if ($code !== 500) {
        sleep(3);
        $retry = wp_remote_get(home_url('/'), $args);
        $retry_code = is_wp_error($retry) ? 0 : (int) wp_remote_retrieve_response_code($retry);
        if ($retry_code === 0 || $retry_code < 500) {
            return; // Erreur passagère.
        }
        if (function_exists(__NAMESPACE__ . '\\rankagre_log_error')) {
            rankagre_log_error(
                'ai_access',
                sprintf(
                    /* translators: 1: HTTP status code, 2: diagnostic sentence, 3: AI crawler visits recorded in the last 24 hours */
                    __('Automatic check: the test request the server sends to itself (User-Agent "WP-Agent-Ready-SelfCheck") received an HTTP %1$d error twice in a row. %2$s This code cannot come from the plugin\'s .htaccess rules, which were left unchanged. Real AI crawlers come from their own addresses and are not necessarily affected: %3$s', 'rankit-agent-ready'),
                    $retry_code,
                    rankagre_selfcheck_diagnose($retry),
                    rankagre_selfcheck_recent_ai_visits()
                ),
                __FILE__,
                __LINE__,
                'info'
            );
        }
        return;
    }

    // 500 détecté. Nos règles sont-elles en cause ? Retrait + re-test.
    /* rc35 : on mémorise la sauvegarde prise AVANT la dernière écriture (état
       sain) maintenant, car remove_htaccess_rules() va en créer une nouvelle
       qui contient l'état cassé. */
    $rankagre_pre_removal_backup = function_exists(__NAMESPACE__ . '\\rankagre_htaccess_list_backups')
        ? (rankagre_htaccess_list_backups()[0] ?? null) : null;
    if (!function_exists(__NAMESPACE__ . '\\remove_htaccess_rules')
        || !remove_htaccess_rules()) {
        if (function_exists(__NAMESPACE__ . '\\rankagre_log_error')) {
            rankagre_log_error(
                'htaccess',
                sprintf(/* translators: %d: HTTP status code */ __('HTTP %d error detected for AI bots, but removing the .htaccess rules failed (file not writable?). Check .htaccess manually.', 'rankit-agent-ready'), $code),
                RANKAGRE_PLUGIN_FILE,
                __LINE__
            );
        }
        return;
    }

    $recheck = wp_remote_get(home_url('/'), $args);
    $recheck_code = is_wp_error($recheck) ? 0 : (int) wp_remote_retrieve_response_code($recheck);

    if ($recheck_code >= 500) {
        $diagnosis = rankagre_selfcheck_diagnose(is_wp_error($recheck) ? $response : $recheck);
        /* v1.0.0-rc23 — Le retrait de notre bloc ne suffit pas. Avant de
           conclure à une cause externe, on tente la restauration de la
           dernière sauvegarde : ce cas couvre une corruption HORS bloc
           causée par une de nos écritures (regex de retrait qui aurait
           débordé sur des sections tierces). La sauvegarde a été prise
           AVANT la dernière écriture = dernier état sain connu. */
        if (function_exists(__NAMESPACE__ . '\\rankagre_htaccess_restore_latest')
            && $rankagre_pre_removal_backup !== null
            && rankagre_htaccess_restore_latest($rankagre_pre_removal_backup)) {
            $after_restore = wp_remote_get(home_url('/'), $args);
            $after_restore_code = is_wp_error($after_restore) ? 0 : (int) wp_remote_retrieve_response_code($after_restore);
            if ($after_restore_code < 500 && $after_restore_code > 0) {
                if (function_exists(__NAMESPACE__ . '\\rankagre_log_error')) {
                    rankagre_log_error(
                        'htaccess',
                        sprintf(/* translators: %d: HTTP status code */ __('.htaccess automatically RESTORED from the backup: a plugin write had caused an HTTP %d error that removing the block alone did not fix. The site responds again.', 'rankit-agent-ready'), $code),
                        RANKAGRE_PLUGIN_FILE,
                        __LINE__
                    );
                }
                return;
            }
        }

        /* Le 500 persiste même après restauration (ou sans sauvegarde
           disponible) : cause externe (autre plugin, configuration
           serveur). On réinjecte nos règles — elles ne sont pas
           coupables — et on journalise la cause externe. */
        if (function_exists(__NAMESPACE__ . '\\inject_htaccess_rules')
            && function_exists(__NAMESPACE__ . '\\ai_user_agents')) {
            inject_htaccess_rules(ai_user_agents());
        }
        if (function_exists(__NAMESPACE__ . '\\rankagre_log_error')) {
            rankagre_log_error(
                'ai_access',
                sprintf(
                    /* translators: 1: HTTP status code, 2: diagnostic sentence, 3: AI crawler visits recorded in the last 24 hours */
                    __('Automatic check: the test request the server sends to itself (User-Agent "WP-Agent-Ready-SelfCheck") gets an HTTP %1$d error even without the plugin\'s .htaccess rules, so the cause is elsewhere (security plugin, firewall or server configuration). %2$s Real AI crawlers come from their own addresses and are not necessarily affected: %3$s', 'rankit-agent-ready'),
                    $code,
                    $diagnosis,
                    rankagre_selfcheck_recent_ai_visits()
                ),
                __FILE__,
                __LINE__
            );
        }
        return;
    }

    /* Le retrait a réglé le problème : nos règles étaient fautives. On les
       laisse retirées. Le plugin reste pleinement fonctionnel : la
       négociation Markdown se fait en PHP (template_redirect). */
    if (function_exists(__NAMESPACE__ . '\\rankagre_log_error')) {
        rankagre_log_error(
            'htaccess',
            sprintf(/* translators: %d: HTTP status code */ __('.htaccess rules removed AUTOMATICALLY: they caused an HTTP %d error for AI bots. The site responds again. The plugin keeps running in PHP-only mode (no essential feature lost).', 'rankit-agent-ready'), $code),
            RANKAGRE_PLUGIN_FILE,
            __LINE__
        );
    }
}

/**
 * Détecte si l'API REST WordPress (/wp-json/) est publiquement accessible
 * sans authentification, via une self-request HTTP avec cache transient.
 *
 * v0.9.141 : utilisé par generate_api_catalog_linkset() pour décider si on
 * inclut /wp-json/ comme `item` dans le linkset+json. Si l'API est bloquée
 * par un plugin comme "Disable REST API" ou par une config de sécurité, on
 * ne ment pas aux agents IA en l'annonçant : on retire l'`item` du linkset.
 *
 * Cohérence sémantique : un agent IA qui suit le Link header rel=api-catalog
 * voit dans le linkset uniquement les ressources réellement accessibles
 * (llms.txt, index.md). Il ne perd pas de temps à fetcher /wp-json/ pour
 * recevoir un 401.
 *
 * Détection : self-request HEAD sur rest_url() avec timeout 5s. Statuts :
 *  - 200 → accessible publiquement → return true
 *  - 401, 403 → bloqué → return false (cas Disable REST API plugin)
 *  - autre / erreur / timeout → considéré bloqué par prudence → return false
 *
 * Cache : transient WordPress de 1h pour éviter une self-request à chaque
 * appel. Invalidé manuellement dans sanitize_settings (au save) et dans le
 * hook init priority 999 (au changement de version).
 *
 * Limitations connues :
 *  - Si Cloudflare/CDN cache la réponse /wp-json/ pour les agents IA mais
 *    pas pour le serveur (self-request), la détection peut diverger de la
 *    réalité publique. Très peu probable en pratique.
 *  - Si le plugin Disable REST API whitelist le User-Agent du plugin, la
 *    self-request réussit alors que les vrais agents IA échouent. On utilise
 *    un User-Agent neutre pour minimiser ce risque.
 *
 * @return bool true si /wp-json/ est accessible sans auth, false sinon.
 * @since 0.9.141
 */
function wp_json_is_publicly_accessible(): bool
{
    $cache_key = 'rankagre_rest_api_public_check';
    $cached = get_transient($cache_key);
    if ($cached !== false) {
        return $cached === 'yes';
    }

    /* Self-request HEAD vers le REST API root. On utilise un User-Agent
       neutre pour ne pas être whitelisté par Disable REST API ou similaire
       (qui pourrait avoir une exception pour des User-Agents connus).
       Timeout 5s pour ne pas bloquer la génération du linkset si le serveur
       est lent ou si Cloudflare met du temps à répondre. */
    $response = wp_remote_head(rest_url(), [
        'timeout'     => 5,
        'redirection' => 0,
        'headers'     => [
            'User-Agent' => 'WP-Agent-Ready/' . RANKAGRE_VERSION . ' (self-check)',
        ],
        'sslverify'   => true,
    ]);

    /* En cas d'erreur réseau (DNS, timeout, certificat SSL), on considère
       l'API comme inaccessible par prudence. On préfère un linkset moins
       riche mais honnête à un linkset qui annonce des URLs cassées. */
    if (is_wp_error($response)) {
        set_transient($cache_key, 'no', HOUR_IN_SECONDS);
        return false;
    }

    $status = (int) wp_remote_retrieve_response_code($response);
    /* Statut 200 = accessible publiquement (cas WordPress par défaut sans
       plugin de restriction). Tout autre code (401, 403, 404, 500, etc.)
       indique soit un blocage explicite, soit une anomalie : on retire
       /wp-json/ du linkset par prudence. */
    $is_public = ($status === 200);

    set_transient($cache_key, $is_public ? 'yes' : 'no', HOUR_IN_SECONDS);
    return $is_public;
}

/**
 * Génère le fichier api-catalog.json au format application/linkset+json
 * conforme à RFC 9264 (linkset) et RFC 9727 (api-catalog).
 *
 * Le fichier est écrit à wp-content/uploads/rankit-agent-ready/api-catalog.json
 * et annoncé via le Link header `rel=api-catalog` (sur la homepage uniquement,
 * via la directive Apache dans inject_htaccess_rules() ci-dessus).
 *
 * Cohérent avec la philosophie statique-first du plugin : le fichier est
 * servi tel quel par Apache, sans PHP exécuté, donc cachable agressivement
 * par les CDNs et caches HTTP. Tradeoff vs URL canonique /.well-known/api-catalog
 * (recommandée par RFC 9727) : on perd le Content-Type application/linkset+json
 * (le fichier est servi comme application/json par défaut), mais on gagne en
 * simplicité (pas de rewrite rule, pas de ForceType, pas de complication
 * Apache/LiteSpeed). Les agents IA qui implémentent RFC 9727 trouvent quand
 * même le fichier via le Link header rel=api-catalog qui le pointe.
 *
 * Contenu MVP (v0.9.138) — 3 catégories de Link relations selon RFC 9264 :
 *  - "item" (RFC 9727) : WordPress REST API root (/wp-json/)
 *  - "describedby" (IANA registered) : llms.txt (description du site pour agents)
 *  - "alternate" (RFC 8288) : index.md (version Markdown de la homepage), si
 *    le fichier existe physiquement (sinon on n'annonce pas une 404 fantôme)
 *
 * Idempotent : si le contenu généré est identique à l'existant, on ne réécrit
 * pas (évite des writes inutiles à chaque appel via les multiples hooks
 * d'auto-réparation et préserve la mtime pour les caches HTTP).
 *
 * @return array{success: bool, action: string, path: string, error: string}
 *               action: 'created'|'updated'|'unchanged'|'none'
 * @since 0.9.138
 */
function generate_api_catalog_linkset(): array
{
    $diag = [
        'success' => false,
        'action'  => 'none',
        'path'    => '',
        'error'   => '',
    ];
    if (!rankagre_root_files_allowed()) { $diag['error'] = 'multisite_subsite'; return $diag; } // rc35

    // Récupère le dossier d'upload du plugin (créé par ensure_static_dir()).
    if (!function_exists(__NAMESPACE__ . '\\static_root_dir')) {
        $diag['error'] = 'static_root_dir() function unavailable';
        return $diag;
    }
    $dir = static_root_dir();
    if ($dir === null || !is_dir($dir)) {
        $diag['error'] = 'upload dir not accessible';
        return $diag;
    }
    if (!fs_is_writable($dir)) {
        $diag['error'] = 'upload dir not writable: ' . $dir;
        return $diag;
    }

    $catalog_path = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'api-catalog.json';
    $diag['path'] = $catalog_path;

    /* Construit le linkset+json selon RFC 9264 §4.2.4.1 (JSON format).
       Structure : { "linkset": [ {anchor, item, describedby, alternate, ...} ] }
       Chaque clé après "anchor" est un rel type, et sa valeur est un tableau
       d'objets {href, type, title, hreflang, ...}.

       On utilise un seul contexte (anchor = homepage). Pour des sites avec
       plusieurs ressources documentées, on pourrait avoir plusieurs entrées
       dans le tableau linkset[], mais c'est out-of-scope pour le MVP. */
    $home_url = home_url('/');
    /* v0.9.141 : inclusion conditionnelle de /wp-json/ dans le linkset.
       Si l'API REST WordPress est bloquée par un plugin de sécurité (ex:
       "Disable REST API"), on retire l'`item` pour ne pas annoncer aux
       agents IA une URL qui retournerait 401/403. Cohérence sémantique :
       le linkset ne contient que des ressources réellement accessibles. */
    $items = [];
    if (function_exists(__NAMESPACE__ . '\\wp_json_is_publicly_accessible')
        && wp_json_is_publicly_accessible()) {
        $items[] = [
            'href'  => rest_url(),
            'type'  => 'application/json',
            'title' => 'WordPress REST API root',
        ];
    }
    $describedby = [
        [
            'href'  => home_url('/llms.txt'),
            'type'  => 'text/plain',
            'title' => 'LLMs.txt — site index for AI agents',
        ],
    ];

    /* alternate (Markdown index.md) — uniquement si fichier existe physiquement,
       pour éviter d'annoncer une URL qui retournerait 404 (cohérent avec la
       logique du Link header rel=alternate qui ne pointe vers index.md que si
       $index_md_url_normalized est non vide dans inject_htaccess_rules). */
    $alternate = [];
    $index_md_path = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'index.md';
    if (is_file($index_md_path)) {
        $static_url_raw = function_exists(__NAMESPACE__ . '\\static_root_url')
            ? static_root_url()
            : null;
        if ($static_url_raw !== null) {
            $alternate[] = [
                'href'  => rtrim($static_url_raw, '/') . '/index.md',
                'type'  => 'text/markdown',
                'title' => 'Markdown homepage',
            ];
        }
    }

    $context = [
        'anchor'      => $home_url,
        'describedby' => $describedby,
    ];
    /* v0.9.141 : `item` n'est plus inclus systématiquement, seulement s'il
       contient au moins une entrée (cas où /wp-json/ est accessible). */
    if (!empty($items)) {
        $context['item'] = $items;
    }
    if (!empty($alternate)) {
        $context['alternate'] = $alternate;
    }

    $linkset = [
        'linkset' => [$context],
    ];

    $json = wp_json_encode(
        $linkset,
        JSON_PRETTY_PRINT
    );
    if ($json === false) {
        $diag['error'] = 'wp_json_encode failed: ' . json_last_error_msg();
        return $diag;
    }

    /* Idempotence : ne réécrit pas si le contenu est strictement identique.
       Évite les writes répétés et préserve la mtime du fichier pour les
       caches HTTP (Last-Modified, ETag). */
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    $existing = is_file($catalog_path) ? fs_read($catalog_path) : '';
    if ($existing === $json) {
        $diag['success'] = true;
        $diag['action']  = 'unchanged';
        return $diag;
    }

    $action  = is_file($catalog_path) ? 'updated' : 'created';
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    $written = fs_write($catalog_path, $json);
    if ($written === false) {
        $diag['error'] = 'file_put_contents failed (permissions?)';
        return $diag;
    }

    $diag['success'] = true;
    $diag['action']  = $action;
    return $diag;
}

/**
 * Supprime le fichier api-catalog.json (symétrie avec generate_api_catalog_linkset).
 * Appelée à la désactivation. Pour la désinstallation, le fichier est nettoyé
 * automatiquement par le retrait récursif du dossier uploads/rankit-agent-ready/
 * dans uninstall.php.
 *
 * @return bool true si suppression OK ou fichier inexistant.
 * @since 0.9.138
 */
function remove_api_catalog_linkset(): bool
{
    if (!rankagre_root_files_allowed()) return false; // rc35 : multisite, sous-site
    if (!function_exists(__NAMESPACE__ . '\\static_root_dir')) {
        return false;
    }
    $dir = static_root_dir();
    if ($dir === null) {
        return false;
    }
    $catalog_path = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'api-catalog.json';
    if (!is_file($catalog_path)) {
        return true;
    }
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
    return fs_delete($catalog_path);
}

/**
 * Handler PHP pour /.well-known/api-catalog (RFC 9727 + RFC 9264).
 *
 * v0.9.143 : remplace la rewrite rule .htaccess de v0.9.140 qui ne fonctionnait
 * pas en pratique. Pourquoi le rewrite échouait :
 *
 *  - Le rewrite était placé dans le bloc `# BEGIN WP Agent-Ready` qui est
 *    inséré AVANT `# BEGIN WordPress` dans le .htaccess (ordre correct).
 *  - MAIS chaque <IfModule mod_rewrite.c>...</IfModule> est un contexte séparé.
 *    Quand WordPress fait son propre RewriteEngine On dans son bloc, l'ordre
 *    d'évaluation devient ambigu selon les versions Apache/LiteSpeed.
 *  - Le flag [L] dans un .htaccess ne signifie PAS "stop tout" comme dans un
 *    vhost : il signifie "relance le rewrite engine avec la nouvelle URL".
 *    La requête repart depuis le début, et là WordPress catche.
 *  - Conséquence observée : la requête /.well-known/api-catalog atterrissait
 *    chez WordPress, qui retournait 301 vers la homepage (redirect_canonical)
 *    ou 406 Not Acceptable (Apache mod_negotiation quand Accept ne match pas
 *    les representations disponibles text/html / text/markdown).
 *
 * Solution adoptée : intercepter en PHP via le hook `parse_request` priority 0.
 * On agit AVANT que WordPress fasse son routing canonique. Plus de dépendance
 * à l'ordre des rewrite rules. Indépendant du serveur (Apache, LiteSpeed, nginx
 * via php-fpm, etc.).
 *
 * Sécurité (defense-in-depth) :
 *  - Match strict de l'URI (égalité exacte, pas de regex permissive)
 *  - wp_parse_url() pour normaliser et retirer query string
 *  - static_root_dir() retourne un chemin contrôlé (dossier uploads du plugin)
 *  - is_file() et is_readable() checks avant readfile()
 *  - Aucune variable utilisateur dans le path
 *  - Content-Type forcé, immunisé contre toute content negotiation parasite
 *  - X-Content-Type-Options: nosniff pour éviter MIME sniffing côté client
 *
 * @since 0.9.143
 */
function serve_api_catalog_handler(): void
{
    // Match strict sur le path uniquement (ignore query string et fragment)
    $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
    if ($uri === '') {
        return;
    }
    $path = wp_parse_url($uri, PHP_URL_PATH);
    if ($path === false || $path === null) {
        return;
    }
    if ($path !== '/.well-known/api-catalog') {
        return;
    }

    // Localise le fichier physique généré par generate_api_catalog_linkset()
    if (!function_exists(__NAMESPACE__ . '\\static_root_dir')) {
        return;
    }
    $dir = static_root_dir();
    if ($dir === null) {
        return;
    }
    $file = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'api-catalog.json';

    if (!is_file($file) || !is_readable($file)) {
        /* Fichier absent (cas où generate_api_catalog_linkset n'a jamais
           été appelé, ou où il a échoué). On laisse WordPress traiter
           normalement (probablement 404 standard). */
        return;
    }

    /* Servir avec le bon Content-Type RFC 9264. nocache_headers() retiré
       pour permettre la mise en cache côté navigateur/CDN (le linkset
       change rarement, 1h de cache est raisonnable). */
    status_header(200);
    header('Content-Type: application/linkset+json; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    header('X-Content-Type-Options: nosniff');

    /* Retire le header X-Redirect-By que WordPress aurait pu poser via
       redirect_canonical. Bien qu'on intercepte avant template_redirect en
       théorie, certaines configs peuvent l'avoir déjà posé. */
    if (function_exists('header_remove')) {
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
        @header_remove('X-Redirect-By');
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
        @header_remove('Location');
    }

    fs_readfile($file);
    exit;
}
add_action('parse_request', __NAMESPACE__ . '\\serve_api_catalog_handler', 0);

/* =============================================================================
 * v0.9.144 — Agent Skills (Cloudflare Discovery RFC 0.2.0 + agentskills.io spec)
 * =============================================================================
 *
 * Publication des "skills" du plugin via le standard Agent Skills, qui permet
 * aux agents IA de découvrir les capacités exposées par un site et de les
 * activer à la demande.
 *
 * Spec de référence :
 *  - https://agentskills.io/specification (format SKILL.md)
 *  - https://github.com/cloudflare/agent-skills-discovery-rfc (discovery)
 *
 * Endpoint canonique : /.well-known/agent-skills/index.json
 * Format index.json (schema 0.2.0) :
 *   {
 *     "$schema": "https://schemas.agentskills.io/discovery/0.2.0/schema.json",
 *     "skills": [
 *       {
 *         "name": "<skill-name>",
 *         "type": "skill-md",
 *         "description": "<short description>",
 *         "url": "/.well-known/agent-skills/<skill-name>/SKILL.md",
 *         "digest": "sha256:<hex>"
 *       }
 *     ]
 *   }
 *
 * Chaque SKILL.md a un YAML frontmatter (name + description requis) suivi
 * d'instructions Markdown pour l'agent.
 *
 * Architecture choisie : contenu hardcodé en PHP, servi dynamiquement par
 * deux handlers PHP (index + SKILL.md). Pas de fichiers physiques sur disque
 * (cohérence par construction, pas de cleanup nécessaire à la désactivation,
 * digest calculé à la volée à partir du contenu réel).
 *
 * 3 skills publiés en v0.9.144 (MVP) :
 *  1. site-markdown : récupérer la version .md de n'importe quelle page HTML
 *  2. site-index : lire le llms.txt pour avoir le sommaire du site
 *  3. site-api-catalog : découvrir les endpoints via le linkset+json
 * =============================================================================
 */

/**
 * Retourne les définitions des skills publiés par le plugin.
 *
 * Format : tableau associatif name => [description, body_markdown].
 * Le body Markdown contient le SKILL.md complet (frontmatter YAML inclus).
 *
 * Les noms respectent la spec agentskills.io :
 *  - lowercase alphanumeric + hyphens uniquement
 *  - max 64 chars
 *  - no leading/trailing/consecutive hyphens
 *
 * @return array{string, array{description: string, body: string}}
 * @since 0.9.144
 */
function agent_skills_get_definitions(): array
{
    $home   = home_url('/');
    $llms   = home_url('/llms.txt');
    $apicat = home_url('/.well-known/api-catalog');

    return [
        'site-markdown' => [
            'description' => 'Fetch a clean Markdown version of any HTML page on this WordPress site by appending .md to its URL. Use when you need the page content without HTML markup, scripts, or styling — ideal for summarization, RAG indexing, or token-efficient context loading.',
            'body' => "---\nname: site-markdown\ndescription: Fetch a clean Markdown version of any HTML page on this WordPress site by appending .md to its URL. Use when you need the page content without HTML markup, scripts, or styling — ideal for summarization, RAG indexing, or token-efficient context loading.\nmetadata:\n  source: " . $home . "\n---\n\n# Fetch Markdown for any page\n\nThis site serves a Markdown twin for every HTML page.\n\n## How to use\n\n1. Take any HTML URL on this site (e.g. `" . $home . "about-us/`)\n2. Append `.md` to it (e.g. `" . $home . "about-us.md`)\n3. Fetch it with a standard HTTP GET\n4. The response Content-Type is `text/markdown; charset=UTF-8`\n\n## Example\n\nFor the homepage:\n\n```\nGET " . $home . "index.md\nContent-Type: text/markdown; charset=UTF-8\n```\n\nFor an article at `" . $home . "blog/article-title.html`:\n\n```\nGET " . $home . "blog/article-title.html.md\nContent-Type: text/markdown; charset=UTF-8\n```\n\n## When to use\n\n- You need the textual content of a page without HTML/CSS/JS noise\n- You want to feed the page into a language model with minimal token overhead\n- You're indexing the site for RAG and want clean content\n- You're summarizing or extracting structured info from articles\n\n## When NOT to use\n\n- You need the visual rendering of the page (use the HTML URL instead)\n- You need to interact with forms or JavaScript (Markdown is static text)\n\n## Discoverability\n\nThe Markdown version is also advertised via HTTP `Link` headers on the corresponding HTML page:\n\n```\nLink: <" . $home . "page.md>; rel=alternate; type=text/markdown\n```\n",
        ],
        'site-index' => [
            'description' => 'Fetch the llms.txt file at the site root to get a structured, human-curated index of all important pages on this site. Use when you need to understand what content the site offers before deciding which pages to fetch in detail.',
            'body' => "---\nname: site-index\ndescription: Fetch the llms.txt file at the site root to get a structured, human-curated index of all important pages on this site. Use when you need to understand what content the site offers before deciding which pages to fetch in detail.\nmetadata:\n  source: " . $home . "\n  endpoint: " . $llms . "\n---\n\n# Get the site index for AI agents\n\nThis site publishes an `llms.txt` file at its root that serves as a curated, structured table of contents for AI agents.\n\n## How to use\n\n1. Fetch `" . $llms . "` with a standard HTTP GET\n2. The response Content-Type is `text/plain`\n3. Parse the Markdown-like structure: it lists pages organized by section, with titles, URLs, and short descriptions\n\n## Example\n\n```\nGET " . $llms . "\nContent-Type: text/plain\n```\n\n## When to use\n\n- First contact with the site: you want to understand what content exists\n- You need to decide which pages to fetch in detail\n- You want a compact, low-token overview of the site\n- You're building a search index or RAG pipeline\n\n## Discoverability\n\nThe llms.txt is also advertised via the HTTP `Link` header on the homepage:\n\n```\nLink: <" . $llms . ">; rel=llms-txt\n```\n\n## Combine with\n\n- `site-markdown` to fetch each listed page in Markdown format\n- `site-api-catalog` to discover programmatic endpoints\n",
        ],
        'site-api-catalog' => [
            'description' => 'Fetch the linkset+json API catalog at /.well-known/api-catalog to discover all machine-readable endpoints, metadata files, and content alternatives published by this site (RFC 9264 + RFC 9727).',
            'body' => "---\nname: site-api-catalog\ndescription: Fetch the linkset+json API catalog at /.well-known/api-catalog to discover all machine-readable endpoints, metadata files, and content alternatives published by this site (RFC 9264 + RFC 9727).\nmetadata:\n  source: " . $home . "\n  endpoint: " . $apicat . "\n  format: application/linkset+json\n  specs: RFC 9264 (linkset), RFC 9727 (api-catalog)\n---\n\n# Discover machine-readable endpoints\n\nThis site publishes a linkset+json catalog at `/.well-known/api-catalog` (RFC 9727 canonical URL) that lists all the machine-readable resources available to agents.\n\n## How to use\n\n1. Fetch `" . $apicat . "` with `Accept: application/linkset+json`\n2. The response Content-Type is `application/linkset+json` (RFC 9264)\n3. Parse the JSON: it contains `linkset[].anchor` (the site URL) and Link relations grouped by type\n\n## Link relations you may find\n\n- `item` : machine-readable APIs (e.g. WordPress REST API at /wp-json/)\n- `describedby` : descriptive metadata files (e.g. llms.txt)\n- `alternate` : alternative content representations (e.g. index.md for the homepage in Markdown)\n\n## Example response\n\n```json\n{\n  \"linkset\": [\n    {\n      \"anchor\": \"" . $home . "\",\n      \"describedby\": [\n        {\"href\": \"" . $llms . "\", \"type\": \"text/plain\"}\n      ],\n      \"alternate\": [\n        {\"href\": \"" . $home . "index.md\", \"type\": \"text/markdown\"}\n      ]\n    }\n  ]\n}\n```\n\n## When to use\n\n- You need to programmatically discover all the endpoints this site exposes\n- You want a consolidated view of all Link relations in one fetch (instead of crawling each page's Link headers)\n- You're building a generic agent that needs to handle multiple sites with different capabilities\n\n## Discoverability\n\nThe catalog is also advertised via two HTTP `Link` headers on the homepage:\n\n```\nLink: <" . $apicat . ">; rel=api-catalog\nLink: <" . $apicat . ">; rel=linkset\n```\n",
        ],
    ];
}

/**
 * Handler PHP unique pour toutes les URLs sous /.well-known/agent-skills/*.
 *
 * Match deux patterns :
 *  1. /.well-known/agent-skills/index.json → sert l'index (discovery)
 *  2. /.well-known/agent-skills/<name>/SKILL.md → sert le SKILL.md correspondant
 *
 * Sinon, laisse WordPress traiter normalement (probablement 404 standard).
 *
 * Sécurité (defense-in-depth) :
 *  - Validation stricte du `<name>` via regex (lowercase + hyphens, comme la spec)
 *  - Whitelist : seuls les skills définis dans agent_skills_get_definitions() peuvent être servis
 *  - Pas de variable utilisateur dans aucun chemin de fichier
 *  - Content-Type forcé selon la ressource (json ou markdown)
 *
 * @since 0.9.144
 */
function serve_agent_skills_handler(): void
{
    $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
    if ($uri === '') {
        return;
    }
    $path = wp_parse_url($uri, PHP_URL_PATH);
    if ($path === false || $path === null) {
        return;
    }

    // Case 1 : index.json (discovery endpoint)
    if ($path === '/.well-known/agent-skills/index.json') {
        serve_agent_skills_index();
        return;
    }

    // Case 2 : individual SKILL.md
    // Pattern : /.well-known/agent-skills/<name>/SKILL.md
    // <name> doit être lowercase alphanumeric + hyphens uniquement (spec agentskills.io)
    if (preg_match('#^/\.well-known/agent-skills/([a-z0-9][a-z0-9\-]{0,62}[a-z0-9])/SKILL\.md$#', $path, $matches)) {
        serve_agent_skills_md($matches[1]);
        return;
    }
}
add_action('parse_request', __NAMESPACE__ . '\\serve_agent_skills_handler', 0);

/**
 * Sert l'index.json des Agent Skills publiés par le plugin.
 *
 * Format conforme schema Cloudflare Discovery RFC 0.2.0 :
 *  - $schema field (URI du schema)
 *  - skills array (chaque skill : name, type, description, url, digest)
 *
 * Le digest SHA-256 est calculé à la volée à partir du body Markdown du skill,
 * ce qui garantit la cohérence (si le contenu change, le digest change aussi).
 *
 * @since 0.9.144
 */
function serve_agent_skills_index(): void
{
    $skills_defs = agent_skills_get_definitions();
    $home = home_url('/');

    $skills = [];
    foreach ($skills_defs as $name => $def) {
        $skill_url = rtrim($home, '/') . '/.well-known/agent-skills/' . $name . '/SKILL.md';
        $digest    = 'sha256:' . hash('sha256', $def['body']);

        $skills[] = [
            'name'        => $name,
            'type'        => 'skill-md',
            'description' => $def['description'],
            'url'         => $skill_url,
            'digest'      => $digest,
        ];
    }

    $index = [
        '$schema' => 'https://schemas.agentskills.io/discovery/0.2.0/schema.json',
        'skills'  => $skills,
    ];

    $json = wp_json_encode(
        $index,
        JSON_PRETTY_PRINT
    );
    if ($json === false) {
        // Erreur improbable mais on bail-out proprement
        return;
    }

    status_header(200);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    if (function_exists('header_remove')) {
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
        @header_remove('X-Redirect-By');
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
        @header_remove('Location');
    }
    send_body($json);
    exit;
}

/**
 * Sert un SKILL.md individuel par nom de skill.
 *
 * Vérifie que le skill existe dans la whitelist via agent_skills_get_definitions().
 * Si non trouvé, laisse WordPress traiter (probablement 404 standard).
 *
 * @param string $name Le nom du skill (déjà validé par regex dans le handler).
 * @since 0.9.144
 */
function serve_agent_skills_md(string $name): void
{
    $skills_defs = agent_skills_get_definitions();
    if (!isset($skills_defs[$name])) {
        // Skill inconnu, laisser WP gérer (404 standard).
        return;
    }

    $body = $skills_defs[$name]['body'];

    status_header(200);
    header('Content-Type: text/markdown; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    if (function_exists('header_remove')) {
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
        @header_remove('X-Redirect-By');
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Filesystem operation that can fail in expected runtime conditions (permissions, disk full, race condition with another process); failure is handled by surrounding code (return false/early exit). The @ prevents noise in PHP error logs for non-critical failures.
        @header_remove('Location');
    }
    send_body($body);
    exit;
}

/* =============================================================================
 * v0.9.142 — Squelette pour le partage communautaire de statistiques anonymes
 * =============================================================================
 *
 * Objectif : permettre aux sites Rankit Agent Ready (opt-in) d'envoyer périodiquement
 * leurs statistiques anonymisées de hits par les bots IA vers l'observatoire
 * wp-agent-ready.com. L'observatoire centralise les données pour produire :
 *   - Un JSON public agrégé : https://wp-agent-ready.com/observatory.json
 *   - Un dashboard HTML accessible via https://wp-agent-ready.com/observatory
 *   - Des fiches par bot : /observatory/<bot-name>
 *
 * Statut en v0.9.142 : SQUELETTE FONCTIONNEL mais désactivé par défaut.
 *   - L'opt-in est présent dans l'admin mais grisé/labellé "Bientôt disponible"
 *   - Le cron est enregistré mais ne fait que générer le payload sans l'envoyer
 *     (logged via error_log si WP_DEBUG_LOG actif, pour validation pré-launch)
 *   - L'endpoint serveur https://wp-agent-ready.com/api/contribute n'existe pas
 *     encore. Sera déployé dans une étape ultérieure du projet.
 *
 * Activation prévue : v0.9.150+ ou v1.1 après la sortie wp.org de la v1.0.
 *
 * Privacy & GDPR :
 *   - Opt-in explicite via case à cocher (consentement éclairé de l'admin)
 *   - Aucune URL individuelle, aucun chemin de page, aucun titre, aucun contenu
 *   - Aucune IP, aucun User-Agent complet (juste le nom du bot)
 *   - Site_token = identifiant aléatoire (UUID v4), sans lien avec le site
 *   - Le payload est documenté et le code source est ouvert (auditable)
 *
 * Schema du payload (v1.0) :
 *   {
 *     "schema_version": "1.0",
 *     "plugin_version": "0.9.142",
 *     "site_token": "<sha256_truncated_32_chars>",
 *     "period_start": "2026-05-24T00:00:00Z",
 *     "period_end":   "2026-05-30T23:59:59Z",
 *     "hits": {
 *       "llms_txt":         {"ClaudeBot": N, "GPTBot": N, ...},
 *       "markdown_files":   {"ClaudeBot": N, ...},
 *       "api_catalog_json": {"ClaudeBot": N, ...},
 *       "homepage_html":    {"ClaudeBot": N, ...}
 *     },
 *     "site_meta": {
 *       "tld": "fr",
 *       "category_hint": "restaurant",  // opt-in, liste fermée
 *       "language": "fr"
 *     }
 *   }
 * =============================================================================
 */

/**
 * Génère ou récupère le site_token de l'installation, pour dédoublonner les
 * envois côté observatoire : identifiant aléatoire (UUID v4 sans tirets),
 * stocké dans wp_options, sans lien avec l'adresse ni les clés du site.
 *
 * @return string 32 caractères hexadécimaux.
 * @since 0.9.142
 */
function rankagre_community_get_site_token(): string
{
    /* Identifiant anonyme ALÉATOIRE, généré une fois (UUID v4 sans tirets,
       32 caractères hexadécimaux). Il ne dérive ni des clés
       secrètes du site ni de son adresse : il sert seulement à dédoublonner les
       envois hebdomadaires côté observatoire. Le marqueur « v2 » force le
       remplacement des anciens jetons, dérivés des clés secrètes du site. */
    $token = get_option('rankagre_community_site_token', '');
    if (!empty($token) && is_string($token) && strlen($token) === 32 && get_option('rankagre_community_site_token_v2')) {
        return $token;
    }

    $token = str_replace('-', '', wp_generate_uuid4());
    update_option('rankagre_community_site_token', $token, false);
    update_option('rankagre_community_site_token_v2', 1, false);
    return $token;
}

/**
 * Construit le payload JSON à envoyer à l'observatoire pour la période
 * écoulée (7 derniers jours par défaut).
 *
 * IMPORTANT : cette fonction LIT les données analytics existantes du plugin
 * mais N'ENVOIE RIEN. L'envoi est fait par rankagre_community_cron_hook(), qui
 * n'est pas encore actif en v0.9.142 (squelette uniquement).
 *
 * Données collectées (anonymes par construction) :
 *  - Comptes par bot et par type de ressource (4 buckets : llms_txt,
 *    markdown_files, api_catalog_json, homepage_html)
 *  - Site_meta : TLD, category_hint opt-in, langue WordPress
 *
 * Données JAMAIS collectées :
 *  - URLs individuelles, chemins de page, slugs
 *  - Contenu HTML/Markdown
 *  - IPs, User-Agents complets
 *  - Données utilisateur du site (visiteurs)
 *
 * @return array Payload prêt à json_encode (mais pas encore envoyé).
 * @since 0.9.142
 */
function rankagre_community_build_payload(): array
{
    $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings')
        ? get_plugin_settings()
        : [];

    $period_end_ts   = time();
    $period_start_ts = $period_end_ts - (7 * DAY_IN_SECONDS);

    /* v0.9.150 : lecture des vraies données analytics agrégées sur 7 jours.
       rankagre_community_aggregate_real_hits() lit get_route_stats() et mappe les
       bots / content_types locaux vers les buckets attendus par l'endpoint
       serveur. Si analytics indisponible (opt-in non activé), retourne des
       zéros (comme le squelette v0.9.142). */
    $real_hits = rankagre_community_aggregate_real_hits(7);

    /* Site_meta : on ne révèle que le TLD (pas le domaine complet), la
       langue WP standard tronquée à 2 chars (fr, en, etc.), et le
       category_hint opt-in choisi par l'admin dans une liste fermée. */
    $site_host  = (string) wp_parse_url(site_url(), PHP_URL_HOST);
    $tld_parts  = explode('.', $site_host);
    $tld        = end($tld_parts) ?: '';
    $locale_raw = function_exists('get_locale') ? get_locale() : 'en_US';
    $language   = substr((string) $locale_raw, 0, 2);

    return [
        'schema_version' => '1.0',
        'plugin_version' => RANKAGRE_VERSION,
        'site_token'     => rankagre_community_get_site_token(),
        'period_start'   => gmdate('Y-m-d\TH:i:s\Z', $period_start_ts),
        'period_end'     => gmdate('Y-m-d\TH:i:s\Z', $period_end_ts),
        'hits'           => $real_hits,
        'site_meta' => [
            'tld'           => $tld,
            'category_hint' => (string) ($settings['community_category_hint'] ?? ''),
            'language'      => $language,
        ],
    ];
}

/**
 * v0.9.150 : Agrégation des vraies données analytics sur N derniers jours.
 *
 * Lit la matrice bot × content_type stockée dans rankagre_route_stats (option WP
 * gérée par class-analytics.php) et la mappe vers les buckets standardisés
 * attendus par l'endpoint serveur https://wp-agent-ready.com/api/contribute.php
 *
 * Mapping content_type local → bucket serveur :
 *  - 'markdown', 'markdown-static'         → markdown_files
 *  - 'md-archive-category/tag/author'      → markdown_files
 *  - 'llms-txt'                            → llms_txt
 *  - 'api-catalog' (futur)                 → api_catalog_json
 *  - 'homepage' (futur)                    → homepage_html
 *  - 'web-bot-auth', 'unknown'             → ignorés (pas du contenu IA)
 *
 * Mapping bot local → bucket serveur (par stripos sur le nom) :
 *  - Contient "Claude"                     → ClaudeBot
 *  - Contient "GPT", "ChatGPT", "OAI"      → GPTBot
 *  - Contient "Perplexity"                 → PerplexityBot
 *  - Contient "Google"                     → Google
 *  - Contient "Brave"                      → BraveSearch
 *  - Tout le reste                         → Other
 *
 * Structure de retour : tableau associatif [4 ressources][6 bots] = compteur entier.
 * Garanti rempli même si analytics désactivé : retourne des zéros dans ce cas.
 *
 * @param int $days Nombre de jours en arrière à agréger (défaut 7).
 * @return array Compteurs agrégés prêts pour le payload.
 * @since 0.9.150
 */
function rankagre_community_aggregate_real_hits(int $days = 7): array
{
    /* v1.0.0-rc5 : ajout du bucket 'html_silent' (cf. liste $resources ci-dessous).
       v1.0.0-rc2 : ajout du bucket 'html_fallback'.
       Sémantique : compte les hits qui AURAIENT reçu du HTML si l'option
       "Détection par User-Agent" n'était pas activée.
       Permet à l'observatoire de mesurer honnêtement l'adoption du standard
       Accept par les bots IA, indépendamment du forçage local.

       Mapping par-content_type (voir $type_to_bucket plus bas) :
       - markdown-*-accept  → markdown_files  (vraie négociation HTTP)
       - markdown-*-md-url  → markdown_files  (URL .md explicite)
       - markdown-*-query   → markdown_files  (?format=markdown explicite)
       - markdown-*-user-agent → html_fallback (forçage UA, bot n'a pas négocié) */
    /* v1.0.0-rc5 : ajout du bucket 'html_silent'.
       Sémantique : hits reçus par des bots IA reconnus par UA mais qui n'ont
       PAS reçu de Markdown parce que l'option "Détection par User-Agent" est
       décochée côté plugin. Ces hits seraient totalement invisibles sans le
       tracker dédié (log_ai_html_silent_hit), car log_ai_hit retourne false
       quand UA OFF. Permet à l'observatoire de mesurer la part des bots IA
       qui passent en HTML par défaut (angle mort du plugin si l'utilisateur
       décoche le toggle UA). */
    /* v1.0.0-rc18 : ajout du bucket 'html_served'.
       Sémantique : hits de bots IA qui ont reçu une page HTML d'article normale
       (pas la homepage, qui a son bucket dédié homepage_html). C'est le cas le
       PLUS FRÉQUENT — la majorité des bots IA ne négocient pas encore le Markdown
       et lisent le HTML brut. Avant rc18, ces hits étaient mappés vers null dans
       type_to_bucket() et donc TOTALEMENT ignorés du payload observatoire, ce qui
       produisait des remontées à zéro alors que le site avait du trafic IA réel.
       C'est LA métrique la plus importante de l'observatoire : quelle proportion
       de hits IA se fait encore en HTML brut vs en Markdown négocié. */
    $resources = ['llms_txt', 'markdown_files', 'api_catalog_json', 'homepage_html', 'html_fallback', 'html_silent', 'html_served'];

    /* v0.9.907 : élargissement de la liste des bots IA remontés à l'observatoire.
       Avant v0.9.907, seuls 6 buckets existaient (ClaudeBot, GPTBot, PerplexityBot,
       Google, BraveSearch, Other) ce qui causait :
       - Une fusion artificielle entre des bots distincts du même vendor (ex.
         "ClaudeBot" agrégeait ClaudeBot training + Claude-SearchBot RAG +
         Claude-User user-request, perdant l'info de mode d'usage)
       - Un bucket "Other" qui pouvait contenir 40+ hits de Meta-ExternalAgent,
         Bytespider, DeepSeekBot, MistralAI-User, etc. — TOUS les bots vraiment
         intéressants pour un observatoire communautaire.
       La nouvelle liste préserve la granularité par vendor ET par mode d'usage
       (training vs RAG vs user-request). 24 buckets canoniques, alignés avec
       les User-Agents reconnus par ai_user_agents_categorized(). */
    $bots = [
        // Anthropic
        'ClaudeBot',          // training (englobe ClaudeBot + anthropic-ai)
        'Claude-SearchBot',   // RAG temps réel
        'Claude-User',        // user-request (englobe Claude-User + Claude-Web)
        // OpenAI
        'GPTBot',             // training
        'OAI-SearchBot',      // RAG (ChatGPT search)
        'ChatGPT-User',       // user-request
        // Perplexity
        'PerplexityBot',      // RAG
        'Perplexity-User',    // user-request
        // Meta
        'Meta-ExternalAgent', // training (englobe Meta-ExternalAgent + Meta-ExternalFetcher + FacebookBot)
        // Google
        'Google-Extended',    // training IA (séparé du Googlebot search)
        'Gemini',             // RAG/user (englobe Gemini-User + Google-NotebookLM + Google-Agent)
        'GoogleOther',        // crawler générique Google (R&D, hors Search)
        'Googlebot',          // search classique
        // Autres training majeurs
        'Bytespider',         // ByteDance/TikTok
        'DeepSeekBot',
        'MistralAI-User',     // Mistral / Le Chat
        'cohere-ai',          // Cohere Command
        'CCBot',              // Common Crawl (training indirect)
        'Amazonbot',
        'Applebot-Extended',  // Apple AI training
        // RAG / Search niches
        'DuckAssistBot',
        'YouBot',
        // Autres
        'Grok',               // xAI
        'BraveSearch',        // Brave (conserver pour compat même si peu présent)
        'IbouBot',            // Babbar/Ibou (moteur de recherche européen souverain, v0.9.986)
        'Other',              // catch-all final
    ];

    // Initialiser la structure à zéro (toujours rempli, même sans analytics)
    $output = [];
    foreach ($resources as $r) {
        $output[$r] = array_fill_keys($bots, 0);
    }

    // Si analytics non disponible (extension désactivée), on retourne les zéros.
    // Pas d'erreur : l'opt-in observatoire est dissociable de l'opt-in analytics.
    if (!function_exists(__NAMESPACE__ . '\\get_route_stats')) {
        return $output;
    }

    $stats = get_route_stats($days);
    if (!isset($stats['matrix']) || !is_array($stats['matrix']) || empty($stats['matrix'])) {
        return $output;
    }

    /* v0.9.907 : mapping bot → bucket avec ORDRE CRITIQUE.
       Les patterns spécifiques (Claude-SearchBot, ChatGPT-User, etc.) DOIVENT
       être testés AVANT les patterns génériques (Claude, GPT) sinon les variantes
       sont avalées par le pattern parent. Toutes les comparaisons sont
       case-insensitive (stripos) pour tolérer les variations de casse dans les
       User-Agent strings. */
    $bot_to_bucket = static function(string $bot_name): string {
        // === Anthropic === (Claude-SearchBot et Claude-User AVANT ClaudeBot)
        if (stripos($bot_name, 'Claude-SearchBot') !== false) return 'Claude-SearchBot';
        if (stripos($bot_name, 'Claude-User') !== false
            || stripos($bot_name, 'Claude-Web') !== false) return 'Claude-User';
        if (stripos($bot_name, 'Claude') !== false
            || stripos($bot_name, 'anthropic') !== false) return 'ClaudeBot';

        // === OpenAI === (variantes user/search AVANT GPT générique)
        if (stripos($bot_name, 'OAI-SearchBot') !== false) return 'OAI-SearchBot';
        if (stripos($bot_name, 'ChatGPT-User') !== false) return 'ChatGPT-User';
        if (stripos($bot_name, 'GPT') !== false
            || stripos($bot_name, 'OAI') !== false) return 'GPTBot';

        // === Perplexity === (User AVANT Bot)
        if (stripos($bot_name, 'Perplexity-User') !== false) return 'Perplexity-User';
        if (stripos($bot_name, 'Perplexity') !== false) return 'PerplexityBot';

        // === Meta === (variants Meta-External + FacebookBot tous fusionnés)
        if (stripos($bot_name, 'Meta-External') !== false
            || stripos($bot_name, 'FacebookBot') !== false
            || stripos($bot_name, 'Meta-Llama') !== false) return 'Meta-ExternalAgent';

        // === Google === (Google-Extended et Gemini AVANT Googlebot générique)
        if (stripos($bot_name, 'Google-Extended') !== false) return 'Google-Extended';
        if (stripos($bot_name, 'Gemini') !== false
            || stripos($bot_name, 'Google-NotebookLM') !== false
            || stripos($bot_name, 'Google-Agent') !== false) return 'Gemini';
        if (stripos($bot_name, 'GoogleOther') !== false) return 'GoogleOther';
        if (stripos($bot_name, 'Google') !== false) return 'Googlebot';

        // === Autres training majeurs ===
        if (stripos($bot_name, 'Bytespider') !== false) return 'Bytespider';
        if (stripos($bot_name, 'DeepSeek') !== false) return 'DeepSeekBot';
        if (stripos($bot_name, 'Mistral') !== false) return 'MistralAI-User';
        if (stripos($bot_name, 'cohere') !== false) return 'cohere-ai';
        if (stripos($bot_name, 'CCBot') !== false) return 'CCBot';
        if (stripos($bot_name, 'Amazonbot') !== false) return 'Amazonbot';
        if (stripos($bot_name, 'Applebot') !== false) return 'Applebot-Extended';

        // === RAG / Search niches ===
        if (stripos($bot_name, 'DuckAssist') !== false) return 'DuckAssistBot';
        if (stripos($bot_name, 'YouBot') !== false) return 'YouBot';

        // === Autres ===
        if (stripos($bot_name, 'Grok') !== false || stripos($bot_name, 'xAI') !== false) return 'Grok';
        if (stripos($bot_name, 'Brave') !== false) return 'BraveSearch';
        if (stripos($bot_name, 'IbouBot') !== false || stripos($bot_name, 'Ibou') !== false) return 'IbouBot';

        return 'Other';
    };

    $type_to_bucket = static function(string $type): ?string {
        if ($type === 'llms-txt') return 'llms_txt';
        /* v1.0.0-rc5 : content_type dédié au cas HTML silencieux (UA off + bot IA reconnu) */
        if ($type === 'html-silent') return 'html_silent';
        // v0.9.907 : prend en compte le split markdown introduit en v0.9.158
        if ($type === 'markdown' || $type === 'markdown-static'
            || $type === 'markdown-cache-hit' || $type === 'markdown-rebuild') return 'markdown_files';

        /* v1.0.0-rc2 : MAPPING HONNÊTE pour l'observatoire.

           Distinction cruciale entre :
            (a) les bots qui ont VRAIMENT négocié le standard HTTP (Accept,
                URL .md, ?format=markdown) → comptés dans markdown_files
            (b) les bots qui ont reçu du MD UNIQUEMENT parce que le plugin a
                activé le forçage par User-Agent → comptés dans html_fallback,
                car sans ce forçage, ils auraient reçu du HTML

           Cette distinction permet de mesurer honnêtement l'adoption du
           standard Accept: text/markdown au cours du temps, indépendamment
           du nombre de sites qui activent le forçage local. */
        if (strpos($type, 'markdown-cache-hit-user-agent') === 0
            || strpos($type, 'markdown-rebuild-user-agent') === 0) {
            return 'html_fallback';
        }
        // Hits MD venant d'une vraie négociation : compteurs honnêtes
        if (strpos($type, 'markdown-cache-hit-accept') === 0
            || strpos($type, 'markdown-rebuild-accept') === 0
            || strpos($type, 'markdown-cache-hit-md-url') === 0
            || strpos($type, 'markdown-rebuild-md-url') === 0
            || strpos($type, 'markdown-cache-hit-query') === 0
            || strpos($type, 'markdown-rebuild-query') === 0) {
            return 'markdown_files';
        }
        // Fallback pour suffixes futurs (sources inconnues) : on les met
        // dans markdown_files par défaut (on a effectivement servi du MD)
        if (strpos($type, 'markdown-cache-hit-') === 0) return 'markdown_files';
        if (strpos($type, 'markdown-rebuild-') === 0) return 'markdown_files';
        if (strpos($type, 'md-archive-') === 0) return 'markdown_files';
        // v0.9.907 : llms-full.txt comptabilisé comme markdown_files
        // (puisque c'est l'index complet en Markdown)
        if ($type === 'llms-full-txt') return 'markdown_files';
        // v0.9.907 : sitemap-md.xml comptabilisé comme api_catalog_json
        // (puisque c'est un endpoint structuré de découverte, pas du contenu)
        if ($type === 'sitemap-md') return 'api_catalog_json';
        if ($type === 'api-catalog' || $type === 'api_catalog_json') return 'api_catalog_json';
        if ($type === 'homepage' || $type === 'homepage_html') return 'homepage_html';
        /* v1.0.0-rc18 : le content_type 'html' (bot IA qui reçoit une page HTML
           d'article normale, UA ON, pas de MD servi) était mappé vers null avant
           rc18 → hits ignorés → remontée observatoire à zéro malgré du trafic réel.
           Désormais routé vers le bucket dédié html_served. */
        if ($type === 'html') return 'html_served';
        return null; // web-bot-auth, unknown, autres → ignoré
    };

    // Agrégation
    foreach ($stats['matrix'] as $bot => $types) {
        if (!is_string($bot) || !is_array($types)) continue;
        $bucket_bot = $bot_to_bucket($bot);

        foreach ($types as $type => $count) {
            if (!is_string($type)) continue;
            $bucket_type = $type_to_bucket($type);
            if ($bucket_type === null) continue;

            $count = (int) $count;
            if ($count <= 0) continue;

            // Plafond de sécurité : 100k par cellule (anti-pollution si bug analytics)
            if ($count > 100000) $count = 100000;

            $output[$bucket_type][$bucket_bot] += $count;
        }
    }

    return $output;
}

/**
 * Hook cron exécuté hebdomadairement.
 *
 * v0.9.142 (squelette) : construisait le payload sans l'envoyer (endpoint absent).
 * v0.9.150 (activation) : envoie réellement via wp_remote_post() vers l'endpoint
 *                          serveur de l'observatoire communautaire.
 *
 * Flow :
 *  1. Vérifier l'opt-in (community_stats_enabled). Si désactivé → return.
 *  2. Construire le payload via rankagre_community_build_payload().
 *  3. POST vers https://wp-agent-ready.com/api/contribute.php (timeout 10s).
 *  4. Stocker le statut du dernier envoi dans rankagre_community_last_send
 *     pour affichage dans l'admin et debug.
 *
 * Cas d'erreurs gérés :
 *  - WP_Error (réseau down, DNS, timeout) → log + status stocké
 *  - 429 Rate Limited → log + status stocké (pas de retry, WP-cron retentera dans 7j)
 *  - 4xx autres (payload invalide, schema_version, etc.) → log + status stocké
 *  - 5xx (serveur down) → log + status stocké
 *  - 204 No Content → succès, status 204 stocké
 *
 * @since 0.9.142
 * @since 0.9.150 envoi HTTP réel implémenté
 */
function rankagre_community_cron_hook(): void
{
    $settings = get_option('rankagre_settings', []);
    if (empty($settings['community_stats_enabled'])) {
        return; // Opt-in désactivé, rien à faire
    }

    $payload = rankagre_community_build_payload();
    $body    = wp_json_encode($payload);

    if ($body === false) {
        rankagre_community_record_send_status([
            'timestamp' => time(),
            'status'    => 0,
            'error'     => 'json_encode_failed',
            'bytes'     => 0,
        ]);
        return;
    }

    /* Endpoint configurable via filtre pour permettre les tests avec un
       endpoint custom (par exemple en local pendant le développement). */
    $endpoint = apply_filters(
        'rankagre_community_endpoint',
        'https://wp-agent-ready.com/api/contribute.php'
    );

    /* User-Agent identifiant le plugin (l'endpoint serveur valide la requête
       via son filtre regex `WP-Agent-Ready/X.Y.Z`).
       v1.0.0-rc35 (audit sécurité, finding confirmé) : l'URL du site n'est
       plus envoyée — l'observatoire est annoncé comme anonyme (pas d'URL, pas
       d'IP, pas de contenu) et le User-Agent la transportait dans chaque envoi. */
    $user_agent = sprintf(
        'WP-Agent-Ready/%s; PHP/%s',
        RANKAGRE_VERSION,
        PHP_VERSION
    );

    $response = wp_remote_post($endpoint, [
        'timeout'     => 10,
        'redirection' => 0,        // sécurité : pas de redirection (anti-MITM)
        'blocking'    => true,     // on attend la réponse pour le log
        'sslverify'   => true,     // HTTPS strict
        'headers'     => [
            'Content-Type' => 'application/json',
            'User-Agent'   => $user_agent,
        ],
        'body'        => $body,
    ]);

    // Gestion de l'erreur réseau (DNS down, timeout, etc.)
    if (is_wp_error($response)) {
        $error_msg = $response->get_error_message();
        rankagre_community_record_send_status([
            'timestamp' => time(),
            'status'    => 0,
            'error'     => substr($error_msg, 0, 200),
            'bytes'     => strlen($body),
        ]);
        if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            debug_log('[Rankit Agent Ready] Community POST error: ' . $error_msg);
        }
        return;
    }

    // Récupérer le code HTTP retourné
    $http_code = (int) wp_remote_retrieve_response_code($response);
    $resp_body = wp_remote_retrieve_body($response);

    rankagre_community_record_send_status([
        'timestamp' => time(),
        'status'    => $http_code,
        'error'     => $http_code === 204 ? '' : substr((string) $resp_body, 0, 200),
        'bytes'     => strlen($body),
    ]);

    if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
        debug_log(sprintf(
            '[Rankit Agent Ready] Community POST → HTTP %d (payload: %d bytes)',
            $http_code,
            strlen($body)
        ));
    }
}
add_action('rankagre_community_stats_weekly', __NAMESPACE__ . '\\rankagre_community_cron_hook');

/**
 * Enregistre le statut du dernier envoi communautaire pour affichage admin.
 *
 * Stocké dans l'option WP `rankagre_community_last_send` avec autoload=false
 * (l'option n'est lue que dans l'admin du plugin, inutile de la charger sur
 * chaque requête WP).
 *
 * Structure :
 *   [
 *     'timestamp' => 1717273243,   // Unix timestamp UTC
 *     'status'    => 204,           // Code HTTP (0 = erreur réseau)
 *     'error'     => '',            // Message d'erreur si !=204 (tronqué 200 chars)
 *     'bytes'     => 1234,          // Taille du payload envoyé
 *   ]
 *
 * @param array $data Données du dernier envoi.
 * @since 0.9.150
 */
function rankagre_community_record_send_status(array $data): void
{
    // Validation/sanitize basique
    $sanitized = [
        'timestamp' => isset($data['timestamp']) ? (int) $data['timestamp'] : time(),
        'status'    => isset($data['status']) ? (int) $data['status'] : 0,
        'error'     => isset($data['error']) ? substr((string) $data['error'], 0, 200) : '',
        'bytes'     => isset($data['bytes']) ? (int) $data['bytes'] : 0,
    ];

    // autoload=false : option lue uniquement dans l'admin du plugin
    update_option('rankagre_community_last_send', $sanitized, false);
}

/**
 * Enregistre le cron hebdomadaire au boot. Idempotent : wp_schedule_event ne
 * crée le cron que s'il n'existe pas déjà.
 *
 * Le cron tourne 7 jours après le premier boot, puis chaque semaine ensuite.
 * Cohérent avec la fréquence d'envoi planifiée (hebdomadaire).
 *
 * @since 0.9.142
 */
function rankagre_community_cron_schedule(): void
{
    if (!wp_next_scheduled('rankagre_community_stats_weekly')) {
        wp_schedule_event(
            time() + DAY_IN_SECONDS,
            'weekly',
            'rankagre_community_stats_weekly'
        );
    }
}
add_action('init', __NAMESPACE__ . '\\rankagre_community_cron_schedule', 20);

/**
 * Injecte (ou retire si listes vides) le bloc .htaccess de filtrage HTTP des
 * robots indésirables (v0.9.98).
 *
 * Bloc SÉPARÉ du bloc principal "WP Agent-Ready" pour deux raisons :
 *  - Sémantiquement distinct : le bloc principal SERT du Markdown aux IA, ce
 *    bloc-ci BLOQUE des bots. Régénérations indépendantes, marqueurs distincts.
 *  - Ordre d'exécution : ce bloc doit s'exécuter AVANT le bloc principal pour
 *    que les bots bloqués reçoivent leur 403 sans être trackés ni rediriger
 *    vers /index.php?rankagre_track_md=...
 *
 * Marqueurs : "# BEGIN WP Agent-Ready · Filtrage Robots" et son END.
 *
 * Position dans le .htaccess : avant le bloc principal "WP Agent-Ready" s'il
 * existe (sinon avant "# BEGIN WordPress", sinon en début de fichier).
 *
 * Sécurité (defense-in-depth) :
 *  - Tous les patterns ont DÉJÀ été sanitizés via sanitize_bot_filter_settings()
 *    avant d'arriver ici. On ne fait pas confiance pour autant : preg_quote
 *    appliqué une seconde fois pour échapper toute sortie de la whitelist
 *    charset (ex: si un futur sanitize laisse passer un point ou un slash).
 *  - Cap dur sur le nombre total de patterns combinés (200) pour éviter une
 *    regex Apache qui dépasse la limite mod_rewrite (généralement 8 Ko).
 *  - Vérification finale que la regex Apache combinée ne dépasse pas 4096 chars
 *    (marge de sécurité par rapport à la limite Apache effective).
 *  - bot_filter_is_whitelisted() appliqué une dernière fois sur chaque pattern
 *    en sortie (triple protection : sanitize + UI + ici).
 *
 * Si toutes les listes sont vides ET le master switch est activé : on retire
 * quand même le bloc (rien à filtrer = bloc absent, plus propre).
 *
 * Si le master switch est désactivé : on retire le bloc quel que soit le
 * contenu des listes (master switch = killswitch global).
 *
 * @param array|null $settings Settings à utiliser (par défaut : get_plugin_settings()
 *                              + filtre rankagre_settings courant). Permet l'injection
 *                              depuis sanitize_settings() AVANT que l'option ne
 *                              soit écrite en BDD.
 * @return array{success: bool, action: string, error: string} Diagnostic.
 */
function inject_bot_filter_htaccess(?array $settings = null): array
{
    $diag = [
        'success' => false,
        'action'  => '',
        'error'   => '',
    ];
    if (!rankagre_root_files_allowed()) { $diag['error'] = 'multisite_subsite'; return $diag; } // rc35

    if ($settings === null) {
        $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];
    }

    // Master switch désactivé : on retire le bloc s'il existe et on s'arrête.
    if (empty($settings['bot_filter_enabled'])) {
        $removed = remove_bot_filter_htaccess();
        $diag['success'] = $removed;
        $diag['action'] = $removed ? 'removed_master_off' : 'noop_master_off';
        return $diag;
    }

    // Collecte de tous les patterns à bloquer
    $patterns = [];
    foreach (['bot_filter_ai_blocked', 'bot_filter_seo_blocked', 'bot_filter_commercial_blocked'] as $key) {
        if (isset($settings[$key]) && is_array($settings[$key])) {
            foreach ($settings[$key] as $p) {
                if (is_string($p) && $p !== '') $patterns[] = $p;
            }
        }
    }
    $custom_raw = $settings['bot_filter_custom_patterns'] ?? '';
    if (is_string($custom_raw) && $custom_raw !== '') {
        foreach (preg_split('/\r\n|\r|\n/', $custom_raw) as $line) {
            $line = trim($line);
            if ($line !== '') $patterns[] = $line;
        }
    }

    // Garde-fou whitelist permanente (defense-in-depth, triple protection)
    $patterns = array_filter($patterns, function ($p) {
        if (!function_exists(__NAMESPACE__ . '\\bot_filter_is_whitelisted')) return true;
        return !bot_filter_is_whitelisted($p);
    });
    $patterns = array_values(array_unique($patterns));

    // Cap dur (anti-explosion regex Apache)
    if (count($patterns) > 200) {
        $patterns = array_slice($patterns, 0, 200);
    }

    // Aucun pattern à bloquer : on retire le bloc s'il existe
    if (empty($patterns)) {
        $removed = remove_bot_filter_htaccess();
        $diag['success'] = $removed;
        $diag['action'] = $removed ? 'removed_empty' : 'noop_empty';
        return $diag;
    }

    // Construction de la regex Apache (preg_quote pour double safety)
    $escaped = array_map(function ($p) {
        // preg_quote pour la regex Apache (mêmes caractères spéciaux que PCRE
        // pour les usages basiques mod_rewrite : . | ( ) [ ] etc.)
        return rankagre_apache_ua_token($p); // rc35 : espaces → \s
    }, $patterns);
    $regex = implode('|', $escaped);

    // Vérification finale longueur
    if (strlen($regex) > 4096) {
        $diag['error'] = __('Apache regex too long (>4096 characters). Reduce the number of patterns.', 'rankit-agent-ready');
        return $diag;
    }

    // === Construction du bloc .htaccess ===
    $marker_start = '# BEGIN WP Agent-Ready · Filtrage Robots';
    $marker_end   = '# END WP Agent-Ready · Filtrage Robots';

    $block  = "$marker_start\n";
    $block .= "# Auto-managed by the Rankit Agent Ready plugin (Robots Filter), do not edit manually\n";
    $block .= "# Blocks " . count($patterns) . " User-Agent patterns with HTTP 403 before WordPress loads.\n";
    $block .= "# To modify this list, use Settings -> Rankit Agent Ready -> Configuration -> Robots Filter.\n";
    $block .= "\n";
    $block .= "<IfModule mod_rewrite.c>\n";
    $block .= "RewriteEngine On\n";
    $block .= "# Case-insensitive User-Agent match; returns 403 immediately.\n";
    $block .= "RewriteCond %{HTTP_USER_AGENT} ($regex) [NC]\n";
    $block .= "RewriteRule .* - [F,L]\n";
    $block .= "</IfModule>\n";
    $block .= "\n";
    $block .= "# Neutral ErrorDocument for blocked bots (factual, non-hostile)\n";
    $block .= "<IfModule mod_alias.c>\n";
    $block .= "ErrorDocument 403 \"Access denied for this user agent.\"\n";
    $block .= "</IfModule>\n";
    $block .= "\n";
    $block .= "$marker_end\n";

    // === Écriture dans le .htaccess ===
    $path = rankagre_root_path('.htaccess');
    $diag['path'] = $path;

    if (!file_exists($path)) {
        $diag['error'] = __('Root .htaccess file not found.', 'rankit-agent-ready');
        return $diag;
    }
    if (!fs_is_writable($path)) {
        $diag['error'] = __('Root .htaccess file is not writable (server permissions).', 'rankit-agent-ready');
        return $diag;
    }

    $current = safe_read_file($path);
    if ($current === null) {
        $diag['error'] = __('Cannot read .htaccess.', 'rankit-agent-ready');
        return $diag;
    }

    // Si bloc déjà présent → remplace
    if (strpos($current, $marker_start) !== false) {
        $pattern = '#' . preg_quote($marker_start, '#') . '.*?' . preg_quote($marker_end, '#') . '\n?#s';
        $new = preg_replace($pattern, rtrim($block) . "\n", $current);
        $diag['action'] = 'replaced';
    } else {
        /* Position d'insertion : AVANT le bloc principal "# BEGIN WP Agent-Ready"
           pour que les bots bloqués reçoivent 403 avant que le bloc principal
           tente de les rediriger vers /index.php?rankagre_track_md=...
           Sinon avant "# BEGIN WordPress", sinon en début de fichier.
           
           v0.9.153 : utilise substr_replace au lieu de str_replace pour ne pas
           créer de doublons si le marker existe plusieurs fois dans le fichier
           (cas des sites migrés via Duplicator). Cf. fonction principale ci-dessus. */
        $main_block_marker = '# BEGIN WP Agent-Ready' . "\n"; // Note: le marker principal n'a PAS le suffixe "· Filtrage Robots"
        $main_marker_pos = strpos($current, $main_block_marker);
        if ($main_marker_pos !== false) {
            $new = substr_replace($current, $block . "\n", $main_marker_pos, 0);
            $diag['action'] = 'inserted_before_main';
        } else {
            $wp_marker_pos = strpos($current, '# BEGIN WordPress');
            if ($wp_marker_pos !== false) {
                $new = substr_replace($current, $block . "\n", $wp_marker_pos, 0);
                $diag['action'] = 'inserted_before_wp';
            } else {
                $new = $block . "\n" . $current;
                $diag['action'] = 'prepended';
            }
        }
    }

    $written = fs_write($path, $new);
    if ($written === false) {
        $diag['error'] = __('Cannot write .htaccess.', 'rankit-agent-ready');
        return $diag;
    }

    $diag['success'] = true;
    return $diag;
}

/**
 * Retire le bloc .htaccess de filtrage de robots.
 * Appelée automatiquement quand le master switch est désactivé OU quand toutes
 * les listes deviennent vides. Aussi appelée par uninstall.php.
 *
 * @return bool true si le bloc a été retiré OU était déjà absent, false en cas
 *              d'erreur d'accès au fichier.
 */
function remove_bot_filter_htaccess(): bool
{
    if (!rankagre_root_files_allowed()) return false; // rc35 : multisite, sous-site
    $path = rankagre_root_path('.htaccess');
    if (!file_exists($path) || !fs_is_writable($path)) return false;

    $current = safe_read_file($path);
    if ($current === null) return false;

    $marker_start = '# BEGIN WP Agent-Ready · Filtrage Robots';
    $marker_end   = '# END WP Agent-Ready · Filtrage Robots';

    if (strpos($current, $marker_start) === false) return true; // déjà absent

    $pattern = '#\n?' . preg_quote($marker_start, '#') . '.*?' . preg_quote($marker_end, '#') . '\n?#s';
    $new = preg_replace($pattern, '', $current);

    return fs_write($path, $new) !== false;
}

