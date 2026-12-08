<?php
/**
 * 2010-2018 Sender.net
 *
 * Sender.net Automated Emails
 *
 * @author Sender.net <info@sender.net>
 * @copyright 2010-2018 Sender.net
 * @license https://opensource.org/licenses/osl-3.0.php Open Software License v. 3.0 (OSL-3.0)
 * Sender.net
 */

class SenderAutomatedEmailsRecoverModuleFrontController extends ModuleFrontController
{
    /**
     * Handle cart recover
     *
     * @return void
     */
    public function display()
    {
        if (Configuration::get('SPM_IS_MODULE_ACTIVE') && Configuration::get('SPM_ALLOW_TRACK_CARTS')) {
            $cart = SenderCartRecovery::resolve(Tools::getValue('hash'), $this->context, time());
            if ($cart) {
                $this->context->cart = $cart;
                $this->context->cookie->id_cart = $cart->id;
                $this->context->cookie->write();
            }
        }
        Tools::redirect($this->context->link->getPageLink('index'));
    }
}
