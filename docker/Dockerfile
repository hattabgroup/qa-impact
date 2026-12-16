# The QA Impact tool as a container image, for CI jobs and for running it without a local PHP.
#   docker build -f docker/Dockerfile -t qa-impact:0.2 .
#   docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:$PWD" -w "$PWD" qa-impact:0.2 qa-impact --version
# No ENTRYPOINT: GitLab's Docker executor runs job scripts in the image's shell.
ARG PHP_VERSION=8.3

FROM composer:2 AS build
WORKDIR /opt/qa-impact
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --no-autoloader --ignore-platform-reqs
COPY bin bin
COPY src src
COPY resources resources
RUN composer dump-autoload --no-dev --classmap-authoritative --no-interaction

FROM php:${PHP_VERSION}-cli
# openssh-client: the dashboard's "Run a report" fetches branches from origin over SSH (docs/dashboard.md).
RUN apt-get update \
 && apt-get install -y --no-install-recommends git openssh-client \
 && rm -rf /var/lib/apt/lists/* \
 # The analysed repository is mounted from the host and owned by another user.
 && git config --system --add safe.directory '*' \
 # A Magento index build parses tens of thousands of files.
 && echo 'memory_limit=4G' > "$PHP_INI_DIR/conf.d/qa-impact.ini" \
 && php -m | grep -qx pdo_sqlite \
 && php -m | grep -qx dom \
 && php -m | grep -qx Phar \
 # The AI providers for generated test cases are reached over HTTPS.
 && php -m | grep -qx curl \
 && php -m | grep -qx openssl
COPY --from=build /opt/qa-impact /opt/qa-impact
RUN ln -s /opt/qa-impact/bin/qa-impact /usr/local/bin/qa-impact \
 && qa-impact --version
ENV HOME=/tmp
# qa-impact dashboard --listen=0.0.0.0:5555 (docs/dashboard.md)
EXPOSE 5555
