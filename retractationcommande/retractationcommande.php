<?php
/**
 * Rétractation Commande — Droit de rétractation légal (art. L221-18 s. Code de la consommation,
 * ordonnance n°2026-2 / décret n°2026-3 : fonctionnalité de rétractation en ligne obligatoire
 * à compter du 19 juin 2026).
 *
 * S'appuie sur le système natif de retours produits PrestaShop (OrderReturn)
 * et ajoute la couche légale : fenêtre de 14 jours (départ le lendemain de la
 * livraison, prolongation au 1er jour ouvrable), formulaire type de rétractation
 * (annexe art. R221-1), accusé de réception PDF + email (art. L221-21 al.3),
 * lien visible sur tout le site (footer), parcours invité, liste de vérification SAV.
 *
 * @author    ZM40 — Nicolas Michaud (Magic Garden)
 * @copyright 2026 Nicolas Michaud — ZM40 / Magic Garden
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License version 3.0
 * @link      https://zm40.com/retractation
 *
 * Aide à la mise en conformité : ne constitue pas un conseil juridique.
 * Le marchand reste seul responsable de la conformité de sa boutique.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/classes/RetractationDelai.php';
require_once __DIR__ . '/classes/RetractationRequest.php';
require_once __DIR__ . '/classes/RetractationWorkflow.php';
require_once __DIR__ . '/lib/zm40/Zm40CommonRc.php';

class RetractationCommande extends Module
{
    /** États natifs de ps_order_return_state */
    const OR_STATE_WAITING_CONFIRMATION = 1; // En attente de confirmation
    const OR_STATE_WAITING_PACKAGE = 2;      // En attente du colis
    const OR_STATE_PACKAGE_RECEIVED = 3;     // Colis reçu
    const OR_STATE_DENIED = 4;               // Retour refusé
    const OR_STATE_COMPLETED = 5;            // Retour terminé
    // État ajouté par le module (id variable selon la boutique) : demande classée sans suite.
    const CONFIG_OR_STATE_CLOSED = 'RETRACTATION_OR_STATE_CLOSED';

    public function __construct()
    {
        $this->name = 'retractationcommande';
        $this->tab = 'administration';
        $this->version = '1.7.1';
        $this->author = 'ZM40';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '1.7.6.0', 'max' => '9.99.99'];
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Rétractation de commande (loi 14 jours)');
        $this->description = $this->l('Fonctionnalité de rétractation en ligne (ordonnance n°2026-2) : lien visible sur tout le site, bouton dans l\'espace client pendant le délai légal, parcours invité, formulaire type, accusé de réception PDF, liste de vérification SAV adossée aux retours natifs.');
        $this->confirmUninstall = $this->l('Les demandes de rétractation enregistrées seront conservées en base de données (preuves légales) et retrouvées en cas de réinstallation. Continuer ?');
    }

    public function install()
    {
        return parent::install()
            && $this->installDb()
            && $this->installTab()
            && $this->registerHook('actionFrontControllerSetMedia')
            && $this->registerHook('displayOrderDetail')
            && $this->registerHook('displayFooter')
            && $this->registerHook('displayCustomerAccount')
            && $this->registerHook('moduleRoutes')
            && $this->registerHook('actionAdminReturnListingFieldsModifier')
            && $this->registerHook('actionEmailSendBefore')
            && $this->registerAdminOrderHooks()
            && Configuration::updateValue('RETRACTATION_SAV_EMAIL', Configuration::get('PS_SHOP_EMAIL'))
            && Configuration::updateValue('RETRACTATION_CREATE_ORDER_RETURN', 1)
            && Configuration::updateValue('RETRACTATION_ALLOW_UNDELIVERED', 1)
            && Configuration::updateValue('RETRACTATION_HIDE_NATIVE_FORM', 1)
            && Configuration::updateValue('RETRACTATION_DELAY_DAYS', 14)
            && Configuration::updateValue('RETRACTATION_SHOW_FOOTER_LINK', 1)
            && Configuration::updateValue('RETRACTATION_LINK_LABEL', 'Exercer mon droit de rétractation')
            && Configuration::updateValue('RETRACTATION_EXCLUDED_CATS', '')
            && Configuration::updateValue('RETRACTATION_EXCLUDED_PRODUCTS', '')
            && Configuration::updateValue('RETRACTATION_PROCEDURE_TEXT', $this->getDefaultProcedureText(), true)
            && Configuration::updateValue('RETRACTATION_CUSTOM_CSS', '', true)
            && Configuration::updateValue('RETRACTATION_ALLOW_PHOTOS', 1)
            && Configuration::updateValue('RETRACTATION_RETURN_ADDRESS', '', true)
            && Configuration::updateValue('RETRACTATION_RETURN_INSTRUCTIONS', '', true)
            && Configuration::updateValue('RETRACTATION_RETURN_SLIP', 1)
            && Configuration::updateValue('RETRACTATION_BLANK_SLIP', 1)
            && Configuration::updateValue('RETRACTATION_ATTACH_CGV', 0)
            && Configuration::updateValue('RETRACTATION_CGV_CMS_ID', 0)
            && $this->installDefaultStateMapping()
            && $this->installClosedReturnState();
    }

    /**
     * Id de l'état de retour natif « Procédure close (sans suite) », 0 s'il
     * n'existe plus (supprimé depuis Commandes > Statuts de retour).
     */
    public static function getClosedReturnStateId()
    {
        $id = (int) Configuration::getGlobalValue(self::CONFIG_OR_STATE_CLOSED);

        return ($id && Validate::isLoadedObject(new OrderReturnState($id))) ? $id : 0;
    }

    /**
     * Crée l'état de retour natif affiché au client quand sa demande est
     * classée sans suite : « procédure close », et non « retour refusé ».
     * Idempotent (installation, mise à jour, réinstallation).
     */
    public function installClosedReturnState()
    {
        if (self::getClosedReturnStateId()) {
            return true;
        }
        $names = [
            'fr' => 'Procédure close (sans suite)',
            'en' => 'Procedure closed (no follow-up)',
            'de' => 'Verfahren abgeschlossen (ohne Folge)',
            'es' => 'Procedimiento cerrado (sin continuación)',
            'it' => 'Procedura chiusa (senza seguito)',
            'nl' => 'Procedure gesloten (zonder vervolg)',
            'pl' => 'Procedura zamknięta (bez dalszych działań)',
            'pt' => 'Procedimento encerrado (sem seguimento)',
        ];
        $state = new OrderReturnState();
        $state->color = '#9E9E9E';
        foreach (Language::getLanguages(false) as $lang) {
            $iso = (string) $lang['iso_code'];
            $state->name[(int) $lang['id_lang']] = isset($names[$iso]) ? $names[$iso] : $names['en'];
        }

        return $state->add() && Configuration::updateGlobalValue(self::CONFIG_OR_STATE_CLOSED, (int) $state->id);
    }

    /**
     * Pré-remplit le mapping des statuts par détection automatique
     * (drapeaux natifs + mots-clés) dès l'installation : le module est
     * opérationnel sans configuration manuelle.
     */
    protected function installDefaultStateMapping()
    {
        $map = RetractationRequest::suggestStateMapping();
        Configuration::updateValue('RETRACTATION_DELIVERED_STATES', implode(',', $map['DELIVERED']));
        Configuration::updateValue('RETRACTATION_SHIPPED_STATES', implode(',', $map['SHIPPED']));
        Configuration::updateValue('RETRACTATION_BLOCKED_STATES', implode(',', $map['BLOCKED']));

        return true;
    }

    public function uninstall()
    {
        foreach ([
            'RETRACTATION_SAV_EMAIL', 'RETRACTATION_CREATE_ORDER_RETURN', 'RETRACTATION_ALLOW_UNDELIVERED',
            'RETRACTATION_HIDE_NATIVE_FORM', 'RETRACTATION_DELAY_DAYS', 'RETRACTATION_LINK_LABEL',
            'RETRACTATION_SHOW_FOOTER_LINK', 'RETRACTATION_FOOTER_TARGET', 'RETRACTATION_DELIVERED_STATES', 'RETRACTATION_SHIPPED_STATES', 'RETRACTATION_BLOCKED_STATES',
            'RETRACTATION_EXCLUDED_CATS', 'RETRACTATION_EXCLUDED_PRODUCTS', 'RETRACTATION_PROCEDURE_TEXT',
            'RETRACTATION_CUSTOM_CSS', 'RETRACTATION_ALLOW_PHOTOS', 'RETRACTATION_RETURN_ADDRESS',
            'RETRACTATION_RETURN_INSTRUCTIONS', 'RETRACTATION_RETURN_SLIP', 'RETRACTATION_BLANK_SLIP', 'RETRACTATION_ATTACH_CGV', 'RETRACTATION_CGV_CMS_ID', RetractationRules::CONFIG_KEY,
        ] as $key) {
            Configuration::deleteByName($key);
        }

        // Les tables retractation_request(_history) sont volontairement conservées :
        // les demandes de rétractation sont des preuves légales et doivent
        // survivre à une réinstallation du module. L'état de retour « Procédure
        // close » et sa clé RETRACTATION_OR_STATE_CLOSED aussi : des retours
        // natifs y pointent, et la réinstallation le réutilise.
        return $this->uninstallTab()
            && parent::uninstall();
    }

    protected function installDb()
    {
        return $this->createDbTable() && $this->migrateDbColumns() && self::createHistoryTable();
    }

    protected function createDbTable()
    {
        return Db::getInstance()->execute('
            CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'retractation_request` (
                `id_retractation_request` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `id_shop` INT UNSIGNED NOT NULL DEFAULT 1,
                `id_order` INT UNSIGNED NOT NULL,
                `id_customer` INT UNSIGNED NOT NULL,
                `id_order_return` INT UNSIGNED NOT NULL DEFAULT 0,
                `reference` VARCHAR(16) NOT NULL DEFAULT \'\',
                `status` VARCHAR(32) NOT NULL DEFAULT \'pending\',
                `message` TEXT,
                `refusal_reason` TEXT,
                `products_snapshot` TEXT,
                `delivery_date` DATETIME DEFAULT NULL,
                `shipping_phase` VARCHAR(16) NOT NULL DEFAULT \'pending\',
                `legal_deadline` DATETIME DEFAULT NULL,
                `within_deadline` TINYINT(1) NOT NULL DEFAULT 1,
                `pdf_filename` VARCHAR(255) DEFAULT NULL,
                `photos` TEXT,
                `date_add` DATETIME NOT NULL,
                `date_upd` DATETIME NOT NULL,
                PRIMARY KEY (`id_retractation_request`),
                KEY `id_order` (`id_order`),
                KEY `id_customer` (`id_customer`),
                UNIQUE KEY `reference` (`reference`)
            ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4');
    }

    /**
     * Historique des changements d'état (qui, quand, depuis où). Partagée
     * avec upgrade-1.6.0.php ; conservée à la désinstallation comme les demandes.
     */
    public static function createHistoryTable()
    {
        return Db::getInstance()->execute('
            CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'retractation_request_history` (
                `id_retractation_request_history` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `id_retractation_request` INT UNSIGNED NOT NULL,
                `status_from` VARCHAR(32) NOT NULL,
                `status_to` VARCHAR(32) NOT NULL,
                `id_employee` INT UNSIGNED NOT NULL DEFAULT 0,
                `source` VARCHAR(16) NOT NULL DEFAULT \'bo\',
                `comment` TEXT NULL,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`id_retractation_request_history`),
                KEY `id_retractation_request` (`id_retractation_request`)
            ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4');
    }

    /**
     * Ajoute les colonnes manquantes si la table provient d'une version
     * antérieure du module (la table est conservée à la désinstallation).
     */
    public function migrateDbColumns()
    {
        $columns = Db::getInstance()->executeS('SHOW COLUMNS FROM `' . _DB_PREFIX_ . 'retractation_request`');
        $existing = array_column($columns ?: [], 'Field');

        $migrations = [
            'reference' => 'ALTER TABLE `' . _DB_PREFIX_ . 'retractation_request` ADD `reference` VARCHAR(16) NOT NULL DEFAULT \'\' AFTER `id_order_return`',
            'products_snapshot' => 'ALTER TABLE `' . _DB_PREFIX_ . 'retractation_request` ADD `products_snapshot` TEXT AFTER `refusal_reason`',
            'shipping_phase' => 'ALTER TABLE `' . _DB_PREFIX_ . 'retractation_request` ADD `shipping_phase` VARCHAR(16) NOT NULL DEFAULT \'pending\' AFTER `delivery_date`',
            'photos' => 'ALTER TABLE `' . _DB_PREFIX_ . 'retractation_request` ADD `photos` TEXT AFTER `pdf_filename`',
        ];
        foreach ($migrations as $column => $sql) {
            if (!in_array($column, $existing, true) && !Db::getInstance()->execute($sql)) {
                return false;
            }
        }

        return true;
    }

    protected function installTab()
    {
        $tab = new Tab();
        $tab->class_name = 'AdminRetractation';
        $tab->module = $this->name;
        $tab->active = 1;
        // Sous le menu SAV (Service client)
        $idParent = (int) Tab::getIdFromClassName('AdminParentCustomerThreads');
        $tab->id_parent = $idParent ?: (int) Tab::getIdFromClassName('AdminParentCustomer');
        foreach (Language::getLanguages(false) as $lang) {
            $tab->name[$lang['id_lang']] = ($lang['iso_code'] === 'fr') ? 'Rétractations' : 'Withdrawal requests';
        }

        return (bool) $tab->add();
    }

    protected function uninstallTab()
    {
        $idTab = (int) Tab::getIdFromClassName('AdminRetractation');
        if ($idTab) {
            $tab = new Tab($idTab);

            return (bool) $tab->delete();
        }

        return true;
    }

    protected function getDefaultProcedureText()
    {
        return '<p>Votre demande de rétractation a été validée. Merci de nous retourner le(s) produit(s) '
            . 'complet(s) (accessoires, notices), dans les 14 jours suivant votre rétractation, à l\'adresse suivante :</p>'
            . '<p><strong>' . Configuration::get('PS_SHOP_NAME') . '</strong><br>'
            . trim((string) Configuration::get('PS_SHOP_ADDR1') . ' ' . Configuration::get('PS_SHOP_ADDR2')) . '<br>'
            . Configuration::get('PS_SHOP_CODE') . ' ' . Configuration::get('PS_SHOP_CITY') . '</p>'
            . '<p>Les frais de renvoi restent à votre charge (art. L221-23 du Code de la consommation). '
            . 'Le remboursement intégral (produit + frais de livraison standard) interviendra au plus tard 14 jours '
            . 'après réception de votre rétractation, par le même moyen de paiement ; il peut être différé jusqu\'à la '
            . 'récupération du bien ou à la preuve de son expédition, la première de ces dates étant retenue.</p>';
    }

    /**
     * Clause type à insérer dans les CGV (obligation d'information sur
     * l'existence et l'emplacement de la fonctionnalité — ordonnance n°2026-2).
     */
    public function getCgvClause($iso = 'fr')
    {
        $url = $this->context->link->getModuleLink($this->name, 'formulaire', []);
        $days = (int) RetractationDelai::getDelaiJours();
        $label = Configuration::get('RETRACTATION_LINK_LABEL');

        switch ($iso) {
            case 'en':
                return "Right of withdrawal — online facility\n\n"
                    . "In accordance with articles L221-18 et seq. of the French Consumer Code, you have a period of $days days to withdraw from your "
                    . "order, starting the day after delivery of the goods (or the day after the conclusion of the contract for services). If this period "
                    . "expires on a Saturday, Sunday or public holiday, it is extended until the next working day.\n\n"
                    . "You may exercise this right free of charge, at any time, directly online via the link « $label » available in the footer of every "
                    . "page of the site and in your customer account (My orders), or at the following address: $url. An acknowledgment of receipt will be "
                    . "sent to you immediately by email with a PDF copy.\n\n"
                    . "The right of withdrawal cannot be exercised for the contracts listed in article L221-28 of the French Consumer Code (in particular "
                    . "goods made to the consumer's specifications or clearly personalised, goods liable to deteriorate or expire rapidly, sealed goods "
                    . "unsealed after delivery which cannot be returned for reasons of health protection or hygiene, etc.).\n\n"
                    . "Return costs are borne by the customer. The refund of all sums paid, including standard delivery costs, will be made no later than "
                    . "14 days after we receive your withdrawal, using the same means of payment as the order. We may withhold the refund until we have "
                    . "received the goods back or you have supplied proof of having sent them back, whichever is earlier.";

            case 'es':
                return "Derecho de desistimiento — funcionalidad en línea\n\n"
                    . "De conformidad con los artículos L221-18 y siguientes del Código de Consumo francés, dispone de un plazo de $days días para "
                    . "desistir de su pedido, a partir del día siguiente a la entrega del bien (o del día siguiente a la celebración del contrato en caso "
                    . "de prestación de servicios). Si este plazo finaliza en sábado, domingo o día festivo, se prorroga hasta el primer día hábil "
                    . "siguiente.\n\n"
                    . "Puede ejercer este derecho de forma gratuita, en cualquier momento, directamente en línea a través del enlace « $label » disponible "
                    . "en el pie de página de todas las páginas del sitio y en su cuenta de cliente (Mis pedidos), o en la siguiente dirección: $url. Se le "
                    . "enviará de inmediato un acuse de recibo por correo electrónico, acompañado de un ejemplar en PDF.\n\n"
                    . "El derecho de desistimiento no puede ejercerse para los contratos enumerados en el artículo L221-28 del Código de Consumo francés "
                    . "(en particular bienes confeccionados conforme a sus especificaciones o claramente personalizados, bienes que puedan deteriorarse o "
                    . "caducar con rapidez, bienes desprecintados tras la entrega que no puedan devolverse por razones de higiene o de protección de la "
                    . "salud, etc.).\n\n"
                    . "Los gastos de devolución corren a cargo del cliente. El reembolso de la totalidad de las cantidades abonadas, incluidos los gastos "
                    . "de envío estándar, se efectuará a más tardar 14 días después de recibir su desistimiento, mediante el mismo medio de pago utilizado "
                    . "en el pedido. Podemos retener el reembolso hasta haber recibido el bien o hasta que usted presente la prueba de su devolución, según "
                    . "qué condición se cumpla primero.";

            case 'de':
                return "Widerrufsrecht — Online-Funktion\n\n"
                    . "Gemäß den Artikeln L221-18 ff. des französischen Verbrauchergesetzbuchs haben Sie eine Frist von $days Tagen, um Ihre Bestellung "
                    . "zu widerrufen, ab dem Tag nach der Lieferung der Ware (oder dem Tag nach Vertragsabschluss bei Dienstleistungen). Fällt das "
                    . "Fristende auf einen Samstag, Sonntag oder Feiertag, verlängert sich die Frist bis zum nächsten Werktag.\n\n"
                    . "Sie können dieses Recht kostenlos und jederzeit direkt online über den Link « $label » ausüben, der in der Fußzeile jeder Seite der "
                    . "Website sowie in Ihrem Kundenkonto (Meine Bestellungen) verfügbar ist, oder unter folgender Adresse: $url. Eine Empfangsbestätigung "
                    . "wird Ihnen umgehend per E-Mail mit einem PDF-Exemplar zugesandt.\n\n"
                    . "Das Widerrufsrecht kann für die in Artikel L221-28 des französischen Verbrauchergesetzbuchs aufgeführten Verträge nicht ausgeübt "
                    . "werden (insbesondere nach Kundenspezifikation angefertigte oder eindeutig personalisierte Waren, schnell verderbliche oder "
                    . "ablaufende Waren, nach der Lieferung entsiegelte Waren, die aus Gründen des Gesundheitsschutzes oder der Hygiene nicht "
                    . "zurückgesandt werden können, usw.).\n\n"
                    . "Die Rücksendekosten trägt der Kunde. Die Rückerstattung aller gezahlten Beträge einschließlich der Standard-Versandkosten erfolgt "
                    . "spätestens 14 Tage nach Eingang Ihres Widerrufs über dasselbe Zahlungsmittel wie bei der Bestellung. Wir können die Rückzahlung "
                    . "verweigern, bis wir die Ware zurückerhalten haben oder bis Sie den Nachweis erbracht haben, dass Sie die Ware zurückgesandt haben, "
                    . "je nachdem, welches der frühere Zeitpunkt ist.";

            case 'it':
                return "Diritto di recesso — funzionalità online\n\n"
                    . "Ai sensi degli articoli L221-18 e seguenti del Codice del consumo francese, dispone di un termine di $days giorni per recedere dal "
                    . "Suo ordine, a partire dal giorno successivo alla consegna del bene (o dal giorno successivo alla conclusione del contratto per una "
                    . "prestazione di servizi). Se tale termine scade di sabato, domenica o in un giorno festivo, è prorogato fino al primo giorno "
                    . "lavorativo successivo.\n\n"
                    . "Può esercitare questo diritto gratuitamente, in qualsiasi momento, direttamente online tramite il link « $label » disponibile nel "
                    . "footer di tutte le pagine del sito e nel Suo account cliente (I miei ordini), oppure al seguente indirizzo: $url. Le verrà inviata "
                    . "immediatamente una conferma di ricezione via e-mail, accompagnata da una copia in PDF.\n\n"
                    . "Il diritto di recesso non può essere esercitato per i contratti elencati all'articolo L221-28 del Codice del consumo francese (in "
                    . "particolare beni confezionati secondo le Sue specifiche o chiaramente personalizzati, beni che rischiano di deteriorarsi o scadere "
                    . "rapidamente, beni sigillati aperti dopo la consegna che non possono essere restituiti per motivi di igiene o di protezione della "
                    . "salute, ecc.).\n\n"
                    . "Le spese di restituzione sono a carico del cliente. Il rimborso della totalità delle somme versate, comprese le spese di spedizione "
                    . "standard, sarà effettuato entro 14 giorni dalla ricezione del suo recesso, con lo stesso mezzo di pagamento utilizzato per "
                    . "l'ordine. Possiamo trattenere il rimborso fino al ricevimento dei beni oppure finché lei non abbia dimostrato di averli rispediti, "
                    . "a seconda di quale situazione si verifichi per prima.";

            case 'nl':
                return "Herroepingsrecht — onlinefunctie\n\n"
                    . "Overeenkomstig de artikelen L221-18 e.v. van het Franse consumentenwetboek beschikt u over een termijn van $days dagen om uw "
                    . "bestelling te herroepen, vanaf de dag na de levering van het goed (of de dag na het sluiten van de overeenkomst bij diensten). Als "
                    . "deze termijn afloopt op een zaterdag, zondag of feestdag, wordt hij verlengd tot de eerstvolgende werkdag.\n\n"
                    . "U kunt dit recht kosteloos en op elk moment rechtstreeks online uitoefenen via de link « $label » die beschikbaar is in de "
                    . "voettekst van elke pagina van de site en in uw klantaccount (Mijn bestellingen), of op het volgende adres: $url. Er wordt u "
                    . "onmiddellijk een ontvangstbevestiging per e-mail toegestuurd, vergezeld van een pdf-exemplaar.\n\n"
                    . "Het herroepingsrecht kan niet worden uitgeoefend voor de overeenkomsten genoemd in artikel L221-28 van het Franse "
                    . "consumentenwetboek (met name op maat gemaakte of duidelijk gepersonaliseerde goederen, goederen die snel kunnen bederven of "
                    . "verouderen, na levering ontzegelde goederen die om redenen van gezondheidsbescherming of hygiëne niet kunnen worden teruggestuurd, "
                    . "enz.).\n\n"
                    . "De retourkosten zijn voor rekening van de klant. De terugbetaling van alle betaalde bedragen, inclusief de standaard "
                    . "verzendkosten, vindt plaats uiterlijk 14 dagen na ontvangst van uw herroeping, via hetzelfde betaalmiddel als bij de bestelling. "
                    . "Wij mogen wachten met terugbetalen tot wij de goederen hebben teruggekregen, of tot u heeft aangetoond dat u de goederen heeft "
                    . "teruggezonden, naar gelang welk tijdstip eerst valt.";

            case 'pt':
                return "Direito de livre resolução — funcionalidade online\n\n"
                    . "Nos termos dos artigos L221-18 e seguintes do Código do Consumo francês, dispõe de um prazo de $days dias para resolver a sua "
                    . "encomenda, a contar do dia seguinte à entrega do bem (ou do dia seguinte à celebração do contrato no caso de prestação de "
                    . "serviços). Se este prazo terminar a um sábado, domingo ou feriado, é prorrogado até ao primeiro dia útil seguinte.\n\n"
                    . "Pode exercer este direito gratuitamente, a qualquer momento, diretamente online através da ligação « $label » disponível no rodapé "
                    . "de todas as páginas do site e na sua conta de cliente (As minhas encomendas), ou no seguinte endereço: $url. Ser-lhe-á enviado de "
                    . "imediato um aviso de receção por e-mail, acompanhado de um exemplar em PDF.\n\n"
                    . "O direito de livre resolução não pode ser exercido para os contratos enumerados no artigo L221-28 do Código do Consumo francês (em "
                    . "particular bens feitos segundo as suas especificações ou claramente personalizados, bens suscetíveis de se deteriorarem ou "
                    . "expirarem rapidamente, bens dessselados após a entrega que não possam ser devolvidos por razões de higiene ou de proteção da saúde, "
                    . "etc.).\n\n"
                    . "Os custos de devolução ficam a cargo do cliente. O reembolso da totalidade das quantias pagas, incluindo os custos de envio "
                    . "normais, será efetuado no prazo máximo de 14 dias a contar da receção da sua declaração de livre resolução, através do mesmo meio "
                    . "de pagamento utilizado na encomenda. Podemos reter o reembolso até termos recebido os bens de volta ou até que apresente prova do "
                    . "envio dos bens, consoante o que ocorrer primeiro.";

            case 'pl':
                return "Prawo do odstąpienia — funkcja online\n\n"
                    . "Zgodnie z artykułami L221-18 i następnymi francuskiego Kodeksu konsumenckiego przysługuje Państwu termin $days dni na odstąpienie "
                    . "od zamówienia, liczony od dnia następującego po dostawie towaru (lub od dnia następującego po zawarciu umowy w przypadku "
                    . "świadczenia usług). Jeżeli termin ten upływa w sobotę, niedzielę lub dzień świąteczny, zostaje przedłużony do najbliższego dnia "
                    . "roboczego.\n\n"
                    . "Z prawa tego mogą Państwo skorzystać bezpłatnie, w dowolnym momencie, bezpośrednio online za pośrednictwem linku « $label » "
                    . "dostępnego w stopce każdej strony witryny oraz na koncie klienta (Moje zamówienia), lub pod następującym adresem: $url. "
                    . "Potwierdzenie odbioru zostanie wysłane natychmiast e-mailem wraz z egzemplarzem PDF.\n\n"
                    . "Z prawa do odstąpienia nie można skorzystać w przypadku umów wymienionych w artykule L221-28 francuskiego Kodeksu konsumenckiego (w "
                    . "szczególności towarów wykonanych według specyfikacji konsumenta lub wyraźnie spersonalizowanych, towarów, które mogą szybko ulec "
                    . "zepsuciu lub przeterminowaniu, towarów odpieczętowanych po dostawie, których nie można zwrócić ze względu na ochronę zdrowia lub "
                    . "higienę, itp.).\n\n"
                    . "Koszty odesłania ponosi klient. Zwrot wszystkich wpłaconych kwot, w tym standardowych kosztów dostawy, zostanie dokonany "
                    . "najpóźniej w ciągu 14 dni od otrzymania oświadczenia o odstąpieniu, tym samym sposobem płatności, który został użyty przy "
                    . "zamówieniu. Możemy wstrzymać się ze zwrotem płatności do czasu otrzymania towaru z powrotem lub dostarczenia przez Państwa dowodu "
                    . "jego odesłania, w zależności od tego, które zdarzenie nastąpi wcześniej.";

            default:
                return "Droit de rétractation — fonctionnalité en ligne\n\n"
                    . "Conformément aux articles L221-18 et suivants du Code de la consommation, vous disposez d'un délai de $days jours pour vous "
                    . "rétracter de votre commande, à compter du lendemain de la livraison du bien (ou du lendemain de la conclusion du contrat pour une "
                    . "prestation de services). Si ce délai expire un samedi, un dimanche ou un jour férié, il est prolongé jusqu'au premier jour ouvrable "
                    . "suivant.\n\n"
                    . "Vous pouvez exercer ce droit gratuitement, à tout moment, directement en ligne via le lien « $label » accessible en pied de page de "
                    . "toutes les pages du site ainsi que depuis votre espace client (Mes commandes), ou à l'adresse suivante : $url. Un accusé de "
                    . "réception vous sera adressé immédiatement par email, accompagné d'un exemplaire PDF.\n\n"
                    . "Le droit de rétractation ne peut être exercé pour les contrats listés à l'article L221-28 du Code de la consommation (notamment "
                    . "biens confectionnés selon vos spécifications ou nettement personnalisés, biens susceptibles de se détériorer ou de se périmer "
                    . "rapidement, biens descellés après la livraison ne pouvant être renvoyés pour des raisons d'hygiène ou de protection de la santé, "
                    . "etc.).\n\n"
                    . "Les frais de renvoi du bien restent à votre charge. Le remboursement de la totalité des sommes versées, y compris les frais de "
                    . "livraison standard, interviendra au plus tard 14 jours après réception de votre rétractation, par le même moyen de paiement que "
                    . "celui utilisé pour la commande. Nous pouvons différer le remboursement jusqu'à la récupération du bien ou jusqu'à ce que vous "
                    . "ayez fourni la preuve de son expédition, la première de ces dates étant retenue.";
        }
    }

    /* ------------------------------------------------------------------ */
    /* Configuration BO                                                    */
    /* ------------------------------------------------------------------ */

    public function getContent()
    {
        $output = '';

        if (Tools::isSubmit('submitRetractationConfig')) {
            $email = trim((string) Tools::getValue('RETRACTATION_SAV_EMAIL'));
            $days = (int) Tools::getValue('RETRACTATION_DELAY_DAYS');
            if ($email && !Validate::isEmail($email)) {
                $output .= $this->displayError($this->l('Adresse email SAV invalide.'));
            } elseif ($days < 14) {
                $output .= $this->displayError($this->l('Le délai ne peut pas être inférieur au minimum légal de 14 jours.'));
            } else {
                Configuration::updateValue('RETRACTATION_SAV_EMAIL', $email);
                Configuration::updateValue('RETRACTATION_DELAY_DAYS', $days);
                Configuration::updateValue('RETRACTATION_LINK_LABEL', trim((string) Tools::getValue('RETRACTATION_LINK_LABEL')) ?: 'Exercer mon droit de rétractation');
                Configuration::updateValue('RETRACTATION_SHOW_FOOTER_LINK', (int) Tools::getValue('RETRACTATION_SHOW_FOOTER_LINK'));
                Configuration::updateValue('RETRACTATION_FOOTER_TARGET', trim(strip_tags((string) Tools::getValue('RETRACTATION_FOOTER_TARGET'))));
                Configuration::updateValue('RETRACTATION_CREATE_ORDER_RETURN', (int) Tools::getValue('RETRACTATION_CREATE_ORDER_RETURN'));
                Configuration::updateValue('RETRACTATION_ALLOW_UNDELIVERED', (int) Tools::getValue('RETRACTATION_ALLOW_UNDELIVERED'));
                Configuration::updateValue('RETRACTATION_HIDE_NATIVE_FORM', (int) Tools::getValue('RETRACTATION_HIDE_NATIVE_FORM'));
                // Catégories : sélecteur natif PrestaShop (arbre à cases) → tableau categoryBox.
                $excludedCats = Tools::getValue('categoryBox');
                $excludedCats = is_array($excludedCats) ? implode(',', array_filter(array_map('intval', $excludedCats))) : '';
                Configuration::updateValue('RETRACTATION_EXCLUDED_CATS', $excludedCats);
                // Produits : widget autocomplete → champ caché CSV d'IDs.
                Configuration::updateValue('RETRACTATION_EXCLUDED_PRODUCTS', $this->sanitizeIdList(Tools::getValue('RETRACTATION_EXCLUDED_PRODUCTS')));
                Configuration::updateValue('RETRACTATION_PROCEDURE_TEXT', Tools::getValue('RETRACTATION_PROCEDURE_TEXT'), true);
                Configuration::updateValue('RETRACTATION_CUSTOM_CSS', Tools::getValue('RETRACTATION_CUSTOM_CSS'), true);
                Configuration::updateValue('RETRACTATION_ALLOW_PHOTOS', (int) Tools::getValue('RETRACTATION_ALLOW_PHOTOS'));
                Configuration::updateValue('RETRACTATION_RETURN_ADDRESS', Tools::getValue('RETRACTATION_RETURN_ADDRESS'), true);
                Configuration::updateValue('RETRACTATION_RETURN_INSTRUCTIONS', Tools::getValue('RETRACTATION_RETURN_INSTRUCTIONS'), true);
                Configuration::updateValue('RETRACTATION_RETURN_SLIP', (int) Tools::getValue('RETRACTATION_RETURN_SLIP'));
                Configuration::updateValue('RETRACTATION_BLANK_SLIP', (int) Tools::getValue('RETRACTATION_BLANK_SLIP'));
                Configuration::updateValue('RETRACTATION_ATTACH_CGV', (int) Tools::getValue('RETRACTATION_ATTACH_CGV'));
                Configuration::updateValue('RETRACTATION_CGV_CMS_ID', (int) Tools::getValue('RETRACTATION_CGV_CMS_ID'));
                $output .= $this->displayConfirmation($this->l('Configuration enregistrée.'));
            }
        }

        if (Tools::isSubmit('submitRetractationMapping')) {
            $delivered = array_map('intval', (array) Tools::getValue('RETRACTATION_DELIVERED_STATES', []));
            $shipped = array_map('intval', (array) Tools::getValue('RETRACTATION_SHIPPED_STATES', []));
            $blocked = array_map('intval', (array) Tools::getValue('RETRACTATION_BLOCKED_STATES', []));
            // Exclusivité : bloquant > livré > expédié.
            $delivered = array_values(array_diff($delivered, $blocked));
            $shipped = array_values(array_diff($shipped, $blocked, $delivered));
            Configuration::updateValue('RETRACTATION_DELIVERED_STATES', implode(',', $delivered));
            Configuration::updateValue('RETRACTATION_SHIPPED_STATES', implode(',', $shipped));
            Configuration::updateValue('RETRACTATION_BLOCKED_STATES', implode(',', $blocked));
            $output .= $this->displayConfirmation($this->l('Mapping des statuts enregistré.'));
        }

        if (Tools::isSubmit('submitRetractationGroups')) {
            $output .= $this->processGroupsSubmit();
        }

        if (Tools::isSubmit('submitRetractationNet')) {
            Configuration::updateValue('ZM40_NET_ENABLED', (int) Tools::getValue('ZM40_NET_ENABLED'));
            $output .= $this->displayConfirmation($this->l('Réglages enregistrés.'));
        }

        // Sauvegarde = bon moment pour rafraîchir le feed ZM40 (UX : un nouveau
        // module publié apparaît dès la prochaine ouverture).
        if (Tools::isSubmit('submitRetractationConfig') || Tools::isSubmit('submitRetractationMapping') || Tools::isSubmit('submitRetractationGroups') || Tools::isSubmit('submitRetractationNet')) {
            Zm40CommonRc::clearFeedCache();
        }

        $activeTab = 'rc-tab-config';
        if (Tools::isSubmit('submitRetractationMapping')) {
            $activeTab = 'rc-tab-mapping';
        } elseif (Tools::isSubmit('submitRetractationGroups')) {
            $activeTab = 'rc-tab-groups';
        } elseif (Tools::isSubmit('submitRetractationNet')) {
            $activeTab = 'rc-tab-modules';
        }

        return $output
            . $this->renderAdminHeader()
            . $this->renderUpdateNotice()
            . $this->renderTabs($activeTab)
            . $this->renderCredits();
    }

    /**
     * Header standard ZM40 (zm40-ah) — bandeau dégradé commun à tous les modules
     * ZM40 pour une identité visuelle homogène. Seule la couleur dominante change
     * par module (Rétractation : vert, cohérent avec l'accent du module).
     */
    protected function renderAdminHeader()
    {
        $shop = htmlspecialchars((string) Configuration::get('PS_SHOP_NAME'), ENT_QUOTES, 'UTF-8');
        $name = htmlspecialchars((string) $this->displayName, ENT_QUOTES, 'UTF-8');
        $sub  = htmlspecialchars($this->l('Droit de rétractation 14 jours — conformité PrestaShop (ordonnance n°2026-2)'), ENT_QUOTES, 'UTF-8');
        $ver  = htmlspecialchars((string) $this->version, ENT_QUOTES, 'UTF-8');
        $c1 = '#2e7d32';
        $c2 = '#1b4d20';

        return <<<HTML
<style>
.zm40-ah { background: linear-gradient(135deg, {$c1} 0%, {$c2} 100%); color: #fff; padding: 28px 32px; border-radius: 8px; margin-bottom: 24px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 16px; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; }
.zm40-ah * { box-sizing: border-box; }
.zm40-ah h2 { margin: 0; font-size: 22px; font-weight: 600; color: #fff; line-height: 1.2; }
.zm40-ah-sub { opacity: 0.85; font-size: 13px; margin-top: 4px; color: #fff; }
.zm40-ah-badge { background: rgba(255,255,255,0.2); padding: 6px 14px; border-radius: 20px; font-size: 12px; font-weight: 500; color: #fff; white-space: nowrap; }
</style>
<div class="zm40-ah">
    <div>
        <h2>{$name}</h2>
        <div class="zm40-ah-sub">{$sub} &middot; v{$ver}</div>
    </div>
    <span class="zm40-ah-badge">{$shop}</span>
</div>
HTML;
    }

    /**
     * Notice de mise à jour (notify-only) — affichée si une version supérieure est
     * disponible sur GitHub. Fail-silent : aucune notice si réseau OFF.
     */
    protected function renderUpdateNotice()
    {
        $u = Zm40CommonRc::checkUpdate('retractationcommande', $this->version);
        if (!$u || empty($u['available'])) {
            return '';
        }
        $css = '<link rel="stylesheet" href="' . $this->_path . 'views/css/zm40-common.css">';
        $latest = htmlspecialchars((string) $u['latest'], ENT_QUOTES, 'UTF-8');
        $url = htmlspecialchars((string) $u['url'], ENT_QUOTES, 'UTF-8');
        $msg = htmlspecialchars(sprintf($this->l('Une nouvelle version du module est disponible : %s.'), $latest), ENT_QUOTES, 'UTF-8');
        $view = htmlspecialchars($this->l('Voir la release →'), ENT_QUOTES, 'UTF-8');

        return $css . '<div class="zm40-update-notice"><span>' . $msg . '</span>'
            . '<a href="' . $url . '" target="_blank" rel="noopener">' . $view . '</a></div>';
    }

    /**
     * Onglet « Modules ZM40 » : la liste des autres modules ZM40 (servie depuis
     * le cache quand le réseau est coupé), puis l'interrupteur réseau.
     */
    protected function renderEcosystem()
    {
        $modules = Zm40CommonRc::modulesFeed('retractationcommande');
        if (empty($modules)) {
            $list = '<div class="panel"><p class="text-muted">' . $this->l('Aucun module à afficher pour le moment.') . '</p></div>';
        } else {
            $this->context->smarty->assign(array('zm40_modules' => $modules));
            $list = '<link rel="stylesheet" href="' . $this->_path . 'views/css/zm40-common.css">'
                . $this->display(__FILE__, 'views/templates/admin/_partials/zm40_modules.tpl');
        }

        return $list . $this->renderNetForm();
    }

    /**
     * Interrupteur réseau ZM40_NET_ENABLED (partagé par tous les modules ZM40).
     */
    protected function renderNetForm()
    {
        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->submit_action = 'submitRetractationNet';
        $helper->fields_value = ['ZM40_NET_ENABLED' => Zm40CommonRc::isNetEnabled() ? 1 : 0];

        return $helper->generateForm([['form' => [
            'legend' => ['title' => $this->l('Mises à jour et modules ZM40'), 'icon' => 'icon-globe'],
            'input' => [[
                'type' => 'switch',
                'label' => $this->l('Vérifier les mises à jour et actualiser la liste des modules ZM40'),
                'name' => 'ZM40_NET_ENABLED',
                'desc' => $this->l('Une fois par jour au plus, une requête anonyme vers zm40.com met la liste à jour et GitHub donne la dernière version. Désactivé, la liste reste affichée telle quelle. Aucune donnée de la boutique n\'est transmise.'),
                'is_bool' => true,
                'values' => [
                    ['id' => 'zm40_net_on', 'value' => 1, 'label' => $this->l('Oui')],
                    ['id' => 'zm40_net_off', 'value' => 0, 'label' => $this->l('Non')],
                ],
            ]],
            'submit' => ['title' => $this->l('Enregistrer'), 'name' => 'submitRetractationNet'],
        ]]]);
    }

    /**
     * Onglet "Mapping des statuts" : matrice interactive (un statut par ligne,
     * deux rôles en colonnes) + remplissage automatique dynamique.
     */
    protected function renderMappingTab()
    {
        $states = RetractationRequest::getOrderStatesWithMeta();
        $deliveredSel = RetractationRequest::getMappedStates('RETRACTATION_DELIVERED_STATES');
        $shippedSel = RetractationRequest::getMappedStates('RETRACTATION_SHIPPED_STATES');
        $blockedSel = RetractationRequest::getMappedStates('RETRACTATION_BLOCKED_STATES');
        $suggestion = RetractationRequest::suggestStateMapping();

        $roles = [
            'DELIVERED' => ['label' => $this->l('Livré (démarre le délai 14 j)'), 'sel' => $deliveredSel],
            'SHIPPED' => ['label' => $this->l('Expédié (colis parti, non encore livré)'), 'sel' => $shippedSel],
            'BLOCKED' => ['label' => $this->l('Bloquant (aucune rétractation)'), 'sel' => $blockedSel],
        ];

        $action = AdminController::$currentIndex . '&configure=' . $this->name . '&token=' . Tools::getAdminTokenLite('AdminModules');

        $html = '<form method="post" action="' . $action . '" id="rc-mapping-form">';
        $html .= '<div class="alert alert-info">'
            . '<p>' . $this->l('Associez chaque statut de commande à un rôle, pour coller au workflow de votre boutique. Le remplissage automatique analyse les drapeaux natifs et le nom de chaque statut.') . '</p>'
            . '<ul class="rc-map-help">'
            . '<li>' . $this->l('« Livré » fait démarrer le délai légal de 14 jours, en complément du drapeau natif de PrestaShop.') . '</li>'
            . '<li>' . $this->l('« Expédié » ne vise que les statuts où le colis a réellement quitté l\'entrepôt sans être encore livré : le client est alors invité à refuser le colis à sa présentation, ou à le renvoyer sans l\'ouvrir.') . '</li>'
            . '<li>' . $this->l('« Bloquant » masque le bouton de rétractation, en plus des états annulé / remboursé / erreur, toujours bloquants.') . '</li>'
            . '<li>' . $this->l('Les statuts antérieurs à l\'expédition (paiement accepté, en cours de préparation…) ne se cochent dans aucune colonne. La rétractation y reste possible — c\'est l\'option « Autoriser avant livraison », active par défaut — et le module la traite comme une annulation : aucun retour de marchandise, et le client est informé que l\'expédition sera annulée puis intégralement remboursée.') . '</li>'
            . '</ul>'
            . '</div>';

        $html .= '<div class="rc-map-toolbar">'
            . '<button type="button" class="btn btn-default" id="rc-map-auto"><i class="icon-magic"></i> ' . $this->l('Remplissage automatique') . '</button> '
            . '<button type="button" class="btn btn-default" id="rc-map-reset"><i class="icon-eraser"></i> ' . $this->l('Tout décocher') . '</button> '
            . '<input type="text" id="rc-map-search" class="rc-map-search" placeholder="' . $this->l('Filtrer par nom ou ID…') . '"> '
            . '<span id="rc-map-summary" class="rc-map-summary"></span>'
            . '</div>';

        $html .= '<table class="table rc-map-table"><thead><tr><th>' . $this->l('Statut de commande') . '</th>';
        foreach ($roles as $r) {
            $html .= '<th class="rc-map-col">' . $r['label'] . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        foreach ($states as $s) {
            $id = (int) $s['id_state'];
            $flags = [];
            if ($s['paid']) { $flags[] = 'paid'; }
            if ($s['shipped']) { $flags[] = 'shipped'; }
            if ($s['delivery']) { $flags[] = 'delivery'; }
            $flagsTxt = $flags ? '<span class="rc-map-flags">' . implode(' · ', $flags) . '</span>' : '';

            $html .= '<tr data-search="' . $id . ' ' . Tools::strtolower(htmlspecialchars($s['name'])) . '">'
                . '<td class="rc-map-state">'
                . '<span class="rc-map-dot" style="background:' . htmlspecialchars($s['color']) . '"></span>'
                . '<span class="rc-map-id">#' . $id . '</span> '
                . htmlspecialchars($s['name'])
                . ' <span class="rc-map-count" title="' . $this->l('commandes sur 12 mois') . '">' . (int) $s['count'] . '</span>'
                . $flagsTxt
                . '</td>';
            foreach ($roles as $key => $r) {
                $checked = in_array($id, $r['sel'], true) ? ' rc-on' : '';
                $html .= '<td class="rc-map-col">'
                    . '<button type="button" class="rc-map-cell' . $checked . '" data-role="' . $key . '" data-state="' . $id . '"><i class="icon-check"></i></button>'
                    . '<input type="checkbox" class="rc-map-cb" name="RETRACTATION_' . $key . '_STATES[]" value="' . $id . '"' . ($checked ? ' checked' : '') . ' style="display:none" data-role="' . $key . '" data-state="' . $id . '">'
                    . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';

        $html .= '<div class="panel-footer"><button type="submit" name="submitRetractationMapping" class="btn btn-default pull-right">'
            . '<i class="process-icon-save"></i> ' . $this->l('Enregistrer') . '</button></div>';
        $html .= '</form>';

        // Suggestion dynamique exposée au JS pour le bouton "Remplissage automatique".
        $html .= '<script type="text/javascript">var rcMapSuggestion = ' . json_encode($suggestion) . ';</script>';
        $html .= $this->renderMappingAssets();

        return $html;
    }

    /**
     * Styles + comportement JS de la matrice de mapping (autonomes, BO).
     */
    protected function renderMappingAssets()
    {
        $txtSummary = $this->l('%mapped% statut(s) mappé(s), %ignored% ignoré(s)');
        $txtConflict = $this->l('%n% conflit(s) : un statut ne peut appartenir qu\'à un seul rôle.');

        return '
<style>
.rc-map-toolbar{margin-bottom:12px;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.rc-map-help{margin:8px 0 0;padding-left:18px}
.rc-map-help li{margin-bottom:4px}
.rc-map-search{height:32px;border:1px solid #ccc;border-radius:4px;padding:0 10px;min-width:220px}
.rc-map-summary{color:#555;font-size:13px;margin-left:auto}
.rc-map-summary .rc-map-conflict{color:#c0392b;font-weight:bold}
.rc-map-table td,.rc-map-table th{vertical-align:middle!important}
.rc-map-col{text-align:center;width:170px}
.rc-map-state{font-size:13px}
.rc-map-dot{display:inline-block;width:11px;height:11px;border-radius:50%;margin-right:6px;vertical-align:middle;border:1px solid rgba(0,0,0,.15)}
.rc-map-id{color:#888;font-weight:600;margin-right:2px}
.rc-map-count{display:inline-block;background:#eef;color:#46a;border-radius:10px;padding:0 8px;font-size:11px;margin-left:6px}
.rc-map-flags{display:inline-block;margin-left:8px;font-size:11px;color:#999}
.rc-map-cell{width:34px;height:34px;border:1px solid #ccd;border-radius:6px;background:#fff;color:transparent;cursor:pointer;transition:all .12s}
.rc-map-cell:hover{border-color:#2e7d32}
.rc-map-cell.rc-on{background:#2e7d32;border-color:#2e7d32;color:#fff}
.rc-map-cell.rc-on[data-role=SHIPPED]{background:#1565c0;border-color:#1565c0}
.rc-map-cell.rc-on[data-role=BLOCKED]{background:#c0392b;border-color:#c0392b}
.rc-map-cell.rc-conflict{box-shadow:0 0 0 3px #e67e22}
</style>
<script type="text/javascript">
(function(){
  var form=document.getElementById("rc-mapping-form");
  if(!form)return;
  function cells(){return form.querySelectorAll(".rc-map-cell");}
  function setCell(btn,on){btn.classList.toggle("rc-on",on);var cb=btn.parentNode.querySelector(".rc-map-cb");if(cb)cb.checked=on;}
  function summary(){
    var rows=form.querySelectorAll("tbody tr"),mapped=0,ignored=0,conflicts=0;
    rows.forEach(function(r){
      var on=r.querySelectorAll(".rc-map-cell.rc-on");
      r.querySelectorAll(".rc-map-cell").forEach(function(c){c.classList.remove("rc-conflict")});
      // Un statut ne doit appartenir qu\'a un seul role.
      if(on.length>1){conflicts++;on.forEach(function(c){c.classList.add("rc-conflict")});}
      if(on.length===0)ignored++;else mapped++;
    });
    var s=' . json_encode($txtSummary) . '.replace("%mapped%",mapped).replace("%ignored%",ignored);
    if(conflicts>0)s+=" — <span class=\"rc-map-conflict\">"+' . json_encode($txtConflict) . '.replace("%n%",conflicts)+"</span>";
    var el=document.getElementById("rc-map-summary");if(el)el.innerHTML=s;
  }
  form.addEventListener("click",function(e){
    var btn=e.target.closest(".rc-map-cell");if(!btn)return;
    e.preventDefault();setCell(btn,!btn.classList.contains("rc-on"));summary();
  });
  var auto=document.getElementById("rc-map-auto");
  if(auto)auto.addEventListener("click",function(){
    if(typeof rcMapSuggestion==="undefined")return;
    cells().forEach(function(btn){
      var role=btn.dataset.role,sid=parseInt(btn.dataset.state,10);
      var on=(rcMapSuggestion[role]||[]).indexOf(sid)>-1;setCell(btn,on);
    });summary();
  });
  var reset=document.getElementById("rc-map-reset");
  if(reset)reset.addEventListener("click",function(){cells().forEach(function(b){setCell(b,false)});summary();});
  var search=document.getElementById("rc-map-search");
  if(search)search.addEventListener("input",function(){
    var q=this.value.toLowerCase().trim();
    form.querySelectorAll("tbody tr").forEach(function(r){
      r.style.display=(!q||(r.dataset.search||"").indexOf(q)>-1)?"":"none";
    });
  });
  summary();
})();
</script>';
    }

    /**
     * Conteneur à onglets : Configuration · Mapping des statuts · Clause CGV.
     */
    protected function renderTabs($activeTab = 'rc-tab-config')
    {
        $tabs = [
            ['id' => 'rc-tab-config', 'label' => $this->l('Configuration'), 'icon' => 'icon-cogs', 'content' => $this->renderConfigForm()],
            ['id' => 'rc-tab-mapping', 'label' => $this->l('Mapping des statuts'), 'icon' => 'icon-sitemap', 'content' => $this->renderMappingTab()],
            ['id' => 'rc-tab-groups', 'label' => $this->l('Règles par groupe'), 'icon' => 'icon-group', 'content' => $this->renderGroupsTab()],
            ['id' => 'rc-tab-cgv', 'label' => $this->l('Clause CGV'), 'icon' => 'icon-file-text', 'content' => $this->renderCgvPanel()],
            ['id' => 'rc-tab-modules', 'label' => $this->l('Modules ZM40'), 'icon' => 'icon-th-large', 'content' => $this->renderEcosystem()],
        ];

        $nav = '<ul class="nav nav-tabs" id="rc-config-tabs">';
        $panes = '<div class="tab-content" style="padding-top:15px;">';
        foreach ($tabs as $t) {
            $active = $t['id'] === $activeTab ? ' active' : '';
            $nav .= '<li class="' . trim($active) . '"><a href="#' . $t['id'] . '" data-toggle="tab"><i class="' . $t['icon'] . '"></i> ' . $t['label'] . '</a></li>';
            $panes .= '<div class="tab-pane' . $active . '" id="' . $t['id'] . '">' . $t['content'] . '</div>';
        }
        $nav .= '</ul>';
        $panes .= '</div>';

        return '<div class="panel">' . $nav . $panes . '</div>';
    }

    /**
     * Encart de crédit / branding affiché en bas de la page de configuration.
     * Rappelle l'auteur, la licence et le disclaimer (aide à la conformité,
     * pas un conseil juridique).
     */
    protected function renderCredits()
    {
        return '
        <div class="panel">
            <div class="panel-heading"><i class="icon-leaf"></i> ZM40</div>
            <div class="row">
                <div class="col-lg-8">
                    <p>' . $this->l('Module gratuit édité par') . ' <strong>ZM40</strong> — '
                        . '<a href="https://zm40.com/retractation/" target="_blank" rel="noopener">zm40.com</a>. '
                        . $this->l('Distribué sous licence OSL 3.0 (libre d\'utilisation, de modification et de redistribution).') . '</p>
                    <p class="text-muted"><small>' . $this->l('Ce module est une aide à la mise en conformité (droit de rétractation, art. L221-18 s. du Code de la consommation) et ne constitue pas un conseil juridique. Le marchand reste seul responsable de la conformité de sa boutique.') . '</small></p>
                    <p>' . $this->l('Besoin d\'aide à l\'installation, d\'une personnalisation ou d\'une garantie de conformité ?') . ' '
                        . '<a href="https://zm40.com/contact" target="_blank" rel="noopener">' . $this->l('Contactez-nous') . '</a>.</p>
                </div>
            </div>
        </div>';
    }

    protected function sanitizeIdList($value)
    {
        $ids = array_filter(array_map('intval', explode(',', (string) $value)));

        return implode(',', $ids);
    }

    protected function renderConfigForm()
    {
        $selectedCats = array_filter(array_map('intval', explode(',', (string) Configuration::get('RETRACTATION_EXCLUDED_CATS'))));

        $form = [
            'form' => [
                'legend' => ['title' => $this->l('Rétractation — configuration'), 'icon' => 'icon-undo'],
                'description' => $this->l('Le délai légal de 14 jours démarre le lendemain de la livraison du bien (ou de la conclusion du contrat pour un service). S\'il expire un samedi, dimanche ou jour férié, il est prolongé jusqu\'au premier jour ouvrable suivant (art. L221-18 C. conso). L\'ordonnance n°2026-2 impose une fonctionnalité de rétractation en ligne visible et facilement accessible à compter du 19 juin 2026.'),
                'input' => [
                    [
                        'type' => 'switch',
                        'label' => $this->l('Afficher le lien en pied de page'),
                        'name' => 'RETRACTATION_SHOW_FOOTER_LINK',
                        'desc' => $this->l('Lien visible en pied de page de toutes les pages du site (recommandé : l\'ordonnance n°2026-2 exige une fonctionnalité visible et facilement accessible). Le lien reste affiché dans l\'espace client même si désactivé ici.'),
                        'values' => [
                            ['id' => 'sfl_on', 'value' => 1, 'label' => $this->l('Oui')],
                            ['id' => 'sfl_off', 'value' => 0, 'label' => $this->l('Non')],
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Bloc du pied de page où insérer le lien'),
                        'name' => 'RETRACTATION_FOOTER_TARGET',
                        'desc' => $this->l('Facultatif. Sélecteur CSS de la liste de liens visée, par exemple #footer_linklist_2 ul (bloc « Mon entreprise ») ou .ps-customeraccountlinks ul (bloc « Votre compte »). Laissé vide, le lien est ajouté à la dernière liste de liens CMS du pied de page, par convention le bloc légal. Si le sélecteur ne correspond à rien sur la page, ce comportement par défaut s\'applique.'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Libellé du lien (footer + espace client)'),
                        'name' => 'RETRACTATION_LINK_LABEL',
                        'desc' => $this->l('Lien menant au formulaire de rétractation (client connecté ou invité).'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Délai de rétractation (jours)'),
                        'name' => 'RETRACTATION_DELAY_DAYS',
                        'class' => 'fixed-width-sm',
                        'desc' => $this->l('14 jours minimum (loi). Vous pouvez proposer un délai plus long, jamais plus court.'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Email de notification SAV'),
                        'name' => 'RETRACTATION_SAV_EMAIL',
                        'desc' => $this->l('Chaque nouvelle demande de rétractation est notifiée à cette adresse.'),
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Créer un retour natif PrestaShop'),
                        'name' => 'RETRACTATION_CREATE_ORDER_RETURN',
                        'desc' => $this->l('Recommandé : chaque rétractation crée un retour produit natif (SAV > Retours produits), le client suit son retour dans son espace client.'),
                        'values' => [
                            ['id' => 'cor_on', 'value' => 1, 'label' => $this->l('Oui')],
                            ['id' => 'cor_off', 'value' => 0, 'label' => $this->l('Non')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Masquer le formulaire de retour natif'),
                        'name' => 'RETRACTATION_HIDE_NATIVE_FORM',
                        'desc' => $this->l('Recommandé : masque le formulaire de retour natif sur le détail de commande pour que la rétractation passe uniquement par le parcours légal du module (un seul point d\'entrée). Le suivi "Mes retours de marchandise" reste actif.'),
                        'values' => [
                            ['id' => 'hnf_on', 'value' => 1, 'label' => $this->l('Oui')],
                            ['id' => 'hnf_off', 'value' => 0, 'label' => $this->l('Non')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Autoriser avant livraison'),
                        'name' => 'RETRACTATION_ALLOW_UNDELIVERED',
                        'desc' => $this->l('Conforme à la loi : le consommateur peut se rétracter dès la conclusion du contrat, avant même la livraison (art. L221-18 dernier al.).'),
                        'values' => [
                            ['id' => 'au_on', 'value' => 1, 'label' => $this->l('Oui')],
                            ['id' => 'au_off', 'value' => 0, 'label' => $this->l('Non')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Autoriser les photos'),
                        'name' => 'RETRACTATION_ALLOW_PHOTOS',
                        'desc' => $this->l('Propose au client de joindre des photos (état du produit et de son emballage) lors de la demande. Facultatif et jamais bloquant pour le client. Les photos sont validées et ré-encodées par le système d\'images de PrestaShop, puis stockées hors d\'accès direct et consultables en back-office.'),
                        'values' => [
                            ['id' => 'ap_on', 'value' => 1, 'label' => $this->l('Oui')],
                            ['id' => 'ap_off', 'value' => 0, 'label' => $this->l('Non')],
                        ],
                    ],
                    [
                        'type' => 'categories',
                        'label' => $this->l('Catégories exclues'),
                        'name' => 'categoryBox',
                        'tree' => [
                            'id' => 'rc-excluded-cats',
                            'use_search' => true,
                            'use_checkbox' => true,
                            'selected_categories' => $selectedCats,
                        ],
                        'desc' => $this->l('Cochez les catégories dont les produits sont exclus du droit de rétractation (sur mesure, périssables, hygiène… art. L221-28). Le bouton est masqué si TOUTE la commande est exclue ; sinon une alerte est affichée au SAV.'),
                    ],
                    [
                        'type' => 'html',
                        'label' => $this->l('Produits exclus'),
                        'name' => 'rc_excluded_products_html',
                        'html_content' => $this->renderProductPicker(),
                    ],
                    [
                        'type' => 'textarea',
                        'label' => $this->l('Adresse de retour'),
                        'name' => 'RETRACTATION_RETURN_ADDRESS',
                        'rows' => 4,
                        'desc' => $this->l('Adresse où le client renvoie les produits, si elle diffère de l\'adresse de la boutique (centre logistique, entrepôt, prestataire…). Affichée sur l\'accusé de réception PDF et dans la procédure de retour. Laissez vide pour utiliser l\'adresse de la boutique.'),
                    ],
                    [
                        'type' => 'textarea',
                        'label' => $this->l('Procédure de retour (email d\'acceptation)'),
                        'name' => 'RETRACTATION_PROCEDURE_TEXT',
                        'autoload_rte' => true,
                        'desc' => $this->l('Texte envoyé au client lorsque le SAV valide la demande (adresse de retour, consignes, remboursement).'),
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Joindre un bon de retour PDF'),
                        'name' => 'RETRACTATION_RETURN_SLIP',
                        'desc' => $this->l('Joint à l\'email d\'acceptation un bon de retour PDF à imprimer et à joindre au colis, avec un lien pour le télécharger. Le client le retrouve aussi dans le détail de sa commande et sur la page de rétractation tant que sa demande est validée. Désactivé : ni pièce jointe, ni lien.'),
                        'values' => [
                            ['id' => 'rs_on', 'value' => 1, 'label' => $this->l('Oui')],
                            ['id' => 'rs_off', 'value' => 0, 'label' => $this->l('Non')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Proposer un bon de retour vierge'),
                        'name' => 'RETRACTATION_BLANK_SLIP',
                        'desc' => $this->l('Ajoute sur la page de rétractation un lien vers un bon de retour vierge (PDF) à remplir à la main, avec votre adresse et vos instructions de retour. Vous pouvez aussi mettre ce lien dans vos CGV ou une page CMS :') . ' '
                            . $this->context->link->getModuleLink($this->name, 'demande', ['action' => 'blankslip']),
                        'values' => [
                            ['id' => 'bs_on', 'value' => 1, 'label' => $this->l('Oui')],
                            ['id' => 'bs_off', 'value' => 0, 'label' => $this->l('Non')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Joindre les CGV en PDF à l\'e-mail de confirmation de commande'),
                        'name' => 'RETRACTATION_ATTACH_CGV',
                        'desc' => $this->l('Le contrat doit être confirmé au client sur un support durable, avec vos conditions de vente, les informations sur la rétractation et le formulaire type (art. L221-13 du Code de la consommation). Un lien vers votre site ne suffit pas : la page CGV choisie ci-dessous est jointe en PDF, dans la langue de la commande, à côté de la facture.'),
                        'values' => [
                            ['id' => 'cgv_on', 'value' => 1, 'label' => $this->l('Oui')],
                            ['id' => 'cgv_off', 'value' => 0, 'label' => $this->l('Non')],
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Page CGV'),
                        'name' => 'RETRACTATION_CGV_CMS_ID',
                        'options' => [
                            'query' => array_merge(
                                [['id_cms' => 0, 'meta_title' => $this->l('Page des conditions de vente réglée dans PrestaShop (Commandes)')]],
                                CMS::listCms((int) $this->context->language->id, false, false) ?: []
                            ),
                            'id' => 'id_cms',
                            'name' => 'meta_title',
                        ],
                    ],
                    [
                        'type' => 'textarea',
                        'label' => $this->l('Instructions spécifiques (bon de retour + email)'),
                        'name' => 'RETRACTATION_RETURN_INSTRUCTIONS',
                        'autoload_rte' => true,
                        'desc' => $this->l('Instructions affichées automatiquement dans l\'email d\'acceptation ET sur le bon de retour PDF joint (ex. : mode d\'emballage, numéro RMA à indiquer, transporteur imposé, point relais…). Laissez vide si inutile.'),
                    ],
                    [
                        'type' => 'textarea',
                        'label' => $this->l('CSS personnalisé (front)'),
                        'name' => 'RETRACTATION_CUSTOM_CSS',
                        'rows' => 8,
                        'class' => 'rc-css-area',
                        'desc' => $this->l('Optionnel — injecté sur les pages de rétractation (formulaire, fenêtre, lien). Permet d\'adapter typographie et couleurs à votre charte sans accès FTP ni surcharge de thème. Exemple : .retractation-modal { font-family: "Poppins", sans-serif; } .retractation-btn { background: #c0392b; }'),
                    ],
                ],
                'submit' => ['title' => $this->l('Enregistrer')],
            ],
        ];

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->submit_action = 'submitRetractationConfig';
        $helper->fields_value = [
            'RETRACTATION_SHOW_FOOTER_LINK' => Tools::getValue('RETRACTATION_SHOW_FOOTER_LINK', Configuration::get('RETRACTATION_SHOW_FOOTER_LINK')),
            'RETRACTATION_FOOTER_TARGET' => Tools::getValue('RETRACTATION_FOOTER_TARGET', Configuration::get('RETRACTATION_FOOTER_TARGET')),
            'RETRACTATION_LINK_LABEL' => Tools::getValue('RETRACTATION_LINK_LABEL', Configuration::get('RETRACTATION_LINK_LABEL')),
            'RETRACTATION_DELAY_DAYS' => Tools::getValue('RETRACTATION_DELAY_DAYS', Configuration::get('RETRACTATION_DELAY_DAYS')),
            'RETRACTATION_SAV_EMAIL' => Tools::getValue('RETRACTATION_SAV_EMAIL', Configuration::get('RETRACTATION_SAV_EMAIL')),
            'RETRACTATION_CREATE_ORDER_RETURN' => Tools::getValue('RETRACTATION_CREATE_ORDER_RETURN', Configuration::get('RETRACTATION_CREATE_ORDER_RETURN')),
            'RETRACTATION_HIDE_NATIVE_FORM' => Tools::getValue('RETRACTATION_HIDE_NATIVE_FORM', Configuration::get('RETRACTATION_HIDE_NATIVE_FORM')),
            'RETRACTATION_ALLOW_UNDELIVERED' => Tools::getValue('RETRACTATION_ALLOW_UNDELIVERED', Configuration::get('RETRACTATION_ALLOW_UNDELIVERED')),
            'RETRACTATION_PROCEDURE_TEXT' => Tools::getValue('RETRACTATION_PROCEDURE_TEXT', Configuration::get('RETRACTATION_PROCEDURE_TEXT')),
            'RETRACTATION_CUSTOM_CSS' => Tools::getValue('RETRACTATION_CUSTOM_CSS', html_entity_decode((string) Configuration::get('RETRACTATION_CUSTOM_CSS'), ENT_QUOTES, 'UTF-8')),
            'RETRACTATION_ALLOW_PHOTOS' => Tools::getValue('RETRACTATION_ALLOW_PHOTOS', Configuration::get('RETRACTATION_ALLOW_PHOTOS')),
            'RETRACTATION_RETURN_ADDRESS' => Tools::getValue('RETRACTATION_RETURN_ADDRESS', RetractationRequest::getReturnAddress()),
            'RETRACTATION_RETURN_INSTRUCTIONS' => Tools::getValue('RETRACTATION_RETURN_INSTRUCTIONS', Configuration::get('RETRACTATION_RETURN_INSTRUCTIONS')),
            'RETRACTATION_RETURN_SLIP' => Tools::getValue('RETRACTATION_RETURN_SLIP', Configuration::get('RETRACTATION_RETURN_SLIP')),
            'RETRACTATION_BLANK_SLIP' => Tools::getValue('RETRACTATION_BLANK_SLIP', Configuration::get('RETRACTATION_BLANK_SLIP')),
            'RETRACTATION_ATTACH_CGV' => Tools::getValue('RETRACTATION_ATTACH_CGV', Configuration::get('RETRACTATION_ATTACH_CGV')),
            'RETRACTATION_CGV_CMS_ID' => Tools::getValue('RETRACTATION_CGV_CMS_ID', Configuration::get('RETRACTATION_CGV_CMS_ID')),
        ];

        return $helper->generateForm([$form]) . $this->renderCatTreeTweaks();
    }

    /**
     * Replace le champ de recherche de l'arbre de catégories (rendu en haut à
     * droite par PrestaShop) au-dessus de l'arbre, en pleine largeur — plus
     * naturel à l'usage. N'affecte pas le comportement natif des boutons.
     */
    protected function renderCatTreeTweaks()
    {
        return <<<HTML
<style>
.rc-cat-panel .rc-cat-search-wrap { width: 100%; margin: 0 0 14px; }
.rc-cat-panel .rc-cat-search-wrap .search-field { width: 100%; max-width: 100%; float: none; }
.rc-cat-panel .tree-panel-heading-controls { padding: 0; margin: 0; }
.rc-cat-panel .tree-actions { float: none !important; display: block; text-align: right; margin: 0 0 8px; padding: 0; }
.rc-cat-panel .tree-actions .btn { float: none; margin: 0 0 0 6px; }
#collapse-all-rc-excluded-cats, #expand-all-rc-excluded-cats { display: inline-block !important; }
</style>
<script type="text/javascript">
(function () {
    function init() {
        var ul = document.getElementById('rc-excluded-cats');
        if (!ul || ul.getAttribute('data-rc-init')) { return; }
        var panel = ul.parentNode;
        while (panel && (!panel.className || ('' + panel.className).indexOf('panel') === -1)) { panel = panel.parentNode; }
        if (!panel) { panel = ul.parentNode; }
        ul.setAttribute('data-rc-init', '1');
        panel.className += ' rc-cat-panel';

        var input = panel.querySelector('.search-field');
        if (!input) { return; }

        // Sort le champ de la barre d'outils et le place en haut, pleine largeur.
        var wrap = document.createElement('div');
        wrap.className = 'rc-cat-search-wrap';
        if (input.parentNode) { input.parentNode.removeChild(input); }
        if (input.classList) { input.classList.remove('pull-right'); }
        wrap.appendChild(input);
        panel.insertBefore(wrap, panel.firstChild);

        // Filtre maison : le typeahead natif n'est pas chargé sur la page de
        // configuration d'un module. On masque/affiche les nœuds selon la saisie,
        // en révélant le chemin (parents) de chaque correspondance.
        var items = ul.getElementsByTagName('li');
        input.addEventListener('input', function () {
            var q = input.value.trim().toLowerCase();
            var i, li, p, clone, subs;
            if (!q) { for (i = 0; i < items.length; i++) { items[i].style.display = ''; } return; }
            for (i = 0; i < items.length; i++) { items[i].style.display = 'none'; }
            for (i = 0; i < items.length; i++) {
                li = items[i];
                clone = li.cloneNode(true);
                subs = clone.getElementsByTagName('ul');
                while (subs.length) { subs[0].parentNode.removeChild(subs[0]); }
                if (clone.textContent.toLowerCase().indexOf(q) > -1) {
                    li.style.display = '';
                    p = li.parentNode;
                    while (p && p !== panel) {
                        if (p.tagName === 'LI' || p.tagName === 'UL') { p.style.display = ''; }
                        p = p.parentNode;
                    }
                }
            }
        });
    }
    if (document.readyState !== 'loading') { setTimeout(init, 0); }
    else { document.addEventListener('DOMContentLoaded', function () { setTimeout(init, 0); }); }
})();
</script>
HTML;
    }

    /**
     * Endpoint AJAX du sélecteur de produits exclus, appelé directement sur le
     * module via le branchement natif des pages de config (AdminModules &
     * configure=… & ajax=1 & action=SearchProducts). Renvoie un JSON
     * [{id, name, ref}, …]. Recherche par nom ou référence.
     */
    public function ajaxProcessSearchProducts()
    {
        if (ob_get_level()) {
            ob_end_clean();
        }
        $q = trim((string) Tools::getValue('q'));
        $out = [];
        if (Tools::strlen($q) >= 2) {
            $idLang = (int) $this->context->language->id;
            $found = Product::searchByName($idLang, $q);
            if (is_array($found)) {
                $i = 0;
                foreach ($found as $p) {
                    $out[] = [
                        'id' => (int) $p['id_product'],
                        'name' => $p['name'],
                        'ref' => isset($p['reference']) ? $p['reference'] : '',
                    ];
                    if (++$i >= 20) {
                        break;
                    }
                }
            }
        }
        header('Content-Type: application/json');
        die(json_encode($out));
    }

    /**
     * Widget de sélection des produits exclus : recherche autocomplete (AJAX) +
     * « chips ». Stocke des IDs en CSV dans le champ caché RETRACTATION_EXCLUDED_PRODUCTS.
     * L'endpoint de recherche est ajaxProcessSearchProducts() (ci-dessus).
     */
    protected function renderProductPicker($name = 'RETRACTATION_EXCLUDED_PRODUCTS', $value = null)
    {
        $idLang = (int) $this->context->language->id;
        if ($value === null) {
            $value = (string) Configuration::get('RETRACTATION_EXCLUDED_PRODUCTS');
        }
        $ids = array_filter(array_map('intval', explode(',', (string) $value)));
        $csv = implode(',', $ids);
        $name = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');

        $chips = '';
        foreach ($ids as $id) {
            $p = new Product($id, false, $idLang);
            $label = Validate::isLoadedObject($p) ? $p->name . ' (#' . $id . ')' : ('#' . $id);
            $label = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
            $chips .= '<span class="rc-chip" data-id="' . (int) $id . '">' . $label
                . ' <button type="button" class="rc-chip-x" aria-label="x">&times;</button></span>';
        }

        $url = $this->context->link->getAdminLink('AdminModules') . '&configure=' . $this->name . '&ajax=1&action=SearchProducts';
        $url = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $ph = htmlspecialchars($this->l('Rechercher un produit par nom ou référence…'), ENT_QUOTES, 'UTF-8');
        $hint = htmlspecialchars($this->l('Tapez au moins 2 caractères. Les produits ajoutés sont exclus du droit de rétractation.'), ENT_QUOTES, 'UTF-8');

        return <<<HTML
<style>
.rc-pp { max-width: 600px; }
.rc-pp-search { position: relative; }
.rc-pp-search input.rc-search { width: 100%; }
.rc-pp-dd { position: absolute; z-index: 30; left: 0; right: 0; top: 100%; background: #fff; border: 1px solid #ccc; border-top: 0; max-height: 240px; overflow-y: auto; display: none; box-shadow: 0 4px 10px rgba(0,0,0,.08); }
.rc-pp-dd .rc-opt { padding: 7px 10px; cursor: pointer; font-size: 13px; }
.rc-pp-dd .rc-opt:hover { background: #f3f6f9; }
.rc-pp-chips { margin-top: 8px; display: flex; flex-wrap: wrap; gap: 6px; }
.rc-chip { display: inline-flex; align-items: center; gap: 6px; background: #eef5ee; border: 1px solid #cfe0cf; color: #2e5a31; border-radius: 16px; padding: 3px 6px 3px 12px; font-size: 12.5px; }
.rc-chip-x { border: 0; background: transparent; color: #2e7d32; cursor: pointer; font-size: 16px; line-height: 1; padding: 0 4px; }
.rc-chip-x:hover { color: #c0392b; }
.rc-pp-hint { color: #888; font-size: 12px; margin-top: 6px; }
</style>
<div class="rc-pp" data-url="{$url}">
    <input type="hidden" name="{$name}" class="rc-pp-input" value="{$csv}">
    <div class="rc-pp-search">
        <input type="text" class="form-control rc-search" autocomplete="off" placeholder="{$ph}">
        <div class="rc-pp-dd"></div>
    </div>
    <div class="rc-pp-chips">{$chips}</div>
    <div class="rc-pp-hint">{$hint}</div>
</div>
<script>
document.querySelectorAll('.rc-pp').forEach(function(box){
    if (box.getAttribute('data-init')) { return; }
    box.setAttribute('data-init', '1');
    var input = box.querySelector('.rc-pp-input');
    var search = box.querySelector('.rc-search');
    var dd = box.querySelector('.rc-pp-dd');
    var chips = box.querySelector('.rc-pp-chips');
    var url = box.getAttribute('data-url');
    var timer = null;
    function ids() { return input.value.split(',').map(function(s){ return s.trim(); }).filter(Boolean); }
    function setIds(arr) {
        var seen = {}, out = [];
        arr.forEach(function(v){ if (v && !seen[v]) { seen[v] = 1; out.push(v); } });
        input.value = out.join(',');
    }
    function esc(s) { return String(s).replace(/[&<>"]/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
    function addChip(id, name) {
        var cur = ids();
        if (cur.indexOf(String(id)) > -1) { return; }
        cur.push(String(id)); setIds(cur);
        var c = document.createElement('span');
        c.className = 'rc-chip'; c.setAttribute('data-id', id);
        c.innerHTML = esc(name) + ' <button type="button" class="rc-chip-x">&times;</button>';
        chips.appendChild(c);
    }
    chips.addEventListener('click', function(e){
        if (e.target.classList.contains('rc-chip-x')) {
            var c = e.target.parentNode;
            setIds(ids().filter(function(x){ return x !== c.getAttribute('data-id'); }));
            c.parentNode.removeChild(c);
        }
    });
    search.addEventListener('input', function(){
        clearTimeout(timer);
        var q = search.value.trim();
        if (q.length < 2) { dd.style.display = 'none'; dd.innerHTML = ''; return; }
        timer = setTimeout(function(){
            var x = new XMLHttpRequest();
            x.open('GET', url + '&q=' + encodeURIComponent(q), true);
            x.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            x.onload = function(){
                var list = [];
                try { list = JSON.parse(x.responseText) || []; } catch (err) { list = []; }
                dd.innerHTML = '';
                if (!list.length) { dd.style.display = 'none'; return; }
                list.forEach(function(it){
                    var d = document.createElement('div');
                    d.className = 'rc-opt';
                    d.textContent = it.name + ' (#' + it.id + ')' + (it.ref ? ' · ' + it.ref : '');
                    d.addEventListener('click', function(){
                        addChip(it.id, it.name + ' (#' + it.id + ')');
                        dd.style.display = 'none'; search.value = '';
                    });
                    dd.appendChild(d);
                });
                dd.style.display = 'block';
            };
            x.send();
        }, 250);
    });
    document.addEventListener('click', function(e){ if (!box.contains(e.target)) { dd.style.display = 'none'; } });
});
</script>
HTML;
    }

    /* ------------------------------------------------------------------ */
    /* Règles par groupe de clients                                        */
    /* ------------------------------------------------------------------ */

    /**
     * Enregistre les jeux propres : seuls les groupes en mode « jeu propre »
     * sont stockés, les autres suivent le jeu par défaut.
     */
    protected function processGroupsSubmit()
    {
        $posted = Tools::getValue('rc_group');
        $rules = [];
        foreach (is_array($posted) ? $posted : [] as $idGroup => $g) {
            if (!is_array($g) || ($g['mode'] ?? '') !== 'custom') {
                continue;
            }
            $cats = $g['excluded_cats'] ?? [];
            $rules[(int) $idGroup] = [
                'days' => max(0, (int) ($g['days'] ?? 0)),
                'link_label' => trim(strip_tags((string) ($g['link_label'] ?? ''))),
                'form_title' => trim(strip_tags((string) ($g['form_title'] ?? ''))),
                'form_intro' => trim(strip_tags((string) ($g['form_intro'] ?? ''))),
                'conditions_text' => Tools::purifyHTML((string) ($g['conditions_text'] ?? '')),
                'procedure_text' => Tools::purifyHTML((string) ($g['procedure_text'] ?? '')),
                'excluded_cats' => $this->sanitizeIdList(implode(',', is_array($cats) ? $cats : [])),
                'excluded_products' => $this->sanitizeIdList($g['excluded_products'] ?? ''),
            ];
        }
        RetractationRules::saveAll($rules);

        return $this->displayConfirmation($this->l('Règles par groupe enregistrées.'));
    }

    /**
     * Onglet « Règles par groupe » : un bloc par groupe de clients, « suit le
     * jeu par défaut » ou jeu propre (les champs n'apparaissent que dans ce cas).
     */
    protected function renderGroupsTab()
    {
        $idLang = (int) $this->context->language->id;
        $rules = RetractationRules::getAll();
        $action = AdminController::$currentIndex . '&configure=' . $this->name . '&token=' . Tools::getAdminTokenLite('AdminModules');

        $catOptions = '';
        foreach ((array) Category::getCategories($idLang, false, false) as $c) {
            if ((int) $c['level_depth'] < 1) {
                continue;
            }
            $catOptions .= '<option value="' . (int) $c['id_category'] . '" data-depth="' . (int) $c['level_depth'] . '">'
                . str_repeat('&nbsp;&nbsp;&nbsp;', max(0, (int) $c['level_depth'] - 1))
                . htmlspecialchars($c['name'], ENT_QUOTES, 'UTF-8') . '</option>';
        }

        $html = '<form method="post" action="' . $action . '" id="rc-groups-form" class="form-horizontal">';
        $html .= '<div class="alert alert-info"><p>'
            . $this->l('Le droit de rétractation de quatorze jours est un droit du consommateur : un professionnel n\'en a pas. Ce qui s\'applique à lui, c\'est votre politique commerciale. Donnez un jeu de règles propre aux groupes concernés (délai, libellés, textes, exclusions) ; les autres suivent le jeu par défaut de l\'onglet Configuration.')
            . '</p><p>' . $this->l('Le jeu d\'un client est choisi sur son groupe par défaut, le même critère que PrestaShop utilise pour l\'affichage des prix.') . '</p></div>';

        foreach (Group::getGroups($idLang) as $group) {
            $id = (int) $group['id_group'];
            $own = isset($rules[$id]) && is_array($rules[$id]) ? $rules[$id] : [];
            $custom = (bool) $own;
            $p = 'rc_group[' . $id . ']';
            $v = function ($key) use ($own) {
                return htmlspecialchars((string) ($own[$key] ?? ''), ENT_QUOTES, 'UTF-8');
            };
            $selectedCats = array_filter(array_map('intval', explode(',', (string) ($own['excluded_cats'] ?? ''))));
            $catSelect = $catOptions;
            foreach ($selectedCats as $idCat) {
                $catSelect = str_replace('value="' . $idCat . '"', 'value="' . $idCat . '" selected', $catSelect);
            }

            $html .= '<div class="panel rc-grp" data-group="' . $id . '">'
                . '<div class="panel-heading"><i class="icon-group"></i> ' . htmlspecialchars($group['name'], ENT_QUOTES, 'UTF-8') . ' <span class="badge">#' . $id . '</span></div>'
                . '<div class="form-group"><label class="control-label col-lg-3">' . $this->l('Règles') . '</label><div class="col-lg-9">'
                . '<select name="' . $p . '[mode]" class="rc-grp-mode form-control fixed-width-xl">'
                . '<option value="default"' . ($custom ? '' : ' selected') . '>' . $this->l('Suit le jeu par défaut') . '</option>'
                . '<option value="custom"' . ($custom ? ' selected' : '') . '>' . $this->l('Jeu propre') . '</option>'
                . '</select></div></div>'
                . '<div class="rc-grp-fields"' . ($custom ? '' : ' style="display:none"') . '>'
                . $this->groupField($this->l('Délai (jours)'), '<input type="number" min="0" class="form-control fixed-width-sm" name="' . $p . '[days]" value="' . (int) ($own['days'] ?? 30) . '">',
                    $this->l('Délai de retour après livraison. Pas de minimum légal pour un jeu propre ; 0 pour reprendre le délai par défaut.'))
                . $this->groupField($this->l('Libellé du lien (footer + espace client)'), '<input type="text" class="form-control" name="' . $p . '[link_label]" value="' . $v('link_label') . '">',
                    $this->l('Ex. « Demander un retour commercial ». Laissez vide pour masquer le lien à ce groupe (retours traités par contact).'))
                . $this->groupField($this->l('Titre du formulaire'), '<input type="text" class="form-control" name="' . $p . '[form_title]" value="' . $v('form_title') . '">',
                    $this->l('Titre de la page et de la fenêtre de demande. Vide : reprend le libellé du lien.'))
                . $this->groupField($this->l('Intitulé du formulaire'), '<textarea rows="3" class="form-control" name="' . $p . '[form_intro]">' . $v('form_intro') . '</textarea>',
                    $this->l('Texte d\'introduction affiché en haut de la page de demande (ex. « Retour possible sous trente jours sur pièce non montée, dans son emballage d\'origine »).'))
                . $this->groupField($this->l('Conditions (affichées avant l\'envoi)'), '<textarea rows="5" class="form-control rte autoload_rte" id="rc_group_' . $id . '_conditions" name="' . $p . '[conditions_text]">' . $v('conditions_text') . '</textarea>',
                    $this->l('Vos conditions de retour, affichées sous le formulaire avant confirmation.'))
                . $this->groupField($this->l('Procédure de retour (email d\'acceptation)'), '<textarea rows="5" class="form-control rte autoload_rte" id="rc_group_' . $id . '_procedure" name="' . $p . '[procedure_text]">' . $v('procedure_text') . '</textarea>',
                    $this->l('Texte envoyé quand le SAV valide la demande. Vide : reprend la procédure par défaut.'))
                . $this->groupField($this->l('Catégories exclues'), '<select multiple size="8" class="form-control" name="' . $p . '[excluded_cats][]">' . $catSelect . '</select>',
                    $this->l('Ctrl/Cmd + clic pour une sélection multiple. Les exclusions du jeu par défaut ne s\'appliquent pas à ce groupe.'))
                . $this->groupField($this->l('Produits exclus'), $this->renderProductPicker($p . '[excluded_products]', (string) ($own['excluded_products'] ?? '')), '')
                . '</div></div>';
        }

        $html .= '<div class="panel-footer"><button type="submit" name="submitRetractationGroups" class="btn btn-default pull-right">'
            . '<i class="process-icon-save"></i> ' . $this->l('Enregistrer') . '</button></div>';
        $html .= '</form>';
        $html .= '<script type="text/javascript">
document.querySelectorAll("#rc-groups-form .rc-grp-mode").forEach(function(sel){
  var fields = sel.closest(".rc-grp").querySelector(".rc-grp-fields");
  sel.addEventListener("change", function(){ fields.style.display = sel.value === "custom" ? "" : "none"; });
});
</script>';

        return $html;
    }

    protected function groupField($label, $control, $desc)
    {
        return '<div class="form-group"><label class="control-label col-lg-3">' . $label . '</label><div class="col-lg-9">'
            . $control . ($desc !== '' ? '<p class="help-block">' . $desc . '</p>' : '') . '</div></div>';
    }

    /**
     * Panneau "clause CGV" prête à copier (FR + EN) — l'ordonnance impose
     * d'informer le consommateur dans les CGV de l'existence et de
     * l'emplacement de la fonctionnalité de rétractation en ligne.
     */
    protected function renderCgvPanel()
    {
        // Une clause par langue installée dans la boutique (repli français si
        // la langue n'est pas couverte par le module).
        $supported = ['fr', 'en', 'es', 'de', 'it', 'nl', 'pt', 'pl'];
        $names = [
            'fr' => 'Français', 'en' => 'English', 'es' => 'Español', 'de' => 'Deutsch',
            'it' => 'Italiano', 'nl' => 'Nederlands', 'pt' => 'Português', 'pl' => 'Polski',
        ];

        $isoList = [];
        foreach (Language::getLanguages(true) as $lang) {
            $iso = in_array($lang['iso_code'], $supported, true) ? $lang['iso_code'] : 'fr';
            $isoList[$iso] = $names[$iso];
        }
        if (!$isoList) {
            $isoList = ['fr' => 'Français'];
        }

        $cols = '';
        foreach ($isoList as $iso => $name) {
            $clause = htmlspecialchars($this->getCgvClause($iso));
            $cols .= '
                <div class="col-lg-6">
                    <h4>' . $name . '</h4>
                    <textarea readonly rows="14" class="form-control" onclick="this.select();">' . $clause . '</textarea>
                </div>';
        }

        return '
        <div class="panel">
            <div class="panel-heading"><i class="icon-file-text"></i> ' . $this->l('Clause CGV prête à copier (obligation d\'information — ordonnance n°2026-2)') . '</div>
            <div class="alert alert-warning">' . $this->l('Installer la fonctionnalité ne suffit pas : vos CGV doivent mentionner son existence et son emplacement. Copiez la clause ci-dessous dans vos CGV (une version par langue de la boutique) et adaptez-la si certains de vos produits relèvent des exceptions de l\'article L221-28.') . '</div>
            <div class="row">' . $cols . '
            </div>
        </div>';
    }

    /* ------------------------------------------------------------------ */
    /* Front office                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * Routes propres pour les contrôleurs front du module. Sans elles,
     * Link::getModuleLink ne trouve pas la route nommée
     * "module-retractationcommande-formulaire" et génère une URL en
     * index.php?controller=... qui aboutit à une page 404.
     */
    public function hookModuleRoutes($params)
    {
        return [
            'module-retractationcommande-formulaire' => [
                'controller' => 'formulaire',
                'rule' => 'retractation',
                'keywords' => [],
                'params' => [
                    'fc' => 'module',
                    'module' => 'retractationcommande',
                    'controller' => 'formulaire',
                ],
            ],
            'module-retractationcommande-demande' => [
                'controller' => 'demande',
                'rule' => 'retractation/demande',
                'keywords' => [],
                'params' => [
                    'fc' => 'module',
                    'module' => 'retractationcommande',
                    'controller' => 'demande',
                ],
            ],
        ];
    }

    /**
     * Injecte JS/CSS + la carte des commandes éligibles sur l'historique des
     * commandes, le détail de commande et la page formulaire du module.
     */
    public function hookActionFrontControllerSetMedia($params)
    {
        $controller = $this->context->controller;
        $pages = ['history', 'order-detail', 'guest-tracking', 'module-retractationcommande-formulaire'];
        if (!isset($controller->php_self) || !in_array($controller->php_self, $pages, true)) {
            return;
        }

        $controller->registerStylesheet('retractation-front', 'modules/' . $this->name . '/views/css/front.css', ['media' => 'all', 'priority' => 150]);
        $controller->registerJavascript('retractation-front', 'modules/' . $this->name . '/views/js/front.js', ['position' => 'bottom', 'priority' => 150]);

        $isLogged = $this->context->customer->isLogged();
        $maps = $isLogged
            ? $this->getOrdersMaps((int) $this->context->customer->id)
            : ['eligible' => [], 'statuses' => []];
        $legal = RetractationRules::forContext()['legal'];

        Media::addJsDef([
            'retractationConfig' => [
                'ajaxUrl' => $this->context->link->getModuleLink($this->name, 'demande', []),
                'orders' => $maps['eligible'],
                'statuses' => $maps['statuses'],
                'hideNativeForm' => (bool) Configuration::get('RETRACTATION_HIDE_NATIVE_FORM'),
                'labels' => [
                    'button' => $legal ? $this->l('Se rétracter') : $this->l('Demander un retour'),
                    'loading' => $this->l('Chargement…'),
                    'error' => $this->l('Une erreur est survenue. Merci de réessayer ou de contacter le service client.'),
                    'photos_too_big' => $this->l('Une ou plusieurs photos sont trop lourdes. Choisissez des photos plus légères, ou envoyez votre demande sans photo.'),
                    'pending' => $this->getStatusLabel(RetractationRequest::STATUS_PENDING, $legal),
                    'success_title' => $legal ? $this->l('Rétractation enregistrée') : $this->l('Demande de retour enregistrée'),
                    'download_pdf' => $this->l('Télécharger l\'accusé de réception (PDF)'),
                ],
            ],
        ]);
    }

    /**
     * Libellé client d'un statut de demande (affiché sur la ligne de commande).
     * Vocabulaire légal (jeu par défaut) ou commercial (jeu par groupe).
     */
    public function getStatusLabel($status, $legal = true)
    {
        switch ($status) {
            case RetractationRequest::STATUS_PENDING:
                return $legal ? $this->l('Rétractation en cours de vérification') : $this->l('Demande de retour en cours de vérification');
            case RetractationRequest::STATUS_ACCEPTED:
                return $legal ? $this->l('Rétractation validée — retour en cours') : $this->l('Retour accepté — en cours');
            case RetractationRequest::STATUS_REFUNDED:
                return $legal ? $this->l('Rétractation remboursée') : $this->l('Retour remboursé');
            default:
                return '';
        }
    }

    /**
     * Lien "Exercer mon droit de rétractation" en pied de page de toutes les
     * pages (obligation de visibilité — ordonnance n°2026-2).
     */
    public function hookDisplayFooter($params)
    {
        // Le CSS personnalisé est injecté sur toutes les pages front (le hook
        // footer est rendu partout) pour s'appliquer où que le module s'affiche.
        $out = $this->getCustomCssTag();

        // Lien visible pour tous les visiteurs, connectés ou non : le
        // formulaire gère le parcours invité et l'ordonnance n°2026-2 exige
        // une fonctionnalité visible sur tout le site. Le libellé suit le jeu
        // de règles du client connecté ; vide = lien masqué pour son groupe.
        $rule = RetractationRules::forContext();
        if (Configuration::get('RETRACTATION_SHOW_FOOTER_LINK') && $rule['link_label'] !== '') {
            $this->context->smarty->assign([
                'retractation_link_label' => $rule['link_label'],
                'retractation_link_url' => $this->context->link->getModuleLink($this->name, 'formulaire', []),
                'retractation_footer_target' => (string) Configuration::get('RETRACTATION_FOOTER_TARGET'),
            ]);
            $out .= $this->display(__FILE__, 'views/templates/hook/footer-link.tpl');
        }

        return $out;
    }

    /**
     * Balise <style> du CSS personnalisé saisi en configuration (charte du
     * marchand, sans accès FTP). Anti-injection : on retire toute fermeture de
     * balise <style> et tout balisage HTML — seul du CSS brut peut sortir.
     */
    protected function getCustomCssTag()
    {
        // Stocké avec html=true : HTMLPurifier a encodé « > » en « &gt; », que le
        // navigateur ne décode pas dans <style>. Le filtre ci-dessous s'applique
        // après décodage.
        $css = trim(html_entity_decode((string) Configuration::get('RETRACTATION_CUSTOM_CSS'), ENT_QUOTES, 'UTF-8'));
        if ($css === '') {
            return '';
        }
        $css = str_ireplace('</style', '', $css);
        $css = strip_tags($css);

        return '<style data-rc-custom="1">' . $css . '</style>';
    }

    /**
     * Lien dans l'espace client (page "Votre compte").
     */
    /**
     * SAV > Retours produits : la liste native n'affiche que l'ID de la commande.
     * On ajoute sa référence, filtrable (la liste joint déjà `orders` sous l'alias o).
     * Le hook passe deux fois : processFilter() (champs seuls) puis getList() (requête).
     */
    /**
     * Joint la page CGV en PDF à l'e-mail order_conf (art. L221-13 : contrat
     * confirmé sur support durable). Ne bloque jamais l'envoi : retourne null
     * (false annulerait l'e-mail, sur thirty bees comme sur PrestaShop).
     */
    public function hookActionEmailSendBefore($params)
    {
        if (!isset($params['template']) || $params['template'] !== 'order_conf'
            || !array_key_exists('fileAttachment', $params)) {
            return null;
        }
        try {
            $idShop = !empty($params['idShop']) ? (int) $params['idShop'] : (int) $this->context->shop->id;
            $idLang = (int) $params['idLang'];
            if (!Configuration::get('RETRACTATION_ATTACH_CGV', null, null, $idShop)) {
                return null;
            }
            $idCms = (int) Configuration::get('RETRACTATION_CGV_CMS_ID', null, null, $idShop)
                ?: (int) Configuration::get('PS_CONDITIONS_CMS_ID', null, null, $idShop);
            $cms = new CMS($idCms, $idLang, $idShop);
            $title = trim((string) $cms->meta_title);
            $content = (string) $cms->content;
            if (!Validate::isLoadedObject($cms) || trim(strip_tags($content)) === '') {
                throw new Exception('page CMS ' . $idCms . ' introuvable ou vide (langue ' . $idLang . ')');
            }
            $pdf = RetractationPdf::cached(
                $this->version . '|' . $idCms . '|' . md5($title . $content), // version : PDF refait quand le rendu change
                'cgv_' . $idShop . '_' . $idLang,
                function () use ($title, $content) {
                    // Balises inutiles en PDF ; <tcpdf> permettrait d'appeler des méthodes TCPDF.
                    $content = preg_replace('#<(script|style|iframe|tcpdf)\b[^>]*>.*?</\1>|<tcpdf\b[^>]*/?>#is', '', $content);
                    // Titre ajouté sauf si la page commence déjà par lui (page CGV native de PrestaShop).
                    $text = trim(html_entity_decode(strip_tags($content), ENT_QUOTES, 'UTF-8'));
                    $head = Tools::strtolower(Tools::substr($text, 0, Tools::strlen($title))) === Tools::strtolower($title)
                        ? '' : '<h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>';

                    return RetractationPdf::render(
                        $head . $content,
                        null,
                        $title
                    );
                }
            );
            if (!$pdf) {
                throw new Exception('PDF non généré (TCPDF indisponible ?)');
            }
            $name = trim(preg_replace('/[^a-z0-9]+/', '-', Tools::strtolower((string) $cms->link_rewrite)), '-') ?: 'cgv';

            $files = &$params['fileAttachment'];
            if (empty($files)) {
                $files = [];
            } elseif (isset($files['content'])) {
                $files = [$files];
            }
            $files[] = ['content' => $pdf, 'name' => $name . '.pdf', 'mime' => 'application/pdf'];
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('Rétractation, CGV jointes à order_conf : ' . $e->getMessage(), 3, null, 'Module', (int) $this->id);
        }

        return null;
    }

    public function hookActionAdminReturnListingFieldsModifier($params)
    {
        if (isset($params['select']) && strpos((string) $params['select'], 'o.`reference`') === false) {
            $params['select'] .= ', o.`reference`';
        }
        if (isset($params['fields']) && is_array($params['fields']) && !isset($params['fields']['reference'])) {
            $fields = [];
            foreach ($params['fields'] as $key => $field) {
                $fields[$key] = $field;
                if ($key === 'id_order') {
                    $fields['reference'] = [
                        'title' => $this->l('Référence commande'),
                        'align' => 'center',
                        'filter_key' => 'o!reference',
                    ];
                }
            }
            $params['fields'] = $fields;
        }
    }

    public function hookDisplayCustomerAccount($params)
    {
        $rule = RetractationRules::forContext();
        if ($rule['link_label'] === '') {
            return '';
        }

        // Le thème Hummingbird (PS 8.1+/9) utilise une structure de menu compte
        // différente (.account-menu__link) du thème classic (.col-* / .link-item).
        // Un thème enfant de Hummingbird porte un autre nom : regarder aussi le parent.
        $themeNames = [];
        $theme = isset($this->context->shop->theme) ? $this->context->shop->theme : null;
        if (is_object($theme) && method_exists($theme, 'getName')) {
            $themeNames[] = (string) $theme->getName();
        }
        if (is_object($theme) && method_exists($theme, 'get')) {
            $themeNames[] = (string) $theme->get('parent');
        }

        $this->context->smarty->assign([
            'retractation_link_label' => $rule['link_label'],
            'retractation_link_url' => $this->context->link->getModuleLink($this->name, 'formulaire', []),
            'retractation_account_menu_style' => in_array('hummingbird', array_map('strtolower', $themeNames), true),
        ]);

        return $this->display(__FILE__, 'views/templates/hook/customer-account.tpl');
    }

    /**
     * Encart serveur sur la page de détail de commande.
     */
    public function hookDisplayOrderDetail($params)
    {
        // Hummingbird appelle le hook sans paramètre : la commande est celle que
        // le contrôleur cœur a assignée APRÈS son contrôle d'appartenance
        // (client connecté, ou e-mail + référence en suivi invité). Jamais
        // Tools::getValue('id_order'), qui n'a pas ce contrôle.
        if (empty($params['order'])) {
            $tpl = $this->context->smarty->getTemplateVars('order');
            $idOrder = 0;
            if ((is_array($tpl) || $tpl instanceof ArrayAccess) && isset($tpl['details'])) {
                $details = $tpl['details'];
                $idOrder = (is_array($details) || $details instanceof ArrayAccess) && isset($details['id']) ? (int) $details['id'] : 0;
            }
            if ($idOrder > 0) {
                $params['order'] = new Order($idOrder);
            }
        }
        if (empty($params['order']) || !Validate::isLoadedObject($params['order'])) {
            return '';
        }
        /** @var Order $order */
        $order = $params['order'];
        $eligibility = RetractationRequest::getOrderEligibility($order);

        $existing = RetractationRequest::getByOrder((int) $order->id);
        $rule = RetractationRules::forOrder($order);
        $this->context->smarty->assign([
            'retractation_eligible' => $eligibility['eligible'],
            'retractation_deadline_text' => $eligibility['deadline_text'],
            'retractation_id_order' => (int) $order->id,
            'retractation_token' => $this->getOrderToken($order),
            'retractation_existing' => $existing,
            'retractation_existing_label' => $existing ? $this->getStatusLabel($existing['status'], $rule['legal']) : '',
            'retractation_slip_url' => RetractationRequest::canDownloadReturnSlip($existing) ? RetractationWorkflow::returnSlipUrl($order) : '',
            'retractation_legal' => $rule['legal'],
            'retractation_days' => (int) $rule['days'],
            'retractation_form_title' => $rule['form_title'],
        ]);

        return $this->display(__FILE__, 'views/templates/hook/order-detail.tpl');
    }

    /**
     * Encart en tête de la fiche commande du back-office (installation et
     * upgrade 1.7.0). displayAdminOrder ne sert qu'à PS 1.7.6, dont la page
     * commande n'a pas displayAdminOrderTop.
     */
    public function registerAdminOrderHooks()
    {
        return $this->registerHook('displayAdminOrderTop') && $this->registerHook('displayAdminOrder');
    }

    public function hookDisplayAdminOrderTop($params)
    {
        return $this->renderAdminOrderBlock(isset($params['id_order']) ? (int) $params['id_order'] : 0);
    }

    public function hookDisplayAdminOrder($params)
    {
        if (version_compare(_PS_VERSION_, '1.7.7.0', '>=')) {
            return ''; // déjà affiché par displayAdminOrderTop
        }

        return $this->renderAdminOrderBlock(isset($params['id_order']) ? (int) $params['id_order'] : 0);
    }

    /**
     * Demandes de rétractation de la commande, pour que l'employé qui ouvre la
     * commande voie qu'une procédure existe (et n'expédie pas une commande
     * rétractée). Lecture seule : les gestes SAV restent dans la fiche demande.
     */
    protected function renderAdminOrderBlock($idOrder)
    {
        $employee = $this->context->employee;
        if ($idOrder <= 0 || !$employee || !$employee->can('view', 'AdminRetractation')) {
            return '';
        }
        $ids = Db::getInstance()->executeS(
            'SELECT `id_retractation_request` FROM `' . _DB_PREFIX_ . 'retractation_request`
             WHERE `id_order` = ' . (int) $idOrder . '
             ORDER BY `date_add` DESC, `id_retractation_request` DESC'
        );
        if (!$ids) {
            return '';
        }

        $labels = RetractationRequest::getAdminStatusLabels();
        $active = [RetractationRequest::STATUS_PENDING, RetractationRequest::STATUS_ACCEPTED];
        $requests = [];
        $hasActive = false;
        foreach ($ids as $row) {
            $request = new RetractationRequest((int) $row['id_retractation_request']);
            if (!Validate::isLoadedObject($request)) {
                continue;
            }
            $isActive = in_array($request->status, $active, true);
            $hasActive = $hasActive || $isActive;
            $lastNote = '';
            foreach (RetractationWorkflow::history($request) as $h) {
                if (trim((string) $h['comment']) !== '') {
                    $lastNote = (string) $h['comment'];
                }
            }
            $requests[] = [
                'reference' => $request->reference,
                'status_label' => isset($labels[$request->status]) ? $labels[$request->status] : $request->status,
                'active' => $isActive,
                'not_shipped' => $isActive && $request->shipping_phase === 'pending',
                'date_add' => Tools::displayDate($request->date_add),
                'deadline' => RetractationRequest::isRealDeliveryDate($request->legal_deadline)
                    ? Tools::displayDate($request->legal_deadline) : '',
                'note' => $lastNote,
                'link' => $this->context->link->getAdminLink('AdminRetractation', true, [], [
                    'id_retractation_request' => (int) $request->id,
                    'viewretractation_request' => 1,
                ]),
            ];
        }
        if (!$requests) {
            return '';
        }
        $this->context->smarty->assign(['rc_requests' => $requests, 'rc_has_active' => $hasActive]);

        return $this->display(__FILE__, 'views/templates/hook/admin-order.tpl');
    }

    /**
     * Cartes pour le JS de la page "Mes commandes" :
     *  - eligible : id_order => infos bouton "Se rétracter" ;
     *  - statuses : id_order => libellé de la demande active (badge).
     *
     * @return array{eligible: array, statuses: array}
     */
    public function getOrdersMaps($idCustomer)
    {
        $eligible = [];
        $statuses = [];
        $legal = RetractationRules::forCustomer($idCustomer)['legal'];
        foreach (Order::getCustomerOrders($idCustomer) as $row) {
            $order = new Order((int) $row['id_order']);
            if (!Validate::isLoadedObject($order)) {
                continue;
            }

            $existing = RetractationRequest::getByOrder((int) $order->id);
            if ($existing) {
                $statuses[(int) $order->id] = $this->getStatusLabel($existing['status'], $legal);
            }

            $eligibility = RetractationRequest::getOrderEligibility($order);
            if ($eligibility['eligible']) {
                $eligible[(int) $order->id] = [
                    'reference' => $order->reference,
                    'deadline' => $eligibility['deadline_text'],
                    'token' => $this->getOrderToken($order),
                ];
            }
        }

        return ['eligible' => $eligible, 'statuses' => $statuses];
    }

    /**
     * Langue d'envoi des emails : celle de la commande si le template existe
     * dans mails/<iso>/, sinon anglais, sinon langue par défaut.
     */
    public static function getMailLangId($idLang, $template = 'retractation_accuse')
    {
        $dir = _PS_MODULE_DIR_ . 'retractationcommande/mails/';
        $iso = Language::getIsoById((int) $idLang);
        if ($iso && file_exists($dir . $iso . '/' . $template . '.html')) {
            return (int) $idLang;
        }
        $en = (int) Language::getIdByIso('en');
        if ($en && file_exists($dir . 'en/' . $template . '.html')) {
            return $en;
        }

        return (int) Configuration::get('PS_LANG_DEFAULT');
    }

    /**
     * Jeton anti-CSRF par commande, partagé avec les front controllers.
     * Dérivé de la clé secrète du client : ne peut être forgé, et permet
     * aussi le parcours invité (délivré après vérification email + référence).
     */
    public function getOrderToken(Order $order)
    {
        $customer = new Customer((int) $order->id_customer);

        return Tools::hash('retractation/' . (int) $order->id . '/' . $customer->secure_key);
    }
}
