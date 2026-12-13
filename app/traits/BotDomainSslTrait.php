<?php

trait BotDomainSslTrait
{
public function checkCert()
    {
        try {
            require dirname(__DIR__) . '/config.php';
            if (!empty($c['admin']) && date('H') == 12 && (empty($this->time2) || ((time() - $this->time2) > 4600))) {
                $this->time2 = time();
                $cert = $this->expireCert();
                if (!empty($cert) && $cert - 60 * 60 * 24 * 14 < time()) {
                    foreach ($c['admin'] as $k => $v) {
                        $this->send($v, "certificate expire: " . date('Y-m-d H:i:s', $cert));
                    }
                }
            }
        } catch (Exception $e) {
        }
    }

public function addNipdomain()
    {
        $this->addDomain(str_replace('.', '-', $this->ip) . '.nip.io');
    }

public function addDomain($domain, $nomenu = false)
    {
        $domain = trim($domain);
        if (!empty($domain)) {
            $conf = $this->getPacConf();
            $conf['domain'] = idn_to_ascii($domain);
            $conf = $this->ensureProtocolSubdomains($conf);
            $this->setPacConf($conf);
            $this->cloakNginx();
            // nip.io резолвится сам по IP в имени — DNS настраивать не нужно,
            // уведомление имеет смысл только для обычного домена.
            if (!preg_match('~^(\d{1,3})-(\d{1,3})-(\d{1,3})-(\d{1,3})\.nip\.io$~', $conf['domain'])) {
                $this->send($this->input['chat'], "Настройте DNS A-записи на IP этого сервера для: {$conf['domain']}, {$conf['naiveSubdomain']}.{$conf['domain']}, {$conf['anytlsSubdomain']}.{$conf['domain']}, " . $this->tgWebHost($conf) . " (последний — для Telegram Web Proxy) — и только после этого нажимайте «Letsencrypt SSL».");
            }
        }
        if (empty($nomenu)) {
            sleep(3);
            $this->menu('domains');
        }
    }

public function reconcileDomainForNewServer(array &$conf)
    {
        // nip.io кодирует IP прямо в тексте домена (X-X-X-X.nip.io -> резолвится в
        // X.X.X.X) — восстановление бэкапа на другой сервер тащит за собой домен с
        // IP старого сервера, и всё, что от него зависит (ссылка mtproto, поддомены
        // naive/anytls — они хранятся короткими префиксами и просто приезжают на
        // новый домен) тихо продолжает указывать на старый сервер. Свой (не nip.io)
        // домен не трогаем — DNS на него держит админ сам.
        if (empty($conf['domain']) || !preg_match('~^(\d{1,3})-(\d{1,3})-(\d{1,3})-(\d{1,3})\.nip\.io$~', $conf['domain'], $m)) {
            return false;
        }
        $backupIp = "{$m[1]}.{$m[2]}.{$m[3]}.{$m[4]}";
        if ($backupIp === $this->ip) {
            return false;
        }
        $conf['domain'] = str_replace('.', '-', $this->ip) . '.nip.io';
        return true;
    }

public function ensureProtocolSubdomains(array $conf)
    {
        // Поддомены naive/anytls намеренно случайные (не "naive.domain"/"anytls.domain") —
        // буквальное имя протокола в SNI/DNS сразу выдаёт censor'у, что тут за сервис.
        $conf['naiveSubdomain']  = ($conf['naiveSubdomain']  ?? null) ?: bin2hex(random_bytes(4));
        $conf['anytlsSubdomain'] = ($conf['anytlsSubdomain'] ?? null) ?: bin2hex(random_bytes(4));
        $conf['webSubdomain']    = ($conf['webSubdomain']    ?? null) ?: bin2hex(random_bytes(4));
        return $conf;
    }

// Имя WEB-прокси: случайный поддомен основного домена, как у naive/anytls, —
// сертификат и SNI-маршрут для таких имён уже автоматизированы (в up он уходит
// по default other в ng). Telemt требует канонический lowercase ACE, а домен у
// нас и так хранится в punycode (addDomain()).
public function tgWebHost(?array $conf = null)
    {
        $conf ??= $this->getPacConf();
        return !empty($conf['domain']) && !empty($conf['webSubdomain'])
            ? strtolower("{$conf['webSubdomain']}.{$conf['domain']}")
            : '';
    }

// Указывает ли WEB-имя на этот сервер: у nip.io — всегда (имя резолвится само
// по IP в нём), у своего домена — если A-запись WEB-имени совпадает с A-записью
// основного домена. Только такое имя можно отдавать certbot: не подтверждённое
// имя валит выпуск всего сертификата, а Let's Encrypt ещё и ограничивает число
// неудачных проверок в час.
public function tgWebDnsReady(?array $conf = null)
    {
        $conf ??= $this->getPacConf();
        $host = $this->tgWebHost($conf);
        if ($host === '') {
            return false;
        }
        if (preg_match('~^\d{1,3}-\d{1,3}-\d{1,3}-\d{1,3}\.nip\.io$~', $conf['domain'])) {
            return true;
        }
        $ip = $this->resolveA($host);
        return $ip !== '' && $ip === $this->resolveA($conf['domain']);
    }

// IPv4-адрес имени или '', если не резолвится.
public function resolveA($host)
    {
        $ip = gethostbyname($host);
        return $ip !== $host && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $ip : '';
    }

public function sslip()
    {
        require dirname(__DIR__) . '/config.php';
        $p  = $this->getPacConf();
        $ip = getenv('IP');
        // Админа ещё нет на самом первом старте: он записывается в config.php
        // только при первом /start в auth(). Сообщать о прогрессе тогда некому,
        // но выдача nip.io+SSL ниже должна произойти в любом случае — так что
        // просто не спотыкаемся об отсутствующий ключ (раньше это давало шесть
        // warning'ов на каждый запуск service.php).
        $admin = $c['admin'][0] ?? null;
        $r  = $this->send($admin, "start $ip");

        $this->input['chat']        = $admin;
        $this->input['message_id']  = $r['result']['message_id'] ?? null;
        $this->input['callback_id'] = false;
        if (empty($p)) {
            // Самый первый запуск — единственное место, где можно отличить новую
            // установку от старой, где переключатели протоколов просто не
            // трогали. updatePacConf(), а не setPacConf(): polling в контейнере
            // php может писать pac.json в это же время.
            $this->updatePacConf(fn ($c) => $c + ['outboundsOff' => $this->defaultOutboundsOff()]);
            $this->addDomain(str_replace('.', '-', $this->ip) . '.nip.io', 1);
            $this->setSSL('letsencrypt');
            // nginx -s reload (внутри cloakNginx(), вызванного из setSSL()) не всегда
            // подхватывает новый ssl_alpn для только что включённых naive/anytls
            // stream-листенеров — на живом сервере это лечилось только полным
            // рестартом контейнера. Раз это единственный, самый первый запуск —
            // разово перезапускаем ng сразу, чтобы не зависеть от повторного reload.
            $this->restartContainer('ng');
        }
        $this->menu();
    }

public function uncomment($text, $tag)
    {
        $text = explode("\n", $text);
        foreach ($text as $k => $v) {
            if (preg_match("~#-$tag~", $v)) {
                $text[$k] = "##$tag";
                continue;
            }
            $text[$k] = preg_replace('~#~', '', $v, 1);
        }
        return implode("\n", $text);
    }

public function deleteSSL($notmenu = false)
    {
        unlink('/certs/cert_private');
        unlink('/certs/cert_public');
        $conf = $this->getPacConf();
        unset($conf['letsencrypt']);
        $this->setPacConf($conf);
        $this->cloakNginx();
        if (!$notmenu) {
            $this->menu('domains');
        }
    }

public function setSSL($name)
    {
        $conf = $this->getPacConf();
        // Неудачный certbot выходит из switch через break раньше, чем $bundle
        // присваивается, а ниже его читает preg_match — каждый несостоявшийся
        // выпуск оставлял warning в php_error.
        $bundle = '';
        switch ($name) {
            case 'letsencrypt':
                $out[] = 'Install certificate:';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $conf = $this->ensureProtocolSubdomains($conf);
                // naive/anytls живут на своих (случайных, не протокол-именованных) поддоменах
                // (см. cloakNginx()/upstream.conf) — сертификат должен покрывать их SAN-записями,
                // иначе TLS-хендшейк не пройдёт.
                // 80/tcp на хосте держится закрытым всё остальное время — этот файл-маркер
                // (общая bind-mount папка /certs/) видит scripts/watch_port80.sh на хосте и
                // сам открывает/закрывает порт через ufw, т.к. контейнер не может дёрнуть
                // firewall хоста напрямую.
                touch('/certs/.want_port80');
                usleep(500000);
                // Домен вводит админ вручную (регуляркой проверяется только
                // авто-домен вида N-N-N-N.nip.io), а подставлялся он в команду
                // без кавычек — в четырёх местах сразу. escapeshellarg на
                // каждое значение.
                $cmd = 'certbot certonly --force-renew --preferred-chain '
                    . escapeshellarg('ISRG Root X1')
                    . ' -n --agree-tos --email ' . escapeshellarg("mail@{$conf['domain']}")
                    . ' -d ' . escapeshellarg($conf['domain'])
                    . ' -d ' . escapeshellarg("{$conf['naiveSubdomain']}.{$conf['domain']}")
                    . ' -d ' . escapeshellarg("{$conf['anytlsSubdomain']}.{$conf['domain']}")
                    // WEB-имя — всякий раз, когда его DNS уже смотрит на сервер,
                    // даже если WEB выключен: тогда включение WEB потом не
                    // требует перевыпуска. Без A-записи имени в списке нет —
                    // иначе оно ломало бы выпуск и продление всего сертификата.
                    . ($this->tgWebDnsReady($conf) ? ' -d ' . escapeshellarg($this->tgWebHost($conf)) : '')
                    . ' --webroot -w /certs/ --logs-dir /logs --max-log-backups 0 2>&1';
                exec($cmd, $out, $code);
                @unlink('/certs/.want_port80');
                if ($code > 0) {
                    $this->send($this->input['chat'], "ERROR\n" . implode("\n", $out));
                    break;
                }
                $out[] = 'Generate bundle';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $bundle = file_get_contents("/etc/letsencrypt/live/{$conf['domain']}/privkey.pem") . file_get_contents("/etc/letsencrypt/live/{$conf['domain']}/fullchain.pem");
                $conf['letsencrypt'] = 'letsencrypt';
                break;
            case 'self':
                $r      = $this->request('getFile', ['file_id' => $this->input['file_id']]);
                $bundle = file_get_contents($this->file . $r['result']['file_path']);
                $conf['letsencrypt'] = 'self';
                break;
        }
        if (preg_match('~[^\s]+BEGIN PRIVATE KEY.+?END PRIVATE KEY[^\s]+~s', $bundle, $m)) {
            $this->setPacConf($conf);
            file_put_contents('/certs/cert_private', $m[0]);
            file_put_contents('/certs/cert_public', preg_replace('~[^\s]+BEGIN PRIVATE KEY.+?END PRIVATE KEY[^\s]+~s', '', $bundle));
            $this->cloakNginx();
        } else {
            $this->update($this->input['chat'], $this->input['message_id'], "wrong format key");
        }
        sleep(3);
        $this->menu('domains');
    }


public function delDomain()
    {
        $this->deleteSSL(1);
        $conf = $this->getPacConf();
        // WEB-прокси живёт на поддомене — без домена его нет. Выключаем, чтобы
        // с новым доменом он не числился включённым без своего сертификата.
        unset($conf['domain'], $conf['tgWeb']);
        $this->setPacConf($conf);
        $this->cloakNginx();
        $this->restartTG();
        $this->menu('domains');
    }

public function domain()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter domain",
            $this->input['message_id'],
            reply: 'enter domain',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'addDomain',
            'args'          => [],
        ];
    }

public function selfssl()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} send file with your certificate chain and private key <code>cat key.pem ca.pem cert.pem</code>",
            $this->input['message_id'],
            reply: 'send file with your certificate chain and private key',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'selfsslInstall',
            'args'          => [],
        ];
    }

public function selfsslInstall()
    {
        $this->setSSL('self');
    }

public function getDomain($cdn = false)
    {
        $c = $this->getPacConf();
        if ($cdn && !empty($c['linkdomain'])) {
            return $c['linkdomain'];
        }
        return ($c['domain'] ?? null) ?: $this->ip;
    }

public function setUpstreamDomain($domain)
    {
        $nginx = (string) @file_get_contents('/config/upstream.conf');
        // Рабочий upstream.conf в .gitignore и переживает обновления, поэтому
        // лимиты из шаблона сами в него не попадут. Доводим старые установки
        // один раз — дальше файл уже содержит новый блок.
        if ($nginx !== '' && strpos($nginx, 'worker_rlimit_nofile') === false) {
            $nginx = preg_replace(
                '~^(worker_processes[^\n]*\n)~m',
                "$1worker_rlimit_nofile 65535;\n",
                $nginx,
                1
            ) ?? $nginx;
        }
        if ($nginx !== ''
            && strpos($nginx, 'worker_connections  8192') === false
            && strpos($nginx, 'worker_connections 8192') === false) {
            $nginx = preg_replace(
                '~events\s*\{[^}]*\}~',
                "events {\n    worker_connections  8192;\n    multi_accept  on;\n}",
                $nginx,
                1
            ) ?? $nginx;
        }
        $t = preg_replace('~#domain.+#domain~s', "#domain\n$domain reality;\n#domain", $nginx);
        file_put_contents('/config/upstream.conf', $t);
        $this->ssh("nginx -s reload 2>&1", 'up');
    }

public function cloakNginx()
    {
        $conf     = $this->getPacConf();
        $template = file_get_contents('/config/nginx_default.conf');
        // Домена может не быть вообще — до первой настройки SSL/домена бот
        // работает по IP, и тогда в server_name идёт '_'.
        $template = preg_replace('~server_name domain~', "server_name " . (!empty($conf['domain']) ? " *.{$conf['domain']} {$conf['domain']}" : '_'), $template);
        $before = $conf;
        $conf   = $this->ensureProtocolSubdomains($conf);
        if ($conf !== $before) {
            $this->setPacConf($conf);
        }
        if (!empty($conf['domain']) && !empty($conf['letsencrypt'])) {
            $template = preg_replace('/#~([^\n]+)?/', "#~{$conf['letsencrypt']}", $template);
            // WEB-прокси — только когда он включён в меню MTProto (tgWeb): без
            // этого WEB-имени нет и в сертификате.
            $webHost = !empty($conf['tgWeb']) ? $this->tgWebHost($conf) : '';
            $tags    = ['domain', 'naive', 'anytls', 'hostcheck'];
            if ($webHost !== '') {
                $tags[] = 'web';
            }
            foreach ($tags as $tag) {
                preg_match_all("~#-$tag.+?#-$tag~s", $template, $m);
                foreach ($m[0] as $v) {
                    $template = preg_replace("~#-$tag.+?#-$tag~s", $this->uncomment($v, $tag), $template, 1);
                }
            }
            // Порт 80 отдаёт только редирект+acme-challenge — реальным клиентам
            // тут делать нечего, кроме как прийти по нашим домену/поддоменам;
            // certbot валидирует именно их же (см. setSSL()), так что список
            // разрешённых Host'ов совпадает с тем, что покрывает сертификат.
            // WEB-имя пускаем и при выключенном WEB: оно может быть в
            // сертификате (setSSL() добавляет его, как только DNS готов), и без
            // него на 80-м продление всего сертификата провалилось бы.
            $template = str_replace(
                ['HOSTCHECK_DOMAIN', 'HOSTCHECK_NAIVE', 'HOSTCHECK_ANYTLS', 'HOSTCHECK_WEB', 'WEBHOST'],
                [$conf['domain'], "{$conf['naiveSubdomain']}.{$conf['domain']}", "{$conf['anytlsSubdomain']}.{$conf['domain']}", $this->tgWebHost($conf) ?: $conf['domain'], $webHost ?: 'web.invalid'],
                $template
            );
        }
        $h = $this->getHashBot();
        $template = preg_replace('~(/webapp|/pac|/ws)~', '${1}' . $h, $template);
        // Прежний файл — для отката, если nginx новый не примет (см. ниже).
        $previous = @file_get_contents('/config/nginx.conf');
        file_put_contents('/config/nginx.conf', $template);
        // путь /ws$hash считается заново в buildSingboxConfig() из getHashBot() при каждом
        // restartSingbox() — достаточно один раз перегенерировать конфиг после смены hash.
        $this->restartSingbox($this->getSingbox());

        if (!empty($conf['domain'])) {
            $up = file_get_contents('/config/upstream.conf');
            $up = preg_replace('~#naive.+#naive~s', "#naive\n{$conf['naiveSubdomain']}.{$conf['domain']} ng-naive;\n#naive", $up);
            $up = preg_replace('~#anytls.+#anytls~s', "#anytls\n{$conf['anytlsSubdomain']}.{$conf['domain']} ng-anytls;\n#anytls", $up);
            file_put_contents('/config/upstream.conf', $up);
            $this->ssh('nginx -s reload 2>&1', 'up');
        }

        $test = $this->ssh('nginx -t 2>&1', 'ng');
        if (stripos($test, 'successful') === false) {
            // Не шлём reload на заведомо битый конфиг — nginx продолжит работать со
            // старым. Но файл на диске уже новый: пока контейнер не перезапустят,
            // этого не видно, а после перезапуска ng не поднимется, и up, который
            // ждёт его здоровым, тоже. Поэтому при отказе возвращаем прежний файл.
            // Откат — только если nginx действительно ответил ошибкой ([emerg]):
            // пустой ответ значит, что ng не запущен и проверять было некому, и
            // затирать только что собранный конфиг старым тогда незачем.
            // Запись через file_put_contents, не через rename: контейнер смонтировал
            // файл, а не каталог, и новый inode он бы не увидел.
            $rolledBack = false;
            if ($previous !== false && stripos($test, '[emerg]') !== false) {
                file_put_contents('/config/nginx.conf', $previous);
                $rolledBack = true;
            }
            require dirname(__DIR__) . '/config.php';
            foreach ($c['admin'] ?? [] as $admin) {
                $this->send($admin, 'nginx config test failed, ' . ($rolledBack ? 'previous config restored' : 'reload skipped') . ":\n$test");
            }
            return $test;
        }
        return $this->ssh('nginx -s reload', 'ng');
    }

public function expireCert()
    {
        // Сертификата может не быть вовсе: домен задан, а SSL ещё не выпущен
        // (или удалён через /deletessl) — это нормальное состояние, а не сбой.
        $pem = $this->certPem();
        if ($pem === '') {
            return false;
        }
        $c = openssl_x509_read($pem);
        return $c ? (openssl_x509_parse($c)["validTo_time_t"] ?? null) ?: false : false;
    }

// Сертификат из /certs/cert_public, если он там действительно есть, иначе ''.
// Файла может не быть (SSL не выпускали или удалили), а может быть и пустой:
// самоподписанный SSL при неудачной генерации записывает пустую строку.
// openssl_x509_read() на пустом файле пишет warning — и так на каждое открытие
// меню, поэтому проверяем заранее.
public function certPem()
    {
        $pem = (string) @file_get_contents("/certs/cert_public");
        return str_contains($pem, 'BEGIN CERTIFICATE') ? $pem : '';
    }

public function domainsCert()
    {
        $pem = $this->certPem();
        if ($pem === '') {
            return false;
        }
        $c = openssl_x509_read($pem);
        if (!$c) {
            return false;
        }
        $domains = openssl_x509_parse($c)['extensions']["subjectAltName"] ?? '';
        if (empty($domains)) {
            return false;
        }
        return array_map(fn($e) => trim($e), explode(',', str_replace('DNS:', '', $domains)));
    }

public function nginxGetTypeCert()
    {
        // Читаем маркер локально, а не через ssh 'cat' в контейнер ng: это
        // физически тот же файл — docker-compose монтирует ./config/nginx.conf
        // в ng как /etc/nginx/nginx.conf, а ./config/ в php как /config/, и
        // cloakNginx() пишет его именно отсюда (file_put_contents
        // '/config/nginx.conf'). Источник байт-в-байт тот же, SSH тут был
        // лишним всегда.
        //
        // Почему это важно, а не косметика: результат идёт в
        // `$scheme = empty($this->nginxGetTypeCert()) ? 'http' : 'https'` в
        // семи местах, включая userXr()/linkVless() (крутятся внутри
        // однопоточного polling() — то есть каждый SSH-хендшейк тормозил весь
        // бот целиком) и sub()/subscription()/clashRules()/createRuleSet() (по
        // 2-3 вызова на каждый запрос подписки каждого клиента). Один вызов =
        // fsockopen-проба до 5 с + ssh2_connect + auth по ключу + exec +
        // чтение.
        //
        // Плюс убирается тихий отказ: при любом сбое SSH (ng перезапускается,
        // ключ не прочитался) функция возвращала null, $scheme становился
        // 'http', и ВСЕ ссылки в выданной подписке молча уезжали на http://.
        preg_match("/#~([^\s]+)/", @file_get_contents('/config/nginx.conf') ?: '', $m);
        return $m[1] ?? null;
    }
}
