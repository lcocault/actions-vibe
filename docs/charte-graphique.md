# Charte graphique du portail

La feuille `public/assets/portal.css` définit les tokens dans `:root`. La charte
conserve la structure et les interactions du portail ; elle ne prévoit pas de
mode sombre ni d'animation.

## Tokens

| Usage | Tokens | Valeurs |
| --- | --- | --- |
| Fond, surface, séparateur | `--bg`, `--card`, `--line` | `#F4F0FA`, `#FCFAFF`, `#CFC3E0` |
| Texte, texte secondaire | `--fg`, `--muted` | `#241B33`, `#5D5370` |
| Navigation, texte | `--nav-bg`, `--nav-fg` | `#3B1F5C`, `#F3ECFB` |
| Page courante : fond, texte | `--nav-current-bg`, `--nav-current-fg` | `#5B3488`, `#FFFFFF` |
| Accent, survol, texte du bouton | `--accent`, `--accent-hover`, `--button-fg` | `#6B3FA0`, `#5B3488`, `#FFFFFF` |
| Bordure de champ, focus | `--field-border`, `--focus` | `#8C7BA8`, `#C026D3` |
| Retard, aujourd'hui, succès, fond de danger | `--danger`, `--today`, `--ok`, `--danger-bg` | `#B91C1C`, `#A14A00`, `#166534`, `#FCE7EC` |
| Typographie | `--font` | police système sans empattement, corps 15 px / 1,4 |
| Espacement | `--space-xs`, `--space-sm`, `--space-md`, `--space-lg` | 0,25 ; 0,5 ; 0,75 ; 1 rem |
| Cellules | `--cell-y`, `--cell-x` | 0,25 rem verticalement ; 0,4 rem horizontalement |
| Bordure et rayons | `--border`, `--radius-sm`, `--radius`, `--radius-pill` | 1 px ; 6 px ; 8 px ; 999 px |

### Statuts et catégories

Utiliser chaque texte avec son fond associé, sans les intervertir. Les libellés
restent disponibles sous forme de texte ou de nom accessible ; « Bloquée » est
un signal complémentaire.

| Élément | Fond | Texte | Contraste |
| --- | --- | --- | --- |
| À faire (`--todo-bg` / `--todo-fg`) | `#ECE6F3` | `#4E4560` | 7,33:1 |
| Planifiée (`--scheduled-bg` / `--scheduled-fg`) | `#DDF3F1` | `#0F6B66` | 5,48:1 |
| En cours (`--progress-bg` / `--progress-fg`) | `#FDF0D2` | `#8A4300` | 6,44:1 |
| Terminée (`--done-bg` / `--done-fg`) | `#DCF5E3` | `#166534` | 6,18:1 |
| Bloquée (`--blocked-bg` / `--blocked-fg`) | `#FCE7EC` | `#9F1239` | 6,79:1 |
| Pro (`--pro-bg` / `--pro-fg`) | `#E3E7F0` | `#33415C` | 8,26:1 |
| Perso (`--perso-bg` / `--perso-fg`) | `#F5E4F0` | `#6B2F5E` | 7,86:1 |

Les catégories associent un symbole au libellé. L'importance associe au
libellé une, deux ou trois barres de couleur `--accent`, respectivement pour
Mineure, Majeure et Critique. Aucun de ces signaux ne repose sur la couleur
seule.

## Contrastes et règles d'usage

Les rapports ci-dessous sont calculés selon la luminance relative WCAG. Chaque
couple texte/fond atteint 4,5:1 pour le texte normal ; les couples des badges
figurent dans le tableau précédent.

| Texte / fond | Contraste |
| --- | --- |
| `--fg` / `--bg`, `--card`, `--danger-bg` | 14,61:1 ; 15,83:1 ; 13,90:1 |
| `--muted` / `--bg`, `--card`, `--danger-bg` | 6,36:1 ; 6,90:1 ; 6,05:1 |
| `--nav-fg` / `--nav-bg` | 11,85:1 |
| `--nav-current-fg` / `--nav-current-bg` | 9,16:1 |
| `--accent` / `--bg`, `--card`, `--danger-bg`, `--todo-bg` | 6,57:1 ; 7,12:1 ; 6,25:1 ; 6,04:1 |
| `--button-fg` / `--accent`, `--accent-hover` | 7,38:1 ; 9,16:1 |
| `--danger` / `--bg`, `--card`, `--danger-bg`, `--todo-bg` | 5,76:1 ; 6,24:1 ; 5,48:1 ; 5,29:1 |
| `--today` / `--bg`, `--card` | 5,35:1 ; 5,80:1 |
| `--ok` / `--bg`, `--card` | 6,35:1 ; 6,88:1 |

Pour les composants non textuels, la bordure `--field-border` atteint 3,39:1
sur `--bg` et 3,67:1 sur `--card`. Le focus `--focus` atteint 4,19:1 sur
`--bg` et 4,54:1 sur `--card`. Il est entouré d'un liseré `--card` : celui-ci
contraste aussi avec la navigation (13,18:1), la page courante (8,84:1) et
l'accent des boutons (7,12:1). `--line` est réservé aux séparateurs décoratifs,
pas aux limites nécessaires pour identifier un champ.

- Une date butée passée d'une tâche non terminée utilise `--danger` ; celle du
  jour utilise `--today`. Les préfixes « En retard » et « Aujourd’hui »
  distinguent ces dates sans dépendre de la couleur. Les autres dates restent
  neutres. La comparaison utilise la date du serveur.
- La navigation possède un fond sombre distinct, un survol visible et
  `aria-current="page"` pour la page courante. Les liens dans le contenu
  conservent leur soulignement.
- Dans la liste des tâches, les noms et autres contenus longs peuvent être
  coupés pour éviter le défilement horizontal. Les autres tableaux peuvent
  défiler horizontalement si nécessaire.
- Les couleurs sont définies par des variables CSS et non dans les gabarits.
  Les couples texte/fond doivent garder un contraste WCAG AA d'au moins 4,5:1.
  Vérification automatisée : `php tests/CharterTest.php`.

## Icônes et info-bulles

Les pictogrammes SVG originaux sont intégrés dans `src/Web/View.php` et mis à
disposition sous licence [CC0 1.0](https://creativecommons.org/publicdomain/zero/1.0/).
Ils ne nécessitent ni CDN, ni police, ni compilation.

| Usage | Icône |
| --- | --- |
| Modifier, renommer | Crayon |
| Supprimer | Corbeille, couleur `--danger` |
| Démarrer, terminer | Triangle de lecture, coche |
| Planifier, modifier la planification, déplanifier | Calendrier avec plus, calendrier avec moins |
| Rouvrir, abandonner | Flèche circulaire, croix |
| À faire, planifiée, en cours, terminée, bloquée | Cercle, calendrier, horloge, coche entourée, cercle barré |
| Pro, Perso | Mallette, personne |
| Mineure, Majeure, Critique | Une, deux ou trois barres |

Les actions ne montrent que l'icône ; leur libellé inchangé est leur nom
accessible et apparaît dans une info-bulle au survol et au focus clavier.
Les pastilles de statut, d'importance et de catégorie de la liste suivent la même règle et
restent accessibles au clavier. Les SVG sont décoratifs et masqués aux
technologies d'assistance. Les zones d'action mesurent au moins 24 × 24 px,
le focus reste visible et aucun JavaScript n'est nécessaire aux actions ou aux
info-bulles. Les confirmations de suppression restent inchangées.

## Densité et adaptation

Le corps utilise 0,9375 rem, les titres sont resserrés et les textes secondaires
ne descendent pas sous 0,8125 rem (13 px avec la taille par défaut du navigateur).
Les espacements de sections, formulaires, cartes et cellules suivent les tokens
ci-dessus. Les synthèses et les cases des matrices utilisent les mêmes espaces.
Le détail d'une tâche présente deux paires libellé/valeur par ligne sur grand
écran, puis une seule sur écran étroit.

Les filtres sont regroupés dans un volet HTML repliable, ouvert lorsque des
filtres sont actifs. L'en-tête de la liste reste visible au défilement ; sur
écran étroit, les colonnes secondaires sont masquées et restent consultables
dans le détail de chaque tâche. Les indicateurs restent visibles avec leur nom
accessible et leur info-bulle au focus. Les cibles mesurent au moins 24 × 24 px ;
sur écran mobile les boutons, actions et liens de navigation mesurent au moins
44 × 44 px. Les couleurs et contrastes ne changent pas.
