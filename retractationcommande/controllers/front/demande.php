<?php
/**
 * Front controller "demande" :
 *  - action=form    (ajax) : formulaire type de rétractation prérempli (modal)
 *  - action=confirm (ajax) : confirmation -> demande + retour natif + accusé PDF + emails
 *  - action=pdf            : téléchargement de l'accusé de réception
 *
 * La rétractation peut être partielle : le client choisit les produits et
 * quantités (la loi le permet ; remboursement des frais de livraison au
 * prorata en cas de renvoi partiel).
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once _PS_MODULE_DIR_ . 'retractationcommande/classes/RetractationDelai.php';
require_once _PS_MODULE_DIR_ . 'retractationcommande/classes/RetractationRequest.php';
require_once _PS_MODULE_DIR_ . 'retractationcommande/classes/RetractationPdf.php';
require_once _PS_MODULE_DIR_ . 'retractationcommande/classes/RetractationPhoto.php';
require_once _PS_MODULE_DIR_ . 'retractationcommande/classes/RetractationWorkflow.php';

class RetractationCommandeDemandeModuleFrontController extends ModuleFrontController
{
    /**
     * Pas d'authentification requise : l'accès est protégé par un jeton par
     * commande dérivé de la clé secrète du client (infalsifiable), délivré
     * soit dans l'espace client, soit après vérification email + référence
     * dans le parcours invité (contrôleur "formulaire").
     */
    public $auth = false;
    public $ssl = true;

    public function postProcess()
    {
        // Envoi plus lourd que post_max_size : PHP vide $_POST et $_FILES, la
        // demande n'arrive pas. Le dire au client plutôt que de rediriger.
        if (Tools::strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST'
            && empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $this->jsonExit(['success' => false, 'message' => $this->module->l('Vos photos sont trop lourdes : votre demande n\'a pas été envoyée. Réessayez avec des photos plus légères, ou sans photo.', 'demande')]);
        }

        $action = Tools::getValue('action');
        if ($action === 'form' || $action === 'confirm') {
            // Un avertissement PHP affiché avant le JSON (mode debug, PHP récent)
            // rendrait la réponse illisible : la sortie parasite est jetée.
            $this->rcObLevel = ob_get_level();
            ob_start();
        }

        switch ($action) {
            case 'form':
                $this->processForm();
                break;
            case 'confirm':
                $this->processConfirm();
                break;
            case 'pdf':
                $this->processPdfDownload();
                break;
            case 'slip':
                $this->processReturnSlip();
                break;
            case 'blankslip':
                $this->processBlankSlip();
                break;
            default:
                Tools::redirect('index.php?controller=history');
        }
    }

    /**
     * Charge la commande demandée en vérifiant le jeton de capacité.
     */
    protected function loadOrderOrFail()
    {
        $idOrder = (int) Tools::getValue('id_order');
        $order = new Order($idOrder);

        if (!Validate::isLoadedObject($order)
            // Commande d'une autre boutique : accusé et SAV seraient ceux de la boutique courante.
            || (int) $order->id_shop !== (int) $this->context->shop->id
            || !Tools::getValue('rtoken')
            || !hash_equals($this->module->getOrderToken($order), (string) Tools::getValue('rtoken'))) {
            $this->ajaxFail($this->module->l('Commande introuvable ou accès non autorisé.', 'demande'));
        }

        return $order;
    }

    /**
     * Motif précis d'une commande inéligible, pour le client.
     */
    protected function ineligibleMessage($reason)
    {
        switch ($reason) {
            case 'deadline_passed':
                return $this->module->l('Le délai de rétractation de cette commande est expiré.', 'demande');
            case 'nothing_returnable':
                return $this->module->l('Tous les produits de cette commande font déjà l\'objet d\'une demande en cours.', 'demande');
            case 'not_delivered':
                return $this->module->l('Cette commande n\'est pas encore livrée : vous pourrez faire votre demande dès sa réception.', 'demande');
            case 'all_products_excluded':
                return $this->module->l('Les produits de cette commande ne peuvent pas faire l\'objet d\'une demande de retour en ligne. Pour toute question, contactez notre service client.', 'demande');
            case 'order_state':
                return $this->module->l('Cette commande ne peut pas faire l\'objet d\'une demande en ligne (commande annulée, remboursée ou en erreur). Pour toute question, contactez notre service client.', 'demande');
            default:
                return $this->module->l('Cette commande n\'est pas éligible à une demande en ligne. Pour toute question, contactez notre service client.', 'demande');
        }
    }

    /**
     * Client titulaire de la commande (connecté ou invité).
     */
    protected function getOrderCustomer(Order $order)
    {
        return new Customer((int) $order->id_customer);
    }

    protected function ajaxFail($message)
    {
        $this->jsonExit(['success' => false, 'message' => $message]);
    }

    /** @var int|null niveau de tampon avant ob_start() de postProcess() */
    protected $rcObLevel;

    protected function jsonExit(array $data)
    {
        $this->unlockOrder();
        if ($this->rcObLevel !== null) {
            while (ob_get_level() > $this->rcObLevel) {
                ob_end_clean();
            }
        }
        header('Content-Type: application/json');
        die(json_encode($data));
    }

    /** @var string|null verrou MySQL tenu sur la commande */
    protected $rcLock;

    /**
     * Sérialise les dépôts d'une même commande (deux onglets, double clic,
     * rejeu) : sans verrou, deux requêtes lisent les mêmes quantités restantes
     * et créent chacune une demande. GET_LOCK est libéré par RELEASE_LOCK ou à
     * la fin de la connexion.
     */
    protected function lockOrder(Order $order)
    {
        $name = 'rc_' . md5(_DB_NAME_ . _DB_PREFIX_) . '_' . (int) $order->id;
        $row = Db::getInstance()->executeS("SELECT GET_LOCK('" . pSQL($name) . "', 10) AS l", true, false);
        if (empty($row[0]['l'])) {
            $this->ajaxFail($this->module->l('Une demande est déjà en cours d\'enregistrement pour cette commande. Merci de patienter quelques secondes puis de réessayer.', 'demande'));
        }
        $this->rcLock = $name;
    }

    protected function unlockOrder()
    {
        if ($this->rcLock !== null) {
            Db::getInstance()->executeS("SELECT RELEASE_LOCK('" . pSQL($this->rcLock) . "') AS l", true, false);
            $this->rcLock = null;
        }
    }

    /**
     * N'écrit qu'une colonne de la demande : ObjectModel::update() réécrirait
     * aussi le statut et annulerait un geste SAV passé entre-temps.
     */
    protected function updateRequestField(RetractationRequest $request, $field, $value)
    {
        $request->$field = $value;
        // pSQL(…, true) : échappement SQL seul, sans le strip_tags de pSQL()
        // qui couperait un texte au premier « < ».
        Db::getInstance()->update('retractation_request', [$field => $value === null ? null : pSQL((string) $value, true)], '`id_retractation_request` = ' . (int) $request->id, 0, true);
    }

    /**
     * Étape qui suit l'enregistrement de la demande (retour natif, photos,
     * accusé PDF, e-mails). La demande existe déjà : un échec ici ne doit pas
     * faire croire au client que sa rétractation n'est pas prise en compte.
     * L'erreur est consignée dans Paramètres avancés > Logs.
     */
    protected function runAfterSave($step, RetractationRequest $request, callable $fn)
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            PrestaShopLogger::addLog(
                sprintf('Rétractation %s, étape « %s » : %s: %s (%s:%d)', $request->reference, $step, get_class($e), $e->getMessage(), basename($e->getFile()), $e->getLine()),
                3,
                null,
                'RetractationRequest',
                (int) $request->id,
                true
            );

            return null;
        }
    }

    /**
     * Lignes de commande encore rétractables, avec quantité max.
     *
     * @return array lignes de $order->getProducts() + clé 'max_qty'
     */
    protected function getReturnableProducts(Order $order, array $remaining)
    {
        $products = [];
        foreach ($order->getProducts() as $product) {
            $max = (int) ($remaining[(int) $product['id_order_detail']] ?? 0);
            if ($max > 0) {
                $product['max_qty'] = $max;
                $products[] = $product;
            }
        }

        return $products;
    }

    /**
     * Formulaire type de rétractation prérempli (annexe art. R221-1 C. conso).
     */
    protected function processForm()
    {
        $order = $this->loadOrderOrFail();
        $eligibility = RetractationRequest::getOrderEligibility($order);
        if ($eligibility['reason'] === 'claimed') {
            $this->ajaxFail($this->module->l('La rétractation de cette commande se fait auprès du vendeur : utilisez le lien de votre e-mail de confirmation de commande.', 'demande'));
        }
        if (!$eligibility['eligible']) {
            $this->ajaxFail($this->ineligibleMessage($eligibility['reason']));
        }

        $customer = $this->getOrderCustomer($order);
        $address = new Address((int) $order->id_address_delivery);
        $invoiceAddress = new Address((int) $order->id_address_invoice);
        $rule = RetractationRules::forOrder($order);

        $this->context->smarty->assign([
            'rc_legal' => $rule['legal'],
            'rc_rule' => $rule,
            'rc_order' => $order,
            'rc_order_date' => Tools::displayDate($order->date_add),
            'rc_delivery_date' => $eligibility['delivered'] ? Tools::displayDate($eligibility['delivery_date']) : null,
            'rc_phase' => $eligibility['shipping_phase'],
            'rc_deadline_text' => $eligibility['deadline_text'],
            'rc_products' => $this->getReturnableProducts($order, $eligibility['remaining']),
            // Produits visés par une exclusion configurée (L221-28) : signalés,
            // pas retirés, le SAV vérifie (descellement, personnalisation…).
            'rc_excluded_ids' => array_map(function ($p) {
                return (int) $p['id_order_detail'];
            }, $eligibility['excluded_products']),
            'rc_customer' => $customer,
            'rc_address' => Validate::isLoadedObject($address) ? $address : $invoiceAddress,
            'rc_shop_name' => Configuration::get('PS_SHOP_NAME'),
            'rc_shop_address' => $this->getShopAddress(),
            'rc_today' => date('d/m/Y'),
            'rc_token' => $this->module->getOrderToken($order),
            'rc_ajax_url' => $this->context->link->getModuleLink('retractationcommande', 'demande', []),
            'rc_allow_photos' => (bool) Configuration::get('RETRACTATION_ALLOW_PHOTOS'),
            'rc_photos_max' => RetractationPhoto::MAX_FILES,
            'rc_photo_max_size' => RetractationPhoto::getMaxFileSize(),
            'rc_photo_max_mo' => round(RetractationPhoto::getMaxFileSize() / 1048576, 1),
            'rc_post_max_size' => RetractationPhoto::getMaxPostSize(),
        ]);

        $this->jsonExit([
            'success' => true,
            'html' => $this->context->smarty->fetch('module:retractationcommande/views/templates/front/modal.tpl'),
        ]);
    }

    /**
     * Confirmation de la rétractation par le client.
     */
    protected function processConfirm()
    {
        $order = $this->loadOrderOrFail();
        // Éligibilité et quantités restantes lues sous verrou, jusqu'à la
        // création du retour natif qui les consomme.
        $this->lockOrder($order);
        $eligibility = RetractationRequest::getOrderEligibility($order);
        if ($eligibility['reason'] === 'claimed') {
            $this->ajaxFail($this->module->l('La rétractation de cette commande se fait auprès du vendeur : utilisez le lien de votre e-mail de confirmation de commande.', 'demande'));
        }
        if (!$eligibility['eligible']) {
            $this->ajaxFail($this->ineligibleMessage($eligibility['reason']));
        }

        // RC-01 : le motif est du texte brut (recopié dans le retour natif).
        // Pas de strip_tags : il tronquait le texte au premier « < » ; toutes les
        // sorties échappent ce champ (retour natif, e-mails, PDF, BO).
        $message = Tools::substr(trim((string) Tools::getValue('rc_message')), 0, 2000);
        if ($message && !Validate::isCleanHtml($message)) {
            $this->ajaxFail($this->module->l('Le message contient des caractères non autorisés.', 'demande'));
        }

        // Sélection produits/quantités, validée contre les quantités restantes.
        $remaining = $eligibility['remaining'];
        $rawQty = Tools::getValue('returnQty');
        $selection = [];
        if (is_array($rawQty)) {
            foreach ($rawQty as $idOrderDetail => $qty) {
                $idOrderDetail = (int) $idOrderDetail;
                $qty = (int) $qty;
                if ($qty <= 0) {
                    continue;
                }
                if ($qty > (int) ($remaining[$idOrderDetail] ?? 0)) {
                    $this->ajaxFail($this->module->l('Quantité demandée supérieure à la quantité rétractable.', 'demande'));
                }
                $selection[$idOrderDetail] = $qty;
            }
        }
        if (!$selection) {
            $this->ajaxFail($this->module->l('Sélectionnez au moins un produit à rétracter.', 'demande'));
        }

        // Snapshot des produits demandés (preuve + affichage BO/PDF/emails).
        // La rétractation est totale si elle couvre toutes les quantités commandées.
        $selectedProducts = [];
        $isFullOrder = true;
        foreach ($order->getProducts() as $product) {
            $idOrderDetail = (int) $product['id_order_detail'];
            $qty = (int) ($selection[$idOrderDetail] ?? 0);
            if ($qty < (int) $product['product_quantity']) {
                $isFullOrder = false;
            }
            if ($qty > 0) {
                $unitPrice = (float) ($product['unit_price_tax_incl'] ?? $product['product_price_wt'] ?? 0);
                $selectedProducts[] = [
                    'id_order_detail' => $idOrderDetail,
                    'product_name' => $product['product_name'],
                    'product_reference' => $product['product_reference'] ?? '',
                    'product_quantity' => $qty,
                    'quantity' => $qty,
                    'unit_price_tax_incl' => $unitPrice,
                    'total_tax_incl' => $unitPrice * $qty,
                ];
            }
        }

        $delivered = $eligibility['delivered'];
        $phase = $eligibility['shipping_phase']; // delivered | shipped | pending
        $deadline = $eligibility['deadline'];

        $request = new RetractationRequest();
        $request->id_shop = (int) $order->id_shop;
        $request->id_order = (int) $order->id;
        $request->id_customer = (int) $order->id_customer;
        $request->reference = RetractationRequest::generateReference();
        $request->status = RetractationRequest::STATUS_PENDING;
        $request->message = $message ?: null;
        $request->products_snapshot = json_encode($selectedProducts, JSON_UNESCAPED_UNICODE);
        $request->delivery_date = $delivered ? $eligibility['delivery_date'] : null;
        $request->shipping_phase = $phase;
        $request->legal_deadline = $deadline ? $deadline->format('Y-m-d H:i:s') : null;
        $request->within_deadline = 1; // bouton visible => dépôt dans la fenêtre légale

        if (!$request->add()) {
            $this->ajaxFail($this->module->l('Impossible d\'enregistrer la demande. Merci de contacter le service client.', 'demande'));
        }
        RetractationWorkflow::logHistory($request->id, '', RetractationRequest::STATUS_PENDING, 0, 'front');
        if ($message !== '') {
            // add() passe le motif dans pSQL(), qui le tronque au premier « < ».
            $this->updateRequestField($request, 'message', $message);
        }

        // Retour natif PrestaShop (SAV > Retours produits), créé après la
        // demande : un échec d'enregistrement ne laisse pas de retour orphelin.
        if (Configuration::get('RETRACTATION_CREATE_ORDER_RETURN')) {
            $this->runAfterSave('retour natif', $request, function () use ($request, $order, $selection) {
                if ($request->createNativeOrderReturn($order, $selection)) {
                    $this->updateRequestField($request, 'id_order_return', (int) $request->id_order_return);
                }
            });
        }
        $this->unlockOrder();

        // Photos jointes par le client (facultatif, jamais bloquant) : validées
        // par le système natif PrestaShop puis re-encodées (purge tout payload).
        if (Configuration::get('RETRACTATION_ALLOW_PHOTOS')) {
            $this->runAfterSave('photos', $request, function () use ($request) {
                $photos = RetractationPhoto::storeUploaded('rc_photos', (int) $request->id);
                if ($photos) {
                    $this->updateRequestField($request, 'photos', json_encode($photos, JSON_UNESCAPED_UNICODE));
                }
            });
        }

        // Accusé de réception PDF (obligatoire : dépôt via le site, L221-21 al.3)
        // Page 2 : rappel des droits (et PDF multi-pages => affiché en icône
        // de pièce jointe par Apple Mail au lieu d'être prévisualisé en ligne).
        // Jeu par groupe (retour commercial) : pas d'accusé légal, un email suffit.
        $rule = RetractationRules::forOrder($order);
        $pdfFilename = null;
        if ($rule['legal']) {
            $pdfFilename = $this->runAfterSave('accusé PDF', $request, function () use ($order, $request, $eligibility, $selectedProducts, $isFullOrder) {
                $pdfHtml = $this->renderAcknowledgmentHtml($order, $request, $eligibility, $selectedProducts, $isFullOrder);
                $pdfRightsHtml = $this->context->smarty->fetch('module:retractationcommande/views/templates/front/pdf-droits.tpl');
                $filename = RetractationPdf::generate($pdfHtml, (int) $request->id, $pdfRightsHtml);
                if ($filename) {
                    $this->updateRequestField($request, 'pdf_filename', $filename);
                }

                return $filename;
            });
        }

        $mailSent = (bool) $this->runAfterSave('e-mails', $request, function () use ($order, $request, $pdfFilename, $selectedProducts, $rule) {
            return $this->sendEmails($order, $request, $pdfFilename, $selectedProducts, $rule['legal']);
        });

        if (!$rule['legal']) {
            $successMessage = $this->module->l('Votre demande de retour a bien été enregistrée sous la référence %s. Une confirmation vous a été envoyée par email. Notre service client va vérifier votre demande et vous transmettre la procédure de retour.', 'demande');
        } elseif ($phase === 'delivered') {
            $successMessage = $this->module->l('Votre rétractation a bien été enregistrée sous la référence %s. Un accusé de réception vous a été envoyé par email. Notre service client va vérifier votre demande et vous transmettre la procédure de retour.', 'demande');
        } elseif ($phase === 'shipped') {
            $successMessage = $this->module->l('Votre rétractation a bien été enregistrée sous la référence %s. Un accusé de réception vous a été envoyé par email. Votre commande étant déjà expédiée, vous pouvez refuser le colis à sa présentation ou, si vous le recevez, suivre la procédure de retour que notre service client va vous transmettre.', 'demande');
        } else {
            $successMessage = $this->module->l('Votre rétractation a bien été enregistrée sous la référence %s. Un accusé de réception vous a été envoyé par email. Votre commande n\'ayant pas encore été expédiée, aucun retour de produit ne sera nécessaire : après vérification, l\'expédition sera annulée et vous serez remboursé(e). Si vous avez déjà reçu votre commande, notre service client vous transmettra la procédure de retour.', 'demande');
        }

        // L'accusé n'est annoncé « envoyé » que si Mail::Send l'a accepté.
        if (!$mailSent) {
            $successMessage = $rule['legal']
                ? $this->module->l('Votre rétractation a bien été enregistrée sous la référence %s. L\'e-mail d\'accusé de réception n\'a pas pu être envoyé pour le moment : conservez cette référence et téléchargez votre accusé de réception ci-dessous. Notre service client reviendra vers vous.', 'demande')
                : $this->module->l('Votre demande de retour a bien été enregistrée sous la référence %s. L\'e-mail de confirmation n\'a pas pu être envoyé pour le moment : conservez cette référence. Notre service client reviendra vers vous.', 'demande');
        }
        $successMessage = sprintf($successMessage, $request->reference);
        if (RetractationPhoto::$lastSkipped > 0) {
            $successMessage .= ' ' . sprintf($this->module->l('%d photo(s) n\'ont pas pu être jointe(s) (format ou poids non accepté) : vous pourrez les transmettre au service client.', 'demande'), RetractationPhoto::$lastSkipped);
        }

        $this->jsonExit([
            'success' => true,
            'message' => $successMessage,
            'pdf_url' => $pdfFilename ? $this->context->link->getModuleLink('retractationcommande', 'demande', [
                'action' => 'pdf',
                'id_order' => (int) $order->id,
                'rtoken' => $this->module->getOrderToken($order),
            ]) : null,
        ]);
    }

    /**
     * Adresse de la boutique sans séparateurs orphelins quand des champs
     * sont vides dans la configuration.
     */
    protected function getShopAddress()
    {
        $line1 = trim(Configuration::get('PS_SHOP_ADDR1') . ' ' . Configuration::get('PS_SHOP_ADDR2'));
        $line2 = trim(Configuration::get('PS_SHOP_CODE') . ' ' . Configuration::get('PS_SHOP_CITY'));

        return implode(', ', array_filter([$line1, $line2]));
    }

    /**
     * Adresse de retour configurée (centre logistique…), si renseignée et
     * distincte de l'adresse boutique. Vide sinon (l'adresse boutique suffit).
     */
    protected function getReturnAddress()
    {
        return RetractationRequest::getReturnAddress();
    }

    /**
     * Chemin du logo boutique pour le PDF (fichier local lisible par TCPDF).
     */
    protected function getShopLogoPath()
    {
        foreach ([Configuration::get('PS_LOGO_MAIL'), Configuration::get('PS_LOGO')] as $logo) {
            if ($logo && file_exists(_PS_IMG_DIR_ . $logo)) {
                return _PS_IMG_DIR_ . $logo;
            }
        }

        return null;
    }

    /**
     * HTML de l'accusé de réception (rendu en PDF).
     */
    protected function renderAcknowledgmentHtml(Order $order, RetractationRequest $request, array $eligibility, array $selectedProducts, $isFullOrder)
    {
        $address = new Address((int) $order->id_address_delivery);
        $currency = new Currency((int) $order->id_currency);

        $productsTotal = 0.0;
        foreach ($selectedProducts as $product) {
            $productsTotal += (float) $product['total_tax_incl'];
        }
        $shipping = (float) $order->total_shipping_tax_incl;
        $paid = (float) $order->total_paid_tax_incl;
        // Sommes réellement versées (L221-24), bons de réduction et livraison
        // offerte déduits. Totale : le total payé. Partielle : produits moins
        // leur part des réductions ; la livraison au prorata reste au SAV.
        if ($isFullOrder) {
            $refundTotal = $paid;
        } else {
            $base = (float) $order->total_products_wt + $shipping;
            $discountShare = $base > 0 ? $productsTotal * (float) $order->total_discounts_tax_incl / $base : 0.0;
            $refundTotal = min($paid, max(0.0, $productsTotal - $discountShare));
        }
        $discountLine = $productsTotal + ($isFullOrder ? $shipping : 0.0) - $refundTotal;

        foreach ($selectedProducts as &$product) {
            $product['unit_price_formatted'] = RetractationRequest::formatPrice((float) $product['unit_price_tax_incl'], $currency);
            $product['total_formatted'] = RetractationRequest::formatPrice((float) $product['total_tax_incl'], $currency);
        }
        unset($product);

        $this->context->smarty->assign([
            'rc_request_ref' => $request->reference,
            'rc_request_date' => RetractationRequest::displayDateTime(date('Y-m-d H:i:s')),
            'rc_is_delivered' => (bool) $eligibility['delivered'],
            'rc_phase' => $eligibility['shipping_phase'],
            'rc_is_full_order' => $isFullOrder,
            'rc_products_total' => RetractationRequest::formatPrice($productsTotal, $currency),
            'rc_shipping_total' => RetractationRequest::formatPrice($shipping, $currency),
            'rc_refund_total' => RetractationRequest::formatPrice($refundTotal, $currency),
            'rc_discount_total' => $discountLine > 0.005 ? RetractationRequest::formatPrice(-$discountLine, $currency) : '',
            'rc_currency' => $currency,
            'rc_order' => $order,
            'rc_order_date' => Tools::displayDate($order->date_add),
            'rc_delivery_date' => $eligibility['delivered'] ? Tools::displayDate($eligibility['delivery_date']) : null,
            'rc_products' => $selectedProducts,
            'rc_customer' => $this->getOrderCustomer($order),
            'rc_address' => $address,
            'rc_message' => $request->message,
            'rc_delay_days' => (int) RetractationDelai::getDelaiJours(),
            // Échappés ici : en front, |escape:'html' ne fait rien quand
            // l'échappement automatique est actif, et nofilter le coupe.
            'rc_message_html' => nl2br(htmlspecialchars((string) $request->message, ENT_QUOTES, 'UTF-8')),
            'rc_return_address_html' => nl2br(htmlspecialchars((string) $this->getReturnAddress(), ENT_QUOTES, 'UTF-8')),
            'rc_logo_path' => $this->getShopLogoPath(),
            'rc_shop_name' => Configuration::get('PS_SHOP_NAME'),
            'rc_shop_address' => $this->getShopAddress(),
            'rc_shop_email' => Configuration::get('PS_SHOP_EMAIL'),
            'rc_return_address' => $this->getReturnAddress(),
        ]);

        return $this->context->smarty->fetch('module:retractationcommande/views/templates/front/pdf-accuse.tpl');
    }

    /**
     * Accusé de réception au client (+ PDF joint) et notification SAV.
     */
    protected function sendEmails(Order $order, RetractationRequest $request, $pdfFilename, array $selectedProducts, $legal = true)
    {
        $customer = $this->getOrderCustomer($order);
        $mailDir = _PS_MODULE_DIR_ . 'retractationcommande/mails/';

        $attachment = null;
        if ($pdfFilename && ($path = RetractationPdf::getPath($pdfFilename))) {
            $attachment = [
                'content' => Tools::file_get_contents($path),
                'name' => 'accuse-reception-retractation-' . $order->reference . '.pdf',
                'mime' => 'application/pdf',
            ];
        }

        $productLines = [];
        foreach ($selectedProducts as $product) {
            $productLines[] = $product['product_quantity'] . ' x ' . $product['product_name'];
        }

        // Textes adaptés aux 3 phases : livré (retour produit), expédié
        // (colis en transit : refus/retour), non expédié (annulation).
        $phase = $request->shipping_phase ?: ((bool) $request->delivery_date ? 'delivered' : 'pending');
        if (!$legal) {
            // Retour commercial (jeu par groupe) : aucune mention légale.
            $nextSteps = $this->module->l('Notre service client va vérifier votre demande selon nos conditions de retour. Si elle est acceptée, la procédure de retour vous sera transmise par email. Merci de ne pas renvoyer le produit avant de l\'avoir reçue.', 'demande');
            $savChecklist = $this->module->l('RETOUR COMMERCIAL (règles du groupe client) — à vérifier selon vos conditions de retour, pas selon le droit de rétractation.', 'demande');
        } elseif ($phase === 'delivered') {
            $nextSteps = sprintf($this->module->l('Notre service client va vérifier l\'éligibilité de votre demande (délai de rétractation de %d jours, exclusions de l\'article L221-28). Si elle est conforme, la procédure de retour vous sera transmise par email, puis le remboursement interviendra au plus tard 14 jours après réception de votre rétractation (il peut être différé jusqu\'à la récupération du bien ou à la preuve de son expédition, la première de ces dates étant retenue). Merci de ne pas renvoyer le produit avant d\'avoir reçu la procédure de retour.', 'demande'), (int) RetractationDelai::getDelaiJours());
            $savChecklist = sprintf($this->module->l('À vérifier : délai de %d jours, exclusions légales (art. L221-28), produits déjà retournés.', 'demande'), (int) RetractationDelai::getDelaiJours());
        } elseif ($phase === 'shipped') {
            $nextSteps = $this->module->l('Votre commande est déjà expédiée et en cours d\'acheminement. Vous pouvez refuser le colis à sa présentation ; si vous le recevez, ne l\'ouvrez pas et attendez la procédure de retour que notre service client vous transmettra après vérification. Le remboursement interviendra au plus tard 14 jours après réception de votre rétractation (il peut être différé jusqu\'à la récupération du bien ou à la preuve de son expédition, la première de ces dates étant retenue).', 'demande');
            $savChecklist = $this->module->l('COMMANDE EXPÉDIÉE (en transit) — le colis est parti : prévoir un refus de colis ou un retour. À vérifier : exclusions légales (art. L221-28). Le délai de rétractation ne démarrera qu\'à la livraison.', 'demande');
        } else {
            $nextSteps = $this->module->l('Votre commande n\'ayant pas encore été expédiée, aucun retour de produit ne sera nécessaire. Après vérification de votre demande par notre service client, l\'expédition sera annulée et la totalité des sommes versées vous sera remboursée au plus tard 14 jours après votre demande, par le même moyen de paiement (art. L221-24). Si vous avez déjà reçu votre commande, notre service client vous transmettra la procédure de retour.', 'demande');
            $savChecklist = $this->module->l('COMMANDE NON EXPÉDIÉE — annulation avant expédition : aucun retour produit attendu. À vérifier : exclusions légales (art. L221-28). Pensez à bloquer l\'expédition avant validation.', 'demande');
        }
        $delivered = ($phase === 'delivered');

        $vars = [
            '{firstname}' => $customer->firstname,
            '{lastname}' => $customer->lastname,
            '{email}' => $customer->email,
            '{request_ref}' => $request->reference,
            '{order_ref}' => $order->reference,
            '{order_date}' => Tools::displayDate($order->date_add),
            '{delivery_date}' => $delivered
                ? Tools::displayDate($request->delivery_date)
                : ($phase === 'shipped'
                    ? $this->module->l('Expédiée, en cours d\'acheminement', 'demande')
                    : $this->module->l('Non expédiée au moment de la demande', 'demande')),
            '{deadline}' => $request->legal_deadline ? Tools::displayDate($request->legal_deadline) : '-',
            '{request_id}' => (int) $request->id,
            '{next_steps}' => $nextSteps,
            '{sav_checklist}' => $savChecklist,
            '{products}' => implode('<br>', array_map('htmlspecialchars', $productLines)),
            '{products_txt}' => implode("\n", $productLines),
            // Date et heure du dépôt : l'accusé doit reprendre le moment de la
            // rétractation (directive 2023/2673, art. 11 bis).
            '{request_date}' => RetractationRequest::displayDateTime($request->date_add ?: date('Y-m-d H:i:s')),

            '{message}' => $request->message ? nl2br(htmlspecialchars($request->message)) : '-',
            '{shop_name}' => Configuration::get('PS_SHOP_NAME'),
        ];

        // 1) Accusé de réception client (retour commercial : confirmation neutre)
        if ($legal) {
            $template = 'retractation_accuse';
            $subject = $this->module->l('Accusé de réception de votre demande de rétractation', 'demande');
        } else {
            $template = 'retour_notification';
            $subject = $this->module->l('Confirmation de votre demande de retour', 'demande');
            $vars['{title}'] = $subject;
            $vars['{intro}'] = sprintf(
                $this->module->l('Nous avons bien reçu votre demande de retour %s concernant la commande %s du %s.', 'demande'),
                $request->reference,
                $order->reference,
                Tools::displayDate($order->date_add)
            );
            $vars['{body}'] = '<p><strong>' . $this->module->l('Produits', 'demande') . '</strong><br>' . $vars['{products}'] . '</p>'
                . ($request->message ? '<p><strong>' . $this->module->l('Motif', 'demande') . '</strong><br>' . $vars['{message}'] . '</p>' : '')
                . '<p>' . $nextSteps . '</p>';
        }
        $idLang = RetractationCommande::getMailLangId((int) $order->id_lang, $template);
        // Phrase sur le PDF joint, dans la langue de l'e-mail, seulement s'il est joint.
        $pdfNotes = [
            'fr' => 'Votre accusé de réception au format PDF est joint à cet email. Conservez-le.',
            'en' => 'Your acknowledgment of receipt (PDF) is attached to this email. Please keep it.',
            'de' => 'Ihre Empfangsbestätigung im PDF-Format ist dieser E-Mail beigefügt. Bitte bewahren Sie sie auf.',
            'es' => 'Su acuse de recibo en formato PDF se adjunta a este correo. Consérvelo.',
            'it' => 'La Sua conferma di ricezione in formato PDF è allegata a questa e-mail. La conservi.',
            'nl' => 'Uw ontvangstbevestiging in pdf-formaat is bij deze e-mail gevoegd. Bewaar deze.',
            'pl' => 'Twoje potwierdzenie odbioru w formacie PDF jest załączone do tej wiadomości. Zachowaj je.',
            'pt' => 'O seu aviso de receção em formato PDF segue em anexo a este e-mail. Conserve-o.',
        ];
        $iso = (string) Language::getIsoById($idLang);
        $vars['{pdf_note}'] = $attachment ? (isset($pdfNotes[$iso]) ? $pdfNotes[$iso] : $pdfNotes['en']) : '';
        $sent = Mail::Send(
            $idLang,
            $template,
            $subject . ' - ' . $order->reference,
            $vars,
            $customer->email,
            $customer->firstname . ' ' . $customer->lastname,
            null,
            null,
            $attachment,
            null,
            $mailDir,
            false,
            (int) $order->id_shop
        );

        // 2) Notification SAV
        $savEmail = Configuration::get('RETRACTATION_SAV_EMAIL') ?: Configuration::get('PS_SHOP_EMAIL');
        if ($savEmail) {
            Mail::Send(
                RetractationCommande::getMailLangId((int) $order->id_lang, 'retractation_sav'),
                'retractation_sav',
                ($legal
                    ? $this->module->l('Nouvelle demande de rétractation à vérifier', 'demande')
                    : $this->module->l('Nouvelle demande de retour commercial à vérifier', 'demande')) . ' - ' . $order->reference,
                $vars,
                $savEmail,
                null,
                null,
                null,
                $attachment,
                null,
                $mailDir,
                false,
                (int) $order->id_shop
            );
        }

        return (bool) $sent;
    }

    /**
     * Téléchargement de l'accusé PDF par le client propriétaire.
     */
    /**
     * Bon de retour pré-rempli de la demande acceptée (lien de l'espace
     * client, de la page rétractation et de l'e-mail de validation).
     */
    protected function processReturnSlip()
    {
        $back = $this->context->link->getModuleLink('retractationcommande', 'formulaire', []);
        $order = new Order((int) Tools::getValue('id_order'));
        $token = Tools::getValue('rtoken');
        if (!Validate::isLoadedObject($order)
            || (int) $order->id_shop !== (int) $this->context->shop->id
            || !is_string($token) || $token === ''
            || !hash_equals($this->module->getOrderToken($order), $token)) {
            Tools::redirect($back);
        }
        $row = RetractationRequest::getByOrder((int) $order->id);
        if (!RetractationRequest::canDownloadReturnSlip($row)) {
            Tools::redirect($back);
        }
        $request = new RetractationRequest((int) $row['id_retractation_request']);
        try {
            $content = RetractationWorkflow::renderReturnSlip($request, $order, new Customer((int) $order->id_customer));
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('Rétractation ' . $request->reference . ', bon de retour (téléchargement) : ' . $e->getMessage(), 3, null, 'RetractationRequest', (int) $request->id, true);
            $content = null;
        }
        if (!$content) {
            Tools::redirect($back);
        }
        RetractationPdf::send($content, 'bon-de-retour-' . $order->reference . '.pdf');
    }

    /**
     * Bon de retour vierge, public : rendu une fois par boutique et par
     * langue, refait quand l'adresse ou les instructions de retour changent.
     */
    protected function processBlankSlip()
    {
        if (!Configuration::get('RETRACTATION_BLANK_SLIP')) {
            Tools::redirect($this->context->link->getModuleLink('retractationcommande', 'formulaire', []));
        }
        $key = json_encode([
            (int) $this->context->shop->id,
            (int) $this->context->language->id,
            (string) Configuration::get('PS_SHOP_NAME'),
            RetractationRequest::getReturnAddress(),
            (string) Configuration::get('RETRACTATION_RETURN_INSTRUCTIONS'),
            $this->module->version,
            (int) @filemtime(_PS_MODULE_DIR_ . 'retractationcommande/views/templates/front/pdf-bon-retour.tpl'),
        ]);
        $prefix = 'bon_retour_vierge_' . (int) $this->context->shop->id . '_' . (int) $this->context->language->id;
        try {
            $content = RetractationPdf::cached($key, $prefix, function () {
                return RetractationWorkflow::renderReturnSlip();
            });
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('Rétractation, bon de retour vierge : ' . $e->getMessage(), 3);
            $content = null;
        }
        if (!$content) {
            Tools::redirect($this->context->link->getModuleLink('retractationcommande', 'formulaire', []));
        }
        RetractationPdf::send($content, 'bon-de-retour.pdf');
    }

    protected function processPdfDownload()
    {
        $order = $this->loadOrderOrFail();
        $row = RetractationRequest::getByOrder((int) $order->id);
        $path = $row ? RetractationPdf::getPath($row['pdf_filename']) : null;

        if (!$path) {
            Tools::redirect('index.php?controller=history');
        }

        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="accuse-reception-retractation-' . $order->reference . '.pdf"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }
}
