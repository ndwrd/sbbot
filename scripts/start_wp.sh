#!/bin/bash
set -e

cat /ssh/key.pub > /root/.ssh/authorized_keys
ssh-keygen -A
exec /usr/sbin/sshd -D -e "$@" &

WGCF_DIR="/etc/warp"
WGCF_CONF="$WGCF_DIR/wgcf-profile.conf"
WGCF_V4="$WGCF_DIR/wgcf-profile-v4.conf"
WGCF_TOML="$WGCF_DIR/wgcf-account.toml"
SOCKS_PORT="${SOCKS_PORT:-1080}"
WARP_TRACE="https://1.1.1.1/cdn-cgi/trace"
# Держим NAT-сессию к Cloudflare открытой: без keepalive туннель «засыпает»
# за NAT-таймаутом, и первые пакеты после паузы теряются до нового handshake.
WARP_KEEPALIVE="${WARP_KEEPALIVE:-25}"
# Запасные эндпоинты Cloudflare на случай, если текущий заблокирован/не отвечает.
# Основной берётся из профиля wgcf и пробуется первым.
WARP_FALLBACKS="${WARP_FALLBACKS:-162.159.192.1:2408 162.159.195.1:2408 188.114.96.1:2408}"

WARP_LICENSE_KEY=$(cat /config/pac.json | jq -r '.warp // empty')
# Вручную выключенный WARP (флаг warpoff из старых бэкапов / offWarp()):
# контейнер не поднимает туннель и сразу выходит. Без этой проверки
# выключенный WARP включался бы обратно при каждом `make r`.
if [ "$(cat /config/pac.json | jq -r '.warpoff // empty')" = "1" ]; then
    echo "[warp] disabled in pac.json (warpoff), not starting"
    exit 0
fi

mkdir -p "$WGCF_DIR"
cd "$WGCF_DIR"

# license_key из wgcf-account.toml (пусто, если ключа нет)
license_in_account() {
    sed -n 's/^license_key[[:space:]]*=[[:space:]]*"\{0,1\}\([^"]*\)"\{0,1\}[[:space:]]*$/\1/p' "$WGCF_TOML" 2>/dev/null | head -1
}

if [ ! -f "$WGCF_CONF" ]; then
    echo "[warp] Registering WARP account..."
    # старый account без профиля не переиспользуем: иначе register падает на уже существующем аккаунте
    rm -f "$WGCF_TOML"
    wgcf register --accept-tos
    if [ -n "$WARP_LICENSE_KEY" ]; then
        echo "[warp] Applying license key..."
        if grep -q '^license_key' "$WGCF_TOML"; then
            sed -i "s/^license_key.*/license_key = \"$WARP_LICENSE_KEY\"/" "$WGCF_TOML"
        fi
        wgcf update || echo "[warp] WARNING: wgcf update failed"
    fi
    echo "[warp] Generating WireGuard profile..."
    wgcf generate -k "$WARP_KEEPALIVE"
else
    # Ключ WARP+ мог появиться уже после регистрации (меню в боте убрано,
    # ключ задаётся на сервере). Применяем его при старте, если он отличается
    # от того, что лежит в аккаунте, — иначе новый ключ не заработал бы
    # никогда: раньше блок выполнялся только при первой регистрации.
    current="$(license_in_account)"
    if [ "$WARP_LICENSE_KEY" != "$current" ]; then
        if [ -z "$WARP_LICENSE_KEY" ]; then
            # Снять WARP+ у уже зарегистрированного аккаунта Cloudflare нечем:
            # wgcf обновляет аккаунт только с ключом. Оставляем аккаунт как есть
            # и пишем об этом в лог — иначе пустой ключ молча «не применялся» бы.
            echo "[warp] NOTE: license key removed in pac.json, account keeps its current key"
        else
            echo "[warp] License key changed, updating account..."
            sed -i "s|^license_key.*|license_key = \"$WARP_LICENSE_KEY\"|" "$WGCF_TOML"
            if wgcf update; then
                echo "[warp] Regenerating profile after license change..."
                wgcf generate -k "$WARP_KEEPALIVE"
            else
                echo "[warp] WARNING: wgcf update failed, keeping the existing profile"
            fi
        fi
    fi
fi

# WARP работаем ТОЛЬКО по IPv4: IPv6 в туннеле на большинстве VPS недоступен
# (пакеты уходят в никуда, а Go/curl по умолчанию выбирают AAAA и висят до
# таймаута). IPv4 полностью покрывает задачи, а IPv6-маршрут только вредит.
# Вернуть IPv6: убрать фильтрацию ниже.
v4_profile() {
    (umask 077; grep -v -e '^Address[[:space:]]*=.*:' -e '^AllowedIPs[[:space:]]*=.*::' "$WGCF_CONF" > "$WGCF_V4") || true
}

# wg-quick в контейнере не может управлять /etc/resolv.conf: Docker монтирует
# его сам, resolvconf падает с "signature mismatch", и wg-quick откатывает
# интерфейс. Поэтому выкидываем DNS из профиля — microsocks/socks5 DNS на
# интерфейсе не нужен.
echo "[warp] Stripping DNS from profile..."
sed -i '/^DNS.*=/d' "$WGCF_CONF"

# wgcf сам не добавляет keepalive, если профиль сгенерирован без -k
# (например, старым скриптом) — дописываем в секцию [Peer].
if ! grep -q '^PersistentKeepalive' "$WGCF_CONF"; then
    sed -i "/^\[Peer\]/a PersistentKeepalive = $WARP_KEEPALIVE" "$WGCF_CONF"
fi
v4_profile

# контрольная проба: без DNS и без AAAA, жёсткие таймауты
fetch_trace() {
    if command -v curl >/dev/null 2>&1; then
        curl -4 -s --connect-timeout 4 --max-time 8 "$WARP_TRACE"
    else
        wget -q -O - -T 8 "$WARP_TRACE"
    fi
}

probe_egress() {
    trace=$(fetch_trace || true)
    printf '%s' "$trace" | grep -Eq 'warp=(on|plus)'
}

set_endpoint() {
    sed -i "s|^Endpoint[[:space:]]*=.*|Endpoint = $1|" "$WGCF_V4"
}

# Перебираем эндпоинты: основной из профиля, затем запасные. Успех — только
# когда проба подтвердила реальный выход через WARP.
rotate_and_up() {
    for ep in $ENDPOINTS; do
        wg-quick down "$WGCF_V4" >/dev/null 2>&1 || true
        set_endpoint "$ep"
        if ! timeout 25 wg-quick up "$WGCF_V4" >/tmp/wgup.log 2>&1; then
            echo "[warp] wg-quick up failed for $ep: $(tail -n1 /tmp/wgup.log 2>/dev/null)"
            continue
        fi
        if probe_egress; then
            echo "[warp] IPv4 egress OK via $ep: $(printf '%s' "$trace" | grep -E '^(ip|loc)=' | tr '\n' ' ')"
            CURRENT_EP="$ep"
            return 0
        fi
        echo "[warp] no egress via $ep"
    done
    return 1
}

BASE_EP=$(sed -n 's/^Endpoint[[:space:]]*=[[:space:]]*//p' "$WGCF_V4" | head -1)
ENDPOINTS="$BASE_EP $WARP_FALLBACKS"

# снимаем возможный интерфейс от прошлого запуска (имя = basename конфига)
wg-quick down "$WGCF_CONF" >/dev/null 2>&1 || true
wg-quick down "$WGCF_V4" >/dev/null 2>&1 || true

# Слушаем только свой адрес в docker-сети: порт наружу не публикуется, но
# внутри сети socks с WARP-выходом не должен быть доступен всем контейнерам.
# (Ограничение по IP через -w без -u/-P в microsocks не работает: без учётной
# записи whitelist игнорируется, метод NO_AUTH выдаётся любому клиенту.)
SOCKS_LISTEN="${SOCKS_LISTEN:-10.10.0.13}"
SOCK_PID=""

start_socks() {
    [ -n "$SOCK_PID" ] && return 0
    echo "[warp] Starting microsocks on $SOCKS_LISTEN:$SOCKS_PORT..."
    microsocks -i "$SOCKS_LISTEN" -p "$SOCKS_PORT" &
    SOCK_PID=$!
}

# Останавливаем socks ПЕРЕД тем, как трогать маршруты. Иначе в момент, когда
# интерфейс снят, а микроsocks ещё жив, запросы пошли бы напрямую с IP сервера
# — то есть в обход WARP (утечка). Это главная причина fail-closed.
stop_socks() {
    if [ -n "$SOCK_PID" ]; then
        kill "$SOCK_PID" 2>/dev/null || true
        wait "$SOCK_PID" 2>/dev/null || true
        SOCK_PID=""
    fi
}

# Не стартуем microsocks, пока туннель реально не работает.
if ! rotate_and_up; then
    echo "[warp] WARNING: no working WARP endpoint yet, retrying (socks stays off)"
    while ! rotate_and_up; do
        sleep 60
    done
fi
start_socks

# Дальше — супервизор. При потере выхода socks гасится до переподнятия
# туннеля; если туннель поднять не удалось, socks остаётся выключенным и
# повтор через минуту. Так трафик никогда не уходит напрямую.
while true; do
    sleep 60
    if [ -n "$SOCK_PID" ] && ! kill -0 "$SOCK_PID" 2>/dev/null; then
        SOCK_PID=""
    fi
    if probe_egress; then
        start_socks
        continue
    fi
    echo "[warp] egress lost, stopping socks and re-establishing the tunnel"
    stop_socks
    if rotate_and_up; then
        start_socks
    else
        echo "[warp] WARNING: still no egress (socks stays off)"
    fi
done
