<?php

namespace App\Services\Gateway\cinetpay;

use Facades\App\Services\BasicService;
use Illuminate\Support\Facades\Http;

class Payment
{
    public static function prepareData($order, $gateway)
    {
        $send['view'] = 'user.payment.cinetpay';
        return json_encode($send);
    }

    public static function ipn($request, $gateway, $order = null, $trx = null, $type = null)
    {


         $id_transaction = $order->transaction;

        if (!empty($id_transaction)) {
//            try {
                $apiKey = $gateway->parameters->apiKey; //Veuillez entrer votre apiKey
                $site_id = $gateway->parameters->site_id; //Veuillez entrer votre siteId

                $response = Http::asJson()->timeout(15)->post('https://api-checkout.cinetpay.com/v2/payment/check', [
                    'apikey' => $apiKey,
                    'site_id' => $site_id,
                    'transaction_id' => $id_transaction,
                ]);
                $payment = $response->json();
                $paymentStatus = strtoupper(data_get($payment, 'data.status', ''));

                if ($response->successful()
                    && (string) data_get($payment, 'code') === '00'
                    && in_array($paymentStatus, ['ACCEPTED', 'VALIDATED', 'SUCCESS'], true)) {
                    BasicService::preparePaymentUpgradation($order);

                    $data['status'] = 'success';
                    $data['msg'] = 'Transaction was successful.';
                    $data['redirect'] = route('success');
                } else {
                    $data['status'] = 'error';
                    $data['msg'] = 'it seems some issue in server to server communication. Kindly connect with administrator';
                    $data['redirect'] = route('failed');
                }
//            } catch ( \Exception $e) {
//
//                $data['status'] = 'error';
//                $data['msg'] = 'it seems some issue in server to server communication. Kindly connect with administrator';
//                $data['redirect'] = route('failed');
//            }
        } else {
            // redirection vers la page d'accueil
            die();
        }
        return $data;
    }
}
