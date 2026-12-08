<?php

class SenderAdminSettings
{
    public function apply($module, array $input)
    {
        $action = $this->value($input, 'senderAction');
        $toggles = [
            'saveALlowNewSignups' => 'SPM_ALLOW_TRACK_NEW_SIGNUPS',
            'saveAllowCartTracking' => 'SPM_ALLOW_TRACK_CARTS',
            'saveAllowForms' => 'SPM_ALLOW_FORMS',
        ];
        if (isset($toggles[$action])) {
            $key = $toggles[$action];
            $value = $this->value($input, 'enabled');
            if ($value !== '0' && $value !== '1') {
                throw new InvalidArgumentException();
            }
            $enabled = $value === '1';
            $this->save($key, $enabled);
            if ($action === 'saveAllowForms') {
                $module->resetSenderFormCache();
            }
            return $enabled;
        }

        $fields = [
            'genderField' => 'GENDER',
            'birthdayField' => 'BIRTHDAY',
            'languageField' => 'LANGUAGE',
            'countryField' => 'COUNTRY',
            'savePartnerOffers' => 'PARTNER_OFFERS_ID',
        ];
        if (isset($fields[$action])) {
            return $this->save('SPM_CUSTOMER_FIELD_' . $fields[$action], $this->value($input, 'field_id'));
        }

        switch ($action) {
            case 'saveCustomerListId':
            case 'saveGuestListId':
                $prefix = $action === 'saveGuestListId' ? 'SPM_GUEST_LIST_' : 'SPM_CUSTOMERS_LIST_';
                $id = $this->value($input, 'list_id');
                $name = isset($input['list_name']) ? $this->value($input, 'list_name') : '';
                return $this->save($prefix . 'ID', $id)
                    && $this->save($prefix . 'NAME', $name);
            case 'saveFormId':
                $id = $this->value($input, 'form_id');
                if ($id === '') {
                    throw new InvalidArgumentException();
                }
                $this->save('SPM_FORM_ID', $id);
                $module->resetSenderFormCache();
                return true;
            case 'addData':
            case 'removeData':
            case 'getIfEnabled':
                $field = $this->value($input, 'option_name');
                if (!in_array($field, ['FIRSTNAME', 'LASTNAME'], true)) {
                    throw new InvalidArgumentException();
                }
                $key = 'SPM_CUSTOMER_FIELD_' . $field;
                if ($action === 'getIfEnabled') {
                    return (bool) Configuration::get($key);
                }
                return $this->save($key, $action === 'addData');
            case 'exportList':
                return $this->save('SPM_SENDERAPP_SYNC_LIST_ID', $this->value($input, 'list_id'));
            case 'syncList':
                return $module->exportDataToSender();
        }

        throw new InvalidArgumentException();
    }

    private function save($key, $value)
    {
        if (!Configuration::updateValue($key, $value)) {
            throw new RuntimeException('Could not save setting.');
        }
        return true;
    }

    private function value(array $input, $key)
    {
        if (!isset($input[$key]) || !is_string($input[$key])) {
            throw new InvalidArgumentException();
        }
        return $input[$key];
    }
}
