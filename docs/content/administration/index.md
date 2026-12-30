# Guide de l'administrateur

Le premier compte administrateur se crée [à l'installation](../installation/index.md#premier-administrateur). Il doit configurer une application d'authentification ou une passkey avant d'accéder à l'administration.

Les autres administrateurs se créent avec la même commande, avec une adresse qui n'a pas encore de compte : le site ne permet pas de donner ce rôle à un compte existant, ni de le retirer. Pour retirer un administrateur, supprimez son compte.

!!! warning "Gardez au moins deux administrateurs"
    Rien n'empêche le dernier administrateur de supprimer son propre compte dans **Paramètres**. Il faudrait alors en recréer un avec la commande.

## Universités

C'est la première chose à configurer : **sans université et sans domaine e-mail, personne ne peut s'inscrire**.

- Un domaine appartient à une seule université. Indiquez le domaine exact des adresses étudiantes, par exemple `etu.univ-exemple.fr`.
- Une promotion appartient à l'université de la personne qui la demande.
- Une université qui a des promotions ne peut pas être supprimée.
- Retirer un domaine n'exclut personne : les comptes concernés gardent leurs promotions, mais ne peuvent plus en rejoindre.
- Le site ne permet pas de changer l'université d'une promotion : voyez [comment le faire en base](../installation/version-3.md#plusieurs-universites).

## Promotions

Les demandes d'ouverture apparaissent sur l'accueil de l'administration. À l'approbation, le demandeur devient ambassadeur. Au refus, vous pouvez joindre un message.

La page d'une promotion permet de la renommer, de régler sa visibilité, d'ajouter des membres et de changer les rôles. Vous ne pouvez pas retirer le dernier ambassadeur d'une promotion active.

!!! warning "Une promotion peut perdre son dernier ambassadeur"
    C'est le cas si son compte est [supprimé pour inactivité](donnees.md). Nommez alors un autre ambassadeur depuis la page de la promotion.

!!! warning "Une promotion sans membres est supprimée après 30 jours"
    Les administrateurs reçoivent un e-mail, et l'accueil de l'administration affiche la date de suppression. Pour garder la promotion et ses fichiers, ajoutez-lui un membre : une invitation non acceptée ne suffit pas. Les demandes d'ouverture ne sont pas concernées.

La page de la promotion affiche aussi l'espace utilisé. La limite est la même pour toutes les promotions et se règle [dans la configuration](../installation/configuration.md#stockage), pas sur le site.

!!! danger "Supprimer une promotion"
    Ses fichiers, dossiers et invitations sont supprimés définitivement. Les comptes de ses membres sont conservés.

## Utilisateurs

| Action | Effet |
|---|---|
| Modifier l'e-mail | Change l'adresse de connexion et, selon son domaine, l'université. La nouvelle adresse n'est pas vérifiée et la personne n'est pas prévenue : contrôlez-la. Seul un administrateur peut faire ce changement |
| Ajouter à une promotion, retirer | L'ajout est réservé aux comptes de la même université ; la personne est prévenue |
| Envoyer un e-mail | Ouvre votre propre messagerie ; CampusDrive n'envoie rien |
| Envoyer un lien de réinitialisation | Lien valable 1 heure |
| Réinitialiser la double authentification | Retire l'application, les passkeys et les codes de secours, et oublie les appareils restés connectés. La personne est prévenue. Impossible pour son propre compte |
| Supprimer | Définitif ; les fichiers restent dans leur promotion, sans auteur. Refusé pour le dernier ambassadeur d'une promotion active |

!!! warning "Avant de réinitialiser une double authentification"
    Vérifiez que la demande vient bien de la personne, par un autre moyen que l'e-mail. C'est une façon classique de voler un compte.

Si le seul administrateur a perdu ses moyens de connexion :

```bash
docker compose exec php php scripts/reset-mfa.php admin@example.com
```

## Annonce générale

Dans **Paramètres du site**, l'annonce générale s'affiche dans l'espace des membres de toutes les promotions actives.

## Fichiers des promotions

Un administrateur peut ouvrir n'importe quel fichier dont il a le lien, mais aucune page ne lui permet de parcourir une promotion dont il n'est pas membre.

## Journaux

La consultation des journaux demande une confirmation et est elle-même enregistrée. Ne les ouvrez que si vous en avez besoin. Le détail de ce qu'ils contiennent est dans [Lire les journaux](journaux.md).
