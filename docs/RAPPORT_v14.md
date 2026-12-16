# Rapport de fusion — import catalogue v14 (16/12/2026)

Fusion des trois fichiers v14 (KTM, HQV, GASGAS) en un seul fichier d'import.
**Aucun import n'a été lancé et rien n'a été écrit dans PrestaShop.**

## Fichiers

| Rôle | Chemin |
|---|---|
| Sources | `~/Downloads/import_produits_{KTM,HQV,GASGAS}_UTF8.csv` (16/12, 22:01) |
| Fichier fusionné | `~/Downloads/MSS_fusion_v14/import_produits_ALL_UTF8_v14.csv` |
| Rapports CSV | `~/Downloads/MSS_fusion_v14/rapport_*.csv`, `exclusions_etat_v14.csv`, `nul_retires.csv` |
| Scripts | `~/Downloads/MSS_fusion_v14/merge_v14.py`, `jerseys.py` |

> ⚠️ **Le dossier annoncé `~/Downloads/MSS_import_catalogue_2026-12-16_v14/` n'existe pas.**
> J'ai utilisé les trois fichiers de même nom posés à la racine de Téléchargements.
> Ce sont bien les fichiers v14 : on y retrouve chaque modification annoncée dans le LISEZ_MOI,
> et le nombre de lignes de chaque fichier est celui annoncé.

## Chiffres

| | KTM | HQV | GASGAS | **Fusionné** |
|---|---|---|---|---|
| Lignes | 42 259 | 25 450 | 12 357 | **49 986** |
| Colonnes | 54 | 54 | 54 | 54 (toutes les lignes) |

Le fichier fusionné contient **47 341 produits simples** et **560 parents variables**, qui portent
**2 645 déclinaisons**. Ces chiffres tiennent compte des 15 maillots regroupés et des 11 exclusions.

> *Correctif du 16/12 : une version précédente de ce rapport annonçait 47 356 simples,
> 558 parents et 2 630 déclinaisons. Ces chiffres dataient d'avant le regroupement des maillots.
> L'écart avec les 561 parents de la v3 vient de 3HS210049XXX : ses 3 déclinaisons sont exclues,
> le parent n'a donc plus aucune ligne dans le fichier.*

Contrôles :
- **Unicité.**
  - Aucune référence simple ni aucune référence variante n'apparaît en double.
  - Aucune référence n'est à la fois produit simple et déclinaison.
  - Aucune référence simple n'est aussi un parent.
- **Format.**
  - Le séparateur « ; » est conservé, y compris dans les champs qui en contiennent un (Genre `Homme;Femme`) : ces champs restent entre guillemets.
  - Le fichier est en UTF-8 avec BOM.
  - J'ai réécrit chaque fichier source avec le même script : on retrouve le fichier d'origine octet pour octet. Seule différence : un saut de ligne est ajouté en fin de fichier.

## Règles appliquées (identiques à la fusion v13)

1. **Produits simples présents dans plusieurs marques.** Une seule ligne est gardée, choisie dans cet ordre :
   - s'il y a des lignes « Everywhere », on choisit parmi elles ;
   - ensuite, on garde la ligne la plus complète (image, descriptions, GTIN) ;
   - à égalité, la priorité KTM > HQV > GASGAS décide.
2. **Parent variable commun à plusieurs marques.** On garde le parent et ses déclinaisons de la marque prioritaire, et on y ajoute les déclinaisons qui lui manquent. Ici, aucune n'a été ajoutée.
3. **Conflit simple / déclinaison.** Une même référence peut être un produit simple dans une marque et une déclinaison dans une autre. Dans ce cas, on garde la forme variable.
4. **Les 11 déclinaisons exclues en v13 restent exclues.** Elles sont retirées du fichier.
5. **Les maillots regroupés en v13 restent regroupés.**
   - La v14 livre de nouveau ces 15 maillots HQV comme produits simples.
   - J'ai réappliqué à l'identique la transformation de la v13 : nom sans la taille, parent `3HS25000920X` / `3HS25001020X` / `3HS25001040X`, taille, axe `SIZE_POWERWEAR`.
   - Toutes les autres colonnes viennent de la v14.
   - Sans cela, l'import créerait 15 produits simples alors que ces références existent déjà comme déclinaisons en préprod.

## Rapports

| Rapport | Lignes | Ce qu'il dit |
|---|---|---|
| `rapport_doublons_simples.csv` | 29 791 | Pour chaque doublon, la ligne gardée, la ligne retirée, la raison et les colonnes qui diffèrent |
| `rapport_conflits_simple_declinaison.csv` | 50 | Références simples qui sont aussi des déclinaisons ; la forme variable est gardée |
| `rapport_parents_variables_communs.csv` | 15 | Parents présents dans plusieurs marques ; le parent KTM est gardé à chaque fois |
| `rapport_prix_achat_differents.csv` | 112 | Références dont le prix d'achat diffère d'une marque à l'autre |
| `exclusions_etat_v14.csv` | 11 | État des 11 déclinaisons exclues dans les fichiers v14 |
| `nul_retires.csv` | 2 | Octets NUL retirés des noms de produits |

Raisons des 29 791 doublons retirés :

| Raison | Nombre |
|---|---|
| Priorité de marque, données équivalentes | 27 721 |
| Ligne la plus complète gardée | 2 058 |
| Seule ligne « Everywhere » | 6 |
| Priorité de marque parmi les lignes « Everywhere » | 6 |

Les 50 conflits simple/déclinaison se répartissent entre 9 parents :
- 3AG26003540X et 3HS24007920X (8 chacun) ;
- 3AG25003660X, 3AG26003340X et 3AG26003350X (6 chacun) ;
- 3AG25003550X (5) ;
- 3AG24004850X et 3AG24007260X (4 chacun) ;
- 3AG24005860X (3).

### Prix d'achat différents — point d'attention

Sur les 112 références, **79 gardent un prix d'achat qui n'est pas le plus bas**. Cela découle de la règle, qui garde la ligne de la marque prioritaire. Les plus gros écarts :

| Référence | KTM | HQV | GASGAS | Prix gardé |
|---|---|---|---|---|
| A560C120T101200 | 1 971,20 | 1 601,60 | — | 1 971,20 |
| A390C467X411220 | 1 466,52 | 1 466,52 | 1 191,55 | 1 466,52 |
| A674C401Y413220 | 1 465,96 | 1 191,09 | — | 1 465,96 |
| 76712089000 | 1 422,96 | 1 422,96 | 1 156,15 | 1 422,96 |
| 76708003044 | 1 250,48 | 1 250,48 | 1 016,01 | 1 250,48 |

Il s'agit du prix d'achat (marge), pas du prix de vente. Ces prix seront de toute façon recalés par l'application des prix du 04/12.

## Écart avec la fusion v13 (v3, celle importée)

Sur toutes les lignes communes, **seules 26 lignes changent**. Ce sont les changements annoncés, plus un écart neutre :

| Changement | Lignes |
|---|---|
| Numéros de départ 32210X / 32220X : couleur Blanc / Noir, description courte « Numéro de départ » sans chiffre | 20 |
| Outils 2286003/04/09/10 : catégorie « Panneaux et accessoires » (au lieu de « Panels & Accessories ») | 4 |
| Descriptions longues de 77329068000 et 81313975044 : retours chariot `\r` présents dans la source v14, sans incidence à l'affichage HTML | 2 |

Le fichier v14 ne contient **ni nouvelle référence, ni référence disparue**. Seules les 11 exclusions manquent, et c'est voulu.

## Points ouverts

1. **Exclusions devenues valides ?** La v14 renseigne maintenant les tailles de 5 des 11 déclinaisons exclues :

   | Déclinaison | Taille |
   |---|---|
   | 3PW240015001 (gants enfants) | XS/4 |
   | 3PW240015201 (gants enfants) | XS/4 |
   | 3PW250025201 (casque E2) | XS/53 |
   | 3PW250025202 (casque E2) | S/55 |
   | 3PW250025205 (casque E2) | XL/61 |

   La cause de leur exclusion a donc disparu. Je les ai quand même laissées exclues, conformément à la règle : c'est à toi de décider si on les réintègre.

   Les 6 autres restent invalides et doivent rester exclues :
   - 3GG240079319 et 3GG240079320 portent encore les mêmes attributs (rouge / 49,5) ;
   - 3HS210049400/500/600 et 3HS240043101 n'ont toujours aucun attribut.
2. **Octets NUL dans la source KTM.** Deux noms de produits contenaient un octet NUL, que j'ai retiré du fichier fusionné :
   - 95810101144C1 « Rear Wheel ␀ ADV 22 Black » : il y reste un double espace ;
   - A56009093000 « Front wheel cmpl. OZ 2.5X27␀ ».

   Ce défaut est à signaler au fournisseur du fichier.
3. **Non inclus dans la v14** (selon le LISEZ_MOI) : les statuts, prix et stocks du 04/12, ainsi que la règle des 874 références au statut 80. Ils sont à appliquer après l'import.
