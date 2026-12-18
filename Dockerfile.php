# PHP runtime for AACRS — includes the pdo_pgsql driver.
#
# Build:  docker build -t aacrs-php:pg -f Dockerfile.php .
# Run app:  docker run --rm --network host -v "$PWD":/app -w /app aacrs-php:pg \
#             php -S 0.0.0.0:8000 index.php
# Run real-DB tests: see README.md.
FROM php:8.3-cli-alpine

# pdo_pgsql (and the pgsql extension) are not in the base image.
RUN apk add --no-cache postgresql-dev && \
    docker-php-ext-install pgsql pdo_pgsql
