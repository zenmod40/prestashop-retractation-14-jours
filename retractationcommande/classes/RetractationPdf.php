<?php
/**
 * Génération de l'accusé de réception PDF de la rétractation
 * (art. L221-21 al. 3 : accusé de réception obligatoire quand la
 * rétractation est déposée via le site du professionnel).
 *
 * Utilise TCPDF embarqué par PrestaShop. Les PDF sont stockés dans
 * modules/retractationcommande/pdf/ (accès direct bloqué par .htaccess),
 * servis via le front controller après contrôle de propriété.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class RetractationPdf
{
    /**
     * Rend un PDF en mémoire (A4, marges 15 mm). $appendHtml ajoute une
     * page (rappel des droits : PDF multi-pages, affiché en pièce jointe par
     * Apple Mail au lieu d'être prévisualisé dans le corps du message).
     *
     * @return string|null contenu PDF, null si TCPDF indisponible
     */
    public static function render($html, $appendHtml = null, $title = 'Accusé de réception — rétractation')
    {
        if (!class_exists('TCPDF')) {
            return null;
        }

        // TCPDF::Error() fait un die() qui couperait la réponse au client :
        // ici il lève une exception, que l'appelant intercepte et consigne.
        // (La constante K_TCPDF_THROW_EXCEPTION_ERROR ne peut pas servir : la
        // config TCPDF de PrestaShop la définit à false sans garde.)
        $pdf = new class('P', 'mm', 'A4', true, 'UTF-8') extends TCPDF {
            public function Error($msg)
            {
                $this->_destroy(true);
                throw new Exception('TCPDF ERROR: ' . $msg);
            }
        };
        $pdf->SetCreator(Configuration::get('PS_SHOP_NAME'));
        $pdf->SetAuthor(Configuration::get('PS_SHOP_NAME'));
        $pdf->SetTitle($title);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(15, 15, 15);
        $pdf->SetAutoPageBreak(true, 15);
        $pdf->AddPage();
        $pdf->writeHTML($html, true, false, true, false, '');
        if ($appendHtml) {
            $pdf->AddPage();
            $pdf->writeHTML($appendHtml, true, false, true, false, '');
        }

        return $pdf->Output('document.pdf', 'S');
    }

    /**
     * Rend et enregistre un PDF dans pdf/ (accès direct bloqué).
     *
     * @return string|null nom de fichier, null si TCPDF indisponible
     */
    public static function generate($html, $idRequest, $appendHtml = null, $prefix = 'accuse_retractation')
    {
        $content = self::render($html, $appendHtml);
        if ($content === null) {
            return null;
        }

        $dir = self::getStorageDir();
        $prefix = preg_replace('/[^a-z0-9_]/i', '', (string) $prefix) ?: 'accuse_retractation';
        $filename = sprintf('%s_%d_%s.pdf', $prefix, (int) $idRequest, Tools::passwdGen(12, 'ALPHANUMERIC'));
        // Écriture par PHP plutôt que par TCPDF (mode 'F' = die() si le dossier
        // n'est pas inscriptible) : l'échec devient une exception consignée.
        if (@file_put_contents($dir . $filename, $content) === false) {
            throw new PrestaShopException('Écriture impossible dans ' . $dir . ' (droits du dossier ?)');
        }

        return $filename;
    }

    /**
     * PDF mis en cache dans pdf/ sous une clé (contenu de la configuration) :
     * rendu une fois, refait quand la clé change. Les anciennes versions du
     * même préfixe sont supprimées.
     *
     * @return string|null contenu PDF
     */
    public static function cached($key, $prefix, callable $render)
    {
        $dir = self::getStorageDir();
        $prefix = preg_replace('/[^a-z0-9_]/i', '', (string) $prefix);
        $file = $dir . $prefix . '_' . substr(md5((string) $key), 0, 16) . '.pdf';
        if (is_file($file)) {
            return (string) file_get_contents($file);
        }
        $content = $render();
        if ($content) {
            foreach (glob($dir . $prefix . '_*.pdf') ?: [] as $old) {
                @unlink($old);
            }
            @file_put_contents($file, $content);
        }

        return $content;
    }

    /**
     * Envoie un PDF au navigateur et termine la requête.
     */
    public static function send($content, $downloadName)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '-', (string) $downloadName) . '"');
        header('Content-Length: ' . strlen($content));
        header('X-Robots-Tag: noindex');
        echo $content;
        exit;
    }

    /**
     * Chemin absolu d'un PDF existant, null sinon.
     */
    public static function getPath($filename)
    {
        $filename = basename((string) $filename);
        $path = self::getStorageDir() . $filename;

        return ($filename && file_exists($path)) ? $path : null;
    }

    protected static function getStorageDir()
    {
        $dir = _PS_MODULE_DIR_ . 'retractationcommande/pdf/';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        if (!file_exists($dir . '.htaccess')) {
            // Accès direct bloqué — compatible Apache 2.4 (Require) et 2.2 (Order/Deny).
            file_put_contents(
                $dir . '.htaccess',
                "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n"
            );
        }
        if (!file_exists($dir . 'index.php')) {
            file_put_contents($dir . 'index.php', "<?php\nheader('Location: ../');\nexit;\n");
        }

        return $dir;
    }
}
