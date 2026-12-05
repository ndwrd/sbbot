ARG image
# build stage: собираем sing-box с нужными тегами
FROM golang:1.26-alpine AS build
ARG SING_BOX_VERSION=v1.14.7
# "Built in by default" in the docs means "default in sing-box's own Makefile/
# release process" — a plain `go build -tags "..."` like this one gets NOTHING
# unless listed here explicitly. This is the exact list from their own
# release/DEFAULT_BUILD_TAGS_OTHERS (v1.14.7), plus with_v2ray_api for stats.
# Тег badlinkname обязателен вместе с -checklinkname=0 в ldflags (см. их
# release/LDFLAGS): без флага линкер Go 1.26 отвергает linkname на
# encoding/json.encoderCache в service/oomkiller.
ARG TAGS="with_gvisor,with_quic,with_dhcp,with_wireguard,with_utls,with_acme,with_clash_api,with_tailscale,with_ccm,with_ocm,with_cloudflared,with_usbip,with_openvpn,with_openconnect,badlinkname,tfogo_checklinkname0,with_v2ray_api"
# sing-box's go.mod can require a newer Go than this base image ships (v1.14.7
# needs >=1.26.0, the image has 1.26.x) — auto lets Go fetch that toolchain
# on demand instead of hard-failing with "go.mod requires go >= X".
ENV GOTOOLCHAIN=auto
# В некоторых сетях TLS-хендшейк к storage.googleapis.com (туда редиректит
# proxy.golang.org за zip-архивами модулей) по HTTP/2 отваливается по таймауту,
# а по HTTP/1.1 тот же файл качается. Касается только сборки образа.
ENV GODEBUG=http2client=0
# Кеш модулей/сборки Go вынесен из слоя: при обрыве скачивания (proxy.golang.org
# периодически отдаёт TLS timeout) повторная сборка продолжает с места обрыва,
# а не качает все модули заново.
RUN --mount=type=cache,target=/go/pkg/mod \
    --mount=type=cache,target=/root/.cache/go-build \
    apk add --no-cache git ca-certificates \
    && mkdir -p /out \
    && git clone --depth 1 --branch ${SING_BOX_VERSION} https://github.com/SagerNet/sing-box /sing-box \
    && cd /sing-box \
    && CGO_ENABLED=0 go build -trimpath \
        -tags "${TAGS}" \
        -ldflags "-s -w -checklinkname=0 -X 'github.com/sagernet/sing-box/constant.Version=${SING_BOX_VERSION}'" \
        -o /out/sing-box ./cmd/sing-box \
    && /out/sing-box version

# runtime stage: как у xray-контейнера — sshd для управления из PHP
FROM ${image}
ARG SING_BOX_VERSION=v1.14.7
# grpcurl — готовый gRPC-клиент (как curl, только для gRPC), нужен только чтобы
# спросить experimental.v2ray_api.StatsService у самого sing-box (тег with_v2ray_api).
# stats.proto тянем с ТОГО ЖЕ тега sing-box, что собран выше — иначе схема может
# разойтись с тем, что реально отдаёт бинарник.
ARG GRPCURL_VERSION=1.9.4
# sing-box переопределяет имя gRPC-сервиса в рантайме на v2ray.core.app.stats.command.StatsService
# (experimental/v2rayapi/stats.go: init() { StatsService_ServiceDesc.ServiceName = ... }) для
# совместимости с настоящим v2ray-клиентским API — исходный package в stats.proto этого не
# отражает, поэтому патчим его sed'ом ниже, иначе grpcurl стучится под именем, которого сервер не знает.
RUN apk add --no-cache openssh openssl jq curl ca-certificates tzdata \
    && mkdir -p /root/.ssh /var/run/sshd /etc/singbox \
    && chmod 700 /root/.ssh \
    && curl -fsSL "https://github.com/fullstorydev/grpcurl/releases/download/v${GRPCURL_VERSION}/grpcurl_${GRPCURL_VERSION}_linux_x86_64.tar.gz" -o /tmp/grpcurl.tar.gz \
    && tar -xzf /tmp/grpcurl.tar.gz -C /usr/bin grpcurl \
    && rm /tmp/grpcurl.tar.gz \
    && curl -fsSL "https://raw.githubusercontent.com/SagerNet/sing-box/${SING_BOX_VERSION}/experimental/v2rayapi/stats.proto" -o /etc/singbox/stats.proto \
    && sed -i 's/^package experimental\.v2rayapi;/package v2ray.core.app.stats.command;/' /etc/singbox/stats.proto
COPY --from=build /out/sing-box /usr/bin/sing-box
# Проверка на сборке: бинарник должен запускаться и содержать v2ray API —
# без него не работает сбор статистики через grpcurl (тег with_v2ray_api выше).
RUN sing-box version && sing-box version | grep -q 'with_v2ray_api' \
    || { echo "ОТСУТСТВУЕТ with_v2ray_api В СБОРКЕ sing-box"; exit 1; }
ENV ENV="/root/.ashrc"
