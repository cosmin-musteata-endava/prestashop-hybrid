<?php

use GlobalPayments\PaymentGatewayProvider\Platform\AccessWp;

if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_2_6_1($module): bool
{
    return (new AccessWp())->installTable();
}
