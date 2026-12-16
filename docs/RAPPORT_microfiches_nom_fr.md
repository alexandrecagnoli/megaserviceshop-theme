# Titres des planches de microfiches en français — `ps_ms_microfiche.nom_fr` (17/12/2026, 0 h 16, préprod)

- **Source** : CSV validé `MSS_titres_planches_microfiches_EN_FR_2026-12-17.csv`.
  - 82 titres sur 83 portent un titre français. Correspondance **exacte**, sensible à la casse (`BINARY`), sur `nom_constructeur` : 82 sur 82 trouvés, nombres de planches identiques au CSV.
- **Mise à jour** : **110 887 planches sur 110 889** en une transaction, après une simulation en ROLLBACK.
  - `nom_constructeur`, `date_upd` et `active` sont inchangés (vérifiés par empreinte avant COMMIT).
  - Caches PrestaShop vidés ensuite.
- **Non traitées** : les 2 planches au titre `&nbsp;`, dont le titre français est vide dans le CSV. Dans la base, ce titre s'écrit `&nbsp;` et non `&nbsp,`. Ces planches gardent `nom_fr` à NULL.
- **Sauvegarde** : `/var/www/vhosts/nuttyguru.com/backups_db/ms_microfiche_avant_nom_fr_2026-12-16_23-15-50.sql.gz`. **Retour arrière** : `var/microfiches/retour_arriere_nom_fr_2026-12-17_00-16-10.sql`, qui remet `nom_fr` à NULL partout, son état d'origine.
- **#33, FRONT WHEEL (planche courante)** :
  - `/microfiches/33-roue-avant` répond 200, avec le titre « Roue avant — GASGAS EC 300 2024 » ;
  - le h1 et le canonical sont en français ;
  - l'ancienne adresse `/33-front-wheel` répond 200, avec un canonical vers l'adresse française.
- **#31, MASK, FENDERS (titre « à vérifier »)** : `/microfiches/31-masque-et-garde-boue` répond 200, avec titre, h1 et canonical en français. L'ancienne adresse `/31-mask-fenders` répond 200, avec un canonical vers l'adresse française.
- **#33565, `&nbsp;`** :
  - inchangée, `/microfiches/33565-nbsp` répond 200 ;
  - la page affiche littéralement « &nbsp; » en titre : il faut un titre pour ces 2 planches (KTM Freeride E) ;
  - le canonical est cohérent.
- **Anciennes adresses** : elles ne sont **pas redirigées**, le module résout la planche par son numéro et ignore le slug. Elles répondent 200 avec un canonical vers l'adresse française, ce qui suffit pour le référencement. Le sitemap du module produit désormais les adresses françaises.
