<?php

trait BotWarpTrait
{
// Каталог аккаунта wgcf. Живёт на bind-mount (./config/warp), а не в
// docker-томе: профиль переживает make r/reset/dv, удалить его может только
// явный make warp-reset. Каталог в .gitignore — иначе git clean снёс бы
// аккаунт.
const WARP_DIR = '/config/warp';

// Создание аккаунта Cloudflare вызывается только по явной команде регистрации.
// Журнал сохраняет паузу между ручными повторами после ошибки API.
//
// Три уровня защиты:
//   1. Готовый профиль → ничего не делаем вовсе. Это нормальное состояние,
//      поэтому на штатном старте ни одного запроса к Cloudflare не уходит.
//   2. Неудачная попытка откладывается на WARP_RETRY (растёт 5 мин → 30 →
//      60 → 180): без этого cron каждые 10 секунд регистрировал бы заново и
//      ловил 429 вместо того, чтобы подождать.
//   3. Ограничение на количество попыток без ручного вмешательства:
//      после 5 неудач подряд повторы блокируются до сброса аккаунта. Cloudflare
//      rate-limit'ит регистрации, поэтому автоматических повторов нет.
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
        if (!$this->singboxUpdateRules()) {
            $result['warning'] = trim(($result['warning'] ?? '') . '; sing-box config was not applied', '; ');
        }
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
            if (!$this->warpExecOk($out) || !is_file("$dir/wgcf-account.toml")) {
                // Не оставляем частичный account.toml после 429/ошибки:
                // иначе следующий ручной запуск пропустит register.
                @unlink("$dir/wgcf-account.toml");
                return ['ok' => false, 'action' => 'register', 'reason' => $this->warpShortError($out)];
            }
        }
        if ($key !== '') {
            $out = $this->warpExec($env . 'wgcf update --license-key ' . escapeshellarg($key) . ' 2>&1');
            if (!$this->warpExecOk($out)) {
                // Ключ не применился — профиль всё равно генерируем: Warp без
                // плюса работает, а терять регистрацию из-за лицензии нельзя.
                $warning = 'Warp+ update failed: ' . $this->warpShortError($out);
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
        return ['ok' => true, 'action' => 'registered', 'reason' => '', 'warning' => $warning ?? ''];
    }

// wgcf в образе php: таймаут и защита от «завис на TLS». Команду обязательно
// оборачиваем в sh -c: timeout запускает только исполняемые файлы, а зовётся
// он с «cd <каталог> && wgcf …» — cd это встроенная команда sh. Без обёртки
// timeout падал с «can't execute 'cd': No such file or directory» (rc=127),
// wgcf не запускался вовсе, а пользователь видел «no output (network or wgcf
// failure)».
protected function warpExec(string $cmd): string
    {
        return trim((string) @shell_exec('timeout 45 sh -c ' . escapeshellarg($cmd)));
    }

protected function warpExecOk(string $out): bool
    {
        // wgcf не всегда заполняет exit-код при ошибке API, поэтому смотрим и
        // на текст: успешный update печатает "Successfully updated account".
        return !preg_match('~error|failed|429|403|too many requests|rate.?limit|traceback|panic~i', $out);
    }

protected function warpShortError(string $out): string
    {
        $out = trim(preg_replace('~\s+~', ' ', $out));
        return $out === '' ? 'no output (network or wgcf failure)' : mb_substr($out, 0, 200);
    }

// IPv4-профиль: Warp на большинстве VPS не поднимает IPv6 (пакеты уходят в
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

// Статус Warp — проба через служебный socks-inbound warp-probe в sbx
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
// Рабочими считаются и on, и plus (Warp+).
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

// Ключ Warp+ для серверного туннеля:
//   docker compose exec -T php php console.php warpKey <ключ>
//   make warp-key KEY=<ключ>
// Пустой ключ снимает license из pac. Сам аккаунт Cloudflare остаётся с
// прежним ключом: wgcf умеет только обновлять аккаунт с ключом, снять Warp+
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
            if (!$this->singboxUpdateRules()) {
                return 'error: warp+ key removed, but sing-box config was not applied';
            }
            return 'warp+ key removed (Cloudflare account keeps its license)';
        }
        // Применяем ключ только к существующему аккаунту. Ввод ключа не должен
        // создавать новый аккаунт при отсутствующем профиле.
        if (!is_file(self::WARP_DIR . '/wgcf-account.toml')) {
            return 'warp+ key saved; press register account to create the account';
        }
        $r = $this->warpEnsureProfile(true);
        if (!$r['ok']) {
            return 'warp+ key saved, but profile update failed: ' . $r['reason'];
        }
        return 'warp+ key applied, profile regenerated' . (!empty($r['warning']) ? '; ' . $r['warning'] : '');
    }

// Сброс очищает account/profile/state. Повторная регистрация остаётся отдельным
// явным действием через кнопку «Зарегистрировать аккаунт».
public function warpReset()
    {
        foreach (glob(self::WARP_DIR . '/*') ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        if (!$this->singboxUpdateRules()) {
            return 'error: warp account reset, but sing-box config was not applied';
        }
        return 'warp account reset; press register account to create a new profile';
    }

// Диагностический экран Warp. Меню в боте убрано, роуты /warp, /warpPlus и
// /offWarp тоже удалены (старые кнопки в переписке больше ничего не вызывают),
// но метод остаётся доступен из console.php — поэтому он не показывает
// секретов: приватный ключ из wgcf-profile.conf, device_id/access_token из
// wgcf-account.toml и license Warp+ в чат не попадают. Раньше здесь печатались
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
        $text[] = $this->i18n('menu') . " -> " . $this->i18n('warp');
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

// Готовый клиентский endpoint Warp с detour через VLESS. Для случая «весь
// трафик клиента — в Warp, но до сервера по своему протоколу»: клиент идёт
// vless/ws на сервер и уже оттуда — в Cloudflare. Так Warp видит адрес
// сервера, а не клиента.
//
// Возвращает JSON-объект для endpoints клиентского конфига. Тег endpoint
// повторяет тег vless-outbound с заменой |Vless на |Warp (🇷🇺RU|Vless →
// 🇷🇺RU|Warp), иначе два разных объекта получили бы один тег.
//
// ВАЖНО: используется ТОТ ЖЕ серверный аккаунт wgcf. Пока на сервере тоже
// поднят Warp, оба сеанса идут с одного ключа и перебивают друг другу
// source-порт — handshake может флапать. Если нужен стабильный клиентский
// туннель, серверный Warp лучше не держать в этот момент (или завести
// отдельный аккаунт — см. todo.todo).
//
// console.php зовёт без чата: печатаем текст в stdout.
public function warpClientOutbound(string $detour = ''): string
    {
        $ep = $this->warpEndpoint();
        if ($ep === null) {
            return "error: Warp profile is missing (run make warp-reset)";
        }
        $detour = trim($detour);
        // detour обязателен: без него это был бы обычный Warp-выход прямо с
        // клиентского IP, то есть не то, что просили. Подставляем тег из
        // аргумента либо подсказку-заглушку.
        $ep['detour'] = $detour !== '' ? $detour : 'REPLACE_WITH_VLESS_TAG';
        // Тег endpoint'а обязан соответствовать тегу vless-outbound в том же
        // конфиге, но не совпадать с ним: {тег}|Vless → {тег}|Warp.
        $ep['tag'] = $detour !== ''
            ? (str_contains($detour, '|') ? substr($detour, 0, strrpos($detour, '|')) . '|Warp' : $detour . '|Warp')
            : 'warp';

        $outbound = json_encode($ep, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $example  = $detour !== '' ? $detour : 'укажи тег своего vless-outbound';
        $warpTag  = $detour !== '' ? $ep['tag'] : 'warp';

        return implode("\n", [
            'Endpoint (вставь в "endpoints" своего конфига):',
            $outbound,
            '',
            'detour: ' . ($detour !== '' ? $detour : 'подставь тег своего vless-outbound'),
            'wireguard tag должен соответствовать tag vless-outbound в этом же конфиге:',
            "detour: {$example} → tag: {$warpTag}",
        ]);
    }

// Регистрация аккаунта по кнопке (когда профиля нет). Отличается от
// make warp-reset тем, что не удаляет каталог: если аккаунт уже есть, но
// профиль не сгенерировался, это чинит именно профиль.
public function warpRegisterNow()
    {
        $r = $this->warpEnsureProfile();
        $this->answer(
            $this->input['callback_id'],
            $r['ok']
                ? $this->i18n('warp register ok') . (!empty($r['warning']) ? '; ' . $r['warning'] : '')
                : mb_substr($r['reason'], 0, 180),
            !$r['ok'] || !empty($r['warning'])
        );
        $this->warpMenu();
    }

// То же без Telegram-вызовов — для console.php на ноде: main забирает строку
// и сам показывает её админу.
public function warpRegisterText(): string
    {
        $r = $this->warpEnsureProfile();
        if (!$r['ok']) {
            return 'error: ' . $r['reason'];
        }
        return !empty($r['warning'])
            ? 'warning: registered; ' . $r['warning']
            : 'registered';
    }

// Методы для console.php на нодах возвращают результат вместо попытки
// отвечать в Telegram из процесса, у которого нет chat/callback_id.
public function warpResetText(): string
    {
        return $this->warpReset();
    }

// Тело клиентского конфига без отправки — для console.php на ноде.
public function warpClientBody(): string
    {
        return $this->warpClientOutbound($this->warpOwnVlessTag());
    }

// Подтверждение сброса: удаление каталога аккаунта — необратимая операция
// (перерегистрация упирается в rate-limit Cloudflare), поэтому отдельный шаг.
public function warpResetAsk()
    {
        $text = $this->i18n('warp reset ask');
        $data = [
            [
                [
                    'text'          => $this->i18n('yes'),
                    'callback_data' => "/warpResetYes",
                ],
                [
                    'text'          => $this->i18n('no'),
                    'callback_data' => "/warpMenu",
                ],
            ],
        ];
        $this->update($this->input['chat'], $this->input['message_id'], $text, $data);
    }

public function warpResetYes()
    {
        $r = $this->warpReset();
        $this->answer($this->input['callback_id'], mb_substr($r, 0, 180), str_starts_with($r, 'error:'));
        $this->warpMenu();
    }

// Ввод ключа Warp+ в чате. warpPlus() уже есть (кнопка из старых сообщений),
// но там no-chat ветка не предусмотрена, поэтому вход отдельный: спрашиваем
// ключ и передаём в warpKey().
public function warpKeyAsk()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter Warp+ key (0 to remove)",
            $this->input['message_id'],
            reply: 'enter Warp+ key',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'warpKeySave',
            'args'           => [],
        ];
    }

public function warpKeySave($key)
    {
        $key = trim((string) $key);
        $res = $this->warpKey($key === '0' ? '' : $key);
        $this->send($this->input['chat'], $res);
        sleep(1);
        $this->warpMenu();
    }

// ── Раздел «Warp»: одинаковый на Боте и ноде ────────────────────────────────
//
// Тело экрана и набор кнопок одни и те же — разница только в источнике данных:
// на Боте всё локально, на ноде через console.php (см. nodeWarp()). Кнопка
// «Зарегистрировать аккаунт» появляется только когда профиля нет: повторная
// регистрация при живом профиле бессмысленна, а лимит Cloudflare не бесконечен.
public function warpMenu()
    {
        $d = $this->warpMenuData();
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            $d['text'],
            $d['data'] ?: false,
        );
    }

// Текст и кнопки раздела. Вынесено отдельно, чтобы нода отдавала их через
// console.php как есть (текст + callback_data), не дублируя верстку.
public function warpMenuData(): array
    {
        $p     = $this->getPacConf();
        $trace = $this->warpProbe();
        $state = 'off';
        if ($trace !== '') {
            preg_match('~warp=(\w+)~', $trace, $m);
            $state = trim($m[1] ?? '') ?: 'off';
        }
        $journal    = $this->warpJournal();
        $hasProfile = $this->warpProfile() !== '';

        $text[] = $this->i18n('menu') . " -> " . $this->i18n('warp');
        $text[] = '';
        $text[] = '<b>' . $this->i18n('warp tunnel') . '</b>';
        $text[] = 'Status: ' . ($state === 'off' ? 'off' : $state);
        if ($trace !== '' && preg_match('~^ip=(\S+)~m', $trace, $mm)) {
            $text[] = "IP: <code>{$mm[1]}</code>";
        }
        // Endpoint из профиля содержит host:port. Показываем их отдельными
        // строками, чтобы адрес было проще читать и копировать.
        $profile = $this->warpProfile();
        if (preg_match('~^Endpoint\s*=\s*(.+):(\d+)\s*$~m', $profile, $mm)) {
            $text[] = 'Endpoint: <code>' . trim($mm[1], '[]') . '</code>';
            $text[] = 'Port: <code>' . $mm[2] . '</code>';
        } elseif (preg_match('~^Endpoint\s*=\s*(\S+)~m', $profile, $mm)) {
            $text[] = "Endpoint: <code>{$mm[1]}</code>";
        }
        $ep = $this->warpEndpoint();
        if ($ep !== null) {
            $text[] = 'MTU: <code>' . ($ep['mtu'] ?? 1280) . '</code>';
            $text[] = 'Keepalive: <code>'
                . ($ep['peers'][0]['persistent_keepalive_interval'] ?? 25) . '</code>';
        }

        $text[] = '';
        $text[] = '<b>' . $this->i18n('warp account') . '</b>';
        if ($hasProfile) {
            $text[] = 'Status: <code>ok</code>';
        } else {
            $text[] = 'Status: <code>missing</code>';
            if (!empty($journal['parked'])) {
                $text[] = 'registration: <code>stopped after 5 failed attempts</code>';
            } elseif (!empty($journal['nextTry'])) {
                $text[] = 'retry: <code>' . date('H:i:s', (int) $journal['nextTry']) . '</code>';
            }
            if (!empty($journal['lastError'])) {
                $text[] = 'last error: <code>' . htmlspecialchars((string) $journal['lastError']) . '</code>';
            }
        }
        $key    = trim((string) ($p['warp'] ?? ''));
        $text[] = '';
        $text[] = '<b>' . $this->i18n('warp key') . '</b>';
        $text[] = '<code>' . ($key === '' ? 'not set' : 'set (…' . substr($key, -4) . ')') . '</code>';

        // Порядок кнопок: регистрация (только без профиля) → конфиг → ключ/сброс.
        $data = [];
        if (!$hasProfile) {
            $data[] = [[
                'text'          => $this->i18n('warp register'),
                'callback_data' => "/warpRegister",
            ]];
        }
        $data[] = [[
            'text'          => $this->i18n('warp client config'),
            'callback_data' => "/warpClient",
        ]];
        $data[] = [
            [
                'text'          => $this->i18n('warp key'),
                'callback_data' => '/warpKeyAsk',
            ],
            [
                'text'          => $this->i18n('warp reset'),
                'callback_data' => "/warpResetAsk",
            ],
        ];
        $data[] = [[
            'text'          => $this->i18n('back'),
            'callback_data' => "/menu",
        ]];

        return ['text' => implode("\n", $text ?: ['...']), 'data' => $data];
    }

// «Конфиг для клиента»: сразу JSON, без промежуточного выбора пользователя.
// detour — тег vless-outbound ЭТОГО сервера (Бота или ноды), тот же, что в
// подписке: {флаг}{гео}|Vless. Выбор сервера был бы ложным: endpoint всё равно
// берётся из профиля того сервера, где нажата кнопка, а профили у Бота и нод
// разные (см. todo.todo про отдельные клиентские аккаунты).
//
// JSON содержит приватный ключ, поэтому уходит отдельным сообщением в чат
// админа, а не вместе с экраном раздела.
public function warpClientConfig()
    {
        $tag  = $this->warpOwnVlessTag();
        $body = $this->warpClientOutbound($tag);
        if (str_starts_with($body, 'error:')) {
            $this->answer($this->input['callback_id'], $body, true);
            return;
        }
        // <pre> — чтобы JSON копировался одним тапом. ENT_NOQUOTES: кавычки в
        // JSON должны остаться как есть, а & и < экранируются.
        $this->send(
            $this->input['chat'],
            "<pre>" . htmlspecialchars($body, ENT_NOQUOTES) . "</pre>"
        );
    }

// Тег vless-outbound'а этого сервера в клиентской подписке. Собирается так же,
// как тег главного сервера в origin-шаблоне (~geo~ → «{флаг}{гео}|Vless»). Для
// ноды — её geoTag, для Бота — ensureMainGeoTag().
public function warpOwnVlessTag(): string
    {
        // ensureMainGeoTag() сам пересчитает тег при смене IP; здесь всегда
        // берём актуальный, а не возможно устаревший pac['geoTag'].
        $geo = $this->ensureMainGeoTag();
        return $this->countryFlag(preg_replace('~\d+$~', '', $geo)) . $geo . '|Vless';
    }
}
