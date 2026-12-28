<?php
/**
 * Aviso de transportistas no disponibles para el carrito actual, en JSON.
 * Lo pide views/js/front.js en OnePageCheckoutPS cuando recarga los transportistas.
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class RestrictshippingNoticeModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    public function initContent()
    {
        if (ob_get_length()) {
            ob_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        die(json_encode(array('html' => $this->module->renderCartNotice())));
    }
}
