# Textes et e-mails

Le site et les e-mails existent en français et en anglais. Le français est la langue par défaut.

## Textes du site

Ils sont dans `app/utils/i18n.php`, sous la même clé dans les deux langues :

```php
'upload_too_large' => 'Ce fichier est trop lourd : la taille maximale est de %limit%.',
```

```php
<?= t('upload_too_large', ['limit' => $limit]) ?>
```

- `t()` **n'échappe rien**, ni le texte ni les valeurs. Échappez les valeurs qui viennent d'un utilisateur.
- Ne passez jamais à `t()` une clé reçue dans la requête sans la comparer à une liste.

Les tests vérifient que chaque clé existe dans les deux langues, n'est pas vide, et que chaque appel à `t()` utilise une clé connue. La page **Contact** est la seule à n'exister qu'en français.

## E-mails

Chaque e-mail a un modèle par langue, dans `app/utils/emailTemplates/fr/` et `en/`. Le fichier renvoie l'objet et le contenu ; `layout.php` ajoute l'en-tête et le pied de page.

```php
sendUserEmail($user, 'file_approved', ['fileName' => $name]);
```

- `sendUserEmail()` écrit dans la langue du compte. `sendEmail()` sert aux adresses sans compte.
- Passez les valeurs **en texte brut** : elles sont échappées par `renderEmail()`.
- Les deux fonctions renvoient `false` si l'envoi échoue, sans lever d'exception.

### Liste des e-mails

| Modèle | Destinataire et moment |
|---|---|
| `activate_account` | Nouveau compte, à l'inscription |
| `welcome` | Nouveau compte créé depuis une invitation |
| `account_exists` | Titulaire du compte, quand on s'inscrit avec son adresse |
| `login_code` | Compte sans application ni passkey, à la connexion |
| `password_reset` | Compte concerné, à sa demande ou à celle d'un administrateur |
| `password_changed`, `mfa_changed` | Compte concerné, après le changement |
| `inactive_account_warning` | Compte inactif, 30 jours avant sa suppression |
| `invitation` | Personne invitée |
| `join_request_received` | Ambassadeurs, une fois par heure au plus |
| `join_request_accepted`, `join_request_declined` | Demandeur |
| `membership_added`, `membership_removed` | Membre ajouté par un administrateur, ou retiré |
| `ambassador_appointed`, `ambassador_role_removed` | Compte concerné |
| `ambassador_added` | Autres ambassadeurs de la promotion |
| `promotion_activated`, `promotion_rejected` | Personne qui a demandé la promotion |
| `file_approved`, `file_rejected`, `file_infected` | Auteur du fichier |
| `contact_notification` | Adresse `MAIL_FROM` |

Le worker envoie `file_infected`, `inactive_account_warning` et les réinitialisations demandées avec **Mot de passe oublié ?**. Les autres partent pendant la requête.

## Recevoir les e-mails en développement

[Mailpit](https://mailpit.axllent.org/) reçoit les e-mails sans les transmettre. Créez `docker-compose.override.yaml`, que Docker Compose charge automatiquement :

```yaml
services:
  mailpit:
    image: axllent/mailpit
    ports:
      - "127.0.0.1:8025:8025"
    networks:
      - campusdrive_network
```

Dans `.env` :

```ini
MAIL_HOST=mailpit
MAIL_PORT=1025
MAIL_ENCRYPTION=none
MAIL_AUTH=false
MAIL_USERNAME=inutilise
MAIL_PASSWORD=inutilise
MAIL_FROM=campusdrive@example.com
```

Lancez `docker compose up -d` et ouvrez `http://localhost:8025`. Ne committez pas ce fichier : il démarrerait aussi en production.
