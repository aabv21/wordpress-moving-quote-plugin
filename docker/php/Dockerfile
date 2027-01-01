FROM php:8.3.38-cli-alpine@sha256:b81219eb5ea552160b50778b391694647dd49b75436365358052e1cbb01359a6

COPY --from=composer:2.11.0@sha256:278dfc7bd35169965d03f87194816f43bf4e6b6ea61707c2114e52ad12fe24ce /usr/bin/composer /usr/bin/composer

RUN apk add --no-cache git unzip

ENV COMPOSER_HOME=/tmp/composer

WORKDIR /app
