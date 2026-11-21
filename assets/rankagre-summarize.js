/*!
 * Rankit Agent Ready · Summarize widget · Click handler
 * ============================================================================
 *
 * Décodage base64 du data-goto au click ou clavier (Enter/Space) puis
 * ouverture dans un nouvel onglet avec 'noopener,noreferrer'.
 *
 * Pourquoi ce fichier existe :
 *  - Les liens vers les LLMs sont encodés en base64 dans un attribut data-goto
 *    sur un <span role="button"> au lieu d'être servis dans un href, pour
 *    éviter que les crawlers SEO (Ahrefs, Semrush, Majestic, OnCrawl) ne les
 *    comptent comme outbound links. Préserve le PageRank du domaine.
 *  - Voir class-summarize-with-ai.php (bloc SEO RATIONALE) pour la
 *    justification complète et les trade-offs.
 *
 * Différences par rapport au pattern classique :
 *  1. Sécurité : window.open avec 'noopener,noreferrer'. Évite le tabnabbing
 *     (la page ouverte peut sinon accéder à window.opener et rediriger
 *     l'onglet d'origine vers du phishing).
 *  2. Accessibility : écoute aussi keydown Enter/Space. Sans ça, un
 *     utilisateur au clavier ou un screen reader (NVDA, JAWS, VoiceOver) ne
 *     peut pas activer le bouton, alors que role="button" le laisse penser.
 *  3. Robustesse : try/catch silencieux sur atob. Si le base64 est corrompu
 *     (sanity check, plugin tiers qui touche au DOM), le click ne fait rien
 *     plutôt que de propager une erreur JS dans la console.
 *  4. Scope strict : on n'écoute que les .rankagre-summarize-llm[data-goto].
 *     Évite tout conflit avec d'autres plugins ou thèmes qui utiliseraient
 *     aussi data-goto sur leurs propres éléments.
 *  5. Event delegation : un seul listener sur document plutôt que N
 *     listeners par élément. Optimisation mémoire mineure mais propre,
 *     surtout si plusieurs widgets sur la même page (homepage avec excerpts
 *     contenant le shortcode, par exemple).
 *
 * @since 0.9.131
 */
(function () {
    'use strict';

    if (!document.addEventListener) {
        return;
    }

    function navigate(el) {
        try {
            // Valeur préfixée « wparr: » (base64 inversé, voir class-summarize-with-ai.php).
            // Les pages encore en cache sans préfixe restent lisibles.
            var raw = el.getAttribute('data-goto') || '';
            if (raw.indexOf('wparr:') === 0) {
                // base64 inversé côté serveur (strrev) : on le remet à l'endroit.
                raw = raw.slice(6).split('').reverse().join('');
            }
            var url = window.atob(raw);
            // rc35 (audit sécurité) : seuls http(s) sont ouverts. Si un autre
            // code injecte un data-goto dans notre conteneur, un schéma
            // javascript:/data: ne doit jamais atteindre window.open.
            if (!/^https?:\/\//i.test(url)) { return; }
            // 'noopener,noreferrer' : la page cible ne peut pas accéder à
            // window.opener, et l'en-tête Referer n'est pas envoyé. Sécurité.
            window.open(url, '_blank', 'noopener,noreferrer');
        } catch (e) {
            // Silent fail : base64 corrompu, atob a throw. Pas de message
            // dans la console pour ne pas polluer la DX du site.
        }
    }

    function findTarget(target) {
        if (!target || !target.closest) {
            return null;
        }
        // .closest() permet le clic sur le SVG enfant : on remonte
        // jusqu'au span parent qui porte l'attribut data-goto.
        // v1.0.0-rc1 : on accepte aussi le bouton "Sources préférées Google".
        // Une seule expression CSS gère les 2 cas, pas besoin de logique additionnelle.
        return target.closest('.rankagre-summarize-llm[data-goto], .rankagre-summarize-google-source[data-goto]');
    }

    // Click souris (et tap tactile, qui synthétise un click)
    document.addEventListener('click', function (e) {
        var el = findTarget(e.target);
        if (!el) {
            return;
        }
        e.preventDefault();
        navigate(el);
    });

    // Accessibility : touches Enter et Espace activent le span comme un bouton
    // (cf. role="button" tabindex="0" dans le HTML rendu par PHP)
    document.addEventListener('keydown', function (e) {
        var isEnter = (e.key === 'Enter' || e.keyCode === 13);
        var isSpace = (e.key === ' ' || e.key === 'Spacebar' || e.keyCode === 32);
        if (!isEnter && !isSpace) {
            return;
        }
        var el = findTarget(e.target);
        if (!el) {
            return;
        }
        // preventDefault obligatoire pour Espace : sinon scroll natif de la
        // page. Pour Enter : pas strictement requis mais inoffensif.
        e.preventDefault();
        navigate(el);
    });

})();
