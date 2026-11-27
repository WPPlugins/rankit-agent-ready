<?php
/**
 * Recherche pour les agents IA : /.well-known/search
 *
 * Un agent pose une question (mots-clés ou langage naturel) et reçoit les
 * passages les plus pertinents du site, en Markdown, au lieu de parcourir les
 * pages une à une. Le contrat reprend la convention « Search for Agents »
 * publiée par Cloudflare en novembre 2026, pour qu'un agent qui la connaît
 * fonctionne à l'identique sur un site WordPress sans Cloudflare :
 *
 *   - adresse : /.well-known/search?q={query}  (GET) ; la méthode QUERY
 *     (RFC 10008) est acceptée quand le serveur la laisse passer ;
 *   - découverte : balises <meta name="agent:…"> dans les pages HTML, bloc
 *     « agent: » dans le front matter des réponses Markdown, ligne dans llms.txt ;
 *   - réponse : Markdown, un bloc par résultat avec score de pertinence.
 *
 * Tout se passe sur le site : aucun service externe, aucun index distant. La
 * recherche porte sur les contenus que le plugin expose déjà en Markdown
 * (mêmes exclusions, jamais de contenu privé ou protégé par mot de passe).
 *
 * Désactivé par défaut (réglage « agent_search_enabled »).
 *
 * @since 1.1.0
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) {
    exit;
}

const RANKAGRE_AGENT_SEARCH_PATH = '/.well-known/search';
const RANKAGRE_AGENT_SEARCH_STATS = 'rankagre_agent_search_stats';
const RANKAGRE_AGENT_SEARCH_MAX_QUERY = 300;

function rankagre_agent_search_enabled(): bool
{
    $settings = get_option('rankagre_settings', []);
    $enabled = is_array($settings) && !empty($settings['agent_search_enabled']);
    return (bool) apply_filters('rankagre_agent_search_enabled', $enabled);
}

/**
 * Adresse publique du point de recherche, avec le gabarit {query} attendu par les agents.
 */
function rankagre_agent_search_endpoint(): string
{
    return home_url(RANKAGRE_AGENT_SEARCH_PATH) . '?q={query}';
}

function rankagre_agent_search_instructions(): string
{
    // Texte lu par des agents, volontairement en anglais et non traduit : c'est la langue de la convention.
    return 'Use this search API to find relevant content across this site with keywords or natural-language queries, instead of crawling individual pages. Results are returned in Markdown.';
}

function rankagre_agent_search_documentation(): string
{
    return (string) apply_filters('rankagre_agent_search_documentation_url', 'https://wordpress.org/plugins/rankit-agent-ready/#faq');
}

/* ---------------------------------------------------------------------------
 * Découverte
 * ------------------------------------------------------------------------ */

add_action('wp_head', function () {
    if (!rankagre_agent_search_enabled()) {
        return;
    }
    echo '<meta name="agent:instructions" content="' . esc_attr(rankagre_agent_search_instructions()) . '" />' . "\n";
    echo '<meta name="agent:endpoint" content="' . esc_attr(rankagre_agent_search_endpoint()) . '" />' . "\n";
    echo '<meta name="agent:method" content="GET" />' . "\n";
    echo '<meta name="agent:documentation" content="' . esc_url(rankagre_agent_search_documentation()) . '" />' . "\n";
}, 2);

/**
 * Bloc « agent: » à insérer dans un front matter YAML (chaîne vide si la recherche est désactivée).
 */
function rankagre_agent_search_front_matter(): string
{
    if (!rankagre_agent_search_enabled()) {
        return '';
    }
    return "agent:\n"
        . '  instructions: ' . yaml_quote(rankagre_agent_search_instructions()) . "\n"
        . '  endpoint: ' . yaml_quote(rankagre_agent_search_endpoint()) . "\n"
        . "  method: \"GET\"\n"
        . '  documentation: ' . yaml_quote(rankagre_agent_search_documentation()) . "\n";
}

/**
 * Section à ajouter à llms.txt (chaîne vide si la recherche est désactivée).
 */
function rankagre_agent_search_llms_section(): string
{
    if (!rankagre_agent_search_enabled()) {
        return '';
    }
    return "## Search\n\n"
        . '- [Search this site](' . md_url(home_url(RANKAGRE_AGENT_SEARCH_PATH)) . '?q={query}): '
        . "GET with your question in the q parameter. Returns the most relevant passages in Markdown.\n\n";
}

/* ---------------------------------------------------------------------------
 * Route
 * ------------------------------------------------------------------------ */

add_action('init', __NAMESPACE__ . '\\rankagre_agent_search_route', 99);

function rankagre_agent_search_route(): void
{
    if (empty($_SERVER['REQUEST_URI'])) {
        return;
    }
    $path = wp_parse_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH);
    if (!is_string($path)) {
        return;
    }
    // Site installé dans un sous-dossier : on retire le chemin de l'accueil.
    $home_path = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
    $home_path = rtrim($home_path, '/');
    if ($home_path !== '' && strpos($path, $home_path) === 0) {
        $path = substr($path, strlen($home_path));
    }
    if (rtrim($path, '/') !== RANKAGRE_AGENT_SEARCH_PATH) {
        return;
    }
    if (!rankagre_agent_search_enabled()) {
        return; // WordPress répond alors comme pour toute adresse inconnue.
    }
    rankagre_agent_search_serve();
    exit;
}

/**
 * Lit la question selon la méthode HTTP. Retourne null si la méthode n'est pas acceptée.
 */
function rankagre_agent_search_read_query(): ?string
{
    $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
    if ($method === 'GET' || $method === 'HEAD') {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public search endpoint called by anonymous agents: no user session, so no nonce can exist, and nothing is changed on behalf of a user.
        return isset($_GET['q']) ? sanitize_text_field(wp_unslash($_GET['q'])) : '';
    }
    if ($method === 'QUERY') {
        // Corps limité à 4 Ko : une question, pas un document.
        $raw = (string) file_get_contents('php://input', false, null, 0, 4096);
        $type = isset($_SERVER['CONTENT_TYPE']) ? sanitize_text_field(wp_unslash($_SERVER['CONTENT_TYPE'])) : '';
        return rankagre_agent_search_parse_body($raw, $type);
    }
    return null;
}

/**
 * Extrait la question d'un corps de requête QUERY : texte brut, ou JSON {"q": "…"}.
 */
function rankagre_agent_search_parse_body(string $raw, string $content_type): string
{
    if (strpos(strtolower(trim($content_type)), 'application/json') === 0) {
        $data = json_decode($raw, true);
        $raw = (is_array($data) && isset($data['q']) && is_string($data['q'])) ? $data['q'] : '';
    }
    return sanitize_text_field($raw);
}

function rankagre_agent_search_serve(): void
{
    $query = rankagre_agent_search_read_query();

    nocache_headers();
    header('Content-Type: text/markdown; charset=UTF-8');
    header('X-Robots-Tag: noindex, nofollow');
    if (function_exists(__NAMESPACE__ . '\\rankagre_signature_header')) {
        rankagre_signature_header();
    }

    if ($query === null) {
        status_header(405);
        header('Allow: GET, HEAD, QUERY');
        send_body("# Method not allowed\n\nUse GET with the q parameter: " . md_url(home_url(RANKAGRE_AGENT_SEARCH_PATH)) . "?q={query}\n");
        return;
    }

    // Politique d'accès : un robot que le site bloque ne peut pas non plus chercher.
    $bot = function_exists(__NAMESPACE__ . '\\detect_ai_bot_name') ? detect_ai_bot_name() : null;
    if ($bot !== null && function_exists(__NAMESPACE__ . '\\resolve_access_policy_bots')) {
        $blocked = array_map('strtolower', (array) resolve_access_policy_bots());
        if (in_array(strtolower($bot), $blocked, true)) {
            status_header(403);
            send_body("# Access denied\n\nThis site does not allow this agent to access its content.\n");
            return;
        }
    }

    $query = trim(preg_replace('/\s+/u', ' ', $query));
    if (mb_strlen($query) > RANKAGRE_AGENT_SEARCH_MAX_QUERY) {
        $query = mb_substr($query, 0, RANKAGRE_AGENT_SEARCH_MAX_QUERY);
    }
    if ($query === '') {
        status_header(400);
        send_body("# Missing query\n\nSend your question in the q parameter: " . md_url(home_url(RANKAGRE_AGENT_SEARCH_PATH)) . "?q={query}\n");
        return;
    }

    $cache_key = 'rankagre_as_' . md5(mb_strtolower($query) . '|' . get_locale());
    $body = get_transient($cache_key);
    $count = null;
    if (!is_string($body)) {
        // Plafond d'appels non servis depuis le cache : la recherche interroge la base de données.
        if (!rankagre_agent_search_take_slot()) {
            status_header(429);
            header('Retry-After: 60');
            send_body("# Too many requests\n\nPlease retry in a minute.\n");
            return;
        }
        $results = rankagre_agent_search_find($query);
        $count = count($results);
        $body = rankagre_agent_search_render($query, $results);
        set_transient($cache_key, $body, 10 * MINUTE_IN_SECONDS);
    }

    rankagre_agent_search_record($query, $bot, $count);

    status_header(200);
    $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
    if ($method === 'HEAD') {
        return;
    }
    send_body($body);
}

/**
 * Limite le nombre de recherches réellement exécutées par minute, toutes origines confondues.
 */
function rankagre_agent_search_take_slot(): bool
{
    $limit = (int) apply_filters('rankagre_agent_search_rate_limit', 60);
    if ($limit <= 0) {
        return true;
    }
    $key = 'rankagre_as_rate_' . gmdate('YmdHi');
    $used = (int) get_transient($key);
    if ($used >= $limit) {
        return false;
    }
    set_transient($key, $used + 1, 2 * MINUTE_IN_SECONDS);
    return true;
}

/* ---------------------------------------------------------------------------
 * Moteur de pertinence
 * ------------------------------------------------------------------------ */

/**
 * Met un texte en forme comparable : minuscules, sans accents, espaces simples.
 */
function rankagre_agent_search_normalize(string $text): string
{
    $text = remove_accents(wp_strip_all_tags($text));
    $text = mb_strtolower($text);
    return trim((string) preg_replace('/\s+/u', ' ', $text));
}

/**
 * Texte brut d'un contenu : blocs séparés par des espaces (sans quoi « fin.Début »
 * colle deux paragraphes), shortcodes et balises retirés.
 */
function rankagre_agent_search_plain(string $html): string
{
    $html = strip_shortcodes($html);
    $html = (string) preg_replace('#</(p|h[1-6]|li|div|blockquote|tr|td|th|figcaption|dd|dt)>|<br\s*/?>#i', '$0 ', $html);
    return trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags($html)));
}

/**
 * Découpe la question en termes utiles (mots vides français et anglais retirés).
 *
 * @return array<int, string>
 */
function rankagre_agent_search_terms(string $query): array
{
    static $stop = null;
    if ($stop === null) {
        $stop = array_flip(explode(' ',
            'a an and are as at be but by can do does for from has have how i in is it its of on or that the their there these this to was what when where which who why will with you your '
            . 'au aux avec ce ces cette comment dans de des du elle en est et il ils je la le les leur leurs ma mais mes mon ne nos notre nous on ou où par pas pour pourquoi qu que quel quelle quelles quels qui sa se ses son sont sur ta te tes ton tu un une vos votre vous y quoi quand faire peut fait etre avoir'
        ));
    }
    $normalized = rankagre_agent_search_normalize($query);
    $words = preg_split('/[^a-z0-9]+/', $normalized, -1, PREG_SPLIT_NO_EMPTY);
    $terms = [];
    foreach ((array) $words as $word) {
        if (isset($stop[$word])) {
            continue;
        }
        if (strlen($word) < 3 && !ctype_digit($word)) {
            continue;
        }
        // Racine sommaire : pluriels (jardins, gardens, travaux) et formes en -ing, pour que
        // « gardens » trouve « garden ». La comparaison se fait ensuite par sous-chaîne.
        $len = strlen($word);
        if ($len > 6 && substr($word, -3) === 'ing') {
            $word = substr($word, 0, -3);
        } elseif ($len > 5 && substr($word, -2) === 'es') {
            $word = substr($word, 0, -2);
        } elseif ($len > 4 && (substr($word, -1) === 's' || substr($word, -1) === 'x')) {
            $word = substr($word, 0, -1);
        }
        $terms[$word] = true;
    }
    $terms = array_keys($terms);
    if (!$terms) {
        // Question faite uniquement de mots vides ou très courts : on garde les mots tels quels.
        $terms = array_values(array_unique(array_filter((array) $words, static fn($w) => strlen($w) >= 2)));
    }
    return array_slice($terms, 0, 8);
}

/**
 * Types de contenus interrogés : par défaut articles et pages, comme le sitemap Markdown.
 *
 * @return array<int, string>
 */
function rankagre_agent_search_post_types(): array
{
    $types = (array) apply_filters('rankagre_agent_search_post_types', ['post', 'page']);
    $public = get_post_types(['public' => true]);
    return array_values(array_intersect($types, $public));
}

/**
 * Cherche les contenus pertinents et renvoie les meilleurs passages.
 *
 * @return array<int, array{post: \WP_Post, score: float, passage: string}>
 */
function rankagre_agent_search_find(string $query): array
{
    $terms = rankagre_agent_search_terms($query);
    $post_types = rankagre_agent_search_post_types();
    if (!$terms || !$post_types) {
        return [];
    }

    // 1. Candidats : une recherche WordPress par terme (titre, extrait, contenu), réunies.
    $hits = [];
    foreach ($terms as $term) {
        $search = new \WP_Query([
            'post_type'              => $post_types,
            'post_status'            => 'publish',
            'has_password'           => false,
            's'                      => $term,
            'fields'                 => 'ids',
            'posts_per_page'         => 150,
            'orderby'                => 'date',
            'order'                  => 'DESC',
            'no_found_rows'          => true,
            'ignore_sticky_posts'    => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ]);
        $ids = (array) $search->posts;
        foreach ($ids as $id) {
            $hits[(int) $id] = ($hits[(int) $id] ?? 0) + 1;
        }
    }
    if (!$hits) {
        return [];
    }
    // Les contenus qui répondent au plus grand nombre de termes d'abord ; on en étudie 120 au plus.
    arsort($hits);
    $candidate_ids = array_slice(array_keys($hits), 0, 120);

    $phrase = rankagre_agent_search_normalize($query);
    $total_terms = count($terms);
    $scored = [];

    foreach ($candidate_ids as $id) {
        $post = get_post($id);
        if (!$post instanceof \WP_Post || $post->post_status !== 'publish' || $post->post_password !== '') {
            continue;
        }
        if (function_exists(__NAMESPACE__ . '\\rankagre_should_expose_markdown') && !rankagre_should_expose_markdown($post)) {
            continue;
        }

        $title = rankagre_agent_search_normalize(get_the_title($post));
        $plain = rankagre_agent_search_plain($post->post_content);
        $content = rankagre_agent_search_normalize($plain);
        $excerpt = $post->post_excerpt !== '' ? rankagre_agent_search_normalize($post->post_excerpt) : '';

        $score = 0.0;
        $matched = 0;
        foreach ($terms as $term) {
            $in_title = substr_count($title, $term);
            $in_content = substr_count($content, $term);
            $in_excerpt = $excerpt !== '' ? substr_count($excerpt, $term) : 0;
            if ($in_title + $in_content + $in_excerpt === 0) {
                continue;
            }
            $matched++;
            $score += ($in_title > 0 ? 6.0 : 0.0) + ($in_excerpt > 0 ? 2.0 : 0.0) + min($in_content, 6) * 1.0;
        }
        if ($matched === 0) {
            continue;
        }
        if ($total_terms > 1 && $phrase !== '') {
            if (strpos($title, $phrase) !== false) {
                $score += 10.0;
            } elseif (strpos($content, $phrase) !== false) {
                $score += 5.0;
            }
        }
        // Un contenu qui ne couvre qu'une partie de la question est nettement moins bien noté.
        $coverage = $matched / $total_terms;
        $score *= $coverage * $coverage;

        $scored[] = [
            'post'    => $post,
            'score'   => $score,
            'passage' => rankagre_agent_search_passage($plain, $terms),
        ];
    }
    if (!$scored) {
        return [];
    }

    usort($scored, static function ($a, $b) {
        if ($a['score'] === $b['score']) {
            return strcmp($b['post']->post_date_gmt, $a['post']->post_date_gmt);
        }
        return $b['score'] <=> $a['score'];
    });
    $max = max(1, (int) apply_filters('rankagre_agent_search_max_results', 10));
    $scored = array_slice($scored, 0, $max);

    $top = $scored[0]['score'] > 0 ? $scored[0]['score'] : 1.0;
    foreach ($scored as &$row) {
        $row['score'] = round($row['score'] / $top, 3);
    }
    unset($row);

    // Les résultats très loin du meilleur ne font qu'ajouter du bruit pour l'agent.
    $floor = (float) apply_filters('rankagre_agent_search_min_score', 0.10);
    $scored = array_values(array_filter($scored, static fn($row) => $row['score'] >= $floor));

    return $scored;
}

/**
 * Extrait le passage du texte où les termes de la question sont les plus denses.
 *
 * @param array<int, string> $terms
 */
function rankagre_agent_search_passage(string $plain, array $terms, int $length = 600): string
{
    if ($plain === '') {
        return '';
    }
    $total = mb_strlen($plain);
    if ($total <= $length) {
        return $plain;
    }
    // Positions des termes dans une version sans accents de même longueur en caractères.
    $haystack = mb_strtolower(remove_accents($plain));
    $aligned = mb_strlen($haystack) === $total;
    $positions = [];
    if ($aligned) {
        foreach ($terms as $term) {
            $offset = 0;
            $found = 0;
            while ($found < 20 && ($pos = mb_strpos($haystack, $term, $offset)) !== false) {
                $positions[] = $pos;
                $offset = $pos + 1;
                $found++;
            }
        }
    }
    if (!$positions) {
        return rtrim(mb_substr($plain, 0, $length)) . '…';
    }
    sort($positions);
    // Fenêtre glissante : début qui couvre le plus de positions.
    $best_start = $positions[0];
    $best_count = 0;
    $n = count($positions);
    for ($i = 0; $i < $n; $i++) {
        $count = 0;
        for ($j = $i; $j < $n && $positions[$j] < $positions[$i] + $length; $j++) {
            $count++;
        }
        if ($count > $best_count) {
            $best_count = $count;
            $best_start = $positions[$i];
        }
    }
    $start = max(0, $best_start - 120);
    // Recule jusqu'à un début de phrase proche, s'il y en a un.
    if ($start > 0) {
        $before = mb_substr($plain, max(0, $start - 160), min(160, $start));
        $cut = max((int) mb_strrpos($before, '. '), (int) mb_strrpos($before, '? '), (int) mb_strrpos($before, '! '));
        if ($cut > 0) {
            $start = max(0, $start - 160) + $cut + 2;
        }
    }
    $passage = mb_substr($plain, $start, $length);
    $end = $start + $length;
    if ($end < $total) {
        $last = max((int) mb_strrpos($passage, '. '), (int) mb_strrpos($passage, '? '), (int) mb_strrpos($passage, '! '));
        if ($last > $length * 0.6) {
            $passage = mb_substr($passage, 0, $last + 1);
        } else {
            $passage = rtrim($passage) . '…';
        }
    }
    return ($start > 0 ? '…' : '') . trim($passage);
}

/* ---------------------------------------------------------------------------
 * Réponse
 * ------------------------------------------------------------------------ */

/**
 * Met en forme la réponse Markdown, au format de la convention.
 *
 * @param array<int, array{post: \WP_Post, score: float, passage: string}> $results
 */
function rankagre_agent_search_render(string $query, array $results): string
{
    $out = '# Search results for: "' . escape_markdown_text(str_replace('"', "'", $query)) . "\"\n\n";
    if (!$results) {
        $out .= "No results.\n\n";
        $out .= 'Try other keywords, or browse the content index: ' . md_url(home_url('/llms.txt')) . "\n";
        return $out;
    }
    $home = trailingslashit(home_url('/'));
    foreach ($results as $row) {
        $post = $row['post'];
        $url = (string) get_permalink($post);
        $md = function_exists(__NAMESPACE__ . '\\permalink_to_md_url') ? permalink_to_md_url($url) : $url;
        $path = strpos($md, $home) === 0 ? substr($md, strlen($home)) : $md;

        $out .= '## ' . escape_markdown_text($path) . ' (score: ' . number_format((float) $row['score'], 3, '.', '') . ")\n\n";
        $out .= '# ' . esc_md(plain_text(get_the_title($post))) . "\n\n";
        $out .= 'URL: ' . md_url($url) . "\n";
        $out .= 'Markdown: ' . md_url($md) . "\n\n";
        if ($row['passage'] !== '') {
            $out .= escape_markdown_text($row['passage']) . "\n\n";
        }
        $out .= "---\n\n";
    }
    return $out;
}

/* ---------------------------------------------------------------------------
 * Statistiques locales (jamais transmises)
 * ------------------------------------------------------------------------ */

/**
 * Enregistre une recherche : compteur du jour, compteur par agent, questions les plus fréquentes.
 * Aucune adresse IP ni identifiant n'est conservé.
 */
function rankagre_agent_search_record(string $query, ?string $bot, ?int $results): void
{
    $stats = get_option(RANKAGRE_AGENT_SEARCH_STATS, []);
    if (!is_array($stats)) {
        $stats = [];
    }
    $stats += ['days' => [], 'bots' => [], 'queries' => [], 'empty' => []];

    $day = gmdate('Ymd');
    $stats['days'][$day] = (int) ($stats['days'][$day] ?? 0) + 1;
    if (count($stats['days']) > 90) {
        ksort($stats['days']);
        $stats['days'] = array_slice($stats['days'], -90, null, true);
    }

    $who = $bot !== null ? $bot : 'other';
    $stats['bots'][$who] = (int) ($stats['bots'][$who] ?? 0) + 1;

    $key = mb_substr(mb_strtolower($query), 0, 120);
    $stats['queries'][$key] = (int) ($stats['queries'][$key] ?? 0) + 1;
    if (count($stats['queries']) > 200) {
        arsort($stats['queries']);
        $stats['queries'] = array_slice($stats['queries'], 0, 150, true);
    }
    if ($results === 0) {
        $stats['empty'][$key] = (int) ($stats['empty'][$key] ?? 0) + 1;
        if (count($stats['empty']) > 100) {
            arsort($stats['empty']);
            $stats['empty'] = array_slice($stats['empty'], 0, 75, true);
        }
    }
    update_option(RANKAGRE_AGENT_SEARCH_STATS, $stats, false);
}

/**
 * Résumé pour l'écran de réglages.
 *
 * @return array{total_30: int, today: int, top: array<string, int>, empty: array<string, int>, bots: array<string, int>}
 */
function rankagre_agent_search_summary(): array
{
    $stats = get_option(RANKAGRE_AGENT_SEARCH_STATS, []);
    if (!is_array($stats)) {
        $stats = [];
    }
    $days = isset($stats['days']) && is_array($stats['days']) ? $stats['days'] : [];
    $cutoff = gmdate('Ymd', time() - 30 * DAY_IN_SECONDS);
    $total = 0;
    foreach ($days as $day => $count) {
        if ((string) $day >= $cutoff) {
            $total += (int) $count;
        }
    }
    $top = isset($stats['queries']) && is_array($stats['queries']) ? $stats['queries'] : [];
    arsort($top);
    $empty = isset($stats['empty']) && is_array($stats['empty']) ? $stats['empty'] : [];
    arsort($empty);
    $bots = isset($stats['bots']) && is_array($stats['bots']) ? $stats['bots'] : [];
    arsort($bots);
    return [
        'total_30' => $total,
        'today'    => (int) ($days[gmdate('Ymd')] ?? 0),
        'top'      => array_slice($top, 0, 10, true),
        'empty'    => array_slice($empty, 0, 5, true),
        'bots'     => array_slice($bots, 0, 6, true),
    ];
}
