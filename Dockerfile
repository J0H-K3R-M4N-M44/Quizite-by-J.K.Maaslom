# Multi-stage PHP 8.3 Apache Dockerfile for GitHub auto-deploy (Railway / Render / Fly.io).
# Stage 1 runs Quizite's own Deployment Manager to assemble the strict php-host allowlist.
FROM php:8.3-cli AS builder

WORKDIR /src
COPY . /src/
RUN php tools/deploy-manager.php build php-host

# Stage 2 serves ONLY the clean allowlisted php-host bundle (no docs, tools, or static-engine).
FROM php:8.3-apache

RUN docker-php-ext-install pdo_mysql \
    && a2enmod rewrite headers

RUN { \
      echo "display_errors = Off"; \
      echo "log_errors = On"; \
      echo "expose_php = Off"; \
      echo "session.cookie_httponly = 1"; \
      echo "session.cookie_samesite = Lax"; \
    } > /usr/local/etc/php/conf.d/quizite.ini

RUN { \
      echo "<Directory /var/www/html>"; \
      echo "    Options -Indexes +FollowSymLinks"; \
      echo "    AllowOverride All"; \
      echo "    Require all granted"; \
      echo "</Directory>"; \
      echo "<DirectoryMatch \"^/var/www/html/(api/(data|includes|sql)|data|docs|deploy|tools)(/|$)\">"; \
      echo "    Require all denied"; \
      echo "</DirectoryMatch>"; \
    } > /etc/apache2/conf-available/quizite-security.conf \
    && a2enconf quizite-security

ENV PORT=8080 \
    QUIZITE_DATA_DIR=/var/lib/quizite-data \
    QUIZITE_DB_ENABLED=0

RUN mkdir -p /var/lib/quizite-data \
    && chown -R www-data:www-data /var/lib/quizite-data

WORKDIR /var/www/html
COPY --from=builder /src/dist/php-host/ /var/www/html/
COPY --from=builder /src/dist/php-host/entrypoint.sh /usr/local/bin/quizite-entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/quizite-entrypoint.sh \
    && chmod +x /usr/local/bin/quizite-entrypoint.sh \
    && rm -f /var/www/html/Dockerfile /var/www/html/entrypoint.sh /var/www/html/.dockerignore /var/www/html/deploy-manifest.json

EXPOSE 8080
ENTRYPOINT ["/usr/local/bin/quizite-entrypoint.sh"]
