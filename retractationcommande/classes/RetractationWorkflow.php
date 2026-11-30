<?php
/**
 * Gestes SAV sur une demande de rétractation : accepter, refuser, marquer
 * remboursée, classer sans suite. Point d'entrée unique du back-office et des modules tiers
 * (Régie Bridge) : mêmes e-mails, même bon de retour PDF, même
 * synchronisation du retour natif, quel que soit l'appelant.
 *
 * Indépendant du contrôleur admin : fonctionne depuis un contrôleur front ou
 * la ligne de commande, l'employé étant passé en paramètre.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/RetractationRequest.php';
require_once __DIR__ . '/RetractationPdf.php';
require_once __DIR__ . '/RetractationPhoto.php';

class RetractationWorkflowException extends Exception
{
    // getMessage() : code stable en snake_case (bad_status, reason_required, reason_invalid, note_invalid, save_failed).
    // Avertissements (état enregistré) dans le tableau renvoyé : mail_failed, pdf_failed, history_failed.
}

class RetractationWorkflow
{
    /** Incrémentée à chaque changement du contrat public (2 : close()). */
    const API_VERSION = 2;

    /**
     * pending → accepted. Commande non expédiée : e-mail d'annulation.
     * Sinon : retour natif « En attente du colis », procédure + bon de retour PDF.
     *
     * @return array ['status' => 'accepted', 'emails' => string[], 'warnings' => string[]]
     *
     * @throws RetractationWorkflowException
     */
    public static function accept(RetractationRequest $request, $idEmployee, $source = 'bo')
    {
        self::useOrderLanguage($request);
        $logged = self::transition($request, RetractationRequest::STATUS_PENDING, RetractationRequest::STATUS_ACCEPTED, $idEmployee, $source);
        $result = self::result($request, $logged);

        // Phase figée au dépôt (repli sur delivery_date pour les anciennes demandes).
        if (self::phase($request) === 'pending') {
            self::sendCustomerEmail(
                $result,
                $request,
                'retractation_annulation',
                self::l('Votre rétractation est validée — commande annulée avant expédition')
            );

            return $result;
        }

        // Livrée ou en cours d'acheminement : procédure de retour.
        $request->setNativeReturnState(RetractationCommande::OR_STATE_WAITING_PACKAGE);

        $order = new Order((int) $request->id_order);
        $customer = new Customer((int) $request->id_customer);

        // Procédure (texte du jeu de règles du client : par défaut ou par
        // groupe) + adresse de retour configurée (centre logistique…) si
        // renseignée — ajoutée au contenu sans toucher aux templates.
        $procedure = (string) RetractationRules::forCustomer((int) $request->id_customer)['procedure_text'];
        $returnAddress = RetractationRequest::getReturnAddress();
        if ($returnAddress !== '') {
            $procedure .= '<p style="margin-top:14px"><strong>' . self::l('Adresse de retour') . ' :</strong><br>'
                . nl2br(htmlspecialchars($returnAddress, ENT_QUOTES, 'UTF-8')) . '</p>';
        }
        // Instructions spécifiques (config) — affichées dans l'e-mail ET sur le bon de retour.
        $instructions = trim((string) Configuration::get('RETRACTATION_RETURN_INSTRUCTIONS'));
        if ($instructions !== '') {
            $procedure .= '<p style="margin-top:14px"><strong>' . self::l('Instructions') . ' :</strong><br>' . $instructions . '</p>';
        }

        // Bon de retour PDF joint + consigne d'impression / collage sur le colis
        // (désactivable en configuration : ni pièce jointe ni encadré).
        $attachment = null;
        if (Configuration::get('RETRACTATION_RETURN_SLIP')
            && Validate::isLoadedObject($order) && Validate::isLoadedObject($customer)) {
            $attachment = self::buildReturnSlipAttachment($request, $order, $customer);
            if (!$attachment) {
                $result['warnings'][] = 'pdf_failed';
            }
        }
        if ($attachment) {
            $procedure .= '<p style="margin-top:14px; padding:10px 12px; border:2px solid #2e7d32; background:#eef5ee; color:#1b4d20;"><strong>'
                . self::l('Un bon de retour est joint à cet e-mail (PDF). Imprimez-le et joignez-le à votre colis : il permet à notre service logistique d\'identifier votre retour rapidement.')
                . '</strong><br>'
                // Lien de secours (pièce jointe bloquée, e-mail lu sur téléphone) :
                // même jeton que les autres liens de la commande.
                . sprintf(
                    self::l('Vous pouvez aussi le télécharger : %s'),
                    '<a href="' . htmlspecialchars(self::returnSlipUrl($order), ENT_QUOTES, 'UTF-8') . '">' . self::l('bon de retour (PDF)') . '</a>'
                )
                . '</p>';
        }

        self::sendCustomerEmail(
            $result,
            $request,
            'retractation_procedure',
            self::l('Votre rétractation est validée — procédure de retour'),
            ['{procedure}' => $procedure],
            $attachment
        );

        return $result;
    }

    /**
     * pending → refused. Motif obligatoire (communiqué au client).
     *
     * @throws RetractationWorkflowException
     */
    public static function refuse(RetractationRequest $request, $reason, $idEmployee, $source = 'bo')
    {
        self::useOrderLanguage($request);
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw new RetractationWorkflowException('reason_required');
        }
        if (!Validate::isCleanHtml($reason)) {
            throw new RetractationWorkflowException('reason_invalid');
        }

        $logged = self::transition($request, RetractationRequest::STATUS_PENDING, RetractationRequest::STATUS_REFUSED, $idEmployee, $source, $reason);
        $result = self::result($request, $logged);
        $request->setNativeReturnState(RetractationCommande::OR_STATE_DENIED);

        self::sendCustomerEmail(
            $result,
            $request,
            'retractation_refus',
            self::l('Votre demande de rétractation'),
            ['{reason}' => nl2br(htmlspecialchars($reason))]
        );

        return $result;
    }

    /**
     * accepted → refunded. Informe le client ; le remboursement réel se fait
     * depuis la commande (remboursement standard/partiel natif).
     *
     * @throws RetractationWorkflowException
     */
    public static function markRefunded(RetractationRequest $request, $idEmployee, $source = 'bo')
    {
        self::useOrderLanguage($request);
        $logged = self::transition($request, RetractationRequest::STATUS_ACCEPTED, RetractationRequest::STATUS_REFUNDED, $idEmployee, $source);
        $result = self::result($request, $logged);
        $request->setNativeReturnState(RetractationCommande::OR_STATE_COMPLETED);

        self::sendCustomerEmail(
            $result,
            $request,
            'retractation_remboursee',
            self::l('Votre rétractation a été remboursée'),
            [
                '{refund_intro}' => self::phase($request) === 'pending'
                    ? self::l('votre commande a été annulée avant expédition, et')
                    : self::l('le produit a été réceptionné et contrôlé, et'),
            ]
        );

        return $result;
    }

    /**
     * pending|accepted → closed. Le client a abandonné sa démarche : aucun
     * e-mail, note interne facultative (historique), retour natif passé en
     * « Procédure close (sans suite) ». La
     * commande redevient libre : le client peut redéposer une demande s'il
     * est encore dans le délai.
     *
     * @return array ['status' => 'closed', 'emails' => [], 'warnings' => string[]]
     *
     * @throws RetractationWorkflowException
     */
    public static function close(RetractationRequest $request, $note, $idEmployee, $source = 'bo')
    {
        $note = trim((string) $note);
        if ($note !== '' && !Validate::isCleanHtml($note)) {
            throw new RetractationWorkflowException('note_invalid');
        }
        $from = (string) $request->status;
        if (!in_array($from, [RetractationRequest::STATUS_PENDING, RetractationRequest::STATUS_ACCEPTED], true)) {
            throw new RetractationWorkflowException('bad_status');
        }

        $logged = self::transition($request, $from, RetractationRequest::STATUS_CLOSED, $idEmployee, $source, null, $note !== '' ? $note : null);
        $result = self::result($request, $logged);
        // État « Procédure close (sans suite) » créé par le module : le client
        // ne lit pas « retour refusé ». Repli sur « Retour refusé » si l'état
        // a été supprimé de la boutique.
        $request->setNativeReturnState(RetractationCommande::getClosedReturnStateId() ?: RetractationCommande::OR_STATE_DENIED);

        return $result;
    }

    /**
     * Chemins absolus des photos jointes par le client (fichiers présents uniquement).
     *
     * @return string[]
     */
    public static function photoPaths(RetractationRequest $request)
    {
        $paths = [];
        $names = json_decode((string) $request->photos, true);
        foreach (is_array($names) ? $names : [] as $name) {
            $path = RetractationPhoto::getPath(basename((string) $name));
            if ($path) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * Chemin absolu de l'accusé de réception PDF, null s'il n'existe pas
     * (retour commercial, TCPDF indisponible au dépôt, fichier supprimé).
     */
    public static function acknowledgmentPdfPath(RetractationRequest $request)
    {
        return RetractationPdf::getPath($request->pdf_filename);
    }

    /**
     * Historique de la demande, du plus ancien au plus récent.
     *
     * @return array[] status_from, status_to, id_employee, employee, source, comment, date_add
     */
    public static function history(RetractationRequest $request)
    {
        try {
            $rows = Db::getInstance()->executeS('
                SELECT h.`status_from`, h.`status_to`, h.`id_employee`,
                       TRIM(CONCAT(IFNULL(e.`firstname`, \'\'), \' \', IFNULL(e.`lastname`, \'\'))) AS `employee`,
                       h.`source`, h.`comment`, h.`date_add`
                FROM `' . _DB_PREFIX_ . 'retractation_request_history` h
                LEFT JOIN `' . _DB_PREFIX_ . 'employee` e ON (e.`id_employee` = h.`id_employee`)
                WHERE h.`id_retractation_request` = ' . (int) $request->id . '
                ORDER BY h.`date_add` ASC, h.`id_retractation_request_history` ASC');
        } catch (Exception $e) {
            $rows = false; // table absente tant que l'upgrade 1.6.0 n'a pas tourné
        }

        // Types stables pour l'appelant : PS 8 rend des chaînes, PS 9 des entiers.
        return array_map(static function ($row) {
            $row['id_employee'] = (int) $row['id_employee'];

            return $row;
        }, is_array($rows) ? $rows : []);
    }

    /**
     * Ajoute une ligne d'historique. Public pour la création côté client
     * ('' → pending, source front). Ne lève jamais : un historique en échec
     * ne doit bloquer ni le dépôt du client ni l'e-mail d'un geste SAV.
     *
     * @return bool
     */
    public static function logHistory($idRequest, $from, $to, $idEmployee, $source, $comment = null)
    {
        $row = [
            'id_retractation_request' => (int) $idRequest,
            'status_from' => pSQL($from),
            'status_to' => pSQL($to),
            'id_employee' => (int) $idEmployee,
            'source' => pSQL($source),
            'date_add' => date('Y-m-d H:i:s'),
        ];
        if ($comment !== null) {
            $row['comment'] = pSQL($comment, true);
        }

        try {
            // $null_values à false : sinon Db::insert() change '' (status_from d'une création) en NULL.
            return (bool) Db::getInstance()->insert('retractation_request_history', $row);
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Change l'état si, et seulement si, la demande est encore dans l'état
     * attendu en base : la condition sur `status` dans l'UPDATE rend le geste
     * sûr face à un double clic ou à deux postes simultanés (BO + Régie).
     *
     * $reason : motif de refus (colonne refusal_reason + historique) ;
     * $comment : note interne, historique seulement.
     *
     * @return bool ligne d'historique écrite
     *
     * @throws RetractationWorkflowException
     */
    protected static function transition(RetractationRequest $request, $from, $to, $idEmployee, $source, $reason = null, $comment = null)
    {
        if (!Validate::isLoadedObject($request) || $request->status !== $from) {
            throw new RetractationWorkflowException('bad_status');
        }

        $now = date('Y-m-d H:i:s');
        $fields = ['status' => pSQL($to), 'date_upd' => $now];
        if ($reason !== null) {
            $fields['refusal_reason'] = pSQL($reason, true); // comme ObjectModel (TYPE_HTML) : garde les sauts de ligne
        }

        $db = Db::getInstance();
        try {
            // PS 8 lève sur une erreur SQL, PS 9 rend false : même issue pour l'appelant.
            $saved = $db->update('retractation_request', $fields, '`id_retractation_request` = ' . (int) $request->id . ' AND `status` = \'' . pSQL($from) . '\'');
        } catch (Exception $e) {
            $saved = false;
        }
        if (!$saved) {
            throw new RetractationWorkflowException('save_failed');
        }
        if ((int) $db->Affected_Rows() !== 1) {
            // Un autre poste est passé entre la lecture et l'écriture.
            throw new RetractationWorkflowException('bad_status');
        }

        // Écriture hors ObjectModel::update() : vider le cache objet, sinon un
        // new RetractationRequest() dans le même processus relit l'ancien état.
        $request->clearCache();
        $request->status = $to;
        $request->date_upd = $now;
        if ($reason !== null) {
            $request->refusal_reason = $reason;
        }

        return self::logHistory($request->id, $from, $to, $idEmployee, $source, $reason !== null ? $reason : $comment);
    }

    protected static function result(RetractationRequest $request, $historyLogged)
    {
        return ['status' => $request->status, 'emails' => [], 'warnings' => $historyLogged ? [] : ['history_failed']];
    }

    protected static function phase(RetractationRequest $request)
    {
        return $request->shipping_phase ?: ($request->delivery_date ? 'delivered' : 'pending');
    }

    protected static function l($string)
    {
        // Langue de la commande : lecture directe du fichier de traduction.
        // Module::l($s, $src, $locale) fusionne ce fichier dans le cache global
        // $_MODULES de PrestaShop, commun à toutes les langues : le reste de la
        // requête (page BO, module appelant) passerait dans cette langue.
        if (self::$mailIso !== null && self::$mailIso !== 'fr') {
            static $files = [];
            $iso = self::$mailIso;
            if (!isset($files[$iso])) {
                $files[$iso] = [];
                $file = _PS_MODULE_DIR_ . 'retractationcommande/translations/' . basename($iso) . '.php';
                // Lu, pas inclus : include marquerait le fichier pour l'include_once
                // de PrestaShop et écrirait le $_MODULE global (déclaré global
                // dans le fichier), d'où la même pollution.
                if (is_file($file) && preg_match_all("/^\\\$_MODULE\\['([^']+)'\\] = '(.*)';\\s*\$/m", (string) file_get_contents($file), $m)) {
                    $files[$iso] = array_combine($m[1], $m[2]);
                }
            }
            // Même clé que Translate::getModuleTranslation (source du contrôleur admin d'origine).
            $key = '<{retractationcommande}prestashop>adminretractationcontroller_' . md5(preg_replace("/\\\\*'/", "\\'", $string));

            return !empty($files[$iso][$key]) ? stripslashes($files[$iso][$key]) : $string;
        }

        static $module = null;
        if ($module === null) {
            $module = Module::getInstanceByName('retractationcommande');
        }

        return $module ? $module->l($string, 'adminretractationcontroller') : $string;
    }

    /** @var string|null langue (iso) des e-mails du geste en cours, celle de la commande */
    protected static $mailIso = null;

    /**
     * Les textes des e-mails (self::l) suivent la langue de la commande.
     */
    protected static function useOrderLanguage(RetractationRequest $request)
    {
        $order = new Order((int) $request->id_order);
        $iso = Language::getIsoById((int) RetractationCommande::getMailLangId((int) $order->id_lang, 'retractation_procedure'));
        self::$mailIso = $iso ? (string) $iso : null;
    }

    /**
     * Envoie l'e-mail client et consigne le résultat dans $result
     * (gabarit dans 'emails' si parti, 'mail_failed' dans 'warnings' sinon).
     */
    protected static function sendCustomerEmail(array &$result, RetractationRequest $request, $template, $subject, array $extraVars = [], $attachment = null)
    {
        $order = new Order((int) $request->id_order);
        $customer = new Customer((int) $request->id_customer);
        if (!Validate::isLoadedObject($order) || !Validate::isLoadedObject($customer)) {
            $result['warnings'][] = 'mail_failed';

            return;
        }

        $vars = array_merge([
            '{firstname}' => $customer->firstname,
            '{lastname}' => $customer->lastname,
            '{order_ref}' => $order->reference,
            '{request_ref}' => $request->reference,
            '{request_id}' => (int) $request->id,
            '{shop_name}' => Configuration::get('PS_SHOP_NAME'),
        ], $extraVars);

        // Retour commercial (jeu par groupe) : un seul template neutre, sans
        // mention du droit de rétractation ; titre, intro et corps selon l'étape.
        if (!RetractationRules::forCustomer((int) $customer->id)['legal']) {
            $refs = [$request->reference, $order->reference];
            switch ($template) {
                case 'retractation_annulation':
                    $subject = self::l('Votre demande de retour est acceptée — commande annulée avant expédition');
                    $intro = vsprintf(self::l('Votre demande %s concernant la commande %s a été acceptée.'), $refs);
                    $body = '<p>' . self::l('Votre commande n\'ayant pas encore été expédiée, aucun retour de produit n\'est nécessaire : l\'expédition est annulée et le remboursement vous sera adressé par le même moyen de paiement.') . '</p>';
                    break;
                case 'retractation_refus':
                    $subject = self::l('Votre demande de retour');
                    $intro = vsprintf(self::l('Votre demande de retour %s concernant la commande %s n\'a pas pu être acceptée.'), $refs);
                    $body = '<p><strong>' . self::l('Motif') . '</strong><br>' . ($vars['{reason}'] ?? '') . '</p>';
                    break;
                case 'retractation_remboursee':
                    $subject = self::l('Votre retour a été remboursé');
                    $intro = vsprintf(self::l('Votre demande de retour %s concernant la commande %s a été remboursée.'), $refs);
                    $body = '<p>' . self::l('Le remboursement a été effectué par le même moyen de paiement que celui de la commande.') . '</p>';
                    break;
                default: // retractation_procedure
                    $subject = self::l('Votre demande de retour est acceptée — procédure de retour');
                    $intro = vsprintf(self::l('Votre demande de retour %s concernant la commande %s a été vérifiée et acceptée.'), $refs);
                    $body = (string) ($vars['{procedure}'] ?? '');
            }
            $template = 'retour_notification';
            $vars['{title}'] = $subject;
            $vars['{intro}'] = $intro;
            $vars['{body}'] = $body;
        }

        $sent = Mail::Send(
            RetractationCommande::getMailLangId((int) $order->id_lang, $template),
            $template,
            $subject . ' - ' . $order->reference,
            $vars,
            $customer->email,
            $customer->firstname . ' ' . $customer->lastname,
            null,
            null,
            $attachment,
            null,
            _PS_MODULE_DIR_ . 'retractationcommande/mails/',
            false,
            (int) $order->id_shop
        );

        if ($sent) {
            $result['emails'][] = $template;
        } else {
            $result['warnings'][] = 'mail_failed';
        }
    }

    /**
     * Bon de retour PDF (à imprimer et joindre au colis), en mémoire.
     * Sans demande : modèle vierge à remplir à la main (nom, commande,
     * produits), avec l'adresse et les instructions de retour de la boutique.
     *
     * @return string|null contenu PDF, null si TCPDF indisponible
     */
    public static function renderReturnSlip(RetractationRequest $request = null, Order $order = null, Customer $customer = null)
    {
        $module = Module::getInstanceByName('retractationcommande');
        if (!$module) {
            return null;
        }
        $blank = $request === null || $order === null || $customer === null;
        $products = $blank ? [] : RetractationRequest::decodeSnapshot($request->products_snapshot);
        $returnAddress = RetractationRequest::getReturnAddress();
        $instructions = trim((string) Configuration::get('RETRACTATION_RETURN_INSTRUCTIONS'));

        Context::getContext()->smarty->assign([
            'rc_blank' => $blank,
            'rc_shop_name' => Configuration::get('PS_SHOP_NAME'),
            'rc_customer_name' => $blank ? '' : trim($customer->firstname . ' ' . $customer->lastname),
            'rc_order_ref' => $blank ? '' : $order->reference,
            'rc_request_ref' => $blank ? '' : $request->reference,
            'rc_date' => $blank ? '' : RetractationRequest::displayDateTime(date('Y-m-d H:i:s')),
            'rc_products' => is_array($products) ? $products : [],
            'rc_return_address' => $returnAddress !== '' ? nl2br(htmlspecialchars($returnAddress, ENT_QUOTES, 'UTF-8')) : '',
            // TCPDF va chercher les <img> distantes depuis le serveur (SSRF) :
            // le PDF ne garde que la mise en forme du texte.
            'rc_instructions' => $instructions !== '' ? strip_tags($instructions, '<p><br><strong><b><em><i><u><ul><ol><li>') : '',
        ]);

        // display() (et non fetch('module:...')) : résolution fiable du template
        // hors contexte front (back-office, ligne de commande).
        $html = $module->display(
            _PS_MODULE_DIR_ . 'retractationcommande/retractationcommande.php',
            'views/templates/front/pdf-bon-retour.tpl'
        );

        return RetractationPdf::render($html, null, 'Bon de retour');
    }

    /**
     * Lien de téléchargement du bon de retour d'une commande (jeton de la
     * commande, comme le formulaire et l'accusé).
     */
    public static function returnSlipUrl(Order $order)
    {
        $module = Module::getInstanceByName('retractationcommande');

        return Context::getContext()->link->getModuleLink('retractationcommande', 'demande', [
            'action' => 'slip',
            'id_order' => (int) $order->id,
            'rtoken' => $module ? $module->getOrderToken($order) : '',
        ], true, null, (int) $order->id_shop);
    }

    /**
     * Bon de retour prêt pour Mail::Send, ou null si indisponible.
     */
    protected static function buildReturnSlipAttachment(RetractationRequest $request, Order $order, Customer $customer)
    {
        try {
            $content = self::renderReturnSlip($request, $order, $customer);
        } catch (Throwable $e) {
            // Le geste SAV et l'e-mail passent sans bon de retour ; la cause est consignée.
            PrestaShopLogger::addLog('Rétractation ' . $request->reference . ', bon de retour PDF : ' . $e->getMessage(), 3, null, 'RetractationRequest', (int) $request->id, true);
            $content = null;
        }
        if (!$content) {
            return null;
        }

        return [
            'content' => $content,
            'name' => 'bon-de-retour-' . $order->reference . '.pdf',
            'mime' => 'application/pdf',
        ];
    }
}
