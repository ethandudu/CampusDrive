# Passer de la version 2 à la 3

La version 3 change la base, le stockage et la connexion. **Répétez d'abord toute la procédure sur une copie**, sur un autre serveur : les conteneurs ont des noms fixes.

Seule une sauvegarde permet de revenir en arrière.

## Ce qui change

| Sujet | Version 2 | Version 3 |
|---|---|---|
| Domaines autorisés | `UNIVERSITY_EMAIL_DOMAINS` | Page **Gérer les universités** |
| Port 8080 | Ouvert sur toutes les adresses du serveur | Ouvert sur `127.0.0.1` seulement, sauf `HTTP_BIND` |
| Fichiers | Sur le disque | Stockage S3 |
| Connexion | Mot de passe | Mot de passe, puis code par e-mail, application ou passkey |
| Promotions | Une par personne | Plusieurs, masquées par défaut |
| Tâches de fond | Aucune | Service `worker` |

## Avant de commencer

- **Notez la valeur de `UNIVERSITY_EMAIL_DOMAINS`.** Vous devrez la ressaisir.
- **Vérifiez l'adresse e-mail de chaque administrateur.** La version 3 y envoie un code à la connexion : si personne ne lit cette boîte, le compte est inaccessible. Changez-la dans **Gérer les utilisateurs** avant la mise à jour.
- **Vérifiez le quota de votre serveur d'e-mails.** À la réouverture, chaque connexion envoie un code : un quota horaire bas bloquerait les suivants.
- **Prévoyez l'espace disque.** Pendant la migration, les fichiers existent en double.
- **Comparez la version de MariaDB.** La version 3 utilise la 12.3. Si la vôtre est plus récente, ne continuez pas sans adapter `docker-compose.yaml` : MariaDB ne sait pas revenir en arrière.

    ```bash
    docker compose exec mariadb mariadbd --version
    ```

## 1. Fermer le site et sauvegarder

```bash
mkdir -p sauvegarde && chmod 700 sauvegarde
touch app/.maintenance

docker compose exec -T mariadb sh -c \
  'mariadb-dump -u root -p"$MYSQL_ROOT_PASSWORD" --single-transaction "$MYSQL_DATABASE"' > sauvegarde/base-v2.sql
docker run --rm -v campusdrive_uploads_data:/data:ro -v "$PWD/sauvegarde":/dest alpine \
  tar czf /dest/uploads_data.tar.gz -C /data .

cp .env sauvegarde/env-v2
cp app/privacy.php app/cgu.php sauvegarde/
cp -r app/dCaptcha sauvegarde/dCaptcha-v2
git rev-parse HEAD > sauvegarde/commit-v2
ls -l sauvegarde
```

Vérifiez la taille des fichiers, et le nom du volume avec `docker volume ls`. Copiez le dossier hors du serveur, et ne le committez jamais : il contient `.env` et la base.

## 2. Récupérer le code et compléter `.env`

```bash
git pull
```

Le dossier `app/dCaptcha`, qui n'était pas dans Git, est remplacé par celui de la version 3.

**Toutes les commandes `docker compose` échouent tant que `.env` n'est pas complet.** À partir de `.env.example` :

- ajoutez `MFA_KEY` et les six clés `S3_*`, avec des valeurs différentes (`openssl rand -hex 32`) ;
- ajoutez `HTTP_BIND` si votre reverse proxy est sur une autre machine, sinon le site sera injoignable ;
- ajoutez `COMPOSER_NO_DEV=1` ;
- supprimez `UNIVERSITY_EMAIL_DOMAINS` et `ADMIN_EMAIL`, qui ne servent plus.

## 3. Migrer la base

```bash
docker compose up -d mariadb
docker compose logs --tail=30 mariadb
```

Attendez `ready for connections`. Si les journaux demandent une mise à niveau, lancez :

```bash
docker compose exec mariadb sh -c 'mariadb-upgrade -u root -p"$MYSQL_ROOT_PASSWORD"'
```

Puis appliquez la migration :

```bash
docker compose exec -T mariadb sh -c 'mariadb -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' < app/utils/migrate.sql
```

La [version de la base](mise-a-jour.md) doit maintenant être `3`.

## 4. Déclarer les universités

La migration rattache toutes les promotions à une université provisoire, `Default university`, sans domaine. Tant qu'elle n'en a pas, personne ne peut s'inscrire, inviter ni rejoindre une promotion. Les comptes existants peuvent se connecter.

Le site étant en maintenance, faites-le en base. Les domaines s'écrivent en minuscules, séparés par des virgules, **sans espace** :

```bash
docker compose exec -T mariadb sh -c 'mariadb --default-character-set=utf8mb4 -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' <<'SQL'
UPDATE universities SET name = 'Université A', domains = 'etu.univ-a.example,univ-a.example'
WHERE name = 'Default university';
SQL
```

Vous pouvez aussi le faire après la réouverture, dans **Gérer les universités**.

### Plusieurs universités

Le site ne permet pas de changer l'université d'une promotion : il faut le faire en base. Créez les autres universités, puis repérez les promotions concernées grâce au domaine de leurs ambassadeurs :

```bash
docker compose exec -T mariadb sh -c 'mariadb -t --default-character-set=utf8mb4 -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' <<'SQL'
INSERT INTO universities (name, domains) VALUES ('Université B', 'etu.univ-b.example');

SELECT p.id, p.name, u.name AS universite,
       GROUP_CONCAT(DISTINCT SUBSTRING_INDEX(a.email, '@', -1)) AS domaines_des_ambassadeurs
FROM promotions p
JOIN universities u ON u.id = p.university_id
LEFT JOIN promotion_members m ON m.promotion_id = p.id AND m.role = 'ambassador'
LEFT JOIN users a ON a.id = m.user_id
GROUP BY p.id ORDER BY p.name;
SQL
```

Déplacez ensuite chaque promotion avec son identifiant :

```sql
UPDATE promotions
SET university_id = (SELECT id FROM universities WHERE name = 'Université B')
WHERE id = 'identifiant-de-la-promotion';
```

Un domaine ne doit figurer que dans une seule université.

## 5. Démarrer la version 3

!!! warning "Le premier démarrage supprime des données anciennes"
    Le worker applique aussitôt les [durées de conservation](../administration/donnees.md) : comptes jamais activés depuis plus de 30 jours, journaux de plus de 12 mois, invitations utilisées de plus de 30 jours.

```bash
docker compose up -d --build
docker compose logs -f php
```

Quand Apache a démarré :

```bash
docker compose restart worker
docker compose ps
rm app/.maintenance
```

## 6. Vérifier

1. Connectez-vous en administrateur : code par e-mail, puis application ou passkey.
2. Contrôlez les universités et les ambassadeurs des promotions. Une promotion sans ambassadeur a reçu son créateur comme ambassadeur, si son compte existe encore.
3. Ouvrez un ancien fichier, puis envoyez-en un nouveau.
4. Vérifiez votre adresse IP dans les journaux : [Reverse proxy](proxy.md#trouver-ladresse-du-proxy).
5. Ouvrez `privacy.php` et `cgu.php`. Elles ne doivent plus utiliser la constante `admin_email`, supprimée. Mettez aussi leur contenu à jour : demandes d'adhésion, liste des membres, durées de conservation, suppression des comptes inactifs.

## 7. Migrer les fichiers

Les anciens fichiers restent lisibles sur le disque : cette étape peut attendre. Suivez [Migrer les anciens fichiers vers S3](mise-a-jour.md#migrer-les-anciens-fichiers-vers-s3).

L'option `--fix-names` renomme des fichiers sur le disque. Après l'avoir utilisée, un retour à la version 2 demande de restaurer aussi `uploads_data`.

## Prévenir les utilisateurs

- Tout le monde doit se reconnecter, avec un code reçu par e-mail.
- Les ambassadeurs doivent configurer une application ou une passkey à leur première visite.
- Les invitations envoyées avant la mise à jour ont expiré : les ambassadeurs peuvent les **renvoyer**.
- Les promotions sont masquées et sur invitation. Les ambassadeurs peuvent les rendre visibles.
- Un compte sans connexion pendant 12 mois sera supprimé, à compter de la mise à jour.

## Revenir à la version 2

Tout ce qui a été fait depuis la mise à jour est perdu, y compris les nouveaux fichiers.

!!! danger "La commande `docker volume rm` supprime la base actuelle"
    Vérifiez d'abord que `sauvegarde/base-v2.sql` est complet : sa dernière ligne doit commencer par `-- Dump completed`.

```bash
touch app/.maintenance
docker compose down
git checkout "$(cat sauvegarde/commit-v2)"
cp sauvegarde/env-v2 .env
cp -r sauvegarde/dCaptcha-v2 app/dCaptcha
docker volume rm campusdrive_mariadb_data

docker compose up -d mariadb
docker compose logs -f mariadb
docker compose exec -T mariadb sh -c 'mariadb -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' < sauvegarde/base-v2.sql
docker compose up -d --build
```

Attendez `ready for connections` avant l'import. Une fois le site vérifié, supprimez `app/.maintenance`.
