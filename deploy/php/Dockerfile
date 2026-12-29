FROM php:8.3-apache

# Install MySQL PDO driver (pdo_sqlite, mbstring, json, session are bundled in php:8.3-apache)
RUN docker-php-ext-install pdo_mysql \
    && a2enmod rewrite headers

# Harden PHP runtime for JSON API safety and session cookie flags
RUN { \
      echo "display_errors = Off"; \
      echo "log_errors = On"; \
      echo "expose_php = Off"; \
      echo "session.cookie_httponly = 1"; \
      echo "session.cookie_samesite = Lax"; \
    } > /usr/local/etc/php/conf.d/quizite.ini

# Enforce Apache AllowOverride and block private internal directories even if .htaccess is bypassed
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

# Writable private runtime data directory outside public web root (S24)
ENV PORT=8080 \
    QUIZITE_DATA_DIR=/var/lib/quizite-data \
    QUIZITE_DB_ENABLED=0

RUN mkdir -p /var/lib/quizite-data \
    && chown -R www-data:www-data /var/lib/quizite-data

WORKDIR /var/www/html
COPY . /var/www/html/
COPY entrypoint.sh /usr/local/bin/quizite-entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/quizite-entrypoint.sh \
    && chmod +x /usr/local/bin/quizite-entrypoint.sh \
    && rm -f /var/www/html/Dockerfile /var/www/html/entrypoint.sh /var/www/html/.dockerignore /var/www/html/deploy-manifest.json

EXPOSE 8080
ENTRYPOINT ["/usr/local/bin/quizite-entrypoint.sh"]
