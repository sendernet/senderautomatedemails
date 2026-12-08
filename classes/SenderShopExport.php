<?php

class SenderShopExport
{
    private $exporter;

    public function __construct(SenderExport $exporter)
    {
        $this->exporter = $exporter;
    }

    public function run()
    {
        $totals = ['customers' => 0, 'products' => 0, 'orders' => 0];
        try {
            if (Shop::isFeatureActive() && Shop::getContext() != Shop::CONTEXT_SHOP) {
                return ['success' => false, 'message' => 'Select one shop before exporting.', 'totals' => $totals];
            }

            // Closing the dedicated connection also releases the lock if cleanup fails.
            // Export queries continue to use PrestaShop's normal shop connection.
            $driver = Db::getClass();
            $lockDb = new $driver(_DB_SERVER_, _DB_USER_, _DB_PASSWD_, _DB_NAME_);
            $lock = 'sender-export-' . sha1(_DB_NAME_ . ':' . _DB_PREFIX_ . ':' . Configuration::get('SPM_SENDERAPP_STORE_ID'));
            $acquired = $lockDb->getValue("SELECT GET_LOCK('$lock', 0)", false);
            if ((string) $acquired !== '1') {
                $message = (string) $acquired === '0' ? 'Another export is running. Please retry later.'
                    : 'Could not start the export. Please retry.';
                return ['success' => false, 'message' => $message, 'totals' => $totals];
            }
            $pending = false;
            foreach (['customers' => 'customerBatches', 'products' => 'productBatches', 'orders' => 'orderBatches'] as $stage => $method) {
                foreach ($this->$method() as $batch) {
                    $pending = true;
                    $result = $this->exporter->export([$stage => $batch]);
                    if (empty($result['success'])) {
                        return $this->stopped($stage, $totals, $result['message'], $result['may_have_arrived'] ?? true);
                    }
                    $pending = false;
                    $totals[$stage] += count($batch);
                }
            }

            $stage = 'sync_date';
            $now = date('Y-m-d H:i:s');
            if (!Configuration::updateValue('SPM_SENDERAPP_SYNC_LIST_DATE', $now)) {
                throw new RuntimeException('Unable to save the completed sync date.');
            }
            return ['success' => true, 'message' => 'Export complete. Shop data submitted to Sender.', 'totals' => $totals, 'time' => $now];
        } catch (\Throwable $e) {
            error_log('[Sender] Shop export failed.');
            if (isset($stage) && $stage === 'sync_date') {
                return ['success' => false, 'stage' => $stage, 'totals' => $totals,
                    'message' => 'Sender confirmed all batches. The shop could not save the completion date. Retrying starts the entire export from the beginning and can resubmit previously sent data.'];
            }
            if (isset($stage)) {
                return $this->stopped($stage, $totals, 'The shop could not complete this batch.', $pending);
            }
            return ['success' => false, 'message' => 'The shop could not complete the export. Please retry.', 'totals' => $totals];
        } finally {
            try {
                try {
                    if (isset($acquired) && (string) $acquired === '1') {
                        $lockDb->getValue("SELECT RELEASE_LOCK('$lock')", false);
                    }
                } finally {
                    unset($lockDb);
                }
            } catch (\Throwable $e) {
                error_log('[Sender] Could not close the export lock connection cleanly.');
            }
        }
    }

    private function stopped($stage, array $totals, $reason, $mayHaveArrived)
    {
        $singular = ['customers' => 'customer', 'products' => 'product', 'orders' => 'order'];
        $count = $totals[$stage];
        $unit = $count === 1 ? $singular[$stage] : $stage;
        $message = sprintf('The %s export stopped after Sender confirmed %d %s. %s', $singular[$stage], $count, $unit, $reason);
        if ($mayHaveArrived) {
            $message .= ' The last batch may already have arrived.';
        }
        $message .= ' Your last completed sync date was preserved. A manual retry starts the entire export from the beginning and can resubmit previously sent data.';
        return ['success' => false, 'stage' => $stage, 'message' => $message, 'totals' => $totals];
    }

    private function pages($select, $from, $idColumn, $rowKey, $limit)
    {
        $db = Db::getInstance();
        $highest = $db->getValue("SELECT COALESCE(MAX($idColumn), 0) $from", false);
        if (!is_numeric($highest)) {
            throw new RuntimeException('Unable to read export boundary.');
        }
        $highest = (int) $highest;
        $cursor = 0;
        while ($cursor < $highest) {
            $sql = "$select $from AND $idColumn > $cursor AND $idColumn <= $highest ORDER BY $idColumn ASC LIMIT $limit";
            $rows = $db->executeS($sql, true, false);
            if (!is_array($rows)) {
                throw new RuntimeException('Unable to read export page.');
            }
            if (!$rows) {
                return;
            }
            foreach ($rows as $row) {
                $id = $row[$rowKey] ?? null;
                if ((!is_int($id) && !is_string($id)) || (string) (int) $id !== (string) $id
                    || (int) $id <= $cursor || (int) $id > $highest) {
                    throw new RuntimeException('Unexpected export row ID.');
                }
                $cursor = (int) $id;
            }
            yield $rows;
        }
    }

    private function customerBatches()
    {
        $customerTableName = _DB_PREFIX_ . "customer";
        $genderTableName = _DB_PREFIX_ . "gender_lang";
        $addressTableName = _DB_PREFIX_ . "address";
        $countryLangTable = _DB_PREFIX_ . "country_lang";
        $langId = (int) Context::getContext()->language->id;
        $languageTableName = _DB_PREFIX_ . "lang";
        $limit = 200;

        $fields = ["email", "newsletter"];
        $fieldsMap = [
            'gender' => Configuration::get('SPM_CUSTOMER_FIELD_GENDER'),
            'birthday' => Configuration::get('SPM_CUSTOMER_FIELD_BIRTHDAY'),
            'language' => Configuration::get('SPM_CUSTOMER_FIELD_LANGUAGE'),
            'country' => Configuration::get('SPM_CUSTOMER_FIELD_COUNTRY')
        ];

        if (Configuration::get('SPM_CUSTOMER_FIELD_FIRSTNAME')) {
            $fields[] = 'firstname';
        }
        if (Configuration::get('SPM_CUSTOMER_FIELD_LASTNAME')) {
            $fields[] = 'lastname';
        }
        if ($fieldsMap["gender"]) {
            $fields[] = $genderTableName . '.name AS gender';
        }
        if ($fieldsMap["birthday"]) {
            $fields[] = 'birthday';
        }
        if ($fieldsMap["country"]) {
            $fields[] = $countryLangTable . '.name AS country';
        }
        if ($fieldsMap["language"]) {
            $fields[] =  $languageTableName . '.name AS language';
        }

        $tagId = trim((string) Configuration::get('SPM_SENDERAPP_SYNC_LIST_ID'));
        $customerList = trim((string) Configuration::get('SPM_CUSTOMERS_LIST_ID'));
        $guestList = trim((string) Configuration::get('SPM_GUEST_LIST_ID'));
        $select = "SELECT C.id_customer AS id," . implode(",", $fields);
        $from = "FROM " . $customerTableName . " C ";
        if ($fieldsMap["gender"]) {
            $from .= "LEFT JOIN " . $genderTableName . "
                ON " . $genderTableName . ".id_gender = C.id_gender
                AND " . $genderTableName . ".id_lang = " . $langId . " ";
        }

        if ($fieldsMap["language"]) {
            $from .= "LEFT JOIN " . $languageTableName . " ON " . $languageTableName . ".id_lang = C.id_lang ";
        }

        if ($fieldsMap["country"]) {
            $from .= "LEFT JOIN $countryLangTable ON $countryLangTable.id_lang = $langId
                AND $countryLangTable.id_country = (
                    SELECT id_country FROM $addressTableName
                    WHERE id_customer = C.id_customer AND active = 1 AND deleted = 0
                    ORDER BY id_address ASC LIMIT 1
                ) ";
        }

        $from .= "WHERE 1" . Shop::addSqlRestriction(Shop::SHARE_CUSTOMER, 'C');
        foreach ($this->pages($select, $from, 'C.id_customer', 'id', $limit) as $customers) {
            $customers = array_map(function ($row) {
                $fixed = [];
                foreach ($row as $k => $v) {
                    $fixed[trim($k)] = $v;
                }
                return $fixed;
            }, $customers);

            array_walk($customers, function (&$customer) use ($fieldsMap, $tagId, $customerList, $guestList) {
                $customer['fields'] = [];

                foreach ($fieldsMap as $column => $id) {
                    $id = (string) $id;
                    if ($id === '' || $id === '0') continue;

                    $val = $customer[$column] ?? null;

                    if ($column === 'birthday' && ($val === '0000-00-00' || $val === '0000-00-00 00:00:00')) {
                        $val = null;
                    }

                    $customer['fields'][$id] = $val;
                    unset($customer[$column]);
                }

                if ($tagId !== '' && $tagId !== '0') {
                    $customer['tags'] = [$tagId];
                }

                $list = $this->checkIfCustomerHasCart((int) $customer['id']) ? $customerList : $guestList;
                if ($list !== '' && $list !== '0' && $list !== $tagId) {
                    $customer['tags'][] = $list;
                }
            });

            yield $customers;
        }
    }

    private function checkIfCustomerHasCart($customerId)
    {
        $cartTable = _DB_PREFIX_ . 'cart';

        $sql = "SELECT COUNT(*) FROM {$cartTable}
            WHERE id_customer = " . (int)$customerId . " AND id_shop = " . (int) Context::getContext()->shop->id . "
            AND date_add IS NOT NULL";

        return (int)Db::getInstance()->getValue($sql) > 0;
    }

    private function productBatches()
    {
        $limit = 100;

        $currency = null;

        if (isset(Context::getContext()->currency) && Context::getContext()->currency instanceof Currency) {
            $currency = Context::getContext()->currency->iso_code;
        }

        if (!$currency) {
            $defaultCurrencyId = (int)Configuration::get('PS_CURRENCY_DEFAULT');
            $currency = Currency::getIsoCodeById($defaultCurrencyId);
        }

        $shopId = (int) Context::getContext()->shop->id;
        $langId = (int)Context::getContext()->language->id;

        $select = "SELECT
            p.id_product,
            ps.price,
            p.date_add,
            p.date_upd,
            ps.active,
            pl.name,
            pl.description_short,
            (
                SELECT SUM(sa.quantity)
                FROM "._DB_PREFIX_."stock_available sa
                WHERE sa.id_product = p.id_product
                  AND sa.id_shop = ".(int)Context::getContext()->shop->id."
                  AND (
                      sa.id_product_attribute != 0
                      OR NOT EXISTS (
                          SELECT 1 FROM "._DB_PREFIX_."product_attribute pa
                          WHERE pa.id_product = p.id_product
                      )
                  )
            ) AS total_quantity,
            i.id_image,
            cl.name AS category";
        $from = "FROM "._DB_PREFIX_."product p
        JOIN "._DB_PREFIX_."product_shop ps ON ps.id_product = p.id_product AND ps.id_shop = $shopId
        JOIN "._DB_PREFIX_."product_lang pl ON p.id_product = pl.id_product AND pl.id_lang = $langId AND pl.id_shop = $shopId
        LEFT JOIN "._DB_PREFIX_."image_shop i ON i.id_product = p.id_product AND i.id_shop = $shopId AND i.cover = 1
        LEFT JOIN "._DB_PREFIX_."category_lang cl ON cl.id_category = ps.id_category_default AND cl.id_lang = $langId AND cl.id_shop = $shopId
        WHERE 1";
        foreach ($this->pages($select, $from, 'p.id_product', 'id_product', $limit) as $products) {
            $formatted = array_map(function ($product) use ($currency) {
                $imageUrl = null;

                if (!empty($product['id_image'])) {
                    $imageUrl = Context::getContext()->link->getImageLink(
                        Tools::str2url($product['name']),
                        $product['id_product'] . '-' . $product['id_image'],
                        'large_default'
                    );
                }

                return [
                    'remote_productId' => (string)$product['id_product'],
                    'title' => $product['name'],
                    'description' => strip_tags($product['description_short']),
                    'price' => $product['price'],
                    'quantity' => (int)$product['total_quantity'],
                    'currency' => $currency,
                    'status' => $product['active'] ? 'active' : 'draft',
                    'image' => $imageUrl,
                    'updated_at' => $product['date_upd'],
                    'created_at' => $product['date_add'],
                    'category' => $product['category'] ?? null,
                ];
            }, $products);

            yield $formatted;
        }
    }

    private function orderBatches()
    {
        $limit = 100;

        $langId = (int)Context::getContext()->language->id;

        $currencies = Currency::getCurrencies(false);
        $currencyMap = [];
        foreach ($currencies as $cur) {
            $currencyMap[$cur['id_currency']] = $cur['iso_code'];
        }

        $select = "SELECT
            o.id_order,
            o.reference,
            o.total_paid,
            o.date_add,
            o.date_upd,
            o.id_currency,
            o.current_state,
            osl.name AS order_status,
            c.email,
            c.firstname,
            c.lastname,
            a.phone";
        $from = "FROM "._DB_PREFIX_."orders o
        LEFT JOIN "._DB_PREFIX_."customer c ON c.id_customer = o.id_customer
        LEFT JOIN "._DB_PREFIX_."address a ON a.id_address = o.id_address_delivery
        LEFT JOIN "._DB_PREFIX_."order_state_lang osl
            ON osl.id_order_state = o.current_state AND osl.id_lang = $langId
        WHERE o.id_shop = ".(int) Context::getContext()->shop->id;
        foreach ($this->pages($select, $from, 'o.id_order', 'id_order', $limit) as $orders) {
            $formatted = array_map(function ($order) use ($currencyMap) {
                $products = Db::getInstance()->executeS("
                SELECT
                    od.product_name,
                    od.product_quantity,
                    od.product_price
                FROM "._DB_PREFIX_."order_detail od
                WHERE od.id_order = ".(int)$order['id_order']
                );

                if ($products === false) {
                    throw new RuntimeException('Unable to read order items.');
                }

                return [
                    'remoteId' => $order['id_order'],
                    'orderId' => $order['reference'],
                    'price' => $order['total_paid'],
                    'currency' => $currencyMap[(int)$order['id_currency']] ?? null,
                    'created_at' => $order['date_add'],
                    'updated_at' => $order['date_upd'],
                    'email' => $order['email'],
                    'firstname' => $order['firstname'],
                    'lastname' => $order['lastname'],
                    'phone' => $order['phone'],
                    'status' => self::slugifyOrderStatus($order['order_status']),
                    'products' => array_map(function ($p) {
                        return [
                            'name' => $p['product_name'],
                            'quantity' => $p['product_quantity'],
                            'price' => $p['product_price'],
                        ];
                    }, $products),
                ];
            }, $orders);

            yield $formatted;
        }
    }

    private static function slugifyOrderStatus($name)
    {
        return strtolower(trim(str_replace([' ', '-'], '_', $name)));
    }
}
