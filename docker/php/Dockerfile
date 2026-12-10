FROM php:8.3.37-cli-alpine@sha256:6af812ec8035623727a7a9bfa41c6e8838e93dcad82e9119f33d9da130c5a472

COPY --from=composer:2.11.0@sha256:278dfc7bd35169965d03f87194816f43bf4e6b6ea61707c2114e52ad12fe24ce /usr/bin/composer /usr/bin/composer

RUN apk add --no-cache git unzip

ENV COMPOSER_HOME=/tmp/composer

WORKDIR /app
