# Questions pour G8 / Orisha Commerce (préprod uniquement)

Contexte : nous voulons appliquer le jeu de droits le plus restreint compatible avec le fonctionnement voulu (pas de prix, pas de création de produit, stock magasin → `quantity`).

1. **Colonnes écrites** : pour chaque table en écriture (`ps_product`, `ps_product_shop`, `ps_product_attribute`, `ps_product_attribute_shop`, `ps_stock_available`, `ps_customer`, `ps_orders`), quelle est la liste exacte des colonnes mises à jour (UPDATE) et insérées (INSERT) en configuration « sans prix, sans création de produit » ? MariaDB permet des droits par colonne ; une seule colonne non autorisée dans un UPDATE fait échouer toute l'instruction.
2. **Stock** : G8 écrit-il uniquement `ps_stock_available.quantity`, ou aussi `physical_quantity`, `reserved_quantity`, `depends_on_stock`, `out_of_stock` ? Crée-t-il des lignes de stock (INSERT) pour des produits/déclinaisons nouveaux ?
3. **Produits** : avec « création de produits désactivée » et « prix non envoyés », G8 fait-il encore des INSERT/UPDATE sur `ps_product*` (ex. `date_upd`, `ean13`, `reference`, `active`) ? Peut-on le configurer pour ne jamais toucher à `active`, `price`, `wholesale_price` ?
4. **Clients et commandes** : G8 crée-t-il des clients ou des commandes dans PrestaShop (INSERT sur `ps_customer`, `ps_orders`) ? Ou se limite-t-il à poser les marqueurs `g7` / `client_g7` ? Quelle est la sémantique de `g7` (défaut = 1 sur toutes les lignes existantes : « à synchroniser » ou « déjà vu » ?).
5. **Lecture `ps_customer`** : G8 utilise-t-il `SELECT *` ? Peut-il fonctionner sans lire `passwd`, `secure_key`, `reset_password_token` (droit SELECT par colonnes) ?
6. **`ps_configuration`** : quelles clés (`name`) lit-il réellement ? Une liste fermée nous permettrait de ne pas exposer les autres (clés de modules, jetons).
7. **Installation** : est-elle terminée (tables `ps_lien`, `ps_sync_shopG8_log`, colonnes `g7` / `client_g7`) ? Peut-on retirer CREATE, ALTER, INDEX sur la base ? Les futures mises à jour de version (v7.8.6 aujourd'hui) en ont-elles besoin ?
8. **Options** : confirmer qu'aucune option (multi-base G8, stocks fournisseurs) n'est active : les 4 tables correspondantes n'existent pas.
9. **Test** : après modification des droits, pouvez-vous relancer la synchro « Products » pour vérifier qu'elle se termine en `done` ?
10. **Accès** : la liste de lecture du 15/12 omettait `ps_attribute_lang` et `ps_product_attribute_combination` : y a-t-il d'autres tables lues par G8 qui ne figurent pas dans la matrice ?
