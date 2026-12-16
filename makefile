-include .env
export

IP := $(or $(IP),$(shell hostname -I | awk '{print $$1}'))
# Метка стека для контейнеров (com.sbbot.version). Источник — файл version, а
# не `git describe --tags`: без тега на релиз describe даёт «1.6.3-18-gc6329bb»,
# и метка врала, пока тег не поставят. Формат файла — «15.12.2026 v1.6.6» в
# первой строке, берём v-номер без префикса.
VER := $(or $(VER),$(shell awk 'NR==1{for(i=1;i<=NF;i++) if($$i ~ /^v[0-9]/){sub(/^v/,"",$$i); print $$i; exit}}' version 2>/dev/null))

b:
	docker compose build
preup:
	bash ./update/update.sh &
start: # запуск контейнеров
	touch ./override.env ./docker-compose.override.yml ./config/location.conf ./config/override.conf ./config/deny ./config/pac.json
	mkdir -p ./config/sing-box && [ -f ./config/sing-box/config.json ] || cp ./config/sing-server.json ./config/sing-box/config.json
	# Каталог аккаунта WARP — на хосте, не в docker-томе: профиль должен
	# переживать make r/reset/dv. В .gitignore, иначе git clean -fd снёс бы.
	mkdir -p ./config/warp && chmod 700 ./config/warp
	[ -f ./config/nginx.conf ] || cp ./config/nginx_default.conf ./config/nginx.conf
	[ -f ./config/upstream.conf ] || cp ./config/upstream_default.conf ./config/upstream.conf
	IP=$(IP) VER=$(VER) docker compose --env-file ./.env --env-file ./override.env up -d --force-recreate
u: preup start
d: # остановка контейнеров
	-kill -9 $(shell cat ./update/update_pid) > /dev/null
	docker compose down --remove-orphans
dv: # остановка контейнеров
	docker compose down -v
r: d u
ps: # список контейнеров
	docker compose ps
l: # логи из контейнеров
	docker compose logs
php: # консоль сервиса
	docker compose exec php /bin/sh
ng: # консоль сервиса
	docker compose exec ng /bin/sh
up: # консоль сервиса
	docker compose exec up /bin/sh
tg: # логи MTProto (в образе Telemt нет shell)
	docker compose logs --tail 100 -f tg
dnstt: # консоль сервиса
	docker compose exec dnstt /bin/sh
sbx: # консоль сервиса
	docker compose exec sbx /bin/sh
service: # консоль сервиса
	docker compose exec service /bin/sh
delete:
	make d
	docker system prune -f -a
	docker volume prune -f -a
	rm -rf /root/sbbot
push:
	docker compose push
s:
	git status -su
c: # discard local runtime edits to tracked config/ files before a git pull
	git checkout -- config/
reset:
	make d
	git reset --hard
	git clean -fd
	make u
backup:
	docker compose exec php php backup.php > backup.json
restore: # восстановление из backup.json (make restore FILE=путь/к/backup.json)
	@test -f "$(or $(FILE),backup.json)" || (echo "file not found: $(or $(FILE),backup.json)" && exit 1)
	docker compose exec -T php php restore.php < "$(or $(FILE),backup.json)"
restore-check: # проверка файла бэкапа без восстановления
	@test -f "$(or $(FILE),backup.json)" || (echo "file not found: $(or $(FILE),backup.json)" && exit 1)
	docker compose exec -T php php restore.php --check < "$(or $(FILE),backup.json)"
mtproto:
	docker compose exec php php mtproto.php
warp: # диагностика серверного WARP: проба через warp-probe, endpoint, регистрация
	docker compose exec -T php php console.php warp
warp-key: # ключ WARP+ для серверного туннеля: make warp-key KEY=xxx (пусто — снять)
	docker compose exec -T php php console.php warpKey "$(KEY)"
warp-client: # готовый клиентский wireguard-outbound с detour: make warp-client DETOUR=тег
	docker compose exec -T php php console.php warpClientOutbound "$(DETOUR)"
warp-reset: # удалить аккаунт WARP и зарегистрироваться заново (единственный путь)
	rm -rf ./config/warp
	docker compose exec -T php php console.php warpReset
cron: # установка задачи в cron для автозапуска при перезагрузке
	@(crontab -l 2>/dev/null | grep -v "cd /root/sbbot && make r"; echo "@reboot until docker info >/dev/null 2>&1; do sleep 2; done; cd /root/sbbot && make r") | crontab -
uncron: # удаление задачи из cron
	@crontab -l 2>/dev/null | grep -v "cd /root/sbbot && make r" | crontab -