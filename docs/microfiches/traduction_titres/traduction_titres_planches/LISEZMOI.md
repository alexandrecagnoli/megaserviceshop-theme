# Traduction des titres de planches de microfiches

Décision COPROJ du 17/12/2026 : on utilise le fichier de traduction fourni par Jérôme (MSS, envoi du 09/12/2026).

| Fichier | Contenu |
|---|---|
| 00_source_jerome_2026-12-09.csv | Fichier d'origine, non modifié (UTF-8 avec BOM, séparateur ;) |
| 01_FINAL_traductions_casse_normale.csv | **À utiliser.** Colonnes Id;Anglais;Français. Français corrigé des fautes de frappe, avec accents et casse normale (majuscule initiale). Colonne Anglais inchangée. |
| 02_intermediaire_majuscules_corrige.csv | Étape intermédiaire : fautes corrigées, mais encore en majuscules sans accents |
| 03_corrections_fautes_avant_apres.csv | Les 21 corrections de fautes de frappe |
| 04_casse_avant_apres.csv | Passage en casse normale, ligne par ligne |
| 05_anomalies_a_trancher.csv | Conflits, traductions suspectes, anglais tronqué ou non anglais, caractères perdus. Rien n'y est corrigé. |
| PROMPT_CLAUDE_CODE.md | Prompt à donner à Claude Code |

## Ce qui n'a PAS été tranché
- 15 conflits (même anglais, plusieurs traductions), voir 05.
- Id 155 (« HAND BREAK CYLINDER » traduit en maître cylindre d'embrayage) et Id 270 (« Bloque ABS », peut-être « Bloc ABS »).
- 47 caractères perdus (�) dans la colonne Anglais, irrécupérables : le rapprochement doit se faire par Id ou sur le français.
- La conversion en casse normale suit un dictionnaire : AR et AV sont développés en « arrière » et « avant », et les « D » isolés deviennent « d' » (D EMBRAYAGE -> d'embrayage). Les sigles (ABS, LC8, SAS, SLS, I, II) restent en majuscules.
