<?php
/**
 * ============================================================================
 *  WP AGENT READY — VENDOR INTEGRITY CHECKER (v0.9.9992)
 * ============================================================================
 *
 * Vérification d'intégrité SHA-256 de la librairie vendorisée league/html-to-markdown.
 *
 * MODÈLE DE MENACE :
 * Si un attaquant compromet le serveur (accès FTP, SSH, vulnérabilité dans un autre
 * plugin), il pourrait modifier les fichiers de la lib markdown pour y injecter
 * du code malveillant (backdoor, exfiltration de données via les posts convertis,
 * etc.). Ce module détecte cette compromission AVANT que la lib soit utilisée.
 *
 * STRATÉGIE :
 *  - Au boot du plugin, on calcule le SHA-256 de chaque fichier de vendor_prefixed/
 *  - On compare avec le manifest VENDOR_MANIFEST (généré à l'écriture du build)
 *  - Si UN SEUL fichier ne matche pas, on désactive la lib pour ce chargement
 *  - Une notice admin alerte l'administrateur
 *
 * PERFORMANCE :
 *  - La vérification est gated par une option WP `rankagre_vendor_check_until` (timestamp)
 *  - On vérifie au MAX une fois par heure (sauf si forcé via filtre)
 *  - Sur les 40 fichiers, ça représente ~5ms de lecture disque (file_get_contents + sha256)
 *  - En cache OPCache, c'est négligeable
 *
 * COÛTS / LIMITES :
 *  - Si l'attaquant modifie ce fichier (class-vendor-integrity.php), la vérif
 *    elle-même peut être désactivée. Mais à ce stade, l'attaquant a déjà l'accès
 *    suffisant pour faire bien pire que de toucher la lib markdown. Cette mesure
 *    protège contre les compromissions PARTIELLES (un seul fichier vendor altéré),
 *    pas contre une prise de contrôle complète.
 *  - Le manifest est généré lors du build par scripts/regenerate-vendor-manifest.php
 *    et doit être régénéré après toute mise à jour de la lib upstream.
 *
 * @package RankitAgentReady
 * @since   0.9.9992
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) exit;

class Rankagre_Vendor_Integrity
{
    /* Manifest généré automatiquement lors du build. 
       NE PAS éditer à la main : utiliser scripts/regenerate-vendor-manifest.php */
    const VENDOR_MANIFEST = [
        'vendor_prefixed/index.php' => 'c48fe6b757ddc30cc6d27924bbbdd8ec8a46bba76754c4ce8adb99ea32046fbe',
        'vendor_prefixed/src/Backticks.php' => '31f654aabbfc645e41238aa3882d4909eea345dfb3bdde1112bdf0b41552baa0',
        'vendor_prefixed/src/Coerce.php' => '8d980661d9034b1fce791552f8711bf3aea0614b52b44c8768431fe23c413f44',
        'vendor_prefixed/src/Configuration.php' => '4c8d30f0f3837a9f897f6a052613e92e5703df95d879e5a0b267b5aa910396a4',
        'vendor_prefixed/src/ConfigurationAwareInterface.php' => '96a48107fb330a8fd25c2c19306eb5ddc97f1112b570a92e126db685efd4e217',
        'vendor_prefixed/src/Converter/BlockquoteConverter.php' => '23d90b636f1a6c1bfb7e550ee3e349866625f23d62177ed9efe724c4b78ab640',
        'vendor_prefixed/src/Converter/CodeConverter.php' => '4ea0974619f26ac6ff79069ed77f7770c36ef85486891b76efd9df6dd65d44b2',
        'vendor_prefixed/src/Converter/CommentConverter.php' => '6fe0b694b8ac73c5e115876fdd7d866d2e7e42e04fc37cf68d0ff156619d2820',
        'vendor_prefixed/src/Converter/ConverterInterface.php' => '5ced969a8dfeb89705725be5162fb46e3c676fc2c5555f3580a50c78fe15da4e',
        'vendor_prefixed/src/Converter/DefaultConverter.php' => '3ef98d42424bd3b17b4b04b9c547249421f8d18123a6c756b0a8450557bafeef',
        'vendor_prefixed/src/Converter/DivConverter.php' => '93b20dc6f409dbf2b5597c9a382c5a4f5751ada240d8a09cf96447427bb306fd',
        'vendor_prefixed/src/Converter/EmphasisConverter.php' => 'd83c90b9137ddccde0244f3fc3cdaaf712cbddc45d8648f714911d16273ff742',
        'vendor_prefixed/src/Converter/HardBreakConverter.php' => 'b7127b7227e4014920c8184755d3f64767914df3c18ef430d86c691fde38521b',
        'vendor_prefixed/src/Converter/HeaderConverter.php' => '8ed724599b647c83d75bb5e2332e2ae04b96eba6f1d31ec675d5ab215a28d6ce',
        'vendor_prefixed/src/Converter/HorizontalRuleConverter.php' => 'ea3699cac1f8b5957ae48c23a0fdb3d4263ee5d15c46cb9c867d7e67916c3bd8',
        'vendor_prefixed/src/Converter/ImageConverter.php' => 'fb96d9546ead600383fc7c799d1b6eacaa40145834a114fe94c51277f8c7a55d',
        'vendor_prefixed/src/Converter/LinkConverter.php' => '44f430f35eb9fbf70f3d8333a7d2c6b27804063de798dfe241a2ea415c7e674c',
        'vendor_prefixed/src/Converter/ListBlockConverter.php' => '6b5a56ec59ac96526c1fa8f23a8fa1bdfebbebacd4574d2ae157b9f6d5609c99',
        'vendor_prefixed/src/Converter/ListItemConverter.php' => '5fd3379c2c3cc0899bdd86493530148f358c93bdd4780adcf5521dae916c142e',
        'vendor_prefixed/src/Converter/ParagraphConverter.php' => '541de46537e5e7953f8f2d0a6ee7ff9339821f4f41795e9e5afe0acbaecaeef2',
        'vendor_prefixed/src/Converter/PreformattedConverter.php' => '2f838d3a542bddb178dd3420021524497b89dc937f7a6b4cf4f0a4fe3ce78ae7',
        'vendor_prefixed/src/Converter/TableConverter.php' => '6bc84d72eb60f5b6926c7ed40e1964f518eb9a32b8924c5504697697191f40ce',
        'vendor_prefixed/src/Converter/TextConverter.php' => '44a588d0347297bbb7609b700dd2aea750179fe6b1da9cb1104c378856be4c13',
        'vendor_prefixed/src/Converter/index.php' => 'c48fe6b757ddc30cc6d27924bbbdd8ec8a46bba76754c4ce8adb99ea32046fbe',
        'vendor_prefixed/src/Element.php' => '718d34772d0fd0358f4611af32a0802453a08acb6d40ee82be8af820ee87b462',
        'vendor_prefixed/src/ElementInterface.php' => '9d9d4ec4d8376053ee91e0acecce9992f84824e7e836d049e70e6f3a77bf97ad',
        'vendor_prefixed/src/Environment.php' => 'a310a914bf269bb55a777cf532839d4e28ec87dd2656af846f64babcf202b31d',
        'vendor_prefixed/src/HtmlConverter.php' => '06600fefb262de375a39455e91efc7ea12f3a0e10d786d515eda4f649607cd44',
        'vendor_prefixed/src/HtmlConverterInterface.php' => '9c0b517e98798c93ab148c2a390a8fa7e3ad8e4eebc6bf4e4a47a1560b804d3a',
        'vendor_prefixed/src/LinkSyntax.php' => '7d6f3745c3989c28dcf07a0a0d6ee1554091605f2b797040d8502a1779c92b0f',
        'vendor_prefixed/src/NoBreakSpaces.php' => '3fbdfa3404841f4498aa8fec33dd9ea206532bbcd5563ce1fbdd3ebee0767e9b',
        'vendor_prefixed/src/PreConverterInterface.php' => '6bca37b73b343d58dcba113f6b8a6ce793532f76ff1eb63fc890eba4312dae01',
        'vendor_prefixed/src/PrecedingMarkdown.php' => '4c58072af1b47ad442db207bebfd3860cd1abb5d41c10e70384d4bf3e50b8b23',
        'vendor_prefixed/src/RawHtml.php' => '3bdbbf166009be49185c7a90e349a4ce9e31a03fbe71c41f079f9cec185081aa',
        'vendor_prefixed/src/SiblingPositionCache.php' => 'c22b042631b3393589cb62a8b112e80a90f9f1f7887ae8cb04efc31a08d757e3',
        'vendor_prefixed/src/index.php' => 'c48fe6b757ddc30cc6d27924bbbdd8ec8a46bba76754c4ce8adb99ea32046fbe',
        'vendor_prefixed/vendor/autoload.php' => 'd7e172a25c1b1547590d06ed3bd4d89371bd180085101a926d95d30e262785b9',
        'vendor_prefixed/vendor/composer/ClassLoader.php' => 'ecb76d1efb087e9e5e9db08a70e86447b111e2968ccc0b0c89afea643549fb06',
        'vendor_prefixed/vendor/composer/autoload_classmap.php' => '1e7765fdb9e2b59ca0e74b4264cef0c572cd38855696c2420f95a6f674510abe',
        'vendor_prefixed/vendor/composer/autoload_namespaces.php' => '7cd8f8e204d2b4172daac1a5bd4e7d17a690b8fbdf7f4d820242988cb542c319',
        'vendor_prefixed/vendor/composer/autoload_psr4.php' => 'aca106c34b5de2e9dfb08db094c7506d753c2a7c5cde3e8fa036b045f37a09c4',
        'vendor_prefixed/vendor/composer/autoload_real.php' => 'e94ed2a4a3a5f203b66002c862f9f38e8e2ba403392eeaf2cc287d339f20f9b7',
        'vendor_prefixed/vendor/composer/autoload_static.php' => '1367f5a6a5f7babd6af2c522a91bd7cbc36160ece67e9822177a24aaf766d317',
        'vendor_prefixed/vendor/composer/index.php' => 'c48fe6b757ddc30cc6d27924bbbdd8ec8a46bba76754c4ce8adb99ea32046fbe',
        'vendor_prefixed/vendor/composer/platform_check.php' => 'a4ec6b9878a1c51277429fb9d674015ed28ee276c5440455a64645948e8e09b9',
        'vendor_prefixed/vendor/index.php' => 'c48fe6b757ddc30cc6d27924bbbdd8ec8a46bba76754c4ce8adb99ea32046fbe',
    ];

    /**
     * Vérifie l'intégrité des fichiers vendor_prefixed.
     *
     * Cache le résultat dans l'option `rankagre_vendor_integrity_ok` (booléen)
     * pendant 1 heure pour ne pas refaire le check à chaque page.
     *
     * @param bool $force Force la re-vérification ignorant le cache
     * @return array{ok: bool, errors: array, files_checked: int}
     */
    public static function verify(bool $force = false): array
    {
        $cache_key = 'rankagre_vendor_integrity_cache';
        $cache_ttl = (int) apply_filters('rankagre_vendor_integrity_cache_ttl', \HOUR_IN_SECONDS);

        if (!$force) {
            $cached = get_transient($cache_key);
            if (is_array($cached) && isset($cached['ok'])) {
                return $cached;
            }
        }

        $plugin_dir = trailingslashit(RANKAGRE_PLUGIN_DIR);
        $errors = [];
        $files_checked = 0;

        foreach (self::VENDOR_MANIFEST as $relative_path => $expected_sha) {
            $files_checked++;
            $abs_path = $plugin_dir . $relative_path;

            if (!is_file($abs_path)) {
                $errors[] = [
                    'file'   => $relative_path,
                    'reason' => 'missing',
                ];
                continue;
            }

            if (!is_readable($abs_path)) {
                $errors[] = [
                    'file'   => $relative_path,
                    'reason' => 'unreadable',
                ];
                continue;
            }

            $actual_sha = @hash_file('sha256', $abs_path);
            if ($actual_sha === false) {
                $errors[] = [
                    'file'   => $relative_path,
                    'reason' => 'hash_failed',
                ];
                continue;
            }

            if (!hash_equals($expected_sha, $actual_sha)) {
                $errors[] = [
                    'file'     => $relative_path,
                    'reason'   => 'mismatch',
                    'expected' => substr($expected_sha, 0, 16) . '...',
                    'actual'   => substr($actual_sha, 0, 16) . '...',
                ];
            }
        }

        $result = [
            'ok'             => empty($errors),
            'errors'         => $errors,
            'files_checked'  => $files_checked,
            'verified_at'    => gmdate('c'),
        ];

        set_transient($cache_key, $result, $cache_ttl);

        // Log critique si erreur
        if (!empty($errors) && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            debug_log(sprintf(
                '[rankit-agent-ready] CRITIQUE : intégrité vendor_prefixed compromise (%d erreur(s)). Premier fichier en cause : %s (%s)',
                count($errors), $errors[0]['file'], $errors[0]['reason']
            ));
        }

        return $result;
    }

    /**
     * Helper : la lib est-elle utilisable de manière sûre ?
     * Appelé avant chaque conversion markdown.
     */
    public static function is_safe(): bool
    {
        $result = self::verify();
        return $result['ok'];
    }

    /**
     * Hook admin notice quand l'intégrité est compromise.
     * Appelé via add_action('admin_notices').
     */
    public static function show_compromise_notice(): void
    {
        if (!current_user_can('manage_options')) return;

        $result = self::verify();
        if ($result['ok']) return;

        $first_error = $result['errors'][0] ?? ['file' => '?', 'reason' => '?'];
        ?>
        <div class="notice notice-error">
            <p>
                <strong><?php esc_html_e('⚠ Rankit Agent Ready : intégrité compromise', 'rankit-agent-ready'); ?></strong>
            </p>
            <p>
                <?php
                printf(
                    /* translators: %1$d = nombre d'erreurs, %2$s = fichier en cause, %3$s = raison */
                    esc_html__('La bibliothèque markdown vendorisée a été modifiée de manière inattendue (%1$d fichier(s) incorrect(s) ; premier en cause : %2$s, raison : %3$s). Le plugin a désactivé la conversion HTML→Markdown par mesure de sécurité. Vérifiez l\'intégrité de votre installation et réinstallez le plugin depuis une source fiable.', 'rankit-agent-ready'),
                    count($result['errors']),
                    esc_html($first_error['file']),
                    esc_html($first_error['reason'])
                );
                ?>
            </p>
        </div>
        <?php
    }
}

// Hook l'admin notice
add_action('admin_notices', [__NAMESPACE__ . '\Rankagre_Vendor_Integrity', 'show_compromise_notice']);

