# Mise à jour

1. Faites une [sauvegarde](sauvegarde.md).

2. Passez le site en maintenance. Les visiteurs voient une page d'attente :

    ```bash
    touch app/.maintenance
    docker compose stop worker
    ```

3. Récupérez la nouvelle version et comparez `.env.example` avec votre `.env`, au cas où des variables ont été ajoutées :

    ```bash
    git pull
    ```

4. Mettez la base à jour, avant de relancer le worker :

    ```bash
    docker compose exec -T mariadb sh -c 'mariadb -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' < app/utils/migrate.sql
    ```

    Le script lit la version de la base et n'applique que ce qui manque. Il s'arrête si la base est plus récente que lui.

5. Reconstruisez et relancez. Le redémarrage de `php` installe les dépendances de la nouvelle version :

    ```bash
    docker compose up -d --build
    docker compose restart php
    ```

6. Quand `docker compose logs php` montre qu'Apache a démarré, vérifiez puis rouvrez le site :

    ```bash
    docker compose restart worker
    docker compose ps
    docker compose logs --tail=50 php worker
    rm app/.maintenance
    ```

## Migrer les anciens fichiers vers S3

À faire une fois, si l'instance stockait ses fichiers sur le disque. La commande utilise les clés du worker, car celles du site ne peuvent pas écrire dans le bucket des fichiers :

```bash
set -a; . ./.env; set +a
docker compose exec -e S3_ACCESS_KEY="$S3_WORKER_ACCESS_KEY" -e S3_SECRET_KEY="$S3_WORKER_SECRET_KEY" \
    php php scripts/migrate-to-s3.php --dry-run
```

Relancez ensuite sans `--dry-run`. L'option `--fix-names` corrige les anciens noms refusés par S3, sans changer le nom affiché.

Le script peut être relancé sans risque. Il ne supprime pas les fichiers du disque : gardez-les tant que vous n'avez pas vérifié la migration.

## Versions épinglées

- **MariaDB** : un changement de série convertit les données sans retour possible. Sauvegardez avant.
- **SeaweedFS** : Dependabot ne suit pas cette version, à mettre à jour à la main.
