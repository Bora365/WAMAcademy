<?php
require_once(__DIR__ . '/../../config.php');

$code = optional_param('code', '', PARAM_RAW);
$state = optional_param('state', '', PARAM_RAW);
$error = optional_param('error', '', PARAM_RAW);
$errordesc = optional_param('error_description', '', PARAM_RAW);

\local_wamakademi\microsoft_sso::finish($code, $state, $error, $errordesc);
