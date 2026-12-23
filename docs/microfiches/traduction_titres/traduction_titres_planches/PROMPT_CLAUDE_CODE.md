Contexte : Jérôme (client MSS) nous a envoyé un fichier de traduction des titres de planches de microfiches. Décision du COPROJ du 17/12 : on l'utilise pour les titres français. J'ai préparé le dossier docs/microfiches/traduction_titres/ (déposé dans le dépôt, hors commit pour l'instant) avec :
- 00_source_jerome_2026-12-09.csv : original, ne le modifie jamais
- 01_FINAL_traductions_casse_normale.csv : fichier à utiliser (Id;Anglais;Français, séparateur ;, UTF-8 BOM). Français corrigé des fautes de frappe, accents et casse normale.
- 03/04 : corrections avant/après ; 05_anomalies_a_trancher.csv : ce qui n'est PAS tranché (conflits, Id 155 et 270, anglais tronqué, caractères perdus).
Lis LISEZMOI.md du dossier.

Avant tout : lis CLAUDE.md, TECH_DEBT.md, docs/microfiches/BRIEF.md (§4.1, §4.2, §6.1) et STATUS.md, et le code actuel de l'import microfiches (ps_ms_microfiche.nom_fr et colonnes voisines). Aucun mot de passe ni jeton dans tes réponses ni dans les fichiers. Ne pousse rien en production.

PHASE 1 : analyse en LECTURE SEULE (rien n'est écrit en base ni sur la préprod).
1. Id : détermine ce que représente la colonne Id (identifiant de titre constructeur, de pictogramme, autre ?) en la comparant à la base. Prouve-le par requêtes. Si l'Id ne correspond à rien, propose un rapprochement par texte anglais normalisé (sans accents, espaces et casse normalisés). La colonne Anglais contient par endroits du français ou de l'allemand et des caractères perdus : ne t'appuie pas dessus seule.
2. Couverture : sur les 83 titres distincts en base (82 ont un nom_fr, soit 110 887 planches sur 110 889 ; 2 planches KTM Freeride E ont un titre &nbsp; ; 15 titres sont « à vérifier »), tableau : titre en base / nom_fr actuel / traduction du fichier / identique ou différent / manquant. Liste aussi les lignes du fichier sans correspondance en base.
3. Conflits : pour chaque ligne de 05_anomalies_a_trancher.csv, dis si le titre est réellement utilisé par des planches en base (nombre de planches). Les conflits non utilisés ne sont pas à trancher.
4. Casse et accents : compare le style du fichier (« Étrier de frein avant ») à ce qui est affiché aujourd'hui sur le site (casse, accents) et signale les incohérences visibles.
5. Impact URL/SEO : les URLs dérivent de nom_fr. Combien d'URLs changeraient si on remplace nom_fr ? Les anciennes URLs sont-elles redirigées ou en canonical seulement ? Effet sur le sitemap et les liens internes. Propose la mitigation (301 ou canonical).
6. Id 501 « Autocollant information technique » : ce titre est-il utilisé par des planches (lien avec la référence LI21-271-11, catégorie « Techn. information ») ?
Livrables : rapport markdown + CSV dans /tmp/trad_microfiches/ (couverture.csv, conflits_utilises.csv, lignes_sans_correspondance.csv). Réponds en français, concis, avec les chiffres. Dis-moi clairement ce que tu n'as pas pu vérifier.

PHASE 2 : seulement après mon go explicite. Script idempotent versionné dans le dépôt (jamais de modification manuelle de la base) qui :
- sauvegarde les valeurs actuelles (table de backup datée) ;
- applique la traduction uniquement aux titres correspondants et non ambigus ;
- stocke la table de traduction dans le dépôt pour que les prochains imports de microfiches CSV l'appliquent au lieu de l'écraser ;
- a un mode simulation (dry-run) qui liste avant/après ;
- ne touche pas aux 15 titres « à vérifier » ni aux conflits tant que je n'ai pas tranché ;
- vide les caches et régénère les URLs réécrites si nécessaire.
Teste en préprod, vérifie 5 planches de bout en bout (titre, URL, fil d'Ariane, balise title, canonical), donne-moi les URLs préprod.
