# Rapport — droits MySQL du compte ShopG8 (phase 1, lecture seule, préprod)

Alias : `<USER_G8>`, `<HOTE_G8_1>`, `<HOTE_G8_2>`. Aucun identifiant dans ces fichiers.
Lu : CLAUDE.md, TECH_DEBT.md (§ accès MySQL G8), `docs/INFRA_acces_g8_2026-12-03.md`, `docs/SPEC_disponibilite_stock.md`, `docs/JOURNAL_2026-10-08.md`, SPEC remplacement MSS. Aucun code d'intégration G8 dans le dépôt (ShopG8 est un logiciel externe qui se connecte en SQL) ; le JOURNAL ne mentionne pas G8 : les décisions « pas de prix / création désactivée (08/10) » viennent de ta consigne, pas d'un document relu.

## 1. Cause du signalement G8 — vérifié par la doc, pas en direct
La liste de lecture appliquée le 15/12 compte 17 tables ; la matrice en compte 19. Manquent **`ps_attribute_lang`** et **`ps_product_attribute_combination`**. Les deux tables existent. Correctif = section A de `grants_proposes.sql`.
Je n'ai **pas pu lire** `SHOW GRANTS` de G8 (pas de root, accès à `mysql` refusé) : commande à lancer par toi dans `ecart_droits_actuels.md`.

## 2. État de l'installation — vérifié en base
| Point | Résultat |
|---|---|
| Préfixe | `ps_` (confirmé) |
| `ps_lien` | existe, 18 lignes |
| `ps_sync_shopG8_log` | existe ; G8 v7.8.6 s'est connecté aujourd'hui (11h30 depuis `<HOTE_G8_2>`, 17h25 depuis `<HOTE_G8_1>`, synchro « Products » terminée `done` à 17h39) |
| Colonnes | `g7` sur `ps_orders` et `ps_customer` (int(1), défaut 1), `client_g7` sur `ps_customer` (varchar(7), NULL) |
| Conclusion | **phase d'installation passée** → CREATE / ALTER / INDEX sur la base ne sont plus justifiés (section C). Confirmation G8 à obtenir. |
| Options multi-base / stocks fournisseurs | **non souscrites** : les 4 tables n'existent pas, et la doc dit « aucune option » |

Constat associé : `g7 = 1` sur 100 % des lignes existantes (10 commandes, 7 clients) car c'est la valeur par défaut de la colonne ; sa signification est à demander à G8.

## 3. Jeu de droits proposé (détail : `grants_proposes.sql`)
| Table | Matrice | Proposé | Pourquoi |
|---|---|---|---|
| ps_attribute_lang, ps_product_attribute_combination | SELECT | **SELECT** (ajout) | demande de G8 |
| ps_product, ps_product_shop, ps_product_attribute, ps_product_attribute_shop | SELECT, INSERT, UPDATE | **SELECT seul** | pas de création, pas de prix, pas de réactivation |
| ps_stock_available | SELECT, INSERT, UPDATE | **SELECT + UPDATE(`quantity`)** | seul écrit voulu ; 0 produit et 0 déclinaison sans ligne de stock → INSERT inutile |
| ps_customer | SELECT, INSERT, UPDATE | **SELECT + UPDATE(`g7`,`client_g7`)** | marqueurs uniquement, INSERT à justifier |
| ps_orders | SELECT, INSERT, UPDATE | **SELECT + UPDATE(`g7`)** | idem |
| ps_lien, ps_sync_shopG8_log | ALL | ALL (inchangé) | tables dédiées |
| CREATE, ALTER, INDEX base | install seulement | **retirer** | installation faite |

**Ce qui peut casser** : G8 est conçu pour la matrice. Si sa synchro écrit d'autres colonnes (ex. `date_upd`, `physical_quantity`), l'UPDATE entier échouera. Elle est donc à retester juste après (statut `done` dans `ps_sync_shopG8_log`) ; retour arrière immédiat avec `rollback_grants.sql`. Les droits par colonne sont bien supportés par MariaDB 10.11 (non testé ici, je n'ai pas exécuté de GRANT).

## 4. Ce que je ne peux pas trancher sans G8
Voir `questions_pour_G8.md` : colonnes réellement écrites, `physical_quantity`, INSERT clients/commandes, sens de `g7`, `SELECT *` sur `ps_customer`, clés lues dans `ps_configuration`, fin d'installation.

## 5. Risques
- **Données personnelles** : `ps_customer` (7 lignes : nom, e-mail, naissance, **hash de mot de passe, `secure_key`, jeton de réinitialisation**), `ps_address` (15), commandes (10), `ps_customer_message` (0 aujourd'hui). Volumes de préprod, mais structure identique à la prod. Option D (SELECT par colonnes sans les secrets) prête, soumise à la réponse sur `SELECT *`.
- **`ps_configuration`** : lisible en entier. 33 noms de clés de type secret détectés (valeurs non lues), dont `PS_ACCOUNTS_RSA_PRIVATE_KEY`, `PS_ACCOUNTS_OAUTH2_CLIENT_SECRET`, jetons Firebase, `PS_MAIL_PASSWD`, `PS_MAIL_DKIM_KEY`, `KLAVIYO_WEBSERVICE_KEY`, `CRONJOBS_EXECUTION_TOKEN`, `NW_SALT`. Risque **déjà accepté par toi le 15/12** ; MariaDB ne filtre pas par ligne. Seule parade possible : la question 6 à G8.
- **Écrasement de nos produits** : avec UPDATE de niveau table, G8 pourrait modifier `price`, `wholesale_price`, `active`, `available_for_order`, `visibility` (alimentés par import constructeur), et `out_of_stock` (que la SPEC stock laisse à son défaut). Pas de trace d'un tel écrasement observée (2 produits créés le 16/12, réf. constructeur, vraisemblablement import ; non attribué avec certitude).
- **Réactivation** : 42 produits désactivés. Le droit UPDATE sur `ps_product` / `ps_product_shop` est la voie par laquelle G8 pourrait réactiver ; le retirer ferme cette voie (en plus du job HQV, déjà documenté dans TECH_DEBT).
- **Stock** : 7 lignes de `ps_stock_available` ont `quantity > 0` (somme 15) : cohérent avec une écriture par G8 (non attribuée avec certitude ; la SPEC disait 0 partout hors 1 produit).

## 6. Phase 2 (après ton go)
Je n'ai pas de root : les GRANT/REVOKE seront à exécuter par toi sur le serveur (comme le 15/12). Je fournirai les commandes substituées, nous relèverons `SHOW GRANTS` avant/après, puis je journaliserai dans le dépôt (sans identifiants) et ajouterai une entrée à TECH_DEBT.md.

## 7. Statut (journal)
- **18/12/2026** — phase 1 (lecture seule) faite sur la préprod : état de l'installation relevé en base, écart avec la matrice établi à partir de la doc (SHOW GRANTS non lisible sans root), jeu de droits restreint et retour arrière rédigés, questions G8 listées. **Rien exécuté** : `grants_proposes.sql` et `rollback_grants.sql` contiennent des alias à substituer.
- **Phase 2 : en attente du go d'Alex** (exécution en root par Alex, SHOW GRANTS avant/après, à journaliser ici).
- **23/12/2026, 15 h 50 — section A appliquée par Alex (root)** après un second mail de G8 (Orisha) réclamant ces deux tables. Comptes visés retrouvés via `mysql.tables_priv` (droits sur `ps_lien`) : 2 comptes, un par hôte. Sauvegarde des droits avant : `/root/g8_grants_avant_2026-12-23_1550.txt` (56 lignes). Ajout : `GRANT SELECT` sur `ps_attribute_lang` et `ps_product_attribute_combination`. Après : 60 lignes, soit +4 (2 tables × 2 comptes), aucun autre changement. Retour arrière : `REVOKE SELECT` sur ces deux tables (déjà prévu dans `rollback_grants.sql`). Sections B, C, D **non appliquées** (en attente des réponses de G8).
- **Accès au back-office** : G8 dit ne pas pouvoir ouvrir les pages d'administration. Aucun compte employé ne leur a été créé (proposé le 03/12, jamais fait). En attente : la liste des pages voulues (leur mail est coupé à « Exemples : ») avant de choisir un profil.
- Les fichiers de ce dossier sont des copies des livrables produits dans `/tmp/g8_tables/`.
