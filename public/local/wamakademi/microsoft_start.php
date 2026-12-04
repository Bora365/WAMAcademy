<?php
require_once(__DIR__ . '/../../config.php');

$wantsurl = optional_param('wantsurl', '', PARAM_LOCALURL);
redirect(\local_wamakademi\microsoft_sso::begin($wantsurl));
