# `wholesale_price` — est-ce notre import v14b ? (16/12/2026, 23 h 30)

Vérification **en lecture seule**. Aucun profil, aucun job et aucune table n'ont été modifiés.

Sources :
- 4 sauvegardes de la base, analysées hors serveur ;
- la base actuelle ;
- le code de `ba_importer` (`classes/ajaximport.php` pour les profils 8, 19 et 20 ; `classes/autoimport.php` pour les crons) ;
- les CSV constructeur du 04/12.

## Réponse courte

**Non, l'import v14b n'a écrit aucun `wholesale_price`, et l'import v13 non plus.** `wholesale_price` contenait déjà le prix de vente constructeur le **04/12 à 3 h 30**, douze jours avant ces deux imports. Le prix d'achat (`PurchasePrice`) n'est stocké **nulle part** : ni dans `wholesale_price`, ni dans `product_supplier`, qui est vide dans toutes les sauvegardes.

## 1. Sauvegardes : `wholesale_price` comparé à `price`

| Sauvegarde | Produits | wholesale = price | wholesale ≠ price | wholesale = 0 | `product_supplier` |
|---|---|---|---|---|---|
| 03/09/2026 (`mss_ps8_2026-09-03_10-09-32.sql.zip`) | 47 916 | 0 | 0 | **47 916** | 0 ligne |
| 04/12/2026 3 h 30 (sauvegarde quotidienne) | 47 908 | **46 311** | 1 034 | 563 | 0 ligne |
| 16/12 17 h 59, avant import v13 | 47 907 | 46 310 | 1 034 | 563 | 0 ligne |
| 16/12 21 h 31, **avant import v14b** | 47 909 | **46 780** | 564 | 565 | 0 ligne |
| **Maintenant**, après v14b | 47 959 | **46 780** | 564 | 615 (dont les 50 créés) | 0 ligne |

**Ce qui a changé entre deux sauvegardes**, produit par produit :

| Période | `price` modifié | `wholesale_price` modifié | Lecture |
|---|---|---|---|
| 03/09 → 04/12 | 1 034 | **47 341** (0 → valeur) | C'est ici que `wholesale_price` a été rempli |
| 04/12 → avant v13 | 0 | 0 | — |
| **Import v13** (avant v13 → avant v14b) | 478 | **0** | v13 a changé 478 prix de vente pour les ramener à la valeur déjà présente dans `wholesale_price`, d'où +470 sur la colonne « = price » |
| **Import v14b** (avant v14b → maintenant) | **0** | **0** | Aucun prix ni `wholesale_price` touché sur les 47 909 produits existants |

**Ce que contient `wholesale_price` aujourd'hui**, comparé aux CSV constructeur du 04/12 :

| Cas | Produits |
|---|---|
| = SalesPrice (prix de vente constructeur) seul | **45 934** |
| = SalesPrice = PurchasePrice (les deux prix sont égaux pour ces références) | 673 |
| = PurchasePrice seul | **0** |
| Autre valeur | 548 |
| 0 | 49 |
| Référence absente des CSV | 755 |

Exemple vérifié : **322200** a `price` = 11,00, `wholesale_price` = 2,45, SalesPrice = 2,45 et PurchasePrice = 1,59.

**Échantillon de 20 produits actifs** (tirage aléatoire) :

| Référence | id | price avant | wholesale avant | price maintenant | wholesale maintenant | SalesPrice 04/12 | PurchasePrice 04/12 |
|---|---|---|---|---|---|---|---|
| 79333411000 | 101800 | 129,75 | 129,75 | 129,75 | 129,75 | 129,75 | 84,34 |
| C90704050000 | 136194 | 23,50 | 23,50 | 23,50 | 23,50 | 23,50 | 15,27 |
| A67603002050 | 142175 | 54,25 | 54,25 | 54,25 | 54,25 | 54,25 | 35,26 |
| 24032975044 | 138588 | 49,20 | 49,20 | 49,20 | 49,20 | 49,20 | 31,98 |
| 95010091S | 130363 | 93,30 | 93,30 | 93,30 | 93,30 | 93,30 | 60,64 |
| 48601028S1 | 111838 | 317,90 | 317,90 | 317,90 | 317,90 | 317,90 | 206,63 |
| 54631035000 | 113497 | 101,70 | 101,70 | 101,70 | 101,70 | 101,70 | 66,10 |
| 50308898200 | 112481 | 20,85 | 20,85 | 20,85 | 20,85 | 20,85 | 13,55 |
| 58439005000 | 114809 | 203,70 | 203,70 | 203,70 | 203,70 | 203,70 | 132,40 |
| 61003024000 | 99556 | 13,20 | 13,20 | 13,20 | 13,20 | 13,20 | 8,58 |
| 26514040000 | 139010 | 75,00 | 75,00 | 75,00 | 75,00 | 75,00 | 48,75 |
| 78130038100 | 125282 | 556,50 | 556,50 | 556,50 | 556,50 | 556,50 | 361,72 |
| 60030065100 | 115599 | 18,60 | 18,60 | 18,60 | 18,60 | 18,60 | 12,09 |
| 79435952144 | 126391 | 82,50 | 82,50 | 82,50 | 82,50 | 82,50 | 53,62 |
| 8000H6491 | 140971 | 22,15 | 22,15 | 22,15 | 22,15 | 22,15 | 15,50 |
| 70145053016 | 121779 | 78,40 | 78,40 | 78,40 | 78,40 | 78,40 | 62,72 |
| 70007040000 | 121573 | 127,95 | 127,95 | 127,95 | 127,95 | 127,95 | 83,17 |
| A40035034000 | 102559 | 10,80 | 10,80 | 10,80 | 10,80 | 10,80 | 7,02 |
| 51005067100 | 112989 | 2,20 | 2,20 | 2,20 | 2,20 | 2,20 | 1,43 |
| 43570874 | 110259 | 12,45 | 12,45 | 12,45 | 12,45 | 12,45 | 8,09 |

**Origine** : `wholesale_price` a été rempli entre le 03/09 et le 04/12, avec le prix de vente constructeur, par un import dont on ne peut plus retrouver le mapping de l'époque. Deux raisons :
- les mappings des profils sont écrasés en place à chaque édition (voir TECH_DEBT) ;
- aucune sauvegarde n'existe entre le 03/09 et le 04/12.

Les 1 034 produits dont `price` ≠ `wholesale_price` dès le 04/12 sont des produits dont le prix de vente a été modifié **après** ce remplissage, par exemple ×1,40 dans le fichier v14. Leur `wholesale_price`, lui, n'a pas bougé.

## 2. Mapping des prix des 6 profils (lu en base)

Dans `ba_importer` :
- le code `8` = « Pre-tax retail price », qui écrit `price` ;
- le code `7` = « Pre-tax wholesale price », qui écrit `wholesale_price` ;
- le code `supplier_price_te` écrit dans `product_supplier`.

| Profil | Prix de vente → `price` | Prix d'achat | Commandable | Date de disponibilité |
|---|---|---|---|---|
| **n° 11 HQV (cron)** | col 5 « SalesPrice » | col 6 « PurchasePrice » → **`supplier_price_te`** | col 22 « StockAvailable » | col 23 « hqETADate » |
| **n° 14 KTM (cron)** | col 5 « SalesPrice » | col 6 → **`supplier_price_te`** | col 22 | col 23 |
| **n° 15 GASGAS (cron)** | col 5 « SalesPrice » | col 6 → **`supplier_price_te`** | col 22 | col 23 |
| n° 8 Test produit variable AC | col 28 « Prix vente HT » | col 30 « Prix achat » → **`supplier_price_te`** | col 18 et 45 | col 38 et 44 |
| n° 19 Import catalogue v13 | col 28 « Prix vente HT » | col 30 « Prix achat » → **`supplier_price_te`** | col 46 | col 45 |
| n° 20 Nouvelles déclinaisons | col 28 « Prix vente HT » | col 30 → **`supplier_price_te`** | col 46 | col 45 |

Les copies stockées dans `ba_cronjobs_importer`, celles que les crons utilisent réellement, sont **identiques** aux profils 11, 14 et 15.

**Pour les prix, rien ne diffère, sauf la disposition des fichiers.** Dans les 6 profils :
- le prix de vente va dans `price` ;
- **le prix d'achat va dans `product_supplier`, jamais dans `wholesale_price`**, car aucun profil ne mappe le code 7.

**Pourquoi le prix d'achat n'est jamais stocké** : le module n'écrit `product_supplier` **que si un fournisseur est identifié sur la ligne** (`if ($id_supplier != null)`, dans les deux classes d'import).
- Les crons ne mappent aucune colonne fournisseur.
- Les profils 8, 19 et 20 mappent « Fournisseur » (col 15), mais cette colonne est vide dans les fichiers.

Résultat : `product_supplier` compte 0 ligne dans toutes les sauvegardes. Alex a donc raison, le prix d'achat est bien mappé dans les crons, mais ce mapping n'a jamais rien écrit.

## 3. Restauration de `wholesale_price` — sans objet

Notre import n'a écrit **aucun** `wholesale_price` : 0 écart entre la sauvegarde d'avant v14b et maintenant, sur les 47 909 produits existants. Un script de restauration depuis la sauvegarde modifierait 0 ligne ; je ne l'ai donc pas préparé.

Le problème `wholesale_price` = prix de vente est antérieur à nos imports. Sa correction, qui consiste à écrire le PurchasePrice dans `wholesale_price`, relève de l'étape du 04/12 (§ 4). Elle est déjà chiffrée dans la simulation : 46 531 prix d'achat.

## 4. Utiliser le mapping des crons pour l'étape du 04/12 ?

**En partie seulement : pas en l'état, et pas seuls.**

| Besoin de l'étape du 04/12 | Mapping des crons (11 / 14 / 15) | Verdict |
|---|---|---|
| Prix de vente | SalesPrice → `price` ✅ | Possible. Mais 1 110 produits ont un prix v14 différent du 04/12, dont 990 baisses : **il faut d'abord décider quelle source fait foi**. |
| Prix d'achat | → `supplier_price_te`, jamais écrit faute de fournisseur ❌ | **Non appliqué.** Il faudrait mapper la col 6 sur le code `7` (`wholesale_price`) ou ajouter un fournisseur. Modifier le profil relève de ta décision. |
| Stock → commandable | StockAvailable → `available_for_order` ✅ | Possible : 0 → non commandable ; 1 ou 2 → commandable |
| Statuts (visibilité, règle du 80) | ArticleStatus n'est pas mappé ❌ | **Non traité par les crons.** |
| Prix des déclinaisons | Identification « Attributes » sans colonne d'attribut ❌ | Non traité (9 cas) |
| Effets de bord | **Le module force `active = 1` et `visibility = both`** sur chaque produit mis à jour | ⚠️ Un passage complet remettrait **7 268 produits « recherche seule » en « partout »** et **réactiverait 44 produits inactifs**, dont **les 18 avec redirection 301**. La garde censée l'empêcher ne fonctionne pas. |

Prérequis avant de s'appuyer sur les crons :
1. débloquer le scheduler (`is_run`, `product_end`) ;
2. réparer `import_guard`, ou protéger autrement ;
3. mapper le prix d'achat ;
4. traiter les statuts à part.

**Recommandation** :
- **Pour l'étape du 04/12** : un **script dédié** qui applique prix, prix d'achat, commandable et statuts, de façon ciblée, avec sauvegarde et simulation. Les chiffres sont déjà dans `RAPPORT_suite_v14b.md` § 4.
- **Les crons réparés** : à garder pour la synchronisation **quotidienne**, une fois les 4 prérequis remplis.
