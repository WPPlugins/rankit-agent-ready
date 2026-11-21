<?php
/**
 * ============================================================================
 *  Rankit Agent Ready : Multilingual integration (WPML / Polylang)
 * ============================================================================
 *
 * Module dédié à l'intégration des plugins multilingues WPML et Polylang.
 *
 * Stratégie d'intégration : utilisation de l'API WPML uniquement.
 *  - WPML expose `apply_filters('wpml_*', ...)` pour la communication externe.
 *  - Polylang implémente l'API WPML pour compatibilité (depuis 2013).
 *  - Donc utiliser l'API WPML couvre les DEUX plugins en un seul code.
 *
 * Fallback : si ni WPML ni Polylang ne sont actifs, on retourne les valeurs
 * standard WordPress (get_locale() pour la langue globale du site).
 *
 * Niveau 1 — détection langue par post :
 *  - rankagre_get_post_language($post_id) : code langue ('fr', 'en', 'fr_FR', etc.)
 *  - rankagre_get_current_language() : langue active dans le contexte courant
 *  - rankagre_is_multilang_active() : true si WPML ou Polylang est actif
 *
 * Niveau 2 — alternates linguistiques :
 *  - rankagre_get_post_translations($post_id) : tableau [lang_code => [url, locale]]
 *    des traductions disponibles pour ce post.
 *
 * Tous les helpers sont SAFE quand WPML/Polylang sont absents : ils retournent
 * la locale globale du site ou un tableau vide, sans erreur.
 *
 * @package RankitAgentReady
 * @since 0.9.920
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Détecte si un plugin multilingue (WPML ou Polylang) est actif.
 *
 * Stratégie de détection : on vérifie l'existence des filtres canoniques de
 * l'API WPML. Si l'un des deux plugins implémente cette API, les filtres
 * sont enregistrés au hook `plugins_loaded`.
 *
 * IMPORTANT : ce helper retourne false avant `plugins_loaded` (avant que les
 * plugins multilingues aient eu le temps de s'enregistrer). Donc à appeler
 * dans des contextes runtime (template_redirect, init, wp_head), jamais
 * dans le code de chargement du plugin lui-même.
 *
 * @return bool
 */
function is_multilang_active(): bool
{
    // Test canonique : WPML enregistre 'wpml_current_language' au boot,
    // Polylang fait pareil pour compatibilité depuis sa v1.0.
    return has_filter('wpml_current_language') !== false;
}

/**
 * Récupère le code de langue d'un post donné.
 *
 * Retourne le format court (ex: 'fr', 'en', 'de') si WPML/Polylang est actif,
 * ou un code dérivé de get_locale() sinon (ex: 'fr' à partir de 'fr_FR').
 *
 * @param int|null $post_id ID du post. Si null, prend get_the_ID() ou null si hors boucle.
 * @return string Code langue 2 caractères, jamais vide.
 */
function get_post_language(?int $post_id = null): string
{
    if ($post_id === null) {
        $post_id = function_exists('get_the_ID') ? (int) get_the_ID() : 0;
    }

    if ($post_id > 0 && is_multilang_active()) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook owned by WordPress core or WPML.
        $details = apply_filters('wpml_post_language_details', null, $post_id);
        if (is_array($details) && !empty($details['language_code']) && is_string($details['language_code'])) {
            return $details['language_code'];
        }
    }

    // Fallback : extrait le code court de la locale globale
    return locale_to_short_code(get_locale());
}

/**
 * Récupère le code de langue active dans le contexte courant.
 *
 * Utile pour les pages d'archives, le homepage, /llms.txt etc. où il n'y a
 * pas de post associé mais où WPML/Polylang peut quand même fixer une langue
 * via le paramètre URL ou le sous-domaine.
 *
 * @return string Code langue 2 caractères, jamais vide.
 */
function get_current_language(): string
{
    if (is_multilang_active()) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook owned by WordPress core or WPML.
        $code = apply_filters('wpml_current_language', null);
        if (is_string($code) && $code !== '') {
            return $code;
        }
    }
    return locale_to_short_code(get_locale());
}

/**
 * Convertit une locale WP complète (fr_FR) en code court (fr).
 *
 * @param string $locale Locale WordPress.
 * @return string Code court 2 caractères (5 max pour certains comme pt_BR → pt).
 */
function locale_to_short_code(string $locale): string
{
    if ($locale === '') {
        return 'en';
    }
    // Prend la partie avant le premier '_' : fr_FR → fr, pt_BR → pt
    $parts = explode('_', $locale, 2);
    $code = strtolower($parts[0]);
    return $code !== '' ? $code : 'en';
}

/**
 * Convertit un code court de langue en locale WP complète.
 *
 * Utilisé pour le frontmatter YAML qui préfère la locale complète pour
 * compatibilité avec les standards W3C/IETF (BCP 47).
 *
 * Si WPML/Polylang fournit une info plus précise, on l'utilise. Sinon
 * fallback sur une map des paires les plus courantes.
 *
 * @param string $short_code Code court ('fr', 'en', 'de', etc.)
 * @return string Locale complète ('fr_FR', 'en_US', 'de_DE', etc.)
 */
function short_code_to_locale(string $short_code): string
{
    // Si WPML actif, demander la locale précise via son API
    if (is_multilang_active()) {
        // wpml_get_language_information attend un post_id ou un language code
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook owned by WordPress core or WPML.
        $info = apply_filters('wpml_get_language_information', null, $short_code);
        if (is_array($info) && !empty($info['locale']) && is_string($info['locale'])) {
            return $info['locale'];
        }
    }

    // Fallback : map des langues les plus courantes (couvre 95% des cas)
    static $map = [
        'fr' => 'fr_FR',
        'en' => 'en_US',
        'de' => 'de_DE',
        'es' => 'es_ES',
        'it' => 'it_IT',
        'pt' => 'pt_PT',
        'nl' => 'nl_NL',
        'pl' => 'pl_PL',
        'sv' => 'sv_SE',
        'fi' => 'fi_FI',
        'da' => 'da_DK',
        'no' => 'nb_NO',
        'ru' => 'ru_RU',
        'ja' => 'ja',
        'zh' => 'zh_CN',
        'ko' => 'ko_KR',
        'ar' => 'ar',
        'tr' => 'tr_TR',
        'he' => 'he_IL',
        'cs' => 'cs_CZ',
        'el' => 'el',
        'hu' => 'hu_HU',
        'ro' => 'ro_RO',
        'sk' => 'sk_SK',
        'bg' => 'bg_BG',
        'uk' => 'uk',
        'hr' => 'hr',
        'sr' => 'sr_RS',
        'sl' => 'sl_SI',
        'lt' => 'lt_LT',
        'lv' => 'lv',
        'et' => 'et',
        'th' => 'th',
        'vi' => 'vi',
        'id' => 'id_ID',
        'ms' => 'ms_MY',
        'hi' => 'hi_IN',
        'bn' => 'bn_BD',
        'fa' => 'fa_IR',
        'ur' => 'ur',
    ];
    $key = strtolower($short_code);
    return $map[$key] ?? $key;
}

/**
 * Récupère les traductions disponibles d'un post.
 *
 * Retourne un tableau associatif keyed par code langue :
 *   [
 *     'en' => ['url' => 'https://...', 'locale' => 'en_US', 'title' => '...'],
 *     'de' => ['url' => 'https://...', 'locale' => 'de_DE', 'title' => '...'],
 *   ]
 *
 * EXCLUT le post courant (on ne retourne QUE les autres traductions).
 *
 * Retourne un tableau VIDE si :
 *  - WPML/Polylang n'est pas actif
 *  - Le post n'a pas de traductions
 *  - Une seule langue est configurée sur le site
 *
 * @param int $post_id ID du post.
 * @return array<string, array{url: string, locale: string, title: string}>
 */
function get_post_translations(int $post_id): array
{
    if (!is_multilang_active() || $post_id <= 0) {
        return [];
    }

    // Langue du post courant (à exclure du résultat)
    $current_lang = get_post_language($post_id);

    // Récupère la liste des langues actives sur le site via l'API WPML
    // Filtre 'wpml_active_languages' retourne :
    //   ['en' => ['language_code' => 'en', 'native_name' => 'English', ...], ...]
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook owned by WordPress core or WPML.
    $active_languages = apply_filters('wpml_active_languages', null, ['skip_missing' => 1]);
    if (!is_array($active_languages) || empty($active_languages)) {
        return [];
    }

    $translations = [];
    foreach ($active_languages as $lang_code => $lang_data) {
        // Skip la langue du post courant
        if ($lang_code === $current_lang) {
            continue;
        }
        if (!is_string($lang_code) || !is_array($lang_data)) {
            continue;
        }

        // Demande l'ID de la traduction pour cette langue
        // wpml_object_id retourne null si pas de traduction (skip_missing=1)
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook owned by WordPress core or WPML.
        $translated_id = apply_filters('wpml_object_id', $post_id, 'post', false, $lang_code);
        if (!is_int($translated_id) || $translated_id <= 0) {
            continue;
        }

        /* v1.0.0-rc35 (audit sécurité) : la traduction n'est listée que si
           elle est elle-même exposable (publiée, non protégée, non exclue).
           Sinon son existence et son slug fuyaient dans le front matter du
           sibling public — y compris dans le jumeau statique généré depuis
           la session d'un rédacteur, où get_permalink() d'un post privé
           renvoie le joli permalien. */
        $translated_post = get_post($translated_id);
        if (!($translated_post instanceof \WP_Post)
            || $translated_post->post_status !== 'publish'
            || (function_exists(__NAMESPACE__ . '\\is_protected_post') && is_protected_post($translated_post))
            || (function_exists(__NAMESPACE__ . '\\rankagre_should_expose_markdown') && !rankagre_should_expose_markdown($translated_post))) {
            continue;
        }

        // Construit l'URL .md correspondante
        $permalink = get_permalink($translated_id);
        if (!is_string($permalink) || $permalink === '') {
            continue;
        }
        $md_url = permalink_to_md_url($permalink);

        // Récupère le titre traduit
        $translated_title = get_the_title($translated_id);
        $translated_title = wp_strip_all_tags(is_string($translated_title) ? $translated_title : '');

        // Récupère la locale complète pour cette langue
        $locale = '';
        if (!empty($lang_data['default_locale']) && is_string($lang_data['default_locale'])) {
            $locale = $lang_data['default_locale'];
        } else {
            $locale = short_code_to_locale($lang_code);
        }

        $translations[$lang_code] = [
            'url'    => $md_url,
            'locale' => $locale,
            'title'  => $translated_title,
        ];
    }

    return $translations;
}

/**
 * Convertit un permalink HTML en URL Markdown (.md).
 *
 * Logique identique à celle utilisée dans rankit-agent-ready.php pour les
 * archives : si l'URL se termine déjà par une extension, on ajoute .md
 * directement ; sinon on ajoute /.md ou .md selon la présence du trailing slash.
 *
 * @param string $permalink URL HTML du post.
 * @return string URL Markdown correspondante.
 */
function permalink_to_md_url(string $permalink): string
{
    if ($permalink === '') {
        return '';
    }
    // Si l'URL se termine par une extension de fichier (ex: .html), append .md directement
    if (preg_match('#\.[a-z0-9]{1,5}$#i', rtrim($permalink, '/'))) {
        return $permalink . '.md';
    }
    return rtrim($permalink, '/') . '.md';
}

/**
 * Génère un bloc YAML d'alternates linguistiques pour le frontmatter Markdown.
 *
 * Format produit (BCP 47 + URL .md de chaque traduction) :
 *
 *   alternates:
 *     - lang: en_US
 *       url: https://example.com/en/my-article/.md
 *     - lang: de_DE
 *       url: https://example.com/de/mein-artikel/.md
 *
 * Retourne une string VIDE si pas de traductions disponibles (cas mono-langue
 * ou WPML/Polylang absent). Dans ce cas, aucun bloc 'alternates:' n'est ajouté
 * au frontmatter — comportement strictement compatible v0.9.919b.
 *
 * @param int $post_id ID du post.
 * @return string Bloc YAML formaté (avec newline final) ou '' si rien à émettre.
 */
function build_alternates_yaml_block(int $post_id): string
{
    $translations = get_post_translations($post_id);
    if (empty($translations)) {
        return '';
    }

    $lines = ["alternates:"];
    foreach ($translations as $lang_code => $info) {
        // YAML inline list item, indentation 2 espaces
        $lines[] = '  - lang: ' . yaml_quote($info['locale']);
        $lines[] = '    url: ' . yaml_quote($info['url']);
    }
    return implode("\n", $lines) . "\n";
}
