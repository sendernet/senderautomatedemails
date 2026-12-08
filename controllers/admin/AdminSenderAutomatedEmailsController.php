<?php
/**
 * 2010-2021 Sender.net
 *
 * Sender.net Automated Emails
 *
 * @author Sender.net <info@sender.net>
 * @copyright 2010-2021 Sender.net
 * @license https://opensource.org/licenses/osl-3.0.php Open Software License v. 3.0 (OSL-3.0)
 * Sender.net
 */

require_once(dirname(__FILE__) . '/../../lib/Sender/SenderApiClient.php');
require_once(dirname(__FILE__) . '/../../classes/SenderAdminSettings.php');

/**
 * Class AdminSenderAutomatedEmailsController
 */
class AdminSenderAutomatedEmailsController extends ModuleAdminController
{
    public function __construct()
    {
        $this->bootstrap = true;
        parent::__construct();
        $this->customMessages();
    }

    /**
     * Add here custom messages
     */
    public function customMessages()
    {
        $this->_error[100] = $this->module->lCompat('Could not authenticate. Incorrect api access token, please try again');
        $this->_error[101] = $this->module->lCompat('No Api access token provided');
    }

    // Do not init Header
    public function initPageHeaderToolbar()
    {
        return true;
    }

    /**
     * Render options
     * Checks if user is authenticated (valid api key)
     * Handle connect and disconnect actions
     * @return string|void
     */
    public function renderOptions()
    {
        if (!empty(Configuration::get('SPM_API_KEY')) && !Tools::getIsset('sender_reconnect')) {
            return $this->renderConfigurationMenu();
        }

        return $this->renderAuth();
    }

    /**
     * @param $apiKey
     */
    private function connect($apiKey)
    {
        $this->module->senderApiClient = new SenderApiClient();
        $this->module->senderApiClient->setApiKey($apiKey);

        $status = $this->module->senderApiClient->getApiKeyValidationStatus();
        if ($status === 200) {
            $this->enableDefaults($apiKey);
            $this->addStore();
            // Redirect back to module admin page
            $this->redirectToAdminMenu();
        } elseif ($status === 401 || $status === 403) {
            $this->errors[] = $this->_error[100];
        } else {
            $this->errors[] = $this->module->lCompat('Sender could not verify the API key. Check your connection and try again. Your settings were preserved.');
        }
    }

    /**
     * Handles the form submission for connecting Sender account
     * @return string
     */
    public function postProcess()
    {
        if (Tools::isSubmit('senderAction')) {
            header('Content-Type: application/json');
            if (!$this->canSubmitSettings() || !$this->module->isModuleActive()) {
                http_response_code(403);
                exit(json_encode(['success' => false, 'result' => false, 'error' => 'Access denied']));
            }

            try {
                $settings = new SenderAdminSettings();
                $result = $settings->apply($this->module, $_POST);
                exit(json_encode(['success' => true, 'result' => $result]));
            } catch (InvalidArgumentException $exception) {
                http_response_code(400);
                exit(json_encode(['success' => false, 'result' => false, 'error' => 'Invalid settings request']));
            } catch (\Throwable $exception) {
                http_response_code(503);
                exit(json_encode(['success' => false, 'result' => false, 'error' => 'Could not save settings. Please retry.']));
            }
        }

        if (Tools::isSubmit('actionApiKey') || Tools::isSubmit('senderDisconnect')) {
            if (!$this->canSubmitSettings()) {
                http_response_code(403);
                $this->errors[] = $this->module->lCompat('Access denied.');
                return;
            }
            if (isset($_POST['senderDisconnect'])) {
                $this->disconnect();
            } elseif (!empty($_POST['apiKey']) && is_string($_POST['apiKey'])) {
                $this->connect($_POST['apiKey']);
            } else {
                $this->errors[] = $this->_error[101];
            }
        }
    }

    private function canSubmitSettings()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($this->context->employee)
            || !$this->context->employee->isLoggedBack() || empty($_POST['senderToken'])
            || !is_string($_POST['senderToken'])) {
            return false;
        }

        return $this->canEditSettings() && hash_equals(Tools::getAdminTokenLite('AdminSenderAutomatedEmails'), $_POST['senderToken']);
    }

    private function canEditSettings()
    {
        $tabEditable = method_exists($this, 'access') ? $this->access('edit') : !empty($this->tabAccess['edit']);
        return $tabEditable && $this->module->getPermission('configure');
    }

    /**
     * It renders authentication view
     *
     * @return string
     */
    public function renderAuth()
    {
        $options = array(
            'moduleVersion' => $this->module->version,
            'imageUrl' => $this->module->getPathUri() . 'views/img/sender_logo.png',
            'link' => $this->context->link,
            'senderToken' => Tools::getAdminTokenLite('AdminSenderAutomatedEmails'),
        );

        $this->context->controller->addCSS($this->module->views_url . '/css/auth.css');
        $this->context->smarty->assign($options);

        return $this->context->smarty->fetch($this->module->views_url . '/templates/admin/auth.tpl');
    }

    /**
     * Loading the sender menu settings if authenticated
     * @todo  Use proper method like renderConfiguration instead!
     */
    public function renderConfigurationMenu()
    {
        $output = '';

        // Add dependencies
        $this->loadAssets();

        $customFields = $this->module->senderApiClient()->getCustomFields();

        $customFieldsText = [];
        $customFieldsDatetime = [];

        if (!empty($customFields)) {
            #Removing the default fields
            $customFieldsToHide = ['email', 'firstname', 'lastname'];
            foreach ($customFields as $key => $field) {
                if (in_array(Tools::strtolower(str_replace(' ', '', $field->title)), $customFieldsToHide)) {
                    unset($customFields[$key]);
                }
            }

            foreach ($customFields as $field) {
                if ($field->type === 'text') {
                    $customFieldsText[] = $field;
                }
                if ($field->type === 'datetime') {
                    $customFieldsDatetime[] = $field;
                }
            }
        }

        $account = $this->module->senderApiClient()->getCurrentAccount();
        if (empty($account)){
            $status = false;
        }

        $connectedStore = $this->module->senderApiClient()->getCurrentStore();
        if (!$connectedStore && $this->canEditSettings()) {
            $this->addStore();
        }

        $this->context->smarty->assign(array(
            'imageUrl' => $this->module->getPathUri() . 'views/img/sender_logo.png',
            'connectedAccount' => $this->module->senderApiClient()->getCurrentAccount(),
            'connectedUser' => $this->module->senderApiClient()->getCurrentUser(),
            'settingsUrl' => $this->context->link->getAdminLink('AdminSenderAutomatedEmails'),
            'senderToken' => Tools::getAdminTokenLite('AdminSenderAutomatedEmails'),
            'baseUrl' => $this->module->senderApiClient()->getBaseUrl(),
            'appUrl' => $this->module->senderApiClient()->getAppUrl(),
            'moduleVersion' => $this->module->version,
            'allForms' => $this->module->senderApiClient()->getAllForms(),
            'allLists' => $this->module->senderApiClient()->getAllLists(),
            'allowNewSignups' => Configuration::get('SPM_ALLOW_TRACK_NEW_SIGNUPS'),
            'allowCartTrack' => Configuration::get('SPM_ALLOW_TRACK_CARTS'),
            'allowForms' => Configuration::get('SPM_ALLOW_FORMS'),
            'formId' => Configuration::get('SPM_FORM_ID'),
            'partnerOfferId' => Configuration::get('SPM_CUSTOMER_FIELD_PARTNER_OFFERS_ID'),
            'guestListId' => Configuration::get('SPM_GUEST_LIST_ID'),
            'customerListId' => Configuration::get('SPM_CUSTOMERS_LIST_ID'),
            'exportListId' => Configuration::get('SPM_SENDERAPP_SYNC_LIST_ID'),
            'genderFieldId' => Configuration::get('SPM_CUSTOMER_FIELD_GENDER'),
            'birthdayFieldId' => Configuration::get('SPM_CUSTOMER_FIELD_BIRTHDAY'),
            'languageFieldId' => Configuration::get('SPM_CUSTOMER_FIELD_LANGUAGE'),
            'countryFieldId' => Configuration::get('SPM_CUSTOMER_FIELD_COUNTRY'),
            'firstnameEnabled' => (bool) Configuration::get('SPM_CUSTOMER_FIELD_FIRSTNAME'),
            'lastnameEnabled'  => (bool) Configuration::get('SPM_CUSTOMER_FIELD_LASTNAME'),
            'customFieldsText' => $customFieldsText,
            'customFieldsDatetime' => $customFieldsDatetime,
            'syncedList' => Configuration::get('SPM_SENDERAPP_SYNC_LIST_DATE')
                ? Configuration::get('SPM_SENDERAPP_SYNC_LIST_DATE') : '',
            'integration_status' => isset($status) ? $status : true,
            'link' => $this->context->link,
        ));
        #loading templates
        $output .= $this->context->smarty->fetch($this->module->views_url . '/templates/admin/view.tpl');

        return $output;
    }

    /**
     * Enabling default values for prestashop
     * @param $apiKey
     */
    private function enableDefaults($apiKey)
    {
        Configuration::updateValue('SPM_API_KEY', $apiKey);
        Configuration::updateValue('SPM_IS_MODULE_ACTIVE', true);
        Configuration::updateValue('SPM_ALLOW_IMPORT', true);
        Configuration::updateValue('SPM_CUSTOMER_FIELD_FIRSTNAME', true);
        Configuration::updateValue('SPM_CUSTOMER_FIELD_LASTNAME', true);

        $resourceKey = $this->getResourceKey();
        Configuration::updateValue('SPM_SENDERAPP_RESOURCE_KEY_CLIENT', $resourceKey);
    }

    public function addStore()
    {
        $protocol = Configuration::get('PS_SSL_ENABLED') ? 'https://' : 'http://';

        $data = [
            'name' => Configuration::get('PS_SHOP_NAME'),
            'domain' => $protocol . Configuration::get('PS_SHOP_DOMAIN'),
            'type' => 'prestashop'
        ];

        $this->module->senderApiClient->addStore($data);
    }

    public function getResourceKey()
    {
        $currentAccount = $this->module->senderApiClient->getCurrentAccount();
        $resourceKey = $currentAccount ? $currentAccount->resource_key : '';
        if (empty($resourceKey)) {
            return;
        }
        return $resourceKey;
    }

    /**
     * Remove stored api key from module settings
     * Disable plugin
     *
     * @return void
     * @todo  Throw an error if something goes wrong
     */
    private function disconnect()
    {
        $this->module->logDebug('Removing api key');
        Configuration::deleteByName('SPM_API_KEY');
        Configuration::deleteByName('SPM_SENDERAPP_RESOURCE_KEY_CLIENT');
        $this->removeSenderKeys();
        // Redirect back to module admin page
        $this->redirectToAdminMenu();
    }

    private function removeSenderKeys()
    {
        Configuration::updateValue('SPM_IS_MODULE_ACTIVE', 0);
        Configuration::updateValue('SPM_ALLOW_FORMS', 0);
        Configuration::updateValue('SPM_ALLOW_IMPORT', 0);
        Configuration::updateValue('SPM_ALLOW_TRACK_NEW_SIGNUPS', 0);
        Configuration::updateValue('SPM_ALLOW_TRACK_CARTS', 0);
        Configuration::updateValue('SPM_CUSTOMER_FIELD_FIRSTNAME', 0);
        Configuration::updateValue('SPM_CUSTOMER_FIELD_LASTNAME', 0);
        Configuration::updateValue('SPM_FORM_ID', 0);
        Configuration::deleteByName('SPM_CACHED_FORM');
        Configuration::deleteByName('SPM_CACHED_FORM_UPDATED');
    }

    /**
     * Helper method to redirect user back to
     * module admin menu
     *
     * @return void
     */
    private function redirectToAdminMenu($message = null)
    {
        if (version_compare(_PS_VERSION_, '1.7.0.0', '>=')) {
            $url = $this->context->link->getAdminLink('AdminSenderAutomatedEmails');
        } else {
            $url = $this->context->shop->getBaseUrl()
                . basename(_PS_ADMIN_DIR_)
                . DIRECTORY_SEPARATOR
                . $this->context->link->getAdminLink('AdminSenderAutomatedEmails');
        }

        if ($message) {
            Tools::redirect($url . $message);
        }

        Tools::redirect($url);
    }

    private function loadAssets()
    {
        $controller = $this->context->controller;
        $moduleUrl = $this->module->getPathUri();

        if (method_exists($controller, 'registerJavascript')) {
            $controller->registerJavascript(
                'module-' . $this->module->name . '-script',
                $moduleUrl . 'views/js/script.js',
                ['position' => 'bottom', 'priority' => 150]
            );
            $controller->registerStylesheet(
                'module-' . $this->module->name . '-style',
                $moduleUrl . 'views/css/style.css',
                ['media' => 'all', 'priority' => 150]
            );
            $controller->registerStylesheet(
                'module-' . $this->module->name . '-material-font',
                $moduleUrl . 'views/css/material-font.css',
                ['media' => 'all', 'priority' => 150]
            );
        } else {
            if (method_exists($controller, 'addJquery')) {
                $controller->addJquery();
            }
            $controller->addJS($moduleUrl . 'views/js/script.js');
            $controller->addCSS($moduleUrl . 'views/css/style.css');
            $controller->addCSS($moduleUrl . 'views/css/material-font.css');
        }
    }
}