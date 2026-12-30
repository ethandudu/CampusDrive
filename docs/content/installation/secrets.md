# Changer un secret

À faire si un secret a pu être vu, ou au départ de quelqu'un qui y avait accès. Faites d'abord une [sauvegarde](sauvegarde.md), et gardez l'ancien `.env` jusqu'à la fin de la vérification.

## Mots de passe MariaDB

Modifier `.env` ne change pas la base. Il faut le faire aux deux endroits, dans cet ordre :

1. Ouvrez une session avec l'ancien mot de passe `root` :

    ```bash
    docker compose exec mariadb mariadb -u root -p
    ```

2. Changez le mot de passe voulu :

    ```sql
    -- celui du site (MYSQL_USER, MYSQL_PASSWORD)
    ALTER USER 'campususer'@'%' IDENTIFIED BY 'nouveau-mot-de-passe';

    -- celui de root (MYSQL_ROOT_PASSWORD)
    ALTER USER 'root'@'localhost' IDENTIFIED BY 'nouveau-mot-de-passe-root';
    ALTER USER 'root'@'%' IDENTIFIED BY 'nouveau-mot-de-passe-root';
    ```

3. Reportez-le dans `.env`, puis lancez `docker compose up -d`.

Le site est indisponible entre les étapes 2 et 3.

## Clés S3

Avec le SeaweedFS fourni, les clés sont relues dans `.env` à chaque démarrage. Remplacez-les, puis :

```bash
docker compose up -d
```

Les fichiers ne sont pas touchés. Vérifiez ensuite l'envoi et l'ouverture d'un fichier.

## Mot de passe SMTP

Changez-le chez votre fournisseur, puis dans `.env`. Lancez `docker compose up -d` et le [test d'envoi](configuration.md#e-mails).

## `MFA_KEY`

Cette clé chiffre les secrets des applications d'authentification. **Il n'existe pas d'outil pour les rechiffrer** : après un changement, tous les codes d'application sont refusés. Les passkeys et les codes de secours continuent de fonctionner.

Si l'ancienne clé est seulement égarée, cherchez-la d'abord dans vos sauvegardes.

Sinon, le plus simple est de retirer toutes les applications :

1. Mettez la nouvelle clé (`openssl rand -hex 32`) dans `.env`, puis lancez `docker compose up -d`.
2. Retirez les applications devenues inutilisables :

    ```bash
    docker compose exec mariadb sh -c 'mariadb -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE" -e "DELETE FROM user_totp"'
    ```

3. Prévenez les utilisateurs. Ceux qui ont une passkey ne voient pas de différence. Les autres reçoivent de nouveau un code par e-mail, et les administrateurs et ambassadeurs doivent reconfigurer un moyen dès leur prochaine page.

!!! warning "Protection réduite en attendant"
    Entre-temps, ces comptes ne sont protégés que par le mot de passe et la boîte e-mail.

## Adresse du site

`APP_BASE_URL` n'est pas un secret, mais la changer a un effet durable : **les passkeys créées à l'ancienne adresse ne fonctionnent plus**. Demandez avant le changement que chacun ait aussi une application ou des codes de secours. Les liens déjà envoyés par e-mail pointent vers l'ancienne adresse.
