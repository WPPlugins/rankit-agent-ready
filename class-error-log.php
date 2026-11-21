<?php
/**
 * Rankit Agent Ready — Journal d'erreurs intégré
 * ===========================================
 *
 * Journal d'erreurs visible dans l'admin WordPress, SANS aucune configuration
 * (pas de WP_DEBUG, pas de FTP, pas de wp-config.php). Pensé pour les
 * utilisateurs non techniques : invisible tant que tout va bien, une notice
 * admin repliable apparaît dès qu'une erreur du plugin est enregistrée.
 *
 * Trois sources alimentent le journal :
 *  1. Les blocs try/catch du plugin (via rankagre_log_error()) — erreurs
 *     rattrapées : échec de conversion Markdown, vendor manquant, etc.
 *  2. Un register_shutdown_function qui capte les erreurs PHP FATALES
 *     (Class not found, memory exhausted, parse error…) dont le fichier
 *     appartient au plugin. Un fatal tue le process PHP, aucun try/catch ne
 *     peut le rattraper — le shutdown handler est le seul filet possible.
 *     C'est exactement le scénario du bug « 500 quand un bot IA visite le
 *     site » (vendor_prefixed incomplet → Class not found à l'instanciation
 *     du convertisseur) : sans ce journal, l'utilisateur voyait un 500
 *     inexpliqué ; avec, la cause exacte s'affiche dans son admin.
 *  3. Le self-check à l'activation (vérifie que le convertisseur est
 *     instanciable — voir rankit-agent-ready.php).
 *
 * Conception :
 *  - Option 'rankagre_error_log' (autoload=no : lue uniquement dans l'admin)
 *  - Déduplication par signature (contexte+message+fichier+ligne) avec
 *    compteur d'occurrences : un bug qui frappe à chaque requête bot
 *    (des centaines/jour) n'occupe qu'UNE entrée dont le compteur monte,
 *    au lieu de saturer la base.
 *  - Cap à 20 signatures distinctes (ring : la plus ancienne saute).
 *  - Aucune donnée personnelle : ni IP, ni cookie, ni contenu de requête.
 *    Seuls le User-Agent (utile pour reproduire les bugs déclenchés par
 *    des bots) et l'URI relative sont conservés, tronqués.
 *  - Purge via bouton dans la notice (nonce + capability manage_options).
 *
 * @package RankitAgentReady
 * @since   1.0.0-rc21
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) {
    exit;
}

/** Clé de l'option WordPress stockant le journal. */
const RANKAGRE_ERROR_LOG_OPTION = 'rankagre_error_log';

/** Nombre maximal de signatures d'erreurs distinctes conservées. */
const RANKAGRE_ERROR_LOG_MAX = 20;

/**
 * Enregistre une erreur dans le journal du plugin.
 *
 * Déduplication par signature : si la même erreur (même contexte, message,
 * fichier, ligne) est déjà présente, seul son compteur et last_seen sont
 * mis à jour. Sinon une nouvelle entrée est créée, en évinçant la plus
 * ancienne si le cap est atteint.
 *
 * Volontairement défensive : ne lève jamais d'exception (un logger qui
 * plante aggraverait le problème qu'il documente).
 *
 * @param string $context Domaine fonctionnel ('markdown', 'observatoire',
 *                        'analytics', 'fatal', 'activation'…).
 * @param string $message Message d'erreur lisible.
 * @param string $file    Fichier source (chemin complet accepté, raccourci
 *                        au stockage).
 * @param int    $line    Ligne source.
 * @return void
 */
function rankagre_log_error(string $context, string $message, string $file = '', int $line = 0, string $level = 'error'): void
{
    /* v1.0.0-rc29 : niveau 'error' (défaut) ou 'info'. Les entrées 'info'
       tracent des ACTIONS RÉUSSIES (ex. restauration manuelle du .htaccess) :
       elles restent consultables dans le tableau mais ne déclenchent PAS la
       notice rouge ni le compteur d'erreurs. Cas terrain : un utilisateur
       cliquait « Restaurer », l'opération réussissait, et l'admin affichait
       « Rankit Agent Ready a rencontré des erreurs » — message inverse de la
       réalité. */
    $level = ($level === 'info') ? 'info' : 'error';
    try {
        $log = get_option(RANKAGRE_ERROR_LOG_OPTION, []);
        if (!is_array($log)) {
            $log = [];
        }

        // Chemin relatif au dossier des plugins : lisible et sans exposer
        // l'arborescence serveur complète dans l'admin.
        if ($file !== '') {
            $plugins_root = wp_normalize_path(dirname(plugin_dir_path(RANKAGRE_PLUGIN_FILE)));
            $file = ltrim(str_replace($plugins_root, '', wp_normalize_path($file)), '/');
        }

        $message = mb_substr(sanitize_text_field($message), 0, 1000);
        $context = mb_substr(sanitize_text_field($context), 0, 40);

        // Le User-Agent aide à reproduire les bugs déclenchés par des bots
        // (le cas d'école : erreur uniquement quand GPTBot/ClaudeBot visite).
        $ua  = isset($_SERVER['HTTP_USER_AGENT'])
            ? mb_substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])), 0, 120)
            : '';
        $uri = isset($_SERVER['REQUEST_URI'])
            ? mb_substr(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])), 0, 160)
            : '';

        $sig = md5($context . '|' . $message . '|' . $file . '|' . $line . '|' . $level);

        if (isset($log[$sig])) {
            $log[$sig]['count']     = (int) $log[$sig]['count'] + 1;
            $log[$sig]['last_seen'] = time();
            $log[$sig]['last_ua']   = $ua;
            $log[$sig]['last_uri']  = $uri;
        } else {
            if (count($log) >= RANKAGRE_ERROR_LOG_MAX) {
                // Éviction de la signature la plus anciennement vue.
                uasort($log, static function ($a, $b) {
                    return ($a['last_seen'] ?? 0) <=> ($b['last_seen'] ?? 0);
                });
                array_shift($log);
            }
            $log[$sig] = [
                'level'      => $level,
                'context'    => $context,
                'message'    => $message,
                'file'       => $file,
                'line'       => $line,
                'count'      => 1,
                'first_seen' => time(),
                'last_seen'  => time(),
                'last_ua'    => $ua,
                'last_uri'   => $uri,
            ];
        }

        update_option(RANKAGRE_ERROR_LOG_OPTION, $log, false);
    } catch (\Throwable $e) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Un logger ne doit jamais propager sa propre panne.
        // Silence volontaire : voir docblock.
    }
}

/**
 * Filet de sécurité : capte les erreurs PHP fatales issues des fichiers du
 * plugin et les enregistre dans le journal.
 *
 * Un fatal (Class not found, memory exhausted, parse error d'un fichier
 * inclus…) termine le process : aucun try/catch ne peut le rattraper. Le
 * shutdown handler s'exécute APRÈS le fatal, alors que WordPress (et donc
 * update_option) est encore utilisable — technique éprouvée par le fatal
 * handler natif de WordPress (wp_fatal_error_handler) et Query Monitor.
 *
 * Filtrage strict : seules les erreurs dont le fichier contient le dossier
 * de CE plugin sont journalisées. Les fatals du thème ou d'autres plugins
 * ne nous regardent pas.
 *
 * @return void
 */
function rankagre_register_fatal_catcher(): void
{
    register_shutdown_function(static function (): void {
        $err = error_get_last();
        if ($err === null) {
            return;
        }
        // Types fatals uniquement (les warnings/notices ne terminent pas le process).
        $fatal_types = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_RECOVERABLE_ERROR;
        if (!((int) $err['type'] & $fatal_types)) {
            return;
        }
        // Uniquement les fatals de NOS fichiers.
        $plugin_dir = basename(__DIR__); // 'rankit-agent-ready'
        if (strpos((string) $err['file'], DIRECTORY_SEPARATOR . $plugin_dir . DIRECTORY_SEPARATOR) === false) {
            return;
        }
        rankagre_log_error('fatal', (string) $err['message'], (string) $err['file'], (int) $err['line']);
    });
}

/**
 * Notice admin : n'apparaît QUE si le journal contient des erreurs, et
 * uniquement pour les utilisateurs pouvant agir (manage_options).
 *
 * Repliable (details/summary natif, zéro JS) : une ligne d'alerte compacte,
 * le détail technique au clic. Chaque entrée montre le contexte, le message,
 * fichier:ligne, le nombre d'occurrences, la date de dernière survenue et le
 * dernier User-Agent déclencheur.
 *
 * @return void
 */
function rankagre_render_error_log_notice(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    $log = get_option(RANKAGRE_ERROR_LOG_OPTION, []);
    if (!is_array($log) || $log === []) {
        return;
    }

    /* v1.0.0-rc29 : la notice rouge n'apparaît que s'il existe au moins une
       VRAIE erreur. Les entrées 'info' (actions réussies) sont affichées
       dans le tableau — grisées — mais ne déclenchent ni la notice ni le
       compteur. Un journal ne contenant que des infos reste silencieux. */
    $error_entries = array_filter($log, static function ($entry) {
        return ($entry['level'] ?? 'error') !== 'info';
    });
    if ($error_entries === []) {
        return;
    }

    // Tri : erreur la plus récente en tête.
    uasort($log, static function ($a, $b) {
        return ($b['last_seen'] ?? 0) <=> ($a['last_seen'] ?? 0);
    });

    $total_events = 0;
    foreach ($error_entries as $entry) {
        $total_events += (int) ($entry['count'] ?? 1);
    }

    $clear_url = wp_nonce_url(
        admin_url('admin-post.php?action=rankagre_clear_error_log'),
        'rankagre_clear_error_log'
    );
    ?>
    <div class="notice notice-error">
        <p>
            <strong><?php echo esc_html__('Rankit Agent Ready a rencontré des erreurs.', 'rankit-agent-ready'); ?></strong>
            <?php
            echo esc_html(sprintf(
                /* translators: 1: nombre de types d'erreurs distincts, 2: nombre total d'occurrences */
                __('%1$d erreur(s) distincte(s), %2$d occurrence(s) au total. Le site continue de fonctionner : le plugin bascule en mode dégradé sur les fonctions touchées.', 'rankit-agent-ready'),
                count($error_entries),
                $total_events
            ));
            ?>
        </p>
        <details style="margin: 0 0 10px;">
            <summary style="cursor:pointer;">
                <?php echo esc_html__('Afficher le détail technique (à transmettre au support)', 'rankit-agent-ready'); ?>
            </summary>
            <table class="widefat striped" style="margin-top:8px; max-width: 100%;">
                <thead>
                    <tr>
                        <th><?php echo esc_html__('Contexte', 'rankit-agent-ready'); ?></th>
                        <th><?php echo esc_html__('Message', 'rankit-agent-ready'); ?></th>
                        <th><?php echo esc_html__('Fichier:ligne', 'rankit-agent-ready'); ?></th>
                        <th><?php echo esc_html__('Occurrences', 'rankit-agent-ready'); ?></th>
                        <th><?php echo esc_html__('Dernière fois', 'rankit-agent-ready'); ?></th>
                        <th><?php echo esc_html__('Dernier User-Agent', 'rankit-agent-ready'); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($log as $entry) :
                    $is_info = (($entry['level'] ?? 'error') === 'info');
                ?>
                    <tr<?php echo $is_info ? ' style="opacity:.6"' : ''; ?>>
                        <td>
                            <code><?php echo esc_html($entry['context'] ?? ''); ?></code>
                            <?php if ($is_info) : ?>
                                <br><small><?php echo esc_html__('(info)', 'rankit-agent-ready'); ?></small>
                            <?php endif; ?>
                        </td>
                        <td><?php echo esc_html($entry['message'] ?? ''); ?></td>
                        <td><code><?php echo esc_html(($entry['file'] ?? '') . ':' . (int) ($entry['line'] ?? 0)); ?></code></td>
                        <td><?php echo esc_html((string) (int) ($entry['count'] ?? 1)); ?></td>
                        <td>
                            <?php
                            $last = (int) ($entry['last_seen'] ?? 0);
                            echo esc_html($last > 0
                                ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $last)
                                : '—');
                            ?>
                        </td>
                        <td style="max-width:220px; overflow-wrap:anywhere;">
                            <small><?php echo esc_html($entry['last_ua'] ?? ''); ?></small>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </details>
        <p>
            <a class="button" href="<?php echo esc_url($clear_url); ?>">
                <?php echo esc_html__('Vider le journal d\'erreurs', 'rankit-agent-ready'); ?>
            </a>
            <?php
            /* v1.0.0-rc23 : bouton de restauration manuelle du .htaccess.
               Affiché uniquement si (a) une erreur de contexte 'htaccess'
               figure au journal ET (b) une sauvegarde existe. Pensé pour les
               utilisateurs non techniques : un clic remplace l'édition
               manuelle du fichier via FTP/cPanel. */
            $has_htaccess_error = false;
            foreach ($log as $entry) {
                if (($entry['context'] ?? '') === 'htaccess') {
                    $has_htaccess_error = true;
                    break;
                }
            }
            $backups = function_exists(__NAMESPACE__ . '\\rankagre_htaccess_list_backups')
                ? rankagre_htaccess_list_backups()
                : [];
            if ($has_htaccess_error && $backups !== []) :
                $restore_url = wp_nonce_url(
                    admin_url('admin-post.php?action=rankagre_restore_htaccess'),
                    'rankagre_restore_htaccess'
                );
                // Horodatage lisible extrait du nom (…backup-Ymd-His-xxxx).
                $stamp_label = '';
                if (preg_match('/backup-(\d{8})-(\d{6})/', basename($backups[0]), $m)) {
                    $ts = gmmktime(
                        (int) substr($m[2], 0, 2), (int) substr($m[2], 2, 2), (int) substr($m[2], 4, 2),
                        (int) substr($m[1], 4, 2), (int) substr($m[1], 6, 2), (int) substr($m[1], 0, 4)
                    );
                    $stamp_label = wp_date(get_option('date_format') . ' ' . get_option('time_format'), $ts);
                }
                ?>
                <a class="button button-primary" href="<?php echo esc_url($restore_url); ?>"
                   data-rankagre-confirm="<?php echo esc_attr(__('Remplacer le .htaccess actuel par la sauvegarde ? L\'état actuel sera lui-même sauvegardé avant.', 'rankit-agent-ready')); ?>">
                    <?php
                    echo esc_html(
                        $stamp_label !== ''
                            /* translators: %s: date/heure de la sauvegarde */
                            ? sprintf(__('Restaurer le .htaccess (sauvegarde du %s)', 'rankit-agent-ready'), $stamp_label)
                            : __('Restaurer le .htaccess depuis la sauvegarde', 'rankit-agent-ready')
                    );
                    ?>
                </a>
            <?php endif; ?>
        </p>
    </div>
    <?php
}

/**
 * Handler admin-post : vide le journal (nonce + capability), puis redirige
 * vers la page d'origine.
 *
 * @return void
 */
function rankagre_handle_clear_error_log(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Permissions insuffisantes.', 'rankit-agent-ready'));
    }
    check_admin_referer('rankagre_clear_error_log');
    delete_option(RANKAGRE_ERROR_LOG_OPTION);
    wp_safe_redirect(wp_get_referer() ?: admin_url());
    exit;
}

/**
 * Handler admin-post : restauration manuelle du .htaccess depuis la
 * sauvegarde la plus récente (bouton de la notice).
 *
 * v1.0.0-rc23. Sécurité : capability manage_options + nonce ; le handler ne
 * prend AUCUN paramètre de chemin (restaure toujours la sauvegarde la plus
 * récente, déterminée côté serveur) — aucune surface d'injection de chemin.
 * L'état courant est lui-même sauvegardé avant restauration : l'opération
 * est réversible dans les deux sens.
 *
 * @return void
 */
function rankagre_handle_restore_htaccess(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Permissions insuffisantes.', 'rankit-agent-ready'));
    }
    check_admin_referer('rankagre_restore_htaccess');

    $ok = false;
    if (function_exists(__NAMESPACE__ . '\\rankagre_htaccess_backup')
        && function_exists(__NAMESPACE__ . '\\rankagre_htaccess_list_backups')
        && function_exists(__NAMESPACE__ . '\\safe_read_file')
        && function_exists(__NAMESPACE__ . '\\fs_write')) {
        /* Ordre important : on mémorise d'abord la cible (= la sauvegarde la
           plus récente AVANT notre passage), PUIS on sauvegarde l'état
           courant (filet de réversibilité), PUIS on restaure la cible.
           La rotation (3 conservées) supprime toujours la plus ancienne :
           la cible mémorisée ne peut pas être évincée par notre propre
           sauvegarde-filet. */
        $backups = rankagre_htaccess_list_backups();
        $target  = $backups[0] ?? null;
        if ($target !== null) {
            rankagre_htaccess_backup();
            $content = safe_read_file($target);
            if ($content !== null && $content !== '') {
                $ok = fs_write(rankagre_root_path('.htaccess'), $content) !== false;
            }
        }
    }

    rankagre_log_error(
        'htaccess',
        $ok
            ? __('Restauration manuelle du .htaccess effectuée depuis la sauvegarde (bouton admin).', 'rankit-agent-ready')
            : __('Restauration manuelle du .htaccess demandée mais ÉCHOUÉE (sauvegarde absente ou fichier non modifiable).', 'rankit-agent-ready'),
        __FILE__,
        __LINE__,
        $ok ? 'info' : 'error' // v1.0.0-rc29 : une action réussie ne peint pas l'admin en rouge
    );

    wp_safe_redirect(wp_get_referer() ?: admin_url());
    exit;
}

// Enregistrements. Le fatal catcher est branché immédiatement (au chargement
// de ce fichier) pour couvrir aussi les fatals survenant tôt dans la requête.
rankagre_register_fatal_catcher();
add_action('admin_notices', __NAMESPACE__ . '\\rankagre_render_error_log_notice');
add_action('admin_post_rankagre_clear_error_log', __NAMESPACE__ . '\\rankagre_handle_clear_error_log');
add_action('admin_post_rankagre_restore_htaccess', __NAMESPACE__ . '\\rankagre_handle_restore_htaccess');
