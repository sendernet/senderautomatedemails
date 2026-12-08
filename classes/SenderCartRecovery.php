<?php

class SenderCartRecovery
{
    const LIFETIME = 2592000; // 30 days

    public static function issue($cart, $now)
    {
        $expires = $now + self::LIFETIME;
        return $cart->id . '.' . $expires . '.' . self::signature($cart->id, $cart->id_shop, $expires);
    }

    public static function resolve($token, $context, $now)
    {
        if (!is_string($token) || !preg_match('/^([1-9][0-9]{0,9})(?:\.([1-9][0-9]{0,9})\.([a-f0-9]{64}))?$/D', $token, $parts)) {
            return null;
        }
        $id = $parts[1];
        $signed = isset($parts[2]);
        if ($signed && ($parts[2] < $now || !hash_equals(self::signature($id, $context->shop->id, $parts[2]), $parts[3]))) {
            return null;
        }

        $cart = new Cart((int) $id);
        if (!Validate::isLoadedObject($cart) || (int) $cart->id_shop !== (int) $context->shop->id || $cart->orderExists()) {
            return null;
        }

        $sameCart = (int) $context->cookie->id_cart === (int) $cart->id;
        $sameGuest = !empty($cart->id_guest) && (int) $cart->id_guest === (int) $context->cookie->id_guest;
        if ($cart->id_customer) {
            $customer = $context->customer;
            $sameCustomer = $customer && $customer->isLogged(true) && (int) $customer->id === (int) $cart->id_customer;
            return $sameCustomer ? $cart : null;
        }
        if ($sameCart || $sameGuest) {
            return $cart;
        }
        if (!$signed || $cart->id_address_delivery || $cart->id_address_invoice) {
            return null;
        }
        return $cart;
    }

    private static function signature($cartId, $shopId, $expires)
    {
        return hash_hmac('sha256', 'sender-cart-recovery:' . $shopId . ':' . $cartId . ':' . $expires, _COOKIE_KEY_);
    }
}
