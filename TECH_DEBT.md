# Dette technique — Megaservice Theme

Liste vivante des hacks, raccourcis, et optimisations à reprendre quand le projet aura le temps. Ajouter une entrée à chaque fois qu'on choisit pragma sur clean.

**Format** : titre, contexte, impact, fix proposé, statut.

---

## 🟡 Module microfiches — collation tables ms_* alignée sur PrestaShop a posteriori

**Fichier** : [modules/megaservice_microfiches/sql/install.sql](modules/megaservice_microfiches/sql/install.sql) + [migration 002](modules/megaservice_microfiches/sql/migrations/002_align_collation_with_prestashop.sql)

**Contexte** : l'install.sql initial utilisait `utf8mb4_unicode_ci` (choix "moderne", trié plus correctement). PrestaShop 8 utilise `utf8mb4_general_ci` pour toutes ses tables natives. MySQL refuse de comparer 2 chaînes avec collations différentes → tout JOIN entre nos `ms_*` et les `ps_*` natives planterait avec `#1267 Illegal mix of collations`.

**Détecté** quand on a voulu mesurer combien de nos `article_ref` matchent des `ps_product.reference` (préparation PR8 rematching).

**Fix appliqué** :
1. `install.sql` : 4 occurrences `utf8mb4_unicode_ci` → `utf8mb4_general_ci`
2. `sql/migrations/002_align_collation_with_prestashop.sql` : 4 `ALTER TABLE` à exécuter manuellement en phpMyAdmin sur les bases déjà installées (préprod)
3. Aucun changement code PHP : les jointures avec `ps_*` deviendront possibles sans `COLLATE` forcé après migration

**Statut** : 🟢 corrigé en code et schéma. Migration manuelle requise sur préprod.

---

## 🟡 Module microfiches — UNIQUE KEY hotspot sous-spécifiée dans le brief (corrigée a posteriori)

**Fichier** : [modules/megaservice_microfiches/sql/install.sql](modules/megaservice_microfiches/sql/install.sql) + [migration 001](modules/megaservice_microfiches/sql/migrations/001_hotspot_unique_with_position.sql)

**Contexte** : le brief §4.3 spécifiait la clé fonctionnelle d'un hotspot comme `(id_microfiche, article_ref, sequence_number)`. Mesure réelle sur le 1er CSV testé (F0403X7.csv = GASGAS EC 300 2024, 1466 hotspots) :
- 1250 clés uniques selon la spec brief
- 1463 clés uniques en incluant `position_x` + `position_y`
- **→ 213 hotspots (14.5%) silencieusement écrasés** par le INSERT ON DUPLICATE KEY UPDATE

**Cause racine** : une même pièce numérotée (ex. vis M6 "10") peut apparaître plusieurs fois sur une vue éclatée à des endroits visuels différents (jusqu'à 9 fois pour les vis répétitives du moteur). Chaque occurrence est un vrai hotspot cliquable distinct.

**Fix appliqué** (commit qui suit la mesure) :
1. `install.sql` : `UNIQUE KEY uk_hotspot_naturel` étendue à 5 colonnes (ajout position_x, position_y)
2. `sql/migrations/001_hotspot_unique_with_position.sql` : script `ALTER TABLE` pour les installs déjà en place (préprod, prod future). À exécuter manuellement via phpMyAdmin.
3. Aucun changement code PHP : `MicrofichesImporter::upsertHotspot()` n'est pas impacté (le SQL ON DUPLICATE KEY UPDATE marche identiquement avec la nouvelle clé).

**Impact résiduel** : la doc du brief §4.3 reste à corriger côté MSS — la spec officielle devrait inclure la position dans la clé naturelle.

**Statut** : 🟢 corrigé en code et schéma. Migration manuelle requise sur les bases déjà installées (préprod en attente d'exécution au moment de cet ajout).

---

## 🟠 Module Powerparts — panneau BO injecté en JS au lieu d'un onglet Symfony natif

**Fichier** : [modules/megaservice_relations/views/js/admin-product-relations.js](modules/megaservice_relations/views/js/admin-product-relations.js)

**Contexte** : Le panneau "Relations Powerparts" est rendu via une injection JS depuis le hook `displayBackOfficeHeader`. Le JS détecte la page produit via URL (`/products-v2/<id>/edit`), fetch les données via AJAX, et injecte le HTML dans le DOM sous le bloc "Produits associés".

Pourquoi : les hooks "Step" (`displayAdminProductsMainStepLeftColumnBottom` etc.) ne dispatchent pas vers les modules legacy dans la page produit moderne PS 8 — `LegacyHookSubscriber` a un comportement inconsistant. On a tenté d'injecter un fake onglet dans la nav Vue mais c'était un hack fragile.

**Impact** : Fonctionne, mais :
- Le panneau n'est pas un vrai onglet natif (UX inférieure : pas dans la nav, faut scroller)
- Dépend du DOM de la page produit (selectors `#related-product` etc.) — peut casser à la prochaine montée de version PS
- Le module ajoute une requête AJAX au load de chaque page produit BO (pas que Powerparts) pour le check `getState`

**Fix proposé** : Symfony Form Type Extension (option A) — la VRAIE manière PS 8 :
1. `config/services.yml` enregistrant l'extension comme service
2. `MegaserviceProductFormTypeExtension extends AbstractTypeExtension` qui ajoute une section au form Product
3. `ProductFormDataProvider` qui charge nos données dans le form
4. Twig template qui rend le panneau dans la nav d'onglets native (Vue gère la réactivité)
5. Wire form submission

**Effort** : ~2h de session active (1h best case, 3h si on tombe sur des bugs PS 8). Investissement qui paie sur le long terme : zéro hack, zéro fragilité aux montées de version PS, pattern réutilisable pour de futurs modules.

**Statut** : 🟠 noté — à faire quand on aura un créneau dédié.

---

## 🟡 Fake data fallback dans ProductController override

**Fichier** : [override/controllers/front/ProductController.php](override/controllers/front/ProductController.php)

**Contexte** : Quand un produit Powerparts n'a aucune relation définie en BDD, le controller retombe sur de la fake data (12 produits aléatoires du shop) pour garder du visuel pendant l'intégration.

**Impact** : Pendant qu'on saisit les vraies relations en BO, certaines pages produit affichent des relations bidon. Pas grave en dev, mais à retirer en prod.

**Fix proposé** : Supprimer les méthodes `fetchFakeProductIds()`, `presentProductsByIds()`, `buildSpareRows()` et le fallback dans `assignPowerpartsTabs()`. Une fois retiré, les tabs vides afficheront simplement "Aucune pièce..." comme prévu.

**Statut** : 🟡 à retirer quand toutes les relations Powerparts seront en BDD.

---

## 🟢 EventEmitter défensif sur `window.prestashop`

**Fichier** : [megaservice/assets/js/app.js](megaservice/assets/js/app.js#L13)

**Contexte** : On initialise un EventEmitter custom sur `window.prestashop` uniquement si PS ne l'a pas déjà fait. Workaround pour des cas où le système d'events PS n'est pas disponible (ex : les filtres ps_facetedsearch qui en dépendent).

**Impact** : Aucun bug actuel, mais une nouvelle version de PS pourrait gérer ça nativement et notre shim deviendrait redondant.

**Fix proposé** : à terme, vérifier si on peut le retirer (test : enlever le shim, voir si les events PS fonctionnent toujours).

**Statut** : 🟢 monitoring — à recontrôler à chaque montée de version PS.

---

## 🟡 SQL inline avec interpolation au lieu de prepared statements

**Fichiers** : plusieurs (overrides + module)

**Contexte** : Toutes les requêtes SQL custom utilisent l'API legacy `Db::getInstance()->getValue()` / `executeS()` avec interpolation directe via `(int)` et `pSQL()`. PS supporte aussi un fluent builder `DbQuery` plus moderne.

**Impact** : Sécurité OK (les casts/escapes sont là), mais lisibilité moindre et plus exposé aux fautes de frappe (ex : oublier un `pSQL()` introduit une SQL injection).

**Fix proposé** : migrer vers `DbQuery` builder ou Doctrine DBAL pour les requêtes custom non-triviales.

**Statut** : 🟡 lift-and-shift quand on touchera ces fichiers.

---

## 🟡 `isProductInPowerpartsSubtree` dupliqué + `$POWERPARTS_ROOT_IDS` en dur

**Fichiers** :
- [override/controllers/front/ProductController.php](override/controllers/front/ProductController.php)
- [modules/megaservice_relations/megaservice_relations.php](modules/megaservice_relations/megaservice_relations.php)

**Contexte** : La logique "ce produit appartient-il à la sous-arborescence Powerparts ?" est dupliquée dans deux fichiers, avec une constante `$POWERPARTS_ROOT_IDS = [41]` également dupliquée. Si on ajoute une nouvelle catégorie racine demain, faut modifier deux endroits.

**Impact** : DRY violation, risque d'incohérence (une racine ajoutée d'un côté mais pas de l'autre = comportement différent front vs BO).

**Fix proposé** :
- Centraliser la logique dans `MsProductRelationService::isInPowerpartsSubtree($idProduct)`
- Le ProductController override appelle ce service via `loadRelationService()` (déjà en place)
- Exposer `$POWERPARTS_ROOT_IDS` via `Configuration::get('MS_POWERPARTS_ROOT_IDS')` configurable depuis le BO

**Effort** : 30 min.

**Statut** : 🟡 cleanup mécanique, à faire quand on touchera l'un des deux fichiers.

---

## 🟠 Wishlist delete bypasse le modal Delete du module blockwishlist

**Fichier** : [megaservice/assets/js/wishlist.js](megaservice/assets/js/wishlist.js)

**Contexte** : Sur la page wishlist view, le bouton poubelle de chaque item devrait normalement émettre un event `showDeleteWishlist` capté par un composant Vue `Delete` qui ouvre une modal de confirmation. Mais ce composant n'est pas monté sur cette page (l'override template `products-list.tpl` n'inclut pas la modal).

On contourne avec un handler JS qui fait du direct-AJAX vers `deleteProductFromWishList` (sans confirmation modale).

**Impact** :
- Si le module blockwishlist se met à jour et change l'API endpoint ou le format de params, on doit réadapter
- Pas de UX de confirmation avant suppression (clic = produit perdu si erreur)
- Extraction de `id_product` par regex sur l'URL — fragile (cf. entrée séparée ci-dessous)

**Fix proposé** :
- Override du template `products-list.tpl` pour inclure le composant Delete du module
- OU monter notre propre modal de confirmation custom
- OU au minimum ajouter un `confirm()` natif avant l'AJAX

**Statut** : 🟠 important si le module se met à jour ou si tu veux la confirmation UX.

---

## 🟠 Module admin AJAX endpoint via front controller + cookie auth

**Fichier** : [modules/megaservice_relations/controllers/front/admin.php](modules/megaservice_relations/controllers/front/admin.php)

**Contexte** : Pour les actions AJAX du panneau BO Powerparts (search products, save relations, getState), on utilise un **front module controller** avec auth via `Cookie('psAdmin')->id_employee`. C'est le pattern que utilise le module `an_sidebarcart` aussi.

Cleaner : un vrai Admin Module Controller PS avec sécurité Symfony native (annotations `@AdminSecurity`, services container, etc.).

**Impact** :
- L'auth via cookie psAdmin est valable mais moins robuste que la sécurité Symfony native (pas de CSRF token sur la requête, pas de vérification fine des permissions employee)
- L'URL `/index.php?fc=module&module=...&controller=admin` pollue les routes front
- Lié à la migration option A (Symfony Form Type Extension)

**Fix proposé** : créer `modules/megaservice_relations/controllers/admin/AdminMegaserviceRelationsController.php` avec routes Symfony, security annotations, Twig templates.

**Effort** : ~1h, à faire en même temps que la migration A.

**Statut** : 🟠 important pour la sécurité long terme — à coupler avec la migration option A.

---

## 🟢 Pattern CSS override systematique pour modules à bundle Vue/React

**Fichiers** : [megaservice/assets/scss/components/_sidebar-cart.scss](megaservice/assets/scss/components/_sidebar-cart.scss), [megaservice/assets/scss/components/_wishlist.scss](megaservice/assets/scss/components/_wishlist.scss)

**Contexte** : Les modules PS modernes (an_sidebarcart, blockwishlist) compilent leurs composants Vue/React via vue-style-loader et **injectent leur CSS dans le `<head>` à runtime** après le chargement du theme.css. La cascade CSS s'applique propriété par propriété, donc même avec une spécificité supérieure, si on n'override pas EXPLICITEMENT chaque propriété déclarée par le bundle, leurs valeurs passent.

→ Notre SCSS pour ces modules contient beaucoup de redéclarations explicites de `flex-direction`, `width`, `max-width`, `position`, `margin`, etc.

**Impact** :
- Pas vraiment fixable côté thème (c'est inhérent au bundling Vue)
- Mais documenté dans `~/.claude/projects/.../memory/feedback_ps_module_vue_bundles.md` pour pas se faire piéger à nouveau
- À chaque nouveau module à styler avec un bundle, faut dump leurs règles CSS et override propriété par propriété

**Statut** : 🟢 monitoring — pattern à reconnaître quand on intègre un nouveau module.

---

## 🟡 Extraction `id_product` par regex sur l'URL produit

**Fichier** : [megaservice/assets/js/wishlist.js](megaservice/assets/js/wishlist.js)

**Contexte** : Dans le handler delete, on récupère l'`id_product` du produit à supprimer en regexant l'URL du link `/(\d+)-[^\/]+\.html`. C'était la solution rapide quand on a découvert que Vue avait viré le `data-list-id` original.

**Impact** :
- Dépend du format d'URL PS standard (`<id>-<slug>.html`)
- Si tu actives un autre format d'URL ou un module qui réécrit, ça casse silencieusement (delete ne marche plus, sans message d'erreur clair)

**Fix proposé** : ajouter un attribut `data-id-product` sur l'élément `.cart-product-line` côté template du module wishlist (override). Le JS lit l'attribut directement.

**Effort** : 15 min.

**Statut** : 🟡 à fixer la prochaine fois qu'on touche le wishlist.

---

## 🟢 `find -delete || true` dans deploy.yml clear cache

**Fichier** : [.github/workflows/deploy.yml](.github/workflows/deploy.yml)

**Contexte** : Le step "Clear PrestaShop cache" utilise `find ... -delete || true` pour vider `var/cache/`. Le `|| true` empêche le step d'échouer en cas de race condition avec PHP-FPM qui écrit pendant qu'on supprime.

**Impact** : `|| true` avale aussi les VRAIES erreurs (permissions cassées, chemin manquant, SSH down). Si un jour le cache n'est plus vidé, on ne le verra pas dans le CI.

**Fix proposé** : remplacer par un script qui ignore SEULEMENT les erreurs "Directory not empty" / EBUSY :
```bash
find ... -delete 2>&1 | grep -v 'Directory not empty' || true
```
ou utiliser un endpoint PHP qui clear via `Tools::clearCache()` (plus robuste).

**Statut** : 🟢 monitoring — pas grave en l'état mais à reprendre si on a un jour un bug de cache non vidé.

---

## 🔴 Import CSV Powerparts — accepter les refs constructeur au lieu d'`id_product`

**Fichiers** :
- [modules/megaservice_relations/classes/CsvImporter.php](modules/megaservice_relations/classes/CsvImporter.php) (`REQUIRED_COLS`)
- [modules/megaservice_relations/views/templates/admin/config-import.tpl](modules/megaservice_relations/views/templates/admin/config-import.tpl)
- [samples/test-relations-import-29.csv](samples/test-relations-import-29.csv)

**Contexte** : Le CSV exige `id_product_source` / `id_product_target` en integers PS internes. Or les fichiers constructeur (KTM Powerparts notamment) ne contiennent QUE des **références** (SKU `60100978000` etc.) — jamais d'`id_product` PS qui sont des données internes au shop. Sans support des refs, impossible de balancer un CSV constructeur tel quel : il faut un script intermédiaire de mapping `ref → id` à maintenir.

**Impact** :
- Bloquant pour intégrer la data fournisseur réelle (KTM, Husqvarna, GasGas)
- Glue script à maintenir = source d'erreurs (mapping périmé après chaque nouveau produit ajouté)
- Les ids varient entre dev/preprod/prod, les refs sont stables

**Fix proposé** :
1. Renommer les colonnes requises en `ref_source`, `relation_type`, `ref_target` (+ optionnels `position`, `recommended_qty`)
2. **Une seule** requête en début d'import : `SELECT id_product, reference FROM ps_product WHERE reference IN (...)` pour récupérer toutes les refs du CSV en batch
3. Construire la map `[ref => id_product]`, traduire chaque ligne, remonter en erreur les refs absentes (avec n° de ligne + ref invalide)
4. Le reste de la logique (modes append / replace_for_listed / full_replace, dedup) reste identique

**Perf** : meilleures qu'aujourd'hui — 1 SELECT batch au lieu de N `existsProduct()` actuels (un par ligne). Sur un import de 10k lignes : 1 requête vs 10k.

**Effort** : ~1h.

**Statut** : 🔴 max important — bloquant pour l'usage prod. À implémenter avant le premier vrai import constructeur.

---

## 🟡 Import CSV — pas de feedback progressif (progress bar) ni de chunking

**Fichier** : [modules/megaservice_relations/classes/CsvImporter.php](modules/megaservice_relations/classes/CsvImporter.php)

**Contexte** : L'import est synchrone — un POST `/admin?configure=megaservice_relations` traite tout le fichier ligne par ligne en PHP, puis renvoie la page de résultats à la fin. Pas de progress bar, pas de chunking, pas de streaming.

**Impact** :
- Sur un gros fichier (>5k lignes), le navigateur peut hit le `max_execution_time` PHP (30s par défaut) ou un timeout proxy → import partiel et state incohérent (mode `full_replace` particulièrement risqué : la table est vidée puis l'insert plante en cours)
- UX : l'admin attend devant un loader sans savoir si ça avance ou si c'est freezé
- Pas de retry/reprise possible

**Fix proposé** :
- **Court terme** : afficher un loader explicite sur le submit, augmenter `max_execution_time` localement via `set_time_limit(0)` au début de l'import
- **Moyen terme** : chunker l'import en transactions de 500-1000 lignes, exposer un endpoint AJAX `?step=N` que la page poll, afficher une vraie progress bar en frontend (X / Y lignes traitées)
- **Long terme** : queue async (Symfony Messenger ou job PrestaShop) — l'admin upload, reçoit un job id, peut quitter la page, voit le statut au retour

**Effort** : 30 min court terme / 3h moyen terme / 1 jour long terme.

**Statut** : 🟡 à reprendre si on rencontre un timeout sur un vrai import constructeur.

---

## 🟠 Footer — liens hardcodés `href="#"` au lieu de routes dynamiques

**Fichier** : [megaservice/templates/_partials/footer.tpl](megaservice/templates/_partials/footer.tpl)

**Contexte** : Le footer contient 13 liens `href="#"` non câblés à de vraies destinations PS. Tant qu'on n'a pas créé les pages CMS / catégories / politiques côté back-office, on pointe vers `#` pour l'intégration visuelle.

**Liens concernés** :

*Colonne "La Société"* :
- A propos (ligne 35)
- Livraison et retours (ligne 36)
- Blog (ligne 37)
- FAQ (ligne 38)

*Colonne "Catalogue"* :
- Motos neuves (ligne 47)
- Motos d'occasion (ligne 48)
- Equipements pilotes (ligne 49) → catégorie 15 existante (`{$urls.pages.category15}`)
- Pièces d'origines (ligne 50)
- Accessoires powerparts (ligne 51) → catégorie 41 existante
- Sportswear (ligne 52)

*Newsletter (politique GDPR)* :
- "Voir la politique de données personnelles" (ligne 65)

*Barre légale* :
- Conditions générales de vente (ligne 78)
- Mentions légales (ligne 79)
- Politique de confidentialité (ligne 80)
- Vie privée et cookies (ligne 81)

**Impact** :
- Cliquer sur un lien fait défiler en haut de page (pas d'erreur, mais comportement inattendu)
- SEO : Google indexe les liens `#` comme un trou
- Accessibilité : nuit aux lecteurs d'écran
- Légal : les CGV / Mentions légales / Politique de confidentialité sont **obligatoires** côté FR pour un site marchand. À fixer avant la mise en prod.

**Fix proposé** :
1. **Pages catégorie** : remplacer par `{$urls.pages.categoryN}` ou construire l'URL via `{url entity='category' id=N}` quand les ID sont stables (ex: 15 et 41 connus). Idéalement créer une variable Smarty mappée dans un controller pour les autres.
2. **Pages CMS** (CGV, Mentions, RGPD, Cookies, A propos, FAQ, Livraison, Blog) : les créer dans le BO Presta (Design → Pages) puis utiliser `{$urls.pages.cmsN}` ou le widget `ps_linklist` (déjà standard PS) pour rendre la liste dynamiquement.
3. **Newsletter GDPR link** : pointer vers la page CMS "Politique de confidentialité" une fois créée.
4. **À long terme** : remplacer les colonnes hardcodées du footer par le module `ps_linklist` (config dans le BO, plusieurs blocs de liens, multilingue gratuit).

**Effort** : 30 min si toutes les pages CMS existent, ~2h si faut les créer (+ rédaction).

**Statut** : 🟠 important — bloquant pour la mise en prod (légalement et UX). À traiter en priorité avant le go live.

---

## 🟠 Newsletter — formulaire factice non câblé à un service mailing

**Fichier** : [megaservice/templates/_partials/footer.tpl](megaservice/templates/_partials/footer.tpl#L60-L67)

**Contexte** : Le formulaire newsletter du footer (`<form action="{$urls.pages.index}" method="post">`) est purement visuel. Le submit POST vers la home (qui ne traite rien), donc l'inscription n'est **enregistrée nulle part**. Le checkbox GDPR existe mais n'a pas d'effet.

**Impact** :
- Les emails saisis par les visiteurs sont **perdus** (le POST sur l'index n'enregistre rien)
- Promesse contractuelle non tenue : on annonce "-10% sur la 1ère commande" sans mécanisme pour délivrer ni le code promo ni le mail de bienvenue
- Pas de RGPD opt-in tracé (aucune trace consentement) → risque légal si quelqu'un saisit son mail
- Faux positif : un visiteur inscrit pense être abonné mais n'aura jamais de news

**Fix proposé** :
1. **Choisir un service mailing** : Brevo (ex-Sendinblue, fr, gratuit jusqu'à 300 envois/jour), Mailchimp, Mailjet, ConvertKit, etc.
2. **Câbler via API** :
   - **Option A — module PS dédié** : la plupart des services ont un module officiel (`brevo`, `mailchimp` etc.) qui s'occupe de tout (form, double opt-in, sync contacts)
   - **Option B — controller custom** : créer un endpoint front module qui reçoit le POST, valide email + GDPR, fait l'API call vers le service, gère retours d'erreurs / messages de succès
3. **Workflow attendu** :
   - Submit → enregistre dans la liste mailing (status: pending)
   - Email de double opt-in envoyé (RGPD)
   - Au confirm → status: confirmed + email avec code promo `BIENVENUE10`
   - Stockage du consentement (date/IP/version CGV) en BDD pour traçabilité légale

**Effort** : ~2h avec module officiel du service choisi / ~1 jour pour solution custom.

**Statut** : 🟠 important — non bloquant techniquement (le form ne plante pas) mais bloquant fonctionnellement (l'engagement marketing n'est pas tenu) + risque RGPD. À fixer dès qu'un service mailing est choisi.

---

## 🟢 Module microfiches — upload BO des CSV motos (résolu)

**Fichier** : [modules/megaservice_microfiches/megaservice_microfiches.php](modules/megaservice_microfiches/megaservice_microfiches.php) (`getContent()`, `handleUploadAndImport()`)

**Contexte historique** : la 1ʳᵉ version de `getContent()` se contentait de scanner `<PS root>/data/imports/` pour les CSV déposés en SCP/SSH. UX dégradée pour l'admin sans accès shell.

**Résolution** : ajout d'un panneau d'upload (form `multipart/form-data`) qui :
1. Valide l'extension `.csv`
2. Déduit la marque depuis le nom de fichier (via `MotosImporter::deduceMarque`)
3. Déplace le fichier dans `data/imports/<MARQUE>_MOTORCYCLES.csv` (nom canonique)
4. Lance l'import immédiatement et affiche le rapport
5. Affiche les limites PHP (`upload_max_filesize`, `post_max_size`) + mapping clair des codes d'erreur (1=trop volumineux, 3=interrompu, etc.)

**Limites résiduelles** :
- Sur Plesk/hébergement mutualisé, `upload_max_filesize` peut être <32 Mo → l'upload KTM échouera. Il faut alors augmenter via `.htaccess` ou demander à l'hébergeur. L'erreur est explicite.
- Pas de versioning des CSV (un nouvel upload écrase le précédent). Bonus optionnel pour V2 : renommer en `.YYYYMMDD-HHMM.csv` avant écrasement.

**Statut** : 🟢 résolu.

---

## 🟡 Module microfiches — bruit HTML dans les CSV constructeur

**Fichier** : [modules/megaservice_microfiches/classes/importers/MotosImporter.php](modules/megaservice_microfiches/classes/importers/MotosImporter.php) (`buildRow()`)

**Contexte** : Les CSV `KTM_MOTORCYCLES.csv`, `HQV_MOTORCYCLES.csv` et `GASGAS_MOTORCYCLES.csv` fournis par le constructeur contiennent en début de fichier des fragments HTML (lignes `<td style="..."`, `<tr ...>`, `</tr>`) au lieu de vrais rows CSV. Origine probable : copié-collé depuis un export web. L'importer filtre via `^\$M-` sur `MODELNUMBER` et compte ces lignes en `skipped` dans le rapport.

**Impact** :
- Aucun bug fonctionnel : les rows polluées sont silencieusement skippées
- Le compteur "Skippées" du rapport BO peut dérouter l'admin (élevé) — à expliquer dans la doc
- Si la pollution change de forme (ex. autre balise HTML), notre filtre `^\$M-` pourrait laisser passer des rows invalides

**Fix proposé** :
1. Court terme : OK comme tel, le filtre est robuste
2. Idéal : remonter le bug à la source (équipe constructeur / KTM Powerparts) pour qu'ils livrent des CSV propres
3. Alternative : pré-processer le CSV avant import (script awk de nettoyage) — mais alourdit le pipeline pour pas grand-chose

**Statut** : 🟡 monitoring — vérifier que le compteur "skipped" reste cohérent dans le temps.

---

## 🟡 Module microfiches — strip d'accents par table explicite (workaround libiconv BSD macOS)

**Fichier** : [modules/megaservice_microfiches/classes/importers/CsvReader.php](modules/megaservice_microfiches/classes/importers/CsvReader.php) (`stripAccents()`)

**Contexte** : `CsvReader::normalizeHeader()` doit retirer les accents pour canoniser les noms de colonnes (`année` / `annee` / `ANNEE` → `annee`). La méthode standard `iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s)` fonctionne avec GNU libiconv (Linux serveur) mais **strippe silencieusement** les caractères accentués sans les convertir avec la libiconv BSD livrée par macOS — résultat : `année` devient `anne` puis `ann_` après notre regex.

Solution adoptée : table de remplacement PHP explicite (`strtr` sur ~50 caractères latins courants) — déterministe et portable, mais ne couvre que les accents latins (pas le cyrillique, grec, etc., on s'en fout pour des CSV moto FR/EN/DE/ES/IT).

**Impact** :
- Code un peu plus verbeux que `iconv TRANSLIT`
- Couvre les besoins actuels à 100% (validé sur les 3 CSV)
- Ne couvre pas un futur CSV cyrillique / asiatique → pas un sujet sur ce projet

**Fix proposé** : aucun, c'est la bonne solution pour la portabilité dev macOS / prod Linux.

**Statut** : 🟢 résolu, documenté pour mémoire — ne pas "améliorer" en remettant iconv.

---

## 🟡 Module microfiches — modèles KTM 125 LC2/Sting d'avant 2000 tombent en taxonomie 'Autres'

**Fichier** : [modules/megaservice_microfiches/classes/importers/MotosTaxonomy.php](modules/megaservice_microfiches/classes/importers/MotosTaxonomy.php) (`RULES`)

**Contexte** : Le dictionnaire taxonomie du brief §4.2 est conçu pour les modèles modernes (post-2010 grosso modo). Sur les samples on a observé 5 motos KTM des années 1997-1998 qui tombent en `Autres` :
- `125 LC2 100/WEISS`, `125 STING`, `125 LC2 80`, `125 STING/100`, `125 LC2 11KW MIL`

Conforme au brief qui prévoit explicitement de loguer ces motos pour correction manuelle BO (cf. compteur `autresFound` du `MotosImportReport`).

**Impact** :
- Sur l'import complet (~1830 motos), proportion d'`Autres` à mesurer
- Si > 10% : enrichir le dictionnaire (ajouter règles `LC2`, `Sting` → `Enduro` ou `Naked` selon le modèle)
- Sinon : laisser tel quel, corriger via BO (édition manuelle du `type`)

**Fix proposé** : après le 1er import complet, mesurer la proportion et décider. Si patch dictionnaire, ajouter les règles avant `Motocross (SX|MC)` pour ne pas voler des matchs légitimes.

**Statut** : 🟡 à mesurer après import complet sur preprod.

---

## 🔴→🟢 Module microfiches — UNIQUE KEY hotspots basée sur la position vivante défaisait la protection `manually_edited`

**Fichiers** :
- [modules/megaservice_microfiches/sql/migrations/005_hotspot_unique_on_original_position.sql](modules/megaservice_microfiches/sql/migrations/005_hotspot_unique_on_original_position.sql) (fix)
- [modules/megaservice_microfiches/sql/install.sql](modules/megaservice_microfiches/sql/install.sql) (clé alignée)
- [modules/megaservice_microfiches/classes/importers/MicrofichesImporter.php](modules/megaservice_microfiches/classes/importers/MicrofichesImporter.php) (`upsertHotspot`, doc)

**Contexte** : deux décisions livrées séparément se contredisaient.
- Migration 001 / décision archi #5 : `uk_hotspot_naturel` étendue avec `position_x`/`position_y` **vivantes** (pour autoriser une même pièce à plusieurs endroits de la vue éclatée).
- Migration 003 : flag `manually_edited` + `IF(manually_edited=1, ...)` dans le `ON DUPLICATE KEY UPDATE` de `upsertHotspot`, censé protéger les positions déplacées au drag/drop BO contre l'écrasement au réimport CSV.

Or le `ON DUPLICATE` ne se déclenche que si la clé UNIQUE entrante percute une ligne existante. Le save drag/drop BO modifie `position_x`/`position_y` — donc **modifie la clé elle-même**. Au réimport, le CSV porte la position constructeur d'origine : l'INSERT ne percute plus la ligne déplacée → INSERT frais → **doublon** (un hotspot fantôme constructeur réapparaît à côté du déplacé). La branche `TRUE` du `IF` n'était jamais atteinte : la protection 003 était du code mort dès qu'on bougeait un cercle.

**Reproduit en preprod (2026-06-09)** : drag d'un hotspot puis réimport → 2 hotspots pour la même pièce.

**Fix** : rebaser la clé naturelle sur `position_x_original`/`position_y_original` (position constructeur, stable au drag). Le réimport percute alors toujours la bonne ligne → `ON DUPLICATE` → `IF(manually_edited=1,...)` protège enfin la position vivante. L'intention de #5 est préservée (une même pièce à N endroits du CSV = N originaux distincts = N clés distinctes). Migration 005 nettoie aussi les doublons déjà créés (conserve la ligne `manually_edited=1` en priorité) avant le swap de clé.

**Impact** :
- Migration 005 **ponctuelle** (pas idempotente sur le bloc dedup) — à jouer une seule fois sur preprod.
- Edge case non couvert : si un CSV constructeur **repositionne** réellement une pièce (original change), l'ancienne ligne devient orpheline plutôt que d'être updatée — comportement identique à l'ancienne clé, hors scope ici.

**Statut** : 🟢 corrigé en code, ⏳ migration 005 à appliquer sur preprod + retest #5 de bout en bout.

---

## 🔵 Motos — 3e visuel « Accessoires Powerparts » (à implémenter)

**Fichiers concernés (à terme)** : `classes/MsMoto.php`, `sql/install.sql` (+ migration), `controllers/admin/AdminMsMotosController.php` (form upload + listing previews).

**Contexte** : aujourd'hui la moto a 3 champs image (`picture_main`, `picture_cycle`, `picture_moteur`), mais **`picture_main` = `picture_cycle`** (même vue : la moto entière). Le client veut **3 visuels DISTINCTS** par moto :
1. **Cycle** (= la moto entière, aujourd'hui `picture_main` issu du CSV / à terme PR-Visuels)
2. **Moteur** (upload manuel actuel)
3. **Accessoires Powerparts** (NOUVEAU — visuel des accessoires Powerparts pour la moto)

**À faire** :
- Ajouter un champ `picture_powerparts` (ou repurposer `picture_cycle` qui fait doublon avec `picture_main`) → décider du modèle à l'implémentation.
- Câbler l'upload BO + les previews listing pour ce 3e visuel.
- Clarifier au passage la redondance `picture_main`/`picture_cycle`.

**Statut** : 🔵 à implémenter — pas urgent, consigné le 2026-06-24.

---

## 🔵 Visuels motos — import en masse (à implémenter)

**Fichier concerné (à terme)** : `controllers/admin/AdminMsMotosController.php` (ou page `getContent` dédiée).

**Contexte** : les visuels moto (`cycle`, `moteur`, et bientôt `powerparts`) s'uploadent **un par un** depuis la fiche moto BO. Sur **1 817 motos**, c'est ingérable à la main.

**À faire** : un **import en masse** des visuels (sur le modèle du ZIP microfiches déjà en place) :
- Upload d'un ZIP d'images, nommées par convention (ex. `<serial>_cycle.png`, `<serial>_moteur.png`, `<serial>_powerparts.png`), rangées dans `img/ms_moto/<id_moto>/`.
- Pivot par `serial_constructeur` (ou `modelnumber`) pour rattacher chaque image à sa moto.
- Rapport d'import (matchées / orphelines / ignorées), comme l'upload microfiches.

**Statut** : 🔵 à implémenter — dépend aussi de PR-Visuels (URLs MSS) pour le visuel principal. Consigné le 2026-06-24.

---

## 🔵 Listings BO — lien « voir la page publique » (à implémenter)

**Fichiers concernés (à terme)** : `controllers/admin/AdminMsMotosController.php`, `controllers/admin/AdminMsMicrofichesController.php`.

**Contexte** : depuis les listings BO, pas de moyen rapide d'ouvrir la **vue publique** (front) d'une moto ou d'une microfiche pour vérifier le rendu.

**À faire** : ajouter dans chaque listing une **colonne / action « Voir sur le site »** :
- Motos → lien vers la PLP : `getModuleLink('megaservice_microfiches', 'moto', ['id_moto' => …])`
- Microfiches → lien vers la PDP : `getModuleLink('megaservice_microfiches', 'microfiche', ['id_microfiche' => …])`
- Ouverture dans un nouvel onglet.

Quick win : les front controllers + `getModuleLink` existent déjà, il ne reste qu'à poser le lien dans les fields_list.

**Statut** : 🔵 à implémenter — facile, consigné le 2026-06-24.

---

## 🔵 Visuel moto EveryParts non poussé sur la fiche véhicule (à investiguer)

**Périmètre** : intégration **EveryParts ↔ serveur Megaservice** (hors de notre module microfiches).

**Contexte** : le visuel moto importé dans EveryParts n'apparaît pas sur la fiche véhicule. Hypothèse everyparts : une **restriction côté notre serveur** empêcherait la copie/le push de l'image quand leur panel l'envoie. **Non bloquant pour le POC** (juste pas joli), remonté le 2026-06-25.

**Important** : nos visuels moto (`picture_main` / `picture_cycle` / `picture_moteur` sur `ms_moto`, upload via `AdminMsMotosController`) sont **indépendants** de l'image véhicule EveryParts — l'image poussée **ne transite pas par notre module**.

**À investiguer (par mécanisme de push)** :
- **URL référencée** → hotlink/referrer protection, ou **mixed content** (image en `http` sur page `https` → bloquée navigateur).
- **Copie fichier** → **permissions d'écriture** du dossier cible (owner/chmod).
- **Upload HTTP/API** → limites PHP (`upload_max_filesize` / `post_max_size`), **WAF/ModSecurity**, règles `.htaccess`/nginx sur `img/`.

**Test rapide** : ouvrir l'URL de l'image en direct (200 vs 403/404) + console navigateur sur la fiche véhicule (mixed-content / 403).

**Statut** : 🔵 à investiguer avec EveryParts + hébergeur — pas urgent, consigné le 2026-06-25.

---

## 🔴→🟢 Preprod est une cible unique — le dernier déploiement gagne (RÉSOLU le 2026-08-28)

**Fichiers** : [.github/workflows/deploy.yml](.github/workflows/deploy.yml)

**Contexte** : le sélecteur moto dynamique (cascade AJAX `selectordata`) vit sur `feat/product-mountability` (`059bde0`, `ef483f2` du 2026-07-28) et **n'a jamais été mergé dans `main`**. `main` porte encore la maquette d'avril 2026 avec marques/années/gammes en dur et un submit sans redirection.

Or `deploy.yml` déploie vers **une seule cible** (`megaserviceshop.nuttyguru.com`) et se déclenche **automatiquement sur push `main`**, avec `rsync --delete` sur `megaservice/`. Un déploiement de `main` écrase donc intégralement le thème déployé depuis une branche.

**Constaté le 2026-08-26** :

```
16:21  feat/product-mountability  dispatch  ✓  → sélecteur fonctionnel
16:39  main (2 commits .gitignore) push     ✓  → thème écrasé par la maquette d'avril
```

Deux commits de `.gitignore`, sans le moindre rapport avec le front, ont suffi à casser le sélecteur sur preprod. Diagnostic coûteux : le symptôme (« données démo, valider ne fait rien ») ressemble à une feature jamais câblée, alors que le code était bon.

**Impact** : tant que le sélecteur n'est pas dans `main`, **n'importe quel push sur `main` — doc, `.gitignore`, CI — recasse le sélecteur sur preprod**. Il faut alors redispatcher la branche à la main.

**Fix proposé** (par ordre de préférence) :
1. **Merger `feat/product-mountability` dans `main`** — supprime la divergence à la racine. Fait remonter le SEO + la montabilité en même temps : à valider avant.
2. Séparer les cibles : une preprod par branche, ou un déploiement `main` → prod / branches → preprod.
3. À défaut, garde-fou dans `deploy.yml` : refuser le déploiement auto de `main` tant que `main` est en retard sur la branche de travail.

**Statut** : 🟢 **résolu le 2026-08-28** — les quatre branches (`feat/product-mountability`,
`feat/powerparts-relations`, `feat/microfiches-skeleton`, `feat/replacement-refs`) ont été
fusionnées dans `main`. Il n'existe plus de version concurrente susceptible d'être écrasée par
un déploiement de `main`, donc le piège ne peut plus se déclencher.

La vigilance reste valable pour l'avenir : **toute nouvelle branche longue recrée le risque**
tant que la préprod est une cible de déploiement unique. La cible unique, elle, n'a pas changé.

---

## 🟠 `deploy.sh` local ne déploie que le thème, contrairement à la CI

**Fichiers** : [deploy.sh](deploy.sh) vs [.github/workflows/deploy.yml](.github/workflows/deploy.yml)

**Contexte** : `deploy.sh` rsync **uniquement `megaservice/`**. `deploy.yml` fait quatre choses de plus : `override/`, `modules/`, et un vidage du cache PrestaShop.

**Impact** : un `bash deploy.sh` sur une branche qui ajoute un front controller (cas de `selectordata.php`) pousse le thème **sans le module**. Sur une install qui ne l'a pas déjà, la cascade tombe en 404 — et l'absence de vidage de cache peut masquer un controller pourtant présent, PrestaShop mettant en cache la liste des modules et le routage.

`CLAUDE.md` présente pourtant `bash deploy.sh` comme le déploiement complet, `deploy-css.sh` comme le partiel. C'est faux depuis que le repo embarque `modules/` et `override/`.

**Fix proposé** : aligner `deploy.sh` sur `deploy.yml` (3 rsync + clear cache), ou le supprimer au profit d'un `gh workflow run deploy.yml --ref <branche>`, seul chemin qui garantit l'exhaustivité. Corriger `CLAUDE.md` dans la foulée.

**Note** : la clé SSH de déploiement n'est pas présente sur le poste de dev (elle vit dans les secrets GitHub) — `deploy.sh` échoue donc en `Permission denied (publickey)`. La CI est de fait le seul chemin fonctionnel, ce qui renforce l'option « supprimer ».

**Statut** : 🟠 à corriger, consigné le 2026-08-27.

---

## 🟡 Bundle `theme.js` versionné et désynchronisable de la source

**Fichier** : [megaservice/assets/js/theme.js](megaservice/assets/js/theme.js)

**Contexte** : le bundle webpack est committé dans le dépôt. Le sélecteur dynamique a été committé en source le 2026-07-28 sans que `npm run build` soit relancé : le bundle en dépôt est resté sur son état du 2026-06-25 (`1b0a0d0`) pendant un mois, servant la maquette d'avril alors que la source portait la cascade AJAX.

Sans conséquence sur les déploiements — la CI lance `npm run build` avant de rsync, donc c'est toujours la source qui part. Mais un dépôt où l'artefact de build ment sur l'état de la source rend tout diagnostic trompeur : c'est exactement ce qui a envoyé le debug du sélecteur sur une fausse piste le 2026-08-27.

**Fix proposé** : sortir `megaservice/assets/js/theme.js` et `assets/dist/` du dépôt (`.gitignore`), puisque la CI reconstruit systématiquement. Vérifier au préalable qu'aucun chemin de déploiement ne dépend de l'artefact versionné — `deploy.sh` lance `npm run build` lui aussi, donc a priori non.

**Statut** : 🟡 rebuild ponctuel commité le 2026-08-27 (`1c71058`). Le fond n'est pas traité.

---

## 🟡 Onglet « Recherche par VIN » du sélecteur — résultat en dur

**Fichier** : [megaservice/assets/js/model-selector.js:218](megaservice/assets/js/model-selector.js#L218)

**Contexte** : l'onglet Modèle est câblé sur `selectordata` (cascade réelle sur `ms_moto`). L'onglet VIN, lui, est resté à la maquette : quel que soit le VIN saisi, `showVinResult('KTM 990 RC R Track', vin)` affiche toujours la même moto, puis « Afficher les pièces compatibles » persiste ce libellé faux.

**Impact** : plus trompeur qu'un onglet désactivé — l'utilisateur obtient un résultat d'apparence valide qui ne correspond pas à sa moto.

**Blocage** : le module n'a aucune source VIN. `ms_moto.serial_constructeur` est un serial constructeur, **pas** un VIN ; il n'existe ni table de correspondance VIN → `id_moto`, ni API constructeur branchée.

**Fix proposé** : à court terme, masquer ou désactiver l'onglet VIN avec une mention explicite plutôt que de servir un faux résultat. À terme, statuer sur la source (table d'équivalence importée, ou API constructeur) — décision produit, pas technique.

**Statut** : 🟡 à trancher, consigné le 2026-08-27.

---

## 🟡 Docs microfiches périmées — « périmètre EveryParts » sur un sélecteur développé en interne

**Fichiers** : [docs/microfiches/STATUS.md:25](docs/microfiches/STATUS.md#L25), [docs/microfiches/STATUS.md:90](docs/microfiches/STATUS.md#L90), [docs/microfiches/RECAP_2026-06-26.md:95](docs/microfiches/RECAP_2026-06-26.md#L95), [modules/megaservice_microfiches/controllers/front/moto.php:8-10](modules/megaservice_microfiches/controllers/front/moto.php#L8-L10)

**Contexte** : les docs de juin 2026 affirment que le garage / sélecteur de modèle est **construit par EveryParts** et « qu'on ne le câble pas ». Le commentaire d'en-tête de `moto.php` porte le même contrat. EveryParts a depuis été abandonné et le sélecteur développé en interne le 2026-07-28 — sans que docs ni commentaire soient mis à jour.

**Impact** : trois sources concordantes affirment qu'une feature est hors périmètre alors qu'elle est livrée. Le debug du 2026-08-27 a conclu à tort « jamais câblé, c'est normal » sur la foi de ces docs. La memory `project_garage_everyparts` qu'elles citent n'existe plus, donc la décision d'origine n'est même plus vérifiable.

**Fix proposé** : marquer la décision EveryParts comme abandonnée dans `STATUS.md` et `RECAP_2026-06-26.md`, réécrire le bloc de commentaire de `moto.php` pour décrire le vrai contrat (`selectordata` → URL hub), et purger les mentions EveryParts qui ne concernent plus que le sujet visuel moto.

**Statut** : 🟡 à corriger, consigné le 2026-08-27.

---

## 🔴 Caractéristiques produit — doublons recréés à chaque import, nettoyage manuel

**Fichier** : [data/sql/2026-08-28_dedupe_feature_values.sql](data/sql/2026-08-28_dedupe_feature_values.sql)

**Contexte** : constaté le 28/08/2026 sur la fiche produit — la caractéristique « Pratique / Cross » sortait jusqu'à 20 fois dans la fiche technique. Mesure sur la préprod : 8 873 couples produit/caractéristique en doublon, **10 212 affectations en trop sur 52 242**, soit 19,5 % du catalogue.

**Cause racine** : l'import affecte les caractéristiques par leur libellé et non par leur `id_feature_value`. PrestaShop crée alors une nouvelle valeur à chaque passage au lieu de réutiliser l'existante, et empile une affectation de plus sur le produit. Le pire cas (20) correspond au nombre de relances d'import subies par le lot, pas à une défaillance aléatoire.

**Périmètre** : les 2 seules caractéristiques importées à ce jour sont touchées — « Pratique » (41 913 produits, 10 173 lignes en trop) et « Nombre de dents » (117 produits, 39 lignes). Ce n'est donc pas un mapping isolé : le problème grandira mécaniquement à chaque caractéristique ajoutée au périmètre.

**Fix appliqué** : script SQL de déduplication, exécuté une fois sur la préprod le 28/08 — vérification à 0 ligne restante. Il repointe les affectations sur la valeur la plus ancienne de chaque libellé puis supprime les doublons orphelins. Il est **idempotent**, donc rejouable après chaque import.

**Ce qui reste à faire** : la cause n'est pas corrigée. Aucun de nos modules n'écrit de caractéristiques (vérifié par grep sur `modules/` et `override/`) : le coupable est **`ba_importer` v1.1.33**, le module d'import du catalogue (absent du repo, présent uniquement sur le serveur).

**Réglage en cause** : les 6 profils d'import stockés dans `ps_ba_importer_config` portent tous `"fea_exist":"0"`, alors que `"manu_exist"` et `"sup_exist"` sont à `"1"`. Ces drapeaux commandent la réutilisation de l'entité existante : fabricants et fournisseurs sont réutilisés, les caractéristiques non — donc recréées à chaque passage. Ça explique que seules les caractéristiques dupliquent, et jamais les fabricants.

Sémantique déduite de la config et du comportement observé, pas du code du module (non lisible depuis le repo). À confirmer sur la case correspondante de l'étape 1 du module, puis à passer à `1` **sur les 6 profils**.

Note : les mappings de colonnes sont écrasés en place à chaque édition (`date_up`), il est donc inutile de chercher quel profil a écrit « Pratique » — aucun ne la mappe encore aujourd'hui.

**Statut** : 🔴 données nettoyées, cause ouverte. Rejouer le script après chaque import catalogue.

---

## 🟠 ps_facetedsearch 4.0.2 — un fichier du module tiers est patché dans le dépôt

**Fichiers** : [modules/ps_facetedsearch/src/Product/Search.php](modules/ps_facetedsearch/src/Product/Search.php), [modules/ps_facetedsearch/src/Product/SearchProvider.php](modules/ps_facetedsearch/src/Product/SearchProvider.php)

**Contexte** : `addControllerSpecificFilters()` se terminait par le `Hook::exec('actionFacetedSearchFilters')` qui permet aux modules tiers d'ajouter leurs filtres. Mais son premier bloc contenait :

```php
if ($this->query->getQueryType() == 'category') {
    if (!empty($this->getSearchAdapter()->getFilter('id_category'))) {
        return;          // sort de TOUTE la méthode
    }
```

Ce `return` ne devait sauter que la pose du filtre catégorie de la page. Il sortait de la méthode et sautait le `Hook::exec` final. Conséquence : **dès qu'une facette Catégories était cochée, aucun module tiers ne pouvait plus filtrer**.

**Impact constaté** : sur `/41-accessoires-powerparts?moto=…&q=Catégories-Bagagerie`, la compatibilité moto disparaissait — 100 pièces listées au lieu de 3, toutes badgées « Compatible ». Les facettes Marque, Prix et Disponibilité n'étaient pas touchées : elles ne posent pas de filtre `id_category`.

**Fix appliqué** : la condition est fusionnée dans le `if` englobant, on ne saute plus que le bloc concerné. Le fichier est versionné dans le dépôt et la CI l'écrase sur le serveur (`rsync modules/` sans `--delete`).

**Dette** : on épingle un fichier d'un module natif PrestaShop.
- Une mise à jour de ps_facetedsearch depuis le back-office sera **réécrasée par notre copie 4.0.2 au déploiement suivant**.
- À faire avant toute montée de version : vérifier si le `return` est corrigé en amont, et supprimer `modules/ps_facetedsearch/` du dépôt si oui.
- À remonter à PrestaShop : le bug casse le hook documenté pour tous les modules tiers.

**Second patch, même module — compteurs des facettes** : `SearchProvider::generateCacheKeyForQuery()` construit le hash du cache de bloc à partir de la boutique, la devise, la langue, le pays, le contrôleur et les facettes cochées. Rien n'y représente une restriction posée par un module tiers. Deux pages dont la population diffère partageaient donc le même bloc en cache : la colonne de gauche affichait « Bagagerie (100) » sur une page filtrée moto où la catégorie ne contient rien — clic → « Aucun produit ».

Ajouter la moto au hash aurait multiplié les entrées par le nombre de motos (405). On désactive plutôt le cache de bloc quand la population initiale porte un filtre `id_product` posé par un tiers : seules ces pages recalculent leur bloc.

**Statut** : 🟠 actif — à réévaluer à chaque mise à jour de ps_facetedsearch.

---

## 🟠 Règle de taxe FR 20 % appliquée en SQL, hors import — les nouveaux produits repartent à 0

**Contexte** : le 24/09, les 47 916 produits étaient à `id_tax_rules_group = 0` (aucune TVA). Correctif passé à la main sur `ps_product_shop` **et** `ps_product` (règle 1 « FR Taux standard (20%) »), sauvegardes `ps_product_shop_bak_20260924_tax` / `ps_product_bak_20260924_tax`. Prix en base = HT.

**Pourquoi c'est de la dette** : aucun des 3 profils `ba_importer` (8 « Test produit variable AC », 10 « Import Images », 11 « MAJ_CONSTRUCTEUR ») ne mappe la colonne `price_id_tax_rules_group` (ni `priceintax`). Constaté en lisant `ba_step2` et le code du module.
- **Produits existants** : l'import relit le groupe du produit et n'écrit `id_tax_rules_group` que s'il est non nul → les 47 916 gardent la règle 1. *(Lecture du code, non testé sur un import réel.)*
- **Produits NOUVEAUX créés par l'import** : aucune source pour la taxe → ils arrivent à 0, donc sans TVA.

**Fix proposé** (au choix) :
1. Ajouter une colonne « règle de taxe » (valeur 1) au fichier d'import et la mapper sur `price_id_tax_rules_group` dans le profil produit (8) — la source propre.
2. À défaut, rejouer après chaque import : `UPDATE ps_product_shop SET id_tax_rules_group = 1 WHERE id_tax_rules_group = 0;` idem sur `ps_product`.

**À faire après tout changement de règle de taxe** : vider le cache PS, relancer `ps_facetedsearch-price-indexer.php` (bornes du filtre de prix).

**Statut** : 🟠 actif tant que le profil d'import n'apporte pas la règle.

---

## 🟡 Mixin `transition()` — toute transition à deux propriétés est silencieusement morte

**Fichier** : [megaservice/assets/scss/settings/_mixins.scss](megaservice/assets/scss/settings/_mixins.scss)

**Contexte** : le mixin prend des paramètres **positionnels** :

```scss
@mixin transition($props: all, $duration: $transition-speed, $easing: ease) {
  transition: $props $duration $easing;
}
```

Appelé avec deux propriétés — `@include transition(background, color)` — la deuxième est prise pour la **durée**. La règle produite est `transition: background color ease`, invalide : le navigateur la jette, et **l'animation ne joue pas du tout**. L'appel paraît correct à la lecture, d'où le fait que personne ne l'ait vu.

**Mesuré au 25/09 sur `assets/dist/app.css` : 31 règles dans ce cas.** Exemples : `transition:background color ease`, `transition:background-color border-color ease`, `transition:border-color background ease`.

**Contourné, pas corrigé** : la carte visuelle (`visual-card-bg`) écrit sa transition à la main plutôt que d'appeler le mixin, avec le commentaire qui explique pourquoi.

**Fix proposé** : rendre le mixin variadique et composer chaque propriété avec la durée et l'easing.

```scss
@mixin transition($props...) {
  $out: ();
  @each $p in $props {
    $out: append($out, #{$p} $transition-speed ease, comma);
  }
  transition: $out;
}
```

**Pourquoi ce n'est pas fait** : le correctif ferait s'animer d'un coup 31 survols aujourd'hui instantanés, dans le header, les boutons, les filtres et les cartes. C'est un changement de ressenti sur tout le thème — à faire en connaissance de cause et à valider visuellement, pas en passant.

**Statut** : 🟡 actif — à traiter dans une passe dédiée aux animations.

---

## 🟠 Index de recherche natif quasi vide — l'import catalogue ne passe pas par Product::save()

**Contexte** : constaté le 30/09 en regardant comment exposer une recherche par référence. Seuls 38 produits sur 47 918 actifs figuraient dans `ps_search_index`, malgré un réglage de poids correct (`PS_SEARCH_WEIGHT_REF=10`, le plus haut — une référence exacte remonterait en tête si elle était indexée).

> **Index reconstruit depuis.** Mesuré le 08/10 : **47 950 produits indexés**, 73 133 mots, et aucun produit marqué non indexé. La recherche par référence a été validée en préprod sur `00050000024` (poids 10) et sur un libellé. L'écart de 32 au-dessus des 47 918 actifs vient de produits indexés puis désactivés — entrées orphelines sans effet, les résultats étant filtrés sur `active`.
>
> **L'entrée reste ouverte** : la cause n'est pas traitée. Le prochain import catalogue recréera le trou, puisqu'il écrit toujours en SQL sans passer par `Product::save()`.

**Cause** : même famille que les taxes ([entrée dédiée](#-r%C3%A8gle-de-taxe-fr-20--appliqu%C3%A9e-en-sql-hors-import--les-nouveaux-produits-repartent-%C3%A0-0)) et les relations en attente : l'import catalogue écrit directement en SQL et ne déclenche jamais `Product::save()`, le seul point qui réindexe automatiquement un produit pour la recherche.

**Fix appliqué** : [scripts/cli/reindex_search.php](scripts/cli/reindex_search.php) — `Search::indexation(true)`, à relancer après chaque import. Ne modifie aucune donnée produit, seulement l'index (`ps_search_index` / `ps_search_word`).

**Reste à faire** : la recherche native `/recherche?s=<référence>` existe déjà côté PrestaShop (friendly URL `recherche`), mais rien dans le header ne pointe dessus — le bouton `.ms-search-widget__toggle` de `ps_searchbar.tpl` n'a aucun JS ni formulaire associé. À implémenter si le client veut une recherche utilisable depuis le site, pas seulement par URL directe.

**Statut** : 🟠 actif — reindexation manuelle tant que l'import ne marque pas les produits comme non indexés lui-même.

---

## 🟠 Montabilité — serials écartés par la déduplication de l'import motos (table fille ajoutée, non déployée)

**Fichiers** : [modules/megaservice_microfiches/sql/migrations/006_moto_serial_table.sql](modules/megaservice_microfiches/sql/migrations/006_moto_serial_table.sql), [modules/megaservice_microfiches/classes/importers/MotosImporter.php](modules/megaservice_microfiches/classes/importers/MotosImporter.php), [modules/megaservice_mountability/classes/MsMountability.php](modules/megaservice_mountability/classes/MsMountability.php)

**Contexte** : `ms_moto` est dédupliquée par `modelnumber` et ne garde qu'un `serial_constructeur` par modèle. Le fichier de montabilité désigne les motos par serial exact, et le constructeur émet un serial par variante (couleur, assemblage moteur). Mesuré le 22/10 sur la préprod : 1 471 serials pour 971 modèles dans le CSV KTM, soit **500 serials écartés** ; sur **64 modèles** le serial conservé porte moins de références que ses frères (**3 168 références perdues** ; `$M-350EXCFSD` : 14 au lieu de 650, `$M-400EXC2010` : 381 au lieu de 730).

**Ce qui n'était PAS la cause du ticket F9903Z2** : la moto était bien résolue, mais la montabilité KTM chargée le 28/07 ne contenait ni Z2 ni Z9 (rechargée le 22/10 depuis les nouveaux fichiers constructeur, 298 lignes chacune).

**Fix** : table `ms_moto_serial` (serial → id_moto), alimentée par `MotosImporter` pour chaque serial du CSV, dédupliqué ou non. Les jointures de montabilité et du sitemap passent par elle.

**Ordre de mise en prod** : migration 006 (crée la table et la remplit avec les serials déjà en `ms_moto`, donc comportement identique) → déploiement du code → réimport du CSV motos (`scripts/cli/import_motos.php`, non déployé par la CI) pour rattacher les serials frères.

**Limites** :
- Les serials de montabilité absents du CSV motos (≈ 3 865 en KTM) restent non résolus : modèles d'autres marchés ou anciens millésimes, hors portée d'une table fille.
- Non migrés vers la table fille : le pivot des microfiches par nom de fichier (`MicrofichesImporter::resolveMotoId`, `megaservice_microfiches.php`) et le rapprochement VIN (`vinlookup.php`), qui lisent encore `ms_moto.serial_constructeur`.

**Statut** : 🟠 code commité, migration et réimport à passer sur la préprod.

---

## 🟠 ba_importer — FTPS exigé par ftp1.ktm.com, module tiers patché sur le serveur

**Fichiers** : [scripts/cli/patch_ba_importer_ftps.php](scripts/cli/patch_ba_importer_ftps.php) · `modules/ba_importer/ba_importer.php` (l. 745) et `modules/ba_importer/classes/autoimport.php` (l. 110) — **sur le serveur uniquement**, le module n'est pas dans le dépôt.

**Constat (27/11/2026)** : impossible de se connecter à `ftp1.ktm.com` depuis le module. Le serveur (Microsoft FTP Service) **exige FTPS** : en FTP clair, `ftp_login` échoue avec « Policy requires SSL ». `ba_importer` v1.1.33 appelle `ftp_connect()` (FTP clair) sans rien journaliser ; l'import manuel affichait « notftp », l'import automatique échouait en silence. Cyberduck, lui, fonctionnait en FTP/SSL.

**Particularité du compte** : l'identifiant doit contenir l'hôte (`ftp1.ktm.com|Dealer_DI_FR`), sinon « 530 Valid hostname is expected ».

**Correctif** : les deux `ftp_connect()` deviennent `ftp_ssl_connect()` avec repli sur `ftp_connect()`, et `ftp_close()` est étouffé (avertissement « SSL_read on shutdown » propre à IIS, affiché en mode dev). Le script est **idempotent** (`--check`, application, `--revert`), sauvegarde l'original en `*.bak-avant-ftps` et annule si la syntaxe casse.

**Vérifié** : login FTPS OK, 17 fichiers listés, téléchargement complet de `0140_35_Z1_EUR_EN_csv.csv` (13,9 Mo, 69 484 lignes). Le parcours complet du module (clic dans le back-office, import automatique) n'a pas été rejoué de bout en bout.

**Dette** : une mise à jour de `ba_importer` écrase le correctif — **rejouer le script** après toute mise à jour. Le script n'est pas déployé par la CI : à envoyer par `scp`.

**Statut** : 🟠 patch actif sur la préprod.

---

## 🟠 ba_importer — l'auto-appel du module reçoit 401 (HTTP auth du domaine) ; profil n°11 à revoir avant tout import

**Fichiers** : `.htaccess` du site (serveur uniquement, sauvegarde `.htaccess.bak-avant-selfcall`) · `/var/www/vhosts/nuttyguru.com/.htaccess` (parent, root, NON modifié).

**Constat (27/11/2026)** : `ba_importer` enchaîne ses lots en se rappelant lui-même par `curl` sur l'adresse publique, **sans identifiants** (`repeatImporter`, `classes/autoimport.php`). La préprod est protégée par l'auth Basic du `.htaccess` de l'abonnement → l'auto-appel recevait **401** et la chaîne s'arrêtait après le premier lot. nginx consomme l'en-tête `Authorization`, PHP ne peut donc pas le réutiliser.

**Correctif** : le `.htaccess` du site (enfant) remplace les règles d'accès du parent ; on y recopie `valid-user` + les deux IP déjà autorisées et on ajoute l'IP du serveur (`93.90.201.182`). Effet limité à ce site. Vérifié : serveur → lui-même sans identifiants 200 ; depuis l'extérieur sans / avec mauvais mot de passe 401. En production (pas d'auth HTTP) le problème n'existe pas : retirer ce bloc.

**Planification** : le module planifie en heure de Paris (le serveur est en UTC) et exige un appel **toutes les heures** (il remet son drapeau `imported` à zéro entre deux). Créneau saisi dans le module : profil 11, heure 1, tous les jours. La tâche système est **désactivée** (commentée dans le crontab) : voir ci-dessous.

**⚠ Profil n°11 « MAJ_CONSTRUCTEUR_HQV » — à revoir AVANT d'activer** (fichier : liste de prix KTM `0140_35_Z1_EUR_EN_csv.csv`) :
- `update_categories = more_categories` avec `Category = [12, 41, 14, 15, 372]` : chaque produit repéré par sa référence **recevrait ces catégories en plus**, y compris l'ancienne racine PowerParts 41 — alors que l'arbre a été reconstruit sous 533 (cf. scripts `rebuild_accessoires_tree`, `reassign_accessoires_products`).
- Met à jour le prix d'achat fournisseur (`supplier_price_te`), `available_for_order` et la date de disponibilité ; `new_items = Ignore`.
- `product_start = 57500` / `product_end = 69537` : reste d'un import interrompu, à remettre à zéro.
- ~~Le nom du profil dit « HQV », le fichier est KTM.~~ **Corrigé le 30/11** : 0140 = Husqvarna, 0150 = KTM, 1100 = GasGas — les noms de profils 11 / 14 / 15 sont corrects. La liste de catégories ne contient plus la 41 (supprimée le 30/11) et `product_start` / `product_end` sont ignorés avec `import_items = All`.

**Statut** : 🟠 .htaccess corrigé ; import automatique NON activé tant que le profil n'est pas revu.

---

## 🟠 ba_importer — écrase `active` et `visibility` des champs non mappés, et se fige sur une ligne mal formée (garde externe `import_guard.php`)

**Fichiers** : `scripts/cli/import_guard.php` (non déployé par la CI : à envoyer sur le serveur) · `var/import_guard/` (photographie, état du watch ; serveur uniquement).

**Constat (30/11/2026, test des 3 jobs 11 / 14 / 15 sur la préprod)** :
- `ba_importer` v1.1.33 écrit `active = 1` (autoimport.php ~l.1387, 1596) et `visibility = 'both'` (~l.866, 1416, 1605) sur tout produit mis à jour, même si ces champs ne sont pas mappés. Mesuré : 7 produits inactifs réactivés, 494 archives (486 dans le module de remplacement, catégorie 533) repassées de « search » à « partout ».
- Une ligne mal formée du fichier constructeur (HQV, ligne 57 800, nom contenant `\";EUR"`, colonnes décalées) fige l'import : `is_run` reste à 1, la reprise rejoue le même lot, aucune ligne d'erreur dans les journaux du module. La reprise automatique du module est inopérante ici (`update_at` vide).
- Les journaux du module grossissent d'environ un million de lignes par nuit pour les 3 jobs : prévoir une purge.

**Choix** : ne pas patcher le module (peur des mises à jour). Le script agit autour : `snapshot` (avant les jobs), `restore` (annule uniquement `active` 0→1 et visibilité → « both », pour les produits modifiés depuis la photographie ; simulation par défaut, frein `--max`), `watch` (détecte un job figé ; `--repair --resume` retire les lignes mal formées et relance). Messages envoyés au développeur le 30/11 (FTPS, blocage silencieux, champs non mappés).

**Vérifié** : simulation et écriture sur un produit (remis à l'identique), frein, péremption de la photographie. **Non vérifié** : détection d'un blocage réel (`watch`, `--repair`, `--resume`), planification cron (non installée).

**Dette** : une modification manuelle posant exactement la valeur par défaut entre la photographie et la restauration est annulée ; un produit passé en statut 70 pendant la nuit n'est pas basculé en « recherche seule » ; à retirer si le développeur corrige le module.

**Statut** : 🟠 script prêt et testé en simulation ; cron horaire d'import toujours désactivé.

> **Mise à jour du 16/12/2026.** Ce statut est périmé : le cron horaire (`import_dispatch.php`) et les crons de la garde sont **actifs**. **La garde est pourtant inopérante**, et le job HQV est figé et rejoué chaque heure. Voir l'entrée 🔴 « job HQV figé » plus bas.


---

## 🟠 Accès MySQL distant pour ShopG8 (G8) — MariaDB exposé sur 3306 pour 2 IP, modifications serveur hors dépôt

**Détail complet, procédure et retour arrière** : `docs/INFRA_acces_g8_2026-12-03.md`.

**Constat (03/12/2026)** : pour permettre à ShopG8 de lire/écrire dans la préprod, MariaDB écoute désormais sur `0.0.0.0:3306` (avant : `127.0.0.1`) avec TLS auto-signé (expire le 02/12/2029, SAN IP ajouté le 03/12). Le 3306 n'est accessible que depuis `176.139.45.206` et `52.208.172.4` (règle Plesk Firewall « MySQL server »). Compte `g8_sync` par IP, `REQUIRE SSL`, droits par table (24, liste de départ non fournie par G8). Les 2 IP passent aussi le htpasswd (`.htaccess` du site).

**Pièges** : `/etc/mysql/my.cnf` écrase `50-server.cnf` (le `bind-address` doit être changé aux deux endroits) ; les règles du pare-feu se modifient dans Plesk, pas avec ufw/iptables (réécrits) ; l'instance est partagée (15 bases `wp_*`, `psa`) — un redémarrage coupe tout (5 à 15 s) ; le `.htaccess` du site n'est pas versionné.

**Dette** : ~~15 comptes `wp_*` + `everyparts_db` en `Host = '%'`~~ (ramenés en `localhost` le 03/12, `everyparts_db` supprimé, il avait tous les droits sur `mss_ps8`) ; certificat auto-signé (SAN corrigé le 03/12, à renouveler avant 12/2029 ; détruire l'ancienne clé sauvegardée) ; aucune jail fail2ban MariaDB ; certificat à renouveler avant 12/2029 ; compte back-office « G8 » proposé, non créé ; test externe avec G8 non fait ; liste de tables de G8 jamais reçue.

**Mise à jour 18/12/2026 — droits G8 (phase 1 faite, phase 2 en attente)** : G8 signale qu'il manque `ps_attribute_lang` et `ps_product_attribute_combination` en lecture ; la liste du 15/12 avait 17 tables au lieu des 19 de la matrice. Installation G8 constatée comme passée (tables `ps_lien`, `ps_sync_shopG8_log`, colonnes `g7`/`client_g7`), aucune option souscrite → CREATE/ALTER/INDEX à retirer. Jeu de droits plus strict proposé (produits en SELECT seul, `UPDATE(quantity)` sur `ps_stock_available`, marqueurs `g7` seulement sur clients/commandes) : risque de faire échouer la synchro G8 si elle écrit d'autres colonnes, à tester. `SHOW GRANTS` de G8 **non lu** (pas de root). Détail, SQL et questions pour G8 : `docs/g8_droits_2026-12-18/`.

**Mise à jour 23/12/2026** : les deux lectures manquantes (`ps_attribute_lang`, `ps_product_attribute_combination`) sont accordées sur les 2 comptes G8 (SHOW GRANTS 56 → 60 lignes, sauvegarde avant dans `/root/`). Restriction des écritures (sections B à D) toujours en attente. Nouveau point : G8 n'a pas accès au back-office, car aucun compte employé n'a été créé. Pages voulues à obtenir de G8 avant de choisir un profil.

**Statut** : 🟠 en place, non testé depuis l'extérieur.

---

## 🟠 Import motos du 04/12/2026 — doublons historiques KTM, extensions du CSV, classe « Autres »

**Fichiers** : `modules/megaservice_microfiches/classes/importers/MotosImporter.php` (commit « ne renomme pas une ligne historique… »), CSV corrigés (copies hors dépôt, `~/Downloads/motos_mss_prepare/`), images dans `img/ms_moto/detoures/` (serveur uniquement).

**Constat** : (1) 917 motos KTM existaient en double actives (une ligne par couleur + une ligne à couleur vide recréée par l'import du 28/11 sans couleurs) ; l'import plantait sur `uk_modelnumber_couleur` en voulant renommer la ligne vide. Corrigé : la reprise est sautée si la ligne colorée existe, le serial est rattaché à la ligne colorée, la ligne vide est désactivée (906 désactivées). (2) La colonne `picture` des CSV porte des extensions fausses (`,png` sur 1 630 lignes, `.pmg`, `.jpeg`, sans extension) : corrigée dans des copies avant import ; **à faire corriger à la source** sinon le prochain export recasse les photos. (3) 225 motos actives sont classées « Autres » (taxonomie qui ne reconnaît pas les anciens modèles) ; 36 Husqvarna anciens (2005–2012) désactivés car absents du nouvel export ; 98 motos réactivées.

**Dette** : 164 microfiches sont restées sur des lignes historiques désactivées (4 motos) ; 5 motos actives sans image (`$M-250SXFFE2026`, `$M-450SXFFE2026`, `$M-RC390R2020`, `$M-FS4502027`, plus la mini 2008 traitée a posteriori) ; ~21 images détourées automatiquement avec défauts (6 anciennes photos non détourées, 15 avec taches blanches sous la moto) ; détourage par seuil de blanc, pas d'outil dédié.

**Statut** : 🟠 en base et vérifié ; photos à compléter, source à corriger.

---

## 🔴 ba_importer — la création de produit écrit sous un faux id (journal en base + `Insert_ID()`)

**Fichiers** : `modules/ba_importer/ba_importer.php` (`logImport()`, l. 2073 — **serveur uniquement**, module absent du dépôt) · `modules/ba_importer/classes/ajaximport.php` (l. 2158) · contournement : [scripts/cli/run_ba_import.php](scripts/cli/run_ba_import.php) (sous-classe `AjaxImportCli`).

**Constat (16/12/2026, import catalogue v13 en préprod)** : `logImport()` n'écrit plus dans un fichier (ligne `file_put_contents` commentée) mais **insère dans `ps_baimporter_logs`** à chaque étape (~2,9 M lignes). À la création d'un produit, le module lit ensuite `$db->Insert_ID()` et récupère **l'id du journal** (≈ 2,9 M), pas celui du produit. Tout le reste de la création (`product_shop`, `product_lang`, `category_product`, `stock_available`, déclinaisons, caractéristiques) part sous ce faux id : le produit n'existe qu'à moitié (ligne `ps_product` seule, invisible en BO et en front). Le produit n'étant pas retrouvé au passage suivant (la recherche par référence joint `product_shop`), un parent variable est recréé **à chaque ligne de déclinaison**.

Même chemin de code depuis le back-office (`AjaxImport::submitAddDb`) : **tout import ba_importer qui crée des produits est concerné**, pas seulement le pilotage CLI. Les mises à jour de produits existants ne sont pas touchées. Les jobs nocturnes 11/14/15 (`new_items = Ignore`) ne créent rien.

**Dégâts du 16/12** : 67 produits à moitié créés (#143467–#143533 : 49 simples, `A624129910XX` ×4, `A626129910XX` ×4, `SMARTPHONEHÜLLE` ×10) et leurs lignes sous faux id (2 462 530 → 2 918 594). Inventaire : `~/Downloads/MSS_fusion_v13/v3/orphelins_*.tsv` (poste d'Alex). Nettoyage ciblé en attente de feu vert.

**Contournement** : `run_ba_import.php` instancie `AjaxImportCli extends AjaxImport` dont `logImport()` ne fait rien → `Insert_ID()` renvoie bien l'id du produit. Vérifié par un lot en transaction annulée (`--rollback --diag=<réf>`) : produit créé avec `product_shop`, `product_lang`, `stock_available`. **Aucun patch du module.**

**Dette** : un import lancé depuis le BO reste cassé pour les créations. Fix propre à demander au développeur du module (lire `Insert_ID()` juste après l'`INSERT` produit, ou journaliser hors de la connexion courante). Purger `ps_baimporter_logs` (≈ 2,9 M lignes).

**Statut** : 🔴 contourné en CLI uniquement ; BO non corrigé.

---

## 🔴 ba_importer — job HQV figé depuis le 01/12, rejoué chaque heure en forçant `active = 1` ; `import_guard` inopérant

**Fichiers** :
- `modules/ba_importer/classes/autoimport.php` l. 38 et `controllers/front/autoimport.php` : module tiers, **serveur uniquement** ;
- [scripts/cli/import_guard.php](scripts/cli/import_guard.php) l. 161 et 216 ;
- [scripts/cli/import_dispatch.php](scripts/cli/import_dispatch.php) ;
- crontab du serveur.

**Constat (16/12/2026, lecture seule)** :
- **Le scheduler du module est figé depuis le 01/12.** `baautoimpor_is_run = 1` depuis le 01/12 à 04:00 ; `baautoimpor_id_queue = 11,14,15` ; `baautoimpor_product_end = 57502`. Les profils 11, 14 et 15 sont à `imported = 0` et `status_imported = 1`. La remise à zéro automatique du module ne vise que `status_imported = 2`, elle ne se déclenche donc jamais.
- **Le job est rejoué toutes les heures, pas seulement à 1 h.** `funcAutoImport()` reprend un job dès que `product_end` n'est pas vide, même si `is_run` vaut 1. Le cron horaire `import_dispatch.php` rejoue donc **chaque heure** le même lot du profil 11 (HQV, mode `Range`) : les 6 produits #141338 à #141343. Cela représente 2 184 lignes de journal par jour depuis le 02/12.
- **Le module force `active = 1` et `visibility = both`** sur ces 6 produits à chaque passage, même si ces champs ne sont pas mappés (voir l'entrée « écrase `active` et `visibility` » plus haut).
  - *Mesuré le 16/12* : les 4 corrections de visibilité de l'import v14b (8A0072334, 8A0074181, 8A0079067, 8A0086919 → « recherche seule ») ont été **annulées par le passage de 23 h**.
- **KTM (14) et GasGas (15) ne tournent plus depuis le 30/11**, puisqu'ils attendent derrière le job 11 dans la file. Le job HQV ne relit pas non plus son fichier en entier.
- **`import_guard` est inopérant.**
  - `snapshot` refuse de photographier tant que `is_run = 1` (« Un import est en cours (ou figé) »). Il refuse donc toutes les nuits depuis le 01/12.
  - `restore` refuse une photographie de plus de quelques heures (« trop ancienne »).
  - Résultat : aucune protection depuis le 01/12. Le mode `watch` signale bien le blocage, mais seulement par e-mail.

**Risque** :
- Tant que le job est figé, seuls les 6 produits rejoués sont écrasés.
- **Dès qu'il repartira** (remise à zéro manuelle ou correctif du développeur), le job HQV relira le fichier 0140. Il réactivera alors tout produit désactivé présent dans le fichier : par exemple **14 des 18 simples désactivés avec redirection 301 le 16/12**, et les simples 32210X/32220X. La garde n'est pas là pour l'annuler.

**Fix proposé** (dans l'ordre) :
1. **Avant tout redémarrage du scheduler** :
   - prendre une photographie avec `import_guard.php snapshot --force` ;
   - **ou** retirer du fichier constructeur, ou des produits ciblés, les références désactivées volontairement.
2. **Débloquer le scheduler** : remettre `baautoimpor_is_run = 0` et vider `baautoimpor_product_end` / `baautoimpor_id_queue`, une fois la ligne mal formée du fichier HQV (vers la ligne 57 500) écartée. **Décision d'Alex, non faite.**
3. **`import_guard`** :
   - photographier quand même si le blocage dure depuis plus de 24 h, en signalant le cas ;
   - à défaut, exclure explicitement de toute réactivation les produits `redirect_type = 301-product`.
4. **Côté développeur du module** :
   - ne pas écrire `active` ni `visibility` quand ces champs ne sont pas mappés ;
   - remettre à zéro un job dont `product_end` ne bouge plus.

**Statut** : 🔴 constaté, rien de modifié, en attente de décision.

> **Mise à jour du 18/12/2026.** Les 9 coques smartphone converties en déclinaisons (iPhone 15, iPhone 17 / Air, iPhone XR : [docs/RAPPORT_coques_variables.md](docs/RAPPORT_coques_variables.md)) sont dans le même cas.
> - 61712991600 (iPhone XR) est dans le fichier HQV, A62412995001 à 04 et A62612995001 à 04 dans le fichier KTM.
> - Les profils 11, 14 et 15 trouvent le produit par **référence produit** et le mettent à jour avec `active = 1` (l. 1387). Au déblocage du scheduler, ces 9 simples seront réactivés, en plus des 18 du 16/12.
> - Autre effet : **le prix des déclinaisons issues de simples n'est mis à jour par aucun cron**, puisque la mise à jour vise le simple désactivé, pas la déclinaison du parent. Cela vaut pour les 27 références converties.

---

## 🟡 Recherche à facettes — modèle n° 3 « Équipements du motard » complété à la main (SQL), hors back-office

**Tables** : `ps_layered_filter` (modèle n° 3, champ `filters` sérialisé) et `ps_layered_category` (12 catégories : 15, 62, 63, 66, 69, 503 à 507, 512, 526). Rapports : [docs/RAPPORT_filtre_taille.md](docs/RAPPORT_filtre_taille.md) et [docs/RAPPORT_doublons_et_filtre_pointure.md](docs/RAPPORT_doublons_et_filtre_pointure.md).

**Constat (16/12/2026)** : le modèle n° 3 ne contenait aucun filtre d'attribut. Les catégories Équipement du motard n'avaient donc ni « Taille » ni « Pointure » (par exemple #69 et #526).

**Choix** : ajout par SQL de Taille (1), Taille enfant (8) et Pointure (9).
- Ajout dans le modèle **et** dans les lignes par catégorie, pour qu'un réenregistrement en back-office ne les retire pas.
- Le module masque un filtre d'attribut sans valeur (vérifié sur #499 et #521) : le modèle commun peut donc porter les trois filtres sans afficher de filtre vide.
- Sauvegardes et retours arrière dans `backups_db/layered_*` et `var/facettes/`, `var/pointures/` (serveur).

**Dette** :
- Le modèle a été modifié sans passer par le back-office.
- Sur #512 et #69, la ligne Pointure est placée avant Taille et Taille enfant (elle a été ajoutée plus tôt). Un réenregistrement du modèle les remettra dans l'ordre du modèle ; c'est sans conséquence.
- Toute nouvelle catégorie de vêtements ou de chaussures doit être rattachée à un modèle qui contient ces groupes.
- L'ordre des valeurs dans les filtres dépend de `ps_attribute.position` : voir [docs/CONSTAT_ordre_tailles.md](docs/CONSTAT_ordre_tailles.md).

**Statut** : 🟡 fait en préprod. **À reproduire en production** lors de la mise en ligne : même requête, ou réglage du modèle en back-office.

---

## 🟠 Disponibilité — extensions logicielles (cat. 815) : ajout au panier possible par URL directe

**Fichiers** : [MsAvailabilityRule.php](modules/megaservice_availability/classes/MsAvailabilityRule.php) (catégories non vendues), profils ba_importer 11 / 14 / 15 (colonne 22 → `available_for_order`).

**Contexte** : la règle commune bloque l'affichage du bouton pour la catégorie 815, mais PrestaShop accepte encore un POST direct sur `/panier` quand `available_for_order` = 1. Les 32 extensions concernées sont passées à 0 en préprod le 24/12. L'import constructeur KTM les remettra à 1 s'il reprend : les 32 références sont dans son fichier.

**Fix proposé** : un blocage côté serveur, indépendant des données (contrôle de la catégorie dans le module au moment de l'ajout au panier ou au contrôle du tunnel), et le marquage « non commandable » dans l'outil d'export.

**Statut** : 🟢 blocage serveur en place (24/12, branche `feat/microfiches-achat-2`) : ajout refusé (AJAX : « Ce produit n'est pas vendu en ligne. » ; accès direct : renvoi vers la fiche) et retrait à l'entrée du tunnel, quel que soit `available_for_order`. Reste le marquage dans l'outil d'export (délégué). Les 3 produits physiques classés en 815 (Lock cylinder kit, Indicator adapter, Adapter plate) restent bloqués tant qu'ils ne sont pas reclassés.

---

## 🟠 Disponibilité — synchronisation « prix affiché = commandable » contraire à la décision du 19/11

**Fichier** : [MsAvailabilitySync.php](modules/megaservice_availability/classes/MsAvailabilitySync.php)

**Contexte** : à chaque enregistrement d'un produit, le module aligne `show_price` sur `available_for_order`. Une extension logicielle non commandable perdrait donc son prix, alors que la décision du 19/11 est « visible avec prix ». Les 32 ont été passées à 0 en SQL direct (pas de hook déclenché) : leur prix reste affiché tant que personne ne les enregistre dans le back-office. Le bouton « tout synchroniser » du module masquerait leur prix.

**Fix proposé** : exclure de la synchronisation les catégories non vendues (`MS_CATEGORIES_NON_VENDUES`).

**Statut** : ouvert.

---

## 🟡 Disponibilité — libellés provisoires

**Fichier** : [ms-availability.tpl](megaservice/templates/_partials/ms-availability.tpl)

**Contexte** : les textes des états sont provisoires ; Alex fournira les libellés définitifs. Un seul fichier les porte pour tout le site.

**Statut** : ouvert, en attente des libellés.

---

## 🟡 Disponibilité — e-mail de confirmation de commande sans délai par ligne

**Contexte** : la page de confirmation affiche le délai par ligne, mais le gabarit d'e-mail natif (`order_conf`) n'a pas été modifié : il ne montre ni l'état ni le délai.

**Fix proposé** : surcharger la liste des produits de l'e-mail dans le thème, ou ajouter le délai par un module sur `actionEmailSendBefore`.

**Statut** : ouvert. Non vérifié, faute de commande réelle.

---

## 🟡 Disponibilité — stock magasin sans « commandable » : « En stock » sans bouton

**Contexte** : PrestaShop refuse l'ajout quand `available_for_order` = 0. Une pièce en stock magasin mais en rupture constructeur s'affichera donc « En stock » sans bouton, tant que l'import écrit 0.

**Fix proposé** : à régler au branchement de G8 (stock magasin), en séparant « commandable » du flag constructeur.

**Statut** : ouvert, lié à G8.

---

## 🟡 Microfiches — liaison par référence parent uniquement ; références remplacées hors lot

**Contexte** : `HotspotProductMatcher` relie une pièce de planche au produit par `ps_product.reference` uniquement : 2 681 références de déclinaisons ne sont jamais reliées (aucune ne correspond aujourd'hui à une planche). Les références remplacées par le constructeur ne sont pas suivies (hors lot, décision du 24/12).

**Statut** : ouvert.

---

## 🔴 Imports constructeur de nuit : plus aucune mise à jour de produit depuis le 16/12 (constat du 24/12)

**Contexte** : 7 produits mis à jour depuis le 16/12, contre 47 894 le 16/12 par l'import catalogue v14b. La garde des imports refuse sa photographie chaque nuit (« import en cours ou figé ») et ne restaure plus rien (« photographie trop ancienne »). Les dates de réassort et le flag « commandable » en base ne suivent plus les fichiers constructeur (fichiers KTM et GASGAS du 30/11, HQV du 17/12).

**Impact** : précommande et stock constructeur affichés d'après l'état du 16/12.

**Cause identifiée (24/12, lecture seule)** : le drapeau global du module `baautoimpor_is_run` vaut 1 depuis le 01/12 à 04:00 et la file `baautoimpor_id_queue` est figée sur « 11,14,15 » depuis le 01/12 à 03:00. Le module se croit en cours d'import. Les jobs KTM (14) et GASGAS (15) n'ont plus tourné depuis leurs lancements manuels du 30/11 ; depuis le 17/12, le job HQV (11) repasse chaque heure sur les 6 mêmes produits (141338 à 141343). La garde refuse sa photographie parce qu'elle lit ce drapeau (`is_run = 1`), alors que sa commande `watch` ne regarde que les jobs au statut 2 et répond « aucun import en cours ».

**Statut** : diagnostic posé, rien de modifié. Remettre le drapeau à 0 relancerait les imports complets (qui réécrivent aussi `active`, la visibilité, etc.) : décision d'Alex requise. Alternative chiffrée : mise à jour ciblée des seuls champs date et commandable.

---

## 🔴 Imports ba_importer — identifiants FTP constructeur stockés en clair en base

**Contexte** : la configuration des jobs (`ps_ba_cronjobs_importer.CONFIGN_DATA_POST`) contient l'identifiant et le mot de passe FTP du compte concessionnaire en clair. Tout accès en lecture à la base (sauvegardes, dumps quotidiens, scripts) les expose.

**Fix proposé** : restreindre l'accès aux dumps, changer le mot de passe après la mise en production, et vérifier si le module peut lire ces valeurs depuis un fichier hors base.

**Statut** : ouvert, signalé le 24/12.
