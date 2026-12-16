# 3HS24004580X « X-Power Replacement Sole » — Taille → Pointure (17/12/2026, 0 h 03, préprod)

- **4 déclinaisons basculées vers des valeurs « Pointure » déjà existantes**, sans aucune création (le groupe compte toujours 43 valeurs) :
  - pa#42365 (41 : #775 → #901)
  - pa#43396 (43 : #796 → #780)
  - pa#43397 (44 : #812 → #902)
  - pa#43398 (47 : #799 → #783)
- **Contrôles avant COMMIT** : plus aucune déclinaison en « Taille » ; références, prix, stocks, déclinaison par défaut et images inchangés.
- **Déroulé** : simulation en ROLLBACK, puis une transaction, puis réindexation des facettes et vidage des caches.
- **Sauvegarde** : `/var/www/vhosts/nuttyguru.com/backups_db/attributs_avant_semelles_2026-12-16_23-03-31.sql.gz` (tables `ps_product_attribute_combination`, `ps_layered_product_attribute` et `ps_attribute`). **Retour arrière** : `var/pointures/retour_arriere_semelles_3HS24004580X_2026-12-17_00-03-39.sql`.
- **Fiche produit** (HTTP 200) : le sélecteur s'appelle « Pointure » et propose **41 · 43 · 44 · 47**, dans cet ordre. « Taille » n'apparaît plus.
- **Non touchés** : les 4 protège-joues (3HS24004310X, 3HS22003890X, 3PW18194001X, 3PW1819200XX) restent en « Taille » en attendant la décision du client.
