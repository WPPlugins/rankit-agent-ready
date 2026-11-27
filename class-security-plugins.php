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
                    'label'    => __('Block fake SEO bots', 'rankit-agent-ready'),
                    'risk'     => 'ip-verified',
                    'setting'  => __('SecuPress → Firewall & GeoIP → “Block fake SEO bots”', 'rankit-agent-ready'),
                    'note'     => __('This module checks the IP address: real AI bots (GPTBot, ClaudeBot…) get through, only impostors are blocked. It can safely stay enabled without affecting agent access.', 'rankit-agent-ready'),
                ],
                [
                    'label'    => __('Block bad User-Agents', 'rankit-agent-ready'),
                    'risk'     => 'ua-only',
                    'setting'  => __('SecuPress → Firewall & GeoIP → “Block bad User-Agents”', 'rankit-agent-ready'),
                    'note'     => __('This module blocks based on User-Agent alone. If its internal list contains AI bots, they are blocked even when legitimate. Check with the test below; if AI bots are blocked, disable this module OR remove the AI User-Agents from it.', 'rankit-agent-ready'),
                ],
            ],
        ],
        'wordfence/wordfence.php' => [
            'name' => 'Wordfence',
            'modules' => [
                [
                    'label'    => __('Blocking → Custom Pattern / Bad Bots', 'rankit-agent-ready'),
                    'risk'     => 'ua-only',
                    'setting'  => __('Wordfence → Firewall → Blocking (User-Agent rules)', 'rankit-agent-ready'),
                    'note'     => __('Wordfence can block by User-Agent pattern. Make sure no rule targets AI bots. “Rate Limiting” can also throttle an active bot: raise the limits for known crawlers if needed.', 'rankit-agent-ready'),
                ],
            ],
        ],
        'better-wp-security/better-wp-security.php' => [
            'name' => 'Solid Security (iThemes)',
            'modules' => [
                [
                    'label'    => __('Bans / bot filters', 'rankit-agent-ready'),
                    'risk'     => 'ua-only',
                    'setting'  => __('Solid Security → ban settings', 'rankit-agent-ready'),
                    'note'     => __('Make sure the ban lists do not target AI bot User-Agents.', 'rankit-agent-ready'),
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
        <h3><?php echo esc_html__('Security plugins detected', 'rankit-agent-ready'); ?></h3>
        <p class="description">
            <?php echo esc_html__('Depending on their configuration, these plugins can block AI bots. Key point: a module that checks the IP address does not affect real bots (only impostors are blocked); a module that filters by User-Agent alone, however, can block real AI bots. The only reliable test is to ask an assistant (ChatGPT, Perplexity…) to read a post on your site from its URL.', 'rankit-agent-ready'); ?>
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
                                <?php echo $is_high ? esc_html__('To check', 'rankit-agent-ready') : esc_html__('Compatible', 'rankit-agent-ready'); ?>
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
            <?php echo esc_html__('Reminder: the built-in loopback test (“ClaudeBot receives Markdown”) originates from your own server; an anti-fake-bot module may legitimately block it without real AI bots being affected. Don\'t rely on it alone.', 'rankit-agent-ready'); ?>
        </p>
    </div>
    <?php
}
