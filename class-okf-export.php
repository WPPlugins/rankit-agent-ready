<?php
/**
 * Rankit Agent Ready — Export Open Knowledge Format (OKF)
 * ====================================================
 *
 * Exporte le contenu publié du site en bundle OKF v0.2 : une archive ZIP de
 * fichiers markdown avec frontmatter YAML, conforme à la spécification
 * Google Cloud (GoogleCloudPlatform/knowledge-catalog, okf/SPEC.md, v0.2).
 *
 * Deux usages, calqués sur la distinction relevée par 1492.vision :
 *  A. Le CONTENU du site comme base de connaissance portable : un concept
 *     par article/page, la donnée embarquée (pas un catalogue de pointeurs).
 *     Consommable hors ligne par n'importe quel agent (contexte LLM, RAG,
 *     NotebookLM, Obsidian…), sans dépendre du crawl du site.
 *  B. Les MÉTRIQUES d'activité IA du site (matrice bots × ressources des
 *     30 derniers jours) embarquées avec leur contrat de lecture — le geste
 *     « donnée + guardrails » : les chiffres voyagent avec la façon
 *     correcte de les lire.
 *
 * Choix de conformité v0.2 (références aux sections de la spec) :
 *  - Chaque concept porte un `type` non vide (§4.1, seule clé requise).
 *  - `resource` = permalink canonique du contenu (§4.1 : « URI that
 *    uniquely identifies the underlying asset »).
 *  - `generated: { by: rankit-agent-ready/<version>, at: <ISO 8601> }` selon la
 *    convention d'acteur `<producer>/<version>` (§5.2, §7).
 *  - Liens internes réécrits en chemins bundle-relative commençant par `/`
 *    (§6.1, forme recommandée). Les liens vers des contenus hors bundle
 *    restent absolus — un lien cassé n'est pas une malformation (§6.1).
 *  - `index.md` racine : frontmatter limité à `okf_version` (§8, §12),
 *    sections en listes « [Titre](lien) - description ».
 *  - `log.md` : dates ISO YYYY-MM-DD, entrées **Initialization** (§9).
 *  - Génération déterministe, aucun LLM dans la boucle : reproductible et
 *    auditable (même parti pris que le producteur 1492).
 *
 * Sécurité : capability manage_options + nonce sur l'export ; génération
 * dans un fichier temporaire supprimé après envoi ; aucun input utilisateur
 * dans les chemins du ZIP (slugs sanitizés, collisions suffixées par ID).
 *
 * @package RankitAgentReady
 * @since   1.0.0-rc24
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) {
    exit;
}

/** Version OKF ciblée (déclarée dans index.md, §12). */
const RANKAGRE_OKF_VERSION = '0.2';

/**
 * Échappe une valeur scalaire pour une ligne YAML.
 *
 * Toujours entre guillemets doubles : évite tous les pièges YAML (deux-points
 * suivis d'espace, dièses, valeurs ressemblant à des booléens/dates…) au prix
 * de guillemets parfois superflus — la lisibilité reste bonne et la
 * conformité certaine (§11 exige un frontmatter parseable).
 *
 * @param string $value Valeur brute.
 * @return string Valeur YAML sûre, guillemets inclus.
 */
function rankagre_okf_yaml_str(string $value): string
{
    // v1.0.0-rc37 : entités HTML décodées, blancs normalisés (cf. plain_text()).
    $value = plain_text($value);
    $value = str_replace('\\', '\\\\', $value);
    $value = str_replace('"', '\\"', $value);
    return '"' . $value . '"';
}

/**
 * Normalise une URL pour la table de correspondance des liens internes.
 *
 * Rend comparables les variantes usuelles d'une même adresse : schéma,
 * préfixe www., slash final, et suffixe .html (permaliens de type
 * /mon-article.html). Le fragment et la query sont retirés pour le
 * matching ; l'appelant réapplique le fragment après réécriture.
 *
 * @param string $url URL absolue ou relative au site.
 * @return string Clé normalisée « host/chemin » en minuscules.
 */
function rankagre_okf_normalize_url(string $url): string
{
    $parts = wp_parse_url($url);
    if ($parts === false) {
        return '';
    }
    $host = strtolower($parts['host'] ?? (string) wp_parse_url(home_url(), PHP_URL_HOST));
    $host = preg_replace('/^www\./', '', $host);
    $path = $parts['path'] ?? '/';
    $path = rtrim($path, '/');
    if (substr($path, -5) === '.html') {
        $path = substr($path, 0, -5);
    }
    if ($path === '') {
        $path = '/';
    }
    return $host . strtolower($path);
}

/**
 * Collecte les contenus publiés à exporter (chemin non-batch : WP-CLI,
 * tests). L'export admin passe désormais par rankagre_okf_start_export +
 * rankagre_okf_process_batch, sans cap.
 *
 * @param string $scope 'all' | 'post' | 'page'.
 * @return array<\WP_Post>
 */
function rankagre_okf_collect_content(string $scope): array
{
    $types = ($scope === 'post' || $scope === 'page') ? [$scope] : ['post', 'page'];
    $query = new \WP_Query([
        'post_type'              => $types,
        'post_status'            => 'publish',
        'nopaging'               => true,
        'orderby'                => 'date',
        'order'                  => 'DESC',
        'no_found_rows'          => true,
        'update_post_meta_cache' => true,
        'update_post_term_cache' => true,
        'ignore_sticky_posts'    => true,
    ]);
    /* v1.0.0-rc35 (audit sécurité) : même politique par article que le
       chemin .md — jamais d'article protégé par mot de passe (le bundle
       publiait le corps COMPLET), ni d'article exclu par réglages ou par la
       case « Exclure cet article ». Le fichier et l'écran d'admin promettent
       déjà ce comportement ; il est désormais appliqué. */
    return array_values(array_filter($query->posts, static function ($p) {
        return $p instanceof \WP_Post
            && !\RankitAgentReady\is_protected_post($p)
            && \RankitAgentReady\rankagre_should_expose_markdown($p);
    }));
}

/**
 * Construit la table permalink normalisé → chemin bundle-relative du concept.
 *
 * Les collisions de slugs (un article et une page « contact », par exemple)
 * sont désambiguïsées par suffixe -{ID} : le chemin est l'identité du
 * concept (§2), il doit être unique.
 *
 * @param array<\WP_Post> $posts Contenus retenus.
 * @return array{map: array<string,string>, paths: array<int,string>}
 */
function rankagre_okf_build_url_map(array $posts): array
{
    $map   = [];
    $paths = [];
    $used  = [];
    foreach ($posts as $post) {
        $slug = sanitize_title($post->post_name !== '' ? $post->post_name : $post->post_title);
        if ($slug === '') {
            $slug = 'contenu-' . $post->ID;
        }
        if (isset($used[$slug])) {
            $slug .= '-' . $post->ID;
        }
        $used[$slug] = true;

        $bundle_path      = '/content/' . $slug . '.md';
        $paths[$post->ID] = $bundle_path;

        $normalized = rankagre_okf_normalize_url(get_permalink($post));
        if ($normalized !== '') {
            $map[$normalized] = $bundle_path;
        }
    }
    return ['map' => $map, 'paths' => $paths];
}

/**
 * Réécrit les liens markdown internes en chemins bundle-relative (§6.1).
 *
 * Ne touche que les liens dont la cible normalisée correspond à un concept
 * inclus dans le bundle ; les images (![](…)) et les liens externes ou vers
 * des contenus non exportés restent tels quels. Le fragment (#ancre) de la
 * cible d'origine est conservé.
 *
 * @param string               $markdown Corps markdown converti.
 * @param array<string,string> $url_map  Table normalisé → chemin bundle.
 * @return string
 */
function rankagre_okf_rewrite_internal_links(string $markdown, array $url_map): string
{
    return preg_replace_callback(
        '/(!?)\[([^\]]*)\]\(([^)\s]+)\)/',
        static function (array $m) use ($url_map): string {
            // Images : jamais réécrites (leur cible n'est pas un concept).
            if ($m[1] === '!') {
                return $m[0];
            }
            $target   = $m[3];
            $fragment = '';
            $hash_pos = strpos($target, '#');
            if ($hash_pos !== false) {
                $fragment = substr($target, $hash_pos);
                $target   = substr($target, 0, $hash_pos);
            }
            $normalized = rankagre_okf_normalize_url($target);
            if ($normalized !== '' && isset($url_map[$normalized])) {
                return '[' . $m[2] . '](' . $url_map[$normalized] . $fragment . ')';
            }
            return $m[0];
        },
        $markdown
    ) ?? $markdown;
}

/**
 * Génère le document concept OKF d'un contenu WordPress.
 *
 * Frontmatter : type (Article/Page), title, description (extrait, une
 * ligne), resource (permalink canonique), tags (catégories + étiquettes),
 * generated (acteur rankit-agent-ready/<version>), status stable, plus une
 * entrée sources portant le signal de récence last_modified (§5.1).
 * Corps : le markdown produit par le pipeline de conversion du plugin,
 * liens internes réécrits.
 *
 * @param \WP_Post             $post    Contenu source.
 * @param array<string,string> $url_map Table de réécriture des liens.
 * @return string Document markdown complet.
 */
function rankagre_okf_post_concept(\WP_Post $post, array $url_map): string
{
    $type  = $post->post_type === 'page' ? 'Page' : 'Article';
    $title = get_the_title($post);

    $excerpt = rankagre_safe_excerpt($post);
    if (function_exists('mb_substr')) {
        $excerpt = mb_substr($excerpt, 0, 200);
    } else {
        $excerpt = substr($excerpt, 0, 200);
    }

    $tags = [];
    foreach (['category', 'post_tag'] as $taxonomy) {
        $terms = get_the_terms($post, $taxonomy);
        if (is_array($terms)) {
            foreach ($terms as $term) {
                $tags[] = $term->name;
            }
        }
    }
    $tags = array_slice(array_unique($tags), 0, 12);

    $permalink   = get_permalink($post);
    $created_iso = gmdate('c', (int) get_post_time('U', true, $post));
    $modified    = gmdate('Y-m-d', (int) get_post_modified_time('U', true, $post));

    $fm   = [];
    $fm[] = '---';
    $fm[] = 'type: ' . rankagre_okf_yaml_str($type);
    $fm[] = 'title: ' . rankagre_okf_yaml_str($title);
    if ($excerpt !== '') {
        $fm[] = 'description: ' . rankagre_okf_yaml_str($excerpt);
    }
    $fm[] = 'resource: ' . rankagre_okf_yaml_str($permalink);
    if ($tags !== []) {
        $fm[] = 'tags: [' . implode(', ', array_map(__NAMESPACE__ . '\\rankagre_okf_yaml_str', $tags)) . ']';
    }
    $fm[] = 'status: "stable"';
    $fm[] = 'generated: { by: ' . rankagre_okf_yaml_str('rankit-agent-ready/' . RANKAGRE_VERSION) . ', at: ' . rankagre_okf_yaml_str(gmdate('c')) . ' }';
    $fm[] = 'sources:';
    $fm[] = '  - resource: ' . rankagre_okf_yaml_str($permalink);
    $fm[] = '    title: ' . rankagre_okf_yaml_str(__('Version HTML publiée sur le site', 'rankit-agent-ready'));
    $fm[] = '    last_modified: ' . rankagre_okf_yaml_str($modified);
    $fm[] = 'first_published: ' . rankagre_okf_yaml_str($created_iso);
    $fm[] = '---';

    $body = '';
    if (function_exists(__NAMESPACE__ . '\\content_to_markdown')) {
        try {
            $rendered = apply_filters('the_content', $post->post_content); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
            $body     = content_to_markdown($rendered);
        } catch (\Throwable $e) {
            $body = '';
            if (function_exists(__NAMESPACE__ . '\\rankagre_log_error')) {
                rankagre_log_error('okf', sprintf(/* translators: 1: post ID, 2: error message */ __('Conversion OKF échouée pour le contenu #%1$d (%2$s)', 'rankit-agent-ready'), $post->ID, $e->getMessage()), $e->getFile(), (int) $e->getLine());
            }
        }
    }
    if ($body === '') {
        $body = trim(wp_strip_all_tags($post->post_content));
    }
    $body = rankagre_okf_rewrite_internal_links($body, $url_map);

    return implode("\n", $fm) . "\n\n# " . esc_md(plain_text($title)) . "\n\n" . trim($body) . "\n";
}

/**
 * Concept « contrat de lecture » : les règles d'interprétation du bundle,
 * lues avant tout le reste (le pattern guardrails de 1492 appliqué au
 * contenu d'un site).
 *
 * @param int    $count Nombre de concepts de contenu.
 * @param string $scope Périmètre exporté.
 * @return string
 */
function rankagre_okf_reading_contract_concept(int $count, string $scope): string
{
    $site  = esc_md(plain_text(get_bloginfo('name')));
    $home  = home_url('/');
    $today = gmdate('Y-m-d');

    $lines   = [];
    $lines[] = '---';
    $lines[] = 'type: "Reference"';
    $lines[] = 'title: ' . rankagre_okf_yaml_str(__('Contrat de lecture', 'rankit-agent-ready'));
    $lines[] = 'description: ' . rankagre_okf_yaml_str(__('Comment interpréter ce bundle : périmètre, instantané, limites. À lire en premier.', 'rankit-agent-ready'));
    $lines[] = 'tags: ["guardrails"]';
    $lines[] = 'generated: { by: ' . rankagre_okf_yaml_str('rankit-agent-ready/' . RANKAGRE_VERSION) . ', at: ' . rankagre_okf_yaml_str(gmdate('c')) . ' }';
    $lines[] = '---';
    $lines[] = '';
    $lines[] = '# ' . __('Contrat de lecture', 'rankit-agent-ready');
    $lines[] = '';
    $lines[] = sprintf(
        /* translators: 1: nom du site, 2: URL, 3: nombre de contenus, 4: date */
        __('Ce bundle est un instantané du contenu public de « %1$s » (%2$s) : %3$d document(s) publié(s), généré le %4$s. Il contient la donnée elle-même (le texte des contenus), pas des pointeurs.', 'rankit-agent-ready'),
        $site,
        $home,
        $count,
        $today
    );
    $lines[] = '';
    $lines[] = '## ' . __('Ce que ce bundle est', 'rankit-agent-ready');
    $lines[] = '';
    $lines[] = '- ' . __('Le texte des contenus publiés, converti en markdown, avec ses métadonnées (dates, taxonomies, permalien canonique dans `resource`).', 'rankit-agent-ready');
    $lines[] = '- ' . __('Les liens internes entre contenus inclus sont réécrits en liens bundle-relative : le répertoire forme un graphe navigable hors ligne.', 'rankit-agent-ready');
    $lines[] = '- ' . __('Une génération déterministe, sans modèle de langage dans la boucle : le même site à la même date produit le même bundle.', 'rankit-agent-ready');
    $lines[] = '';
    $lines[] = '## ' . __('Ce que ce bundle n\'est pas', 'rankit-agent-ready');
    $lines[] = '';
    $lines[] = '- ' . __('Pas une copie complète du site : commentaires, contenus privés ou programmés, médias et mises en forme avancées sont exclus.', 'rankit-agent-ready');
    $lines[] = '- ' . __('Pas un flux : c\'est un instantané à date. Le site fait foi pour l\'état courant (suivre les `resource`).', 'rankit-agent-ready');
    $lines[] = '- ' . __('Les liens vers des contenus non inclus dans le périmètre restent des URL absolues : un lien externe n\'est pas un lien cassé.', 'rankit-agent-ready');
    if ($scope !== 'all') {
        $lines[] = '- ' . sprintf(
            /* translators: %s: type de contenu exporté */
            __('Périmètre restreint : seuls les contenus de type « %s » sont inclus.', 'rankit-agent-ready'),
            $scope
        );
    }
    $lines[] = '';
    return implode("\n", $lines);
}

/**
 * Concept métriques : l'activité des bots IA sur le site, donnée embarquée
 * AVEC son contrat de lecture (usage B — le geste « data bundle » de 1492).
 *
 * @return string|null Document markdown, ou null si les analytics sont
 *                     indisponibles/vides.
 */
function rankagre_okf_metrics_concept(): ?string
{
    if (!function_exists(__NAMESPACE__ . '\\get_route_stats')) {
        return null;
    }
    $stats = get_route_stats(30);
    if (!is_array($stats) || empty($stats['matrix'])) {
        return null;
    }

    $window_from = gmdate('Y-m-d', time() - 30 * DAY_IN_SECONDS);
    $window_to   = gmdate('Y-m-d');

    $lines   = [];
    $lines[] = '---';
    $lines[] = 'type: "Metric"';
    $lines[] = 'title: ' . rankagre_okf_yaml_str(__('Activité des bots IA (30 jours)', 'rankit-agent-ready'));
    $lines[] = 'description: ' . rankagre_okf_yaml_str(__('Hits de bots IA par bot et par type de ressource, mesurés par le plugin sur le site.', 'rankit-agent-ready'));
    $lines[] = 'tags: ["metrics", "ai-bots"]';
    $lines[] = 'generated: { by: ' . rankagre_okf_yaml_str('rankit-agent-ready/' . RANKAGRE_VERSION) . ', at: ' . rankagre_okf_yaml_str(gmdate('c')) . ' }';
    $lines[] = 'usage_window: { from: ' . rankagre_okf_yaml_str($window_from) . ', to: ' . rankagre_okf_yaml_str($window_to) . ' }';
    $lines[] = '---';
    $lines[] = '';
    $lines[] = '# ' . __('Activité des bots IA — 30 derniers jours', 'rankit-agent-ready');
    $lines[] = '';
    $lines[] = '## ' . __('Comment lire ces chiffres (à lire d\'abord)', 'rankit-agent-ready');
    $lines[] = '';
    $lines[] = '- ' . __('Ce sont des HITS DE DÉTECTION par User-Agent côté serveur, jamais du trafic humain ni une mesure d\'audience.', 'rankit-agent-ready');
    $lines[] = '- ' . __('Un bot qui ne s\'annonce pas par son User-Agent officiel est invisible ici : ces chiffres sont un plancher, pas un total.', 'rankit-agent-ready');
    $lines[] = '- ' . __('Les types de ressource distinguent le Markdown réellement négocié (en-tête Accept, URL .md) du HTML servi par défaut : c\'est la mesure d\'adoption du standard, pas une performance du site.', 'rankit-agent-ready');
    $lines[] = '- ' . __('Fenêtre glissante de 30 jours à la date de génération ; comparer deux bundles n\'a de sens qu\'à fenêtres alignées.', 'rankit-agent-ready');
    $lines[] = '';
    $lines[] = '## ' . __('Hits par bot et type de ressource', 'rankit-agent-ready');
    $lines[] = '';

    // Matrice bot × content_type → tableau markdown trié par total décroissant.
    $rows = [];
    $all_types = [];
    foreach ($stats['matrix'] as $bot => $types) {
        if (!is_array($types)) {
            continue;
        }
        $total = array_sum(array_map('intval', $types));
        if ($total === 0) {
            continue;
        }
        $rows[$bot] = ['total' => $total, 'types' => $types];
        foreach ($types as $t => $c) {
            if ((int) $c > 0) {
                $all_types[$t] = true;
            }
        }
    }
    if ($rows === []) {
        return null;
    }
    uasort($rows, static fn($a, $b) => $b['total'] <=> $a['total']);
    $type_cols = array_keys($all_types);
    sort($type_cols);

    $header = '| ' . __('Bot', 'rankit-agent-ready') . ' | ' . __('Total', 'rankit-agent-ready');
    $sep    = '|---|---';
    foreach ($type_cols as $t) {
        $header .= ' | `' . $t . '`';
        $sep    .= '|---';
    }
    $lines[] = $header . ' |';
    $lines[] = $sep . '|';
    foreach ($rows as $bot => $row) {
        $line = '| ' . $bot . ' | ' . $row['total'];
        foreach ($type_cols as $t) {
            $line .= ' | ' . (int) ($row['types'][$t] ?? 0);
        }
        $lines[] = $line . ' |';
    }
    $lines[] = '';
    return implode("\n", $lines);
}

/**
 * index.md racine du bundle (§8) : frontmatter limité à okf_version (§12),
 * puis sections listant les concepts avec leur description.
 *
 * @param array<\WP_Post>      $posts       Contenus exportés.
 * @param array<int,string>    $paths       ID → chemin bundle.
 * @param bool                 $has_metrics Concept métriques présent ?
 * @return string
 */
function rankagre_okf_index_md(array $posts, array $paths, bool $has_metrics): string
{
    $lines   = [];
    $lines[] = '---';
    $lines[] = 'okf_version: "' . RANKAGRE_OKF_VERSION . '"';
    $lines[] = '---';
    $lines[] = '';
    $lines[] = '# ' . sprintf(
        /* translators: %s: nom du site */
        __('Base de connaissance : %s', 'rankit-agent-ready'),
        esc_md(plain_text(get_bloginfo('name')))
    );
    $lines[] = '';
    $lines[] = '* [' . __('Contrat de lecture', 'rankit-agent-ready') . '](/reading-contract.md) - ' . __('à lire en premier : périmètre, instantané, limites.', 'rankit-agent-ready');
    if ($has_metrics) {
        $lines[] = '* [' . __('Activité des bots IA', 'rankit-agent-ready') . '](/metrics/ai-activity.md) - ' . __('hits par bot et ressource sur 30 jours, avec leur mode d\'emploi.', 'rankit-agent-ready');
    }
    $lines[] = '';
    $lines[] = '# ' . __('Contenus', 'rankit-agent-ready');
    $lines[] = '';
    foreach ($posts as $post) {
        $path = $paths[$post->ID] ?? null;
        if ($path === null) {
            continue;
        }
        $excerpt = rankagre_safe_excerpt($post);
        if (function_exists('mb_substr')) {
            $excerpt = mb_substr($excerpt, 0, 120);
        } else {
            $excerpt = substr($excerpt, 0, 120);
        }
        $lines[] = '* [' . esc_md(plain_text(get_the_title($post))) . '](' . $path . ')' . ($excerpt !== '' ? ' - ' . esc_md($excerpt) : '');
    }
    $lines[] = '';
    return implode("\n", $lines);
}

/**
 * README.md humain à la racine du bundle : explique au destinataire (client,
 * ou soi-même plus tard) ce qu'est ce dossier et comment s'en servir. Distinct
 * de index.md (sommaire machine) et de reading-contract.md (périmètre formel).
 *
 * @param int    $count Nombre de concepts de contenu.
 * @param string $scope Périmètre exporté.
 * @return string
 */
function rankagre_okf_readme_md(int $count, string $scope): string
{
    $site = esc_md(plain_text(get_bloginfo('name')));
    $date = gmdate('Y-m-d');
    $l = [];
    $l[] = '# ' . sprintf(
        /* translators: %s: nom du site */
        __('Base de connaissance OKF — %s', 'rankit-agent-ready'),
        $site
    );
    $l[] = '';
    $l[] = sprintf(
        /* translators: 1: nombre de contenus, 2: nom du site, 3: date */
        __('Ce dossier contient %1$d contenu(s) publié(s) de « %2$s », exportés le %3$s au format Open Knowledge Format (OKF v0.2, Google Cloud).', 'rankit-agent-ready'),
        $count,
        $site,
        $date
    );
    $l[] = '';
    $l[] = '## ' . __('À quoi ça sert', 'rankit-agent-ready');
    $l[] = '';
    $l[] = __('Chaque fichier `.md` du dossier `content/` est un article ou une page, en texte Markdown avec ses métadonnées. Ce format est lisible directement par les IA (assistants, RAG, moteurs de recherche vectoriels) et par un humain.', 'rankit-agent-ready');
    $l[] = '';
    $l[] = '## ' . __('Comment s\'en servir', 'rankit-agent-ready');
    $l[] = '';
    $l[] = '- ' . __('**Assistant IA** : déposez ce dossier (ou les `.md` qui vous intéressent) dans un Projet Claude, un GPT personnalisé ou NotebookLM. L\'assistant pourra répondre à partir de ce contenu.', 'rankit-agent-ready');
    $l[] = '- ' . __('**Recherche/chatbot** : utilisez les `.md` comme source d\'un moteur de recherche vectoriel (RAG).', 'rankit-agent-ready');
    $l[] = '- ' . __('**Archive** : conservez ce dossier tel quel ; il est daté et reproductible.', 'rankit-agent-ready');
    $l[] = '';
    $l[] = '## ' . __('Fichiers de ce bundle', 'rankit-agent-ready');
    $l[] = '';
    $l[] = '- `index.md` — ' . __('sommaire de tous les contenus.', 'rankit-agent-ready');
    $l[] = '- `reading-contract.md` — ' . __('périmètre, date, limites (à lire en premier).', 'rankit-agent-ready');
    $l[] = '- `content/` — ' . __('un fichier par contenu.', 'rankit-agent-ready');
    $l[] = '- `metrics/` — ' . __('statistiques d\'activité des bots IA (si incluses).', 'rankit-agent-ready');
    $l[] = '- `log.md` — ' . __('journal de génération du bundle.', 'rankit-agent-ready');
    $l[] = '';
    // Mention de l'extension uniquement si l'administrateur a activé les crédits.
    $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];
    if (!empty($settings['credit_md_footer'])) {
        $l[] = '---';
        $l[] = '';
        $l[] = '*' . __('Généré par Rankit Agent Ready — https://wp-agent-ready.com', 'rankit-agent-ready') . '*';
        $l[] = '';
    }
    return implode("\n", $l);
}

/**
 * log.md du bundle (§9).
 *
 * @param int $count Nombre de concepts de contenu.
 * @return string
 */
function rankagre_okf_log_md(int $count): string
{
    return "# " . __('Journal du bundle', 'rankit-agent-ready') . "\n\n"
        . '## ' . gmdate('Y-m-d') . "\n"
        . '* **Initialization**: ' . sprintf(
            /* translators: 1: nombre de contenus, 2: producteur/version */
            __('Bundle généré depuis le site par %2$s — %1$d concept(s) de contenu, un contrat de lecture, un index.', 'rankit-agent-ready'),
            $count,
            'rankit-agent-ready/' . RANKAGRE_VERSION
        ) . "\n";
}

/** Nombre de contenus traités par lot AJAX (équilibre mémoire/nombre d'appels). */
const RANKAGRE_OKF_BATCH_SIZE = 40;

/** Durée de vie d'une session d'export inachevée (nettoyage auto). */
const RANKAGRE_OKF_SESSION_TTL = 1800; // 30 min

/**
 * Prépare une session d'export par lots : calcule l'inventaire complet
 * (aucun cap), la table de réécriture des liens, ouvre le ZIP temporaire et
 * y écrit d'emblée les fichiers de tête (index, log, contrat, métriques).
 *
 * v1.0.0-rc31 — L'export OKF est désormais COMPLET, sans plafond : un site
 * de 2000 contenus produit un bundle de 2000 concepts. Le traitement est
 * découpé en lots AJAX (voir rankagre_okf_process_batch) pour ne jamais heurter
 * max_execution_time / memory_limit, quelle que soit la taille du site.
 *
 * @param string $scope        'all' | 'post' | 'page'.
 * @param bool   $with_metrics Inclure le concept métriques IA.
 * @return array{session: string, total: int}|\WP_Error
 */
function rankagre_okf_start_export(string $scope, bool $with_metrics)
{
    if (!class_exists('\\ZipArchive')) {
        return new \WP_Error('rankagre_okf_nozip', __('L\'extension PHP zip est requise pour générer un bundle OKF.', 'rankit-agent-ready'));
    }

    // Inventaire COMPLET (IDs seulement : léger, même sur 10 000 posts).
    $types = ($scope === 'post' || $scope === 'page') ? [$scope] : ['post', 'page'];
    $ids = get_posts([
        'post_type'              => $types,
        'post_status'            => 'publish',
        'orderby'                => 'date',
        'order'                  => 'DESC',
        'nopaging'               => true,
        'fields'                 => 'ids',
        'no_found_rows'          => true,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
        'suppress_filters'       => false,
    ]);

    /* Même politique que rankagre_okf_collect_content() et que les URL .md :
       ni contenu protégé par mot de passe, ni contenu exclu (réglages ou case
       « Exclure cet article »). */
    $posts = array_values(array_filter(array_map('get_post', (array) $ids), static function ($p) {
        return $p instanceof \WP_Post
            && !\RankitAgentReady\is_protected_post($p)
            && \RankitAgentReady\rankagre_should_expose_markdown($p);
    }));
    $ids = array_map(static function ($p) { return (int) $p->ID; }, $posts);
    if (empty($ids)) {
        return new \WP_Error('rankagre_okf_empty', __('Aucun contenu publié à exporter pour ce périmètre.', 'rankit-agent-ready'));
    }

    // Table de réécriture des liens : nécessite tous les posts. On la
    // construit une fois, on la stocke pour toute la session.
    $built = rankagre_okf_build_url_map($posts);

    // ZIP temporaire persistant sur toute la session.
    $tmp = function_exists('wp_tempnam') ? wp_tempnam('rankagre-okf') : tempnam(sys_get_temp_dir(), 'rankagre-okf');
    if (!$tmp) {
        return new \WP_Error('rankagre_okf_tmp', __('Impossible de créer le fichier temporaire du bundle.', 'rankit-agent-ready'));
    }

    $root = 'okf-bundle-' . sanitize_title((string) wp_parse_url(home_url(), PHP_URL_HOST)) . '-' . gmdate('Ymd');

    $zip = new \ZipArchive();
    if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
        wp_delete_file($tmp);
        return new \WP_Error('rankagre_okf_zipopen', __('Impossible d\'ouvrir l\'archive ZIP en écriture.', 'rankit-agent-ready'));
    }

    // Fichiers de tête (indépendants du corps des posts).
    $metrics = $with_metrics ? rankagre_okf_metrics_concept() : null;
    $total   = count($built['paths']);
    $zip->addFromString($root . '/index.md', rankagre_okf_index_md($posts, $built['paths'], $metrics !== null));
    $zip->addFromString($root . '/README.md', rankagre_okf_readme_md($total, $scope));
    $zip->addFromString($root . '/log.md', rankagre_okf_log_md($total));
    $zip->addFromString($root . '/reading-contract.md', rankagre_okf_reading_contract_concept($total, $scope));
    if ($metrics !== null) {
        $zip->addFromString($root . '/metrics/ai-activity.md', $metrics);
    }
    $zip->close();

    // Session : ordre de traitement (IDs) + chemins + map, stockés pour les
    // lots suivants. La map peut être volumineuse : on l'accepte en transient
    // (un export est ponctuel, TTL court).
    $session = 'rankagre_okf_' . wp_generate_password(16, false, false);
    set_transient($session, [
        'zip'      => $tmp,
        'root'     => $root,
        'scope'    => $scope,
        'ids'      => array_values($ids),
        'paths'    => $built['paths'],
        'map'      => $built['map'],
        'total'    => $total,
        'done'     => 0,
        'started'  => time(),
    ], RANKAGRE_OKF_SESSION_TTL);

    return ['session' => $session, 'total' => $total];
}

/**
 * Traite un lot de la session : ajoute RANKAGRE_OKF_BATCH_SIZE concepts au ZIP
 * en append, met à jour la progression.
 *
 * @param string $session Identifiant de session.
 * @return array{done: int, total: int, complete: bool}|\WP_Error
 */
function rankagre_okf_process_batch(string $session)
{
    $data = get_transient($session);
    if (!is_array($data) || empty($data['zip']) || !file_exists($data['zip'])) {
        return new \WP_Error('rankagre_okf_session', __('Session d\'export expirée ou introuvable. Relancez l\'export.', 'rankit-agent-ready'));
    }

    // Élève les limites comme le batch de génération statique (page builders).
    if (function_exists('wp_raise_memory_limit')) {
        wp_raise_memory_limit('rankagre_okf');
    }
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- l'hébergeur peut bloquer l'override ; échec non bloquant
    @set_time_limit(120);

    $zip = new \ZipArchive();
    if ($zip->open($data['zip']) !== true) {
        return new \WP_Error('rankagre_okf_zipreopen', __('Impossible de rouvrir l\'archive en cours de génération.', 'rankit-agent-ready'));
    }

    $slice = array_slice($data['ids'], $data['done'], RANKAGRE_OKF_BATCH_SIZE);
    foreach ($slice as $id) {
        $post = get_post($id);
        if (!$post || is_protected_post($post) || !rankagre_should_expose_markdown($post)) {
            continue; // exclu ou protégé entre le début de l'export et ce lot
        }
        $path = $data['paths'][$id] ?? null;
        if ($path === null) {
            continue;
        }
        $zip->addFromString($data['root'] . $path, rankagre_okf_post_concept($post, $data['map']));
    }
    $zip->close();

    $data['done'] = min($data['total'], $data['done'] + count($slice));
    $complete = ($data['done'] >= $data['total']);
    set_transient($session, $data, RANKAGRE_OKF_SESSION_TTL);

    return ['done' => $data['done'], 'total' => $data['total'], 'complete' => $complete];
}

/**
 * Génère le bundle complet en une passe (utilisé par WP-CLI et comme
 * fallback). Conserve l'API d'origine, sans cap : itère les lots en interne.
 *
 * @param string $scope        'all' | 'post' | 'page'.
 * @param bool   $with_metrics Inclure le concept métriques IA.
 * @return array{path: string, filename: string, count: int}|\WP_Error
 */
function rankagre_okf_generate_zip(string $scope, bool $with_metrics)
{
    $start = rankagre_okf_start_export($scope, $with_metrics);
    if (is_wp_error($start)) {
        return $start;
    }
    $session = $start['session'];
    do {
        $res = rankagre_okf_process_batch($session);
        if (is_wp_error($res)) {
            return $res;
        }
    } while (!$res['complete']);

    $data = get_transient($session);
    delete_transient($session);
    return [
        'path'     => $data['zip'],
        'filename' => $data['root'] . '.zip',
        'count'    => $data['total'],
    ];
}

/**
 * Sous-page d'administration « Export OKF » (Réglages → Agent Ready · OKF).
 *
 * Page dédiée volontairement autonome : aucun couplage avec la structure
 * d'onglets de la page de réglages principale.
 */
/* v1.0.0-rc35 : sous-menu « Export OKF » du menu Rankit Agent Ready (avant :
   entrée « Agent Ready · OKF » isolée sous Réglages, prise pour un autre plugin). */
add_action('admin_menu', function () {
    add_submenu_page(
        'rankit-agent-ready',
        __('Rankit Agent Ready — Export OKF', 'rankit-agent-ready'),
        __('Export OKF', 'rankit-agent-ready'),
        'manage_options',
        'rankit-agent-ready-okf', // rc36 : slug aligné sur rankit-agent-ready / rankit-agent-ready-wizard
        __NAMESPACE__ . '\\rankagre_okf_render_page'
    );
}, 20);

/**
 * Rendu de la page d'export (interface AJAX par lots, sans plafond).
 *
 * @return void
 */
function rankagre_okf_render_page(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    ?>
    <div class="wrap">
        <h1><?php echo esc_html__('Export Open Knowledge Format (OKF)', 'rankit-agent-ready'); ?></h1>
        <?php rankagre_okf_render_tab(); ?>
    </div>
    <?php
}

/**
 * v1.0.0-rc35 : corps de l'écran OKF, rendu dans l'onglet « OKF » de la page
 * Rankit Agent Ready (aucun <form> : tout passe par AJAX, donc insérable dans la
 * page principale sans conflit).
 */
function rankagre_okf_render_tab(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    ?>
    <div class="rankagre-okf-tab">
        <p>
            <?php echo esc_html__('Génère un bundle OKF v0.2 : le contenu publié de votre site en fichiers markdown avec frontmatter YAML, dans une archive ZIP autonome. Consommable hors ligne par tout agent IA (contexte de LLM, base de connaissance, RAG), versionnable, comparable dans le temps.', 'rankit-agent-ready'); ?>
            <a href="https://github.com/GoogleCloudPlatform/knowledge-catalog/blob/main/okf/SPEC.md" target="_blank" rel="noopener noreferrer"><?php echo esc_html__('Spécification officielle', 'rankit-agent-ready'); ?></a>
        </p>
        <p class="description">
            <?php echo esc_html__('L\'export traite l\'intégralité des contenus publiés, par lots, avec une barre de progression — aucun plafond, même sur les très gros sites.', 'rankit-agent-ready'); ?>
        </p>

        <div style="background:#f6f7f7;border:1px solid #dcdcde;border-left:4px solid #2271b1;border-radius:4px;padding:14px 16px;margin:16px 0;max-width:760px;">
            <p style="margin:0 0 10px;font-weight:600;"><?php echo esc_html__('À quoi sert ce bundle ?', 'rankit-agent-ready'); ?></p>
            <p style="margin:0 0 8px;"><?php echo esc_html__('C\'est le contenu publié de votre site transformé en fichiers Markdown que les IA lisent nativement, hors ligne, sans passer par votre site. Usages typiques :', 'rankit-agent-ready'); ?></p>
            <ul style="margin:0 0 10px 18px;list-style:disc;">
                <li><?php echo esc_html__('Nourrir un assistant IA (Projet Claude, GPT personnalisé, NotebookLM) avec tout votre contenu, pour qu\'il réponde à partir de votre expertise.', 'rankit-agent-ready'); ?></li>
                <li><?php echo esc_html__('Livrer à un client une base de connaissance prête pour ses outils IA — au format Open Knowledge Format de Google.', 'rankit-agent-ready'); ?></li>
                <li><?php echo esc_html__('Archiver un instantané daté et versionnable de votre contenu, ou alimenter un moteur de recherche/chatbot maison (RAG).', 'rankit-agent-ready'); ?></li>
            </ul>
            <p style="margin:0 0 10px;font-style:italic;color:#646970;"><?php echo esc_html__('Ce n\'est pas un levier de référencement : générer un bundle n\'améliore pas votre visibilité. C\'est un format d\'échange de données, pas un signal SEO.', 'rankit-agent-ready'); ?></p>
            <p style="margin:0;font-size:13px;">
                <span class="dashicons dashicons-lock" style="color:#00632b;"></span>
                <strong><?php echo esc_html__('Confidentialité :', 'rankit-agent-ready'); ?></strong>
                <?php echo esc_html__('le fichier est généré sur votre serveur puis téléchargé directement sur votre ordinateur, sans URL publique, et supprimé du serveur aussitôt. Il ne contient que du contenu DÉJÀ PUBLIC (articles et pages publiés) — jamais vos brouillons, contenus privés ou protégés. Il est ensuite aussi confidentiel que la personne à qui vous le remettez : ne le partagez qu\'avec des tiers de confiance.', 'rankit-agent-ready'); ?>
            </p>
            <p style="margin:10px 0 0;font-size:13px;border-top:1px solid #dcdcde;padding-top:10px;">
                <span class="dashicons dashicons-share-alt" style="color:#2271b1;"></span>
                <strong><?php echo esc_html__('Deux modes :', 'rankit-agent-ready'); ?></strong>
                <?php echo esc_html__('cette page produit un bundle TÉLÉCHARGEABLE (privé, remis en main propre). Vous pouvez aussi PUBLIER le bundle à l\'adresse /okf/ de votre site — généré à la volée, toujours à jour, découvrable par les agents. La publication est désactivée par défaut ; activez-la plus bas, dans « Publier le bundle à /okf/ », si vous souhaitez exposer votre contenu publié aux agents.', 'rankit-agent-ready'); ?>
            </p>
        </div>

        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php echo esc_html__('Périmètre', 'rankit-agent-ready'); ?></th>
                <td>
                    <select id="rankagre-okf-scope">
                        <option value="all"><?php echo esc_html__('Articles et pages', 'rankit-agent-ready'); ?></option>
                        <option value="post"><?php echo esc_html__('Articles uniquement', 'rankit-agent-ready'); ?></option>
                        <option value="page"><?php echo esc_html__('Pages uniquement', 'rankit-agent-ready'); ?></option>
                    </select>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php echo esc_html__('Métriques IA', 'rankit-agent-ready'); ?></th>
                <td>
                    <label>
                        <input type="checkbox" id="rankagre-okf-metrics" checked="checked" />
                        <?php echo esc_html__('Embarquer l\'activité des bots IA (30 jours) avec son contrat de lecture', 'rankit-agent-ready'); ?>
                    </label>
                </td>
            </tr>
        </table>
        <p>
            <button type="button" class="button button-primary" id="rankagre-okf-start"><?php echo esc_html__('Générer le bundle OKF', 'rankit-agent-ready'); ?></button>
        </p>
        <div id="rankagre-okf-progress" style="display:none;margin-top:12px;max-width:520px;">
            <div style="background:#dcdcde;border-radius:4px;overflow:hidden;height:22px;">
                <div id="rankagre-okf-bar" style="background:#2271b1;height:100%;width:0;transition:width .2s;"></div>
            </div>
            <p id="rankagre-okf-status" class="description" style="margin-top:6px;"></p>
        </div>
        <div id="rankagre-okf-done" style="display:none;margin-top:12px;"></div>

        <?php
        // v1.0.0-rc33 : section de publication /okf/ (opt-in), sous l'export privé.
        if (function_exists(__NAMESPACE__ . '\\rankagre_okf_render_publish_section')) {
            rankagre_okf_render_publish_section();
        }
        ?>
    </div>
    <?php rankagre_js_open(); ?>
    (function(){
        var ajaxurl = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
        var nonce = <?php echo wp_json_encode(wp_create_nonce('rankagre_okf')); ?>;
        var btn = document.getElementById('rankagre-okf-start');
        var box = document.getElementById('rankagre-okf-progress');
        var bar = document.getElementById('rankagre-okf-bar');
        var status = document.getElementById('rankagre-okf-status');
        var done = document.getElementById('rankagre-okf-done');
        var strProcessing = <?php echo wp_json_encode(/* translators: 1: items processed, 2: total items */ __('Traitement : %1$d / %2$d contenus…', 'rankit-agent-ready')); ?>;
        var strReady = <?php echo wp_json_encode(/* translators: %d: number of concepts in the bundle */ __('Bundle prêt (%d concepts). Le téléchargement démarre…', 'rankit-agent-ready')); ?>;
        var strErr = <?php echo wp_json_encode(__('Erreur : ', 'rankit-agent-ready')); ?>;

        function post(action, extra){
            var fd = new FormData();
            fd.append('action', action);
            fd.append('_ajax_nonce', nonce);
            for (var k in extra) { fd.append(k, extra[k]); }
            return fetch(ajaxurl, {method:'POST', credentials:'same-origin', body:fd}).then(function(r){return r.json();});
        }
        function fail(msg){ status.textContent = strErr + msg; bar.style.background = '#d63638'; btn.disabled = false; }

        function runBatch(session, total){
            post('rankagre_okf_batch', {session: session}).then(function(res){
                if(!res || !res.success){ fail((res && res.data) ? res.data : 'batch'); return; }
                var d = res.data;
                var pct = d.total ? Math.round(d.done / d.total * 100) : 100;
                bar.style.width = pct + '%';
                status.textContent = strProcessing.replace('%1$d', d.done).replace('%2$d', d.total);
                if(d.complete){
                    status.textContent = strReady.replace('%d', d.total);
                    // Téléchargement via URL nonce-protégée
                    var url = ajaxurl + '?action=rankagre_okf_download&session=' + encodeURIComponent(session) + '&_ajax_nonce=' + encodeURIComponent(nonce);
                    window.location.href = url;
                    btn.disabled = false;
                } else {
                    setTimeout(function(){ runBatch(session, total); }, 150);
                }
            }).catch(function(e){ fail(String(e)); });
        }

        btn.addEventListener('click', function(){
            btn.disabled = true;
            box.style.display = 'block';
            done.style.display = 'none';
            bar.style.width = '0';
            bar.style.background = '#2271b1';
            status.textContent = '';
            var scope = document.getElementById('rankagre-okf-scope').value;
            var metrics = document.getElementById('rankagre-okf-metrics').checked ? '1' : '0';
            post('rankagre_okf_start', {scope: scope, metrics: metrics}).then(function(res){
                if(!res || !res.success){ fail((res && res.data) ? res.data : 'start'); return; }
                runBatch(res.data.session, res.data.total);
            }).catch(function(e){ fail(String(e)); });
        });
    })();
    <?php rankagre_js_close(); ?>
    <?php
}

/**
 * AJAX : démarre une session d'export (calcul de l'inventaire + fichiers de tête).
 *
 * @return void
 */
function rankagre_okf_ajax_start(): void
{
    check_ajax_referer('rankagre_okf');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(__('Permissions insuffisantes.', 'rankit-agent-ready'), 403);
    }
    $scope = isset($_POST['scope']) ? sanitize_key(wp_unslash($_POST['scope'])) : 'all';
    if (!in_array($scope, ['all', 'post', 'page'], true)) {
        $scope = 'all';
    }
    $with_metrics = isset($_POST['metrics']) && $_POST['metrics'] === '1';

    $res = rankagre_okf_start_export($scope, $with_metrics);
    if (is_wp_error($res)) {
        wp_send_json_error($res->get_error_message());
    }
    wp_send_json_success($res);
}
add_action('wp_ajax_rankagre_okf_start', __NAMESPACE__ . '\\rankagre_okf_ajax_start');

/**
 * AJAX : traite un lot de la session.
 *
 * @return void
 */
function rankagre_okf_ajax_batch(): void
{
    check_ajax_referer('rankagre_okf');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(__('Permissions insuffisantes.', 'rankit-agent-ready'), 403);
    }
    $session = isset($_POST['session']) ? sanitize_text_field(wp_unslash($_POST['session'])) : '';
    if ($session === '' || strpos($session, 'rankagre_okf_') !== 0) {
        wp_send_json_error(__('Session invalide.', 'rankit-agent-ready'));
    }
    $res = rankagre_okf_process_batch($session);
    if (is_wp_error($res)) {
        wp_send_json_error($res->get_error_message());
    }
    wp_send_json_success($res);
}
add_action('wp_ajax_rankagre_okf_batch', __NAMESPACE__ . '\\rankagre_okf_ajax_batch');

/**
 * AJAX : streame le ZIP terminé puis nettoie la session.
 *
 * @return void
 */
function rankagre_okf_ajax_download(): void
{
    check_ajax_referer('rankagre_okf');
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Permissions insuffisantes.', 'rankit-agent-ready'));
    }
    $session = isset($_GET['session']) ? sanitize_text_field(wp_unslash($_GET['session'])) : '';
    if ($session === '' || strpos($session, 'rankagre_okf_') !== 0) {
        wp_die(esc_html__('Session invalide.', 'rankit-agent-ready'));
    }
    $data = get_transient($session);
    if (!is_array($data) || empty($data['zip']) || !file_exists($data['zip'])) {
        wp_die(esc_html__('Bundle introuvable ou expiré.', 'rankit-agent-ready'));
    }
    // Sécurité : le fichier doit être sous le répertoire temporaire, pas ailleurs.
    $real = realpath($data['zip']);
    $tmp_root = realpath(function_exists('get_temp_dir') ? get_temp_dir() : sys_get_temp_dir());
    if ($real === false || $tmp_root === false || strpos($real, $tmp_root) !== 0) {
        wp_die(esc_html__('Chemin de bundle non autorisé.', 'rankit-agent-ready'));
    }

    $filename = $data['root'] . '.zip';
    nocache_headers();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . (string) filesize($real));
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams the ZIP the plugin just built in the temp directory (path checked above); WP_Filesystem has no streaming method and loading a large archive in memory would exhaust it.
    readfile($real);
    wp_delete_file($real);
    delete_transient($session);
    exit;
}
add_action('wp_ajax_rankagre_okf_download', __NAMESPACE__ . '\\rankagre_okf_ajax_download');
