# Guide de l'administrateur

Le premier compte administrateur se crée [à l'installation](../installation/index.md#premier-administrateur). Il doit configurer une application d'authentification ou une passkey avant d'accéder à l'administration.

Les autres administrateurs se créent avec la même commande, avec une adresse qui n'a pas encore de compte : le site ne permet pas de donner ce rôle à un compte existant.

## Universités

C'est la première chose à configurer : **sans université et sans domaine e-mail, personne ne peut s'inscrire**.

- Un domaine appartient à une seule université. Indiquez le domaine exact des adresses étudiantes, par exemple `etu.univ-exemple.fr`.
- Une promotion appartient à l'université de la personne qui la demande.
- Une université qui a des promotions ne peut pas être supprimée.

## Promotions

Les demandes d'ouverture apparaissent sur l'accueil de l'administration. À l'approbation, le demandeur devient ambassadeur. Au refus, vous pouvez joindre un message.

La page d'une promotion permet de la renommer, de régler sa visibilité, d'ajouter des membres et de changer les rôles. Vous ne pouvez pas retirer le dernier ambassadeur d'une promotion active.

!!! warning "Une promotion peut perdre son dernier ambassadeur"
    C'est le cas si son compte est [supprimé pour inactivité](donnees.md). Nommez alors un autre ambassadeur depuis la page de la promotion.

La page de la promotion affiche aussi l'espace utilisé. La limite est la même pour toutes les promotions et se règle [dans la configuration](../installation/configuration.md#stockage), pas sur le site.

!!! danger "Supprimer une promotion"
    Ses fichiers, dossiers et invitations sont supprimés définitivement. Les comptes de ses membres sont conservés.

## Utilisateurs

| Action | Effet |
|---|---|
| Modifier l'e-mail | Change l'adresse de connexion |
| Ajouter à une promotion, retirer | Compte de la même université uniquement ; la personne est prévenue |
| Envoyer un lien de réinitialisation | Lien valable 1 heure |
| Réinitialiser la double authentification | Retire l'application, les passkeys et les codes de secours |
| Supprimer | Définitif ; les fichiers restent dans leur promotion, sans auteur. Refusé pour le dernier ambassadeur d'une promotion active |

!!! warning "Avant de réinitialiser une double authentification"
    Vérifiez que la demande vient bien de la personne, par un autre moyen que l'e-mail. C'est une façon classique de voler un compte.

Si le seul administrateur a perdu ses moyens de connexion :

```bash
docker compose exec php php scripts/reset-mfa.php admin@example.com
```

## Annonce générale

Dans **Paramètres du site**, l'annonce générale s'affiche dans l'espace des membres de toutes les promotions actives.

## Journaux

Les journaux enregistrent les connexions, les envois et les actions d'administration, avec les adresses e-mail et IP. Leur consultation demande une confirmation et est elle-même enregistrée. Ne les ouvrez que si vous en avez besoin.
