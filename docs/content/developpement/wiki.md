# Modifier le wiki

Les pages sont des fichiers Markdown dans `docs/content/`. Elles suivent le même parcours que le code : une branche, puis une pull request vers `dev`.

Pour une petite correction, le bouton de modification en haut de chaque page ouvre le fichier dans GitHub.

## Voir ses changements

Avec Python 3.10 ou plus récent :

```bash
cd docs
python3 -m venv .venv
.venv/bin/pip install -r requirements.txt
.venv/bin/zensical serve
```

Le wiki s'affiche sur `http://localhost:8000` et se recharge à chaque enregistrement.

Avant de publier, vérifiez les liens :

```bash
.venv/bin/zensical build --clean --strict
```

## Ajouter une page

1. Créez le fichier dans le bon dossier de `docs/content/`.
2. Ajoutez-le à `nav` dans `docs/zensical.toml`.
3. Reliez les autres pages avec un chemin relatif vers le fichier `.md`.

## Conventions

- Une page répond à un besoin. Commencez par ce que le lecteur doit faire.
- Reprenez les libellés exacts de l'interface, en gras.
- Encadrés : `!!! note`, `!!! warning` et, pour une perte de données, `!!! danger`.
- Placez les images dans `docs/content/assets/`. Une image d'un autre site serait bloquée.
- Les schémas sont en texte : Mermaid chargerait un script externe.

!!! danger "Le wiki est public"
    N'y mettez ni secret, ni adresse interne, ni donnée personnelle (y compris sur une capture d'écran), ni faille non corrigée.
