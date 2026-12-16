# Rapport — import catalogue v14b en PRÉPROD (16/12/2026, 22 h 31 – 22 h 56, heure de Paris)

Préprod `megaserviceshop.nuttyguru.com`. **Rien n'a été écrit en production.**

Statuts, prix du 04/12 et règle des 874 références au statut 80 : **non traités**, c'est l'étape suivante.

## Sauvegarde

| Quoi | Fichier (serveur) |
|---|---|
| Base complète avant import | `/var/www/vhosts/nuttyguru.com/backups_db/mss_ps8_avant_import_v14b_2026-12-16_21-31-47.sql.gz` |
| Associations Accueil avant restauration | `var/assign_categories/accueil_2026-12-16_22-41-57.sql` |
| Catégories des 50 produits créés | `var/assign_categories/produits_2026-12-16_22-41-27.sql` |
| Retour arrière TVA, show_price et dates | `var/assign_categories/retour_arriere_tva_dates_v14b_2026-12-16_22-42-52.sql` |
| Retour arrière des 18 désactivations | `var/assign_categories/retour_arriere_desactivation_18_v14b_2026-12-16_22-55-44.sql` |

La sauvegarde complète pèse 129 Mo : gzip est valide et le dump est complet (382 tables). Les chemins `var/…` sont relatifs à la racine PrestaShop.

## Comptes avant / après

| | Avant | Après | Écart |
|---|---|---|---|
| Produits (`ps_product` / `product_shop`) | 47 909 / 47 909 | 47 959 / 47 959 | +50 |
| Produits actifs | 47 882 | 47 914 | +50 créés −18 désactivés |
| Déclinaisons | 5 143 | 5 159 | +16 |
| Associations produit-catégorie | 61 248 | 61 300 | +52 : 50 catégories principales, plus 2 liens vers la racine Kits #945 |
| Accueil (catégorie 2) | 8 273 | **8 273** | Liste identique, positions comprises |
| Attributs | 251 | 253 | +2 : « XS/4 » (groupe 8) et « S/55 » (groupe 10) |
| Produits indexés en recherche | 47 921 | 47 973 | +52 |
| Produits dans l'index de prix des facettes | 47 907 | 47 957 | +50 |

## Déroulé et contrôles

| Étape | Résultat | Contrôle |
|---|---|---|
| **Passe A** : profil 19, `--no-categories`, 49 991 lignes, 6 min | 47 850 produits mis à jour, **50 créés** | ✅ |
| **Passe B** : profil 20, `--no-categories`, 19 lignes dans l'ordre sûr | **16 déclinaisons créées**, 3 complétées d'une taille | ✅ |
| Catégories (`assign_categories_by_id.php --kits=945`) | Les 50 produits créés sont rangés ; rien n'est retiré ; aucun chemin introuvable | ✅ |
| Restauration de l'Accueil (`--accueil`) | 8 323 → 8 273, liste identique à l'avant-import | ✅ |
| Bloc produits phares (Accueil, 8 produits, ordre fixe) | Les 8 mêmes produits, dans le même ordre | ✅ |
| TVA 1 et show_price 1 sur les produits créés | 50/50 ; il ne reste aucun produit à TVA 0 | ✅ |
| Date de création des produits créés | 50/50 depuis la col. 31 (la col. 45 est vide pour les 50), du 01/01/2023 au 27/08/2026 | ✅ |
| Index de recherche, index de prix des facettes, cache des blocs de filtres, cache PrestaShop | Fait | ✅ |
| Désactivation de 18 simples avec redirection 301 vers le parent | 18/18, aucun refus | ✅ |

**Contrôles exigés, mesurés avant/après sur toute la base :**
- **Références de déclinaison existantes réécrites : 0.** Aucune déclinaison n'a changé de produit, aucune n'a disparu.
- **Produits désactivés réactivés : 0.**
- **Catégories d'un produit existant modifiées : 0.**

Les seules modifications de déclinaisons existantes sont les 3 attendues. Chacune a reçu un attribut, et sa référence n'a pas changé :

| pa | Référence | Attribut ajouté |
|---|---|---|
| #44918 | 3PW250025205 | + XL/61 |
| #44943 | 3PW240015001 | + XS/4 |
| #44944 | 3PW240015201 | + XS/4 |

Les autres changements sur des produits existants :
- **Visibilité de 4 produits** : 8A0072334, 8A0074181, 8A0079067 et 8A0086919 passent de « partout » à « recherche seule », comme le prévoit le fichier.
- **18 désactivations** demandées en étape 4.

### Ce que l'import n'a pas fait

- **LI21-271-11 n'a pas été créé.** Sa ligne n'a pas de nom, et le module la refuse (« Product Name field which is empty »). Il faut le nom de ce produit pour le créer. Il ne fait donc pas partie des 51 produits annoncés : **50 ont été créés**.
- **3HS210049XXX n'a pas été touché**, car ses 3 déclinaisons restent exclues.

### Précision sur la passe B de la v13

Le fichier de retour arrière de la v13 donne les références d'origine des deux déclinaisons qu'elle avait réécrites :
- **pa#44918** portait **3PW250025202** avant d'être renommée 3PW250025205 ;
- **pa#42825** portait **3GG240079319** avant d'être renommée 3GG240079320.

Ce soir, pa#44918 garde 3PW250025205 et reçoit la taille XL/61. Elle n'a aucune commande et aucun stock. pa#42825 n'a pas été touchée.

## Désactivations (étape 4)

Chaque produit est passé à `active = 0`, avec une redirection native `301-product` vers le parent, sur `ps_product` et `ps_product_shop`.

| Produits simples | Parent (redirection) |
|---|---|
| #133689–#133692 : A62412991040, 050, 060, 070 | A624129910XX #143539 (créé ce soir) |
| #134025–#134028 : A62612991010, 020, 030, 040 | A626129910XX #143537 |
| #118893–#118902 : 61712990100, 992800, 992900, 993000, 993100, 993800, 993900, 994000, 995100, 995200 | SMARTPHONEHÜLLE #143540 (créé ce soir) |

## ⚠️ À surveiller cette nuit

Le job constructeur HQV (profil 11, 1 h, heure de Paris) lit `0140_35_Z1_EUR_EN_csv.csv`, daté du 04/12. Ce fichier contient **14 des 18 références désactivées** : les étuis et les A626/A624. Or `ba_importer` force `active = 1` sur tout produit qu'il met à jour (voir TECH_DEBT).

La garde `import_guard` devrait corriger ce type d'écrasement, mais **elle refuse sa photographie depuis plusieurs nuits** (« Un import est en cours (ou figé) »). Sa restauration de 3 h 30 est donc inopérante (« photographie trop ancienne »).

**Conséquence possible : ces 14 produits seraient réactivés cette nuit.** Je n'ai touché ni aux jobs nocturnes ni à la garde. À vérifier demain matin ; le retour arrière ci-dessus permet de remettre l'état exact.

## Déclinaisons en double (étape 5) — aucune suppression

**18 références sont présentes deux fois dans le même produit.** Pour chacune des 36 lignes : **stock 0, aucune commande, aucun panier, aucune image**. L'exemplaire le plus ancien est la déclinaison par défaut.

Dans 13 cas, l'attribut est le même mais dans un ordre différent (« Noir / 39 » et « 39 / Noir »). Deux cas diffèrent vraiment :
- **3HS240017801** : l'exemplaire #43316 porte des attributs en trop (« Noir / XS / 104-116 / 3-6Y »), accumulés par la passe B de la v13.
- **3PW240013702** : « S/8 / Noir » d'un côté, « S / Noir » de l'autre.

| Parent | id produit | Référence | pa ancienne (défaut) | Attributs | pa récente | Attributs |
|---|---|---|---|---|---|---|
| 3GG24002190X | 96552 | 3GG240021902 | 39655 | Rouge / 35-39 | 42804 | 35-39 / Rouge |
| 3GG25002510X | 96664 | 3GG250025101 | 39763 | Noir / 35-39 | 43001 | 35-39 / Noir |
| 3HS21003360X | 139886 | 3HS210033601 | 42233 | Gris / 32 | 43113 | Gris / 32 |
| 3HS22004290X | 139924 | 3HS220042901 | 42250 | Noir / 39 | 43170 | 39 / Noir |
| 3HS23003450X | 139959 | 3HS230034503 | 42284 | Blanc / M/51 | 43221 | Blanc / M/51 |
| 3HS24001120X | 139973 | 3HS240011201 | 42286 | Noir / XS/53-54 | 43235 | XS/53-54 / Noir |
| 3HS24001780X | 140015 | 3HS240017801 | 42328 | Noir / XS | 43316 | Noir / XS / 104-116 / 3-6Y |
| 3PW22000210X | 108748 | 3PW220002102 | 40357 | Noir / 40,5 | 43704 | 40,5 / Noir |
| 3PW23003470X | 108882 | 3PW230034703 | 40469 | Bleu / M/51 | 43841 | Bleu / M/51 |
| 3PW24001370X | 109036 | 3PW240013702 | 40612 | S/8 / Noir | 44102 | S / Noir |
| 3PW24001500X | 109045 | 3PW240015003 | 40621 | Bleu / M/6 | 44915 | Bleu / M/6 |
| 3PW24001520X | 109047 | 3PW240015202 | 40623 | Bleu / S/5 | 44916 | Bleu / S/5 |
| 3PW24004180X | 109080 | 3PW240041805 | 40656 | Noir / 38 | 44234 | 38 / Noir |
| 3PW25000050X | 109135 | 3PW250000501 | 40680 | Noir / 39 | 44304 | 39 / Noir |
| 3PW25000060X | 109136 | 3PW250000601 | 40681 | Noir / 39 | 44311 | 39 / Noir |
| 3PW25000420X | 109182 | 3PW250004201 | 40727 | Noir / 39 | 44373 | 39 / Noir |
| 3PW25000560X | 109188 | 3PW250005601 | 40733 | Gris / XS/53-54 | 44385 | XS/53-54 / Gris |
| 3PW25002520X | 142938 | 3PW250025203 | 44571 | Noir / M/57 | 44917 | Noir / M/57 |

**Le 19e cas annoncé n'est pas un doublon.** Le produit 3PW240031800 (#109077) a deux déclinaisons **sans référence** (#40653 orange, #44229 noir), avec des attributs différents. Elles ont aussi stock 0 et aucune commande.

Si tu décides de nettoyer, je propose de supprimer l'exemplaire récent de chaque paire, l'ancien étant celui par défaut. **Rien n'est supprimé sans ton accord.**

## Fichiers

- Sur le poste : `~/Downloads/MSS_fusion_v14/`, qui contient les fichiers v14b, la photographie d'avant et les scripts de simulation.
- Sur le serveur : `var/ba_import_cli/` (journaux `19.log`, `20.log`, `passeA_v14b.out`, `reindex_v14b.out`) et `var/assign_categories/`.
