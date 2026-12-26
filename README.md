# CampusDrive

CampusDrive permet aux étudiants d'une même promotion de partager leurs documents. Chaque fichier est analysé par un antivirus, puis validé par un ambassadeur, avant d'être visible.

Instance publique : <https://campusdrive.fr>

## Démarrage rapide

Avec Docker et le plugin Compose :

```bash
git clone https://github.com/ethandudu/CampusDrive.git
cd CampusDrive
cp .env.example .env   # puis remplir les valeurs
docker compose up -d --build
docker compose exec php php scripts/create-admin.php admin@example.com
```

Le site répond sur <http://127.0.0.1:8080>. Pour une mise en production, suivez le [guide d'installation](docs/content/installation/index.md).

## Documentation

Le wiki se trouve dans [`docs/`](docs/content/index.md) :

- [Utiliser CampusDrive](docs/content/utilisateurs/compte.md)
- [Administrer une instance](docs/content/administration/index.md)
- [Installer et mettre à jour](docs/content/installation/index.md)
- [Développer et contribuer](docs/content/developpement/contribuer.md)

Pour l'héberger avec CampusDrive : [Héberger ce wiki](docs/content/installation/wiki.md).
