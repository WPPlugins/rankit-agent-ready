<?php
/**
 * ============================================================================
 *  WP AGENT READY : NOTICE DE SOUTIEN FINANCIER (Stripe Payment Links)
 * ============================================================================
 *
 * Affiche un encart "post-action" dans le tableau de bord du plugin proposant
 * 3 paliers de soutien financier (5€ café / 15€ brunch / 30€ pizza) vers
 * Stripe Payment Links de Rankit.fr.
 *
 * Conformité guidelines WordPress.org :
 *  - Notice affichée UNIQUEMENT sur les pages admin du plugin (jamais sur
 *    Articles, Pages, Tableau de bord WP, autres plugins). Vérification stricte
 *    via get_current_screen()->id.
 *  - Dismissible : 2 niveaux ("Plus tard" → réapparaît à J+30 / "Ne plus
 *    afficher" → ne réapparaît jamais).
 *  - Pas de bloc de fonctionnalité derrière la notice (le plugin marche
 *    intégralement même sans cliquer).
 *  - Pas de tracking : aucun appel externe au chargement, aucun JS analytics,
 *    juste un lien classique <a href> vers Stripe (qui a sa propre privacy).
 *  - Pas de notice persistante : conditions cumulatives strictes avant
 *    affichage (14 jours d'usage + au moins 1 hit IA détecté).
 *
 * Architecture :
 *  - get_state() : lit l'état du dismiss (jamais affichée / postponed / done)
 *  - should_display() : vérifie les 3 conditions cumulatives
 *  - render() : génère le HTML (encart dans le dashboard du plugin)
 *  - handle_dismiss() : handler AJAX qui set l'option de dismiss
 *
 * Sécurité :
 *  - capability `manage_options` requise pour le handler AJAX
 *  - nonce dédié `rankagre_funding_dismiss`
 *  - tous les textes échappés (esc_html, esc_attr, esc_url)
 *  - URLs Stripe hardcodées dans le code (pas d'input utilisateur)
 *
 * @package RankitAgentReady
 * @since 0.9.121
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) exit;

/**
 * Délai minimum d'utilisation avant affichage de la notice (en secondes).
 * 14 jours = 14 × 86400 = 1209600 secondes.
 */
const RANKAGRE_FUNDING_MIN_AGE = 1209600;

/**
 * Délai de "snooze" quand l'utilisateur clique "Plus tard" (30 jours).
 */
const RANKAGRE_FUNDING_SNOOZE_DURATION = 2592000;

/**
 * URLs Stripe Payment Links de Rankit.fr.
 *
 * Hardcodées pour deux raisons :
 *  1. Sécurité : pas d'option en BDD qu'un attaquant pourrait modifier pour
 *     rediriger vers une URL pirate.
 *  2. Maintenance : si Rankit.fr change ses Payment Links, on bump le plugin
 *     et tout est synchro pour tous les utilisateurs en une release.
 *
 * v0.9.909 — Conformité WordPress.org : les URLs Stripe directes ont été
 * remplacées par des redirections vers la page de soutien neutre hébergée sur
 * wp-agent-ready.com/donate. Cette page intermédiaire propose ensuite les
 * mêmes options de soutien (Stripe Payment Links + GitHub Sponsors + autres).
 *
 * Raison du changement : les Plugin Guidelines WordPress.org interdisent
 * généralement les liens commerciaux directs vers des paiements depuis un
 * plugin gratuit, même pour des dons. La page intermédiaire /donate présente
 * les options sans pression et conserve l'utilisateur dans un contexte
 * informationnel, pas transactionnel direct.
 *
 * Format ancien (jusqu'à v0.9.908) : https://buy.stripe.com/{id}
 * Format v0.9.909+ : https://wp-agent-ready.com/donate#tier-{name}
 */
function get_funding_links(): array
{
    /* v0.9.909 : tous les liens pointent vers la page neutre /donate avec une
       ancre pour pré-sélectionner visuellement le tier sur la page de
       destination. Maintenance simplifiée : si Rankit.fr change ses options
       de paiement, seule la page /donate est modifiée, pas le plugin. */
    $donate_base = 'https://wp-agent-ready.com/donate';

    return [
        'coffee' => [
            'url'         => $donate_base . '#tier-coffee',
            'amount'      => '5 €',
            'emoji'       => '☕',
            'label'       => __('Un café', 'rankit-agent-ready'),
            'description' => __('Pour la caféine du week-end', 'rankit-agent-ready'),
        ],
        'brunch' => [
            'url'         => $donate_base . '#tier-brunch',
            'amount'      => '15 €',
            'emoji'       => '🥐',
            'label'       => __('Un brunch', 'rankit-agent-ready'),
            'description' => __('Pour réserver un vrai créneau dev', 'rankit-agent-ready'),
        ],
        'pizza' => [
            'url'         => $donate_base . '#tier-pizza',
            'amount'      => '30 €',
            'emoji'       => '🍕',
            'label'       => __('Une soirée pizza', 'rankit-agent-ready'),
            'description' => __('Pour financer plusieurs heures de dev', 'rankit-agent-ready'),
        ],
    ];
}

/**
 * Lit l'état actuel de la notice de soutien.
 *
 * Valeurs possibles de rankagre_funding_notice_state :
 *  - '' (string vide) : jamais interagi, peut être affichée
 *  - 'snoozed:{timestamp}' : "Plus tard" cliqué, ne pas afficher avant timestamp
 *  - 'dismissed' : "Ne plus afficher" cliqué, ne plus jamais afficher
 *  - 'thanked' : "J'ai déjà soutenu" cliqué, ne plus jamais afficher
 *
 * @return string État brut depuis l'option
 */
function get_funding_state(): string
{
    return (string) get_option('rankagre_funding_notice_state', '');
}

/**
 * Détermine si la notice doit être affichée pour la requête courante.
 *
 * Conditions cumulatives (toutes doivent être vraies) :
 *  1. L'utilisateur a la capability manage_options (sinon il ne peut rien faire
 *     de la notice de toute façon)
 *  2. Le plugin est installé depuis au moins 14 jours
 *  3. Au moins 1 hit IA a été détecté (preuve de valeur tangible)
 *  4. L'état du dismiss n'est ni 'dismissed' ni 'thanked'
 *  5. Si 'snoozed:X', le timestamp X doit être dépassé
 *  6. La requête est sur une page admin du plugin (get_current_screen()->id)
 *
 * @return bool Vrai si la notice doit être rendue
 */
function should_display_funding_notice(): bool
{
    // Condition 1 : capability
    if (!current_user_can('manage_options')) {
        return false;
    }

    // Condition 2 : âge minimum (14 jours)
    $installed_at = (int) get_option('rankagre_installed_at', 0);
    if ($installed_at === 0 || (time() - $installed_at) < RANKAGRE_FUNDING_MIN_AGE) {
        return false;
    }

    // Condition 3 : au moins 1 hit IA détecté
    if (!has_any_ai_hit()) {
        return false;
    }

    // Conditions 4 & 5 : état du dismiss
    $state = get_funding_state();
    if ($state === 'dismissed' || $state === 'thanked') {
        return false;
    }
    if (strpos($state, 'snoozed:') === 0) {
        $snooze_until = (int) substr($state, 8);
        if (time() < $snooze_until) {
            return false;
        }
    }

    // Condition 6 : on est sur une page admin du plugin
    if (!is_plugin_admin_screen()) {
        return false;
    }

    return true;
}

/**
 * Vérifie qu'au moins 1 hit IA a été enregistré dans la table analytics.
 *
 * Implémentation safe :
 *  - Si la table analytics n'existe pas (cas d'erreur), on retourne false.
 *  - On utilise LIMIT 1 pour éviter de scanner toute la table (perf).
 *  - Cache transient 1h pour ne pas requêter à chaque admin_init.
 *
 * @return bool Vrai si au moins 1 hit IA a été enregistré
 */
function has_any_ai_hit(): bool
{
    $cached = get_transient('rankagre_funding_has_hits');
    if ($cached !== false) {
        return $cached === '1';
    }

    global $wpdb;
    $has_hit = false;

    // Si la fonction analytics existe, on tente de lire la table.
    if (function_exists(__NAMESPACE__ . '\\get_post_hits_table')) {
        $table = get_post_hits_table();
        // Defense-in-depth : on vérifie que la table existe avant le SELECT
        // pour éviter une erreur SQL bruyante si l'analytics n'a jamais
        // été activée (cas edge).
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table or controlled query: no user input reaches the interpolated identifiers; caching/preparation do not apply (write, migration, cleanup, or table-name identifier).
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = %s AND table_name = %s",
            DB_NAME,
            $table
        ));
        if ((int) $exists > 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own statistics table; the table name goes through the %i identifier placeholder.
            $row = $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i LIMIT 1', $table));
            $has_hit = ($row !== null);
        }
    }

    // Cache 1h (assez court pour qu'un nouvel utilisateur voie la notice
    // rapidement après son 1er hit, assez long pour ne pas surcharger la BDD).
    set_transient('rankagre_funding_has_hits', $has_hit ? '1' : '0', HOUR_IN_SECONDS);

    return $has_hit;
}

/**
 * Détermine si la page admin courante appartient au plugin.
 *
 * On accepte tous les écrans dont l'ID commence par 'toplevel_page_rankit-agent-ready'
 * ou 'toplevel_page_rankit-agent-ready' (selon que le plugin soit dans Réglages ou
 * en menu top-level). Defense-in-depth : on rejette tout le reste, jamais
 * d'affichage sur Articles, Pages, Tableau de bord WP, autres plugins.
 *
 * @return bool Vrai si on est sur une page admin du plugin
 */
function is_plugin_admin_screen(): bool
{
    if (!function_exists('get_current_screen')) {
        return false;
    }
    $screen = get_current_screen();
    if (!$screen || !isset($screen->id)) {
        return false;
    }
    // Whitelist stricte de patterns connus pour les pages admin du plugin.
    // Toute page hors de ces patterns ne verra JAMAIS la notice.
    $allowed_patterns = [
        'toplevel_page_rankit-agent-ready',
        'toplevel_page_rankit-agent-ready',
        // Note : si tu ajoutes une sous-page admin au plugin, son screen->id
        // commence aussi par 'rankit-agent-ready_page_'. On le whiteliste aussi.
        'rankit-agent-ready_page_',
    ];
    foreach ($allowed_patterns as $pattern) {
        if (strpos($screen->id, $pattern) === 0) {
            return true;
        }
    }
    // rc41 : sous-pages quel que soit le titre du menu (nom ou langue).
    return (bool) preg_match('/_page_rankit-agent-ready(?:-[a-z0-9-]+)?$/', (string) $screen->id);
}

/**
 * Rend l'encart de soutien dans le HTML admin.
 *
 * Style cohérent avec le pattern rankagre-callout existant dans le plugin
 * (cf. rankit-agent-ready.php icon() helper + class-settings.php). Pas
 * intrusif : encart intégré au flux du dashboard, pas un bandeau jaune
 * WordPress qui crie spam.
 */
function render_funding_notice(): void
{
    if (!should_display_funding_notice()) {
        return;
    }
    $links = get_funding_links();
    $nonce = wp_create_nonce('rankagre_funding_dismiss');
    $ajax_url = admin_url('admin-ajax.php');
    ?>
    <div class="rankagre-funding-notice" id="rankagre-funding-notice" style="
        max-width: 760px;
        margin: 18px 0 24px;
        background: linear-gradient(135deg, #fef9f3 0%, #fef3e7 100%);
        border: 1px solid #f4d4a8;
        border-left: 4px solid #e0a458;
        border-radius: 6px;
        padding: 20px 24px;
        font-size: 14px;
        line-height: 1.6;
        color: #3d2817;
        box-shadow: 0 1px 3px rgba(0,0,0,0.05);
    ">
        <div style="display:flex;align-items:flex-start;gap:14px;margin-bottom:8px">
            <div style="font-size:32px;line-height:1;flex-shrink:0">☕</div>
            <div style="flex:1;min-width:0">
                <h3 style="margin:0 0 4px;font-size:17px;font-weight:600;color:#2d1d10">
                    <?php esc_html_e('Salut, c\'est Frédéric.', 'rankit-agent-ready'); ?>
                </h3>
                <p style="margin:0;color:#5a4632">
                    <?php esc_html_e('Je suis le développeur solo de Rankit Agent Ready. Pas de team, pas d\'investisseurs, pas d\'équipe marketing. Juste moi, du code, et beaucoup de café.', 'rankit-agent-ready'); ?>
                </p>
            </div>
        </div>

        <p style="margin:14px 0;color:#3d2817">
            <?php esc_html_e('Vous utilisez le plugin et les IA visitent votre site — top. Si ça vous a fait gagner du temps ou des citations, vous pouvez m\'offrir un café (ou plus 😉).', 'rankit-agent-ready'); ?>
        </p>

        <p style="margin:14px 0;color:#5a4632;font-size:13px;font-style:italic">
            <?php esc_html_e('Le plugin restera 100 % gratuit, sans pub, sans tracking, quoi qu\'il arrive. Votre soutien me permet juste de continuer à coder dessus le week-end.', 'rankit-agent-ready'); ?>
        </p>

        <!-- Les 3 paliers de soutien, côte à côte, responsive -->
        <div style="
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 12px;
            margin: 18px 0;
        ">
            <?php foreach ($links as $tier_key => $tier): ?>
                <a href="<?php echo esc_url($tier['url']); ?>"
                   target="_blank"
                   rel="noopener noreferrer"
                   class="rankagre-funding-tier"
                   data-tier="<?php echo esc_attr($tier_key); ?>"
                   style="
                       display: block;
                       background: #ffffff;
                       border: 1.5px solid #e8c896;
                       border-radius: 6px;
                       padding: 14px 16px;
                       text-decoration: none;
                       color: #2d1d10;
                       transition: transform 0.15s ease, box-shadow 0.15s ease, border-color 0.15s ease;
                       text-align: center;
                   ">
                    <div style="font-size:28px;line-height:1;margin-bottom:6px"><?php echo esc_html($tier['emoji']); /* emoji safe, hardcodé */ ?></div>
                    <div style="font-weight:600;font-size:15px;color:#2d1d10;margin-bottom:2px"><?php echo esc_html($tier['label']); ?></div>
                    <div style="font-size:18px;font-weight:700;color:#b8732e;margin:4px 0"><?php echo esc_html($tier['amount']); ?></div>
                    <div style="font-size:12px;color:#7a6450;line-height:1.4"><?php echo esc_html($tier['description']); ?></div>
                </a>
            <?php endforeach; ?>
        </div>

        <!-- Actions de dismiss -->
        <div style="
            display: flex;
            gap: 12px;
            margin-top: 14px;
            padding-top: 14px;
            border-top: 1px solid #f4d4a8;
            font-size: 13px;
        ">
            <button type="button"
                    class="rankagre-funding-action button-link"
                    data-action="snooze"
                    style="background:none;border:none;color:#7a6450;cursor:pointer;text-decoration:underline;padding:0;font-size:13px">
                <?php esc_html_e('Plus tard', 'rankit-agent-ready'); ?>
            </button>
            <button type="button"
                    class="rankagre-funding-action button-link"
                    data-action="thanked"
                    style="background:none;border:none;color:#7a6450;cursor:pointer;text-decoration:underline;padding:0;font-size:13px">
                <?php esc_html_e('J\'ai déjà soutenu, merci 💛', 'rankit-agent-ready'); ?>
            </button>
            <button type="button"
                    class="rankagre-funding-action button-link"
                    data-action="dismissed"
                    style="background:none;border:none;color:#a68870;cursor:pointer;text-decoration:underline;padding:0;font-size:13px;margin-left:auto">
                <?php esc_html_e('Ne plus afficher', 'rankit-agent-ready'); ?>
            </button>
        </div>
    </div>

    <?php rankagre_js_open(); ?>
    (function() {
        // Defense-in-depth : on whiteliste les actions côté JS (le serveur
        // revérifie aussi). 'snooze', 'thanked', 'dismissed'.
        var allowedActions = ['snooze', 'thanked', 'dismissed'];
        var ajaxUrl = <?php echo wp_json_encode($ajax_url); ?>;
        var nonce = <?php echo wp_json_encode($nonce); ?>;
        var notice = document.getElementById('rankagre-funding-notice');
        if (!notice) return;

        notice.querySelectorAll('.rankagre-funding-action').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var action = btn.getAttribute('data-action');
                if (allowedActions.indexOf(action) === -1) return;
                btn.disabled = true;

                var fd = new FormData();
                fd.append('action', 'rankagre_funding_dismiss');
                fd.append('_ajax_nonce', nonce);
                fd.append('dismiss_action', action);

                fetch(ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function(r) { return r.json(); })
                    .then(function(data) {
                        if (data && data.success) {
                            // Animation de fade-out simple, pas besoin de jQuery
                            notice.style.transition = 'opacity 0.3s ease';
                            notice.style.opacity = '0';
                            setTimeout(function() { notice.style.display = 'none'; }, 300);
                        } else {
                            btn.disabled = false;
                        }
                    })
                    .catch(function() { btn.disabled = false; });
            });
        });
    })();
    <?php rankagre_js_close(); ?>
    <?php
}

/**
 * Handler AJAX : enregistre l'action de dismiss demandée par l'utilisateur.
 *
 * Sécurité :
 *  - check_ajax_referer obligatoire avec le nonce rankagre_funding_dismiss
 *  - capability manage_options vérifiée explicitement
 *  - whitelist stricte des actions acceptées
 *  - aucun input utilisateur ne va en BDD (uniquement des constantes connues)
 */
function handle_funding_dismiss(): void
{
    // Vérification nonce (die si échec)
    check_ajax_referer('rankagre_funding_dismiss', '_ajax_nonce');

    // Vérification capability
    if (!current_user_can('manage_options')) {
        wp_send_json_error('forbidden', 403);
    }

    // Whitelist stricte des actions
    $action = isset($_POST['dismiss_action']) ? sanitize_key((string) wp_unslash($_POST['dismiss_action'])) : '';
    if (!in_array($action, ['snooze', 'thanked', 'dismissed'], true)) {
        wp_send_json_error('invalid_action', 400);
    }

    // Construction de la valeur à stocker
    if ($action === 'snooze') {
        $value = 'snoozed:' . (time() + RANKAGRE_FUNDING_SNOOZE_DURATION);
    } elseif ($action === 'thanked') {
        $value = 'thanked';
    } else {
        $value = 'dismissed';
    }

    update_option('rankagre_funding_notice_state', $value, false);

    wp_send_json_success([
        'action' => $action,
        'state'  => $value,
    ]);
}

/**
 * Backfill : pour les utilisateurs qui ont installé le plugin avant 0.9.121,
 * l'option rankagre_installed_at n'existe pas. On la backfill une seule fois au
 * premier passage de la 0.9.121 sur leur site, avec la valeur 'maintenant'.
 *
 * Conséquence : les utilisateurs existants ne verront PAS la notice
 * immédiatement après l'upgrade — ils attendront eux aussi 14 jours à partir
 * de l'upgrade. C'est le bon comportement : on ne veut pas spammer 100% des
 * utilisateurs existants dès le déploiement.
 */
function backfill_installed_at(): void
{
    if (get_option('rankagre_installed_at', false) === false) {
        update_option('rankagre_installed_at', time(), false);
    }
}

// === HOOKS ===

// Backfill au plugins_loaded (un seul SELECT, négligeable)
add_action('plugins_loaded', __NAMESPACE__ . '\\backfill_installed_at', 1);

// Render de la notice dans le footer admin (pour qu'elle soit visible en haut
// du contenu de la page sans qu'on ait à modifier les templates de chaque
// page admin du plugin). En pratique, on attend admin_notices qui est le
// hook canonique pour ce type d'encart.
add_action('admin_notices', __NAMESPACE__ . '\\render_funding_notice');

// Handler AJAX
add_action('wp_ajax_rankagre_funding_dismiss', __NAMESPACE__ . '\\handle_funding_dismiss');
