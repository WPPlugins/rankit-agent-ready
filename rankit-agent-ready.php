<?php
/**
 * Plugin Name: Rankit Agent Ready
 * Plugin URI: https://wp-agent-ready.com/
 * Description: Tell AI companies how they may use your content, serve them clean Markdown, and see which AI crawlers actually read your site.
 * Version: 1.0.1
 * Author: Frédéric Jézégou - Rankit.fr
 * Author URI: https://www.rankit.fr
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: rankit-agent-ready
 * Domain Path: /languages
 * Requires at least: 6.2
 * Requires PHP: 8.0
 */

if (!defined('ABSPATH')) {
    exit;
}

/*
 * Rankit Agent Ready succède à « WP Agent Ready » (distribution directe depuis
 * wp-agent-ready.com). Les deux partagent le même code et les mêmes réglages :
 * ils ne doivent pas tourner ensemble (mêmes URL servies, même bloc .htaccess).
 * Tant que l'ancienne extension est active, Rankit Agent Ready reste en pause et
 * invite l'utilisateur à la désactiver lui-même depuis la page Extensions. Ses réglages sont ensuite repris par la migration
 * du cœur (préfixe historique wpar_ → rankagre_).
 * Ce chargeur ne déclare que des fonctions préfixées rankagre_loader_ pour
 * ne jamais entrer en collision avec l'ancien code.
 */
const RANKIT_AGENT_READY_LEGACY = 'wp-agent-ready/wp-agent-ready.php';

function rankagre_loader_legacy_active(): bool
{
    if (in_array(RANKIT_AGENT_READY_LEGACY, (array) get_option('active_plugins', []), true)) {
        return true;
    }
    if (is_multisite()) {
        $network = (array) get_site_option('active_sitewide_plugins', []);
        if (isset($network[RANKIT_AGENT_READY_LEGACY])) {
            return true;
        }
    }
    return false;
}

function rankagre_loader_textdomain(): void
{
    if (is_textdomain_loaded('rankit-agent-ready')) {
        return;
    }
    $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
    $bundle = (strpos($locale, 'fr') === 0) ? 'fr_FR' : 'en_US';
    load_textdomain('rankit-agent-ready', __DIR__ . '/languages/rankit-agent-ready-' . $bundle . '.mo', $locale);
}

/* Confirmation après la bascule (affichée par le cœur, une fois actif). */
add_action('admin_notices', function () {
    if (!current_user_can('activate_plugins') || !get_transient('rankit_agent_ready_migrated')) {
        return;
    }
    delete_transient('rankit_agent_ready_migrated');
    echo '<div class="notice notice-success is-dismissible"><p>'
        . esc_html__('WP Agent Ready n\'est plus actif : Rankit Agent Ready a repris vos réglages et vos statistiques. Vous pouvez supprimer WP Agent Ready depuis la page Extensions ; par défaut, la suppression conserve les réglages.', 'rankit-agent-ready')
        . '</p></div>';
});

if (rankagre_loader_legacy_active()) {
    /* Rankit Agent Ready ne désactive jamais lui-même une autre extension :
       l'utilisateur désactive WP Agent Ready depuis la page Extensions, puis l'activation de Rankit Agent Ready sera
       rejouée au premier chargement complet. */
    if (!get_option('rankit_agent_ready_run_activation')) {
        update_option('rankit_agent_ready_run_activation', 1, false);
    }
    add_action('admin_notices', function () {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        rankagre_loader_textdomain();
        $network = is_multisite() && isset(((array) get_site_option('active_sitewide_plugins', []))[RANKIT_AGENT_READY_LEGACY]);
        $plugins_url = $network ? network_admin_url('plugins.php') : admin_url('plugins.php');
        echo '<div class="notice notice-warning"><p><strong>'
            . esc_html__('Rankit Agent Ready remplace WP Agent Ready.', 'rankit-agent-ready')
            . '</strong> '
            . esc_html__('Les deux extensions ne peuvent pas fonctionner en même temps : Rankit Agent Ready reste en pause tant que WP Agent Ready est actif. Vos réglages et vos statistiques sont conservés et repris tels quels.', 'rankit-agent-ready')
            . '</p><p>';
        if ($network && !current_user_can('manage_network_plugins')) {
            echo esc_html__('WP Agent Ready est activé sur tout le réseau : demandez à l\'administrateur du réseau de le désactiver.', 'rankit-agent-ready');
        } else {
            echo '<a class="button button-primary" href="' . esc_url($plugins_url) . '">'
                . esc_html__('Ouvrir la page Extensions pour désactiver WP Agent Ready', 'rankit-agent-ready')
                . '</a>';
        }
        echo '</p></div>';
    });

    return;
}

define('RANKAGRE_PLUGIN_FILE', __FILE__);
require __DIR__ . '/rankit-agent-ready-core.php';
