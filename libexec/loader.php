<?php

declare(strict_types=1);

if (!interface_exists(\RaspAP\Plugins\PluginInterface::class)) {
    http_response_code(404);
    return;
}

$runtime = readlink('/usr/local/share/raspap-fan-control/current');
if ($runtime !== false) {
    require_once $runtime . '/FanControl.php';
}
