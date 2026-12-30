# Builds the wiki (static files), then serves it with nginx: no PHP, no database, no secret.
FROM python:3.13-slim AS build

WORKDIR /docs
COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY zensical.toml .
COPY content content
# --strict: a broken link stops the build.
RUN zensical build --clean --strict

FROM nginx/nginx-unprivileged:1.30-alpine

COPY nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=build /docs/site /usr/share/nginx/html
EXPOSE 8080
