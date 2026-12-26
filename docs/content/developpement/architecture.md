# Architecture

CampusDrive est une application PHP 8.5 sans framework, avec Bootstrap et MariaDB.

## Services

```text
Navigateur ──► reverse proxy ──► php (Apache) ──► mariadb
                                     │               ▲
                                     ▼               │
                                 seaweed-s3 ◄──── worker ──► clamav
```

| Service | Rôle |
|---|---|
| `php` | Pages du site |
| `worker` | Tâches de fond, même image que `php` |
| `mariadb` | Données et file des tâches |
| `clamav` | Antivirus |
| `seaweed-*` | Stockage compatible S3 ; `seaweed-init` crée les buckets puis s'arrête |
| `docs` | Ce wiki, facultatif |

Les réseaux Docker limitent qui parle à qui. `php` n'a pas accès à l'antivirus, et seule la passerelle `seaweed-s3`, qui vérifie les clés, est joignable par l'application.

## Code

| Dossier | Contenu |
|---|---|
| `app/*.php` | Une page par fichier : traitement de la requête, puis HTML |
| `app/utils/` | Session, droits, menus, affichage, traductions, e-mails, configuration |
| `app/src/Infrastructure/Database/` | Accès à la base, un dépôt par sujet |
| `app/src/Infrastructure/Queue/` | File de tâches, worker et traitements |
| `app/src/Infrastructure/Security/` | Antivirus, droits d'accès, mots de passe, passkeys |
| `app/src/Infrastructure/Session/` | Durée des sessions |
| `app/src/Infrastructure/Storage/` | Stockage S3 et dépôt des fichiers |
| `app/scripts/` | Commandes, à lancer dans le conteneur |
| `app/assets/` | Styles, scripts, images et police. `assets/vendor/` est rempli par Composer |
| `app/dCaptcha/` | Images à recopier contre les robots |
| `app/tests/` | Tests PHPUnit |
| `init.sql` | Schéma d'une nouvelle base |
| `app/utils/migrate.sql` | Mise à jour d'une base existante |

## Règles à respecter

**La promotion vient de la requête, jamais de la session.** Une page de promotion commence par `requirePromotionMember()` ou `requirePromotionAmbassador()`, de `utils/access.php`, qui vérifie l'appartenance en base.

**Toute action qui modifie des données vérifie le jeton CSRF.**

**Tout texte affiché est échappé.** Seules des clés connues sont passées à `t()`, car les traductions peuvent contenir du HTML.

**Un refus ne révèle pas ce qui existe.** Un non-membre reçoit la même réponse pour un fichier inexistant et pour un fichier interdit.

**Les textes existent en français et en anglais** : voyez [Textes et e-mails](textes.md).

**Rien ne vient d'un autre site.** La règle CSP de `app/.htaccess` bloque les scripts, styles et images externes.

## Rôles

Le rôle global (`users.role`) vaut `student` ou `admin`. Le rôle d'ambassadeur est propre à chaque promotion et se trouve dans `promotion_members.role`.

Les tables et les règles de migration sont décrites dans [Base de données](base-de-donnees.md).

## Ajouter une page

Reprenez `utils/app_header.php` ou `utils/admin_header.php` pour le menu, chargez le JavaScript de Bootstrap dont il dépend, et appelez `displayStylesheet()` en dernier dans le `<head>` pour le mode dyslexique.

Une page ouverte aux comptes qui doivent encore configurer leur double authentification doit figurer dans `PAGES_WITHOUT_MFA`, dans `utils/session.php`. N'y ajoutez rien d'autre que des pages publiques.
