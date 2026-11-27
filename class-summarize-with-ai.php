<?php
namespace RankitAgentReady;

if (!defined('ABSPATH')) exit;
/**
 * ============================================================================
 *  WP AGENT READY : SUMMARIZE WITH AI — Widget de partage de résumé via LLMs
 * ============================================================================
 *
 * Affiche un encart en fin d'article (et/ou via shortcode) proposant aux
 * lecteurs d'obtenir un résumé instantané chez leur assistant IA favori
 * (ChatGPT, Claude, Perplexity, Google AI Mode, Gemini, Mistral / Le Chat).
 *
 * Chaque logo est un lien externe vers la LLM concernée avec un prompt
 * pré-rempli qui demande de résumer l'article (titre + URL + structure 1/2/3).
 *
 * Pourquoi c'est aligné avec la mission Rankit Agent Ready :
 *  - UX visiteur : gain de temps via leur IA préférée
 *  - GEO/SEO : incite l'IA à crawler l'article (l'utilisateur lui demande
 *    explicitement de lire la page), donc plus de chance d'être cité
 *
 * Architecture :
 *  - get_summarize_settings() : lit les options avec defaults
 *  - get_llms_config() : retourne la liste des LLM supportées
 *  - get_default_prompt_template($lang) : prompt par défaut FR ou EN
 *  - resolve_language($settings) : auto-détecte FR/EN via locale ou force
 *  - build_prompt($post, $lang, $custom) : construit le prompt final
 *  - render_widget($post_id) : génère le HTML de l'encart
 *  - inject_after_content($content) : hook the_content si placement auto
 *  - shortcode_handler() : shortcode [rankagre_summarize_with_ai]
 *  - print_styles() : CSS inline une seule fois par requête
 *
 * Sécurité :
 *  - Tous les outputs HTML échappés (esc_html, esc_attr, esc_url)
 *  - Prompt encodé via rawurlencode() pour gérer les accents/retours ligne
 *  - URL externe encodée en base64 dans data-goto puis décodée par JS au click
 *  - SVG logos hardcodés (pas d'input utilisateur)
 *  - JS dans un fichier statique (assets/rankagre-summarize.js), aucun input
 *    utilisateur n'y entre (cf. bloc de doc en tête de ce fichier JS)
 *  - window.open avec 'noopener,noreferrer' (évite le tabnabbing)
 *  - Aucune dépendance externe, aucun appel réseau côté plugin
 *  - Capability manage_options pour le sanitize callback
 *
 * SEO rationale (v0.9.130) :
 *  - Le widget peut générer 6 à 8 liens externes par article (ChatGPT, Claude,
 *    Perplexity, Google AI Mode, Gemini, Le Chat, Grok, DeepSeek). Sur un site
 *    avec ~1000 articles, ça représente 6000-8000 liens sortants vers les mêmes
 *    8 domaines. Impact réel sur le linking profile mesuré par Ahrefs, Semrush,
 *    Majestic, OnCrawl et autres crawlers SEO classiques.
 *  - Pour préserver le PageRank du domaine, les URLs sont encodées en base64
 *    dans un attribut data-goto au lieu d'être servies dans un href. Les
 *    crawlers SEO ne décodent pas le base64 et ne comptent donc PAS ces liens
 *    dans la liste des outbound links du domaine.
 *  - Note honnête : Google fait tourner le JS depuis ~2015 et peut découvrir
 *    les URLs décodées en parsant le JS ou en simulant le click. Le bénéfice
 *    contre Google est donc partiel, mais reste net contre les autres crawlers.
 *
 * Stratégie de chargement JS (v0.9.131) :
 *  - Le JS est servi depuis un fichier statique enqueué (assets/rankagre-summarize.js)
 *    et non plus inline dans wp_footer comme en v0.9.130.
 *  - Avantages : compatible CSP strict (sans 'unsafe-inline'), caché par le
 *    navigateur entre pages (1 download puis 0), plus simple à débugger.
 *  - Le fichier JS lui-même fait ~600 bytes de code (avec commentaires : ~3.8 ko).
 *
 * @package RankitAgentReady
 * @since 0.9.125
 * @since 0.9.130 SEO refactor : <a href> → <span data-goto base64> + JS minimal.
 * @since 0.9.131 JS basculé d'inline vers fichier enqueué (CSP-friendly).
 */


const RANKAGRE_SUMMARIZE_OPTION_KEY = 'rankagre_summarize_settings';

/**
 * Valeurs par défaut des réglages.
 */
function get_summarize_defaults(): array
{
    return [
        'enabled'              => 1,
        'enabled_llms'         => ['chatgpt', 'claude', 'perplexity', 'google_ai', 'gemini', 'mistral'],
        'language'             => 'auto', // 'auto' | 'fr' | 'en'
        'post_types'           => ['post'],
        'placement'            => 'after_content', // 'after_content' | 'before_content' | 'both' | 'shortcode_only' | 'disabled'
        'custom_prompt_fr'     => '', // si vide, utilise le template par défaut
        'custom_prompt_en'     => '',
        /* v1.0.0-rc37 : crédit 100 % opt-in (guideline 10 WordPress.org).
           0 = aucune mention sur le site public ; 1 = mention « Propulsé par
           Rankit Agent Ready » avec lien, uniquement si l'administrateur coche la case. */
        'show_branding'        => 0,
        // v1.0.0-rc1 : nouveaux paramètres
        'enable_google_source' => 1,  // bouton "Ajouter X à vos sources préférées Google" (activé par défaut)
        'custom_label_fr'      => '', // si vide, utilise "Résumer cet article avec :"
        'custom_label_en'      => '', // si vide, utilise "Summarize with AI:"
        // 1.1.0 : apparence. Une valeur vide laisse le thème décider.
        'style_accent'         => '', // couleur principale (bordure, bouton Google), hex
        'style_text'           => '', // couleur du texte, hex
        'style_bg'             => '', // couleur de fond, hex
        'style_radius'         => '', // arrondi des angles en px (0 à 30), vide = 8
        'style_align'          => 'left', // 'left' | 'center' | 'right'
    ];
}

/**
 * Lecture des settings avec fusion des defaults (defense-in-depth si une
 * clé manque suite à un import partiel ou un update intermédiaire).
 */
function get_summarize_settings(): array
{
    $stored = get_option(RANKAGRE_SUMMARIZE_OPTION_KEY, []);
    if (!is_array($stored)) $stored = [];
    return array_merge(get_summarize_defaults(), $stored);
}

/* v1.0.0-rc37 : la migration rc34 qui recochait le lien du crédit sur les
   sites existants est retirée : le crédit est désormais opt-in. */

/**
 * Liste des LLM supportées avec leurs URL templates et leurs SVG inline.
 *
 * Les URL templates utilisent le placeholder {prompt} qui sera remplacé
 * par le prompt rawurlencode() au moment du render.
 *
 * v0.9.128 : refonte complète des SVG. Les icônes stylisées génériques de
 * 0.9.125 (formes géométriques évoquant chaque marque) étaient considérées
 * comme moches et peu reconnaissables ("repoussoir" plutôt qu'incitatif).
 * On utilise maintenant les LOGOS OFFICIELS de chaque marque, dans leur
 * forme reconnaissable et avec leurs couleurs Pantone officielles. Format :
 * 24x24 viewBox, currentColor (le tinting se fait via --rankagre-llm-color en
 * CSS variable), pas d'attributs width/height inline (laisse le CSS gérer).
 *
 * Statut légal : l'usage des logos officiels pour faire un lien vers le
 * service de la marque est généralement toléré (fair use / usage nominatif).
 * C'est ce que font Qwairy, Search Console, et la plupart des intégrations
 * tierces. Ce n'est PAS l'incorporation de la marque dans un produit
 * concurrent ou dérivé. Si une marque demandait un retrait, on remplace
 * trivialement le SVG concerné par une icône générique.
 *
 * Sources des SVG : logos officiels OpenAI, Anthropic, Perplexity, Google,
 * Mistral. Aucune modification visuelle des marques (juste optimisations
 * structurelles : suppression des attributs Tailwind, normalisation viewBox).
 *
 * @since 0.9.125
 * @since 0.9.128 SVG remplacés par les vrais logos officiels.
 */
function get_llms_config(): array
{
    return [
        'chatgpt' => [
            'name'         => 'ChatGPT',
            'url_template' => 'https://chatgpt.com/?prompt={prompt}',
            'color'        => '#10a37f',
            'svg'          => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" fill-rule="evenodd" aria-hidden="true"><path d="M21.55 10.004a5.416 5.416 0 00-.478-4.501c-1.217-2.09-3.662-3.166-6.05-2.66A5.59 5.59 0 0010.831 1C8.39.995 6.224 2.546 5.473 4.838A5.553 5.553 0 001.76 7.496a5.487 5.487 0 00.691 6.5 5.416 5.416 0 00.477 4.502c1.217 2.09 3.662 3.165 6.05 2.66A5.586 5.586 0 0013.168 23c2.443.006 4.61-1.546 5.361-3.84a5.553 5.553 0 003.715-2.66 5.488 5.488 0 00-.693-6.497v.001zm-8.381 11.558a4.199 4.199 0 01-2.675-.954c.034-.018.093-.05.132-.074l4.44-2.53a.71.71 0 00.364-.623v-6.176l1.877 1.069c.02.01.033.029.036.05v5.115c-.003 2.274-1.87 4.118-4.174 4.123zM4.192 17.78a4.059 4.059 0 01-.498-2.763c.032.02.09.055.131.078l4.44 2.53c.225.13.504.13.73 0l5.42-3.088v2.138a.068.068 0 01-.027.057L9.9 19.288c-1.999 1.136-4.552.46-5.707-1.51h-.001zM3.023 8.216A4.15 4.15 0 015.198 6.41l-.002.151v5.06a.711.711 0 00.364.624l5.42 3.087-1.876 1.07a.067.067 0 01-.063.005l-4.489-2.559c-1.995-1.14-2.679-3.658-1.53-5.63h.001zm15.417 3.54l-5.42-3.088L14.896 7.6a.067.067 0 01.063-.006l4.489 2.557c1.998 1.14 2.683 3.662 1.529 5.633a4.163 4.163 0 01-2.174 1.807V12.38a.71.71 0 00-.363-.623zm1.867-2.773a6.04 6.04 0 00-.132-.078l-4.44-2.53a.731.731 0 00-.729 0l-5.42 3.088V7.325a.068.068 0 01.027-.057L14.1 4.713c2-1.137 4.555-.46 5.707 1.513.487.833.664 1.809.499 2.757h.001zm-11.741 3.81l-1.877-1.068a.065.065 0 01-.036-.051V6.559c.001-2.277 1.873-4.122 4.181-4.12.976 0 1.92.338 2.671.954-.034.018-.092.05-.131.073l-4.44 2.53a.71.71 0 00-.365.623l-.003 6.173v.002zm1.02-2.168L12 9.25l2.414 1.375v2.75L12 14.75l-2.415-1.375v-2.75z"/></svg>',
        ],
        'claude' => [
            'name'         => 'Claude',
            'url_template' => 'https://claude.ai/new?q={prompt}',
            'color'        => '#d97757',
            'svg'          => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" fill-rule="evenodd" aria-hidden="true"><path d="M4.709 15.955l4.72-2.647.08-.23-.08-.128H9.2l-.79-.048-2.698-.073-2.339-.097-2.266-.122-.571-.121L0 11.784l.055-.352.48-.321.686.06 1.52.103 2.278.158 1.652.097 2.449.255h.389l.055-.157-.134-.098-.103-.097-2.358-1.596-2.552-1.688-1.336-.972-.724-.491-.364-.462-.158-1.008.656-.722.881.06.225.061.893.686 1.908 1.476 2.491 1.833.365.304.145-.103.019-.073-.164-.274-1.355-2.446-1.446-2.49-.644-1.032-.17-.619a2.97 2.97 0 01-.104-.729L6.283.134 6.696 0l.996.134.42.364.62 1.414 1.002 2.229 1.555 3.03.456.898.243.832.091.255h.158V9.01l.128-1.706.237-2.095.23-2.695.08-.76.376-.91.747-.492.584.28.48.685-.067.444-.286 1.851-.559 2.903-.364 1.942h.212l.243-.242.985-1.306 1.652-2.064.73-.82.85-.904.547-.431h1.033l.76 1.129-.34 1.166-1.064 1.347-.881 1.142-1.264 1.7-.79 1.36.073.11.188-.02 2.856-.606 1.543-.28 1.841-.315.833.388.091.395-.328.807-1.969.486-2.309.462-3.439.813-.042.03.049.061 1.549.146.662.036h1.622l3.02.225.79.522.474.638-.079.485-1.215.62-1.64-.389-3.829-.91-1.312-.329h-.182v.11l1.093 1.068 2.006 1.81 2.509 2.33.127.578-.322.455-.34-.049-2.205-1.657-.851-.747-1.926-1.62h-.128v.17l.444.649 2.345 3.521.122 1.08-.17.353-.608.213-.668-.122-1.374-1.925-1.415-2.167-1.143-1.943-.14.08-.674 7.254-.316.37-.729.28-.607-.461-.322-.747.322-1.476.389-1.924.315-1.53.286-1.9.17-.632-.012-.042-.14.018-1.434 1.967-2.18 2.945-1.726 1.845-.414.164-.717-.37.067-.662.401-.589 2.388-3.036 1.44-1.882.93-1.086-.006-.158h-.055L4.132 18.56l-1.13.146-.487-.456.061-.746.231-.243 1.908-1.312-.006.006z"/></svg>',
        ],
        'perplexity' => [
            'name'         => 'Perplexity',
            'url_template' => 'https://www.perplexity.ai/search?q={prompt}',
            'color'        => '#22b8cd',
            'svg'          => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" fill-rule="evenodd" aria-hidden="true"><path d="M19.785 0v7.272H22.5V17.62h-2.935V24l-7.037-6.194v6.145h-1.091v-6.152L4.392 24v-6.465H1.5V7.188h2.884V0l7.053 6.494V.19h1.09v6.49L19.786 0zm-7.257 9.044v7.319l5.946 5.234V14.44l-5.946-5.397zm-1.099-.08l-5.946 5.398v7.235l5.946-5.234V8.965zm8.136 7.58h1.844V8.349H13.46l6.105 5.54v2.655zm-8.982-8.28H2.59v8.195h1.8v-2.576l6.192-5.62zM5.475 2.476v4.71h5.115l-5.115-4.71zm13.219 0l-5.115 4.71h5.115v-4.71z"/></svg>',
        ],
        'google_ai' => [
            'name'         => 'Google AI Mode',
            'url_template' => 'https://www.google.com/search?udm=50&q={prompt}',
            'color'        => '#4285f4',
            'svg'          => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2L13.09 8.26L20 9L13.09 9.74L12 16L10.91 9.74L4 9L10.91 8.26L12 2Z"/><path d="M19 14L19.5 16.5L22 17L19.5 17.5L19 20L18.5 17.5L16 17L18.5 16.5L19 14Z"/><path d="M5 14L5.5 16.5L8 17L5.5 17.5L5 20L4.5 17.5L2 17L4.5 16.5L5 14Z"/></svg>',
        ],
        'gemini' => [
            'name'         => 'Gemini',
            'url_template' => 'https://gemini.google.com/app?q={prompt}',
            'color'        => '#1c69ff',
            'svg'          => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" fill-rule="evenodd" aria-hidden="true"><path d="M20.616 10.835a14.147 14.147 0 01-4.45-3.001 14.111 14.111 0 01-3.678-6.452.503.503 0 00-.975 0 14.134 14.134 0 01-3.679 6.452 14.155 14.155 0 01-4.45 3.001c-.65.28-1.318.505-2.002.678a.502.502 0 000 .975c.684.172 1.35.397 2.002.677a14.147 14.147 0 014.45 3.001 14.112 14.112 0 013.679 6.453.502.502 0 00.975 0c.172-.685.397-1.351.677-2.003a14.145 14.145 0 013.001-4.45 14.113 14.113 0 016.453-3.678.503.503 0 000-.975 13.245 13.245 0 01-2.003-.678z"/></svg>',
        ],
        'mistral' => [
            'name'         => 'Le Chat',
            'url_template' => 'https://chat.mistral.ai/chat?q={prompt}',
            'color'        => '#fa520f',
            'svg'          => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" fill-rule="evenodd" aria-hidden="true"><path d="M3.428 3.4h3.429v3.428h3.429v3.429h-.002 3.431V6.828h3.427V3.4h3.43v13.714H24v3.429H13.714v-3.428h-3.428v-3.429h-3.43v3.428h3.43v3.429H0v-3.429h3.428V3.4zm10.286 13.715h3.428v-3.429h-3.427v3.429z"/></svg>',
        ],
        /* v0.9.128 : Grok (xAI) et DeepSeek ajoutés en options optionnelles.
           Pas inclus dans get_summarize_defaults()['enabled_llms'] pour ne
           pas surprendre les installations existantes : l'admin doit les
           cocher explicitement dans la section Découverte IA pour les
           afficher. URLs de prompt vérifiées en mai 2026 ; si Grok ou
           DeepSeek changent leur format, modifier ici. */
        'grok' => [
            'name'         => 'Grok',
            'url_template' => 'https://grok.com/?q={prompt}',
            'color'        => '#000000',
            'svg'          => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" fill-rule="evenodd" aria-hidden="true"><path d="M9.27 15.29l7.978-5.897c.391-.29.95-.177 1.137.272.98 2.369.542 5.215-1.41 7.169-1.951 1.954-4.667 2.382-7.149 1.406l-2.711 1.257c3.889 2.661 8.611 2.003 11.562-.953 2.341-2.344 3.066-5.539 2.388-8.42l.006.007c-.983-4.232.242-5.924 2.75-9.383.06-.082.12-.164.179-.248l-3.301 3.305v-.01L9.267 15.292M7.623 16.723c-2.792-2.67-2.31-6.801.071-9.184 1.761-1.763 4.647-2.483 7.166-1.425l2.705-1.25a7.808 7.808 0 00-1.829-1A8.975 8.975 0 005.984 5.83c-2.533 2.536-3.33 6.436-1.962 9.764 1.022 2.487-.653 4.246-2.34 6.022-.599.63-1.199 1.259-1.682 1.925l7.62-6.815"/></svg>',
        ],
        'deepseek' => [
            'name'         => 'DeepSeek',
            'url_template' => 'https://chat.deepseek.com/?q={prompt}',
            'color'        => '#4d6bfe',
            'svg'          => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" fill-rule="evenodd" aria-hidden="true"><path d="M23.748 4.482c-.254-.124-.364.113-.512.234-.051.039-.094.09-.137.136-.372.397-.806.657-1.373.626-.829-.046-1.537.214-2.163.848-.133-.782-.575-1.248-1.247-1.548-.352-.156-.708-.311-.955-.65-.172-.241-.219-.51-.305-.774-.055-.16-.11-.323-.293-.35-.2-.031-.278.136-.356.276-.313.572-.434 1.202-.422 1.84.027 1.436.633 2.58 1.838 3.393.137.093.172.187.129.323-.082.28-.18.552-.266.833-.055.179-.137.217-.329.14a5.526 5.526 0 01-1.736-1.18c-.857-.828-1.631-1.742-2.597-2.458a11.365 11.365 0 00-.689-.471c-.985-.957.13-1.743.388-1.836.27-.098.093-.432-.779-.428-.872.004-1.67.295-2.687.684a3.055 3.055 0 01-.465.137 9.597 9.597 0 00-2.883-.102c-1.885.21-3.39 1.102-4.497 2.623C.082 8.606-.231 10.684.152 12.85c.403 2.284 1.569 4.175 3.36 5.653 1.858 1.533 3.997 2.284 6.438 2.14 1.482-.085 3.133-.284 4.994-1.86.47.234.962.327 1.78.397.63.059 1.236-.03 1.705-.128.735-.156.684-.837.419-.961-2.155-1.004-1.682-.595-2.113-.926 1.096-1.296 2.746-2.642 3.392-7.003.05-.347.007-.565 0-.845-.004-.17.035-.237.23-.256a4.173 4.173 0 001.545-.475c1.396-.763 1.96-2.015 2.093-3.517.02-.23-.004-.467-.247-.588zM11.581 18c-2.089-1.642-3.102-2.183-3.52-2.16-.392.024-.321.471-.235.763.09.288.207.486.371.739.114.167.192.416-.113.603-.673.416-1.842-.14-1.897-.167-1.361-.802-2.5-1.86-3.301-3.307-.774-1.393-1.224-2.887-1.298-4.482-.02-.386.093-.522.477-.592a4.696 4.696 0 011.529-.039c2.132.312 3.946 1.265 5.468 2.774.868.86 1.525 1.887 2.202 2.891.72 1.066 1.494 2.082 2.48 2.914.348.292.625.514.891.677-.802.09-2.14.11-3.054-.614zm1-6.44a.306.306 0 01.415-.287.302.302 0 01.2.288.306.306 0 01-.31.307.303.303 0 01-.304-.308zm3.11 1.596c-.2.081-.399.151-.59.16a1.245 1.245 0 01-.798-.254c-.274-.23-.47-.358-.552-.758a1.73 1.73 0 01.016-.588c.07-.327-.008-.537-.239-.727-.187-.156-.426-.199-.688-.199a.559.559 0 01-.254-.078c-.11-.054-.2-.19-.114-.358.028-.054.16-.186.192-.21.356-.202.767-.136 1.146.016.352.144.618.408 1.001.782.391.451.462.576.685.914.176.265.336.537.445.848.067.195-.019.354-.25.452z"/></svg>',
        ],
    ];
}

/**
 * Template de prompt par défaut, FR ou EN.
 *
 * Inspiré de la convention Qwairy : structure en 3 points (aperçu, points
 * clés, recommandations) + clause de garde-fou anti-hallucination
 * (« si tu ne peux pas accéder à l'URL, dis-le clairement »).
 *
 * Placeholders supportés : {TITLE}, {URL}, {EXCERPT}, {SITE_NAME}
 */
function get_default_prompt_template(string $lang): string
{
    if ($lang === 'fr') {
        return "Résume cet article de façon claire et concise.\n\nTitre : {TITLE}\nURL : {URL}\n\nMerci de fournir :\n1. Un aperçu du sujet principal\n2. Les points clés à retenir\n3. Les recommandations pratiques ou conclusions\n\nSi tu ne peux pas accéder à l'URL ci-dessus, dis-le clairement et base ton résumé uniquement sur les informations fournies ici, sans deviner le reste.\n\nGarde le résumé informatif tout en restant accessible.";
    }
    return "Summarize this article in a clear and concise way.\n\nTitle: {TITLE}\nURL: {URL}\n\nPlease provide:\n1. A brief overview of the main topic\n2. The key insights and takeaways\n3. The main conclusions or practical recommendations\n\nIf you cannot access the article at the URL above, say so clearly and base your summary only on the information provided here, without guessing at the rest.\n\nKeep the summary informative yet accessible.";
}

/**
 * Détermine la langue effective du widget pour la requête courante.
 *
 * 'auto' (défaut) : auto-détection via determine_locale() / get_locale().
 * Si le locale commence par 'fr' → 'fr', sinon 'en'.
 * 'fr' / 'en' : force la langue (utile pour sites bilingues ou polyglots
 * qui veulent garder un comportement constant indépendamment du locale).
 */
function resolve_summarize_language(array $settings): string
{
    $setting = isset($settings['language']) ? (string) $settings['language'] : 'auto';
    if ($setting === 'fr') return 'fr';
    if ($setting === 'en') return 'en';
    // Auto-détection
    $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
    return strpos((string) $locale, 'fr') === 0 ? 'fr' : 'en';
}

/**
 * Construit le prompt final à envoyer à la LLM pour un post donné.
 *
 * Remplace les placeholders {TITLE}, {URL}, {EXCERPT}, {SITE_NAME} dans
 * le template (custom si fourni, sinon défaut FR ou EN) par les valeurs
 * réelles, après strip et sanitize pour éviter tout HTML injection ou
 * caractère problématique en URL.
 */
function build_summarize_prompt(\WP_Post $post, string $lang, string $custom_template = ''): string
{
    $template = $custom_template !== '' ? $custom_template : get_default_prompt_template($lang);

    /* v0.9.127 : extraction de l'excerpt SANS appeler get_the_excerpt()
       Pourquoi : get_the_excerpt() fait fallback sur wp_trim_excerpt() quand le
       champ post_excerpt est vide. Or wp_trim_excerpt() appelle
       apply_filters('the_content', ...) en interne pour traiter le contenu de
       l'article. Comme notre fonction est appelée DEPUIS le hook the_content
       (via inject_summarize_after_content), on déclenche une récursion infinie :
            the_content → render_summarize_widget → build_summarize_prompt
            → get_the_excerpt → wp_trim_excerpt → the_content (récursif !)
       Résultat : timeout PHP → 503 Service Unavailable côté serveur.

       Fix : on lit DIRECTEMENT $post->post_excerpt (le champ BDD brut), et si
       vide on construit un excerpt manuel via wp_strip_all_tags + wp_trim_words
       sur $post->post_content. Aucun filtre WordPress n'est invoqué, donc
       aucune récursion possible. */
    $title     = wp_strip_all_tags((string) get_the_title($post));
    $url       = (string) get_permalink($post);

    if (!empty($post->post_excerpt)) {
        $excerpt = wp_strip_all_tags((string) $post->post_excerpt);
    } else {
        // Fallback : trim manuel du contenu brut, 55 mots (default WordPress)
        $raw = wp_strip_all_tags((string) $post->post_content);
        $excerpt = function_exists('wp_trim_words') ? wp_trim_words($raw, 55, '...') : mb_substr($raw, 0, 300);
    }
    $site_name = wp_strip_all_tags((string) get_bloginfo('name'));

    if (mb_strlen($excerpt) > 500) {
        $excerpt = mb_substr($excerpt, 0, 497) . '...';
    }

    return strtr($template, [
        '{TITLE}'     => $title,
        '{URL}'       => $url,
        '{EXCERPT}'   => $excerpt,
        '{SITE_NAME}' => $site_name,
    ]);
}

/**
 * Génère le HTML du widget pour un post donné.
 *
 * Retourne une chaîne vide si :
 *  - Le widget est désactivé globalement (option 'enabled' à 0)
 *  - Aucun post valide n'est trouvé
 *  - Le post n'est pas dans les post_types autorisés
 *  - Aucune LLM n'est cochée
 *
 * Le CSS est imprimé une seule fois par requête (cf. print_summarize_styles).
 */
function render_summarize_widget(int $post_id = 0, ?array $settings = null): string
{
    // F-005 (v0.9.130) : permettre de passer $settings en paramètre pour éviter
    // un double appel à get_summarize_settings() quand on est déjà dans le hook
    // inject_summarize_after_content qui a déjà fait l'appel. L'object cache
    // WordPress cache get_option donc l'impact est faible, mais c'est plus
    // propre et évite un cache miss potentiel sur des hits frais.
    if ($settings === null) {
        $settings = get_summarize_settings();
    }
    if (empty($settings['enabled']) || $settings['placement'] === 'disabled') {
        return '';
    }

    if ($post_id === 0) {
        $post_id = (int) get_the_ID();
    }
    if ($post_id <= 0) return '';

    $post = get_post($post_id);
    if (!$post || $post->post_status !== 'publish') return '';

    // Vérification du post_type
    $allowed_pts = is_array($settings['post_types']) ? $settings['post_types'] : ['post'];
    if (!in_array($post->post_type, $allowed_pts, true)) return '';

    // v1.0.0-rc1 : exclusion par post-meta. Si l'admin a coché "Ne pas afficher
    // le widget Résumer sur cet article" dans la meta-box, on n'injecte rien.
    if (get_post_meta($post_id, '_rankagre_exclude_summarize', true)) return '';

    // LLM cochées
    $enabled_llms = is_array($settings['enabled_llms']) ? $settings['enabled_llms'] : [];
    if (empty($enabled_llms)) return '';

    $lang   = resolve_summarize_language($settings);
    $custom = $lang === 'fr'
        ? (string) ($settings['custom_prompt_fr'] ?? '')
        : (string) ($settings['custom_prompt_en'] ?? '');
    $prompt = build_summarize_prompt($post, $lang, $custom);
    $encoded_prompt = rawurlencode($prompt);

    $llms_config = get_llms_config();

    /* v0.9.129 : refonte sobre du wording. On garde un label court (style Qwairy
       "Summarize with AI") au lieu du titre + description séparés. Plus discret,
       plus pro, s'intègre mieux dans le flow de lecture de l'article.

       v1.0.0-rc1 : le label est désormais personnalisable à 2 niveaux :
       1. Override par post via post-meta '_rankagre_custom_summarize_label'
       2. Override global via settings 'custom_label_fr' / 'custom_label_en'
       Priorité : post-meta > setting global > default i18n. */
    if ($lang === 'fr') {
        $default_label = __('Summarize this post with:', 'rankit-agent-ready');
        $aria_label    = __('Summarize this post with AI', 'rankit-agent-ready');
        $aria_prefix   = __('Summarize with', 'rankit-agent-ready');
        $new_tab       = __('(opens in a new tab)', 'rankit-agent-ready');
        $branding      = __('Powered by', 'rankit-agent-ready');
        $global_label  = (string) ($settings['custom_label_fr'] ?? '');
    } else {
        $default_label = __('Summarize with AI:', 'rankit-agent-ready');
        $aria_label    = __('Summarize this article with AI', 'rankit-agent-ready');
        $aria_prefix   = __('Summarize with', 'rankit-agent-ready');
        $new_tab       = __('(opens in a new tab)', 'rankit-agent-ready');
        $branding      = __('Powered by', 'rankit-agent-ready');
        $global_label  = (string) ($settings['custom_label_en'] ?? '');
    }

    // Cascade de fallback : post-meta > setting global > default i18n
    $post_label = trim((string) get_post_meta($post_id, '_rankagre_custom_summarize_label', true));
    if ($post_label !== '') {
        $label_text = $post_label;
    } elseif (trim($global_label) !== '') {
        $label_text = $global_label;
    } else {
        $label_text = $default_label;
    }

    /* v0.9.127 : le CSS est imprimé sur wp_head (cf. hook plus bas) au lieu
       d'être injecté au milieu du body. Garanti compatibilité plugins de
       cache HTML strict + structure document HTML sémantiquement correcte. */

    ob_start();
    ?>
    <aside class="rankagre-summarize-widget" role="complementary" aria-label="<?php echo esc_attr($aria_label); ?>">
        <span class="rankagre-summarize-label"><?php echo esc_html($label_text); ?></span>
        <span class="rankagre-summarize-llms" role="list">
            <?php foreach ($enabled_llms as $llm_key):
                if (!isset($llms_config[$llm_key])) continue;
                $llm = $llms_config[$llm_key];
                // Remplacement du placeholder {prompt} dans l'URL template, puis
                // encodage base64 de l'URL complète pour éviter qu'elle soit comptée
                // comme un lien sortant par les crawlers SEO (Ahrefs, Semrush, etc.)
                // et donc préserver le PageRank du domaine. Voir bloc 'SEO RATIONALE'
                // en tête de ce fichier pour la justification complète.
                $href_decoded = str_replace('{prompt}', $encoded_prompt, $llm['url_template']);
                /* La valeur porte le préfixe « wparr: » (historiquement « wpar: »). Sans lui, « aHR0cHM6… »
                   ressemble à un chemin relatif : les aspirateurs qui ramassent
                   toutes les valeurs d'attributs la demandaient au serveur
                   (/article/aHR0cHM6…) et produisaient des milliers de 404.
                   Avec un préfixe de schéma, c'est une URL absolue d'un schéma
                   inconnu, qu'aucun robot ne demande. Préfixe « wparr: » = base64
                   inversé (strrev), qui retire en plus la signature « aHR0c » que
                   certains outils décodent pour compter les liens sortants. */
                // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Intentional URL obfuscation for SEO (prevent crawlers from counting as outbound link). See SEO RATIONALE block at top of file.
                $href_b64     = strrev(base64_encode($href_decoded)); // base64 inversé : plus de signature « aHR0c »
                ?>
                <span class="rankagre-summarize-llm"
                      data-goto="wparr:<?php echo esc_attr($href_b64); ?>"
                      data-external="true"
                      data-llm="<?php echo esc_attr($llm_key); ?>"
                      style="--rankagre-llm-color: <?php echo esc_attr($llm['color']); ?>"
                      role="button"
                      tabindex="0"
                      title="<?php echo esc_attr($aria_prefix . ' ' . $llm['name'] . ' ' . $new_tab); ?>"
                      aria-label="<?php echo esc_attr($aria_prefix . ' ' . $llm['name'] . ' ' . $new_tab); ?>">
                    <?php
                    // SVG hardcodé dans get_llms_config(), pas d'input utilisateur,
                    // donc safe à echo. Aucune capability check requise ici car
                    // c'est du contenu statique côté serveur.
                    echo wp_kses($llm['svg'], \RankitAgentReady\kses_svg());
                    ?>
                </span>
            <?php endforeach; ?>
        </span>

        <?php
        /* v1.0.0-rc1 : bouton "Ajouter [domaine] à vos sources préférées Google".
           v1.0.0-rc18 : SORTI du conteneur .rankagre-summarize-llms et placé
           en dessous, sur sa propre ligne (.rankagre-summarize-google-row), car
           sémantiquement c'est une action distincte (ajouter le site aux
           sources Google) et non un choix de LLM pour résumer.

           Logique de masquage (priorité décroissante) :
             1. post-meta '_rankagre_hide_google_source' = 1 → caché sur ce post
             2. setting global 'enable_google_source' = 0 → caché partout
             3. sinon → affiché */
        $hide_google_post = (bool) get_post_meta($post_id, '_rankagre_hide_google_source', true);
        $show_google = !empty($settings['enable_google_source']) && !$hide_google_post;
        if ($show_google):
            $site_host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
            /* v1.0.0-rc18 : on retire le préfixe www. du host AVANT de le
               passer à Google. Avant ce fix, l'URL contenait
               q=www.nouvelouest.com alors que Google attend le domaine nu
               nouvelouest.com. Le www. n'est pas un sous-domaine distinct
               pour Google Preferred Sources, il fausse le matching. */
            $google_host = preg_replace('/^www\./i', '', strtolower($site_host));
            $google_url = 'https://www.google.com/preferences/source?q=' . rawurlencode($google_host);
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Same SEO rationale as LLM buttons above (prevent outbound link counting).
            $google_b64 = strrev(base64_encode($google_url));

            /* v1.0.0-rc1 : nettoyage du domaine pour l'affichage seulement.
               On affiche "nouvelouest" plutôt que "nouvelouest.com" : plus
               propre, moins technique, plus marquant comme nom de marque.

               Cas couverts par la regex :
                - www. en préfixe → retiré
                - TLD composé (.co.uk, .com.br, .com.au) → retiré
                - TLD simple 2-4 chars (.com, .fr, .info) → retiré
                - TLD exotique 5+ chars (.museum, .aero) → conservé (rare)
                - Sous-domaines conservés (sub.monsite.fr → sub.monsite)

               Le domaine sans www. (avec extension) reste utilisé pour l'URL
               Google ci-dessus, seul l'affichage retire aussi le TLD. */
            $display_domain = $google_host;
            if (preg_match('/^(.+)\.[a-z]{2,3}\.[a-z]{2,3}$/', $display_domain, $m)) {
                $display_domain = $m[1];
            } elseif (preg_match('/^(.+)\.[a-z]{2,4}$/', $display_domain, $m)) {
                $display_domain = $m[1];
            }

            if ($lang === 'fr') {
                /* translators: %s: nom de domaine du site (sans www ni extension) */
                $google_label = sprintf(__('Add %s to your preferred sources', 'rankit-agent-ready'), $display_domain);
                /* translators: %s: nom de domaine du site (sans www ni extension) */
                $google_title = sprintf(__('Add %s to your Google preferred sources', 'rankit-agent-ready'), $display_domain);
            } else {
                /* translators: %s: nom de domaine du site (sans www ni extension) */
                $google_label = sprintf(__('Add %s to your preferred sources', 'rankit-agent-ready'), $display_domain);
                /* translators: %s: nom de domaine du site (sans www ni extension) */
                $google_title = sprintf(__('Add %s to your Google preferred sources', 'rankit-agent-ready'), $display_domain);
            }
            ?>
            <div class="rankagre-summarize-google-row">
                <span class="rankagre-summarize-google-source"
                      data-goto="wparr:<?php echo esc_attr($google_b64); ?>"
                      data-external="true"
                      role="button"
                      tabindex="0"
                      title="<?php echo esc_attr($google_title . ' ' . $new_tab); ?>"
                      aria-label="<?php echo esc_attr($google_title . ' ' . $new_tab); ?>">
                    <?php
                    /* SVG officiel Google Preferred Sources, badge composite à 2 paths
                       (couleurs #C2E7FF fond + #00639B icône). Copié verbatim depuis
                       le JS de référence (rankagre-summarize.js uploadé par le user).
                       Hardcodé, pas d'input dynamique, donc safe à echo brut. */
                    echo '<svg viewBox="0 0 109 110" fill="none" aria-hidden="true">'
                        . '<path d="M44.38 12.837c.5-.41.751-.614.98-.786a15.124 15.124 0 0 1 18.217 0c.229.172.48.377.98.786.224.182.336.274.446.36a15.118 15.118 0 0 0 8.871 3.222c.14.004.285.006.574.01.648.008.971.012 1.258.026 6.748.34 12.448 5.112 13.955 11.683.064.28.124.596.244 1.231.054.283.08.425.11.563a15.053 15.053 0 0 0 4.72 8.156c.105.094.214.188.433.376.49.421.736.632.946.827a15.037 15.037 0 0 1 3.164 17.9c-.131.254-.29.536-.606 1.099-.141.252-.212.377-.279.501a15.032 15.032 0 0 0-1.639 9.275c.02.14.043.282.09.566.105.638.157.956.192 1.24.837 6.69-2.884 13.12-9.108 15.741-.264.111-.567.226-1.173.454-.27.102-.405.153-.536.205a15.088 15.088 0 0 0-7.231 6.054c-.075.12-.148.244-.296.492-.33.555-.496.832-.651 1.073a15.113 15.113 0 0 1-17.12 6.216c-.273-.084-.579-.19-1.19-.404a33.5 33.5 0 0 0-.543-.187 15.13 15.13 0 0 0-9.44 0c-.133.044-.27.092-.542.187-.611.213-.917.32-1.191.404a15.113 15.113 0 0 1-17.119-6.216c-.155-.24-.32-.518-.651-1.074-.148-.247-.222-.371-.296-.49a15.088 15.088 0 0 0-7.231-6.055c-.13-.052-.266-.103-.536-.205-.606-.228-.909-.343-1.173-.454-6.225-2.622-9.945-9.051-9.108-15.74.035-.285.087-.603.192-1.24.046-.285.07-.428.09-.567a15.032 15.032 0 0 0-1.64-9.275c-.066-.124-.137-.25-.278-.501-.317-.563-.475-.845-.606-1.1a15.038 15.038 0 0 1 3.164-17.9c.21-.194.455-.405.946-.826.219-.188.328-.282.433-.376a15.054 15.054 0 0 0 4.72-8.156c.03-.138.056-.28.11-.563.12-.634.18-.952.244-1.23 1.507-6.572 7.207-11.344 13.955-11.684.287-.014.61-.018 1.258-.026.289-.004.433-.006.574-.01 3.226-.1 6.335-1.23 8.87-3.222.111-.086.223-.178.447-.36z" fill="#C2E7FF"/>'
                        . '<path d="M52.383 57.314l4.168-2.538 4.168 2.538-1.099-4.8 3.665-3.185-4.81-.416-1.924-4.523-1.924 4.523-4.81.416 3.665 3.185-1.1 4.8zm.87 12.002h10.26c-.213.8-.58 1.446-1.099 1.938-.519.493-1.19.8-2.015.924l-19.972 2.446c-1.008.154-1.916-.084-2.725-.715-.81-.631-1.275-1.454-1.398-2.47l-2.427-20.171c-.122-1.016.122-1.924.733-2.724.61-.8 1.42-1.262 2.427-1.385l2.108-.277v3.693l-1.65.23 2.474 20.173 13.284-1.662zm-6.78-3.693c-1.007 0-1.87-.362-2.587-1.085a3.57 3.57 0 0 1-1.077-2.608V41.62a3.57 3.57 0 0 1 1.077-2.608c.717-.723 1.58-1.084 2.588-1.084h20.155c1.007 0 1.87.361 2.588 1.084a3.57 3.57 0 0 1 1.076 2.608v20.31a3.57 3.57 0 0 1-1.076 2.608c-.718.724-1.58 1.085-2.588 1.085H46.474zm0-3.693H66.63V41.62H46.474v20.31z" fill="#00639B"/>'
                        . '</svg>';
                    ?>
                    <span class="rankagre-summarize-google-label"><?php echo esc_html($google_label); ?></span>
                </span>
            </div>
        <?php endif; ?>
        <?php /* v1.0.0-rc37 : mention affichée UNIQUEMENT si l'administrateur l'a
                 activée (opt-in, guideline 10 WordPress.org). */ ?>
        <?php if (!empty($settings['show_branding'])): ?>
        <span class="rankagre-summarize-branding">
            <?php echo esc_html($branding); ?>
            <a href="https://wp-agent-ready.com" target="_blank" rel="noopener noreferrer nofollow">Rankit Agent Ready</a>
        </span>
        <?php endif; ?>
    </aside>
    <?php
    return (string) ob_get_clean();
}

/**
 * Imprime le CSS du widget une seule fois par requête (idempotent).
 *
 * Le CSS est volontairement compact (~1.5 ko) et utilise des variables
 * CSS pour permettre le tinting par LLM (chaque carte a sa couleur de
 * hover via --rankagre-llm-color injecté inline). Aucune dépendance externe.
 */
function print_summarize_styles(): void
{
    /* Feuille de style du widget, chargée via l'API WordPress. Appelée depuis
       wp_enqueue_scripts (pages singulières) ou, en repli, au rendu du
       shortcode : WordPress l'imprime alors en pied de page. */
    if (wp_style_is('rankagre-summarize', 'enqueued')) return;
    wp_enqueue_style(
        'rankagre-summarize',
        plugins_url('assets/css/summarize.css', RANKAGRE_PLUGIN_FILE),
        [],
        RANKAGRE_VERSION
    );
    $custom = summarize_custom_css();
    if ($custom !== '') {
        wp_add_inline_style('rankagre-summarize', $custom);
    }
}

/**
 * Hook the_content : injecte le widget à la fin de l'article si :
 *  - On est sur une page singulière (is_singular)
 *  - On est dans la loop principale (in_the_loop + is_main_query)
 *  - Le placement est 'after_content' (pas 'shortcode_only')
 *  - Le widget est activé (vérifié dans render_summarize_widget)
 *
 * Priority 100 (après wpautop, après autres filtres standard).
 */
function inject_summarize_after_content(string $content): string
{
    /* v0.9.127 : garde-fou anti-réentrance + try/catch global.
       Pourquoi : un bug dans le widget (cf. récursion get_the_excerpt corrigée
       en 0.9.127, mais aussi tout futur bug imprévu) doit JAMAIS planter
       l'affichage de l'article. Si quelque chose casse dans render_summarize_widget(),
       on retourne juste le $content original sans widget, et le site continue
       de fonctionner normalement.

       Flag anti-réentrance : si jamais quelque chose fait appel récursif à
       the_content (theme custom, plugin tiers exotique), on bail-out
       immédiatement au 2ème appel pour éviter toute boucle infinie. */
    static $running = false;
    if ($running) return $content;

    // Pas en admin, pas en feed, pas en REST
    if (is_admin() || is_feed() || (defined('REST_REQUEST') && REST_REQUEST)) {
        return $content;
    }
    if (!is_singular()) return $content;
    if (!in_the_loop() || !is_main_query()) return $content;

    $settings = get_summarize_settings();
    if (empty($settings['enabled'])) return $content;
    $placement = (string) ($settings['placement'] ?? 'after_content');
    if (!in_array($placement, ['after_content', 'before_content', 'both'], true)) return $content;

    /* F-001 (v0.9.130) : si le contenu contient déjà le shortcode, on ne
       ré-injecte PAS via auto-injection. Évite le double affichage quand
       l'utilisateur a explicitement placé le shortcode dans son article.

       has_shortcode() est cachée par WordPress (regex sur le content, pas de
       BDD), donc l'overhead est négligeable. */
    if (function_exists('has_shortcode') && has_shortcode($content, 'rankagre_summarize_with_ai')) {
        return $content;
    }

    $running = true;
    try {
        // F-005 : on passe $settings à render pour éviter un 2e get_option
        $widget = render_summarize_widget(0, $settings);
    } catch (\Throwable $e) {
        // Sécurité absolue : un widget ne doit JAMAIS pouvoir casser un article.
        // On log silencieusement si WP_DEBUG_LOG est actif, et on retourne le
        // contenu sans widget. L'utilisateur final voit l'article normal,
        // l'admin voit l'erreur dans debug.log s'il le surveille.
        if (defined('WP_DEBUG') && WP_DEBUG && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            debug_log('[Rankit Agent Ready] Summarize widget error: ' . $e->getMessage());
        }
        $running = false;
        return $content;
    }
    $running = false;

    if ($widget === '') return $content;

    if ($placement === 'before_content') {
        return $widget . $content;
    }
    if ($placement === 'both') {
        return $widget . $content . $widget;
    }
    return $content . $widget;
}

/**
 * Shortcode [rankagre_summarize_with_ai].
 *
 * Permet un placement manuel dans le contenu d'un article ou d'un template.
 * Attributs supportés : post_id (par défaut : post courant).
 */
function summarize_shortcode_handler($atts): string
{
    $atts = shortcode_atts(['post_id' => 0], (array) $atts, 'rankagre_summarize_with_ai');
    $post_id = (int) $atts['post_id'];
    return render_summarize_widget($post_id);
}

/**
 * Sanitize callback pour les settings (utilisé par register_setting).
 *
 * Lock-down strict de chaque champ :
 *  - bool 0/1 pour les toggles
 *  - whitelist stricte pour 'language' (auto|fr|en) et 'placement'
 *  - whitelist des LLM (croisée avec get_llms_config())
 *  - whitelist des post_types (croisée avec get_post_types())
 *  - textareas : sanitize_textarea_field + cap à 4000 caractères
 */
function sanitize_summarize_settings($input): array
{
    $clean = get_summarize_defaults();
    if (!is_array($input)) return $clean;

    $clean['enabled']        = !empty($input['enabled']) ? 1 : 0;
    $clean['show_branding']  = !empty($input['show_branding']) ? 1 : 0;
    // v1.0.0-rc1 : nouvelle option bouton Google
    $clean['enable_google_source'] = !empty($input['enable_google_source']) ? 1 : 0;

    // Language : whitelist
    $lang = isset($input['language']) ? (string) $input['language'] : 'auto';
    $clean['language'] = in_array($lang, ['auto', 'fr', 'en'], true) ? $lang : 'auto';

    // Placement : whitelist
    $placement = isset($input['placement']) ? (string) $input['placement'] : 'after_content';
    $clean['placement'] = in_array($placement, ['after_content', 'before_content', 'both', 'shortcode_only', 'disabled'], true)
        ? $placement
        : 'after_content';

    // LLM cochées : intersection avec la config connue
    $known_llms = array_keys(get_llms_config());
    $submitted_llms = isset($input['enabled_llms']) && is_array($input['enabled_llms'])
        ? array_map('sanitize_key', $input['enabled_llms'])
        : [];
    $clean['enabled_llms'] = array_values(array_intersect($submitted_llms, $known_llms));

    // Post types : intersection avec les post_types publics existants
    $public_pts = array_keys(get_post_types(['public' => true]));
    $submitted_pts = isset($input['post_types']) && is_array($input['post_types'])
        ? array_map('sanitize_key', $input['post_types'])
        : [];
    $clean['post_types'] = array_values(array_intersect($submitted_pts, $public_pts));
    if (empty($clean['post_types'])) {
        $clean['post_types'] = ['post']; // fallback safe
    }

    // Templates personnalisés : sanitize_textarea_field + cap 4000 chars
    foreach (['custom_prompt_fr', 'custom_prompt_en'] as $field) {
        $val = isset($input[$field]) ? (string) $input[$field] : '';
        $val = sanitize_textarea_field($val);
        if (mb_strlen($val) > 4000) $val = mb_substr($val, 0, 4000);
        $clean[$field] = $val;
    }

    // v1.0.0-rc1 : Labels personnalisés (texte court, cap 200 chars).
    // On utilise sanitize_text_field (pas textarea) car c'est un label sur une ligne.
    foreach (['custom_label_fr', 'custom_label_en'] as $field) {
        $val = isset($input[$field]) ? (string) $input[$field] : '';
        $val = sanitize_text_field($val);
        if (mb_strlen($val) > 200) $val = mb_substr($val, 0, 200);
        $clean[$field] = $val;
    }

    // 1.1.0 : apparence. Couleurs hexadécimales uniquement, arrondi borné, alignement en liste blanche.
    foreach (['style_accent', 'style_text', 'style_bg'] as $field) {
        $val = isset($input[$field]) ? sanitize_hex_color(trim((string) $input[$field])) : '';
        $clean[$field] = $val ? $val : '';
    }
    $radius = isset($input['style_radius']) ? trim((string) $input['style_radius']) : '';
    $clean['style_radius'] = ($radius === '' || !is_numeric($radius)) ? '' : (string) max(0, min(30, (int) $radius));
    $align = isset($input['style_align']) ? (string) $input['style_align'] : 'left';
    $clean['style_align'] = in_array($align, ['left', 'center', 'right'], true) ? $align : 'left';

    return $clean;
}

/**
 * Règles CSS issues des réglages d'apparence (1.1.0). Chaque valeur a été
 * validée à l'enregistrement et l'est de nouveau ici ; une valeur vide ne
 * produit aucune règle, le thème garde alors la main.
 */
function summarize_custom_css(?array $settings = null): string
{
    $settings = $settings ?? get_summarize_settings();
    $vars = [];
    foreach (['style_accent' => '--rankagre-sw-accent', 'style_text' => '--rankagre-sw-text', 'style_bg' => '--rankagre-sw-bg'] as $key => $var) {
        $val = sanitize_hex_color((string) ($settings[$key] ?? ''));
        if ($val) {
            $vars[] = $var . ':' . $val;
        }
    }
    $radius = (string) ($settings['style_radius'] ?? '');
    if ($radius !== '' && is_numeric($radius)) {
        $vars[] = '--rankagre-sw-radius:' . max(0, min(30, (int) $radius)) . 'px';
    }
    $align = (string) ($settings['style_align'] ?? 'left');
    if ($align === 'center') {
        $vars[] = '--rankagre-sw-justify:center';
    } elseif ($align === 'right') {
        $vars[] = '--rankagre-sw-justify:flex-end';
    }
    return $vars ? '.rankagre-summarize-widget{' . implode(';', $vars) . '}' : '';
}

// === HOOKS ===

add_filter('the_content', __NAMESPACE__ . '\\inject_summarize_after_content', 100);
add_shortcode('rankagre_summarize_with_ai', __NAMESPACE__ . '\\summarize_shortcode_handler');

/* v0.9.127 : impression du CSS sur wp_head (au lieu de l'injection inline
   dans le body via render_widget en 0.9.125). Le hook est conditionné :
   on n'imprime que sur les pages singulières publiques où le widget a une
   chance de s'afficher. Économie de payload sur les autres pages. Si le
   shortcode est utilisé sur une page exotique sans wp_head, on imprime
   aussi en wp_footer en fallback (try/catch pour ne pas planter). */
add_action('wp_enqueue_scripts', function () {
    if (is_admin()) return;
    $settings = function_exists(__NAMESPACE__ . '\\get_summarize_settings')
        ? get_summarize_settings()
        : [];
    if (empty($settings['enabled'])) return;

    $placement = $settings['placement'] ?? 'after_content';

    // Cas 1 : auto-injection sur singular → CSS toujours imprimé si singular
    if (in_array($placement, ['after_content', 'before_content', 'both'], true) && is_singular()) {
        print_summarize_styles();
        return;
    }

    /* F-004 (v0.9.130) : pour le mode shortcode_only, on n'imprime le CSS que
       si le shortcode est effectivement présent dans le contenu de la page.
       Évite ~1.5 ko de CSS inutile sur les pages qui n'ont pas le shortcode.
       has_shortcode() est rapide (regex sur le post_content), pas de BDD. */
    if ($placement === 'shortcode_only' && is_singular()) {
        global $post;
        if ($post instanceof \WP_Post && function_exists('has_shortcode')
            && has_shortcode($post->post_content, 'rankagre_summarize_with_ai')) {
            print_summarize_styles();
        }
        return;
    }

    // Tous les autres cas : pas de CSS
});

// Enregistrement des settings auprès de WordPress
add_action('admin_init', function () {
    register_setting('rankagre_summarize_group', RANKAGRE_SUMMARIZE_OPTION_KEY, [
        'type'              => 'array',
        'sanitize_callback' => __NAMESPACE__ . '\\sanitize_summarize_settings',
        'default'           => get_summarize_defaults(),
    ]);
});

/* v0.9.131 : le JS est désormais servi depuis un fichier externe enqueué
   plutôt qu'inline dans wp_footer. Avantages :
    - Compatible CSP strict (sans 'unsafe-inline')
    - Cache navigateur réutilisé entre pages (1 download, puis 0)
    - Plus simple à débugger et à auditer (fichier .js séparé, lisible)
    - Cohérent avec la pratique WordPress standard (wp_enqueue_script)

   Conditions d'enqueue identiques à celles du hook wp_head pour le CSS :
   on n'enqueue que sur les pages où le widget peut effectivement s'afficher.

   Sécurité du JS (cf. assets/rankagre-summarize.js pour le détail) :
    - 100% hardcodé en JS dans le fichier, aucun input utilisateur n'y entre
    - atob() est une fonction native du navigateur, sûre
    - window.open avec 'noopener,noreferrer' évite le tabnabbing
    - try/catch silencieux : si le base64 est corrompu, le click ne fait rien
    - Scope strict (.rankagre-summarize-llm[data-goto]) : pas de conflit avec
      d'autres plugins ou thèmes qui utiliseraient aussi data-goto

   Accessibility :
    - Click souris (mousedown/up + click) → ouvre l'URL
    - Touche Enter ou Espace sur élément focusé (role="button" tabindex="0")
      → ouvre l'URL aussi (comportement attendu d'un button par les screen readers) */
add_action('wp_enqueue_scripts', function () {
    if (is_admin()) return;
    $settings = function_exists(__NAMESPACE__ . '\\get_summarize_settings')
        ? get_summarize_settings()
        : [];
    if (empty($settings['enabled'])) return;

    $placement = $settings['placement'] ?? 'after_content';

    $should_enqueue = false;
    if (in_array($placement, ['after_content', 'before_content', 'both'], true) && is_singular()) {
        $should_enqueue = true;
    } elseif ($placement === 'shortcode_only' && is_singular()) {
        global $post;
        if ($post instanceof \WP_Post && function_exists('has_shortcode')
            && has_shortcode($post->post_content, 'rankagre_summarize_with_ai')) {
            $should_enqueue = true;
        }
    }

    if (!$should_enqueue) return;

    /* plugin_dir_url(__FILE__) résout vers /wp-content/plugins/rankit-agent-ready/
       puisque ce fichier est à la racine du plugin. On y ajoute le chemin
       relatif vers le fichier JS. Cache busting via RANKAGRE_VERSION. */
    $version = defined('RANKAGRE_VERSION') ? RANKAGRE_VERSION : '0.9.131';
    wp_enqueue_script(
        'rankagre-summarize',
        plugin_dir_url(__FILE__) . 'assets/rankagre-summarize.js',
        [],          // pas de deps (vanilla JS, pas de jQuery)
        $version,    // cache busting sur upgrade
        true         // in_footer (équivalent à ['in_footer' => true] sur WP <6.3)
    );
});
