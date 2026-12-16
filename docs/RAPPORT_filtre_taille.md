# Filtres « Taille », « Taille enfant » et « Pointure » sur Équipement du motard (16/12/2026, 23 h 50)

Préprod uniquement. **Rien n'a été écrit en production.** Aucun produit, aucune déclinaison et aucun cron n'a été touché.

## Constats (lecture seule)

- **« Lifestyle » est la catégorie #14 « Sportswear et accessoires »**, d'après l'override d'accueil (`'lifestyle' => [14, 8]`). Son modèle n° 5 « Sportswear », qui couvre 23 catégories, **contient déjà** Taille, Taille enfant et Pointure. Ses 22 sous-catégories ont les 15 filtres du modèle. **Rien à faire.**
- **Le modèle n° 3 « Équipements du motard »** est commun aux 12 catégories 15, 62, 63, 66, 69, 503 à 507, 512 et 526. Il ne contenait **aucun filtre d'attribut** : seulement sous-catégories, Genre, Collection, prix et marque. Toutes les catégories du périmètre ont un modèle.
- **Le module masque un filtre d'attribut sans valeur** : vérifié sur le site.
  - #499 Sacs et bagages : Taille et Taille enfant sont configurés, mais aucun n'est affiché.
  - #521 Polo : seul Taille est affiché, Taille enfant n'a aucune valeur.

  On peut donc compléter le modèle n° 3 sans voir apparaître de filtres vides.

## Modification (une transaction, simulation en ROLLBACK d'abord)

1. **`ps_layered_filter`, modèle n° 3** : `layered_selection_ag_1`, `ag_8` et `ag_9` ajoutés **à la suite** des filtres existants dans le champ sérialisé, sans rien réordonner.
2. **`ps_layered_category`** : 34 lignes ajoutées (n° 1994 à 2027), à la suite des filtres de chaque catégorie.
   - **10 catégories** reçoivent Taille, Taille enfant et Pointure.
   - **#512 et #69** reçoivent Taille et Taille enfant ; leur Pointure, ajouté ce soir, est réutilisé tel quel.
   - Aucun doublon, aucun filtre existant modifié.

| Quoi | Fichier (serveur) |
|---|---|
| Sauvegarde (`ps_layered_category`, `ps_layered_filter`, `ps_layered_filter_shop`) | `/var/www/vhosts/nuttyguru.com/backups_db/layered_avant_modele3_taille_2026-12-16_22-50-23.sql.gz` |
| Retour arrière | `var/facettes/retour_arriere_modele3_2026-12-16_23-50-33.sql` : supprime les lignes 1994 à 2027 et remet le champ du modèle à l'octet près |
| Requêtes exécutées | `var/facettes/requetes_modele3_2026-12-16_23-50-33.sql` |

Ensuite : facettes réindexées, cache des filtres et cache PrestaShop vidés.

## Vérification sur le site

Faite depuis le serveur. Les comptes de chaque valeur sont comparés à la base : produits actifs et visibles du sous-arbre, puisque `PS_LAYERED_FULL_TREE` vaut 1.

| Catégorie | Taille | Taille enfant | Pointure |
|---|---|---|---|
| #69 Sous-vêtements techniques | **9 valeurs ✓** | masqué (aucune) | 6 ✓ |
| #526 Combinaison piste | **4 ✓** | masqué | masqué |
| #62 Casques | 8 ✓ | 5 ✓ | masqué |
| #66 Maillots | 7 ✓ | 12 ✓ | masqué |
| #503 Protections pilote | 17 ✓ | 2 ✓ | masqué |
| #505 Pantalons moto | 13 ✓ | 14 ✓ | masqué |
| #506 Vestes moto | 22 ✓ | 5 ✓ | masqué |
| #507 Gants moto | 12 ✓ | 4 ✓ | masqué |
| #504 Pièces détachées équipement | 21 ✓ | 4 ✓ | 18 ✓ |
| #512 Bottes et baskets moto | masqué (aucune) | masqué | 31 ✓ |
| #63 Masques | masqué | masqué | masqué |
| #509 Chaussures - Chaussettes (Lifestyle) | masqué | masqué | 19 ✓ |

✓ = valeurs et comptes **identiques à la base**. Aucun filtre vide n'apparaît nulle part.

**#15 Équipement du motard** (`/15-equipements`) est une **page hub** : navigation par sous-catégorie et cartes produits. Elle n'a pas de bloc de filtres par conception, avant comme après la modification.

**Présence dans les deux tables** :
- le modèle n° 3 se termine par `ag_1, ag_8, ag_9` ;
- les 12 catégories ont chacune une ligne Taille, une ligne Taille enfant et une ligne Pointure dans `ps_layered_category`.

Sur #512 et #69, la ligne Pointure est placée avant Taille, ce qui diffère de l'ordre du modèle. Un réenregistrement du modèle en back-office les remettra dans l'ordre du modèle, **sans rien perdre**.
