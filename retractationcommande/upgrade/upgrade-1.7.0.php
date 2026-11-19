<?php
/**
 * Upgrade 1.7.0 — état de retour natif « Procédure close (sans suite) »,
 * affiché au client quand sa demande est classée sans suite, et encart
 * rétractation sur la fiche commande du back-office. Idempotent.
 *
 * @param RetractationCommande $module
 * @return bool
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_7_0($module)
{
    return $module->installClosedReturnState() && $module->registerAdminOrderHooks();
}
