# Fichiers et tâches de fond

## Le parcours d'un fichier

```text
student.php : vérifie le type et les limites
      │
      ├─► bucket « quarantine »
      └─► ligne files (uploaded) + tâche scan, dans une même transaction
                 │
              worker : analyse avec ClamAV
                 │
      ┌──────────┼───────────────────┐
      ▼          ▼                   ▼
    clean     infected        antivirus indisponible
  copié dans  supprimé,       nouvel essai plus tard,
  « files »   auteur prévenu  puis failed
      │
      ▼
 ambassadeur : valide ou refuse
      │
      ▼
 view.php : vérifie les droits, puis diffuse le fichier
```

Les limites (fichiers en attente, volume par jour, espace de la promotion) sont vérifiées par `UploadService`, une seconde fois dans la transaction pour résister aux envois simultanés.

Deux colonnes distinctes décrivent un fichier :

- `processing_status`, l'état technique : `uploaded`, `scanning`, `clean`, `infected`, `failed` ;
- `status`, la modération : `pending`, `approved`.

**Un fichier qui n'est pas `clean` n'est jamais servi.** Si l'antivirus est indisponible, le fichier attend : il n'est jamais accepté par défaut.

`FileAccessPolicy` décide qui peut lire un fichier. `view.php` accepte les requêtes `Range`, nécessaires pour se déplacer dans une vidéo.

## Droits sur le stockage

| Identité | `quarantine` | `files` |
|---|---|---|
| Site | écriture | lecture |
| Worker | lecture, écriture, liste | lecture, écriture, liste |

Le site ne peut donc pas publier un fichier sans passer par le worker.

Un objet s'appelle `<id de la promotion>/file_<32 caractères hexadécimaux>.<extension>`. Le nom choisi par l'auteur n'est que dans la base.

## La file de tâches

La file est la table `jobs`. Un worker traite une tâche à la fois, en commençant par les liens de réinitialisation. Plusieurs workers peuvent tourner ensemble sans prendre la même tâche.

| Tâche | Rôle |
|---|---|
| `scan` | Analyse un fichier en quarantaine |
| `delete_object` | Supprime un objet dont la ligne en base n'existe plus |
| `password_reset` | Envoie un lien de réinitialisation ; l'adresse est effacée ensuite |
| `cleanup` | Supprime les [données périmées](../administration/donnees.md) |

En cas d'erreur temporaire, la tâche est reprise après 30 secondes, puis après un délai doublé à chaque essai, plafonné à 1 heure. Une analyse abandonne après 30 essais, soit environ 24 heures, et un lien de réinitialisation après 6. Une tâche interrompue par un plantage est remise en file après 10 minutes.

Le worker s'arrête après 500 tâches ou 1 heure, et Docker le relance. **Il ne recharge pas le code tout seul** : après une modification, lancez `docker compose restart worker`.

## Ajouter une tâche

1. Ajoutez un cas à `JobType`.
2. Écrivez une classe qui implémente `JobHandler`. Elle doit donner le même résultat si elle est exécutée deux fois.
3. Levez `RetryableJobException` pour une erreur temporaire et `PermanentJobException` pour une erreur définitive.
4. Enregistrez la classe dans `scripts/worker.php` et testez-la.
