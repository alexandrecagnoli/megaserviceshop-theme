-- rollback_grants.sql — PRÉPROD UNIQUEMENT. NE PAS EXÉCUTER avant le go de la phase 2.
-- Remet l'état documenté au 16/12 (matrice V2) ; le vrai point de retour est le SHOW GRANTS relevé avant la phase 2.
-- Aliases : <USER_G8>, <HOTE_G8_1>, <HOTE_G8_2>

-- Inverse de D (si appliqué) : rétablir SELECT niveau table
-- GRANT SELECT ON `mss_ps8`.`ps_customer` TO '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';

-- Inverse de C : droits d'installation
GRANT CREATE, ALTER, INDEX ON `mss_ps8`.*
  TO '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';

-- Inverse de B : retirer les droits par colonne, remettre INSERT, UPDATE de niveau table
REVOKE UPDATE (`quantity`) ON `mss_ps8`.`ps_stock_available`
  FROM '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
REVOKE UPDATE (`g7`, `client_g7`) ON `mss_ps8`.`ps_customer`
  FROM '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
REVOKE UPDATE (`g7`) ON `mss_ps8`.`ps_orders`
  FROM '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';

GRANT INSERT, UPDATE ON `mss_ps8`.`ps_product`                  TO '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
GRANT INSERT, UPDATE ON `mss_ps8`.`ps_product_shop`             TO '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
GRANT INSERT, UPDATE ON `mss_ps8`.`ps_product_attribute`        TO '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
GRANT INSERT, UPDATE ON `mss_ps8`.`ps_product_attribute_shop`   TO '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
GRANT INSERT, UPDATE ON `mss_ps8`.`ps_stock_available`          TO '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
GRANT INSERT, UPDATE ON `mss_ps8`.`ps_customer`                 TO '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
GRANT INSERT, UPDATE ON `mss_ps8`.`ps_orders`                   TO '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';

-- Inverse de A : retirer les deux lectures ajoutées (à ne faire que si G8 ne les réclame plus : peu probable)
REVOKE SELECT ON `mss_ps8`.`ps_attribute_lang`
  FROM '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
REVOKE SELECT ON `mss_ps8`.`ps_product_attribute_combination`
  FROM '<USER_G8>'@'<HOTE_G8_1>', '<USER_G8>'@'<HOTE_G8_2>';
