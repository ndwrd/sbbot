<?php

trait BotWarpTrait
{
// Каталог аккаунта wgcf. Живёт на bind-mount (./config/warp), а не в
// docker-томе: профиль переживает make r/reset/dv, удалить его может только
// явный make warp-reset. Каталог в .gitignore — иначе git clean снёс бы
// аккаунт.
const WARP_DIR = '/config/warp';

// Регистрация/обновление аккаунта Cloudflare. Вызывается при старте бота и
// из cron (checkWarp), поэтому главное — не долбить API Cloudflare.
//
// Три уровня защиты:
//   1. Готовый профиль → ничего не делаем вовсе. Это нормальное состояние,
//      поэтому на штатном старте ни одного запроса к Cloudflare не уходит.
//   2. Неудачная попытка откладывается на WARP_RETRY (растёт 5 мин → 30 →
//      60 → 180): без этого cron каждые 10 секунд регистрировал бы заново и
//      ловил 429 вместо того, чтобы подождать.
//   3. Ограничение на количество попыток без ручного вмешательства:
//      после 5 неудач подряд автоматика замолкает (state = 'parked') и ждёт
//      make warp-reset. Cloudflare rate-limit'ит регистрации, и молотить его
//      в фоне бессмысленно.
//
// Состояние — /config/warp/state.json: attempts, nextTry, lastError,
// parked. Не в pac: это диагностика, а не настройки.
public function warpEnsureProfile(bool $force = false): array
    {
        $journal = $this->warpJournal();
        if (!$force && is_file(self::WARP_DIR . '/wgcf-profile-v4.conf')) {
            return ['ok' => true, 'action' => 'skip', 'reason' => 'profile exists'];
        }
        $now = time();
        if (!$force && !empty($journal['parked'])) {
            return ['ok' => false, 'action' => 'parked', 'reason' => 'too many failed attempts; run make warp-reset'];
        }
        if (!$force && !empty($journal['nextTry']) && $now < $journal['nextTry']) {
            return ['ok' => false, 'action' => 'wait', 'reason' => 'retry at ' . date('H:i:s', (int) $journal['nextTry'])];
        }
        if (!is_dir(self::WARP_DIR) && !@mkdir(self::WARP_DIR, 0700, true) && !is_dir(self::WARP_DIR)) {
            return ['ok' => false, 'action' => 'error', 'reason' => 'cannot create ' . self::WARP_DIR];
        }

        $result = $this->warpRegister($journal);
        if (!$result['ok']) {
            $attempts = (int) ($journal['attempts'] ?? 0) + 1;
            // 5 мин, 30 мин, 1 ч, 3 ч — дальше 3 ч.
            $delay = [300, 1800, 3600, 10800][min($attempts - 1, 3)];
            $journal = [
                'attempts'  => $attempts,
                'lastError' => $result['reason'],
                'lastTry'   => $now,
                'nextTry'   => $now + $delay,
                'parked'    => $attempts >= 5 ? 1 : 0,
            ];
            $this->warpJournalSave($journal);
            // История — в общий /logs/slow (рядом с другими «медленными
            // местами»), а не в state.json: файл — это СОСТОЯНИЕ автомата
            // ретраев, его нельзя чистить из меню логов, иначе счётчик
            // обнулится и бот снова начнёт долбить API Cloudflare.
            $this->slowLog(sprintf(
                'warp: регистрация не удалась (попытка %d, следующий раз через %d мин): %s',
                $attempts,
                (int) ($delay / 60),
                $result['reason']
            ));
            if (!empty($journal['parked'])) {
                $this->slowLog('warp: 5 неудачных регистраций подряд, авто-попытки остановлены — нужен make warp-reset');
            }
            return ['ok' => false, 'action' => 'error', 'reason' => $result['reason'] . ' (attempt ' . $attempts . ')'];
        }

        $this->warpJournalSave(['attempts' => 0, 'lastError' => '', 'lastTry' => $now, 'nextTry' => 0, 'parked' => 0]);
        // Профиль появился/сменился — endpoint в конфиге надо пересобрать.
        $this->singboxUpdateRules();
        return $result;
    }

// Собственно регистрация: account.toml → register → license → generate.
// Все вызовы через sh с таймаутом: wgcf — сетевой клиент, и без timeout
// зависший Cloudflare держал бы воркер php-fpm до max_execution_time.
protected function warpRegister(array $journal): array
    {
        $dir = self::WARP_DIR;
        $key = trim((string) ($this->getPacConf()['warp'] ?? ''));
        $env = 'cd ' . escapeshellarg($dir) . ' && ';

        // Каталог существует, но профиля нет: либо первая регистрация, либо
        // прошлая оборвалась. account.toml без профиля не переиспользуем —
        // wgcf register на существующем аккаунте падает.
        if (!is_file("$dir/wgcf-account.toml")) {
            $out = $this->warpExec($env . 'wgcf register --accept-tos 2>&1');
            if (!is_file("$dir/wgcf-account.toml")) {
                return ['ok' => false, 'action' => 'register', 'reason' => $this->warpShortError($out)];
            }
        }
        if ($key !== '') {
            $out = $this->warpExec($env . 'wgcf update --license-key ' . escapeshellarg($key) . ' 2>&1');
            if (!$this->warpExecOk($out)) {
                // Ключ не применился — профиль всё равно генерируем: WARP без
                // плюса работает, а терять регистрацию из-за лицензии нельзя.
                $this->slowLog('warp: wgcf update (license) failed: ' . $this->warpShortError($out));
            }
        }
        $out = $this->warpExec($env . 'wgcf generate --profile wgcf-profile.conf 2>&1');
        if (!is_file("$dir/wgcf-profile.conf")) {
            return ['ok' => false, 'action' => 'generate', 'reason' => $this->warpShortError($out)];
        }
        $this->warpV4Profile();
        if (!is_file("$dir/wgcf-profile-v4.conf")) {
            return ['ok' => false, 'action' => 'v4', 'reason' => 'cannot build IPv4-only profile'];
        }
        return ['ok' => true, 'action' => 'registered', 'reason' => ''];
    }

// wgcf в образе php: таймаут и защита от «завис на TLS».
protected function warpExec(string $cmd): string
    {
        return trim((string) @shell_exec('timeout 45 ' . $cmd));
    }

protected function warpExecOk(string $out): bool
    {
        // wgcf не всегда заполняет exit-код при ошибке API, поэтому смотрим и
        // на текст: успешный update печатает "Successfully updated account".
        return !preg_match('~error|failed|429|403|traceback|panic~i', $out);
    }

protected function warpShortError(string $out): string
    {
        $out = trim(preg_replace('~\s+~', ' ', $out));
        return $out === '' ? 'no output (network or wgcf failure)' : mb_substr($out, 0, 200);
    }

// IPv4-профиль: WARP на большинстве VPS не поднимает IPv6 (пакеты уходят в
// никуда), а Go/curl по умолчанию выбирают AAAA и висят до таймаута. В
// endpoint идут только v4-адрес и v4-маршрут; DNS вырезаем всегда —
// интерфейсу sing-box'а DNS из профиля не нужен.
//
// ВАЖНО: wgcf пишет оба адреса ОДНОЙ строкой — «Address = 172.16.0.2/32,
// fd01::2/128». Удалять строку целиком нельзя (так делал прежний
// start_wp.sh: `grep -v '^Address.*:'`) — IPv6-часть содержит двоеточие, и
// вырезался вместе с ней и IPv4. Без адреса endpoint получался инвалидным
// (warpEndpoint() возвращал null). Оставляем только первый элемент списка.
public function warpV4Profile(): void
    {
        $src = self::WARP_DIR . '/wgcf-profile.conf';
        $dst = self::WARP_DIR . '/wgcf-profile-v4.conf';
        $raw = (string) @file_get_contents($src);
        if ($raw === '') {
            return;
        }
        $lines = [];
        foreach (preg_split('~\R~', $raw) ?: [] as $line) {
            // Регистр не важен: wgcf пишет «DNS =», но профиль мог быть
            // отредактирован руками, а тестовые фикстуры пишут строчными.
            if (preg_match('~^DNS\s*=~i', $line)) {
                continue;
            }
            if (preg_match('~^(Address\s*=\s*)([^,]+)(?:,.*)?$~i', $line, $m)) {
                // IPv4-часть остаётся, IPv6-хвост отбрасывается. Если первая
                // часть сама IPv6 (профиль без v4 — не наш случай), строку
                // выбрасываем: адрес без v4 бесполезен.
                if (str_contains($m[2], ':')) {
                    continue;
                }
                $line = rtrim($m[1] . trim($m[2]));
            }
            if (preg_match('~^AllowedIPs\s*=~i', $line)) {
                $line = 'AllowedIPs = 0.0.0.0/0';
            }
            $lines[] = $line;
        }
        @file_put_contents($dst, implode("\n", $lines) . "\n", LOCK_EX);
        @chmod($dst, 0600);
    }

public function warpJournal(): array
    {
        return json_decode((string) @file_get_contents(self::WARP_DIR . '/state.json'), true) ?: [];
    }

protected function warpJournalSave(array $data): void
    {
        @file_put_contents(self::WARP_DIR . '/state.json', json_encode($data), LOCK_EX);
    }

// Статус WARP — проба через служебный socks-inbound warp-probe в sbx
// (10.10.1.19:1081). Правило «inbound warp-probe → outbound warp» живёт в
// конфиге sing-box независимо от warplist, поэтому проба проверяет именно
// туннель, а не то, что админ вписал в списки.
//
// Почему не отдельный процесс `sing-box tools fetch -o warp`: он поднимает
// второй экземпляр с тем же ключом и делает новое WireGuard-рукопожатие на
// каждый опрос. Проба через живой инстанс дешевле и меряет ровно то, чем
// ходят пользователи.
//
// Ответ trace отдаёт и warp=on/plus, и loc/ip — то есть видно и статус, и
// реальный выходной адрес.
public function warpStatus(): string
    {
        $trace = $this->warpProbe();
        if ($trace === '') {
            return 'off';
        }
        preg_match('~warp=(\w+)~', $trace, $m);
        return trim($m[1] ?? '') ?: 'off';
    }

// Тело cdn-cgi/trace через warp-probe. Пустая строка — проба не прошла
// (нет профиля, туннель не поднялся, sbx недоступен) или вернулся не trace.
public function warpProbe(): string
    {
        if ($this->warpEndpoint() === null) {
            // Профиля нет — endpoint не собран, пробовать нечего и некуда.
            return '';
        }
        // curl из php-контейнера по internal-сети: sbx слушает 10.10.1.19.
        // --socks5-hostname? Нет: имя резолвит sing-box по своим правилам
        // (DNS-модуль), поэтому достаточно IP-литерала 1.1.1.1 — без
        // зависимости от resolver'а php-контейнера.
        $out = $this->warpExec(
            'curl -s --max-time 8 -x socks5h://10.10.1.19:1081 https://1.1.1.1/cdn-cgi/trace 2>/dev/null'
        );
        return preg_match('~^warp=~m', $out) ? $out : '';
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

// Сторожевой таймер серверного WARP. Теперь он отвечает только за одно:
// убедиться, что аккаунт Cloudflare существует. Туннель поднимает сам
// sing-box внутри sbx — отдельного контейнера, который мог бы «не стартовать»,
// больше нет, поэтому и рестартов по healthcheck не нужно.
//
// Регистрация защищена от долбёжки API: warpEnsureProfile() сама решает,
// пора ли пробовать (профиль есть → ничего; недавняя неудача → ждём;
// 5 неудач → parked до make warp-reset).
public function checkWarp()
    {
        // warpoff из старых бэкапов больше не существует, но ключ мог
        // остаться в pac у обновлённой установки — просто игнорируем его и
        // убираем при следующей записи конфига (singboxUpdateRules).
        if (!is_file(self::WARP_DIR . '/wgcf-profile-v4.conf')) {
            $this->warpEnsureProfile();
        }
    }

// Ключ WARP+ для серверного туннеля:
//   docker compose exec -T php php console.php warpKey <ключ>
//   make warp-key KEY=<ключ>
// Пустой ключ снимает license из pac. Сам аккаунт Cloudflare остаётся с
// прежним ключом: wgcf умеет только обновлять аккаунт с ключом, снять WARP+
// программно нельзя (это же ограничение было и в схеме с wp).
//
// После смены ключа профиль перегенерируется и endpoint в конфиге
// пересобирается — перезапускать контейнер не нужно.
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
            }
            unset($c['warpoff']);
            return $c;
        });
        if ($key === '') {
            $this->singboxUpdateRules();
            return 'warp+ key removed (Cloudflare account keeps its license)';
        }
        // Принудительно: профиль есть, но лицензию надо применить заново,
        // поэтому обходим проверку «профиль уже есть».
        $r = $this->warpEnsureProfile(true);
        if (!$r['ok']) {
            return 'warp+ key saved, but profile update failed: ' . $r['reason'];
        }
        return 'warp+ key applied, profile regenerated';
    }

// Полный сброс аккаунта: удалить каталог (account + профиль + журнал) и
// зарегистрироваться заново. Единственный путь, который стирает аккаунт —
// make reset/dv его больше не трогают.
public function warpReset()
    {
        foreach (glob(self::WARP_DIR . '/*') ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        $r = $this->warpEnsureProfile(true);
        return $r['ok']
            ? 'warp account reset: ' . $r['action']
            : 'warp account reset failed: ' . $r['reason'];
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
        $trace  = $this->warpProbe();
        $status = 'off';
        if ($trace !== '') {
            preg_match('~warp=(\w+)~', $trace, $m);
            $status = trim($m[1] ?? '') ?: 'off';
        }
        $text[] = "Menu -> " . $this->i18n('warp');
        $text[] = "status: <code>" . $status . "</code>";
        if ($trace !== '') {
            // loc/ip — реальный выходной адрес: видно, что туннель живой и
            // куда именно Cloudflare выпускает трафик.
            foreach (['ip', 'loc'] as $f) {
                if (preg_match('~^' . $f . '=(\S+)~m', $trace, $mm)) {
                    $text[] = "{$f}: <code>{$mm[1]}</code>";
                }
            }
        }
        // Endpoint — публичный адрес Cloudflare, не секрет. Из профиля берём
        // ТОЛЬКО эту строку: PrivateKey в вывод не попадает.
        $profile = $this->warpProfile();
        if (preg_match('~^Endpoint\s*=\s*(\S+)~m', $profile, $m)) {
            $text[] = "endpoint: <code>{$m[1]}</code>";
        }
        // Состояние регистрации: без профиля endpoint не собирается, и правила
        // из warplist уходят в reject — об этом надо сказать явно, иначе админ
        // будет искать проблему в списках.
        $journal = $this->warpJournal();
        if (!is_file(self::WARP_DIR . '/wgcf-profile-v4.conf')) {
            $text[] = 'profile: <code>missing</code>';
            if (!empty($journal['parked'])) {
                $text[] = 'registration: <code>stopped after 5 failed attempts — make warp-reset</code>';
            } elseif (!empty($journal['nextTry'])) {
                $text[] = 'retry: <code>' . date('H:i:s', (int) $journal['nextTry']) . '</code>';
            }
            if (!empty($journal['lastError'])) {
                $text[] = 'last error: <code>' . htmlspecialchars((string) $journal['lastError']) . '</code>';
            }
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
