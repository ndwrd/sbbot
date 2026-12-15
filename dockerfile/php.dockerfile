ARG image
ARG SING_BOX_VERSION=v1.14.7

# ── сборка: только бинарник для `sing-box rule-set compile` ──────────────────
# В php-контейнере sing-box нужен только для createSrs() (см. BotSingboxTrait),
# поэтому собираем минимальную версию без тегов with_*: полный релиз тянет
# ~33 МБ сжатого, минимальный бинарник — ~13 МБ. Версию держим той же, что
# у sbx, чтобы формат скомпилированных .srs совпадал с нодами.
FROM golang:1.26-alpine AS singbox
ARG SING_BOX_VERSION
ENV GOTOOLCHAIN=auto
ENV GODEBUG=http2client=0
RUN apk add --no-cache git ca-certificates \
    && git clone --depth 1 --branch ${SING_BOX_VERSION} https://github.com/SagerNet/sing-box /sing-box \
    && cd /sing-box \
    && CGO_ENABLED=0 go build -trimpath \
        -ldflags "-s -w -X 'github.com/sagernet/sing-box/constant.Version=${SING_BOX_VERSION}'" \
        -o /out/sing-box ./cmd/sing-box \
    && /out/sing-box version

FROM $image
# Пакет phpXX кладёт только /usr/bin/phpXX. Симлинк /usr/bin/php даёт лишь одна
# версия в каждом релизе Alpine — "дефолтная". Без симлинка ниже контейнер
# падает с кодом 127 на `php init.php` в start_php.sh — а голый php зовётся ещё
# и из start_service.sh, makefile и nodeConsole() на нодах.
# Проверка, что всё на месте, — отдельным RUN в конце файла.
RUN apk add --no-cache --update php85 \
    php85-mbstring \
    php85-session \
    php85-curl \
    php85-openssl \
    php85-intl \
    php85-pecl-ssh2 \
    php85-pecl-yaml \
    php85-fpm \
    xxd \
    certbot \
    libqrencode-tools \
    openssh \
    openssl \
    git \
    jq \
    curl \
    && ln -sf /usr/bin/php85 /usr/bin/php \
    && mkdir /root/.ssh

# wgcf — регистрация аккаунта Cloudflare WARP и генерация профиля. Раньше жил
# в отдельном контейнере wp вместе с wg-quick и microsocks; после перехода на
# wireguard endpoint в sing-box от них ничего не нужно — сама регистрация
# осталась. Версия зафиксирована: wgcf ходит в неофициальный API Cloudflare с
# uTLS-отпечатком Android-приложения, и обновление может его сломать.
# --version у wgcf нет — проверяем, что бинарник запускается и печатает справку.
ARG WGCF_VERSION=2.3.1
RUN wget -q -O /usr/bin/wgcf \
        "https://github.com/ViRb3/wgcf/releases/download/v${WGCF_VERSION}/wgcf_${WGCF_VERSION}_linux_amd64" \
    && chmod +x /usr/bin/wgcf \
    && wgcf --help > /dev/null

COPY --from=singbox /out/sing-box /usr/bin/sing-box

# Проверка на сборке, а не на сервере. Так уже ловились: php без симлинка
# /usr/bin/php (контейнер падал с 127) и qrencode не в том пакете (QR-коды
# молча переставали генерироваться). Всё это видно здесь, а не на сервере.
# Конфиг php-fpm кладём в образ, чтобы CI проверял именно его синтаксис
# (php-fpm85 -t ниже). В compose он перекрывается bind-mount'ом того же файла.
# /app и /logs нужны на время проверки: chdir и пути логов должны существовать.
COPY config/php-fpm.conf /etc/php85/php-fpm.conf
RUN set -e; \
    mkdir -p /app /logs; \
    for b in php php-fpm85 qrencode certbot xxd openssl git ssh-keygen sing-box wgcf curl jq; do \
        p=$(command -v "$b") && [ -x "$p" ] || { echo "ОТСУТСТВУЕТ ИЛИ НЕИСПОЛНЯЕМЫЙ БИНАРНИК: $b"; exit 1; }; \
    done; \
    [ -x /usr/sbin/sshd ] || { echo "ОТСУТСТВУЕТ sshd (нужен контейнеру service)"; exit 1; }; \
    for e in ssh2 yaml intl mbstring curl openssl session Zend\ OPcache; do \
        php -m | grep -qix "$e" || { echo "ОТСУТСТВУЕТ РАСШИРЕНИЕ PHP: $e"; exit 1; }; \
    done; \
    sing-box version; \
    printf '%s' '{"version":5,"rules":[{"domain_suffix":["example.com"]}]}' > /tmp/ruleset.json; \
    sing-box rule-set compile /tmp/ruleset.json; \
    rm -f /tmp/ruleset.json /tmp/ruleset.srs; \
    php-fpm85 -t; \
    php -v; \
    echo "проверка образа пройдена"
