<?php

namespace Webkul\ParamPOS\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Webkul\Checkout\Facades\Cart;
use Webkul\Checkout\Models\Cart as CartModel;
use Webkul\Customer\Models\Customer;
use Webkul\ParamPOS\Payment\ParamPOS;
use Webkul\Sales\Models\OrderPayment;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\Sales\Repositories\OrderRepository;
use Webkul\Sales\Transformers\OrderResource;

class PaymentController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(
        protected OrderRepository $orderRepository,
        protected InvoiceRepository $invoiceRepository,
        protected ParamPOS $paramPOS
    ) {
        //
    }

    /**
     * Redirects to the ParamPOS server.
     */
    public function redirect(): View|RedirectResponse
    {
        $cart = Cart::getCart();

        if (! $cart || $cart->items->isEmpty()) {
            return redirect()->route('shop.checkout.cart.index')
                ->with('error', 'Your shopping cart is empty.');
        }

        $user = $cart->customer_id ? Customer::find($cart->customer_id) : null;

        $terminalId = $this->xmlEscape((string) $this->paramPOS->getClientCode());
        $username = $this->xmlEscape((string) $this->paramPOS->getClientUsername());
        $password = $this->xmlEscape((string) $this->paramPOS->getClientPassword());
        $guid = $this->xmlEscape((string) $this->paramPOS->getGuid());
        $gsm = $this->xmlEscape((string) ($user?->phone ?: ($cart->billing_address->phone ?? '')));
        $amount = number_format((float) $cart->grand_total, 2, ',', '');
        $orderId = 'PRM'.date('YmdHis').random_int(1000, 9999);
        $transactionId = (string) Str::uuid();
        $callbackUrl = $this->xmlEscape(route('parampos.callback'));
        $maxInstallment = 0;

        $xml = <<<XML
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
               xmlns:xsd="http://www.w3.org/2001/XMLSchema"
               xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
    <soap:Body>
        <TP_Modal_Payment xmlns="https://turkpos.com.tr/">
            <d>
                <Code>{$terminalId}</Code>
                <User>{$username}</User>
                <Pass>{$password}</Pass>
                <GUID>{$guid}</GUID>
                <GSM>{$gsm}</GSM>
                <Amount>{$amount}</Amount>
                <Order_ID>{$orderId}</Order_ID>
                <TransactionId>{$transactionId}</TransactionId>
                <Callback_URL>{$callbackUrl}</Callback_URL>
                <MaxInstallment>{$maxInstallment}</MaxInstallment>
            </d>
        </TP_Modal_Payment>
    </soap:Body>
</soap:Envelope>
XML;

        try {
            $httpResponse = Http::timeout(30)
                ->withHeaders([
                    'SOAPAction' => 'https://turkpos.com.tr/TP_Modal_Payment',
                ])
                ->withBody($xml, 'text/xml; charset=utf-8')
                ->post($this->paramPOS->getPaymentUrl().'?op=TP_Modal_Payment');
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('shop.checkout.cart.index')
                ->with('error', 'Unable to connect to ParamPOS.');
        }

        if ($httpResponse->failed()) {
            logger()->error('ParamPOS TP_Modal_Payment HTTP error', [
                'status' => $httpResponse->status(),
            ]);

            return redirect()->route('shop.checkout.cart.index')
                ->with('error', 'ParamPOS payment initialization failed.');
        }

        $previousLibxml = libxml_use_internal_errors(true);
        $response = simplexml_load_string($httpResponse->body());
        libxml_clear_errors();
        libxml_use_internal_errors($previousLibxml);

        if ($response === false) {
            logger()->error('ParamPOS invalid XML response');

            return redirect()->route('shop.checkout.cart.index')
                ->with('error', 'Invalid response received from ParamPOS.');
        }

        $response->registerXPathNamespace('ns1', 'https://turkpos.com.tr/');
        $urlElement = $response->xpath('//ns1:TP_Modal_PaymentResponse/ns1:TP_Modal_PaymentResult/ns1:URL');

        if (! empty($urlElement[0])) {
            $iframeUrl = (string) $urlElement[0];

            $pending = [
                'order_id' => $orderId,
                'cart_id'  => $cart->id,
                'amount'   => (float) $cart->grand_total,
            ];

            Cache::put("parampos_pending_{$orderId}", $pending, now()->addHours(2));
            session(['parampos_order_id' => $orderId]);

            return view('parampos::iframe', compact('iframeUrl'));
        }

        $fault = $response->xpath('//soap:Fault/faultstring');
        $error = (string) ($fault[0] ?? 'Unknown error');
        logger()->error('ParamPOS iframe URL missing', ['error' => $error]);

        return redirect()->route('shop.checkout.cart.index')
            ->with('error', 'ParamPOS payment initialization failed.');
    }

    /**
     * Handle callback from ParamPOS and verify transaction server-to-server.
     */
    public function callback(Request $request): RedirectResponse
    {
        $status = (string) $request->input('TURKPOS_RETVAL_Sonuc', '');
        $paymentOrderId = (string) $request->input('TURKPOS_RETVAL_Siparis_ID', '');

        if ($status !== '1' || $paymentOrderId === '') {
            return redirect()->route('parampos.cancel');
        }

        $pending = Cache::get("parampos_pending_{$paymentOrderId}");

        if (! is_array($pending) || empty($pending['cart_id'])) {
            logger()->warning('ParamPOS callback received for unknown order_id', [
                'payment_order_id' => $paymentOrderId,
            ]);

            return redirect()->route('parampos.cancel');
        }

        if (! $this->verifyTransactionStatus($paymentOrderId)) {
            logger()->warning('ParamPOS server-side TP_Islem_Sorgulama4 verification failed', [
                'payment_order_id' => $paymentOrderId,
            ]);

            return redirect()->route('parampos.cancel');
        }

        $verifyToken = Str::uuid()->toString();

        Cache::put("parampos_verified_{$verifyToken}", [
            'payment_order_id' => $paymentOrderId,
            'cart_id'          => $pending['cart_id'],
        ], now()->addMinutes(30));

        Cache::forget("parampos_pending_{$paymentOrderId}");

        return redirect()->route('parampos.success', ['token' => $verifyToken]);
    }

    /**
     * Place an order and redirect to the success page.
     *
     * @throws \Exception
     */
    public function success(Request $request): RedirectResponse
    {
        $verifyToken = (string) $request->query('token', '');

        if ($verifyToken === '') {
            return redirect()->route('shop.checkout.cart.index')
                ->with('error', 'Invalid ParamPOS verification token.');
        }

        $lock = Cache::lock("parampos_complete_{$verifyToken}", 30);

        if (! $lock->get()) {
            return redirect()->route('shop.checkout.cart.index');
        }

        try {
            $verified = Cache::get("parampos_verified_{$verifyToken}");

            if (! is_array($verified) || empty($verified['cart_id']) || empty($verified['payment_order_id'])) {
                return redirect()->route('shop.checkout.cart.index')
                    ->with('error', 'Payment verification expired or invalid.');
            }

            $paymentOrderId = (string) $verified['payment_order_id'];
            $completedOrderId = Cache::get("parampos_completed_{$paymentOrderId}");

            if ($completedOrderId) {
                session()->flash('order_id', $completedOrderId);

                return redirect()->route('shop.checkout.onepage.success');
            }

            $cart = CartModel::with([
                'items', 'items.children', 'items.product',
                'billing_address', 'shipping_address',
                'shipping_rates', 'payment', 'channel', 'customer',
            ])->find($verified['cart_id']);

            if (! $cart) {
                return redirect()->route('shop.checkout.cart.index');
            }

            $data = (new OrderResource($cart))->jsonSerialize();

            $order = $this->orderRepository->create($data);

            $this->savePaymentOrderId($order['id'], $paymentOrderId);

            if ($order->canInvoice()) {
                $this->invoiceRepository->create($this->prepareInvoiceData($order));
            }

            $cart->update(['is_active' => false]);
            Cart::deActivateCart();

            Cache::put("parampos_completed_{$paymentOrderId}", $order->id, now()->addHours(2));
            Cache::forget("parampos_verified_{$verifyToken}");
            session()->forget(['parampos_order_id', 'payment_order_id']);

            session()->flash('order_id', $order->id);

            return redirect()->route('shop.checkout.onepage.success');
        } finally {
            $lock->release();
        }
    }

    /**
     * Redirect to the cart page with error message.
     */
    public function failure(): RedirectResponse
    {
        session()->forget(['parampos_order_id', 'payment_order_id']);
        session()->flash('error', 'Param payment was either cancelled or the transaction failed.');

        return redirect()->route('shop.checkout.cart.index');
    }

    /**
     * Verify transaction status server-to-server via ParamPOS TP_Islem_Sorgulama4 SOAP API.
     */
    protected function verifyTransactionStatus(string $orderId): bool
    {
        $terminalId = $this->xmlEscape((string) $this->paramPOS->getClientCode());
        $username = $this->xmlEscape((string) $this->paramPOS->getClientUsername());
        $password = $this->xmlEscape((string) $this->paramPOS->getClientPassword());
        $guid = $this->xmlEscape((string) $this->paramPOS->getGuid());
        $safeOrderId = $this->xmlEscape($orderId);

        $xml = <<<XML
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
               xmlns:xsd="http://www.w3.org/2001/XMLSchema"
               xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
    <soap:Body>
        <TP_Islem_Sorgulama4 xmlns="https://turkpos.com.tr/">
            <G>
                <CLIENT_CODE>{$terminalId}</CLIENT_CODE>
                <CLIENT_USERNAME>{$username}</CLIENT_USERNAME>
                <CLIENT_PASSWORD>{$password}</CLIENT_PASSWORD>
            </G>
            <GUID>{$guid}</GUID>
            <Siparis_ID>{$safeOrderId}</Siparis_ID>
        </TP_Islem_Sorgulama4>
    </soap:Body>
</soap:Envelope>
XML;

        try {
            $httpResponse = Http::timeout(20)
                ->withHeaders([
                    'SOAPAction' => 'https://turkpos.com.tr/TP_Islem_Sorgulama4',
                ])
                ->withBody($xml, 'text/xml; charset=utf-8')
                ->post($this->paramPOS->getPaymentUrl().'?op=TP_Islem_Sorgulama4');
        } catch (\Throwable $e) {
            report($e);

            return false;
        }

        if ($httpResponse->failed()) {
            return false;
        }

        $previousLibxml = libxml_use_internal_errors(true);
        $response = simplexml_load_string($httpResponse->body());
        libxml_clear_errors();
        libxml_use_internal_errors($previousLibxml);

        if ($response === false) {
            return false;
        }

        $response->registerXPathNamespace('ns1', 'https://turkpos.com.tr/');
        $sonuc = $response->xpath('//ns1:TP_Islem_Sorgulama4Result/ns1:Sonuc');
        $odemeSonuc = $response->xpath('//ns1:TP_Islem_Sorgulama4Result/ns1:DT_Bilgi/ns1:Odeme_Sonuc');

        $sonucVal = isset($sonuc[0]) ? (int) (string) $sonuc[0] : 0;
        $odemeVal = isset($odemeSonuc[0]) ? (int) (string) $odemeSonuc[0] : 0;

        return $sonucVal > 0 && $odemeVal === 1;
    }

    /**
     * Escape a string safely for XML content.
     */
    protected function xmlEscape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * Prepares order's invoice data for creation.
     */
    protected function prepareInvoiceData($order): array
    {
        $invoiceData = [
            'order_id' => $order->id,
            'invoice'  => ['items' => []],
        ];

        foreach ($order->items as $item) {
            $invoiceData['invoice']['items'][$item->id] = $item->qty_to_invoice;
        }

        return $invoiceData;
    }

    /**
     * Saves the payment transaction ID to the database.
     */
    protected function savePaymentOrderId(int $orderId, string $paymentOrderId): void
    {
        OrderPayment::where('order_id', $orderId)->update([
            'additional' => json_encode(['order_id' => $paymentOrderId]),
        ]);
    }
}
