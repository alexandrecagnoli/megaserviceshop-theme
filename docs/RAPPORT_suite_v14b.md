# Suite de l'import v14b — jobs nocturnes, doublons de déclinaisons, simulation du 04/12 (16/12/2026, 23 h 15)

Préprod uniquement. **Rien n'a été écrit dans PrestaShop.** Seuls ont été produits une sauvegarde (fichier SQL) et des simulations. Aucun job n'a été touché.

Annexes : [annexes_v14b/](annexes_v14b/). Les deux plus gros fichiers sont dans `~/Downloads/MSS_fusion_v14/simulation_0412/`.

---

## 1. Le job HQV (profil 11) tourne-t-il cette nuit ? — Oui, mais pas comme prévu

| Élément | Valeur relevée (lecture seule) |
|---|---|
| Cron système | `import_dispatch.php` à chaque heure pleine ; il appelle le répartiteur du module, qui répond HTTP 200 en environ 1,2 s |
| `baautoimpor_is_run` | **1** depuis le **01/12 à 04 h 00** |
| `baautoimpor_id_queue` | `11,14,15` |
| `baautoimpor_product_end` | **57 502** (depuis le 01/12) |
| `ba_cronjobs_importer` | Profils 11, 14 et 15 : `imported = 0`, `status_imported = 1`. Dernière mise à jour : 01/12 00:03 (11), 30/11 (14 et 15). |
| Profil 11 | Mode `import_items = Range`, avec `new_items = Ignore` |
| Journal du module (profil 11) | 2 184 lignes par jour depuis le 02/12, à chaque heure pleine. Dernière à 23:00:02 ce soir. |
| Profils 14 (KTM) et 15 (GasGas) | **Aucune trace depuis le 30/11** |

**Ce qui se passe réellement :**
- Le module reprend un job quand `product_end` n'est pas vide, même si `is_run` vaut 1.
- **Chaque heure**, et pas seulement à 1 h, il rejoue donc le même lot figé de HQV : les **6 mêmes produits, #141338 à #141343**.
- À chaque passage, il force sur eux `active = 1` et `visibility = both`.
- Le job HQV ne relit jamais le fichier en entier. KTM et GasGas, placés derrière lui dans la file, ne tournent plus depuis le 30/11.

**Conséquences constatées ce soir :**
- **Les 4 corrections de visibilité de l'import** (8A0072334, 8A0074181, 8A0079067, 8A0086919 → « recherche seule ») ont été **annulées par le passage de 23 h**, une demi-heure après l'import. Ce sont 4 des 6 produits rejoués. Elles le seront à chaque heure tant que le job reste figé.
- **Les 18 produits désactivés ne font pas partie du lot rejoué.** Le risque qu'ils soient réactivés cette nuit est faible, tant que le job reste figé sur ces 6 produits.
- Le paradoxe : **s'il redémarrait normalement**, le job HQV relirait le fichier 0140 du 04/12. Ce fichier contient 14 des 18 références désactivées, qui seraient alors remises à `active = 1`.

## 2. Contrôle de demain matin (à lancer avant toute autre action)

Je ne peux pas me déclencher tout seul demain. Il faut lancer cette commande en lecture seule ; ce soir à 23 h 12, elle renvoie **0 actif sur 18** :

```bash
ssh drpetrea-preprod 'cd /var/www/vhosts/nuttyguru.com/megaserviceshop.nuttyguru.com && /opt/plesk/php/8.3/bin/php -r '"'"'require "config/config.inc.php"; echo Db::getInstance()->getValue("SELECT COUNT(*) FROM ps_product_shop WHERE id_shop=1 AND active=1 AND id_product IN (118893,118894,118895,118896,118897,118898,118899,118900,118901,118902,133689,133690,133691,133692,134025,134026,134027,134028)"), " actif(s) sur 18\n";'"'"''
```

S'il y en a au moins un, **je ne remets rien moi-même** : je te donne le nombre. Le retour à l'état voulu tient en une commande, qui ne touche que les produits encore actifs. Le script est idempotent et vérifie que chaque parent vend bien la déclinaison :

```bash
cd /var/www/vhosts/nuttyguru.com/megaserviceshop.nuttyguru.com
/opt/plesk/php/8.3/bin/php scripts/cli/deactivate_with_301.php var/assign_categories/desactiver_18_v14b.tsv          # simulation
/opt/plesk/php/8.3/bin/php scripts/cli/deactivate_with_301.php var/assign_categories/desactiver_18_v14b.tsv --apply  # écriture
```

## 3. Doublons de déclinaisons — nettoyage préparé, **non exécuté**

**Règle appliquée :**
1. On garde l'exemplaire dont les attributs correspondent à v14b. Ils sont résolus comme le fait le module : par la colonne du fichier, donc par le groupe d'attributs.
2. À défaut, on garde l'ancien, qui est la déclinaison par défaut.

**Pourquoi les deux exemplaires semblent identiques :** dans 15 paires, ils affichent le même libellé (« noir / 39 ») mais la taille est rangée dans un **groupe différent**. L'exemplaire ancien range la taille dans « Pointure » ou « Taille tête », alors que le fichier et les **autres déclinaisons du même produit** utilisent « Taille » ou « Taille (enfant) ». **L'exemplaire conforme à v14b est donc aussi le seul cohérent avec ses voisines.** Si on supprimait le récent, la fiche afficherait deux sélecteurs de taille.

**Les cas particuliers :**
- **3PW240013702** : v14b donne **« S »**. On garde #44102 (noir / S) et on supprime #40612 (noir / S/8).
- **3HS240017801** : la ligne v14b porte elle-même deux tailles (« XS » et « 104-116 / 3-6Y »). On garde #43316, conforme au fichier. Cette ligne du fichier est à corriger à la source.
- **3PW240015003, 3PW240015202, 3PW250025203** : les deux exemplaires sont strictement identiques. On garde l'ancien, qui est la déclinaison par défaut.

| Référence | Produit | **Gardée** | Attributs | **Supprimée** | Attributs | Motif |
|---|---|---|---|---|---|---|
| 3GG240021902 | 96552 | 42804 | rouge / 35-39 (Taille) | 39655 | rouge / 35-39 (Pointure) | conforme à v14b |
| 3GG250025101 | 96664 | 43001 | noir / 35-39 (Taille) | 39763 | noir / 35-39 (Pointure) | conforme à v14b |
| 3HS210033601 | 139886 | 43113 | gris / 32 (T. enfant) | 42233 | gris / 32 (Pointure) | conforme à v14b |
| 3HS220042901 | 139924 | 43170 | noir / 39 (Taille) | 42250 | noir / 39 (Pointure) | conforme à v14b |
| 3HS230034503 | 139959 | 43221 | blanc / M/51 (T. enfant) | 42284 | blanc / M/51 (T. tête) | conforme à v14b |
| 3HS240011201 | 139973 | 43235 | noir / XS/53-54 (Taille) | 42286 | noir / XS/53-54 (T. tête) | conforme à v14b |
| 3HS240017801 | 140015 | 43316 | noir / XS / 104-116 / 3-6Y | 42328 | noir / XS | conforme à v14b |
| 3PW220002102 | 108748 | 43704 | noir / 40,5 (Taille) | 40357 | noir / 40,5 (Pointure) | conforme à v14b |
| 3PW230034703 | 108882 | 43841 | bleu / M/51 (T. enfant) | 40469 | bleu / M/51 (T. tête) | conforme à v14b |
| 3PW240013702 | 109036 | 44102 | noir / S | 40612 | noir / S/8 | conforme à v14b (« S ») |
| 3PW240015003 | 109045 | 40621 | bleu / M/6 | 44915 | bleu / M/6 | identiques → l'ancienne |
| 3PW240015202 | 109047 | 40623 | bleu / S/5 | 44916 | bleu / S/5 | identiques → l'ancienne |
| 3PW240041805 | 109080 | 44234 | noir / 38 (Taille) | 40656 | noir / 38 (Pointure) | conforme à v14b |
| 3PW250000501 | 109135 | 44304 | noir / 39 (Taille) | 40680 | noir / 39 (Pointure) | conforme à v14b |
| 3PW250000601 | 109136 | 44311 | noir / 39 (Taille) | 40681 | noir / 39 (Pointure) | conforme à v14b |
| 3PW250004201 | 109182 | 44373 | noir / 39 (Taille) | 40727 | noir / 39 (Pointure) | conforme à v14b |
| 3PW250005601 | 109188 | 44385 | gris / XS/53-54 (Taille) | 40733 | gris / XS/53-54 (T. tête) | conforme à v14b |
| 3PW250025203 | 142938 | 44571 | noir / M/57 | 44917 | noir / M/57 | identiques → l'ancienne |

**Lignes qui seraient supprimées**, pour les 18 pa listés ci-dessus en colonne « Supprimée ». J'ai inventorié toutes les tables de la base qui portent une colonne `id_product_attribute`, `product_attribute_id` ou `id_product_attribute_item` :

| Table | Lignes |
|---|---|
| `ps_product_attribute` | 18 |
| `ps_product_attribute_shop` | 18 |
| `ps_product_attribute_combination` | 36 |
| `ps_stock_available` | 18 (quantité 0) |
| Commandes, paniers, images, prix spécifiques, fournisseurs, packs | **0** |

**Effet de bord à traiter dans la même opération :** 15 des 18 déclinaisons supprimées sont la **déclinaison par défaut** de leur produit, et `cache_default_attribute` pointe dessus. Il faut basculer le défaut sur l'exemplaire gardé :
- `product_attribute_shop.default_on` ;
- `cache_default_attribute` sur `ps_product` et `ps_product_shop`.

**Sauvegarde déjà prise** : `var/dedup_declinaisons/sauvegarde_doublons_declinaisons_2026-12-16_23-11-50.sql`, à la racine PrestaShop. Elle contient 144 lignes SQL :
- les INSERT des 90 lignes ci-dessus ;
- l'état « par défaut » des déclinaisons gardées et des produits.

**Méthode proposée au go** : `Combination::delete()` pour chacun des 18 pa, ce qui nettoie toutes les tables liées par le cœur PrestaShop, puis `Product::updateDefaultAttribute()` sur les 18 produits. Le plan complet est dans [annexes_v14b/dedup_plan.tsv](annexes_v14b/dedup_plan.tsv).

## 4. Simulation du CSV constructeur du 04/12 — **rien n'est appliqué**

**Sources** : `0150` (KTM), `0140` (HQV) et `1100` (GasGas) du 04/12, pris dans Dropbox `MEGASS_DOCS/CSV/`. Ils totalisent 133 572 références uniques. Quand une référence figure dans plusieurs fichiers, la priorité est KTM > HQV > GASGAS.

**Correspondance des colonnes** : celle des jobs nocturnes.
- `SalesPrice` → prix de vente HT ;
- `PurchasePrice` → prix d'achat ;
- `StockAvailable` → commandable : 0 → non, 1 ou 2 → oui ;
- `ArticleStatus` → visibilité : 70 → recherche seule, 80 → règle du §4.2, sinon partout.

### 4.1 Changements sur les produits existants (hors statut 80)

| Type | Changements | Détail | Exemple |
|---|---|---|---|
| **Prix de vente** (produits) | **1 110** | 120 hausses, 990 baisses, écart moyen −18,69 €. Pour 1 100 d'entre eux, le prix actuel est **celui du fichier v14**. Le rapport prix actuel / prix 04/12 vaut ×1,40 dans 536 cas. | 0000150606800 : 22,54 → 16,10 |
| Prix de vente (déclinaisons) | 9 | 3PW23000070X (+25 €), A626129910XX (−0,10 €) | 3PW230000702 : 474,95 → 499,95 |
| **Prix d'achat** (`wholesale_price`) | **46 531** | Voir l'alerte ci-dessous | 0000070405800 : 2,05 → 1,33 |
| Prix d'achat fournisseur (`product_supplier`) | 47 204 produits et 2 686 déclinaisons | La table est **vide** : il s'agirait de créations de lignes, pas de modifications | — |
| **Stock → commandable** | **992** | 833 passeraient de non commandable à commandable (StockAvailable 1 ou 2), 159 l'inverse | 0000150703800 : 0 → 1 |
| **Statut → visibilité** | **155** | 125 au statut 70 passent de partout à recherche seule ; 30 repassent de recherche seule à partout (statuts 20, 40, 50 et 60) | 0690001605000 (70) : both → search |

Détail complet dans `annexes_v14b/sim0412_*.tsv` et `~/Downloads/MSS_fusion_v14/simulation_0412/`.

> *Précision du 16/12 à 23 h 30 ([RAPPORT_wholesale_v14b.md](RAPPORT_wholesale_v14b.md)) : cet état n'est **pas** dû aux imports v13 ni v14b, qui n'ont modifié aucun `wholesale_price`. `wholesale_price` contient le SalesPrice constructeur depuis une écriture survenue entre le 03/09 et le 04/12.*
>
> ⚠️ **Prix d'achat — à arbitrer avant toute application.**
> - `wholesale_price` contient le **prix de vente** pour 46 780 produits sur 47 959.
> - `product_supplier` est vide sur toute la base.
> - **Le prix d'achat n'a donc jamais été stocké.** Les profils l'envoient vers `supplier_price_te`, mais le module ne l'écrit que si un fournisseur est mappé, et aucun ne l'est.
> - Le fichier v14 (col. 30) porte bien le bon prix d'achat, identique au 04/12 dans 45 806 cas.
> - Appliquer le 04/12 corrigerait donc 46 531 prix d'achat. Les marges affichées en back-office sont fausses aujourd'hui.
>
> ⚠️ **Prix de vente — deux sources se contredisent.** Pour 1 100 produits, le prix en base est celui du fichier v14, et il diffère du 04/12 (souvent ×1,40). **Laquelle fait foi ?** Si c'est le 04/12, il y aura 990 baisses de prix.

### 4.2 Règle du statut 80 — 896 références au 80 en base

Les 874 références de la liste v13 y sont **toutes**, plus **18 nouvelles** :

> 3GG230012301, 3HS210005702, 3HS240017402, 3HS240036600, 3HS240038202, 3HS240079201, 3HS240079203, 3HS240079205, 3HS240079217, 3HS250009702, 3HS250011002, 3HS250011302, 3HS250021503, 3KI250047001, 3PW240014801, 3PW240014902, 3PW250017904, TA202313

Les 896 se répartissent en 380 produits simples et 516 déclinaisons.

| Cas | Nombre | Simulation |
|---|---|---|
| **Simples au 80** → visibilité `none` et non commandables | **380** | 243 : partout → none et commandable → non ; 73 : partout → none, déjà non commandables ; 48 : recherche → none et commandable → non ; 15 : recherche → none, déjà non commandables ; 1 inactif (partout → none) |
| **Parents dont toutes les déclinaisons sont au 80** → masqués | **69** | Tous actifs, aucun déjà en `none`, 60 commandables : passeraient en `none` et non commandables |
| **Parents dont une partie seulement des déclinaisons est au 80** | **155** | **Rien n'est modifié**, la liste est dans [annexes_v14b/regle80_parents_partiels.tsv](annexes_v14b/regle80_parents_partiels.tsv) |

Listes : `annexes_v14b/regle80_simples.tsv` et `annexes_v14b/regle80_parents_tout80.tsv`.

**Point à décider pour les parents partiels** : une déclinaison au 80 reste aujourd'hui sélectionnable sur la fiche. Il faudrait la rendre non commandable à l'échelle de la déclinaison, c'est-à-dire stock 0 avec refus de commande. Rien n'a été fait.

### 4.3 Anomalie trouvée en route — 2 454 « simples » portent une déclinaison fantôme

- **2 454 produits simples dans v14b** ont en base **une déclinaison sans référence** : un seul attribut, en général la couleur, pa #39534 à #45149.
- Elles viennent vraisemblablement d'anciens passages en mode « Attributes », qui créent une déclinaison dès qu'une ligne porte une couleur.
- Conséquences : sur la fiche, un sélecteur à une seule valeur ; et ces produits échappent aux contrôles qui supposent qu'un simple n'a pas de déclinaison. C'est pour cela que mon premier comptage du statut 80 donnait 821 au lieu de 896.
- À traiter séparément, après décision. **Rien n'a été touché.**

## 5. TECH_DEBT

Une entrée est ajoutée : « ba_importer — job HQV figé depuis le 01/12, rejoué chaque heure ; import_guard inopérant ». L'entrée existante sur l'écrasement de `active` et `visibility` y est mise à jour.
