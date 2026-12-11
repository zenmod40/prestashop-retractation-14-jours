<?php
/**
 * Upgrade 1.7.1 — mapping « Livré » corrigé (audit LG-01/LG-02).
 *
 * Jusqu'en 1.7.0, la détection automatique classait « Livré » tout état au
 * drapeau natif `delivery` (préparation, expédié) ou dont le nom contenait
 * « livr » (paiement à la livraison) : le délai démarrait avant la réception.
 * On retire du mapping « Livré » les états que l'ancienne détection y avait
 * mis à tort (basculés en « Expédié » si c'en est un) ; un état ajouté à la
 * main par le marchand et qui ne ressemble pas à ces faux positifs est gardé.
 *
 * @param RetractationCommande $module
 * @return bool
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_7_1($module)
{
    // Montée depuis 1.0 à 1.3 : colonnes jamais créées (shipping_phase…),
    // tout dépôt échouait. Idempotent.
    if (!$module->migrateDbColumns()) {
        return false;
    }

    // Bon de retour vierge (nouveauté 1.7.1), proposé par défaut.
    if (!Configuration::hasKey('RETRACTATION_BLANK_SLIP')) {
        Configuration::updateValue('RETRACTATION_BLANK_SLIP', 1);
    }

    // CGV en PDF jointes à order_conf (nouveauté 1.7.1), désactivées par défaut.
    if (!$module->registerHook('actionEmailSendBefore')) {
        return false;
    }
    foreach (['RETRACTATION_ATTACH_CGV', 'RETRACTATION_CGV_CMS_ID'] as $key) {
        if (!Configuration::hasKey($key)) {
            Configuration::updateValue($key, 0);
        }
    }

    $delivered = RetractationRequest::getMappedStates('RETRACTATION_DELIVERED_STATES');
    if (!$delivered) {
        return true;
    }
    $shipped = RetractationRequest::getMappedStates('RETRACTATION_SHIPPED_STATES');
    $suggest = RetractationRequest::suggestStateMapping();
    $oldKeywords = ['livr', 'deliver', 'entreg', 'conseg', 'gelief', 'zugestellt', 'dostarcz'];

    $meta = [];
    foreach (RetractationRequest::getOrderStatesWithMeta() as $s) {
        $meta[(int) $s['id_state']] = $s;
    }

    $keep = [];
    foreach ($delivered as $id) {
        if (in_array($id, $suggest['DELIVERED'], true) || !isset($meta[$id])) {
            $keep[] = $id;
            continue;
        }
        $name = Tools::strtolower((string) $meta[$id]['name']);
        $oldAuto = !empty($meta[$id]['delivery']);
        foreach ($oldKeywords as $kw) {
            $oldAuto = $oldAuto || strpos($name, $kw) !== false;
        }
        if (!$oldAuto) {
            $keep[] = $id; // choix manuel du marchand
        } elseif (in_array($id, $suggest['SHIPPED'], true) && !in_array($id, $shipped, true)) {
            $shipped[] = $id;
        }
    }

    return Configuration::updateValue('RETRACTATION_DELIVERED_STATES', implode(',', $keep))
        && Configuration::updateValue('RETRACTATION_SHIPPED_STATES', implode(',', $shipped));
}
