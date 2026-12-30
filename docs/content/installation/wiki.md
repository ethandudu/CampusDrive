# Héberger ce wiki

Le wiki est un site statique servi par son propre conteneur nginx. Il ne passe pas par PHP et n'a accès ni à la base, ni aux fichiers, ni aux secrets : une panne de l'un ne touche pas l'autre. Il reste lisible quand CampusDrive est en maintenance.

## Démarrer

Dans `.env` :

```ini
COMPOSE_PROFILES=docs
```

Puis :

```bash
docker compose up -d --build docs
```

Le wiki répond sur `127.0.0.1:8081`. Changez le port avec `DOCS_PORT`.

## Le publier sur un sous-domaine

Créez l'enregistrement DNS et ajoutez un site au reverse proxy. Exemple avec nginx :

```nginx
server {
    listen 443 ssl;
    server_name docs.campusdrive.fr;
    # ssl_certificate et ssl_certificate_key : selon votre installation

    location / {
        proxy_pass http://127.0.0.1:8081;
        proxy_set_header Host $host;
    }
}
```

Sur une autre instance, changez aussi `site_url` dans `docs/zensical.toml`.

## Mettre à jour

Le wiki en ligne correspond à la branche présente sur le serveur :

```bash
git pull
docker compose up -d --build docs
```

Si une page contient un lien cassé, la construction s'arrête et l'ancienne version reste en ligne.

## Vie privée

Le wiki ne dépose pas de cookie et ne charge rien depuis un autre site. Une règle de sécurité du navigateur (CSP) bloque les ressources externes ajoutées par erreur. nginx écrit les adresses IP dans les journaux du conteneur, comme tout serveur web.
