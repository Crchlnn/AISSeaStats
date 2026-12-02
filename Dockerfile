# AISSeaStats — web application image (lighttpd + PHP-FPM).
# The same image runs the background worker (command: worker).
FROM php:8.3-fpm-alpine

# PHP extensions: pdo_mysql, opcache and pcntl (1.2.1: the worker hears "docker stop" and says "offline" over MQTT
# before leaving) are compiled here (the official image installs gcc for this step and
# removes it at the end of the same step: it is not left in the image); mbstring, json and zlib come with the
# official image. The build stops if one of them is missing.

RUN apk add --no-cache lighttpd tzdata \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql opcache pcntl \
 && rm -rf /tmp/pear \
 && php -r 'foreach (["mbstring", "pdo_mysql", "json", "zlib", "Zend OPcache", "pcntl"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "missing PHP extension: $e\n"); exit(1); } }'

COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zzz-aisseastats.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-aisseastats.ini

WORKDIR /app
COPY bin ./bin
COPY lang ./lang
COPY public ./public
COPY sql ./sql
COPY src ./src
COPY docker ./docker
COPY LICENSE README.md ./

# Debug capture files: written by PHP-FPM (www-data); a new named volume copies this ownership.
RUN mkdir -p /data/debug && chown www-data:www-data /data/debug

# 1.3.0: the public port (statistics page only) always listens inside the container; it is reachable from the
# host only when docker-compose.public.yml publishes it. Set to an empty value to turn it off.
ENV AISSEASTATS_PUBLIC_LISTEN=8081

RUN chmod 755 /app/docker/entrypoint.sh \
 && lighttpd -tt -f /app/docker/lighttpd.conf \
 && lighttpd -p -f /app/docker/lighttpd.conf | grep -q ':8081'

EXPOSE 8080 8081
HEALTHCHECK --interval=30s --timeout=5s --start-period=40s --retries=3 \
  CMD wget -q -O /dev/null http://127.0.0.1:8080/health.php || exit 1

ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["web"]
