# Configuration

La configuration se trouve dans `.env`, à la racine du dépôt. Après une modification, relancez `docker compose up -d`.

Entourez de guillemets simples une valeur qui contient une espace, `#` ou `$`.

## Obligatoire

| Variable | Rôle |
|---|---|
| `MYSQL_ROOT_PASSWORD`, `MYSQL_DATABASE`, `MYSQL_USER`, `MYSQL_PASSWORD` | Base MariaDB. Pris en compte **uniquement à la création** du volume : les changer ensuite ne change pas la base |
| `MAIL_HOST`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM` | Envoi des [e-mails](#e-mails) |
| `APP_BASE_URL` | Adresse publique, utilisée dans les liens des e-mails. Par défaut `https://campusdrive.fr` : **à changer sur toute autre instance**. Les passkeys sont liées à ce domaine : en changer ensuite les rend inutilisables |
| `MYSQL_HOST` | Serveur MariaDB. Facultatif : `mariadb` par défaut, le conteneur fourni |
| `MFA_KEY` | Chiffre les secrets des applications d'authentification |
| `S3_ACCESS_KEY`, `S3_SECRET_KEY` | Identité du site |
| `S3_WORKER_ACCESS_KEY`, `S3_WORKER_SECRET_KEY` | Identité du worker |
| `S3_ADMIN_ACCESS_KEY`, `S3_ADMIN_SECRET_KEY` | Identité qui crée les buckets au démarrage |

!!! danger "Conservez une copie de `MFA_KEY`"
    Gardez-la séparée des sauvegardes de la base. Si elle est perdue ou modifiée, les applications d'authentification ne fonctionnent plus et leurs propriétaires doivent se connecter avec un code de secours : voyez [Changer un secret](secrets.md#mfa_key).

Les clés S3 ne doivent contenir que des lettres et des chiffres, et les trois identités doivent avoir des valeurs différentes.

## E-mails

Sans e-mails, personne ne peut activer son compte ni recevoir son code de connexion.

| Variable | Défaut | Rôle |
|---|---|---|
| `MAIL_HOST` | obligatoire | Adresse du serveur SMTP |
| `MAIL_ENCRYPTION` | `starttls` | `starttls`, `ssl` (chiffré dès la connexion) ou `none` |
| `MAIL_PORT` | selon le chiffrement | `587` avec `starttls`, `465` avec `ssl`, `25` avec `none` |
| `MAIL_AUTH` | `true` | `false` si le serveur ne demande pas de mot de passe |
| `MAIL_USERNAME`, `MAIL_PASSWORD` | obligatoires | Identifiants SMTP. Ignorés avec `MAIL_AUTH=false`, mais ils ne doivent pas être vides |
| `MAIL_FROM` | obligatoire | Adresse de l'expéditeur, qui reçoit aussi les messages du formulaire de contact |
| `MAIL_FROM_NAME` | `CampusDrive` | Nom de l'expéditeur |

Avec `starttls` et `ssl`, le certificat du serveur doit être valide et correspondre à `MAIL_HOST`.

!!! warning "`none` n'est pas chiffré"
    Les codes de connexion et le mot de passe SMTP circulent en clair. Réservez-le à un serveur situé sur la même machine ou sur un réseau privé.

Pour tester l'envoi, avec votre propre adresse :

```bash
docker compose exec -T php php -r 'require "utils/mail.php"; var_dump((new Mailer())->sendMail("vous@example.com", "Test CampusDrive", "Test"));'
```

La commande doit afficher `bool(true)`. Sinon, elle affiche aussi l'erreur du serveur.

## Réseau et sécurité

| Variable | Défaut | Rôle |
|---|---|---|
| `HTTP_BIND` | `127.0.0.1` | Adresse d'écoute des ports publiés. Si le proxy est sur une autre machine, mettez l'IP privée du serveur et filtrez l'accès |
| `SESSION_COOKIE_SECURE` | selon la requête | `true` en production |
| `TRUSTED_PROXIES` | aucun | IP ou plages CIDR des proxys, séparées par des virgules. Voyez [Reverse proxy et Cloudflare](proxy.md) |
| `BEHIND_CLOUDFLARE` | non | `true` si le site passe par Cloudflare |
| `COMPOSER_NO_DEV` | `0` | `1` en production : pas d'outils de développement |

!!! warning "Docker contourne ufw"
    Un port publié par Docker n'est pas bloqué par ufw. Ne mettez jamais `HTTP_BIND=0.0.0.0` en comptant sur lui.

    N'indiquez dans `TRUSTED_PROXIES` que des proxys : toute autre machine de la plage pourrait se faire passer pour quelqu'un d'autre.

## Stockage

| Variable | Défaut |
|---|---|
| `S3_ENDPOINT` | `http://seaweed-s3:8333`, le SeaweedFS fourni |
| `S3_REGION` | `us-east-1` |
| `S3_BUCKET_FILES` | `campusdrive-files` |
| `S3_BUCKET_QUARANTINE` | `campusdrive-quarantine` |
| `S3_USE_PATH_STYLE` | `true` |
| `UPLOAD_DIR` | `/var/www/uploads`, pour les anciens fichiers pas encore migrés vers S3 |
| `PROMOTION_STORAGE_LIMIT_MB` | aucune limite |

`PROMOTION_STORAGE_LIMIT_MB` fixe l'espace de chaque promotion, en mégaoctets : `1024` pour 1 Go. C'est un nombre entier supérieur à 0 ; avec toute autre valeur, le conteneur démarre mais les pages du site échouent, et les journaux de `php` indiquent la variable en cause. Les fichiers validés et en attente comptent. Ceux qui sont encore sur le disque ne comptent qu'après leur migration vers S3.

Si vous fixez une limite inférieure à l'espace déjà utilisé, rien n'est supprimé, mais les nouveaux envois sont refusés.

### Utiliser un autre service S3

Renseignez `S3_ENDPOINT`, `S3_REGION` et `S3_USE_PATH_STYLE`, puis créez vous-même les deux buckets et deux identités, avec ces droits :

| Identité | Quarantaine | Fichiers |
|---|---|---|
| Site (`S3_ACCESS_KEY`) | écriture | lecture |
| Worker (`S3_WORKER_ACCESS_KEY`) | lecture, écriture, suppression, liste | lecture, écriture, suppression, liste |

Aucun des deux buckets ne doit être public. Les conteneurs `seaweed-*` démarrent quand même, et les clés `S3_ADMIN_*` restent obligatoires. Cette configuration n'est pas couverte par les tests du projet : essayez l'envoi, la lecture et la suppression d'un fichier avant de l'utiliser.

## Antivirus

| Variable | Défaut |
|---|---|
| `CLAMAV_HOST` | `clamav` |
| `CLAMAV_PORT` | `3310` |
| `CLAMAV_TIMEOUT` | `45` secondes (de 1 à 300) |

Le protocole de ClamAV n'a ni authentification ni chiffrement : ne publiez jamais son port.

## Wiki

| Variable | Défaut | Rôle |
|---|---|---|
| `COMPOSE_PROFILES` | vide | `docs` pour démarrer aussi [ce wiki](wiki.md) |
| `DOCS_PORT` | `8081` | Port du wiki |
