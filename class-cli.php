<?php
/**
 * ============================================================================
 *  MARKDOWN FOR AGENTS : WP-CLI COMMANDS
 * ============================================================================
 *
 * Expose les fonctionnalités principales du plugin via WP-CLI pour permettre
 * aux développeurs et aux administrateurs systèmes d'automatiser la gestion
 * du plugin sans passer par l'interface admin.
 *
 * Commandes disponibles :
 *  wp rankagre status        Affiche l'état général du plugin (versions, options actives)
 *  wp rankagre regenerate    Régénère les fichiers .md de tous les articles publiés
 *  wp rankagre test <url>    Teste la négociation de contenu sur une URL donnée
 *  wp rankagre stats         Affiche les stats analytics IA (si activées)
 *  wp rankagre export        Exporte les réglages en JSON sur stdout
 *  wp rankagre clean         Supprime tous les fichiers .md générés
 *
 * Exemples d'usage :
 *  wp rankagre status
 *  wp rankagre regenerate --batch-size=20 --dry-run
 *  wp rankagre test https://exemple.com/mon-article
 *  wp rankagre stats --days=7 --format=json
 *  wp rankagre export > backup-2026-04-29.json
 *  wp rankagre clean --yes
 *
 * @package RankitAgentReady
 * @since 2.15.0
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) exit;

// Ne charge la classe que si WP-CLI est actif
if (!defined('WP_CLI') || !\WP_CLI) {
    return;
}

/**
 * Rankit Agent Ready : commandes WP-CLI.
 */
class RANKAGRE_CLI_Command
{
    /**
     * Affiche l'état général du plugin (versions, options actives, table analytics).
     *
     * ## EXAMPLES
     *
     *     wp rankagre status
     *     wp rankagre status --format=json
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Format de sortie. Défaut : table.
     * ---
     * options:
     *   - table
     *   - json
     *   - yaml
     * ---
     */
    public function status($args, $assoc_args): void
    {
        $format = $assoc_args['format'] ?? 'table';
        $settings = get_plugin_settings();

        global $wpdb;
        /* v0.9.999 — Utilisation du helper get_post_hits_table() qui valide
           strictement la grammaire de $wpdb->prefix (défense en profondeur). */
        $analytics_table = get_post_hits_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own statistics table; the table name goes through the %i identifier placeholder.
        $analytics_rows = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $analytics_table));

        // Compter les .md générés
        $upload_dir = wp_upload_dir();
        $md_count = 0;
        if (function_exists(__NAMESPACE__ . '\\count_generated_md')) {
            $md_count = count_generated_md();
        }

        // Total articles publiés
        $total_published = (int) wp_count_posts('post')->publish + (int) wp_count_posts('page')->publish;

        $rows = [
            ['Plugin version', defined('RANKAGRE_VERSION') ? RANKAGRE_VERSION : 'unknown'],
            ['WordPress version', get_bloginfo('version')],
            ['PHP version', PHP_VERSION],
            ['Site URL', home_url('/')],
            ['Detection User-Agent', $settings['detect_by_user_agent'] ? '✓ active' : '✗ inactive'],
            ['Static generation', $settings['static_generation'] ? '✓ active' : '✗ inactive'],
            ['Robots.txt enrichment', $settings['extend_robots_txt'] ? '✓ active' : '✗ inactive'],
            ['Markdown feed', $settings['markdown_feed_enabled'] ?? 1 ? '✓ active' : '✗ inactive'],
            ['llms.txt', $settings['llms_txt_enabled'] ?? 1 ? '✓ active' : '✗ inactive'],
            ['Index .md indexable', empty($settings['index_md_files']) ? '✗ blocked (recommended)' : '✓ allowed'],
            ['Analytics enabled', !empty($settings['analytics_enabled']) ? '✓ active' : '✗ inactive'],
            ['Analytics rows logged', (string) $analytics_rows],
            ['Total published posts/pages', (string) $total_published],
            ['Generated .md files', (string) $md_count],
        ];

        $items = array_map(function ($row) {
            return ['key' => $row[0], 'value' => $row[1]];
        }, $rows);

        \WP_CLI\Utils\format_items($format, $items, ['key', 'value']);
    }

    /**
     * Régénère les fichiers .md de tous les articles publiés.
     *
     * ## OPTIONS
     *
     * [--batch-size=<size>]
     * : Nombre d'articles traités par batch. Défaut : 10.
     *
     * [--post-type=<type>]
     * : Type de post à régénérer. Peut être passé plusieurs fois.
     * ---
     * default: post,page
     * ---
     *
     * [--dry-run]
     * : Affiche ce qui serait fait sans rien écrire sur disque.
     *
     * ## EXAMPLES
     *
     *     wp rankagre regenerate
     *     wp rankagre regenerate --batch-size=20
     *     wp rankagre regenerate --post-type=post --dry-run
     *
     */
    public function regenerate($args, $assoc_args): void
    {
        $batch_size = (int) ($assoc_args['batch-size'] ?? 10);
        if ($batch_size < 1 || $batch_size > 100) {
            \WP_CLI::error('--batch-size must be between 1 and 100');
        }
        $post_types = explode(',', $assoc_args['post-type'] ?? 'post,page');
        $post_types = array_map('trim', $post_types);
        $dry_run = isset($assoc_args['dry-run']);

        if (!function_exists(__NAMESPACE__ . '\\generate_md_for_post')) {
            \WP_CLI::error('generate_md_for_post() not available. Plugin may not be loaded correctly.');
        }

        $query = new \WP_Query([
            'post_type' => $post_types,
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'no_found_rows' => true,
        ]);
        $post_ids = $query->posts;
        $total = count($post_ids);

        if ($total === 0) {
            \WP_CLI::warning('No posts found to regenerate.');
            return;
        }

        \WP_CLI::log(sprintf(
            '%s %d posts (post types: %s, batch size: %d)',
            $dry_run ? 'DRY RUN: would regenerate' : 'Regenerating',
            $total,
            implode(', ', $post_types),
            $batch_size
        ));

        $progress = \WP_CLI\Utils\make_progress_bar('Regenerating', $total);
        $success = 0;
        $errors = 0;

        $batches = array_chunk($post_ids, $batch_size);
        foreach ($batches as $batch) {
            foreach ($batch as $post_id) {
                if ($dry_run) {
                    $success++;
                } else {
                    $result = generate_md_for_post($post_id);
                    if ($result) {
                        $success++;
                    } else {
                        $errors++;
                    }
                }
                $progress->tick();
            }
            // Petite pause entre batches pour ne pas saturer le serveur
            if (!$dry_run && count($batches) > 1) {
                usleep(50000); // 50ms
            }
        }
        $progress->finish();

        if ($errors > 0) {
            \WP_CLI::warning(sprintf('%d posts processed (%d errors)', $success, $errors));
        } else {
            \WP_CLI::success(sprintf('%d posts regenerated successfully', $success));
        }
    }

    /**
     * Teste la négociation de contenu sur une URL.
     * Effectue 4 requêtes : Mozilla (HTML attendu), ClaudeBot (Markdown attendu),
     * Accept text/markdown, et URL .md directe.
     *
     * ## OPTIONS
     *
     * <url>
     * : URL à tester (ex: https://exemple.com/mon-article).
     *
     * [--format=<format>]
     * : Format de sortie. Défaut : table.
     * ---
     * options:
     *   - table
     *   - json
     * ---
     *
     * ## EXAMPLES
     *
     *     wp rankagre test https://exemple.com/
     *     wp rankagre test https://exemple.com/mon-article --format=json
     *
     */
    public function test($args, $assoc_args): void
    {
        if (empty($args[0])) {
            \WP_CLI::error('URL argument is required. Example: wp rankagre test https://exemple.com/');
        }
        $url = (string) $args[0];
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            \WP_CLI::error('Invalid URL: ' . $url);
        }
        $format = $assoc_args['format'] ?? 'table';

        \WP_CLI::log("Testing content negotiation on: $url");
        \WP_CLI::log('');

        $tests = [
            ['name' => '1. Human visitor', 'ua' => 'Mozilla/5.0', 'accept' => 'text/html', 'expected' => 'text/html'],
            ['name' => '2. ClaudeBot',     'ua' => 'ClaudeBot/1.0', 'accept' => '*/*', 'expected' => 'text/plain'], // v1.0.0-rc28 : forçage UA servi en text/plain (compat pipelines de fetch stricts, cf. send_markdown_headers)
            ['name' => '3. Accept text/markdown', 'ua' => 'Mozilla/5.0', 'accept' => 'text/markdown', 'expected' => 'text/markdown'],
            ['name' => '4. Direct .md URL', 'ua' => 'Mozilla/5.0', 'accept' => '*/*', 'url_suffix' => '.md', 'expected' => 'text/markdown'],
        ];

        $results = [];
        foreach ($tests as $test) {
            $test_url = $url;
            if (!empty($test['url_suffix'])) {
                $test_url = rtrim($url, '/') . $test['url_suffix'];
            }
            $response = wp_remote_head($test_url, [
                'timeout' => 10,
                'redirection' => 0,
                'headers' => [
                    'User-Agent' => $test['ua'],
                    'Accept' => $test['accept'],
                ],
                'sslverify' => true,
            ]);

            if (is_wp_error($response)) {
                $results[] = [
                    'test' => $test['name'],
                    'status' => 'ERROR',
                    'content_type' => $response->get_error_message(),
                    'expected' => $test['expected'],
                    'pass' => '✗',
                ];
                continue;
            }

            $status = wp_remote_retrieve_response_code($response);
            $content_type = wp_remote_retrieve_header($response, 'content-type');
            $pass = (strpos($content_type, $test['expected']) !== false) ? '✓' : '✗';

            $results[] = [
                'test' => $test['name'],
                'status' => (string) $status,
                'content_type' => substr($content_type, 0, 60),
                'expected' => $test['expected'],
                'pass' => $pass,
            ];
        }

        \WP_CLI\Utils\format_items($format, $results, ['test', 'status', 'content_type', 'expected', 'pass']);

        $passed = count(array_filter($results, fn($r) => $r['pass'] === '✓'));
        $total = count($results);
        if ($passed === $total) {
            \WP_CLI::success("All $total tests passed.");
        } else {
            \WP_CLI::warning("$passed / $total tests passed.");
        }
    }

    /**
     * Affiche les statistiques d'analytics IA.
     *
     * ## OPTIONS
     *
     * [--days=<days>]
     * : Nombre de jours à inclure. Défaut : 30.
     *
     * [--format=<format>]
     * : Format de sortie.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     *   - csv
     *   - yaml
     * ---
     *
     * ## EXAMPLES
     *
     *     wp rankagre stats
     *     wp rankagre stats --days=7
     *     wp rankagre stats --days=90 --format=json
     *
     */
    public function stats($args, $assoc_args): void
    {
        if (!function_exists(__NAMESPACE__ . '\\get_analytics_data')) {
            \WP_CLI::error('Analytics module not available. Make sure class-analytics.php is loaded.');
        }

        $settings = get_plugin_settings();
        if (empty($settings['analytics_enabled'])) {
            \WP_CLI::warning('Analytics tracking is not enabled. Enable it in Settings > Rankit Agent Ready > Configuration.');
            return;
        }

        $days = (int) ($assoc_args['days'] ?? 30);
        if ($days < 1 || $days > 365) {
            \WP_CLI::error('--days must be between 1 and 365');
        }
        $format = $assoc_args['format'] ?? 'table';

        $data = get_analytics_data($days);

        \WP_CLI::log(sprintf(
            'Analytics for the last %d day(s) | Total hits: %d | Distinct bots: %d | Posts touched: %d / %d (%s%%)',
            $days,
            $data['total'],
            count($data['by_bot']),
            $data['coverage']['covered'],
            $data['coverage']['total'],
            $data['coverage']['percent']
        ));
        \WP_CLI::log('');

        if (empty($data['by_bot'])) {
            \WP_CLI::log('No hits recorded in this period.');
            return;
        }

        \WP_CLI::log('Hits by bot:');
        $bot_rows = [];
        foreach ($data['by_bot'] as $bot => $count) {
            $bot_rows[] = ['bot' => $bot, 'hits' => $count];
        }
        \WP_CLI\Utils\format_items($format, $bot_rows, ['bot', 'hits']);

        if (!empty($data['top_posts'])) {
            \WP_CLI::log('');
            \WP_CLI::log('Top 10 posts:');
            $top_rows = array_map(function ($post) {
                return [
                    'post_id' => $post['post_id'],
                    'title' => substr($post['title'], 0, 50),
                    'hits' => $post['hits'],
                ];
            }, $data['top_posts']);
            \WP_CLI\Utils\format_items($format, $top_rows, ['post_id', 'title', 'hits']);
        }
    }

    /**
     * Exporte les réglages du plugin au format JSON sur stdout.
     * Le résultat peut être redirigé vers un fichier pour backup/migration.
     *
     * ## EXAMPLES
     *
     *     wp rankagre export > rankit-agent-ready-backup.json
     *     wp rankagre export | jq .settings
     *
     */
    public function export($args, $assoc_args): void
    {
        // Voir export_plugin_settings() dans class-settings.php pour la justification.
        // On veut exporter les valeurs runtime résolues, pas la BDD brute.
        $settings = function_exists(__NAMESPACE__ . '\\get_plugin_settings') ? get_plugin_settings() : (array) get_option(RANKAGRE_OPTION_KEY, []);
        if (!is_array($settings)) {
            $settings = [];
        }
        // Retire les clés legacy v0.5.x devenues inertes
        unset($settings['content_signal_search']);
        unset($settings['content_signal_ai_train']);

        $payload = [
            'meta' => [
                'plugin' => 'rankit-agent-ready',
                'plugin_version' => defined('RANKAGRE_VERSION') ? RANKAGRE_VERSION : 'unknown',
                'exported_at' => gmdate('c'),
                'source_site_url' => home_url('/'),
                'wp_version' => get_bloginfo('version'),
            ],
            'settings' => $settings,
        ];
        // Sortie brute (sans WP_CLI::log pour éviter le préfixe), redirigeable vers fichier
        echo wp_json_encode($payload, JSON_PRETTY_PRINT) . "\n";
    }

    /**
     * Supprime tous les fichiers .md générés par le plugin.
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Saute la confirmation interactive.
     *
     * ## EXAMPLES
     *
     *     wp rankagre clean
     *     wp rankagre clean --yes
     *
     */
    public function clean($args, $assoc_args): void
    {
        \WP_CLI::confirm('Are you sure you want to delete ALL generated .md files? This cannot be undone.', $assoc_args);

        if (!function_exists(__NAMESPACE__ . '\\clean_all_md')) {
            \WP_CLI::error('clean_all_md() not available. Plugin may not be loaded correctly.');
        }

        $count = clean_all_md();

        \WP_CLI::success(sprintf('%d .md file(s) deleted.', $count));
    }
}

\WP_CLI::add_command('rankagre', __NAMESPACE__ . '\\RANKAGRE_CLI_Command');
