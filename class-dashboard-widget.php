<?php
/**
 * ============================================================================
 *  Rankit Agent Ready : Dashboard Widget (admin)
 * ============================================================================
 *
 * Ajoute un widget dans le tableau de bord WordPress (wp-admin/index.php) qui
 * résume l'activité des bots IA sur les 7 derniers jours :
 *
 *   • KPI principal : hits totaux 7 jours
 *   • Évolution vs 7 jours précédents (delta %)
 *   • Top 3 bots IA actifs
 *   • Top 3 articles consultés
 *   • Lien direct vers le dashboard complet
 *
 * Le widget est visible uniquement par les utilisateurs avec `manage_options`
 * (admin et super-admin), comme la page de réglages du plugin. L'utilisateur
 * peut le masquer via le panneau Options d'écran natif WordPress (preserve
 * les préférences user-level).
 *
 * v0.9.910 : nouvelle feature polish UX, ajout au dashboard admin pour
 * améliorer la visibilité du plugin sans intrusion (pas de notice agressive,
 * juste un widget qui répond à la question naturelle de l'admin : "qu'est-ce
 * que les IA font sur mon site ?").
 *
 * @package RankitAgentReady
 * @since 0.9.910
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) exit;

/**
 * Hook principal : enregistre le widget dans le tableau de bord.
 *
 * On utilise wp_dashboard_setup qui se déclenche à la construction du
 * dashboard, après que WordPress ait préparé son propre tableau de widgets.
 * Le widget est ajouté par défaut dans la colonne principale ; les
 * utilisateurs peuvent le déplacer/masquer via les Options d'écran.
 */
add_action('wp_dashboard_setup', __NAMESPACE__ . '\\register_dashboard_widget');

function register_dashboard_widget(): void
{
    // Capacité : seuls les admins voient le widget (cohérent avec la page
    // de réglages du plugin qui requiert manage_options).
    if (!current_user_can('manage_options')) return;

    /* Filtre dev pour désactiver le widget sans toucher au code, ex: si
       un admin trouve son dashboard trop chargé. Par défaut activé. */
    if (!apply_filters('rankagre_dashboard_widget_enabled', true)) {
        return;
    }

    wp_add_dashboard_widget(
        'rankagre_dashboard_widget',                                      // ID DOM (préfixé rankagre_)
        __('Rankit Agent Ready · Activité IA', 'rankit-agent-ready'),        // Titre visible
        __NAMESPACE__ . '\\render_dashboard_widget'                    // Callback de rendu
    );
}

/**
 * Rendu du widget.
 *
 * Stratégie de performance : tout le calcul se fait dans une seule lecture
 * de get_analytics_data() qui agrège déjà les hits par bot et par article.
 * Aucune requête SQL ad-hoc ici, on consomme uniquement la sortie déjà
 * calculée et cachée par le système d'analytics.
 *
 * Affichage en CSS inline pour ne pas dépendre d'un .css externe enregistré
 * sur le hook admin_enqueue_scripts spécifique au dashboard (compatibilité
 * maximale, fonctionne même si un autre plugin pollue les styles).
 */
function render_dashboard_widget(): void
{
    /* === Récupération des données ===
       Période 7 jours pour rester focus sur l'activité récente.
       get_analytics_data() retourne {total, by_bot, daily, top_posts, coverage}. */
    if (!function_exists(__NAMESPACE__ . '\\get_analytics_data')) {
        echo '<p>' . esc_html__('Module analytics non disponible.', 'rankit-agent-ready') . '</p>';
        return;
    }

    $data_7d = get_analytics_data(7);
    $data_14d = get_analytics_data(14);

    $total_7d = (int) ($data_7d['total'] ?? 0);
    $total_14d = (int) ($data_14d['total'] ?? 0);
    $total_prev_7d = max(0, $total_14d - $total_7d); // hits sur jours -14 à -7

    /* Calcul du delta % vs semaine précédente.
       Cas limite : si total_prev_7d == 0 ET total_7d > 0, on affiche "nouveau"
       au lieu d'un infinity%, qui n'a pas de sens visuel. */
    $delta_pct = null;
    $delta_label = '';
    $delta_color = '#6b7280';
    if ($total_prev_7d > 0) {
        $delta_pct = round((($total_7d - $total_prev_7d) / $total_prev_7d) * 100);
        $delta_label = sprintf('%+d%%', $delta_pct);
        $delta_color = $delta_pct > 5 ? '#15803d' : ($delta_pct < -5 ? '#b91c1c' : '#6b7280');
    } elseif ($total_7d > 0) {
        $delta_label = __('nouveau', 'rankit-agent-ready');
        $delta_color = '#15803d';
    }

    /* Top 3 bots actifs sur 7 jours (déjà trié desc par get_analytics_data). */
    $top_bots = array_slice($data_7d['by_bot'] ?? [], 0, 3, true);

    /* Top 3 articles consultés sur 7 jours.
       Le format top_posts est : [post_id => ['title' => ..., 'url' => ...,
       'total' => N, 'by_bot' => [...]]]
       On prend les 3 premiers (déjà triés desc par 'total'). */
    $top_posts = array_slice($data_7d['top_posts'] ?? [], 0, 3, true);

    $coverage = $data_7d['coverage'] ?? ['covered' => 0, 'total' => 0, 'percent' => 0];

    $settings_url = admin_url('admin.php?page=rankit-agent-ready');
    $analytics_url = admin_url('admin.php?page=rankit-agent-ready#dashboard');

    /* === Rendu HTML ===
       Style inline pour autonomie maximale du widget. Toutes les couleurs
       restent dans les nuances acceptées par WP (gris, bleu wp-admin,
       success green, warn red). */
    ?>

    <div class="rankagre-dw-wrap">

        <!-- Hero : KPI principal hits 7 jours + delta -->
        <div class="rankagre-dw-hero">
            <span class="rankagre-dw-hero-num"><?php echo esc_html(number_format_i18n($total_7d)); ?></span>
            <span class="rankagre-dw-hero-unit"><?php esc_html_e('hits IA sur 7 jours', 'rankit-agent-ready'); ?></span>
            <?php if ($delta_label !== '') : ?>
                <span class="rankagre-dw-hero-delta" style="color:<?php echo esc_attr($delta_color); ?>;">
                    <?php echo esc_html($delta_label); ?>
                </span>
            <?php endif; ?>
        </div>

        <!-- Top 3 bots -->
        <div class="rankagre-dw-section">
            <h4><?php esc_html_e('Top crawlers IA', 'rankit-agent-ready'); ?></h4>
            <?php if (empty($top_bots)) : ?>
                <div class="rankagre-dw-empty">
                    <?php esc_html_e('Aucun hit détecté sur les 7 derniers jours.', 'rankit-agent-ready'); ?>
                </div>
            <?php else : ?>
                <?php foreach ($top_bots as $bot_name => $bot_hits) :
                    $bot_color = get_bot_color($bot_name);
                ?>
                    <div class="rankagre-dw-row">
                        <span class="rankagre-dw-row-label">
                            <span class="rankagre-dw-row-dot" style="background:<?php echo esc_attr($bot_color); ?>;"></span>
                            <span class="rankagre-dw-row-text"><?php echo esc_html($bot_name); ?></span>
                        </span>
                        <span class="rankagre-dw-row-value"><?php echo esc_html(number_format_i18n((int) $bot_hits)); ?></span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <!-- Top 3 articles -->
        <?php if (!empty($top_posts)) : ?>
            <div class="rankagre-dw-section">
                <h4><?php esc_html_e('Articles les plus consultés', 'rankit-agent-ready'); ?></h4>
                <?php foreach ($top_posts as $post_id => $post_data) :
                    $title = $post_data['title'] ?? __('(sans titre)', 'rankit-agent-ready');
                    $hits = (int) ($post_data['total'] ?? 0);
                    $edit_url = get_edit_post_link($post_id);
                ?>
                    <div class="rankagre-dw-row">
                        <span class="rankagre-dw-row-label">
                            <span class="rankagre-dw-row-text">
                                <?php if ($edit_url) : ?>
                                    <a href="<?php echo esc_url($edit_url); ?>" title="<?php echo esc_attr($title); ?>"><?php echo esc_html($title); ?></a>
                                <?php else : ?>
                                    <?php echo esc_html($title); ?>
                                <?php endif; ?>
                            </span>
                        </span>
                        <span class="rankagre-dw-row-value"><?php echo esc_html(number_format_i18n($hits)); ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- Footer : couverture + lien dashboard -->
        <div class="rankagre-dw-footer">
            <span class="rankagre-dw-coverage">
                <?php
                printf(
                    /* translators: 1: nombre articles touchés, 2: total publiés, 3: pourcentage */
                    esc_html__('Couverture : %1$s / %2$s articles (%3$s%%)', 'rankit-agent-ready'),
                    '<strong>' . esc_html(number_format_i18n((int) $coverage['covered'])) . '</strong>',
                    esc_html(number_format_i18n((int) $coverage['total'])),
                    esc_html((string) $coverage['percent'])
                );
                ?>
            </span>
            <a href="<?php echo esc_url($analytics_url); ?>" class="rankagre-dw-cta">
                <?php esc_html_e('Détails', 'rankit-agent-ready'); ?>
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
            </a>
        </div>

    </div>
    <?php
}

/**
 * Retourne la couleur associée à un bot IA pour le pastille du widget.
 *
 * Aligné sur la charte BOT_COLORS du dashboard.html de l'observatoire
 * pour cohérence visuelle entre admin et site public. Couleurs groupées
 * par vendor (Anthropic saumon, OpenAI vert, Google bleu, etc.).
 *
 * @param string $bot Nom du bot (ex: 'ClaudeBot', 'GPTBot').
 * @return string Couleur HEX.
 */
function get_bot_color(string $bot): string
{
    static $colors = [
        // Anthropic — saumon
        'ClaudeBot'          => '#d97757',
        'Claude-SearchBot'   => '#b8623f',
        'Claude-User'        => '#e89980',
        // OpenAI — vert teal
        'GPTBot'             => '#10a37f',
        'OAI-SearchBot'      => '#0d7b5f',
        'ChatGPT-User'       => '#3dc59f',
        // Perplexity — cyan
        'PerplexityBot'      => '#22b8cd',
        'Perplexity-User'    => '#4ec9d8',
        // Meta — bleu
        'Meta-ExternalAgent' => '#1877f2',
        // Google — bleus
        'Google-Extended'    => '#1c69ff',
        'Gemini'             => '#5e8aff',
        'GoogleOther'        => '#8ab4f8',
        'Googlebot'          => '#4285f4',
        // Autres training
        'Bytespider'         => '#fe2c55',
        'DeepSeekBot'        => '#7c3aed',
        'MistralAI-User'     => '#fa520f',
        'cohere-ai'          => '#39594d',
        'CCBot'              => '#a78bfa',
        'Amazonbot'          => '#ff9900',
        'Applebot-Extended'  => '#1d1d1f',
        // RAG niches
        'DuckAssistBot'      => '#de5833',
        'YouBot'             => '#651fff',
        // Autres
        'Grok'               => '#0a0a0a',
        'BraveSearch'        => '#fb542b',
        'IbouBot'            => '#16a34a', // vert Ibou (search engine européen souverain)
    ];

    return $colors[$bot] ?? '#6b7280';
}
