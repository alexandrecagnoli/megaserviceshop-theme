# Coques smartphone iPhone 15, iPhone 17 / Air et iPhone XR passées en déclinaisons (18/12/2026, 14 h 29)

Préprod uniquement. **Rien n'a été écrit en production.** Aucun cron et aucun profil d'import n'a été modifié.

## Ce qui a été fait

Les 9 coques simples sont devenues des déclinaisons du **parent de leur famille PIM**, qui existait déjà depuis l'import du 16/12. Aucun nouveau parent n'a été créé.

- Les prix correspondent exactement, sauf pour l'iPhone 17 / Air (voir le tableau).
- L'iPhone XR rejoint « SMARTPHONEHÜLLE », où se trouve déjà « iPhone Xl ».

| Parent | id | Déclinaisons avant → après | Ajoutées (référence → valeur « Modèle de téléphone ») | Impact prix |
|---|---|---|---|---|
| A624129910XX « Coque pour smartphone » | 143539 | 4 → **8** | A62412995001 → iPhone 15 · A62412995002 → iPhone 15 Plus · A62412995003 → iPhone 15 Pro · A62412995004 → iPhone 15 Pro Max | 0 |
| A626129910XX « Smartphone case » | 143537 | 4 → **8** | A62612995001 → iPhone Air · A62612995002 → iPhone 17 · A62612995003 → iPhone 17 Pro · A62612995004 → iPhone 17 Pro Max | **−0,10 € HT** (simple 49,95, parent 50,05) |
| SMARTPHONEHÜLLE « Housse pour smartphone » | 143540 | 10 → **11** | 61712991600 → **iPhone XR** | 0 |

Détail des opérations :
- **9 valeurs créées** dans le groupe 14 « Modèle de téléphone » (#974 à #982, positions 18 à 26).
  - « iPhone XR » (#982) est une valeur distincte : « iPhone Xl » (#932, 61712992800) n'a pas été modifiée.
  - Le simple A62412995004 s'appelait « iPhone15 Max » : la valeur créée est « **iPhone 15 Pro Max** », le seul modèle Apple de ce nom. **À confirmer.**
- **Déclinaisons** #45229 à #45237. Chacune porte Couleur « Noir » et sa valeur de modèle, et elle est copiée sur une sœur du même parent (stock 0, prix d'achat 0 comme les sœurs). Elles n'ont pas d'image : les parents n'en ont pas non plus.
- **Les 9 simples sont désactivés, avec une redirection 301 vers leur parent** (#133696 à #133699, #134029 à #134032, #140504). Ils restent en base avec leurs images, leurs déclinaisons fantômes et leurs compatibilités pour l'iPhone XR.
- **Compatibilités** (`ps_ms_mountability`, stockées par référence) : la fiche d'un produit variable affiche l'union des références du parent et de ses déclinaisons.

| Famille | Avant | Supprimé | Après |
|---|---|---|---|
| iPhone 15 | 224 motos par référence, toutes comprises dans les 3 116 du parent | 4 × 224 lignes | aucune perte : le parent couvre déjà ces motos |
| iPhone 17 / Air | 3 294 motos par référence | 4 × 3 294 lignes | **177 motos KTM ne sont plus couvertes** : le parent en couvre 3 117 |
| iPhone XR | 745 motos, **toutes Husqvarna** | rien | le parent passe de 3 948 à **4 693** motos |

**Pourquoi l'iPhone XR n'a pas été traité comme demandé :** le parent SMARTPHONEHÜLLE ne couvre **aucune** moto Husqvarna. Appliquer la règle aurait rendu la coque XR compatible uniquement avec des KTM.

**14 072 lignes de compatibilité supprimées** au total, toutes restituées par le retour arrière. **Décision attendue sur l'iPhone XR**, qui reste un écart à la consigne.

## Sauvegarde, simulation, retour arrière (serveur)

| Quoi | Fichier |
|---|---|
| Base complète juste avant | `/var/www/vhosts/nuttyguru.com/backups_db/mss_ps8_avant_coques_variables_2026-12-18_13-27-03.sql.gz` (128 Mo, gzip valide, dump complet) |
| **Retour arrière** | `var/coques_variables/retour_arriere_coques_2026-12-18_14-28-58.sql`, une transaction. Elle supprime les 9 déclinaisons et les 9 valeurs, réactive les 9 simples avec leur redirection d'origine et réinsère les 14 072 lignes de compatibilité avec leurs id. Ensuite : réindexation et vidage des caches. |
| Requêtes exécutées | `var/coques_variables/requetes_coques_2026-12-18_14-28-58.sql` |
| Script | `var/coques_variables/coques_apply.php` (modes `sim` et `apply`) |

La simulation (même transaction terminée par un ROLLBACK) a passé tous les contrôles. Après le ROLLBACK, l'état n'avait pas bougé : 18 valeurs, 9 simples actifs, compatibilités intactes.

**Contrôles avant COMMIT**, tous OK :
- déclinaisons 8 / 8 / 11 ;
- 2 attributs par nouvelle déclinaison ;
- aucune valeur ni combinaison en double ;
- une déclinaison par défaut par parent, inchangée ;
- 9 lignes de stock ;
- 9 simples inactifs en 301 dans `product` et `product_shop` ;
- 0 compatibilité restante sur les 8 références iPhone 15 et iPhone 17 / Air ;
- 745 compatibilités conservées pour l'iPhone XR ;
- « iPhone Xl » intacte.

Après COMMIT : déclinaison par défaut recalculée, facettes réindexées (27 lignes « Modèle de téléphone » sur les 3 parents), prix des facettes et recherche réindexés pour les 12 produits, caches vidés.

## Vérification sur le site (depuis le serveur)

| Page | Résultat |
|---|---|
| `/navigation/143539-coque-pour-smartphone.html` | 200, sélecteur : iPhone 14 / 14 Plus / 14 Pro / 14 Pro Max / **15 / 15 Plus / 15 Pro / 15 Pro Max** ✓ |
| `/navigation/143537-smartphone-case.html` | 200, sélecteur : iPhone 16 ×4, **17 / 17 Pro / 17 Pro Max / Air** ✓ |
| `/navigation/143540-housse-pour-smartphone.html` | 200, sélecteur : 11 valeurs dont **iPhone XR** et iPhone Xl ✓ |
| Anciennes URL des simples (#133696, #134029, #140504) | **301** vers le parent ✓ |
| Catégorie #770 « Navigation » | les 3 parents sont présents, aucun des 9 simples ✓ |

## Non fait

- **Règle d'exception de l'outil d'export v13/v15** : l'outil n'est pas sur ce poste (seule la v10 du 30/11 s'y trouve). Il faut y retirer de la liste des simples voulus :
  - A62412995001 à 04, à rattacher au parent A624129910XX ;
  - A62612995001 à 04, à rattacher au parent A626129910XX ;
  - 61712991600, à rattacher au parent SMARTPHONEHÜLLE avec la valeur « iPhone XR » (la référence vient du fichier HQV).

  **Sans cette correction, le prochain export les ressortira en simples.**
- **Test golden** : introuvable dans le dépôt, sur le serveur et dans Notion. Il n'a pas été lancé.

## Cron HQV : il **réactivera** l'iPhone XR

- Les profils 11 (HQV), 14 (KTM) et 15 (GASGAS) trouvent les produits existants par **référence produit** (`identify_existing_items = Reference code`). Ils les mettent à jour avec `$data['active'] = 1` (`modules/ba_importer/classes/autoimport.php` l. 1387).
- **61712991600 est dans le fichier HQV en cours** (`ps_ba_importer_data_11`), et A62412995001 est dans le fichier KTM.
- Aujourd'hui, rien ne se passe : le job HQV est figé et rejoue seulement #141338 à #141343 (dernier passage à 14 h ce jour), et le job KTM ne tourne plus depuis le 30/11.
- **Dès que le scheduler sera débloqué**, #140504 repassera actif (la redirection 301 sera conservée, mais le produit redeviendra visible), ainsi que les iPhone 15 et 17 / Air et les 18 simples du 16/12.
- Voir TECH_DEBT, entrée 🔴 « job HQV figé ». **Rien n'a été modifié côté cron**, comme convenu.

## Photos rétablies (18/12/2026, 14 h 33)

**Constat.** Les 3 parents n'avaient **aucune photo depuis leur création le 16/12**. Cela ne se voyait pas tant que des simples restaient visibles ; la désactivation des derniers simples l'a révélé.

Dans chaque famille, les simples portaient la même photo : empreinte de fichier identique sur les 8 iPhone 14 / 15, les 8 iPhone 16 / 17 / Air et les 10 anciennes SMARTPHONEHÜLLE. Seul l'iPhone XR a 3 photos propres.

**Correction, par ajout uniquement.** Les photos des simples ont été copiées sur leur parent : l'image, ses 5 miniatures et la légende reprenant le nom du parent. Les simples gardent leurs propres images.

| Parent | Nouvelles images | Association aux déclinaisons |
|---|---|---|
| A624129910XX #143539 | #12405 (couverture) | aucune : commune aux 8 |
| A626129910XX #143537 | #12406 (couverture), #12407 | aucune : communes aux 8 |
| SMARTPHONEHÜLLE #143540 | #12408 (couverture), #12409 à #12411 (photos de l'iPhone XR) | #12408 → les 10 anciennes déclinaisons ; #12409 à #12411 → la déclinaison iPhone XR (#45237) |

| Quoi | Fichier (serveur) |
|---|---|
| Sauvegarde de `ps_image`, `ps_image_lang`, `ps_image_shop` et `ps_product_attribute_image` | `/var/www/vhosts/nuttyguru.com/backups_db/images_avant_photos_coques_2026-12-18_13-33-12.sql.gz` |
| Retour arrière | `var/coques_variables/retour_arriere_images_coques_2026-12-18_14-33-21.php`, qui retire les 7 images, leurs lignes et leurs fichiers |

La partie base a d'abord été simulée dans une transaction annulée : 7 images, une couverture par parent, 0 image après le ROLLBACK.

**Vérifié sur le site** : les 3 fiches affichent leurs photos (HTTP 200, image/jpeg). La déclinaison iPhone XR affiche ses 3 photos propres, et les 3 cartes de #770 ont leur vignette.

## Coques compatibles avec toutes les motos (18/12/2026)

**Décision d'Alex** : les coques sont compatibles avec **toutes** les motos.

**Avant** : le module ne connaissait pas les produits universels. Avec le filtre moto, les coques n'apparaissaient que pour 739 des 2 326 motos actives (1 220 pour SMARTPHONEHÜLLE), et aucune moto GASGAS n'en avait.

**Choix : option 2, dans le code** (commit 08188c8, déployé par la CI, run en succès).
- **Liste de références** universelles, saisie dans l'écran du module en back-office (« Produits compatibles avec toutes les motos », clé `MS_MOUNTABILITY_UNIVERSAL_REFS`). Elle est résolue à l'exécution en id produit, par la référence du produit ou d'une déclinaison.
- **Filtre moto** : `MsMountability::getCompatibleProducts()` ajoute ces produits pour toute moto, ce qui vaut pour la catégorie, les facettes et la pastille « compatible » de la fiche.
- **Fiche produit** : le bloc affiche « Compatible avec — Toutes les motos. » à la place de la liste.
- **Pourquoi pas des lignes « toutes motos » en base** : l'import des compatibilités recharge par marque (`DELETE WHERE marque = X`) et les aurait effacées. La fiche aurait aussi listé environ 2 500 motos.

**Configuration en préprod** : A624129910XX, A626129910XX et SMARTPHONEHÜLLE, résolues en #143539, #143537 et #143540. Retour arrière : `var/coques_variables/retour_arriere_universels_*.sql` (suppression de la clé).

**Vérifié** :
- un test sur les données réelles a été fait avant le push, avec une configuration en mémoire seulement ;
- après déploiement, #770 filtrée sur une moto HQV (EE 2.12 2027), une GASGAS (MC-E 2.12 2027) et une KTM (1390 Super Duke R Evo 2027) affiche les 3 coques ;
- les fiches #143539 et #143540 affichent « Toutes les motos. » ;
- un produit non universel (#143538) garde sa liste de 252 lignes.

**Conséquence** : les compatibilités propres aux références de coques, dont celles de l'iPhone XR, n'ont plus d'effet. Elles sont laissées en base.

**À reproduire en production** : saisir les 3 références dans l'écran du module. D'autres accessoires universels de #770 (manchons, adaptateurs…) peuvent y être ajoutés sur décision.
