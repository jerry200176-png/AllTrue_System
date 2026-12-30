# ABOUTME: The sandbox image for .github/scripts/review-evidence.mjs: PHP 8.2 (the extensions CI installs), Node 22 and
# ABOUTME: the command-line tools the control-plane and backend tests call. Built on the runner from the default branch.
# intl: a backend test uses Transliterator. memory_limit=-1 as on the CI runner's PHP: the image default of 128M ends a larger run with a fatal error.
# Every base image is pinned by digest. Nothing from a pull request is copied in: the build context is this directory.
FROM node:22-bookworm@sha256:9e8b1147e80ab337b0f2f41bfac690fea276ca07260da6131096cee403152d63 AS node
FROM composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer
FROM php:8.2-cli-bookworm@sha256:363158ab5813a7890dee5c8bacf43f2fba10d96fccf0237f7c25ad18b8a815c4
RUN apt-get update \
 && apt-get install -y --no-install-recommends git jq python3 unzip libzip-dev libpng-dev libicu-dev \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql bcmath zip gd intl pcntl \
 && rm -rf /var/lib/apt/lists/* \
 && printf 'memory_limit=-1\n' > /usr/local/etc/php/conf.d/review-evidence.ini
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
