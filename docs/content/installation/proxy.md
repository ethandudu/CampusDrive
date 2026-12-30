# Reverse proxy et Cloudflare

CampusDrive répond en HTTP sur le port 8080. Un reverse proxy assure le HTTPS et transmet la vraie adresse des visiteurs. Un exemple pour nginx se trouve dans [Installation](index.md#etapes).

## Ce que le proxy doit faire

| Réglage | Pourquoi |
|---|---|
| Transmettre `X-Forwarded-Proto` | Le cookie de session n'est protégé que si le site sait qu'il est en HTTPS |
| Transmettre `X-Forwarded-For` | Journaux et limites d'essais |
| Accepter des envois de plus de 10 Mo, par exemple 20 Mo | Le site explique alors lui-même le refus |
| Rediriger HTTP vers HTTPS | Mots de passe et passkeys |
| Envoyer l'en-tête HSTS | Le site ne l'envoie pas lui-même derrière un proxy |

Avec nginx, l'en-tête HSTS s'ajoute dans le bloc `server` :

```nginx
add_header Strict-Transport-Security "max-age=31536000" always;
```

N'ajoutez ni CSP ni `X-Frame-Options` : le site envoie déjà les siens.

## Trouver l'adresse du proxy

`TRUSTED_PROXIES` attend l'adresse vue **par le conteneur**. Si le proxy est sur le même serveur, ce n'est pas `127.0.0.1`, mais la passerelle du réseau Docker, souvent de la forme `172.x.0.1`.

1. Ouvrez une page du site.
2. Lisez le début des dernières lignes du journal d'Apache :

    ```bash
    docker compose logs --tail=5 php
    ```

3. Reportez cette adresse dans `.env`, puis appliquez :

    ```ini
    TRUSTED_PROXIES=172.18.0.1
    ```

    ```bash
    docker compose up -d
    ```

4. Connectez-vous, puis vérifiez dans **Journaux** que votre adresse publique apparaît.

Cette adresse peut changer si les réseaux sont recréés, par exemple après `docker compose down`. Revérifiez-la dans ce cas.

## Proxy sur une autre machine

1. Mettez l'adresse IP **privée** du serveur dans `HTTP_BIND`.
2. N'autorisez que le proxy à joindre le port 8080. Docker contourne ufw : utilisez le pare-feu de l'hébergeur, ou la chaîne `DOCKER-USER` d'iptables.
3. Indiquez l'adresse du proxy dans `TRUSTED_PROXIES`. S'il y en a plusieurs, listez-les toutes, séparées par des virgules.

`HTTP_BIND` s'applique aussi au port du [wiki](wiki.md).

## Cloudflare

Mettez `BEHIND_CLOUDFLARE=true`. Le site lit alors l'adresse du visiteur dans `CF-Connecting-IP`, mais seulement si la requête vient de Cloudflare ou d'un proxy de `TRUSTED_PROXIES`.

| Montage | `TRUSTED_PROXIES` |
|---|---|
| Cloudflare → votre proxy → CampusDrive | adresse de votre proxy, vue par le conteneur |
| Cloudflare → CampusDrive, déconseillé : la liaison n'est pas chiffrée | vide |

!!! danger "N'acceptez que les connexions de Cloudflare"
    Avec votre propre proxy, quelqu'un qui joindrait votre proxy directement pourrait envoyer un faux `CF-Connecting-IP` et se faire passer pour une autre adresse. Limitez le proxy aux [plages de Cloudflare](https://www.cloudflare.com/ips) avec le pare-feu.

Les plages de Cloudflare sont inscrites dans `ClientIpResolver`. Si Cloudflare en ajoute, il faut mettre cette liste à jour.

## Pourquoi c'est important

Plusieurs limites comptent les essais par réseau, c'est-à-dire par adresse IPv4 ou par bloc `/64` en IPv6 :

| Limite par réseau | Effet |
|---|---|
| 100 mots de passe faux en 15 minutes | Code à recopier pour se connecter |
| 30 demandes de réinitialisation par heure | Code à recopier |
| 30 messages de contact par heure | Refus |
| 500 inscriptions par heure | Refus |

Si le site ne voit que l'adresse du proxy, tous les visiteurs partagent ces limites.
