<?php

trait BotSingboxTrait
{
public function restartSingbox($c, $norestart = false)
    {
        // Виртуальный вид (та же форма, что был у xray.json) сохраняется в pac.json —
        // sing-box падает на неизвестных полях (off/time/template), поэтому книга
        // клиентов и sing-box-конфиг теперь разные файлы. См. план перехода на sing-box.
        $clients = array_values($c['inbounds'][0]['settings']['clients'] ?? []);
        $pac     = $this->getPacConf();
        $pac['singboxClients'] = $clients;

        $reality = $c['inbounds'][0]['streamSettings']['realitySettings'] ?? [];
        if (array_key_exists('serverNames', $reality)) {
            $pac['reality']['domain'] = $reality['serverNames'][0] ?? null;
        }
        if (array_key_exists('dest', $reality)) {
            $pac['reality']['destination'] = $reality['dest'];
        }
        if (array_key_exists('shortIds', $reality)) {
            $pac['reality']['shortId'] = $reality['shortIds'][0] ?? null;
        }
        if (array_key_exists('privateKey', $reality)) {
            $pac['reality']['privateKey'] = $reality['privateKey'];
        }
        if (array_key_exists('outbounds', $c)) {
            $pac['singboxOutbounds'] = $c['outbounds'];
        }
        if (isset($c['routing']['rules'])) {
            $pac['singboxRoutingRules'] = $c['routing']['rules'];
        }
        $this->setPacConf($pac);

        // Единый хук на все места правки списка клиентов (restartSingbox()
        // вызывается отсюда 13 местами) — как список поменялся, все ноды
        // считаются "устаревшими" до подтверждённого пуша; subscription()
        // не должен предлагать клиенту ноду, пока usersSynced не true.
        if (!empty($this->getNodes())) {
            $this->nodeSyncAllUsers();
        }

        $sing = $this->buildSingboxConfig($pac);
        if (empty($norestart)) {
            $this->reloadSingbox($sing);
        } else {
            $this->writeSingboxRuntime($sing);
        }
    }

// Записать рабочий конфиг и перезагрузить sing-box — но только если конфиг
// реально изменился.
//
// SIGHUP в sing-box 1.14 (cmd/sing-box/cmd_run.go): сначала check() нового
// конфига — битый не применяется, старый экземпляр продолжает работать. Если
// конфиг в порядке — старый экземпляр закрывается ВМЕСТЕ со всеми соединениями,
// и поднимается новый. То есть это не бесшовная подмена: у КАЖДОГО клиента
// рвутся соединения, а Vless с мультиплексом теряет их пачками и выпадает из
// urltest на весь его интервал.
//
// Поводов для холостой перезагрузки хватало: старт бота звал restartSingbox()
// дважды (cloakNginx() и singboxUpdateRules()) поверх уже запущенного
// контейнером sing-box, а на ноды тот же конфиг уезжал при выборе шаблона или
// лимита — полей, которых в серверном конфиге вообще нет. Поэтому решает не
// вызывающий, а сравнение с тем, что уже лежит на диске.
//
// $wait=false makes ssh() nohup-wrap the whole command — confirmed the hard
// way that a bare `&` here does NOT survive the ssh channel closing (same
// class of bug as `docker exec ... &` needing `exec -d` to actually detach).
public function reloadSingbox(array $sing)
    {
        $written = $this->writeSingboxRuntime($sing);
        if ($written === false) {
            // Конфиг не прошёл check() (или не записался): рабочий файл на
            // диске не тронут, старый sing-box продолжает работать. SIGHUP
            // слать нельзя — он перечитает СТАРЫЙ файл, то есть оборвёт все
            // соединения клиентов ради ничего. Ошибка уже в /logs/slow.
            return false;
        }
        if ($written === 'same') {
            // Перезагружать нечего. Но процесса может не быть вовсе (упал,
            // либо контейнер не поднял его сам — start_singbox.sh запускает
            // sing-box только при уже готовом конфиге), поэтому холодный старт
            // остаётся. pidof есть в busybox, как и pkill ниже.
            $this->ssh('pidof sing-box >/dev/null || sing-box run -c /sing-box/config.json', 'sbx', false);
            // Конфиг уже совпадает с рабочим файлом: применения не требуется,
            // это успешное состояние для вызывающих, проверяющих результат.
            return true;
        }
        // Строго перед перезагрузкой: счётчики v2ray_api обнуляются вместе со
        // старым экземпляром, и накопленную сессию надо сложить в global. Без
        // перезагрузки этого делать нельзя — счётчики продолжат расти с прежних
        // значений, и сложенное посчиталось бы дважды.
        $this->collectSession();
        $this->ssh('pkill -HUP sing-box || sing-box run -c /sing-box/config.json', 'sbx', false);
        return true;
    }

// Рабочий конфиг sing-box. Пишется во временный файл, проверяется `sing-box
// check` и только потом подменяется rename'ом:
//
//   * по SIGHUP sing-box читает конфиг ДВАЖДЫ (check(), затем заново для
//     запуска), и попади второе чтение на недописанный файл — sing-box
//     завершается целиком, а поднять его некому (контейнер sbx живёт на
//     tail -f). Писателей несколько (polling, cron, Unit), окно реальное.
//   * сам SIGHUP не применяет битый конфиг (check внутри sing-box), НО файл
//     на диске уже был бы испорчен — и следующий старт контейнера
//     (`start_singbox.sh` читает /sing-box/config.json) не поднялся бы вовсе.
//     Поэтому проверка ДО rename: битый конфиг остаётся только в .tmp, а
//     рабочий файл не трогается, и старый sing-box продолжает работать.
//
// Проверка стоит ~100-200 мс (fork+exec sing-box), а вызывается только при
// реальном изменении конфига — не на каждой пересборке.
//
// Лежит в отдельном каталоге, который sbx монтирует ЦЕЛИКОМ: mount одного файла
// держится за inode, и после rename контейнер продолжал бы видеть старый файл.
// /config/sing-server.json больше не перезаписывается — это база (log/dns и
// ручные правки админа), из которой buildSingboxConfig() собирает этот файл.
//
// Возвращает: 'same' (ничего не изменилось), true (записано и применено),
// false (ошибка записи/проверки — файл на диске НЕ тронут).
public function writeSingboxRuntime(array $sing)
    {
        $dir  = '/config/sing-box';
        $json = json_encode($sing, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            error_log('writeSingboxRuntime: json_encode failed: ' . json_last_error_msg());
            return false;
        }
        // Байт в байт то же, что уже лежит — файл не трогаем и говорим об этом
        // вызывающему: reloadSingbox() по этому ответу не шлёт SIGHUP.
        if (@file_get_contents("$dir/config.json") === $json) {
            return 'same';
        }
        @mkdir($dir, 0755, true);
        // pid в имени — у одновременных писателей не общий временный файл.
        $tmp = "$dir/config.json." . getmypid() . '.tmp';
        if (file_put_contents($tmp, $json) === false) {
            error_log("writeSingboxRuntime: cannot write $tmp");
            return false;
        }
        // Проверка на копии в контейнере sbx — тем же бинарником, который
        // потом этот файл читает. В php каталог смонтирован как /config/sing-box,
        // в sbx — как /sing-box (docker-compose), поэтому путь переводим; не
        // basename(), иначе относительно корня, а не рабочего каталога.
        //
        // ssh() отдаёт только stdout и не возвращает код выхода, поэтому код
        // печатаем сами (RC=...): пустой ответ тогда означает «sbx недоступен»,
        // а не «конфиг плохой» — это разные ситуации и обрабатываются по-разному.
        $inBox = '/sing-box/' . basename($tmp);
        $check = trim((string) $this->ssh(
            'sing-box check -c ' . escapeshellarg($inBox) . ' 2>&1; echo "RC=$?"',
            'sbx',
            true,
            '/dev/null'
        ));
        if (preg_match('~RC=(\d+)~', $check, $m)) {
            if ((int) $m[1] !== 0) {
                // В лог — обрезанно: вывод содержит пути и ANSI-раскраску.
                $this->slowLog('sing-box: новый конфиг отвергнут check(), рабочий файл не тронут: ' . substr($check, 0, 300));
                @unlink($tmp);
                return false;
            }
        } else {
            // sbx не ответил (не запущен, ssh недоступен — стенд, нода в
            // процессе обновления). Проверить нечем, но и блокировать запись
            // нельзя: иначе конфиг не обновится вовсе. Пишем как раньше и
            // оставляем след в журнале.
            $this->slowLog('sing-box: check пропущен, sbx не ответил — конфиг записан без проверки');
        }
        if (!rename($tmp, "$dir/config.json")) {
            error_log("writeSingboxRuntime: cannot rename $tmp");
            @unlink($tmp);
            return false;
        }
        return true;
    }

public function buildSingboxConfig($pac)
    {
        $hash      = $this->getHashBot();
        $transport = $pac['transport'] ?? 'Websocket';

        // VLESS-пользователи (uuid + имя). flow для Reality — единственное поле,
        // которого нет в базе: транспорт переключает proto, а не админ.
        $users = [];
        foreach ($pac['singboxClients'] ?? [] as $v) {
            if (empty($v['id']) || !empty($v['off'])) {
                continue;
            }
            $u = [
                'uuid' => $v['id'],
                'name' => $v['username'] ?? $v['id'],
            ];
            if ($transport == 'Reality') {
                $u['flow'] = 'xtls-rprx-vision';
            }
            $users[] = $u;
        }

        // Пользователи naive/anytls/hy2 — пара name/password.
        $protocolUsers = [];
        foreach ($pac['singboxClients'] ?? [] as $v) {
            if (empty($v['id']) || !empty($v['off']) || empty($v['password'])) {
                continue;
            }
            $protocolUsers[] = ['name' => $v['username'] ?? $v['id'], 'password' => $v['password']];
        }

        // ── inbound'ы: файл побеждает, дефолты только для недостающих тегов ──
        //
        // Раньше inbound'ы собирались в PHP и ПРИСВАИВАЛИСЬ в конфиг, то есть
        // любой inbound или experimental.* из sing-server.json молча затирался
        // при каждой пересборке. Теперь:
        //   * берём inbounds из файла как есть (админ может менять порты,
        //     padding_scheme, masquerade и добавлять свои inbound'ы);
        //   * для тегов, которых в файле нет, подставляем скелет из
        //     defaultSingboxInbounds() — иначе старая установка после
        //     обновления не получила бы новый протокол вообще;
        //   * users/users+password подставляем в ЛЮБОЙ inbound с известным
        //     тегом: это производные данные из pac, дублировать их в файле
        //     нельзя — иначе правка пользователя в боте не доехала бы до конфига.
        $sing = json_decode(@file_get_contents('/config/sing-server.json') ?: '', true) ?: [];
        $base = $this->defaultSingboxInbounds();
        $inbounds = [];
        foreach ($sing['inbounds'] ?? [] as $in) {
            if (!is_array($in) || empty($in['tag'])) {
                // Без тега inbound бесполезен: stats/route не смогут на него
                // сослаться, а sing-box отвергнет конфиг.
                continue;
            }
            $inbounds[$in['tag']] = $in;
        }
        foreach ($base as $tag => $skeleton) {
            if (!isset($inbounds[$tag])) {
                $inbounds[$tag] = $skeleton;
            }
        }
        // Reality-ветка vless-in: dormant (транспорт недоступен из меню), но
        // конфиг должен собираться, если паk участия переключили руками.
        if ($transport == 'Reality' && !empty($inbounds['vless-in'])) {
            $dest = $pac['reality']['destination'] ?? ($pac['reality']['domain'] ?? '') . ':443';
            $inbounds['vless-in']['tls'] = [
                'enabled'     => true,
                'server_name' => $pac['reality']['domain'] ?? '',
                'reality'     => [
                    'enabled'   => true,
                    'handshake' => [
                        'server'      => explode(':', $dest)[0],
                        'server_port' => (int) (explode(':', $dest)[1] ?? 443) ?: 443,
                    ],
                    'private_key' => $pac['reality']['privateKey'] ?? '',
                    'short_id'    => [$pac['reality']['shortId'] ?? ''],
                ],
            ];
            unset($inbounds['vless-in']['transport']);
        } else {
            // WS: путь зависит от hashbot, поэтому живёт в коде, а не в файле.
            // Если админ задал свой transport в файле — respect: не трогаем.
            if (!isset($inbounds['vless-in']['transport'])) {
                $inbounds['vless-in']['tls']       = ['enabled' => false];
                $inbounds['vless-in']['transport'] = ['type' => 'ws', 'path' => "/ws$hash"];
            }
        }
        // Пользователи — в известные теги. Наличие поля в файле не проверяем:
        // клиенты приходят из pac, и файл тут источник только для формы inbound'а.
        //
        // Имя пользователя в форматах называется по-разному: naive ждёт
        // "username", anytls и hysteria2 — "name". Раньше различие было
        // закодировано в ручной сборке каждого inbound'а и терялось при любом
        // рефакторинге; sing-box на этом падает с «unknown field "name"».
        if (isset($inbounds['vless-in'])) {
            $inbounds['vless-in']['users'] = $users;
        }
        if (isset($inbounds['naive-in'])) {
            $inbounds['naive-in']['users'] = array_map(
                fn ($u) => ['username' => $u['name'], 'password' => $u['password']],
                $protocolUsers
            );
        }
        foreach (['anytls-in', 'hysteria2-in'] as $tag) {
            if (isset($inbounds[$tag])) {
                $inbounds[$tag]['users'] = $protocolUsers;
            }
        }
        $sing['inbounds'] = array_values($inbounds);

        // ── experimental: merge, а не replace ──
        // clash_api/cache_file и прочие секции админа должны выживать. Поля,
        // которые бот обязан держать в актуальном состоянии (v2ray_api), он
        // переписывает — без них не работает статистика трафика.
        $exp = is_array($sing['experimental'] ?? null) ? $sing['experimental'] : [];
        $api = is_array($exp['v2ray_api'] ?? null) ? $exp['v2ray_api'] : [];
        // Теги для stats — из ФАКТИЧЕСКИХ inbound'ов: если админ удалил
        // hysteria2-in из файла, ссылка на него уронила бы check().
        $api['listen'] = $api['listen'] ?? '127.0.0.1:8080';
        $stats         = is_array($api['stats'] ?? null) ? $api['stats'] : [];
        $stats['enabled']   = true;
        $stats['inbounds']  = $this->singboxInboundTags($inbounds);
        $stats['outbounds'] = $stats['outbounds'] ?? ['direct'];
        $stats['users']     = array_values(array_unique(array_merge(
            array_column($users, 'name'),
            array_column($protocolUsers, 'name')
        )));
        $api['stats']    = $stats;
        $exp['v2ray_api'] = $api;
        $sing['experimental'] = $exp;

        // block/warp и endpoint считаются ЗДЕСЬ, а не берутся из pac: правила
        // ссылаются на тег "warp", и если сохранённые singboxRoutingRules
        // устарели (профиль появился/исчез после их записи), получился бы
        // конфиг со ссылкой на несуществующий endpoint — sing-box отверг бы
        // его целиком. Пересчёт на месте исключает такое расхождение.
        $built = $this->buildWarpBlockOutboundsRules($pac);
        // Служебный inbound warp-probe живёт в config/sing-server.json, как и
        // остальные: админ может поменять адрес/порт или убрать его вовсе.
        // Правило «probe → warp» бот добавляет только если inbound реально
        // есть И есть endpoint — иначе получилась бы ссылка на несуществующий
        // outbound/тег и sing-box отверг конфиг целиком.
        $inboundTags = array_column($sing['inbounds'], 'tag');
        $hasWarp     = !empty($built['endpoints']) && in_array('warp-probe', $inboundTags, true);

        $baseOutbounds = array_values(array_filter($sing['outbounds'] ?? [], fn($o) => ($o['tag'] ?? null) !== 'warp'));
        $sing['outbounds'] = array_merge($baseOutbounds, $pac['singboxOutbounds'] ?? []);

        // Endpoint'ы — из свежего расчёта (см. $built выше). Старые записи с
        // тегом warp вычищаем: шаблон из файла уже содержит его, а при
        // пересборке конфиг читает сам себя — без фильтра Warp задваивался бы.
        $sing['endpoints'] = array_values(array_filter($sing['endpoints'] ?? [], fn($e) => ($e['tag'] ?? null) !== 'warp'));
        $sing['endpoints'] = array_merge($sing['endpoints'], $built['endpoints']);

        // Удаляем из шаблона только правила, принадлежащие генерируемым
        // Warp-маршрутам. Пользовательские action:reject — политика админа,
        // она не зависит от наличия endpoint и должна сохраняться.
        $baseRules = array_values(array_filter(
            $sing['route']['rules'] ?? [],
            fn($r) => ($r['outbound'] ?? null) !== 'warp'
                && ($r['inbound'] ?? null) !== ['warp-probe']
        ));
        $sing['route']['rules'] = array_merge($built['rules'], $baseRules);
        // Пробный inbound всегда идёт в Warp, независимо от warplist: иначе
        // статус зависел бы от того, что админ вписал в списки.
        if ($hasWarp) {
            array_unshift($sing['route']['rules'], [
                'inbound'  => ['warp-probe'],
                'outbound' => 'warp',
            ]);
        }

        return $sing;
    }

// Теги сервисных inbound'ов (все, кроме служебного warp-probe): на них
// ссылается experimental.v2ray_api.stats.inbounds. Только реально
// существующие — ссылка на удалённый тег роняет check().
public function singboxInboundTags(array $inbounds): array
    {
        $tags = [];
        foreach ($inbounds as $in) {
            $tag = (string) ($in['tag'] ?? '');
            if ($tag !== '' && $tag !== 'warp-probe') {
                $tags[] = $tag;
            }
        }
        return $tags;
    }

// Дефолтные inbound'ы серверного конфига — «скелеты» без users. Основной
// источник теперь config/sing-server.json (он же backup-origin): там эти же
// объекты лежат целиком, админ может менять порты, padding_scheme, masquerade и
// добавлять свои inbound'ы. Словарь нужен как fallback:
//   1. старая установка после обновления — в её файле нового протокола нет, и
//      без подстановки она не получила бы его вообще;
//   2. пустой/битый файл — конфиг всё равно должен собраться.
// Файл побеждает: скелет применяется ТОЛЬКО к тегам, которых в файле нет,
// поэтому намеренно удалённый админом inbound не воскресает.
// users сюда не попадают никогда: это производные данные из pac.
public function defaultSingboxInbounds(): array
    {
        return [
            'vless-in' => [
                'type'        => 'vless',
                'tag'         => 'vless-in',
                'listen'      => '0.0.0.0',
                'listen_port' => 443,
                'multiplex'   => ['enabled' => true, 'padding' => true],
            ],
            'naive-in' => [
                'type'        => 'naive',
                'tag'         => 'naive-in',
                'listen'      => '0.0.0.0',
                'listen_port' => 8444,
                // TLS терминируется на ng: до sing-box доходит обычный HTTP/2
                // по TCP. QUIC(UDP)-листенер naive требует TLS всегда, поэтому
                // его нужно явно отключить, иначе sing-box не стартует.
                'network'     => 'tcp',
                'tls'         => ['enabled' => false],
            ],
            'anytls-in' => [
                'type'           => 'anytls',
                'tag'            => 'anytls-in',
                'listen'         => '0.0.0.0',
                'listen_port'    => 8445,
                'padding_scheme' => [
                    'stop=8',
                    '0=30-30',
                    '1=100-400',
                    '2=400-500,c,500-1000,c,500-1000,c,500-1000,c,500-1000',
                    '3=9-9,500-1000',
                    '4=500-1000',
                    '5=500-1000',
                    '6=500-1000',
                    '7=500-1000',
                ],
                'tls'            => ['enabled' => false],
            ],
            'hysteria2-in' => [
                'type'        => 'hysteria2',
                'tag'         => 'hysteria2-in',
                'listen'      => '0.0.0.0',
                'listen_port' => 443,
                // Чужой HTTP/3-запрос получает ответ сайта-обманки, а не отказ:
                // тот же внутренний сайт, что ng отдаёт Telemt как decoy. По IP,
                // а не по имени — в сетях включён IPv6, и DNS Docker отдал бы AAAA.
                'masquerade'  => 'http://10.10.0.2:8088',
                // Полосу, объявленную клиентом, не принимаем: иначе sing-box
                // переключается с BBR на Brutal, а тот намеренно игнорирует
                // сигналы перегрузки.
                'ignore_client_bandwidth' => true,
                'tls'         => [
                    'enabled'          => true,
                    'certificate_path' => '/certs/cert_public',
                    'key_path'         => '/certs/cert_private',
                ],
            ],
        ];
    }

public function addXrUser()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} example: Description:username:uuid:password, (description required, username/uuid/password auto-generated if omitted)",
            $this->input['message_id'],
            reply: 'Description:username:uuid:password,',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'addxrus',
            'args'           => [],
        ];
    }

public function renameXrUser($i)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} Enter Description",
            $this->input['message_id'],
            reply: 'Enter Description',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'renXrUs',
            'args'           => [$i],
        ];
    }

public function queryV2raySingboxStats($host = null)
    {
        // experimental.v2ray_api (тег with_v2ray_api) — v2ray-совместимый gRPC
        // StatsService; PHP не умеет gRPC/protobuf нативно, поэтому спрашиваем через
        // grpcurl (готовый gRPC-клиент, как curl, только для gRPC) с тем же
        // stats.proto, что и собранный sing-box — оба зашиты в образ sbx.
        // Пустой pattern в QueryStats — значит "отдай вообще все счётчики разом".
        // $host — та же нода, что и везде: без него idёт локальный sbx, с ним —
        // docker exec в sbx на удалённом хосте (см. ssh()).
        $out = $this->ssh("grpcurl -plaintext -import-path /etc/singbox -proto stats.proto -d '{}' 127.0.0.1:8080 v2ray.core.app.stats.command.StatsService/QueryStats", 'sbx', true, '/dev/null', $host);
        $json = json_decode($out, true);
        $result = ['users' => [], 'inbounds' => []];
        foreach ($json['stat'] ?? [] as $stat) {
            // Имена счётчиков вида "user>>>ИМЯ>>>traffic>>>uplink" / "...downlink",
            // аналогично для "inbound>>>ТЕГ>>>...".
            $parts = explode('>>>', $stat['name'] ?? '');
            if (count($parts) < 4 || !in_array($parts[0], ['user', 'inbound'])) {
                continue;
            }
            $key   = $parts[0] === 'user' ? 'users' : 'inbounds';
            $field = $parts[3] === 'uplink' ? 'upload' : 'download';
            $result[$key][$parts[1]][$field] = (int) ($stat['value'] ?? 0);
        }
        return $result;
    }

// Обнулить счётчики sing-box тем же v2ray-совместимым API, которым их читаем:
// QueryStats с reset=true возвращает текущие значения и тут же обнуляет их.
// Пустой pattern — все счётчики разом, "user>>>ИМЯ>>>" — только одного клиента.
//
// Почему не перезапуском, как было раньше: SIGHUP в sing-box 1.14 закрывает
// экземпляр вместе с соединениями ВСЕХ клиентов и обнуляет uptime — слишком
// дорого ради счётчиков. На Боте он к тому же не срабатывал вовсе:
// reloadSingbox() шлёт сигнал только когда изменился конфиг, а при сбросе
// статистики он не меняется, поэтому счётчики продолжали расти и возвращались
// в файл при следующем сборе.
public function resetSingboxCounters($pattern = '', $host = null)
    {
        $d = json_encode($pattern === '' ? ['reset' => true] : ['pattern' => $pattern, 'reset' => true]);
        $this->ssh(
            "grpcurl -plaintext -import-path /etc/singbox -proto stats.proto -d '$d' 127.0.0.1:8080 v2ray.core.app.stats.command.StatsService/QueryStats",
            'sbx',
            true,
            '/dev/null',
            $host,
        );
    }

public function getSingboxSysStats($host = null)
    {
        $out = $this->ssh("grpcurl -plaintext -import-path /etc/singbox -proto stats.proto -d '{}' 127.0.0.1:8080 v2ray.core.app.stats.command.StatsService/GetSysStats", 'sbx', true, '/dev/null', $host);
        // Регистр ключей в JSON-выдаче grpcurl под вопросом (поля в .proto — не
        // snake_case, а PascalCase, как есть) — приводим к нижнему регистру, чтобы
        // не гадать точное написание.
        return array_change_key_case(json_decode($out, true) ?: [], CASE_LOWER);
    }

public function getSingboxTotalTraffic($st)
    {
        // Верхнеуровневые $st['global']/$st['session'] нигде не заполняются
        // (только $st['inbounds'][tag][...] и $st['users'][i][...]) — total считаем
        // суммой по всем inbound'ам, а не читаем эти всегда-пустые ключи.
        $download = $upload = 0;
        foreach (['vless-in', 'naive-in', 'anytls-in', 'hysteria2-in'] as $tag) {
            $download += ($st['inbounds'][$tag]['global']['download'] ?? 0) + ($st['inbounds'][$tag]['session']['download'] ?? 0);
            $upload   += ($st['inbounds'][$tag]['global']['upload']   ?? 0) + ($st['inbounds'][$tag]['session']['upload']   ?? 0);
        }
        return [$download, $upload];
    }

public function singboxStatsUser()
    {
        // grpcurl лезет по ssh на sbx на каждый тик — держать это на общем
        // 10-секундном периоде cron() избыточно, обновляем раз в 90 секунд.
        if (!empty($this->time_singbox_stats) && (time() - $this->time_singbox_stats) < 90) {
            return;
        }
        $this->time_singbox_stats = time();
        $stats = $this->queryV2raySingboxStats();
        if (empty($stats['users']) && empty($stats['inbounds'])) {
            return;
        }
        $pac     = $this->getPacConf();
        $clients = $pac['singboxClients'] ?? [];
        $p       = $this->getSingboxStats();

        // Счётчики sing-box именованы по username, а $p['users'] (как уже читают
        // userXr()/sub()) индексирован числовой позицией клиента — сопоставляем.
        //
        // Счётчик sing-box меньше сохранённой сессии — значит, sing-box
        // перезапускали, и сохранить сессию перед этим было некому (перезапуск
        // контейнера, обновление бота, SIGHUP на ноде при синхронизации
        // пользователей). Раньше сессия просто затиралась новым, маленьким
        // значением, и её трафик пропадал; теперь переносится в накопленное.
        $take = function (array $entry, array $counters) {
            foreach (['download', 'upload'] as $dir) {
                $new = (int) ($counters[$dir] ?? 0);
                $old = (int) ($entry['session'][$dir] ?? 0);
                if ($new < $old) {
                    $entry['global'][$dir] = ($entry['global'][$dir] ?? 0) + $old;
                }
                $entry['session'][$dir] = $new;
            }
            return $entry;
        };
        foreach ($clients as $i => $client) {
            $name = $client['username'] ?? null;
            if ($name === null || !isset($stats['users'][$name])) {
                continue;
            }
            $p['users'][$i] = $take($p['users'][$i] ?? [], $stats['users'][$name]);
        }
        foreach ($stats['inbounds'] as $tag => $v) {
            $p['inbounds'][$tag] = $take($p['inbounds'][$tag] ?? [], $v);
        }
        $this->setSingboxStats($p);

        // Лимит трафика — по согласованному плану только уведомляем админа, без
        // автоотключения; limitNotified не даёт слать одно и то же уведомление
        // повторно, пока трафик не упадёт обратно ниже лимита (сброс статы и т.п.).
        $changed = false;
        require dirname(__DIR__) . '/config.php';
        foreach ($clients as $i => $client) {
            if (empty($client['trafficlimit'])) {
                continue;
            }
            // Трафик — по всем серверам: Бот и ноды (userTraffic()).
            [$down, $up] = $this->userTraffic($i);
            $total        = $down + $up;
            if ($total >= $client['trafficlimit'] && empty($client['limitNotified'])) {
                $label = $client['description'] ?? ($client['username'] ?? $i);
                foreach ($c['admin'] as $admin) {
                    $this->send($admin, "$label: traffic limit exceeded (" . $this->getBytes($total) . ")");
                }
                $clients[$i]['limitNotified'] = true;
                $changed = true;
            } elseif ($total < $client['trafficlimit'] && !empty($client['limitNotified'])) {
                $clients[$i]['limitNotified'] = false;
                $changed = true;
            }
        }
        if ($changed) {
            // Пишем ТОЛЬКО флаги limitNotified, а не весь $pac, снятый в начале
            // функции. Между тем чтением и этой записью успели отработать
            // queryV2raySingboxStats() (grpcurl по ssh) и рассылка админам —
            // секунды, за которые админ вполне мог добавить юзера или поменять
            // настройку через меню. Запись всего снимка целиком такую правку
            // молча откатывала.
            // Ключ — id клиента, а не его индекс: restartSingbox() прогоняет
            // список через array_values(), так что удаление пользователя
            // сдвигает все индексы после него, и флаг по индексу уехал бы на
            // чужого клиента. id (uuid) при этом стабилен.
            $flags = [];
            foreach ($clients as $client) {
                if (array_key_exists('limitNotified', $client) && !empty($client['id'])) {
                    $flags[$client['id']] = $client['limitNotified'];
                }
            }
            $this->updatePacConf(function ($conf) use ($flags) {
                foreach ($conf['singboxClients'] ?? [] as $i => $client) {
                    $id = $client['id'] ?? null;
                    // Клиента могли удалить, пока мы считали статистику — тогда
                    // его id тут просто не встретится, и создавать запись
                    // заново не нужно.
                    if ($id !== null && array_key_exists($id, $flags)) {
                        $conf['singboxClients'][$i]['limitNotified'] = $flags[$id];
                    }
                }
                return $conf;
            });
        }
    }

public function checkResetSingboxStats()
    {
        // Решение + отметка времени атомарно (см. checkBackup()): отметка тут
        // — единственное, что не даёт сбросить статистику дважды, а сам сброс
        // и рассылка админам долгие и идут уже снаружи блокировки.
        $due      = false;
        $dueNodes = [];
        $this->updatePacConf(function ($pac) use (&$due, &$dueNodes) {
            $now    = time();
            $start  = strtotime('first day of previous month midnight');
            $period = strtotime('1 month', 0);
            if (empty($start) || empty($period) || $now < $start) {
                return null;
            }
            // Ближайшее прошедшее первое число месяца.
            $lastScheduledReset = $start + (floor(($now - $start) / $period) * $period);
            $changed = false;
            if (!empty($pac['reset_monthly']) && ($pac['last_reset_singbox_time'] ?? 0) < $lastScheduledReset) {
                $pac['last_reset_singbox_time'] = $now;
                $due     = true;
                $changed = true;
            }
            // У каждой ноды свой переключатель и своя отметка — сброс у них
            // раздельный, как и ручной.
            foreach ($pac['nodes'] ?? [] as $id => $node) {
                if (empty($node['reset_monthly']) || ($node['last_reset_singbox_time'] ?? 0) >= $lastScheduledReset) {
                    continue;
                }
                $pac['nodes'][$id]['last_reset_singbox_time'] = $now;
                $dueNodes[] = $id;
                $changed    = true;
            }
            return $changed ? $pac : null;
        });
        if (empty($due) && empty($dueNodes)) {
            return;
        }
        require dirname(__DIR__) . '/config.php';
        if ($due) {
            $st = $this->getSingboxStats();
            [$download, $upload] = $this->getSingboxTotalTraffic($st);
            $this->resetXrStats(1);
            foreach ($c['admin'] ?? [] as $admin) {
                $this->send($admin, "vless: monthly traffic ↓{$this->getBytes($download)} ↑{$this->getBytes($upload)}, stats reset");
            }
        }
        foreach ($dueNodes as $id) {
            $node = $this->getNode($id);
            if (empty($node)) {
                continue;
            }
            $ok = empty($node['off']) && !empty($node['ip'])
                && $this->nodeConsole($node['ip'], 'resetUserTraffic', '') === 'ok';
            $this->updateJsonLocked('/config/nodes_traffic.json', function ($t) use ($id, $ok) {
                $e          = $t[$id] ?? [];
                $e['users'] = [];
                if (!$ok) {
                    $e['pending'] = $this->mergeTrafficReset($e['pending'] ?? [], '');
                }
                $t[$id] = $e;
                return $t;
            });
            foreach ($c['admin'] ?? [] as $admin) {
                $this->send($admin, "{$node['label']}: monthly stats reset" . ($ok ? '' : ' (нода недоступна, сброс отложен)'));
            }
        }
    }

public function shutdownClientXr()
    {
        try {
            $c = $this->getSingbox();
            foreach ($c['inbounds'][0]['settings']['clients'] as $k => $v) {
                if (!empty($v['time']) && ($v['time'] < time())) {
                    $this->switchXr($k, 1);
                }
            }
        } catch (Exception $e) {
        }
    }

public function dw($u, $t)
    {
        $pac                    = $this->getPacConf();
        $c                      = $this->getSingbox()['inbounds'][0]['settings']['clients'][$u];
        $_GET['s']              = $c['id'];
        $_GET['t']              = $t;
        $_SERVER['SERVER_NAME'] = $this->getDomain($pac['transport'] != 'Reality');
        $conf                   = $this->subscription(1);
        $this->sendFile($this->input['from'], new CURLStringFile($conf, $c['username'] . ($t == 'cl' ? '_mihomo.yaml' :($t == 'si' ? '_singbox.json' : '_xray.json'))));
    }

public function timerXr($k)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter time, example: +1 month or 2026-12-31 23:59:59",
            $this->input['message_id'],
            reply: 'example: +1 month or 2026-12-31 23:59:59',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'setTimerXr',
            'args'          => [$k],
        ];
    }

public function limitXr($i)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter traffic limit in GB, example: 50 (0 to disable)",
            $this->input['message_id'],
            reply: 'example: 50 (0 to disable)',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'setLimitXr',
            'args'          => [$i],
        ];
    }

public function setLimitXr($gb, $i)
    {
        $c  = $this->getSingbox();
        $gb = (float) $gb;
        if (empty($gb)) {
            unset($c['inbounds'][0]['settings']['clients'][$i]['trafficlimit']);
            unset($c['inbounds'][0]['settings']['clients'][$i]['limitNotified']);
        } else {
            $c['inbounds'][0]['settings']['clients'][$i]['trafficlimit']  = (int) round($gb * 1024 ** 3);
            $c['inbounds'][0]['settings']['clients'][$i]['limitNotified'] = false;
        }
        $this->restartSingbox($c, 1);
        $this->userXr($i);
    }

public function backXtlsList($type, $page = 0)
    {
        switch ($type) {
            case 'includelist':
                $this->xtlsproxy($page);
                break;
            case 'blocklist':
                $this->singboxUpdateRules();
                $this->xtlsblock($page);
                break;
            case 'warplist':
                $this->singboxUpdateRules();
                $this->xtlswarp($page);
                break;
            case 'processlist':
                $this->xtlsprocess($page);
                break;
            case 'packagelist':
                $this->xtlsapp($page);
                break;
            case 'subnetlist':
                $this->xtlssubnet($page);
                break;
            case 'rulessetlist':
                $this->xtlsrulesset($page);
                break;
        }
    }

public function buildWarpBlockOutboundsRules($pac)
    {
        // Общая логика для main (singboxUpdateRules()) и для ноды (applyUsers()) —
        // blocklist/warplist синкаются на ноду вместе со списком клиентов
        // (nodeSyncUsersSilent()), и каждая нода собирает block/warp у себя.
        //
        // Warp — не socks-outbound на microsocks, а endpoint типа wireguard:
        // туннель поднимает сам sing-box (userspace-стек, без tun и NET_ADMIN),
        // поэтому UDP идёт нативно, а маршрута «мимо туннеля» не существует.
        // Endpoint собирается из профиля wgcf в config/warp; регистрацию
        // аккаунта (wgcf register/update) делает warpEnsureProfile().
        $toIpCidr = function ($k) {
            if (preg_match('~^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(/\d{1,2})?$~', $k, $m)) {
                return $k . (empty($m[1]) ? '/32' : '');
            }
            return null;
        };
        // block — не outbound (в sing-box его смысла нет, современная схема —
        // action:"reject" прямо на правиле: https://sing-box.sagernet.org/
        // configuration/route/rule_action/#reject), warp — endpoint, поэтому у
        // них разные "довески" к правилу.
        $buildRules = function (array $list, array $extra) use ($toIpCidr) {
            $domains = $ips = [];
            foreach (array_filter($list) as $k => $v) {
                $cidr = $toIpCidr($k);
                if ($cidr !== null) {
                    $ips[] = $cidr;
                } else {
                    $domains[] = $k;
                }
            }
            $rules = [];
            if (!empty($domains)) {
                $rules[] = array_merge(['domain_suffix' => $domains], $extra);
            }
            if (!empty($ips)) {
                $rules[] = array_merge(['ip_cidr' => $ips], $extra);
            }
            return $rules;
        };

        $endpoint = $this->warpEndpoint();
        // Endpoint эмитится всегда, когда есть профиль wgcf: правила из
        // warplist ссылаются на тег "warp" и без endpoint'а sing-box отверг бы
        // весь конфиг. Профиля нет только пока регистрация в Cloudflare не
        // прошла (см. warpEnsureProfile()); в этом состоянии правила
        // переводятся в reject — «Warp недоступен» значит «заблокировано», а
        // не «выпустить напрямую с IP сервера».
        $warpExtra = $endpoint !== null ? ['outbound' => 'warp'] : ['action' => 'reject'];

        return [
            'endpoints' => $endpoint !== null ? [$endpoint] : [],
            // Оставлено для совместимости с callers, которые пишут
            // pac['singboxOutbounds']: своих outbound'ов у Warp больше нет.
            'outbounds' => [],
            'rules'     => array_merge(
                $buildRules($pac['blocklist'] ?? [], ['action' => 'reject']),
                $buildRules($pac['warplist'] ?? [], $warpExtra),
            ),
        ];
    }

// Профиль wgcf, из которого собирается endpoint. v4-версия — приоритет:
// в ней уже вырезан IPv6, который Warp на большинстве VPS не поднимает.
public function warpProfile(): string
    {
        foreach (['/config/warp/wgcf-profile-v4.conf', '/config/warp/wgcf-profile.conf', '/config/warp/profile.conf'] as $path) {
            if (is_file($path)) {
                $raw = (string) @file_get_contents($path);
                if ($raw !== '') {
                    return $raw;
                }
            }
        }
        return '';
    }

// endpoint wireguard для sing-box из профиля wgcf. null — профиля нет или в
// нём не хватает ключей: тогда Warp считается выключенным (правила → reject).
// reserved не нужен: аккаунт регистрирует wgcf, а не Warp-приложение.
// Endpoint wireguard для Warp. Шаблон берётся из config/sing-server.json
// (`endpoints[tag=warp]`), а динамические значения подставляются из профиля
// wgcf. Так в файле настраиваются mtu, keepalive, allowed_ips и адрес
// Cloudflare, а в коде остаётся только то, что действительно меняется на
// каждой установке (ключи и выданный Cloudflare адрес).
//
// Плейсхолдеры (см. user_guide.md):
//   ~warp_address~          — выданный Cloudflare адрес интерфейса
//   ~warp_private_key~      — приватный ключ WireGuard
//   ~warp_peer_host~        — endpoint Cloudflare (хост; порт отдельным полем)
//   ~warp_peer_public_key~  — публичный ключ Cloudflare
//
// null — профиля нет или шаблон не заполнен: тогда endpoint не эмитится, а
// правила warplist становятся reject (не direct — иначе утечка с реального IP).
public function warpEndpoint()
    {
        $raw = $this->warpProfile();
        if ($raw === '') {
            return null;
        }
        $get = function (string $re, string $subject) {
            return preg_match($re, $subject, $m) ? trim($m[1]) : '';
        };
        $private = $get('~^PrivateKey\s*=\s*(\S+)~m', $raw);
        // В профиле wgcf адрес пишется списком: "172.16.0.2/32, fd01::2/128".
        // Берём только первую (IPv4) часть — endpoint заявляет один address,
        // а IPv6 в v4-профиле уже вырезан; regex останавливается на запятой.
        $address = $get('~^Address\s*=\s*([^,\r\n]+)~m', $raw);
        // Параметры peer'а — только из секции [Peer]: в [Interface] тоже есть
        // строки вида Address/PrivateKey, и поиск по всему файлу их перепутает.
        $peer   = preg_match('~^\[Peer\](.*)$~ms', $raw, $m) ? $m[1] : '';
        $public = $get('~^PublicKey\s*=\s*(\S+)~m', $peer);
        $host   = '';
        if (preg_match('~^Endpoint\s*=\s*(\S+)~m', $peer, $e)) {
            $host = explode(':', trim($e[1]))[0];
        }
        if ($private === '' || $public === '' || $address === '' || $host === '') {
            return null;
        }

        $map = [
            '~warp_address~'         => $address,
            '~warp_private_key~'     => $private,
            '~warp_peer_host~'       => $host,
            '~warp_peer_public_key~' => $public,
        ];

        // Шаблон из файла. Нет шаблона (старая установка / админ удалил) —
        // собираем минимальный встроенный, чтобы Warp не пропал после
        // обновления.
        $file = json_decode(@file_get_contents('/config/sing-server.json') ?: '', true) ?: [];
        $tpl  = null;
        foreach ($file['endpoints'] ?? [] as $ep) {
            if (($ep['tag'] ?? null) === 'warp') {
                $tpl = $ep;
                break;
            }
        }
        if ($tpl === null) {
            $tpl = [
                'type'        => 'wireguard',
                'tag'         => 'warp',
                'mtu'         => 1280,
                'address'     => ['~warp_address~'],
                'private_key' => '~warp_private_key~',
                'peers'       => [[
                    'address'    => '~warp_peer_host~',
                    'port'       => 2408,
                    'public_key' => '~warp_peer_public_key~',
                    'allowed_ips' => ['0.0.0.0/0'],
                    'persistent_keepalive_interval' => 25,
                ]],
            ];
        }

        $json = strtr(json_encode($tpl, JSON_UNESCAPED_SLASHES), $map);
        // Остались незаполненные плейсхолдеры — шаблон неполный. Endpoint с
        // литералом "~warp_..." sing-box отвергнет, поэтому считаем Warp
        // недоступным (правила → reject), а не отдаём битый конфиг.
        if (str_contains($json, '~warp_')) {
            return null;
        }
        $ep = json_decode($json, true);
        if (!is_array($ep)) {
            return null;
        }
        $ep['type'] = 'wireguard';
        $ep['tag']  = 'warp';
        return $ep;
    }

public function singboxUpdateRules()
    {
        $c     = $this->getPacConf();
        $xr    = $this->getSingbox();
        $built = $this->buildWarpBlockOutboundsRules($c);
        // Храним в pac то, что соберётся в конфиг: правила (block+warp) и
        // endpoint. buildSingboxConfig() домонтирует их к базе из
        // sing-server.json.
        $this->updatePacConf(function ($pac) use ($built) {
            $pac['singboxRoutingRules'] = $built['rules'];
            $pac['singboxEndpoints']    = $built['endpoints'];
            unset($pac['singboxOutbounds'], $pac['warpoff']);
            return $pac;
        });
        return $this->reloadSingbox($this->buildSingboxConfig($this->getPacConf()));
    }

public function xtlsblock($page = 0)
    {
        $text[] = $this->i18n('menu') . " -> " . $this->i18n('vless') . ' -> ' . $this->i18n('routes') . ' -> ' . $this->i18n('block list title');

        [$data] = $this->listPac('blocklist', $page, 'xtlsblock');
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

public function xtlswarp($page = 0)
    {
        $text[] = $this->i18n('menu') . " -> " . $this->i18n('vless') . ' -> ' . $this->i18n('routes') . ' -> ' . $this->i18n('warp list title');

        [$data] = $this->listPac('warplist', $page, 'xtlswarp');
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

public function xtlsproxy($page = 0)
    {
        $_SESSION['proxylistentry'] = 1;
        $p = $this->getPacConf();
        $text[] = $this->i18n('menu') . " -> " . $this->i18n('vless') . ' -> ' . $this->i18n('routes') . ' -> ' . $this->i18n('proxy list title');
        [$data] = $this->listPac('includelist', $page, 'xtlsproxy');
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

public function xtlsapp($page = 0)
    {
        $text[] = $this->i18n('menu') . " -> " . $this->i18n('vless') . ' -> ' . $this->i18n('routes') . ' -> ' . $this->i18n('package list title');

        [$data] = $this->listPac('packagelist', $page, 'xtlsapp');
        $p      = $this->getPacConf();
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

public function xtlsprocess($page = 0)
    {
        $text[] = $this->i18n('menu') . " -> " . $this->i18n('vless') . ' -> ' . $this->i18n('routes') . ' -> ' . $this->i18n('process list title');

        [$data] = $this->listPac('processlist', $page, 'xtlsprocess');
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

public function xtlssubnet($page = 0)
    {
        $text[] = $this->i18n('menu') . " -> " . $this->i18n('vless') . ' -> ' . $this->i18n('routes') . ' -> ' . $this->i18n('subnet title');

        [$data] = $this->listPac('subnetlist', $page, 'xtlssubnet');
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

public function xtlsrulesset($page = 0)
    {
        $text[] = $this->i18n('menu') . " -> " . $this->i18n('vless') . ' -> ' . $this->i18n('routes') . ' -> ' . $this->i18n('rulesset list title');

        [$data, $tmp] = $this->listPac('rulessetlist', $page, 'xtlsrulesset', 1);
        $text = array_merge($text, $tmp ?: []);
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

public function switchMonthlyStats()
    {
        $c = $this->getPacConf();
        $c['reset_monthly'] = $c['reset_monthly'] ? 0 : 1;
        $this->setPacConf($c);
        $this->statsMenu();
    }

public function linkVless($i, $s = false)
    {
        $c      = $this->getSingbox();
        $pac    = $this->getPacConf();
        $domain = $this->getDomain(($pac['transport'] ?? null) != 'Reality');
        $scheme = empty($this->nginxGetTypeCert()) ? 'http' : 'https';
        $hash   = $this->getHashBot();
        $si     = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
            'h' => $hash,
            't' => 'si',
            's' => $c['inbounds'][0]['settings']['clients'][$i]['id'],
        ]));
        $v2     = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
            'h' => $hash,
            't' => 's',
            's' => $c['inbounds'][0]['settings']['clients'][$i]['id'],
        ]));
        $cl     = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
            'h' => $hash,
            't' => 'cl',
            's' => $c['inbounds'][0]['settings']['clients'][$i]['id'],
        ]));

        switch ($s) {
            case 1:
                // Раньше тут была обёртка v2rayng://install-config — теперь QR
                // Xray показывает голую ссылку на xray-json, без привязки к
                // конкретному клиенту (см. userXr()).
                return $v2;
            case 2:
                return "sing-box://import-remote-profile/?url={$si}#{$c['inbounds'][0]['settings']['clients'][$i]['username']}";
            case 3:
                return "clash://install-config/?url=$cl&overwrite=no&name={$c['inbounds'][0]['settings']['clients'][$i]['username']}";

            default:
                switch ($pac['transport'] ?? null) {
                    case 'Reality':
                        $link = "vless://{$c['inbounds'][0]['settings']['clients'][$i]['id']}@$domain:443"
                                    . "?security=reality"
                                    . "&sni={$c['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0]}"
                                    . "&fp=chrome&pbk={$pac['reality']['publicKey']}"
                                    . "&sid={$c['inbounds'][0]['streamSettings']['realitySettings']['shortIds'][0]}"
                                    . "&type=tcp"
                                    . "&flow=xtls-rprx-vision"
                                    . "#{$c['inbounds'][0]['settings']['clients'][$i]['username']}";
                        break;

                    default:
                        $link =  "vless://{$c['inbounds'][0]['settings']['clients'][$i]['id']}@$domain:443"
                                    . "?flow="
                                    . "&path=%2Fws$hash"
                                    . "&security=tls"
                                    . "&sni=$domain"
                                    . "&fp=chrome"
                                    . "&type=ws"
                                    . "#{$c['inbounds'][0]['settings']['clients'][$i]['username']}";
                        break;
                }
                return $link;

        }
    }

public function happSubUrl($uid)
    {
        $pac    = $this->getPacConf();
        $domain = $this->getDomain(($pac['transport'] ?? null) != 'Reality');
        $scheme = empty($this->nginxGetTypeCert()) ? 'http' : 'https';
        $hash   = $this->getHashBot();
        return "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
            'h' => $hash,
            't' => 'hp',
            's' => $uid,
        ]));
    }

public function buildHappRouting($pac)
    {
        $c                 = json_decode(file_get_contents('/config/happ_routing.json'), true);
        $c['LastUpdated']  = date('Y-m-d');
        foreach (array_keys(array_filter(($pac['blocklist'] ?? null) ?: [])) as $d) {
            $c['BlockSites'][] = $d;
        }
        foreach (array_keys(array_filter(($pac['includelist'] ?? null) ?: [])) as $d) {
            $c['ProxySites'][] = $d;
        }
        foreach (array_keys(array_filter(($pac['warplist'] ?? null) ?: [])) as $d) {
            $c['ProxySites'][] = $d;
        }
        foreach (array_keys(array_filter(($pac['subnetlist'] ?? null) ?: [])) as $d) {
            $c['ProxyIp'][] = $d;
        }
        return base64_encode(json_encode($c, JSON_UNESCAPED_SLASHES));
    }

public function buildHappLinks($domain, $hash, $uid, $password)
    {
        // Своего selector/urltest у Happ нет — просто список ссылок, клиент
        // сам умеет пинговать/переключаться между ними в своём UI.
        $servers = !empty($this->getNodes())
            ? $this->getSubscriptionServers()
            : [['tag' => null, 'domain' => $domain, 'hash' => $hash, 'isMain' => true]];

        $lines = [];
        foreach ($servers as $s) {
            // Для main берём тот же $domain/$hash, что уже посчитан выше
            // (учитывает ?cdn= оверрайд) — у getSubscriptionServers() для
            // main это сырой pac['domain'], без CDN-подмены.
            $d      = !empty($s['isMain']) ? $domain : $s['domain'];
            $h      = !empty($s['isMain']) ? $hash : $s['hash'];
            $prefix = $s['tag'] ? "{$s['tag']}|" : '';
            $wspath = rawurlencode("/ws{$h}");
            $lines[] = "vless://{$uid}@{$d}:443"
                . "?flow=&path={$wspath}&security=tls&sni={$d}&fp=chrome&type=ws"
                . "#{$prefix}Vless";
            $lines[] = "hysteria2://{$password}@{$d}:443/"
                . "?insecure=0&sni={$d}"
                . "#{$prefix}HY2";
        }
        return implode("\n", $lines);
    }

public function delxr($i)
    {
        $r  = $this->getSingbox();
        $st = $this->getSingboxStats();
        foreach ($r['inbounds'][0]['settings']['clients'] as $k => $v) {
            if ($i == $k) {
                unset($r['inbounds'][0]['settings']['clients'][$k]);
                unset($st['users'][$k]);
                // Клиенты и статистика связаны только позицией в массиве
                // ($st['users'][$i] читают sub()/userXr()/statsMenu()), а
                // restartSingbox() ниже прогоняет список клиентов через
                // array_values() — то есть после удаления все, кто был правее,
                // сдвигаются на единицу влево. Ключи $st['users'] так сами не
                // сдвигались, и накопленный трафик ($p['users'][$k]['global'],
                // см. BotCoreTrait) уезжал на соседнего пользователя: один
                // показывал чужой расход, следующий — нули.
                //
                // Сдвигаем ключи вручную, а не array_values(): массив разрежен
                // (у пользователя без трафика записи ещё нет), и array_values()
                // схлопнул бы дыры, перепутав всё окончательно.
                $users = [];
                foreach ($st['users'] ?? [] as $u => $v) {
                    $users[$u > $k ? $u - 1 : $u] = $v;
                }
                $st['users'] = $users;
                $this->setSingboxStats($st);
                $this->restartSingbox($r);
                break;
            }
        }
        $this->users();
    }

public function addxrus($users)
    {
        $c     = $this->getSingbox();
        $p     = $this->getPacConf();
        $users = array_map(fn ($e) => trim($e), explode(',', $users));
        $users = array_map(fn ($e) => explode(':', $e), $users);
        // Заполняются только в цикле по существующим пользователям — у первого
        // пользователя на свежей установке их иначе просто не было.
        $uuids = $usernames = [];
        foreach ($c['inbounds'][0]['settings']['clients'] as $k => $v) {
            $uuids[]     = $v['id'];
            $usernames[] = $v['username'];
        }
        foreach ($users as $user) {
            $description = $user[0] ?? '';
            $username    = $user[1] ?? '';
            $uuid        = $user[2] ?? '';
            $password    = $user[3] ?? '';
            if ($description === '') {
                $this->send($this->input['chat'], 'description is required');
                return $this->users();
            }
            // username — 8-символьный hex (буквы+цифры), тот же принцип анти-фингерпринта,
            // что и у naiveSubdomain/anytlsSubdomain: он же naive-username, он же имя конфига.
            $username = $username ?: bin2hex(random_bytes(4));
            $uuid     = $uuid ?: trim($this->ssh('sing-box generate uuid', 'sbx'));
            $password = $password ?: trim($this->ssh('openssl rand -base64 16', 'sbx'));
            if (in_array($uuid, $uuids ?: []) || in_array($username, $usernames ?: [])) {
                $this->send($this->input['chat'], "user {$username} already exists");
                return $this->users();
            }
            $client = [
                'id'          => $uuid,
                'username'    => $username,
                'description' => $description,
                'password'    => $password,
            ];
            if (($p['transport'] ?? null) == 'Reality') {
                $client['flow'] = 'xtls-rprx-vision';
            }
            $c['inbounds'][0]['settings']['clients'][] = $client;
        }
        $this->restartSingbox($c);
        if (count($users) == 1) {
            $this->userXr(count($c['inbounds'][0]['settings']['clients']) - 1);
        } else {
            $this->users();
        }
    }

public function setTimerXr($time, $i)
    {
        $c = $this->getSingbox();
        if (empty($time)) {
            unset($c['inbounds'][0]['settings']['clients'][$i]['time']);
        } else {
            $time = strtotime($time);
            if ($time === false) {
                $this->send($this->input['chat'], 'wrong format');
                return;
            }
            $c['inbounds'][0]['settings']['clients'][$i]['time'] = $time;
        }
        $this->restartSingbox($c, 1);
        if (!empty($c['inbounds'][0]['settings']['clients'][$i]['off'])) {
            $this->switchXr($i, 0, 1);
        } else {
            $this->userXr($i);
        }
    }

public function switchXr($i, $nm = 0, $time = false)
    {
        $c = $this->getSingbox();
        if (empty($time)) {
            unset($c['inbounds'][0]['settings']['clients'][$i]['time']);
        }
        if (empty($c['inbounds'][0]['settings']['clients'][$i]['off'])) {
            $c['inbounds'][0]['settings']['clients'][$i]['off'] = $c['inbounds'][0]['settings']['clients'][$i]['id'];
            $c['inbounds'][0]['settings']['clients'][$i]['id']  = trim($this->ssh('sing-box generate uuid', 'sbx'));
        } else {
            $c['inbounds'][0]['settings']['clients'][$i]['id'] = $c['inbounds'][0]['settings']['clients'][$i]['off'];
            unset($c['inbounds'][0]['settings']['clients'][$i]['off']);
        }
        $this->restartSingbox($c);
        if (empty($nm)) {
            $this->userXr($i);
        }
    }

public function renXrUs($name, $i)
    {
        $c = $this->getSingbox();
        $c['inbounds'][0]['settings']['clients'][$i]['description'] = $name;
        $this->restartSingbox($c);
        $this->userXr($i);
    }

public function getSingboxStats()
    {
        // Файл создаётся только первым setSingboxStats() — до него его нет.
        return json_decode(@file_get_contents('/config/singbox.stats') ?: '', true) ?: [];
    }

public function setSingboxStats($x)
    {
        file_put_contents('/config/singbox.stats', json_encode($x));
    }

// Сброс одного пользователя идёт и по нодам: его итог в карточке — сумма
// "Бот + ноды", и обнулять половину слагаемых незачем. Это не противоречит
// раздельному сбросу всей статистики: там речь про счётчики сервера, здесь —
// про одного клиента.
public function resetXrUser($i)
    {
        $name = $this->getSingbox()['inbounds'][0]['settings']['clients'][$i]['username'] ?? null;
        if ($name !== null) {
            $this->resetSingboxCounters("user>>>{$name}>>>");
            $this->nodesTrafficReset($name);
        }
        $c = $this->getSingboxStats();
        unset($c['users'][$i]);
        $this->setSingboxStats($c);
        $this->userXr($i);
    }

// Сброс статистики только Бота: у каждой ноды своя кнопка на её экране.
public function resetXrStats($nomenu = false)
    {
        // Порядок важен: сначала обнуляем счётчики, потом чистим файл. Если
        // сделать наоборот, сборщик между двумя шагами увидит счётчик больше
        // пустой сессии и ничего не заметит, а вот при обратном порядке он
        // увидел бы "счётчик меньше сохранённого", счёл это перезапуском и
        // перенёс старую сессию в накопленное — трафик вернулся бы.
        $this->resetSingboxCounters();
        $this->setSingboxStats([]);
        if (empty($nomenu)) {
            $this->statsMenu();
        }
    }

public function statsMenu()
    {
        $st   = $this->getSingboxStats();
        $sys  = $this->getSingboxSysStats();
        $host = $this->getHostStats();
        $conf = $this->getPacConf();

        $text[] = $this->i18n('menu') . " -> " . $this->i18n('vless') . ' -> ' . $this->i18n('stats');
        $text[] = '';
        $text[] = '<blockquote>';
        $text[] = '<b>' . $this->i18n('system') . '</b>';
        $text[] = $this->hostMetricsText($host);
        $text[] = 'Sing-box uptime: ' . $this->formatUptime($sys['uptime'] ?? 0);
        $text[] = 'Sing-box memory: ' . $this->getMB($sys['alloc'] ?? 0);
        $text[] = '</blockquote>';
        $text[] = '<blockquote>';
        $text[] = '<b>Traffic</b>';
        [$totalDownload, $totalUpload] = $this->getSingboxTotalTraffic($st);
        $text[] = "{$this->i18n('total')}: ↓{$this->getBytes($totalDownload)} ↑{$this->getBytes($totalUpload)}";
        foreach ([
            'vless-in'     => 'Vless',
            'naive-in'     => 'Naive',
            'anytls-in'    => 'Anytls',
            'hysteria2-in' => 'Hysteria2',
        ] as $tag => $label) {
            $download = ($st['inbounds'][$tag]['global']['download'] ?? 0) + ($st['inbounds'][$tag]['session']['download'] ?? 0);
            $upload   = ($st['inbounds'][$tag]['global']['upload']   ?? 0) + ($st['inbounds'][$tag]['session']['upload']   ?? 0);
            $text[]   = "$label: ↓{$this->getBytes($download)} ↑{$this->getBytes($upload)}";
        }
        $text[] = '</blockquote>';

        $data[] = [
            [
                'text'          => $this->i18n('reset stats'),
                'callback_data' => "/resetXrStats",
            ],
            [
                'text'          => $this->i18n(!empty($conf['reset_monthly']) ? 'on' : 'off') . ' Reset monthly',
                'callback_data' => "/switchMonthlyStats",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/singbox",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

public function listXr($i)
    {
        $c = $this->getPacConf();
        $c['xtlslist'] = $i;
        $this->setPacConf($c);
        $this->users();
    }

public function templateAdd($type)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} send the template file:",
            $this->input['message_id'],
            reply: 'send the template file:',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'addTemplate',
            'args'           => [$type],
        ];
    }

public function templateCopy($type)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} send the template name",
            $this->input['message_id'],
            reply: 'send the template name',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'copyTemplate',
            'args'           => [$type],
        ];
    }

public function addTemplate($n, $type)
    {
        if (empty($this->input['caption'])) {
            $this->send($this->input['chat'], 'empty name');
            return;
        }
        // 'origin' — не обычное имя: saveTemplate() на нём уходит в ветку записи
        // файла /config/{type}.json. Шаблон с таким именем создался бы в pac, в
        // списке бы отображался, но правка из редактора молча перезаписывала бы
        // origin, а сам шаблон оставался прежним.
        if ($this->input['caption'] === 'origin') {
            $this->send($this->input['chat'], 'name "origin" is reserved');
            return;
        }
        $r    = $this->request('getFile', ['file_id' => $this->input['file_id']]);
        $body = @file_get_contents($this->file . $r['result']['file_path']);
        $json = json_decode($body ?: '', true);
        // Была проверка `$json === false`, а она не срабатывает: json_decode()
        // на битом JSON возвращает null (false — только на строке "false"). Файл
        // со сломанным JSON проходил насквозь, и в pac сохранялся null вместо
        // шаблона — причём бот рапортовал, что шаблон добавлен. Тот же баг был в
        // saveTemplate(), тут он просто во втором месте.
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($json)) {
            $this->send($this->input['chat'], 'wrong format');
            return;
        }
        $pac = $this->getPacConf();
        $pac["{$type}templates"][$this->input['caption']] = $json;
        $this->setPacConf($pac);
        $this->templates($type);
    }

public function saveTemplate($name, $type, $json)
    {
        // Проверка была `json_decode($json, true) === false`, и она не работала:
        // на битом JSON json_decode() возвращает null, а false — только на
        // строке "false". То есть отсеивался ровно один валидный вход, а любой
        // сломанный JSON проходил насквозь: для 'origin' в /config/{type}.json
        // писалось json_encode(null), файл затирался строкой "null", и при этом
        // редактор показывал "success". Одна опечатка в JSON-редакторе убивала
        // origin-шаблон sing-box или mihomo.
        $decoded = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return [
                'status'  => false,
                'message' => 'wrong format',
            ];
        }
        // $type приходит из POST и подставляется прямо в путь — тот же белый
        // список, что и в index.php (см. "/templates xray|sing|clash"). Без него
        // это запись произвольного .json в контейнере, например /app/apps.json,
        // откуда страница подписки берёт ссылки на скачивание приложений.
        if (!in_array($type, ['xray', 'sing', 'clash'], true)) {
            return [
                'status'  => false,
                'message' => 'wrong type',
            ];
        }
        $pac = $this->getPacConf();
        switch ($name) {
            case 'origin':
                file_put_contents("/config/$type.json", json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                break;

            default:
                $pac["{$type}templates"][$name] = $decoded;
                break;
        }
        $this->setPacConf($pac);
        return [
            'status' => true,
        ];
    }

public function delTemplate($type, $name)
    {
        $pac = $this->getPacConf();
        unset($pac["{$type}templates"][base64_decode($name)]);
        $this->setPacConf($pac);
        $this->templates($type);
    }

public function copyTemplate($name, $type)
    {
        $name = trim($name);
        // См. addTemplate(): 'origin' зарезервировано, saveTemplate() на этом
        // имени пишет в файл /config/{type}.json, а не в запись шаблона.
        if ($name === '' || $name === 'origin') {
            $this->send($this->input['chat'], $name === '' ? 'empty name' : 'name "origin" is reserved');
            return;
        }
        $pac  = $this->getPacConf();
        $pac["{$type}templates"][$name] = json_decode(@file_get_contents("/config/$type.json") ?: '', true) ?: [];
        $this->setPacConf($pac);
        $this->templates($type);
    }

public function downloadOrigin($type)
    {
        $f = new \CURLFile("/config/$type.json", 'application/json', 'origin.json');
        $this->sendFile($this->input['chat'], $f);
    }

public function downloadTemplate($type, $name)
    {
        $pac = $this->getPacConf();
        $f = new \CURLStringFile(json_encode($pac["{$type}templates"][base64_decode($name)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), base64_decode($name) . '.json', 'application/json');
        $this->sendFile($this->input['chat'], $f);
    }

public function defaultTemplate($type, $name)
    {
        $pac = $this->getPacConf();
        if (!empty($name)) {
            $pac["default{$type}template"] = $name;
        } else {
            unset($pac["default{$type}template"]);
        }
        $this->setPacConf($pac);
        $this->templates($type);
    }

public function templates($type)
    {
        $pac    = $this->getPacConf();
        $domain = $this->getDomain();
        $hash   = $this->getHashBot();
        $labels = ['sing' => 'Sing-box', 'clash' => 'Mihomo', 'xray' => 'Xray'];
        $text[] = $this->i18n('menu') . " -> " . $this->i18n('vless') . " -> " . ($labels[$type] ?? $this->i18n($type)) . " -> " . $this->i18n('templates');
        $text[] = <<<TEXT
            <code>~outbound~</code>
            <code>~subnet~</code>
            <code>~domains~</code>
            <code>~process~</code>
            <code>~package~</code>
            <code>~warp~</code>
            <code>~block~</code>
            <code>~dns~</code>
            <code>~dnspath~</code>
            <code>~wspath~</code>
            <code>~uid~</code>
            <code>~password~</code>
            <code>~username~</code>
            <code>~ip~</code>
            <code>~domain~</code>
            <code>~naive_domain~</code>
            <code>~anytls_domain~</code>
            TEXT;
        $nodeTitle = $this->i18n('node placeholders');
        $nodeHint  = htmlspecialchars($this->i18n('node placeholders hint'), ENT_NOQUOTES, 'UTF-8');
        $text[] = <<<TEXT
            <b>{$nodeTitle}</b>
            {$nodeHint}
            <code>~&lt;node&gt;_domain~</code>
            <code>~&lt;node&gt;_wspath~</code>
            <code>~&lt;node&gt;_naive_domain~</code>
            <code>~&lt;node&gt;_anytls_domain~</code>
            TEXT;
        // ?? [] — именованных шаблонов может не быть вообще (их добавляют руками)
        $templates = $pac["{$type}templates"] ?? [];

        $data[] = [
            [
                'text'          => $this->i18n('add'),
                'callback_data' => "/templateAdd $type",
            ],
        ];
        $data[] = [
            [
                'text'          => "Origin",
                'web_app' => ['url' => "https://$domain/pac$hash?t=te&ty=$type"],
            ],
            [
                'text'          => $this->i18n('download'),
                'callback_data' => "/downloadOrigin $type",
            ],
            [
                'text'          => $this->i18n('copy'),
                'callback_data' => "/templateCopy $type",
            ],
            [
                'text'          => $this->i18n(!empty($pac["default{$type}template"]) && !empty($pac["{$type}templates"][base64_decode($pac["default{$type}template"])]) ? 'off' : 'on'),
                'callback_data' => "/defaultTemplate $type",
            ],
        ];
        foreach ($templates as $k => $v) {
            $data[] = [
                [
                    'text'          => $k,
                    'web_app' => ['url' => "https://$domain/pac$hash?t=te&ty=$type&te=" . urlencode($k)],
                ],
                [
                    'text'          => $this->i18n('download'),
                    'callback_data' => "/downloadTemplate $type " . base64_encode($k),
                ],
                [
                    'text'          => $this->i18n('delete'),
                    'callback_data' => "/delTemplate $type " . base64_encode($k),
                ],
                [
                    'text'          => $this->i18n($pac["default{$type}template"] == base64_encode($k) ? 'on' : 'off'),
                    'callback_data' => "/defaultTemplate $type " . base64_encode($k),
                ],
            ];
        }

        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/templatesMenu",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

public function singbox()
    {
        $c      = $this->getSingbox();
        $p      = $this->getPacConf();
        $text[] = '';
        $text[] = $this->i18n('menu') . " -> " . $this->i18n('vless');
        $text[] = '';
        if (!empty($c['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0])) {
            $text[] = "fake domain: <code>{$c['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0]}</code>";
        }
        $text[] = 'Transport: ' . (($p['transport'] ?? null) ?: 'Websocket');
        $geoTag = $this->ensureMainGeoTag();
        $botTag = $this->countryFlag(preg_replace('~\d+$~', '', $geoTag)) . $geoTag;
        $text[] = '';
        $text[] = 'Outbound tag:';
        $text[] = "<code>~{$botTag}:outbounds~</code>";
        // Тот же вид, что и у ноды (nodeMenu()) — ровно те теги, что попадают
        // в selector/⚡️Auto реальной подписки (buildSingMultiOutbounds()),
        // чтобы можно было скопировать готовую строку прямо в свой шаблон.
        // Выключенный (toggleOutbound()) протокол пропадает и отсюда.
        $off    = $p['outboundsOff'] ?? [];
        $labels = array_filter(
            ['vless' => 'Vless', 'naive' => 'Naive', 'hysteria2' => 'Hy2', 'anytls' => 'Anytls'],
            fn ($k) => empty($off[$k]),
            ARRAY_FILTER_USE_KEY
        );
        if (!empty($labels)) {
            $text[] = '<blockquote>Outbounds:';
            foreach ($labels as $label) {
                $text[] = "<code>{$botTag}|{$label}</code>";
            }
            $text[] = '</blockquote>';
        }
        $data[] = [
            [
                'text'          => $this->i18n('outbounds'),
                'callback_data' => "/outboundsMenu",
            ],
            [
                'text'          => $this->i18n('templates'),
                'callback_data' => "/templatesMenu",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('routes'),
                'callback_data' => "/routes",
            ],
            [
                'text'          => $this->i18n('stats'),
                'callback_data' => "/statsMenu",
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

// Список пользователей — раньше жил в нижней половине singbox(), вынесен в
// отдельный пункт главного меню.
public function users($page = 0)
    {
        $c      = $this->getSingbox();
        $st     = $this->getSingboxStats();
        $text[] = $this->i18n('menu') . " -> " . $this->i18n('users');
        $data   = [];
        $on = $off = 0;
        foreach ($c['inbounds'][0]['settings']['clients'] as $k => $v) {
            if (!empty($v['off'])) {
                $off++;
            } else {
                $on++;
            }
        }
        $type    = !empty($this->getPacConf()['xtlslist']);
        $clients = array_filter($c['inbounds'][0]['settings']['clients'], fn($e) => !$type ? empty($e['off']) : !empty($e['off']));
        uasort($clients, fn($a, $b) => (($a['time'] ?? null) ?: PHP_INT_MAX) <=> (($b['time'] ?? null) ?: PHP_INT_MAX));

        $all     = (int) ceil(count($clients) / $this->limit);
        $page    = min($page, $all - 1);
        $page    = $page == -2 ? $all - 1 : $page;
        $clients = $page != -1 ? array_slice($clients, $page * $this->limit, $this->limit, true) : $clients;
        foreach ($clients as $k => $v) {
            $time     = !empty($v['time']) ? $this->getTime($v['time']) : '';
            $limit    = !empty($v['trafficlimit']) ? '| ' . round($v['trafficlimit'] / (1024 ** 3), 2) . ' GB' : '';
            [$download, $upload] = $this->userTraffic($k);
            $data[]   = [
                [
                    'text'          => (!empty($v['description']) ? "{$v['description']} — " : '') . "{$v['username']}" . ($time ? ": $time" : '') . $limit . " ↓{$this->getBytes($download)} ↑{$this->getBytes($upload)}",
                    'callback_data' => "/userXr $k",
                ],
            ];
        }
        if ($page != -1 && $all > 1) {
            $data[] = [
                [
                    'text'          => '<<',
                    'callback_data' => "/users " . ($page - 1 >= 0 ? $page - 1 : $all - 1),
                ],
                [
                    'text'          => ($page + 1) . "/$all",
                    'callback_data' => "/users $page",
                ],
                [
                    'text'          => '>>',
                    'callback_data' => "/users " . ($page < $all - 1 ? $page + 1 : 0),
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('add'),
                'callback_data' => "/addXrUser",
            ],
            [
                'text'          => $this->i18n('on') . " $on " . (!$type ? "✅" : ''),
                'callback_data' => "/listXr 0",
            ],
            [
                'text'          => $this->i18n('off') . " $off " . ($type ? "✅" : ''),
                'callback_data' => "/listXr 1",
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

public function templatesMenu()
    {
        $text[] = $this->i18n('menu') . " -> " . $this->i18n('vless') . ' -> ' . $this->i18n('templates');

        $data = [
            [[
                'text'          => 'Xray',
                'callback_data' => "/templates xray",
            ]],
            [[
                'text'          => 'Sing-box',
                'callback_data' => "/templates sing",
            ]],
            [[
                'text'          => 'Mihomo',
                'callback_data' => "/templates clash",
            ]],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/singbox",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

public function routes()
    {
        $text[] = $this->i18n('menu') . " -> " . $this->i18n('vless') . ' -> ' . $this->i18n('routes');

        $data = [
            [[
                'text'          => $this->i18n('block'),
                'callback_data' => "/xtlsblock",
            ]],
            [[
                'text'          => $this->i18n('warp'),
                'callback_data' => "/xtlswarp",
            ]],
            [[
                'text'          => 'Domains',
                'callback_data' => "/xtlsproxy",
            ]],
            [[
                'text'          => "Subnet",
                'callback_data' => "/xtlssubnet",
            ]],
            [[
                'text'          => 'Process',
                'callback_data' => "/xtlsprocess",
            ]],
            [[
                'text'          => 'Package',
                'callback_data' => "/xtlsapp",
            ]],
            [[
                'text'          => $this->i18n('rulesset'),
                'callback_data' => "/xtlsrulesset",
            ]],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/singbox",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

public function choiceTemplate($arg)
    {
        $arg = explode('_', $arg);
        $c   = $this->getSingbox();
        if (!empty($arg[2])) {
            $c['inbounds'][0]['settings']['clients'][$arg[1]]["{$arg[0]}template"] = $arg[2];
        } else {
            unset($c['inbounds'][0]['settings']['clients'][$arg[1]]["{$arg[0]}template"]);
        }
        $this->restartSingbox($c, 1);
        $this->userXr($arg[1]);
    }

public function templateUser($type, $i)
    {
        $c         = $this->getSingbox();
        $pac       = $this->getPacConf();
        $text[]    = $this->i18n('menu') . " -> " . $this->i18n('vless') . " -> {$c['inbounds'][0]['settings']['clients'][$i]['username']}\n";
        // ?? [] — именованных шаблонов может не быть вообще (их добавляют руками)
        $templates = $pac["{$type}templates"] ?? [];
        $data[]    = [
            [
                'text'          => 'Default',
                'callback_data' => "/choiceTemplate {$type}_$i",
            ],
        ];
        $data[] = [
            [
                'text'          => 'Origin',
                'callback_data' => "/choiceTemplate {$type}_{$i}_" . base64_encode('origin'),
            ],
        ];
        foreach ($templates as $k => $v) {
            $data[] = [
                [
                    'text'          => $k,
                    'callback_data' => "/choiceTemplate {$type}_{$i}_" . base64_encode($k),
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/userXr $i",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

public function userXr($i)
    {
        $xray = $this->getSingbox();
        $c    = $xray['inbounds'][0]['settings']['clients'][$i] ?? null;
        if ($c === null) {
            // Индекс клиента позиционный, а restartSingbox() переиндексирует
            // список через array_values() — значит кнопка из старого сообщения
            // после удаления пользователя указывает в пустоту. Раньше $c
            // становился null, и всё меню молча собиралось из пустых значений
            // (в логе это ~25 "Trying to access array offset on null" подряд).
            // Показываем актуальный список вместо мусора — так же, как делает
            // delxr() после удаления.
            $this->users();
            return;
        }
        $pac    = $this->getPacConf();
        $domain = $this->getDomain(($pac['transport'] ?? null) != 'Reality');
        $scheme = empty($this->nginxGetTypeCert()) ? 'http' : 'https';
        $hash   = $this->getHashBot();

        $text[] = $this->i18n('menu') . " -> " . $this->i18n('vless') . " -> {$c['username']}\n";
        if (file_exists(dirname(__DIR__) . '/subscription.php')) {
            $text[] = "<b><a href='$scheme://{$domain}/pac$hash/sub?id={$c['id']}'>Subscription</a></b>";
        }
        $text = array_merge($text, $this->userTrafficLines($i));
        $text[] = "";
        $text[] = "<pre><code>{$this->linkVless($i)}</code></pre>";
        $text[] = "";

        $si = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
            'h' => $hash,
            't' => 'si',
            's' => $c['id'],
        ]));
        $xr = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
            'h' => $hash,
            't' => 's',
            's' => $c['id'],
        ]));
        $cl = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
            'h' => $hash,
            't' => 'cl',
            's' => $c['id'],
        ]));
        // Telegram не делает кликабельными текстовые <a href> на произвольные
        // кастомные схемы (sing-box://, karing://, clash://, incy://,
        // happ://) — рендерит их как обычный текст. Поэтому href у всех
        // Import/Add-ссылок ведёт на собственный HTTPS-редирект бота
        // (subscription()'s `if (!empty($_GET['r']))`/`t == 'hp'` блоки),
        // который уже на сервере отвечает нужным Location: — та же схема,
        // что и раньше, и что использует linkVless()/страница подписки для
        // одно-тайповых ссылок. Raw JSON под каждой группой — <pre><code>, в
        // рамке (как и vless выше): тап в Telegram копирует текст, кнопка не
        // нужна. <pre> — блочный элемент, поэтому идёт отдельной строкой, а
        // не рядом с Import на одной.
        $text[] = "<b>Sing-box</b>";
        $text[] = "<a href='$scheme://{$domain}/pac$hash?t=si&r=si&s={$c['id']}#{$c['username']}'>Import Sing-box</a>";
        $text[] = "<a href='$scheme://{$domain}/pac$hash?t=si&r=k&s={$c['id']}#{$c['username']}'>Import Karing</a>";
        $text[] = "<pre><code>$si</code></pre>";
        $text[] = "";
        $text[] = "<b>Mihomo</b>";
        $text[] = "<a href='$scheme://{$domain}/pac$hash?t=cl&r=c&s={$c['id']}#{$c['username']}'>Import Mihomo</a>";
        $text[] = "<a href='$scheme://{$domain}/pac$hash?t=cl&r=rh&s={$c['id']}#{$c['username']}'>Import Rabbit Hole</a>";
        $text[] = "<pre><code>$cl</code></pre>";
        $text[] = "";
        $text[] = "<b>Xray</b>";
        $text[] = "<a href='$scheme://{$domain}/pac$hash?t=hp&r=ic&s={$c['id']}#{$c['username']}'>Import Incy</a>";
        $text[] = "<a href='$scheme://{$domain}/pac$hash?t=s&r=v&s={$c['id']}#{$c['username']}'>Import v2rayNG</a>";
        $text[] = "<a href='$scheme://{$domain}/pac$hash?t=hp&r=ha&s={$c['id']}#{$c['username']}'>Import Happ</a>";
        $text[] = "<pre><code>$xr</code></pre>";
        $text[] = "";
        $text[] = "<a href='$scheme://{$domain}/pac$hash?t=hp&r=incy&s={$c['id']}#{$c['username']}'>Add Incy (DigneZzZ) routing</a>     <a href='$scheme://{$domain}/pac$hash?t=hp&r=happ&s={$c['id']}#{$c['username']}'>Add Happ (DigneZzZ) routing</a>";

        $st = $this->getSingboxStats();
        // ?? 0 на каждом уровне: записи для пользователя может не быть вовсе
        // (ещё не было трафика), а 'session' появляется только после первого
        // сбора статистики. sub() тут уже считал так же — приводим к одному виду.
        // Всего по Боту и нодам — сброс тоже уходит на ноды (resetXrUser()).
        [$down, $up] = $this->userTraffic($i);
        $download     = $this->getBytes($down);
        $upload       = $this->getBytes($up);
        $data[]   = [
            [
                'text'          => $this->i18n('reset stats') . ": ↓$download  ↑$upload",
                'callback_data' => "/resetXrUser $i",
            ],
        ];
        $data[] = [
            [
                'text'    => $this->i18n('xray'),
                'web_app' => ['url' => "https://{$domain}/pac$hash?t=s&s={$c['id']}"]
            ],
            [
                'text'    => $this->i18n('singbox'),
                'web_app' => ['url' => "https://{$domain}/pac$hash?t=si&s={$c['id']}"]
            ],
            [
                'text'    => $this->i18n('mihomo'),
                'web_app' => ['url' => "https://{$domain}/pac$hash?t=cl&s={$c['id']}"]
            ],
        ];
        $data[] = [
            [
                'text'    => $this->i18n('xray ⬇️'),
                'callback_data' => "/dw {$i} s",
            ],
            [
                'text'    => $this->i18n('singbox ⬇️'),
                'callback_data' => "/dw {$i} si",
            ],
            [
                'text'    => $this->i18n('mihomo ⬇️'),
                'callback_data' => "/dw {$i} cl",
            ],
        ];
        $data[] = [
            [
                'text'          => !empty($c['time']) ? "timer: " . $this->getTime($c['time']) : $this->i18n('timer'),
                'callback_data' => "/timerXr $i",
            ],
            [
                'text'          => !empty($c['trafficlimit']) ? "limit: " . $this->getBytes($c['trafficlimit']) : $this->i18n('set limit'),
                'callback_data' => "/limitXr $i",
            ],
            [
                'text'          => $this->i18n(!empty($c['off']) ? 'off' : 'on'),
                'callback_data' => "/switchXr $i",
            ],
        ];
        // Ни у клиента не обязан быть выбран шаблон, ни в pac — дефолтный:
        // оба ключа появляются только после явного выбора в меню.
        $singtemplate  = !empty($c['singtemplate'])  ? base64_decode($c['singtemplate'])  : 'default(' . (!empty($pac['defaultsingtemplate'])  && !empty($pac['singtemplates'][base64_decode($pac['defaultsingtemplate'])])   ? base64_decode($pac['defaultsingtemplate'])  : 'origin') . ')';
        $xraytemplate  = !empty($c['xraytemplate'])  ? base64_decode($c['xraytemplate'])  : 'default(' . (!empty($pac['defaultxraytemplate'])  && !empty($pac['xraytemplates'][base64_decode($pac['defaultxraytemplate'])])   ? base64_decode($pac['defaultxraytemplate'])  : 'origin') . ')';
        $clashtemplate = !empty($c['clashtemplate']) ? base64_decode($c['clashtemplate']) : 'default(' . (!empty($pac['defaultclashtemplate']) && !empty($pac['clashtemplates'][base64_decode($pac['defaultclashtemplate'])]) ? base64_decode($pac['defaultclashtemplate']) : 'origin') . ')';
        $data[]        = [
            [
                'text'          => $this->i18n('xray') . ": $xraytemplate",
                'callback_data' => "/templateUser xray $i",
            ],
            [
                'text'          => $this->i18n('singbox') . ": $singtemplate",
                'callback_data' => "/templateUser sing $i",
            ],
            [
                'text'          => $this->i18n('mihomo') . ": $clashtemplate",
                'callback_data' => "/templateUser clash $i",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('qr vless'),
                'callback_data' => "/qrVless $i",
            ],
            [
                'text'          => $this->i18n('qr xray'),
                'callback_data' => "/qrVless {$i}_1",
            ],
            [
                'text'          => $this->i18n('qr singbox'),
                'callback_data' => "/qrVless {$i}_2",
            ],
            [
                'text'          => $this->i18n('qr mihomo'),
                'callback_data' => "/qrVless {$i}_3",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('rename'),
                'callback_data' => "/renameXrUser $i",
            ],
            [
                'text'          => $this->i18n('delete'),
                'callback_data' => "/delxr $i",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/users",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

public function sub()
    {
        // Клиентская HTML-страница подписки — сам HTML/CSS/JS живёт в
        // app/subscription.php (require ниже), сюда собираем только данные.
        // Файл-переключатель: пока его нет, index.php даже не пускает сюда
        // (см. file_exists() в роутере) — фактически фича включается самим
        // наличием этого файла.
        $xr     = $this->getSingbox();
        $pac    = $this->getPacConf();
        $st     = $this->getSingboxStats();
        $domain = ($_GET['cdn'] ?? null) ?: (($_SERVER['SERVER_NAME'] ?? null) ?: $this->getDomain($pac['transport'] != 'Reality'));
        $scheme = empty($this->nginxGetTypeCert()) ? 'http' : 'https';
        $hash   = $this->getHashBot();

        $flag = true;
        foreach ($xr['inbounds'][0]['settings']['clients'] as $k => $v) {
            if ($v['id'] == $_GET['id']) {
                if (empty($v['off'])) {
                    $flag = false;
                }
                $i        = $k;
                $uid      = $v['id'];
                $username = $v['username'];
                $expire   = $v['time'] ?? null;
                $limit    = $v['trafficlimit'] ?? null;
                $off      = !empty($v['off']);
                break;
            }
        }
        // Раньше тут было `if (!$flag) { exit; }` — инвертированное условие,
        // которое пускало неизвестных/выключенных пользователей и обрывало
        // валидных. $flag остаётся true, если юзера не нашли или он выключен
        // (симметрично subscription()).
        if ($flag) {
            // 404, а не 500: юзера нет в конфиге или он выключен — это "нет
            // такого ресурса", а не сбой сервера. С 500 и клиент, и внешний
            // мониторинг видели аварию там, где её нет, плюс лишний шум в логах.
            //
            // http_response_code(), а не header('404', true, 404) — иначе '404'
            // уходит ещё и сырым заголовком без двоеточия, и Unit ругается
            // "[unit] colon not found in header" на каждый такой ответ.
            http_response_code(404);
            exit;
        }

        // Всего по Боту и нодам.
        [$download, $upload] = $this->userTraffic($i);

        $link = function ($type) use ($scheme, $domain, $hash, $uid) {
            return "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
                'h' => $hash,
                't' => $type,
                's' => $uid,
            ]));
        };

        // Список серверов + их реально включённые протоколы (учитывает
        // toggleOutbound() — и Бота, и каждой ноды по отдельности), в том же
        // формате, что уже показывают singbox()/nodeMenu().
        $protoLabels = $this->outboundProtocols();
        $buildServer = function ($geoTag, $off) use ($protoLabels) {
            $protocols = [];
            foreach ($protoLabels as $key => $label) {
                if (empty($off[$key])) {
                    $protocols[] = $label;
                }
            }
            return [
                'flag'      => $this->countryFlag(preg_replace('~\d+$~', '', $geoTag)),
                'tag'       => $geoTag,
                'protocols' => $protocols,
            ];
        };
        $servers = [];
        if (!empty($this->getNodes())) {
            foreach ($this->getSubscriptionServers() as $s) {
                $servers[] = $buildServer($s['geoTag'], $s['outboundsOff']);
            }
        } else {
            $servers[] = $buildServer($this->ensureMainGeoTag(), $pac['outboundsOff'] ?? []);
        }

        $happUrl       = $this->happSubUrl($uid);
        $routingBase64 = $this->buildHappRouting($pac);

        $data = [
            'username' => $username,
            'status'   => [
                'active'   => !$off,
                'expire'   => $expire ? date('Y-m-d', $expire) : null,
                'download' => $this->getBytes($download),
                'upload'   => $this->getBytes($upload),
                'limit'    => $limit ? $this->getBytes($limit) : null,
            ],
            'servers' => $servers,
            'links'   => [
                'singbox' => $link('si'),
                'xray'    => $link('s'),
                'clash'   => $link('cl'),
                'happ'    => $happUrl,
                'vless'   => $this->linkVless($i),
            ],
            'happIncy' => [
                'addIncy'     => "incy://add/{$happUrl}",
                'routingIncy' => "incy://routing/onadd/{$routingBase64}",
            ],
        ];

        header('Content-type: text/html; charset=utf-8');
        // subscription.override.php (гитигнорится) — если положили руками,
        // побеждает над трекаемым subscription.php, и правки не теряются
        // при git pull; тот же принцип, что у i18n.override.php.
        $subFile = file_exists(dirname(__DIR__) . '/subscription.override.php')
            ? dirname(__DIR__) . '/subscription.override.php'
            : dirname(__DIR__) . '/subscription.php';
        require $subFile;
    }

public function subscription($return = false)
    {
        switch ($_GET['t']) {
            case 's':
                $type = 'xray';
                break;
            case 'si':
                $type = 'sing';
                break;
            case 'cl':
                $type = 'clash';
                break;
            case 'hp':
                $type = 'happ';
                break;
        }
        $pac    = $this->getPacConf();
        $domain = ($_GET['cdn'] ?? null) ?: (($_SERVER['SERVER_NAME'] ?? null) ?: $this->getDomain($pac['transport'] != 'Reality'));
        $xr     = $this->getSingbox();
        $scheme = empty($this->nginxGetTypeCert()) ? 'http' : 'https';
        $hash   = $this->getHashBot();

        $flag = true;
        foreach ($xr['inbounds'][0]['settings']['clients'] as $k => $v) {
            if ($v['id'] == $_GET['s']) {
                if (empty($v['off'])) {
                    $flag = false;
                }
                // ?? '' — у клиента шаблон для этого формата может быть не выбран
                $template = base64_decode($v["{$type}template"] ?? '');
                $index    = $k;
                $uid      = $v['id'];
                $username = $v['username'];
                $password = $v['password'] ?? '';
                break;
            }
        }
        if ($flag) {
            // См. sub(): 404 вместо 500, и http_response_code() вместо
            // header('404', ...), который отдавал бы ещё и сырой заголовок.
            http_response_code(404);
            exit;
        }

        if ($_GET['t'] == 'hp') {
            // Отдельная кнопка "в один тап" — открывает сразу Happ/INCY и
            // активирует routing-профиль (happ://routing/onadd/... —
            // задокументированная у них самих deeplink-схема).
            if (!empty($_GET['r']) && in_array($_GET['r'], ['happ', 'incy'], true)) {
                header("Location: {$_GET['r']}://routing/onadd/" . $this->buildHappRouting($pac));
                exit;
            }
            // Оба задокументированы (incy://add/<url>, happ://add/<url> —
            // см. user_guide.md/Orion multiapp.json): готовая подписка одним
            // тапом, без страницы подписки и без ручной вставки ссылки/QR.
            if (($_GET['r'] ?? null) === 'ic') {
                header("Location: incy://add/" . $this->happSubUrl($uid));
                exit;
            }
            if (($_GET['r'] ?? null) === 'ha') {
                header("Location: happ://add/" . $this->happSubUrl($uid));
                exit;
            }
            // Happ/INCY — не грузит наш JSON целиком как ядро (у них свой
            // движок), поэтому тут не тот же путь, что у si/s/cl: тело —
            // просто список vless/hysteria2 ссылок, а роутинг (direct/proxy/
            // block по доменам и IP) едет отдельным HTTP-заголовком
            // routing: happ://routing/onadd/<base64> поверх того же ответа.
            header('routing: happ://routing/onadd/' . $this->buildHappRouting($pac));
            // Трафик, лимит и срок в карточке подписки (как у mihomo, см.
            // subscriptionUserinfo()) и автообновление подписки раз в 12 часов
            // (единица — часы).
            header('profile-update-interval: 12');
            header('subscription-userinfo: ' . $this->subscriptionUserinfo($index));
            header('Content-type: text/plain; charset=utf-8');
            echo base64_encode($this->buildHappLinks($domain, $hash, $uid, $password));
            return;
        }

        if (!empty($_GET['r'])) {
            $si = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
                'h' => $hash,
                't' => 'si',
                's' => $uid,
            ]));
            $v2 = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
                'h' => $hash,
                't' => 's',
                's' => $uid,
            ]));
            $cl = "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
                'h' => $hash,
                't' => 'cl',
                's' => $uid,
            ]));
            switch ($_GET['r']) {
                case 'si':
                    header("Location: sing-box://import-remote-profile/?url=$si");
                    exit;
                case 'st':
                    header("Location: streisand://import/$v2");
                    exit;
                case 'v':
                    header("Location: v2rayng://install-config?url=$v2");
                    exit;
                case 'k':
                    header("Location: karing://install-config?url=$si");
                    exit;
                case 'h':
                    header("Location: hiddify://install-config/?url=$si");
                    exit;
                case 'c':
                    // rawurlencode($username): имя идёт значением query-параметра,
                    // и пробел/&/# в нём обрывали бы ссылку на импорт. Страница
                    // подписки (resolveAppAddLink(), case 'mihomoImport') кодирует
                    // его же — тут было расхождение двух реализаций одной ссылки.
                    // Сам $cl кодировать не нужно: это base64 от serialize()
                    // фиксированного ASCII-массива, символы +/&/# там не возникают.
                    header("Location: clash://install-config/?url=$cl&overwrite=no&name=" . rawurlencode($username));
                    exit;
                case 'rh':
                    header("Location: rabbithole://add/$cl");
                    exit;
            }
        }
        switch (true) {
            case !empty($template) && $template == 'origin':
            case empty($template) && empty($pac["default{$type}template"]):
            case empty($template) && empty($pac["{$type}templates"][base64_decode($pac["default{$type}template"])]):
            case !empty($template) && empty($pac["{$type}templates"][$template]):
                $c = json_decode(file_get_contents("/config/{$type}.json"), true);
                break;
            case !empty($template):
                $c = $pac["{$type}templates"][$template];
                break;

            default:
                $c = $pac["{$type}templates"][base64_decode($pac["default{$type}template"])];
                break;
        }
        // Копия ДО фильтрации по выключенным на Боте протоколам — нодам нужны
        // протокольные шаблоны (Vless/HY2/Naive/AnyTLS) для клонирования, даже
        // если конкретно у Бота этот протокол сейчас выключен: выключатели
        // Бота и ноды независимые, а "выключен у Бота" раньше по ошибке
        // означало ещё и "нечего клонировать нодам" — шаблон-то один на всех.
        $rawTemplate = $c;
        $c = $this->filterMainOutbounds($type, $c);

        // Ноды в подписку подмешиваются только для активного (не dormant
        // Reality/xhttp) транспорта — там шаблон уже в финальном WS-виде, и
        // есть повторяющийся набор протокольных outbound'ов, который можно
        // клонировать на сервер. $outbound остаётся тем же нейтральным тегом
        // группы/селектора, что и раньше — это НЕ тег конкретного сервера
        // (иначе он бы совпал с тегом клона главного сервера ниже).
        // getSubscriptionServers() трогает ensureMainGeoTag() (сетевой geo-IP
        // запрос на первый вызов) — не зовём её вообще, если нод ещё нет,
        // чтобы не тащить лишнюю сетевую зависимость в подписку однонодовых
        // (сейчас — почти всех) установок.
        // Плейсхолдер "~{тег}:outbounds~" разворачивается и тогда, когда кроме
        // Бота в подписке никого нет (нод нет, нода выключена или не
        // синхронизирована): раньше клиент получал его буквально — outbound с
        // таким тегом не существует, и конфиг отвергался целиком.
        $hasGeoPlaceholder = str_contains(json_encode($c, JSON_UNESCAPED_UNICODE), ':outbounds~');
        $servers     = ((!empty($this->getNodes()) || $hasGeoPlaceholder) && !in_array($pac['transport'] ?? null, ['Reality', 'xhttp'], true)) ? $this->getSubscriptionServers() : [];
        $multiServer = count($servers) > 1 || ($hasGeoPlaceholder && !empty($servers));
        // pac['outbound']/"Outbound name" убраны — sing-box и xray больше не
        // полагаются на этот алиас, у обоих в шаблоне фиксированный литерал
        // "Proxy" (см. buildSingMultiOutbounds(); для xray — просто тег
        // outbound'а + outboundTag в routing.rules, без selector'а, которого
        // у xray-core нет). clash пока использует его по-старому, до своей
        // очереди на такую же переделку. $outbound всегда равен 'proxy' (в
        // нижнем регистре — сеттера для pac['outbound'] больше нет), поэтому
        // для sing/xray-шаблонов (там тег "Proxy") ниже ничего не заменяет и
        // $index не находится — это ок, $index нужен только дормант-веткам
        // Reality/xhttp, которые сейчас не активны ни для одного из форматов.
        $outbound = ($pac['outbound'] ?? null) ?: 'proxy';
        $c = json_decode($this->replaceTags(json_encode($c), [
            '~outbound~' => $outbound,
        ]), true);
        // Функция вызывается и для sing-конфига (outbounds), и для clash-конфига
        // (proxies) — один из двух ключей отсутствует всегда.
        foreach ($c['outbounds'] ?? [] as $k => $v) {
            if ($v['tag'] == $outbound) {
                $index = $k;
                break;
            }
        }
        if (!isset($index)) {
            foreach ($c['proxies'] ?? [] as $k => $v) {
                if ($v['name'] == $outbound) {
                    $index = $k;
                    break;
                }
            }
        }

        switch ($_GET['t']) {
            case 's':
                // Как и у sing-box-шаблона: xray.json уже в финальном WS-виде для
                // единственного реально используемого сейчас транспорта — uuid/domain/
                // ~wspath~ заполнит общий replaceTags() ниже. Reality/xhttp — дормант-
                // задел (см. buildSingboxConfig()), сами достраивают всё с нуля, раз
                // шаблон больше не несёт realitySettings/mux по умолчанию.
                if (in_array($pac['transport'] ?? null, ['Reality', 'xhttp'])) {
                    $c['outbounds'][$index]['settings']['vnext'][0]['address']  = '~domain~';
                    $c['outbounds'][$index]['settings']['vnext'][0]['users'][0] = [
                        'id'         => '~uid~',
                        'encryption' => 'none',
                    ];
                    switch ($pac['transport'] ?? null) {
                        case 'Reality':
                            $c['outbounds'][$index]['settings']['vnext'][0]['users'][0]["flow"] = "xtls-rprx-vision";
                            $c['outbounds'][$index]['streamSettings']                           = [
                                "network"         => "tcp",
                                "security"        => "reality",
                                "realitySettings" => [
                                    "serverName"  => '~server_name~',
                                    "fingerprint" => 'chrome',
                                    "publicKey"   => '~public_key~',
                                    "shortId"     => '~short_id~',
                                ]
                            ];
                            $c['outbounds'][$index]['mux'] = [
                                "enabled"     => false,
                                "concurrency" => -1
                            ];
                            break;
                        case 'xhttp':
                            $c['outbounds'][$index]['streamSettings'] = [
                                "network"  => "xhttp",
                                "security" => "tls",

                                "xhttpSettings" => [
                                    "host" => "~domain~",
                                    "mode" => "packet-up",
                                    "path" => "~wspath~",

                                    "extra" => [
                                        "scMaxEachPostBytes"    => 1000000,
                                        "scMinPostsIntervalMs"  => 30,
                                        "scStreamUpServerSecs"  => "20-80",
                                        "xmux" => [
                                            "cMaxReuseTimes"    => 0,
                                            "hKeepAlivePeriod"  => 0,
                                            "hMaxRequestTimes"  => "600-900",
                                            "hMaxReusableSecs"  => "1800-3000",
                                            "maxConcurrency"    => "16-32",
                                            "maxConnections"    => 0,
                                        ],
                                        "xPaddingBytes" => "100-1000",
                                        "noGRPCHeader"  => false
                                    ]
                                ],

                                "tlsSettings" => [
                                    "allowInsecure" => false,
                                    "alpn"          => ["h2", "http/1.1"],
                                    "fingerprint"   => "chrome",
                                    "serverName"    => "~domain~",
                                    "show"          => false
                                ]
                            ];
                            break;
                    }
                }
                break;
            case 'si':
                // vless-out в шаблоне уже в финальном виде для единственного реально
                // используемого сейчас транспорта (WS) — uuid/domain/~wspath~ заполнит
                // общий replaceTags() ниже, точечная мутация по индексу не нужна.
                // Ветки Reality/xhttp — задел на случай, если транспорт когда-нибудь
                // переключат обратно (см. buildSingboxConfig(), где Reality тоже
                // отключён, но не удалён); шаблон больше не несёт tls.reality/flow сам
                // по себе, поэтому эти ветки досоздают их с нуля.
                if (in_array($pac['transport'] ?? null, ['Reality', 'xhttp'])) {
                    foreach ($c['outbounds'] as $k => $v) {
                        if ($v['tag'] == 'vless-out') {
                            $vlessIndex = $k;
                            break;
                        }
                    }
                    switch ($pac['transport'] ?? null) {
                        case 'Reality':
                            unset($c['outbounds'][$vlessIndex]["transport"]);
                            $c['outbounds'][$vlessIndex]['flow']               = 'xtls-rprx-vision';
                            $c['outbounds'][$vlessIndex]['tls']['reality']     = [
                                'enabled'    => true,
                                'public_key' => '~public_key~',
                                'short_id'   => '~short_id~',
                            ];
                            $c['outbounds'][$vlessIndex]['tls']['server_name'] = '~server_name~';
                            break;
                        case 'xhttp':
                            unset($c['outbounds'][$vlessIndex]['flow']);
                            unset($c['outbounds'][$vlessIndex]['tls']['reality']);

                            $c['outbounds'][$vlessIndex]["transport"] = [
                                "type" => "xhttp",
                                "host" => "~domain~",
                                "mode" => "packet-up",
                                "path" => "~wspath~",
                                "xmux" => [
                                    "max_concurrency"   => "16-32",
                                    "max_connections"   => "0-1",
                                    "c_max_reuse_times" => "0-1",
                                    "h_max_request_times" => "600-900",
                                    "h_max_reusable_secs" => "1800-3000",
                                    "h_keep_alive_period" => 60
                                ]
                            ];

                            $c['outbounds'][$vlessIndex]['tls'] = [
                                "enabled"     => true,
                                "insecure"    => false,
                                "server_name" => "~domain~",
                                "alpn"        => ["h2"]
                            ];
                            break;
                    }
                }
                break;
            case 'cl':
                // clash.json тоже уже в финальном WS-виде — как и у 's'/'si', точечная
                // мутация нужна только для дормант-транспортов Reality/xhttp.
                if (in_array($pac['transport'] ?? null, ['Reality', 'xhttp'])) {
                    $c['proxies'][$index]['server'] = '~domain~';
                    $c['proxies'][$index]['uuid']   = '~uid~';
                    switch ($pac['transport'] ?? null) {
                        case 'Reality':
                            unset($c['proxies'][$index]["ws-opts"]);
                            unset($c['proxies'][$index]["skip-cert-verify"]);
                            $c['proxies'][$index]["network"]      = "tcp";
                            $c['proxies'][$index]['flow']         = 'xtls-rprx-vision';
                            $c['proxies'][$index]['servername']  = '~server_name~';
                            $c['proxies'][$index]['reality-opts'] = [
                                'public-key' => '~public_key~',
                                'short-id'   => '~short_id~',
                            ];
                            break;
                        case 'xhttp':
                            unset($c['proxies'][$index]['ws-opts']);
                            unset($c['proxies'][$index]['flow']);
                            unset($c['proxies'][$index]['reality-opts']);

                            $c['proxies'][$index]['network']            = 'xhttp';
                            $c['proxies'][$index]['client-fingerprint'] = 'chrome';
                            $c['proxies'][$index]['tls']                = true;
                            $c['proxies'][$index]['alpn']               = ['h2'];
                            $c['proxies'][$index]['servername']         = '~domain~';
                            $c['proxies'][$index]['skip-cert-verify']   = false;

                            $c['proxies'][$index]['xhttp-opts'] = [
                                'host'                   => '~domain~',
                                'path'                   => "~wspath~",
                                'mode'                   => 'packet-up',
                                'no-grpc-header'         => false,
                                'x-padding-bytes'        => '100-1000',
                                'sc-max-each-post-bytes' => 1000000,
                                'reuse-settings'         => [
                                    'max-connections'   => '0',
                                    'max-concurrency'   => '8-16',
                                    'c-max-reuse-times' => '0',
                                    'h-max-request-times' => '100-200',
                                    'h-max-reusable-secs' => '1800-3000',
                                ],
                            ];
                            break;
                    }
                }
                break;
        }
        $c = $this->filterNodePlaceholderOutbounds($type, $c, $servers);
        if ($multiServer) {
            $c = $this->applyMultiServerOutbounds($type, $c, $rawTemplate, $outbound, $uid, $username, $password);
        }
        $c = json_decode($this->replaceTags(json_encode($c), array_merge([
            '"~domains~"'    => json_encode(array_keys(array_filter(($pac['includelist'] ?? null) ?: []))),
            '"~block~"'      => json_encode(array_keys(array_filter(($pac['blocklist'] ?? null) ?: []))),
            '"~warp~"'       => json_encode(array_keys(array_filter(($pac['warplist'] ?? null) ?: []))),
            '"~process~"'    => json_encode(array_keys(array_filter(($pac['processlist'] ?? null) ?: []))),
            '"~package~"'    => json_encode(array_keys(array_filter(($pac['packagelist'] ?? null) ?: []))),
            '"~subnet~"'     => json_encode(array_keys(array_filter(($pac['subnetlist'] ?? null) ?: []))),
            '~dns~'          => "https://$domain/dns-query$hash/$uid",
            '~dnspath~'      => "/dns-query$hash/$uid",
            '~wspath~'       => "/ws$hash",
            '~uid~'          => $uid,
            '~password~'     => $password,
            '~domain~'       => $domain,
            // Поддомены naive/anytls, домен и reality-параметры появляются в pac
            // только после настройки соответствующего протокола — до того их
            // просто нет, а подстановка тегов идёт всегда.
            '~naive_domain~'  => ($pac['naiveSubdomain'] ?? '') . '.' . ($pac['domain'] ?? ''),
            '~anytls_domain~' => ($pac['anytlsSubdomain'] ?? '') . '.' . ($pac['domain'] ?? ''),
            '~short_id~'     => $xr['inbounds'][0]['streamSettings']['realitySettings']['shortIds'][0] ?? '',
            '~username~'     => $username,
            '~public_key~'   => $pac['reality']['publicKey'] ?? '',
            '~server_name~'  => $xr['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0] ?? '',
            '~ip~'           => $this->ip,
            '~outbound~'     => $outbound,
        ], $this->nodePlaceholderTags($servers))), true);
        $c = $this->pruneDanglingOutboundRefs($type, $c);

        switch ($_GET['t']) {
            case 'si':
                $c['route'] = $this->addRuleSet($c['route']);
                $c['route'] = $this->createRuleSet($c['route'], $uid, $domain);
                $c = $this->addDnsRuleSet($c);
                if (!empty($c['route']['rules'])) {
                    foreach ($c['route']['rules'] as $k => $v) {
                        if (count($v) == 1 && array_key_exists('outbound', $v)) {
                            unset($c['route']['rules'][$k]);
                        }
                    }
                    $c['route']['rules'] = array_values($c['route']['rules']);
                }
                $c = $this->validateClientConfig('sing', $c);
                if (empty($c['route'])) {
                    unset($c['route']);
                }
                break;
            case 'cl':
                $c = $this->addClashRuleSet($c);
                if (!empty($c['rules'])) {
                    $c = $this->clashRules($c, $uid, $domain);
                    if (count($c['rules']) == 1) {
                        unset($c['rules']);
                    }
                }
                $c = $this->validateClientConfig('clash', $c);
                break;
        }
        if (!empty($return)) {
            if ($_GET['t'] == 'cl') {
                return yaml_emit($c);
            }
            return json_encode($c);
        }

        if ($_GET['t'] == 'cl') {
            header('Content-type: text/yaml');
            // Автообновление подписки у mihomo-клиентов. Заголовок читают
            // графические клиенты (Clash Verge и подобные) при КАЖДОЙ загрузке
            // конфига — и при первом добавлении, и при последующих обновлениях,
            // так что значение можно менять потом, переустанавливать подписку не
            // нужно. Единица — часы (Verge: val * 60 -> минуты). Без него поле
            // "обновление" в клиенте пустое и подписка обновляется только руками.
            // Приложению sing-box заголовок не отдаём: оно его не читает, там
            // интервал задаётся в самом профиле (по умолчанию 60 минут).
            header('profile-update-interval: 6');
            header('subscription-userinfo: ' . $this->subscriptionUserinfo($index));
            echo yaml_emit($c);
            return;
        }

        header('Content-type: application/json');
        echo json_encode($c);
    }

// Трафик пользователя по всем серверам: [download, upload, [сервер => [d, u]]],
// где сервер — 'main' или id ноды. Свой — из статистики sing-box этого
// сервера, нод — из кэша, который собирает collectNodesTraffic() (раз в 5
// минут). На нодах пользователь ищется по имени: номера в списке на главном и
// на ноде могут расходиться. Нода со сбросом, который до неё ещё не дошёл
// (pending), не учитывается: её цифры — до сброса.
public function userTraffic($i)
    {
        $client = $this->getSingbox()['inbounds'][0]['settings']['clients'][$i] ?? [];
        $u      = $this->getSingboxStats()['users'][$i] ?? [];
        $down   = (int) (($u['global']['download'] ?? 0) + ($u['session']['download'] ?? 0));
        $up     = (int) (($u['global']['upload'] ?? 0) + ($u['session']['upload'] ?? 0));
        $by     = ['main' => [$down, $up]];
        $name   = $client['username'] ?? null;
        if ($name !== null) {
            $nodes = $this->getNodes();
            foreach ($this->readJsonLocked('/config/nodes_traffic.json') ?: [] as $id => $n) {
                $t = $n['users'][$name] ?? null;
                if (!isset($nodes[$id]) || !empty($n['pending']) || !$t) {
                    continue;
                }
                $by[$id] = [(int) ($t['download'] ?? 0), (int) ($t['upload'] ?? 0)];
                $down   += $by[$id][0];
                $up     += $by[$id][1];
            }
        }
        return [$down, $up, $by];
    }

// Трафик пользователя для его карточки: всего и по серверам — Бот первым,
// дальше ноды в порядке списка «Ноды», серверы без его трафика — с нулями.
// Без нод разбивка повторяла бы итог — тогда только итог.
public function userTrafficLines($i)
    {
        [$down, $up, $by] = $this->userTraffic($i);
        $lines = ["Traffic: ↓{$this->getBytes($down)} ↑{$this->getBytes($up)}"];
        $nodes = $this->getNodes();
        if (empty($nodes)) {
            return $lines;
        }
        $tag  = fn ($geo) => $geo ? $this->countryFlag(preg_replace('~\d+$~', '', $geo)) . $geo . ' ' : '';
        $line = fn ($name, $t) => "{$name}: ↓{$this->getBytes($t[0])} ↑{$this->getBytes($t[1])}";
        $lines[] = $line($tag($this->ensureMainGeoTag()) . '(' . $this->i18n('bot server') . ')', $by['main']);
        foreach ($nodes as $id => $node) {
            $lines[] = $line($tag($node['geoTag'] ?? '') . ($node['label'] ?? $id), $by[$id] ?? [0, 0]);
        }
        return $lines;
    }

// Заголовок subscription-userinfo: графические клиенты mihomo (Clash Verge и
// подобные), Happ и INCY показывают по нему в карточке подписки потраченный
// трафик, лимит и срок. Приложение sing-box его не читает, поэтому отдаём
// только в подписках mihomo и Happ/INCY. Трафик — тот же, что бот считает для лимита и показывает на странице
// подписки: Бот и ноды вместе (userTraffic()). total — только при заданном лимите, иначе клиент рисует шкалу
// «использовано из нуля»; expire — только при заданном сроке. Цифры — на
// момент загрузки подписки: клиент видит их при её обновлении (раз в 6 часов
// или по кнопке).
public function subscriptionUserinfo($i)
    {
        $client = $this->getSingbox()['inbounds'][0]['settings']['clients'][$i] ?? [];
        [$down, $up] = $this->userTraffic($i);
        $info        = ["upload=$up", "download=$down"];
        if (!empty($client['trafficlimit'])) {
            $info[] = 'total=' . (int) $client['trafficlimit'];
        }
        if (!empty($client['time'])) {
            $info[] = 'expire=' . (int) $client['time'];
        }
        return implode('; ', $info);
    }

public function addClashRuleSet($c)
    {
        $p = $this->getPacConf();
        if (!empty($p['rulessetlist']) && $c['add-rule-providers']) {
            $sets = $this->subscriptionRuleSetSources('clash', $p['rulessetlist']);
            $names = $this->ruleSetTags($sets);
            foreach (array_keys($sets) as $k) {
                $set = $this->parseRuleSetKey((string) $k);
                if (empty($set)) {
                    continue;
                }
                [$type, $behavior, $url] = [$set['type'], $set['behavior'], $set['url']];
                $name = $names[$k];
                if (preg_match('~\.(mrs|yaml|yml)$~', $url, $m)) {
                    $c['rule-providers'][$name] = [
                        'type'     => 'http',
                        'url'      => $url,
                        'interval' => $set['seconds'],
                        'behavior' => $behavior,
                        'format'   => $m[1],
                    ];
                    // Регистр имени политики НЕ меняем: mihomo ищет её точным
                    // совпадением (config/config.go: proxies[target]) и, не найдя,
                    // отвергает конфиг целиком. strtoupper() превращал группу
                    // "🎥YouTube" в "🎥YOUTUBE" — такой группы нет. К верхнему
                    // приводим только встроенные политики mihomo, чтобы введённое
                    // строчными "reject" продолжало работать как раньше.
                    $builtin = ['direct', 'reject', 'reject-drop', 'pass', 'pass-rule', 'compatible'];
                    $lower   = strtolower($type);
                    $action  = in_array($lower, $builtin, true) ? strtoupper($type) : $type;
                    if ($lower === 'reject' || $lower === 'reject-drop') {
                        // Блокировки — в начало списка, иначе их перехватит
                        // правило, стоящее выше.
                        array_unshift($c['rules'], ['RULE-SET', $name, $action]);
                    } else {
                        array_splice($c['rules'], count($c['rules']) - 1, 0, [['RULE-SET', $name, $action]]);
                    }
                }
            }
        }
        unset($c['add-rule-providers']);
        if (empty($c['rule-providers'])) {
            unset($c['rule-providers']);
        }
        return $c;
    }

public function clashRules($c, $uid, $domain)
    {
        $scheme = empty($this->nginxGetTypeCert()) ? 'http' : 'https';
        $hash   = $this->getHashBot();
        foreach ($c['rules'] as $v) {
            if (array_key_exists('list', $v)) {
                if ($v['type'] == 'RULE-SET') {
                    if (!empty($_GET['r']) && $v['name'] == $_GET['r']) {
                        header("Content-Disposition: attachment; filename={$v['name']}.yaml");
                        header('Content-Type: text/yaml');
                        switch ($v['name']) {
                            case 'process':
                            case 'package':
                                echo yaml_emit(['payload' => array_map(fn($e) => "PROCESS-NAME,$e", $v['list'])]);
                                break;

                            default:
                                echo yaml_emit(['payload' => array_map(function($e) {
                                    if (preg_match('~^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(/\d{1,2})?$~', $e, $m)) {
                                        return "IP-CIDR,$e" . (empty($m[1]) ? '/32' : '');
                                    } else {
                                        return "DOMAIN-SUFFIX,$e";
                                    }
                                }, $v['list'])]);
                                break;

                        }
                        exit;
                    }
                    $c['rule-providers'][$v['name']] = [
                        'type'     => 'http',
                        'url'      => "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
                            'h' => $hash,
                            't' => 'cl',
                            's' => $uid,
                            'r' => $v['name'],
                        ])),
                        'interval' => $this->botListInterval($v['interval'] ?? 0, true),
                        'behavior' => $v['behavior'],
                        'format'   => 'yaml',
                    ];
                    $tmp[] = "{$v['type']}, {$v['name']}, {$v['action']}";
                } else {
                    if (!empty($v['list'])) {
                        foreach ($v['list'] as $j) {
                            $tmp[] = "{$v['type']}, $j, {$v['action']}";
                        }
                    }
                }
            } else {
                $tmp[] = implode(', ', $v);
            }
        }
        $c['rules'] = $tmp;
        return $c;
    }

// В sing-box и outbounds, и endpoints доступны как цели маршрутизации.
private function singboxOutboundTargetTags($c)
    {
        return array_merge(
            array_column($c['outbounds'] ?? [], 'tag'),
            array_column($c['endpoints'] ?? [], 'tag')
        );
    }

// Последняя проверка перед выдачей клиенту: ссылка на несуществующую политику
// стоит не одного правила, а всего конфига — sing-box и mihomo отвергают такой
// файл целиком (mihomo: "proxy [X] not found"). Ссылки появляются от опечатки в
// имени группы в шаблоне, от несовпадения регистра (mihomo сверяет имена точно)
// и от ruleset'а, указывающего на группу, которой в шаблоне нет. Выкидываем
// такие ссылки, чтобы пропало одно правило, а не вся подписка.
public function validateClientConfig($type, $c)
    {
        if ($type === 'clash') {
            $known = array_merge(
                array_column($c['proxies'] ?? [], 'name'),
                array_column($c['proxy-groups'] ?? [], 'name'),
                // Встроенные политики mihomo (config/config.go).
                ['DIRECT', 'REJECT', 'REJECT-DROP', 'PASS', 'PASS-RULE', 'COMPATIBLE', 'GLOBAL']
            );
            $fallback = [];
            foreach ($c['proxies'] ?? [] as $p) {
                if (isset($this->outboundProtocols()[$p['type'] ?? ''])) {
                    $fallback[] = $p['name'];
                }
            }
            $fallback = $fallback ?: ['DIRECT'];
            foreach ($c['proxy-groups'] ?? [] as $k => $g) {
                if (!isset($g['proxies']) || !is_array($g['proxies'])) {
                    continue;
                }
                $members = array_values(array_intersect($g['proxies'], $known));
                if (empty($members) && empty($g['use'])) {
                    $members = $fallback;
                }
                $c['proxy-groups'][$k]['proxies'] = $members;
            }
            // К этому месту clashRules() уже свела правила к строкам вида
            // "RULE-SET, имя, политика" — политика всегда последняя.
            foreach ($c['rules'] ?? [] as $k => $rule) {
                $parts  = array_map('trim', explode(',', (string) $rule));
                $target = end($parts);
                $drop   = !in_array($target, $known, true);
                if (!$drop && ($parts[0] ?? '') === 'RULE-SET') {
                    $drop = !isset($c['rule-providers'][$parts[1] ?? '']);
                }
                if ($drop) {
                    unset($c['rules'][$k]);
                }
            }
            if (isset($c['rules'])) {
                $c['rules'] = array_values($c['rules']);
            }
            return $c;
        }

        $tags     = $this->singboxOutboundTargetTags($c);
        $fallback = [];
        foreach ($c['outbounds'] ?? [] as $o) {
            if (isset($this->outboundProtocols()[$o['type'] ?? ''])) {
                $fallback[] = $o['tag'];
            }
        }
        $fallback = $fallback ?: (in_array('direct', $tags, true) ? ['direct'] : []);
        foreach ($c['outbounds'] ?? [] as $k => $o) {
            if (!isset($o['outbounds']) || !is_array($o['outbounds'])) {
                continue;
            }
            $members = array_values(array_intersect($o['outbounds'], $tags));
            if (empty($members) && !empty($fallback)) {
                $members = $fallback;
            }
            $c['outbounds'][$k]['outbounds'] = $members;
            if (isset($o['default']) && !in_array($o['default'], $members, true)) {
                $c['outbounds'][$k]['default'] = $members[0] ?? '';
            }
        }
        foreach ($c['route']['rules'] ?? [] as $k => $r) {
            if (isset($r['outbound']) && !in_array($r['outbound'], $tags, true)) {
                unset($c['route']['rules'][$k]);
            }
        }
        if (isset($c['route']['rules'])) {
            $c['route']['rules'] = array_values($c['route']['rules']);
        }
        if (!empty($c['route']['final']) && !in_array($c['route']['final'], $tags, true)) {
            $c['route']['final'] = in_array('direct', $tags, true) ? 'direct' : ($tags[0] ?? '');
        }
        return $c;
    }

public function getSubscriptionServers()
    {
        // Гео-теги считаются один раз при создании сервера (assignGeoTag()) и
        // тут просто читаются — пересчёта на лету нет, чтобы обозначение не
        // "плавало" между запросами подписки. Нода попадает в список только
        // если синхронизирована по пользователям и у неё есть рабочий домен+
        // сертификат — иначе клиент получил бы нерабочий фоллбэк.
        $pac         = $this->getPacConf();
        $mainGeoTag  = $this->ensureMainGeoTag();
        $mainCountry = preg_replace('~\d+$~', '', $mainGeoTag);
        $servers     = [[
            'tag'             => $this->countryFlag($mainCountry) . $mainGeoTag,
            'geoTag'          => $mainGeoTag,
            'domain'          => ($pac['domain'] ?? null) ?: $this->ip,
            'hash'            => $this->getHashBot(),
            'naiveSubdomain'  => $pac['naiveSubdomain'] ?? '',
            'anytlsSubdomain' => $pac['anytlsSubdomain'] ?? '',
            'outboundsOff'    => $pac['outboundsOff'] ?? [],
            'isMain'          => true,
        ]];
        foreach ($pac['nodes'] ?? [] as $node) {
            if (!empty($node['off']) || empty($node['usersSynced']) || empty($node['domain']) || empty($node['cert']) || empty($node['geoTag'])) {
                continue;
            }
            $country   = preg_replace('~\d+$~', '', $node['geoTag']);
            $servers[] = [
                'tag'             => $this->countryFlag($country) . $node['geoTag'],
                'geoTag'          => $node['geoTag'],
                'domain'          => $node['domain'],
                'hash'            => $node['hash'] ?? '',
                'naiveSubdomain'  => $node['naiveSubdomain'] ?? '',
                'anytlsSubdomain' => $node['anytlsSubdomain'] ?? '',
                'outboundsOff'    => $node['outboundsOff'] ?? [],
                'isMain'          => false,
            ];
        }
        return $servers;
    }

public function outboundProtocols()
    {
        // Канонический список протоколов-переключателей — общий для Бота и
        // нод, одни и те же ключи хранятся в pac['outboundsOff']/
        // node['outboundsOff']. Не каждый формат подписки поддерживает все 4
        // (clash — без naive, xray — только vless/hysteria2), но сам
        // переключатель один и тот же для всех форматов сразу.
        return [
            'vless'     => 'Vless',
            'hysteria2' => 'Hysteria2',
            'naive'     => 'Naive',
            'anytls'    => 'AnyTLS',
        ];
    }

// Выключенные протоколы у свежей установки Бота и у только что добавленной
// ноды: по умолчанию включены только Vless и Hysteria2. Записывается явно в
// момент первичной настройки (sslip(), finishAddNode()), а не выводится из
// отсутствия ключа — иначе у работающих установок, где переключатели никто не
// трогал, Naive и AnyTLS пропали бы при обновлении.
public function defaultOutboundsOff()
    {
        return ['naive' => true, 'anytls' => true];
    }

public function outboundsOffFor($nodeId = null)
    {
        return $nodeId !== null
            ? ($this->getNode($nodeId)['outboundsOff'] ?? [])
            : ($this->getPacConf()['outboundsOff'] ?? []);
    }

public function toggleOutbound($proto, $nodeId = null)
    {
        if ($nodeId !== null) {
            $node = $this->getNode($nodeId);
            if (empty($node)) {
                return;
            }
            $node['outboundsOff'][$proto] = empty($node['outboundsOff'][$proto]);
            $this->setNode($nodeId, $node);
        } else {
            $pac = $this->getPacConf();
            $pac['outboundsOff'][$proto] = empty($pac['outboundsOff'][$proto]);
            $this->setPacConf($pac);
        }
        $this->outboundsMenu($nodeId);
    }

public function outboundsMenu($nodeId = null)
    {
        if ($nodeId !== null && empty($this->getNode($nodeId))) {
            $r = $this->nodesMenu();
            $this->update($this->input['chat'], $this->input['message_id'], $r['text'], $r['data']);
            return;
        }
        $off = $this->outboundsOffFor($nodeId);
        if ($nodeId !== null) {
            $node = $this->getNode($nodeId);
            $text[] = $this->i18n('menu') . " -> " . $this->i18n('nodes') . " -> {$node['label']} -> " . $this->i18n('outbounds');
        } else {
            $text[] = $this->i18n('menu') . " -> " . $this->i18n('vless') . " -> " . $this->i18n('outbounds');
        }
        $data = [];
        foreach ($this->outboundProtocols() as $key => $label) {
            $enabled = empty($off[$key]);
            $data[]  = [
                [
                    'text'          => $label,
                    'callback_data' => $nodeId !== null ? "/toggleOutbound {$key} {$nodeId}" : "/toggleOutbound {$key}",
                ],
                [
                    'text'          => $enabled ? '🟢' : '🔴',
                    'callback_data' => $nodeId !== null ? "/toggleOutbound {$key} {$nodeId}" : "/toggleOutbound {$key}",
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => $nodeId !== null ? "/nodeMenu {$nodeId}" : "/singbox",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

public function filterMainOutbounds($type, $c)
    {
        // Выключенные на Боте протоколы вырезаются из origin-шаблона ещё до
        // любых других мутаций — единая точка для si/s/cl, срабатывает и без
        // нод (buildXxxMultiOutbounds() для однонодовых/безнодовых установок
        // вообще не вызывается).
        $off = $this->getPacConf()['outboundsOff'] ?? [];
        if (empty($off)) {
            return $c;
        }
        switch ($type) {
            case 'sing':
                return $this->filterSingOutbounds($c, $off);
            case 'clash':
                return $this->filterClashOutbounds($c, $off);
            case 'xray':
                return $this->filterXrayOutbounds($c, $off);
        }
        return $c;
    }

public function filterSingOutbounds($c, $off)
    {
        $removedTags = [];
        foreach ($c['outbounds'] ?? [] as $k => $o) {
            if (!empty($o['type']) && !empty($off[$o['type']])) {
                $removedTags[] = $o['tag'];
                unset($c['outbounds'][$k]);
            }
        }
        if (empty($removedTags)) {
            return $c;
        }
        $c['outbounds'] = array_values($c['outbounds']);
        // Чистим ВСЕ группы, а не только Proxy/⚡️Auto: в своей группе админа
        // осталась бы ссылка на выключенный протокол, а outbound с таким тегом
        // уже удалён — sing-box отвергает такой конфиг целиком.
        $left = [];
        foreach ($c['outbounds'] as $o) {
            if (isset($this->outboundProtocols()[$o['type'] ?? ''])) {
                $left[] = $o['tag'];
            }
        }
        foreach ($c['outbounds'] as $k => $o) {
            if (!isset($o['outbounds']) || !is_array($o['outbounds'])) {
                continue;
            }
            $members = array_values(array_diff($o['outbounds'], $removedTags));
            // Пустую группу sing-box не принимает ("missing tags") — кладём
            // оставшиеся протоколы Бота, а если выключены все, то direct.
            if (empty($members)) {
                $members = $left ?: ['direct'];
            }
            $c['outbounds'][$k]['outbounds'] = $members;
            if (isset($o['default']) && !in_array($o['default'], $members, true)) {
                $c['outbounds'][$k]['default'] = $members[0];
            }
        }
        return $c;
    }

public function filterClashOutbounds($c, $off)
    {
        $removedNames = [];
        foreach ($c['proxies'] ?? [] as $k => $p) {
            if (!empty($p['type']) && !empty($off[$p['type']])) {
                $removedNames[] = $p['name'];
                unset($c['proxies'][$k]);
            }
        }
        if (empty($removedNames)) {
            return $c;
        }
        $c['proxies'] = array_values($c['proxies']);
        // Чистим ВСЕ группы, а не только ту, что названа "Proxy": имя группы
        // админ может поменять, и в переименованной (как и в своей) осталась бы
        // ссылка на удалённый прокси — mihomo такой конфиг не грузит.
        $left = [];
        foreach ($c['proxies'] as $p) {
            if (isset($this->outboundProtocols()[$p['type'] ?? ''])) {
                $left[] = $p['name'];
            }
        }
        foreach ($c['proxy-groups'] ?? [] as $k => $g) {
            if (!isset($g['proxies']) || !is_array($g['proxies'])) {
                continue;
            }
            $members = array_values(array_diff($g['proxies'], $removedNames));
            // Пустая группа — ошибка mihomo ("`use` or `proxies` missing"),
            // кроме случая, когда участники берутся из провайдеров (use).
            if (empty($members) && empty($g['use'])) {
                $members = $left ?: ['DIRECT'];
            }
            $c['proxy-groups'][$k]['proxies'] = $members;
        }
        return $c;
    }

public function filterXrayOutbounds($c, $off)
    {
        // У xray-core protocol для HY2 — "hysteria" (не "hysteria2", в
        // отличие от sing/clash), naive/anytls тут вообще нет outbound'ов.
        $map         = ['vless' => 'vless', 'hysteria2' => 'hysteria'];
        $removedTags = [];
        foreach ($c['outbounds'] ?? [] as $k => $o) {
            foreach ($map as $key => $xrayType) {
                if (($o['protocol'] ?? null) === $xrayType && !empty($off[$key])) {
                    $removedTags[] = $o['tag'];
                    unset($c['outbounds'][$k]);
                }
            }
        }
        if (empty($removedTags)) {
            return $c;
        }
        $c['outbounds'] = array_values($c['outbounds']);
        // "Proxy" (Vless) — единственный тег, на который ссылаются
        // routing.rules; если его выключили, а HY2 жив — переключаем правила
        // на HY2. Если выключить оба сразу — роутинг останется битым, это
        // осознанная граница: для xray без selector'а восстанавливать тут
        // нечем, а полное отключение проксирования — маловероятный сценарий.
        if (in_array('Proxy', $removedTags, true)) {
            $stillHasHy2 = (bool) array_filter($c['outbounds'], fn ($o) => ($o['tag'] ?? null) === 'HY2');
            if ($stillHasHy2) {
                foreach ($c['routing']['rules'] ?? [] as $k => $r) {
                    if (($r['outboundTag'] ?? null) === 'Proxy') {
                        $c['routing']['rules'][$k]['outboundTag'] = 'HY2';
                    }
                }
            }
        }
        return $c;
    }

public function applyMultiServerOutbounds($type, $c, $rawTemplate, $outbound, $uid, $username, $password)
    {
        switch ($type) {
            case 'sing':
                return $this->buildSingMultiOutbounds($c, $rawTemplate['outbounds'] ?? [], $this->getSubscriptionServers(), $outbound, $uid, $username, $password);
            case 'clash':
                return $this->buildClashMultiOutbounds($c, $rawTemplate['proxies'] ?? [], $this->getSubscriptionServers(), $outbound, $uid, $password);
            case 'xray':
                return $this->buildXrayMultiOutbounds($c, $rawTemplate['outbounds'] ?? [], $this->getSubscriptionServers(), $uid);
        }
        return $c;
    }

public function buildSingMultiOutbounds($c, $rawOutbounds, $servers, $outbound, $uid, $username, $password)
    {
        // Главный сервер уже в финальном виде прямо в origin-шаблоне —
        // correctSingOriginTags() один раз (при первом определении гео-тега
        // Бота) переименовала Vless/HY2/Naive/AnyTLS в "{флаг}{код}|Протокол"
        // и поправила outbounds/default у "Proxy"/"⚡️Auto". Поэтому тут
        // сопоставляем протокольные объекты по type (не по тегу — тег уже не
        // "vless-out", а конечное имя), и клонируем только под НОД, не под
        // главный — для него клонировать нечего, он уже там как есть.
        $protocols = [
            'vless'     => 'Vless',
            'hysteria2' => 'Hy2',
            'naive'     => 'Naive',
            'anytls'    => 'Anytls',
        ];
        // Шаблоны протоколов берём из $rawOutbounds (ДО filterMainOutbounds())
        // — иначе выключенный на Боте протокол вырезан из $c и клонировать
        // его для ноды, где он может быть включён, было бы нечем. Proxy/Auto
        // ищем в уже отфильтрованном $c — их filterMainOutbounds() не трогает.
        $templates = [];
        foreach ($rawOutbounds as $o) {
            if (isset($protocols[$o['type'] ?? ''])) {
                $templates[$o['type']] = $o;
            }
        }
        $proxyIdx = null;
        $autoIdx  = null;
        foreach ($c['outbounds'] ?? [] as $k => $o) {
            if (($o['tag'] ?? null) === 'Proxy') {
                $proxyIdx = $k;
            } elseif (($o['tag'] ?? null) === '⚡️Auto') {
                $autoIdx = $k;
            }
        }
        // Без Proxy/⚡️Auto в шаблоне ноды просто не добавляются в общие группы —
        // но плейсхолдеры в своих группах админа всё равно разворачиваются
        // ниже. Раньше тут был return, и они уходили клиенту буквально.
        // Нода, явно упомянутая где-то в шаблоне плейсхолдером
        // "~{тег}:outbounds~" (в любой другой группе — своей кастомной,
        // например), в дефолтные Proxy/⚡️Auto не попадает — ровно как
        // задокументировано в readme: только неупомянутые нигде ноды
        // заполняют группу по умолчанию. Сама она всё равно клонируется и
        // регистрируется в $byGeo — иначе той кастомной группе нечего будет
        // подставить.
        // Два условия, без которых упомянутая нода всё равно попадала в общие
        // группы. JSON_UNESCAPED_UNICODE: по умолчанию json_encode() пишет эмодзи
        // флага escape-последовательностями, и найденный тег не совпадал с тегом
        // ноды. [^~"]+ вместо .+?: иначе совпадение начиналось с первой тильды
        // в JSON (например, ~domain~ у прокси, стоящих до групп) и тянулось до
        // ":outbounds~" через половину конфига.
        preg_match_all('/~([^~"]+):outbounds~/u', json_encode($c, JSON_UNESCAPED_UNICODE), $mClaimed);
        $claimed = array_unique($mClaimed[1] ?? []);

        $newTags      = [];
        $newOutbounds = [];
        $byGeo        = [];
        foreach ($servers as $s) {
            if (!empty($s['isMain'])) {
                // Уже есть в шаблоне как есть — просто регистрируем теги для
                // "~{тег}:outbounds~" в ручных группах, ничего не клонируем.
                // Выключенный на Боте протокол уже вырезан из $c
                // (filterMainOutbounds()) — тег под него не регистрируем.
                foreach ($protocols as $type => $label) {
                    if (!empty($s['outboundsOff'][$type])) {
                        continue;
                    }
                    $byGeo[$s['tag']][] = "{$s['tag']}|{$label}";
                }
                continue;
            }
            $excluded = in_array($s['tag'], $claimed, true);
            foreach ($protocols as $type => $label) {
                if (!empty($s['outboundsOff'][$type])) {
                    continue;
                }
                $tpl = $templates[$type] ?? null;
                if (empty($tpl)) {
                    continue;
                }
                $tag   = "{$s['tag']}|{$label}";
                $clone = json_decode($this->replaceTags(json_encode($tpl), [
                    '~domain~'        => $s['domain'],
                    '~uid~'           => $uid,
                    '~wspath~'        => "/ws{$s['hash']}",
                    '~naive_domain~'  => "{$s['naiveSubdomain']}.{$s['domain']}",
                    '~anytls_domain~' => "{$s['anytlsSubdomain']}.{$s['domain']}",
                    '~password~'      => $password,
                    '~username~'      => $username,
                ]), true);
                $clone['tag']   = $tag;
                $newOutbounds[] = $clone;
                $byGeo[$s['tag']][] = $tag;
                if (!$excluded) {
                    $newTags[] = $tag;
                }
            }
        }
        if (!empty($newTags) && $proxyIdx !== null && $autoIdx !== null) {
            $c['outbounds'][$proxyIdx]['outbounds'] = array_merge($c['outbounds'][$proxyIdx]['outbounds'], $newTags);
            $c['outbounds'][$autoIdx]['outbounds']  = array_merge($c['outbounds'][$autoIdx]['outbounds'], $newTags);
        }
        $c['outbounds'] = array_merge($c['outbounds'], $newOutbounds);
        // Ручные группы админа (любой другой outbound с type:selector/urltest
        // в шаблоне) могут ссылаться на конкретный сервер плейсхолдером
        // "~{флаг}{код}:outbounds~" — он разворачивается тут же.
        $groups = $this->geoPlaceholderGroups($c, 'sing');
        return $this->fillEmptyGeoGroups($this->expandGeoPlaceholders($c, $byGeo), 'sing', $groups, $this->mainGeoTags($servers, $byGeo));
    }

public function expandGeoPlaceholders($c, $byGeo)
    {
        return $this->expandGeoInArray($c, $byGeo);
    }

public function expandGeoInArray($arr, $byGeo)
    {
        // Строковой заменой ("~🇷🇺RU:outbounds~" -> список тегов) это не
        // сделать безопасно: если нода недоступна и её нет в $byGeo, надо
        // УБРАТЬ элемент из массива, а не оставить битый текст — иначе
        // клиент получит невалидный JSON-конфиг и может отказаться
        // импортировать его целиком, не только эту группу. Поэтому
        // разбираем как массив. Плейсхолдер — "~{тег сервера}:outbounds~",
        // тег сервера — тот же, что уже виден в реальных outbound'ах
        // ({флаг}{код}, например "🇷🇺RU").
        if (!is_array($arr)) {
            return $arr;
        }
        $isList = array_keys($arr) === range(0, count($arr) - 1);
        $result = [];
        foreach ($arr as $k => $v) {
            if ($isList && is_string($v) && preg_match('/^~(.+):outbounds~$/u', $v, $m)) {
                foreach ($byGeo[$m[1]] ?? [] as $tag) {
                    $result[] = $tag;
                }
                continue;
            }
            $v = is_array($v) ? $this->expandGeoInArray($v, $byGeo) : $v;
            if ($isList) {
                $result[] = $v;
            } else {
                $result[$k] = $v;
            }
        }
        return $result;
    }

public function buildClashMultiOutbounds($c, $rawProxies, $servers, $outbound, $uid, $password)
    {
        // Тот же принцип, что и в buildSingMultiOutbounds(): протоколы matчатся
        // по type (не по имени — оно уже переименовано одноразовой коррекцией
        // origin-шаблона, correctClashOriginTags()), группа "Proxy" — по
        // фиксированному имени, не по алиасу $outbound. mihomo/clash не
        // поддерживает naive — в шаблоне его и нет. Отдельной "Auto"-группы
        // тут не нужно — сам type:fallback уже умеет health-check выбор.
        // Шаблоны — из $rawProxies (ДО filterMainOutbounds()), см. коммент в
        // buildSingMultiOutbounds() — иначе выключенный на Боте протокол
        // нечем клонировать для ноды, у которой он может быть включён.
        $protocols = [
            'vless'     => 'Vless',
            'hysteria2' => 'Hy2',
            'anytls'    => 'Anytls',
        ];
        $templates = [];
        foreach ($rawProxies as $p) {
            if (isset($protocols[$p['type'] ?? ''])) {
                $templates[$p['type']] = $p;
            }
        }
        $proxyIdx = null;
        foreach ($c['proxy-groups'] ?? [] as $k => $g) {
            if (($g['name'] ?? null) === 'Proxy') {
                $proxyIdx = $k;
                break;
            }
        }
        // Без группы Proxy ноды в общую группу не добавляются, но плейсхолдеры
        // в группах админа всё равно разворачиваются — см. sing-box выше.
        // Та же логика "упомянут где-то явно — не попадает в дефолт", что и
        // в buildSingMultiOutbounds() — см. коммент там.
        // Два условия, без которых упомянутая нода всё равно попадала в общие
        // группы. JSON_UNESCAPED_UNICODE: по умолчанию json_encode() пишет эмодзи
        // флага escape-последовательностями, и найденный тег не совпадал с тегом
        // ноды. [^~"]+ вместо .+?: иначе совпадение начиналось с первой тильды
        // в JSON (например, ~domain~ у прокси, стоящих до групп) и тянулось до
        // ":outbounds~" через половину конфига.
        preg_match_all('/~([^~"]+):outbounds~/u', json_encode($c, JSON_UNESCAPED_UNICODE), $mClaimed);
        $claimed = array_unique($mClaimed[1] ?? []);

        $newNames   = [];
        $newProxies = [];
        $byGeo      = [];
        foreach ($servers as $s) {
            if (!empty($s['isMain'])) {
                // Уже корректный вид в самом шаблоне — просто регистрируем
                // для "~{тег}:outbounds~" в кастомных группах админа, повторно
                // не клонируем и не дублируем в proxies. Выключенный на Боте
                // протокол уже вырезан из $c (filterMainOutbounds()).
                foreach ($protocols as $type => $label) {
                    if (!empty($s['outboundsOff'][$type])) {
                        continue;
                    }
                    $byGeo[$s['tag']][] = "{$s['tag']}|{$label}";
                }
                continue;
            }
            $excluded = in_array($s['tag'], $claimed, true);
            foreach ($protocols as $type => $label) {
                if (!empty($s['outboundsOff'][$type])) {
                    continue;
                }
                $tpl = $templates[$type] ?? null;
                if (empty($tpl)) {
                    continue;
                }
                $name  = "{$s['tag']}|{$label}";
                $clone = json_decode($this->replaceTags(json_encode($tpl), [
                    '~domain~'        => $s['domain'],
                    '~uid~'           => $uid,
                    '~wspath~'        => "/ws{$s['hash']}",
                    '~anytls_domain~' => "{$s['anytlsSubdomain']}.{$s['domain']}",
                    '~password~'      => $password,
                ]), true);
                $clone['name'] = $name;
                $newProxies[]  = $clone;
                $byGeo[$s['tag']][] = $name;
                if (!$excluded) {
                    $newNames[] = $name;
                }
            }
        }
        if (!empty($newNames) && $proxyIdx !== null) {
            $c['proxy-groups'][$proxyIdx]['proxies'] = array_merge($c['proxy-groups'][$proxyIdx]['proxies'], $newNames);
        }
        $c['proxies'] = array_merge($c['proxies'] ?? [], $newProxies);
        $groups = $this->geoPlaceholderGroups($c, 'clash');
        return $this->fillEmptyGeoGroups($this->expandGeoPlaceholders($c, $byGeo), 'clash', $groups, $this->mainGeoTags($servers, $byGeo));
    }

// Имена групп, в списке участников которых есть плейсхолдер "~{тег}:outbounds~".
// Считается ДО разворачивания — после него уже не отличить свою группу от любой.
public function geoPlaceholderGroups($c, $type)
    {
        [$listKey, $nameKey, $itemsKey] = $type === 'clash' ? ['proxy-groups', 'name', 'proxies'] : ['outbounds', 'tag', 'outbounds'];
        $names = [];
        foreach ($c[$listKey] ?? [] as $g) {
            foreach ((array) ($g[$itemsKey] ?? []) as $item) {
                if (is_string($item) && preg_match('/^~.+:outbounds~$/u', $item)) {
                    $names[] = $g[$nameKey] ?? null;
                    break;
                }
            }
        }
        return array_values(array_filter($names, 'is_string'));
    }

// Теги протоколов Бота, зарегистрированные сборщиком для плейсхолдеров.
public function mainGeoTags($servers, $byGeo)
    {
        foreach ($servers as $s) {
            if (!empty($s['isMain'])) {
                return $byGeo[$s['tag']] ?? [];
            }
        }
        return [];
    }

// Группа с плейсхолдерами после разворачивания может остаться пустой — все её
// серверы недоступны (нода выключена, не синхронизирована, удалена). Пустую
// группу отвергают оба клиента: sing-box — "missing tags", mihomo — "`use` or
// `proxies` missing", то есть ломался бы весь конфиг. В такую группу кладём
// протоколы Бота: трафик временно идёт через Бота, пока нода не вернётся.
public function fillEmptyGeoGroups($c, $type, $groups, $mainTags)
    {
        [$listKey, $nameKey, $itemsKey] = $type === 'clash' ? ['proxy-groups', 'name', 'proxies'] : ['outbounds', 'tag', 'outbounds'];
        // Подставляем только то, что в конфиге реально есть: теги протоколов
        // Бота сборщик выводит как "{тег}|{протокол}", а шаблон, который никто
        // не переименовывал (correct*OriginTags()), может называть их иначе —
        // ссылка на несуществующий outbound/прокси сломала бы конфиг так же,
        // как пустая группа.
        $existing = $type === 'clash'
            ? array_column($c['proxies'] ?? [], 'name')
            : array_column($c['outbounds'] ?? [], 'tag');
        $mainTags = array_values(array_filter($mainTags, fn ($t) => in_array($t, $existing, true)));
        // У Бота могут быть выключены все протоколы — тогда хотя бы direct,
        // чтобы конфиг оставался рабочим.
        $fallback = $mainTags ?: [$type === 'clash' ? 'DIRECT' : 'direct'];
        foreach ($c[$listKey] ?? [] as $k => $g) {
            if (!in_array($g[$nameKey] ?? null, $groups, true)) {
                continue;
            }
            // У mihomo-группы с провайдерами (use) пустой список proxies — норма.
            if (empty($g[$itemsKey]) && ($type !== 'clash' || empty($g['use']))) {
                $c[$listKey][$k][$itemsKey] = $fallback;
            }
            // selector sing-box с default на выпавший сервер: "default outbound
            // not found" — без default выбирается первый из списка.
            if ($type !== 'clash' && isset($g['default']) && !in_array($g['default'], $c[$listKey][$k][$itemsKey], true)) {
                unset($c[$listKey][$k]['default']);
            }
        }
        return $c;
    }

public function buildXrayMultiOutbounds($c, $rawOutbounds, $servers, $uid)
    {
        // Нативного selector/urltest в xray-core нет — по договорённости
        // просто добавляем ноды как ещё outbound'ы в список, без auto-test.
        // Шаблон — из $rawOutbounds (ДО filterMainOutbounds()): если Vless
        // выключен у Бота, клонировать для ноды, где он может быть включён,
        // всё равно нужно из чего-то.
        $tpl = null;
        foreach ($rawOutbounds as $o) {
            if (($o['protocol'] ?? null) === 'vless' && isset($o['settings']['vnext'])) {
                $tpl = $o;
                break;
            }
        }
        if (empty($tpl)) {
            return $c;
        }
        foreach ($servers as $s) {
            if (!empty($s['isMain']) || !empty($s['outboundsOff']['vless'])) {
                continue;
            }
            $tag   = "{$s['tag']}|Vless";
            $clone = json_decode($this->replaceTags(json_encode($tpl), [
                '~domain~' => $s['domain'],
                '~uid~'    => $uid,
                '~wspath~' => "/ws{$s['hash']}",
            ]), true);
            $clone['tag']     = $tag;
            $c['outbounds'][] = $clone;
        }
        return $c;
    }

public function replaceTags($subject, $tags)
    {
        return str_replace(array_keys($tags), array_values($tags), $subject);
    }

// Плейсхолдеры нод в шаблонах: <node> — geoTag в нижнем регистре
// (DE1 -> de1). Значения строятся только по тем нодам, что попадают в
// подписку (getSubscriptionServers()), поэтому у недоступной ноды
// плейсхолдер не разрешается, а outbound с ним удаляется.
public function nodePlaceholderPrefix($geoTag)
    {
        return strtolower(preg_replace('~[^a-z0-9]+~i', '', (string) $geoTag));
    }

public function nodePlaceholderTags(array $servers)
    {
        $tags = [];
        foreach ($servers as $s) {
            $p = $this->nodePlaceholderPrefix($s['geoTag'] ?? '');
            if ($p === '') {
                continue;
            }
            $domain = (string) ($s['domain'] ?? '');
            $tags["~{$p}_domain~"]        = $domain;
            $tags["~{$p}_wspath~"]        = '/ws' . ($s['hash'] ?? '');
            $tags["~{$p}_naive_domain~"]  = ($s['naiveSubdomain'] ?? '') . '.' . $domain;
            $tags["~{$p}_anytls_domain~"] = ($s['anytlsSubdomain'] ?? '') . '.' . $domain;
        }
        return $tags;
    }

// Протокол outbound'а в терминах outboundsOff ноды (vless/hysteria2/naive/
// anytls). null — тип не относится к нашим протоколам (direct/selector/...).
public function nodeOutboundProtocol($type, array $o)
    {
        if ($type === 'xray') {
            $map = ['vless' => 'vless', 'hysteria' => 'hysteria2'];
            return $map[$o['protocol'] ?? ''] ?? null;
        }
        $proto = $o['type'] ?? '';
        return isset($this->outboundProtocols()[$proto]) ? $proto : null;
    }

// Ссылка на upstream-outbound у разных форматов: sing-box detour,
// mihomo dialer-proxy, xray dialerProxy/proxySettings.tag.
public function nodeOutboundDetourRef($type, array $o)
    {
        if ($type === 'clash') {
            return $o['dialer-proxy'] ?? null;
        }
        if ($type === 'xray') {
            $ss    = $o['streamSettings'] ?? [];
            if (!is_array($ss)) {
                return null;
            }
            $sock  = is_array($ss['sockopt'] ?? null) ? $ss['sockopt'] : [];
            $proxy = is_array($ss['proxySettings'] ?? null) ? $ss['proxySettings'] : [];
            return $sock['dialerProxy'] ?? $proxy['tag'] ?? null;
        }
        return $o['detour'] ?? null;
    }

// Удаляет из шаблона outbound'ы/proxy, которые ссылаются на ноду, которой
// нет в подписке (off/не синхронизирована/без домена/сертификата/geoTag),
// или на протокол, выключенный у этой ноды (outboundsOff). Ссылки detour на
// удалённые теги удаляются каскадом: иначе sing-box/mihomo отвергнут конфиг.
public function filterNodePlaceholderOutbounds($type, $c, array $servers)
    {
        $byPrefix  = [];
        $validTags = $this->nodePlaceholderTags($servers);
        foreach ($servers as $s) {
            $p = $this->nodePlaceholderPrefix($s['geoTag'] ?? '');
            if ($p !== '' && !isset($byPrefix[$p])) {
                $byPrefix[$p] = $s;
            }
        }
        [$listKey, $nameKey] = $type === 'clash' ? ['proxies', 'name'] : ['outbounds', 'tag'];
        if (empty($c[$listKey]) || !is_array($c[$listKey])) {
            return $c;
        }
        $removed = [];
        foreach ($c[$listKey] as $k => $o) {
            if (!is_array($o)) {
                continue;
            }
            $json = json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!preg_match_all('#~([a-z0-9]+)_(?:domain|wspath|naive_domain|anytls_domain)~#i', (string) $json, $m)) {
                continue;
            }
            $drop = false;
            // Написание плейсхолдера должно совпадать с ключом подстановки
            // (нижний регистр): иначе str_replace его не заменит и в конфиг
            // уйдёт литерал.
            foreach ($m[0] as $ph) {
                if (!array_key_exists($ph, $validTags)) {
                    $drop = true;
                    break;
                }
            }
            if (!$drop) {
                foreach (array_unique(array_map('strtolower', $m[1])) as $prefix) {
                    if (!isset($byPrefix[$prefix])) {
                        $drop = true;
                        break;
                    }
                    $proto = $this->nodeOutboundProtocol($type, (array) $o);
                    if ($proto !== null && !empty($byPrefix[$prefix]['outboundsOff'][$proto])) {
                        $drop = true;
                        break;
                    }
                }
            }
            if ($drop) {
                $removed[] = (string) ($o[$nameKey] ?? '');
                unset($c[$listKey][$k]);
            }
        }
        $c[$listKey] = array_values($c[$listKey]);
        // Каскад: outbound, который сам ссылается detour'ом на удалённый тег,
        // тоже невалиден — убираем и его.
        $changed = !empty($removed);
        while ($changed) {
            $changed = false;
            foreach ($c[$listKey] as $k => $o) {
                if (!is_array($o)) {
                    continue;
                }
                $ref = $this->nodeOutboundDetourRef($type, (array) $o);
                if ($ref !== null && $ref !== '' && in_array($ref, $removed, true)) {
                    $removed[] = (string) ($o[$nameKey] ?? '');
                    unset($c[$listKey][$k]);
                    $changed = true;
                }
            }
            $c[$listKey] = array_values($c[$listKey]);
        }
        if ($type === 'sing' && !empty($c['dns']['servers']) && is_array($c['dns']['servers'])) {
            foreach ($c['dns']['servers'] as $k => $srv) {
                if (is_array($srv) && isset($srv['detour']) && in_array($srv['detour'], $removed, true)) {
                    unset($c['dns']['servers'][$k]['detour']);
                }
            }
        }
        return $c;
    }

// Финальная чистка ссылок на уже не существующие outbound'ы: detour может
// указывать на клон ноды, который не сгенерировался (протокол выключен,
// нода не попала в подписку). Группы и route для sing/clash чистит
// validateClientConfig() ниже; для xray отдельной ветки нет — правила и
// балансировщики чистим здесь.
public function pruneDanglingOutboundRefs($type, $c)
    {
        [$listKey, $nameKey] = $type === 'clash' ? ['proxies', 'name'] : ['outbounds', 'tag'];
        if (empty($c[$listKey]) || !is_array($c[$listKey])) {
            return $c;
        }
        $tags = $type === 'sing'
            ? $this->singboxOutboundTargetTags($c)
            : array_column(array_filter($c[$listKey], 'is_array'), $nameKey);
        // В mihomo dialer-proxy может ссылаться и на группу, а не только на
        // прокси: группа остаётся валидной, даже если её участник удалён.
        $known = $tags;
        if ($type === 'clash') {
            $known = array_merge($known, array_column(array_filter($c['proxy-groups'] ?? [], 'is_array'), 'name'));
        }
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($c[$listKey] as $k => $o) {
                if (!is_array($o)) {
                    continue;
                }
                $ref = $this->nodeOutboundDetourRef($type, (array) $o);
                if ($ref !== null && $ref !== '' && !in_array($ref, $known, true)) {
                    $name = (string) ($o[$nameKey] ?? '');
                    unset($c[$listKey][$k]);
                    $tags  = array_values(array_diff($tags, [$name]));
                    $known = array_values(array_diff($known, [$name]));
                    $changed = true;
                }
            }
            $c[$listKey] = array_values($c[$listKey]);
        }
        if ($type === 'sing' && !empty($c['dns']['servers']) && is_array($c['dns']['servers'])) {
            foreach ($c['dns']['servers'] as $k => $srv) {
                if (is_array($srv) && isset($srv['detour']) && !in_array($srv['detour'], $tags, true)) {
                    unset($c['dns']['servers'][$k]['detour']);
                }
            }
        }
        if ($type === 'xray') {
            $balancers = [];
            foreach ($c['routing']['balancers'] ?? [] as $k => $b) {
                $selector = array_values(array_intersect($b['selector'] ?? [], $tags));
                if (empty($selector)) {
                    unset($c['routing']['balancers'][$k]);
                    continue;
                }
                $c['routing']['balancers'][$k]['selector'] = $selector;
                $balancers[] = (string) ($b['tag'] ?? '');
            }
            if (isset($c['routing']['balancers'])) {
                $c['routing']['balancers'] = array_values($c['routing']['balancers']);
            }
            foreach ($c['routing']['rules'] ?? [] as $k => $r) {
                if ((isset($r['outboundTag']) && !in_array($r['outboundTag'], $tags, true))
                    || (isset($r['balancerTag']) && !in_array($r['balancerTag'], $balancers, true))) {
                    unset($c['routing']['rules'][$k]);
                }
            }
            if (isset($c['routing']['rules'])) {
                $c['routing']['rules'] = array_values($c['routing']['rules']);
            }
        }
        return $c;
    }

// Ключ rulessetlist: outbound[:behavior]:time:URL. behavior нужен mihomo
// (по умолчанию domain), time — секунды голой цифрой (60) или с единицей
// (60s, 30m, 12h, 1d). 'time' — нормализованная строка длительности для
// sing-box (update_interval), 'seconds' — то же в секундах для mihomo.
public function parseRuleSetKey(string $key): array
    {
        if (!preg_match('~^([^:]+):(?:([^:]+):)?(\d+[smhd]?):(https?://.+)$~i', $key, $m)) {
            return [];
        }
        if (!preg_match('~^(\d+)([smhd]?)$~i', $m[3], $t)) {
            return [];
        }
        $num  = (int) $t[1];
        $unit = strtolower($t[2] ?: 's');
        return [
            'type'     => $m[1],
            'behavior' => $m[2] !== '' ? $m[2] : 'domain',
            'time'     => $num . $unit,
            'seconds'  => $num * ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400][$unit],
            'url'      => $m[4],
        ];
    }

// Имена в подписке и в меню считаем по одним источникам, сохраняя порядок
// и исходные ключи — от них зависит нумерация совпадающих имён.
private function subscriptionRuleSetSources($format, array $list)
    {
        $sets = [];
        foreach ($list as $k => $v) {
            if (empty($v)) {
                continue;
            }
            $set = $this->parseRuleSetKey((string) $k);
            if (empty($set)) {
                continue;
            }
            if ($format === 'clash') {
                if (preg_match('~\.(mrs|yaml|yml)$~', $set['url'])) {
                    $kind     = ['ipcidr' => 'geoip', 'domain' => 'geosite'][strtolower($set['behavior'])] ?? null;
                    $sets[$k] = [$set['type'], $set['url'], $kind];
                }
            } elseif (preg_match('~\.srs$~', $set['url'])) {
                $sets[$k] = [$set['type'], $set['url']];
            }
        }
        return $sets;
    }

// Короткие имена внешних списков правил в подписке: [ключ => [политика, url,
// вид]] -> [ключ => имя]. Раньше именем служил сам ключ из «Списков правил»
// ("Proxy:72h:https://github.com/.../telegram.srs"), а sing-box на каждое
// совпадение правила собирает его описание из имён всех его списков: 23 адреса
// в одном правиле давали строку в пару КБ на соединение — в дампах iPhone это
// ~14% всех аллокаций.
//
// Имя — "политика:вид/файл", где вид — geosite (домены) или geoip (адреса),
// если его можно определить: у mihomo по behavior (передаётся третьим
// элементом), у обоих — по каталогу geosite/geoip в адресе. Так
// "Proxy:geosite/telegram" и "Proxy:geoip/telegram" не путаются, и по имени
// видно, что "Proxy:geoip/facebook" — список адресов. Вид не определился, а
// имя файла повторяется — вместо вида каталог: "block:main/ads". Совпало и
// так — номер: "block:main/ads#2".
public function ruleSetTags(array $sets)
    {
        $path  = fn ($url) => (string) parse_url($url, PHP_URL_PATH);
        $names = [];
        foreach ($sets as $k => $v) {
            $url  = $v[1];
            $base = preg_replace('~\.(srs|mrs|ya?ml)$~i', '', basename($path($url)));
            $dir  = basename(dirname($path($url)));
            $kind = $v[2] ?? null;
            if (empty($kind) && in_array(strtolower($dir), ['geosite', 'geoip'], true)) {
                $kind = strtolower($dir);
            }
            $names[$k] = [
                'base' => $base !== '' ? $base : substr(md5($url), 0, 8),
                'dir'  => $dir,
                'kind' => $kind,
            ];
        }
        $plain = array_count_values(array_map(
            fn ($n) => strtolower($n['base']),
            array_filter($names, fn ($n) => empty($n['kind']))
        ));
        $tags = [];
        $used = [];
        foreach ($sets as $k => $v) {
            $n    = $names[$k];
            $name = !empty($n['kind'])
                ? "{$n['kind']}/{$n['base']}"
                : (($plain[strtolower($n['base'])] ?? 0) > 1 ? "{$n['dir']}/{$n['base']}" : $n['base']);
            $tag = "{$v[0]}:$name";
            for ($i = 2; isset($used[strtolower($tag)]); $i++) {
                $tag = "{$v[0]}:$name#$i";
            }
            $used[strtolower($tag)] = true;
            $tags[$k] = $tag;
        }
        return $tags;
    }

public function addRuleSet($route)
    {
        if (!empty($route['rules'])) {
            foreach ($route['rules'] as $k => $v) {
                if (!empty($v['addruleset'])) {
                    $t[($v['outbound'] ?? null) ?: 'block'] = $k;
                }
            }
            $p = $this->getPacConf();
            if (!empty($p['rulessetlist'])) {
                $sets = $this->subscriptionRuleSetSources('sing', $p['rulessetlist']);
                $tags = $this->ruleSetTags($sets);
                foreach ($sets as $k => [$type, $url]) {
                    $set  = $this->parseRuleSetKey((string) $k);
                    if (empty($set)) {
                        continue;
                    }
                    $time = $set['time'];
                    if (!empty($route['rules'][$t[$type] ?? -1])) {
                        $route['rule_set'][] = [
                            "tag"             => $tags[$k],
                            "type"            => "remote",
                            "format"          => "binary",
                            "url"             => $url,
                            "update_interval" => $time
                        ];
                        $route['rules'][$t[$type]]['rule_set'][] = $tags[$k];
                    }
                }
            }
            foreach ($route['rules'] as $k => $v) {
                unset($route['rules'][$k]['addruleset']);
            }
        }
        return $route;
    }

public function addDnsRuleSet($c)
    {
        // Правило route.rules с action:"reject" — это наш block (и встроенный
        // ~block~-ruleset из createRuleSet(), и любые внешние .srs, добавленные
        // через "Rulesset" с типом block, см. addRuleSet()) — оно всегда несёт
        // актуальный набор rule_set-тегов на момент сборки конфига. Просто зеркалим
        // этот же список в dns.rules, чтобы резолвинг для заблокированных доменов
        // не происходил вовсе (см. обсуждение: reject на 50+/30с уходит в тихий
        // drop, DNS-уровень этого избегает) — add/delete синхронизируются сами
        // собой, т.к. пересчитывается с нуля из route.rules при каждой сборке.
        // sing-box берёт первое совпавшее правило dns.rules по порядку — если
        // дописывать block в конец, его перехватывает более ранний catch-all
        // (например A/AAAA -> fakeip из шаблона) раньше, чем дело доходит до
        // блокировки, и она фактически не срабатывает. Поэтому block-правила
        // всегда идут ПЕРЕД всем, что уже есть в dns.rules, а не после.
        $blockRules = [];
        foreach ($c['route']['rules'] ?? [] as $v) {
            if (($v['action'] ?? null) === 'reject' && !empty($v['rule_set'])) {
                $blockRules[] = [
                    'rule_set' => $v['rule_set'],
                    'action'   => 'predefined',
                    'rcode'    => 'NOERROR',
                ];
            }
        }
        if (!empty($blockRules)) {
            $c['dns']['rules'] = array_merge($blockRules, $c['dns']['rules'] ?? []);
        }
        if (empty($c['dns']['rules'])) {
            unset($c['dns']['rules']);
        }
        return $c;
    }

public function cleanEmptyKeys(array $arr)
    {
        foreach ($arr as $k => $v) {
            if (empty($v)) {
                unset($arr[$k]);
            } elseif (is_array($v)) {
                $arr[$k] = $this->cleanEmptyKeys($v);
                if (empty($arr[$k])) {
                    unset($arr[$k]);
                }
            }
        }
        return $arr;
    }

public function createSrs(string $name, array $rules)
    {
        $rules = $this->cleanEmptyKeys($rules);
        // $name берётся из поля createruleset[].name в шаблоне роутинга, а его
        // админ правит руками в JSON-редакторе — то есть это произвольная
        // строка, которая дальше уходит и в имя файла, и в exec(), и в
        // HTTP-заголовок. Сводим к безопасному набору символов один раз здесь.
        $name  = preg_replace('~[^\w.-]+~u', '_', $name) ?: 'ruleset';
        header("Content-Disposition: attachment; filename=$name.srs");
        header('Content-Type: application/binary');
        $f = "/tmp/$name" . time() . rand(1, 100);
        foreach ($rules as $k => $v) {
            if (array_key_exists('domain_suffix', $v)) {
                foreach ($v['domain_suffix'] as $j) {
                    if (!preg_match('~^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(/\d{1,2})?$~', $j, $m)) {
                        $domains[] = $j;
                    } else {
                        $ips[] = $j . (empty($m[1]) ? '/32' : '');
                    }
                }
                unset($rules[$k]['domain_suffix']);
                if (!empty($domains)) {
                    $rules[$k]['domain_suffix'] = $domains;
                }
                if (!empty($ips)) {
                    $rules[$k]['ip_cidr'] = $ips;
                }
            }
        }
        file_put_contents($f, json_encode([
            'version' => 5,
            'rules'   => $rules ?: [],
        ]));
        // Кавычки на всякий случай и здесь: $name выше уже нормализован, но
        // пусть путь не зависит от этого через одну лишнюю строку.
        exec('sing-box rule-set compile ' . escapeshellarg($f));
        echo file_get_contents("$f.srs");
        unlink($f);
        unlink("$f.srs");
        exit;
    }

// Списки бота (~domains~, ~block~ и т. п.) клиент обновляет не чаще раза в
// час, что бы ни стояло в шаблоне (было 600 с у sing-box и 60 с у mihomo).
// Каждое обновление — повторная загрузка и разбор списка, и пока он
// разбирается, в памяти лежат обе копии: в дампах iPhone это заметная доля
// аллокаций. Правки списков в боте доходят до клиентов в течение часа.
// sing-box: строка длительности ("600s", "1h", "72h"), mihomo: секунды.
public function botListInterval($interval, $clash = false)
    {
        if ($clash) {
            return max(3600, (int) $interval);
        }
        $seconds = 0;
        $units   = ['ms' => 0.001, 's' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400];
        if (preg_match_all('~(\d+(?:\.\d+)?)(ms|s|m|h|d)~', (string) $interval, $m, PREG_SET_ORDER)) {
            foreach ($m as [, $n, $unit]) {
                $seconds += $n * $units[$unit];
            }
        }
        return $seconds >= 3600 ? $interval : '1h';
    }

public function createRuleSet($route, $uid, $domain)
    {
        $scheme = empty($this->nginxGetTypeCert()) ? 'http' : 'https';
        $hash   = $this->getHashBot();

        foreach ($route['rules'] as $k => $v) {
            if (!empty($v['createruleset'])) {
                foreach ($v['createruleset'] as $r) {
                    if (!empty($_GET['r']) && $r['name'] == $_GET['r']) {
                        $this->createSrs($r['name'], $r['rules']);
                    }
                    $ruleset[] = [
                        "tag"             => $r['name'],
                        "url"             => "$scheme://{$domain}/pac$hash/" . base64_encode(serialize([
                            'h' => $hash,
                            't' => 'si',
                            's' => $uid,
                            'r' => $r['name'],
                        ])),
                        "update_interval" => $this->botListInterval($r['interval'] ?? ''),
                        "type"            => "remote",
                        "format"          => "binary",
                    ];
                    $route['rules'][$k]['rule_set'][] = $r['name'];
                }
                unset($route['rules'][$k]['createruleset']);
                if (empty($route['rules'][$k]['rule_set'])) {
                    unset($route['rules'][$k]);
                }
            }
        }
        if (!empty($route['rules'])) {
            $route['rules']    = array_values($route['rules']);
        }
        $route['rule_set'] = array_merge(($route['rule_set'] ?? null) ?: [], $ruleset ?: []);
        if (empty($route['rule_set'])) {
            unset($route['rule_set']);
        }
        return $route;
    }

public function getSingbox()
    {
        $pac = $this->getPacConf();
        return [
            'inbounds' => [
                [
                    'settings' => [
                        'clients' => $pac['singboxClients'] ?? [],
                    ],
                    'streamSettings' => [
                        'realitySettings' => [
                            'serverNames' => [$pac['reality']['domain'] ?? null],
                            'dest'        => $pac['reality']['destination'] ?? null,
                            'shortIds'    => [$pac['reality']['shortId'] ?? null],
                            'privateKey'  => $pac['reality']['privateKey'] ?? null,
                        ],
                    ],
                ],
            ],
            'outbounds' => $pac['singboxOutbounds'] ?? [],
            'routing'   => ['rules' => $pac['singboxRoutingRules'] ?? []],
        ];
    }

public function changeFakeDomain()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter domain",
            $this->input['message_id'],
            reply: 'enter domain',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'setFakeDomain',
            'args'           => [],
        ];
    }

public function setFakeDomain($domain, $self = false)
    {
        $c = $this->getSingbox();
        $p = $this->getPacConf();
        $c['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0] = $domain;
        $c['inbounds'][0]['streamSettings']['realitySettings']['dest'] = $self ? "10.10.1.2:443" : "$domain:443";
        $p['reality']['domain'] = $domain;
        $p['reality']['destination'] = $self ? "10.10.1.2:443" : "$domain:443";
        $this->setPacConf($p);
        $this->restartSingbox($c);
        $this->setUpstreamDomain($domain);
        $this->singbox();
    }

public function selfFakeDomain()
    {
        $c = $this->getPacConf();
        if (!empty($c['domain'])) {
            $this->setFakeDomain($c['domain'], 1);
        } else{
            $this->answer($this->input['callback_id'], 'empty domain', true);
        }
    }

public function changeTransport($transport)
    {
        $p = $this->getPacConf();
        $x = $this->getSingbox();
        $h = $this->getHashBot();

        $p['reality']['domain']      = ($p['reality']['domain'] ?? null) ?: 'yandex.ru';
        $p['reality']['destination'] = ($p['reality']['destination'] ?? null) ?: $p['reality']['domain'] . ':443';
        $p['transport'] = $transport;

        $p['reality']['domain']      = $x['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0] ?? $p['reality']['domain'];
        $p['reality']['destination'] = $x['inbounds'][0]['streamSettings']['realitySettings']['dest'] ?? $p['reality']['destination'];
        $p['reality']['shortId']     = $x['inbounds'][0]['streamSettings']['realitySettings']['shortIds'][0] ?? $p['reality']['shortId'];

        if (empty($p['reality']['publicKey'])) {
            $shortId = trim($this->ssh('openssl rand -hex 8', 'sbx'));
            $keys    = $this->ssh('sing-box generate reality-keypair', 'sbx');
            preg_match('~PrivateKey:\s*([^\s]+)~', $keys, $m);
            $private = trim($m[1] ?? '');
            preg_match('~PublicKey:\s*([^\s]+)~', $keys, $m);
            $public = trim($m[1] ?? '');
            $p['reality']['publicKey'] = $public;
            $p['reality']['shortId']    = $shortId;
            $p['reality']['privateKey'] = $private;
        }


        switch ($transport) {
            case 'Reality':
                foreach ($x['inbounds'][0]['settings']['clients'] as $k => $v) {
                    $x['inbounds'][0]['settings']['clients'][$k]['flow'] = 'xtls-rprx-vision';
                }
                $x['inbounds'][0]['streamSettings'] = [
                    "network"         => "tcp",
                    "realitySettings" => [
                        "dest"         => ($p['reality']['destination'] ?? null) ?: $x['inbounds'][0]['streamSettings']['realitySettings']['dest'],
                        "maxClientVer" => "",
                        "maxTimeDiff"  => 0,
                        "minClientVer" => "",
                        "privateKey"   => $p['reality']['privateKey'],
                        "serverNames"  => [
                            ($p['reality']['domain'] ?? null) ?: $x['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0]
                        ],
                        "shortIds" => [($p['reality']['shortId'] ?? null) ?: $x['inbounds'][0]['streamSettings']['realitySettings']['shortIds'][0]],
                        "show"     => false,
                        "xver"     => 0
                    ],
                    "tcpSettings" => [
                        "acceptProxyProtocol" => true
                    ],
                    "sockopt" => [
                        "acceptProxyProtocol" => true
                    ],
                    "security" => "reality"
                ];
                break;

            default:
                $x['inbounds'][0]['streamSettings'] = [
                    "network"    => "ws",
                    "wsSettings" => [
                        "path" => "/ws$h"
                    ]
                ];
                foreach ($x['inbounds'][0]['settings']['clients'] as $k => $v) {
                    unset($x['inbounds'][0]['settings']['clients'][$k]['flow']);
                }
                break;
        }

        $this->setUpstreamDomain($transport == 'Reality'
            ? (($p['reality']['domain'] ?? null) ?: $x['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0])
            : 't'
        );
        $this->setPacConf($p);
        $this->restartSingbox($x);
        $this->singbox();
    }
}
