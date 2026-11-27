<?php
/**
 * ============================================================================
 *  MARKDOWN FOR AGENTS : META BOX ÉDITEUR
 * ============================================================================
 *
 * Ajoute une meta box dans l'éditeur (Gutenberg classique + Classic Editor)
 * de chaque article et page pour permettre un contrôle granulaire par-article :
 *
 *  1. Servir cet article en Markdown aux IA ? (oui par défaut, peut être désactivé)
 *  2. Markdown personnalisé : si rempli, ce contenu remplace la conversion auto
 *  3. Bots à exclure spécifiquement pour cet article (multi-select)
 *
 * Architecture :
 *  - 3 post meta : _rankagre_exclude (bool), _rankagre_custom_md (string), _rankagre_excluded_bots (array)
 *  - register_meta() pour la compatibilité Gutenberg + REST API
 *  - Meta box classique (compatible avec ou sans Gutenberg)
 *  - Hooks de sauvegarde sécurisés (nonce, capability, autosave guard)
 *  - Branchements sur les filtres existants pour appliquer les exclusions
 *
 * @package RankitAgentReady
 * @since 2.15.0
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) exit;

const RANKAGRE_META_EXCLUDE = '_rankagre_exclude';
const RANKAGRE_META_CUSTOM_MD = '_rankagre_custom_md';
const RANKAGRE_META_EXCLUDED_BOTS = '_rankagre_excluded_bots';
// v1.0.0-rc1 : meta liées au widget "Résumer avec une IA"
const RANKAGRE_META_EXCLUDE_SUMMARIZE = '_rankagre_exclude_summarize';
const RANKAGRE_META_CUSTOM_SUMMARIZE_LABEL = '_rankagre_custom_summarize_label';
const RANKAGRE_META_HIDE_GOOGLE_SOURCE = '_rankagre_hide_google_source';

/**
 * Taille maximale (en octets) du Markdown personnalisé par-article.
 *
 * Plafond dur de 256 Ko, suffisant pour un article très long (un livre entier
 * fait moins de 1 Mo en Markdown brut). Ce cap protège contre :
 *  1) la saturation disque si un éditeur colle accidentellement du contenu énorme
 *     (ex. dump SQL, image base64) dans le champ "Markdown personnalisé"
 *  2) les pics mémoire à la sérialisation de la post_meta en BDD
 *  3) les écritures de fichiers .md gigantesques sur disque au save_post
 *
 * Filtrable pour les sites qui ont un besoin légitime de Markdown plus long.
 *
 * @since 0.6.2
 */
const RANKAGRE_META_CUSTOM_MD_MAX_SIZE = 262144; // 256 * 1024 octets

/**
 * Assainit le Markdown personnalisé d'un article (meta box et REST).
 *
 * - wp_kses_post() : retire tout HTML non autorisé dans un contenu d'article
 *   (scripts, gestionnaires d'événements, iframes…). Le texte Markdown, qui
 *   n'est pas du HTML, est conservé tel quel ;
 * - caractères de contrôle supprimés (sauf tabulation et sauts de ligne) ;
 * - taille plafonnée (anti-saturation de la base).
 */
function sanitize_custom_markdown($value): string
{
    $value = wp_kses_post((string) $value);
    $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
    $max = (int) apply_filters('rankagre_custom_md_max_size', RANKAGRE_META_CUSTOM_MD_MAX_SIZE);
    if ($max > 0 && strlen($value) > $max) {
        $value = substr($value, 0, $max);
    }
    return $value;
}

/**
 * Enregistre les post_meta pour la compatibilité Gutenberg + REST API.
 * Les meta sont en single (une valeur par post) et avec sanitize callback.
 */
add_action('init', function () {
    $post_types = apply_filters('rankagre_post_types', ['post', 'page']);

    foreach ($post_types as $post_type) {
        register_post_meta($post_type, RANKAGRE_META_EXCLUDE, [
            'type' => 'boolean',
            'description' => 'Exclude this post from Markdown serving',
            'single' => true,
            'default' => false,
            'show_in_rest' => ['schema' => ['context' => ['edit']]], // lisible uniquement par qui peut modifier le contenu
            /* v0.9.930 : check granulaire par post au lieu de la cap globale
               'edit_posts'. Un Author ne pourra plus modifier les meta d'un
               post qui ne lui appartient pas via REST forgé. WP applique le
               même check côté REST, donc c'est de la défense en profondeur. */
            'auth_callback' => function ($allowed, $meta_key, $object_id, $user_id) {
                return user_can($user_id, 'edit_post', $object_id);
            },
        ]);

        register_post_meta($post_type, RANKAGRE_META_CUSTOM_MD, [
            'type' => 'string',
            'description' => 'Custom Markdown content (replaces auto-conversion)',
            'single' => true,
            'default' => '',
            'show_in_rest' => ['schema' => ['context' => ['edit']]], // lisible uniquement par qui peut modifier le contenu
            'sanitize_callback' => function ($value) {
                return sanitize_custom_markdown((string) $value);
            },
            'auth_callback' => function ($allowed, $meta_key, $object_id, $user_id) {
                return user_can($user_id, 'edit_post', $object_id);
            },
        ]);

        register_post_meta($post_type, RANKAGRE_META_EXCLUDED_BOTS, [
            'type' => 'array',
            'description' => 'List of bots to exclude for this post',
            'single' => true,
            'default' => [],
            'show_in_rest' => [
                'schema' => [
                    'context' => ['edit'],
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
            ],
            'auth_callback' => function ($allowed, $meta_key, $object_id, $user_id) {
                return user_can($user_id, 'edit_post', $object_id);
            },
        ]);

        // v1.0.0-rc1 : meta du widget "Résumer avec une IA"
        // 1) Exclusion du widget sur ce post
        register_post_meta($post_type, RANKAGRE_META_EXCLUDE_SUMMARIZE, [
            'type' => 'boolean',
            'description' => 'Hide the "Summarize with AI" widget on this post',
            'single' => true,
            'default' => false,
            'show_in_rest' => ['schema' => ['context' => ['edit']]], // lisible uniquement par qui peut modifier le contenu
            'auth_callback' => function ($allowed, $meta_key, $object_id, $user_id) {
                return user_can($user_id, 'edit_post', $object_id);
            },
        ]);

        // 2) Label personnalisé pour le widget sur ce post (override global setting)
        register_post_meta($post_type, RANKAGRE_META_CUSTOM_SUMMARIZE_LABEL, [
            'type' => 'string',
            'description' => 'Custom label for the "Summarize" widget on this post',
            'single' => true,
            'default' => '',
            'show_in_rest' => ['schema' => ['context' => ['edit']]], // lisible uniquement par qui peut modifier le contenu
            'sanitize_callback' => function ($value) {
                $value = sanitize_text_field((string) $value);
                if (mb_strlen($value) > 200) $value = mb_substr($value, 0, 200);
                return $value;
            },
            'auth_callback' => function ($allowed, $meta_key, $object_id, $user_id) {
                return user_can($user_id, 'edit_post', $object_id);
            },
        ]);

        // 3) Masquer le bouton "Sources préférées Google" sur ce post
        register_post_meta($post_type, RANKAGRE_META_HIDE_GOOGLE_SOURCE, [
            'type' => 'boolean',
            'description' => 'Hide the Google preferred sources button on this post',
            'single' => true,
            'default' => false,
            'show_in_rest' => ['schema' => ['context' => ['edit']]], // lisible uniquement par qui peut modifier le contenu
            'auth_callback' => function ($allowed, $meta_key, $object_id, $user_id) {
                return user_can($user_id, 'edit_post', $object_id);
            },
        ]);
    }
});

/**
 * Enregistre la meta box pour les types de posts configurés.
 *
 * Note v0.7.12 : la pill « Soutenir » avait été placée dans le titre de la metabox
 * en v0.7.10, mais cassait le rendu (titre passant à 2 lignes dans la sidebar étroite,
 * boutons WordPress ⌃ ⌄ ▲ décalés). On revient à un titre simple et la sollicitation
 * de don est désormais dans le corps de la metabox, en premier élément, sous forme
 * d'un lien texte discret (cf. render_post_meta_box ci-dessous).
 */
add_action('add_meta_boxes', function () {
    $post_types = apply_filters('rankagre_post_types', ['post', 'page']);

    foreach ($post_types as $post_type) {
        add_meta_box(
            'rankagre_post_settings',
            __('Rankit Agent Ready', 'rankit-agent-ready'),
            __NAMESPACE__ . '\\render_post_meta_box',
            $post_type,
            'side',
            'default'
        );
    }
});

/**
 * Rend la meta box (3 contrôles : exclure, custom MD, bots à exclure).
 */
function render_post_meta_box(\WP_Post $post): void
{
    wp_nonce_field('rankagre_post_meta_save', 'rankagre_post_meta_nonce');

    $exclude = (bool) get_post_meta($post->ID, RANKAGRE_META_EXCLUDE, true);
    $custom_md = (string) get_post_meta($post->ID, RANKAGRE_META_CUSTOM_MD, true);
    $excluded_bots = get_post_meta($post->ID, RANKAGRE_META_EXCLUDED_BOTS, true);
    if (!is_array($excluded_bots)) $excluded_bots = [];

    // v1.0.0-rc1 : meta du widget "Résumer avec une IA"
    $exclude_summarize       = (bool) get_post_meta($post->ID, RANKAGRE_META_EXCLUDE_SUMMARIZE, true);
    $custom_summarize_label  = (string) get_post_meta($post->ID, RANKAGRE_META_CUSTOM_SUMMARIZE_LABEL, true);
    $hide_google_source      = (bool) get_post_meta($post->ID, RANKAGRE_META_HIDE_GOOGLE_SOURCE, true);

    $available_bots = function_exists(__NAMESPACE__ . '\\ai_user_agents')
        ? ai_user_agents()
        : ['ClaudeBot', 'GPTBot', 'PerplexityBot', 'Bingbot', 'Googlebot'];

    $md_url = current_md_alternate_url_for_post($post);
    ?>

    <p style="margin:0 0 14px;padding:0;font-size:11px;color:#6b7280;line-height:1.5">
        <a href="<?php echo esc_url(defined('RANKAGRE_DONATE_URL') ? RANKAGRE_DONATE_URL : 'https://wp-agent-ready.com/donate'); ?>"
           target="_blank" rel="noopener"
           style="color:#1d4ed8;text-decoration:underline;text-underline-offset:2px">
            <?php esc_html_e('Support this open source project', 'rankit-agent-ready'); ?>
        </a>
        →
    </p>

    <div class="rankagre-mb-section">
        <label class="rankagre-mb-checkbox">
            <input type="checkbox" name="rankagre_exclude" value="1" <?php checked($exclude, true); ?>>
            <span>
                <strong><?php esc_html_e('Exclude this post', 'rankit-agent-ready'); ?></strong>
                <p class="rankagre-mb-help"><?php esc_html_e('If checked, no .md file will be generated and AI bots will receive HTML, just like a human visitor.', 'rankit-agent-ready'); ?></p>
            </span>
        </label>
    </div>

    <div class="rankagre-mb-section">
        <label class="rankagre-mb-label" for="rankagre_custom_md"><?php esc_html_e('Custom Markdown', 'rankit-agent-ready'); ?></label>
        <p class="rankagre-mb-help"><?php esc_html_e('Optional. If filled in, this content replaces the automatic conversion. Useful for complex posts or to provide an AI-optimized summary.', 'rankit-agent-ready'); ?></p>
        <textarea name="rankagre_custom_md" id="rankagre_custom_md" rows="6" placeholder="<?php echo esc_attr__('# My post', 'rankit-agent-ready'); ?>&#10;&#10;<?php echo esc_attr__('AI-optimized summary...', 'rankit-agent-ready'); ?>"><?php echo esc_textarea($custom_md); ?></textarea>
    </div>

    <div class="rankagre-mb-section">
        <label class="rankagre-mb-label"><?php esc_html_e('Bots to exclude specifically', 'rankit-agent-ready'); ?></label>
        <p class="rankagre-mb-help"><?php esc_html_e('These bots will receive HTML for this post only. Other AI bots will keep receiving Markdown.', 'rankit-agent-ready'); ?></p>
        <div class="rankagre-mb-bots-list">
            <?php foreach ($available_bots as $bot) :
                $bot_id = 'rankagre_excluded_bot_' . sanitize_title($bot);
                $checked = in_array($bot, $excluded_bots, true);
            ?>
                <div class="rankagre-mb-bot-row">
                    <input type="checkbox" name="rankagre_excluded_bots[]" id="<?php echo esc_attr($bot_id); ?>" value="<?php echo esc_attr($bot); ?>" <?php checked($checked, true); ?>>
                    <label for="<?php echo esc_attr($bot_id); ?>"><?php echo esc_html($bot); ?></label>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <?php // v1.0.0-rc1 : section widget "Résumer avec une IA" ?>
    <div class="rankagre-mb-section">
        <label class="rankagre-mb-label"><?php esc_html_e('“Summarize with AI” widget', 'rankit-agent-ready'); ?></label>
        <p class="rankagre-mb-help"><?php esc_html_e('Settings specific to this post. These options override the plugin\'s global settings.', 'rankit-agent-ready'); ?></p>

        <label class="rankagre-mb-checkbox" style="margin-bottom:10px">
            <input type="checkbox" name="rankagre_exclude_summarize" value="1" <?php checked($exclude_summarize, true); ?>>
            <span><?php esc_html_e('Hide the widget on this post', 'rankit-agent-ready'); ?></span>
        </label>

        <label class="rankagre-mb-checkbox" style="margin-bottom:10px">
            <input type="checkbox" name="rankagre_hide_google_source" value="1" <?php checked($hide_google_source, true); ?>>
            <span><?php esc_html_e('Hide the “Google preferred sources” button', 'rankit-agent-ready'); ?></span>
        </label>

        <label class="rankagre-mb-label" for="rankagre_custom_summarize_label" style="margin-top:8px"><?php esc_html_e('Custom introductory sentence', 'rankit-agent-ready'); ?></label>
        <p class="rankagre-mb-help"><?php esc_html_e('Optional. If filled in, replaces “Summarize this post with:”. Example: “Summarize this content with:”', 'rankit-agent-ready'); ?></p>
        <input type="text"
               name="rankagre_custom_summarize_label"
               id="rankagre_custom_summarize_label"
               value="<?php echo esc_attr($custom_summarize_label); ?>"
               maxlength="200"
               style="width:100%;font-size:11px;padding:4px 6px"
               placeholder="<?php esc_attr_e('Leave empty to use the global setting', 'rankit-agent-ready'); ?>">
    </div>

    <?php if ($md_url) : ?>
        <div class="rankagre-mb-section">
            <a href="<?php echo esc_url($md_url); ?>" target="_blank" rel="noopener" class="rankagre-mb-md-link">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 17 17 7"/><path d="M7 7h10v10"/></svg>
                <?php esc_html_e('View this post\'s .md', 'rankit-agent-ready'); ?>
            </a>
            <?php
            // v0.6.7 : bouton "Voir en mode Reader" conditionnel
            // (uniquement si l'option globale reader_mode_enabled est cochée)
            $settings_reader = get_plugin_settings();
            if (!empty($settings_reader['reader_mode_enabled'])) :
                $reader_url = $md_url . (strpos($md_url, '?') === false ? '?' : '&') . 'reader=1';
            ?>
                <br>
                <a href="<?php echo esc_url($reader_url); ?>" target="_blank" rel="noopener" class="rankagre-mb-md-link">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"></path><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"></path></svg>
                    <?php esc_html_e('View in Reader mode', 'rankit-agent-ready'); ?>
                </a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php
}

/**
 * Sauvegarde des post meta lors du save_post.
 * Nonce + capability + autosave guard pour la sécurité.
 */
add_action('save_post', function ($post_id, $post) {
    // Nonce
    // v0.9.92 : wp_unslash + sanitize_key avant wp_verify_nonce.
    // Sans wp_unslash, certaines configs PHP (magic_quotes-style) ajoutent des
    // backslashes parasites qui font échouer la vérification de manière
    // intermittente. sanitize_key garantit que la valeur reçue ne contient que
    // des caractères ASCII alphanumériques + _ -, cohérent avec le format
    // d'un nonce WordPress (10 chars hex).
    if (!isset($_POST['rankagre_post_meta_nonce'])
        || !wp_verify_nonce(sanitize_key(wp_unslash($_POST['rankagre_post_meta_nonce'])), 'rankagre_post_meta_save')) {
        return;
    }
    // Autosave : on ne touche pas
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    // Capability
    if (!current_user_can('edit_post', $post_id)) return;
    // Vérifie que c'est bien un post_type qu'on gère
    $post_types = apply_filters('rankagre_post_types', ['post', 'page']);
    if (!in_array($post->post_type, $post_types, true)) return;

    // 1. Exclude (case unique)
    $exclude = !empty($_POST['rankagre_exclude']) ? 1 : 0;
    update_post_meta($post_id, RANKAGRE_META_EXCLUDE, $exclude);

    // 2. Custom MD (textarea)
    $custom_md = isset($_POST['rankagre_custom_md']) ? sanitize_custom_markdown(wp_kses_post(wp_unslash($_POST['rankagre_custom_md']))) : '';
    if ($custom_md === '') {
        delete_post_meta($post_id, RANKAGRE_META_CUSTOM_MD);
    } else {
        update_post_meta($post_id, RANKAGRE_META_CUSTOM_MD, $custom_md);
    }

    // 3. Excluded bots (checkbox multiple)
    $excluded_bots = isset($_POST['rankagre_excluded_bots']) && is_array($_POST['rankagre_excluded_bots'])
        ? array_map('sanitize_text_field', wp_unslash($_POST['rankagre_excluded_bots']))
        : [];
    $available_bots = function_exists(__NAMESPACE__ . '\\ai_user_agents') ? ai_user_agents() : [];
    // Whitelist : on ne sauvegarde QUE les bots reconnus dans la liste officielle
    $excluded_bots = array_values(array_intersect($excluded_bots, $available_bots));
    if (empty($excluded_bots)) {
        delete_post_meta($post_id, RANKAGRE_META_EXCLUDED_BOTS);
    } else {
        update_post_meta($post_id, RANKAGRE_META_EXCLUDED_BOTS, $excluded_bots);
    }

    // 4. v1.0.0-rc1 : meta du widget "Résumer avec une IA"
    //    a. Exclusion du widget sur ce post (checkbox)
    $exclude_summarize = !empty($_POST['rankagre_exclude_summarize']) ? 1 : 0;
    if ($exclude_summarize) {
        update_post_meta($post_id, RANKAGRE_META_EXCLUDE_SUMMARIZE, 1);
    } else {
        delete_post_meta($post_id, RANKAGRE_META_EXCLUDE_SUMMARIZE);
    }

    //    b. Masquer le bouton Google sur ce post (checkbox)
    $hide_google = !empty($_POST['rankagre_hide_google_source']) ? 1 : 0;
    if ($hide_google) {
        update_post_meta($post_id, RANKAGRE_META_HIDE_GOOGLE_SOURCE, 1);
    } else {
        delete_post_meta($post_id, RANKAGRE_META_HIDE_GOOGLE_SOURCE);
    }

    //    c. Label personnalisé (texte, cap 200 chars, sanitize_text_field)
    $custom_label = isset($_POST['rankagre_custom_summarize_label'])
        ? sanitize_text_field((string) wp_unslash($_POST['rankagre_custom_summarize_label']))
        : '';
    if (mb_strlen($custom_label) > 200) $custom_label = mb_substr($custom_label, 0, 200);
    if ($custom_label === '') {
        delete_post_meta($post_id, RANKAGRE_META_CUSTOM_SUMMARIZE_LABEL);
    } else {
        update_post_meta($post_id, RANKAGRE_META_CUSTOM_SUMMARIZE_LABEL, $custom_label);
    }
}, 10, 2);

/**
 * Filtre : Si un bot est dans la liste d'exclusion par-article, on ne sert pas de Markdown.
 *
 * Branché sur le filtre is_ai_user_agent_match qui détermine si le hit doit recevoir
 * du Markdown. On retourne false si le bot courant est dans la blacklist du post courant.
 */
add_filter('rankagre_is_ai_user_agent_match', function ($is_match, $bot_pattern) {
    if (!$is_match) return $is_match;
    /* v1.0.0-rc34 : ce filtre est aussi appelé dès plugins_loaded (détection
       précoce du User-Agent), AVANT la requête principale : les conditional
       tags y déclenchaient un _doing_it_wrong à chaque hit de bot IA. À ce
       stade on ne peut pas connaître l'article (ni $wp_rewrite, ni la query) ;
       on laisse passer, l'exclusion par article est appliquée par l'appel
       suivant du filtre, à template_redirect, quand la requête est résolue. */
    if (!did_action('wp')) return $is_match;
    if (!is_singular() && !is_front_page()) return $is_match;

    $post_id = is_singular() ? get_queried_object_id() : (int) get_option('page_on_front', 0);
    if ($post_id <= 0) return $is_match;

    // Exclusion totale ?
    if (get_post_meta($post_id, RANKAGRE_META_EXCLUDE, true)) {
        return false;
    }

    // Exclusion spécifique de ce bot ?
    $excluded = get_post_meta($post_id, RANKAGRE_META_EXCLUDED_BOTS, true);
    if (is_array($excluded) && in_array($bot_pattern, $excluded, true)) {
        return false;
    }

    return $is_match;
}, 10, 2);

/**
 * Filtre : Si un Markdown personnalisé est défini, il remplace la conversion automatique.
 *
 * Branché sur le filtre rankagre_markdown_output qui s'applique juste avant
 * l'envoi du Markdown au bot.
 */
add_filter('rankagre_markdown_output', function ($md, $post) {
    if (!($post instanceof \WP_Post)) return $md;

    $custom = get_post_meta($post->ID, RANKAGRE_META_CUSTOM_MD, true);
    if (!is_string($custom) || trim($custom) === '') return $md;

    // Préfixer un frontmatter minimal pour conserver les méta (titre, URL source, date)
    $url = get_permalink($post);
    $frontmatter = "---\n";
    $frontmatter .= 'title: ' . yaml_quote(get_the_title($post)) . "\n";
    $frontmatter .= 'url: ' . yaml_quote($url ?: '') . "\n";
    $frontmatter .= 'date: ' . get_post_time('c', true, $post) . "\n";
    $frontmatter .= 'custom: true' . "\n";
    $frontmatter .= "---\n\n";

    return $frontmatter . trim($custom) . "\n";
}, 5, 2); // priorité 5 pour passer avant le crédit footer (priorité 10)

/**
 * Helper : retourne l'URL .md d'un article si le plugin est configuré pour servir des .md.
 * Utilisé dans la meta box pour le lien "Voir le .md".
 */
function current_md_alternate_url_for_post(\WP_Post $post): ?string
{
    if ($post->post_status !== 'publish') return null;
    $settings = get_plugin_settings();
    if (empty($settings['md_url_enabled'])) return null;

    $url = get_permalink($post);
    if (!$url) return null;

    // Si l'URL contient déjà un trailing slash, on remplace par /index.md
    // Sinon on ajoute simplement .md
    if (substr($url, -1) === '/') {
        return $url . 'index.md';
    }
    return $url . '.md';
}
