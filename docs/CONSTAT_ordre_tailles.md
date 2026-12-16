# Ordre des tailles et des pointures — constat avant action (16/12/2026, 23 h 55)

Lecture seule. **Rien n'a été modifié** : j'attends ton accord sur l'ordre cible et sur les points à trancher.

## Ce qui décide de l'ordre affiché

| Où | Code | Tri |
|---|---|---|
| **Filtres à gauche** (ps_facetedsearch 4.0.2, `src/Filters/DataAccessor.php::getAttributes`) | `ORDER BY agl.name ASC, a.position ASC` | Le nom du groupe est le même pour toutes les valeurs : l'ordre est donc **la position de la valeur**. Le filtre n'a aucun réglage de tri. |
| **Sélecteur de la fiche produit** (`classes/Product.php`, `getAttributesGroups`) | `ORDER BY ag.position, a.position, agl.name` | Aussi **la position de la valeur** |

👉 **Modifier `ps_attribute.position` suffit** pour les deux.

**Les positions actuelles suivent l'ordre de création des valeurs.** Les débuts de liste actuels :
- Taille : S · M · XS · XL · 365 · L · M/9 · XL/36 · S/8 · XXL · 39 · 35 · 60-65 · 40,5 · S/M…
- Taille enfant : 62/0-3MO · 104/3-4Y · S/M · L / 140-152 / 8-12Y · 68/3-6MO…
- Pointure : 39 · 40,5 · 42 · 43 · 35-38 · 44,5 · 38…

Le brouillon d'ordre cible est ci-dessous. Pour la Taille, il ne liste que les valeurs utilisées par au moins une déclinaison, plus « 365 », « 405 », « 444 » et « 477 » (voir le point 1).

## Brouillon d'ordre cible

Les valeurs marquées ° n'ont **aucune déclinaison**. Ce sont les 37 orphelines laissées par la fusion des pointures. Comme demandé, **leur position ne sera pas touchée** ; elles n'apparaissent de toute façon ni dans les filtres ni sur les fiches.

**Taille (91 valeurs)** :
- XXS · XS · XS/S · XS/M · XS/L · XS/7 · XS/28 · XS/46 · XS/53-54
- S · S/M · S/8 · S/30 · S/48 · S/55-56
- M · M/L · M/9 · M/32 · M/50 · M/57-58
- L · L/XL · L/XXL · L/10 · L/34 · L/59-60
- XL · XL/XXL · XL/11 · XL/36 · XL/54 · XL/61 · XL/61-62
- XXL · XXL/12 · XXL/38 · XXL/56 · XXL/63 · XXL/63-64
- XXXL · XXXL/13 · XXXL/40 · XXXL/58
- puis les numériques : 30 · 35 · 39 · 40 · 41 · 42 · 43 · 44 · 45 · 46 · 47 · 48 · 50 · 52 · 54 · 56 · 58 · 60-65

**Taille enfant (49 valeurs)** :
- XS · XS/4 · XS / 104-116 / 3-6Y
- S/M · S/5 · S/22 · S/48 · S / 116-128 / 5-8Y
- M · M/5 · M/6 · M/24 · M/50 · M/51 · M / 128-140 / 7-10Y
- L · L/XL · L/5 · L/7 · L/26 · L/52 · L/53 · L / 140-152 / 8-12Y
- XL · XL / 152-164 / 10-14Y
- puis les tailles d'âge par taille en cm : 62/0-3MO · 68/3-6MO · 74/6-9MO · 80/9-12MO · 86/12-18MO · 92/18-24MO · 104/3-4Y · 116/5-6Y · 128/7-8Y · 140/8-10Y · 152/10-12Y · 164/12-14Y

**Pointure (43 valeurs)** :
32 · 33 · 34 · 35 · 35-38 · 35-39 · 35,5 · 36 · 36-39 · 37 · 37,5 · 38 · 38,5 · 39 · 39-42 · 6/39 · 40 · 40-43 · 40,5 · 7/40,5 · 41 · 42 · 8/42 · 8,5/42 · 42,5 · 43 · 43-46 · 9/43 · 9,5/43 · 44 · 44,5 · 10/44,5 · 45 · 45,5 · 11/45,5 · 46 · 47 · 47-49 · 12/47 · 48 · 13/48 · 48,5 · 49,5

## Points à trancher avant d'appliquer

1. **Taille — « 365 », « 405 », « 444 », « 477 »** : 4 valeurs numériques utilisées par des déclinaisons. Ce ne sont ni des tailles de vêtement ni des pointures, sans doute des erreurs de source. Je propose de les mettre **à la fin, signalées et sans y toucher**.
2. **Taille — « XXXL »** : il n'existe ni « 3XL » ni « 4XL ». Je propose de traiter XXXL comme 3XL, ce qui est fait dans le brouillon.
3. **Taille — formes « lettre/nombre »** (XS/28 pour les pantalons, M/9 pour les gants, XS/53-54 pour les casques…). Dans le brouillon, elles sont placées **après la lettre seule et ses doubles**, triées par nombre. Ta règle ne vise que les casques ; je l'étends aux autres formes lettre/nombre.
4. **Taille enfant — tailles bébé** (62/0-3MO à 92/18-24MO) : elles ne correspondent à aucune règle écrite (« Y » = ans, « MO » = mois). Je propose de les classer **avec les tailles d'âge, par taille en cm**, donc avant 104/3-4Y. Sinon, elles vont à la fin comme hors règle.
5. **Taille enfant — « S/M » et « L/XL »** : il n'existe pas de « S » ni de « XS/S » seuls. Je propose S/M en tête des S, comme dans le brouillon.
6. **Pointure — plages qui commencent par le même nombre** : 35-38 et 35-39 sont placées entre 35 et 35,5. Autre option : après 35,5, c'est-à-dire triées sur le premier nombre puis après les demi-pointures.
7. **Pointure — formes US/EU** (6/39, 8/42…) : chacune est placée **juste après la pointure européenne correspondante et ses plages**.
8. **Taille — 10 formes US/EU** (6/39, 8,5/42…) restées dans « Taille » : ce sont des orphelines (°), elles ne seront pas touchées.

Dès ton accord sur ces points, je procède comme demandé : sauvegarde, retour arrière, simulation en ROLLBACK, puis transaction, réindexation, caches et vérification sur le site.
