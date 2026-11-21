<?php
/**
 * Rankit Agent Ready — Publication OKF dynamique à /okf/
 * ===================================================
 *
 * Sert le bundle Open Knowledge Format à des URL publiques sous /okf/,
 * généré À LA VOLÉE depuis la base WordPress (jamais un dossier figé sur le
 * disque), avec cache disque optionnel invalidé automatiquement à chaque
 * publication/modification de contenu.
 *
 * DIFFÉRENCE CLÉ avec les générateurs externes (navigateur) : ceux-ci
 * écrivent un snapshot statique à /okf/ qui se périme dès qu'un article est
 * publié et qu'il faut régénérer + re-téléverser à la main. Ici, comme on
 * s'exécute DANS WordPress, /okf/ reflète toujours l'état courant du site :
 * rien à régénérer, rien à re-téléverser, aucun contenu périmé possible.
 *
 * Routes servies (toutes en text/markdown sauf viz en text/html) :
 *   /okf/                        → index.md (sommaire)
 *   /okf/index.md                → idem (accès direct au fichier)
 *   /okf/README.md               → mode d'emploi humain
 *   /okf/reading-contract.md     → périmètre et limites
 *   /okf/log.md                  → journal
 *   /okf/llms.txt                → carte de découverte du bundle
 *   /okf/content/{slug}.md       → un concept par contenu
 *   /okf/metrics/ai-activity.md  → métriques IA (si activées)
 *   /okf/viz.html                → graphe de connaissance autonome
 *
 * SÉCURITÉ / VIE PRIVÉE :
 *   - OPT-IN STRICT : désactivé par défaut. Rien n'est public tant que
 *     l'admin n'a pas coché « Publier le bundle à /okf/ » en connaissance
 *     de cause (le réglage rappelle que cela expose le contenu publié).
 *   - Périmètre 'publish' UNIQUEMENT, comme l'export ZIP : jamais de
 *     brouillon, contenu privé ou protégé par mot de passe.
 *   - Le contenu exposé est déjà public (lisible sur le site, indexé) :
 *     /okf/ change la COMMODITÉ d'accès, pas le niveau de confidentialité.
 *   - Le cache disque est stocké dans uploads/rankit-agent-ready/okf-cache/
 *     (chemin standard WordPress), invalidé sur save_post/deleted_post.
 *
 * @package RankitAgentReady
 * @since   1.0.0-rc33
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) {
    exit;
}

/** Clé du sous-répertoire de cache dans uploads/rankit-agent-ready/. */
const RANKAGRE_OKF_CACHE_DIR = 'okf-cache';

/**
 * La publication /okf/ est-elle activée ? (opt-in strict, défaut : non)
 *
 * @return bool
 */
function rankagre_okf_publish_enabled(): bool
{
    $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];
    return !empty($settings['okf_publish']);
}

/**
 * Le cache disque des routes /okf/ est-il activé ? (défaut : oui si publié)
 *
 * @return bool
 */
function rankagre_okf_cache_enabled(): bool
{
    $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];
    // Cache par défaut activé quand la publication l'est ; désactivable.
    return rankagre_okf_publish_enabled() && !isset($settings['okf_cache_disabled']);
}

/* === Routage : une rewrite rule unique capture tout ce qui suit /okf/ === */

add_action('init', function () {
    if (!rankagre_okf_publish_enabled()) {
        return;
    }
    // Capture /okf, /okf/, et /okf/<chemin> (y compris sous-dossiers).
    add_rewrite_rule('^okf/?$', 'index.php?rankagre_okf_route=index', 'top');
    add_rewrite_rule('^okf/(.+?)/?$', 'index.php?rankagre_okf_route=$matches[1]', 'top');
});

add_filter('query_vars', function ($vars) {
    $vars[] = 'rankagre_okf_route';
    return $vars;
});

/* v1.0.0-rc33 (fix testé en WP réel) : empêche la redirection canonique de
   WordPress de réécrire les URL /okf/… (ajout de slash final, suppression de
   l'extension .md), qui cassait les routes de contenu. Quand notre query var
   est présente, on court-circuite redirect_canonical. */
add_filter('redirect_canonical', function ($redirect_url) {
    if (get_query_var('rankagre_okf_route') !== '' && get_query_var('rankagre_okf_route') !== false) {
        return false;
    }
    return $redirect_url;
}, 10, 1);

add_action('template_redirect', function () {
    $route = get_query_var('rankagre_okf_route');
    if ($route === '' || $route === false || $route === null) {
        return;
    }
    if (!rankagre_okf_publish_enabled()) {
        status_header(404);
        exit;
    }
    rankagre_okf_serve_route((string) $route);
    exit;
}, 0);

/**
 * Sert une route /okf/ : cache d'abord, génération sinon.
 *
 * @param string $route Segment après /okf/ (ex. 'index', 'content/mon-article.md').
 * @return void
 */
function rankagre_okf_serve_route(string $route): void
{
    // Normalisation : WordPress peut retirer l'extension et ajouter un slash
    // final (redirection canonique / hiérarchie de pages). On restaure une
    // forme canonique tolérante.
    $route = trim($route, '/');
    if ($route === 'index' || $route === '') {
        $route = 'index.md';
    }

    /* v1.0.0-rc33 (fix testé en WP réel) : /okf/content/mon-article.md arrive
       parfois à WordPress transformé en 'content/mon-article' (extension .md
       mangée, slash ajouté). Sans extension explicite, on rétablit .md pour
       les routes de contenu et les fichiers de tête connus, afin que le
       routage retrouve la bonne ressource. Les routes déjà suffixées
       (.md/.txt/.html) passent telles quelles. */
    if (!preg_match('#\.(md|txt|html)$#', $route)) {
        if (strpos($route, 'content/') === 0
            || strpos($route, 'metrics/') === 0
            || in_array($route, ['index', 'README', 'reading-contract', 'log'], true)) {
            $route .= '.md';
        } elseif ($route === 'viz') {
            $route = 'viz.html';
        } elseif ($route === 'llms') {
            $route = 'llms.txt';
        }
    }

    // Anti-traversal : aucun '..' ni caractère hors allowlist.
    // v1.0.0-rc35 : aucun segment commençant par '.' (fichiers internes du cache).
    if (strpos($route, '..') !== false || !preg_match('#^[a-zA-Z0-9/_.-]+$#', $route)
        || preg_match('#(^|/)\.#', $route)) {
        status_header(404);
        exit;
    }

    // viz.html : page HTML imprimée directement, chaque valeur échappée à l'affichage.
    if ($route === 'viz.html') {
        rankagre_okf_viz_print();
        exit;
    }

    // Cache disque ?
    if (rankagre_okf_cache_enabled()) {
        $cached = rankagre_okf_cache_get($route);
        if ($cached !== null) {
            rankagre_okf_emit($route, $cached);
            exit;
        }
    }

    $body = rankagre_okf_render_route($route);
    if ($body === null) {
        status_header(404);
        exit;
    }

    if (rankagre_okf_cache_enabled()) {
        rankagre_okf_cache_put($route, $body);
    }
    rankagre_okf_emit($route, $body);
    exit;
}

/**
 * Émet la réponse HTTP avec le bon Content-Type selon l'extension.
 *
 * @param string $route Route demandée.
 * @param string $body  Corps à servir.
 * @return void
 */
function rankagre_okf_emit(string $route, string $body): void
{
    status_header(200);
    nocache_headers();
    if (substr($route, -4) === '.txt') {
        header('Content-Type: text/plain; charset=UTF-8');
    } else {
        header('Content-Type: text/markdown; charset=UTF-8');
    }
    header('X-Content-Type: okf');
    header('X-Content-Type-Options: nosniff');
    if (function_exists(__NAMESPACE__ . '\\rankagre_signature_header')) {
        rankagre_signature_header();
    }
    header('X-Robots-Tag: noindex', false);
    send_body($body);
}

/**
 * Génère le corps d'une route /okf/ à la volée depuis la base.
 *
 * @param string $route Route normalisée.
 * @return string|null Corps, ou null si route inconnue.
 */
function rankagre_okf_render_route(string $route): ?string
{
    // Périmètre publié : la publication /okf/ expose articles + pages.
    $scope        = 'all';
    $settings     = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];
    $with_metrics = !empty($settings['okf_publish_metrics']); // opt-in séparé

    // Fichiers de tête.
    if ($route === 'index.md') {
        $posts = rankagre_okf_collect_content($scope);
        $built = rankagre_okf_build_url_map($posts);
        $metrics = $with_metrics ? rankagre_okf_metrics_concept() : null;
        return rankagre_okf_index_md($posts, $built['paths'], $metrics !== null);
    }
    if ($route === 'README.md') {
        $posts = rankagre_okf_collect_content($scope);
        return rankagre_okf_readme_md(count($posts), $scope);
    }
    if ($route === 'reading-contract.md') {
        $posts = rankagre_okf_collect_content($scope);
        return rankagre_okf_reading_contract_concept(count($posts), $scope);
    }
    if ($route === 'log.md') {
        $posts = rankagre_okf_collect_content($scope);
        return rankagre_okf_log_md(count($posts));
    }
    if ($route === 'llms.txt') {
        return rankagre_okf_bundle_llms_txt();
    }
    if ($route === 'metrics/ai-activity.md') {
        if (!$with_metrics) {
            return null; // 404 : statistiques non publiées
        }
        $m = rankagre_okf_metrics_concept();
        return $m ?? "# " . __('Aucune donnée de métriques disponible.', 'rankit-agent-ready') . "\n";
    }


    // Concept individuel : content/{slug}.md
    if (preg_match('#^content/(.+)\.md$#', $route, $m)) {
        $slug = $m[1];
        $target = '/content/' . $slug . '.md';
        /* v1.0.0-rc35 (audit sécurité, coût) : avant rc35 un slug inconnu
           déclenchait à CHAQUE requête anonyme la lecture du corpus complet
           (WP_Query nopaging + get_permalink par article) pour finir en 404
           jamais mis en cache. On consulte d'abord un index des chemins
           valides (un fichier dans le cache, régénéré avec lui) : un miss
           coûte une lecture de fichier, plus aucune requête corpus. */
        if (rankagre_okf_cache_enabled()) {
            $index = rankagre_okf_content_index($scope);
            if (is_array($index) && !in_array($target, $index, true)) {
                return null;
            }
        }
        $posts = rankagre_okf_collect_content($scope);
        $built = rankagre_okf_build_url_map($posts);
        // Retrouver le post dont le chemin bundle correspond.
        foreach ($posts as $post) {
            if (($built['paths'][$post->ID] ?? null) === $target) {
                return rankagre_okf_post_concept($post, $built['map']);
            }
        }
        return null;
    }

    return null;
}

/**
 * llms.txt spécifique au bundle : carte de découverte pointant vers les
 * ressources /okf/. Permet à un agent de trouver le bundle et sa structure.
 *
 * @return string
 */
function rankagre_okf_bundle_llms_txt(): string
{
    $site = esc_md(plain_text(get_bloginfo('name')));
    $base = home_url('/okf');
    $l = [];
    $l[] = '# ' . $site . ' — OKF bundle';
    $l[] = '';
    $l[] = '> ' . __('Base de connaissance au format Open Knowledge Format (OKF v0.2), générée dynamiquement depuis le site et toujours à jour.', 'rankit-agent-ready');
    $l[] = '';
    $l[] = '## ' . __('Bundle', 'rankit-agent-ready');
    $l[] = '';
    $l[] = '- [index.md](' . esc_url($base . '/index.md') . '): ' . __('sommaire de tous les contenus', 'rankit-agent-ready');
    $l[] = '- [reading-contract.md](' . esc_url($base . '/reading-contract.md') . '): ' . __('périmètre et limites (à lire en premier)', 'rankit-agent-ready');
    $l[] = '- [README.md](' . esc_url($base . '/README.md') . '): ' . __('mode d\'emploi', 'rankit-agent-ready');
    $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];
    if (!empty($settings['okf_publish_metrics'])) {
        $l[] = '- [metrics/ai-activity.md](' . esc_url($base . '/metrics/ai-activity.md') . '): ' . __('activité des bots IA', 'rankit-agent-ready');
    }
    $l[] = '- [viz.html](' . esc_url($base . '/viz.html') . '): ' . __('graphe de connaissance', 'rankit-agent-ready');
    $l[] = '';
    return implode("\n", $l) . "\n";
}

/* === Cache disque : uploads/rankit-agent-ready/okf-cache/ === */

/**
 * Chemin absolu du fichier cache pour une route (ou null si indisponible).
 *
 * @param string $route Route normalisée.
 * @return string|null
 */
function rankagre_okf_cache_path(string $route): ?string
{
    $up = wp_upload_dir();
    if (!empty($up['error'])) {
        return null;
    }
    $base = trailingslashit($up['basedir']) . 'rankit-agent-ready/' . RANKAGRE_OKF_CACHE_DIR;

    /* v1.0.0-rc33 : le cache reflète l'ARBORESCENCE RÉELLE du bundle plutôt
       que d'aplatir en hash — cache/content/mon-article.md, cache/index.md,
       cache/metrics/ai-activity.md… Le dossier est ainsi lisible et auditable
       (on voit exactement ce qui est publié), et il est le miroir exact de ce
       que /okf/ sert. La route est déjà validée en amont (anti-traversal,
       allowlist [a-zA-Z0-9/_.-]) par rankagre_okf_serve_route, donc sûre à
       réutiliser comme chemin. Double garde ci-dessous par prudience. */
    $route = ltrim($route, '/');
    if (strpos($route, '..') !== false || !preg_match('#^[a-zA-Z0-9/_.-]+$#', $route)) {
        return null;
    }
    return $base . '/' . $route;
}

/**
 * Lit une route en cache si présente et non expirée.
 *
 * @param string $route Route normalisée.
 * @return string|null Contenu, ou null si absent.
 */
function rankagre_okf_cache_get(string $route): ?string
{
    $path = rankagre_okf_cache_path($route);
    if ($path === null || !file_exists($path)) {
        return null;
    }
    $content = function_exists(__NAMESPACE__ . '\\safe_read_file') ? safe_read_file($path) : file_get_contents($path);
    return ($content === null || $content === false) ? null : $content;
}

/**
 * Écrit une route en cache.
 *
 * @param string $route Route normalisée.
 * @param string $body  Contenu.
 * @return void
 */
function rankagre_okf_cache_put(string $route, string $body): void
{
    // Le cache ne stocke que du Markdown/texte, jamais de HTML exécutable.
    if (!preg_match('#\.(md|txt)$#', $route)) {
        return;
    }
    $path = rankagre_okf_cache_path($route);
    if ($path === null) {
        return;
    }
    $dir = dirname($path);
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
    }
    if (function_exists(__NAMESPACE__ . '\\fs_write')) {
        fs_write($path, $body);
    } else {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- fallback si le wrapper n'est pas chargé
        file_put_contents($path, $body, LOCK_EX);
    }
}

/**
 * v1.0.0-rc35 : index des chemins bundle valides (content/*.md), stocké dans
 * le cache sous un nom non routable (segment commençant par '.'). Retourne
 * null si le cache est indisponible (le rendu fait alors le travail complet).
 *
 * @return array<string>|null
 */
function rankagre_okf_content_index(string $scope): ?array
{
    $up = wp_upload_dir();
    if (!empty($up['error'])) {
        return null;
    }
    $file = trailingslashit($up['basedir']) . 'rankit-agent-ready/' . RANKAGRE_OKF_CACHE_DIR . '/.content-index-' . sanitize_key($scope) . '.json';
    if (is_file($file) && !is_link($file)) {
        $raw = function_exists(__NAMESPACE__ . '\\safe_read_file') ? safe_read_file($file) : file_get_contents($file);
        $dec = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($dec)) {
            return $dec;
        }
    }
    $posts = rankagre_okf_collect_content($scope);
    $built = rankagre_okf_build_url_map($posts);
    $paths = array_values(array_filter(array_map('strval', $built['paths'] ?? [])));
    $dir = dirname($file);
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
    }
    if (function_exists(__NAMESPACE__ . '\\fs_write')) {
        fs_write($file, (string) wp_json_encode($paths));
    }
    return $paths;
}

/**
 * Vide tout le cache /okf/. Appelé à chaque publication/suppression de
 * contenu : le bundle dynamique reste ainsi toujours cohérent avec le site.
 *
 * @return void
 */
function rankagre_okf_cache_flush(): void
{
    $up = wp_upload_dir();
    if (!empty($up['error'])) {
        return;
    }
    $dir = trailingslashit($up['basedir']) . 'rankit-agent-ready/' . RANKAGRE_OKF_CACHE_DIR;
    if (!is_dir($dir)) {
        return;
    }
    /* v1.0.0-rc33 : suppression récursive (le cache a désormais une
       arborescence content/, metrics/…). CHILD_FIRST pour vider les
       fichiers avant leurs dossiers parents. */
    try {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            if ($f->isFile() || $f->isLink()) {
                if (function_exists(__NAMESPACE__ . '\\fs_delete')) {
                    fs_delete($f->getPathname());
                } else {
                    wp_delete_file($f->getPathname());
                }
            } elseif ($f->isDir()) {
                fs_rmdir($f->getPathname());
            }
        }
    } catch (\Throwable $e) {
        // Nettoyage best-effort ; un cache résiduel sera écrasé au prochain rendu.
        return;
    }
}

// Invalidation automatique : toute modification de contenu vide le cache.
add_action('save_post', __NAMESPACE__ . '\\rankagre_okf_cache_flush');
add_action('deleted_post', __NAMESPACE__ . '\\rankagre_okf_cache_flush');
add_action('rankagre_okf_settings_changed', __NAMESPACE__ . '\\rankagre_okf_cache_flush');

/**
 * Rendu de la section « Publication à /okf/ » sur la page d'export OKF.
 *
 * Toggle explicite avec avertissement de confidentialité. Affiche l'URL
 * publique et l'état du cache quand la publication est active.
 *
 * @return void
 */
function rankagre_okf_render_publish_section(): void
{
    $enabled = rankagre_okf_publish_enabled();
    $okf_url = home_url('/okf/');
    ?>
    <hr style="margin:28px 0;">
    <h2><?php echo esc_html__('Publier le bundle à /okf/ (optionnel)', 'rankit-agent-ready'); ?></h2>
    <div style="background:#f6f7f7;border:1px solid #dcdcde;border-left:4px solid #2271b1;border-radius:4px;padding:14px 16px;margin:12px 0;max-width:760px;">
        <p style="margin:0 0 8px;">
            <?php echo esc_html__('En plus du téléchargement privé, vous pouvez exposer le bundle à une adresse publique de votre site. Contrairement à un dossier figé, il est généré à la volée depuis votre contenu : toujours à jour, sans rien à régénérer ni re-téléverser.', 'rankit-agent-ready'); ?>
        </p>
        <p style="margin:0;font-size:13px;color:#8a1f11;">
            <span class="dashicons dashicons-warning"></span>
            <?php echo esc_html__('Activer cette option EXPOSE PUBLIQUEMENT votre contenu publié (articles et pages) à l\'adresse ci-dessous, lisible par n\'importe qui. Le contenu concerné est déjà public sur votre site, mais /okf/ le rassemble et le rend facilement récupérable. Laissez désactivé si vous préférez ne remettre le bundle qu\'en main propre.', 'rankit-agent-ready'); ?>
        </p>
    </div>
    <table class="form-table" role="presentation">
        <tr>
            <th scope="row"><?php echo esc_html__('Publication /okf/', 'rankit-agent-ready'); ?></th>
            <td>
                <label>
                    <input type="checkbox" id="rankagre-okf-publish-toggle" <?php checked($enabled); ?> />
                    <?php echo esc_html__('Publier le bundle OKF à /okf/ (public)', 'rankit-agent-ready'); ?>
                </label>
                <span id="rankagre-okf-publish-spinner" style="display:none;margin-left:8px;">…</span>
                <br>
                <label style="display:inline-block;margin-top:8px">
                    <input type="checkbox" id="rankagre-okf-metrics-toggle" <?php checked(!empty(get_plugin_settings()['okf_publish_metrics'])); ?> />
                    <?php echo esc_html__('Publier aussi les statistiques des bots IA (visites par bot et par page, 30 jours) dans /okf/metrics/', 'rankit-agent-ready'); ?>
                </label>
                <p class="description" id="rankagre-okf-publish-status">
                    <?php if ($enabled) : ?>
                        <?php echo esc_html__('Actif. Bundle accessible à :', 'rankit-agent-ready'); ?>
                        <a href="<?php echo esc_url($okf_url); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($okf_url); ?></a>
                        · <?php echo esc_html__('Cache disque :', 'rankit-agent-ready'); ?>
                        <?php echo rankagre_okf_cache_enabled() ? esc_html__('activé (rafraîchi à chaque publication)', 'rankit-agent-ready') : esc_html__('désactivé', 'rankit-agent-ready'); ?>
                    <?php else : ?>
                        <?php echo esc_html__('Désactivé. Le contenu n\'est pas exposé à /okf/.', 'rankit-agent-ready'); ?>
                    <?php endif; ?>
                </p>
            </td>
        </tr>
    </table>
    <?php rankagre_js_open(); ?>
    (function(){
        var t = document.getElementById('rankagre-okf-publish-toggle');
        var sp = document.getElementById('rankagre-okf-publish-spinner');
        var st = document.getElementById('rankagre-okf-publish-status');
        if(!t) return;
        var ajaxurl = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
        var nonce = <?php echo wp_json_encode(wp_create_nonce('rankagre_okf_publish')); ?>;
        var m = document.getElementById('rankagre-okf-metrics-toggle');
        if (m) {
            m.addEventListener('change', function(){
                var fd=new FormData();
                fd.append('action','rankagre_okf_toggle_publish');
                fd.append('_ajax_nonce',nonce);
                fd.append('field','metrics');
                fd.append('enabled', m.checked?'1':'0');
                fetch(ajaxurl,{method:'POST',credentials:'same-origin',body:fd})
                  .then(function(r){return r.json();})
                  .then(function(res){ if(!(res&&res.success)){ m.checked=!m.checked; } })
                  .catch(function(){ m.checked=!m.checked; });
            });
        }
        t.addEventListener('change', function(){
            sp.style.display='inline';
            var fd=new FormData();
            fd.append('action','rankagre_okf_toggle_publish');
            fd.append('_ajax_nonce',nonce);
            fd.append('enabled', t.checked?'1':'0');
            fetch(ajaxurl,{method:'POST',credentials:'same-origin',body:fd})
              .then(function(r){return r.json();})
              .then(function(res){
                sp.style.display='none';
                if(res&&res.success){ st.innerHTML=res.data.html; }
                else { t.checked=!t.checked; alert((res&&res.data)?res.data:<?php echo wp_json_encode(__('Erreur', 'rankit-agent-ready')); ?>); }
              }).catch(function(){ sp.style.display='none'; t.checked=!t.checked; });
        });
    })();
    <?php rankagre_js_close(); ?>
    <?php
}

/**
 * AJAX : (dé)active la publication /okf/.
 *
 * @return void
 */
function rankagre_okf_ajax_toggle_publish(): void
{
    check_ajax_referer('rankagre_okf_publish');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(__('Permissions insuffisantes.', 'rankit-agent-ready'), 403);
    }
    $enabled = isset($_POST['enabled']) && $_POST['enabled'] === '1';

    // Case séparée : statistiques des bots IA dans /okf/metrics/.
    if (isset($_POST['field']) && sanitize_key(wp_unslash($_POST['field'])) === 'metrics') {
        $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];
        $settings['okf_publish_metrics'] = $enabled ? 1 : 0;
        update_option('rankagre_settings', $settings);
        rankagre_okf_cache_flush();
        wp_send_json_success(['html' => '']);
    }

    $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : [];
    $settings['okf_publish'] = $enabled ? 1 : 0;
    update_option('rankagre_settings', $settings);

    // Régénère les rewrite rules pour que /okf/ réponde (ou cesse de répondre)
    // immédiatement, et vide le cache.
    if (function_exists('flush_rewrite_rules')) {
        // Réenregistre nos règles avant le flush.
        if ($enabled) {
            add_rewrite_rule('^okf/?$', 'index.php?rankagre_okf_route=index', 'top');
            add_rewrite_rule('^okf/(.+?)/?$', 'index.php?rankagre_okf_route=$matches[1]', 'top');
        }
        flush_rewrite_rules(false);
    }
    rankagre_okf_cache_flush();

    /* v1.0.0-rc33 : invalide le cache du llms.txt RACINE, qui annonce
       désormais /okf/ conditionnellement — sinon l'annonce n'apparaîtrait
       (ou ne disparaîtrait) qu'à l'expiration du transient. */
    if (function_exists('home_url')) {
        delete_transient('rankagre_llms_txt_' . md5(home_url()));
    }

    $okf_url = home_url('/okf/');
    if ($enabled) {
        $html = sprintf(
            /* translators: %s: URL /okf/ */
            esc_html__('Actif. Bundle accessible à : %s', 'rankit-agent-ready'),
            '<a href="' . esc_url($okf_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($okf_url) . '</a>'
        );
    } else {
        $html = esc_html__('Désactivé. Le contenu n\'est pas exposé à /okf/.', 'rankit-agent-ready');
    }
    wp_send_json_success(['html' => $html]);
}
add_action('wp_ajax_rankagre_okf_toggle_publish', __NAMESPACE__ . '\\rankagre_okf_ajax_toggle_publish');

/**
 * Graphe de connaissance autonome (viz.html) : montre comment les contenus
 * se lient entre eux, dans un seul fichier HTML sans dépendance externe.
 *
 * Fait mieux que les générateurs navigateur : les liens sont extraits de la
 * table de réécriture (liens INTERNES réels entre contenus), pas devinés.
 *
 * @return string
 */
function rankagre_okf_viz_print(): void
{
    $posts = rankagre_okf_collect_content('all');
    $built = rankagre_okf_build_url_map($posts);

    // Construire les nœuds et arêtes depuis les liens internes réels.
    $nodes = [];
    $id_by_path = [];
    foreach ($posts as $i => $post) {
        $path = $built['paths'][$post->ID] ?? null;
        if ($path === null) {
            continue;
        }
        $id_by_path[$path] = $i;
        $nodes[] = [
            'id'    => $i,
            'label' => get_the_title($post),
            'url'   => $path,
        ];
    }

    $edges = [];
    foreach ($posts as $i => $post) {
        if (function_exists(__NAMESPACE__ . '\\content_to_markdown')) {
            try {
                $md = content_to_markdown(apply_filters('the_content', $post->post_content)); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
            } catch (\Throwable $e) {
                continue;
            }
            $rewritten = rankagre_okf_rewrite_internal_links($md, $built['map']);
            if (preg_match_all('~\]\((/content/[^)\s#]+\.md)~', $rewritten, $mm)) {
                foreach (array_unique($mm[1]) as $target) {
                    if (isset($id_by_path[$target]) && $id_by_path[$target] !== $i) {
                        $edges[] = ['from' => $i, 'to' => $id_by_path[$target]];
                    }
                }
            }
        }
    }

    // Données injectées dans un script : < > & ' " encodés (pas de fermeture de balise possible).
    $data = wp_json_encode(['nodes' => $nodes, 'edges' => $edges], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    /* Page autonome : CSS et JS sont des fichiers du plugin, chargés via
       l'API WordPress (wp_register_* + wp_print_*), les données passent par
       wp_add_inline_script(). Rien n'est écrit sur disque. */
    $base_url = plugins_url('assets/', RANKAGRE_PLUGIN_FILE);
    wp_register_style('rankagre-okf-viz', $base_url . 'css/okf-viz.css', [], RANKAGRE_VERSION);
    wp_register_script('rankagre-okf-viz', $base_url . 'js/okf-viz.js', [], RANKAGRE_VERSION, true);
    wp_add_inline_script('rankagre-okf-viz', 'window.rankagreOkfGraph = ' . $data . ';', 'before');

    status_header(200);
    nocache_headers();
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex', false);
    if (function_exists(__NAMESPACE__ . '\\rankagre_signature_header')) {
        rankagre_signature_header();
    }
    $site = get_bloginfo('name');
    ?><!DOCTYPE html><html lang="<?php echo esc_attr(get_bloginfo('language')); ?>"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html($site . ' — Knowledge Graph'); ?></title>
<?php wp_print_styles(['rankagre-okf-viz']); ?>
</head><body>
<div id="h"><?php echo esc_html($site . ' — ' . __('Graphe de connaissance', 'rankit-agent-ready') . ' · ' . count($nodes) . ' ' . __('contenus', 'rankit-agent-ready') . ', ' . count($edges) . ' ' . __('liens', 'rankit-agent-ready')); ?></div>
<canvas id="c"></canvas>
<?php wp_print_scripts(['rankagre-okf-viz']); ?>
</body></html><?php
}
