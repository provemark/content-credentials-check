# Based on the official ResourceSpace image, github.com/resourcespace/docker
# commit 07dbaff (2026-06-30), BSD 3-Clause (see LICENSE in this directory).
# Changes: the ResourceSpace release and SVN revision are pinned as build
# arguments, so every measurement names the exact code it ran against; Apache
# listens on 8080 instead of 80, so the base URL http://localhost:8080 works
# both from the host and from inside the container (the installer checks it
# from inside).

FROM ubuntu:24.04

LABEL org.opencontainers.image.authors="Montala Ltd"

ARG RS_RELEASE=11.0
ARG RS_REVISION=30336

ENV DEBIAN_FRONTEND="noninteractive"

RUN apt-get update && apt-get install -y \
    nano \
    imagemagick \
    apache2 \
    subversion \
    ghostscript \
    antiword \
    poppler-utils \
    libimage-exiftool-perl \
    cron \
    postfix \
    wget \
    php \
    php-apcu \
    php-curl \
    php-dev \
    php-gd \
    php-intl \
    php-mysqlnd \
    php-mbstring \
    php-zip \
    libapache2-mod-php \
    ffmpeg \
    libopencv-dev \
    python3-opencv \
    python3 \
    python3-pip \
 && apt-get clean \
 && rm -rf /var/lib/apt/lists/*

RUN sed -i -e "s/upload_max_filesize\s*=\s*2M/upload_max_filesize = 100M/g" /etc/php/8.3/apache2/php.ini \
 && sed -i -e "s/post_max_size\s*=\s*8M/post_max_size = 100M/g" /etc/php/8.3/apache2/php.ini \
 && sed -i -e "s/max_execution_time\s*=\s*30/max_execution_time = 300/g" /etc/php/8.3/apache2/php.ini \
 && sed -i -e "s/memory_limit\s*=\s*128M/memory_limit = 1G/g" /etc/php/8.3/apache2/php.ini

RUN printf '<Directory /var/www/>\n\
\tOptions FollowSymLinks\n\
</Directory>\n'\
>> /etc/apache2/sites-enabled/000-default.conf

RUN sed -i -e "s/^Listen 80$/Listen 8080/" /etc/apache2/ports.conf \
 && sed -i -e "s/<VirtualHost \*:80>/<VirtualHost *:8080>/" /etc/apache2/sites-enabled/000-default.conf

ADD cronjob /etc/cron.daily/resourcespace

WORKDIR /var/www/html

RUN rm -f index.html \
 && svn co -q -r "${RS_REVISION}" "https://svn.resourcespace.com/svn/rs/releases/${RS_RELEASE}" . \
 && mkdir -p filestore \
 && chmod 777 filestore \
 && chmod -R 777 include/


# Copy custom entrypoint script
COPY entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

# Start both cron and Apache
CMD ["/entrypoint.sh"]
