# actions-vibe
Actions manager implemented in Vibe Coding

## Structure

- `public/` : racine web (point d'entrée `index.php`)
- `src/` : code applicatif (espace de noms `App\`, autoloader sans Composer)
- `migrations/` : scripts SQL
- `bin/` : scripts en ligne de commande (`php bin/check-db.php` teste la connexion)
- `tests/` : tests

## Configuration

Copier `.env.example` en `.env` (ou définir les variables d'environnement) : `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `AUTH_BEARER_TOKEN`, `PORTAL_PASSWORD_HASH` et `SESSION_TTL`.
`AUTH_BEARER_TOKEN` protège `/api` et `/mcp`. `PORTAL_PASSWORD_HASH` est un hash produit par `password_hash` (jamais le mot de passe en clair) et protège le portail. Ces deux variables sont obligatoires au démarrage.
Les sessions du portail expirent après `SESSION_TTL` secondes (1800 par défaut). Le formulaire de connexion et la déconnexion utilisent également le jeton CSRF.

## Lancement local avec Docker

```
docker compose up --build
```

- Application : http://localhost:8080
- PostgreSQL : `localhost:5432` (base, utilisateur et mot de passe : `actions`)
- Test de connexion : `docker compose exec app php bin/check-db.php`
- Les scripts `.sql` de `migrations/` sont joués à la première création de la base ; pour les rejouer : `docker compose down -v`.
- Port déjà utilisé ? Changer les ports publiés : `APP_PORT=8081 DB_HOST_PORT=5433 docker compose up --build`.

## Portail web

http://localhost:8080/ : liste filtrable des tâches, création, édition, suppression, changement de statut et prérequis. `/matrix` affiche la matrice d'Eisenhower globale de toutes les actions non terminées, tous projets confondus. Code dans `src/Web/`, styles dans `public/assets/portal.css`.

## API REST

`/api/tasks` et `/api/v1/tasks` (JSON) : `GET` (filtres `category`, `status`), `POST` et `GET|PUT|PATCH|DELETE /{id}`, avec authentification obligatoire. Champs : `title`, `category`, `importance` (`Mineure` par défaut), `due_date` (AAAA-MM-JJ), `recurrence`, `duration_minutes`, `description`, `project`, `conclusions`, `status`, `requirements` (ids des prérequis), `scheduled_start`, `scheduled_end`. Les réponses incluent aussi `overdue` (créneau planifié terminé ou dépassé, calculé à la lecture).

Sur `/api/v1/tasks`, les statuts sont `todo`, `scheduled`, `in_progress`, `done`. `/api/tasks` et les outils MCP existants conservent les noms `a_faire`, `scheduled`, `en_cours`, `terminee`, y compris dans les prérequis et les filtres. Les transitions existantes restent autorisées : `todo → in_progress|done`, `in_progress → todo|done` et `done → todo`. Une tâche `todo` peut aussi être planifiée ; une tâche `scheduled` peut être déplacée, déplanifiée, démarrée ou terminée. Une tâche en cours ou terminée ne peut pas être planifiée directement.

La création directement terminée d'une tâche périodique génère également l'occurrence suivante, retournée dans `next_occurrence` comme lors d'une clôture.

Pour planifier, envoyer par exemple `PATCH /api/v1/tasks/123` avec `{"status":"scheduled","scheduled_start":"2026-11-28T09:00:00Z","scheduled_end":"2026-11-28T10:00:00Z"}`. Les instants sont RFC 3339 à la seconde avec fuseau explicite et retournés en UTC. La fin doit suivre le début ; les plages sont semi-ouvertes `[début, fin)`. Les conflits et prérequis sont validés par les mêmes règles pour REST, MCP et le portail. `PATCH` avec `{"status":"todo"}` déplanifie et efface les bornes ; le passage à `in_progress` ou `done` les efface également. La durée estimée reste indépendante. Le portail affiche le créneau et permet de le démarrer, terminer ou déplanifier ; son formulaire propose un sélecteur natif en heure de Paris, des raccourcis de date et des valeurs par défaut calculées selon la durée estimée.

Sur une base existante, sauvegarder puis appliquer les migrations numérotées manquantes, notamment `migrations/007_task_scheduling.sql` après les migrations précédentes. Le script inverse `bin/rollback_007_task_scheduling.sql` s'exécute uniquement manuellement, après sauvegarde et déplanification explicite de toutes les tâches : il refuse de s'exécuter tant que des tâches sont `scheduled`. Test : `docker compose exec app php tests/ApiTest.php http://localhost`.

### Créneaux réservés

Toutes les routes ci-dessous exigent le jeton ****** dans l'en-tête `Authorization`. Les dates doivent être des instants RFC 3339 avec fuseau explicite et précision à la seconde ; les réponses sont en UTC (`Z`). Les réunions sont identifiées par le couple `category` (`Pro` ou `Perso`) + `external_id`.

- `POST /api/v1/reserved-slots` : crée ou met à jour une réunion (upsert). Envoyez `title`, `starts_at`, `ends_at`, `category` et `external_id`. Retourne `outcome: created|updated` et `conflicts`, la liste des tâches `scheduled` chevauchantes ; un conflit ne bloque jamais l'enregistrement. Exemple : `curl -X POST http://localhost:8080/api/v1/reserved-slots -H "Authorization: Bearer $AUTH_BEARER_TOKEN" -H 'Content-Type: application/json' -d '{"title":"Point projet","starts_at":"2026-11-28T09:00:00+01:00","ends_at":"2026-11-28T10:00:00+01:00","category":"Pro","external_id":"outlook:meeting-123"}'`.
- `PUT /api/v1/reserved-slots/{category}/{external_id}` : même upsert, clé fournie par le chemin et champs de réunion dans le corps. Exemple : `curl -X PUT http://localhost:8080/api/v1/reserved-slots/Pro/outlook%3Ameeting-123 -H "Authorization: Bearer $AUTH_BEARER_TOKEN" -H 'Content-Type: application/json' -d '{"title":"Point projet déplacé","starts_at":"2026-11-28T10:00:00Z","ends_at":"2026-11-28T11:00:00Z"}'`.
- `POST /api/v1/reserved-slots/batch` : importe jusqu'à **100** réunions par requête sous la forme `{"items":[...réunions...]}`. Chaque résultat possède son index et son état `created`, `updated` ou `rejected`; un élément invalide n'empêche pas les autres. Une réponse d'élément rejeté contient `error` et, si disponibles, `details`. Les éléments enregistrés contiennent aussi `conflicts`. Exemple : `curl -X POST http://localhost:8080/api/v1/reserved-slots/batch -H "Authorization: Bearer $AUTH_BEARER_TOKEN" -H 'Content-Type: application/json' -d '{"items":[{"title":"Réunion A","starts_at":"2026-11-28T09:00:00Z","ends_at":"2026-11-28T09:30:00Z","category":"Pro","external_id":"outlook:a"},{"title":"","starts_at":"invalide","ends_at":"2026-11-28T10:00:00Z","category":"Perso","external_id":"gmail:b"}]}'`.
- `GET /api/v1/reserved-slots?start={instant}&end={instant}[&category=Pro|Perso]` : liste les créneaux chevauchant la période semi-ouverte `[start,end)`. Exemple : `curl 'http://localhost:8080/api/v1/reserved-slots?start=2026-11-28T00%3A00%3A00Z&end=2026-11-29T00%3A00%3A00Z&category=Pro' -H "Authorization: Bearer $AUTH_BEARER_TOKEN"`.
- `DELETE /api/v1/reserved-slots/{category}/{external_id}` : supprime la réunion indiquée (204), ou retourne une erreur structurée 404 si elle n'existe pas. Exemple : `curl -X DELETE http://localhost:8080/api/v1/reserved-slots/Pro/outlook%3Ameeting-123 -H "Authorization: Bearer $AUTH_BEARER_TOKEN"`.

`GET /api/v1/agenda?start={instant}&end={instant}[&category=Pro|Perso]` renvoie dans `data` les réunions et tâches `scheduled` qui chevauchent la période semi-ouverte `[start,end)`, triées par début. Chaque élément indique `kind`, `id`, `title`, `category`, `starts_at`, `ends_at`, `conflict` et `overdue` ; les réunions incluent aussi `external_id`. Les bornes sont des instants RFC 3339 avec fuseau explicite, et la période ne peut pas dépasser **31 jours**. Le résultat indique cette limite dans `limit_days`.

Les erreurs suivent le format API `{"error":{"code":"...","message":"...","details":{...}}}`. La limite du lot s'applique aussi à `import_reserved_slots` MCP. Tests unitaires ciblés : `php tests/ReservedSlotApiTest.php`; tests HTTP : `docker compose exec app php tests/ApiTest.php http://localhost`.

## Projets

Liste configurable : portail `/projects`, API `/api/projects` (`GET` avec filtre `?category=`, `POST`, `GET|PUT|PATCH|DELETE /api/projects/{id}`), champs `name` (unique) et `category` (`Pro`/`Perso`). Une tâche se rattache à un projet existant par son nom (`project`) et hérite de sa catégorie (refusée si elle la contredit). Changer la catégorie d'un projet l'applique à ses tâches, le renommer met à jour ses tâches, le supprimer est refusé (409) tant qu'il a des tâches. Migration `migrations/004_project.sql` (à appliquer à la main sur une base existante ; reprend les projets texte libre existants).

Vue projet `/projects/{id}` (portail) : synthèse des actions par statut (dont bloquées) et matrice d'Eisenhower 4×3 (importance × échéance : retards, moins d'une semaine, moins d'un mois, au-delà ; sans date en dernière colonne ; tâches terminées exclues). Test : `php tests/EisenhowerTest.php`.

## MCP

Endpoint `POST /mcp` (MCP, transport HTTP, JSON-RPC 2.0), avec le même en-tête d'authentification que l'API. Outils tâches/projets : `create_task`, `list_tasks`, `get_task`, `update_task`, `delete_task`, `create_project`, `list_projects`, `get_project`, `update_project`, `delete_project`. Outils créneaux : `upsert_reserved_slot` (titre, début, fin, catégorie, identifiant externe), `import_reserved_slots` (`items`, maximum 100, résultats individuels), `list_reserved_slots` (`start`, `end`, catégorie facultative), `delete_reserved_slot` (catégorie + identifiant externe) et `read_agenda` (`start`, `end`, catégorie facultative). `read_agenda` renvoie les réunions et tâches `scheduled` chevauchant `[start,end)`, triées chronologiquement, avec leur indicateur de conflit ; la période maximale est de 31 jours. Chaque outil expose son schéma d'entrée dans `tools/list`. Exemples d'appels `tools/call` :

```json
{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"upsert_reserved_slot","arguments":{"title":"Point projet","starts_at":"2026-11-28T09:00:00Z","ends_at":"2026-11-28T10:00:00Z","category":"Pro","external_id":"outlook:meeting-123"}}}
{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"import_reserved_slots","arguments":{"items":[{"title":"Réunion","starts_at":"2026-11-28T09:00:00Z","ends_at":"2026-11-28T10:00:00Z","category":"Pro","external_id":"outlook:meeting-123"}]}}}
{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"list_reserved_slots","arguments":{"start":"2026-11-28T00:00:00Z","end":"2026-11-29T00:00:00Z","category":"Pro"}}}
{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"delete_reserved_slot","arguments":{"category":"Pro","external_id":"outlook:meeting-123"}}}
{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"read_agenda","arguments":{"start":"2026-11-28T00:00:00Z","end":"2026-11-29T00:00:00Z","category":"Pro"}}}
```

Test : `docker compose exec app php tests/McpTest.php http://localhost`.
