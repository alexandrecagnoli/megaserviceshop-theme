# Écart droits actuels ↔ matrice G8 (préprod `mss_ps8`, préfixe `ps_` vérifié)

Alias : `<USER_G8>` = compte ShopG8, `<HOTE_G8_1>` / `<HOTE_G8_2>` = ses deux hôtes autorisés.

## ⚠ Limite de la vérification
`SHOW GRANTS FOR <USER_G8>` **n'a pas pu être lu** : mon accès (compte applicatif PrestaShop via SSH) n'a pas le droit de lire la base `mysql` (erreur 1044), et il n'y a pas de root. L'« état actuel » ci-dessous vient donc de `docs/INFRA_acces_g8_2026-12-03.md` §3 pt 9 (relevé du 16/12, 28 lignes par hôte). **Non vérifié en direct.**

Pour le vérifier (root, sans mot de passe dans la sortie) :
```sql
SHOW GRANTS FOR '<USER_G8>'@'<HOTE_G8_1>';
SHOW GRANTS FOR '<USER_G8>'@'<HOTE_G8_2>';
```

## Écart table par table
Légende : ✅ conforme · ❌ manquant · ➕ en trop · ≠ droits différents. Colonne « état » = relevé documenté 16/12.

### Lecture seule (SELECT) — matrice : 19 tables
| Table | Existe | État (doc 16/12) | Écart |
|---|---|---|---|
| ps_product_lang, ps_manufacturer, ps_address, ps_order_detail, ps_order_detail_tax, ps_tax, ps_order_cart_rule, ps_order_history, ps_order_state_lang, ps_country, ps_country_lang, ps_carrier, ps_customer_thread, ps_customer_message, ps_shop, ps_shop_url, ps_configuration (17) | oui | SELECT | ✅ |
| **ps_attribute_lang** | oui (273 lignes) | **absent de la liste** | ❌ **manquant** |
| **ps_product_attribute_combination** | oui (7 517 lignes) | **absent de la liste** | ❌ **manquant** |

C'est exactement ce que signale G8 : la liste de lecture du 15/12 a été saisie avec 17 tables au lieu de 19.

### SELECT, INSERT, UPDATE (sans DELETE) — matrice : 7 tables
| Table | État (doc 16/12) | Écart |
|---|---|---|
| ps_product, ps_product_shop, ps_product_attribute, ps_product_attribute_shop, ps_stock_available | SELECT, INSERT, UPDATE | ✅ conforme à la matrice (mais trop large pour nos décisions, voir rapport) |
| ps_customer, ps_orders | SELECT, INSERT, UPDATE (INSERT ajouté le 16/12) | ✅ conforme à la matrice V2 |

### Tables dédiées — tous privilèges
| Table | Existe | État | Écart |
|---|---|---|---|
| ps_lien (18 lignes), ps_sync_shopG8_log (3 lignes) | oui, créées par G8 | ALL PRIVILEGES | ✅ |

### Options (non souscrites)
ps_baseG8, ps_stock_available_g8, ps_base_supplier, ps_stock_available_supplier : **absentes de la base**, et la doc indique « aucune option souscrite » → ✅ rien à accorder.

### Installation (CREATE, ALTER, INDEX)
| Droit | État | Écart |
|---|---|---|
| CREATE, ALTER, INDEX sur `mss_ps8.*` | accordés (global base) | ➕ **en trop maintenant** : l'installation est passée (voir rapport §2). Matrice : « à l'installation seulement ». |

### Aucun autre droit hors matrice
Selon la doc, il n'y a plus d'accès à ps_specific_price, ps_category*, etc. (retirés le 15/12). **Non revérifié en direct.**
