# Données conservées

Le worker supprime automatiquement les données dont la durée de conservation est dépassée, environ toutes les 6 heures. S'il est arrêté, rien n'est supprimé.

| Donnée | Durée |
|---|---|
| Journaux | 12 mois |
| Invitations utilisées | 30 jours après l'envoi |
| Invitations expirées | 30 jours après l'expiration |
| Demandes d'adhésion traitées | 90 jours après la réponse |
| Comptes jamais activés | 30 jours |
| Comptes inactifs | 12 mois, avec un e-mail au moins 30 jours avant |
| Fichiers refusés par l'antivirus ou non analysables | 7 jours pour la ligne en base ; un fichier infecté est retiré du stockage dès le verdict |
| Tâches réussies | 7 jours. Celles en échec sont conservées, sans l'adresse e-mail pour un lien de réinitialisation |

Les comptes administrateurs ne sont jamais supprimés pour inactivité.

Quand un compte est supprimé, son adresse e-mail reste dans les journaux jusqu'à leur propre suppression, donc 12 mois au plus.

Ces durées sont des constantes de `RetentionRepository` et de `CleanupJobHandler`. Si vous les changez, mettez à jour cette page et la politique de confidentialité de votre instance.

!!! note "Sauvegardes"
    Une donnée supprimée reste dans les sauvegardes déjà faites. Prévoyez leur rotation : voyez [Sauvegarde](../installation/sauvegarde.md).

## Pages légales

`app/privacy.php` et `app/cgu.php` ne sont pas versionnés, car leur contenu dépend de l'instance. Chaque hébergeur écrit les siens.
