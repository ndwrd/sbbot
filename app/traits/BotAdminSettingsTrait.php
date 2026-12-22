<?php

trait BotAdminSettingsTrait
{
public function addOverrideHtml()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} attach html",
            $this->input['message_id'],
            reply: 'attach html',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'setOverrideHtml',
            'args'           => [],
        ];
    }

public function setOverrideHtml()
    {
        $r = $this->request('getFile', ['file_id' => $this->input['file_id']]);
        if (!empty($f = file_get_contents($this->file . $r['result']['file_path']))) {
            file_put_contents('/app/webapp/override.html', $f);
        }
    }

public function importList($type)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} send the export file:",
            $this->input['message_id'],
            reply: 'send the export file:',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'importListFile',
            'args'           => [$type],
        ];
    }

public function importListFile($message, $type)
    {
        $r = $this->request('getFile', ['file_id' => $this->input['file_id']]);
        $f = file_get_contents($this->file . $r['result']['file_path']);
        if (!empty($f)) {
            foreach (explode("\n", $f) as $v) {
                if (!empty($s = trim($v))) {
                    $t = explode(';', $s);
                    if ($type == 'rulessetlist') {
                        if (!empty($this->parseRuleSetKey((string) $t[0]))) {
                            $list[$t[0]] = (bool) ($t[1] ?? false);
                        }
                    } else {
                        $list[$t[0]] = (bool) ($t[1] ?? false);
                    }
                }
            }
            $p = $this->getPacConf();
            $p[$type] = $list;
            $this->setPacConf($p);
        }
        $this->backXtlsList($type);
    }

public function checkBackup()
    {
        // Решение "пора" и отметка времени — одной атомарной транзакцией, а не
        // getPacConf()/setPacConf() вокруг них: отметка тут работает как
        // "заявка" (чтобы бэкап не сделался дважды), а она этого не гарантирует,
        // если между чтением и записью влезет чужая запись всего конфига. Сам
        // pinBackup() — уже снаружи блокировки, он долгий.
        $due = false;
        $this->updatePacConf(function ($c) use (&$due) {
            if (empty($c['backup'])) {
                return null;
            }
            $now = time();
            [$start, $period] = explode('/', $c['backup']);
            $start  = strtotime(trim($start));
            $period = strtotime(trim($period), 0);
            if (empty($start) || empty($period) || $now < $start) {
                return null;
            }
            $lastScheduledBackup = $start + (floor(($now - $start) / $period) * $period);
            if (($c['last_backup_time'] ?? 0) >= $lastScheduledBackup) {
                return null;
            }
            $c['last_backup_time'] = $now;
            $due = true;
            return $c;
        });
        if ($due) {
            $this->pinBackup();
        }
    }

public function pinAdmin($pin, $unpin = false)
    {
        require dirname(__DIR__) . '/config.php';
        if ($unpin) {
            return $this->unpin($c['admin'][0], $pin);
        } else {
            return $this->pin($c['admin'][0], $pin);
        }
    }

public function pinBackup($file = false)
    {
        require dirname(__DIR__) . '/config.php';
        $conf = $this->getPacConf();
        $bot  = preg_replace('~[\W]~iu', '_', $this->request('getMyName', [])['result']['name']);
        $json = $this->export();
        if (!empty($file)) {
            file_put_contents($file, $json);
        }
        if (!empty($conf['pinbackup'])) {
            $this->pinAdmin($conf['pinbackup'], 1);
        }
        $conf['pinbackup'] = $this->upload("{$bot}_export_" . date('d_m_Y_H_i') . '.json', $json, $c['admin'][0])['result']['message_id'];
        $this->setPacConf($conf);
        $this->pinAdmin($conf['pinbackup']);
    }

public function originConfigFiles()
    {
        // Конфиги, которые правит админ, но которые лежат файлами, а не записями
        // в pac.json — то есть единственное, что не переносилось бэкапом.
        //
        //   xray/sing/clash — origin-шаблоны клиентских конфигов (кнопка Origin
        //     в меню шаблонов, saveTemplate('origin', ...)). Именованные
        //     шаблоны хранятся в pac["{type}templates"] и ездили и раньше,
        //     а origin — нет, и после восстановления на чистый сервер он
        //     приезжал из репозитория в исходном виде.
        //   sing-server — серверный конфиг. Его log/dns и дописанные руками
        //     outbounds/route читаются как база при каждом restartSingbox()
        //     (см. buildSingboxConfig()), то есть это тоже правки админа, а не
        //     производные данные; производную часть restartSingbox() всё равно
        //     пересоберёт поверх.
        //
        // Список заодно работает белым списком при восстановлении: файл бэкапа
        // загружает пользователь, и без него произвольный ключ в JSON означал бы
        // запись произвольного /config/<что угодно>.json.
        return ['xray', 'sing', 'clash', 'sing-server'];
    }

public function export()
    {
        $origin = [];
        foreach ($this->originConfigFiles() as $t) {
            $j = json_decode(@file_get_contents("/config/$t.json") ?: '', true);
            if (is_array($j)) {
                $origin[$t] = $j;
            }
        }
        // wgcf stores the account credentials and WireGuard private key in
        // config/warp. Keep an explicit allowlist: this directory may later
        // contain runtime files that should not be copied into an export.
        $warp = [];
        foreach (['wgcf-account.toml', 'wgcf-profile.conf', 'wgcf-profile-v4.conf', 'state.json'] as $name) {
            $path = "/config/warp/$name";
            if (is_file($path)) {
                $warp[$name] = file_get_contents($path);
            }
        }
        // Тег главного привязан к IP сервера: в бэкап его (и IP, для которого
        // он посчитан) не кладём, иначе восстановление на другом сервере
        // притащит чужой тег. Теги нод остаются — они привязаны к IP нод, а не
        // к IP Бота.
        $pac = $this->getPacConf();
        unset($pac['geoTag'], $pac['geoTagIp']);
        $conf = [
            'pac'    => $pac,
            'warp'   => $warp ?: false,
            'origin' => $origin ?: false,
            'ssl' => file_exists('/certs/cert_private') && preg_match('~BEGIN PRIVATE KEY~', file_get_contents('/certs/cert_private')) ? [
                'private' => file_get_contents('/certs/cert_private'),
                'public'  => file_get_contents('/certs/cert_public'),
            ] : false,
            'dnstt' => file_exists('/config/dnstt/server.key') ? [
                'private' => file_get_contents('/config/dnstt/server.key'),
                'public'  => file_get_contents('/config/dnstt/server.pub'),
            ] : false,
            'mtproto'       => @file_get_contents('/config/mtprotosecret') ?: '',
            'mtprotodomain' => @file_get_contents('/config/mtprotodomain') ?: '',
            'mtprotoadtag'  => file_exists('/config/mtprotoadtag') ? file_get_contents('/config/mtprotoadtag') : '',
            'singbox'       => $this->getSingbox(),
        ];
        return json_encode($conf, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

public function import()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} send the export file:",
            $this->input['message_id'],
            reply: 'send the export file:',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'importFile',
            'args'           => [],
        ];
    }

// Бэкап vpnbot (mercurykd/vpnbot) узнаётся по разделу 'xray' — у sbbot на его
// месте 'singbox'.
public function isVpnbotBackup(array $json)
    {
        return !empty($json['xray']) && empty($json['singbox']);
    }

// Переводит бэкап vpnbot в формат бэкапа sbbot, дальше его восстанавливает
// обычный importFile(). Из pac берётся белый список ключей поверх ТЕКУЩЕГО
// pac: Reality-ключи, поддомены naive/anytls, ноды и шаблоны у sbbot свои, и
// затирать их нельзя. Разделы, которым в sbbot нет места (wg, ad, hwid, hy,
// oc, ss, xraystats, шаблоны), в результат не попадают вовсе.
public function convertVpnbotBackup(array $json)
    {
        $pac  = $this->getPacConf();
        $from = is_array($json['pac'] ?? null) ? $json['pac'] : [];
        $keys = [
            'domain', 'letsencrypt', 'hashbot', 'limitpage', 'autoupdate', 'backup',
            'reset_monthly', 'autocleanlogs', 'warp', 'warpoff',
            'includelist', 'blocklist', 'warplist', 'subnetlist', 'processlist', 'packagelist', 'rulessetlist',
            // Ключи dnstt без домена и пароля бесполезны — хранятся тут же, в pac.
            'dnsttDomain', 'dnsttPassword',
        ];
        foreach ($keys as $k) {
            if (array_key_exists($k, $from)) {
                $pac[$k] = $from[$k];
            }
        }
        // Языков у vpnbot больше, чем переведено здесь: с незнакомым меню
        // осталось бы на сырых ключах i18n.
        $langs = array_merge(...array_map('array_keys', array_values($this->i18n)));
        if (!empty($from['language']) && in_array($from['language'], $langs, true)) {
            $pac['language'] = $from['language'];
        }
        // Без этого флага кнопка DNSTT в главном меню не появится.
        if (!empty($pac['dnsttDomain'])) {
            $pac['dnsttUsed'] = true;
        }

        $sing    = $this->getSingbox();
        $clients = $sing['inbounds'][0]['settings']['clients'];
        $ids     = array_column($clients, 'id');
        $names   = array_column($clients, 'username');
        foreach ($json['xray']['inbounds'][0]['settings']['clients'] ?? [] as $v) {
            // Такой uuid уже есть — повторный импорт того же бэкапа не плодит дубли.
            if (empty($v['id']) || in_array($v['id'], $ids, true)) {
                continue;
            }
            do {
                $username = bin2hex(random_bytes(4));
            } while (in_array($username, $names, true));
            $client = [
                'id'          => $v['id'],
                'username'    => $username,
                'description' => trim((string) ($v['email'] ?? '')) ?: $username,
                // Тот же формат, что `openssl rand -base64 16` в addxrus().
                'password'    => base64_encode(random_bytes(16)),
            ];
            if (!empty($v['time'])) {
                $client['time'] = (int) $v['time'];
            }
            // vpnbot пишет в off сам uuid; здесь проверяется только !empty().
            if (!empty($v['off'])) {
                $client['off'] = $v['off'];
            }
            // flow из vpnbot не берём: он следует за транспортом, а транспорт
            // остаётся здешний — так же, как в addxrus().
            if (($pac['transport'] ?? null) == 'Reality') {
                $client['flow'] = 'xtls-rprx-vision';
            }
            $clients[] = $client;
            $ids[]     = $v['id'];
            $names[]   = $username;
        }
        $sing['inbounds'][0]['settings']['clients'] = $clients;

        return [
            'pac'           => $pac,
            'singbox'       => $sing,
            'ssl'           => $json['ssl'] ?? false,
            'dnstt'         => $json['dnstt'] ?? false,
            'mtproto'       => $json['mtproto'] ?? '',
            'mtprotodomain' => $json['mtprotodomain'] ?? '',
            'mtprotoadtag'  => $json['mtprotoadtag'] ?? '',
        ];
    }

public function importFile($file = false)
    {
        if (!empty($file)) {
            $json = json_decode(file_get_contents($file), true);
        } else {
            $r    = $this->request('getFile', ['file_id' => $this->input['file_id']]);
            $json = json_decode(file_get_contents($this->file . $r['result']['file_path']), true);
        }
        if (empty($json) || !is_array($json)) {
            $this->answer($this->input['callback_id'], 'error', true);
        } else {
            $fromVpnbot = $this->isVpnbotBackup($json);
            if ($fromVpnbot) {
                $out[] = 'convert vpnbot backup';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $json = $this->convertVpnbotBackup($json);
            }
            if (!empty($json['ssl'])) {
                $out[] = 'update certificates';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                file_put_contents('/certs/cert_private', $json['ssl']['private']);
                file_put_contents('/certs/cert_public', $json['ssl']['public']);
            }
            $domainMigrated = false;
            if (!empty($json['pac'])) {
                $out[] = 'update pac';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                // Старые бэкапы могут содержать geoTag/geoTagIp главного —
                // не восстанавливаем: тег должен соответствовать IP этого
                // сервера и пересчитается в ensureMainGeoTag(). Теги нод
                // остаются в pac['nodes'].
                unset($json['pac']['geoTag'], $json['pac']['geoTagIp']);
                $domainMigrated = $this->reconcileDomainForNewServer($json['pac']);
                $this->setPacConf($json['pac']);
            }
            if (!empty($json['mtproto'])) {
                $out[] = 'update mtproto';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                file_put_contents('/config/mtprotosecret', $json['mtproto']);
                file_put_contents('/config/mtprotodomain', ($json['mtprotodomain'] ?? null) ?: '');
                file_put_contents('/config/mtprotoadtag', trim($json['mtprotoadtag'] ?? ''));
                $this->restartTG();
            }
            // Строго ДО блока 'singbox': restartSingbox() ниже читает
            // /config/sing-server.json как базу для сборки серверного конфига,
            // и к этому моменту там уже должен лежать наш файл, а не исходный
            // из репозитория. Ключи берём из originConfigFiles(), а не из
            // самого $json — файл бэкапа загружает пользователь, и без белого
            // списка произвольный ключ означал бы запись произвольного
            // /config/<что угодно>.json.
            if (!empty($json['origin']) && is_array($json['origin'])) {
                $out[] = 'update origin templates';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                foreach ($this->originConfigFiles() as $t) {
                    if (!empty($json['origin'][$t]) && is_array($json['origin'][$t])) {
                        file_put_contents("/config/$t.json", json_encode($json['origin'][$t], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    }
                }
            }
            // Restore wgcf files before rebuilding sing-box: restartSingbox()
            // reads the profile to generate its wireguard endpoint. The fixed
            // filename allowlist prevents a user-supplied backup from writing
            // outside config/warp. Old backups without this section keep the
            // current profile untouched.
            if (!empty($json['warp']) && is_array($json['warp'])) {
                $out[] = 'update warp profile';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $warpDir = '/config/warp';
                if (!is_dir($warpDir)) {
                    @mkdir($warpDir, 0700, true);
                }
                @chmod($warpDir, 0700);
                foreach (['wgcf-account.toml', 'wgcf-profile.conf', 'wgcf-profile-v4.conf', 'state.json'] as $name) {
                    if (isset($json['warp'][$name]) && is_string($json['warp'][$name])) {
                        $path = "$warpDir/$name";
                        if (file_put_contents($path, $json['warp'][$name], LOCK_EX) !== false) {
                            @chmod($path, 0600);
                        }
                    }
                }
            }
            if (!empty($json['singbox'])) {
                $out[] = 'update singbox';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $this->restartSingbox($json['singbox']);
                $this->setUpstreamDomain(($json['pac']['transport'] ?? null) != 'Reality' ? 't' : (($json['pac']['reality']['domain'] ?? null) ?: ($json['singbox']['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0] ?? '')));
            }
            if (!empty($json['dnstt'])) {
                $out[] = 'update dnstt certificates';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                file_put_contents('/config/dnstt/server.key', $json['dnstt']['private']);
                file_put_contents('/config/dnstt/server.pub', $json['dnstt']['public']);
            }
            // domain migrated to this server's IP (nip.io) — old cert doesn't match
            // the new domain string, letsencrypt needs to be reissued for it
            if ($domainMigrated) {
                $out[] = 'reissue SSL for new domain';
                $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
                $this->setSSL('letsencrypt');
            }
            $out[] = 'reset nginx';
            $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));

            $this->cloakNginx();

            // Сертификат vpnbot выпущен без поддоменов naive/anytls (у vpnbot их
            // нет). nip.io перевыпущен выше сам, а DNS своего домена держит админ.
            $conf = $this->getPacConf();
            if ($fromVpnbot && !$domainMigrated && !empty($conf['domain']) && !preg_match('~\.nip\.io$~', $conf['domain'])) {
                $hosts = array_filter([
                    $conf['domain'],
                    !empty($conf['naiveSubdomain'])  ? "{$conf['naiveSubdomain']}.{$conf['domain']}"  : null,
                    !empty($conf['anytlsSubdomain']) ? "{$conf['anytlsSubdomain']}.{$conf['domain']}" : null,
                ]);
                $this->send($this->input['chat'], "Перенос из vpnbot: сертификат из бэкапа покрывает только {$conf['domain']}. Направьте DNS A-записи на IP этого сервера для: " . implode(', ', $hosts) . " — и перевыпустите сертификат кнопкой «Letsencrypt SSL».");
            }

            $out[] = "end import";
            $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $out));
            $this->language = ($this->getPacConf()['language'] ?? null) ?: 'en';
            $this->limit    = $this->paginateLimit();
            if (empty($file)) {
                sleep(3);
                $this->menu();
            }
        }
    }

public function enterAdmin()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter id",
            $this->input['message_id'],
            reply: 'enter id',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'addAdmin',
            'args'          => [],
        ];
    }

public function changePort($container)
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} number port",
            $this->input['message_id'],
            reply: 'number port',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'setPort',
            'args'          => [$container],
        ];
    }

public function addAdmin($id)
    {
        $file = dirname(__DIR__) . '/config.php';
        require $file;
        $c['admin'][] = $id;
        file_put_contents($file, "<?php\n\n\$c = " . var_export($c, true) . ";\n");
        $this->menu('config');
    }

public function delAdmin($id)
    {
        $file = dirname(__DIR__) . '/config.php';
        require $file;
        unset($c['admin'][array_search($id, $c['admin'])]);
        file_put_contents($file, "<?php\n\n\$c = " . var_export($c, true) . ";\n");
        $this->menu('config');
    }

public function getPorts()
    {
        $f = '/docker/compose';
        // Пустой override (ни один порт не переопределён) libyaml разбирает в
        // null — см. ports().
        $c = yaml_parse_file($f) ?: [];
        $r = [];
        foreach ($this->ports as $k => $v) {
            $r[$k] = [
                'port'   => !empty($c['services'][$k]['ports']) ? explode(':', $c['services'][$k]['ports'][0])[0] : explode('/', $v)[0],
                'enable' => !empty($c['services'][$k]['ports']),
            ];
        }
        return $r;
    }

public function menuLang()
    {
        $data = [];
        $lang = [];
        foreach ($this->i18n as $k => $v) {
            $lang = array_merge($lang, array_keys($v));
        }
        $lang = array_unique($lang);
        // Кнопка показывает название языка, а не код: "ru" ничего не говорит
        // тому, кто не знает обозначений. Незнакомый код остаётся как есть.
        $names = ['en' => 'English', 'ru' => 'Russian'];
        foreach ($lang as $v) {
            if ($v != $this->language) {
                $data[] = [
                    [
                        'text'          => $names[$v] ?? $v,
                        'callback_data' => "/lang $v",
                    ],
                ];
            }
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu config",
            ],
        ];
        return [
            'text' => $this->i18n('lang'),
            'data' => $data,
        ];
    }

public function applyupdatebot()
    {
        // снимаем метку «есть обновление»: меню не должно показывать её после
        // апдейта. Если обновление не удастся, следующий checkVersion увидит,
        // что удалённая версия всё ещё новее, и уведомит заново.
        $this->updatePacConf(function ($c) {
            unset($c['updversion']);
            return $c;
        });
        $this->pinBackup($this->update);
        // sendMessageDraft отвечает result: true — у черновика нет объекта
        // сообщения, а значит и message_id. Он и не нужен: update.sh шлёт свои
        // шаги тем же draft_id и берёт из /update/curl только chat_id, а
        // selfUpdate() без id просто отправит итог отдельным сообщением.
        $this->sendDraft($this->input['from'], 1, 'update');
        file_put_contents('/update/reload_message', "{$this->input['from']}:");
        file_put_contents('/update/key', $this->key);
        file_put_contents('/update/curl', json_encode([
            'chat_id'    => $this->input['chat'],
            'text'       => '~t~'
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        file_put_contents('/update/pipe', '1');
        $this->delete($this->input['from'], $this->input['message_id']);
    }

public function restart()
    {
        // См. applyupdatebot(): черновик не возвращает message_id.
        $this->sendDraft($this->input['from'], 1, 'restart...');
        file_put_contents('/update/reload_message', "{$this->input['from']}:");
        file_put_contents('/update/key', $this->key);
        file_put_contents('/update/curl', json_encode([
            'chat_id'    => $this->input['chat'],
            'text'       => '~t~'
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        file_put_contents('/update/pipe', '2');
        $this->delete($this->input['from'], $this->input['message_id']);
    }

public function domainsMenu()
    {
        $conf = $this->getPacConf();
        $cert = $this->nginxGetTypeCert();
        // Без домена блок ниже не выполняется, и $text оставался неопределённым:
        // implode() в конце получал null и ронял бота фаталом. Это состояние
        // штатное — свежая установка и всё, что после /deldomain.
        $text = [];
        if (!empty($conf['domain'])) {
            $ssl_expiry = $this->expireCert();
            $certs      = $this->domainsCert() ?: [];

            $text[] = "<blockquote>";
            $text[] = $this->i18n('Domains') . ':';
            $text[] = "General: {$conf['domain']}";
            if (!empty($conf['naiveSubdomain'])) {
                $text[] = "Naive: {$conf['naiveSubdomain']}.{$conf['domain']}";
            }
            if (!empty($conf['anytlsSubdomain'])) {
                $text[] = "Anytls: {$conf['anytlsSubdomain']}.{$conf['domain']}";
            }
            if ($this->tgWebHost($conf) !== '') {
                $text[] = "Telegram Proxy: " . $this->tgWebHost($conf);
            }
            if (in_array($conf['domain'], $certs)) {
                $text[] = "SSL: " . date('Y-m-d H:i:s', $ssl_expiry);
            }
            $text[] = "</blockquote>";
        }

        // Без домена текст оставался пустым, а Telegram отклоняет
        // editMessageText с пустым текстом (400). request() такие отказы не
        // логирует, поэтому кнопка Domains просто "не отвечала" — ровно в том
        // состоянии, из которого домен и добавляют (свежая установка, /deldomain).
        if (empty($text)) {
            $text[] = $this->i18n('Domains') . ': ' . $this->i18n('not configured');
        }

        $data = [
            [
                [
                    'text'          => !empty($conf['domain']) ? "{$this->i18n('delete')} {$conf['domain']}" : $this->i18n('install domain'),
                    'callback_data' => !empty($conf['domain']) ? '/deldomain' : '/domain',
                ],
                [
                    'text'          => $this->i18n('nip.io'),
                    'callback_data' => '/addNipdomain',
                ],
            ],
        ];
        if (!empty($conf['domain'])) {
            if ($cert) {
                switch ($cert) {
                    case 'letsencrypt':
                        $data[] = [
                            [
                                'text'          => $this->i18n('renew SSL'),
                                'callback_data' => "/setSSL letsencrypt",
                            ],
                            [
                                'text'          => $this->i18n('delete SSL'),
                                'callback_data' => "/deletessl",
                            ],
                        ];
                        break;
                    case 'self':
                        $data[] = [
                            [
                                'text'          => $this->i18n('delete SSL'),
                                'callback_data' => "/deletessl",
                            ],
                        ];
                        break;
                }
            } else {
                $data[] = [
                    [
                        'text'          => $this->i18n('Letsencrypt SSL'),
                        'callback_data' => "/setSSL letsencrypt",
                    ],
                    [
                        'text'          => $this->i18n('Self SSL'),
                        'callback_data' => "/selfssl",
                    ],
                ];
            }
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu config",
            ],
        ];
        return [
            'text' => implode("\n", $text),
            'data' => $data,
        ];
    }

public function configMenu()
    {
        $conf   = $this->getPacConf();
        $text[] = $this->i18n('menu') . " -> " . $this->i18n('config');

        $data = [
            [
                [
                    'text'          => $this->i18n('Domains'),
                    'callback_data' => "/menu domains",
                ],
                [
                    'text'          => $this->i18n('Ports'),
                    'callback_data' => "/ports",
                ],
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('logs'),
                'callback_data' => "/logs",
            ],
            [
                'text'          => "{$this->i18n('page')}: " . (($conf['limitpage'] ?? null) ?: 10),
                'callback_data' => "/enterPage",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('export'),
                'callback_data' => "/export",
            ],
            [
                'text'          => $this->i18n('import'),
                'callback_data' => "/import",
            ],
        ];
        $backup = array_filter(explode('/', $conf['backup'] ?? ''));
        if (!empty($backup)) {
            if (!empty(strtotime($backup[0])) && !empty(strtotime($backup[1]))) {
                $backup = "{$backup[0]} start / {$backup[1]} period";
            } else {
                $backup = $this->i18n('off') . " {$conf['backup']} - wrong format";
            }
        }
        $data[] = [
            [
                'text'          => $this->i18n('backup') . ': ' . ($backup ?: $this->i18n('off')),
                'callback_data' => "/backup",
            ],
            [
                'text'          => $this->i18n('autoupdate') . ': ' .  $this->i18n(!empty($conf['autoupdate']) ? 'on' : 'off'),
                'callback_data' => "/autoupdate",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('lang'),
                'callback_data' => "/menu lang",
            ],
            [
                'text'          => $this->i18n('restart'),
                'callback_data' => "/restart",
            ],
        ];
        $file = dirname(__DIR__) . '/config.php';
        opcache_invalidate($file);
        require $file;
        // Админов может не быть: список заводится в auth() при первом /start.
        // Кнопка "удалить" тогда просто не рисуется — раньше на этом месте было
        // не предупреждение, а падение: array_slice(null, 1) бросает TypeError,
        // и всё меню конфигурации не открывалось.
        $admins = array_values((array) ($c['admin'] ?? []));
        $row    = [
            [
                'text'          => "{$this->i18n('add')} {$this->i18n('admin')}",
                'callback_data' => "/addadmin",
            ],
        ];
        if (isset($admins[0])) {
            $row[] = [
                'text'          => $this->i18n('delete') . " {$admins[0]}",
                'callback_data' => "/deladmin {$admins[0]}",
            ];
        }
        $data[] = $row;
        foreach (array_slice($admins, 1) as $v) {
            $data[] = [
                [
                    'text'          => $this->i18n('delete') . " $v",
                    'callback_data' => "/deladmin $v",
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        return [
            'text' => implode("\n", $text),
            'data' => $data,
        ];
    }

public function ports($notice = null)
    {
        $text[] = 'Settings -> Ports';
        if ($notice !== null) {
            // Результат применения порта: ✓/✕ и причина, если пересоздать
            // контейнер не удалось.
            $text[] = htmlspecialchars((string) $notice);
        }
        $f      = '/docker/compose';
        // Пустой файл — нормальное состояние: hidePort()/setPort() пишут сюда
        // пустоту, когда ни один порт не переопределён, и тогда yaml_parse_file()
        // возвращает null. Секции конкретного сервиса тоже может не быть —
        // публикуется только то, что админ включил руками.
        $c      = yaml_parse_file($f)['services'] ?? [];
        $pac = $this->getPacConf();
        $data   = [
            [[
                'text'          => $this->i18n(empty($c['tg']) ? 'off' : 'on') . ' ' . explode(':', $c['tg']['ports'][0] ?? '')[0] . ' MTProto ',
                'callback_data' => "/changePort tg",
            ]],
            [[
                'text'          => $this->i18n(empty($c['dnstt']) ? 'off' : 'on') . ' 53 Dnstt',
                'callback_data' => "/hidePort dnstt",
            ]],
        ];
        if (!empty($pac['restart'])) {
            $data[] = [
                [
                    'text'          => $this->i18n('restart'),
                    'callback_data' => "/restart",
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu config",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

public function hidePort($container)
    {
        $ports = [
            'dnstt' => '53:53/udp',
        ];
        $f = '/docker/compose';
        $content = file_exists($f) ? file_get_contents($f) : '';

        $overrides = [];
        if (preg_match_all('/(\w+):\s*\n\s+ports:\s*!override/m', $content, $matches)) {
            foreach ($matches[1] as $service) {
                $overrides[$service] = true;
            }
        }

        $c = $content ? yaml_parse($content) : [];

        $enabled = !empty($c['services'][$container]);
        if ($enabled) {
            unset($c['services'][$container]);
        } else {
            $c['services'][$container]['ports'][] = $ports[$container];
        }

        if (empty($c['services'])) {
            file_put_contents($f, '');
        } else {
            $yaml = yaml_emit($c);
            foreach ($overrides as $service => $val) {
                $yaml = preg_replace(
                    '/(' . preg_quote($service, '/') . ':\s*\n\s+)ports:/m',
                    '${1}ports: !override',
                    $yaml
                );
            }
            file_put_contents($f, $yaml);
        }

        // Применяем сразу: Docker не меняет опубликованные порты у запущенного
        // контейнера, поэтому пересоздаём только этот сервис. Бот и остальные
        // контейнеры не перезапускаются.
        $applied = $enabled ? null : (int) explode(':', $ports[$container])[0];
        $res     = $this->applyPortToContainer($container, $applied, $this->ports[$container] ?? null);

        $pac = $this->getPacConf();
        if (empty($res['ok'])) {
            // Пересоздать на лету не вышло — оставляем прежнюю кнопку restart:
            // она применит override штатным compose-путём.
            $pac['restart'] = 1;
        } else {
            unset($pac['restart']);
        }
        $this->setPacConf($pac);
        $this->ports(empty($res['ok'])
            ? '✕ ' . $this->i18n('port apply failed') . ': ' . $res['err']
            : '✓ ' . $this->i18n('port applied'));
    }

public function setPort($port, $container)
    {
        $port  = (int) $port;
        $ports = $this->ports;
        $f = '/docker/compose';
        $content = file_exists($f) ? file_get_contents($f) : '';

        $overrides = [];
        if (preg_match_all('/(\w+):\s*\n\s+ports:\s*!override/m', $content, $matches)) {
            foreach ($matches[1] as $service) {
                $overrides[$service] = true;
            }
        }

        $c = $content ? yaml_parse($content) : [];

        $apply = !empty($port) && is_numeric($port) && $port != 443 && $port != 80;
        if ($apply) {
            $c['services'][$container]['ports'] = ["$port:$ports[$container]"];
        } else {
            unset($c['services'][$container]);
        }

        if (empty($c['services'])) {
            file_put_contents($f, '');
        } else {
            $yaml = yaml_emit($c);
            foreach ($overrides as $service => $val) {
                $yaml = preg_replace(
                    '/(' . preg_quote($service, '/') . ':\s*\n\s+)ports:/m',
                    '${1}ports: !override',
                    $yaml
                );
            }
            file_put_contents($f, $yaml);
        }

        // Применяем сразу: пересоздаётся только этот контейнер, без restart
        // всего проекта. При ошибке ниже появится прежняя кнопка restart.
        $res = $this->applyPortToContainer($container, $apply ? (int) $port : null, $this->ports[$container] ?? null);

        $pac = $this->getPacConf();
        if (empty($res['ok'])) {
            $pac['restart'] = 1;
        } else {
            unset($pac['restart']);
        }
        $this->setPacConf($pac);
        $this->ports(empty($res['ok'])
            ? '✕ ' . $this->i18n('port apply failed') . ': ' . $res['err']
            : '✓ ' . $this->i18n('port applied'));
    }

// Разовый сбой транспорта (перезапуск dockerd, таймаут сокета) не должен
// ронять пересоздание контейнера: повторяем один раз.
protected function retryTransport(callable $fn)
    {
        try {
            return $fn();
        } catch (Exception $e) {
            if (!preg_match('~Connection reset|Connection refused|Failed to connect|timed out|Empty reply~i', $e->getMessage())) {
                throw $e;
            }
            usleep(700000);
            return $fn();
        }
    }

// Docker API для пересоздания контейнера. Отдельно от dockerApi(): здесь нужен
// Content-Type для create и точная ошибка (код + message), чтобы откатиться.
protected function portDockerApi($url, $method = 'GET', $payload = null)
    {
        $ch   = curl_init();
        $opts = [
            CURLOPT_URL              => "http://localhost{$url}",
            CURLOPT_CUSTOMREQUEST    => $method,
            CURLOPT_RETURNTRANSFER   => true,
            CURLOPT_UNIX_SOCKET_PATH => '/var/run/docker.sock',
            CURLOPT_CONNECTTIMEOUT   => 10,
            CURLOPT_TIMEOUT          => 60,
        ];
        if ($payload !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($payload);
            $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
        } elseif ($method !== 'GET') {
            // POST/DELETE без тела: без Content-Length dockerd ждёт body.
            $opts[CURLOPT_POSTFIELDS] = '';
        }
        curl_setopt_array($ch, $opts);
        $res  = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($res === false) {
            throw new Exception("docker api error: {$err}");
        }
        if ($code >= 400) {
            $msg = json_decode((string) $res, true)['message'] ?? '';
            throw new Exception("docker api http {$code}: {$url}" . ($msg ? " ({$msg})" : ''));
        }
        return (string) $res;
    }

// Пересоздание одного контейнера с новыми PortBindings. Остальные параметры
// (образ, env, монтирования, сеть со статическим IP, healthcheck, sysctls)
// переносим из inspect: docker не умеет менять опубликованные порты у
// запущенного контейнера. При ошибке поднимаем контейнер с прежним портом.
public function applyPortToContainer($service, $hostPort, $spec = null)
    {
        $http = fn($url, $method = 'GET', $payload = null) => $this->portDockerApi($url, $method, $payload);

        try {
            // В compose контейнеры названы по имени сервиса (container_name).
            try {
                $inspect = json_decode($http('/containers/' . rawurlencode($service) . '/json'), true) ?: [];
            } catch (Exception $e) {
                $inspect = [];
            }
            if (empty($inspect['Id'])) {
                // Запасной путь: поиск по compose-метке. При нескольких проектах
                // предпочитаем свой — определяем его по метке php-контейнера.
                $project = '';
                try {
                    $self    = json_decode($http('/containers/php/json'), true) ?: [];
                    $project = (string) ($self['Config']['Labels']['com.docker.compose.project'] ?? '');
                } catch (Exception $e) {
                }
                $filters = rawurlencode(json_encode(['label' => ["com.docker.compose.service={$service}"]]));
                $found   = null;
                foreach (json_decode($http("/containers/json?all=1&filters={$filters}"), true) ?: [] as $item) {
                    if (empty($item['Id'])) {
                        continue;
                    }
                    if ($project !== '' && ($item['Labels']['com.docker.compose.project'] ?? '') === $project) {
                        $found = $item;
                        break;
                    }
                    $found = $found ?: $item;
                }
                if (empty($found)) {
                    throw new Exception("container not found for service: {$service}");
                }
                $inspect = json_decode($http('/containers/' . $found['Id'] . '/json'), true) ?: [];
            }
            if (empty($inspect['Id'])) {
                throw new Exception("container not found for service: {$service}");
            }

            $id         = $inspect['Id'];
            $name       = ltrim((string) ($inspect['Name'] ?? ''), '/');
            $wasRunning = !empty($inspect['State']['Running']);
            if (empty($inspect['Config']['Image']) || $name === '') {
                throw new Exception('can not read container config');
            }

            // старые публикации: внешний порт меняем, внутренний оставляем как был
            $exposed  = (array) ($inspect['Config']['ExposedPorts'] ?? []);
            $bindings = (array) ($inspect['HostConfig']['PortBindings'] ?? []);
            foreach ($exposed as $key => $value) {
                $exposed[$key] = new stdClass();
            }
            $exposedOrig = $exposed;
            $new         = [];
            if ($hostPort !== null) {
                $hostPort = (int) $hostPort;
                foreach ($bindings as $key => $b) {
                    $new[$key] = [[
                        'HostIp'   => (string) ($b[0]['HostIp'] ?? ''),
                        'HostPort' => (string) $hostPort,
                    ]];
                }
                if (empty($new)) {
                    // Сервис раньше не публиковался — внутренний порт берём из
                    // карты портов ('443' или '53/udp').
                    $specKey = (string) ($spec ?: ($this->ports[$service] ?? ''));
                    if ($specKey === '') {
                        throw new Exception("unknown container port for service: {$service}");
                    }
                    [$cport, $proto] = array_pad(explode('/', $specKey, 2), 2, 'tcp');
                    $key             = (int) $cport . '/' . $proto;
                    $new[$key]       = [['HostIp' => '', 'HostPort' => (string) $hostPort]];
                    $exposed[$key]   = new stdClass();
                }
            }

            // Порт не изменился — пересоздавать контейнер незачем: это лишний
            // обрыв сервиса при повторном вводе того же значения.
            if ($hostPort === null) {
                if (empty($bindings)) {
                    return ['ok' => true, 'err' => '', 'id' => $id];
                }
            } elseif (!empty($bindings)) {
                $same = count($bindings) === count($new);
                foreach ($bindings as $key => $b) {
                    $same = $same
                        && isset($new[$key])
                        && (string) ($b[0]['HostPort'] ?? '') === (string) $hostPort;
                }
                if ($same) {
                    return ['ok' => true, 'err' => '', 'id' => $id];
                }
            }

            // HostConfig собираем по белому списку: эхо всего inspect ломается
            // на пустых map (php отдаёт [], docker ждёт {}).
            $hc       = (array) ($inspect['HostConfig'] ?? []);
            // short-синтаксис compose даёт Binds, длинный (--mount) — Mounts.
            // Дублировать их нельзя, поэтому Mounts берём только если Binds пуст.
            $binds    = (array) ($hc['Binds'] ?? []);
            $hostConf = [
                'Binds'          => $binds,
                'PortBindings'   => (object) $new,
                'RestartPolicy'  => $hc['RestartPolicy'] ?? ['Name' => 'no', 'MaximumRetryCount' => 0],
                'NetworkMode'    => $hc['NetworkMode'] ?? 'default',
                'Ulimits'        => (array) ($hc['Ulimits'] ?? []),
                'LogConfig'      => [
                    'Type'   => $hc['LogConfig']['Type'] ?? 'json-file',
                    'Config' => (object) ($hc['LogConfig']['Config'] ?? []),
                ],
                'ExtraHosts'     => (array) ($hc['ExtraHosts'] ?? []),
                'Dns'            => (array) ($hc['Dns'] ?? []),
                'DnsOptions'     => (array) ($hc['DnsOptions'] ?? []),
                'DnsSearch'      => (array) ($hc['DnsSearch'] ?? []),
                'CapAdd'         => (array) ($hc['CapAdd'] ?? []),
                'CapDrop'        => (array) ($hc['CapDrop'] ?? []),
                'Devices'        => (array) ($hc['Devices'] ?? []),
                'SecurityOpt'    => (array) ($hc['SecurityOpt'] ?? []),
                'Links'          => (array) ($hc['Links'] ?? []),
                'VolumesFrom'    => (array) ($hc['VolumesFrom'] ?? []),
                'GroupAdd'       => (array) ($hc['GroupAdd'] ?? []),
                'Privileged'     => (bool) ($hc['Privileged'] ?? false),
                'ReadonlyRootfs' => (bool) ($hc['ReadonlyRootfs'] ?? false),
                'Init'           => (bool) ($hc['Init'] ?? false),
            ];
            if (!empty($hc['Sysctls'])) {
                $hostConf['Sysctls'] = (object) $hc['Sysctls'];
            }
            if (!empty($hc['Tmpfs'])) {
                $hostConf['Tmpfs'] = (object) $hc['Tmpfs'];
            }
            if (empty($binds) && !empty($hc['Mounts'])) {
                $hostConf['Mounts'] = $hc['Mounts'];
            }
            foreach (['Memory', 'MemorySwap', 'NanoCpus', 'CpuShares', 'CpuQuota', 'CpuPeriod', 'ShmSize', 'PidsLimit', 'OomScoreAdj'] as $resource) {
                if (!empty($hc[$resource])) {
                    $hostConf[$resource] = $hc[$resource];
                }
            }

            $config = [
                'Hostname'     => (string) ($inspect['Config']['Hostname'] ?? ''),
                'Domainname'   => (string) ($inspect['Config']['Domainname'] ?? ''),
                'User'         => (string) ($inspect['Config']['User'] ?? ''),
                'Env'          => (array) ($inspect['Config']['Env'] ?? []),
                'Cmd'          => $inspect['Config']['Cmd'] ?? null,
                'Entrypoint'   => $inspect['Config']['Entrypoint'] ?? null,
                'Image'        => (string) $inspect['Config']['Image'],
                'Labels'       => (object) ((array) ($inspect['Config']['Labels'] ?? [])),
                'WorkingDir'   => (string) ($inspect['Config']['WorkingDir'] ?? ''),
                'ExposedPorts' => (object) $exposed,
                'HostConfig'   => $hostConf,
            ];
            if (!empty($inspect['Config']['StopSignal'])) {
                $config['StopSignal'] = $inspect['Config']['StopSignal'];
            }
            if (!empty($inspect['Config']['StopTimeout'])) {
                $config['StopTimeout'] = $inspect['Config']['StopTimeout'];
            }
            if (!empty($inspect['Config']['Healthcheck']['Test'])) {
                $config['Healthcheck'] = $inspect['Config']['Healthcheck'];
            }

            // Сеть и статический IP: адрес освобождается после удаления старого.
            $endpoints = [];
            foreach ((array) ($inspect['NetworkSettings']['Networks'] ?? []) as $net => $netCfg) {
                $ep = [];
                if (!empty($netCfg['IPAMConfig']['IPv4Address'])) {
                    $ep['IPAMConfig']['IPv4Address'] = $netCfg['IPAMConfig']['IPv4Address'];
                }
                if (!empty($netCfg['GlobalIPv6Address'])) {
                    $ep['IPAMConfig']['IPv6Address'] = $netCfg['GlobalIPv6Address'];
                }
                // Старый короткий id в алиасах новому контейнеру не нужен.
                $aliases = array_values(array_filter(
                    (array) ($netCfg['Aliases'] ?? []),
                    fn($a) => $a !== substr($id, 0, 12)
                ));
                if ($aliases) {
                    $ep['Aliases'] = $aliases;
                }
                if ($ep) {
                    $endpoints[$net] = $ep;
                }
            }
            if (!empty($endpoints)) {
                $config['NetworkingConfig'] = ['EndpointsConfig' => $endpoints];
            }

            // stop → remove → create → start; при ошибке — откат на прежние порты
            $timeout = (int) ($inspect['Config']['StopTimeout'] ?? 10);
            $this->retryTransport(function () use ($http, $id, $timeout) {
                try {
                    $http("/containers/{$id}/stop?t={$timeout}", 'POST');
                } catch (Exception $e) {
                    if (stripos($e->getMessage(), 'is not running') === false) {
                        throw $e;
                    }
                }
            });
            $this->retryTransport(function () use ($http, $id) {
                try {
                    $http("/containers/{$id}?force=1&v=0", 'DELETE');
                } catch (Exception $e) {
                    if (stripos($e->getMessage(), 'No such container') === false) {
                        throw $e;
                    }
                }
            });

            $create = function (array $payload) use ($http, $name, $wasRunning) {
                $newId = $this->retryTransport(function () use ($http, $name, $payload) {
                    $created = json_decode($http('/containers/create?name=' . rawurlencode($name), 'POST', $payload), true) ?: [];
                    if (empty($created['Id'])) {
                        throw new Exception('container create failed');
                    }
                    return $created['Id'];
                });
                if ($wasRunning) {
                    try {
                        $this->retryTransport(function () use ($http, $newId) {
                            $http("/containers/{$newId}/start", 'POST');
                        });
                    } catch (Exception $e) {
                        // не оставляем полусозданный контейнер — иначе откат
                        // упрётся в занятое имя
                        try {
                            $http("/containers/{$newId}?force=1&v=0", 'DELETE');
                        } catch (Exception $e2) {
                        }
                        throw $e;
                    }
                }
                return $newId;
            };

            try {
                $newId = $create($config);
            } catch (Exception $e) {
                // Откат: тот же контейнер, но с прежними PortBindings.
                $rollback                               = $config;
                $rollback['HostConfig']['PortBindings'] = (object) $bindings;
                $rollback['ExposedPorts']               = (object) $exposedOrig;
                try {
                    $create($rollback);
                } catch (Exception $e2) {
                    return ['ok' => false, 'err' => $e->getMessage() . ' / rollback failed: ' . $e2->getMessage()];
                }
                return ['ok' => false, 'err' => $e->getMessage()];
            }

            return ['ok' => true, 'err' => '', 'id' => $newId];
        } catch (Exception | Error $e) {
            return ['ok' => false, 'err' => $e->getMessage()];
        }
    }

public function logs()
    {
        $p = $this->getPacConf();
        foreach (scandir('/logs/') as $k => $v) {
            if (!preg_match('~^\.~', $v)) {
                // Вес — в KB/MB/GB (getBytes(), как в трафике), а не сырыми
                // байтами: список читают с телефона, и "10485760" там ничего
                // не говорит. @ — файл могли удалить между scandir() и
                // filesize(); тогда честный 0 B вместо warning.
                $size   = $this->getBytes((int) @filesize("/logs/$v"));
                $data[] = [
                    [
                        'text'          => "$size $v",
                        'callback_data' => "/getLog $k",
                    ],
                    [
                        'text'          => $this->i18n('clean'),
                        'callback_data' => "/clearLog $k",
                    ],
                ];
            }
        }
        // Логи прокси Telegram лежат не файлом в /logs, а в контейнере (образ
        // пишет в stdout), поэтому строка добавляется отдельно: размера и
        // очистки у неё нет — ротацией занимается сам docker.
        $data[] = [
            [
                'text'          => $this->i18n('mtproto'),
                'callback_data' => "/tgLogs",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('clean all'),
                'callback_data' => "/cleanLog",
            ],
        ];
        $autocleanlogs = array_filter(explode('/', $p['autocleanlogs'] ?? ''));
        if (!empty($autocleanlogs)) {
            if (!empty(strtotime($autocleanlogs[0])) && !empty(strtotime($autocleanlogs[1] ?? ''))) {
                $autocleanlogs = "{$autocleanlogs[0]} start / {$autocleanlogs[1]} period";
            } else {
                $autocleanlogs = $this->i18n('off') . " {$p['autocleanlogs']} - wrong format";
            }
        }
        $data[] = [
            [
                'text'          => $this->i18n('autoclean'). ': ' . ($autocleanlogs ?: $this->i18n('off')),
                'callback_data' => "/autoCleanLogs",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu config",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", ['...']),
            $data ?: false,
        );
    }

public function getLog($i)
    {
        foreach (scandir('/logs/') as $k => $v) {
            if (!preg_match('~^\.~', $v)) {
                $logs[$k] = $v;
            }
        }
        $this->sendFile(
            $this->input['chat'],
            curl_file_create("/logs/{$logs[$i]}"),
        );
    }

public function clearLog($i)
    {
        foreach (scandir('/logs/') as $k => $v) {
            if ($i == $k) {
                file_put_contents("/logs/$v", '');
                break;
            }
        }
        $this->logs();
    }

public function cleanLog()
    {
        foreach (scandir('/logs/') as $k => $v) {
            file_put_contents("/logs/$v", '');
        }
        $this->logs();
    }

public function checkLogs()
    {
        // Решение + отметка времени атомарно, сама чистка — снаружи блокировки.
        // См. checkBackup().
        $due = false;
        $this->updatePacConf(function ($c) use (&$due) {
            if (empty($c['autocleanlogs'])) {
                return null;
            }
            $now = time();
            [$start, $period] = explode('/', $c['autocleanlogs']);
            $start  = strtotime(trim($start));
            $period = strtotime(trim($period), 0);
            if (empty($start) || empty($period) || $now < $start) {
                return null;
            }
            $lastScheduledClean = $start + (floor(($now - $start) / $period) * $period);
            if (($c['last_clean_logs_time'] ?? 0) >= $lastScheduledClean) {
                return null;
            }
            $c['last_clean_logs_time'] = $now;
            $due = true;
            return $c;
        });
        if ($due) {
            $this->cleanLog();
        }
    }

public function delLog($i)
    {
        foreach (scandir('/logs/') as $k => $v) {
            if ($i == $k) {
                unlink("/logs/$v");
                break;
            }
        }
        $this->logs();
    }

public function selfUpdate()
    {
        $ip                         = getenv('IP');
        // Файлов нет, пока обновление ни разу не запускалось (их создаёт
        // update.sh) — на свежей установке это два warning'а на каждый старт.
        $rm                         = explode(':', trim(@file_get_contents('/update/reload_message') ?: ''));
        $m                          = @file_get_contents('/update/message') ?: '';
        $this->input['chat']        = $rm[0];
        $this->input['message_id']  = $rm[1] ?? false;
        $this->input['callback_id'] = $rm[1] ?? false;
        if (file_exists($this->update)) {
            $this->selfupdate = true;
            if (!empty($m)) {
                $this->send($this->input['chat'], "<pre>$m</pre>", (int) ($rm[1] ?? 0));
            }
            $r = $this->send($this->input['chat'], "import settings");
            $this->input['message_id']  = $r['result']['message_id'];
            $this->input['callback_id'] = $r['result']['message_id'];
            $this->importFile($this->update);
            unlink($this->update);
        }
        file_put_contents('/update/message', '');
        file_put_contents('/update/reload_message', '');
        $pac = $this->getPacConf();
        unset($pac['restart']);
        $this->setPacConf($pac);
    }

public function backup()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter like: start / period",
            $this->input['message_id'],
            reply: 'enter like: now / 12 hours',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'setBackup',
            'args'           => [],
        ];
    }

public function autoCleanLogs()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter like: start / period",
            $this->input['message_id'],
            reply: 'enter like: now / 12 hours',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'start_callback' => $this->input['callback_id'],
            'callback'       => 'setAutoCleanLogs',
            'args'           => [],
        ];
    }

public function setBackup($text)
    {
        $text = trim($text);
        $c    = $this->getPacConf();
        if (empty($text)) {
            $c['backup'] = '';
        } else {
            [$start, $period] = explode('/', $text);
            if (!empty(strtotime($start)) && !empty(strtotime($period))) {
                $c['backup'] = implode(' / ', [date('Y-m-d H:i', strtotime($start)), trim($period)]);
            } else {
                $this->send($this->input['from'], $this->input['message'] . ' - wrong format');
            }
        }
        if ($c['pinbackup']) {
            $this->pinAdmin($c['pinbackup'], 1);
            $c['pinbackup'] = '';
        }
        $this->setPacConf($c);
        $this->menu('config');
    }

public function setAutoCleanLogs($text)
    {
        $text = trim($text);
        $c    = $this->getPacConf();
        if (empty($text)) {
            $c['autocleanlogs'] = '';
        } else {
            [$start, $period] = explode('/', $text);
            if (!empty(strtotime($start)) && !empty(strtotime($period))) {
                $c['autocleanlogs'] = implode(' / ', [date('Y-m-d H:i', strtotime($start)), trim($period)]);
            } else {
                $this->send($this->input['from'], $this->input['message'] . ' - wrong format');
            }
        }
        $this->setPacConf($c);
        $this->logs();
    }
}
