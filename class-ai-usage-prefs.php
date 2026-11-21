<?php
/**
 * Rankit Agent Ready — Préférences d'usage IA (signal partagé AIPREF + Bing)
 * =======================================================================
 *
 * v1.0.0-rc34. Implémente le signal d'entraînement IA partagé annoncé le
 * 30 octobre 2026 par Google, Microsoft, OpenAI et Anthropic :
 *
 *   User-Agent: __usage_ai-training
 *   Disallow: /
 *
 * Spécification : draft-kelley-aipref-training-preference-signal-00 (IETF,
 * soumission individuelle). Points normatifs respectés ici :
 *  - Le token est un « policy token », pas un crawler : il exprime une
 *    préférence d'USAGE, il ne régit pas l'accès (les règles par bot du
 *    plugin restent inchangées et indépendantes).
 *  - Un groupe `User-agent: *` ne vaut PAS préférence : seul un groupe qui
 *    nomme le token exprime quelque chose. Par défaut, ce module n'émet
 *    RIEN (« pas de préférence ») : aucun changement sur les sites existants.
 *  - Résolution des chemins = RFC 9309 (règle la plus longue).
 *
 * Spécificités éditeurs gérées :
 *  - Google traduit un refus via le token partagé en refus Google-Extended,
 *    qui couvre AUSSI le grounding Gemini. Option « rester éligible aux
 *    réponses Gemini » : groupe Google-Extended en Allow explicite (Google
 *    le considère plus spécifique que le token partagé).
 *  - Microsoft Bing ajoute des préférences page par page (meta Bingbot et
 *    X-Robots-Tag) : ai-training et ai-grounding (allow / disallowextended /
 *    disallow). Lues à partir du 1er février 2027 ; NoArchive/NoCache cessent
 *    d'être lus comme préférences IA après le 1er mars 2027.
 *
 * Indépendant de Content-Signal (vocabulaire Cloudflare), qui n'est pas
 * modifié par ce module.
 *
 * Stockage : option dédiée `rankagre_ai_usage_prefs` (le formulaire principal
 * des réglages reconstruit `rankagre_settings` par liste blanche ; une option
 * séparée évite tout couplage) + 2 post meta par contenu.
 *
 * @package RankitAgentReady
 * @since 1.0.0-rc34
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) {
    exit;
}

const RANKAGRE_AIU_OPTION          = 'rankagre_ai_usage_prefs';
const RANKAGRE_AIU_META_TRAINING   = '_rankagre_aiu_training';
const RANKAGRE_AIU_META_GROUNDING  = '_rankagre_aiu_grounding';
const RANKAGRE_AIU_TOKEN           = '__usage_ai-training';
const RANKAGRE_AIU_MAX_EXCEPTIONS  = 50;

/**
 * Réglages par défaut : aucune préférence exprimée.
 *
 * @return array
 */
function rankagre_aiu_defaults(): array
{
    return [
        'training'       => 'none',   // none | disallow | allow
        'exceptions'     => [],       // chemins recevant la préférence inverse
        'keep_gemini'    => 1,        // si disallow : Google-Extended Allow explicite
        'bing_grounding' => 'allow',  // allow | disallowextended | disallow (défaut site, page par page)
    ];
}

/**
 * Réglages courants, fusionnés avec les défauts.
 *
 * @return array
 */
function rankagre_aiu_settings(): array
{
    $stored = get_option(RANKAGRE_AIU_OPTION, []);
    if (!is_array($stored)) {
        $stored = [];
    }
    $s = array_merge(rankagre_aiu_defaults(), $stored);
    if (!in_array($s['training'], ['none', 'disallow', 'allow'], true)) {
        $s['training'] = 'none';
    }
    if (!in_array($s['bing_grounding'], ['allow', 'disallowextended', 'disallow'], true)) {
        $s['bing_grounding'] = 'allow';
    }
    if (!is_array($s['exceptions'])) {
        $s['exceptions'] = [];
    }
    return $s;
}

/**
 * Valide un chemin robots.txt (RFC 9309) : commence par '/', sans espace,
 * sans caractère de contrôle ni '#', 200 caractères max. Jokers * et $ admis.
 *
 * @param string $path Chemin brut.
 * @return string|null Chemin valide, ou null.
 */
function rankagre_aiu_clean_path(string $path): ?string
{
    $path = trim($path);
    if ($path === '' || $path[0] !== '/' || strlen($path) > 200) {
        return null;
    }
    if (preg_match('/[\s#\x00-\x1f\x7f]/', $path)) {
        return null;
    }
    return $path;
}

/**
 * Sanitize de l'option (callback register_setting).
 *
 * @param mixed $input Données du formulaire.
 * @return array
 */
function rankagre_aiu_sanitize($input): array
{
    $out = rankagre_aiu_defaults();
    if (!is_array($input)) {
        return $out;
    }

    $training = isset($input['training']) ? sanitize_key((string) $input['training']) : 'none';
    $out['training'] = in_array($training, ['none', 'disallow', 'allow'], true) ? $training : 'none';

    $exceptions = [];
    if (isset($input['exceptions'])) {
        $raw = is_array($input['exceptions'])
            ? $input['exceptions']
            : preg_split('/\r\n|\r|\n/', (string) $input['exceptions']);
        foreach ((array) $raw as $line) {
            $clean = rankagre_aiu_clean_path((string) $line);
            if ($clean !== null && $clean !== '/' && !in_array($clean, $exceptions, true)) {
                $exceptions[] = $clean;
            }
            if (count($exceptions) >= RANKAGRE_AIU_MAX_EXCEPTIONS) {
                break;
            }
        }
    }
    $out['exceptions'] = $exceptions;

    $out['keep_gemini'] = !empty($input['keep_gemini']) ? 1 : 0;

    $grounding = isset($input['bing_grounding']) ? sanitize_key((string) $input['bing_grounding']) : 'allow';
    $out['bing_grounding'] = in_array($grounding, ['allow', 'disallowextended', 'disallow'], true) ? $grounding : 'allow';

    return $out;
}

/**
 * Google-Extended est-il déjà bloqué par la politique d'accès du plugin ?
 * Si oui, on n'émet PAS de groupe Google-Extended Allow : RFC 9309 fusionne
 * les groupes d'un même agent, et Allow l'emporterait à longueur égale,
 * ce qui débloquerait silencieusement un bot que l'admin a bloqué.
 *
 * @return bool
 */
function rankagre_aiu_google_extended_blocked(): bool
{
    if (!function_exists(__NAMESPACE__ . '\\resolve_access_policy_bots')) {
        return false;
    }
    foreach ((array) resolve_access_policy_bots() as $bot) {
        if (is_string($bot) && strcasecmp(trim($bot), 'Google-Extended') === 0) {
            return true;
        }
    }
    return false;
}

/**
 * Construit les groupes robots.txt du signal partagé (vide si aucune préférence).
 *
 * @return string
 */
function rankagre_aiu_robots_block(): string
{
    $s = rankagre_aiu_settings();
    if ($s['training'] === 'none') {
        return '';
    }

    $main    = $s['training'] === 'disallow' ? 'Disallow' : 'Allow';
    $inverse = $s['training'] === 'disallow' ? 'Allow' : 'Disallow';

    $out  = "\n# AI training preference (shared signal, IETF AIPREF draft)\n";
    $out .= "# Honored by Google, Microsoft, OpenAI and Anthropic. Usage preference, not a crawl rule.\n";
    $out .= 'User-Agent: ' . RANKAGRE_AIU_TOKEN . "\n";
    $out .= $main . ": /\n";
    foreach ($s['exceptions'] as $path) {
        $clean = rankagre_aiu_clean_path((string) $path);
        if ($clean !== null) {
            $out .= $inverse . ': ' . $clean . "\n";
        }
    }

    if ($s['training'] === 'disallow' && !empty($s['keep_gemini']) && !rankagre_aiu_google_extended_blocked()) {
        $out .= "\n# Keep Gemini grounding eligibility (Google maps the shared opt-out to Google-Extended)\n";
        $out .= "User-agent: Google-Extended\n";
        $out .= "Allow: /\n";
    }

    return (string) apply_filters('rankagre_ai_usage_robots_block', $out, $s);
}

/* === robots.txt virtuel : groupes placés EN TÊTE du fichier ===
   Pourquoi en tête et pas en fin : la directive Content-Signal (prio
   PHP_INT_MAX) est émise hors groupe, en fin de fichier ; un parseur
   RFC 9309 la rattache au DERNIER groupe qui la précède. Ajoutés en fin,
   nos groupes captureraient Content-Signal (rattaché à tort à
   __usage_ai-training ou Google-Extended). En tête, la structure existante
   du fichier reste strictement inchangée. L'ordre des groupes n'a aucune
   incidence sémantique (RFC 9309 regroupe par agent). */
add_filter('robots_txt', function ($content, $public) {
    if (!$public) {
        return $content;
    }
    if (!apply_filters('rankagre_extend_robots_txt', true)) {
        return $content;
    }
    $block = rankagre_aiu_robots_block();
    if ($block === '') {
        return $content;
    }
    return ltrim($block, "\n") . "\n" . $content;
}, 11, 2);

/* === robots.txt physique : si le plugin y gère déjà son bloc, on le rafraîchit === */
add_action('update_option_' . RANKAGRE_AIU_OPTION, __NAMESPACE__ . '\\rankagre_aiu_after_save', 10, 0);
add_action('add_option_' . RANKAGRE_AIU_OPTION, __NAMESPACE__ . '\\rankagre_aiu_after_save', 10, 0);

/**
 * Après enregistrement : si un robots.txt physique existe et ne reflète plus
 * les réglages, affiche le rappel de mise à jour manuelle (1.0.0 : le plugin
 * n'écrit plus dans ce fichier).
 *
 * @return void
 */
function rankagre_aiu_after_save(): void
{
    if (!function_exists(__NAMESPACE__ . '\\detect_physical_robots_txt')
        || !function_exists(__NAMESPACE__ . '\\enrich_physical_robots_txt')) {
        return;
    }
    $info = detect_physical_robots_txt();
    if (empty($info['exists'])) {
        return;
    }
    $diag = enrich_physical_robots_txt();
    if (!empty($diag['manual']) && empty($diag['up_to_date'])) {
        set_transient('rankagre_robots_autosync_error', ['error' => '', 'time' => time()], HOUR_IN_SECONDS);
    }
}

/* ============================================================================
 *  Préférences page par page (Bing)
 * ============================================================================ */

/**
 * Directives Bingbot applicables à un contenu (ou au site si $post est null).
 *
 * @param \WP_Post|null $post Contenu servi.
 * @return string[] Ex. ['ai-training:disallow', 'ai-grounding:disallowextended']
 */
function rankagre_aiu_bing_directives(?\WP_Post $post): array
{
    $s   = rankagre_aiu_settings();
    $out = [];

    $post_training  = '';
    $post_grounding = '';
    if ($post instanceof \WP_Post) {
        $post_training  = (string) get_post_meta($post->ID, RANKAGRE_AIU_META_TRAINING, true);
        $post_grounding = (string) get_post_meta($post->ID, RANKAGRE_AIU_META_GROUNDING, true);
    }

    // Entraînement : uniquement une surcharge explicite du contenu. Le défaut
    // du site est porté par le robots.txt (signal partagé, lu aussi par Bing).
    if (in_array($post_training, ['allow', 'disallow'], true)) {
        $out[] = 'ai-training:' . $post_training;
    }

    // Grounding : surcharge du contenu, sinon défaut du site s'il n'est pas « allow ».
    if (in_array($post_grounding, ['allow', 'disallowextended', 'disallow'], true)) {
        $out[] = 'ai-grounding:' . $post_grounding;
    } elseif ($s['bing_grounding'] !== 'allow') {
        $out[] = 'ai-grounding:' . $s['bing_grounding'];
    }

    return (array) apply_filters('rankagre_ai_usage_bing_directives', $out, $post);
}

/**
 * Contenu concerné par la requête courante (HTML singulier ou .md).
 *
 * @return \WP_Post|null
 */
function rankagre_aiu_current_post(): ?\WP_Post
{
    static $resolved = false;
    static $post = null;
    if ($resolved) {
        return $post;
    }
    $resolved = true;

    $obj = get_queried_object();
    if ($obj instanceof \WP_Post) {
        $post = $obj;
    } elseif (function_exists(__NAMESPACE__ . '\\is_md_url_request') && is_md_url_request()
        && function_exists(__NAMESPACE__ . '\\resolve_post_from_request')) {
        $post = resolve_post_from_request();
    }
    if ($post instanceof \WP_Post && $post->post_status !== 'publish') {
        $post = null;
    }
    return $post;
}

/**
 * Émet les en-têtes X-Robots-Tag Bingbot, une seule fois par requête.
 *
 * @param \WP_Post|null $post Contenu servi (null = préférences du site).
 * @return void
 */
function rankagre_aiu_send_headers(?\WP_Post $post): void
{
    static $sent = false;
    if ($sent || headers_sent()) {
        return;
    }
    $sent = true;
    foreach (rankagre_aiu_bing_directives($post) as $directive) {
        header('X-Robots-Tag: Bingbot: ' . $directive, false);
    }
}

/* HTML + Markdown négocié/.md : avant tout handler du plugin (OKF à 0, Markdown à 10). */
add_action('template_redirect', function () {
    if (is_admin() || is_feed() || is_robots()) {
        return;
    }
    rankagre_aiu_send_headers(rankagre_aiu_current_post());
}, -1);

/* Réponses façonnées hors template_redirect (archives .md précoces, llms.txt…) :
   préférences du site. No-op si les en-têtes ont déjà été émis. */
add_action('rankagre_signature_header_sent', function () {
    rankagre_aiu_send_headers(null);
});

/* Meta Bingbot dans le <head> HTML (survit aux caches de pages statiques). */
add_action('wp_head', function () {
    if (is_feed()) {
        return;
    }
    $post = is_singular() ? rankagre_aiu_current_post() : null;
    foreach (rankagre_aiu_bing_directives($post) as $directive) {
        echo '<meta name="Bingbot" content="' . esc_attr($directive) . '" />' . "\n";
    }
}, 1);

/* ============================================================================
 *  Métabox par contenu
 * ============================================================================ */

add_action('init', function () {
    $post_types = apply_filters('rankagre_post_types', ['post', 'page']);
    foreach ((array) $post_types as $post_type) {
        register_post_meta($post_type, RANKAGRE_AIU_META_TRAINING, [
            'type'              => 'string',
            'description'       => 'Bing page-level AI training preference (allow|disallow, empty = inherit)',
            'single'            => true,
            'default'           => '',
            'show_in_rest'      => ['schema' => ['context' => ['edit']]], // lisible uniquement par qui peut modifier le contenu
            'sanitize_callback' => function ($value) {
                $value = sanitize_key((string) $value);
                return in_array($value, ['allow', 'disallow'], true) ? $value : '';
            },
            'auth_callback'     => function ($allowed, $meta_key, $object_id, $user_id) {
                return user_can($user_id, 'edit_post', $object_id);
            },
        ]);
        register_post_meta($post_type, RANKAGRE_AIU_META_GROUNDING, [
            'type'              => 'string',
            'description'       => 'Bing page-level AI grounding preference (allow|disallowextended|disallow, empty = inherit)',
            'single'            => true,
            'default'           => '',
            'show_in_rest'      => ['schema' => ['context' => ['edit']]], // lisible uniquement par qui peut modifier le contenu
            'sanitize_callback' => function ($value) {
                $value = sanitize_key((string) $value);
                return in_array($value, ['allow', 'disallowextended', 'disallow'], true) ? $value : '';
            },
            'auth_callback'     => function ($allowed, $meta_key, $object_id, $user_id) {
                return user_can($user_id, 'edit_post', $object_id);
            },
        ]);
    }
});

add_action('add_meta_boxes', function () {
    $post_types = apply_filters('rankagre_post_types', ['post', 'page']);
    foreach ((array) $post_types as $post_type) {
        add_meta_box(
            'rankagre_ai_usage',
            __('Préférences d\'usage IA', 'rankit-agent-ready'),
            __NAMESPACE__ . '\\rankagre_aiu_render_meta_box',
            $post_type,
            'side',
            'low'
        );
    }
});

/**
 * Rendu de la métabox (2 listes déroulantes, « hérite » par défaut).
 *
 * @param \WP_Post $post Contenu édité.
 * @return void
 */
function rankagre_aiu_render_meta_box(\WP_Post $post): void
{
    wp_nonce_field('rankagre_aiu_meta_save', 'rankagre_aiu_meta_nonce');
    $training  = (string) get_post_meta($post->ID, RANKAGRE_AIU_META_TRAINING, true);
    $grounding = (string) get_post_meta($post->ID, RANKAGRE_AIU_META_GROUNDING, true);
    $s         = rankagre_aiu_settings();
    $labels    = rankagre_aiu_grounding_labels();
    ?>
    <p style="margin-top:0;">
        <label for="rankagre_aiu_training"><strong><?php esc_html_e('Entraînement IA (Bing)', 'rankit-agent-ready'); ?></strong></label><br>
        <select name="rankagre_aiu_training" id="rankagre_aiu_training" style="width:100%;">
            <option value="" <?php selected($training, ''); ?>><?php esc_html_e('Hérite du site (robots.txt)', 'rankit-agent-ready'); ?></option>
            <option value="allow" <?php selected($training, 'allow'); ?>><?php esc_html_e('Autoriser', 'rankit-agent-ready'); ?></option>
            <option value="disallow" <?php selected($training, 'disallow'); ?>><?php esc_html_e('Refuser', 'rankit-agent-ready'); ?></option>
        </select>
    </p>
    <p>
        <label for="rankagre_aiu_grounding"><strong><?php esc_html_e('Réponses IA citant la page (Bing grounding)', 'rankit-agent-ready'); ?></strong></label><br>
        <select name="rankagre_aiu_grounding" id="rankagre_aiu_grounding" style="width:100%;">
            <option value="" <?php selected($grounding, ''); ?>>
                <?php
                /* translators: %s: libellé du réglage par défaut du site */
                echo esc_html(sprintf(__('Hérite du site (%s)', 'rankit-agent-ready'), $labels[$s['bing_grounding']]));
                ?>
            </option>
            <?php foreach ($labels as $value => $label) : ?>
                <option value="<?php echo esc_attr($value); ?>" <?php selected($grounding, $value); ?>><?php echo esc_html($label); ?></option>
            <?php endforeach; ?>
        </select>
    </p>
    <p class="description" style="margin-bottom:0;">
        <?php esc_html_e('Préférences page par page lues par Microsoft Bing à partir du 1er février 2027 (meta Bingbot + en-tête X-Robots-Tag, versions HTML et Markdown). Elles priment sur le robots.txt chez Microsoft uniquement.', 'rankit-agent-ready'); ?>
    </p>
    <?php
}

/**
 * Libellés des valeurs de grounding Bing.
 *
 * @return array<string,string>
 */
function rankagre_aiu_grounding_labels(): array
{
    return [
        'allow'            => __('Autoriser', 'rankit-agent-ready'),
        'disallowextended' => __('Microsoft uniquement (pas les API tierces)', 'rankit-agent-ready'),
        'disallow'         => __('Refuser', 'rankit-agent-ready'),
    ];
}

add_action('save_post', function ($post_id, $post) {
    if (!isset($_POST['rankagre_aiu_meta_nonce'])
        || !wp_verify_nonce(sanitize_key(wp_unslash($_POST['rankagre_aiu_meta_nonce'])), 'rankagre_aiu_meta_save')) {
        return;
    }
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
        return;
    }
    if (!current_user_can('edit_post', $post_id)) {
        return;
    }
    $post_types = apply_filters('rankagre_post_types', ['post', 'page']);
    if (!in_array($post->post_type, (array) $post_types, true)) {
        return;
    }

    $training = isset($_POST['rankagre_aiu_training']) ? sanitize_key(wp_unslash($_POST['rankagre_aiu_training'])) : '';
    if (in_array($training, ['allow', 'disallow'], true)) {
        update_post_meta($post_id, RANKAGRE_AIU_META_TRAINING, $training);
    } else {
        delete_post_meta($post_id, RANKAGRE_AIU_META_TRAINING);
    }

    $grounding = isset($_POST['rankagre_aiu_grounding']) ? sanitize_key(wp_unslash($_POST['rankagre_aiu_grounding'])) : '';
    if (in_array($grounding, ['allow', 'disallowextended', 'disallow'], true)) {
        update_post_meta($post_id, RANKAGRE_AIU_META_GROUNDING, $grounding);
    } else {
        delete_post_meta($post_id, RANKAGRE_AIU_META_GROUNDING);
    }
}, 10, 2);

/* ============================================================================
 *  Page de réglages (Réglages → Agent Ready · Usage IA)
 * ============================================================================ */

/* v1.0.0-rc35 : les préférences d'usage IA sont enregistrées dans le MÊME
   groupe d'options que les réglages principaux ('rankagre_group') et rendues
   dans l'onglet Configuration, juste sous Content-Signal (demande utilisateur :
   « ça aurait dû être à côté »). options.php enregistre chaque option du
   groupe depuis le formulaire principal ; plus de page de menu séparée. */
add_action('admin_init', function () {
    register_setting('rankagre_group', RANKAGRE_AIU_OPTION, [
        'type'              => 'array',
        'sanitize_callback' => __NAMESPACE__ . '\\rankagre_aiu_sanitize',
        'default'           => rankagre_aiu_defaults(),
    ]);
});

/* rc35 : plus de sous-menu « Agent Ready · Usage IA » — voir rankagre_aiu_render_section(). */

/**
 * Rendu de la page de réglages + diagnostic.
 *
 * @return void
 */
function rankagre_aiu_render_section(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    $s      = rankagre_aiu_settings();
    $labels = rankagre_aiu_grounding_labels();
    $box    = 'background:#f6f7f7;border:1px solid #dcdcde;border-left:4px solid #2271b1;border-radius:4px;padding:14px 16px;margin:16px 0;max-width:760px;';
    ?>
    <div class="rankagre-cs-section rankagre-aiu-section" id="rankagre-aiu">
        <h2 class="rankagre-cs-title">
            <?php echo wp_kses(function_exists(__NAMESPACE__ . '\\icon') ? icon('sparkles', ['size' => 18]) : '', \RankitAgentReady\kses_svg()); ?>
            <?php esc_html_e('Préférences d\'usage IA', 'rankit-agent-ready'); ?>
            <span class="rankagre-cs-badge rankagre-cs-badge-experimental"><?php esc_html_e('signal partagé __usage_ai-training', 'rankit-agent-ready'); ?></span>
        </h2>
        <p class="rankagre-cs-lead"><em><?php esc_html_e('Indépendant de Content-Signal ci-dessus : ce signal est celui annoncé par Google, Microsoft, OpenAI et Anthropic ; Content-Signal est la convention de Cloudflare.', 'rankit-agent-ready'); ?></em></p>

        <div style="<?php echo esc_attr($box); ?>">
            <p style="margin:0 0 8px;">
                <?php esc_html_e('Un signal unique dans robots.txt pour dire si votre contenu peut servir à entraîner les modèles d\'IA générative. Google, Microsoft, OpenAI et Anthropic se sont engagés à le respecter (annonce du 30 octobre 2026) : une seule règle au lieu d\'une par fournisseur.', 'rankit-agent-ready'); ?>
            </p>
            <p style="margin:0 0 8px;">
                <?php esc_html_e('C\'est une préférence d\'USAGE, pas une règle d\'accès : les robots continuent de visiter le site, votre référencement Google et Bing n\'est pas affecté, et vos règles par bot restent inchangées.', 'rankit-agent-ready'); ?>
            </p>
            <p style="margin:0;font-size:13px;color:#646970;">
                <?php esc_html_e('Calendrier annoncé : Microsoft à partir du 1er février 2027, Google début 2027, OpenAI dans les prochains mois, Anthropic en cours d\'implémentation. Spécification : brouillon IETF AIPREF (sans statut de standard à ce jour).', 'rankit-agent-ready'); ?>
            </p>
        </div>

            <h3><?php esc_html_e('Entraînement IA (tous fournisseurs)', 'rankit-agent-ready'); ?></h3>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Préférence du site', 'rankit-agent-ready'); ?></th>
                    <td>
                        <fieldset>
                            <label><input type="radio" name="<?php echo esc_attr(RANKAGRE_AIU_OPTION); ?>[training]" value="none" <?php checked($s['training'], 'none'); ?> />
                                <?php esc_html_e('Pas de préférence (rien n\'est ajouté au robots.txt)', 'rankit-agent-ready'); ?></label><br>
                            <label><input type="radio" name="<?php echo esc_attr(RANKAGRE_AIU_OPTION); ?>[training]" value="disallow" <?php checked($s['training'], 'disallow'); ?> />
                                <?php esc_html_e('Refuser l\'entraînement IA', 'rankit-agent-ready'); ?></label><br>
                            <label><input type="radio" name="<?php echo esc_attr(RANKAGRE_AIU_OPTION); ?>[training]" value="allow" <?php checked($s['training'], 'allow'); ?> />
                                <?php esc_html_e('Autoriser explicitement l\'entraînement IA', 'rankit-agent-ready'); ?></label>
                        </fieldset>
                        <p class="description"><?php esc_html_e('Attention : un « User-agent: * / Disallow: / » existant ne vaut PAS refus d\'entraînement selon la spécification. Seul ce réglage exprime la préférence.', 'rankit-agent-ready'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="rankagre-aiu-exceptions"><?php esc_html_e('Exceptions (chemins)', 'rankit-agent-ready'); ?></label></th>
                    <td>
                        <textarea id="rankagre-aiu-exceptions" name="<?php echo esc_attr(RANKAGRE_AIU_OPTION); ?>[exceptions]" rows="4" cols="50" class="code" placeholder="/press-kit/"><?php echo esc_textarea(implode("\n", $s['exceptions'])); ?></textarea>
                        <p class="description">
                            <?php
                            /* translators: %d: nombre maximal de chemins */
                            echo esc_html(sprintf(__('Un chemin par ligne, commençant par « / » (%d maximum, jokers * et $ admis). Ces chemins reçoivent la préférence inverse : autorisés si vous refusez, refusés si vous autorisez.', 'rankit-agent-ready'), RANKAGRE_AIU_MAX_EXCEPTIONS));
                            ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Google Gemini', 'rankit-agent-ready'); ?></th>
                    <td>
                        <label>
                            <input type="hidden" name="<?php echo esc_attr(RANKAGRE_AIU_OPTION); ?>[keep_gemini]" value="0" />
                            <input type="checkbox" name="<?php echo esc_attr(RANKAGRE_AIU_OPTION); ?>[keep_gemini]" value="1" <?php checked(!empty($s['keep_gemini'])); ?> />
                            <?php esc_html_e('Rester éligible aux réponses Gemini (recommandé en GEO)', 'rankit-agent-ready'); ?>
                        </label>
                        <p class="description"><?php esc_html_e('S\'applique uniquement si vous refusez l\'entraînement. Google traduit ce refus en refus Google-Extended, qui retire AUSSI vos pages des réponses Gemini (grounding). Cochée, cette option ajoute un groupe « Google-Extended : Allow » : vos pages restent citables dans Gemini, en contrepartie de quoi Google peut les utiliser pour entraîner Gemini (Google ne sépare pas les deux usages).', 'rankit-agent-ready'); ?></p>
                    </td>
                </tr>
            </table>

            <h3><?php esc_html_e('Réponses IA de Microsoft (grounding Bing)', 'rankit-agent-ready'); ?></h3>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="rankagre-aiu-grounding"><?php esc_html_e('Préférence par défaut des pages', 'rankit-agent-ready'); ?></label></th>
                    <td>
                        <select id="rankagre-aiu-grounding" name="<?php echo esc_attr(RANKAGRE_AIU_OPTION); ?>[bing_grounding]">
                            <?php foreach ($labels as $value => $label) : ?>
                                <option value="<?php echo esc_attr($value); ?>" <?php selected($s['bing_grounding'], $value); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description"><?php esc_html_e('Utilisation de vos pages pour composer les réponses de Copilot, Bing AI Mode et Microsoft 365. « Microsoft uniquement » exclut les services de grounding vendus à des tiers (Web IQ, API Foundry). Microsoft avertit que restreindre le grounding réduit la visibilité dans ses expériences IA. Le grounding n\'a pas d\'équivalent dans robots.txt (« There is no site-wide robots.txt grounding preference », Microsoft) : il se règle uniquement page par page, ici pour le défaut du site et dans l\'éditeur pour chaque contenu. Émis en meta Bingbot et en X-Robots-Tag. L\'entraînement, lui, est lu par Bing dans le signal partagé robots.txt ci-dessus (une directive ai-training par page le surcharge).', 'rankit-agent-ready'); ?></p>
                    </td>
                </tr>
            </table>

        <h3><?php esc_html_e('Aperçu robots.txt', 'rankit-agent-ready'); ?></h3>
        <?php $preview = rankagre_aiu_robots_block(); ?>
        <?php if ($preview === '') : ?>
            <p class="description"><?php esc_html_e('Aucune ligne ajoutée : aucune préférence d\'entraînement n\'est exprimée.', 'rankit-agent-ready'); ?></p>
        <?php else : ?>
            <pre style="background:#fff;border:1px solid #dcdcde;padding:12px;max-width:760px;overflow:auto;"><?php echo esc_html(trim($preview)); ?></pre>
        <?php endif; ?>

        <h3><?php esc_html_e('Diagnostic', 'rankit-agent-ready'); ?></h3>
        <?php rankagre_aiu_render_diagnostics(); ?>
    </div>
    <?php
}

/* ============================================================================
 *  Diagnostic
 * ============================================================================ */

/**
 * Vérifications statiques (sans requête réseau).
 *
 * @return array<int,array{level:string,msg:string}>
 */
function rankagre_aiu_static_checks(): array
{
    $s      = rankagre_aiu_settings();
    $checks = [];

    if (!apply_filters('rankagre_extend_robots_txt', true)) {
        $checks[] = ['level' => 'error', 'msg' => __('L\'extension du robots.txt est désactivée dans les réglages du plugin : le signal partagé ne sera pas publié.', 'rankit-agent-ready')];
    }

    if (function_exists(__NAMESPACE__ . '\\detect_physical_robots_txt')) {
        $info = detect_physical_robots_txt();
        if (!empty($info['exists']) && empty($info['has_rankagre_block'])) {
            $checks[] = ['level' => $s['training'] === 'none' ? 'info' : 'error', 'msg' => __('Un fichier robots.txt physique existe à la racine : il court-circuite le robots.txt de WordPress, le signal partagé n\'y figurera pas tant que vous ne l\'aurez pas ajouté. Copiez le contenu proposé (Rankit Agent Ready → Réglages, onglet Découverte IA) dans votre fichier.', 'rankit-agent-ready')];
        } elseif (!empty($info['exists']) && empty($info['writable']) && $s['training'] !== 'none') {
            $checks[] = ['level' => 'warning', 'msg' => __('Le robots.txt physique géré par le plugin n\'est pas accessible en écriture : la préférence n\'a pas pu y être mise à jour.', 'rankit-agent-ready')];
        }
    }

    if ($s['training'] === 'disallow' && empty($s['keep_gemini'])) {
        $checks[] = ['level' => 'warning', 'msg' => __('Refus sans l\'option Gemini : chez Google, ce refus retirera aussi vos pages des réponses Gemini (Gemini Apps, Vertex AI), pas seulement de l\'entraînement.', 'rankit-agent-ready')];
    }
    if ($s['training'] === 'disallow' && !empty($s['keep_gemini']) && rankagre_aiu_google_extended_blocked()) {
        $checks[] = ['level' => 'warning', 'msg' => __('Google-Extended est bloqué dans votre politique d\'accès aux bots : le groupe « Google-Extended : Allow » n\'est pas émis pour ne pas annuler ce blocage. Retirez Google-Extended de la liste des bots bloqués si vous voulez rester éligible à Gemini.', 'rankit-agent-ready')];
    }

    if (empty($checks)) {
        $checks[] = ['level' => 'ok', 'msg' => __('Configuration cohérente.', 'rankit-agent-ready')];
    }
    return $checks;
}

/**
 * Vérifications en conditions réelles (requêtes vers le site lui-même).
 *
 * @return array<int,array{level:string,msg:string}>
 */
function rankagre_aiu_live_checks(): array
{
    $s      = rankagre_aiu_settings();
    $checks = [];
    $args   = [
        'timeout'     => 8,
        'redirection' => 3,
        'sslverify'   => false, // Loopback vers soi-même (même choix que WP Site Health).
        'headers'     => ['X-Rankagre-Self-Check' => '1'],
    ];

    // 1. robots.txt réellement servi.
    $res = wp_remote_get(home_url('/robots.txt'), $args);
    if (is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) !== 200) {
        $checks[] = ['level' => 'warning', 'msg' => __('Impossible de lire /robots.txt depuis le serveur (requête en boucle locale refusée) : vérification manuelle conseillée.', 'rankit-agent-ready')];
    } else {
        $robots    = (string) wp_remote_retrieve_body($res);
        $has_token = (bool) preg_match('/^\s*user-agent\s*:\s*' . preg_quote(RANKAGRE_AIU_TOKEN, '/') . '\s*$/mi', $robots);
        if ($s['training'] !== 'none' && !$has_token) {
            $checks[] = ['level' => 'error', 'msg' => __('Le robots.txt servi ne contient pas le groupe __usage_ai-training (cache, fichier physique ou autre plugin). Videz les caches puis relancez le diagnostic.', 'rankit-agent-ready')];
        } elseif ($s['training'] !== 'none') {
            $checks[] = ['level' => 'ok', 'msg' => __('Le robots.txt servi contient bien le groupe __usage_ai-training.', 'rankit-agent-ready')];
        } elseif ($has_token) {
            $checks[] = ['level' => 'info', 'msg' => __('Le robots.txt servi contient un groupe __usage_ai-training qui ne vient pas de ce réglage (fichier physique ou autre plugin).', 'rankit-agent-ready')];
        }
        if ($s['training'] === 'none' && rankagre_aiu_wildcard_disallows_all($robots)) {
            $checks[] = ['level' => 'warning', 'msg' => __('Votre robots.txt bloque tout pour « User-agent: * », mais cela n\'exprime AUCUNE préférence d\'entraînement selon la spécification. Choisissez « Refuser l\'entraînement IA » si c\'est votre intention.', 'rankit-agent-ready')];
        }
    }

    // 2. NoArchive / NoCache sur la page d'accueil (anciens contrôles IA de Bing).
    $html_args = $args;
    $html_args['user-agent'] = 'Mozilla/5.0 (compatible; WP-Agent-Ready-SelfCheck/1.0; +https://wp-agent-ready.com/) AppleWebKit/537.36';
    $html_args['headers']['Accept'] = 'text/html';
    $home = wp_remote_get(home_url('/'), $html_args);
    if (!is_wp_error($home)) {
        $body   = (string) wp_remote_retrieve_body($home);
        $header = wp_remote_retrieve_header($home, 'x-robots-tag');
        $header = is_array($header) ? implode(', ', $header) : (string) $header;
        $legacy = (bool) preg_match('/<meta[^>]+name\s*=\s*["\'](robots|bingbot|msnbot)["\'][^>]*content\s*=\s*["\'][^"\']*\b(noarchive|nocache)\b/i', $body)
            || (bool) preg_match('/<meta[^>]+content\s*=\s*["\'][^"\']*\b(noarchive|nocache)\b[^"\']*["\'][^>]*name\s*=\s*["\'](robots|bingbot|msnbot)["\']/i', $body)
            || (bool) preg_match('/\b(noarchive|nocache)\b/i', $header);
        if ($legacy) {
            $has_new = $s['training'] !== 'none' || $s['bing_grounding'] !== 'allow';
            $checks[] = $has_new
                ? ['level' => 'warning', 'msg' => __('NoArchive ou NoCache détecté sur la page d\'accueil. Comme de nouvelles préférences sont publiées, Microsoft les ignorera dès qu\'il les détectera : vérifiez que l\'entraînement et le grounding choisis ci-dessus reproduisent bien la restriction que vous obteniez avec NoArchive/NoCache.', 'rankit-agent-ready')]
                : ['level' => 'warning', 'msg' => __('NoArchive ou NoCache détecté sur la page d\'accueil. Microsoft cessera de les lire comme préférences IA après le 1er mars 2027. Pour conserver votre restriction, définissez explicitement l\'entraînement et le grounding ci-dessus.', 'rankit-agent-ready')];
        }
        $expected = rankagre_aiu_bing_directives(null);
        if (!empty($expected)) {
            $found = stripos($body, 'name="Bingbot" content="' . $expected[0] . '"') !== false;
            $checks[] = $found
                ? ['level' => 'ok', 'msg' => __('La meta Bingbot est bien présente dans le HTML de la page d\'accueil.', 'rankit-agent-ready')]
                : ['level' => 'warning', 'msg' => __('La meta Bingbot attendue est absente du HTML de la page d\'accueil : videz le cache de pages, puis relancez le diagnostic.', 'rankit-agent-ready')];
        }
    }

    if (empty($checks)) {
        $checks[] = ['level' => 'ok', 'msg' => __('Aucun problème détecté en conditions réelles.', 'rankit-agent-ready')];
    }
    return $checks;
}

/**
 * Le groupe `User-agent: *` interdit-il tout le site (`Disallow: /`) ?
 *
 * @param string $robots Contenu du robots.txt.
 * @return bool
 */
function rankagre_aiu_wildcard_disallows_all(string $robots): bool
{
    $in_wildcard = false;
    $prev_ua     = false;
    foreach (preg_split('/\r\n|\r|\n/', $robots) as $line) {
        $line = trim((string) preg_replace('/#.*$/', '', $line));
        if ($line === '' || strpos($line, ':') === false) {
            continue;
        }
        [$key, $value] = array_map('trim', explode(':', $line, 2));
        $key = strtolower($key);
        if ($key === 'user-agent') {
            $in_wildcard = $prev_ua ? ($in_wildcard || $value === '*') : ($value === '*');
            $prev_ua     = true;
            continue;
        }
        $prev_ua = false;
        if ($in_wildcard && $key === 'disallow' && $value === '/') {
            return true;
        }
    }
    return false;
}

/**
 * Rendu du diagnostic (statique toujours, en conditions réelles sur demande).
 *
 * @return void
 */
function rankagre_aiu_render_diagnostics(): void
{
    $checks = rankagre_aiu_static_checks();

    $run_live = isset($_GET['rankagre_aiu_diag'], $_GET['_wpnonce'])
        && wp_verify_nonce(sanitize_key(wp_unslash($_GET['_wpnonce'])), 'rankagre_aiu_diag');
    if ($run_live) {
        $checks = array_merge($checks, rankagre_aiu_live_checks());
    }

    $icons = [
        'ok'      => ['dashicons-yes-alt', '#00632b'],
        'info'    => ['dashicons-info', '#2271b1'],
        'warning' => ['dashicons-warning', '#996800'],
        'error'   => ['dashicons-dismiss', '#8a1f11'],
    ];
    echo '<ul style="max-width:760px;">';
    foreach ($checks as $check) {
        $icon = $icons[$check['level']] ?? $icons['info'];
        echo '<li style="margin:0 0 8px;"><span class="dashicons ' . esc_attr($icon[0]) . '" style="color:' . esc_attr($icon[1]) . ';"></span> ' . esc_html($check['msg']) . '</li>';
    }
    echo '</ul>';

    $url = wp_nonce_url(
        add_query_arg(['page' => 'rankit-agent-ready', 'rankagre_aiu_diag' => '1'], admin_url('admin.php')) . '#rankagre-aiu',
        'rankagre_aiu_diag'
    );
    echo '<p><a class="button" href="' . esc_url($url) . '">' . esc_html__('Vérifier en conditions réelles (robots.txt servi, page d\'accueil)', 'rankit-agent-ready') . '</a></p>';
}
