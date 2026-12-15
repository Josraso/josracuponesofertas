<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.1.0: hooks del actualizador y autorreparación de la tabla y los ajustes.
 */
function upgrade_module_1_1_0($module)
{
    return $module->repairInstall() && $module->getUpdater()->registerHooks();
}
