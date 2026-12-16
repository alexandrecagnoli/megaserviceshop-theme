# Rapport v14b — réintégration de 5 déclinaisons et simulation d'import (16/12/2026)

**Aucun import n'a été lancé et rien n'a été écrit dans PrestaShop.**

La simulation repose sur deux sources :
- une photographie de la préprod, faite uniquement par `SELECT` : le script est envoyé par l'entrée standard et rien n'est déposé sur le serveur ;
- la lecture du code de `ba_importer`, rejoué en local.

## 1. Fichier v14b

Fichier : `~/Downloads/MSS_fusion_v14/import_produits_ALL_UTF8_v14b.csv`. Il contient **49 991 lignes**, comme attendu.

| | v14 | v14b |
|---|---|---|
| Lignes | 49 986 | **49 991** |
| Produits simples | 47 341 | 47 341 |
| Parents variables | 560 | 560 |
| Déclinaisons | 2 645 | 2 650 |
| Déclinaisons exclues | 11 | **6** |

Les 5 déclinaisons réintégrées, avec leurs attributs dans le fichier :

| Déclinaison | Parent | Attributs |
|---|---|---|
| 3PW240015001 | 3PW24001500X | bleu / XS/4 |
| 3PW240015201 | 3PW24001520X | bleu / XS/4 |
| 3PW250025201 | 3PW25002520X | noir / XS/53 |
| 3PW250025202 | 3PW25002520X | noir / S/55 |
| 3PW250025205 | 3PW25002520X | noir / XL/61 |

Les 6 qui restent exclues : 3GG240079319, 3GG240079320, 3HS210049400, 3HS210049500, 3HS210049600 et 3HS240043101.

Les autres rapports (doublons, conflits, parents communs, prix d'achat) sont identiques à ceux de la v14.

## 2. Nombre de parents variables : 560, pas 558

**Les 3 maillots n'étaient pas comptés dans les 558.** Ce chiffre était calculé avant leur regroupement, ce qui était une erreur de ma part ; RAPPORT_v14.md est corrigé.

Une fois les maillots regroupés, le compte est de 558 + 3 = 561, moins 1, soit **560**.

Le parent manquant par rapport à la v3 est **3HS210049XXX** :
- ses 3 déclinaisons (3HS210049400/500/600) font partie des 6 exclusions, le parent n'a donc plus aucune ligne dans le fichier ;
- en préprod, il n'est pas touché par l'import.

Aucun autre parent ne manque.

## 3. Ce que fait réellement ba_importer (lu dans le code du module)

La simulation rejoue la méthode de la v13 :
- **passe A** : profil 19, lancé avec `run_ba_import.php --no-categories` ;
- **passe B** : profil 20, pour les déclinaisons à créer.

| Point | Comportement |
|---|---|
| Identification d'un produit | Par référence, avec une jointure sur `product_shop` |
| Déclinaisons en passe A (profil 19, « Combi Reference code ») | Une déclinaison est retrouvée par (produit, référence) et mise à jour. **Le module n'en crée jamais** : si rien n'est trouvé, la ligne est sans effet. Les attributs d'une déclinaison existante ne sont pas modifiés. |
| Déclinaisons en passe B (profil 20, « Attributes ») | Le module cherche une déclinaison du parent dont **tous** les attributs figurent dans la ligne : la comparaison se fait par **inclusion**, pas par égalité. S'il en trouve une, il réécrit sa référence et lui **ajoute** les attributs de la ligne. Sinon, il crée une déclinaison. |
| Catégories | Le profil est réglé sur `update_categories = new_categories` : **le module supprime toutes les catégories de chaque produit mis à jour**, même si aucune colonne catégorie n'est mappée. `--no-categories` neutralise ce comportement. **Il est donc obligatoire, sur les deux passes.** |
| Champs vides | Le nom et les descriptions ne sont pas écrasés par une cellule vide. La date de disponibilité, `available_for_order` et la visibilité sont écrits à chaque ligne : c'est la dernière ligne du produit qui fixe la valeur finale. `active` est forcé à 1. |

## 4. Résultat de la simulation

| | Nombre |
|---|---|
| Produits existants mis à jour | **47 850** |
| Produits créés | **51** : 49 simples, plus les parents `A624129910XX` et `SMARTPHONEHÜLLE` |
| Déclinaisons existantes retrouvées par leur référence (passe A, sans changement) | **2 634** |
| Déclinaisons créées (passe B) | **16** : 14 sous les 2 nouveaux parents, plus 3PW250025201 et 3PW250025202 |
| Déclinaisons existantes modifiées (passe B, ordre sûr) | **3** : ajout d'une taille seulement, sans changement de référence |
| Attributs créés | 2 : « XS/4 » dans le groupe 8 et « S/55 » dans le groupe 10 |

Les 51 produits à créer correspondent aux produits à moitié créés le 16/12 puis purgés.

## 5. Déclinaisons existantes modifiées ou changées de parent

**Aucune déclinaison existante ne serait rattachée à un autre parent.** Aucune référence de déclinaison du fichier n'existe en base sous un autre produit que son parent.

**Les modifications ne concernent que les 3 déclinaisons réintégrées qui existent déjà.** Elles sont sensibles à l'ordre des lignes en passe B.

| pa | Réf. | État actuel en préprod | Ordre sûr (fichier `import_v14b_passeB.csv`) | Ordre du fichier (à éviter) |
|---|---|---|---|---|
| **#44918** | 3PW250025205 | noir seul, sans taille (réécrite par la passe B de la v13) | Garde la réf. 205 et **gagne XL/61** | **Réécrite une seconde fois** : elle devient 201 (noir + XS/53), et 205 est recréée sous un nouvel id |
| #44943 | 3PW240015001 | bleu seul | Gagne XS/4, réf. inchangée | Pareil |
| #44944 | 3PW240015201 | bleu seul | Gagne XS/4, réf. inchangée | Pareil |
| #42825 | 3GG240079320 | réécrite par la passe B de la v13 | **Non touchée** (ligne toujours exclue) | Non touchée |

Le fichier `~/Downloads/MSS_fusion_v14/import_v14b_passeB.csv` (19 lignes) contient les lignes dans l'ordre sûr :
1. la ligne 205, en premier ;
2. les deux gants ;
3. les lignes 201 et 202 du casque E2 ;
4. les 14 déclinaisons des nouveaux parents.

Simulée ligne par ligne, cette passe B ne réécrit la référence d'**aucune** déclinaison.

## 6. Produits existants qui perdraient une donnée renseignée

**Aucun, à condition de lancer les deux passes avec `--no-categories`.**

| Contrôle | Résultat |
|---|---|
| Prix remis à 0 (cellule prix vide) | 0 |
| Date de disponibilité effacée ou modifiée | 0 : la valeur finale, celle de la dernière ligne, est celle déjà en base |
| `available_for_order` modifié | 0 (même raison) |
| Produit inactif réactivé (`active` forcé à 1) | 0 : aucun produit désactivé ne figure dans le fichier |
| Nom ou descriptions effacés | 0 : le module ignore les cellules vides |
| Catégories supprimées | **47 850 sans `--no-categories`**, 0 avec |
| Visibilité modifiée | 4 produits passent de « partout » à « recherche seule », comme le prévoit le fichier : 8A0072334, 8A0074181, 8A0079067, 8A0086919. C'est une correction, pas une perte : ils étaient probablement repassés à « partout » par un import nocturne. |

## 7. Points ouverts — décision requise

1. **14 doublons simple + déclinaison vont apparaître.** 14 produits simples **actifs** existent déjà sous les références des 14 déclinaisons à créer :
   - 4 pour `A624129910XX` ;
   - 10 pour `SMARTPHONEHÜLLE`.

   Selon la règle de la v13, la forme variable est gardée et les simples sont désactivés avec une redirection 301. Rien ne sera fait sans ton accord.
2. **Le même doublon existe déjà pour `A626129910XX`** : 4 simples actifs sous les références de ses 4 déclinaisons.

   Pour 32210X et 32220X, les 19 simples sont déjà inactifs.
3. **19 références de déclinaison sont en double dans un même produit**, avec les mêmes attributs. Exemples :
   - 3PW240015003 : pa#40621 et #44915 ;
   - 3PW240015202 : pa#40623 et #44916 ;
   - 3PW250025203 : pa#44571 et #44917 ;
   - et 16 autres, la plupart dans la plage #43xxx–#44xxx.

   C'est un état antérieur, probablement laissé par la passe B de la v13. La passe A mettrait à jour les deux exemplaires sans dommage. Le nettoyage est à décider, et rien n'est supprimé sans ton accord.
4. **Sauvegarde de la base** à prendre juste avant l'import réel.

## Fichiers produits

Dans `~/Downloads/MSS_fusion_v14/` :

| Fichier | Contenu |
|---|---|
| `import_produits_ALL_UTF8_v14b.csv` | Fichier de la passe A |
| `import_v14b_passeB.csv` | Fichier de la passe B, dans l'ordre sûr |
| `v14b/` | Rapports de fusion |
| `etat_preprod_2026-12-16.tsv` | Photographie de la préprod en lecture seule |
| `export_state.php`, `simulate.py`, `simB.py` | Scripts de simulation |
