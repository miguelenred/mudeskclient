# MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
# An image to try MuDeskClient with one command: Apache and PHP 8.6 with HTTPS (the certificate mounted in /etc/mudesk/tls,
# or a self-signed one made at the first start), only public/ served, the data in the volume /var/www/mudesk/data; pcntl
# for the WebSocket service (tools/ws-server.php), which then makes each session a copy of itself, its code shared.
#   docker run -d --name mudesk --stop-timeout 45 -p 8443:443 -v mudesk-data:/var/www/mudesk/data ghcr.io/miguelenred/mudeskclient
# then open https://localhost:8443 and type the setup code: docker exec mudesk cat /var/www/mudesk/data/setup-code.php
# (the base by its digest, not only its tag: the image built is the one checked; .github/dependabot.yml proposes each new one)
# (an index of every platform: the same line builds the image for amd64 and for arm64, see .github/workflows/docker.yml)
FROM php:8.6-apache@sha256:17e914da4f48db2a395f3a9e69206cd311b2d8dfdebc802477a31a69a246ecff

# (OPcache is built into PHP since 8.5, on by default: nothing to enable. Enabling it, as with PHP 8.4, stopped the build)
RUN docker-php-ext-install pcntl \
 && a2enmod ssl headers setenvif mime proxy proxy_http proxy_wstunnel \
 && a2dissite 000-default \
 && sed -i 's/^Listen 80$//' /etc/apache2/ports.conf \
 && mkdir -p /etc/mudesk/tls \
 && find / -xdev -type f -perm /6000 -exec chmod a-s {} +   # (no program that gains privileges: nothing here needs one)
COPY docker/apache.conf /etc/apache2/sites-available/mudesk.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/mudesk.ini
COPY docker/entrypoint.sh /usr/local/bin/mudesk-entrypoint
COPY docker/workers.sh /usr/local/bin/mudesk-workers
COPY . /var/www/mudesk
RUN a2ensite mudesk \
 && chmod 755 /usr/local/bin/mudesk-entrypoint /usr/local/bin/mudesk-workers \
 && rm -rf /var/www/mudesk/docker /var/www/mudesk/Dockerfile /var/www/mudesk/.dockerignore \
 && chown -R www-data:www-data /var/www/mudesk/data   # only the data is the web server's to write (not the code)

VOLUME /var/www/mudesk/data /etc/mudesk/tls
EXPOSE 443
# its health, for `docker ps` and orchestrators: health.php asked over HTTPS from inside (200 while the gateway works; 503
# when its data folder cannot be written or its users or settings read). With a list of allowed clients, list 127.0.0.1.
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD php -r '$c = stream_context_create(["ssl" => ["verify_peer" => false, "verify_peer_name" => false], "http" => ["timeout" => 4]]); exit(@file_get_contents("https://127.0.0.1/health.php", false, $c) === false ? 1 : 0);'
ENTRYPOINT ["mudesk-entrypoint"]
CMD ["apache2-foreground"]
# stopped with TERM, which the entrypoint takes: the WebSocket service first, its sessions ended in order (audited, their
# files removed), then Apache. Before, the base image's SIGWINCH went to Apache alone, and the service's sessions were
# ended with the container, with no end audited (give it 45 s: compose.yaml's stop_grace_period, the chart's pod)
STOPSIGNAL SIGTERM
