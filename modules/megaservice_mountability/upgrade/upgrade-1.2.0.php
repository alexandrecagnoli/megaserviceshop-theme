<?php
/**
 * v1.2.0 : onglet « Montabilité » de la fiche produit.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_2_0($module)
{
    return $module->registerHook(Megaservice_mountability::PRODUCT_ADMIN_HOOKS);
}
