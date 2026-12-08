<?php
/**
 * 2010-2021 Sender.net
 *
 * Sender.net Api Client
 *
 * @author Sender.net <info@sender.net>
 * @copyright 2010-2021 Sender.net
 */

class SenderExport extends SenderApiClient
{
    public function export(array $shopData)
    {
        $storeId = Configuration::get('SPM_SENDERAPP_STORE_ID');
        $endPoint = "stores/".$storeId."/import_shop_data";

        $formedData = json_encode($shopData);
        if ($formedData === false) {
            return ['success' => false, 'message' => 'Could not encode the export batch.', 'may_have_arrived' => false];
        }

        #Init curl
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Authorization: ' . $this->prefixAuth . Configuration::get('SPM_API_KEY'),
            'Accept: Application/json',
            'Content-type: Application/json'
        ));

        curl_setopt($ch, CURLOPT_URL, $this->senderBaseUrl . $endPoint);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $formedData);

        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        $server_output = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $timedOut = curl_errno($ch) === CURLE_OPERATION_TIMEDOUT;
        curl_close($ch);

        if ($timedOut) {
            return ['success' => false, 'message' => 'Sender did not confirm the batch before the request timed out.', 'may_have_arrived' => true];
        }
        $response = $status === 200 && is_string($server_output) ? json_decode($server_output, true) : null;
        if (!isset($response['success']) || $response['success'] !== true) {
            return ['success' => false, 'message' => 'Sender did not confirm the export batch.', 'may_have_arrived' => !($status >= 400 && $status < 500)];
        }
        return $response;
    }

}
