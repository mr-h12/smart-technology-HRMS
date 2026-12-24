# The server's two images, built from the repo root (deploy/hrms.sh builds docker/php as hrms-php first):
#   app: the code and its packages, no dev tools, run as www-data. web: nginx with the built frontend.
FROM hrms-php AS app
# HRMS_SERVER_VERSION: this image asks for a licence (backend/config/licence.php)
ENV HOME=/tmp COMPOSER_HOME=/tmp/composer HRMS_SERVER_VERSION=true
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress --prefer-dist
COPY backend/ ./
RUN set -eux; \
    mkdir -p bootstrap/cache storage/app/private storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs; \
    composer dump-autoload --no-dev --optimize --no-interaction; \
    # Whoever downloaded the code may have an umask that closes it to others, and the app runs as www-data.
    find . /usr/local/etc/php-fpm.d -path ./vendor -prune -o \( -type d ! -perm -0555 -o -type f ! -perm -0444 \) -exec chmod a+rX {} +; \
    chown -R www-data:www-data storage bootstrap/cache; \
    rm -rf /tmp/composer
COPY --chmod=0644 deploy/php.ini /usr/local/etc/php/conf.d/zzz-server.ini
COPY --chmod=0644 deploy/php-fpm.conf /usr/local/etc/php-fpm.d/zzzz-server.conf
COPY --chmod=0755 deploy/entrypoint.sh /usr/local/bin/hrms-entrypoint
USER www-data
ENTRYPOINT ["hrms-entrypoint"]
CMD ["php-fpm"]

FROM node:22-bookworm-slim AS frontend
WORKDIR /src
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
# index.html has one inline script (theme and language before the first paint): the policy allows it by its hash.
RUN npm run build && chmod -R a+rX dist && node -e "\
  const s=[...require('fs').readFileSync('dist/index.html','utf8').matchAll(/<script>([\s\S]*?)<\/script>/g)];\
  if(s.length!==1)throw new Error('expected one inline script, found '+s.length);\
  require('fs').writeFileSync('/csp-hash','sha256-'+require('crypto').createHash('sha256').update(s[0][1]).digest('base64'))"

FROM nginx:1.30-alpine AS web
COPY deploy/nginx/server.conf /etc/nginx/conf.d/default.conf
COPY deploy/nginx/headers.conf deploy/nginx/php.conf /etc/nginx/snippets/
COPY --from=frontend /csp-hash /tmp/csp-hash
RUN sed -i "s|__INLINE_SCRIPT__|$(cat /tmp/csp-hash)|" /etc/nginx/snippets/headers.conf && rm /tmp/csp-hash
COPY --from=frontend /src/dist /srv/web
