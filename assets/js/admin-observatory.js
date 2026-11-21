/**
 * Rankit Agent Ready · JS du couplage live tracking ↔ partage
 * v0.9.986 — gère l'interaction sans rechargement de page.
 *
 * Trois responsabilités :
 *   1. Couplage live entre #rankagre-analytics-checkbox et #rankagre-community-checkbox :
 *      - décocher analytics → décocher community (silencieux) + griser le sous-bloc
 *      - cocher analytics → dé-griser le sous-bloc, community reste comme avant
 *      Le couplage SERVEUR est dans sanitize_settings(). Le couplage CLIENT est
 *      cosmétique : il ne fait que refléter visuellement ce qui sera persisté.
 *
 *   2. Navigation inter-onglets : les liens avec data-rankagre-goto-tab="X" cliquent
 *      programmatiquement sur l'onglet correspondant et scrollent éventuellement
 *      vers data-rankagre-scroll-to.
 *
 *   3. Aucun appel AJAX : le state final est validé au submit du form. La sonde
 *      HTTP self-test sera dans une v0.9.987 ultérieure.
 *
 * Aucune dépendance jQuery : vanilla JS pur.
 */

(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {

        // === COUPLAGE LIVE des deux checkboxes ====================================

        var trackCheckbox = document.getElementById('rankagre-analytics-checkbox');
        var shareCheckbox = document.getElementById('rankagre-community-checkbox');
        var shareSubopt   = document.getElementById('rankagre-share-suboption');

        if (trackCheckbox && shareCheckbox && shareSubopt) {

            // Helper : applique l'état visuel du sous-bloc selon l'état du tracking
            function refreshSuboptionState() {
                var trackOn = trackCheckbox.checked;
                if (trackOn) {
                    shareSubopt.classList.remove('rankagre-suboption-disabled');
                    shareCheckbox.disabled = false;
                } else {
                    shareSubopt.classList.add('rankagre-suboption-disabled');
                    shareCheckbox.disabled = true;
                    // Décocher silencieusement le partage si tracking est OFF
                    // (le sanitize côté serveur fera la même chose au submit)
                    shareCheckbox.checked = false;
                }
            }

            // Quand on change le tracking, on met à jour le sous-bloc
            trackCheckbox.addEventListener('change', function () {
                refreshSuboptionState();
            });

            // Si l'utilisateur tente de cocher le partage alors que tracking est OFF,
            // on coche aussi le tracking automatiquement (couplage ascendant côté UI).
            // Le sanitize serveur ferait pareil au submit, mais on le fait dès le clic
            // pour que l'utilisateur voie clairement que les deux sont liées.
            shareCheckbox.addEventListener('change', function () {
                if (shareCheckbox.checked && !trackCheckbox.checked) {
                    trackCheckbox.checked = true;
                    refreshSuboptionState();
                }
            });

            // État initial : reflète l'état actuel (au cas où les checkboxes
            // arriveraient dans un état incohérent suite à un bug ou un import)
            refreshSuboptionState();
        }

        // === NAVIGATION INTER-ONGLETS =============================================

        var gotoLinks = document.querySelectorAll('[data-rankagre-goto-tab]');
        Array.prototype.forEach.call(gotoLinks, function (link) {
            link.addEventListener('click', function (e) {
                var targetTab = link.getAttribute('data-rankagre-goto-tab');
                if (!targetTab) return;

                // Cherche le bouton d'onglet correspondant et le clique
                var tabButton = document.querySelector(
                    '.rankagre-tab[data-rankagre-tab="' + targetTab + '"]'
                );
                if (tabButton) {
                    e.preventDefault();
                    tabButton.click();

                    // Si on doit scroller vers un élément, on attend que l'onglet
                    // soit visible puis on scrolle
                    var scrollTarget = link.getAttribute('data-rankagre-scroll-to');
                    if (scrollTarget) {
                        setTimeout(function () {
                            var el = document.getElementById(scrollTarget);
                            if (el) {
                                el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                                // Highlight bref pour attirer l'attention
                                var origBg = el.style.backgroundColor;
                                el.style.transition = 'background-color 0.4s';
                                el.style.backgroundColor = '#fffbef';
                                setTimeout(function () {
                                    el.style.backgroundColor = origBg;
                                }, 1200);
                            }
                        }, 100);
                    }
                }
            });
        });

        // === v0.9.997 : suppression des anciens handlers de toggle observatoire ====
        //
        // En v0.9.992-996, le toggle "Partage actif" / "Activer le partage" était
        // un <button> personnalisé qui nécessitait un JS handler pour intercepter
        // le clic et déclencher la navigation vers l'URL nonce-protégée.
        //
        // En v0.9.997, le toggle est devenu une row cliquable de type <a href>
        // (pattern inspiré du tableau des bots). Le navigateur gère nativement
        // la navigation sur clic, plus besoin de JS dédié.
        //
        // Conservé en référence dans le changelog ; les anciennes URLs nonces
        // restent valides côté serveur, le HTML <a> les utilise directement
        // dans son href.
    });
})();
