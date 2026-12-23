<?php
/**
 * 1.1.0 — règle de disponibilité commune (MsAvailabilityRule) exposée aux
 * gabarits via actionDispatcher. L'interrupteur MS_ACHAT_SUR_COMMANDE n'est PAS
 * créé : absent = désactivé.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_1_0($module)
{
    return $module->registerHook('actionDispatcher');
}
