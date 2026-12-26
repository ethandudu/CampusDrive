# Installation

CampusDrive s'installe avec Docker Compose.

## Prérequis

- Un serveur Linux avec Docker et le plugin Compose.
- Environ 4 Go de mémoire **pour l'antivirus seul**, en plus du reste.
- Un accès sortant vers Internet : dépendances PHP et signatures de l'antivirus.
- Un serveur d'envoi d'e-mails ([SMTP](configuration.md#e-mails)). Sans lui, personne ne peut activer son compte ni recevoir son code de connexion.
- Un reverse proxy qui assure le HTTPS.

## Étapes

1. Récupérez le code et créez la configuration :

    ```bash
    git clone https://github.com/ethandudu/CampusDrive.git
    cd CampusDrive
    cp .env.example .env
    chmod 600 .env
    ```

2. Remplissez `.env`. Chaque variable est décrite dans [Configuration](configuration.md). Pour générer les secrets :

    ```bash
    openssl rand -hex 32
    ```

    Il faut une valeur différente pour `MFA_KEY`, pour chaque mot de passe MariaDB et pour chacune des six clés S3.

3. Démarrez :

    ```bash
    docker compose up -d --build
    docker compose ps
    ```

    Au premier démarrage, `php` installe les dépendances et `clamav` télécharge ses signatures. Pendant ce temps, les fichiers envoyés attendent en quarantaine.

4. Configurez le reverse proxy vers `127.0.0.1:8080`. Exemple avec nginx :

    ```nginx
    server {
        listen 443 ssl;
        server_name campus.example.com;
        # ssl_certificate et ssl_certificate_key : selon votre installation

        # Au-dessus des 10 Mo de CampusDrive, pour qu'il explique lui-même le refus
        client_max_body_size 20m;

        location / {
            proxy_pass http://127.0.0.1:8080;
            proxy_set_header Host $host;
            proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
            proxy_set_header X-Forwarded-Proto $scheme;
        }
    }
    ```

    Indiquez l'adresse de ce proxy, **telle que le conteneur la voit**, dans `TRUSTED_PROXIES`. Sans cela, les journaux et les limites d'essais utilisent l'adresse du proxy pour tous les visiteurs. [Reverse proxy et Cloudflare](proxy.md) explique comment la trouver.

## Premier administrateur

Aucun compte n'existe après l'installation. Le mot de passe est demandé par le script :

```bash
docker compose exec php php scripts/create-admin.php admin@example.com
```

Connectez-vous, configurez la double authentification, puis [ajoutez une université](../administration/index.md#universites) et ses domaines e-mail.

## Avant d'ouvrir au public

- [ ] Le site répond en HTTPS et `SESSION_COOKIE_SECURE=true`.
- [ ] `COMPOSER_NO_DEV=1`.
- [ ] Seul le reverse proxy peut atteindre le port 8080.
- [ ] Les journaux du site affichent la vraie adresse IP des visiteurs.
- [ ] La [rotation des journaux de Docker](exploitation.md#journaux-des-conteneurs) est réglée.
- [ ] Un second administrateur existe.
- [ ] `docker compose ps` indique que `clamav` est `healthy`.
- [ ] Un [e-mail de test](configuration.md#e-mails) arrive bien.
- [ ] `app/privacy.php` et `app/cgu.php` existent.
- [ ] La [sauvegarde](sauvegarde.md) est en place et vous avez testé une restauration.
