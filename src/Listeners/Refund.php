<?php

namespace Webkul\ParamPOS\Listeners;

use Illuminate\Support\Facades\Http;
use Webkul\ParamPOS\Payment\ParamPOS;

class Refund
{
    /**
     * Create a new listener instance.
     *
     * @return void
     */
    public function __construct(
        protected ParamPOS $paramPOS
    ) {
        //
    }

    /**
     * After refund is created.
     */
    public function afterCreated(\Webkul\Sales\Contracts\Refund $refund): void
    {
        $this->refundOrder($refund);
    }

    /**
     * Process refund via ParamPOS SOAP API.
     */
    public function refundOrder(\Webkul\Sales\Contracts\Refund $refund): void
    {
        $order = $refund->order;

        if (! $order || $order->payment?->method !== 'parampos') {
            return;
        }

        if ($refund->total_qty <= 0) {
            return;
        }

        $orderId = $order->payment->additional;

        if (is_array($orderId)) {
            $orderId = $orderId['order_id'] ?? null;
        }

        if (empty($orderId)) {
            logger()->warning('ParamPOS refund skipped: missing Siparis_ID', ['order_id' => $order->id]);

            return;
        }

        $terminalId = htmlspecialchars((string) $this->paramPOS->getClientCode(), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $username = htmlspecialchars((string) $this->paramPOS->getClientUsername(), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $password = htmlspecialchars((string) $this->paramPOS->getClientPassword(), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $guid = htmlspecialchars((string) $this->paramPOS->getGuid(), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $safeOrderId = htmlspecialchars((string) $orderId, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $amount = number_format((float) $refund->grand_total, 2, '.', '');

        $xml = <<<XML
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
               xmlns:xsd="http://www.w3.org/2001/XMLSchema"
               xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <TP_Islem_Iptal_Iade_Kismi2 xmlns="https://turkpos.com.tr/">
      <G>
        <CLIENT_CODE>{$terminalId}</CLIENT_CODE>
        <CLIENT_USERNAME>{$username}</CLIENT_USERNAME>
        <CLIENT_PASSWORD>{$password}</CLIENT_PASSWORD>
      </G>
      <GUID>{$guid}</GUID>
      <Durum>IADE</Durum>
      <Siparis_ID>{$safeOrderId}</Siparis_ID>
      <Tutar>{$amount}</Tutar>
    </TP_Islem_Iptal_Iade_Kismi2>
  </soap:Body>
</soap:Envelope>
XML;

        try {
            $httpResponse = Http::timeout(30)
                ->withHeaders([
                    'SOAPAction' => 'https://turkpos.com.tr/TP_Islem_Iptal_Iade_Kismi2',
                ])
                ->withBody($xml, 'text/xml; charset=utf-8')
                ->post($this->paramPOS->getPaymentUrl().'?op=TP_Islem_Iptal_Iade_Kismi2');

            if ($httpResponse->failed()) {
                logger()->error('ParamPOS refund HTTP error', [
                    'order_id' => $order->id,
                    'status'   => $httpResponse->status(),
                ]);

                return;
            }

            $previousLibxml = libxml_use_internal_errors(true);
            $xmlResponse = simplexml_load_string($httpResponse->body());
            libxml_clear_errors();
            libxml_use_internal_errors($previousLibxml);

            if ($xmlResponse === false) {
                logger()->error('ParamPOS refund invalid XML response', ['order_id' => $order->id]);

                return;
            }

            $xmlResponse->registerXPathNamespace('ns', 'https://turkpos.com.tr/');
            $sonuc = $xmlResponse->xpath('//ns:TP_Islem_Iptal_Iade_Kismi2Result/ns:Sonuc');

            if (! isset($sonuc[0]) || (int) (string) $sonuc[0] <= 0) {
                $sonucStr = $xmlResponse->xpath('//ns:TP_Islem_Iptal_Iade_Kismi2Result/ns:Sonuc_Str');
                logger()->error('ParamPOS refund rejected', [
                    'order_id' => $order->id,
                    'sonuc'    => isset($sonuc[0]) ? (string) $sonuc[0] : null,
                    'message'  => isset($sonucStr[0]) ? (string) $sonucStr[0] : null,
                ]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
