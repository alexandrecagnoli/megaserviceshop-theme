-- grants_proposes.sql — PRÉPROD UNIQUEMENT (base mss_ps8). NE PAS EXÉCUTER avant le go de la phase 2.
-- Aliases à substituer au moment de l'exécution (jamais de mot de passe ici) :
--   <USER_G8>, <HOTE_G8_1>, <HOTE_G8_2>
-- Pas de GRANT OPTION. Chaque instruction vise les 2 comptes (un par hôte).
-- Avant : relever SHOW GRANTS des 2 comptes (voir ecart_droits_actuels.md).
-- Note : REVOKE d'un droit table qui n'a jamais été accordé → erreur 1141 ; si le SHOW GRANTS
--        montre autre chose que l'état documenté, adapter la section B avant d'exécuter.

-- ===== A. CORRECTIF DEMANDÉ PAR G8 — lecture seule manquante (à faire en premier) =====
GRANT SELECT ON `mss_ps8`.`ps_attribute_lang`
  TO '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
GRANT SELECT ON `mss_ps8`.`ps_product_attribute_combination`
  TO '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';

-- ===== B. RESTRICTION DES ÉCRITURES (plus strict que la matrice ; à valider avec G8, cf. questions) =====
-- Décisions : G8 n'envoie pas de prix ; pas de création de produit ; stock unique = magasin (G8 → quantity) ;
-- jamais de réactivation d'un produit désactivé. On garde SELECT, on retire INSERT/UPDATE de niveau table.

-- B1. Tables produit : lecture seule (G8 ne crée rien, n'écrit ni prix ni statut sur ces tables).
REVOKE INSERT, UPDATE ON `mss_ps8`.`ps_product`
  FROM '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
REVOKE INSERT, UPDATE ON `mss_ps8`.`ps_product_shop`
  FROM '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
REVOKE INSERT, UPDATE ON `mss_ps8`.`ps_product_attribute`
  FROM '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
REVOKE INSERT, UPDATE ON `mss_ps8`.`ps_product_attribute_shop`
  FROM '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';

-- B2. Stock : toutes les lignes existent déjà (0 produit / 0 déclinaison sans ligne) → pas d'INSERT ;
--     UPDATE limité à la colonne quantity (pas out_of_stock, depends_on_stock, etc.).
REVOKE INSERT, UPDATE ON `mss_ps8`.`ps_stock_available`
  FROM '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
GRANT UPDATE (`quantity`) ON `mss_ps8`.`ps_stock_available`
  TO '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';

-- B3. Clients / commandes : pas d'INSERT (non justifié par nos décisions) ;
--     UPDATE limité aux marqueurs G8 (g7 ; client_g7 sur ps_customer).
REVOKE INSERT, UPDATE ON `mss_ps8`.`ps_customer`
  FROM '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
GRANT UPDATE (`g7`, `client_g7`) ON `mss_ps8`.`ps_customer`
  TO '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
REVOKE INSERT, UPDATE ON `mss_ps8`.`ps_orders`
  FROM '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
GRANT UPDATE (`g7`) ON `mss_ps8`.`ps_orders`
  TO '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';

-- ===== C. TEMPORAIRE, À PASSER SÉPARÉMENT — retrait de CREATE / ALTER / INDEX =====
-- Installation constatée comme faite (tables ps_lien / ps_sync_shopG8_log et colonnes g7 / client_g7 présentes).
-- À exécuter seulement après confirmation de G8 que l'installation est terminée.
REVOKE CREATE, ALTER, INDEX ON `mss_ps8`.*
  FROM '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';

-- ===== D. OPTIONNEL, SEULEMENT SI G8 CONFIRME qu'il n'utilise pas SELECT * sur ps_customer =====
-- Masque le hash de mot de passe et les jetons (données sensibles non nécessaires à un ERP).
-- Remplace le SELECT de niveau table par un SELECT par colonnes (lister toutes les autres colonnes
-- après `SHOW COLUMNS FROM ps_customer`, sauf passwd, secure_key, reset_password_token).
-- REVOKE SELECT ON `mss_ps8`.`ps_customer` FROM '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
-- GRANT SELECT (<colonnes sans passwd, secure_key, reset_password_token>) ON `mss_ps8`.`ps_customer`
--   TO '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';

-- Après exécution : SHOW GRANTS des 2 comptes, puis demander à G8 de relancer la synchro « Products »
-- et vérifier ps_sync_shopG8_log (status = done).
