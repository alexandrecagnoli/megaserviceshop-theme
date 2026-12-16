# Ordre des tailles et des pointures — appliqué (17/12/2026, 0 h 00)

Préprod uniquement. **Rien n'a été écrit en production.**

Seul `ps_attribute.position` a été modifié. Aucun renommage, aucune fusion, aucune suppression ; les déclinaisons, les produits et les crons ne sont pas touchés. Les 37 valeurs orphelines (sans déclinaison) gardent leur position.

Le constat préalable est dans [CONSTAT_ordre_tailles.md](CONSTAT_ordre_tailles.md). Les filtres à facettes comme le sélecteur des fiches produit trient sur cette position.

## Sauvegarde et retour arrière (serveur)

| Quoi | Fichier |
|---|---|
| Sauvegarde de `ps_attribute`, `ps_attribute_lang` et `ps_attribute_shop` | `/var/www/vhosts/nuttyguru.com/backups_db/attribute_avant_ordre_tailles_2026-12-16_22-56-30.sql.gz` |
| **Retour arrière, à utiliser seul** | `var/facettes/retour_arriere_ordre_tailles_v2_vers_origine_2026-12-16_23-57-47.sql` : remet les 183 valeurs des 3 groupes à leur position d'avant les deux passes |

**Deux passes ont été nécessaires.** La première réutilisait les positions déjà occupées. Or **7 paires de valeurs partageaient la même position dans chaque groupe** : `ba_importer` crée les valeurs avec `position = nombre de valeurs du groupe`. Sur ces égalités, l'ordre affiché restait aléatoire : par exemple 36 avant 35,5, ou M avant S/M.

La seconde passe attribue des positions uniques, 0 à n−1, aux valeurs utilisées. Chaque passe a été faite avec une simulation en ROLLBACK, puis une transaction, puis réindexation des facettes et vidage des caches.

## Ordre appliqué

**Taille** : 65 valeurs utilisées sur 66 ont changé de position.

> XXS · XS · XS/7 · XS/28 · XS/46 · XS/53-54 · XS/S · XS/M · XS/L · S · S/8 · S/30 · S/48 · S/55-56 · S/M · M · M/9 · M/32 · M/50 · M/57-58 · M/L · L · L/10 · L/34 · L/59-60 · L/XL · L/XXL · XL · XL/11 · XL/36 · XL/54 · XL/61 · XL/61-62 · XL/XXL · XXL · XXL/12 · XXL/38 · XXL/56 · XXL/63 · XXL/63-64 · XXXL · XXXL/13 · XXXL/40 · XXXL/58 · 30 · 35 · 39 · 40 · 41 · 42 · 43 · 44 · 45 · 46 · 47 · 48 · 50 · 52 · 54 · 56 · 58 · 60-65 · **365 · 405 · 444 · 477**

Dans chaque lettre, l'ordre est le suivant :
- d'abord la taille en lettres simple ;
- puis les tailles mixtes, par chiffre, la valeur simple avant la plage (XL/61 avant XL/61-62) ;
- puis les doubles tailles (S/M), qui précèdent la taille en lettres suivante.

Il n'existe ni « 3XL » ni « 4XL » en base : « XXXL » suit directement « XXL ».

**Taille enfant** : 37 valeurs.

> XS · XS/4 · XS / 104-116 / 3-6Y · S/5 · S/22 · S/48 · S / 116-128 / 5-8Y · S/M · M · M/5 · M/6 · M/24 · M/50 · M/51 · M / 128-140 / 7-10Y · L · L/5 · L/7 · L/26 · L/52 · L/53 · L / 140-152 / 8-12Y · L/XL · XL · XL / 152-164 / 10-14Y · **bébé :** 62/0-3MO · 68/3-6MO · 74/6-9MO · 80/9-12MO · 86/12-18MO · 92/18-24MO · **âge :** 104/3-4Y · 116/5-6Y · 128/7-8Y · 140/8-10Y · 152/10-12Y · 164/12-14Y

**Pointure** : 43 valeurs.

> 32 · 33 · 34 · 35 · 35-38 · 35-39 · 35,5 · 36 · 36-39 · 37 · 37,5 · 38 · 38,5 · 39 · 39-42 · 6/39 · 40 · 40-43 · 40,5 · 7/40,5 · 41 · 42 · 8/42 · 8,5/42 · 42,5 · 43 · 43-46 · 9/43 · 9,5/43 · 44 · 44,5 · 10/44,5 · 45 · 45,5 · 11/45,5 · 46 · 47 · 47-49 · 12/47 · 48 · 13/48 · 48,5 · 49,5

**Valeurs hors règle** : aucune. « 365 », « 405 », « 444 » et « 477 » sont placées en fin de groupe, comme décidé. **Un seul produit les utilise** : **3AG24004850X « D3O Viper Pro Protecteur dorsal »** (actif), une déclinaison chacune. Ce sont vraisemblablement des longueurs de dorsale en mm, pas des erreurs.

## Vérification sur le site (depuis le serveur)

| Page | Filtre ou sélecteur | Résultat |
|---|---|---|
| #69 Sous-vêtements techniques | Taille : XS/S · S · M · M/L · L · XL · XL/XXL · XXL · XXXL | ✓ |
| #526 Combinaison piste | Taille : S/48 · XL/54 · XXL/56 · XXXL/58 | ✓ |
| #503 Protections pilote | Taille : XS · XS/S · XS/M · S · S/30 · S/M · M · M/32 · M/L · L … XXL/38 | ✓ |
| #512 Bottes et baskets moto | Pointure : 32 … 35 · 35,5 · 36 … 42 · 8/42 · 8,5/42 · 43 … 13/48 | ✓ |
| #66 Maillots et #505 Pantalons | Taille enfant : lettres, puis âges 104 → 164 | ✓ |
| Fiche 3PW24002870X | Sélecteur Taille : XXS · XS · S · M · L · XL · XXL · XXXL | ✓ |
| Fiche 3GG25001550X | Sélecteur Taille enfant : 104/3-4Y → 164/12-14Y | ✓ |
| Fiches 3AG24004850X et 3PW25000050X | 365 → 477 ; 39 → 45 | ✓ |

## À savoir

**Un import qui crée de nouvelles valeurs les placera en fin de groupe**, avec une position éventuellement en double. Elles seront donc hors ordre jusqu'au prochain repositionnement. Les scripts sont conservés dans `~/Downloads/MSS_fusion_v14/` pour pouvoir le rejouer.
