# Charte graphique du portail

La feuille `public/assets/portal.css` définit les tokens dans `:root`. La charte
conserve la structure et les interactions du portail ; elle ne prévoit pas de
mode sombre ni d'animation.

## Tokens

| Usage | Tokens | Valeurs |
| --- | --- | --- |
| Fond, surface, bordure | `--bg`, `--card`, `--line` | `#F9F9F7`, `#FFFFFF`, `#D6D9DF` |
| Texte, texte secondaire | `--fg`, `--muted` | `#1B1F27`, `#5B6372` |
| Accent, survol | `--accent`, `--accent-hover` | `#0B4F9C`, `#073C79` |
| Danger, succès | `--danger`, `--ok`, `--danger-bg` | `#B91C1C`, `#15803D`, `#FBE9E9` |
| Typographie | `--font` | police système sans empattement, corps 16 px / 1,5 |
| Espacement | `--space-xs`, `--space-sm`, `--space-md`, `--space-lg` | 0,25 ; 0,5 ; 1 ; 1,5 rem |
| Bordure et rayons | `--border`, `--radius-sm`, `--radius`, `--radius-pill` | 1 px ; 6 px ; 8 px ; 999 px |

### Statuts et catégories

Utiliser chaque texte avec son fond associé, sans les intervertir. Les libellés
restent toujours visibles ; « Bloquée » est un signal complémentaire.

| Élément | Fond | Texte | Contraste |
| --- | --- | --- | --- |
| À faire (`--todo-bg` / `--todo-fg`) | `#F3F4F6` | `#4B5563` | 6,87:1 |
| Planifiée (`--scheduled-bg` / `--scheduled-fg`) | `#EAF1FE` | `#2563EB` | 4,56:1 |
| En cours (`--progress-bg` / `--progress-fg`) | `#FEF3C7` | `#B45309` | 4,51:1 |
| Terminée (`--done-bg` / `--done-fg`) | `#DCFCE7` | `#15803D` | 4,57:1 |
| Pro (`--pro-bg` / `--pro-fg`) | `#E2E8F0` | `#334155` | 8,40:1 |
| Perso (`--perso-bg` / `--perso-fg`) | `#E3EFE4` | `#3F6B45` | 5,22:1 |

Les catégories associent un symbole au libellé. L'importance associe au
libellé une, deux ou trois barres de couleur `--accent`, respectivement pour
Mineure, Majeure et Critique. Aucun de ces signaux ne repose sur la couleur
seule.

## Règles d'usage

- Une date butée passée d'une tâche non terminée utilise `--danger` ; celle du
  jour utilise `--progress-fg`. Les autres dates restent neutres. La comparaison
  utilise la date du serveur, comme le calcul de retard existant.
- La navigation possède un fond de surface distinct, un survol visible et
  `aria-current="page"` pour la page courante. Les liens dans le contenu
  conservent leur soulignement.
- Les noms de projet restent sur des mots entiers ; le tableau défile
  horizontalement si nécessaire.
- Les couleurs sont définies par des variables CSS et non dans les gabarits.
  Les couples texte/fond doivent garder un contraste WCAG AA d'au moins 4,5:1.
  Vérification automatisée : `php tests/CharterTest.php`.
