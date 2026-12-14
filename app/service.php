<?php

require __DIR__ . '/timezone.php';

require __DIR__ . '/bot.php';
require __DIR__ . '/config.php';
require __DIR__ . '/i18n.php';

if (!empty($c['debug'])) {
    require __DIR__ . '/debug.php';
}

$bot = new Bot($c['key'], $i);

$bot->selfUpdate();
$bot->restartTG();
// После обновления приводим контейнер к сохранённому в pac состоянию:
// выключенный WARP (warpoff) не должен подниматься сам. Раньше это делал
// offWarp() с веткой «тумблера» для убранной кнопки — теперь только warpOff().
if (!empty($bot->selfupdate) && !empty($bot->getPacConf()['warpoff'])) {
    $bot->warpOff();
}
$bot->dontshowcron = 1;
$bot->sslip();
$bot->cloakNginx();
$bot->cleanDocker();
$bot->dnsttStart();
$c = $bot->getPacConf();
$bot->setUpstreamDomain(($c['transport'] ?? null) != 'Reality' ? 't' : ($c['reality']['domain'] ?? ''));
$bot->singboxUpdateRules();
