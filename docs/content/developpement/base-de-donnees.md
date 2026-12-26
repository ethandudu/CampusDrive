# Base de données

MariaDB, version de schéma 3. Le schéma complet est dans `init.sql`.

## Tables

| Tables | Contenu |
|---|---|
| `users`, `user_totp`, `passkeys`, `recovery_codes` | Comptes et double authentification |
| `remember_tokens`, `login_codes`, `password_reset_tokens`, `rate_limits` | Connexion |
| `universities`, `promotions`, `promotion_members`, `join_requests`, `invitations` | Promotions |
| `folders`, `files`, `jobs` | Fichiers et tâches |
| `logs`, `settings` | Journaux et réglages, dont `db_version` |

`users.totp` ne sert plus : les applications sont dans `user_totp`. `files.storage_backend` est transitoire, le temps que les anciens fichiers passent sur S3.

## Ce que fait une suppression

| On supprime | Conséquence en base |
|---|---|
| Un compte | Ses adhésions partent. Ses fichiers et ses lignes de journal restent, sans auteur ; son adresse est recopiée dans les journaux |
| Une promotion | Membres, demandes, invitations, dossiers et fichiers partent avec elle |
| Une université | Refusé si elle a des promotions |

La base ne supprime jamais les objets S3. Passez toujours par `FileRepository` ou `PromotionRepository`, qui ajoutent une tâche `delete_object` dans la même transaction. Un `DELETE` écrit à la main laisse les fichiers dans le stockage.

`folders.parent_id` et `jobs.file_id` n'ont pas de clé étrangère.

## Attention à l'encodage HTML

Certains textes sont enregistrés **déjà encodés en HTML** par `InputSanitizer::sanitize()`, d'autres tels quels :

| Encodés | Tels quels |
|---|---|
| `users.email`, `invitations.email`, `logs.user_email` | `files.original_name` |
| `promotions.name`, `folders.name` | `promotions.description` |
| Annonces (`promotions.announcement_text`, `settings`) | `universities.name`, `logs.details` |

Pour une valeur encodée :

- **pour l'afficher ou l'envoyer par e-mail**, décodez-la avec `html_entity_decode($valeur, ENT_QUOTES, 'UTF-8')`, puis échappez-la à l'affichage ;
- **pour la chercher**, encodez d'abord le terme avec `InputSanitizer::sanitize()`.

Une nouvelle colonne doit garder le texte tel quel : c'est l'affichage qui échappe.

## Autres conventions

- Les identifiants sont des `UUID`, sauf dans `logs` et `jobs`.
- Les jetons envoyés par e-mail ne sont enregistrés que sous forme d'empreinte SHA-256.
- Les heures sont enregistrées en UTC. `displayDate()` les convertit à l'affichage dans le fuseau horaire du compte (`users.time_zone`).
- Les requêtes sont préparées, sans émulation.

## Modifier le schéma

`migrate.sql` lit `db_version` et n'exécute que les blocs plus récents. Pour une version 4 :

1. Modifiez `init.sql`, et sa ligne `db_version`.
2. Dans `migrate.sql`, portez à 4 la version maximale acceptée au début de la procédure, puis ajoutez un bloc à la fin :

    ```sql
    IF current_version_number < 4 THEN
        ALTER TABLE users
            ADD COLUMN IF NOT EXISTS exemple BOOLEAN NOT NULL DEFAULT FALSE;
        UPDATE settings SET value = '4' WHERE setting_key = 'db_version';
        SET current_version_number = 4;
    END IF;
    ```

3. Adaptez `MigrationTest`. Il part d'une base en version 2 et vérifie que le résultat est identique à `init.sql`.

**Un bloc doit pouvoir être relancé après une interruption**, car MariaDB valide chaque `ALTER TABLE` immédiatement. Utilisez `IF NOT EXISTS`, et n'écrivez la version qu'à la fin.

**Ne modifiez pas un bloc déjà déployé** : les bases qui ont cette version ne le rejoueront pas.

### Rejouer la version 3 en développement

La version 3 évolue encore sur `dev`. Si votre base de développement est en version 3 mais qu'il lui manque une colonne :

```bash
docker compose exec -T mariadb sh -c 'mariadb -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE" -e "UPDATE settings SET value = 2 WHERE setting_key = \"db_version\""'
docker compose exec -T mariadb sh -c 'mariadb -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' < app/utils/migrate.sql
```

Les liens d'activation et d'invitation en attente ne fonctionneront plus : leurs empreintes sont calculées une seconde fois. Ne faites jamais cela en production.
