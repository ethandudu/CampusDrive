# Sauvegarde

Il faut sauvegarder trois choses. La base et les fichiers doivent dater du même moment.

| Quoi | Où |
|---|---|
| Base de données | volume `mariadb_data` |
| Fichiers | volumes `seaweed_master_data`, `seaweed_volume_data`, `seaweed_filer_data`, et `uploads_data` s'il reste des fichiers non migrés |
| Configuration | `.env`, dont `MFA_KEY`, à garder **séparément** de la base, et les pages `app/privacy.php` et `app/cgu.php`, absentes du dépôt Git |

Le volume `clamav_data` n'a pas besoin d'être sauvegardé.

## Sauvegarder

L'exemple suivant arrête brièvement le stockage pour obtenir une copie cohérente. Docker préfixe les volumes par le nom du projet, en général celui du dossier en minuscules : vérifiez avec `docker volume ls`.

```bash
mkdir -p sauvegarde && chmod 700 sauvegarde
touch app/.maintenance
docker compose stop worker

docker compose exec -T mariadb sh -c \
  'mariadb-dump -u root -p"$MYSQL_ROOT_PASSWORD" --single-transaction "$MYSQL_DATABASE"' > sauvegarde/base.sql

docker compose stop seaweed-s3 seaweed-filer seaweed-volume seaweed-master
for v in seaweed_master_data seaweed_volume_data seaweed_filer_data uploads_data; do
  docker run --rm -v "campusdrive_$v":/data:ro -v "$PWD/sauvegarde":/dest alpine tar czf "/dest/$v.tar.gz" -C /data .
done

docker compose up -d
rm app/.maintenance
```

!!! warning "Un mauvais nom de volume ne provoque pas d'erreur"
    Docker crée alors un volume vide et l'archive ne contient rien. Contrôlez la taille des archives.

Ne committez jamais le dossier `sauvegarde` : Git ne l'ignore pas. Copiez-le hors du serveur, **chiffré** : il contient des données personnelles et les fichiers en clair. Supprimez les anciennes copies selon une rotation définie.

## Restaurer

Restaurez dans une **installation neuve**, dont les volumes sont vides : l'extraction ajoute des fichiers sans effacer ceux qui existent.

1. Récupérez le code dans la même version, remettez le même `.env` (en particulier `MFA_KEY`), ainsi que `app/privacy.php` et `app/cgu.php`.

2. Créez les conteneurs et les volumes sans rien démarrer :

    ```bash
    docker compose create --build
    docker volume ls
    ```

3. Remplissez les volumes des fichiers :

    ```bash
    for v in seaweed_master_data seaweed_volume_data seaweed_filer_data uploads_data; do
      docker run --rm -v "campusdrive_$v":/data -v "$PWD/sauvegarde":/src:ro alpine tar xzf "/src/$v.tar.gz" -C /data
    done
    ```

4. Démarrez MariaDB seul. Quand ses journaux indiquent `ready for connections`, importez la base :

    ```bash
    docker compose up -d mariadb
    docker compose logs -f mariadb
    docker compose exec -T mariadb sh -c 'mariadb -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' < sauvegarde/base.sql
    ```

5. Démarrez le reste avec `docker compose up -d`.

Testez la restauration sur une autre machine avant d'en avoir besoin : connexion, ouverture d'un fichier, envoi d'un fichier. Les conteneurs ont des noms fixes : deux instances ne peuvent pas tourner sur le même serveur sans modifier `docker-compose.yaml`.
