<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_3_8_2($module)
{
    return Configuration::deleteByName('SPM_SENDERAPP_MODULE_TOKEN');
}
