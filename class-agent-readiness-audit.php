<?php
/**
 * Rankit Agent Ready — Agent Readiness Audit (isitagentready.com integration)
 *
 * @package RankitAgentReady
 * @since 0.9.949
 *
 * Cette classe gère l'intégration avec le scanner officiel Cloudflare
 * https://isitagentready.com qui audite la conformité d'un site aux standards
 * AI Agent émergents (RFC 9309, RFC 9421, Content-Signal, llms.txt, MCP, etc.).
 *
 * Phase 1 (v0.9.949) : bouton "Lancer l'audit" qui ouvre l'URL Cloudflare avec
 * les checks sélectionnés par l'admin dans un nouvel onglet. Précoche par défaut
 * les checks que le plugin couvre directement.
 *
 * Phase 2 (v0.9.950 — à venir) : appel MCP natif via wp_remote_post vers
 * https://isitagentready.com/mcp (JSON-RPC 2.0 streamable-http), parsing du
 * score, affichage en gauge demi-cercle dans le dashboard, historique en BDD.
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) exit;

/**
 * Endpoint public du scanner Cloudflare (interface visuelle).
 * Format : https://isitagentready.com/<domaine>?checks=<csv_des_slugs>
 */
const RANKAGRE_AUDIT_PUBLIC_URL = 'https://isitagentready.com';

/**
 * Endpoint MCP du scanner Cloudflare (à utiliser en v0.9.950).
 * Format : streamable-http JSON-RPC 2.0.
 */
const RANKAGRE_AUDIT_MCP_URL = 'https://isitagentready.com/mcp';

/**
 * Définition des 20 checks publiquement documentés du scanner Cloudflare,
 * regroupés par catégorie officielle (cf. blog.cloudflare.com/agent-readiness).
 *
 * Les checks "core" (covered_by_plugin = true) sont précochés par défaut :
 * ce sont ceux que Rankit Agent Ready implémente directement et garantit conformes.
 *
 * Les autres checks sont disponibles pour les utilisateurs avancés qui veulent
 * tester des standards orthogonaux au plugin (OAuth, MCP Server Card, etc.).
 *
 * @since 0.9.949
 * @return array<string, array{label:string,category:string,covered_by_plugin:bool}>
 */
function audit_available_checks(): array
{
    return [
        // === Catégorie 1 : Discoverability (4 checks) ===
        'robotsTxt' => [
            'label'             => __('robots.txt présent et valide', 'rankit-agent-ready'),
            'category'          => __('Discoverability', 'rankit-agent-ready'),
            'covered_by_plugin' => true,
        ],
        'sitemap' => [
            'label'             => __('Sitemap référencé', 'rankit-agent-ready'),
            'category'          => __('Discoverability', 'rankit-agent-ready'),
            'covered_by_plugin' => true,
        ],
        'linkHeaders' => [
            'label'             => __('Link headers HTTP', 'rankit-agent-ready'),
            'category'          => __('Discoverability', 'rankit-agent-ready'),
            'covered_by_plugin' => true,
        ],
        'dnsAid' => [
            'label'             => __('DNS for AI Discovery (DNS-AID)', 'rankit-agent-ready'),
            'category'          => __('Discoverability', 'rankit-agent-ready'),
            'covered_by_plugin' => false,
        ],

        // === Catégorie 2 : Content Accessibility (1 check) ===
        'markdownNegotiation' => [
            'label'             => __('Négociation de contenu Markdown (Accept: text/markdown)', 'rankit-agent-ready'),
            'category'          => __('Content Accessibility', 'rankit-agent-ready'),
            'covered_by_plugin' => true,
        ],

        // === Catégorie 3 : Bot Access Control (3 checks) ===
        'robotsTxtAiRules' => [
            'label'             => __('Règles robots.txt spécifiques aux bots IA', 'rankit-agent-ready'),
            'category'          => __('Bot Access Control', 'rankit-agent-ready'),
            'covered_by_plugin' => true,
        ],
        'contentSignals' => [
            'label'             => __('Directive Content-Signal dans robots.txt', 'rankit-agent-ready'),
            'category'          => __('Bot Access Control', 'rankit-agent-ready'),
            'covered_by_plugin' => true,
        ],
        'webBotAuth' => [
            'label'             => __('Web Bot Auth (RFC 9421) vérification entrante', 'rankit-agent-ready'),
            'category'          => __('Bot Access Control', 'rankit-agent-ready'),
            /* v0.9.985 : passé à false. Le plugin publie le répertoire
               /.well-known/http-message-signatures-directory mais ne vérifie pas
               les signatures Ed25519 entrantes (pas de vraie validation
               cryptographique du bot). Marquer covered_by_plugin = true créait un
               écart entre le code (11 covered) et le runtime check du dashboard
               (10 actifs). Maintenant le total est cohérent : 10 couverts. */
            'covered_by_plugin' => false,
        ],

        // === Catégorie 4 : API / Auth / MCP (8 checks) ===
        'apiCatalog' => [
            'label'             => __('API Catalog (RFC 9727)', 'rankit-agent-ready'),
            'category'          => __('API / Auth / MCP', 'rankit-agent-ready'),
            'covered_by_plugin' => true,
        ],
        'oauthDiscovery' => [
            'label'             => __('OAuth discovery (/.well-known/openid-configuration)', 'rankit-agent-ready'),
            'category'          => __('API / Auth / MCP', 'rankit-agent-ready'),
            'covered_by_plugin' => false,
        ],
        'oauthProtectedResource' => [
            'label'             => __('OAuth Protected Resource Metadata', 'rankit-agent-ready'),
            'category'          => __('API / Auth / MCP', 'rankit-agent-ready'),
            'covered_by_plugin' => true,
        ],
        'authMd' => [
            'label'             => __('Auth.md', 'rankit-agent-ready'),
            'category'          => __('API / Auth / MCP', 'rankit-agent-ready'),
            'covered_by_plugin' => true,
        ],
        'mcpServerCard' => [
            'label'             => __('MCP Server Card', 'rankit-agent-ready'),
            'category'          => __('API / Auth / MCP', 'rankit-agent-ready'),
            'covered_by_plugin' => false,
        ],
        'a2aAgentCard' => [
            'label'             => __('A2A Agent Card', 'rankit-agent-ready'),
            'category'          => __('API / Auth / MCP', 'rankit-agent-ready'),
            'covered_by_plugin' => false,
        ],
        'agentSkills' => [
            'label'             => __('Agent Skills (SKILL.md sous /.well-known/agent-skills/)', 'rankit-agent-ready'),
            'category'          => __('API / Auth / MCP', 'rankit-agent-ready'),
            'covered_by_plugin' => true,
        ],
        'webMcp' => [
            'label'             => __('WebMCP (navigator.modelContext)', 'rankit-agent-ready'),
            'category'          => __('API / Auth / MCP', 'rankit-agent-ready'),
            'covered_by_plugin' => false,
        ],

        // === Catégorie 5 : Commerce (4 checks) ===
        'x402' => [
            'label'             => __('x402 (HTTP 402 Payment Required)', 'rankit-agent-ready'),
            'category'          => __('Commerce', 'rankit-agent-ready'),
            'covered_by_plugin' => false,
        ],
        'mpp' => [
            'label'             => __('MPP', 'rankit-agent-ready'),
            'category'          => __('Commerce', 'rankit-agent-ready'),
            'covered_by_plugin' => false,
        ],
        'ucp' => [
            'label'             => __('UCP', 'rankit-agent-ready'),
            'category'          => __('Commerce', 'rankit-agent-ready'),
            'covered_by_plugin' => false,
        ],
        'acp' => [
            'label'             => __('ACP (Agentic Commerce Protocol)', 'rankit-agent-ready'),
            'category'          => __('Commerce', 'rankit-agent-ready'),
            'covered_by_plugin' => false,
        ],
    ];
}

/**
 * Retourne la liste des slugs des checks couverts par le plugin (précochés par défaut).
 *
 * @since 0.9.949
 * @return string[]
 */
function audit_default_checks(): array
{
    $defaults = [];
    foreach (audit_available_checks() as $slug => $info) {
        if (!empty($info['covered_by_plugin'])) {
            $defaults[] = $slug;
        }
    }
    return $defaults;
}

/**
 * Construit l'URL publique du scanner Cloudflare avec les checks sélectionnés.
 *
 * Format : https://isitagentready.com/<domaine>?checks=<csv>
 *
 * @since 0.9.949
 * @param string   $domain Domaine à scanner (sans schéma, ex: "example.com")
 * @param string[] $checks Slugs des checks à effectuer (validés contre la liste blanche)
 * @return string URL complète prête à être ouverte dans un nouvel onglet
 */
function audit_build_public_url(string $domain, array $checks): string
{
    // Sanitization stricte du domaine : on retire schéma, chemin, query.
    $parsed = wp_parse_url($domain);
    if (is_array($parsed) && !empty($parsed['host'])) {
        $domain = $parsed['host'];
    }
    $domain = preg_replace('~[^a-zA-Z0-9._\-]~', '', (string) $domain);

    // Whitelist des checks valides : on ne fait passer dans l'URL que ce qui
    // existe dans audit_available_checks(). Bloque toute injection éventuelle.
    $whitelist = array_keys(audit_available_checks());
    $checks = array_values(array_intersect($checks, $whitelist));

    if (empty($domain)) {
        return RANKAGRE_AUDIT_PUBLIC_URL;
    }
    if (empty($checks)) {
        // Pas de checks → URL sans paramètre, le scanner utilise ses défauts
        return RANKAGRE_AUDIT_PUBLIC_URL . '/' . rawurlencode($domain);
    }

    return RANKAGRE_AUDIT_PUBLIC_URL . '/' . rawurlencode($domain)
         . '?checks=' . rawurlencode(implode(',', $checks));
}

/**
 * Retourne le domaine du site WordPress courant (sans schéma).
 *
 * @since 0.9.949
 * @return string
 */
function audit_current_site_domain(): string
{
    $home_url = home_url('/');
    $parsed = wp_parse_url($home_url);
    return is_array($parsed) && !empty($parsed['host']) ? (string) $parsed['host'] : '';
}

/**
 * Rendu de la section "Audit Agent Readiness" dans le dashboard analytics.
 *
 * Affiche :
 *  - une note explicative sur le scanner Cloudflare officiel
 *  - une liste de cases à cocher groupées par catégorie (7 par défaut cochées)
 *  - un bouton "Lancer l'audit" qui ouvre l'URL dans un nouvel onglet
 *
 * Cette section est rendue dans le tab Dashboard de la page de réglages du plugin
 * uniquement. Aucune charge tant que l'admin ne clique pas sur le bouton.
 *
 * @since 0.9.949
 */
function render_audit_section(): void
{
    $checks = audit_available_checks();
    $defaults = audit_default_checks();
    $domain = audit_current_site_domain();

    // Grouper les checks par catégorie pour l'affichage
    $by_category = [];
    foreach ($checks as $slug => $info) {
        $by_category[$info['category']][$slug] = $info;
    }

    $default_count = count($defaults);
    $total_count = count($checks);
    $quick_url = audit_build_public_url($domain, $defaults);
    ?>
    <details class="rankagre-card rankagre-audit-section">
        <summary class="rankagre-audit-summary">
            <div class="rankagre-audit-summary-main">
                <svg class="rankagre-audit-summary-icon" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
                <div class="rankagre-audit-summary-text">
                    <strong><?php esc_html_e('Audit Agent Readiness (Cloudflare)', 'rankit-agent-ready'); ?></strong>
                    <span class="rankagre-audit-summary-meta">
                        <?php
                        printf(
                            /* translators: 1: nombre de checks couverts par le plugin, 2: nombre total de checks */
                            esc_html__('%1$d checks couverts par le plugin sur %2$d disponibles', 'rankit-agent-ready'),
                            (int) $default_count,
                            (int) $total_count
                        );
                        ?>
                    </span>
                </div>
            </div>
            <div class="rankagre-audit-summary-actions">
                <?php /* v0.9.955 : slot pour la mini-gauge native, peuplée par JS au load via rankagre_get_audit_result. Reste vide tant qu'aucun scan n'a été fait. */ ?>
                <div class="rankagre-audit-mini-gauge" data-rankagre-mini-gauge hidden></div>

                <?php /* v0.9.956 : la loupe du header déclenche maintenant la synchronisation locale
                         au lieu d'ouvrir isitagentready.com. L'accès au scanner Cloudflare reste
                         disponible via le lien dans le texte d'intro (déplié). */ ?>
                <button type="button"
                        class="rankagre-audit-quick-icon"
                        data-rankagre-sync-trigger
                        title="<?php esc_attr_e('Synchroniser le score Agent Readiness', 'rankit-agent-ready'); ?>"
                        aria-label="<?php esc_attr_e('Synchroniser le score Agent Readiness', 'rankit-agent-ready'); ?>">
                    <svg class="rankagre-audit-quick-icon-svg" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/></svg>
                </button>
                <span class="rankagre-audit-summary-expand-hint rankagre-audit-hint-closed">
                    <?php esc_html_e('Déplier ▾', 'rankit-agent-ready'); ?>
                </span>
                <span class="rankagre-audit-summary-expand-hint rankagre-audit-hint-open">
                    <?php esc_html_e('Replier ▴', 'rankit-agent-ready'); ?>
                </span>
            </div>
        </summary>

        <div class="rankagre-audit-body">
            <?php /* v0.9.955 : panneau score natif. Peuplé par JS via rankagre_get_audit_result au load,
                     ou mis à jour après chaque scan via rankagre_run_audit_mcp. */ ?>
            <div class="rankagre-audit-result-panel" data-rankagre-result-panel>
                <div class="rankagre-audit-result-empty" data-rankagre-result-empty>
                    <p>
                        <?php esc_html_e('Aucun audit récent. Cliquez sur « Synchroniser le score » pour lancer un scan via isitagentready.com et afficher le résultat ici.', 'rankit-agent-ready'); ?>
                    </p>
                </div>
                <div class="rankagre-audit-result-loaded" data-rankagre-result-loaded hidden></div>
            </div>

            <?php /* v0.9.960 : zone historique. Peuplée par JS si >= 2 scans
                     existent dans rankagre_audit_history. Affiche les 3 derniers
                     scores avec date relative pour visualiser l'évolution. */ ?>
            <div class="rankagre-audit-history-panel" data-rankagre-history-panel hidden></div>

            <div class="rankagre-audit-sync-bar">
                <button type="button" class="button button-primary rankagre-audit-sync-btn" data-rankagre-sync-btn>
                    <svg class="rankagre-audit-sync-icon" xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/></svg>
                    <span class="rankagre-audit-sync-label" data-rankagre-sync-label>
                        <?php esc_html_e('Synchroniser le score', 'rankit-agent-ready'); ?>
                    </span>
                </button>
                <span class="rankagre-audit-sync-timestamp" data-rankagre-sync-timestamp hidden></span>
            </div>
            <?php
            /* Service externe : le scan envoie l'adresse publique du site à
               isitagentready.com (scanner public de Cloudflare). Consentement
               explicite demandé avant le premier envoi, puis mémorisé. */
            $rankagre_audit_consented = (bool) get_option('rankagre_audit_consent');
            ?>
            <p class="rankagre-audit-consent" data-rankagre-audit-consent style="margin:8px 0 0;font-size:12px;color:#50575e">
                <?php if (!$rankagre_audit_consented) : ?>
                <label>
                    <input type="checkbox" data-rankagre-audit-consent-box>
                    <?php esc_html_e('J\'accepte que l\'adresse publique de mon site soit envoyée à isitagentready.com, le scanner public de Cloudflare, pour l\'analyser. Aucune autre donnée n\'est envoyée.', 'rankit-agent-ready'); ?>
                </label>
                <?php else : ?>
                <?php esc_html_e('La synchronisation envoie l\'adresse publique de votre site à isitagentready.com (scanner public de Cloudflare). Aucune autre donnée n\'est envoyée.', 'rankit-agent-ready'); ?>
                <?php endif; ?>
                <?php esc_html_e('Les conditions d\'utilisation et la politique de confidentialité du service sont indiquées dans la section « External services » du readme.', 'rankit-agent-ready'); ?>
            </p>

            <p class="rankagre-audit-intro">
                <?php
                /* v0.9.956 : le lien d'intro pointe maintenant directement sur
                   l'URL pré-remplie d'isitagentready.com avec les checks du
                   plugin (au lieu de juste la racine). Permet à l'admin curieux
                   de voir le détail sur l'UI Cloudflare avec les bons paramètres. */
                printf(
                    /* translators: %s = lien vers isitagentready.com avec les checks par défaut pré-remplis */
                    esc_html__('Lancez un audit officiel de votre site via %s, le scanner Cloudflare qui vérifie la conformité aux standards AI Agent émergents.', 'rankit-agent-ready'),
                    '<a href="' . esc_url($quick_url) . '" target="_blank" rel="noopener noreferrer"><code>isitagentready.com</code></a>'
                );
                ?>
            </p>

            <div class="rankagre-callout">
                <p>
                    <?php
                    /* v0.9.982 : compteur dynamique. audit_default_checks() retourne
                       tous les checks avec covered_by_plugin = true. Le nombre évolue
                       à chaque release qui ajoute un endpoint (oauth-pr en v0.9.965,
                       agent-skills en v0.9.962, auth.md / oauth-as en v0.9.976+, etc.).
                       Hardcoder le nombre dans la string i18n créait un désync à chaque
                       nouvel ajout. */
                    $rankagre_default_checks_count = count(audit_default_checks());
                    ?>
                    <strong>
                        <?php
                        echo esc_html(sprintf(
                            /* translators: %d = nombre de checks couverts par le plugin (calculé dynamiquement) */
                            _n(
                                'Par défaut, %d check est sélectionné',
                                'Par défaut, %d checks sont sélectionnés',
                                $rankagre_default_checks_count,
                                'rankit-agent-ready'
                            ),
                            $rankagre_default_checks_count
                        ));
                        ?>
                    </strong> —
                    <?php esc_html_e('ceux que Rankit Agent Ready implémente directement. Vous pouvez en sélectionner d\'autres pour tester des standards orthogonaux (OAuth, MCP Server Card, etc.).', 'rankit-agent-ready'); ?>
                </p>
            </div>

            <?php
            // v0.9.952 : URL initiale construite côté serveur avec les checks par
            // défaut (les 7 du plugin). Le JS plus bas met à jour le href dès qu'une
            // case est cochée/décochée, en respectant le format Cloudflare attendu :
            // ?checks=slug1,slug2,slug3 (CSV) — PAS ?checks[]=slug1&checks[]=slug2
            // qui est ce que faisait <form method="get"> et qui faisait échouer le
            // scanner (interprété comme aucun check → tous les 20 par défaut).
            $initial_url = audit_build_public_url($domain, $defaults);

            /* v0.9.985 : refactor — on sépare les checks en 2 groupes pour l'UI.
               - Couverts par le plugin : toujours visibles, présentation compacte
                 sans badges (le contexte de section l'indique déjà).
               - Émergents non couverts : repliés dans un <details> interne, ouverts
                 seulement si l'utilisateur veut tester ces standards orthogonaux.
               Le JS qui construit l'URL ?checks=... fonctionne identiquement : il
               regarde toutes les checkboxes rankagre-audit-check-input, peu importe
               leur section. Les cases "covered" restent cochées par défaut. */
            $covered_by_cat = [];
            $emerging_by_cat = [];
            foreach ($by_category as $cat_label => $cat_checks) {
                foreach ($cat_checks as $slug => $info) {
                    if (!empty($info['covered_by_plugin'])) {
                        $covered_by_cat[$cat_label][$slug] = $info;
                    } else {
                        $emerging_by_cat[$cat_label][$slug] = $info;
                    }
                }
            }
            $covered_total = array_sum(array_map('count', $covered_by_cat));
            $emerging_total = array_sum(array_map('count', $emerging_by_cat));
            ?>
            <div id="rankagre-audit-form">
                <?php /* === BLOC 1 : COUVERTS PAR LE PLUGIN === */ ?>
                <div class="rankagre-audit-covered-block">
                    <p class="rankagre-audit-block-title">
                        <span class="rankagre-audit-block-icon rankagre-audit-block-icon-ok">✓</span>
                        <?php
                        echo esc_html(sprintf(
                            /* translators: %d = nombre de checks couverts par le plugin */
                            _n('%d check couvert par le plugin', '%d checks couverts par le plugin', $covered_total, 'rankit-agent-ready'),
                            $covered_total
                        ));
                        ?>
                        <span class="rankagre-audit-block-sub"><?php esc_html_e('— actifs automatiquement', 'rankit-agent-ready'); ?></span>
                    </p>
                    <?php foreach ($covered_by_cat as $cat_label => $cat_checks) : ?>
                        <fieldset class="rankagre-audit-category rankagre-audit-category-covered">
                            <legend><?php echo esc_html($cat_label); ?></legend>
                            <?php foreach ($cat_checks as $slug => $info) :
                                $field_id = 'rankagre-audit-check-' . esc_attr($slug); ?>
                                <label class="rankagre-audit-check is-covered" for="<?php echo esc_attr($field_id); ?>">
                                    <input type="checkbox"
                                           id="<?php echo esc_attr($field_id); ?>"
                                           class="rankagre-audit-check-input"
                                           value="<?php echo esc_attr($slug); ?>"
                                           checked
                                           data-covered="1">
                                    <span class="rankagre-audit-check-label"><?php echo esc_html($info['label']); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </fieldset>
                    <?php endforeach; ?>
                </div>

                <?php /* === BLOC 2 : ÉMERGENTS NON COUVERTS (replié par défaut) === */ ?>
                <?php if ($emerging_total > 0) : ?>
                <details class="rankagre-audit-emerging-block">
                    <summary class="rankagre-audit-block-title">
                        <span class="rankagre-audit-block-icon rankagre-audit-block-icon-neutral">▸</span>
                        <?php
                        echo esc_html(sprintf(
                            /* translators: %d = nombre de standards émergents non couverts */
                            _n('%d standard émergent non couvert', '%d standards émergents non couverts', $emerging_total, 'rankit-agent-ready'),
                            $emerging_total
                        ));
                        ?>
                        <span class="rankagre-audit-block-sub"><?php esc_html_e('— cochez pour inclure dans le scan officiel', 'rankit-agent-ready'); ?></span>
                    </summary>
                    <?php foreach ($emerging_by_cat as $cat_label => $cat_checks) : ?>
                        <fieldset class="rankagre-audit-category rankagre-audit-category-emerging">
                            <legend><?php echo esc_html($cat_label); ?></legend>
                            <?php foreach ($cat_checks as $slug => $info) :
                                $field_id = 'rankagre-audit-check-' . esc_attr($slug); ?>
                                <label class="rankagre-audit-check" for="<?php echo esc_attr($field_id); ?>">
                                    <input type="checkbox"
                                           id="<?php echo esc_attr($field_id); ?>"
                                           class="rankagre-audit-check-input"
                                           value="<?php echo esc_attr($slug); ?>"
                                           data-covered="0">
                                    <span class="rankagre-audit-check-label"><?php echo esc_html($info['label']); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </fieldset>
                    <?php endforeach; ?>
                </details>
                <?php endif; ?>

                <div class="rankagre-audit-actions">
                    <a id="rankagre-audit-launch-link"
                       href="<?php echo esc_url($initial_url); ?>"
                       target="_blank"
                       rel="noopener noreferrer"
                       data-base-url="<?php echo esc_attr(RANKAGRE_AUDIT_PUBLIC_URL . '/' . $domain); ?>"
                       class="button button-primary button-large rankagre-audit-launch-btn">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align:middle;margin-right:4px"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                        <?php esc_html_e('Lancer l\'audit Cloudflare', 'rankit-agent-ready'); ?>
                    </a>
                    <span class="rankagre-audit-note">
                        <?php esc_html_e('Ouvre isitagentready.com dans un nouvel onglet — le scan prend environ 20 à 30 secondes.', 'rankit-agent-ready'); ?>
                    </span>
                </div>

            </div>
        </div>
    </details>
    <?php
}

/**
 * CSS pour la section Audit Agent Readiness (v0.9.949).
 * Émis uniquement sur la page de réglages du plugin.
 */
add_action('admin_print_styles', function () {
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || $screen->id !== 'toplevel_page_rankit-agent-ready') return;
    ?>
    <?php
});

/**
 * JS de validation côté client : empêche de soumettre si zéro check sélectionné
 * (sinon le scanner utiliserait ses défauts à lui, ce qui peut surprendre l'admin).
 *
 * @since 0.9.949
 */
add_action('admin_print_footer_scripts', function () {
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || $screen->id !== 'toplevel_page_rankit-agent-ready') return;
    ?>
    <?php rankagre_js_open(); ?>
    (function () {
        var container = document.getElementById('rankagre-audit-form');
        if (!container) return;
        var link = document.getElementById('rankagre-audit-launch-link');
        if (!link) return;
        var baseUrl = link.getAttribute('data-base-url') || '';

        /* v0.9.954 : configuration AJAX exposée au JS pour Phase 2 (gauge native).
           Le script frontend (v0.9.955) utilisera window.rankagreAudit.ajaxUrl + nonce
           pour appeler wp_ajax_rankagre_run_audit_mcp et wp_ajax_rankagre_get_audit_result. */
        window.rankagreAudit = {
            ajaxUrl: <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>,
            nonce: <?php echo wp_json_encode(wp_create_nonce('rankagre_audit_nonce')); ?>,
            defaultChecks: <?php echo wp_json_encode(audit_default_checks()); ?>,
        };

        /* v0.9.952 : mise à jour du href du lien à chaque coche/décoche.
           Format Cloudflare strict : ?checks=slug1,slug2,slug3 (CSV).
           Si zéro case cochée, on désactive le lien (sinon Cloudflare lancerait
           ses 20 checks par défaut, ce qui n'est pas ce que l'admin veut). */
        function updateLink() {
            var checked = container.querySelectorAll('.rankagre-audit-check-input:checked');
            var slugs = [];
            checked.forEach(function (cb) { slugs.push(cb.value); });

            if (slugs.length === 0) {
                link.setAttribute('aria-disabled', 'true');
                link.style.pointerEvents = 'none';
                link.style.opacity = '0.5';
                link.setAttribute('href', '#');
                link.setAttribute('title', <?php echo wp_json_encode(__('Veuillez sélectionner au moins un check.', 'rankit-agent-ready')); ?>);
                return;
            }

            link.removeAttribute('aria-disabled');
            link.style.pointerEvents = '';
            link.style.opacity = '';
            link.removeAttribute('title');
            link.setAttribute('href', baseUrl + '?checks=' + encodeURIComponent(slugs.join(',')));
        }

        container.addEventListener('change', function (e) {
            if (e.target && e.target.classList && e.target.classList.contains('rankagre-audit-check-input')) {
                updateLink();
            }
        });

        // Sécurité : intercepter le clic si le lien est désactivé
        link.addEventListener('click', function (e) {
            if (link.getAttribute('aria-disabled') === 'true') {
                e.preventDefault();
                window.alert(<?php echo wp_json_encode(__('Veuillez sélectionner au moins un check à effectuer.', 'rankit-agent-ready')); ?>);
            }
        });

        // Init au load (au cas où des cases auraient été modifiées par script externe)
        updateLink();

        /* =========================================================================
         * v0.9.955 — Phase 2 frontend : gauge native + panneau score + bouton sync
         * =========================================================================
         * Pipeline au load :
         *   1. Appel rankagre_get_audit_result (rapide, sans hit réseau externe)
         *   2. Si résultat présent → render mini-gauge (summary) + panneau (body)
         *   3. Sinon → affichage état vide, attente clic sur "Synchroniser"
         *
         * Pipeline au clic sur Synchroniser :
         *   1. État loading (bouton désactivé + icône qui tourne)
         *   2. Appel rankagre_run_audit_mcp (peut prendre 20-30s)
         *   3. Render des nouvelles données ou affichage erreur
         */

        var miniGaugeEl     = document.querySelector('[data-rankagre-mini-gauge]');
        var resultPanelEl   = document.querySelector('[data-rankagre-result-panel]');
        var resultEmptyEl   = document.querySelector('[data-rankagre-result-empty]');
        var resultLoadedEl  = document.querySelector('[data-rankagre-result-loaded]');
        var historyPanelEl  = document.querySelector('[data-rankagre-history-panel]');
        var syncBtnEl       = document.querySelector('[data-rankagre-sync-btn]');
        var syncLabelEl     = document.querySelector('[data-rankagre-sync-label]');
        var syncTimestampEl = document.querySelector('[data-rankagre-sync-timestamp]');

        if (!miniGaugeEl || !resultPanelEl || !syncBtnEl) return;

        // Labels FR localisés depuis PHP (i18n-friendly)
        var i18n = {
            syncing:         <?php echo wp_json_encode(__('Scan en cours… (20–30s)', 'rankit-agent-ready')); ?>,
            sync:            <?php echo wp_json_encode(__('Synchroniser le score', 'rankit-agent-ready')); ?>,
            lastScan:        <?php
                /* translators: %s = relative timestamp (e.g. "il y a 5 min") */
                echo wp_json_encode(__('Dernier scan : %s', 'rankit-agent-ready')); ?>,
            justNow:         <?php echo wp_json_encode(__('à l\'instant', 'rankit-agent-ready')); ?>,
            minutesAgo:      <?php
                /* translators: %d = number of minutes */
                echo wp_json_encode(__('il y a %d min', 'rankit-agent-ready')); ?>,
            hoursAgo:        <?php
                /* translators: %d = number of hours */
                echo wp_json_encode(__('il y a %d h', 'rankit-agent-ready')); ?>,
            daysAgo:         <?php
                /* translators: %d = number of days */
                echo wp_json_encode(__('il y a %d j', 'rankit-agent-ready')); ?>,
            level:           <?php
                /* translators: %d = numeric Cloudflare level (0-5) */
                echo wp_json_encode(__('Niveau %d', 'rankit-agent-ready')); ?>,
            scoreSuffix:     <?php echo wp_json_encode(__('/100', 'rankit-agent-ready')); ?>,
            cat_discoverability:      <?php echo wp_json_encode(__('Discoverability', 'rankit-agent-ready')); ?>,
            cat_contentAccessibility: <?php echo wp_json_encode(__('Content', 'rankit-agent-ready')); ?>,
            cat_botAccessControl:     <?php echo wp_json_encode(__('Bot Access', 'rankit-agent-ready')); ?>,
            cat_discovery:            <?php echo wp_json_encode(__('Discovery', 'rankit-agent-ready')); ?>,
            cat_commerce:             <?php echo wp_json_encode(__('Commerce', 'rankit-agent-ready')); ?>,
            commerceExcluded:         <?php echo wp_json_encode(__('(hors score)', 'rankit-agent-ready')); ?>,
            errorTitle:      <?php echo wp_json_encode(__('Erreur lors du scan', 'rankit-agent-ready')); ?>,
            consentRequired: <?php echo wp_json_encode(__('Cochez d\'abord la case d\'accord pour envoyer l\'adresse du site à isitagentready.com.', 'rankit-agent-ready')); ?>,
            timeoutError:    <?php echo wp_json_encode(__('Le scan a dépassé 50 secondes sans réponse. Cloudflare peut avoir activé une protection bot. Patientez 1 minute avant de réessayer.', 'rankit-agent-ready')); ?>,
            siteErrorTitle:  <?php echo wp_json_encode(__('Le site cible n\'a pas répondu', 'rankit-agent-ready')); ?>,
            historyTitle:    <?php echo wp_json_encode(__('Évolution récente', 'rankit-agent-ready')); ?>,
            historyEmpty:    <?php echo wp_json_encode(__('Un seul scan effectué — l\'historique apparaîtra après le prochain scan.', 'rankit-agent-ready')); ?>,
            viewOnCloudflare: <?php echo wp_json_encode(__('Voir le détail complet sur Cloudflare', 'rankit-agent-ready')); ?>,
        };

        // === Couleurs alignées strictement sur Cloudflare CSS (oklch → hex) ===
        // Source : https://isitagentready.com/_assets/index.AgIVbe5I.css
        //   --color-score-good    : oklch(72.3% .219 149.579) → vert
        //   --color-score-average : oklch(70.5% .213 47.604)  → orange (votre 62 tombe ici)
        //   --color-score-poor    : oklch(63.7% .237 25.331)  → rouge
        // Seuils strictement alignés sur le JS Cloudflare :
        //   if (e >= 90) good ; else if (e >= 50) average ; else poor

        // Couleurs des niveaux 0-5
        // Note : Cloudflare colore les level 4-5 avec leur orange/rouge de marque
        // (#ff7038, #ff4801) mais pour notre plugin on garde la sémantique habituelle
        // "top = vert" pour ne pas dérouter les utilisateurs WP. Les niveaux 0-3
        // restent fidèles à la palette Cloudflare.
        var levelColors = {
            0: '#a3a3a3',  // gris clair (rien fait)
            1: '#c92a2a',  // rouge (très peu)
            2: '#ea7d2a',  // orange
            3: '#d9962f',  // jaune-orange
            4: '#65a30d',  // vert clair (presque top)
            5: '#1a9c4a'   // vert (top)
        };

        // Couleur du gauge selon score 0-100 (mimétisme strict Cloudflare)
        function scoreColor(s) {
            if (s >= 90) return '#1a9c4a';  // good (vert)
            if (s >= 50) return '#ea7d2a';  // average (orange)
            return '#c92a2a';                // poor (rouge)
        }

        // Échappement HTML basique
        function esc(s) {
            return String(s == null ? '' : s)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
        }

        // Format relatif d'un timestamp ISO
        function formatRelative(iso) {
            if (!iso) return '';
            var t = Date.parse(iso);
            if (isNaN(t)) return '';
            var diff = Math.max(0, Date.now() - t);
            var mins = Math.floor(diff / 60000);
            if (mins < 1) return i18n.justNow;
            if (mins < 60) return i18n.minutesAgo.replace('%d', mins);
            var hrs = Math.floor(mins / 60);
            if (hrs < 24) return i18n.hoursAgo.replace('%d', hrs);
            var days = Math.floor(hrs / 24);
            return i18n.daysAgo.replace('%d', days);
        }

        /* === v0.9.960 : construit le lien vers l'UI Cloudflare pour CE scan ===
           Format : https://isitagentready.com/<domaine>?checks=<csv des slugs>
           Utilise les checks effectivement utilisés (result.enabledChecks) au
           lieu des 7 défaut du plugin, pour que l'admin retrouve exactement
           le même résultat sur Cloudflare. */
        function buildViewOnCloudflareLink(result) {
            if (!result || !result.url) return '';
            var checks = (result.enabledChecks && result.enabledChecks.length)
                ? result.enabledChecks
                : (window.rankagreAudit && window.rankagreAudit.defaultChecks) || [];
            if (!checks.length) return '';

            /* On extrait juste l'hôte de result.url (ex: "linkopresto.com") car
               isitagentready.com attend un domaine, pas une URL complète. */
            var host = '';
            try {
                host = new URL(result.url).host;
            } catch (e) {
                host = String(result.url).replace(/^https?:\/\//, '').replace(/\/.*$/, '');
            }
            if (!host) return '';

            var url = 'https://isitagentready.com/' + encodeURIComponent(host) +
                      '?checks=' + checks.map(encodeURIComponent).join(',');
            return '<a href="' + esc(url) + '" target="_blank" rel="noopener noreferrer"' +
                ' style="display:inline-flex;align-items:center;gap:4px;margin-top:6px;font-size:11px;color:#2271b1;text-decoration:none;width:fit-content">' +
                esc(i18n.viewOnCloudflare) +
                ' <svg xmlns="http://www.w3.org/2000/svg" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 7h10v10"/><path d="M7 17 17 7"/></svg>' +
            '</a>';
        }

        // === Rendu mini-gauge dans le summary ===
        function renderMiniGauge(result) {
            if (!result || !result.success) {
                miniGaugeEl.hidden = true;
                return;
            }
            var overall = result.overall || 0;
            var level = result.level != null ? result.level : 0;
            var color = scoreColor(overall);
            var levelColor = levelColors[level] || '#50575e';
            /* v0.9.958 : pathLength="100" évite les calculs Math.PI sensibles. */
            miniGaugeEl.innerHTML =
                '<svg width="32" height="20" viewBox="0 0 32 20" aria-hidden="true">' +
                '<path d="M 4 18 A 12 12 0 0 1 28 18" fill="none" stroke="#f0f0f1" stroke-width="4" stroke-linecap="round" pathLength="100"/>' +
                '<path d="M 4 18 A 12 12 0 0 1 28 18" fill="none" stroke="' + color + '" stroke-width="4" stroke-linecap="round" pathLength="100"' +
                ' stroke-dasharray="' + overall + ' 100"/>' +
                '</svg>' +
                '<span class="rankagre-audit-mini-gauge-score" style="color:' + color + '">' + overall + '</span>' +
                '<span class="rankagre-audit-mini-gauge-level" style="background:' + levelColor + ';color:#fff">L' + level + '</span>';
            miniGaugeEl.hidden = false;
        }

        // === Rendu du panneau score dans le body ===
        function renderResultPanel(result) {
            if (!result) {
                resultEmptyEl.hidden = false;
                resultLoadedEl.hidden = true;
                return;
            }

            if (result.siteError) {
                resultEmptyEl.hidden = true;
                resultLoadedEl.hidden = false;
                resultLoadedEl.innerHTML =
                    '<div class="rankagre-audit-result-error">' +
                    '<strong>' + esc(i18n.siteErrorTitle) + '</strong>' +
                    'HTTP ' + esc(result.siteError.httpStatus || '?') + ' — ' + esc(result.siteError.statusText || '') +
                    (result.siteError.retryAfter ? '<br>Retry after: ' + esc(result.siteError.retryAfter) : '') +
                    '</div>';
                return;
            }

            if (!result.success) {
                resultEmptyEl.hidden = false;
                resultLoadedEl.hidden = true;
                return;
            }

            var overall = result.overall || 0;
            var level = result.level != null ? result.level : 0;
            var levelName = result.levelName || '';
            var color = scoreColor(overall);
            var levelColor = levelColors[level] || '#50575e';

            /* v0.9.958 : gauge ronde fiable. pathLength="100" normalise le périmètre
               à 100 quel que soit le rayon (évite Math.PI sensible à la précision
               flottante et aux navigateurs). stroke-dasharray="100" + dashoffset
               = (100 - score) donne directement le bon remplissage.
               Pas d'animation transition pour éviter le bug innerHTML+SVG où
               Safari/Firefox ne déclenchent pas la transition si la valeur cible
               est déjà appliquée au moment de l'insertion → SVG vide visuel. */
            var radius = 60;
            var dashOffset = 100 - overall;  // 0 = plein, 100 = vide

            /* v0.9.958 : inline styles sur le wrapper et les éléments critiques
               de la gauge. Défense en profondeur : si une feuille de style du
               plugin est minifiée/cassée par WP Fastest Cache ou un autre plugin,
               la gauge reste correctement dimensionnée et positionnée. */
            var headerHtml =
                '<div class="rankagre-audit-score-header" style="display:flex;align-items:center;gap:24px;padding-bottom:14px;margin-bottom:14px;border-bottom:1px solid #f0f0f1;flex-wrap:wrap">' +
                  '<div class="rankagre-audit-score-gauge" style="position:relative;width:140px;height:140px;flex-shrink:0">' +
                    '<svg width="140" height="140" viewBox="0 0 140 140" class="rankagre-audit-score-gauge-svg" style="display:block;width:140px;height:140px;overflow:visible;transform:rotate(-90deg)" aria-label="Score ' + overall + '/100">' +
                      '<circle cx="70" cy="70" r="' + radius + '" fill="none" stroke="#f0f0f1" stroke-width="12" pathLength="100"/>' +
                      '<circle cx="70" cy="70" r="' + radius + '" fill="none" stroke="' + color + '"' +
                      ' stroke-width="12" stroke-linecap="round" pathLength="100"' +
                      ' stroke-dasharray="100"' +
                      ' stroke-dashoffset="' + dashOffset.toFixed(2) + '"/>' +
                    '</svg>' +
                    '<div class="rankagre-audit-score-text" style="position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;line-height:1">' +
                      '<span style="font-size:38px;font-weight:700;color:' + color + '">' + overall + '</span>' +
                      '<span class="rankagre-audit-score-suffix" style="font-size:14px;font-weight:500;color:#50575e;margin-top:4px">' + esc(i18n.scoreSuffix) + '</span>' +
                    '</div>' +
                  '</div>' +
                  '<div class="rankagre-audit-score-meta" style="display:flex;flex-direction:column;gap:6px">' +
                    '<span class="rankagre-audit-score-level-badge" style="display:inline-flex;align-items:center;padding:5px 14px;border-radius:999px;font-size:13px;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;color:#fff;width:fit-content;background:' + levelColor + '">' +
                      i18n.level.replace('%d', level) +
                    '</span>' +
                    (levelName ? '<span class="rankagre-audit-score-level-name" style="font-size:16px;font-weight:600;color:#1d2327">' + esc(levelName) + '</span>' : '') +
                    (result.url ? '<span class="rankagre-audit-score-url" style="font-size:11px;color:#50575e;font-family:ui-monospace,SFMono-Regular,monospace">' + esc(result.url) + '</span>' : '') +
                    /* v0.9.960 : bouton vers l'UI Cloudflare avec les checks de CE scan
                       (pas les 7 défaut du plugin, mais ce qui a été effectivement scanné).
                       Permet de cliquer pour voir le détail Cloudflare avec messages riches,
                       prompts de fix, evidence headers, etc. */
                    buildViewOnCloudflareLink(result) +
                  '</div>' +
                '</div>';

            // Grille des catégories
            var catsHtml = '<div class="rankagre-audit-checks-grid">';
            var cats = result.categories || {};
            var catOrder = ['discoverability', 'contentAccessibility', 'botAccessControl', 'discovery', 'commerce'];
            catOrder.forEach(function (catKey) {
                var cat = cats[catKey];
                if (!cat) return;
                var label = i18n['cat_' + catKey] || catKey;
                var excludedSuffix = cat.count_in_score === false ? ' <em style="font-weight:400;font-size:10px">' + esc(i18n.commerceExcluded) + '</em>' : '';

                var checks = cat.checks || {};
                var checkSlugs = Object.keys(checks);
                if (checkSlugs.length === 0) return;

                var checksHtml = checkSlugs.map(function (slug) {
                    var c = checks[slug];
                    var status = c.status || 'unable';
                    var message = c.message || '';
                    var iconClass = 'rankagre-audit-cat-check-icon--' + (status === 'unableToCheck' ? 'unable' : status);
                    var iconBg = status === 'pass'    ? '#16a34a'
                               : status === 'fail'    ? '#dc2626'
                               : status === 'neutral' ? '#9ca3af'
                               :                        '#d97706';
                    var icon = status === 'pass'    ? '✓'
                             : status === 'fail'    ? '✗'
                             : status === 'neutral' ? '—'
                             :                        '?';
                    /* v0.9.960 : tooltip natif HTML sur les checks avec un message.
                       Affiche au survol le détail Cloudflare (ex: "No JWKS at /.well-known").
                       Le curseur help indique qu'il y a une info supplémentaire. */
                    var titleAttr = message ? ' title="' + esc(message) + '"' : '';
                    var cursorStyle = message ? ';cursor:help' : '';
                    return '<div class="rankagre-audit-cat-check rankagre-audit-cat-check--' + esc(status) + '"' + titleAttr + ' style="display:flex;align-items:center;gap:6px;font-size:12px;line-height:1.4' + cursorStyle + '">' +
                        '<span class="rankagre-audit-cat-check-icon ' + esc(iconClass) + '" style="flex-shrink:0;width:14px;height:14px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;color:#fff;font-size:9px;font-weight:700;background:' + iconBg + '">' + icon + '</span>' +
                        '<span class="rankagre-audit-cat-check-label">' + esc(slug) + '</span>' +
                    '</div>';
                }).join('');

                var catScore = cat.total_relevant > 0
                    ? '<span class="rankagre-audit-cat-score" style="color:' + scoreColor(cat.score) + '">' + cat.passes + '/' + cat.total_relevant + '</span>'
                    : '';

                catsHtml +=
                    '<div class="rankagre-audit-cat-card">' +
                      '<div class="rankagre-audit-cat-header">' +
                        '<span class="rankagre-audit-cat-name">' + esc(label) + excludedSuffix + '</span>' +
                        catScore +
                      '</div>' +
                      '<div class="rankagre-audit-cat-checks">' + checksHtml + '</div>' +
                    '</div>';
            });
            catsHtml += '</div>';

            resultEmptyEl.hidden = true;
            resultLoadedEl.hidden = false;
            resultLoadedEl.innerHTML = headerHtml + catsHtml;
        }

        // === Mise à jour du timestamp ===
        function updateTimestamp(result) {
            if (!result || !result.scannedAt) {
                syncTimestampEl.hidden = true;
                return;
            }
            syncTimestampEl.textContent = i18n.lastScan.replace('%s', formatRelative(result.scannedAt));
            syncTimestampEl.hidden = false;
        }

        /* === v0.9.960 : rendu du mini-historique des 3 derniers scans ===
           Affiche une barre horizontale avec score + date relative pour chaque
           scan. Si moins de 2 entrées, on n'affiche rien (pas pertinent).
           Inline styles pour résistance au cache CSS minifié. */
        function renderHistory(history) {
            if (!historyPanelEl) return;
            if (!history || !Array.isArray(history) || history.length < 2) {
                historyPanelEl.hidden = true;
                historyPanelEl.innerHTML = '';
                return;
            }

            /* Récupère uniquement les scans réussis (success: true) pour
               éviter de tracer des erreurs siteError comme des "scores 0". */
            var validScans = history.filter(function (h) {
                return h && h.success && typeof h.overall === 'number';
            });
            if (validScans.length < 2) {
                historyPanelEl.hidden = true;
                historyPanelEl.innerHTML = '';
                return;
            }

            /* v0.9.964 : sparkline plus aérée — barres plus larges, plus d'espacement,
               labels en dessous mieux séparés. Conteneur avec marge basse pour pas
               être collé au bouton "Synchroniser le score" qui suit. */
            var orderedScans = validScans.slice().reverse(); // chrono asc
            var maxBarHeight = 48; // px (était 32)
            var barWidth = 36;     // (était 24)
            var barGap = 14;       // (était 8)
            var totalWidth = orderedScans.length * (barWidth + barGap) - barGap;
            var totalHeight = maxBarHeight + 20; // 20 pour le label sous chaque barre

            var barsHtml = orderedScans.map(function (h, i) {
                var height = Math.max(3, Math.round((h.overall / 100) * maxBarHeight));
                var barColor = scoreColor(h.overall);
                var x = i * (barWidth + barGap);
                var y = maxBarHeight - height;
                return '<g>' +
                    '<rect x="' + x + '" y="' + y + '" width="' + barWidth + '" height="' + height + '" rx="3" fill="' + barColor + '"/>' +
                    '<text x="' + (x + barWidth / 2) + '" y="' + (maxBarHeight + 14) + '" text-anchor="middle" font-size="11" fill="#50575e" font-weight="600">' + h.overall + '</text>' +
                '</g>';
            }).join('');

            /* Liste textuelle des scans avec date relative */
            var listHtml = orderedScans.map(function (h) {
                var levelTag = (h.level != null)
                    ? '<span style="font-size:10px;font-weight:600;padding:1px 6px;border-radius:999px;background:' + (levelColors[h.level] || '#a3a3a3') + ';color:#fff">L' + h.level + '</span>'
                    : '';
                return '<li style="display:flex;align-items:center;gap:10px;font-size:13px;padding:6px 0;color:#50575e;border-bottom:1px solid #f0f0f1">' +
                    '<span style="font-weight:700;color:' + scoreColor(h.overall) + ';min-width:36px;font-size:14px">' + h.overall + '</span>' +
                    levelTag +
                    '<span>' + esc(formatRelative(h.scannedAt)) + '</span>' +
                '</li>';
            }).join('');

            historyPanelEl.innerHTML =
                '<div style="margin:20px 0 24px;padding:18px 20px;background:#f9f9f9;border:1px solid #dcdcde;border-radius:8px">' +
                  '<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">' +
                    '<strong style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;color:#2c3338">' + esc(i18n.historyTitle) + '</strong>' +
                  '</div>' +
                  '<div style="display:flex;align-items:flex-start;gap:32px;flex-wrap:wrap">' +
                    '<svg width="' + totalWidth + '" height="' + totalHeight + '" viewBox="0 0 ' + totalWidth + ' ' + totalHeight + '" style="flex-shrink:0">' + barsHtml + '</svg>' +
                    '<ul style="list-style:none;margin:0;padding:0;flex:1;min-width:220px">' + listHtml + '</ul>' +
                  '</div>' +
                '</div>';
            historyPanelEl.hidden = false;
        }

        // === Affichage d'une erreur transport ===
        function renderError(message) {
            resultEmptyEl.hidden = true;
            resultLoadedEl.hidden = false;
            resultLoadedEl.innerHTML =
                '<div class="rankagre-audit-result-error">' +
                '<strong>' + esc(i18n.errorTitle) + '</strong>' +
                esc(message) +
                '</div>';
        }

        // === Helper POST AJAX ===
        function ajaxPost(action, extraData) {
            var body = new URLSearchParams();
            body.append('action', action);
            body.append('nonce', window.rankagreAudit.nonce);
            if (extraData) {
                Object.keys(extraData).forEach(function (k) {
                    body.append(k, extraData[k]);
                });
            }
            return fetch(window.rankagreAudit.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                body: body
            }).then(function (r) { return r.json(); });
        }

        // === Chargement initial : essaye de récupérer le dernier résultat stocké ===
        ajaxPost('rankagre_get_audit_result').then(function (resp) {
            if (resp && resp.success && resp.data && resp.data.last) {
                renderMiniGauge(resp.data.last);
                renderResultPanel(resp.data.last);
                updateTimestamp(resp.data.last);
                renderHistory(resp.data.history);
            }
        }).catch(function () { /* silent — on reste en état vide */ });

        // === Clic sur "Synchroniser le score" (bouton body) ou loupe (header) ===
        var quickIconEl = document.querySelector('[data-rankagre-sync-trigger]');

        function setLoadingState(isLoading) {
            syncBtnEl.disabled = isLoading;
            if (isLoading) {
                syncBtnEl.classList.add('is-loading');
                syncLabelEl.textContent = i18n.syncing;
            } else {
                syncBtnEl.classList.remove('is-loading');
                syncLabelEl.textContent = i18n.sync;
            }
            if (quickIconEl) {
                quickIconEl.disabled = isLoading;
                quickIconEl.classList.toggle('is-loading', isLoading);
            }
        }

        /* v0.9.958 : variables de protection contre doubles-clics et timeouts.
           Scope IIFE, partagées entre tous les handlers de sync. */
        var syncInFlight = false;
        var SYNC_TIMEOUT_MS = 50000;  /* 50s côté JS (le PHP a 45s timeout) */

        function runSync() {
            /* Protection contre les doubles-clics : si une requête est en cours,
               on ignore silencieusement les clics suivants. Évite d'envoyer N
               requêtes à Cloudflare et de déclencher un challenge captcha. */
            if (syncInFlight) {
                return;
            }
            /* Consentement explicite avant le premier envoi à isitagentready.com. */
            var consentBox = document.querySelector('[data-rankagre-audit-consent-box]');
            if (consentBox && !consentBox.checked) {
                renderError(i18n.consentRequired);
                consentBox.focus();
                return;
            }
            syncInFlight = true;
            setLoadingState(true);

            /* AbortController : si la requête PHP plante et ne répond jamais,
               on l'annule après 50s pour débloquer l'UI au lieu de rester
               coincé sur "Scan en cours…" indéfiniment. */
            var controller = null;
            try { controller = new AbortController(); } catch (e) { /* IE/old Safari */ }
            var timeoutId = setTimeout(function () {
                if (controller) controller.abort();
            }, SYNC_TIMEOUT_MS);

            var body = new URLSearchParams();
            body.append('action', 'rankagre_run_audit_mcp');
            body.append('nonce', window.rankagreAudit.nonce);
            if (consentBox && consentBox.checked) {
                body.append('consent', '1');
            }

            fetch(window.rankagreAudit.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                body: body,
                signal: controller ? controller.signal : undefined
            }).then(function (r) { return r.json(); }).then(function (resp) {
                if (resp && resp.success && resp.data) {
                    renderMiniGauge(resp.data);
                    renderResultPanel(resp.data);
                    updateTimestamp(resp.data);
                    /* v0.9.960 : après un scan réussi, on récupère l'historique
                       mis à jour pour rafraîchir la sparkline. Pas critique si
                       cet appel échoue, on n'attend pas le retour. */
                    ajaxPost('rankagre_get_audit_result').then(function (r2) {
                        if (r2 && r2.success && r2.data) {
                            renderHistory(r2.data.history);
                        }
                    }).catch(function () { /* silent */ });
                } else {
                    var msg = (resp && resp.data && resp.data.message) || 'Unknown error';
                    renderError(msg);
                }
            }).catch(function (err) {
                if (err && err.name === 'AbortError') {
                    renderError(i18n.timeoutError);
                } else {
                    renderError(err && err.message ? err.message : 'Network error');
                }
            }).then(function () {
                /* Cleanup garanti même en cas d'erreur — équivalent finally
                   sans la syntaxe Promise.finally (compat plus large). */
                clearTimeout(timeoutId);
                syncInFlight = false;
                setLoadingState(false);
            });
        }

        syncBtnEl.addEventListener('click', runSync);
        if (quickIconEl) {
            quickIconEl.addEventListener('click', function (e) {
                e.preventDefault();
                /* v0.9.956 : si la section est repliée, on la déplie pour montrer
                   le résultat. L'admin voit la progression et le score sans avoir
                   à cliquer une seconde fois. */
                var details = quickIconEl.closest('details');
                if (details && !details.open) {
                    details.open = true;
                }
                runSync();
            });
        }
    })();
    <?php rankagre_js_close(); ?>
    <?php
});

/* ===========================================================================
 * PHASE 2 (v0.9.954) — Backend : appel REST scan + stockage + calcul score
 * ===========================================================================
 *
 * Architecture découverte dans le JS public d'isitagentready.com :
 *
 *   POST https://isitagentready.com/api/scan
 *   Body: { "url": "...", "enabledChecks": ["robotsTxt", "sitemap", ...] }
 *
 *   Réponse JSON (succès) :
 *   {
 *     "url": "...", "scannedAt": "...", "level": 0-5, "levelName": "...",
 *     "isCommerce": bool,
 *     "checks": {
 *       "discoverability": { "robotsTxt": {...}, "sitemap": {...}, ... },
 *       "contentAccessibility": { ... }, "botAccessControl": { ... },
 *       "discovery": { ... }, "commerce": { ... }
 *     }
 *   }
 *
 *   Chaque check : { "status": "pass"|"neutral"|"fail"|"unableToCheck",
 *                    "message": "...", "evidence": [...], "durationMs": int }
 *
 *   Réponse JSON (erreur site) :
 *   { "url": "...", "scannedAt": "...", "siteError": { httpStatus, ... } }
 *
 * Calcul du score (mimétisme strict du JS client Cloudflare) :
 *  - "commerce" est `countInScore: false` → exclu du calcul global
 *  - status "neutral" = exclu du total (ex: pas de WooCommerce → x402 neutral)
 *  - overall = round(passes_pertinents / fails_pertinents * 100)
 */

/**
 * Endpoint REST simple du scanner Cloudflare (découvert dans le code JS public).
 * Accepte POST avec body JSON { url, enabledChecks }, retourne JSON structuré.
 *
 * @since 0.9.954
 */
const RANKAGRE_AUDIT_API_URL = 'https://isitagentready.com/api/scan';

/**
 * Clés WordPress options pour le stockage des résultats d'audit.
 *
 * @since 0.9.954
 */
const RANKAGRE_AUDIT_OPT_LAST = 'rankagre_audit_last_result';
const RANKAGRE_AUDIT_OPT_HISTORY = 'rankagre_audit_history';

/**
 * Transient de rate-limit : empêche de relancer un scan plus d'une fois par 60s.
 *
 * @since 0.9.954
 */
const RANKAGRE_AUDIT_RATE_LIMIT_TRANSIENT = 'rankagre_audit_rate_limit';
const RANKAGRE_AUDIT_RATE_LIMIT_SECONDS = 60;

/**
 * Nombre maximum de résultats conservés dans l'historique.
 *
 * @since 0.9.954
 */
const RANKAGRE_AUDIT_HISTORY_MAX = 3;

/**
 * Enregistrement des hooks AJAX. Capacité requise : `manage_options`.
 *
 * @since 0.9.954
 */
add_action('wp_ajax_rankagre_run_audit_mcp', __NAMESPACE__ . '\\handle_ajax_run_audit');
add_action('wp_ajax_rankagre_get_audit_result', __NAMESPACE__ . '\\handle_ajax_get_result');

/**
 * Endpoint AJAX : déclenche un scan via l'API publique isitagentready.com.
 *
 * Pipeline :
 *  1. Capability check + nonce
 *  2. Rate limit (60s/user via transient)
 *  3. Construction du payload (URL site + checks par défaut, ou checks fournis)
 *  4. POST `wp_remote_post` avec timeout 45s
 *  5. Parsing défensif de la réponse
 *  6. Calcul du score (overall + par catégorie)
 *  7. Stockage en option (last + history)
 *  8. Retour JSON au client
 *
 * @since 0.9.954
 * @return void Termine via wp_send_json_*
 */
function handle_ajax_run_audit(): void
{
    // ===== Sécurité : capacité + nonce =====
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => __('Permissions insuffisantes.', 'rankit-agent-ready')], 403);
    }
    check_ajax_referer('rankagre_audit_nonce', 'nonce');

    // ===== Consentement (service externe) =====
    // Aucun envoi à isitagentready.com sans accord explicite de l'administrateur,
    // donné une fois via la case à cocher puis mémorisé.
    if (!get_option('rankagre_audit_consent')) {
        if (empty($_POST['consent'])) {
            wp_send_json_error([
                'message' => __('Cochez d\'abord la case d\'accord pour envoyer l\'adresse du site à isitagentready.com.', 'rankit-agent-ready'),
                'code'    => 'consent_required',
            ], 400);
        }
        update_option('rankagre_audit_consent', 1, false);
    }

    // ===== Rate limit =====
    $rate_key = RANKAGRE_AUDIT_RATE_LIMIT_TRANSIENT . '_' . get_current_user_id();
    if (get_transient($rate_key)) {
        wp_send_json_error([
            'message' => __('Veuillez patienter au moins 60 secondes entre deux audits.', 'rankit-agent-ready'),
            'code'    => 'rate_limited',
        ], 429);
    }
    set_transient($rate_key, time(), RANKAGRE_AUDIT_RATE_LIMIT_SECONDS);

    // ===== Construction du payload =====
    // Domain : home_url() avec schema (l'API veut une URL complète)
    $site_url = esc_url_raw(home_url('/'));

    // Checks : récupère ceux passés en POST (whitelist) ou utilise les défauts
    $checks = audit_default_checks();
    if (!empty($_POST['checks']) && is_array($_POST['checks'])) {
        $raw = array_map('sanitize_text_field', wp_unslash($_POST['checks']));
        $whitelist = array_keys(audit_available_checks());
        $filtered = array_values(array_intersect($raw, $whitelist));
        if (!empty($filtered)) {
            $checks = $filtered;
        }
    }

    $payload = [
        'url'           => $site_url,
        'enabledChecks' => $checks,
    ];

    // ===== Appel HTTP =====
    $response = wp_remote_post(RANKAGRE_AUDIT_API_URL, [
        'timeout'   => 45,
        'headers'   => [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
            'User-Agent'   => 'WP-Agent-Ready/' . (defined('RANKAGRE_VERSION') ? RANKAGRE_VERSION : 'dev') . ' (+' . esc_url_raw(home_url('/')) . ')',
        ],
        'body'      => wp_json_encode($payload),
        'sslverify' => true,
    ]);

    if (is_wp_error($response)) {
        // Erreur transport (timeout, DNS, etc.)
        wp_send_json_error([
            'message' => sprintf(
                /* translators: %s = message d'erreur technique */
                __('Erreur lors de l\'appel à isitagentready.com : %s', 'rankit-agent-ready'),
                $response->get_error_message()
            ),
            'code'    => 'transport_error',
        ], 502);
    }

    $http_status = (int) wp_remote_retrieve_response_code($response);
    $body        = wp_remote_retrieve_body($response);

    if ($http_status !== 200) {
        wp_send_json_error([
            'message'     => sprintf(
                /* translators: %d = code HTTP */
                __('isitagentready.com a retourné un statut HTTP %d.', 'rankit-agent-ready'),
                $http_status
            ),
            'code'        => 'http_error',
            'http_status' => $http_status,
            'body'        => substr($body, 0, 500),
        ], 502);
    }

    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        wp_send_json_error([
            'message' => __('Réponse non-JSON depuis isitagentready.com.', 'rankit-agent-ready'),
            'code'    => 'invalid_json',
            'body'    => substr($body, 0, 500),
        ], 502);
    }

    // ===== Cas erreur site : siteError présent =====
    // Le site était inaccessible / a renvoyé 403/429/500 — pas un échec d'audit
    // mais une erreur réseau cible. On stocke ce résultat aussi.
    if (isset($decoded['siteError']) && is_array($decoded['siteError'])) {
        $error_result = [
            'success'      => false,
            'scannedAt'    => sanitize_text_field((string) ($decoded['scannedAt'] ?? gmdate('c'))),
            'url'          => sanitize_text_field((string) ($decoded['url'] ?? $site_url)),
            'siteError'    => audit_normalize_site_error($decoded['siteError']),
            'enabledChecks' => $checks,
        ];
        audit_store_result($error_result);
        wp_send_json_success($error_result);
    }

    // ===== Cas nominal : normalisation + calcul score =====
    $normalized = audit_normalize_response($decoded, $checks);
    audit_store_result($normalized);

    wp_send_json_success($normalized);
}

/**
 * Endpoint AJAX léger : retourne juste le dernier résultat stocké (sans relancer
 * de scan). Utilisé par le frontend pour afficher la gauge sans hit réseau.
 *
 * @since 0.9.954
 * @return void
 */
function handle_ajax_get_result(): void
{
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => __('Permissions insuffisantes.', 'rankit-agent-ready')], 403);
    }
    check_ajax_referer('rankagre_audit_nonce', 'nonce');

    $last = get_option(RANKAGRE_AUDIT_OPT_LAST, null);
    $history = get_option(RANKAGRE_AUDIT_OPT_HISTORY, []);

    wp_send_json_success([
        'last'    => $last,
        'history' => is_array($history) ? $history : [],
    ]);
}

/**
 * Normalise une réponse de succès du scanner en un format stable, calcule
 * le score overall + par catégorie, et conserve les détails par check.
 *
 * Mimétise STRICTEMENT le calcul du JS client Cloudflare (fonction `at` dans
 * le code public, vue ligne ~XXX). Règles :
 *  - Catégorie "commerce" exclue du calcul global (`countInScore: false`)
 *  - status "neutral" exclu du total (ex: "x402 non applicable")
 *  - overall = round(passes / total_pertinent * 100)
 *  - score catégorie = round(passes / total_pertinent * 100)
 *
 * @since 0.9.954
 * @param array    $raw    Réponse JSON décodée
 * @param string[] $checks Checks demandés (pour info dans le stockage)
 * @return array Résultat normalisé prêt à stocker / afficher
 */
function audit_normalize_response(array $raw, array $checks): array
{
    $checks_by_category = isset($raw['checks']) && is_array($raw['checks']) ? $raw['checks'] : [];

    // Catégories canoniques retournées par l'API (et leur impact sur le score)
    $category_meta = [
        'discoverability'      => ['count_in_score' => true],
        'contentAccessibility' => ['count_in_score' => true],
        'botAccessControl'     => ['count_in_score' => true],
        'discovery'            => ['count_in_score' => true],
        'commerce'             => ['count_in_score' => false],
    ];

    $total_passes  = 0;
    $total_failing = 0;
    $categories_out = [];

    foreach ($category_meta as $cat_key => $meta) {
        $cat_checks = isset($checks_by_category[$cat_key]) && is_array($checks_by_category[$cat_key])
            ? $checks_by_category[$cat_key]
            : [];

        $passes  = 0;
        $neutral = 0;
        $fails   = 0;
        $details = [];

        foreach ($cat_checks as $slug => $check) {
            if (!is_array($check)) continue;
            $status = isset($check['status']) ? (string) $check['status'] : 'unableToCheck';

            if ($status === 'pass') {
                $passes++;
            } elseif ($status === 'neutral') {
                $neutral++;
            } else {
                $fails++;
            }

            $details[(string) $slug] = [
                'status'  => sanitize_text_field($status),
                'message' => isset($check['message']) ? sanitize_text_field((string) $check['message']) : '',
            ];
        }

        $relevant = $passes + $fails; // neutral exclu
        $cat_score = $relevant > 0 ? (int) round(($passes / $relevant) * 100) : 0;

        if ($meta['count_in_score']) {
            $total_passes  += $passes;
            $total_failing += $fails;
        }

        $categories_out[$cat_key] = [
            'score'           => $cat_score,
            'passes'          => $passes,
            'fails'           => $fails,
            'neutral'         => $neutral,
            'total_relevant'  => $relevant,
            'checks'          => $details,
            'count_in_score'  => (bool) $meta['count_in_score'],
        ];
    }

    $total_relevant = $total_passes + $total_failing;
    $overall = $total_relevant > 0 ? (int) round(($total_passes / $total_relevant) * 100) : 0;

    return [
        'success'       => true,
        'scannedAt'     => sanitize_text_field((string) ($raw['scannedAt'] ?? gmdate('c'))),
        'url'           => esc_url_raw((string) ($raw['url'] ?? home_url('/'))),
        'level'         => isset($raw['level']) ? (int) $raw['level'] : 0,
        'levelName'     => sanitize_text_field((string) ($raw['levelName'] ?? '')),
        'isCommerce'    => !empty($raw['isCommerce']),
        'overall'       => $overall,
        'total_passes'  => $total_passes,
        'total_relevant' => $total_relevant,
        'categories'    => $categories_out,
        'enabledChecks' => $checks,
    ];
}

/**
 * Normalise un siteError pour un stockage propre.
 *
 * @since 0.9.954
 * @param array $err Block siteError de la réponse API
 * @return array
 */
function audit_normalize_site_error(array $err): array
{
    return [
        'httpStatus'  => isset($err['httpStatus']) ? (int) $err['httpStatus'] : 0,
        'statusText'  => isset($err['statusText']) ? sanitize_text_field((string) $err['statusText']) : '',
        'bodyPreview' => isset($err['bodyPreview']) ? sanitize_textarea_field((string) $err['bodyPreview']) : '',
        'retryAfter'  => isset($err['retryAfter']) ? sanitize_text_field((string) $err['retryAfter']) : '',
    ];
}

/**
 * Stocke un résultat d'audit en BDD :
 *  - RANKAGRE_AUDIT_OPT_LAST : le dernier résultat (pour affichage rapide)
 *  - RANKAGRE_AUDIT_OPT_HISTORY : tableau des N derniers (pour évolution future)
 *
 * @since 0.9.954
 * @param array $result Résultat normalisé via audit_normalize_response()
 * @return void
 */
function audit_store_result(array $result): void
{
    // Pas d'autoload du gros payload pour ne pas alourdir chaque page load
    update_option(RANKAGRE_AUDIT_OPT_LAST, $result, false);

    $history = get_option(RANKAGRE_AUDIT_OPT_HISTORY, []);
    if (!is_array($history)) {
        $history = [];
    }

    // Entrée historique minimale (sans le détail complet des checks pour rester léger)
    $entry = [
        'scannedAt'     => $result['scannedAt'] ?? gmdate('c'),
        'success'       => !empty($result['success']),
        'overall'       => $result['overall'] ?? null,
        'level'         => $result['level'] ?? null,
        'levelName'     => $result['levelName'] ?? '',
        'enabledChecks' => $result['enabledChecks'] ?? [],
    ];

    array_unshift($history, $entry);
    if (count($history) > RANKAGRE_AUDIT_HISTORY_MAX) {
        $history = array_slice($history, 0, RANKAGRE_AUDIT_HISTORY_MAX);
    }

    update_option(RANKAGRE_AUDIT_OPT_HISTORY, $history, false);
}
