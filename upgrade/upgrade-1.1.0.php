<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.1.0: hooks del actualizador y de los avisos, tabla y textos por defecto.
 */
function upgrade_module_1_1_0($module)
{
    return $module->repairInstall() && $module->getUpdater()->registerHooks();
}
