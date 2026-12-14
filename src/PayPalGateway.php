<?php
declare(strict_types=1);

namespace Shopagg\PayPal;

use App\Plugins\Contracts\PaymentGatewayInterface;
use App\Plugins\Contracts\PaymentReconcilerInterface;
use App\Plugins\DTO\PaymentRequest;
use App\Plugins\DTO\PaymentResult;
use App\Plugins\DTO\RefundRequest;
use App\Plugins\PluginContext;

final class PayPalGateway implements PaymentGatewayInterface, PaymentReconcilerInterface
{
    private ?string $cachedAccessToken = null;

    public function __construct(private PluginContext $plugin) {}

    public function id(): string
    {
        return 'paypal';
    }

    public function pay(PaymentRequest $request): PaymentResult
    {
        $orderNumber = (string)($request->metadata['order_number'] ?? $request->order->number);
        $currency = strtoupper($request->amount->currency ?: 'USD');
        $value = number_format($request->amount->minorAmount / 100, 2, '.', '');
        $cancelUrl = str_replace('/commerce/payment/return/paypal', '/commerce/payment/cancel/paypal', $request->returnUrl);

        $res = $this->api('POST', '/v2/checkout/orders', [
            'intent' => 'CAPTURE',
            'purchase_units' => [
                [
                    'reference_id' => $orderNumber,
                    'custom_id' => $orderNumber,
                    'invoice_id' => $orderNumber,
                    'amount' => [
                        'currency_code' => $currency,
                        'value' => $value,
                    ],
                ],
            ],
            'payment_source' => [
                'paypal' => [
                    'experience_context' => [
                        'return_url' => $request->returnUrl,
                        'cancel_url' => $cancelUrl,
                        'user_action' => 'PAY_NOW',
                    ],
                ],
            ],
        ], 'pp_create_' . $orderNumber);

        $paypalOrderId = (string)($res['id'] ?? '');
        $approveUrl = '';
        foreach ((array)($res['links'] ?? []) as $link) {
            if (in_array((string)($link['rel'] ?? ''), ['payer-action', 'approve'], true)) {
                $approveUrl = (string)($link['href'] ?? '');
                break;
            }
        }
        if ($paypalOrderId === '' || $approveUrl === '') {
            throw new \RuntimeException('PayPal 未返回有效的支付跳转链接');
        }

        return new PaymentResult('pending', $paypalOrderId, $approveUrl, [
            'order_number' => $orderNumber,
            'paypal_order_id' => $paypalOrderId,
        ]);
    }

    public function webhook(string $rawBody, array $headers): PaymentResult
    {
        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            throw new \InvalidArgumentException('PayPal Webhook JSON 无效');
        }

        $this->verifyWebhookSignature($event, $headers);

        $eventType = (string)($event['event_type'] ?? '');
        $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];
        $orderNumber = self::extractOrderNumber($resource);
        $txId = (string)($resource['id'] ?? '');

        if ($eventType === 'PAYMENT.CAPTURE.COMPLETED') {
            return new PaymentResult('paid', $txId !== '' ? $txId : null, null, [
                'event_type' => $eventType,
                'order_number' => $orderNumber,
                'capture_id' => $txId,
            ]);
        }

        if ($eventType === 'CHECKOUT.ORDER.APPROVED' && $txId !== '') {
            return $this->reconcile($txId, ['order_number' => $orderNumber]);
        }

        if ($eventType === 'PAYMENT.CAPTURE.REFUNDED') {
            return new PaymentResult('refunded', $txId !== '' ? $txId : null, null, [
                'event_type' => $eventType,
                'order_number' => $orderNumber,
            ]);
        }

        return new PaymentResult('ignored', $txId !== '' ? $txId : null, null, [
            'event_type' => $eventType,
            'order_number' => $orderNumber,
        ]);
    }

    public function reconcile(string $transactionId, array $context = []): PaymentResult
    {
        $orderNumber = (string)($context['order_number'] ?? '');
        $order = $this->api('GET', '/v2/checkout/orders/' . rawurlencode($transactionId));
        $status = strtoupper((string)($order['status'] ?? ''));

        if ($status === 'APPROVED') {
            $order = $this->api('POST', '/v2/checkout/orders/' . rawurlencode($transactionId) . '/capture', [], 'pp_capture_' . $transactionId);
            $status = strtoupper((string)($order['status'] ?? ''));
        }

        $captureId = self::extractCaptureId($order) ?? $transactionId;
        $resolvedOrderNumber = self::extractOrderNumber($order) ?: $orderNumber;

        return new PaymentResult(
            $status === 'COMPLETED' ? 'paid' : 'pending',
            $captureId,
            null,
            [
                'order_number' => $resolvedOrderNumber,
                'paypal_status' => $status,
                'capture_id' => $captureId,
            ]
        );
    }

    public function refund(RefundRequest $request): PaymentResult
    {
        $captureId = $request->transactionId;
        // 若传入的是 PayPal Order ID，则先解析出实际的 Capture ID
        try {
            $order = $this->api('GET', '/v2/checkout/orders/' . rawurlencode($captureId));
            $resolved = self::extractCaptureId($order);
            if ($resolved !== null) {
                $captureId = $resolved;
            }
        } catch (\Throwable) {
            // 直接按 Capture ID 继续退款
        }

        $payload = [
            'amount' => [
                'value' => number_format($request->amount->minorAmount / 100, 2, '.', ''),
                'currency_code' => strtoupper($request->amount->currency ?: 'USD'),
            ],
        ];
        if ($request->reason !== '') {
            $payload['note_to_payer'] = substr($request->reason, 0, 255);
        }

        $res = $this->api(
            'POST',
            '/v2/payments/captures/' . rawurlencode($captureId) . '/refund',
            $payload,
            'pp_refund_' . $captureId . '_' . $request->amount->minorAmount
        );

        return new PaymentResult('refunded', (string)($res['id'] ?? $captureId), null, [
            'refund_id' => (string)($res['id'] ?? ''),
            'status' => (string)($res['status'] ?? ''),
        ]);
    }

    public static function extractOrderNumber(array $resource): string
    {
        if (!empty($resource['custom_id'])) {
            return (string)$resource['custom_id'];
        }
        if (!empty($resource['invoice_id'])) {
            return (string)$resource['invoice_id'];
        }
        $units = (array)($resource['purchase_units'] ?? []);
        foreach ($units as $unit) {
            if (!empty($unit['custom_id'])) return (string)$unit['custom_id'];
            if (!empty($unit['reference_id'])) return (string)$unit['reference_id'];
            if (!empty($unit['invoice_id'])) return (string)$unit['invoice_id'];
        }
        return '';
    }

    public static function extractCaptureId(array $order): ?string
    {
        foreach ((array)($order['purchase_units'] ?? []) as $unit) {
            foreach ((array)($unit['payments']['captures'] ?? []) as $cap) {
                if (!empty($cap['id'])) {
                    return (string)$cap['id'];
                }
            }
        }
        return null;
    }

    private function verifyWebhookSignature(array $event, array $headers): void
    {
        $webhookId = trim((string)$this->plugin->settings()->get('webhook_id', ''));
        if ($webhookId === '') {
            throw new \RuntimeException('PayPal Webhook ID 未配置，拒绝未验签回调');
        }

        $lower = array_change_key_case($headers, CASE_LOWER);
        $required = [
            'paypal-auth-algo',
            'paypal-cert-url',
            'paypal-transmission-id',
            'paypal-transmission-sig',
            'paypal-transmission-time',
        ];
        foreach ($required as $key) {
            if (empty($lower[$key])) {
                throw new \InvalidArgumentException("缺少 PayPal Webhook 签名头：{$key}");
            }
        }

        $verify = $this->api('POST', '/v1/notifications/verify-webhook-signature', [
            'auth_algo' => (string)$lower['paypal-auth-algo'],
            'cert_url' => (string)$lower['paypal-cert-url'],
            'transmission_id' => (string)$lower['paypal-transmission-id'],
            'transmission_sig' => (string)$lower['paypal-transmission-sig'],
            'transmission_time' => (string)$lower['paypal-transmission-time'],
            'webhook_id' => $webhookId,
            'webhook_event' => $event,
        ]);

        if (strtoupper((string)($verify['verification_status'] ?? '')) !== 'SUCCESS') {
            throw new \InvalidArgumentException('PayPal Webhook 签名校验失败');
        }
    }

    private function apiBase(): string
    {
        return (bool)$this->plugin->settings()->get('sandbox', true)
            ? 'https://api-m.sandbox.paypal.com'
            : 'https://api-m.paypal.com';
    }

    private function accessToken(): string
    {
        if ($this->cachedAccessToken !== null) {
            return $this->cachedAccessToken;
        }
        $clientId = trim((string)$this->plugin->settings()->get('client_id', ''));
        $clientSecret = trim((string)$this->plugin->settings()->get('client_secret', ''));
        if ($clientId === '' || $clientSecret === '') {
            throw new \RuntimeException('PayPal Client ID 或 Client Secret 未配置');
        }

        $ch = curl_init($this->apiBase() . '/v1/oauth2/token');
        if ($ch === false) {
            throw new \RuntimeException('无法初始化 cURL');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_POST => true,
            CURLOPT_USERPWD => $clientId . ':' . $clientSecret,
            CURLOPT_POSTFIELDS => 'grant_type=client_credentials',
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new \RuntimeException('PayPal 获取 Access Token 失败：' . $err);
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || $code >= 400 || empty($data['access_token'])) {
            throw new \RuntimeException('PayPal 鉴权失败（HTTP ' . $code . '）');
        }

        $this->cachedAccessToken = (string)$data['access_token'];
        return $this->cachedAccessToken;
    }

    private function api(string $method, string $path, array $body = [], ?string $requestId = null): array
    {
        $ch = curl_init($this->apiBase() . $path);
        if ($ch === false) {
            throw new \RuntimeException('无法初始化 cURL');
        }

        $headers = [
            'Authorization: Bearer ' . $this->accessToken(),
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        if ($requestId !== null) {
            $headers[] = 'PayPal-Request-Id: ' . $requestId;
        }

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $body === [] ? '{}' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new \RuntimeException('PayPal API 请求失败：' . $err);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException("PayPal API 返回无效 JSON（HTTP {$code}）");
        }
        if ($code >= 400) {
            $msg = (string)($decoded['message'] ?? $decoded['error_description'] ?? "HTTP {$code}");
            throw new \RuntimeException('PayPal 错误：' . $msg);
        }
        return $decoded;
    }
}
