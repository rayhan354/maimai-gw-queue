FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends tesseract-ocr tesseract-ocr-jpn libonig-dev libcurl4-openssl-dev \
    && docker-php-ext-install mbstring curl \
    && a2enmod headers \
    && rm -rf /var/lib/apt/lists/*

ENV TOURNAMENT_DATA_DIR=/var/lib/maimai-tournament \
    TOURNAMENT_TIMEZONE=Asia/Jakarta \
    TOURNAMENT_OCR_PROVIDER=tesseract

RUN mkdir -p /var/lib/maimai-tournament /var/lib/maimai-app \
    && chown -R www-data:www-data /var/lib/maimai-tournament /var/lib/maimai-app \
    && printf 'upload_max_filesize=12M\npost_max_size=14M\nmax_execution_time=90\n' > /usr/local/etc/php/conf.d/tournament.ini

WORKDIR /var/www/html
COPY . /var/www/html/
RUN for file in arcade_state.json arcade_config.json .arcade_secret.key love_letter_sessions.json; do \
        ln -sf "/var/lib/maimai-app/$file" "/var/www/html/$file"; \
    done \
    && chown -R www-data:www-data /var/www/html

EXPOSE 80
