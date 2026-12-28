<?php
/**
 * Restricción de Transportistas: días, hora de corte, zonas, festivos y categorías.
 *
 * Los transportistas se quitan siempre en el servidor, dentro del propio cálculo del carrito,
 * así que vale para el pedido nativo y para OnePageCheckoutPS:
 * - PrestaShop 8 o superior: hook actionFilterDeliveryOptionList.
 * - 1.6 y 1.7, donde ese hook no existe: se filtra la lista de Carrier::getCarriers()
 *   que el núcleo guarda en su caché durante la petición.
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/RestrictshippingUpdater.php';
require_once dirname(__FILE__) . '/classes/RestrictshippingSchedule.php';

class RestrictShipping extends Module
{
    const KEY_ENABLED = 'RESTRICT_SHIPPING_ENABLED';
    const KEY_PRODUCT = 'RESTRICT_SHIPPING_PRODUCT';
    const KEY_MESSAGE = 'RESTRICT_SHIPPING_TEXT';
    const KEY_RULES = 'RESTRICT_SHIPPING_RULES';
    const KEY_HOLIDAYS = 'RESTRICT_SHIPPING_HOLIDAYS';

    /** Ajuste de la 1.0.0 y la 1.1.0, guardado por id_carrier */
    const KEY_OLD_RULES = 'RESTRICT_SHIPPING_CARRIERS';
    const KEY_OLD_MESSAGE = 'RESTRICT_SHIPPING_MESSAGE';

    /** Segundos que se respeta el transportista ya elegido mientras el cliente paga */
    const PAYMENT_GRACE = 3600;

    /** @var array transportistas quitados en el último cálculo: id_carrier => datos para el aviso */
    protected static $removed = array();

    /** @var array listas originales del núcleo en 1.6/1.7, para poder volver a filtrarlas */
    protected static $legacyLists = array();

    /** @var array última modificación de cada carrito al empezar la petición */
    protected static $cartDates = array();

    /** @var bool evita repetir el aviso si la página llama a varios hooks */
    protected static $noticeShown = false;

    public function __construct()
    {
        $this->name = 'restrictshipping';
        $this->tab = 'shipping_logistics';
        $this->version = '1.2.0';
        $this->author = 'josra';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = array('min' => '1.6', 'max' => _PS_VERSION_);
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Restricción de Transportistas');
        $this->description = $this->l('Elige qué días y hasta qué hora se puede usar cada transportista, con días distintos por zona, festivos y categorías. Cuando un transportista no está disponible, no se ofrece al hacer el pedido y el cliente ve sus días y la próxima fecha. Útil para productos frescos, entregas sin fin de semana o rutas con días fijos.');
        $this->confirmUninstall = $this->l('¿Seguro que quieres desinstalar? Se borrarán los días configurados de cada transportista.');
    }

    /* ------------------------------------------------------------------ */
    /* Instalación                                                         */
    /* ------------------------------------------------------------------ */

    public function install()
    {
        return parent::install()
            && Configuration::updateValue(self::KEY_ENABLED, 1)
            && Configuration::updateValue(self::KEY_PRODUCT, 1)
            && Configuration::updateValue(self::KEY_RULES, json_encode(array()))
            && $this->saveHolidays('')
            && $this->saveMessages(array())
            && $this->registerMissingHooks()
            && $this->getUpdater()->registerHooks();
    }

    public function uninstall()
    {
        $this->getUpdater()->notifyUninstall();

        foreach (array(self::KEY_ENABLED, self::KEY_PRODUCT, self::KEY_MESSAGE, self::KEY_RULES, self::KEY_HOLIDAYS, self::KEY_OLD_RULES, self::KEY_OLD_MESSAGE) as $key) {
            Configuration::deleteByName($key);
        }
        Configuration::deleteByName('RESTRICTSHIPPING_UPD_TS');
        Configuration::deleteByName('RESTRICTSHIPPING_UPD_INFO');
        Configuration::deleteByName('RESTRICTSHIPPING_UPD_SU');
        Configuration::deleteByName('RESTRICTSHIPPING_UPD_LT');

        return parent::uninstall();
    }

    protected static function hasNativeFilter()
    {
        return version_compare(_PS_VERSION_, '8.0.0', '>=');
    }

    /** Hooks del módulo en esta versión de PrestaShop (los del actualizador van aparte) */
    public function getModuleHooks()
    {
        $hooks = array('actionFrontControllerSetMedia', 'displayBeforeCarrier', 'displayAfterCarrier');
        $hooks[] = version_compare(_PS_VERSION_, '1.7.0.0', '>=') ? 'displayProductAdditionalInfo' : 'displayProductButtons';
        if (self::hasNativeFilter()) {
            $hooks[] = 'actionFilterDeliveryOptionList';
        } else {
            $hooks[] = 'actionDispatcher';
            $hooks[] = 'actionCartSave';
            $hooks[] = 'actionObjectAddressAddAfter';
            $hooks[] = 'actionObjectAddressUpdateAfter';
            $hooks[] = 'displayCarrierList';
        }

        return $hooks;
    }

    public function registerMissingHooks()
    {
        $ok = true;
        foreach ($this->getModuleHooks() as $hook) {
            if (!$this->isRegisteredInHook($hook)) {
                $ok = $this->registerHook($hook) && $ok;
            }
        }

        return $ok;
    }

    /** Paso de la 1.0.0 o la 1.1.0 a la 1.2.0 (lo llama upgrade/upgrade-1.2.0.php) */
    public function upgradeTo120()
    {
        $old = array('header', 'displayHeader', 'displayShoppingCartFooter', 'actionCarrierProcess', 'actionObjectCarrierUpdateAfter');
        if (self::hasNativeFilter()) {
            $old[] = 'displayCarrierList';
        }
        foreach ($old as $hook) {
            if ($this->isRegisteredInHook($hook)) {
                $this->unregisterHook($hook);
            }
        }

        // Los días pasan a guardarse por id_reference, tienda por tienda
        $ok = true;
        foreach (Shop::getShops(false, null, true) as $idShop) {
            $idShop = (int) $idShop;
            $idGroup = (int) Shop::getGroupFromShop($idShop);
            if (!Configuration::get(self::KEY_RULES, null, $idGroup, $idShop)) {
                $ok = Configuration::updateValue(self::KEY_RULES, json_encode($this->getRules($idShop)), false, $idGroup, $idShop) && $ok;
            }
            if (!Configuration::get(self::KEY_MESSAGE, (int) Configuration::get('PS_LANG_DEFAULT'), $idGroup, $idShop)) {
                // La versión anterior guardaba las comillas con una barra delante
                $message = trim(stripslashes((string) Configuration::get(self::KEY_OLD_MESSAGE, null, $idGroup, $idShop)));
                if (strpos($message, 'Este transportista no está disponible hoy. Días disponibles: {days}') === 0) {
                    $message = '';
                } elseif ($message !== '' && strpos($message, '{carrier}') === false) {
                    $message = '{carrier}: ' . $message;
                }
                $ok = $this->saveMessages(array_fill_keys(Language::getLanguages(false, false, true), $message), $idGroup, $idShop) && $ok;
            }
        }
        if (Configuration::get(self::KEY_PRODUCT) === false) {
            Configuration::updateGlobalValue(self::KEY_PRODUCT, 1);
        }

        return $this->registerMissingHooks() && $this->getUpdater()->registerHooks() && $ok;
    }

    /* ------------------------------------------------------------------ */
    /* Ajustes                                                             */
    /* ------------------------------------------------------------------ */

    public function getDefaultMessage()
    {
        return $this->l('{carrier}: se puede elegir {days}. Próxima fecha: {next}.');
    }

    /** Guarda el mensaje por idioma; vacío = el mensaje por defecto */
    protected function saveMessages(array $messages, $idGroup = null, $idShop = null)
    {
        $values = array();
        foreach (Language::getLanguages(false) as $language) {
            $id = (int) $language['id_lang'];
            $text = isset($messages[$id]) ? trim(preg_replace('/\s+/', ' ', strip_tags((string) $messages[$id]))) : '';
            $values[$id] = $text !== '' ? $text : $this->getDefaultMessage();
        }

        return Configuration::updateValue(self::KEY_MESSAGE, $values, false, $idGroup, $idShop);
    }

    /**
     * Reglas por id_reference, siempre completas.
     */
    public function getRules($idShop = null)
    {
        $raw = Configuration::get(self::KEY_RULES, null, null, $idShop);
        $rules = $raw ? json_decode($raw, true) : null;
        if (!is_array($rules)) {
            $rules = $this->convertOldRules(json_decode((string) Configuration::get(self::KEY_OLD_RULES, null, null, $idShop), true));
        }
        foreach ($rules as $reference => $rule) {
            $rules[$reference] = array_merge(
                array('days' => array(), 'zones' => array(), 'dates' => '', 'categories' => array()),
                (array) $rule
            );
        }

        return $rules;
    }

    /**
     * Reglas antiguas (por id_carrier) a id_reference. Los transportistas editados desde
     * entonces siguen en la tabla como borrados, así que también se recuperan.
     */
    protected function convertOldRules($old)
    {
        $rules = array();
        if (!is_array($old) || !$old) {
            return $rules;
        }
        $rows = Db::getInstance()->executeS('SELECT `id_carrier`, `id_reference` FROM `' . _DB_PREFIX_ . 'carrier`
            WHERE `id_carrier` IN (' . implode(',', array_map('intval', array_keys($old))) . ')
            ORDER BY `id_carrier` ASC');
        foreach ($rows ? $rows : array() as $row) {
            $config = $old[(int) $row['id_carrier']];
            if (empty($config['days']) || !is_array($config['days'])) {
                continue;
            }
            // Si hay dos versiones del mismo transportista, manda la más reciente
            $rules[(int) $row['id_reference']] = array('days' => array_fill_keys(array_map('intval', $config['days']), ''));
        }

        return $rules;
    }

    /** Festivos comunes. En JSON, porque Configuration quita los saltos de línea del texto normal */
    protected function getHolidays()
    {
        return (string) json_decode((string) Configuration::get(self::KEY_HOLIDAYS), true);
    }

    protected function saveHolidays($text)
    {
        return Configuration::updateValue(self::KEY_HOLIDAYS, json_encode((string) $text));
    }

    protected function saveRules(array $rules)
    {
        return Configuration::updateValue(self::KEY_RULES, json_encode($rules));
    }

    /** Fechas cerradas de una regla: las suyas y los festivos comunes */
    protected function getClosedDates(array $rule)
    {
        return array_merge(
            RestrictshippingSchedule::parseDates($this->getHolidays()),
            RestrictshippingSchedule::parseDates($rule['dates'])
        );
    }

    protected function getDayNames()
    {
        return array(
            1 => $this->l('lunes'),
            2 => $this->l('martes'),
            3 => $this->l('miércoles'),
            4 => $this->l('jueves'),
            5 => $this->l('viernes'),
            6 => $this->l('sábado'),
            7 => $this->l('domingo'),
        );
    }

    protected function describeDays(array $days)
    {
        if (!$days) {
            return $this->l('ningún día');
        }
        $parts = array();
        foreach ($this->getDayNames() as $day => $name) {
            if (isset($days[$day])) {
                $parts[] = $name . ($days[$day] !== '' ? ' ' . sprintf($this->l('(hasta las %s)'), $days[$day]) : '');
            }
        }

        return implode(', ', $parts);
    }

    protected function describeNext($next)
    {
        if (!$next) {
            return $this->l('sin fecha prevista');
        }
        $names = $this->getDayNames();

        return $names[(int) $next->format('N')] . ' ' . $next->format('d/m/Y');
    }

    protected function getCarrierLabel($name)
    {
        return (string) $name === '0' ? Configuration::get('PS_SHOP_NAME') : $name;
    }

    /* ------------------------------------------------------------------ */
    /* Qué transportistas no se ofrecen ahora                              */
    /* ------------------------------------------------------------------ */

    /**
     * ¿Hay que filtrar en esta petición? En el back-office no: ahí manda quien crea el pedido.
     */
    protected function isFilterActive()
    {
        return !defined('_PS_ADMIN_DIR_') && Configuration::get(self::KEY_ENABLED) && $this->getRules();
    }

    /** ¿Es la petición de un módulo de pago (volver del banco, confirmar) o un PHP suelto? */
    protected function isPaymentRequest()
    {
        if (isset($_SERVER['SCRIPT_NAME']) && basename($_SERVER['SCRIPT_NAME']) !== 'index.php') {
            return true;
        }
        $name = Tools::getValue('module');
        if (Tools::getValue('fc') !== 'module' || !$name || !Validate::isModuleName($name) || $name === 'onepagecheckoutps') {
            return false;
        }

        return Module::getInstanceByName($name) instanceof PaymentModule;
    }

    /**
     * Momentos en los que basta con que el transportista estuviera disponible. Normalmente solo
     * ahora. Si el cliente está pagando, también cuando eligió: sin esto, pasar la hora de corte
     * en la página del banco cambiaría el transportista (y el total) de un pedido ya pagado.
     *
     * @return DateTime[]|null null si no hay que restringir
     */
    protected function getMoments($cart)
    {
        $moments = array(new DateTime());
        if (!$this->isPaymentRequest() || !Validate::isLoadedObject($cart)) {
            return $moments;
        }
        $id = (int) $cart->id;
        $cookie = $this->context->cookie;
        if (!isset($cookie->id_cart) || (int) $cookie->id_cart !== $id) {
            // Aviso del banco de servidor a servidor: el pago ya está hecho
            return null;
        }
        if (!isset(self::$cartDates[$id])) {
            self::$cartDates[$id] = (string) $cart->date_upd;
        }
        $chosen = strtotime(self::$cartDates[$id]);
        if ($chosen && $chosen <= time() && $chosen > time() - self::PAYMENT_GRACE) {
            $moments[] = new DateTime(self::$cartDates[$id]);
        }

        return $moments;
    }

    /** ¿Lleva alguno de estos productos una de las categorías (o de sus subcategorías)? */
    protected function productsMatch(array $products, array $categories)
    {
        if (!$categories) {
            return true;
        }
        if (!$products) {
            return false;
        }

        return (bool) Db::getInstance()->getValue('SELECT cp.`id_product`
            FROM `' . _DB_PREFIX_ . 'category_product` cp
            INNER JOIN `' . _DB_PREFIX_ . 'category` c ON c.`id_category` = cp.`id_category`
            INNER JOIN `' . _DB_PREFIX_ . 'category` s ON c.`nleft` >= s.`nleft` AND c.`nright` <= s.`nright`
            WHERE cp.`id_product` IN (' . implode(',', array_map('intval', $products)) . ')
            AND s.`id_category` IN (' . implode(',', array_map('intval', $categories)) . ')');
    }

    protected function getCartProducts($cart)
    {
        $rows = Db::getInstance()->executeS('SELECT DISTINCT `id_product` FROM `' . _DB_PREFIX_ . 'cart_product` WHERE `id_cart` = ' . (int) $cart->id);

        return $rows ? array_map('intval', array_column($rows, 'id_product')) : array();
    }

    /**
     * Reglas que ahora mismo impiden usar el transportista en una zona.
     *
     * @return array id_reference => datos para el aviso (days, next)
     */
    protected function getBlocked(array $products, $idZone, array $moments)
    {
        $blocked = array();
        foreach ($this->getRules() as $reference => $rule) {
            $closed = $this->getClosedDates($rule);
            foreach ($moments as $moment) {
                if (RestrictshippingSchedule::isAvailable($rule, $idZone, $moment, $closed)) {
                    continue 2;
                }
            }
            if (!$this->productsMatch($products, $rule['categories'])) {
                continue;
            }
            $blocked[(int) $reference] = array(
                'days' => $this->describeDays(RestrictshippingSchedule::getDays($rule, $idZone)),
                'next' => $this->describeNext(RestrictshippingSchedule::getNext($rule, $idZone, new DateTime(), $closed)),
            );
        }

        return $blocked;
    }

    protected function getDefaultZone()
    {
        $country = new Country((int) Configuration::get('PS_COUNTRY_DEFAULT'));

        return (int) $country->id_zone;
    }

    protected function getZone($idAddress)
    {
        return $idAddress ? (int) Address::getZoneById((int) $idAddress) : $this->getDefaultZone();
    }

    /* ------------------------------------------------------------------ */
    /* Filtro en PrestaShop 8 o superior                                   */
    /* ------------------------------------------------------------------ */

    public function hookActionFilterDeliveryOptionList($params)
    {
        self::$removed = array();
        if (!isset($params['delivery_option_list']) || !$this->isFilterActive()) {
            return;
        }
        $cart = $this->context->cart;
        $moments = $this->getMoments($cart);
        if (!$moments || !Validate::isLoadedObject($cart)) {
            return;
        }

        $products = $this->getCartProducts($cart);
        $list = &$params['delivery_option_list'];
        foreach ($list as $idAddress => $options) {
            $blocked = $this->getBlocked($products, $this->getZone($idAddress), $moments);
            if (!$blocked) {
                continue;
            }
            foreach ($options as $key => $option) {
                foreach (isset($option['carrier_list']) ? $option['carrier_list'] : array() as $idCarrier => $data) {
                    $carrier = isset($data['instance']) ? $data['instance'] : new Carrier((int) $idCarrier);
                    $reference = (int) $carrier->id_reference;
                    if (isset($blocked[$reference])) {
                        // Una opción puede repartir el pedido entre varios: sin uno de ellos no sirve
                        unset($list[$idAddress][$key]);
                        $this->addRemoved($idCarrier, $carrier->name, $blocked[$reference]);
                    }
                }
            }
        }
    }

    protected function addRemoved($idCarrier, $name, array $info)
    {
        self::$removed[(int) $idCarrier] = array('name' => $this->getCarrierLabel($name)) + $info;
    }

    /* ------------------------------------------------------------------ */
    /* Filtro en PrestaShop 1.6 y 1.7                                      */
    /* ------------------------------------------------------------------ */

    /** Antes de ejecutar la página: el carrito aún no está en el contexto y se lee de la cookie */
    public function hookActionDispatcher($params)
    {
        $this->filterCoreList($this->context->cart);
    }

    /** Han cambiado los productos, la dirección o el cliente del carrito */
    public function hookActionCartSave($params)
    {
        $this->filterCoreList(isset($params['cart']) ? $params['cart'] : $this->context->cart);
    }

    public function hookActionObjectAddressAddAfter($params)
    {
        $this->filterCoreList($this->context->cart);
    }

    public function hookActionObjectAddressUpdateAfter($params)
    {
        $this->filterCoreList($this->context->cart);
    }

    /**
     * El carrito saca los transportistas de Carrier::getCarriers(), que guarda su lista en la
     * caché de la petición. Se pide la misma lista antes que él y se deja ya filtrada: el núcleo
     * calcula después precios y opciones solo con los disponibles.
     */
    protected function filterCoreList($cart)
    {
        if (self::hasNativeFilter() || !$this->isFilterActive()) {
            return;
        }
        if (!Validate::isLoadedObject($cart)) {
            $cookie = $this->context->cookie;
            $cart = isset($cookie->id_cart) && $cookie->id_cart ? new Cart((int) $cookie->id_cart) : null;
        }
        if (!Validate::isLoadedObject($cart)) {
            return;
        }
        $moments = $this->getMoments($cart);
        if (!$moments) {
            return;
        }

        // Las mismas zonas y grupos con los que preguntará el núcleo
        $zones = array($this->getZone((int) $cart->id_address_delivery) => true);
        $rows = Db::getInstance()->executeS('SELECT DISTINCT `id_address_delivery` FROM `' . _DB_PREFIX_ . 'cart_product` WHERE `id_cart` = ' . (int) $cart->id);
        foreach ($rows ? $rows : array() as $row) {
            $zones[$this->getZone((int) $row['id_address_delivery'])] = true;
        }
        $groups = Customer::getGroupsStatic((int) $cart->id_customer);
        if (!$groups) {
            $groups = array(Configuration::get('PS_UNIDENTIFIED_GROUP'));
        }
        $idLang = (int) $this->context->language->id;
        foreach (array_keys($zones) as $idZone) {
            $id = $idLang . '-' . $idZone . '-' . implode(',', $groups);
            if (!isset(self::$legacyLists[$id])) {
                $list = $this->readCoreList($idLang, $idZone, $groups);
                if ($list) {
                    self::$legacyLists[$id] = $list;
                }
            }
        }

        // Se filtran todas otra vez: pueden haber cambiado los productos del carrito
        self::$removed = array();
        $products = $this->getCartProducts($cart);
        foreach (self::$legacyLists as $list) {
            $blocked = $this->getBlocked($products, $list['zone'], $moments);
            $rows = array();
            foreach ($list['rows'] as $row) {
                $reference = (int) $row['id_reference'];
                if (!isset($blocked[$reference])) {
                    $rows[] = $row;
                } elseif (isset($zones[$list['zone']])) {
                    $this->addRemoved($row['id_carrier'], $row['name'], $blocked[$reference]);
                }
            }
            Cache::store($list['key'], $rows);
        }
        Cache::clean('Carrier::getAvailableCarrierList_getCarriersForOrder_*');
    }

    /** Pide la lista al núcleo y localiza dónde la ha guardado */
    protected function readCoreList($idLang, $idZone, array $groups)
    {
        // Se guardan las ya filtradas y se quita el resto, para que la nueva se distinga
        Cache::clean('Carrier::getCarriers_*');
        $rows = Carrier::getCarriers($idLang, true, false, $idZone, $groups, Carrier::PS_CARRIERS_AND_CARRIER_MODULES_NEED_RANGE);
        foreach (array_keys(Cache::retrieveAll()) as $key) {
            if (strpos($key, 'Carrier::getCarriers_') === 0) {
                return array('key' => $key, 'zone' => (int) $idZone, 'rows' => is_array($rows) ? $rows : array());
            }
        }

        return null;
    }

    /* ------------------------------------------------------------------ */
    /* Avisos al cliente                                                   */
    /* ------------------------------------------------------------------ */

    public function hookActionFrontControllerSetMedia($params)
    {
        // En 1.6/1.7 la página ya puede haber cambiado de idioma o de cliente
        $this->filterCoreList($this->context->cart);

        $controller = $this->context->controller;
        $page = isset($controller->php_self) ? (string) $controller->php_self : '';
        $isOpc = Tools::getValue('module') === 'onepagecheckoutps';
        if (!$isOpc && !in_array($page, array('order', 'order-opc', 'product'), true)) {
            return;
        }
        if (!$this->isFilterActive()) {
            return;
        }
        $controller->addCSS($this->_path . 'views/css/front.css');
        if ($page !== 'product' && ($isOpc || Module::isEnabled('onepagecheckoutps'))) {
            Media::addJsDef(array('restrictshipping_notice_url' => $this->context->link->getModuleLink($this->name, 'notice', array(), true)));
            $controller->addJS($this->_path . 'views/js/front.js');
        }
    }

    public function hookDisplayBeforeCarrier($params)
    {
        return $this->renderNoticeOnce();
    }

    public function hookDisplayAfterCarrier($params)
    {
        return $this->renderNoticeOnce();
    }

    public function hookDisplayCarrierList($params)
    {
        return $this->renderNoticeOnce();
    }

    protected function renderNoticeOnce()
    {
        if (self::$noticeShown) {
            return '';
        }
        $html = $this->renderCartNotice();
        self::$noticeShown = $html !== '';

        return $html;
    }

    /** Aviso con los transportistas que se han quitado de este carrito (vacío si no hay ninguno) */
    public function renderCartNotice()
    {
        $cart = $this->context->cart;
        if (!$this->isFilterActive() || !Validate::isLoadedObject($cart) || $cart->isVirtualCart()) {
            return '';
        }
        // Obliga a calcular las opciones, si no lo estaban ya
        $left = array_filter((array) $cart->getDeliveryOptionList());

        return $this->renderNotice(self::$removed, $left ? 'some' : 'none');
    }

    protected function renderNotice(array $carriers, $mode)
    {
        if (!$carriers) {
            return '';
        }
        $message = (string) Configuration::get(self::KEY_MESSAGE, (int) $this->context->language->id);
        if ($message === '') {
            $message = $this->getDefaultMessage();
        }
        $lines = array();
        foreach ($carriers as $carrier) {
            $lines[] = strtr($message, array(
                '{carrier}' => $carrier['name'],
                '{days}' => $carrier['days'],
                '{next}' => $carrier['next'],
            ));
        }
        $this->context->smarty->assign(array('rs_mode' => $mode, 'rs_lines' => array_unique($lines)));

        return $this->context->smarty->fetch($this->local_path . 'views/templates/hook/notice.tpl');
    }

    public function hookDisplayProductButtons($params)
    {
        return $this->hookDisplayProductAdditionalInfo($params);
    }

    public function hookDisplayProductAdditionalInfo($params)
    {
        $idProduct = (int) Tools::getValue('id_product');
        if (!$idProduct || !Configuration::get(self::KEY_PRODUCT) || !$this->isFilterActive()) {
            return '';
        }
        // Zona del cliente si ya hay dirección; si no, la del país de la visita
        $cart = $this->context->cart;
        if (Validate::isLoadedObject($cart) && $cart->id_address_delivery) {
            $idZone = $this->getZone((int) $cart->id_address_delivery);
        } else {
            $idZone = (int) $this->context->country->id_zone;
        }
        $blocked = $this->getBlocked(array($idProduct), $idZone, array(new DateTime()));
        if (!$blocked) {
            return '';
        }

        // Solo los transportistas que llegan a esa zona, valen para el cliente y para el producto
        $groups = Customer::getGroupsStatic((int) $this->context->customer->id);
        $rows = Carrier::getCarriers(
            (int) $this->context->language->id,
            true,
            false,
            $idZone,
            $groups ? $groups : array((int) Configuration::get('PS_UNIDENTIFIED_GROUP')),
            Carrier::ALL_CARRIERS
        );
        $own = Db::getInstance()->executeS('SELECT `id_carrier_reference` FROM `' . _DB_PREFIX_ . 'product_carrier`
            WHERE `id_product` = ' . $idProduct . ' AND `id_shop` = ' . (int) $this->context->shop->id);
        $own = $own ? array_map('intval', array_column($own, 'id_carrier_reference')) : array();
        $carriers = array();
        foreach ($rows ? $rows : array() as $row) {
            $reference = (int) $row['id_reference'];
            if (isset($blocked[$reference]) && (!$own || in_array($reference, $own, true))) {
                $carriers[$reference] = array('name' => $this->getCarrierLabel($row['name'])) + $blocked[$reference];
            }
        }

        return $this->renderNotice($carriers, 'product');
    }

    /**
     * Se mantiene por si alguna tienda tiene OnePageCheckoutPS modificado para llamarlo.
     * Los transportistas ya llegan filtrados; aquí solo se añade el aviso si falta.
     */
    public function filterOnePageCheckoutPSCarriers($html, $context)
    {
        return strpos($html, 'restrictshipping-notice') === false ? $this->renderCartNotice() . $html : $html;
    }

    /* ------------------------------------------------------------------ */
    /* Actualizaciones                                                     */
    /* ------------------------------------------------------------------ */

    public function getUpdater()
    {
        return new RestrictshippingUpdater($this);
    }

    /** Aviso periódico al servidor de actualizaciones (solo en el back-office) */
    public function hookActionAdminControllerSetMedia($params)
    {
        $this->getUpdater()->maybePing();
    }

    /** PS 8.1+: la versión nueva aparece en Gestor de módulos > Actualizaciones */
    public function hookActionListModules($params)
    {
        return $this->getUpdater()->getNativeModuleList();
    }

    /* ------------------------------------------------------------------ */
    /* Configuración                                                       */
    /* ------------------------------------------------------------------ */

    /** URL completa de la configuración: una relativa da 404 en PrestaShop 8 y 9 */
    protected function getModuleUrl(array $extra = array())
    {
        if (version_compare(_PS_VERSION_, '9.0.0', '>=')) {
            return $this->context->link->getAdminLink('AdminModules', true, array('route' => 'admin_module_configure_action', 'module_name' => $this->name) + $extra);
        }

        return Tools::getShopDomainSsl(true) . __PS_BASE_URI__ . basename(_PS_ADMIN_DIR_) . '/index.php?'
            . http_build_query(array('controller' => 'AdminModules', 'configure' => $this->name, 'token' => Tools::getAdminTokenLite('AdminModules')) + $extra);
    }

    public function getContent()
    {
        $updater = $this->getUpdater();
        $output = $updater->processRequest();
        $this->registerMissingHooks();

        $reference = (int) Tools::getValue('rs_carrier');
        $carrier = $reference ? $this->getCarrierByReference($reference) : null;
        if ($reference && !$carrier) {
            $output .= $this->displayError($this->l('Ese transportista ya no existe: puede que se haya borrado.'));
        }

        if ($carrier) {
            $draft = null;
            if (Tools::isSubmit('submitRestrictCarrier')) {
                $errors = array();
                $draft = $this->readCarrierForm($carrier, $errors);
                if ($errors) {
                    $output .= $this->displayError(implode('<br>', $errors));
                } else {
                    $output .= $this->saveCarrierForm($carrier, $draft);
                    $carrier = null;
                }
            }
            if ($carrier) {
                return $output . $this->renderCarrierForm($carrier, $draft);
            }
        } elseif (Tools::isSubmit('submitRestrictGeneral')) {
            $output .= $this->saveGeneralForm();
        }

        $forms = $this->renderCarrierList() . $this->renderGeneralForm();
        // El panel de actualizaciones va arriba si hay versión nueva y abajo si no
        $info = $updater->getInfo();
        $panel = $updater->renderPanel();

        return !empty($info['update_available'])
            ? $output . $panel . $forms
            : $output . $forms . $panel;
    }

    protected function getShopCarriers()
    {
        $rows = Db::getInstance()->executeS('SELECT c.`id_carrier`, c.`id_reference`, c.`name`, c.`active`
            FROM `' . _DB_PREFIX_ . 'carrier` c ' . Shop::addSqlAssociation('carrier', 'c') . '
            WHERE c.`deleted` = 0 GROUP BY c.`id_carrier` ORDER BY c.`active` DESC, c.`position` ASC');

        return $rows ? $rows : array();
    }

    protected function getCarrierByReference($reference)
    {
        foreach ($this->getShopCarriers() as $row) {
            if ((int) $row['id_reference'] === (int) $reference) {
                return $row;
            }
        }

        return null;
    }

    protected function getCarrierZones($idCarrier)
    {
        $rows = Db::getInstance()->executeS('SELECT z.`id_zone`, z.`name` FROM `' . _DB_PREFIX_ . 'carrier_zone` cz
            INNER JOIN `' . _DB_PREFIX_ . 'zone` z ON z.`id_zone` = cz.`id_zone`
            WHERE cz.`id_carrier` = ' . (int) $idCarrier . ' ORDER BY z.`name` ASC');

        return $rows ? $rows : array();
    }

    protected function describeCategories(array $categories)
    {
        if (!$categories) {
            return $this->l('Todas');
        }
        $rows = Db::getInstance()->executeS('SELECT DISTINCT cl.`id_category`, cl.`name` FROM `' . _DB_PREFIX_ . 'category_lang` cl
            WHERE cl.`id_lang` = ' . (int) $this->context->language->id . '
            AND cl.`id_shop` = ' . (int) $this->context->shop->id . '
            AND cl.`id_category` IN (' . implode(',', array_map('intval', $categories)) . ')');

        return $rows
            ? implode(', ', array_column($rows, 'name'))
            : $this->l('Las categorías elegidas ya no existen: no se restringe');
    }

    protected function renderCarrierList()
    {
        $rules = $this->getRules();
        $now = new DateTime();
        $list = array();
        foreach ($this->getShopCarriers() as $row) {
            $reference = (int) $row['id_reference'];
            $line = array(
                'name' => $this->getCarrierLabel($row['name']),
                'active' => (bool) $row['active'],
                'url' => $this->getModuleUrl(array('rs_carrier' => $reference)),
                'days' => $this->l('Sin restricción'),
                'zones' => '',
                'categories' => '',
                'available' => true,
                'status' => $this->l('Disponible'),
            );
            if (isset($rules[$reference])) {
                $rule = $rules[$reference];
                $closed = $this->getClosedDates($rule);
                $zones = array();
                foreach ($this->getCarrierZones($row['id_carrier']) as $zone) {
                    if (isset($rule['zones'][(int) $zone['id_zone']])) {
                        $zones[] = $zone['name'] . ': ' . $this->describeDays($rule['zones'][(int) $zone['id_zone']]);
                    }
                }
                $line['days'] = $this->describeDays($rule['days']);
                $line['zones'] = implode(' · ', $zones);
                $line['categories'] = $this->describeCategories($rule['categories']);
                $line['available'] = RestrictshippingSchedule::isAvailable($rule, 0, $now, $closed);
                if (!$line['available']) {
                    $line['status'] = sprintf($this->l('No disponible. Próxima fecha: %s'), $this->describeNext(RestrictshippingSchedule::getNext($rule, 0, $now, $closed)));
                }
            }
            $list[] = $line;
        }
        $this->context->smarty->assign('rs_carriers', $list);

        return $this->context->smarty->fetch($this->local_path . 'views/templates/admin/carriers.tpl');
    }

    protected function getSwitch($name, $label, $desc)
    {
        return array(
            'type' => 'switch',
            'label' => $label,
            'name' => $name,
            'is_bool' => true,
            'desc' => $desc,
            'values' => array(
                array('id' => $name . '_on', 'value' => 1, 'label' => $this->l('Sí')),
                array('id' => $name . '_off', 'value' => 0, 'label' => $this->l('No')),
            ),
        );
    }

    protected function createForm($submit, array $extra, array $values)
    {
        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->currentIndex = $this->getModuleUrl($extra);
        $helper->token = ''; // Ya va en la URL
        $helper->submit_action = $submit;
        $helper->show_toolbar = false;
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $languages = Language::getLanguages(false);
        foreach ($languages as $i => $language) {
            $languages[$i]['is_default'] = (int) ((int) $language['id_lang'] === $helper->default_form_language);
        }
        $helper->tpl_vars = array(
            'fields_value' => $values,
            'languages' => $languages,
            'id_language' => $this->context->language->id,
        );

        return $helper;
    }

    protected function renderGeneralForm()
    {
        $messages = array();
        foreach (Language::getLanguages(false) as $language) {
            $id = (int) $language['id_lang'];
            $text = Configuration::get(self::KEY_MESSAGE, $id);
            $messages[$id] = Tools::getValue(self::KEY_MESSAGE . '_' . $id, $text ? $text : $this->getDefaultMessage());
        }
        $form = array('form' => array(
            'legend' => array('title' => $this->l('Ajustes generales'), 'icon' => 'icon-cogs'),
            'input' => array(
                $this->getSwitch(self::KEY_ENABLED, $this->l('Aplicar las restricciones'), $this->l('Si lo apagas, todos los transportistas se ofrecen siempre y no se pierde nada de lo configurado.')),
                $this->getSwitch(self::KEY_PRODUCT, $this->l('Avisar en la ficha de producto'), $this->l('Muestra qué transportistas del producto no están disponibles ahora en la zona del cliente.')),
                array(
                    'type' => 'textarea',
                    'lang' => true,
                    'label' => $this->l('Mensaje al cliente'),
                    'name' => self::KEY_MESSAGE,
                    'desc' => $this->l('Una línea por transportista. {carrier} es el nombre, {days} sus días y {next} la próxima fecha en que se puede elegir. Vacío, vuelve el mensaje original.'),
                    'rows' => 3,
                    'cols' => 60,
                ),
                array(
                    'type' => 'textarea',
                    'label' => $this->l('Festivos para todos los transportistas'),
                    'name' => self::KEY_HOLIDAYS,
                    'desc' => $this->getDatesHelp(),
                    'rows' => 6,
                    'cols' => 60,
                ),
            ),
            'submit' => array('title' => $this->l('Guardar'), 'name' => 'saveGeneral', 'icon' => 'icon-save'),
        ));
        $values = array(
            self::KEY_ENABLED => (int) Tools::getValue(self::KEY_ENABLED, Configuration::get(self::KEY_ENABLED)),
            self::KEY_PRODUCT => (int) Tools::getValue(self::KEY_PRODUCT, Configuration::get(self::KEY_PRODUCT)),
            self::KEY_MESSAGE => $messages,
            self::KEY_HOLIDAYS => Tools::getValue(self::KEY_HOLIDAYS, $this->getHolidays()),
        );

        return $this->createForm('submitRestrictGeneral', array(), $values)->generateForm(array($form));
    }

    protected function getDatesHelp()
    {
        return $this->l('Una fecha por línea: 25/12 (todos los años), 24/12/2027 (solo ese año) o un periodo, 01/08/2027 - 15/08/2027. Esos días no se ofrece.');
    }

    protected function getDatesErrors($text)
    {
        $wrong = array();
        RestrictshippingSchedule::parseDates($text, $wrong);
        $errors = array();
        foreach ($wrong as $line) {
            $errors[] = sprintf($this->l('No se entiende la fecha «%s»: usa dd/mm, dd/mm/aaaa o un periodo con las dos fechas en el mismo formato y en orden.'), Tools::safeOutput($line));
        }

        return $errors;
    }

    protected function saveGeneralForm()
    {
        $holidays = trim((string) Tools::getValue(self::KEY_HOLIDAYS));
        $errors = $this->getDatesErrors($holidays);
        if ($errors) {
            return $this->displayError($this->l('No se ha guardado.') . '<br>' . implode('<br>', $errors));
        }
        $messages = array();
        foreach (Language::getLanguages(false) as $language) {
            $messages[(int) $language['id_lang']] = Tools::getValue(self::KEY_MESSAGE . '_' . (int) $language['id_lang']);
        }
        $ok = Configuration::updateValue(self::KEY_ENABLED, (int) (bool) Tools::getValue(self::KEY_ENABLED))
            && Configuration::updateValue(self::KEY_PRODUCT, (int) (bool) Tools::getValue(self::KEY_PRODUCT))
            && $this->saveHolidays($holidays)
            && $this->saveMessages($messages);

        return $ok
            ? $this->displayConfirmation($this->l('Ajustes guardados.'))
            : $this->displayError($this->l('No se han podido guardar los ajustes: la base de datos ha rechazado el cambio.'));
    }

    protected function renderCarrierForm(array $carrier, $draft)
    {
        $reference = (int) $carrier['id_reference'];
        $rules = $this->getRules();
        if ($draft !== null) {
            $active = (int) (bool) Tools::getValue('rs_active');
            $rule = $draft;
        } elseif (isset($rules[$reference])) {
            $active = 1;
            $rule = $rules[$reference];
        } else {
            $active = 0;
            $rule = array('days' => array_fill_keys(range(1, 5), ''), 'zones' => array(), 'dates' => '', 'categories' => array());
        }

        $rows = array(array('id' => 0, 'name' => $this->l('General'), 'own' => true, 'days' => $rule['days']));
        foreach ($this->getCarrierZones($carrier['id_carrier']) as $zone) {
            $id = (int) $zone['id_zone'];
            $rows[] = array(
                'id' => $id,
                'name' => $zone['name'],
                'own' => isset($rule['zones'][$id]),
                'days' => isset($rule['zones'][$id]) ? $rule['zones'][$id] : array(),
            );
        }
        $this->context->smarty->assign(array('rs_rows' => $rows, 'rs_day_names' => $this->getDayNames()));

        $root = Category::getRootCategory();
        $form = array('form' => array(
            'legend' => array('title' => $this->getCarrierLabel($carrier['name']), 'icon' => 'icon-truck'),
            'input' => array(
                $this->getSwitch('rs_active', $this->l('Restringir este transportista'), $this->l('Si lo apagas, se ofrece siempre y se borra lo configurado aquí.')),
                array(
                    'type' => 'html',
                    'label' => $this->l('Días y hora de corte'),
                    'name' => 'rs_schedule',
                    'col' => 8,
                    'html_content' => $this->context->smarty->fetch($this->local_path . 'views/templates/admin/schedule.tpl'),
                ),
                array(
                    'type' => 'textarea',
                    'label' => $this->l('Vacaciones y festivos propios'),
                    'name' => 'rs_dates',
                    'desc' => $this->getDatesHelp() . ' ' . $this->l('Se suman a los festivos generales.'),
                    'rows' => 5,
                    'cols' => 60,
                ),
                array(
                    'type' => 'categories',
                    'label' => $this->l('Solo si el carrito lleva productos de'),
                    'name' => 'rs_categories',
                    'desc' => $this->l('Incluye las subcategorías. Sin marcar ninguna, la restricción vale para todos los pedidos.'),
                    'tree' => array(
                        'id' => 'rs-categories-tree',
                        'selected_categories' => $rule['categories'],
                        'root_category' => (int) $root->id,
                        'use_search' => true,
                        'use_checkbox' => true,
                    ),
                ),
            ),
            'submit' => array('title' => $this->l('Guardar'), 'name' => 'saveCarrier', 'icon' => 'icon-save'),
            'buttons' => array(
                array('href' => $this->getModuleUrl(), 'title' => $this->l('Volver'), 'icon' => 'icon-arrow-left'),
            ),
        ));

        return $this->createForm('submitRestrictCarrier', array('rs_carrier' => $reference), array(
            'rs_active' => $active,
            'rs_dates' => $rule['dates'],
            'rs_schedule' => '',
        ))->generateForm(array($form));
    }

    protected function readCarrierForm(array $carrier, array &$errors)
    {
        $days = (array) Tools::getValue('rs_day', array());
        $hours = (array) Tools::getValue('rs_hour', array());
        $own = (array) Tools::getValue('rs_own', array());
        $names = $this->getDayNames();

        $zones = array(0 => $this->l('General'));
        foreach ($this->getCarrierZones($carrier['id_carrier']) as $zone) {
            if (!empty($own[(int) $zone['id_zone']])) {
                $zones[(int) $zone['id_zone']] = $zone['name'];
            }
        }
        $schedules = array();
        foreach ($zones as $idZone => $zoneName) {
            $schedules[$idZone] = array();
            foreach ($names as $day => $name) {
                if (empty($days[$idZone][$day])) {
                    continue;
                }
                $hour = isset($hours[$idZone][$day]) ? Tools::substr(trim((string) $hours[$idZone][$day]), 0, 5) : '';
                if ($hour !== '' && !RestrictshippingSchedule::isHour($hour)) {
                    $errors[] = sprintf($this->l('La hora de corte del %1$s (%2$s) no vale: escribe una hora entre 00:01 y 23:59, o déjala vacía.'), $name, Tools::safeOutput($zoneName));
                    $hour = '';
                }
                $schedules[$idZone][$day] = $hour;
            }
        }
        $dates = trim(strip_tags((string) Tools::getValue('rs_dates')));
        $errors = array_merge($errors, $this->getDatesErrors($dates));
        $categories = Tools::getValue('rs_categories');

        $rule = array('days' => $schedules[0]);
        unset($schedules[0]);
        $rule['zones'] = $schedules;
        $rule['dates'] = $dates;
        $rule['categories'] = is_array($categories) ? array_values(array_unique(array_filter(array_map('intval', $categories)))) : array();

        return $rule;
    }

    protected function saveCarrierForm(array $carrier, array $rule)
    {
        $reference = (int) $carrier['id_reference'];
        $name = Tools::safeOutput($this->getCarrierLabel($carrier['name']));
        $rules = $this->getRules();
        if (Tools::getValue('rs_active')) {
            $rules[$reference] = $rule;
        } else {
            unset($rules[$reference]);
        }
        if (!$this->saveRules($rules)) {
            return $this->displayError(sprintf($this->l('No se ha podido guardar %s: la base de datos ha rechazado el cambio.'), $name));
        }
        if (!Tools::getValue('rs_active')) {
            return $this->displayConfirmation(sprintf($this->l('%s ya no tiene restricción: se ofrece siempre.'), $name));
        }
        $output = $this->displayConfirmation(sprintf($this->l('%s guardado.'), $name));
        if (!$rule['days']) {
            $text = sprintf($this->l('%s no tiene ningún día general marcado: solo se ofrecerá en las zonas con días propios.'), $name);
            $output .= $this->displayWarning($text);
        }

        return $output;
    }
}
