<?php

trait BotWarpTrait
{
public function warpPlus()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter key",
            $this->input['message_id'],
            reply: 'enter key',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'addWarpPlus',
            'args'           => [],
        ];
    }

public function addWarpPlus($key)
    {
        // Меню WARP из бота убрано, но старые сообщения с кнопкой «set key»
        // могут остаться в чате — поэтому вход сохранён. Всю работу с профилем
        // теперь делает start_wp.sh при перезапуске контейнера (единый путь
        // для консоли и старых кнопок), здесь только запись ключа и рестарт.
        $chat = $this->input['chat'];
        $key  = trim((string) $key);
        if ($key !== '' && !preg_match('~^[A-Za-z0-9+/=_-]{10,64}$~', $key)) {
            $this->send($chat, 'wrong key');
            sleep(2);
            $this->warp();
            return;
        }
        $this->warpKey($key);
        $this->send($chat, $key === '' ? 'warp+ key removed, wp restarted' : 'warp+ key applied, wp restarted');
        sleep(5);
        $this->warp();
    }

public function warpStatus()
    {
        // Проба идёт внутри wp: трафик оттуда уже заворачивается в туннель
        // (policy routing от wg-quick), поэтому именно она отражает реальный
        // выход. Раньше запрос шёл из sbx через socks5://wp:1080 — это
        // зависело от второго контейнера, его DNS и живого sbx, хотя проверять
        // нужно только wp.
        //
        // Если контейнер не запущен, ssh() ждал бы 5 с на недоступный порт —
        // поэтому сначала дешёвая проверка состояния через docker API.
        $state = $this->containerState('wp');
        if (empty($state['running']) || ($state['health'] ?? null) === 'unhealthy') {
            return 'off';
        }
        // curl в образе wp нет, есть busybox wget; IP-литерал — без DNS,
        // чтобы проверка не зависела от resolver'а самого контейнера.
        $st = $this->ssh('timeout 8 wget -q -O - -T 6 https://1.1.1.1/cdn-cgi/trace', 'wp');
        preg_match('~warp=(\w+)~', (string) $st, $m);
        return trim($m[1] ?? '') ?: 'off';
    }

// Warp для блока статуса. Проверка дорогая (см. warpStatus()), поэтому раз в
// минуту, а не на каждом проходе cron (раз в 10 с), и красный — только после
// двух неудач подряд: одна медленная попытка статус не меняет. Состояние между
// проходами — в том же menu_status.json, так что переживает и перезапуск cron.
// Рабочими считаются и on, и plus (WARP+).
public function warpMenuStatus()
    {
        $prev = json_decode(@file_get_contents('/config/menu_status.json') ?: '', true) ?: [];
        if (isset($prev['warp']) && time() - (int) ($prev['warpTime'] ?? 0) < 60) {
            return array_intersect_key($prev, ['warp' => 1, 'warpFails' => 1, 'warpTime' => 1]);
        }
        $ok    = in_array($this->warpStatus(), ['on', 'plus'], true);
        $fails = $ok ? 0 : (int) ($prev['warpFails'] ?? 0) + 1;
        return [
            'warp'      => $ok || (!empty($prev['warp']) && $fails < 2),
            'warpFails' => $fails,
            'warpTime'  => time(),
        ];
    }

// Сторожевой таймер серверного WARP. Внутри контейнера уже есть супервизор
// (start_wp.sh переподнимает туннель при потере выхода), но он не поможет,
// если контейнер не запустился вовсе — например, Cloudflare API был недоступен
// в момент старта, wgcf register упал, и контейнер вышел. Тогда WARP не
// вернётся сам: restart: в compose намеренно закомментирован.
//
// Решение по состоянию контейнера (docker healthcheck сам раз в минуту делает
// пробу выхода), а не по ssh-пробе: cron крутится каждые 10 с, и дёргать
// туннель так часто нельзя. Всё состояние — в /config/warp_health.json:
//   down — время, с которого контейнер не running;
//   bad  — время, с которого он unhealthy.
public function checkWarp()
    {
        // Вручную выключенный WARP (warpoff из старых бэкапов) не поднимаем.
        if (!empty($this->getPacConf()['warpoff'])) {
            return;
        }
        $id = $this->containerId('wp');
        if (empty($id)) {
            return;
        }
        $state = $this->containerState('wp');
        $now  = time();
        $file = '/config/warp_health.json';
        $prev = json_decode(@file_get_contents($file) ?: '', true) ?: [];
        $next = $prev;

        if (empty($state['running'])) {
            // Не поднимаем контейнер сами: `docker compose stop wp` — законный
            // способ выключить WARP, и бот не должен с ним воевать. От падения
            // контейнера защищает restart: on-failure в compose.
            $next['down'] = (int) ($prev['down'] ?? $now);
            unset($next['bad']);
        } elseif (($state['health'] ?? null) === 'unhealthy') {
            $next['bad'] = (int) ($prev['bad'] ?? $now);
            unset($next['down']);
            // Внутри контейнера туннель переподнимается сам (супервизор в
            // start_wp.sh, раз в минуту с перебором эндпоинтов). Перезапуск
            // контейнера — последняя мера на случай, если застряли wg-quick
            // или microsocks: не раньше 15 минут непрерывной поломки и не
            // чаще раза в час, чтобы не устраивать цикл рестартов намертво
            // заблокированного WARP.
            if ($now - $next['bad'] >= 900 && $now - (int) ($prev['restarted'] ?? 0) >= 3600) {
                $this->restartContainer('wp');
                $next['restarted'] = $now;
                unset($next['bad']);
                $this->slowLog('warp: wp unhealthy 15 минут — перезапускаю контейнер');
            }
        } else {
            unset($next['down'], $next['bad']);
        }

        if ($next !== $prev) {
            @file_put_contents($file, json_encode($next));
        }
    }

// Ключ WARP+ для серверного туннеля. Меню WARP в боте убрано намеренно,
// поэтому единственная точка входа — командная строка:
//   docker compose exec -T php php console.php warpKey <ключ>
//   make warp-key KEY=<ключ>
// Пустой ключ снимает его из pac (сам аккаунт Cloudflare останется с прежним
// ключом — см. start_wp.sh). Применяется при перезапуске wp.
public function warpKey($key = '')
    {
        $key = trim((string) $key);
        if ($key !== '' && !preg_match('~^[A-Za-z0-9+/=_-]{10,64}$~', $key)) {
            return 'wrong key';
        }
        $this->updatePacConf(function ($c) use ($key) {
            if ($key === '') {
                unset($c['warp']);
            } else {
                $c['warp'] = $key;
                // Ключ задают, чтобы WARP работал: снимаем legacy-флаг
                // «выключено», иначе start_wp.sh не поднимет туннель.
                unset($c['warpoff']);
            }
            return $c;
        });
        $this->restartContainer('wp');
        return $key === '' ? 'warp+ key removed, wp restarted' : 'warp+ key applied, wp restarted';
    }

// Включение/выключение серверного WARP. Меню в боте убрано; сам тумблер
// сохранён для совместимости со старыми бэкапами (warpoff) и вызывается из
// service.php при автообновлении. Раньше здесь были вызовы warp-cli/warp-svc —
// их нет в образе (там wgcf + wg-quick + microsocks), поэтому «выключение»
// ничего не делало, кроме pkill несуществующего процесса.
public function offWarp()
    {
        $p  = $this->getPacConf();
        $id = $this->containerId('wp');
        if (empty($id)) {
            return 'ok';
        }
        if (!empty($this->selfupdate)) {
            // После обновления приводим состояние к сохранённому в pac:
            // выключенный WARP не должен подняться сам.
            if (!empty($p['warpoff']) && !empty($this->containerState('wp')['running'])) {
                $this->dockerApi("/containers/$id/stop", 'POST');
            }
            return 'ok';
        }
        if (!empty($p['warpoff'])) {
            $this->dockerApi("/containers/$id/start", 'POST');
            unset($p['warpoff']);
        } else {
            $this->dockerApi("/containers/$id/stop", 'POST');
            $p['warpoff'] = 1;
        }
        $this->setPacConf($p);
        return 'ok';
    }

public function warp()
    {
        $p      = $this->getPacConf();
        // Файлы появляются только после регистрации WARP (том warp: в
        // docker-compose), а меню открывается и до неё — тогда тут было по два
        // "Failed to open stream" на каждый заход.
        $c      = @file_get_contents('/etc/warp/wgcf-profile.conf') ?: '';
        $a      = @file_get_contents('/etc/warp/wgcf-account.toml') ?: '';
        $text[] = "Menu -> " . $this->i18n('warp');
        // wgcf trace не используем: Go-клиент может выбрать AAAA и зависнуть
        // на мёртвом IPv6. Проба внутри wp — короткий таймаут и тот же путь,
        // которым реально ходят клиенты.
        $text[] = "status: <pre>" . ($this->warpStatus() === 'off'
            ? 'off'
            : trim($this->ssh('timeout 8 wget -q -O - -T 6 https://1.1.1.1/cdn-cgi/trace', 'wp'))) . '</pre>';
        $text[] = "key: <code>" . ($p['warp'] ?? '') . "</code>";
        $text[] = "<pre>$a</pre>";
        $text[] = "<pre>$c</pre>";
        $data[] = [
            [
                'text'          => $this->i18n('set key'),
                'callback_data' => "/warpPlus",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }
}
