<?php

trait BotCoreTrait
{
public function input($data = false)
    {
        $this->admin     = false;
        $this->input_raw = $input = $data ?: json_decode(file_get_contents('php://input'), true);
        $this->input     = [
            'message'           => $input['callback_query']['message']['text'] ?? $input['message']['text'] ?? $input['channel_post']['text'] ?? '',
            'message_id'        => $input['callback_query']['message']['message_id'] ?? $input['message']['message_id'] ?? $input['channel_post']['message_id'],
            'chat'              => $input['message']['chat']['id'] ?? $input['callback_query']['message']['chat']['id'] ?? $input['channel_post']['chat']['id'] ?? $input['my_chat_member']['chat']['id'],
            'from'              => $input['message']['from']['id'] ?? $input['inline_query']['from']['id'] ?? $input['callback_query']['from']['id'] ?? $input['channel_post']['chat']['id'] ?? $input['my_chat_member']['from']['id'],
            'username'          => $input['message']['from']['username'] ?? $input['inline_query']['from']['username'] ?? $input['callback_query']['from']['username'],
            'query'             => $input['inline_query']['query'] ?? '',
            'inlid'             => $input['inline_query']['id'] ?? '',
            'group'             => !empty($input['message']['chat']['type']) && 'group' == $input['message']['chat']['type'],
            'sticker_id'        => $input['message']['sticker']['file_id'] ?? false,
            'channel'           => !empty($input['channel_post']['message_id']),
            'callback'          => $input['callback_query']['data'] ?? false,
            'callback_id'       => $input['callback_query']['id'] ?? false,
            'photo'             => $input['message']['photo'] ?? false,
            'file_name'         => $input['message']['document']['file_name'] ?? false,
            'file_id'           => $input['message']['document']['file_id'] ?? false,
            'caption'           => $input['message']['caption'] ?? false,
            'reply'             => $input['message']['reply_to_message']['message_id'] ?? false,
            'reply_from'        => $input['message']['reply_to_message']['from']['id'] ??  $input['callback_query']['message']['reply_to_message']['from']['id'] ?? false,
            'reply_text'        => $input['message']['reply_to_message']['text'] ?? false,
            'new_member_id'     => $input['my_chat_member']['new_chat_member']['user']['id'] ?? false,
            'new_member_status' => $input['my_chat_member']['new_chat_member']['status'] ?? false,
        ];
        $this->auth();
        if ($this->admin) {
            // Язык и лимит строк на страницу перечитываем на каждом апдейте, а
            // не только в конструкторе: в long-polling (init.php -> polling())
            // объект Bot живёт сутками, и значение из конструктора «залипало» —
            // смена pagination применялась лишь после рестарта контейнера.
            $pac            = $this->getPacConf();
            $this->language = ($pac['language'] ?? null) ?: 'en';
            $this->limit    = $this->paginateLimit($pac);
            $this->session();
            $this->action();
        }
        $this->callbackCheck();
    }

// Лимит строк на страницу (Settings -> pagination). Верхняя граница — предел
// самого Telegram: в клавиатуре не больше 100 кнопок, а на строку списка уходит
// 1-3 кнопки плюс пагинация и «назад». 25 — как в vpnbot: при 3 кнопках на
// строку (rulesset list) это 82 кнопки, с запасом до лимита.
public function paginateLimit(?array $pac = null)
    {
        $pac = $pac ?? $this->getPacConf();
        return max(1, min(25, (int) ($pac['limitpage'] ?? 0) ?: 10));
    }

public function auth()
    {
        $file = dirname(__DIR__) . '/config.php';
        require $file;
        if (empty($c['admin'])) {
            $c['admin'] = [$this->input['from']];
            file_put_contents($file, "<?php\n\n\$c = " . var_export($c, true) . ";\n");
        } elseif (!is_array($c['admin'])) {
            $c['admin'] = [$c['admin']];
            file_put_contents($file, "<?php\n\n\$c = " . var_export($c, true) . ";\n");
        }
        if (in_array($this->input['from'], $c['admin'])) {
            $this->admin = true;
        }
    }

public function callbackCheck()
    {
        if (empty($this->callback) && !empty($this->input['callback_id'])) {
            // $debug объявляется в init.php/index.php, только если в config.php
            // есть ключ debug, а init.sh его не пишет — на обычной установке
            // переменной нет вовсе, и без empty() был warning на каждое нажатие.
            $this->answer($this->input['callback_id'], !empty($GLOBALS['debug']) ? $this->input['callback'] : false);
        }
    }

public function session()
    {
        session_id($this->input['from']);
        @session_start();
        if (!empty($_SESSION['reply'])) {
            if (empty($this->input['reply'])) {
                foreach ($_SESSION['reply'] as $k => $v) {
                    $this->delete($this->input['chat'], $k);
                }
                unset($_SESSION['reply']);
            }
        }
    }

public function action()
    {
        switch (true) {
            case preg_match('~^/menu$~', $this->input['message'], $m):
            case preg_match('~^/start$~', $this->input['message'], $m):
            case preg_match('~^/menu$~', $this->input['callback'], $m):
            case preg_match('~^/menu (?P<type>config|ss|lang|domains|nodes)$~', $this->input['callback'], $m):
                $this->menu(type: $m['type'] ?? false, arg: $m['arg'] ?? false);
                break;
            case preg_match('~^/addNode$~', $this->input['callback'], $m):
                $this->addNode();
                break;
            case preg_match('~^/nodeMenu (\w+)$~', $this->input['callback'], $m):
                $this->nodeMenu($m[1]);
                break;
            case preg_match('~^/nodeSshPort (\w+)$~', $this->input['callback'], $m):
                $this->nodeSshPortDialog($m[1]);
                break;
            case preg_match('~^/nodeOutbounds (\w+)$~', $this->input['callback'], $m):
                $this->outboundsMenu($m[1]);
                break;
            case preg_match('~^/delNode (\w+)$~', $this->input['callback'], $m):
                $this->delNode($m[1]);
                break;
            case preg_match('~^/delNodeYes (\w+)$~', $this->input['callback'], $m):
                $this->delNodeYes($m[1]);
                break;
            case preg_match('~^/nodeAuthPassword (\w+)$~', $this->input['callback'], $m):
                $this->nodeAuthPassword($m[1]);
                break;
            case preg_match('~^/nodeAuthKey (\w+)$~', $this->input['callback'], $m):
                $this->nodeAuthKey($m[1]);
                break;
            case preg_match('~^/nodeRebind (\w+)$~', $this->input['callback'], $m):
                $this->nodeRebind($m[1]);
                break;
            case preg_match('~^/nodeRebindPassword (\w+)$~', $this->input['callback'], $m):
                $this->nodeAuthPassword($m[1], 'rebindNodePassword');
                break;
            case preg_match('~^/nodeRebindKey (\w+)$~', $this->input['callback'], $m):
                $this->nodeAuthKey($m[1], 'rebindNodeKey');
                break;
            case preg_match('~^/nodeMtproto (\w+)$~', $this->input['callback'], $m):
                $this->nodeMtprotoMenu($m[1]);
                break;
            case preg_match('~^/nodeWebGenerate (\w+)$~', $this->input['callback'], $m):
                $this->nodeWebGenerate($m[1]);
                break;
            case preg_match('~^/nodeWebSetSecret (\w+)$~', $this->input['callback'], $m):
                $this->nodeWebSetSecret($m[1]);
                break;
            case preg_match('~^/nodeQrMtproto (\w+)$~', $this->input['callback'], $m):
                $this->nodeQrMtproto($m[1]);
                break;
            case preg_match('~^/nodeQrWeb (\w+)$~', $this->input['callback'], $m):
                $this->nodeQrWeb($m[1]);
                break;
            case preg_match('~^/nodeGenerateSecret (\w+)$~', $this->input['callback'], $m):
                $this->nodeGenerateSecret($m[1]);
                break;
            case preg_match('~^/nodeSetSecret (\w+)$~', $this->input['callback'], $m):
                $this->nodeSetSecret($m[1]);
                break;
            case preg_match('~^/nodeChangeTGDomain (\w+)$~', $this->input['callback'], $m):
                $this->nodeChangeTGDomain($m[1]);
                break;
            case preg_match('~^/nodeDomains (\w+)$~', $this->input['callback'], $m):
                $this->nodeDomains($m[1]);
                break;
            case preg_match('~^/nodeSetDomainDialog (\w+)$~', $this->input['callback'], $m):
                $this->nodeSetDomainDialog($m[1]);
                break;
            case preg_match('~^/nodeAddNip (\w+)$~', $this->input['callback'], $m):
                $this->nodeAddNip($m[1]);
                break;
            case preg_match('~^/nodeToggleOff (\w+)$~', $this->input['callback'], $m):
                $this->nodeToggleOff($m[1]);
                break;
            case preg_match('~^/nodeDelDomain (\w+)$~', $this->input['callback'], $m):
                $this->nodeDelDomain($m[1]);
                break;
            case preg_match('~^/nodeIssueSSL (\w+)$~', $this->input['callback'], $m):
                $this->nodeIssueSSL($m[1]);
                break;
            case preg_match('~^/nodePortsDialog (\w+)$~', $this->input['callback'], $m):
                $this->nodePortsDialog($m[1]);
                break;
            case preg_match('~^/nodeStats (\w+)$~', $this->input['callback'], $m):
                $this->nodeStats($m[1]);
                break;
            case preg_match('~^/nodeWarp (\w+)$~', $this->input['callback'], $m):
                $this->nodeWarp($m[1]);
                break;
            case preg_match('~^/nodeResetStats (\w+)$~', $this->input['callback'], $m):
                $this->nodeResetStats($m[1]);
                break;
            case preg_match('~^/nodeSwitchMonthly (\w+)$~', $this->input['callback'], $m):
                $this->nodeSwitchMonthly($m[1]);
                break;
            case preg_match('~^/nodeRestart (\w+)$~', $this->input['callback'], $m):
                $this->nodeRestart($m[1]);
                break;
            case preg_match('~^/nodeUpdate (\w+)$~', $this->input['callback'], $m):
                $this->nodeUpdate($m[1]);
                break;
            case $this->input['callback'] === '/nodeUpdateAllAsk':
                $this->nodeUpdateAllAsk();
                break;
            case $this->input['callback'] === '/nodeUpdateAllYes':
                $this->nodeUpdateAllYes();
                break;
            case $this->input['callback'] === '/nodeUpdateAllCancel':
                $this->nodeUpdateAllCancel();
                break;
            case $this->input['callback'] === '/nodeUpdateAllStatus':
                $this->nodeUpdateAllStatus();
                break;
            case preg_match('~^/nodeDnstt (\w+)$~', $this->input['callback'], $m):
                $this->nodeDnstt($m[1]);
                break;
            case preg_match('~^/nodeDnsttDomainDialog (\w+)$~', $this->input['callback'], $m):
                $this->nodeDnsttDomainDialog($m[1]);
                break;
            case preg_match('~^/nodeDnsttPasswordDialog (\w+)$~', $this->input['callback'], $m):
                $this->nodeDnsttPasswordDialog($m[1]);
                break;
            case preg_match('~^/nodeDnsttDownload (\w+)$~', $this->input['callback'], $m):
                $this->nodeDnsttDownload($m[1]);
                break;
            case preg_match('~^/nodeLogs (\w+)$~', $this->input['callback'], $m):
                $this->nodeLogs($m[1]);
                break;
            case preg_match('~^/nodeTgLogs (\w+)$~', $this->input['callback'], $m):
                $this->nodeTgLogs($m[1]);
                break;
            case preg_match('~^/nodeGetLog (\w+) (\d+)$~', $this->input['callback'], $m):
                $this->nodeGetLog($m[1], $m[2]);
                break;
            case preg_match('~^/nodeClearLog (\w+) (\d+)$~', $this->input['callback'], $m):
                $this->nodeClearLog($m[1], $m[2]);
                break;
            case preg_match('~^/nodeAutoCleanLogsDialog (\w+)$~', $this->input['callback'], $m):
                $this->nodeAutoCleanLogsDialog($m[1]);
                break;
            case preg_match('~^/nodeCleanLog (\w+)$~', $this->input['callback'], $m):
                $this->nodeCleanLog($m[1]);
                break;
            case preg_match('~^/nodeSyncUsers (\w+)$~', $this->input['callback'], $m):
                $this->nodeSyncUsers($m[1]);
                break;
            case preg_match('~^/changeTransport(?: (\w+))?$~', $this->input['callback'], $m):
                $this->changeTransport($m[1] ?? false);
                break;
            case preg_match('~^/mainOutbound$~', $this->input['callback'], $m):
                $this->mainOutbound();
                break;
            case preg_match('~^/switchMonthlyStats$~', $this->input['callback'], $m):
                $this->switchMonthlyStats();
                break;
            case preg_match('~^/changePort(?: (\w+))?$~', $this->input['callback'], $m):
                $this->changePort($m[1] ?? null);
                break;
            case preg_match('~^/autoupdate$~', $this->input['callback'], $m):
                $this->autoupdate();
                break;
            case preg_match('~^/ports$~', $this->input['callback'], $m):
                $this->ports();
                break;
            case preg_match('~^/id$~', $this->input['message'], $m):
                $this->send($this->input['chat'], "your id: {$this->input['from']}\nchat id: {$this->input['chat']}", $this->input['message_id']);
                break;
            case preg_match('~^/tgLogs$~', $this->input['callback'], $m):
                $this->tgLogs();
                break;
            case preg_match('~^/tgWebGenerate$~', $this->input['callback'], $m):
                $this->tgWebGenerate();
                break;
            case preg_match('~^/tgWebSetSecret$~', $this->input['callback'], $m):
                $this->tgWebSetSecret();
                break;
            case preg_match('~^/qrWebProxy$~', $this->input['callback'], $m):
                $this->qrWebProxy();
                break;
            case preg_match('~^/mtproto$~', $this->input['callback'], $m):
                $this->mtproto();
                break;
            case preg_match('~^/warpMenu$~', $this->input['callback'], $m):
                $this->warpMenu();
                break;
            case preg_match('~^/warpRegister$~', $this->input['callback'], $m):
                $this->warpRegisterNow();
                break;
            case preg_match('~^/warpKeyAsk$~', $this->input['callback'], $m):
                $this->warpKeyAsk();
                break;
            case preg_match('~^/warpResetAsk$~', $this->input['callback'], $m):
                $this->warpResetAsk();
                break;
            case preg_match('~^/warpResetYes$~', $this->input['callback'], $m):
                $this->warpResetYes();
                break;
            case preg_match('~^/warpClient$~', $this->input['callback'], $m):
                $this->warpClientConfig();
                break;
            // У ноды раздел свой, но кнопки те же: конфиг, регистрация, ключ,
            // сброс. Ведём их на ноду через console-мост (строки ниже).
            case preg_match('~^/nodeWarpClient (\w+)$~', $this->input['callback'], $m):
                $this->nodeWarpAction($m[1], 'warpClientBody');
                break;
            case preg_match('~^/nodeWarpRegister (\w+)$~', $this->input['callback'], $m):
                $this->nodeWarpAction($m[1], 'warpRegisterText');
                break;
            case preg_match('~^/nodeWarpKey (\w+)$~', $this->input['callback'], $m):
                $this->nodeWarpKeyDialog($m[1]);
                break;
            case preg_match('~^/nodeWarpReset (\w+)$~', $this->input['callback'], $m):
                $this->nodeWarpAction($m[1], 'warpResetText');
                break;
            case preg_match('~^/deleteAll (\w+)$~', $this->input['callback'], $m):
                $this->deleteAll($m[1]);
                break;
            case preg_match('~^/exportList (\w+)$~', $this->input['callback'], $m):
                $this->exportList($m[1]);
                break;
            case preg_match('~^/hidePort (\w+)$~', $this->input['callback'], $m):
                $this->hidePort($m[1]);
                break;
            case preg_match('~^/deleteYes (\w+)$~', $this->input['callback'], $m):
                $this->deleteYes($m[1]);
                break;
            case preg_match('~^/applyupdatebot$~', $this->input['callback'], $m):
                $this->applyupdatebot();
                break;
            case preg_match('~^/restart$~', $this->input['callback'], $m):
                $this->restart();
                break;
            case preg_match('~^/logs$~', $this->input['callback'], $m):
                $this->logs();
                break;
            case preg_match('~^/dnstt$~', ($this->input['callback'] ?? null) ?: $this->input['message'], $m):
                $this->dnstt(!empty($this->input['callback']));
                break;
            case preg_match('~^/dnsttDownload$~', $this->input['callback'], $m):
                $this->dnsttDownload();
                break;
            case preg_match('~^/dnsttDomain$~', $this->input['callback'], $m):
                $this->dnsttDomain();
                break;
            case preg_match('~^/dnsttPassword$~', $this->input['callback'], $m):
                $this->dnsttPassword();
                break;
            case preg_match('~^/setdnsttDomain (\w+)$~', $this->input['callback'], $m):
                $this->setdnsttDomain($m[1]);
                break;
            case preg_match('~^/setdnsttPassword (\w+)$~', $this->input['callback'], $m):
                $this->setdnsttPassword($m[1]);
                break;
            case preg_match('~^/getLog (?P<arg>\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->getLog(...explode('_', $m['arg']));
                break;
            case preg_match('~^/clearLog (?P<arg>\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->clearLog(...explode('_', $m['arg']));
                break;
            case preg_match('~^/cleanLog$~', $this->input['callback'], $m):
                $this->cleanLog();
                break;
            case preg_match('~^/delLog (?P<arg>\d+(?:_(?:-)?\d+)?)$~', $this->input['callback'], $m):
                $this->delLog(...explode('_', $m['arg']));
                break;
            case preg_match('~^/debug$~', $this->input['message'], $m):
                $this->debug();
                break;
            case preg_match('~^/backup$~', $this->input['callback'], $m):
                $this->backup();
                break;
            case preg_match('~^/generateSecret$~', $this->input['callback'], $m):
                $this->generateSecret();
                break;
            case preg_match('~^/setSecret$~', $this->input['callback'], $m):
                $this->setSecret();
                break;
            case preg_match('~^/selfssl$~', $this->input['callback'], $m):
                $this->selfssl();
                break;
            case preg_match('~^/addXrUser$~', $this->input['callback'], $m):
                $this->addXrUser();
                break;
            case preg_match('~^/renameXrUser (\d+)$~', $this->input['callback'], $m):
                $this->renameXrUser($m[1]);
                break;
            case preg_match('~^/resetXrUser (\d+)$~', $this->input['callback'], $m):
                $this->resetXrUser($m[1]);
                break;
            case preg_match('~^/resetXrStats$~', $this->input['callback'], $m):
                $this->resetXrStats();
                break;
            case preg_match('~^/addadmin$~', $this->input['callback'], $m):
                $this->enterAdmin();
                break;
            case preg_match('~^/enterPage$~', $this->input['callback'], $m):
                $this->enterPage();
                break;
            case preg_match('~^/setSSL (\w+)$~', $this->input['callback'], $m):
                $this->setSSL($m[1]);
                break;
            case preg_match('~^/lang (\w+)$~', $this->input['callback'], $m):
                $this->setLang($m[1]);
                break;
            case preg_match('~^/deletessl$~', $this->input['callback'], $m):
                $this->deleteSSL();
                break;
            case preg_match('~^/dw (\w+) (\w+)$~', $this->input['callback'], $m):
                $this->dw($m[1], $m[2]);
                break;
            case preg_match('~^/userXr (\d+)$~', $this->input['callback'], $m):
                $this->userXr($m[1]);
                break;
            case preg_match('~^/choiceTemplate (.+)$~', $this->input['callback'], $m):
                $this->choiceTemplate($m[1]);
                break;
            case preg_match('~^/templateUser (\w+) (\d+)$~', $this->input['callback'], $m):
                $this->templateUser($m[1], $m[2]);
                break;
            case preg_match('~^/timerXr (\d+)$~', $this->input['callback'], $m):
                $this->timerXr($m[1]);
                break;
            case preg_match('~^/limitXr (\d+)$~', $this->input['callback'], $m):
                $this->limitXr($m[1]);
                break;
            case preg_match('~^/switchXr (\d+)$~', $this->input['callback'], $m):
                $this->switchXr($m[1]);
                break;
            case preg_match('~^/delxr (\d+)$~', $this->input['callback'], $m):
                $this->delxr($m[1]);
                break;
            case preg_match('~^/listXr (\d+)$~', $this->input['callback'], $m):
                $this->listXr($m[1]);
                break;
            case preg_match('~^/deladmin (\d+)$~', $this->input['callback'], $m):
                $this->delAdmin($m[1]);
                break;
            case preg_match('~^/qrVless (\d+)(?:_(\d+))?$~', $this->input['callback'], $m):
                $this->qrVless($m[1], ($m[2] ?? null) ?: false);
                break;

            case preg_match('~^/qrMtproto$~', $this->input['callback'], $m):
                $this->qrMtproto();
                break;
            case preg_match('~^/deldomain$~', $this->input['callback'], $m):
                $this->delDomain();
                break;
            case preg_match('~^/addNipdomain$~', $this->input['callback'], $m):
                $this->addNipdomain();
                break;
            case preg_match('~^/(?P<action>change|delete)(?P<typelist>\w+) (?P<arg>\d+)(?: (?P<page>\d+))?$~', $this->input['callback'], $m):
                $this->listPacChange($m['typelist'], $m['action'], $m['arg'], ($m['page'] ?? null) ?: 0);
                break;
            case preg_match('~^/domain$~', $this->input['callback'], $m):
                $this->domain();
                break;
            case preg_match('~^/singbox$~', $this->input['callback'], $m):
                $this->singbox();
                break;
            // "/singbox N" — листание списка пользователей в сообщениях,
            // отправленных до того, как экран разделился на Users и Sing-box.
            case preg_match('~^/(?:users|singbox)(?: (\d+))?$~', $this->input['callback'], $m):
                $this->users(($m[1] ?? null) ?: 0);
                break;
            case preg_match('~^/outboundsMenu$~', $this->input['callback'], $m):
                $this->outboundsMenu();
                break;
            case preg_match('~^/toggleOutbound (\w+)(?: (\w+))?$~', $this->input['callback'], $m):
                $this->toggleOutbound($m[1], $m[2] ?? null);
                break;
            case preg_match('~^/templatesMenu$~', $this->input['callback'], $m):
                $this->templatesMenu();
                break;
            case preg_match('~^/statsMenu$~', $this->input['callback'], $m):
                $this->statsMenu();
                break;
            case preg_match('~^/xtlsblock(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlsblock(($m[1] ?? null) ?: 0);
                break;
            case preg_match('~^/routes(?: (\d+))?$~', $this->input['callback'], $m):
                $this->routes(($m[1] ?? null) ?: 0);
                break;
            case preg_match('~^/xtlswarp(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlswarp(($m[1] ?? null) ?: 0);
                break;
            case preg_match('~^/xtlsproxy(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlsproxy(($m[1] ?? null) ?: 0);
                break;
            case preg_match('~^/xtlsapp(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlsapp(($m[1] ?? null) ?: 0);
                break;
            case preg_match('~^/xtlsprocess(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlsprocess(($m[1] ?? null) ?: 0);
                break;
            case preg_match('~^/xtlssubnet(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlssubnet(($m[1] ?? null) ?: 0);
                break;
            case preg_match('~^/xtlsrulesset(?: (\d+))?$~', $this->input['callback'], $m):
                $this->xtlsrulesset(($m[1] ?? null) ?: 0);
                break;
            case preg_match('~^/templateCopy (\w+)(?: (.+))?$~', $this->input['callback'], $m):
                $this->templateCopy($m[1], $m[2]);
                break;
            case preg_match('~^/delTemplate (\w+)(?: (.+))?$~', $this->input['callback'], $m):
                $this->delTemplate($m[1], $m[2]);
                break;
            case preg_match('~^/downloadOrigin (\w+)$~', $this->input['callback'], $m):
                $this->downloadOrigin($m[1]);
                break;
            case preg_match('~^/downloadTemplate (\w+)(?: (.+))?$~', $this->input['callback'], $m):
                $this->downloadTemplate($m[1], $m[2]);
                break;
            case preg_match('~^/defaultTemplate (\w+)(?: (.+))?$~', $this->input['callback'], $m):
                $this->defaultTemplate($m[1], $m[2]);
                break;
            case preg_match('~^/templates (\w+)$~', $this->input['callback'], $m):
                $this->templates($m[1]);
                break;
            case preg_match('~^/templateAdd (\w+)$~', $this->input['callback'], $m):
                $this->templateAdd($m[1]);
                break;
            case preg_match('~^/changeFakeDomain$~', $this->input['callback'], $m):
                $this->changeFakeDomain();
                break;
            case preg_match('~^/autoCleanLogs$~', $this->input['callback'], $m):
                $this->autoCleanLogs();
                break;
            case preg_match('~^/selfFakeDomain$~', $this->input['callback'], $m):
                $this->selfFakeDomain();
                break;
            case preg_match('~^/changeTGDomain$~', $this->input['callback'], $m):
                $this->changeTGDomain();
                break;
            case preg_match('~^/setTGAdtag$~', $this->input['callback'], $m):
                $this->changeTGAdtag();
                break;
            case preg_match('~^/include (\w+)$~', $this->input['callback'], $m):
                $this->include($m[1]);
                break;
            case preg_match('~^/addOverrideHtml$~', $this->input['callback'], $m):
                $this->addOverrideHtml();
                break;
            case preg_match('~^/export$~', $this->input['callback'], $m):
                $this->pinBackup();
                break;
            case preg_match('~^/import$~', $this->input['callback'], $m):
                $this->import();
                break;
            case preg_match('~^/importList (\w+)$~', $this->input['callback'], $m):
                $this->importList($m[1]);
                break;
            case !empty($this->input['reply']):
                $this->reply();
                break;
        }
    }

public function collectSession() {
        // Статистики может не быть вообще: файл пуст до первого сбора, а
        // collectSession() зовётся при каждом restartSingbox(), то есть и на
        // самом первом старте.
        $p = $this->getSingboxStats();
        $p['global'] = [
            'download' => ($p['global']['download'] ?? 0) + ($p['session']['download'] ?? 0),
            'upload'   => ($p['global']['upload']   ?? 0) + ($p['session']['upload']   ?? 0),
        ];
        $p['session'] = [
            'download' => 0,
            'upload'   => 0,
        ];
        foreach ($p['users'] ?? [] as $k => $v) {
            $p['users'][$k]['global']['download']  = ($v['global']['download'] ?? 0) + ($v['session']['download'] ?? 0);
            $p['users'][$k]['session']['download']  = 0;
            $p['users'][$k]['global']['upload']    = ($v['global']['upload']   ?? 0) + ($v['session']['upload']   ?? 0);
            $p['users'][$k]['session']['upload']    = 0;
        }
        foreach ($p['inbounds'] ?? [] as $k => $v) {
            $p['inbounds'][$k]['global']['download'] = ($v['global']['download'] ?? 0) + ($v['session']['download'] ?? 0);
            $p['inbounds'][$k]['session']['download'] = 0;
            $p['inbounds'][$k]['global']['upload']   = ($v['global']['upload'] ?? 0) + ($v['session']['upload'] ?? 0);
            $p['inbounds'][$k]['session']['upload']   = 0;
        }
        $this->setSingboxStats($p);
    }

public function setLang($lang)
    {
        $conf = $this->getPacConf();
        $this->language = $conf['language'] = $lang;
        $this->setPacConf($conf);
        $this->menu('config');
    }

public function cron()
    {
        $period = 10;
        $tasks  = [
            'checkMenuStatus', 'checkNodesStatus', 'collectNodesTraffic', 'shutdownClientXr',
            'checkVersion', 'checkBackup', 'checkLogs', 'checkResetSingboxStats', 'checkCert',
            'singboxStatsUser', 'checkNodeProvisioning', 'checkNodeUpdating', 'checkNodeRestarting',
            'checkNodeUpdateBatch',
            'checkNodeCerts', 'checkNodeAutoCleanLogs', 'checkAppDownloadLinks',
            'checkTgWebAddr',
        ];
        while (true) {
            // Граница единицы работы для кэша getPacConf(): внутри одного
            // прохода читаем согласованный снимок, но между проходами обязаны
            // увидеть всё, что записал polling() (другой процесс) — иначе
            // cron() работал бы по конфигу десятиминутной давности.
            $this->resetPacCache();
            // Проход дольше минуты — в /logs/slow, с задачами дольше 5 с: через
            // 120 с меню считает кэш статусов устаревшим (menuStatus()) и
            // собирает его само — пауза в однопоточном polling().
            $pass = microtime(true);
            $slow = [];
            foreach ($tasks as $task) {
                $t = microtime(true);
                $this->$task();
                if (($d = microtime(true) - $t) > 5) {
                    $slow[] = sprintf('%s %.1fs', $task, $d);
                }
            }
            if (($d = microtime(true) - $pass) > 60) {
                $this->slowLog(sprintf('cron: проход %.0fs [%s]', $d, implode(', ', $slow)));
            }
            sleep($period);
        }
    }

public function cleanQueue(): void
    {
        $r = $this->request('deleteWebhook', []);
        $r = $this->request('getUpdates', ['offset' => -1]);
    }

// строки changelog. \R без /u разбирает текст побайтово и считает переводом
// строки байт 0x85 (NEL), а в UTF-8 это вторая половина «х» (0xD1 0x85):
// строка рвалась на каждой «х», кусок до неё кончался висящим байтом и
// отбрасывался как битый UTF-8. Поэтому разбор только с /u; не-UTF-8 тело
// (зеркало/прокси перекодировал changelog в cp1251) один раз пробуем
// перечитать как cp1251, иначе режем по \n и бракуем строки поштучно.
protected function versionLines(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", (string) $text);
        if (mb_check_encoding($text, 'UTF-8')) {
            $lines = preg_split('~\R~u', $text);
            return is_array($lines) ? $lines : explode("\n", $text);
        }
        $lines    = explode("\n", $text);
        $cyrillic = 0;
        foreach ($lines as $line) {
            if (preg_match('~\p{Cyrillic}~u', $line)) {
                $cyrillic++;
            }
        }
        if ($cyrillic === 0) {
            $fixed = @mb_convert_encoding($text, 'UTF-8', 'Windows-1251');
            if (is_string($fixed) && $fixed !== '' && mb_check_encoding($fixed, 'UTF-8') && preg_match('~\p{Cyrillic}~u', $fixed)) {
                error_log('checkVersion: remote version decoded as windows-1251');
                return explode("\n", $fixed);
            }
        }
        return $lines;
    }

// версия из шапки changelog: «08.12.2026 v2.31.4» -> «2.31.4» (после номера
// может быть текст — предупреждение из шапки релиза, поэтому $ не ставим)
protected function versionHeader(string $text): string
    {
        foreach ($this->versionLines($text) as $line) {
            if (preg_match('~^\s*\d{2}\.\d{2}\.\d{4}\s+v?([0-9]+(?:\.[0-9]+)*)\b~', $line, $m)) {
                return $m[1];
            }
        }
        return '';
    }

// ветка для сравнения с апстримом: detached HEAD не годится для raw-ссылки —
// берём ветку, на которую переключает встроенный апдейт
protected function updateBranch(): string
    {
        // is_dir('/.git') — на сервере .git смонтирован в php-контейнер, но в
        // локальном стенде и на нестандартных сборках его может не быть, а
        // git тогда пишет "fatal: not a git repository" в stderr (в fpm он
        // попадает в лог). Проверка дешевле, чем запуск git впустую.
        $b = is_dir('/.git') ? trim((string) exec('git -C / rev-parse --abbrev-ref HEAD')) : '';
        if ($b !== '' && $b !== 'HEAD') {
            return $b;
        }
        $b = trim((string) @file_get_contents('/update/branch'));
        return $b !== '' ? $b : 'main';
    }

// changelog удалённой ветки (curl с таймаутами: file_get_contents висел на весь
// socket timeout)
protected function remoteVersion(string $branch): string
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => 'https://raw.githubusercontent.com/ndwrd/sbbot/' . rawurlencode($branch) . '/version',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 8,
        ]);
        $r = curl_exec($ch);
        if (!is_string($r)) {
            return '';
        }
        // тело не в UTF-8 (зеркало/прокси перекодировал changelog): пишем в
        // лог, а битые строки отбрасывает versionBlocks()
        if ($r !== '' && !mb_check_encoding($r, 'UTF-8')) {
            error_log('checkVersion: remote version is not valid utf-8 (' . strlen($r) . ' bytes)');
        }
        return $r;
    }

// «08.12.2026 v2.31 ВНИМАНИЕ!!! …» -> ['08.12.2026', 'ВНИМАНИЕ!!! …']:
// хвост шапки это предупреждение о релизе, терять его нельзя
protected function versionHead(string $line): array
    {
        if (!preg_match('~^\s*(\d{2}\.\d{2}\.\d{4})\s+v?[0-9]+(?:\.[0-9]+)*\s*(.*)$~', $line, $m)) {
            return ['', ''];
        }
        return [$m[1], trim($m[2])];
    }

// блоки changelog выше текущей версии: версия, дата, предупреждение из шапки
// и пункты. Раньше отдавались первые 10 строк: один пункт это 200-450
// символов, поэтому текст обрывался посреди версии. found = false значит, что
// своей версии в удалённом файле нет (другая ветка / свой changelog).
protected function versionBlocks(string $remote, string $current): array
    {
        if ($current === '' || $remote === '') {
            return ['found' => false, 'blocks' => []];
        }
        $blocks = [];
        $block  = null;
        foreach ($this->versionLines($remote) as $line) {
            if (!mb_check_encoding($line, 'UTF-8')) {
                error_log('checkVersion: changelog line is not valid utf-8, skipped');
                continue;
            }
            $version = $this->versionHeader($line);
            if ($version !== '') {
                if ($version === $current) {
                    if ($block !== null) {
                        $blocks[] = $block;
                    }
                    return ['found' => true, 'blocks' => $blocks];
                }
                if ($block !== null) {
                    $blocks[] = $block;
                }
                [$date, $notice] = $this->versionHead($line);
                $block = [
                    'version' => $version,
                    'date'    => $date,
                    'notice'  => $notice,
                    'items'   => [],
                ];
                continue;
            }
            if (trim($line) === '') {
                continue;
            }
            // текст до первой шапки (приписка сверху) — своим блоком без номера
            $block ??= ['version' => '', 'date' => '', 'notice' => '', 'items' => []];
            $block['items'][] = trim($line);
        }
        if ($block !== null) {
            $blocks[] = $block;
        }
        return ['found' => false, 'blocks' => $blocks];
    }

// пункт changelog в разметке телеграма: «- » -> «• », ведущая «тема» пункта
// (до первого «: », если она короткая) — жирным. Всё остальное экранируется:
// в changelog бывают «<узел>» и «>= 26.9.8», а с parse_mode HTML такое
// сообщение telegram отклоняет целиком.
protected function versionItemText(string $item): string
    {
        $item = (string) preg_replace('~^[-*•]\s+~u', '• ', trim($item));
        $item = htmlspecialchars($item, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if (preg_match('~^(•\s+)?([^:]{2,60}):\s~u', $item, $m) && stripos($m[2], 'http') === false) {
            $item = $m[1] . '<b>' . $m[2] . ':</b>' . mb_substr($item, mb_strlen($m[1] . $m[2] . ':', 'UTF-8'), null, 'UTF-8');
        }
        return $item;
    }

// одна версия: «<b>v1.6.4</b> · 13.12.2026», предупреждение из шапки, пункты
protected function versionBlockText(array $block): string
    {
        $lines = [];
        if ($block['version'] !== '') {
            $lines[] = '<b>v' . $block['version'] . '</b>' . ($block['date'] !== '' ? ' · ' . $block['date'] : '');
        }
        if ($block['notice'] !== '') {
            $lines[] = '⚠ <i>' . htmlspecialchars($block['notice'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</i>';
        }
        foreach ($block['items'] as $item) {
            $lines[] = $this->versionItemText($item);
        }
        return implode("\n", $lines);
    }

// сводка «все версии новее текущей»: шапка с числом версий, дальше блок на
// версию. Режем на сообщения ТОЛЬКО по границам версий; больше $max
// сообщений не шлём — остаток отдаём строкой «и ещё версий».
protected function versionUpdateMessages(array $blocks, string $current, string $last = ''): array
    {
        // 3000 < 3096: send() не будет резать уже собранные сообщения повторно
        $limit = 3000;
        $max   = 6;
        $first = $blocks[0];
        $top   = $first['version'] !== '' ? $first['version'] : ($last !== '' ? $last : $current);
        $head  = '🆕 v' . $current . ' → v' . $top
            . "\n" . $this->i18n('new versions') . ': ' . count($blocks);
        $chunks = [];
        $buf    = $head;
        $used   = mb_strlen($head, 'UTF-8');
        foreach ($blocks as $k => $block) {
            $part = $this->versionBlockText($block);
            $len  = mb_strlen($part, 'UTF-8');
            $sep  = $buf === '' ? 0 : 2;
            if ($buf !== '' && $used + $sep + $len > $limit) {
                if (count($chunks) + 1 >= $max) {
                    $chunks[] = $buf . "\n\n" . $this->i18n('and more versions') . ': ' . (count($blocks) - $k);
                    return $this->versionChunkLabels($chunks, $current, $top);
                }
                $chunks[] = $buf;
                $buf      = '';
                $used     = 0;
                $sep      = 0;
            }
            $buf  .= str_repeat("\n", $sep) . $part;
            $used += $sep + $len;
        }
        $chunks[] = $buf;
        return $this->versionChunkLabels($chunks, $current, $top);
    }

// продолжения без шапки непонятны (какая версия, сколько ещё) — «N/M»
protected function versionChunkLabels(array $chunks, string $current, string $top): array
    {
        $total = count($chunks);
        if ($total > 1) {
            foreach ($chunks as $i => $chunk) {
                if ($i > 0) {
                    $chunks[$i] = '🆕 v' . $current . ' → v' . $top . ' (' . ($i + 1) . '/' . $total . ")\n" . $chunk;
                }
            }
        }
        return $chunks;
    }

public function checkVersion()
    {
        try {
            require dirname(__DIR__) . '/config.php';
            if (empty($c['admin']) || (!empty($this->time) && (time() - $this->time) <= 3600)) {
                return;
            }
            $this->time = time();
            $current    = $this->versionHeader((string) @file_get_contents('/version'));
            if ($current === '') {
                return;
            }
            $remote = $this->remoteVersion($this->updateBranch());
            $last   = $this->versionHeader($remote);
            $pac    = $this->getPacConf();
            // Удалённый changelog не прочитался — это не значит, что обновления
            // больше нет: метку не трогаем, повторим через час.
            if ($last === '') {
                return;
            }
            // Уведомляем только если удалённая версия СТРОГО новее. Раньше
            // сравнивалось содержимое файла целиком, а «diff» считался как
            // разница числа строк — при локальном changelog'е длиннее
            // удалённого бот присылал обновление сразу после ручного апдейта.
            if (!version_compare($last, $current, '>')) {
                if (!empty($pac['updversion'])) {
                    $this->updatePacConf(function ($c) {
                        unset($c['updversion']);
                        return $c;
                    });
                }
                return;
            }
            // та же версия уже показывалась (в т.ч. до рестарта) — не повторяем
            if (($pac['updversion'] ?? '') === $last) {
                return;
            }
            $parsed   = $this->versionBlocks($remote, $current);
            $messages = $parsed['found'] && !empty($parsed['blocks'])
                ? $this->versionUpdateMessages($parsed['blocks'], $current, $last)
                : [];
            if (empty($messages)) {
                // своей версии в удалённом файле нет (другая ветка / свой changelog)
                $messages = [$this->i18n('new version') . ': ' . $last];
            }
            exec('timeout 20 git -C / fetch 2>/dev/null');
            $sent  = false;
            $lastI = count($messages) - 1;
            foreach ($c['admin'] as $k => $v) {
                foreach ($messages as $i => $text) {
                    // кнопки — только на последнем сообщении
                    $r = $this->send($v, $text, 0, $i === $lastI ? [
                        [
                            [
                                'text'    => $this->i18n('changelog'),
                                'web_app' => ['url' => 'https://raw.githubusercontent.com/ndwrd/sbbot/' . rawurlencode($this->updateBranch()) . '/version'],
                            ],
                            [
                                'text'          => $this->i18n('update bot'),
                                'callback_data' => '/applyupdatebot',
                            ],
                        ],
                    ] : false);
                    if (!empty($r['ok'])) {
                        $sent = true;
                    }
                }
            }
            // метку «показали» ставим только после успешной отправки: иначе
            // одна неудачная отправка глушит уведомление до следующей версии
            if ($sent) {
                $this->updatePacConf(function ($c) use ($last) {
                    $c['updversion'] = $last;
                    return $c;
                });
            }
            if (!empty($pac['autoupdate'])) {
                $this->input['chat'] = $this->input['from'] = $c['admin'][0];
                $this->applyupdatebot();
            }
        } catch (Throwable $e) {
            error_log('checkVersion: ' . $e->getMessage());
        }
    }

public function checkAppDownloadLinks()
    {
        // Раз в сутки резолвим версионные GitHub-ассеты (в apps.json/apps.override.json
        // они помечены полем downloadKey) в текущий актуальный URL — тот же приём, что
        // используют dockerfile'ы для подтяжки latest-релиза ядра (wget +
        // releases/latest + grep по имени ассета), только на стороне бота и с кэшем в
        // /config/apps_cache.json, чтобы страница подписки не дёргала GitHub API на
        // каждый заход пользователя. Если résolve не удался — resolveDownloadLink()
        // в subscription.php просто откатится на статический download из apps.json.
        if (!empty($this->time_apps_cache) && (time() - $this->time_apps_cache) < ($this->time_apps_ttl ?: 86400)) {
            return;
        }
        // Метку времени ставим В КОНЦЕ, по факту результата, а не тут: раньше
        // она выставлялась до запросов, и один недоступный GitHub означал, что
        // следующая попытка будет только через сутки, а страница подписки всё
        // это время отдаёт статический fallback из apps.json.
        $ok      = true;
        $targets = [
            // sing-box for Windows (SFW) — версия зашита в имя ассета, поэтому
            // releases/latest/download/<файл> не работает, приходится смотреть
            // список ассетов и матчить по шаблону имени.
            'singboxWindowsSFW' => [
                'api'     => 'https://api.github.com/repos/SagerNet/sing-box/releases/latest',
                'pattern' => '~^SFW-[\d.]+-x64\.exe$~',
            ],
            // Android-сборка Prizrak Box пока есть только в pre-release
            // тегах (v1.0.21-beta*/-alpha*) — releases/latest её не увидит
            // (это только non-prerelease), поэтому 'list' => true смотрит
            // полный список релизов и берёт самый свежий, prerelease или нет.
            'prizrakBoxAndroid' => [
                'api'     => 'https://api.github.com/repos/legiz-ru/Prizrak-Box/releases',
                'list'    => true,
                'pattern' => '~^prizrak-box-android-arm64-v8a\.apk$~',
            ],
        ];
        $cache = $this->readJsonLocked($this->appsCache) ?: [];
        $context = stream_context_create(['http' => [
            'header'  => "User-Agent: sbbot\r\n",
            'timeout' => 10,
        ]]);
        foreach ($targets as $key => $t) {
            $json    = @file_get_contents($t['api'], false, $context);
            $data    = $json ? json_decode($json, true) : null;
            $release = !empty($t['list']) ? ($data[0] ?? null) : $data;
            $found   = false;
            foreach ($release['assets'] ?? [] as $asset) {
                if (preg_match($t['pattern'], $asset['name'] ?? '')) {
                    $cache[$key] = $asset['browser_download_url'];
                    $found       = true;
                    break;
                }
            }
            $ok = $ok && $found;
        }
        // Успех — следующая проверка через сутки. Неудача — через 10 минут, а
        // не на каждом проходе cron() (он крутится каждые 10 с, и без этого
        // интервала намертво отвалившаяся цель выжирала бы лимит GitHub API —
        // 60 запросов в час без токена).
        $this->time_apps_cache = time();
        $this->time_apps_ttl   = $ok ? 86400 : 600;
        $this->writeJsonLocked($this->appsCache, $cache);
    }

public function getTime(int $seconds)
    {
        $seconds = ($seconds - time()) > 0 ? $seconds - time() : 0;
        $items   = [
            'Y' => [
                'diff' => 1970,
                'sign' => 'y',
            ],
            'm' => [
                'diff' => 1,
                'sign' => 'mon',
            ],
            'd' => [
                'diff' => 1,
                'sign' => 'd',
            ],
            'H' => [
                'diff' => 0,
                'sign' => 'h',
            ],
            'i' => [
                'diff' => 0,
                'sign' => 'min',
            ],
            's' => [
                'diff' => 0,
                'sign' => 's',
            ],
        ];
        $text = '';
        $i    = 0;   // счётчик выведенных единиц: показываем максимум две
        foreach ($items as $k => $v) {
            if (($t = gmdate($k, $seconds) - $v['diff']) > 0) {
                $text .= " $t{$v['sign']}";
                if (!empty($i)) {
                    break;
                }
                $i++;
            }
        }
        return trim($text) ?: '♾';
    }

public function reply()
    {
        if (!empty($_SESSION['reply'][$this->input['reply']])) {
            $this->delete($this->input['chat'], $this->input['reply']);
            $this->delete($this->input['chat'], $this->input['message_id']);
            $callback = $_SESSION['reply'][$this->input['reply']]['callback'];
            $this->input['message_id'] = $this->input['callback_id'] = $_SESSION['reply'][$this->input['reply']]['start_message'];
            $this->{$callback}($this->input['message'], ...$_SESSION['reply'][$this->input['reply']]['args']);
            $this->answer($_SESSION['reply'][$this->input['reply']]['start_message']);
            unset($_SESSION['reply'][$this->input['reply']]);
        }
    }

public function enterPage()
    {
        $r = $this->send(
            $this->input['chat'],
            "@{$this->input['username']} enter limit on page",
            $this->input['message_id'],
            reply: 'enter limit on page',
        );
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message' => $this->input['message_id'],
            'callback'      => 'setPage',
            'args'          => [],
        ];
    }

public function setPage($text) {
        // Применяем сразу: меню настроек рисуется после записи, а лимит хранится
        // в объекте Bot, который перечитывается на каждом апдейте (см. input()).
        $limit = max(1, min(25, (int) $text ?: 10));
        $c = $this->getPacConf();
        $c['limitpage'] = $limit;
        $this->setPacConf($c);
        $this->limit = $limit;
        $this->menu('config');
    }

public function i18n(string $menu): string
    {
        return ($this->i18n[$menu][$this->language] ?? null) ?: $menu;
    }

public function alignColumns(array $columns): string
    {
        $columnLengths = [];
        foreach ($columns as $column) {
            $maxLength = 0;
            foreach ($column as $cell) {
                $len = mb_strlen($cell, 'UTF-8');
                $maxLength = max($maxLength, $len);
            }
            $columnLengths[] = $maxLength;
        }

        $rowCount = count($columns[0]);
        $columnCount = count($columns);

        $result = [];
        for ($row = 0; $row < $rowCount; $row++) {
            $line = '';
            for ($col = 0; $col < $columnCount; $col++) {
                $cell = $columns[$col][$row];
                $padding = str_repeat(' ', $columnLengths[$col] - mb_strlen($cell, 'UTF-8'));
                $line .= $cell . $padding;

                if ($col < $columnCount - 1) {
                    $line .= '  ';
                }
            }
            $result[] = $line;
        }

        return implode("\n", $result);
    }

// Статусы сервисов для главного меню. Каждый — отдельное SSH-подключение в
// контейнер (а warp — ещё и HTTPS-запрос через сам WARP), то есть 4-5
// рукопожатий подряд на каждое открытие меню внутри однопоточного polling():
// отсюда была заметная пауза при возврате в него. Поэтому статусы собирает
// cron() в начале каждого прохода, а меню читает готовый файл.
public function collectMenuStatus()
    {
        // Строка «Telegram proxy» — работает ли прокси хоть для кого-то: Telemt
        // запущен и не отключены одновременно пользователь MTProto («0», user
        // off) и WEB. Тот же флаг нода отдаёт главному (statusReport()), и там
        // по нему показывают и WEB — поэтому здесь не статус одного MTProto.
        $pac = $this->getPacConf();
        return [
            'time'    => time(),
            'singbox' => (bool) $this->ssh('pgrep sing-box', 'sbx'),
            'mtproto' => $this->tgRunning() && (empty($pac['tgUserOff']) || (!empty($pac['tgWeb']) && $this->tgWebHost($pac) !== '')),
            'dnstt'   => !empty($this->getPacConf()['dnsttUsed']) && (bool) $this->ssh('pgrep dnstt-server', 'dnstt'),
        ] + $this->warpMenuStatus();
    }

// Блок «сервис — порт» главного меню. Один на Бота (menu()) и карточку ноды
// (nodeMenu()), чтобы они выглядели одинаково.
public function statusColumns(array $st, array $ports, $dnsttUsed)
    {
        $tg   = $ports['tg'] ?? [];
        $col1 = [
            $this->i18n(!empty($st['singbox']) ? 'on' : 'off') . ' ' . $this->i18n('vless'),
            $this->i18n(!empty($st['mtproto']) ? 'on' : 'off') . ' ' . $this->i18n('telegram proxy'),
            $this->i18n(!empty($st['warp']) ? 'on' : 'off') . ' ' . $this->i18n('warp'),
        ];
        $col2 = [
            $this->i18n('on') . ' 443',
            $this->i18n(!empty($tg['enable']) ? 'on' : 'off') . (!empty($tg['enable']) ? ' ' . $tg['port'] : ' ' . $this->i18n('port unset')),
            '',
        ];
        // Статус dnstt появляется насовсем после первой настройки (dnsttUsed,
        // см. setdnsttDomain()/setdnsttPassword()) — до этого dnstt никак себя
        // не проявляет. Порт у него всегда 53 (сменить нельзя, в отличие от
        // tg), поэтому без ветки «порт не задан» — только on/off.
        if ($dnsttUsed) {
            $col1[] = $this->i18n(!empty($st['dnstt']) ? 'on' : 'off') . ' Dnstt';
            $col2[] = $this->i18n(!empty($ports['dnstt']['enable']) ? 'on' : 'off') . ' 53';
        }
        return $this->alignColumns([$col1, $col2]);
    }

public function checkMenuStatus()
    {
        // Через временный файл и rename: меню читает из другого процесса и не
        // должно увидеть наполовину записанный JSON.
        $tmp = '/config/menu_status.json.tmp';
        if (file_put_contents($tmp, json_encode($this->collectMenuStatus())) !== false) {
            rename($tmp, '/config/menu_status.json');
        }
    }

public function menuStatus()
    {
        $st = json_decode(@file_get_contents('/config/menu_status.json') ?: '', true);
        // Проход cron() длится дольше своих 10 с (SSH к нодам, grpcurl), так
        // что порог с запасом. Свежий файл сам по себе значит, что cron жив.
        if (is_array($st) && time() - ($st['time'] ?? 0) <= 120) {
            return $st + ['cron' => true];
        }
        // cron не работает или только стартует — проверяем вживую, как раньше.
        $this->slowLog('menu: кэш статусов ' . (is_array($st) ? 'устарел на ' . (time() - ($st['time'] ?? 0)) . 's' : 'не читается') . ' — собираю вживую');
        return $this->collectMenuStatus() + ['cron' => (bool) $this->ssh('pgrep -f cron.php', 'service')];
    }

public function menu($type = false, $arg = false, $return = false)
    {
        $conf   = $this->getPacConf();
        $domain = ($conf['domain'] ?? null) ?: $this->ip;
        $hash   = $this->getHashBot();
        $update = '';
        if ($type == false) {
            // наличие обновления берём из того же источника, что и уведомление
            // (checkVersion пишет номер версии в pac) — rev-list HEAD..@{u}
            // показывал устаревшее состояние и молчал на detached HEAD
            $update = (string) ($conf['updversion'] ?? '');
            $branch = $this->updateBranch();
            $backup = array_filter(explode('/', $conf['backup'] ?? ''));
            if (!empty($backup)) {
                if (!empty(strtotime($backup[0])) && !empty(strtotime($backup[1]))) {
                    $backup = "{$backup[0]} start / {$backup[1]} period";
                } else {
                    $backup = "{$conf['backup']} - wrong format";
                }
            }
            $st     = $this->menuStatus();
            $cron   = $this->dontshowcron ? '' : $this->i18n($st['cron'] ? 'on' : 'off') . ' cron';
            // Версия — из /version через botVersion(), а не из VER: VER считался
            // `git describe --tags` и без тега на релиз превращался в
            // «1.6.3-18-gc6329bb» (см. botVersion()).
            $main[] = 'v' . $this->botVersion() . " $branch" . ($update !== '' ? ' (' . $this->i18n('have updates') . ': ' . $update . ')' : '');

            if (!empty($conf['domain'])) {
                $main[] = '';
                if (!empty($conf['domain'])) {
                    $ssl_expiry = $this->expireCert();
                    $certs      = $this->domainsCert() ?: [];

                    $main[] = "<blockquote>";
                    $main[] = "<b>Domains:</b>";
                    $main[] = "General: {$conf['domain']}";
                    if (!empty($conf['naiveSubdomain'])) {
                        $main[] = "Naive: {$conf['naiveSubdomain']}.{$conf['domain']}";
                    }
                    if (!empty($conf['anytlsSubdomain'])) {
                        $main[] = "Anytls: {$conf['anytlsSubdomain']}.{$conf['domain']}";
                    }
                    if ($this->tgWebHost($conf) !== '') {
                        $main[] = "Telegram Proxy: " . $this->tgWebHost($conf);
                    }
                    if (in_array($conf['domain'], $certs)) {
                        $main[] = "SSL: " . date('Y-m-d H:i:s', $ssl_expiry);
                    }
                    $main[] = "</blockquote>";
                }
            }


            $main[] = '<code>';
            $main[] = $this->statusColumns($st, $this->getPorts(), !empty($conf['dnsttUsed']));
            $main[] = '';
            $main[] = $this->alignColumns([
                [
                    $this->i18n($backup ? 'on' : 'off') . ' autobackup',
                    $this->i18n(!empty($conf['reset_monthly']) ? 'on' : 'off') . ' autoreset',
                ],
                [
                    $this->i18n(!empty($conf['autoupdate']) ? 'on' : 'off') . ' autoupdate',
                    $cron,
                ],
            ]);
            $main[] = '</code>';

        }
        $mainButtons = [
            [
                [
                    'text'          => $this->i18n('users'),
                    'callback_data' => "/users",
                ],
                [
                    'text'          => $this->i18n('vless'),
                    'callback_data' => "/singbox",
                ],
            ],
        ];
        $protocols = [
            [
                'text'          => $this->i18n('telegram proxy'),
                'callback_data' => "/mtproto",
            ],
            [
                'text'          => $this->i18n('warp'),
                'callback_data' => "/warpMenu",
            ],
        ];
        // Кнопка появляется насовсем после первой настройки dnstt — см.
        // setdnsttDomain()/setdnsttPassword(); до этого в меню её нет.
        if (!empty($conf['dnsttUsed'])) {
            $protocols[] = [
                'text'          => 'Dnstt',
                'callback_data' => "/dnstt",
            ];
        }
        $mainButtons[] = $protocols;
        $mainButtons[] = [
            [
                'text'          => $this->i18n('nodes'),
                'callback_data' => "/menu nodes",
            ],
        ];
        $mainButtons[] = [
            [
                'text'          => $this->i18n('config'),
                'callback_data' => "/menu config",
            ],
        ];
        $menu   = [
            'main' => [
                // $main собирается только без $type — для подменю (config,
                // nodes, ...) его нет, а этот массив строится всегда.
                'text' => implode("\n", ($main ?? null) ?: []),
                'data' => array_merge(
                    $mainButtons
                )
            ],
            'config'       => $type == 'config'  ? $this->configMenu()                     : false,
            'lang'         => $type == 'lang'    ? $this->menuLang()                       : false,
            'domains'      => $type == 'domains' ? $this->domainsMenu()                    : false,
            'nodes'        => $type == 'nodes'   ? $this->nodesMenu()                      : false,
        ];

        $text = $menu[$type ?: 'main' ]['text'];
        $data = $menu[$type ?: 'main' ]['data'];

        if (empty($type) && $update !== '') {
            array_unshift($data, [
                [
                    'text'    => $this->i18n('changelog'),
                    'web_app' => ['url' => 'https://raw.githubusercontent.com/ndwrd/sbbot/' . rawurlencode($branch) . '/version'],
                ],
                [
                    'text'          => $this->i18n('update bot'),
                    'callback_data' => "/applyupdatebot",
                ],
            ]);
        }

        if ($return) {
            return [$text, $data];
        }

        if (!empty($this->input['callback_id'])) {
            $this->update(
                $this->input['chat'],
                $this->input['message_id'],
                $text,
                $data ?: false,
            );
        } else {
            $this->send(
                $this->input['chat'],
                $text,
                $this->input['message_id'],
                $data ?: false,
            );
        }
    }

public function dockerApi($url, $method = 'GET', $data = [])
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST    => $method,
            CURLOPT_POSTFIELDS       => !empty($data) ? json_encode($data) : null,
            CURLOPT_URL              => "http://localhost$url",
            CURLOPT_RETURNTRANSFER   => true,
            CURLOPT_UNIX_SOCKET_PATH => '/var/run/docker.sock',
            // Сокет локальный, но без таймаута зависший dockerd остановил бы и
            // опрос Telegram: containerState() зовётся на каждую отрисовку меню.
            // Действиям (стоп, старт, перезапуск) даём больше — docker ждёт,
            // пока контейнер действительно остановится.
            CURLOPT_CONNECTTIMEOUT   => 2,
            CURLOPT_TIMEOUT          => $method === 'GET' ? 5 : 30,
        ]);
        $r = json_decode(curl_exec($ch), true);
        // curl_close() в PHP 8.5 deprecated (и с 8.0 ничего не делает):
        // CurlHandle освобождается сборщиком мусора.
        return $r;
    }

public function containerId($service)
    {
        $r = $this->dockerApi('/containers/json?all=1');
        foreach ($r ?: [] as $v) {
            if (($v['Labels']['com.docker.compose.service'] ?? '') == $service) {
                return $v['Id'];
            }
        }
        return null;
    }

// Состояние контейнера: ['running' => bool, 'health' => 'healthy'|'unhealthy'|
// 'starting'|null]. Заменяет "pgrep по SSH" там, где в контейнере нет sshd
// (tg на distroless-образе Telemt) — а заодно честнее: healthcheck спрашивает
// сам прокси через его API, то есть проверяет работу, а не наличие процесса.
public function containerState($service)
    {
        $r = $this->dockerApi('/containers/json?all=1');
        foreach ($r ?: [] as $v) {
            if (($v['Labels']['com.docker.compose.service'] ?? '') == $service) {
                // "running (healthy)" — Status приходит строкой, Health отдельного
                // поля в списке нет, поэтому разбираем из неё.
                preg_match('~\((healthy|unhealthy|health: starting)\)~', $v['Status'] ?? '', $m);
                return [
                    'running' => ($v['State'] ?? '') === 'running',
                    'health'  => isset($m[1]) ? str_replace('health: ', '', $m[1]) : null,
                ];
            }
        }
        return ['running' => false, 'health' => null];
    }

// SIGHUP и подобное: контейнеру с чужим образом иначе не скажешь перечитать
// конфиг. Без сигнала пришлось бы перезапускать контейнер и рвать соединения.
public function signalContainer($service, $signal)
    {
        $id = $this->containerId($service);
        if (empty($id)) {
            return false;
        }
        $this->dockerApi("/containers/$id/kill?signal=$signal", 'POST');
        return true;
    }

// Логи контейнера. Нужны там, где сервис пишет в stdout, а не в файл в /logs
// (Telemt). Docker отдаёт поток кадрами по 8 байт заголовка на каждый —
// снимаем их, иначе в тексте будет мусор.
public function containerLogs($service, $tail = 200)
    {
        $id = $this->containerId($service);
        if (empty($id)) {
            return '';
        }
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL              => "http://localhost/containers/$id/logs?stdout=1&stderr=1&tail=" . (int) $tail,
            CURLOPT_RETURNTRANSFER   => true,
            CURLOPT_UNIX_SOCKET_PATH => '/var/run/docker.sock',
            CURLOPT_CONNECTTIMEOUT   => 2,
            CURLOPT_TIMEOUT          => 10,
        ]);
        $raw = (string) curl_exec($ch);
        // curl_close() в PHP 8.5 deprecated (и с 8.0 ничего не делает):
        // CurlHandle освобождается сборщиком мусора.
        $out = '';
        $i   = 0;
        while ($i + 8 <= strlen($raw)) {
            $len = unpack('N', substr($raw, $i + 4, 4))[1];
            $out .= substr($raw, $i + 8, $len);
            $i   += 8 + $len;
        }
        return $out ?: $raw;
    }

public function restartContainer($service)
    {
        $r = $this->dockerApi('/containers/json?all=1');
        foreach ($r as $v) {
            if (($v['Labels']['com.docker.compose.service'] ?? '') == $service) {
                $this->dockerApi("/containers/{$v['Id']}/restart", 'POST');
                break;
            }
        }
    }

public function cleanDocker()
    {
        $r = $this->dockerApi('/images/json');
        foreach ($r as $v) {
            if (!empty($v['RepoTags'])) {
                foreach ($v['RepoTags'] as $j) {
                    if (preg_match('~^ghcr\.io/ndwrd/sbbot/~', $j)) {
                        $i[] = $v['Id'];
                        break;
                    }
                }
            }
        }
        $r = $this->dockerApi('/containers/json?all=1');
        foreach ($r as $v) {
            if (preg_match('~^ghcr\.io/ndwrd/sbbot/~', $v['Image'])) {
                $c[] = $v['ImageID'];
            }
        }
        if (!empty($d = array_diff($i, $c))) {
            foreach ($d as $v) {
                $this->dockerApi("/images/$v", 'DELETE');
            }
        }
        $this->dockerApi('/images/prune', 'POST', ['dangling' => true]);
        $this->dockerApi('/build/prune', 'POST');
    }

public function getBytes($bytes)
    {
        $t = [
            'B',
            'KB',
            'MB',
            'GB',
            'TB',
        ];
        foreach ($t as $k => $v) {
            if ($k == 0) {
                continue;
            }
            if ($bytes / (1024 ** $k) < 1) {
                return round($bytes / (1024 ** ($k - 1)), 2) . " {$t[$k - 1]}";
            }
        }
    }

public function getMB($bytes)
    {
        return round(($bytes ?: 0) / (1024 ** 2), 2) . ' MB';
    }

public function getHostStats()
    {
        // Как в 3x-ui/2s-ui: CPU/MEM/DISK хоста, а не контейнера. На обычном (без
        // lxcfs) docker-хосте /proc/stat и /proc/meminfo внутри контейнера — это
        // /proc самого хоста целиком, не cgroup-урезанный вид, так что два сэмпла
        // с паузой достаточно для CPU%. Диск смотрим через /app — это bind-mount
        // с хоста (docker-compose.yml), поэтому df тут отдаёт реальный раздел
        // хоста, а не overlay-fs контейнера.
        $sample = function () {
            $stat = @file_get_contents('/proc/stat');
            if ($stat === false) {
                return [];
            }
            $parts = array_map('intval', preg_split('~\s+~', trim(strtok($stat, "\n"))));
            array_shift($parts);
            return $parts;
        };
        $a = $sample();
        usleep(200000);
        $b = $sample();
        $totalDelta = array_sum($b) - array_sum($a);
        $idleDelta  = (($b[3] ?? 0) + ($b[4] ?? 0)) - (($a[3] ?? 0) + ($a[4] ?? 0));
        $cpu        = $totalDelta > 0 ? round((1 - $idleDelta / $totalDelta) * 100, 1) : 0;

        $mem = [];
        foreach (explode("\n", (string) @file_get_contents('/proc/meminfo')) as $line) {
            if (preg_match('~^(\w+):\s+(\d+)~', $line, $m)) {
                $mem[$m[1]] = (int) $m[2];
            }
        }
        $memTotalKb   = $mem['MemTotal'] ?? 0;
        $memAvailable = $mem['MemAvailable'] ?? ($mem['MemFree'] ?? 0);
        $memPercent   = $memTotalKb > 0 ? round((1 - $memAvailable / $memTotalKb) * 100, 1) : 0;
        // meminfo отдаёт kB; в меню показываем байты через sizePair.
        $memTotal = $memTotalKb * 1024;
        $memUsed  = max(0, $memTotalKb - $memAvailable) * 1024;

        $diskTotal   = @disk_total_space('/app') ?: 0;
        $diskFree    = @disk_free_space('/app') ?: 0;
        $diskPercent = $diskTotal > 0 ? round((1 - $diskFree / $diskTotal) * 100, 1) : 0;

        $loadRaw = trim((string) @file_get_contents('/proc/loadavg'));
        $load    = $loadRaw !== '' ? (float) str_replace(',', '.', explode(' ', $loadRaw)[0]) : 0;

        return [
            'cpu'       => $cpu,
            'mem'       => $memPercent,
            'disk'      => $diskPercent,
            'memUsed'   => $memUsed,
            'memTotal'  => $memTotal,
            'diskUsed'  => max(0, $diskTotal - $diskFree),
            'diskFree'  => $diskFree,
            'diskTotal' => $diskTotal,
            'load'      => $load,
        ];
    }

// Пара «занято/всего» в одной единице: единицу задаёт total, иначе 0.8/1.0GB
// превращалось бы в 819.2MB/1GB.
public function sizePair(float $used, float $total): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i     = 0;
        while ($total >= 1024 && $i < count($units) - 1) {
            $used  /= 1024;
            $total /= 1024;
            $i++;
        }
        $format = fn($v) => $i > 1 ? number_format($v, 1, '.', '') : (string) (int) round($v);
        return $format($used) . '/' . $format($total) . $units[$i];
    }

// Иконка по порогам меню: 🟢 < 65%, 🟡 65–90%, 🔴 > 90%. Сравниваем тот же
// целый процент, который печатается в блоке, иначе «90» мог бы стать красным
// из-за десятых.
public function metricIcon(float $percent): string
    {
        $p = (int) round($percent);
        if ($p > 90) {
            return $this->i18n('off');
        }
        return $p >= 65 ? $this->i18n('warn') : $this->i18n('on');
    }

// Блок метрик хоста для карточек Sing-box/ноды. Значения приходят из
// getHostStats(); в главном меню блок не показывается.
public function metricsBlock(array $host): string
    {
        if (empty($host['memTotal']) && empty($host['diskTotal'])) {
            return '';
        }
        $pct  = fn($v) => (int) round((float) $v) . '%';
        $text = $this->alignColumns([
            [
                $this->metricIcon((float) ($host['cpu'] ?? 0)) . ' ' . $this->i18n('CPU'),
                $this->metricIcon((float) ($host['mem'] ?? 0)) . ' ' . $this->i18n('MEM'),
                $this->metricIcon((float) ($host['disk'] ?? 0)) . ' ' . $this->i18n('DISK'),
            ],
            [
                $pct($host['cpu'] ?? 0),
                $pct($host['mem'] ?? 0),
                $pct($host['disk'] ?? 0),
            ],
            [
                $this->i18n('load') . ' ' . ($host['load'] ?? 0),
                $this->sizePair((float) ($host['memUsed'] ?? 0), (float) ($host['memTotal'] ?? 0)),
                $this->sizePair((float) ($host['diskUsed'] ?? 0), (float) ($host['diskTotal'] ?? 0)),
            ],
        ]);
        // хвостовые пробелы выравнивания в <code> не нужны
        return implode("\n", array_map('rtrim', explode("\n", $text)));
    }

// Строка System в Stats: блок с порогами или прежняя одна строка, если данных
// о памяти/диске нет (например, нода ещё на версии без memTotal/diskTotal).
public function hostMetricsText(array $host): string
    {
        $block = $this->metricsBlock($host);
        if ($block !== '') {
            return '<code>' . $block . '</code>';
        }
        return 'CPU ' . ($host['cpu'] ?? 0) . '% · MEM ' . ($host['mem'] ?? 0) . '% · DISK ' . ($host['disk'] ?? 0) . '%';
    }

public function formatUptime($seconds)
    {
        $seconds = (int) $seconds;
        $d = intdiv($seconds, 86400);
        $h = intdiv($seconds % 86400, 3600);
        $m = intdiv($seconds % 3600, 60);
        return "{$d}D {$h}H {$m}M";
    }

public function getHashBot($notset = false)
    {
        $p = $this->getPacConf();
        if (!empty($p['hashbot'])) {
            return $p['hashbot'];
        }
        $p['hashbot'] = substr(hash('sha256', $this->key), 0, 8);
        if (empty($notset)) {
            $this->setPacConf($p);
        }
        return $p['hashbot'];
    }

public function debug()
    {
        $file = dirname(__DIR__) . '/config.php';
        require $file;
        $c['debug'] = !$c['debug'];
        file_put_contents($file, "<?php\n\n\$c = " . var_export($c, true) . ";\n");
        $this->menu('config');
    }

public function autoupdate()
    {
        $p = $this->getPacConf();
        $p['autoupdate'] = !($p['autoupdate'] ?? false);
        $this->setPacConf($p);
        $this->menu('config');
    }

public function ssh($cmd, $service = 'service', $wait = true, $log = '/dev/null', $host = null)
    {
        // $host — контейнер-таргет живёт не в нашей docker-network, а на удалённой
        // ноде: прямого коннекта к hostname контейнера там нет, поэтому вместо
        // ssh2_connect($service) идём на host ноды (тот же ключ, что и везде —
        // main-провижининг ставит его в authorized_keys ноды один раз). Если
        // $service задан — просим её docker поднять команду в нужном контейнере;
        // $service = null — команда идёт прямо на хост ноды (restart/ports/
        // certbot — то, что живёт вне контейнеров, как /update/pipe или
        // docker-compose.override.yml).
        $target = $host ?: $service;
        if ($host && $service) {
            // `docker exec` требует настоящее имя контейнера, а не имя
            // сервиса из compose. Раньше container_name был "app-${VER}"/"core-${VER}"/…
            // (container_name: в docker-compose.yml), и `docker exec php ...`
            // тихо падал ("No such container") — ошибка уходит в stderr,
            // который здесь не читается, так что nodeConsole() просто получал
            // '' и это выглядело как "нода недоступна", а не как явная ошибка.
            // Сейчас container_name совпадает с сервисом, но `docker compose exec`
            // всё равно правильнее: он резолвит по compose-файлу, а не по
            // фиксированному имени.
            $cmd = 'cd ~/sbbot && docker compose exec -T ' . escapeshellarg($service) . ' sh -c ' . escapeshellarg($cmd);
        }
        // Нода по интернету — системным клиентом OpenSSH (sshRemote()), свои
        // контейнеры по сети Docker — через ext-ssh2, как раньше.
        if ($host) {
            return $this->sshRemote($host, $cmd, $wait, $log);
        }
        // Инициализируем ДО try: внутри $data присваивается только после
        // успешного подключения, а функция всегда возвращает его в конце. Любой
        // бросок раньше (хост недоступен, ключ не подошёл) оставлял переменную
        // необъявленной — то есть на каждой неудачной попытке достучаться до
        // ноды в лог падал ещё и warning.
        $data = '';
        // Отметки этапов — для /logs/slow (slowSsh()).
        $marks = ['start' => microtime(true)];
        try {
            // ssh2_connect() не берёт таймаут и может зависнуть надолго, если
            // порт фильтруется, а не сразу отвечает отказом. Сюда теперь
            // приходят только свои контейнеры (коннект по сети Docker
            // мгновенный, ноды — в sshRemote()), так что проба — дешёвая
            // страховка: быстро отвалиться, если контейнер не поднят.
            $probe = @fsockopen($target, 22, $errno, $errstr, 5);
            if (empty($probe)) {
                throw new Exception("no connection to $target: $errstr ($errno)");
            }
            fclose($probe);
            $marks['probe'] = microtime(true);

            $c = ssh2_connect($target, 22);
            if (empty($c)) {
                throw new Exception("no connection to $target: \n$cmd\n" . var_export($c, true));
            }
            $marks['connect'] = microtime(true);
            $a = ssh2_auth_pubkey_file($c, 'root', '/ssh/key.pub', '/ssh/key');
            if (empty($a)) {
                throw new Exception("auth fail: \n$cmd\n" . var_export($a, true));
            }
            $marks['auth'] = microtime(true);

            if (!$wait) {
                $cmd = "nohup sh -c \"$cmd 2>&1 | tee -a $log >&3\" 3>/proc/1/fd/1 </dev/null &";
            }

            $s = ssh2_exec($c, $cmd);
            if (empty($s)) {
                throw new Exception("exec fail: \n$cmd\n" . var_export($s, true));
            }

            $data = "";
            if ($wait) {
                stream_set_blocking($s, true);
                // Тот же класс риска на чтение — команда на удалённом конце
                // может никогда не закрыть вывод (зависший процесс и т.п.),
                // и fread() будет ждать вечно без этого таймаута.
                stream_set_timeout($s, 20);
                while ($buf = fread($s, 4096)) {
                    $data .= $buf;
                    if (!empty(stream_get_meta_data($s)['timed_out'])) {
                        break;
                    }
                }
            } else {
                stream_set_blocking($s, false);
                usleep(100000);
            }

            $marks['exec'] = microtime(true);
            fclose($s);
            ssh2_disconnect($c);
        } catch (Exception | Error $e) {
            if (!empty($GLOBALS['debug'])) {
                $this->send($this->input['chat'], $e->getMessage(), $this->input['message_id']);
            }
        }
        $this->slowSsh($target, $cmd, $marks);
        return $data;
    }

// Журнал медленных мест — /logs/slow: апдейты Telegram, SSH, запросы к API,
// проходы cron. Пишется только то, что превысило порог, так что в обычной
// работе файл почти пустой. Нужен, чтобы по жалобе «долго не отвечает» было
// видно, где именно ждали.
public function slowLog($line)
    {
        @file_put_contents('/logs/slow', date('Y-m-d H:i:s') . " $line\n", FILE_APPEND);
    }

// SSH к ноде — системным клиентом OpenSSH, а не ext-ssh2. У ssh2_connect()
// нет таймаута на рукопожатие: libssh2 ждёт приветствия сервера сколько
// угодно, и сигнал (pcntl_alarm) его не прерывает — проверено на libssh2
// 1.11.1. Нода, чей sshd принял TCP и не ответил, однажды так держала
// однопоточный polling() 7 минут. У OpenSSH ConnectTimeout ограничивает и
// подключение, и приветствие с обменом ключами, а ServerAlive* ловят
// соединение, умершее посреди команды. Ключ хоста не проверяем — как и
// ext-ssh2 раньше.
//
// Сорвавшееся рукопожатие повторяем один раз через секунду: sshd под
// подборщиками паролей (MaxStartups) случайно сбрасывает новые подключения,
// и второе обычно проходит. Команда к этому моменту не запускалась, так что
// дважды она не выполнится. Недоступный хост (порт не отвечает), отказ по
// ключу и обрыв уже начатой команды не повторяем.
//
// $sshBusy[хост] — последняя попытка сорвалась на рукопожатии: сервер
// доступен, но sshd бота не пустил. Ноды с этим показываются 🟡, а не 🔴 —
// SSH лишь канал управления, VPN у клиентов от него не зависит.
public $sshBusy = [];

public function sshRemote($host, $cmd, $wait, $log)
    {
        $port = $this->nodeSshPort($host);
        if (!$wait) {
            // Фоновый запуск: вывод — в $log на ноде. stdout/stderr самой
            // обёртки закрываем, иначе ssh ждал бы конца фонового процесса
            // (ext-ssh2 просто закрывал канал через 0,1 с).
            $cmd = "nohup sh -c \"$cmd 2>&1 | tee -a $log >&3\" 3>/proc/1/fd/1 </dev/null >/dev/null 2>&1 &";
        }
        $start = microtime(true);
        for ($attempt = 1; ; $attempt++) {
            [$out, $err, $code] = $this->sshExec($host, $port, $cmd);
            // «Permanently added … to the list of known hosts» ssh пишет, только
            // когда принял ключ хоста, — рукопожатие прошло, команда могла
            // запуститься, повторять нельзя. В журнал эта строка не нужна.
            $passed      = str_contains($err, 'Permanently added');
            $err         = trim(preg_replace('~^Warning: Permanently added .*$\R?~m', '', $err));
            $unreachable = (bool) preg_match('~connect to host .*: (Connection timed out|Connection refused|No route to host|Network is unreachable)~', $err);
            $handshake   = $code === 255 && $out === '' && !$passed && !$unreachable && !str_contains($err, 'client_loop')
                && preg_match('~banner exchange|kex_exchange_identification|port \d+ timed out|Connection closed by \S+ port \d+|Connection reset by~', $err);
            if (!$handshake || $attempt > 1) {
                break;
            }
            sleep(1);
        }
        $took                  = microtime(true) - $start;
        $this->sshBusy[$host] = (bool) $handshake;
        // Недоступный хост не пишем: это и так видно как офлайн, а cron
        // спрашивает такую ноду каждые 30 с.
        if (!$unreachable && ($attempt > 1 || $took >= 2)) {
            $last = $code !== 0 && $err !== '' ? ' [' . substr(strrchr("\n$err", "\n"), 1) . ']' : '';
            $this->slowLog(sprintf(
                'ssh %s:%d %.1fs%s%s %s',
                $host,
                $port,
                $took,
                $attempt > 1 ? ($passed ? ', повтор помог' : ', повтор не помог') : '',
                $last,
                $this->maskCmd($cmd)
            ));
        }
        if ($code !== 0 && $err !== '' && !empty($GLOBALS['debug'])) {
            $this->send($this->input['chat'], "ssh $host:$port: $err", $this->input['message_id']);
        }
        return $out;
    }

// Один запуск ssh: [stdout, stderr, код выхода]. Читаем, пока ssh не закроет
// вывод; 20 с тишины обрываем — как fread-таймаут у ext-ssh2: команда на ноде
// может так и не закрыть вывод.
public function sshExec($host, $port, $cmd)
    {
        $args = [
            'ssh', '-n', '-p', (string) $port, '-i', '/ssh/key',
            '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes',
            '-o', 'ConnectTimeout=10',
            '-o', 'ServerAliveInterval=5', '-o', 'ServerAliveCountMax=3',
            '-o', 'StrictHostKeyChecking=no', '-o', 'UserKnownHostsFile=/dev/null',
            // INFO, а не ERROR: на ERROR ssh молчит о сбросе подключения
            // («Connection closed by … port …») и отличить его от команды,
            // вышедшей с кодом 255 (PHP так выходит при фатальной ошибке),
            // было бы нечем. Проверено на OpenSSH 10.0.
            '-o', 'LogLevel=INFO',
            "root@$host", $cmd,
        ];
        $p = proc_open($args, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) {
            return ['', 'proc_open failed', -1];
        }
        $out  = [1 => '', 2 => ''];
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        foreach ($open as $s) {
            stream_set_blocking($s, false);
        }
        $heard = microtime(true);
        while ($open) {
            $read  = array_values($open);
            $write = $except = null;
            if (@stream_select($read, $write, $except, 1) === false) {
                break;
            }
            foreach ($open as $k => $s) {
                $chunk = fread($s, 8192);
                if ($chunk !== false && $chunk !== '') {
                    $out[$k] .= $chunk;
                    $heard    = microtime(true);
                }
                if (feof($s)) {
                    fclose($s);
                    unset($open[$k]);
                }
            }
            if ($open && microtime(true) - $heard > 20) {
                proc_terminate($p);
                $out[2] .= "\nsbbot: 20 s without output, ssh terminated";
                break;
            }
        }
        foreach ($open as $s) {
            fclose($s);
        }
        return [$out[1], $out[2], proc_close($p)];
    }

// Длинные токены в команде (ключи, секреты в аргументах console.php) — под
// маску: журнал уходит в чат.
public function maskCmd($cmd)
    {
        return mb_substr(preg_replace(['~[A-Za-z0-9+/=_-]{16,}~', '~\s+~'], ['…', ' '], $cmd), 0, 90);
    }

// SSH к своему контейнеру дольше 2 с — по этапам: проба порта, рукопожатие,
// ключ, команда. Хост, где проба не прошла, не пишем: контейнер не поднят,
// это видно и так.
public function slowSsh($target, $cmd, array $marks)
    {
        $total = microtime(true) - $marks['start'];
        if ($total < 2 || !isset($marks['probe'])) {
            return;
        }
        $parts = [];
        $prev  = $marks['start'];
        foreach (array_slice($marks, 1, null, true) as $stage => $at) {
            $parts[] = sprintf('%s %.1f', $stage, $at - $prev);
            $prev    = $at;
        }
        if (!isset($marks['exec'])) {
            $parts[] = 'не завершилось';
        }
        $this->slowLog(sprintf('ssh %s %.1fs [%s] %s', $target, $total, implode(', ', $parts), $this->maskCmd($cmd)));
    }

// Апдейт обрабатывался дольше 2 с или пришёл позже 5 с после отправки.
// Опоздание видно только у сообщений (у них есть date): в нажатии кнопки
// времени нажатия нет. Текст сообщения пишем, только если это команда — в
// ответах на запросы бота бывают ключи.
public function slowUpdate(array $v, $started)
    {
        $took  = microtime(true) - $started;
        $sent  = $v['message']['date'] ?? null;
        $delay = $sent ? $started - $sent : 0;
        if ($took < 2 && $delay < 5) {
            return;
        }
        $text = $v['message']['text'] ?? null;
        $what = $v['callback_query']['data']
            ?? ($text !== null ? (str_starts_with($text, '/') ? $text : 'message') : implode(',', array_diff(array_keys($v), ['update_id'])));
        $this->slowLog(sprintf(
            'update %s: обработка %.1fs%s',
            mb_substr(preg_replace('~\s+~', ' ', (string) $what), 0, 40),
            $took,
            $sent ? sprintf(', пришло через %.0fs после отправки', $delay) : ''
        ));
    }

// offset для старта поллинга = последний update_id + 1. Бэклог, нажатый пока
// бот лежал, не проигрывается: каждое нажатие может дёргать docker exec или
// пересоздание контейнера, и новые апдейты ждали бы в очереди. Пустая очередь
// или недоступный API → -1: отдаём всё новое, что придёт.
protected function pollStartOffset()
    {
        $r    = $this->request('getUpdates', ['offset' => -1, 'limit' => 1, 'timeout' => 0]);
        $last = 0;
        foreach ((array) ($r['result'] ?? []) as $v) {
            $last = max($last, (int) ($v['update_id'] ?? 0));
        }
        return $last > 0 ? $last + 1 : -1;
    }

public function polling()
    {
        // Процесс поллинга считается живым сразу: healthcheck php смотрит на
        // /start. Иначе при недоступном API (нет сети/DNS до Telegram) файла
        // нет никогда, php навсегда unhealthy, и зависящий от него ng не
        // поднимается вообще.
        file_put_contents('/start', 1);
        $offset  = $this->pollStartOffset();
        $delay   = 0;
        $lastErr = '';
        while (true) {
            if ($delay > 0) {
                sleep($delay);
            }
            $r = $this->request('getUpdates', [
                'offset'  => $offset,
                'limit'   => 3,
                'timeout' => 5,
            ]);
            $received = microtime(true);
            if ($r === null) {
                // сеть/таймаут: не долбим API каждые 3 секунды
                $delay = min(30, max(3, $delay * 2));
                continue;
            }
            $err = (string) ($r['description'] ?? '');
            if ($err !== '') {
                $delay = 3;
                // 409 = висит вебхук или getUpdates уже держит другой процесс
                // (второй поллер). Снимаем вебхук сами — иначе бот молча спит
                // в этом цикле вечно.
                if (stripos($err, 'Conflict') !== false || stripos($err, 'terminated by other getUpdates') !== false) {
                    $this->request('deleteWebhook', []);
                    $delay = 1;
                } elseif (stripos($err, 'Unauthorized') !== false || stripos($err, 'Not Found') !== false) {
                    // неверный/отозванный токен: частые запросы бессмысленны,
                    // только шум в логах
                    $delay = 60;
                }
                if ($lastErr !== $err) {
                    $lastErr = $err;
                    error_log('getUpdates: ' . $err);
                }
                continue;
            }
            $lastErr = '';
            $delay   = 0;
            file_put_contents('/start', 1);
            if (!empty($r['result'])) {
                foreach ($r['result'] as $v) {
                    try {
                        // Граница единицы работы для кэша getPacConf(): один
                        // апдейт от Telegram = один согласованный снимок
                        // конфига. Между апдейтами сбрасываем, иначе не
                        // увидели бы записей cron() (он в другом контейнере), а
                        // процесс живёт сутками.
                        $this->resetPacCache();
                        $this->input($v);
                    } catch (Throwable $e) {
                        error_log($e);
                    } finally {
                        session_write_close();
                    }
                    $this->slowUpdate($v, $received);
                    $received = microtime(true);
                    $offset = max($offset, $v['update_id']);
                }
                $offset++;
            } else {
                sleep(1);
            }
        }
    }
}
