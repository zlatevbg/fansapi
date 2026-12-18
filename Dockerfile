FROM dunglas/frankenphp:1-php8.4

ARG UID=1000
ARG GID=1000

RUN install-php-extensions pdo_mysql redis pcntl intl zip bcmath opcache \
    && apt-get update && apt-get install -y --no-install-recommends git unzip default-mysql-client && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Run as the host user so bind-mounted files stay owned by them.
RUN groupadd -g ${GID} app && useradd -u ${UID} -g ${GID} -m app \
    && setcap -r /usr/local/bin/frankenphp \
    && chown -R app:app /config/caddy /data/caddy

USER app
WORKDIR /app

ENV SERVER_NAME=:8080

CMD ["frankenphp", "php-server", "--listen", ":8080", "--root", "public/"]
