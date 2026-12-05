ARG image
FROM $image
# Пакет phpXX кладёт только /usr/bin/phpXX. Симлинк /usr/bin/php даёт лишь одна
# версия в каждом релизе Alpine — "дефолтная". Без симлинка ниже контейнер
# падает с кодом 127 на `php init.php` в start_php.sh — а голый php зовётся ещё
# и из start_service.sh, makefile и nodeConsole() на нодах.
# Проверка, что всё на месте, — отдельным RUN в конце файла.
# mihomo после gunzip получает 0644, поэтому бит выполнения ставим явно:
# command -v находил файл, а запуск падал с Permission denied.
RUN apk add --no-cache --update php85 \
    php85-mbstring \
    php85-session \
    php85-phar \
    php85-zip \
    php85-curl \
    php85-openssl \
    php85-iconv \
    php85-intl \
    php85-pecl-ssh2 \
    php85-pecl-yaml \
    php85-fpm \
    xxd \
    certbot \
    libqrencode-tools \
    openssh \
    openssl \
    curl \
    git \
    && ln -sf /usr/bin/php85 /usr/bin/php \
    && mkdir /root/.ssh \
    && wget https://github.com/ameshkov/dnslookup/releases/download/v1.12.0/dnslookup-linux-amd64-v1.12.0.tar.gz \
    && tar -xf dnslookup-linux-amd64-v1.12.0.tar.gz \
    && mv linux-amd64/dnslookup /usr/bin \
    && rm dnslookup-linux-amd64-v1.12.0.tar.gz \
    && rm -rf /linux-amd64 \
    && wget https://github.com/SagerNet/sing-box/releases/download/v1.14.7/sing-box-1.14.7-linux-amd64-musl.tar.gz \
    && tar -xf sing-box-1.14.7-linux-amd64-musl.tar.gz \
    && mv sing-box-1.14.7-linux-amd64-musl/sing-box /usr/bin \
    && rm sing-box-1.14.7-linux-amd64-musl.tar.gz \
    && rm -rf /sing-box-1.14.7-linux-amd64-musl \
    && wget https://github.com/MetaCubeX/mihomo/releases/download/v1.19.34/mihomo-linux-amd64-v1.19.34.gz \
    && gunzip mihomo-linux-amd64-v1.19.34.gz \
    && mv mihomo-linux-amd64-v1.19.34 /usr/bin/mihomo \
    && chmod +x /usr/bin/mihomo

# Проверка на сборке, а не на сервере. Так уже ловились: php без симлинка
# /usr/bin/php (контейнер падал с 127), qrencode не в том пакете (QR-коды молча
# переставали генерироваться) и mihomo без бита выполнения (файл есть, запуск
# падает с Permission denied). Всё это видно здесь, а не на сервере.
# Конфиг php-fpm кладём в образ, чтобы CI проверял именно его синтаксис
# (php-fpm85 -t ниже). В compose он перекрывается bind-mount'ом того же файла.
# /app и /logs нужны на время проверки: chdir и пути логов должны существовать.
COPY config/php-fpm.conf /etc/php85/php-fpm.conf
RUN set -e; \
    mkdir -p /app /logs; \
    for b in php php-fpm85 qrencode certbot xxd openssl curl git ssh-keygen dnslookup sing-box mihomo; do \
        p=$(command -v "$b") && [ -x "$p" ] || { echo "ОТСУТСТВУЕТ ИЛИ НЕИСПОЛНЯЕМЫЙ БИНАРНИК: $b"; exit 1; }; \
    done; \
    for e in ssh2 yaml intl mbstring curl openssl session iconv phar zip Zend\ OPcache; do \
        php -m | grep -qix "$e" || { echo "ОТСУТСТВУЕТ РАСШИРЕНИЕ PHP: $e"; exit 1; }; \
    done; \
    php-fpm85 -t; \
    php -v; \
    echo "проверка образа пройдена"
