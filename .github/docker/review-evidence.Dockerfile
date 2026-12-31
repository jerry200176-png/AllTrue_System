# ABOUTME: The sandbox image for .github/scripts/review-evidence.mjs: PHP 8.2 (the extensions CI installs), Node 22 and
# ABOUTME: the command-line tools the control-plane and backend tests call. Built on the runner from the default branch.
# gd with JPEG and intl: backend tests build JPEG fixtures and use Transliterator. Debian trixie rather than bookworm:
# its ICU gives the Traditional-to-Simplified result the CI runner gives; bookworm's older ICU fails one test. memory_limit=-1 as on the CI runner's PHP: the image default of 128M ends a larger run with a fatal error.
# Every base image is pinned by digest. Nothing from a pull request is copied in: the build context is this directory.
FROM node:22-trixie@sha256:797b650165d4bcb42a5b09cf1322cd75269a46d9aa4c7dcfae4442f30b0380ea AS node
FROM composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer
FROM php:8.2-cli-trixie@sha256:c920cf7866c427c21c203fb0e7b1b7996554761bd1c34e5ea646054723df2abb
RUN apt-get update \
 && apt-get install -y --no-install-recommends git jq python3 python3-yaml openssh-client unzip libzip-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype-dev libicu-dev \
 && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql bcmath zip gd intl pcntl \
 && rm -rf /var/lib/apt/lists/* \
 && printf 'memory_limit=-1\n' > /usr/local/etc/php/conf.d/review-evidence.ini
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
