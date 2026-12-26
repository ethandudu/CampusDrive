# Dépannage

Commencez toujours par :

```bash
docker compose ps
docker compose logs --tail=100 php worker
```

## Les fichiers restent « en cours d'analyse »

1. Le worker tourne-t-il ? Un redémarrage toutes les heures ou tous les 500 traitements est **normal**.
2. `clamav` est-il `healthy` ? Le premier démarrage peut prendre plusieurs minutes.

    ```bash
    docker compose logs --tail=50 clamav
    ```

3. Que dit la file ?

    ```bash
    docker compose exec mariadb sh -c 'mariadb -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE" -e "SELECT id, type, status, attempts, run_after, last_error FROM jobs WHERE status <> \"done\" ORDER BY id DESC LIMIT 20"'
    ```

Un fichier en attente n'est pas perdu : les essais reprennent seuls, de plus en plus espacés, pendant environ 24 heures. Au-delà, il passe à « Analyse impossible » et doit être renvoyé.

Si les fichiers ont échoué pendant une longue panne, vous pouvez [relancer leur analyse](exploitation.md#relancer-les-taches-en-echec) dans les 7 jours.

## Un envoi trop lourd affiche une erreur du proxy

Une page « 413 Request Entity Too Large » vient du reverse proxy. Augmentez sa limite au-dessus de 10 Mo : CampusDrive refusera le fichier avec un message clair.

## Les envois sont refusés faute de place

La promotion a atteint `PROMOTION_STORAGE_LIMIT_MB`. Un ambassadeur peut supprimer des fichiers, ou vous pouvez augmenter la limite.

## Aucun e-mail n'arrive

Lancez le [test d'envoi](configuration.md#e-mails), qui affiche l'erreur du serveur, puis vérifiez les journaux de `php` et `worker`. Si la connexion échoue, `MAIL_PORT` et `MAIL_ENCRYPTION` ne correspondent souvent pas : `587` va avec `starttls`, `465` avec `ssl`. Le worker envoie les liens demandés avec **Mot de passe oublié ?**, les alertes de l'antivirus et les avertissements d'inactivité ; `php` envoie le reste.

Si les liens mènent à la mauvaise adresse, corrigez `APP_BASE_URL`.

## Personne ne peut s'inscrire

L'adresse doit appartenir à un domaine déclaré dans **Gérer les universités**.

## « Access denied » de MariaDB après un changement de mot de passe

Les variables `MYSQL_*` ne servent qu'à la création du volume. Changez aussi le mot de passe [dans MariaDB](secrets.md#mots-de-passe-mariadb), ou remettez l'ancien dans `.env`.

## Tous les visiteurs ont la même adresse IP dans les journaux

`TRUSTED_PROXIES` ne contient pas l'adresse du proxy vue par le conteneur : voyez [Reverse proxy et Cloudflare](proxy.md#trouver-ladresse-du-proxy). Tant que ce n'est pas corrigé, les erreurs de mot de passe de tous les visiteurs s'additionnent et un code à recopier finit par être demandé à tout le monde.

## `AccessDenied` pendant la migration vers S3

La commande a été lancée avec les clés du site. Utilisez celles du worker : voyez [Mise à jour](mise-a-jour.md#migrer-les-anciens-fichiers-vers-s3).

## Le site affiche la page de maintenance

Supprimez `app/.maintenance`.

## Toutes les commandes `docker compose` échouent avec « required variable … is missing »

Une variable obligatoire manque dans `.env`, souvent après une mise à jour. Le message indique laquelle.

## Le site affiche une page vide ou une erreur 500

Les visiteurs ne voient jamais le détail. Il est dans `docker compose logs --tail=50 php` :

| Message | Cause |
|---|---|
| `… is not set, see .env` ou `… must be …` | Valeur absente ou invalide dans `.env` |
| `Failed opening required … vendor/autoload.php`, `Class … not found` | Dépendances absentes ou anciennes : `docker compose restart php`, puis attendez la fin de l'installation |
| `Unknown column …` | Base plus ancienne que le code : [migrez-la](mise-a-jour.md) |

« Service temporairement indisponible » signifie que la base ne répond pas.

## Les codes de l'application d'authentification sont tous refusés

- **Pour une personne** : l'heure de son téléphone est décalée.
- **Pour tout le monde** : si les journaux de `php` indiquent `MFA_KEY has changed`, remettez l'ancienne clé, ou suivez [Changer un secret](secrets.md#mfa_key).

## Les passkeys ne fonctionnent pas

Le site doit être ouvert exactement à l'adresse de `APP_BASE_URL`, en HTTPS (ou sur `localhost`). Une passkey créée à une autre adresse ne sert plus.

## Les heures affichées sont décalées

Chacun choisit son fuseau horaire dans **Paramètres** ; celui de Paris est utilisé par défaut. Si le bon fuseau est choisi, vérifiez l'horloge du serveur avec `date -u`.
