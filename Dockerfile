FROM php:8.4-fpm-alpine

RUN apk add --no-cache \
    python3 \
    py3-pip \
    bash \
    curl \
    sudo

RUN python3 -m venv /opt/oci-venv && \
    /opt/oci-venv/bin/pip install --no-cache-dir oci-cli

ENV PATH="/opt/oci-venv/bin:$PATH"

WORKDIR /var/www/

USER www-data

CMD ["php-fpm"]