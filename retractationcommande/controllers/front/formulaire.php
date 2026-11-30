<?php
/**
 * Page "Exercer mon droit de rétractation" (lien footer — ordonnance n°2026-2).
 *
 * Étape 1 — identification :
 *  - client connecté : liste de ses commandes éligibles ;
 *  - invité : email + référence de commande.
 * Étape 2 — confirmation : la modal du module (formulaire type prérempli),
 * via le contrôleur "demande" et le jeton délivré ici.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once _PS_MODULE_DIR_ . 'retractationcommande/classes/RetractationDelai.php';
require_once _PS_MODULE_DIR_ . 'retractationcommande/classes/RetractationRequest.php';

class RetractationCommandeFormulaireModuleFrontController extends ModuleFrontController
{
    public $auth = false;
    public $ssl = true;

    public function __construct()
    {
        parent::__construct();
        // PrestaShop ne renseigne pas php_self pour les contrôleurs de module :
        // indispensable pour que le hook actionFrontControllerSetMedia charge
        // le JS/CSS de la modal sur cette page.
        $this->php_self = 'module-retractationcommande-formulaire';
    }

    public function initContent()
    {
        parent::initContent();

        $isLogged = $this->context->customer->isLogged();
        $guestOrders = [];
        $guestError = null;
        // Jeu de règles du client connecté (groupe par défaut) ; jeu par défaut
        // pour un visiteur (le parcours invité ne connaît pas encore le client).
        $rule = RetractationRules::forContext();

        // Parcours invité : vérification email + référence de commande.
        if (!$isLogged && Tools::isSubmit('submitGuestSearch')) {
            $result = $this->findGuestOrder(
                trim((string) Tools::getValue('guest_email')),
                trim((string) Tools::getValue('guest_reference'))
            );
            if (is_string($result)) {
                $guestError = $result;
            } else {
                $guestOrders = $result;
                // La commande désigne son client : ses règles priment sur
                // celles du visiteur anonyme.
                $rule = RetractationRules::forOrder(new Order((int) $guestOrders[0]['id_order']));
            }
        }

        $this->context->smarty->assign([
            'rc_is_logged' => $isLogged,
            'rc_orders' => $isLogged ? $this->getCustomerOrdersList($rule['legal']) : [],
            'rc_guest_orders' => $guestOrders,
            'rc_blank_slip_url' => Configuration::get('RETRACTATION_BLANK_SLIP')
                ? $this->context->link->getModuleLink('retractationcommande', 'demande', ['action' => 'blankslip'])
                : '',
            'rc_guest_error' => $guestError,
            'rc_guest_email' => Tools::getValue('guest_email', ''),
            'rc_guest_reference' => Tools::getValue('guest_reference', ''),
            'rc_delay_days' => $rule['days'],
            'rc_legal' => $rule['legal'],
            'rc_rule' => $rule,
            // Échappé ici : en front, |escape:'html' ne fait rien sous nofilter.
            'rc_form_intro_html' => nl2br(htmlspecialchars((string) $rule['form_intro'], ENT_QUOTES, 'UTF-8')),
            'rc_login_url' => $this->context->link->getPageLink('authentication', true, null,
                'back=' . urlencode($this->context->link->getModuleLink('retractationcommande', 'formulaire', []))),
        ]);

        $this->setTemplate('module:retractationcommande/views/templates/front/formulaire.tpl');
    }

    public function getBreadcrumbLinks()
    {
        $breadcrumb = parent::getBreadcrumbLinks();
        $rule = RetractationRules::forContext();
        $breadcrumb['links'][] = [
            'title' => $rule['link_label'] ?: ($rule['legal'] ? $this->module->l('Droit de rétractation', 'formulaire') : $rule['form_title']),
            'url' => $this->context->link->getModuleLink('retractationcommande', 'formulaire', []),
        ];

        return $breadcrumb;
    }

    /**
     * Commandes du client connecté affichables sur la page : uniquement
     * celles encore dans la fenêtre légale (bouton) ou ayant une demande
     * de rétractation en cours (badge de suivi). Les commandes hors délai
     * ou non concernées ne sont pas listées.
     */
    protected function getCustomerOrdersList($legal = true)
    {
        $list = [];
        foreach (Order::getCustomerOrders((int) $this->context->customer->id) as $row) {
            $order = new Order((int) $row['id_order']);
            if (!Validate::isLoadedObject($order)) {
                continue;
            }
            $eligibility = RetractationRequest::getOrderEligibility($order);
            $existing = RetractationRequest::getByOrder((int) $order->id);
            if (!$eligibility['eligible'] && !$existing) {
                continue;
            }
            $list[] = [
                'id_order' => (int) $order->id,
                'reference' => $order->reference,
                'date' => Tools::displayDate($order->date_add),
                'total' => RetractationRequest::formatPrice($order->total_paid_tax_incl, new Currency((int) $order->id_currency)),
                'eligible' => $eligibility['eligible'],
                'deadline_text' => $eligibility['deadline_text'],
                'status_label' => $existing ? $this->module->getStatusLabel($existing['status'], $legal) : '',
                'token' => $this->module->getOrderToken($order),
                'slip_url' => RetractationRequest::canDownloadReturnSlip($existing) ? RetractationWorkflow::returnSlipUrl($order) : '',
            ];
        }

        return $list;
    }

    const GUEST_MAX_FAILURES = 5;
    const GUEST_WINDOW = 900;

    /**
     * Échecs récents du parcours invité pour l'IP du visiteur (et en ajoute un
     * si $record). Fichier par IP dans le cache PrestaShop : vidé avec lui.
     * ponytail: compteur par IP en fichiers, passer par une table si un
     * hébergement partage le cache entre plusieurs serveurs.
     */
    protected function guestFailures($record = false)
    {
        $dir = _PS_CACHE_DIR_ . 'retractationcommande/';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $file = $dir . 'guest_' . md5(Tools::getRemoteAddr() . _COOKIE_KEY_) . '.json';
        $since = time() - self::GUEST_WINDOW;
        $list = is_file($file) ? json_decode((string) @file_get_contents($file), true) : [];
        $list = array_values(array_filter(is_array($list) ? $list : [], function ($t) use ($since) {
            return (int) $t > $since;
        }));
        if ($record) {
            $list[] = time();
            @file_put_contents($file, json_encode($list), LOCK_EX);
        }

        return count($list);
    }

    /**
     * Recherche d'une commande en parcours invité.
     *
     * @return array|string commandes de la référence (au moins une) ou message d'erreur
     */
    protected function findGuestOrder($email, $reference)
    {
        $genericError = $this->module->l('Aucune commande ne correspond à ces informations. Vérifiez l\'adresse email et la référence (présentes sur votre email de confirmation de commande).', 'formulaire');

        if ($this->guestFailures() >= self::GUEST_MAX_FAILURES) {
            return $this->module->l('Trop de tentatives. Merci de réessayer dans quelques minutes.', 'formulaire');
        }

        if (!Validate::isEmail($email) || !Validate::isReference($reference)) {
            return $genericError;
        }

        // Toutes les commandes de la référence (panier éclaté en plusieurs
        // commandes) pour cet e-mail, dans la boutique courante.
        $rows = Db::getInstance()->executeS(
            'SELECT o.`id_order` FROM `' . _DB_PREFIX_ . 'orders` o
             INNER JOIN `' . _DB_PREFIX_ . 'customer` c ON c.`id_customer` = o.`id_customer`
             WHERE o.`reference` = \'' . pSQL($reference) . '\'
               AND c.`email` = \'' . pSQL($email) . '\'
               AND o.`id_shop` = ' . (int) $this->context->shop->id . '
             ORDER BY o.`id_order` ASC'
        );
        $order = $rows ? new Order((int) $rows[0]['id_order']) : null;
        $customer = $order && Validate::isLoadedObject($order) ? new Customer((int) $order->id_customer) : null;
        if (!$customer || !Validate::isLoadedObject($customer)) {
            // Message générique : ne pas révéler l'existence d'une référence.
            $this->guestFailures(true);

            return $genericError;
        }

        // Client avec compte : il se connecte, comme pour le retour natif. Le
        // parcours sans compte reste celui des commandes passées en invité.
        if (!$customer->is_guest) {
            return $this->module->l('Cette commande est rattachée à un compte client. Connectez-vous pour exercer votre droit de rétractation.', 'formulaire');
        }

        $list = [];
        foreach ($rows as $row) {
            $order = new Order((int) $row['id_order']);
            $eligibility = RetractationRequest::getOrderEligibility($order);
            $existing = RetractationRequest::getByOrder((int) $order->id);
            $list[] = [
                'id_order' => (int) $order->id,
                'reference' => $order->reference,
                'date' => Tools::displayDate($order->date_add),
                'eligible' => $eligibility['eligible'],
                'deadline_text' => $eligibility['deadline_text'],
                'reason' => $eligibility['reason'],
                'status_label' => $existing ? $this->module->getStatusLabel($existing['status']) : '',
                'token' => $this->module->getOrderToken($order),
                'slip_url' => RetractationRequest::canDownloadReturnSlip($existing) ? RetractationWorkflow::returnSlipUrl($order) : '',
            ];
        }

        return $list;
    }
}
