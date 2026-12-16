# Accès distant ShopG8 à la préprod — état, procédure, retour arrière

**Date** : 03/12/2026 · **Périmètre** : préprod uniquement (`megaserviceshop.nuttyguru.com`, base `mss_ps8`, préfixe `ps_`) · **Serveur** : VPS Plesk, Ubuntu 24.04, MariaDB 10.11.13, IP `93.90.201.182`.

> Aucun secret dans ce fichier. Le mot de passe du compte est dans `/root/.g8_acces.txt` sur le serveur (chmod 600, root). Il se transmet à G8 par un canal séparé du mail.

## 1. Pourquoi

ShopG8 (Orisha) doit lire et écrire dans la base de la préprod depuis l'extérieur. IP autorisées, et seulement celles-là : **`176.139.45.206`** et **`52.208.172.4`**.

## 2. État avant (audit du 03/12)

| Élément | Valeur |
|---|---|
| Écoute MariaDB | `127.0.0.1:3306` uniquement (aucun accès distant) |
| TLS MariaDB | désactivé (`have_ssl = DISABLED`), aucun certificat |
| Pare-feu | Plesk Firewall (iptables-nft, politique `drop`) ; ufw inactif. Règle « MySQL server » = `tcp dport 3306 accept` **ouverte à tous** (sans effet tant que l'écoute était locale) |
| fail2ban | actif, 13 jails (ssh, apache, plesk…), **aucune pour MariaDB** |
| Comptes MySQL | `alfred_mss@localhost` (appli PrestaShop), root/admin/phpmyadmin/roundcube en `localhost`, 15 comptes `wp_*` et `everyparts_db` en `Host = '%'` |
| Instance partagée | une seule instance héberge `mss_ps8`, `psa` (Plesk), `phpmyadmin`, `roundcubemail`, 15 bases `wp_*` (emotionbleue.com et autres) |
| `.htaccess` préprod | `Require valid-user` OU IP `185.74.71.126`, `83.228.254.157`, `93.90.201.182` |

## 3. Ce qui a été fait (03/12/2026, entre 15h10 et 15h25)

1. **Sauvegardes** (dans `/root`) : `mysql_avant_g8_20261203-151004.sql.gz` (toutes les bases), `iptables_avant_g8_20261203-151004.rules`, `50-server.cnf.bak_20261203-151004`.
2. **Pare-feu Plesk** : règle « MySQL server » passée en « Allow from selected sources, deny from others » avec les 2 IP. Vérifié : `ip saddr … tcp dport 3306 accept` ×2, puis `tcp dport 3306 drop`.
3. **TLS** : certificat auto-signé RSA 4096, `/etc/mysql/ssl/server-cert.pem` + `server-key.pem` (propriétaire `mysql`, clé en 600), CN = `93.90.201.182`, expire le **02/12/2029**. **Régénéré le 03/12 vers 15h45 avec SAN `IP:93.90.201.182`** (le premier certificat n'en avait pas) ; empreinte SHA-256 `85:7C:39:06:…:2B:6A:43`, identique à celle servie par MariaDB (vérifié). Anciennes versions : `server-cert.pem.bak_<date>` et `server-key.pem.bak_<date>` dans `/etc/mysql/ssl/` (la clé sauvegardée est à détruire : `shred -u /etc/mysql/ssl/server-key.pem.bak_*`). Ajouté dans `[mysqld]` de `50-server.cnf` (`ssl-ca`, `ssl-cert`, `ssl-key`). `have_ssl = YES`.
4. **Écoute** : `bind-address = 0.0.0.0` dans `50-server.cnf` **et** dans `/etc/mysql/my.cnf` (ligne 32, lue après et qui écrasait la première ; sauvegarde `my.cnf.bak_<date>`). Deux redémarrages de MariaDB (coupure de 5 à 15 s chacun).
5. **Comptes** : `g8_sync@176.139.45.206` et `g8_sync@52.208.172.4`, `REQUIRE SSL`, `MAX_USER_CONNECTIONS 10`, aucun droit global. Droits **par table** sur `mss_ps8` :
   - SELECT, INSERT, UPDATE, DELETE : `ps_product`, `ps_product_shop`, `ps_product_lang`, `ps_stock_available`, `ps_specific_price`, `ps_category_product`, `ps_product_attribute`, `ps_product_attribute_shop`.
   - SELECT, UPDATE : `ps_orders` · SELECT, INSERT : `ps_order_history`.
   - SELECT seul : `ps_order_detail`, `ps_customer`, `ps_address`, `ps_cart`, `ps_category`, `ps_category_lang`, `ps_manufacturer`, `ps_tax`, `ps_tax_lang`, `ps_tax_rule`, `ps_tax_rules_group`, `ps_currency`, `ps_order_state`, `ps_order_state_lang`.
   - Aucun accès : `ps_employee`, `ps_configuration`, `ps_module*`, `ps_access`, `ps_profile*`, tables des modules Megaservice et ba_importer.
   - Liste de départ proposée par nous : **G8 n'a pas fourni la sienne**. Une table manquante se règle par un `GRANT` supplémentaire.
6. **htpasswd** : `Require ip 176.139.45.206` et `Require ip 52.208.172.4` ajoutés dans le `RequireAny` du `.htaccess` du site (fichier **non versionné**, sur le serveur ; sauvegarde `.htaccess.bak_20261203-152244`).

7. **Comptes `wp_*` ramenés en local** (03/12, après contrôle) : les 15 comptes `wp_*` étaient en `Host = '%'` ; ils sont passés en `@'localhost'` (`RENAME USER`). Contrôle préalable : `skip_name_resolve = OFF` (donc `127.0.0.1` est reconnu comme `localhost`), les 12 `wp-config.php` trouvés utilisent `localhost:3306`, et jusqu'au 03/12 15h21 MariaDB n'écoutait qu'en local (aucune connexion externe n'a pu exister). Aucun « access denied » constaté juste après. Fichiers en root : `/root/wp_vers_localhost.sql` (appliqué) et `/root/wp_retour_arriere.sql` (retour : `mysql < /root/wp_retour_arriere.sql`). `emotionbleue.com` ne se résout pas en DNS : pas testable.
8. **`everyparts_db@'%'`** : plus utilisé (confirmé par Alex le 03/12) et sans base associée sur le serveur ; **supprimé le 03/12** (`DROP USER`). Il avait SELECT/INSERT/UPDATE/DELETE/CREATE/DROP/ALTER… sur tout `mss_ps8`, ouvert à toute IP : risque retiré. Droits d'origine sauvegardés dans `/root/everyparts_db_grants_avant.txt` (sans mot de passe : pour le recréer, il faudrait un nouveau mot de passe). Plus aucun compte en `Host = '%'` sur le serveur.
9. **Droits alignés sur la matrice ShopG8 (16/12/2026)** — la liste du point 5 est **périmée**. Référence : matrice Orisha Commerce « Accès aux tables PrestaShop (1.6 à 9.2) — Standard », décembre 2026, **version actualisée (V2)**. Écarts V2 / V1 : tables dédiées en ALL PRIVILEGES (V1 : `ps_lien` en lecture seule), lecture + écriture = SELECT, INSERT, UPDATE explicitement (sans DELETE), installation = CREATE, ALTER, INDEX sur la base, et suppression du paragraphe qui limitait l'écriture sur `ps_customer` / `ps_orders` au marquage `g7` / `client_g7`. Le client n'a souscrit **aucune option** (ni multi-base G8, ni stocks fournisseurs) : les tables `ps_baseG8`, `ps_stock_available_g8`, `ps_base_supplier`, `ps_stock_available_supplier` ne sont pas concernées. `SHOW GRANTS` relevé le 16/12 sur `g8_sync@176.139.45.206` (28 lignes) :
   - Global base : `CREATE, INDEX, ALTER ON mss_ps8.*` (installation : ajout des colonnes `g7` sur `ps_orders`/`ps_customer` et `client_g7` sur `ps_customer`, création des tables dédiées).
   - ALL PRIVILEGES : `ps_lien`, `ps_sync_shopG8_log` (tables dédiées du socle, accordées le 16/12, pas encore créées à cette date — ALL inclut CREATE). Casse à respecter : `shopG8`.
   - SELECT, INSERT, UPDATE : `ps_product`, `ps_product_shop`, `ps_product_attribute`, `ps_product_attribute_shop`, `ps_stock_available`.
   - SELECT, INSERT, UPDATE : `ps_customer`, `ps_orders` (INSERT ajouté le 16/12 pour suivre la V2 — ShopG8 peut donc créer clients et commandes ; usage exact à confirmer avec eux).
   - SELECT seul : `ps_product_lang`, `ps_manufacturer`, `ps_address`, `ps_order_detail`, `ps_order_detail_tax`, `ps_tax`, `ps_order_cart_rule`, `ps_order_history`, `ps_order_state_lang`, `ps_country`, `ps_country_lang`, `ps_carrier`, `ps_customer_thread`, `ps_customer_message`, `ps_shop`, `ps_shop_url`, `ps_configuration`.
   - Plus d'accès à `ps_specific_price`, `ps_category_product`, `ps_category*` : conforme à la matrice (ShopG8 ne crée ni produit ni catégorie).
   - Compte `@52.208.172.4` : `SHOW GRANTS` relevé le 16/12 après l'ajout d'INSERT — 28 lignes, conforme à la V2. Les GRANT ont toujours visé les 2 comptes dans la même instruction.

Vérifié : `ss` (écoute `0.0.0.0:3306`), `nft` (règles ci-dessus), `SHOW GRANTS` (24 droits par table), site préprod HTTP 200 depuis le serveur, HTTP 401 depuis une IP non autorisée. **Non testé** : connexion depuis les IP de G8 (test externe à faire avec G8 une fois le pare-feu IONOS ouvert) ; il n'existe pas de test local, le compte n'étant valable que pour les 2 IP.

## 4. Informations pour G8 (hors mot de passe)

Hôte `93.90.201.182` · port `3306` · base `mss_ps8` · préfixe `ps_` · compte `g8_sync` · TLS obligatoire (fournir `server-cert.pem`, jamais la clé). Le certificat porte le SAN `IP:93.90.201.182` : une vérification du nom d'hôte par l'IP passe, à condition que G8 fasse confiance à ce certificat (auto-signé, donc à lui fournir : `server-cert.pem`, partie publique).

## 5. Retour arrière (en root, dans cet ordre)

```bash
# 1. supprimer les comptes (coupe l'accès immédiatement)
mysql -e "DROP USER 'g8_sync'@'176.139.45.206','g8_sync'@'52.208.172.4'"
# 2. écoute et TLS (redémarrage : 5 à 15 s de coupure pour toute l'instance)
cp -p /etc/mysql/mariadb.conf.d/50-server.cnf.bak_20261203-151004 /etc/mysql/mariadb.conf.d/50-server.cnf
ls /etc/mysql/my.cnf.bak_*        # prendre la sauvegarde datée du 03/12
cp -p /etc/mysql/my.cnf.bak_<date> /etc/mysql/my.cnf
systemctl restart mariadb && ss -ltnp | grep 3306    # attendu : 127.0.0.1:3306
# 3. secrets et certificat
shred -u /root/.g8_acces.txt
rm -rf /etc/mysql/ssl            # facultatif, après retour de l'écoute locale
```

- **Pare-feu** : dans Plesk (Outils et paramètres → Pare-feu → « MySQL server »), repasser en « Deny » (le plus sûr, 3306 n'a pas à être ouvert) ou en « Allow » pour revenir à l'état d'origine. Dernier recours : `iptables-restore < /root/iptables_avant_g8_20261203-151004.rules` (Plesk réécrit ses règles, à éviter).
- **htpasswd** (dossier du site) : `cp -p .htaccess.bak_20261203-152244 .htaccess`.
- **Retrait sans tout défaire** : pour couper G8 sans redémarrer, `DROP USER` seul suffit ; pour rétablir la protection du port, repasser la règle Plesk en « Deny ».
- **Dump complet** (dernier recours, restauration de toutes les bases) : `/root/mysql_avant_g8_20261203-151004.sql.gz`.

## 6. À surveiller / reste à faire

- **Après l'installation ShopG8** (colonnes `g7`/`client_g7` et tables `ps_lien`/`ps_sync_shopG8_log` créées) : retirer le droit global, qui permet d'altérer n'importe quelle table de la base (`ps_employee` compris) — `REVOKE CREATE, INDEX, ALTER ON mss_ps8.* FROM 'g8_sync'@'176.139.45.206', 'g8_sync'@'52.208.172.4';` (la matrice ShopG8 le prévoit : exploitation courante = SELECT/INSERT/UPDATE).
- Ouverture du pare-feu **IONOS** (3306 limité aux 2 IP) et test externe : côté client (Alex).
- Pas de jail fail2ban MariaDB : les mots de passe devinés sur 3306 ne sont pas bannis. Risque faible (2 IP seulement), à revoir si une IP est ajoutée.
- ~~Comptes `wp_*` et `everyparts_db` en `Host = '%'`~~ : traité le 03/12 (voir §3 points 7 et 8).
- ~~Certificat sans SAN~~ : corrigé le 03/12 (voir §3 point 3). Reste à détruire la clé sauvegardée `server-key.pem.bak_*`.
- Le certificat expire le **02/12/2029** : à régénérer (même commande) et à renvoyer à G8.
- Compte employé back-office « G8 » (profil lecture seule) : **proposé, non créé**.
- Toute IP ajoutée plus tard doit l'être aux trois endroits : règle Plesk, `CREATE USER … @'<ip>'`, `.htaccess`.
