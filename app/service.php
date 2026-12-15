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
// Регистрация аккаунта WARP при первом старте (и перегенерация профиля, если
// его нет). Штатный старт с готовым профилем не делает ни одного запроса к
// Cloudflare; неудачная попытка откладывается по журналу, поэтому здесь
// достаточно одного вызова, а не цикла.
if (!is_file('/config/warp/wgcf-profile-v4.conf')) {
    $bot->warpEnsureProfile();
}
$bot->dontshowcron = 1;
$bot->sslip();
$bot->cloakNginx();
$bot->cleanDocker();
$bot->dnsttStart();
$c = $bot->getPacConf();
$bot->setUpstreamDomain(($c['transport'] ?? null) != 'Reality' ? 't' : ($c['reality']['domain'] ?? ''));
$bot->singboxUpdateRules();
