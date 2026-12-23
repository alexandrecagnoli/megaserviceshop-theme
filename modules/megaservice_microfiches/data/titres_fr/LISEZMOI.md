# Titres français des planches de microfiches

Source : fichier de traduction de Jérôme (MSS, 09/12/2026), retenu au COPROJ du 17/12/2026.
Copie d'origine et étapes de correction : `docs/microfiches/traduction_titres/`.

| Fichier | Rôle |
|---|---|
| `traduction_titres.csv` | Un titre anglais de planche → son titre français. Colonne `statut` : `client` (appliqué), `attente_jerome` (titre actuel conservé), `provisoire` (absent du fichier client, titre Alfred conservé). |
| `choix_jerome.csv` | Les 8 points en attente de Jérôme. Colonne `choix` vide = rien n'est appliqué. |

Rapprochement sur le texte anglais (`nom_constructeur`), espaces et casse normalisés : la colonne Id du
fichier client ne correspond à rien en base. La traduction du client n'est pas corrigée.

## Qui l'utilise
- `scripts/apply_titres_fr.php` : met à jour `nom_fr` des planches existantes (statut `client` et choix remplis).
- L'import des microfiches : une planche **créée** reçoit son titre français depuis cette table (tout statut).
  Une planche existante garde son `nom_fr`.

## Quand Jérôme aura répondu
1. Remplir la colonne `choix` de `choix_jerome.csv` (le titre français exact à afficher).
2. Commit, push, déploiement.
3. Sur le serveur, depuis la racine PrestaShop :
   - simulation : `php modules/megaservice_microfiches/scripts/apply_titres_fr.php`
   - application : `php modules/megaservice_microfiches/scripts/apply_titres_fr.php --apply --expect=<nombre annoncé par la simulation>`
4. Les anciennes adresses redirigent automatiquement (301) vers les nouvelles.

Seuls 4 des 8 points touchent des planches : FUEL PUMP (1 542), INSTRUMENTS / LOCK SYSTEM (1 848),
THROTTLE BODY (1 525), EVAPORATIVE CANISTER (702).
