# Fusion des pointures dans le groupe « Pointure » — 24 parents, 166 déclinaisons (16/12/2026, 23 h 37)

Préprod uniquement, **rien n'a été écrit en production**. Correction faite directement en base, dans **une seule transaction**.

## Sauvegardes et retour arrière (serveur)

| Quoi | Fichier |
|---|---|
| Base complète juste avant | `/var/www/vhosts/nuttyguru.com/backups_db/mss_ps8_avant_pointures_2026-12-16_22-35-54.sql.gz` (131 Mo, gzip valide, dump complet) |
| **Retour arrière SQL** | `var/pointures/retour_arriere_pointures_2026-12-16_23-37-36.sql` |
| Journal des requêtes exécutées | `var/pointures/requetes_pointures_2026-12-16_23-37-36.sql` (531 requêtes) |

Les chemins `var/…` partent de la racine PrestaShop.

Le fichier de retour arrière est lui-même une transaction. Il contient :
- 166 `UPDATE ps_product_attribute_combination` qui remettent l'attribut d'origine, déclinaison par déclinaison ;
- la remise à l'identique de `ps_layered_product_attribute` pour les 24 produits (197 lignes) ;
- le retrait des 11 valeurs créées (#954 à #964).

Après un retour arrière, il faudra relancer l'indexation des facettes et vider le cache.

## Contrôles préalables (lecture seule)

**Groupes d'attributs** :

| id | Nom | Nom public |
|---|---|---|
| 1 | Taille | Taille |
| 8 | Taille (enfant) | **Taille enfant** |
| 9 | Pointure | **Pointure** |

Une seule langue (fr) et une seule boutique.

**Périmètre** : **24 parents trouvés sur 24**, tous actifs, avec 175 déclinaisons en tout.
- **166 déclinaisons à basculer**, comme attendu : 146 depuis « Taille », 20 depuis « Taille enfant ».
- Les 9 autres déclinaisons étaient **déjà** dans « Pointure ». Ce sont les exemplaires anciens des doublons (voir plus bas).

**Appariement** : par nom exact.
- Aucun nom n'existe en double dans un groupe, donc aucune ambiguïté.
- Aucune déclinaison ne porte deux tailles.
- Aucune déclinaison n'aurait eu deux attributs « Pointure » après la bascule.

Aucun motif d'arrêt.

**Valeurs absentes de « Pointure », créées** : 11 valeurs, placées à la suite des existantes (positions 78 à 88) et ordonnées par pointure européenne :

| id | Valeur |
|---|---|
| 954 | 33 |
| 955 | 34 |
| 956 | 35 |
| 957 | 35,5 |
| 958 | 39-42 |
| 959 | 40-43 |
| 960 | 8,5/42 |
| 961 | 42,5 |
| 962 | 9,5/43 |
| 963 | 43-46 |
| 964 | 47-49 |

Chacune a été créée dans `ps_attribute`, `ps_attribute_lang` (toutes les langues) et `ps_attribute_shop`.

**Déclinaisons basculées par parent** :

| Marque | Parent | Déclinaisons | Parent | Déclinaisons |
|---|---|---|---|---|
| KTM | 3AG26003540X | 8 | 3PW23000760X | 4 |
| KTM | 3PW192090X | 1 | 3PW24004180X | 6 |
| KTM | 3PW22000210X | 4 | 3PW25000050X | 7 |
| KTM | 3PW23000050X | 5 | 3PW25000060X | 7 |
| KTM | 3PW23000240X | 9 | 3PW25000420X | 7 |
| KTM | 3PW23000540X | 7 | 3PW25003340X | 8 |
| KTM | 3PW26001970X | 8 | | |
| HQV | 3HS21003360X | 10 | 3HS24001180X | 10 |
| HQV | 3HS22004290X | 9 | 3HS24001860X | 2 |
| GASGAS | 3GG23001270X | 8 | 3GG24002210X | 8 |
| GASGAS | 3GG23001320X | 6 | 3GG25001380X | 8 |
| GASGAS | 3GG23005220X | 17 | 3GG25002510X | 3 |
| GASGAS | 3GG24002190X | 4 | | |

## Exécution — une transaction

Avant d'écrire, le script revérifie l'état de départ : chacune des 166 déclinaisons porte encore l'attribut attendu sur le bon produit.

Une **simulation** a d'abord été jouée : la même transaction, terminée par un ROLLBACK. Tous les contrôles sont passés, et rien n'a persisté (« Pointure » comptait toujours 32 valeurs après).

Requêtes exécutées, puis COMMIT :

```sql
-- a) ×11 : création des valeurs manquantes
INSERT INTO ps_attribute (id_attribute_group, color, position) VALUES (9, '', <position suivante>);
INSERT INTO ps_attribute_lang (id_attribute, id_lang, name) VALUES (<id>, 1, '<valeur>');
INSERT INTO ps_attribute_shop (id_attribute, id_shop) VALUES (<id>, 1);
-- b) ×166 : bascule, par déclinaison
UPDATE ps_product_attribute_combination SET id_attribute = <équivalent Pointure>
 WHERE id_product_attribute = <pa> AND id_attribute = <ancien attribut Taille / Taille enfant>;
-- c) ×166 : index des facettes du produit
UPDATE IGNORE ps_layered_product_attribute SET id_attribute = <nouveau>, id_attribute_group = 9
 WHERE id_product = <produit> AND id_attribute = <ancien>;
DELETE FROM ps_layered_product_attribute WHERE id_product = <produit> AND id_attribute = <ancien>;
-- La deuxième requête de c) ne supprime que les lignes d'index rendues doublons :
-- le produit avait déjà cette pointure dans « Pointure » (exemplaire ancien d'un doublon).
```

**Contrôles dans la transaction, avant COMMIT** (tous passés) :

| Contrôle | Résultat |
|---|---|
| Déclinaisons des 24 produits encore en « Taille » ou « Taille enfant » | 0 |
| Déclinaisons portant 2 attributs d'un même groupe | 0 |
| Déclinaisons des 24 produits en « Pointure » | 175 / 175 |
| Nombre de déclinaisons par produit | inchangé |
| Références, prix, prix d'achat, déclinaison par défaut, écotaxe, quantité minimale | inchangés |
| Images de déclinaison | inchangées |
| Stock (`stock_available`) | inchangé |
| Lignes d'index de facettes « Taille » ou « Taille enfant » restantes | 0 |

## Après COMMIT

| Action | Résultat |
|---|---|
| Réindexation des attributs pour les facettes (`indexAttributes`) | `ps_layered_product_attribute` : 5 648 → 5 639 lignes (−9 doublons d'index). Pour les 24 produits : 22 lignes « Couleur » et 166 lignes « Pointure », plus aucune « Taille » |
| Cache des blocs de filtres | Vidé (0 ligne) |
| Index de recherche des 24 produits | 24/24 |
| Cache PrestaShop (Smarty, XML, médias, Symfony) | Vidé |

**Vérifications, comparées à la photographie d'avant** :

| Vérification | Résultat |
|---|---|
| Déclinaisons des 24 produits hors « Pointure » pour la taille | **0** ✅ |
| Les 175 déclinaisons (166 basculées et 9 déjà en Pointure) : produit, id et référence | **identiques** ✅ |
| Nombre de déclinaisons par produit | **identique** ✅ |
| Libellés des attributs de chaque déclinaison (« 40,5 », « 35-39 »…) | **identiques**, seul le groupe a changé ✅ |
| Groupes portés par les 24 produits | Avant : Taille 146, Taille enfant 20, Pointure 9, Couleur 166. Après : **Pointure 175, Couleur 166** ✅ |
| Valeurs du groupe « Pointure » | 32 → 43 |

**Contrôle sur le site**, fait depuis le serveur, qui est autorisé derrière l'authentification HTTP :

| Page | HTTP | Résultat |
|---|---|---|
| Corozal Drystar Bottes (3PW22000210X) | 200 | Sélecteur « Pointure », aucune « Taille » ✅ |
| Offroad Chaussettes (3GG24002190X) | 200 | Sélecteur « Pointure », aucune « Taille » ✅ |
| Flame Bottes Enfants (3HS21003360X) | 200 | Sélecteur « Pointure », aucune « Taille » ✅ |
| Catégorie « Bottes et baskets moto » (#512) | 200 | **Pas de filtre « Pointure »** ⚠️, aucune « Taille » |

> ⚠️ **Le filtre « Pointure » n'apparaît pas sur la catégorie #512, et ce n'est pas lié à la correction.** Le modèle de filtres de cette catégorie (`ps_layered_category`) ne contient **aucun filtre d'attribut**. Il ne compte que Catégorie, Genre, Collection, Prix et Marque ; il n'y avait pas de filtre « Taille » avant non plus.
>
> Les 37 mentions « pointure » de la page viennent des liens produits (`#/…/50-pointure-39`). « Taille » ne répète donc plus les pointures, mais pour qu'un filtre « Pointure » s'affiche, il faut **ajouter le groupe « Pointure » au modèle de filtres de la catégorie**, en back-office (Recherche à facettes) ou par script.
>
> Hors périmètre de cette étape : **rien n'a été modifié**, en attente de ta décision.

## Valeurs de « Taille » / « Taille enfant » devenues sans déclinaison — non supprimées

37 valeurs, conservées comme demandé :

- **Taille (25)** : 40,5 · 44,5 · 45,5 · 37 · 37,5 · 38 · 38,5 · 42,5 · 48,5 · 49,5 · 35-39 · 43-46 · 47-49 · 39-42 · 6/39 · 7/40,5 · 8/42 · 9/43 · 10/44,5 · 11/45,5 · 12/47 · 13/48 · 40-43 · 8,5/42 · 9,5/43
- **Taille enfant (12)** : 34 · 35,5 · 37 · 38 · 39 · 40,5 · 32 · 33 · 35 · 36 · 40 · 42

## Doublons de déclinaisons — non nettoyés (point 7)

**9 des 18 paires** concernent ces produits : 3GG240021902, 3GG250025101, 3HS210033601, 3HS220042901, 3PW220002102, 3PW240041805, 3PW250000501, 3PW250000601 et 3PW250004201.

Dans chacune, l'exemplaire récent a basculé en « Pointure ». **Les deux exemplaires sont désormais strictement identiques** : même couleur, même pointure, même référence. Conformément à la nouvelle règle, le nettoyage gardera l'exemplaire ancien, qui est la déclinaison par défaut.

Le plan de [RAPPORT_suite_v14b.md](RAPPORT_suite_v14b.md) § 3 (garder l'exemplaire conforme à v14b) est donc **caduc** pour ces 9 paires. Il est à refaire au moment du nettoyage.

## À savoir pour la suite

**La source n'est pas corrigée.** Dans le fichier v14b, les pointures de ces produits sont dans les colonnes « Taille vet adulte » (19) ou « Taille vet enfant » (20), pas dans « Taille chaussures » (22).

Un futur import en mode « Attributes » (profil 20) les rangerait de nouveau dans « Taille » ou « Taille enfant ». Il pourrait aussi recréer des déclinaisons, puisque l'appariement se fait par inclusion d'attributs.

**À corriger dans le fichier source avant le prochain import.**
