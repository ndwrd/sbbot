<?php

trait BotTelegramTrait
{
public function sendQr($name, $code, $title = false)
    {
        // Белый список символов, а не замена пробелов и скобок: $name — это в
        // том числе label ноды (см. qrMtproto()), то есть админский ввод, и он
        // подставлялся в имя файла, которое дальше уходило в exec() вообще без
        // кавычек. Слэш в label'е уводил запись в чужой каталог, точка с
        // запятой дописывала команду.
        $qr      = preg_replace('~[^\w.-]+~u', '_', $name);
        $qr_file = dirname(__DIR__) . "/qr/$qr.png";
        // escapeshellarg на обоих аргументах. Особенно на $code: это
        // vless-ссылка, а linkVless() подставляет в неё username как есть
        // (#{$username} во фрагменте) — одна апострофа в имени пользователя
        // закрывала '$code' и превращала остаток имени в команду. Контейнер
        // php работает от root, так что цена ошибки тут максимальная.
        exec('qrencode -t png -o ' . escapeshellarg($qr_file) . ' ' . escapeshellarg($code));
        $r = $this->sendPhoto(
            $this->input['chat'],
            curl_file_create($qr_file),
            $title ?: $name
        );
        unlink($qr_file);
    }

public function qrVless($i, $s = false)
    {
        $link = $this->linkVless($i, $s);
        $this->sendQr('vless', $link, "<code>$link</code>");
    }

// QR Бота и нод — только тех, где прокси сейчас работает.
public function qrMtproto()
    {
        $sent = false;
        if ($this->tgStatus() == 'on') {
            $link = $this->linkMtproto();
            $this->sendQr('mtproto', $link, "<code>$link</code>");
            $sent = true;
        }
        // Один QR = одна ссылка, поэтому у каждой ноды свой QR отдельным
        // сообщением, а не общий на всё сразу.
        foreach ($this->getNodes() as $id => $node) {
            $nodeLink = $this->nodeLinkMtproto($id);
            if (!empty($nodeLink) && $this->nodeTgOn($id)) {
                $sent = true;
                $this->sendQr("mtproto {$node['label']}", $nodeLink, "{$node['label']}: <code>$nodeLink</code>");
            }
        }
        if (!$sent) {
            $this->answer($this->input['callback_id'], 'MTProto: off', true);
        }
    }

public function upload($name, $code, $chat = false)
    {
        $path = "/logs/$name";
        file_put_contents($path, $code);
        $r = $this->sendFile(
            $chat ?: $this->input['chat'],
            curl_file_create($path),
        );
        unlink($path);
        return $r;
    }

public function request($method, $data, $json_header = 0)
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $this->api . $method,
            CURLOPT_CUSTOMREQUEST  => 'POST',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $json_header ? [
                'Content-Type: application/json'
            ] : [],
            CURLOPT_POSTFIELDS     => $data,
            // Без этого curl ждёт ответ бесконечно (таймаут по умолчанию — 0).
            // 'timeout' => 5 в самих $data — это долгий поллинг на стороне
            // Telegram API, а не таймаут TCP-сокета: если соединение зависнет
            // на транспорте (например, протухший IPv6-путь), curl_exec() не
            // вернётся никогда, и весь polling()-цикл замирает насмерть.
            // Фаза соединения (DNS, TCP, TLS) в норме — доли секунды, так что
            // 5 с хватает с запасом, а на мёртвом маршруте бот встанет вдвое
            // меньше. Общий предел оставляем 20 с: через ту же функцию уходят
            // файлы (бэкап, логи, QR), и на медленном канале отправка дольше.
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 20,
        ]);
        $started = microtime(true);
        $res     = curl_exec($ch);
        $took    = microtime(true) - $started;
        // Сбой транспорта (таймаут, обрыв) — в /logs/slow. curl_exec() при нём
        // возвращает false; прежняя проверка ждала null и is_array-ответ в
        // строке, так что такие сбои не записывались никуда. getUpdates
        // медленный по природе — долгий опрос до 5 с.
        if ($res === false) {
            $this->slowLog(sprintf('telegram %s: сбой через %.1fs — %s', $method, $took, curl_error($ch)));
            return null;
        }
        if ($took > ($method === 'getUpdates' ? 10 : 3)) {
            $this->slowLog(sprintf('telegram %s: %.1fs', $method, $took));
        }
        return json_decode($res, true);
    }

public function setcommands()
    {
        $data = [
            'commands' => [
                [
                    'command'     => 'menu',
                    'description' => '...',
                ],
                [
                    'command'     => 'id',
                    'description' => 'your id telegram',
                ],
            ]
        ];
        $this->request('setMyCommands', json_encode($data), 1);
    }

public function send($chat, $text, ?int $to = 0, $button = false, $reply = false, $mode = 'HTML', $disable_notification = false)
    {
        if (is_null($text)) {
            $text = '';
        }
        if ($button) {
            $extra = ['inline_keyboard' => $button];
        }
        if (false !== $reply) {
            $extra = [
                'force_reply'             => true,
                'input_field_placeholder' => $reply,
                'selective'               => true,
            ];
        }
        $length = 3096;
        if (mb_strlen($text, 'utf-8') > $length) {
            $tails = $this->splitText($text, $length);
            foreach ($tails as $k => $v) {
                $data = [
                    'chat_id'                  => $chat,
                    'text'                     => "$v\n",
                    'parse_mode'               => $mode,
                    'disable_notification'     => $disable_notification,
                    'reply_to_message_id'      => 0 == $k && $to > 0 ? $to : false,
                ];
                if ($k == array_key_last($tails)) {
                    if ($extra) {
                        $data['reply_markup'] = json_encode($extra);
                    }
                }
                $r = $this->request('sendMessage', $data);
            }
        } else {
            $data = [
                'chat_id'                  => $chat,
                'text'                     => $text,
                'parse_mode'               => $mode,
                'disable_notification'     => $disable_notification,
                'reply_to_message_id'      => $to,
            ];
            if (!empty($extra)) {
                $data['reply_markup'] = json_encode($extra);
            }
            $r = $this->request('sendMessage', $data);
        }
        return $r;
    }

public function splitText($text, $size = 4096)
    {
        $text  = str_replace(["\r\n", "\r"], "\n", (string) $text);
        $size  = max(1, (int) $size);
        // \R с /u: без /u PCRE считает переводом строки байт 0x85 (NEL), а в
        // UTF-8 это вторая половина «х» — строка рвалась посреди символа.
        $lines = preg_split('~\R~u', $text);
        if (!is_array($lines)) {
            $lines = explode("\n", $text);
        }
        $out   = [];
        $buf   = '';
        $flush = function () use (&$out, &$buf) {
            if ($buf !== '') {
                $out[] = $buf;
                $buf   = '';
            }
        };
        foreach ($lines as $line) {
            // одна строка длиннее лимита: режем её саму, иначе кусок выйдет
            // больше лимита и Telegram отклонит сообщение целиком
            while (mb_strlen($line, 'UTF-8') > $size) {
                $flush();
                $out[] = mb_substr($line, 0, $size, 'UTF-8');
                $line  = mb_substr($line, $size, null, 'UTF-8');
            }
            $add = ($buf === '' ? '' : "\n") . $line;
            if ($buf !== '' && mb_strlen($buf . $add, 'UTF-8') > $size) {
                $flush();
                $buf = $line;
            } else {
                $buf .= $add;
            }
        }
        $flush();
        return $out ?: [$text];
    }

public function sendDraft($chat, $draft_id, $text = '', $mode = 'HTML')
    {
        $data = [
            'chat_id'    => $chat,
            'draft_id'   => $draft_id,
            'text'       => $text,
            'parse_mode' => $mode,
        ];
        return $this->request('sendMessageDraft', json_encode($data), 1);
    }

public function sendPhoto($chat, $id_url_cFile, $caption = false, $to = false)
    {
        return $this->request('sendPhoto', [
            'chat_id'             => $chat,
            'photo'               => $id_url_cFile,
            'caption'             => $caption,
            'reply_to_message_id' => $to,
            'parse_mode'          => 'html',
        ]);
    }

public function sendFile($chat, $id_url_cFile, $caption = false, $to = false)
    {
        return $this->request('sendDocument', [
            'chat_id'             => $chat,
            'document'            => $id_url_cFile,
            'caption'             => $caption,
            'reply_to_message_id' => $to,
            'parse_mode'          => 'html',
        ]);
    }

public function update($chat, $message_id, $text, $button = false, $reply = false, $mode = 'HTML')
    {
        if ($button) {
            $extra = ['inline_keyboard' => $button];
        }
        if ($reply !== false) {
            $extra = [
                'force_reply'             => true,
                'input_field_placeholder' => $reply
            ];
        }
        $data = [
            'chat_id'                  => $chat,
            'message_id'               => $message_id,
            'text'                     => $text,
            'parse_mode'               => $mode,
            'disable_web_page_preview' => true,
        ];
        if (!empty($extra)) {
            $data['reply_markup'] = json_encode($extra);
        }
        return $this->request('editMessageText', $data);
    }

public function answer($callback_id, $textNotify = false, $notify = false)
    {
        return $this->request('answerCallbackQuery', [
            'callback_query_id' => $callback_id,
            'show_alert'        => $notify,
            'text'              => $textNotify,
        ]);
    }

public function delete($chat, $message_id)
    {
        $data = [
            'chat_id'    => $chat,
            'message_id' => $message_id,
        ];
        return $this->request('deleteMessage', $data);
    }

public function pin($chat, $message_id, $notnotify = true)
    {
        $data = [
            'chat_id'    => $chat,
            'message_id' => $message_id,
            'disable_notification' => $notnotify,
        ];
        return $this->request('pinChatMessage', $data);
    }

public function unpin($chat, $message_id)
    {
        $data = [
            'chat_id'    => $chat,
            'message_id' => $message_id,
        ];
        return $this->request('unpinChatMessage', $data);
    }
}
