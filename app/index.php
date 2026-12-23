<?php

require __DIR__ . '/timezone.php';
require __DIR__ . '/config.php';
if (!empty($c['debug'])) {
    require __DIR__ . '/debug.php';
}
require __DIR__ . '/bot.php';
require __DIR__ . '/i18n.php';
if (file_exists(__DIR__ . '/override.php')) {
    include __DIR__ . '/override.php';
}
$bot  = new Bot($c['key'], $i);
$hash = $bot->getHashBot();
$webapp      = false;
$webappAdmin = false;
if (!empty($_GET['hash'])) {
    $t = $_GET;
    unset($t['hash']);
    ksort($t);
    // $s = [] обязателен: если в запросе нет ничего, кроме hash, массив так и
    // не создастся, и implode() ниже получит null — на PHP 8 это уже не
    // warning, а TypeError, то есть 500 вместо тихого отказа авторизации.
    $s = [];
    foreach ($t as $k => $v) {
        $s[] = "$k=$v";
    }
    $s      = implode("\n", $s);
    $sk     = hash_hmac('sha256', $c['key'], "WebAppData", true);
    // hash_equals(), а не ==: обычное сравнение строк выходит на первом
    // несовпавшем байте, и по времени ответа подпись можно подбирать побайтно.
    $webapp = hash_equals(hash_hmac('sha256', $s, $sk), (string) $_GET['hash']);
    // Подпись initData доказывает только "этот пользователь Telegram открыл
    // WebApp ЭТОГО бота" — не то, что он админ. Сейчас все web_app-кнопки живут
    // в админских меню (templates(), userXr()), так что практической дырой это
    // не было, но /webapp{hash}/save пишет в конфиг, а {hash} известен каждому
    // подписчику (он же в его ссылке /pac{hash}). Одна кнопка web_app в
    // пользовательском меню — и роут стал бы открыт всем. Проверяем явно.
    //
    // $_GET['user'] входит в подписываемый набор параметров, так что подделать
    // его отдельно нельзя. in_array без strict — id в config.php мог быть
    // сохранён строкой.
    $u = json_decode($_GET['user'] ?? '', true);
    $webappAdmin = $webapp
        && !empty($u['id'])
        && in_array($u['id'], (array) ($c['admin'] ?? []));
}

switch (true) {
    // ВЕБХУК СЕЙЧАС НЕ ИСПОЛЬЗУЕТСЯ. Бот работает на поллинге: init.php зовёт
    // polling() (getUpdates в вечном цикле отдельным процессом), а cleanQueue()
    // перед этим делает deleteWebhook на каждом старте — то есть Telegram сюда
    // ничего не шлёт и этот case недостижим. Оставлен как есть, чтобы не
    // расходиться с upstream и не терять запасной путь, если поллинг когда-то
    // придётся отключить.
    //
    // hash_equals() — сравнение секрета должно быть constant-time; ?? '' — без
    // параметра k иначе undefined key.
    case 'POST' == $_SERVER['REQUEST_METHOD'] && preg_match('~^/tlgrm~', $_SERVER['REQUEST_URI']) && hash_equals($c['key'], (string) ($_GET['k'] ?? '')):
        $bot->input();
        break;

    case preg_match('~^' . preg_quote("/webapp$hash/save") . '~', $_SERVER['REQUEST_URI']) && $webappAdmin && !empty($_POST['json']):
        echo json_encode($bot->saveTemplate($_POST['name'], $_POST['type'], $_POST['json']));
        break;

    case preg_match('~^' . preg_quote("/pac$hash/sub") . '~', $_SERVER['REQUEST_URI']) && file_exists(__DIR__ . '/subscription.php'):
        $bot->sub();
        exit;

    case preg_match('~^' . preg_quote("/pac$hash") . '~', $_SERVER['REQUEST_URI']):
        // [2] ?? '' — на /pac{hash} без третьего сегмента (например
        // /pac{hash}?t=te&ty=sing из меню шаблонов) индекса просто нет.
        //
        // allowed_classes: false — сюда всегда приходит обычный массив
        // ['h'=>..,'t'=>..,'s'=>..], который сам бот и сериализовал (см. $link()
        // в sub()). Голый unserialize() на строке из URL позволял бы собрать
        // объект произвольного класса и дотянуться до его __wakeup/__destruct.
        // Путь закрыт секретным хэшем, но одна строка дешевле, чем надеяться,
        // что хэш никогда не утечёт.
        //
        // is_array() — с allowed_classes:false объект превращается в
        // __PHP_Incomplete_Class, который !empty() пропускает, а array_merge()
        // уже роняет TypeError'ом.
        //
        // @ — на любой мусор в URL (а его шлют постоянно) unserialize() пишет
        // E_WARNING "Error at offset 0"; невалидный ввод тут штатный случай, а
        // не ошибка, и false он и так вернёт.
        $seg = explode('/', $_SERVER['REQUEST_URI'])[2] ?? '';
        $t   = $seg === '' ? null : @unserialize(base64_decode($seg), ['allowed_classes' => false]);
        if (!empty($t) && is_array($t)) {
            $_GET = array_merge($_GET, $t);
        }
        $type = $_GET['t'] ?? 'pac';
        switch ($type) {
            case 's':
            case 'si':
            case 'cl':
            case 'hp':
                $bot->subscription();
                exit;

            case 'te':
                // Белый список: $_GET['ty'] подставляется прямо в путь
                // /config/{ty}.json, то есть без проверки это чтение
                // произвольного .json с диска контейнера. Значения ровно те три,
                // что шлёт сам бот (см. "/templates xray|sing|clash" в
                // singboxTemplates()); всё остальное — не наш запрос.
                $ty = in_array($_GET['ty'] ?? '', ['xray', 'sing', 'clash'], true) ? $_GET['ty'] : null;
                if ($ty === null) {
                    break;
                }
                if (!empty($_GET['te'])) {
                    $t = $bot->getPacConf()["{$ty}templates"][$_GET['te']] ?? null;
                } else {
                    $t = json_decode(file_get_contents("/config/$ty.json"), true);
                }
                if ($t) {
                    header('Content-Type: text/html');
                    $t = json_encode($t, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $name = ($_GET['te'] ?? null) ?: 'origin';
                    $type = $ty;
                    echo <<<HTML
                        <!DOCTYPE HTML>
                        <html lang="en" style="height:100%">
                        <head>
                            <!-- when using the mode "code", it's important to specify charset utf-8 -->
                            <meta charset="utf-8">
                            <meta name="viewport" content="width=device-width, initial-scale=1.0">

                            <link href="/webapp$hash/jsoneditor.min.css" rel="stylesheet" type="text/css">
                            <script src="/webapp$hash/jsoneditor.min.js"></script>
                            <script src="/webapp$hash/jquery-3.7.1.min.js"></script>
                            <script src="https://telegram.org/js/telegram-web-app.js"></script>
                        </head>
                        <body style="height:100%">
                            <!-- Переключатель режимов: tree (по умолчанию, как было)
                                 и code — на телефоне дерево на 100 КБ конфига
                                 тяжело, а code рисует один текстовый редактор.
                                 Кнопки — обычные HTML над редактором: у JSONEditor
                                 своего переключателя нет. -->
                            <div id="modebar">
                                <button type="button" id="mode-tree" class="active">Tree</button>
                                <button type="button" id="mode-code">Code</button>
                            </div>
                            <div id="jsoneditor"></div>

                            <style>
                                html, body { height: 100%; margin: 0; }
                                body { display: flex; flex-direction: column; }
                                #modebar { flex: 0 0 auto; display: flex; gap: 6px; padding: 6px 8px;
                                           background: #f5f5f5; border-bottom: 1px solid #ddd; }
                                #modebar button { flex: 1; padding: 8px 0; border: 1px solid #ccc; border-radius: 6px;
                                                  background: #fff; font-size: 14px; }
                                #modebar button.active { background: #2a6df4; color: #fff; border-color: #2a6df4; }
                                #jsoneditor { flex: 1 1 auto; min-height: 0; }
                                /* На тач-экране ручка drag видна всегда и крупнее:
                                   JSONEditor сам её прячет до hover/selected, а hover на
                                   телефоне нет. touch-action:none — чтобы жест по ручке
                                   не скроллил страницу, а шёл в перетаскивание. */
                                @media (pointer: coarse), (hover: none) {
                                    div.jsoneditor-tree button.jsoneditor-dragarea {
                                        visibility: visible !important;
                                        min-width: 32px;
                                        min-height: 32px;
                                        touch-action: none;
                                    }
                                }
                            </style>

                            <script>
                                jQuery(function($) {
                                    var tg = window.Telegram.WebApp;
                                    const container = document.getElementById("jsoneditor")
                                    // Режим помним между открытиями: на телефоне code
                                    // удобнее, и каждый раз переключаться незачем.
                                    let mode = 'tree';
                                    try { mode = localStorage.getItem('sbbot_editor_mode') || 'tree'; } catch (e) {}
                                    if (mode !== 'code') mode = 'tree';
                                    let editor;
                                    const saveText = '{$bot->i18n('save')}';
                                    function updateSaveButton() {
                                        if (!editor) return;
                                        try {
                                            JSON.parse(editor.getText());
                                            tg.MainButton.setText(saveText);
                                        } catch (err) {
                                            tg.MainButton.setText('invalid JSON');
                                        }
                                    }
                                    const options = { mode: mode, onChange: updateSaveButton }
                                    editor = new JSONEditor(container, options)
                                    editor.set({$t});

                                    // Touch-drag в tree-режиме: JSONEditor слушает
                                    // mousedown/mousemove/mouseup, а на телефоне
                                    // touch-событий у него нет. Переводим касание
                                    // ручки .jsoneditor-dragarea в синтетические
                                    // mouse-события — библиотека сама двигает узел.
                                    // Точка с запятой выше обязательна: без неё JS
                                    // читает следующую скобку как вызов результата
                                    // editor.set() и падает до привязки кнопок.
                                    ;(function () {
                                        let drag = null;
                                        function touchOf(list, id) {
                                            for (let i = 0; i < list.length; i++) {
                                                if (list[i].identifier === id) return list[i];
                                            }
                                            return list[0] || null;
                                        }
                                        function mouseEvt(type, x, y) {
                                            const ev = new MouseEvent(type, {
                                                bubbles: true,
                                                cancelable: true,
                                                view: window,
                                                clientX: x,
                                                clientY: y,
                                                button: 0,
                                                buttons: type === 'mouseup' ? 0 : 1
                                            });
                                            try {
                                                Object.defineProperty(ev, 'pageX', { get: function () { return x + window.scrollX; } });
                                                Object.defineProperty(ev, 'pageY', { get: function () { return y + window.scrollY; } });
                                            } catch (err) {}
                                            return ev;
                                        }
                                        container.addEventListener('touchstart', function (e) {
                                            if (drag || e.touches.length !== 1) return;
                                            const t = e.touches[0];
                                            const target = e.target;
                                            const handle = target && target.closest ? target.closest('.jsoneditor-dragarea') : null;
                                            if (!handle) return;
                                            e.preventDefault();
                                            drag = {
                                                id: t.identifier,
                                                handle: handle,
                                                userSelect: document.body.style.userSelect,
                                                webkitUserSelect: document.body.style.webkitUserSelect
                                            };
                                            document.body.style.userSelect = 'none';
                                            document.body.style.webkitUserSelect = 'none';
                                            handle.dispatchEvent(mouseEvt('mousedown', t.clientX, t.clientY));
                                        }, { passive: false });
                                        container.addEventListener('touchmove', function (e) {
                                            if (!drag) return;
                                            const t = touchOf(e.touches, drag.id);
                                            if (!t) return;
                                            e.preventDefault();
                                            window.dispatchEvent(mouseEvt('mousemove', t.clientX, t.clientY));
                                        }, { passive: false });
                                        function dragEnd(e) {
                                            if (!drag) return;
                                            const old = drag;
                                            const t = touchOf(e.changedTouches, drag.id);
                                            if (!t) {
                                                drag = null;
                                                document.body.style.userSelect = old.userSelect;
                                                document.body.style.webkitUserSelect = old.webkitUserSelect;
                                                return;
                                            }
                                            e.preventDefault();
                                            drag = null;
                                            document.body.style.userSelect = old.userSelect;
                                            document.body.style.webkitUserSelect = old.webkitUserSelect;
                                            window.dispatchEvent(mouseEvt('mouseup', t.clientX, t.clientY));
                                        }
                                        container.addEventListener('touchend', dragEnd, { passive: false });
                                        container.addEventListener('touchcancel', dragEnd, { passive: false });
                                    })();
                                    function setMode(m) {
                                        if (editor.getMode() === m) {
                                            $('#mode-tree').toggleClass('active', m === 'tree');
                                            $('#mode-code').toggleClass('active', m === 'code');
                                            return;
                                        }
                                        // При переключении code → tree JSONEditor парсит
                                        // текст и бросает исключение на битом JSON.
                                        // Проверяем заранее: редактор тогда не
                                        // остаётся наполовину пересозданным.
                                        if (m === 'tree') {
                                            try { JSON.parse(editor.getText()); }
                                            catch (err) {
                                                updateSaveButton();
                                                return;
                                            }
                                        }
                                        editor.setMode(m);
                                        try { localStorage.setItem('sbbot_editor_mode', m); } catch (e) {}
                                        $('#mode-tree').toggleClass('active', m === 'tree');
                                        $('#mode-code').toggleClass('active', m === 'code');
                                        updateSaveButton();
                                    }
                                    $('#mode-tree').on('click', () => setMode('tree'));
                                    $('#mode-code').on('click', () => setMode('code'));
                                    setMode(mode);
                                    tg.MainButton.show().setText(saveText).onClick(function (e) {
                                        var self = this;
                                        $.ajax({
                                            url: '/webapp$hash/save?' + tg.initData,
                                            method: 'POST',
                                            data: {
                                                name: '$name',
                                                type: '$type',
                                                json: editor.getText()
                                            },
                                            dataType: 'json'
                                        }).done(function (r) {
                                            if (r.status == true) {
                                                tg.MainButton.setText('{$bot->i18n('success')}')
                                                setTimeout(() => {
                                                    tg.close();
                                                }, 500);
                                            } else {
                                                tg.MainButton.setText(r.message);
                                            }
                                        }).fail(function (r) {
                                            tg.MainButton.setText('{$bot->i18n('error')}')
                                        });
                                    });
                                });
                            </script>
                        </body>
                        </html>
                        HTML;
                    exit;
                }
        }
        break;

    default:
        // http_response_code(), а не header('500', true, 500): второй аргумент
        // статус действительно ставил, но сама строка '500' при этом уходила
        // ещё и как сырой заголовок — без двоеточия, из-за чего Unit писал в
        // лог "[unit] colon not found in header '500'" на каждый такой ответ.
        http_response_code(500);
}
