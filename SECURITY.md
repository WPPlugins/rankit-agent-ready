# Politique de sécurité — Rankit Agent Ready

**Version actuelle** : 0.9.9992
**Dernière révision de ce document** : 9 juin 2026

Ce document décrit le modèle de menace, les mesures de défense en profondeur, et la politique de divulgation responsable du plugin Rankit Agent Ready.

## Signaler une vulnérabilité

Si vous découvrez une faille de sécurité, **merci de ne pas l'ouvrir publiquement** via les forums WordPress.org ou GitHub. Envoyez-moi un mail directement :

📧 **contact@wp-agent-ready.com** — sujet : `[SECURITY] Rankit Agent Ready`

J'accuse réception sous 48h et je communique sur le calendrier de fix. Les contributions sont créditées dans le changelog sauf demande contraire.

---

## Modèle de menace

### Surface d'exposition

Le plugin expose plusieurs endpoints publics et fonctions internes :

| Surface | Accessible à | Risque potentiel |
|---|---|---|
| `/llms.txt` et dérivés | Visiteur anonyme (GET) | Faible — fichier statique généré, pas d'input utilisateur |
| `/feed/markdown/` | Visiteur anonyme (GET) | Faible — flux générique |
| Articles servis en `.md` via négociation de contenu | Visiteur anonyme (GET avec `Accept: text/markdown`) | **Voir section "Conversion HTML→Markdown"** |
| Page admin Réglages | Administrateur authentifié | Faible — toutes les actions protégées par nonce + capability |
| Endpoints AJAX (`wp_ajax_rankagre_*`) | Administrateur authentifié | Faible — 14/14 protégés par nonce + capability |
| Routes REST custom | — | Aucune |
| Cron WordPress | Système | Faible — callbacks sans input utilisateur |
| Hook `save_post` | Authentifié avec `edit_posts` | **Voir section "Conversion HTML→Markdown"** |

### Conversion HTML→Markdown : la surface principale

C'est la seule fonction du plugin qui consomme du HTML potentiellement contrôlé par un utilisateur authentifié (auteurs, éditeurs, administrateurs). Le HTML provient de `$post->post_content`.

**Modèle de menace pour cette fonction :**

Pour exploiter une éventuelle faille dans la lib `league/html-to-markdown` vendorisée, il faudrait :

1. La lib doit avoir une vulnérabilité réelle
2. Cette vulnérabilité doit être déclenchable par un certain HTML d'entrée
3. Un utilisateur doit pouvoir insérer ce HTML dans un post
4. Ce post doit être publié ou converti via le batch admin

**Qui peut faire ça ?** Uniquement un utilisateur authentifié avec capability `edit_posts` (Contributor) ou plus. Un visiteur anonyme ne peut PAS atteindre cette fonction.

### Pire scénario crédible

La lib `league/html-to-markdown` utilise DOMDocument PHP comme parser. Les risques historiques sont :

- **Déni de service par XML bomb** → désactivé par le filtre `rankagre_max_content_size`
- **XXE** → désactivé par défaut depuis libxml 2.9
- **Boucle infinie sur HTML pathologique** → bloqué par `set_time_limit(30)` par conversion

**Ce qu'un attaquant ne peut PAS faire via cette fonction :**

- Exécuter du code PHP arbitraire (la lib ne fait que parser HTML→Markdown texte)
- Lire des fichiers du serveur (pas d'inclusion dynamique)
- Modifier la base de données (la lib n'a pas accès à `$wpdb`)
- Injecter du HTML actif dans la sortie (le Markdown ne s'exécute pas dans le navigateur ; le mode Reader, opt-in, le rend via marked + DOMPurify sous CSP stricte, sans formulaire ni script inline)

---

## Mesures de défense en profondeur

### A — Limite de taille en entrée

Tout contenu supérieur à 5 Mo est refusé silencieusement avec un message Markdown explicatif. Configurable via le filtre WordPress :

```php
add_filter('rankagre_max_content_size', function($size) {
    return 10 * 1024 * 1024; // 10 MB
});
```

### B — Timeout par conversion

Chaque appel à la lib markdown est précédé d'un `set_time_limit(30)` qui réinitialise le compteur d'exécution PHP. **Crucial pour les batchs de 600+ articles** : chaque article a 30s indépendamment, donc un article qui boucle ne tue pas le batch entier. Configurable :

```php
add_filter('rankagre_conversion_timeout', function($seconds) {
    return 60; // plus tolérant
});
```

### C — Try/catch large

Toute exception levée par la lib markdown est capturée. Le plugin retourne un placeholder Markdown explicite plutôt que de propager l'erreur. L'incident est logué dans `WP_DEBUG_LOG` si activé.

### D — Pré-sanitization avec `wp_kses_post()`

Avant de passer le HTML à la lib, le contenu est filtré par `wp_kses_post()`, la fonction WordPress native qui retire les balises non whitelistées (`<script>`, `<iframe>`, `<object>`, `<embed>`, attributs `on*=`, etc.). Le HTML actif malveillant n'atteint donc **jamais** la lib markdown.

### E — Vérification SHA-256 de la lib vendorisée

Au chargement du plugin, AVANT l'exécution de l'autoloader Composer vendorisé (rc35), les SHA-256 de tous les fichiers de `vendor_prefixed/` sont vérifiés contre un manifest figé (résultat mis en cache 1 h). Si un fichier a été modifié (compromission FTP, attaque supply chain locale), la conversion est désactivée et l'administrateur reçoit une notice critique.

Le manifest est dans `class-vendor-integrity.php` et régénéré à chaque build officiel.

### F — Documentation explicite du modèle de menace

Ce document.

---

## Audit externe

Un audit de sécurité paranoïaque interne a été réalisé sur 20 catégories OWASP. Le rapport public détaillé est disponible :

🔗 [https://wp-agent-ready.com/](https://wp-agent-ready.com/)

Verdict de l'audit : aucune vulnérabilité réelle identifiée, plusieurs mesures vont au-delà des standards de la Plugin Review Team WordPress.org.

---

## Bibliothèques tierces

Une seule dépendance externe est vendorisée dans le plugin :

| Bibliothèque | Version | Namespace | Licence | Usage |
|---|---|---|---|---|
| `league/html-to-markdown` | 5.x | `RankitAgentReady\Vendor\League\HTMLToMarkdown` | MIT | Conversion HTML→Markdown des posts |

La bibliothèque est **vendorisée sous un namespace prefixé** pour éviter tout conflit avec d'autres plugins qui chargeraient leur propre version. Aucun autoload Composer ne pollue l'espace global.

---

## Versions supportées

| Version | Statut sécurité |
|---|---|
| 0.9.9992 | ✅ Supportée |
| < 0.9.999 | ⚠️ Mise à jour recommandée |

---

*Document maintenu par Frédéric Jézégou (Rankit.fr) — Licence : CC0 1.0 (domaine public)*
