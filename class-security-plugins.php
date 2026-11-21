<?php
/**
 * Rankit Agent Ready — Connecteur plugins de sécurité (SecuPress, Wordfence…)
 * =======================================================================
 *
 * Détecte les plugins de sécurité dont les modules de blocage de bots
 * peuvent entrer en conflit avec l'accès des bots IA, et guide l'utilisateur
 * vers la bonne configuration.
 *
 * Contexte (cas terrain, août 2026) : sur plusieurs sites, le module
 * « Bloquer les mauvais User-Agents » de SecuPress bloquait des User-Agents
 * de bots IA par sa liste interne, rendant le contenu inaccessible aux
 * assistants — sans qu'aucune erreur ne le signale clairement. Le
 * diagnostic a coûté un temps considérable faute d'un pointeur explicite.
 *
 * PARTI-PRIS DE CONCEPTION — pourquoi DÉTECTION + GUIDAGE, pas auto-config :
 * contrairement aux plugins de cache (dont on peut ajouter des exclusions
 * d'User-Agent sans risque), un plugin de SÉCURITÉ ne doit JAMAIS être
 * reconfiguré par un tiers sans action explicite et éclairée de l'admin :
 *   - Modifier les règles d'un pare-feu à sa place peut AFFAIBLIR la
 *     posture de sécurité du site (on ne sait pas pourquoi telle règle est
 *     là). C'est le principe SBD-06 (moindre privilège) et SBD-21 (secure
 *     design) : ne pas élargir une surface sans justification documentée.
 *   - Les guidelines WordPress.org interdisent de modifier les réglages
 *     d'un autre plugin sans consentement utilisateur explicite.
 *   - La liste des « mauvais User-Agents » de SecuPress free n'est pas
 *     éditable par API publique stable ; y écrire serait fragile.
 * On DÉTECTE donc, on DIAGNOSTIQUE (le module est-il actif ?), et on
 * EXPLIQUE précisément quoi faire — l'admin garde la décision.
 *
 * Aucune donnée personnelle traitée. Lecture seule des options d'autres
 * plugins (jamais d'écriture). Capability + nonce sur le point d'action
 * (le self-test, qui ne fait qu'une requête loopback en lecture).
 *
 * @package RankitAgentReady
 * @since   1.0.0-rc30
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Catalogue des plugins de sécurité connus et de leurs modules à risque.
 *
 * Chaque entrée décrit : le nom lisible, et les modules de blocage de bots
 * susceptibles d'affecter les bots IA, avec le chemin de réglage exact et
 * le niveau de risque pour l'accès agent :
 *   - 'ip-verified' : le module vérifie l'IP réelle du bot → les vrais bots
 *     IA passent, seuls les imposteurs sont bloqués. Risque FAIBLE.
 *   - 'ua-only'      : blocage par User-Agent seul → peut bloquer les vrais
 *     bots IA si leur UA figure dans la liste. Risque ÉLEVÉ à vérifier.
 *
 * @return array<string, array<string, mixed>>
 */
function rankagre_security_plugins_catalog(): array
{
    return [
        'secupress/secupress.php' => [
            'name' => 'SecuPress',
            'modules' => [
                [
                    'label'    => __('Bloquer les faux bots SEO', 'rankit-agent-ready'),
                    'risk'     => 'ip-verified',
                    'setting'  => __('SecuPress → Pare-feu & GeoIP → « Bloquer les faux bots SEO »', 'rankit-agent-ready'),
                    'note'     => __('Ce module vérifie l\'adresse IP : les vrais bots IA (GPTBot, ClaudeBot…) passent, seuls les imposteurs sont bloqués. Peut rester activé sans risque pour l\'accès agent.', 'rankit-agent-ready'),
                ],
                [
                    'label'    => __('Bloquer les mauvais User-Agents', 'rankit-agent-ready'),
                    'risk'     => 'ua-only',
                    'setting'  => __('SecuPress → Pare-feu & GeoIP → « Bloquer les mauvais User-Agents »', 'rankit-agent-ready'),
                    'note'     => __('Ce module bloque par User-Agent seul. Si sa liste interne contient des bots IA, ils sont bloqués même légitimes. Vérifiez avec le test ci-dessous ; si les bots IA sont bloqués, désactivez ce module OU retirez-en les User-Agents IA.', 'rankit-agent-ready'),
                ],
            ],
        ],
        'wordfence/wordfence.php' => [
            'name' => 'Wordfence',
            'modules' => [
                [
                    'label'    => __('Blocking → Custom Pattern / Bad Bots', 'rankit-agent-ready'),
                    'risk'     => 'ua-only',
                    'setting'  => __('Wordfence → Firewall → Blocking (règles par User-Agent)', 'rankit-agent-ready'),
                    'note'     => __('Wordfence peut bloquer par motif d\'User-Agent. Vérifiez qu\'aucune règle ne cible les bots IA. Le « Rate Limiting » peut aussi throttler un bot actif : relevez les limites pour les crawlers connus si besoin.', 'rankit-agent-ready'),
                ],
            ],
        ],
        'better-wp-security/better-wp-security.php' => [
            'name' => 'Solid Security (iThemes)',
            'modules' => [
                [
                    'label'    => __('Bannissement / filtres de bots', 'rankit-agent-ready'),
                    'risk'     => 'ua-only',
                    'setting'  => __('Solid Security → réglages de bannissement', 'rankit-agent-ready'),
                    'note'     => __('Vérifiez que les listes de bannissement ne ciblent pas les User-Agents de bots IA.', 'rankit-agent-ready'),
                ],
            ],
        ],
    ];
}

/**
 * Détecte les plugins de sécurité actifs figurant au catalogue.
 *
 * Lecture seule (is_plugin_active). N'écrit jamais dans leurs options.
 *
 * @return array<string, array<string, mixed>> Sous-ensemble du catalogue
 *         restreint aux plugins actifs, indexé par slug.
 */
function rankagre_detect_security_plugins(): array
{
    $active = [];
    foreach (rankagre_security_plugins_catalog() as $slug => $info) {
        if (rankagre_plugin_is_active($slug)) {
            $active[$slug] = $info;
        }
    }
    return $active;
}

/**
 * Rendu de la section « Plugins de sécurité » dans l'onglet Compatibilité.
 *
 * N'affiche rien si aucun plugin de sécurité connu n'est actif (pas de
 * bruit inutile). Sinon, liste les modules à risque avec leur chemin de
 * réglage et le juge de paix (test de lecture réelle).
 *
 * @return void
 */
function rankagre_render_security_plugins_section(): void
{
    $active = rankagre_detect_security_plugins();
    if ($active === []) {
        return;
    }
    ?>
    <div class="rankagre-security-plugins" style="margin-top:16px;">
        <h3><?php echo esc_html__('Plugins de sécurité détectés', 'rankit-agent-ready'); ?></h3>
        <p class="description">
            <?php echo esc_html__('Ces plugins peuvent bloquer les bots IA selon leur configuration. Point clé : un module qui vérifie l\'adresse IP ne gêne pas les vrais bots (seuls les imposteurs sont bloqués) ; un module qui filtre par User-Agent seul peut, lui, bloquer de vrais bots IA. Le seul juge de paix fiable reste de demander à un assistant (ChatGPT, Perplexity…) de lire un article de votre site par son URL.', 'rankit-agent-ready'); ?>
        </p>
        <?php foreach ($active as $info) : ?>
            <div style="border:1px solid #dcdcde;border-radius:6px;padding:12px 14px;margin:10px 0;">
                <strong><?php echo esc_html($info['name']); ?></strong>
                <ul style="margin:8px 0 0;">
                    <?php foreach ($info['modules'] as $module) :
                        $is_high = ($module['risk'] === 'ua-only');
                        ?>
                        <li style="margin-bottom:8px;">
                            <span style="display:inline-block;font-size:11px;font-weight:600;padding:1px 7px;border-radius:3px;<?php echo $is_high ? 'background:#fcf0f1;color:#8a1f11;' : 'background:#edfaef;color:#00632b;'; ?>">
                                <?php echo $is_high ? esc_html__('À vérifier', 'rankit-agent-ready') : esc_html__('Compatible', 'rankit-agent-ready'); ?>
                            </span>
                            <strong><?php echo esc_html($module['label']); ?></strong><br>
                            <code style="font-size:11px;"><?php echo esc_html($module['setting']); ?></code><br>
                            <span class="description"><?php echo esc_html($module['note']); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endforeach; ?>
        <p class="description">
            <?php echo esc_html__('Rappel : le test loopback intégré (« ClaudeBot reçoit du Markdown ») part de votre propre serveur ; un module anti-faux-bots peut le bloquer légitimement sans que les vrais bots IA soient affectés. Ne vous fiez pas qu\'à lui.', 'rankit-agent-ready'); ?>
        </p>
    </div>
    <?php
}
