ARG image
# Upstream (www.bamsoftware.com/git/dnstt.git) отдаётся по dumb HTTP и сейчас
# клонируется нестабильно: в репозитории отсутствуют объекты старых тегов, и
# полный clone падает на них (а по одному объекту в запросе — идёт минутами).
# Берём тот же код по коммиту официального релиза v1.20260501.0 из GitHub-зеркала:
# хеш коммита гарантирует идентичное дерево. В этом релизе go.mod перенесён в
# корень (раньше лежал в dnstt-server/), поэтому собираем ./dnstt-server из корня.
ARG DNSTT_COMMIT=0c5c52a57d899c05428c116898941761a2ed83c2
FROM golang:1.26-alpine AS go
# ARG, объявленный до FROM, доступен только в самих FROM — внутри стадии его
# нужно объявить заново, иначе ${DNSTT_COMMIT} в URL пустой.
ARG DNSTT_COMMIT
RUN apk add --no-cache curl tar ca-certificates \
    && curl -fsSL "https://github.com/Mygod/dnstt/archive/${DNSTT_COMMIT}.tar.gz" -o /tmp/dnstt.tar.gz \
    && mkdir -p /go/dnstt \
    && tar -xzf /tmp/dnstt.tar.gz -C /go/dnstt --strip-components=1 \
    && cd /go/dnstt \
    && CGO_ENABLED=0 go build -ldflags="-s -w" -trimpath -o /out/dnstt-server ./dnstt-server \
    && rm -rf /tmp/dnstt.tar.gz
FROM $image
COPY --from=go /out/dnstt-server /usr/local/bin/
RUN apk add --no-cache openssh \
    && mkdir -p /root/.ssh
ENV ENV="/root/.ashrc"