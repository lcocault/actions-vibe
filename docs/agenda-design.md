# Conception : agenda et authentification

## Périmètre et état actuel

Le site reçoit les réunions de l'automatisation externe : il ne consulte ni Gmail ni Outlook. L'import en lot est un ensemble d'upserts, jamais une synchronisation par fenêtre ; une suppression à la source est transmise explicitement, réunion par réunion, par REST ou MCP.

Il n'existe pas encore de `docs/architecture.md`. L'architecture constatée dans le dépôt est la suivante :

- `public/index.php` route `/api/...` vers `App\Api\TaskApi` ou `ProjectApi`, `/mcp` vers `App\Mcp\McpServer` et le reste vers `App\Web\Portal`. Le portail appelle directement les mêmes `TaskApi` et `ProjectApi` ; `McpServer` les appelle aussi. Ces classes et les modèles `App\Task\Task`, `Project` et leurs repositories forment aujourd'hui la couche commune, sans classe de service distincte. Les règles agenda doivent être partagées à cet endroit ou dans un nouveau service appelé par les trois interfaces, sans les recopier dans les vues ou adaptateurs.
- PostgreSQL contient `task`, `task_dependency` et `project` (`migrations/001` à `005`). `TaskRepository`, `DependencyRepository` et `ProjectRepository` assurent la persistance. `task.project` est une référence **nullable au nom** du projet ; `task.category` est aussi stockée sur la tâche. `TaskApi` impose la catégorie du projet lorsqu'il existe et `ProjectRepository` la propage lors d'un changement. Les tâches sans projet existent et ont leur propre catégorie.
- `App\Task\Status` utilise `a_faire`, `en_cours`, `terminee`, avec des transitions supplémentaires par rapport au workflow demandé ; `completed_at` et la création de l'occurrence suivante d'une tâche récurrente sont liés à la clôture. `due_date` est une date butée, pas une plage horaire ; `duration_minutes` est une estimation, pas une réservation.
- `App\Web\Session` crée en session un jeton CSRF aléatoire, comparé avec `hash_equals` ; `Portal::handle` le vérifie sur les POST. Son cookie est `HttpOnly`, `SameSite=Lax`, sans `Secure` explicitement configuré. Il n'y a pas d'authentification actuellement. Les routes API et MCP n'utilisent ni session ni CSRF. Aucun contrôle applicatif de `Host` ou `Origin` n'est en place.
- Les fichiers SQL numérotés de `migrations/` sont exécutés par PostgreSQL à la **première création** du volume Docker seulement ; ils doivent être appliqués manuellement sur une base existante. Il n'y a ni registre de migrations ni mécanisme de retour arrière automatique.

## Créneaux réservés

Créer une table `reserved_slot` pour les réunions, distincte des tâches :

| Champ | Choix |
|---|---|
| `id` | Identifiant interne `BIGINT` généré, clé primaire. |
| `title` | Texte original non vide, maximum 255 caractères ; vérifier qu'il n'est pas blanc sans le modifier ni le tronquer. |
| `starts_at`, `ends_at` | Instants `TIMESTAMPTZ` non nuls, fin strictement après début. |
| `category` | `Pro` ou `Perso`, non nulle. |
| `external_id` | Identifiant opaque non vide fourni par l'appelant, maximum 255 caractères, conservé sans normalisation ; unique avec `category`. |
| `created_at`, `updated_at` | `TIMESTAMPTZ` non nuls, création conservée lors d'un upsert, mise à jour à chaque modification. |

La clé `(category, external_id)` rend l'upsert idempotent sans confondre les deux sources actuelles : Gmail Perso et Outlook Pro. L'appelant doit fournir un identifiant stable et unique **dans sa catégorie**, notamment pour chaque occurrence d'une réunion récurrente. Si plusieurs sources partagent un jour une catégorie, il devra aussi les distinguer dans cet identifiant ; ajouter une colonne de source n'est pas nécessaire aujourd'hui. Un changement de catégorie change la clé : l'automatisation supprime l'ancienne réunion puis crée la nouvelle. Une suppression d'une clé absente retourne une erreur explicite.

Les instants sont normalisés en UTC en entrée et en sortie API (RFC 3339 avec `Z`), stockés en `TIMESTAMPTZ` et affichés en `Europe/Paris`. PostgreSQL conserve un instant, pas le fuseau d'origine : fixer la session SQL en UTC et convertir explicitement à la présentation. REST et MCP exigent un décalage explicite (`Z` ou `±hh:mm`), jamais une heure naïve. Pour les formulaires du portail, interpréter l'heure locale en `Europe/Paris` et refuser les heures inexistantes ou ambiguës au changement d'heure, avec un message demandant un instant non ambigu ; ne pas choisir silencieusement un décalage. Pour une semaine locale, convertir séparément les deux lundis minuit en UTC : elle peut durer 167 ou 169 heures. Une réunion à cheval sur plusieurs jours est découpée seulement pour l'affichage.

Alternative écartée : stocker des heures locales ou un décalage fixe ferait perdre l'instant correct lors des changements d'heure. Les titres restent tels quels en base et dans les réponses, mais doivent toujours être échappés à l'affichage HTML.

## Planification des tâches

Ajouter à `task` deux colonnes `scheduled_start` et `scheduled_end` de type `TIMESTAMPTZ` nullable. Une seule plage par tâche : c'est suffisant pour la première version et évite une table de segments, une agrégation et des règles de dépendance plus complexes. Le fractionnement en plusieurs plages pourra être conçu séparément si nécessaire ; on peut déjà décomposer le travail en plusieurs tâches.

- Les deux bornes sont présentes exactement lorsque le statut est `scheduled`, absentes pour `todo`, `in_progress` et `done` ; la fin est strictement postérieure au début. Une contrainte SQL et la validation métier protègent ces invariants. `scheduled → todo` efface les deux bornes ; `scheduled → in_progress` les efface également. La plage n'est pas un historique. `duration_minutes` reste indépendante et n'impose pas la longueur de la plage.
- Le workflow cible est `todo → scheduled → in_progress → done`, avec retour `scheduled → todo`. Les anciens passages directs et retours ne doivent pas contourner les règles de planification. La clôture conserve son comportement de récurrence : la nouvelle occurrence est `todo`, sans plage.
- Les tâches sans projet restent intactes lors de la migration ; pour en planifier une, il faut d'abord lui affecter un projet. Sa catégorie est alors celle du projet. Les tâches déjà liées continuent d'hériter de la catégorie du projet ; le changement de catégorie d'un projet se propage à ses tâches, sans modifier les réunions.
- Pour planifier, chaque prérequis direct doit être `scheduled`, `in_progress` ou `done` ; s'il est `scheduled`, sa fin doit être inférieure ou égale au début de la tâche. Les mêmes vérifications s'appliquent lors de l'ajout ou la modification d'une dépendance, de la modification d'une plage ou d'un statut et de la déplanification d'un prérequis : refuser toute opération laissant une tâche `scheduled` dépendante incohérente. Les dépendances transitives restent cohérentes par application à chaque lien direct.
- Refuser le chevauchement avec toute réunion ou autre tâche `scheduled`, indépendamment de la catégorie, en excluant la tâche elle-même lors d'une modification. Un refus identifie l'élément, son titre et sa plage ; la couche commune produit le même motif pour les trois interfaces.
- Une réunion valide peut toujours être importée ou mise à jour, même en conflit avec une tâche : signaler les tâches concernées dans le résultat et à la lecture, sans les modifier. Ne jamais refuser une réunion pour cause de chevauchement. Une tâche dont la fin est atteinte ou dépassée reste `scheduled` ; l'indicateur est calculé à la lecture (`scheduled_end <= maintenant`) et le retour à `todo` reste manuel.

Les contrôles et écritures doivent être atomiques : sérialiser dans une transaction PostgreSQL les mutations de planification, de dépendances et d'import/suppression de réunions, par exemple avec un même verrou consultatif transactionnel global. Ainsi deux planifications concurrentes ne peuvent pas réserver la même plage ; si l'import gagne la course, la planification voit la réunion et est refusée ; sinon l'import reste accepté et signale le conflit. Les modifications de statut et les autres chemins existants doivent utiliser le même protocole.

## Bornes et comparaisons

Toutes les plages sont semi-ouvertes `[début, fin)` : début inclus, fin exclue. Deux plages se chevauchent si `a.début < b.fin` **et** `b.début < a.fin` ; des plages adjacentes sont donc permises. La même formule inclut dans une recherche par période les éléments qui traversent l'une de ses bornes. Un prérequis se terminant exactement au début de la tâche est accepté.

La durée minimale est d'une minute écoulée pour une réunion comme pour une tâche, avec une précision à la seconde pour les instants ; refuser toute durée plus courte ou toute précision sous la seconde plutôt que l'arrondir silencieusement. Cela autorise les horaires externes non alignés sur une minute tout en évitant les plages quasi nulles. Alternative écartée : bornes toutes incluses, qui feraient entrer deux plages adjacentes en conflit.

## Authentification et protections HTTP

Choix : **un seul jeton Bearer** aléatoire à forte entropie pour l'automatisation et les appels utilisateur REST/MCP. Il est configuré par variable d'environnement, comparé en temps constant et jamais placé dans une URL, une réponse ou un journal. Deux jetons permettraient une révocation indépendante, mais sans rôles ni permissions distinctes ils compliqueraient la configuration ; la rotation du jeton unique invalide tous les clients. Aucune valeur par défaut : configuration absente ou invalide = échec explicite au démarrage. HTTPS est obligatoire en production.

Protéger toutes les routes métier existantes `/api/...` ainsi que les futures routes `/api/v1/...` et `/mcp`, y compris la découverte MCP. En cas de jeton absent ou invalide : HTTP 401, avec `WWW-Authenticate: Bearer`, sans divulguer le secret. Ne pas accepter le cookie de session comme authentification API/MCP ; les appels internes du portail à `TaskApi` ne sont pas des requêtes HTTP et sont autorisés uniquement après contrôle de la session à l'entrée du portail.

Pour le portail, un mot de passe unique est vérifié contre un **hachage** configuré par variable d'environnement avec `password_verify`. Utiliser une session PHP authentifiée à durée limitée, cookie `HttpOnly`, `Secure`, `SameSite=Lax`, et régénérer l'identifiant de session et le jeton CSRF après connexion ; déconnexion par POST protégé, destruction de la session et expiration du cookie. Limiter les tentatives de connexion échouées côté serveur, y compris entre requêtes, et renvoyer une erreur générique. Le formulaire de connexion utilise lui aussi le jeton CSRF de la session anonyme ; conserver la vérification des POST du portail après connexion. Les requêtes API et MCP authentifiées exclusivement par l'en-tête `Authorization` ne nécessitent pas de CSRF : aucun navigateur ne doit pouvoir les authentifier automatiquement par session.

En complément, valider `Host` contre une liste configurée de noms et ports publics, sans faire confiance aux en-têtes `Forwarded`/`X-Forwarded-*` d'un client ; ne les accepter qu'à travers un proxy explicitement fiable. Pour MCP, si `Origin` est présent, le comparer à une liste d'origines explicites (schéma, hôte, port) et rejeter toute origine non autorisée, y compris `null` ; son absence reste permise pour les clients non navigateurs. Appliquer la même politique aux requêtes API et au portail lorsque `Origin` est présent, sans remplacer le CSRF. Ne pas autoriser CORS de façon générique. Tester hôtes et origines valides, invalides et absents, ainsi que l'accès sans jeton, les sessions expirées et la connexion CSRF.

## Migrations et compatibilité

1. Après `005`, une migration indépendante pour `reserved_slot`, ses contraintes et index (dont l'unicité), sans modifier les tâches. Sa migration inverse supprime cette table après sauvegarde : elle détruit les réunions, ce qui doit être annoncé.
2. Une migration distincte pour les plages et le workflow des tâches : élargir `status` (actuellement `VARCHAR(10)`, trop court pour `in_progress`), remplacer les contraintes de statut et de `completed_at`, ajouter les deux colonnes et leurs contraintes. Convertir atomiquement `a_faire → todo`, `en_cours → in_progress`, `terminee → done` sans changer les identifiants, dates de clôture ou autres données ; aucune tâche existante ne devient `scheduled`. Adapter modèle, tests et toutes les interfaces dans la même livraison.
3. Les clients actuels utilisent les statuts français et `/api/tasks` : maintenir sur ces routes et dans les outils MCP existants une traduction explicite en entrée et en sortie des trois anciens noms vers les statuts canoniques. Exposer `scheduled` tel quel pour le nouveau statut et documenter les valeurs anglaises sur `/api/v1`. La traduction ne rétablit pas les anciennes transitions interdites ; documenter ce changement de comportement. Ne pas confondre cette compatibilité de vocabulaire avec une exemption d'authentification.

Prévoir pour chaque migration un script inverse séparé, exécuté **uniquement manuellement** et hors de `migrations/` pour éviter son exécution à l'initialisation Docker. Le retour arrière des tâches refuse de s'exécuter tant que des tâches sont `scheduled` ; après déplanification explicite et sauvegarde, il reconvertit les trois statuts, retire les colonnes et restaure les contraintes initiales. L'authentification par configuration et session ne nécessite pas de migration SQL. Tester migration et retour sur base vide et sur données existantes, y compris récurrences, dépendances et tâches sans projet ; documenter l'ordre d'application et la sauvegarde. Alternative écartée : une seule migration globale rendrait le déploiement et le retour arrière des deux fonctionnalités indissociables.

## Ordre des issues

L'ordre numérique est proche du bon ordre mais nécessite les ajustements de dépendance suivants :

1. **#11**, cette note.
2. **#12** authentification et **#13** modèle des réunions peuvent suivre en parallèle. #13 crée la table et les opérations de base ; sa détection des conflits avec les tâches `scheduled` et ses tests correspondants doivent être finalisés avec #15, puisque ce statut n'existe pas encore. Ne pas inventer un statut provisoire.
3. **#15** workflow et planification après #13 et #12 : #12 est aussi nécessaire car #15 expose REST et MCP protégés. Intégrer alors la détection de conflits de #13.
4. **#14** interfaces des réunions après #12, #13 **et #15**, afin de renvoyer dès leur livraison les conflits réels avec les tâches planifiées. Les upserts en lot restent indépendants par élément, avec une limite documentée et un résultat par élément.
5. **#16** formulaire de planification après #12 et #15 ; il peut avancer en parallèle de #14.
6. **#17** vue agenda après #12, #14 et #15 ; créer une requête commune de lecture consolidée (période maximale de 31 jours, filtre de catégorie, tri chronologique et conflits), utilisée par le portail.
7. **#18** lecture REST/MCP après #14, #15 **et #17**, pour réutiliser cette même requête et documenter sa limite de période. Inverser #17 et #18 est possible si #18 crée d'abord cette couche commune et que #17 en dépend ; ne pas implémenter deux lectures divergentes.

Ces ajustements évitent que #13 ou #14 prétendent tester des conflits avec un statut encore inexistant et garantissent une seule source de vérité pour la vue et les interfaces de lecture.
