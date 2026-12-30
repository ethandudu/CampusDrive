# Lire les journaux

La page **Journaux** affiche 50 entrées par page, de la plus récente à la plus ancienne. La recherche porte sur l'adresse e-mail, l'adresse IP, l'identifiant du compte et les détails. Les heures suivent le fuseau horaire choisi dans vos **Paramètres**.

!!! warning "Données personnelles"
    Chaque affichage de la page est enregistré à votre nom, y compris un changement de filtre.

## Connexion

| Action | Signification |
|---|---|
| `login` | Connexion complète. En échec : mot de passe ou code de l'image faux, compte bloqué ou non activé |
| `login_remembered` | Appareil reconnu grâce à **Rester connecté** |
| `login_code_sent` | Code envoyé par e-mail. **En échec : l'e-mail n'est pas parti** |
| `login_code_refused` | Code reçu par e-mail incorrect |
| `mfa_refused` | Code d'application, code de secours ou passkey refusé |
| `recovery_code_used` | Connexion avec un code de secours |
| `logout` | Déconnexion |

## Compte

| Action | Signification |
|---|---|
| `register` | Inscription. En échec : domaine inconnu, adresse déjà utilisée ou erreur |
| `password_changed`, `password_reset` | Mot de passe changé, ou choisi depuis un lien |
| `password_reset_request` | Lien demandé avec **Mot de passe oublié ?**, que l'adresse ait un compte ou non |
| `password_reset_sent` | Lien envoyé par un administrateur |
| `sessions_revoked` | Autres appareils déconnectés |
| `mfa_enabled`, `mfa_replaced`, `mfa_disabled`, `passkey_added`, `passkey_deleted`, `recovery_codes_renewed` | Double authentification modifiée par la personne |
| `mfa_reset` | Double authentification retirée par un administrateur ou depuis le serveur |
| `account_email_changed` | Adresse changée par un administrateur |
| `account_deleted` | Compte supprimé par la personne ou par un administrateur |
| `account_deleted_inactive` | Compte supprimé automatiquement : inactif ou jamais activé |

## Promotions

| Action | Signification |
|---|---|
| `promotion_approved`, `promotion_rejected`, `promotion_renamed`, `promotion_deleted` | Décision d'un administrateur |
| `promotion_deleted_empty` | Promotion supprimée automatiquement, après 30 jours sans membres |
| `promotion_privacy_changed` | Description, visibilité ou adhésion enregistrée |
| `membership_added`, `membership_removed`, `membership_role_changed` | Arrivée, départ ou changement de rôle. Les détails indiquent la promotion et le compte concerné |
| `join_request_sent`, `join_request_cancelled`, `join_request_declined` | Demande d'adhésion. Une acceptation apparaît comme `membership_added` |
| `invitation_sent` | Invitation. En échec : l'e-mail n'est pas parti |

## Fichiers et site

| Action | Signification |
|---|---|
| `file_upload` | Fichier reçu, ou refusé avant l'analyse (type, taille, limite) |
| `file_upload_cancelled` | Envoi annulé par son auteur |
| `file_scan_clean`, `file_scan_infected` | Verdict de l'antivirus |
| `university_created`, `university_updated`, `university_deleted` | Universités, avec les domaines avant et après |
| `announcement_changed` | Annonce générale |
| `logs_access` | Consultation des journaux |

## Comment lire une entrée

- **L'adresse e-mail** est celle de la personne qui agit. La personne concernée est dans les détails.
- **L'adresse IP `0.0.0.0`** désigne une action du serveur : worker ou commande.
- **Pas d'adresse e-mail** : personne n'était identifié, ou l'action vient du serveur.

## Ce qui n'est pas enregistré

- La validation, le refus, la suppression et le renommage d'un fichier ou d'un dossier par un ambassadeur. Les journaux ne permettent pas de savoir qui l'a fait.
- Le nom des fichiers.
- La consultation et le téléchargement des fichiers.
- Les annonces des ambassadeurs et la suppression d'une invitation.
- La création d'un administrateur avec `create-admin.php`.

## Situations courantes

**Un compte est attaqué** : cherchez son adresse et filtrez sur `login` en échec. Beaucoup d'adresses IP différentes indiquent une attaque ; une seule, plutôt un oubli.

**Plusieurs personnes ne reçoivent rien** : filtrez sur `login_code_sent` en échec. S'il y en a beaucoup, testez l'[envoi d'e-mails](../installation/configuration.md#e-mails).

**Quelqu'un a disparu d'une promotion** : cherchez son adresse et l'action `membership_removed`.
