# Tests et contribution

## Environnement de développement

Suivez l'[installation](../installation/index.md) sur votre machine, avec `COMPOSER_NO_DEV=0` et `APP_BASE_URL=http://localhost:8080`. Le dossier `app/` est monté dans le conteneur : une page modifiée est visible en la rechargeant. Après un changement qui concerne le worker, lancez `docker compose restart worker`.

La connexion demande un code envoyé par e-mail : pour travailler sans vrai serveur d'envoi, voyez [Recevoir les e-mails en développement](textes.md#recevoir-les-e-mails-en-developpement).

## Branches

- `dev` reçoit le travail en cours. Faites partir vos branches de `dev` et ouvrez vos pull requests vers elle.
- `main` est la branche stable.

Les messages de commit sont en anglais et commencent par un type : `feat:`, `fix:`, `test:`, `refactor:`, `docs:`, `chore:`.

## Tests

Les tests unitaires n'ont besoin d'aucun service :

```bash
docker compose exec php vendor/bin/phpunit --testsuite Unit
```

!!! danger "Tests d'intégration : jamais sur une vraie base"
    Ils créent et suppriment des données, et `MigrationTest` vide la base qu'on lui donne. Utilisez une base dédiée.

Leur configuration complète (bases, variables, serveur PHP) se trouve dans `.github/workflows/php-tests.yml`. GitHub les exécute sur chaque pull request, avec une vérification de la syntaxe et un audit des dépendances.

Pour tester la vraie analyse antivirus, pile démarrée, il faut exécuter `ClamAvIntegrationTest` depuis un conteneur relié à ClamAV, donc `worker` :

```bash
docker compose exec -e CLAMAV_INTEGRATION=1 worker php vendor/bin/phpunit tests/Integration/ClamAvIntegrationTest.php
```

## Avant d'ouvrir une pull request

- [ ] Les tests passent et le nouveau comportement est testé.
- [ ] Les textes sont traduits en français et en anglais.
- [ ] Un changement de schéma est dans `init.sql` **et** `migrate.sql` : voyez [Base de données](base-de-donnees.md#modifier-le-schema).
- [ ] Une nouvelle variable est dans `.env.example`, `docker-compose.yaml` et la page [Configuration](../installation/configuration.md).
- [ ] Le wiki est à jour, dans la même pull request.

## Licence

`app/composer.json` déclare le projet sous licence AGPL-3.0. Elle oblige notamment celui qui héberge une version modifiée à proposer son code source aux utilisateurs.

## Signaler une faille

N'ouvrez pas d'issue publique. Écrivez à [contact@campusdrive.fr](mailto:contact@campusdrive.fr).
