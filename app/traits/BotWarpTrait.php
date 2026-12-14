<?php

trait BotWarpTrait
{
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

// Включение и выключение серверного WARP — `make warp-on` / `make warp-off`.
// В отличие от прежнего offWarp() (тумблер для убранной из бота кнопки),
// состояние задаётся явно: повторный вызов не переключает обратно. Выключение
// живёт в pac['warpoff']: start_wp.sh читает флаг при каждом старте контейнера,
// поэтому `make r` и пересоздание контейнера его не сбрасывают (в отличие от
// простого `docker compose stop wp`).
public function warpOn()
    {
        $p = $this->getPacConf();
        if (isset($p['warpoff'])) {
            unset($p['warpoff']);
            $this->setPacConf($p);
        }
        $id = $this->containerId('wp');
        if (!empty($id) && empty($this->containerState('wp')['running'])) {
            $this->dockerApi("/containers/$id/start", 'POST');
        }
        return 'warp on';
    }

public function warpOff()
    {
        $p = $this->getPacConf();
        if (empty($p['warpoff'])) {
            $p['warpoff'] = 1;
            $this->setPacConf($p);
        }
        $id = $this->containerId('wp');
        if (!empty($id) && !empty($this->containerState('wp')['running'])) {
            $this->dockerApi("/containers/$id/stop", 'POST');
        }
        return 'warp off';
    }

// Диагностический экран WARP. Меню в боте убрано, роуты /warp, /warpPlus и
// /offWarp тоже удалены (старые кнопки в переписке больше ничего не вызывают),
// но метод остаётся доступен из console.php — поэтому он не показывает
// секретов: приватный ключ из wgcf-profile.conf, device_id/access_token из
// wgcf-account.toml и license WARP+ в чат не попадают. Раньше здесь печатались
// оба файла целиком и ключ — одно нажатие старой кнопки отдавало всё это в
// Telegram.
public function warp()
    {
        $p      = $this->getPacConf();
        $status = $this->warpStatus();
        $text[] = "Menu -> " . $this->i18n('warp');
        $text[] = "status: <code>" . ($status === 'off' ? 'off' : $status) . "</code>";
        if (!empty($p['warpoff'])) {
            $text[] = "warpoff: <code>on</code>";
        }
        // Endpoint — публичный адрес Cloudflare, не секрет; по нему видно, на
        // какой из запасных серверов сел туннель. Из профиля берём ТОЛЬКО эту
        // строку: остальное (PrivateKey) в вывод не попадает.
        $profile = @file_get_contents('/etc/warp/wgcf-profile-v4.conf')
            ?: (@file_get_contents('/etc/warp/wgcf-profile.conf') ?: '');
        if (preg_match('~^Endpoint\s*=\s*(\S+)~m', $profile, $m)) {
            $text[] = "endpoint: <code>{$m[1]}</code>";
        }
        // Возраст handshake: при живом статусе видно, что туннель реально
        // обновляется, а не просто «microsocks слушает».
        $last = 0;
        foreach (preg_split('~\R~', trim($this->ssh('wg show all latest-handshakes 2>/dev/null', 'wp'))) ?: [] as $line) {
            $parts = preg_split('~\s+~', trim($line)) ?: [];
            $last  = max($last, (int) ($parts[2] ?? 0));
        }
        if ($last > 0) {
            $text[] = "handshake: <code>" . (time() - $last) . "s ago</code>";
        }
        // License — только факт наличия и последние 4 символа: этого хватает,
        // чтобы отличить «ключ есть» от «ключа нет», и бесполезно для чужого.
        $key    = trim((string) ($p['warp'] ?? ''));
        $text[] = "key: <code>" . ($key === '' ? 'not set' : 'set (…' . substr($key, -4) . ')') . "</code>";
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        $text = implode("\n", $text ?: ['...']);
        // console.php зовёт метод без чата: печатаем в stdout, а не шлём в
        // Telegram с chat_id = null. Чат-варианта у экрана больше нет — роут
        // удалён, — так что это единственный способ им воспользоваться.
        if (empty($this->input['chat'])) {
            return $text;
        }
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            $text,
            $data ?: false,
        );
    }
}
