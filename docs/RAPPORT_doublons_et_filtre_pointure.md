# Doublons de déclinaisons et filtre « Pointure » (16/12/2026, 23 h 45)

Préprod uniquement. **Rien n'a été écrit en production.**

---

## A. Doublons de déclinaisons — 14 paires nettoyées, 4 en attente

### Sauvegardes

| Quoi | Fichier (serveur) |
|---|---|
| Base complète juste avant | `/var/www/vhosts/nuttyguru.com/backups_db/mss_ps8_avant_doublons_2026-12-16_22-43-18.sql.gz` (131 Mo, gzip valide) |
| Retour arrière SQL | `var/dedup_declinaisons/retour_arriere_doublons_2026-12-16_23-44-07.sql` (à partir de la racine PrestaShop) |
| Requêtes exécutées | `var/dedup_declinaisons/requetes_doublons_2026-12-16_23-44-07.sql` (60 requêtes) |

Le retour arrière réinsère toutes les lignes supprimées dans les 4 tables. Il remet aussi la déclinaison par défaut, `cache_default_attribute` et l'index des facettes.

### Règle appliquée

1. **On garde l'ancien exemplaire**, c'est-à-dire la déclinaison par défaut.
2. **Exception 3PW240013702** : v14b vaut « S ». L'ancien (#40612) vaut « S/8 » et le récent (#44102) vaut « S ». On garde donc le récent, et il **devient la déclinaison par défaut**.
3. **3HS240017801** : on garde l'ancien (#42328), car le récent (#43316) porte des attributs en trop.

La simulation (transaction terminée par un ROLLBACK) a d'abord échoué sur une contrainte d'unicité : on ne peut pas avoir deux déclinaisons par défaut. Rien n'avait été écrit. J'ai inversé l'ordre (suppression d'abord, bascule du défaut ensuite) et relancé la simulation, qui est passée.

### Les 14 paires nettoyées

| Parent | Référence | **Gardée** | **Supprimée** | Motif |
|---|---|---|---|---|
| 3GG24002190X | 3GG240021902 | 39655 | 42804 | identiques (depuis la fusion des pointures) |
| 3GG25002510X | 3GG250025101 | 39763 | 43001 | identiques |
| 3HS21003360X | 3HS210033601 | 42233 | 43113 | identiques |
| 3HS22004290X | 3HS220042901 | 42250 | 43170 | identiques |
| 3HS24001780X | 3HS240017801 | 42328 | 43316 | le récent a des attributs en trop |
| 3PW22000210X | 3PW220002102 | 40357 | 43704 | identiques |
| 3PW24001370X | 3PW240013702 | **44102** (S, devient défaut) | 40612 (S/8, était défaut) | exception v14b = « S » |
| 3PW24001500X | 3PW240015003 | 40621 | 44915 | identiques |
| 3PW24001520X | 3PW240015202 | 40623 | 44916 | identiques |
| 3PW24004180X | 3PW240041805 | 40656 | 44234 | identiques |
| 3PW25000050X | 3PW250000501 | 40680 | 44304 | identiques |
| 3PW25000060X | 3PW250000601 | 40681 | 44311 | identiques |
| 3PW25000420X | 3PW250004201 | 40727 | 44373 | identiques |
| 3PW25002520X | 3PW250025203 | 44571 | 44917 | identiques |

**Lignes supprimées pour chacune des 14 déclinaisons** : `ps_product_attribute` (1), `ps_product_attribute_shop` (1), `ps_product_attribute_combination` (2) et `ps_stock_available` (1). Aucune autre table ne les référençait ; elles ont été cherchées via le schéma de la base.

`ps_layered_product_attribute` a ensuite été reconstruite par la réindexation des facettes.

**Conditions vérifiées avant d'écrire**, sur chaque déclinaison supprimée :
- stock 0 ;
- 0 commande ;
- 0 panier ;
- 0 image.

**Contrôles avant COMMIT** :

| Contrôle | Résultat |
|---|---|
| Déclinaisons supprimées | 14 |
| Doublons restants sur ces produits | 0 |
| Produits sans déclinaison par défaut | 0 |
| `cache_default_attribute` pointant vers une déclinaison supprimée | 0 |
| Lignes de combinaison orphelines | 0 |

Ensuite : facettes réindexées, cache des filtres et cache PrestaShop vidés.

**3PW240031800** (2 déclinaisons sans référence) : non touché.

### Les 4 paires « casque » : en attente de ta décision

Dans ces 4 paires, **les deux exemplaires portent la même valeur** : la v14b la donne aussi, par exemple « M/51 » ou « XS/53-54 ». Ils ne diffèrent **que par le groupe** où cette valeur est rangée.

| Parent | Référence | Ancien (défaut) | Récent | Groupe des autres déclinaisons du produit |
|---|---|---|---|---|
| 3HS23003450X | 3HS230034503 | #42284 · Taille tête : M/51 | #43221 · Taille enfant : M/51 | Taille enfant |
| 3HS24001120X | 3HS240011201 | #42286 · Taille tête : XS/53-54 | #43235 · Taille : XS/53-54 | Taille |
| 3PW23003470X | 3PW230034703 | #40469 · Taille tête : M/51 | #43841 · Taille enfant : M/51 | Taille enfant |
| 3PW25000560X | 3PW250005601 | #40733 · Taille tête : XS/53-54 | #44385 · Taille : XS/53-54 | Taille |

**Pourquoi la règle ne tranche pas :**
- **par la valeur**, les deux exemplaires correspondent à la v14b, la règle dit donc « on garde l'ancien » ;
- **par la colonne**, la v14b range la valeur en « Taille vet adulte » ou « Taille vet enfant », comme les autres déclinaisons du produit ; seul le récent correspond.

Garder l'ancien laisserait sur la fiche **deux sélecteurs** : « Taille tête » pour une seule déclinaison, et « Taille » ou « Taille enfant » pour les autres.

**Deux options :**
- **(a)** garder le récent, ce qui rend le produit cohérent ;
- **(b)** garder l'ancien, puis basculer les autres déclinaisons du produit dans « Taille tête ». C'est plus juste pour un casque, mais il faut d'abord vérifier que ces 4 produits sont bien des casques.

**Aucune des deux n'est appliquée.**

---

## B. Filtre « Pointure » sur les catégories de chaussures et de chaussettes

### Lecture seule : les catégories qui contiennent des produits en « Pointure »

Le décompte est fait après la fusion des pointures.

| Catégorie | Produits en Pointure / total | Modèle de filtres | Filtres avant | Décision |
|---|---|---|---|---|
| **#512 Bottes et baskets moto** | 23 / 100 | n° 3 « Équipements du motard » | Catégorie, Genre, Collection, Prix, Marque | **Pointure ajouté** |
| **#69 Sous-vêtements techniques** (chaussettes) | 5 / 13 | n° 3 | idem | **Pointure ajouté** |
| #509 Chaussures - Chaussettes | 6 / 34 | n° 5 « Sportswear » | contient **déjà** Pointure, ainsi que Taille, Couleur… | rien à faire |
| #508 Accessoires - Goodies | 1 / 65 | n° 5 | contient déjà Pointure | rien |
| #504 Pièces détachées équipement du motard (semelles) | 8 / 442 | n° 3 | Catégorie, Genre, Collection, Prix, Marque | **non modifiée** : ni chaussures ni chaussettes, 434 autres pièces |
| #15 Équipement du motard (parent) | 36 / 1 054 | n° 3 | idem | non modifiée : catégorie mixte, vêtements compris |
| #14 Sportswear et accessoires (parent) | 7 / 819 | n° 5 | contient déjà Pointure | rien |
| #2 Accueil | 43 / 8 273 | n° 1 | — | non modifiée |

**Le modèle n° 3 « Équipements du motard » est commun à 12 catégories** : 15, 62, 63, 66, 69, 503, 504, 505, 506, 507, 512 et 526, parmi lesquelles casques, gants et vêtements. **Le modèle n'a donc pas été modifié.** Seules les lignes propres à #512 et #69 ont été ajoutées dans `ps_layered_category`.

### Écriture : une transaction

| Quoi | Fichier (serveur) |
|---|---|
| Sauvegarde de `ps_layered_category` et `ps_layered_filter` | `/var/www/vhosts/nuttyguru.com/backups_db/layered_category_avant_pointure_2026-12-16_22-45-10.sql.gz` |
| Retour arrière | `var/pointures/retour_arriere_facette_pointure_2026-12-16_23-45-10.sql`, qui exécute `DELETE … WHERE id_layered_category IN (1958,1959)` |

```sql
INSERT INTO ps_layered_category (id_shop,controller,id_category,id_value,type,position,filter_type,filter_show_limit)
VALUES (1,'category',512,9,'id_attribute_group',6,0,0);   -- ligne 1958
INSERT INTO ps_layered_category (id_shop,controller,id_category,id_value,type,position,filter_type,filter_show_limit)
VALUES (1,'category',69,9,'id_attribute_group',6,0,0);    -- ligne 1959
```

Les deux filtres sont ajoutés en dernière position, avec les mêmes réglages que le filtre Pointure de #509 : cases à cocher, sans limite. **Les 10 autres filtres de ces deux catégories sont inchangés**, et « Taille » n'a pas été touché.

Ensuite : facettes réindexées, cache des blocs de filtres et cache PrestaShop vidés.

### Vérification sur le site

Faite depuis le serveur, qui est autorisé derrière l'authentification HTTP. Les comptes affichés sont comparés au calcul en base : produits actifs et visibles de la catégorie, par valeur de pointure.

| Catégorie | Filtres affichés | Valeurs de Pointure (site / base) | Écarts de comptes |
|---|---|---|---|
| **#512 Bottes et baskets moto** | Genre, Collection, Prix, Marque, **Pointure** | 31 / 31 | **aucun** (ex. 39 (13), 42 (11), 43 (10)) |
| #69 Sous-vêtements techniques | Genre, Collection, Prix, Marque, **Pointure** | 6 / 6 | aucun (35-38, 36-39, 35-39, 39-42, 43-46, 47-49) |
| #509 Chaussures - Chaussettes | Marque, Prix, **Pointure**, Couleur, Genre, Collection | 19 / 19 | aucun |

**« Taille » ne répète plus les pointures** : aucun filtre « Taille » n'apparaît sur ces 3 catégories.

### Points ouverts

- **Ordre des valeurs dans le filtre** : il suit la position des attributs dans le groupe, déjà désordonnée avant (par exemple 45,5 avant 38). C'est cosmétique ; on peut renuméroter les positions du groupe « Pointure » si tu le souhaites.
- **Fragilité** : si quelqu'un réenregistre le modèle n° 3 en back-office, le module réécrit les filtres des 12 catégories sans « Pointure ».
  - Il faudrait alors soit créer un modèle dédié « Chaussures » pour #512 et #69, soit rejouer la requête ci-dessus.
  - Ce point est à ajouter à TECH_DEBT si tu valides cette approche.
