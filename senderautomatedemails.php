<?php

/**
 * 2010-2021 Sender.net
 *
 * Sender.net Automated Emails
 *
 * @author Sender.net <info@sender.net>
 * @copyright 2010-2018 Sender.net
 * @license https://opensource.org/licenses/osl-3.0.php Open Software License v. 3.0 (OSL-3.0)
 * Sender.net
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once 'lib/Sender/SenderApiClient.php';
require_once 'lib/Sender/SenderExport.php';
require_once __DIR__ . '/classes/SenderCartRecovery.php';
require_once __DIR__ . '/classes/SenderShopExport.php';
require_once(_PS_CONFIG_DIR_ . "/config.inc.php");

class SenderAutomatedEmails extends Module
{
    const CART_STATE_CONFIRMED = "confirmed";
    const CART_STATE_UPDATED = "updated";
    const ORDER_PAID = 'paid';
    const ORDER_UNPAID = 'unpaid';
    const ORDER_SHIPPED = 'shipped';

    /**
     * Default settings array
     * @var array
     */
    private $defaultSettings = [
        'SPM_API_KEY' => '',
        'SPM_IS_MODULE_ACTIVE' => 0,
        'SPM_LAST_ACTIVE_ACCOUNT' => 0,
        'SPM_ALLOW_FORMS' => 0,
        'SPM_ALLOW_IMPORT' => 0,
        'SPM_ALLOW_TRACK_NEW_SIGNUPS' => 0,
        'SPM_ALLOW_TRACK_CARTS' => 0,
        'SPM_CUSTOMERS_LIST_ID' => 0,
        'SPM_CUSTOMERS_LIST_NAME' => null,
        'SPM_GUEST_LIST_ID' => 0,
        'SPM_GUEST_LIST_NAME' => null,
        'SPM_FORM_ID' => 0,
        'SPM_CUSTOMER_FIELD_LOCATION' => 0,
        'SPM_CUSTOMER_FIELD_BIRTHDAY' => 0,
        'SPM_CUSTOMER_FIELD_GENDER' => 0,
        'SPM_CUSTOMER_FIELD_PARTNER_OFFERS_ID' => 0,
        'SPM_SENDERAPP_SYNC_LIST_ID' => 0,
        'SPM_SENDERAPP_RESOURCE_KEY_CLIENT' => 0,
        'SPM_SENDERAPP_STORE_ID' => null
    ];

    private $debug = false;
    public $senderApiClient = null;

    public $views_url;
    public $module_url;
    public $module_path;

    /**
     * Contructor function
     *
     */
    public function __construct()
    {
        $this->senderDetails();
        $this->senderDirectories();

        parent::__construct();
        $this->bootstrap = true;
    }

    public function senderDetails()
    {
        $this->name = 'senderautomatedemails';
        $this->tab = 'emailing';
        $this->version = '3.8.2';
        $this->author = 'Sender.net';
        $this->author_uri = 'https://www.sender.net/';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = array(
            'min' => '1.6.1.24',
            'max' => _PS_VERSION_
        );

        $this->displayName = $this->lCompat('Sender.net Automated Emails');
        $this->description = $this->lCompat('All you need for your email marketing in one tool.');
        $this->confirmUninstall = $this->lCompat('Are you sure you want to uninstall?');
    }

    public function senderDirectories()
    {
        $this->views_url = _PS_ROOT_DIR_ . '/' . basename(_PS_MODULE_DIR_) . '/' . $this->name . '/views';
        $this->module_url = __PS_BASE_URI__ . basename(_PS_MODULE_DIR_) . '/' . $this->name;
        $this->module_path = _PS_ROOT_DIR_ . $this->module_url;
    }

    /**
     * @return bool
     */
    public function install()
    {
        if (Shop::isFeatureActive()) {
            Shop::setContext(Shop::CONTEXT_ALL);
        }

        if (!$this->installTab()) {
            return false;
        }

        if (parent::install()) {
            foreach ($this->defaultSettings as $defaultSettingKey => $defaultSettingValue) {
                if (!Configuration::updateValue($defaultSettingKey, $defaultSettingValue)) {
                    return false;
                }
            }
        }

        if (
            !$this->registerHook('displayBackOfficeHeader')
            || !$this->registerHook('displayOrderConfirmation')
            || !$this->registerHook('displayHeader')
            || !$this->registerHook('actionObjectCartUpdateAfter') // Getting it on all pages
            || !$this->registerHook('actionCustomerAccountAdd')  //Adding customer and tracking the customer track
            || !$this->registerHook('actionCustomerAccountUpdate')
            || !$this->registerHook('actionAuthentication')
            || !$this->registerHook('actionObjectCustomerUpdateAfter')
            || !$this->registerHook('displayFooterProduct')
            || !$this->registerHook('actionOrderHistoryAddAfter')
        ) {
            return false;
        }

        if (version_compare(_PS_VERSION_, '1.7.0.0', '>=')) {
            if (!$this->registerHook('displayFooterBefore')) {
                return false;
            }
        } else {
            if (!$this->registerHook('displayFooter')) {
                return false;
            }
        }

        return true;
    }

    protected function installTab()
    {
        $className = 'AdminSenderAutomatedEmails';

        if (method_exists('Tab', 'getIdFromClassName')) {
            $tabId = \Tab::getIdFromClassName($className);
            if ($tabId) {
                return true;
            }
        }

        $tab = new Tab();
        $tab->class_name = $className;
        $tab->module = $this->name;
        $tab->id_parent = Tab::getIdFromClassName('CONFIGURE');
        $tab->active = 1;
        $tab->position = 1;

        foreach (Language::getLanguages() as $lang) {
            $tab->name[$lang['id_lang']] = $this->lCompat('Sender.net');
        }

        return $tab->add();
    }

    /**
     * @return bool
     */
    public function uninstall()
    {
        if (parent::uninstall()) {
            $this->senderApiClient()->removeStore();
            foreach (array_keys($this->defaultSettings) as $defaultSettingKey) {
                if (!Configuration::deleteByName($defaultSettingKey)) {
                    return false;
                }
            }

            $tabsArray = array();
            $tabsArray[] = Tab::getIdFromClassName("AdminSenderAutomatedEmails");
            foreach ($tabsArray as $tabId) {
                if ($tabId) {
                    $tab = new Tab($tabId);
                    $tab->delete();
                }
            }
        }

        return true;
    }

    /**
     * Reset all Sender.net related settings
     *
     * @return void
     */
    private function disableModule()
    {
        Configuration::updateValue('SPM_API_KEY', '');
        Configuration::updateValue('SPM_IS_MODULE_ACTIVE', 0);
        Configuration::updateValue('SPM_ALLOW_FORMS', 0);
        Configuration::updateValue('SPM_ALLOW_IMPORT', 0);
        Configuration::updateValue('SPM_ALLOW_TRACK_NEW_SIGNUPS', 0);
        Configuration::updateValue('SPM_ALLOW_TRACK_CARTS', 0);
        Configuration::updateValue('SPM_CUSTOMER_FIELD_FIRSTNAME', 0);
        Configuration::updateValue('SPM_CUSTOMER_FIELD_LASTNAME', 0);
        Configuration::updateValue('SPM_SENDERAPP_RESOURCE_KEY_CLIENT', 0);
        Configuration::updateValue('SPM_FORM_ID', 0);
    }

    public function isModuleActive()
    {
        return (bool) Configuration::get('SPM_IS_MODULE_ACTIVE');
    }

    public function hookDisplayHeader()
    {
        if (!$this->isModuleActive()) {
            return;
        }

        if ((!Configuration::get('SPM_ALLOW_TRACK_CARTS') && !Configuration::get('SPM_ALLOW_FORMS'))
            || !Configuration::get('SPM_SENDERAPP_RESOURCE_KEY_CLIENT')
        ) {
            return;
        }

        $resourceKey = Configuration::get('SPM_SENDERAPP_RESOURCE_KEY_CLIENT');

        $html = '';
        $html .= "
			<script>
			  (function (s, e, n, d, er) {
				s['Sender'] = er;
				s[er] = s[er] || function () {
				  (s[er].q = s[er].q || []).push(arguments)
				}, s[er].l = 1 * new Date();
				var a = e.createElement(n),
					m = e.getElementsByTagName(n)[0];
				a.async = 1;
				a.src = d;
				m.parentNode.insertBefore(a, m)
			  })(window, document, 'script', 'https://cdn.sender.net/accounts_resources/universal.js', 'sender');
			  sender('$resourceKey');
			</script>
			";

        if (Configuration::get('SPM_ALLOW_TRACK_CARTS')) {
            $html .= "<script>
			  sender('trackVisitors')
			</script>";
        }

        if (isset($this->context->cookie->visitorData)) {
            $visitorData = json_decode($this->context->cookie->visitorData, true);
            $this->context->smarty->assign('visitorData', $visitorData);
            $html .= $this->context->smarty->fetch($this->views_url . '/templates/front/trackVisitors.tpl');

            $currentTime = strtotime(date('Y-m-d H:i:s'));
            $dateVisitorAdded = $visitorData['visitor_added_time'] + 1;
            if ($dateVisitorAdded <= $currentTime) {
                $this->context->cookie->__unset('visitorData');
            }
        }

        return $html;
    }

    /**
     * Add tab css to the BackOffice
     *
     * @return void
     */
    public function hookDisplayBackOfficeHeader()
    {
        $this->context->controller->addCss($this->_path . 'views/css/tab.css');
    }

    public function hookDisplayHome()
    {
        return $this->hookDisplayFooterBefore();
    }

    /**
     * Showing the form on all pages
     * If embed will append to before the footer
     * Option available for 1.7
     */
    public function hookDisplayFooterBefore()
    {
        if (!$this->isModuleActive() || $this->isAdminContext()) {
            return;
        }
        return $this->senderDisplayFooter();
    }

    /**
     * Showing the form on all pages
     * If embed will append to before the footer
     */
    public function hookDisplayFooter()
    {
        if (!$this->isModuleActive() || $this->isAdminContext()) {
            return;
        }
        return $this->senderDisplayFooter();
    }

    public function getConnectedClient()
    {
        $context = Context::getContext();
        if (isset($context->customer) && !empty($context->customer->email)){
            return true;
        }

        return false;
    }

    protected function isAdminContext()
    {
        return Tools::getValue('controller') && stripos(Tools::getValue('controller'), 'admin') !== false;
    }

    public function senderDisplayFooter()
    {
        $options = [
            'showForm' => false,
            'formUrl' => '',
            'embedHash' => ''
        ];

        if (!Configuration::get('SPM_ALLOW_FORMS') || !Configuration::get('SPM_SENDERAPP_RESOURCE_KEY_CLIENT')) {
            return;
        }

        $cacheTTL = 86400;
        $cachedForm = Configuration::get('SPM_CACHED_FORM');
        $lastUpdated = (int) Configuration::get('SPM_CACHED_FORM_UPDATED');
        $cacheIsExpired = !$cachedForm || !$lastUpdated || (time() - $lastUpdated > $cacheTTL);

        if ($cacheIsExpired) {
            $form = $this->senderApiClient()->getFormById(Configuration::get('SPM_FORM_ID'));

            if (!$form || !$form->is_active || $form->type !== 'embed') {
                return;
            }

            $cachedData = [
                'formUrl' => isset($form->settings->resource_path) ? $form->settings->resource_path : '',
                'embedHash' => isset($form->settings->embed_hash) ? $form->settings->embed_hash : ''
            ];

            Configuration::updateValue('SPM_CACHED_FORM', json_encode($cachedData));
            Configuration::updateValue('SPM_CACHED_FORM_UPDATED', time());
        } else {
            $cachedData = json_decode($cachedForm, true);

            if (!is_array($cachedData)) {
                $this->resetSenderFormCache();
                return;
            }
        }

        if (!isset($cachedData['formUrl']) || !isset($cachedData['embedHash'])) {
            return;
        }

        $options['showForm'] = true;
        $options['formUrl'] = $cachedData['formUrl'];
        $options['embedHash'] = $cachedData['embedHash'];

        $this->context->smarty->assign($options);
        return $this->context->smarty->fetch($this->views_url . '/templates/front/form.tpl');
    }

    /**
     * @param $context
     * @return void
     */
    public function hookActionCustomerAccountAdd($context)
    {
        if (!$this->isModuleActive()) {
            return;
        }

        $customer = $context['newCustomer'];

        if (!Validate::isLoadedObject($customer)) {
            return;
        }

        if (!Configuration::get('SPM_ALLOW_TRACK_CARTS')) {
            return;
        }

        try {
            if (!$this->guestCheckNoAction()) {
                $this->formVisitor($customer, true, false);
            } else {
                $this->formVisitor($customer);
            }
        } catch (Exception $e) {
            $this->logDebug('Error hookActionCustomerAccountAdd ' . json_encode($e->getMessage()));
        }
    }

    public function hookActionAuthentication()
    {
        if (!$this->isModuleActive()) {
            return;
        }

        if (!Configuration::get('SPM_ALLOW_TRACK_CARTS')) {
            return;
        }

        $customer = $this->context->customer;

        if (!$customer instanceof Customer || empty($customer->id)) {
            return;
        }

        $this->formVisitor($customer, false);
    }

    /**
     * 1.6 validation for no tracking
     * @return bool
     */
    public function guestCheckNoAction()
    {
        if ($this->context->customer->is_guest) {
            return false;
        }
        return true;
    }

    /**
     * @param $context
     * @return void
     */
    public function hookActionObjectCartUpdateAfter($context)
    {
        if (!$this->isModuleActive() || !Validate::isLoadedObject($context['cart'])) {
            return;
        }

        if (!Configuration::get('SPM_ALLOW_TRACK_CARTS') || !$this->getConnectedClient()) {
            return;
        }

        if ($this->context->cookie->__get('sender-deleted-cart') === true) {
            $this->context->cookie->__set('sender-deleted-cart', false);
            return;
        }

        if (
            $this->context->cookie->__isset('sender-captured-cart')
            && !empty($this->context->cookie->__get('sender-captured-cart'))
        ) {
            if ($this->compareSenderDateTime($this->context->cookie->__get('sender-captured-cart'))) {
                return;
            }
        }

        $this->syncCart($context['cart']);
    }

    /**
     * Order status update hook
     * 
     * @param array $context
     * 
     * e.g
     * ```php
     * $context = ['order_history' => OrderHistory]
     * ```
     */
    public function hookActionOrderHistoryAddAfter($context)
    {
        try {
            $history = $context['order_history'] ?? null;
            if (empty($history->id_order) || empty($history->id_order_state)) {
                return;
            }
            $order = new Order((int) $history->id_order);
            if (!Validate::isLoadedObject($order) || !$this->tracksOrder($order)) {
                return;
            }

            $state = new OrderState((int) $history->id_order_state);
            if (!Validate::isLoadedObject($state)) {
                return;
            }
            // Use persisted history, including custom paid states. Ignore a delayed
            // callback once a newer history entry has superseded it.
            $db = Db::getInstance();
            $historyTable = _DB_PREFIX_ . 'order_history';
            $orderId = (int) $order->id;
            $progress = $db->getRow("SELECT MAX(h.id_order_history) AS latest,
                    MIN(CASE WHEN s.paid = 1 THEN h.id_order_history END) AS first_paid,
                    MIN(CASE WHEN s.shipped = 1 THEN h.id_order_history END) AS first_shipped
                FROM $historyTable h JOIN " . _DB_PREFIX_ . "order_state s ON s.id_order_state = h.id_order_state
                WHERE h.id_order = $orderId", false);
            if (!$progress || (int) $progress['latest'] !== (int) $history->id) {
                return;
            }
            $client = $this->orderClient($order);
            $firstPayment = (int) $progress['first_paid'] === (int) $history->id;
            if ($firstPayment || ($state->paid && !$progress['first_shipped'])) {
                // A plain paid status would suppress Sender's purchase conversion.
                // While unshipped, a repeated conversion is acknowledged by the API.
                $this->convertPaidOrder($order, $client);
            }
            if ($state->shipped || (!$progress['first_paid'] && !$progress['first_shipped'])) {
                $data = [
                    'resource_key' => $this->orderSetting('SPM_SENDERAPP_RESOURCE_KEY_CLIENT', $order),
                    'order_id' => (string) $order->id,
                    'cart_status' => $state->shipped ? self::ORDER_SHIPPED : self::ORDER_UNPAID,
                ];
                $storeId = $this->orderSetting('SPM_SENDERAPP_STORE_ID', $order);
                if ($storeId) {
                    $data['store_id'] = (string) $storeId;
                }
                $client->cartUpdateStatus($data, $order->id_cart);
            }
        } catch (Exception $e) {
            $this->logDebug($e->getMessage());
        }
    }

    private function orderSetting($name, $order)
    {
        return Configuration::get($name, null, (int) $order->id_shop_group, (int) $order->id_shop);
    }

    private function tracksOrder($order)
    {
        return $this->orderSetting('SPM_IS_MODULE_ACTIVE', $order)
            && $this->orderSetting('SPM_ALLOW_TRACK_CARTS', $order);
    }

    private function orderClient($order)
    {
        if ((int) $this->context->shop->id === (int) $order->id_shop) {
            return $this->senderApiClient();
        }
        return new SenderApiClient($this->orderSetting('SPM_API_KEY', $order));
    }

    /**
     * @param $cart
     * @return void
     */
    private function syncCart($cart)
    {
        $cartData = $this->mapCartData($cart);
        if (isset($cartData) && !empty($cartData['products'])) {

            $response = $this->senderApiClient()->trackCart($cartData);
            $responseMessage = $response && is_string($response) ? $response : json_encode($response ?: []);

            $this->logDebug("SyncCart: " . $responseMessage);

            $this->context->cookie->__set('sender-captured-cart', strtotime(date('Y-m-d H:i:s')));
            $this->context->cookie->write();
        } else {
            $this->senderApiClient()->cartDelete($cart->id);
            $this->context->cookie->__set('sender-deleted-cart', true);
        }
        $this->context->cookie->write();
    }

    /**
     * @param $cart
     * @return array|void
     */
    private function mapCartData($cart)
    {
        $this->logDebug(json_encode($cart));
        $cartHash = $cart->id;
        $data = array(
            "email" => $this->context->cookie->__get('email') ? $this->context->cookie->__get('email') : '',
            "external_id" => $cartHash,
            "url" => $this->context->link->getModuleLink($this->name, 'recover', [
                'hash' => SenderCartRecovery::issue($cart, time()),
            ], null, null, (int) $cart->id_shop),
            "currency" => $this->context->currency->iso_code,
            "order_total" => isset($cart->total_paid_tax_incl) ?
                $cart->total_paid_tax_incl : (string)$cart->getOrderTotal(),
            "store_id" => Configuration::get('SPM_SENDERAPP_STORE_ID'),
            "products" => array(),
            "resource_key" => Configuration::get('SPM_SENDERAPP_RESOURCE_KEY_CLIENT'),
        );

        $products = $cart->getProducts();
        if (!$products || empty($products)) {
            return;
        }
        $data['products'] = $this->mapProducts($products);

        return $data;
    }

    /**
     * Map Prestashop product into Sender compatible
     * 
     * @param array $products
     */
    private function mapProducts($products)
    {
        $result = [];

        foreach ($products as $product) {
            $Product = new Product($product['id_product']);
            $price = $Product->getPrice(true, null, 2);
            $linkRewrite = isset($product['link_rewrite'])
                ? $product['link_rewrite'] : implode('', $Product->link_rewrite);
            $imageType = method_exists("ImageType", "getFormattedName") ? ImageType::getFormattedName('home') : ImageType::getFormatedName('home');

            $prod = array(
                'name' => isset($product['name']) ? $product['name'] : $product['product_name'],
                'sku' => $product['reference'],
                'price' => (string)$price,
                'price_display' => $price . ' ' . $this->context->currency->iso_code,
                'qty' => isset($product['cart_quantity']) ? $product['cart_quantity'] : $product['product_quantity'],
                'image' => $this->context->link->getImageLink(
                    $linkRewrite,
                    $Product->getCoverWs(),
                    $imageType
                ),
                'description' => strip_tags($product['description_short']),
            );
            $result[] = $prod;
        }

        return $result;
    }

    /**
     * @param $customer
     * @param bool $saveFields
     * @param bool $addToList
     * @return void
     */
    private function formVisitor($customer, $saveFields = true, $addToList = true)
    {
        try {
            if (!$customer || empty($customer->email)) {
                return;
            }

            $visitorRegistration = [
                'email' => (string)$customer->email,
                'firstname' => (string)$customer->firstname,
                'lastname' => (string)$customer->lastname,
                'newsletter' => (int)(bool)$customer->newsletter,
                'resource_key' => (string)Configuration::get('SPM_SENDERAPP_RESOURCE_KEY_CLIENT'),
                'store_id' => Configuration::get('SPM_SENDERAPP_STORE_ID'),
            ];

            if ($addToList) {
                $visitorRegistration['list_id'] = Configuration::get('SPM_GUEST_LIST_ID');
            }

            if ($this->isExistingCustomer((int)$customer->id)) {
                $customersListId = Configuration::get('SPM_CUSTOMERS_LIST_ID');
                if ($customersListId && $customersListId !== $this->defaultSettings['SPM_CUSTOMERS_LIST_ID']) {
                    $visitorRegistration['list_id'] = $customersListId;
                }
            }

            $fields = $saveFields ? $this->getCustomFields($customer) : [];
            $fingerprint = hash('sha256', serialize([$visitorRegistration, $fields]));
            if ($this->context->cookie->__get('sender-visitor-fingerprint') === $fingerprint
                && $this->compareSenderDateTime((int) $this->context->cookie->__get('sender-added-visitor'))) {
                return;
            }

            $subscriber = $this->senderApiClient()->createSubscriber($visitorRegistration);
            $subscriberId = $subscriber->subscriber_id ?? $subscriber->id ?? null;
            if (empty($subscriberId)) {
                return;
            }

            if ($fields) {
                $this->senderApiClient()->addFields($subscriberId, $fields);
            }

            $now = time();
            $this->context->cookie->__set('sender-visitor-fingerprint', $fingerprint);
            $this->context->cookie->__set('sender-added-visitor', $now);
            // Sender's /visitor no longer returns an id it finds by email, so the visit passes the one we got here
            $this->context->cookie->__set('visitorData', json_encode([
                'email' => $customer->email,
                'subscriber_id' => (string) $subscriberId,
                'resource_key' => $visitorRegistration['resource_key'],
                'visitor_added_time' => $now,
            ]));
            $this->context->cookie->write();

        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('[Sender][formVisitor] ' . $e->getMessage(), 3);
        }
    }

    /**
     * @param $dateAdd
     * @param $duration
     * @return bool
     */
    private function compareSenderDateTime($dateAdd, $duration = 1)
    {
        $currentTime = strtotime(date('Y-m-d H:i:s'));
        $dateCartAdded = $dateAdd + $duration;

        return $dateCartAdded >= $currentTime; // true = avoid // false = should track logic
    }

    /**
     * @param $context
     * @return void
     */
    public function hookDisplayOrderConfirmation($context)
    {
        $order = $context['order'] ?? $context['objOrder'] ?? null;
        if (!$order || !$this->tracksOrder($order) || !$this->getConnectedClient()
            || (int) $this->context->customer->id !== (int) $order->id_customer
            || !$order->hasBeenPaid() || $order->hasBeenShipped()) {
            return;
        }

        try {
            $data = $this->convertPaidOrder($order, $this->orderClient($order));
            if (!$data) {
                return;
            }
            $data['external_id'] = $order->id_cart;
            $this->context->smarty->assign([
                'cartState' => self::CART_STATE_CONFIRMED,
                'cartTrackableData' => $data,
            ]);
            return $this->context->smarty->fetch($this->views_url . '/templates/front/cart.tpl');
        } catch (Exception $e) {
            $this->logDebug($e->getMessage());
        }
    }

    private function convertPaidOrder($order, $client)
    {
        $customer = new Customer((int) $order->id_customer);
        if (!Validate::isLoadedObject($customer) || !$client->isAlreadySubscriber(strtolower($customer->email))) {
            return;
        }

        $orderDetails = [
            'tax' => number_format(isset($order->total_paid_tax_incl) ? $order->total_paid_tax_incl - $order->total_paid_tax_excl : 0, 2),
            'total' => number_format(isset($order->total_paid_tax_incl) ? $order->total_paid_tax_incl : 0, 2),
            'discount' => number_format(isset($order->total_discounts) ? $order->total_discounts : 0, 2),
            'subtotal' => number_format(isset($order->total_products) ? $order->total_products : 0, 2),
            'order_date' => isset($order->date_add) ? date('d/m/Y', strtotime($order->date_add)) : null,
        ];

        $billingAddress = new Address((int)(isset($order->id_address_invoice) ? $order->id_address_invoice : 0));
        $billing = [
            'zip' => isset($billingAddress->postcode) ? $billingAddress->postcode : '',
            'city' => isset($billingAddress->city) ? $billingAddress->city : '',
            'state' => isset($billingAddress->state) ? $billingAddress->state : '',
            'address' => (isset($billingAddress->address1) ? $billingAddress->address1 : '') . ' ' .
                (isset($billingAddress->address2) ? $billingAddress->address2 : ''),
            'country' => isset($billingAddress->country) ? $billingAddress->country : '',
            'last_name' => isset($billingAddress->lastname) ? $billingAddress->lastname : '',
            'first_name' => isset($billingAddress->firstname) ? $billingAddress->firstname : '',
        ];

        $shippingAddress = new Address((int)(isset($order->id_address_delivery) ? $order->id_address_delivery : 0));
        $shipping = [
            'zip' => isset($shippingAddress->postcode) ? $shippingAddress->postcode : '',
            'city' => isset($shippingAddress->city) ? $shippingAddress->city : '',
            'state' => isset($shippingAddress->state) ? $shippingAddress->state : '',
            'address' => (isset($shippingAddress->address1) ? $shippingAddress->address1 : '') . ' ' .
                (isset($shippingAddress->address2) ? $shippingAddress->address2 : ''),
            'country' => isset($shippingAddress->country) ? $shippingAddress->country : '',
            'last_name' => isset($shippingAddress->lastname) ? $shippingAddress->lastname : '',
            'first_name' => isset($shippingAddress->firstname) ? $shippingAddress->firstname : '',
            'payment_method' => isset($order->payment) ? $order->payment : '',
            'shipping_charge' => number_format(isset($order->total_shipping) ? $order->total_shipping : 0, 2),
        ];


        $dataConvert = [
            'resource_key' => $this->orderSetting('SPM_SENDERAPP_RESOURCE_KEY_CLIENT', $order),
            'email' => strtolower($customer->email),
            'firstname' => $customer->firstname,
            'lastname' => $customer->lastname,
            'order_details' => $orderDetails,
            'shipping' => $shipping,
            'billing' => $billing,
            'order_id' => (string)$order->id,
            'phone' => !empty($billingAddress->phone_mobile) ? $billingAddress->phone_mobile : $billingAddress->phone,
        ];

        $list = $this->orderSetting('SPM_CUSTOMERS_LIST_ID', $order);
        if ($list) {
            $dataConvert['list_id'] = $list;
        }

        $cartID = $order->id_cart;
        $dataConvert['store_id'] = $this->orderSetting('SPM_SENDERAPP_STORE_ID', $order);

        $cartTracked = $client->cartConvert($dataConvert, $cartID);

        $this->logDebug("CONVERT_RES: " . json_encode($cartTracked));
        if (!isset($cartTracked->success) || $cartTracked->success !== true) {
            return;
        }
        return $dataConvert;
    }

    /**
     * Here we handle customer info where he updates his account,
     * and we delete or add him to the preferred list
     *
     * @param $context
     * @return bool|void
     */
    public function hookActionObjectCustomerUpdateAfter($context)
    {
        if (!$this->isModuleActive()) {
            return;
        }

        $customer = $context['object'];

        return $this->hookActionCustomerAccountUpdate($customer);
    }

    /**
     * Here we handle customer info where he updates his account,
     * and we delete or add him to the preferred list
     *
     * @param $customer
     * @return bool|void
     */
    public function hookActionCustomerAccountUpdate($customer)
    {
        if (!$this->isModuleActive()) {
            return;
        }
        if (is_array($customer)) {
            $customer = $customer['customer'] ?? null;
        }
        if (!Validate::isLoadedObject($customer)) {
            return;
        }

        if (!Configuration::get('SPM_ALLOW_TRACK_CARTS')) {
            return;
        }

        try {
            $this->formVisitor($customer);
        } catch (Exception $e) {
            $this->logDebug('Error hook hookActionCustomerAccountUpdate' . json_encode($e->getMessage()));
        }

        return true;
    }

    /**
     * @param $customerId
     * @return bool
     */
    private function isExistingCustomer($customerId)
    {
        $customerId = (int)$customerId;
        if ($customerId <= 0) {
            return false;
        }

        $sql = 'SELECT 1 FROM `' . _DB_PREFIX_ . 'orders` WHERE id_customer = ' . $customerId;

        return (bool) Db::getInstance()->getValue($sql);
    }

    /**
     * On this hook we setup product
     * import JSON for sender to get the data
     *
     * @param array $params
     * @return mixed string Smarty
     */
    public function hookDisplayFooterProduct($params)
    {
        if (!$this->isModuleActive()) {
            return;
        }

        $product = $params['product'];
        $image_url = '';

        if ($product instanceof Product /* or ObjectModel */) {
            $product = (array)$product;

            if (
                empty($product)
                || !Configuration::get('SPM_IS_MODULE_ACTIVE')
                || !Configuration::get('SPM_ALLOW_IMPORT')
            ) {
                return;
            }

            // Get image
            $images = $params['product']->getWsImages();

            if (sizeof($images) > 0) {
                $image = new Image($images[0]['id']);
                $image_url = _PS_BASE_URL_ . _THEME_PROD_DIR_ . $image->getExistingImgPath() . ".jpg";
            }

            //Get price
            if (!empty($product['specificPrice'])) {
                //Get discount
                if ($product['specificPrice']['reduction_type'] == 'percentage') {
                    $discount = '-' . (($product['specificPrice']['reduction']) * 100 | round(0)) . '%';
                } elseif ($product['specificPrice']['reduction_type'] == 'amount') {
                    $discount = '-' . (($product['specificPrice']['reduction']) * 100
                        | round(0)) . $this->context->currency->iso_code;
                } else {
                    $discount = '-0%';
                }
                $price = round($params['product']->getPriceWithoutReduct(), 2);
                $special_price = round($params['product']->getPublicPrice(), 2);
            } else {
                $price = round($params['product']->getPublicPrice(), 2);
                $special_price = round($params['product']->getPublicPrice(), 2);
                $discount = '-0%';
            }
        } else {
            if (
                empty($product)
                || !Configuration::get('SPM_IS_MODULE_ACTIVE')
                || !Configuration::get('SPM_ALLOW_IMPORT')
            ) {
                return;
            }

            // Get image
            $image_url = $product['images']['0']['large']['url'];

            if ($product['images']['0']['large']['url']) {
                $image_url = $product['images']['0']['large']['url'];
            }

            //Get discount
            if ($product['has_discount']) {
                if ($product['discount_type'] == 'percentage') {
                    $discount = $product['discount_percentage'];
                }
                if ($product['discount_type'] == 'amount') {
                    $discount = $product['discount_amount_to_display'];
                }
            } else {
                $discount = '-0%';
            }
            //Get price
            $price = $product['regular_price_amount'];
            $special_price = $product['price_amount'];
        }

        $options = array(
            'name' => $product['name'],
            "image" => $image_url,
            "description" => str_replace(
                PHP_EOL,
                '',
                strip_tags($product['description'])
            ),
            "price" => $price,
            "special_price" => $special_price,
            "currency" => $this->context->currency->iso_code,
            "quantity" => $product['minimal_quantity'],
            "discount" => $discount
        );


        $this->context->smarty->assign('product', $options);

        return $this->context->smarty->fetch($this->views_url . '/templates/front/product_import.tpl');
    }

    /**
     * @param $customer
     * @return array
     */
    public function getCustomFields($customer)
    {
        $customerFields = [];
        $possibleFields = ['birthday', 'gender'];

        foreach ($possibleFields as $field) {
            $configValue = Configuration::get('SPM_CUSTOMER_FIELD_' . Tools::strtoupper($field));
            if ($configValue) {
                switch ($field) {
                    case 'birthday':
                        $customerFields[$configValue] = $customer->birthday;
                        break;
                    case 'gender':
                        $value = $customer->id_gender == 1 ? $this->lCompat('Male') : $this->lCompat('Female');
                        $customerFields[$configValue] = $value;
                        break;
                }
            }
        }

        return $customerFields;
    }

    /**
     * Generates Configuration link in modules selection view
     */
    public function getContent()
    {
        Tools::redirectAdmin($this->context->link->getAdminLink('AdminSenderAutomatedEmails'));
    }

    /**
     * SenderExport
     * @return array
     */
    public function exportDataToSender()
    {
        $export = new SenderShopExport(new SenderExport(Configuration::get('SPM_API_KEY')));
        return $export->run();
    }

    /**
     * Add Module Settings tab to the sidebar
     */
    private function addTabs()
    {
        $langs = Language::getLanguages();

        $newTab = new Tab();
        $newTab->class_name = "AdminSenderAutomatedEmails";
        $newTab->module = "senderautomatedemails";
        if (version_compare(_PS_VERSION_, '1.7', '>=')) {
            $newTab->icon = "mail";
        }

        $newTab->position = 1;

        $newTab->id_parent = Tab::getIdFromClassName('CONFIGURE');
        $newTab->active = 1;
        foreach ($langs as $l) {
            $newTab->name[$l['id_lang']] = $this->lCompat('Sender.net');
        }
        $newTab->save();
        return true;
    }

    /**
     * This method handles debug message logging
     * to a file
     *
     * @param string $message
     */
    public function logDebug($message)
    {
        if ($this->debug) {
            $this->senderApiClient()->logDebug($message);
        }
    }

    /**
     * Get Sender API Client instance
     * and make sure that everything is in order
     *
     * @return SenderApiClient
     */
    public function senderApiClient()
    {
        // Create new instance if there is none
        if (!$this->senderApiClient) {
            $this->senderApiClient = new SenderApiClient();
            $this->senderApiClient->setApiKey(Configuration::get('SPM_API_KEY'));
        }

        return $this->senderApiClient;
    }

    public function resetSenderFormCache()
    {
        Configuration::deleteByName('SPM_CACHED_FORM');
        Configuration::deleteByName('SPM_CACHED_FORM_UPDATED');
    }

    public function lCompat($string)
    {
        if (method_exists($this, 'getTranslator') && $this->getTranslator()) {
            return $this->getTranslator()->trans($string);
        }

        return $this->l($string);
    }
}
