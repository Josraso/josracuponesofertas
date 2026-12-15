<?php
/**
 * Cupones no acumulables con ofertas
 *
 * Impide que los cupones (reglas de carrito) con descuento se apliquen sobre
 * productos rebajados (reglas de catálogo, precios específicos...).
 *
 *  - Cupones de porcentaje (PS 1.7+): se activa el flag nativo
 *    "Excluir productos rebajados", así descuentan solo lo que no está en oferta.
 *  - Cupones de importe (y todos en PS 1.6): se retiran del carrito si hay
 *    algún producto rebajado.
 *  - Cupones solo de envío gratis o regalo: no se tocan.
 *  - Lista blanca: cupones que el administrador permite acumular.
 *
 * Compatible PrestaShop 1.6 / 1.7 / 8 / 9. Sin overrides.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class Josracuponesofertas extends Module
{
    const CFG_ACTIVE = 'JOSRACO_ACTIVE';
    const CFG_ALLOWED = 'JOSRACO_ALLOWED';
    const CFG_MSG = 'JOSRACO_MSG';

    const LIST_ID = 'josraco_rules';
    const COOKIE_KEY = 'josraco_msg';
    const TABLE = 'josracuponesofertas';

    const MODE_IGNORE = 0;
    const MODE_EXCLUDE = 1;
    const MODE_BLOCK = 2;

    protected static $running = false;
    protected static $frontChecked = false;
    protected static $flagSupported = null;
    protected static $allowedIds = null;
    protected static $analysisCache = array();

    public function __construct()
    {
        $this->name = 'josracuponesofertas';
        $this->tab = 'pricing_promotion';
        $this->version = '1.0.0';
        $this->author = 'Josra';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = array('min' => '1.6.0.0', 'max' => _PS_VERSION_);

        parent::__construct();

        $this->displayName = $this->l('Cupones no acumulables con ofertas');
        $this->description = $this->l('Impide que los cupones de descuento se apliquen sobre productos rebajados.');
        $this->confirmUninstall = $this->l('Los cupones volverán a su configuración original. ¿Desinstalar?');
    }

    /* ------------------------------------------------------------------ */
    /*  Instalación                                                        */
    /* ------------------------------------------------------------------ */

    public function install()
    {
        if (Shop::isFeatureActive()) {
            Shop::setContext(Shop::CONTEXT_ALL);
        }

        $sql = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::TABLE . '` (
            `id_cart_rule` INT(10) UNSIGNED NOT NULL,
            `original_flag` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`id_cart_rule`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8';

        if (!parent::install() || !Db::getInstance()->execute($sql)) {
            return false;
        }

        $hooks = array(
            'actionCartSave',
            'actionFrontControllerInitAfter',
            'actionFrontControllerSetMedia',
            'actionValidateCartRule',
            'actionObjectCartRuleAddAfter',
            'actionObjectCartRuleUpdateAfter',
            'actionObjectCartRuleDeleteAfter',
        );
        foreach ($hooks as $hook) {
            if (!$this->registerHook($hook)) {
                return false;
            }
        }

        $messages = array();
        foreach (Language::getLanguages(false) as $lang) {
            $messages[(int) $lang['id_lang']] = $this->getDefaultMessage($lang['iso_code']);
        }

        Configuration::updateValue(self::CFG_ACTIVE, 1);
        Configuration::updateValue(self::CFG_ALLOWED, '');
        Configuration::updateValue(self::CFG_MSG, $messages);

        self::$allowedIds = null;
        $this->syncAllFlags();

        return true;
    }

    public function uninstall()
    {
        $this->restoreAllFlags();

        Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . self::TABLE . '`');
        Configuration::deleteByName(self::CFG_ACTIVE);
        Configuration::deleteByName(self::CFG_ALLOWED);
        Configuration::deleteByName(self::CFG_MSG);

        return parent::uninstall();
    }

    public function enable($force_all = false)
    {
        $result = parent::enable($force_all);
        if ($result && Configuration::get(self::CFG_ACTIVE)) {
            $this->syncAllFlags();
        }

        return $result;
    }

    public function disable($force_all = false)
    {
        $this->restoreAllFlags();

        return parent::disable($force_all);
    }

    protected function getDefaultMessage($iso)
    {
        if (in_array(Tools::strtolower($iso), array('es', 'ca', 'gl', 'eu', 'mx', 'ag', 'cb', 've'))) {
            return 'El cupón «%s» no es acumulable con productos en oferta.';
        }

        return 'The voucher "%s" cannot be combined with products on sale.';
    }

    /* ------------------------------------------------------------------ */
    /*  Configuración (Módulos > Configurar)                               */
    /* ------------------------------------------------------------------ */

    public function getContent()
    {
        $output = '';
        $token = Tools::getAdminTokenLite('AdminModules');
        $baseUrl = AdminController::$currentIndex . '&configure=' . $this->name . '&token=' . $token;

        if (Tools::isSubmit('submitJosracoConfig')) {
            $wasActive = (bool) Configuration::get(self::CFG_ACTIVE);
            $isActive = (bool) Tools::getValue(self::CFG_ACTIVE);

            $messages = array();
            foreach (Language::getLanguages(false) as $lang) {
                $value = trim((string) Tools::getValue(self::CFG_MSG . '_' . (int) $lang['id_lang']));
                $messages[(int) $lang['id_lang']] = $value !== '' ? strip_tags($value) : $this->getDefaultMessage($lang['iso_code']);
            }

            Configuration::updateValue(self::CFG_ACTIVE, $isActive ? 1 : 0);
            Configuration::updateValue(self::CFG_MSG, $messages);

            if ($wasActive && !$isActive) {
                $this->restoreAllFlags();
            } elseif ($isActive) {
                $this->syncAllFlags();
            }

            $output .= $this->displayConfirmation($this->l('Configuración guardada.'));
        }

        if (Tools::isSubmit('allowcart_rule') && ($idCartRule = (int) Tools::getValue('id_cart_rule'))) {
            $this->toggleAllowed($idCartRule);
            $page = (int) Tools::getValue('page');
            Tools::redirectAdmin($baseUrl . '&conf=5' . ($page > 1 ? '&submitFilter' . self::LIST_ID . '=' . $page : '') . '#' . self::LIST_ID);
        }

        $this->processListFilters();

        $output .= $this->renderForm();
        $output .= $this->renderList();

        return $output;
    }

    protected function renderForm()
    {
        $description = $this->l('Los cupones con descuento no se aplican sobre productos rebajados (reglas de catálogo y precios específicos).') . ' ';
        if ($this->isFlagSupported()) {
            $description .= $this->l('Cupones de porcentaje: se activa en ellos la opción nativa "Excluir productos rebajados" y solo descuentan lo que no está en oferta (si hay un producto con precio fijo rebajado, se retiran enteros). Cupones de importe: se retiran del carrito si hay algún producto rebajado.');
        } else {
            $description .= $this->l('En esta versión de PrestaShop no existe la opción "Excluir productos rebajados": cualquier cupón con descuento se retira del carrito si hay algún producto rebajado.');
        }
        $description .= ' ' . $this->l('Los cupones solo de envío gratis o regalo no se tocan. Al desactivar o desinstalar, los cupones vuelven a su configuración original.');

        $fieldsForm = array(
            'form' => array(
                'legend' => array(
                    'title' => $this->l('Configuración'),
                    'icon' => 'icon-cogs',
                ),
                'description' => $description,
                'input' => array(
                    array(
                        'type' => 'switch',
                        'label' => $this->l('Activar'),
                        'name' => self::CFG_ACTIVE,
                        'is_bool' => true,
                        'values' => array(
                            array('id' => 'josraco_active_on', 'value' => 1, 'label' => $this->l('Sí')),
                            array('id' => 'josraco_active_off', 'value' => 0, 'label' => $this->l('No')),
                        ),
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->l('Mensaje al cliente'),
                        'name' => self::CFG_MSG,
                        'lang' => true,
                        'desc' => $this->l('Se muestra cuando se rechaza o se retira un cupón. %s se sustituye por el nombre del cupón.'),
                    ),
                ),
                'submit' => array(
                    'title' => $this->l('Guardar'),
                ),
            ),
        );

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->identifier = $this->identifier;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $helper->languages = $this->context->controller->getLanguages();
        $helper->submit_action = 'submitJosracoConfig';
        $helper->show_toolbar = false;

        $values = array(self::CFG_ACTIVE => (int) Configuration::get(self::CFG_ACTIVE), self::CFG_MSG => array());
        foreach (Language::getLanguages(false) as $lang) {
            $values[self::CFG_MSG][(int) $lang['id_lang']] = Configuration::get(self::CFG_MSG, (int) $lang['id_lang']);
        }
        $helper->fields_value = $values;

        return $helper->generateForm(array($fieldsForm));
    }

    protected function getFilterPrefix()
    {
        $controllerName = isset($this->context->controller->controller_name) ? $this->context->controller->controller_name : 'AdminModules';

        return str_replace(array('admin', 'controller'), '', Tools::strtolower($controllerName));
    }

    protected function processListFilters()
    {
        $cookie = $this->context->cookie;
        $prefix = $this->getFilterPrefix();
        $fields = array('name', 'code');

        if (Tools::isSubmit('submitReset' . self::LIST_ID)) {
            foreach ($fields as $field) {
                $key = $prefix . self::LIST_ID . 'Filter_' . $field;
                unset($cookie->{$key});
            }
        } elseif (Tools::isSubmit('submitFilter') || Tools::isSubmit('submitFilter' . self::LIST_ID)) {
            foreach ($fields as $field) {
                $postKey = self::LIST_ID . 'Filter_' . $field;
                if (Tools::getIsset($postKey)) {
                    $cookie->{$prefix . $postKey} = trim(strip_tags((string) Tools::getValue($postKey)));
                }
            }
        }

        $pagination = (int) Tools::getValue(self::LIST_ID . '_pagination');
        if (in_array($pagination, array(20, 50, 100, 300, 1000))) {
            $cookie->{self::LIST_ID . '_pagination'} = $pagination;
        }
    }

    protected function getListFilter($field)
    {
        $key = $this->getFilterPrefix() . self::LIST_ID . 'Filter_' . $field;

        return isset($this->context->cookie->{$key}) ? (string) $this->context->cookie->{$key} : '';
    }

    protected function renderList()
    {
        $db = Db::getInstance();
        $now = date('Y-m-d H:i:s');
        $idLang = (int) $this->context->language->id;

        $where = 'cr.`active` = 1
            AND cr.`date_from` <= \'' . pSQL($now) . '\'
            AND cr.`date_to` >= \'' . pSQL($now) . '\'
            AND cr.`quantity` > 0
            AND (cr.`reduction_percent` > 0 OR cr.`reduction_amount` > 0)';

        $filterName = $this->getListFilter('name');
        if ($filterName !== '') {
            $where .= ' AND crl.`name` LIKE \'%' . pSQL($filterName) . '%\'';
        }
        $filterCode = $this->getListFilter('code');
        if ($filterCode !== '') {
            $where .= ' AND cr.`code` LIKE \'%' . pSQL($filterCode) . '%\'';
        }

        $from = ' FROM `' . _DB_PREFIX_ . 'cart_rule` cr
            LEFT JOIN `' . _DB_PREFIX_ . 'cart_rule_lang` crl
                ON (crl.`id_cart_rule` = cr.`id_cart_rule` AND crl.`id_lang` = ' . $idLang . ')
            WHERE ' . $where;

        $total = (int) $db->getValue('SELECT COUNT(*)' . $from);

        $pagination = 50;
        $cookiePagination = isset($this->context->cookie->{self::LIST_ID . '_pagination'}) ? (int) $this->context->cookie->{self::LIST_ID . '_pagination'} : 0;
        if (in_array($cookiePagination, array(20, 50, 100, 300, 1000))) {
            $pagination = $cookiePagination;
        }
        $totalPages = max(1, (int) ceil($total / $pagination));
        $page = (int) Tools::getValue('submitFilter' . self::LIST_ID);
        if (!$page) {
            $page = (int) Tools::getValue('page');
        }
        $page = min(max(1, $page), $totalPages);

        $rows = $db->executeS(
            'SELECT cr.`id_cart_rule`, crl.`name`, cr.`code`, cr.`reduction_percent`, cr.`reduction_amount`,
                cr.`reduction_currency`, cr.`reduction_tax`, cr.`free_shipping`, cr.`gift_product`, cr.`date_to`'
            . $from
            . ' ORDER BY cr.`id_cart_rule` DESC LIMIT ' . (int) (($page - 1) * $pagination) . ', ' . (int) $pagination
        );
        if (!is_array($rows)) {
            $rows = array();
        }

        $allowed = $this->getAllowedIds();
        foreach ($rows as &$row) {
            $parts = array();
            if ((float) $row['reduction_percent'] > 0) {
                $parts[] = rtrim(rtrim(number_format((float) $row['reduction_percent'], 2, ',', ''), '0'), ',') . ' %';
            }
            if ((float) $row['reduction_amount'] > 0) {
                $parts[] = $this->formatAmount($row['reduction_amount'], $row['reduction_currency'])
                    . ' ' . ((int) $row['reduction_tax'] ? $this->l('(imp. incl.)') : $this->l('(imp. excl.)'));
            }
            if ((int) $row['free_shipping']) {
                $parts[] = $this->l('envío gratis');
            }
            if ((int) $row['gift_product']) {
                $parts[] = $this->l('regalo');
            }
            $row['discount'] = implode(' + ', $parts);

            $isAllowed = in_array((int) $row['id_cart_rule'], $allowed);
            $row['allowed'] = $isAllowed ? 1 : 0;

            if ($isAllowed) {
                $row['behaviour'] = $this->l('Se acumula con ofertas');
            } elseif ($this->getRuleMode($row, true) === self::MODE_EXCLUDE) {
                $row['behaviour'] = $this->l('No descuenta lo rebajado');
            } else {
                $row['behaviour'] = $this->l('Se retira si hay ofertas');
            }

            if ($row['name'] === null || $row['name'] === '') {
                $row['name'] = '—';
            }
        }
        unset($row);

        $fieldsList = array(
            'id_cart_rule' => array(
                'title' => $this->l('ID'),
                'type' => 'int',
                'align' => 'center',
                'class' => 'fixed-width-xs',
                'search' => false,
                'orderby' => false,
            ),
            'name' => array(
                'title' => $this->l('Nombre'),
                'type' => 'text',
                'orderby' => false,
            ),
            'code' => array(
                'title' => $this->l('Código'),
                'type' => 'text',
                'orderby' => false,
            ),
            'discount' => array(
                'title' => $this->l('Descuento'),
                'type' => 'text',
                'search' => false,
                'orderby' => false,
            ),
            'date_to' => array(
                'title' => $this->l('Válido hasta'),
                'type' => 'datetime',
                'search' => false,
                'orderby' => false,
            ),
            'behaviour' => array(
                'title' => $this->l('Con productos en oferta'),
                'type' => 'text',
                'search' => false,
                'orderby' => false,
            ),
            'allowed' => array(
                'title' => $this->l('Permitir acumular'),
                'type' => 'bool',
                'active' => 'allow',
                'align' => 'center',
                'class' => 'fixed-width-sm',
                'search' => false,
                'orderby' => false,
            ),
        );

        $helper = new HelperList();
        $helper->shopLinkType = '';
        $helper->simple_header = false;
        $helper->identifier = 'id_cart_rule';
        $helper->table = 'cart_rule';
        $helper->list_id = self::LIST_ID;
        $helper->actions = array();
        $helper->show_toolbar = false;
        $helper->no_link = true;
        $helper->module = $this;
        $helper->title = $this->l('Cupones con descuento activos y en vigor');
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->listTotal = $total;
        $helper->_default_pagination = 50;
        $helper->_pagination = array(20, 50, 100, 300, 1000);

        return $helper->generateList($rows, $fieldsList);
    }

    protected function formatAmount($amount, $idCurrency)
    {
        $idCurrency = (int) $idCurrency ? (int) $idCurrency : (int) Configuration::get('PS_CURRENCY_DEFAULT');
        $currency = new Currency($idCurrency);

        if (Validate::isLoadedObject($currency) && method_exists($this->context, 'getCurrentLocale')) {
            try {
                $locale = $this->context->getCurrentLocale();
                if ($locale) {
                    return $locale->formatPrice((float) $amount, $currency->iso_code);
                }
            } catch (Exception $e) {
                // se usa el formato alternativo
            }
        }

        if (Validate::isLoadedObject($currency) && method_exists('Tools', 'displayPrice')) {
            return Tools::displayPrice((float) $amount, $currency);
        }

        return number_format((float) $amount, 2, ',', '.') . (Validate::isLoadedObject($currency) ? ' ' . $currency->iso_code : '');
    }

    /* ------------------------------------------------------------------ */
    /*  Lista blanca                                                       */
    /* ------------------------------------------------------------------ */

    protected function getAllowedIds()
    {
        if (self::$allowedIds === null) {
            $raw = (string) Configuration::get(self::CFG_ALLOWED);
            self::$allowedIds = array_values(array_filter(array_map('intval', explode(',', $raw))));
        }

        return self::$allowedIds;
    }

    protected function saveAllowedIds(array $ids)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        Configuration::updateValue(self::CFG_ALLOWED, implode(',', $ids));
        self::$allowedIds = $ids;
    }

    protected function toggleAllowed($idCartRule)
    {
        $ids = $this->getAllowedIds();

        if (in_array($idCartRule, $ids)) {
            $this->saveAllowedIds(array_diff($ids, array($idCartRule)));
            if (Configuration::get(self::CFG_ACTIVE)) {
                $this->syncFlag($idCartRule);
            }
        } else {
            $ids[] = $idCartRule;
            $this->saveAllowedIds($ids);
            $this->restoreFlag($idCartRule);
        }
    }

    /* ------------------------------------------------------------------ */
    /*  Flag nativo reduction_exclude_special (PS 1.7+)                    */
    /* ------------------------------------------------------------------ */

    protected function isFlagSupported()
    {
        if (self::$flagSupported === null) {
            self::$flagSupported = (bool) Db::getInstance()->executeS(
                'SHOW COLUMNS FROM `' . _DB_PREFIX_ . 'cart_rule` LIKE \'reduction_exclude_special\''
            );
        }

        return self::$flagSupported;
    }

    /**
     * Activa el flag en todos los cupones solo de porcentaje que no estén en la lista blanca,
     * guardando su valor original para poder restaurarlo.
     */
    protected function syncAllFlags()
    {
        if (!$this->isFlagSupported()) {
            return;
        }

        $where = 'cr.`reduction_percent` > 0 AND cr.`reduction_amount` = 0 AND cr.`reduction_exclude_special` = 0';
        $allowed = $this->getAllowedIds();
        if ($allowed) {
            $where .= ' AND cr.`id_cart_rule` NOT IN (' . implode(',', array_map('intval', $allowed)) . ')';
        }

        $db = Db::getInstance();
        $db->execute(
            'INSERT IGNORE INTO `' . _DB_PREFIX_ . self::TABLE . '` (`id_cart_rule`, `original_flag`)
            SELECT cr.`id_cart_rule`, 0 FROM `' . _DB_PREFIX_ . 'cart_rule` cr WHERE ' . $where
        );
        $db->execute('UPDATE `' . _DB_PREFIX_ . 'cart_rule` cr SET cr.`reduction_exclude_special` = 1 WHERE ' . $where);

        $this->cleanRuleCaches();
    }

    /**
     * Devuelve todos los cupones modificados por el módulo a su valor original.
     */
    protected function restoreAllFlags()
    {
        $db = Db::getInstance();
        $tableExists = (bool) $db->executeS('SHOW TABLES LIKE \'' . pSQL(_DB_PREFIX_ . self::TABLE) . '\'');
        if (!$tableExists) {
            return;
        }

        if ($this->isFlagSupported()) {
            $db->execute(
                'UPDATE `' . _DB_PREFIX_ . 'cart_rule` cr
                INNER JOIN `' . _DB_PREFIX_ . self::TABLE . '` t ON (t.`id_cart_rule` = cr.`id_cart_rule`)
                SET cr.`reduction_exclude_special` = t.`original_flag`'
            );
        }
        $db->execute('DELETE FROM `' . _DB_PREFIX_ . self::TABLE . '`');

        $this->cleanRuleCaches();
    }

    protected function restoreFlag($idCartRule)
    {
        $db = Db::getInstance();
        if ($this->isFlagSupported()) {
            $db->execute(
                'UPDATE `' . _DB_PREFIX_ . 'cart_rule` cr
                INNER JOIN `' . _DB_PREFIX_ . self::TABLE . '` t ON (t.`id_cart_rule` = cr.`id_cart_rule`)
                SET cr.`reduction_exclude_special` = t.`original_flag`
                WHERE cr.`id_cart_rule` = ' . (int) $idCartRule
            );
        }
        $db->execute('DELETE FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `id_cart_rule` = ' . (int) $idCartRule);

        $this->cleanRuleCaches((int) $idCartRule);
    }

    protected function syncFlag($idCartRule)
    {
        $row = $this->getRuleRow($idCartRule);
        if ($row && $this->getRuleMode($row) === self::MODE_EXCLUDE && !(int) $row['reduction_exclude_special']) {
            $this->forceFlag($idCartRule);
        }
    }

    protected function forceFlag($idCartRule)
    {
        if (!$this->isFlagSupported()) {
            return;
        }

        $db = Db::getInstance();
        $db->execute(
            'INSERT IGNORE INTO `' . _DB_PREFIX_ . self::TABLE . '` (`id_cart_rule`, `original_flag`)
            VALUES (' . (int) $idCartRule . ', 0)'
        );
        $db->execute(
            'UPDATE `' . _DB_PREFIX_ . 'cart_rule` SET `reduction_exclude_special` = 1
            WHERE `id_cart_rule` = ' . (int) $idCartRule
        );

        $this->cleanRuleCaches((int) $idCartRule);
    }

    protected function cleanRuleCaches($idCartRule = 0)
    {
        if ($idCartRule) {
            Cache::clean('objectmodel_CartRule_' . (int) $idCartRule . '_*');
        } else {
            Cache::clean('objectmodel_CartRule_*');
        }
        Cache::clean('Cart::getCartRules_*');
        Cache::clean('getContextualValue_*');
        if (method_exists('CartRule', 'cleanCache')) {
            CartRule::cleanCache();
        }
    }

    /* ------------------------------------------------------------------ */
    /*  Clasificación de cupones y análisis del carrito                    */
    /* ------------------------------------------------------------------ */

    protected function getRuleRow($idCartRule)
    {
        $flagCol = $this->isFlagSupported() ? 'cr.`reduction_exclude_special`' : '0 AS `reduction_exclude_special`';

        $row = Db::getInstance()->getRow(
            'SELECT cr.`id_cart_rule`, cr.`code`, cr.`reduction_percent`, cr.`reduction_amount`, ' . $flagCol . '
            FROM `' . _DB_PREFIX_ . 'cart_rule` cr
            WHERE cr.`id_cart_rule` = ' . (int) $idCartRule
        );

        return $row ? $row : null;
    }

    protected function getCartRuleRows($idCart)
    {
        $flagCol = $this->isFlagSupported() ? 'cr.`reduction_exclude_special`' : '0 AS `reduction_exclude_special`';

        $rows = Db::getInstance()->executeS(
            'SELECT cr.`id_cart_rule`, cr.`code`, cr.`reduction_percent`, cr.`reduction_amount`, ' . $flagCol . '
            FROM `' . _DB_PREFIX_ . 'cart_cart_rule` ccr
            INNER JOIN `' . _DB_PREFIX_ . 'cart_rule` cr ON (cr.`id_cart_rule` = ccr.`id_cart_rule`)
            WHERE ccr.`id_cart` = ' . (int) $idCart
        );

        return is_array($rows) ? $rows : array();
    }

    /**
     * IGNORE  = no tiene descuento (solo envío gratis / regalo) o está en la lista blanca.
     * EXCLUDE = solo porcentaje y la versión soporta el flag nativo.
     * BLOCK   = importe (o porcentaje en 1.6): se retira si hay productos rebajados.
     */
    protected function getRuleMode(array $row, $ignoreAllowed = false)
    {
        $percent = (float) $row['reduction_percent'] > 0;
        $amount = (float) $row['reduction_amount'] > 0;

        if (!$percent && !$amount) {
            return self::MODE_IGNORE;
        }
        if (!$ignoreAllowed && in_array((int) $row['id_cart_rule'], $this->getAllowedIds())) {
            return self::MODE_IGNORE;
        }
        if ($percent && !$amount && $this->isFlagSupported()) {
            return self::MODE_EXCLUDE;
        }

        return self::MODE_BLOCK;
    }

    /**
     * any   = hay algún producto rebajado.
     * fixed = hay algún producto rebajado que el flag nativo no detecta (precio fijo inferior sin reducción).
     */
    protected function analyzeCart(Cart $cart)
    {
        $idCart = (int) $cart->id;
        if (isset(self::$analysisCache[$idCart])) {
            return self::$analysisCache[$idCart];
        }

        $result = array('any' => false, 'fixed' => false);
        $products = $cart->getProducts(true);

        if (is_array($products)) {
            foreach ($products as $product) {
                if (!empty($product['reduction_applies'])) {
                    $result['any'] = true;
                    continue;
                }

                $without = isset($product['price_without_reduction']) ? (float) $product['price_without_reduction'] : 0.0;
                $with = isset($product['price_with_reduction']) ? (float) $product['price_with_reduction'] : $without;

                if ($without > 0 && ($without - $with) > 0.005) {
                    $result['any'] = true;
                    $result['fixed'] = true;
                }
            }
        }

        self::$analysisCache[$idCart] = $result;

        return $result;
    }

    protected function mustRemove($mode, array $analysis)
    {
        if ($mode === self::MODE_BLOCK) {
            return $analysis['any'];
        }
        if ($mode === self::MODE_EXCLUDE) {
            return $analysis['fixed'];
        }

        return false;
    }

    /**
     * Retira del carrito los cupones que no pueden convivir con los productos rebajados.
     */
    protected function enforceCart($cart)
    {
        if (self::$running || !($cart instanceof Cart) || !Validate::isLoadedObject($cart)) {
            return array();
        }

        $rows = $this->getCartRuleRows($cart->id);
        if (!$rows) {
            return array();
        }

        self::$running = true;
        $removed = array();

        try {
            $analysis = null;
            foreach ($rows as $row) {
                $mode = $this->getRuleMode($row);
                if ($mode === self::MODE_IGNORE) {
                    continue;
                }

                if ($mode === self::MODE_EXCLUDE && !(int) $row['reduction_exclude_special']) {
                    $this->forceFlag((int) $row['id_cart_rule']);
                }

                if ($analysis === null) {
                    $analysis = $this->analyzeCart($cart);
                }

                if ($this->mustRemove($mode, $analysis)) {
                    $cart->removeCartRule((int) $row['id_cart_rule']);
                    $removed[] = (int) $row['id_cart_rule'];
                }
            }
        } catch (Exception $e) {
            PrestaShopLogger::addLog('josracuponesofertas: ' . $e->getMessage(), 3, null, 'Cart', (int) $cart->id, true);
        }

        self::$running = false;

        if ($removed) {
            $this->cleanRuleCaches();
            $this->queueMessages($removed);
        }

        return $removed;
    }

    /* ------------------------------------------------------------------ */
    /*  Contexto y mensajes                                                */
    /* ------------------------------------------------------------------ */

    protected function isRuntimeActive()
    {
        if (!Configuration::get(self::CFG_ACTIVE) || !CartRule::isFeatureActive()) {
            return false;
        }
        if (defined('_PS_ADMIN_DIR_')) {
            return false;
        }

        $controller = $this->context->controller;
        if (!$controller || !isset($controller->controller_type)) {
            return false;
        }

        return in_array($controller->controller_type, array('front', 'modulefront'));
    }

    protected function isAjaxRequest()
    {
        $controller = $this->context->controller;

        return (bool) Tools::getValue('ajax') || ($controller && !empty($controller->ajax));
    }

    protected function getRuleName($idCartRule)
    {
        $idLang = (int) $this->context->language->id;
        $row = Db::getInstance()->getRow(
            'SELECT cr.`code`, crl.`name`
            FROM `' . _DB_PREFIX_ . 'cart_rule` cr
            LEFT JOIN `' . _DB_PREFIX_ . 'cart_rule_lang` crl
                ON (crl.`id_cart_rule` = cr.`id_cart_rule` AND crl.`id_lang` = ' . $idLang . ')
            WHERE cr.`id_cart_rule` = ' . (int) $idCartRule
        );

        if (!$row) {
            return '';
        }

        return strip_tags($row['name'] !== null && $row['name'] !== '' ? $row['name'] : $row['code']);
    }

    protected function buildMessage($idCartRule)
    {
        $message = (string) Configuration::get(self::CFG_MSG, (int) $this->context->language->id);
        if ($message === '') {
            $message = $this->getDefaultMessage($this->context->language->iso_code);
        }

        return str_replace('%s', $this->getRuleName($idCartRule), $message);
    }

    protected function queueMessages(array $idCartRules)
    {
        $cookie = $this->context->cookie;
        if (!$cookie) {
            return;
        }

        $pending = array();
        if (isset($cookie->{self::COOKIE_KEY}) && $cookie->{self::COOKIE_KEY}) {
            $decoded = json_decode($cookie->{self::COOKIE_KEY}, true);
            if (is_array($decoded)) {
                $pending = $decoded;
            }
        }

        foreach ($idCartRules as $id) {
            $pending[] = $this->buildMessage((int) $id);
        }

        $cookie->{self::COOKIE_KEY} = json_encode(array_values(array_unique($pending)));
    }

    protected function flushMessages()
    {
        $cookie = $this->context->cookie;
        $controller = $this->context->controller;

        if (!$cookie || !$controller || $this->isAjaxRequest()) {
            return;
        }
        if (!isset($cookie->{self::COOKIE_KEY}) || !$cookie->{self::COOKIE_KEY}) {
            return;
        }

        $messages = json_decode($cookie->{self::COOKIE_KEY}, true);
        unset($cookie->{self::COOKIE_KEY});

        if (!is_array($messages)) {
            return;
        }

        foreach ($messages as $message) {
            if (property_exists($controller, 'warning') && is_array($controller->warning)) {
                $controller->warning[] = $message;
            } else {
                $controller->errors[] = $message;
            }
        }
    }

    /* ------------------------------------------------------------------ */
    /*  Hooks                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Se ejecuta al cambiar el carrito (añadir/quitar productos, cambiar cantidades).
     */
    public function hookActionCartSave($params)
    {
        self::$analysisCache = array();

        if (!$this->isRuntimeActive()) {
            return;
        }

        $cart = (isset($params['cart']) && $params['cart'] instanceof Cart) ? $params['cart'] : $this->context->cart;
        $this->enforceCart($cart);
    }

    /**
     * PS 1.7.8+ : al final de FrontController::init(), antes de procesar el carrito.
     */
    public function hookActionFrontControllerInitAfter($params)
    {
        $this->runFrontChecks();
    }

    /**
     * PS 1.6 y respaldo para versiones sin InitAfter. También muestra los avisos pendientes.
     */
    public function hookActionFrontControllerSetMedia($params)
    {
        $this->runFrontChecks();
        $this->flushMessages();
    }

    /**
     * PS 9: validación nativa de cupones desde módulos.
     */
    public function hookActionValidateCartRule($params)
    {
        if (self::$running || !$this->isRuntimeActive()) {
            return;
        }
        if (empty($params['cart_rule']) || !($params['cart_rule'] instanceof CartRule)) {
            return;
        }

        $rule = $params['cart_rule'];
        $cart = (isset($params['cart']) && $params['cart'] instanceof Cart) ? $params['cart'] : $this->context->cart;
        if (!Validate::isLoadedObject($rule) || !Validate::isLoadedObject($cart)) {
            return;
        }

        $row = array(
            'id_cart_rule' => (int) $rule->id,
            'reduction_percent' => $rule->reduction_percent,
            'reduction_amount' => $rule->reduction_amount,
            'reduction_exclude_special' => property_exists($rule, 'reduction_exclude_special') ? (int) $rule->reduction_exclude_special : 0,
        );

        $mode = $this->getRuleMode($row);
        if ($mode === self::MODE_IGNORE) {
            return;
        }

        if ($mode === self::MODE_EXCLUDE && !$row['reduction_exclude_special']) {
            $this->forceFlag((int) $rule->id);
            $rule->reduction_exclude_special = 1;
        }

        if ($this->mustRemove($mode, $this->analyzeCart($cart))) {
            $message = $this->buildMessage((int) $rule->id);
            $params['isValidatedByModules'] = false;
            $params['isValidatedByModulesError'] = $message;

            if (!empty($params['alreadyInCart'])) {
                $this->queueMessages(array((int) $rule->id));
            }
        }
    }

    public function hookActionObjectCartRuleAddAfter($params)
    {
        $this->onCartRuleSaved($params);
    }

    public function hookActionObjectCartRuleUpdateAfter($params)
    {
        $this->onCartRuleSaved($params);
    }

    public function hookActionObjectCartRuleDeleteAfter($params)
    {
        if (empty($params['object']) || empty($params['object']->id)) {
            return;
        }

        $id = (int) $params['object']->id;
        Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `id_cart_rule` = ' . $id);

        $allowed = $this->getAllowedIds();
        if (in_array($id, $allowed)) {
            $this->saveAllowedIds(array_diff($allowed, array($id)));
        }
    }

    protected function onCartRuleSaved($params)
    {
        if (!Configuration::get(self::CFG_ACTIVE) || empty($params['object']) || empty($params['object']->id)) {
            return;
        }

        $this->syncFlag((int) $params['object']->id);
    }

    protected function runFrontChecks()
    {
        if (self::$frontChecked) {
            return;
        }
        self::$frontChecked = true;

        if (!$this->isRuntimeActive()) {
            return;
        }

        $cart = $this->context->cart;
        if (!Validate::isLoadedObject($cart)) {
            return;
        }

        $this->preventBlockedVoucher($cart);
        $this->enforceCart($cart);
    }

    /**
     * PS 1.7/8/9: si el cliente intenta añadir un cupón no permitido, se rechaza con el
     * error en el propio campo de cupón (CartController no procesa la petición si hay errores).
     */
    protected function preventBlockedVoucher(Cart $cart)
    {
        $controller = $this->context->controller;
        if (!isset($controller->php_self) || $controller->php_self !== 'cart' || !Tools::getIsset('addDiscount')) {
            return;
        }

        $code = trim((string) Tools::getValue('discount_name'));
        if ($code === '' || !Validate::isCleanHtml($code)) {
            return;
        }

        $idCartRule = (int) CartRule::getIdByCode($code);
        if (!$idCartRule) {
            return;
        }

        $row = $this->getRuleRow($idCartRule);
        if (!$row) {
            return;
        }

        $mode = $this->getRuleMode($row);
        if ($mode === self::MODE_IGNORE) {
            return;
        }

        if ($mode === self::MODE_EXCLUDE && !(int) $row['reduction_exclude_special']) {
            $this->forceFlag($idCartRule);
        }

        if ($this->mustRemove($mode, $this->analyzeCart($cart))) {
            $controller->errors[] = $this->buildMessage($idCartRule);
        }
    }
}
