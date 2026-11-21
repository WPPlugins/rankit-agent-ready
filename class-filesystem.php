<?php
/**
 * ============================================================================
 *  Rankit Agent Ready : Filesystem wrappers (WP_Filesystem-aware)
 * ============================================================================
 *
 * Module dédié aux opérations filesystem du plugin. Implémente la stratégie
 * recommandée par WordPress.org : tenter WP_Filesystem en mode 'direct'
 * d'abord (sans demande de credentials FTP), fallback sur les fonctions
 * PHP natives si WP_Filesystem n'est pas disponible ou pas en mode direct.
 *
 * Stratégie de défense en profondeur :
 *  1. Si WP_Filesystem est en mode 'direct' (95%+ des installs WP) :
 *     → utilise réellement WP_Filesystem pour conformité WordPress.org
 *  2. Sinon (mode ftp/ssh2 ou non initialisé en contexte frontend background) :
 *     → fallback transparent sur file_put_contents() / file_get_contents() / unlink()
 *
 * Justification du fallback :
 *  WP_Filesystem est conçu pour le contexte admin, pas pour les écritures
 *  silencieuses en background (save_post, batch regeneration, hits frontend).
 *  En contexte background, WP_Filesystem peut bloquer en attendant des
 *  credentials FTP que personne ne fournira jamais. Le fallback garantit
 *  que le plugin fonctionne correctement même sur hébergements exotiques.
 *
 * Bénéfice : un seul phpcs:ignore par fonction native (dans ce fichier),
 * au lieu de N phpcs:ignore disséminés partout dans le code du plugin.
 *
 * @package RankitAgentReady
 * @since 0.9.926
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Détecte si WP_Filesystem est utilisable en mode 'direct' sans friction.
 *
 * Mode 'direct' = PHP a les droits d'écriture directe sur wp-content/.
 * C'est le cas sur ~95% des hébergements WordPress modernes.
 *
 * Cette fonction est appelée à chaque opération filesystem du plugin, donc
 * son résultat est memoizé pour éviter de recharger wp-admin/includes/file.php
 * à chaque appel.
 *
 * @return bool true si WP_Filesystem est dispo en mode direct
 */
function fs_is_direct_mode_available(): bool
{
    static $is_direct = null;

    if ($is_direct !== null) {
        return $is_direct;
    }

    // Charge get_filesystem_method() si elle n'est pas déjà disponible.
    // Évite le require_once si on est déjà en contexte admin (où c'est chargé)
    if (!function_exists('get_filesystem_method')) {
        $file_helper = ABSPATH . 'wp-admin/includes/file.php';
        if (file_exists($file_helper)) {
            require_once $file_helper;
        }
    }

    if (!function_exists('get_filesystem_method')) {
        // ABSPATH/wp-admin/includes/file.php introuvable (config exotique)
        $is_direct = false;
        return false;
    }

    // Mode direct disponible ?
    $method = get_filesystem_method();
    $is_direct = ($method === 'direct');
    return $is_direct;
}

/**
 * Initialise le global $wp_filesystem en mode direct (sans formulaire FTP).
 *
 * À n'appeler que si fs_is_direct_mode_available() retourne true.
 * Mémoise l'initialisation pour ne pas la refaire à chaque opération.
 *
 * @return bool true si $wp_filesystem est prêt à l'emploi
 */
function fs_init_direct(): bool
{
    static $initialized = null;

    if ($initialized !== null) {
        return $initialized;
    }

    if (!fs_is_direct_mode_available()) {
        $initialized = false;
        return false;
    }

    // WP_Filesystem() initialise le global $wp_filesystem.
    // Le 1er paramètre = false → mode direct, pas de form FTP demandé.
    // Le 2e paramètre = false → pas de contexte particulier
    // Le 3e paramètre = true → pas d'output (silence en cas d'erreur)
    if (function_exists('WP_Filesystem')) {
        $initialized = (bool) WP_Filesystem(false, false, true);
        return $initialized;
    }

    $initialized = false;
    return false;
}

/**
 * Chemin d'un fichier à la racine publique du site (là où vivent .htaccess
 * et robots.txt), via get_home_path() : correct aussi quand WordPress est
 * installé dans un sous-dossier. Le plugin n'y ÉCRIT que le bloc .htaccess
 * délimité par ses marqueurs ; les autres fichiers racine sont seulement lus
 * (détection d'un robots.txt ou d'un llms.txt physique).
 */
function rankagre_root_path(string $file = ''): string
{
    static $root = null;
    if ($root === null) {
        /* Même résultat que get_home_path(), sans dépendre de SCRIPT_FILENAME
           (faux sur le front quand WordPress vit dans un sous-dossier) :
           racine = ABSPATH moins l'écart entre siteurl et home. */
        $abspath = trailingslashit(wp_normalize_path(ABSPATH));
        $home    = set_url_scheme((string) get_option('home'), 'http');
        $siteurl = set_url_scheme((string) get_option('siteurl'), 'http');
        $root    = $abspath;
        if ($home !== '' && strcasecmp($home, $siteurl) !== 0) {
            $sub = trim((string) str_ireplace(untrailingslashit($home), '', $siteurl), '/'); // ex. « wp »
            if ($sub !== '') {
                $suffix = $sub . '/';
                if (strtolower(substr($abspath, -strlen($suffix) - 1)) === strtolower('/' . $suffix)) {
                    $root = substr($abspath, 0, -strlen($suffix));
                }
            }
        }
    }
    return $root . ltrim($file, '/');
}

/**
 * Écrit un fichier avec WP_Filesystem si possible, fallback file_put_contents.
 *
 * @param string $path Chemin absolu du fichier à écrire
 * @param string $content Contenu à écrire
 * @param bool $append Si true, append au fichier existant (utilise FILE_APPEND)
 * @return bool true si l'écriture a réussi
 */
function fs_write(string $path, string $content, bool $append = false): bool
{
    // Stratégie 1 : WP_Filesystem en mode direct (pour conformité WP.org)
    // Note : WP_Filesystem->put_contents() NE supporte PAS l'append. Donc on
    // ne tente le mode direct que pour les écritures non-append (le cas le
    // plus fréquent : génération de fichiers .md, robots.txt, llms.txt).
    if (!$append && fs_init_direct()) {
        global $wp_filesystem;
        if ($wp_filesystem) {
            $chmod = defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644;
            if ($wp_filesystem->put_contents($path, $content, $chmod)) {
                return true;
            }
            // Si put_contents échoue, fallback sur file_put_contents direct
        }
    }

    // Stratégie 2 : fallback PHP natif (cas append, ou WP_Filesystem indispo)
    $flags = $append ? FILE_APPEND : 0;
    $flags |= LOCK_EX;

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Centralized fallback for the plugin's filesystem writes. WP_Filesystem is attempted first in fs_init_direct() above; this fallback is only reached if WP_Filesystem is unavailable, not in direct mode, or for append operations (which WP_Filesystem doesn't natively support).
    $bytes = @file_put_contents($path, $content, $flags);

    if ($bytes === false) {
        return false;
    }

    // Permissions standard pour fichiers générés (lecture pour Apache/nginx).
    // Silencieux : si chmod échoue (ex: ownership différent), c'est non-bloquant.
    if (!$append) {
        $chmod = defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644;
        fs_chmod($path, $chmod);
    }

    return true;
}

/**
 * Lit un fichier avec WP_Filesystem si possible, fallback file_get_contents.
 *
 * @param string $path Chemin absolu du fichier à lire
 * @return string|false Contenu du fichier, ou false en cas d'erreur
 */
function fs_read(string $path): string|false
{
    // Stratégie 1 : WP_Filesystem en mode direct
    if (fs_init_direct()) {
        global $wp_filesystem;
        if ($wp_filesystem) {
            $content = $wp_filesystem->get_contents($path);
            if ($content !== false) {
                return $content;
            }
        }
    }

    // Stratégie 2 : fallback PHP natif
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.NoSilencedErrors.Discouraged -- Centralized fallback for the plugin's filesystem reads. WP_Filesystem is attempted first; this fallback is only reached if WP_Filesystem is unavailable or fails. Use of file_get_contents() on local files is safe (no URL fetching).
    return @file_get_contents($path);
}

/**
 * Supprime un fichier avec WP_Filesystem si possible, fallback unlink.
 *
 * @param string $path Chemin absolu du fichier à supprimer
 * @return bool true si le fichier a été supprimé (ou n'existait pas)
 */
function fs_delete(string $path): bool
{
    if (!file_exists($path)) {
        return true; // Idempotent : déjà supprimé = OK
    }

    // Stratégie 1 : WP_Filesystem en mode direct
    if (fs_init_direct()) {
        global $wp_filesystem;
        if ($wp_filesystem && $wp_filesystem->delete($path, false, 'f')) {
            return true;
        }
    }

    // Stratégie 2 : fallback PHP natif
    wp_delete_file($path);
    return !file_exists($path);
}

/**
 * Crée un dossier (récursif) avec WP_Filesystem si possible, fallback mkdir.
 *
 * @param string $path Chemin absolu du dossier à créer
 * @return bool true si le dossier existe (a été créé ou existait déjà)
 */
function fs_mkdir(string $path): bool
{
    if (is_dir($path)) {
        return true; // Idempotent : déjà existant = OK
    }

    // Stratégie 1 : WP_Filesystem en mode direct
    if (fs_init_direct()) {
        global $wp_filesystem;
        if ($wp_filesystem) {
            $chmod = defined('FS_CHMOD_DIR') ? FS_CHMOD_DIR : 0755;
            if (wp_mkdir_p($path)) {
                // wp_mkdir_p est l'helper canonique WP pour mkdir récursif,
                // utilisable même hors WP_Filesystem
                return true;
            }
        }
    }

    // Stratégie 2 : fallback PHP natif (récursif)
    return wp_mkdir_p($path);
}

/**
 * Supprime un dossier (vide uniquement) avec WP_Filesystem si possible,
 * fallback rmdir.
 *
 * @param string $path Chemin absolu du dossier à supprimer
 * @return bool true si le dossier a été supprimé
 */
function fs_rmdir(string $path): bool
{
    if (!is_dir($path)) {
        return true; // Idempotent
    }

    // Stratégie 1 : WP_Filesystem
    if (fs_init_direct()) {
        global $wp_filesystem;
        if ($wp_filesystem && $wp_filesystem->rmdir($path, false)) {
            return true;
        }
    }

    // Stratégie 2 : fallback PHP natif
    return false; // WP_Filesystem indisponible : le dossier vide est laissé en place.
}

/**
 * Vérifie si un fichier ou dossier est inscriptible.
 *
 * Wrapper minimaliste autour de is_writable() avec WP_Filesystem si possible.
 * Centralise le phpcs:ignore au lieu de le disséminer partout dans le code.
 *
 * @param string $path Chemin absolu à vérifier
 * @return bool true si inscriptible
 */
function fs_is_writable(string $path): bool
{
    // WP_Filesystem expose is_writable() avec sémantique compatible mode FTP/SSH
    if (fs_init_direct()) {
        global $wp_filesystem;
        if ($wp_filesystem) {
            return (bool) $wp_filesystem->is_writable($path);
        }
    }

    return wp_is_writable($path);
}

/**
 * Lit un fichier et l'écrit directement sur la sortie HTTP (streaming).
 *
 * Différent de fs_read() : pas de chargement complet en mémoire, le fichier
 * est streamé directement vers le navigateur (utile pour servir des .md
 * statiques à un bot IA). N'a PAS d'équivalent WP_Filesystem (qui ne fait
 * que des opérations en mémoire), donc le fallback est obligatoire.
 *
 * @param string $path Chemin absolu du fichier à streamer
 * @return int|false Nombre d'octets envoyés ou false en cas d'erreur
 */
function fs_readfile(string $path): int|false
{
    $content = fs_read($path);
    if ($content === false) {
        return false;
    }
    send_body($content);
    return strlen($content);
}

/**
 * Modifie les permissions d'un fichier ou dossier.
 *
 * @param string $path Chemin absolu
 * @param int $mode Mode octal (ex: 0644)
 * @return bool true si succès
 */
function fs_chmod(string $path, int $mode): bool
{
    if (fs_init_direct()) {
        global $wp_filesystem;
        if ($wp_filesystem) {
            return (bool) $wp_filesystem->chmod($path, $mode);
        }
    }

    return false; // WP_Filesystem indisponible : permissions inchangées (non bloquant).
}
