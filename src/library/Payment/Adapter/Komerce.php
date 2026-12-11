<?php

declare(strict_types=1);
/**
 * Komerce (RajaOngkir Payment API) gateway for FOSSBilling.
 * SPDX-License-Identifier: Apache-2.0.
 */

use Box\Mod\Client\Entity\Client;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\Entity\Transaction;

class Payment_Adapter_Komerce implements FOSSBilling\InjectionAwareInterface, FOSSBilling\Payment\JsonWebhookAuthenticatorInterface
{
    private const SANDBOX_URL = 'https://api-sandbox.collaborator.komerce.id/user';
    private const LIVE_URL = 'https://api.collaborator.komerce.id/user';
    private const SANDBOX_PAY_URL = 'https://pay-sandbox.komerce.id/';
    private const LIVE_PAY_URL = 'https://pay.komerce.id/';
    private const MIN_AMOUNT = 10000;

    /**
     * Minimum received amount / invoice total accepted for QRIS. The customer pays
     * invoice + fee, but the gateway may deduct a percentage, so the merchant can
     * receive slightly less than the invoice.
     *
     * For Virtual Account, Komerce also deducts a percentage fee from the merchant payout
     * (merchant_receives < amount). We validate against the gross amount paid by the customer
     * (amount) to confirm the invoice was fully covered, not against merchant_receives.
     */
    private const QRIS_MIN_RECEIVED_RATIO = 0.999;
    private const QRISLY_PREFIX = 'QRISLY-';
    private const GOPAY_PREFIX = 'GOPAY-';
    private const GOPAY_DEFAULT_URL = 'http://localhost:3000';

    protected ?Pimple\Container $di = null;

    public function __construct(private $config)
    {
        if ($this->apiKey() === '') {
            throw new Payment_Exception('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'Komerce', ':missing' => 'API key'], 4001);
        }
    }

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public static function requiresManualApproval(): bool
    {
        return false;
    }

    public static function getConfig(): array
    {
        return [
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => 'Pembayaran QRIS dan Virtual Account melalui Komerce (RajaOngkir Payment API). Hanya mata uang IDR.',
            'logo' => [
                'logo' => 'komerce.png',
                'height' => '50px',
                'width' => '50px',
            ],
            'form' => [
                'api_key' => ['password', [
                    'label' => 'API key (production)',
                    'required' => false,
                ]],
                'test_api_key' => ['password', [
                    'label' => 'API key (sandbox)',
                    'required' => false,
                ]],
                'default_phone' => ['text', [
                    'label' => 'Nomor telepon cadangan bila klien belum mengisi telepon (contoh 081234567890)',
                    'required' => false,
                ]],
                'gopay_url' => ['text', [
                    'label' => 'URL gateway QRIS GoPay (contoh http://172.18.0.1:3000)',
                    'required' => false,
                ]],
                'gopay_api_key' => ['password', [
                    'label' => 'API key gateway QRIS GoPay',
                    'required' => false,
                ]],
                'expiry_duration' => ['text', [
                    'label' => 'Masa berlaku pembayaran VA dalam detik (minimal 3600)',
                    'required' => false,
                ]],
            ],
        ];
    }

    private function testMode(): bool
    {
        return !empty($this->config['test_mode']);
    }

    private function apiKey(): string
    {
        $key = $this->testMode() ? ($this->config['test_api_key'] ?? '') : ($this->config['api_key'] ?? '');

        return is_string($key) ? trim($key) : '';
    }

    /**
     * Secret sent as callback_api_key when creating a payment; derived so that no extra setting is needed.
     */
    private function callbackKey(): string
    {
        return hash_hmac('sha256', 'komerce-callback', $this->apiKey());
    }

    private function gopayRequest(string $path, array $query = []): array
    {
        $base = rtrim(trim((string) ($this->config['gopay_url'] ?? '')) ?: self::GOPAY_DEFAULT_URL, '/');
        $url = $base . $path . ($query === [] ? '' : '?' . http_build_query($query));
        $headers = ['Accept: application/json'];
        $key = trim((string) ($this->config['gopay_api_key'] ?? ''));
        if ($key !== '') {
            $headers[] = 'X-Api-Key: ' . $key;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        [$body, $code] = $this->curlWithRateLimitRetry($ch);

        $json = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($json) || $code < 200 || $code >= 300) {
            $this->di['logger']->error('GoPay gateway error on ' . $path . ' HTTP ' . $code . ': ' . substr((string) $body, 0, 500));

            throw new Payment_Exception('GoPay gateway request failed', [], 7031);
        }

        return $json;
    }

    /**
     * Execute a curl request, retrying on HTTP 429 (rate limit) with a short
     * backoff. Komerce asks clients to "retry in N seconds"; IPN bursts can
     * otherwise fail settlement permanently.
     */
    private function curlWithRateLimitRetry(\CurlHandle $ch): array
    {
        $body = false;
        $code = 0;
        for ($attempt = 0; $attempt < 4; $attempt++) {
            if ($attempt > 0) {
                // Honor the gateway hint when present, capped to keep IPN fast.
                $wait = min(8, 2 * $attempt);
                if (is_string($body) && preg_match('/retry in (\d+) seconds/i', $body, $m)) {
                    $wait = min(10, max($wait, (int) $m[1]));
                }
                sleep($wait);
            }
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($code !== 429) {
                break;
            }
        }
        curl_close($ch);

        return [$body, $code];
    }

    private function request(string $method, string $path, ?array $payload = null): array
    {
        $base = $this->testMode() ? self::SANDBOX_URL : self::LIVE_URL;
        $ch = curl_init($base . $path);
        $headers = ['x-api-key: ' . $this->apiKey(), 'Accept: application/json'];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CUSTOMREQUEST => $method,
        ];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        [$body, $code] = $this->curlWithRateLimitRetry($ch);

        $json = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($json) || $code < 200 || $code >= 300) {
            $this->di['logger']->error('Komerce API error on ' . $path . ' HTTP ' . $code . ': ' . substr((string) $body, 0, 500));

            throw new Payment_Exception('Komerce API request failed', [], 7030);
        }

        return $json;
    }

    private function getKomerceGateway(): PayGateway
    {
        $gateway = $this->di['em']->getRepository(PayGateway::class)->findOneBy(['gateway' => 'Komerce']);
        if (!$gateway instanceof PayGateway) {
            throw new Payment_Exception('Komerce gateway is not installed', [], 7031);
        }

        return $gateway;
    }

    public function getHtml(FOSSBilling\Api\Proxy $api_admin, int $invoice_id, bool $subscription): string
    {
        $invoice = $this->di['em']->getRepository(Invoice::class)->find($invoice_id);
        if (!$invoice instanceof Invoice) {
            throw new FOSSBilling\Exception('Invoice not found');
        }
        if ($invoice->getStatus() === Invoice::STATUS_PAID) {
            return '<p>Invoice ini sudah dibayar.</p>';
        }

        $invoiceService = $this->di['mod_service']('Invoice');
        $total = (int) round((float) $invoiceService->getTotalWithTax($invoice));
        if ($total < self::MIN_AMOUNT) {
            return '<p>Nominal minimal pembayaran Komerce adalah Rp ' . number_format(self::MIN_AMOUNT, 0, ',', '.') . '.</p>';
        }

        $gateway = $this->getKomerceGateway();
        $clientRepo = $this->di['em']->getRepository(Client::class);
        $client = $clientRepo->find($invoice->getClientId());

        $name = trim($invoice->getBuyerFirstName() . ' ' . $invoice->getBuyerLastName());
        $email = $invoice->getBuyerEmail() ?: ($client?->getEmail() ?? '');
        $phone = $invoice->getBuyerPhone() ?: ($client?->getPhone() ?? '') ?: ($this->config['default_phone'] ?? '');
        $phone = preg_replace('/[^0-9+]/', '', (string) $phone);

        $methods = $this->request('GET', '/api/v1/user/methods');
        $channels = [];
        foreach ((array) ($methods['data'] ?? []) as $m) {
            if (is_array($m) && isset($m['channel_code'], $m['payment_type'])) {
                $channels[] = $m;
            }
        }

        $selected = $_GET['komerce_method'] ?? '';
        if ($selected === '') {
            return $this->renderMethodPicker($invoice, $channels);
        }

        $payload = [
            'order_id' => 'INV' . $invoice->getId() . '-' . time(),
            'payment_type' => $selected === 'qris' ? 'qris' : 'bank_transfer',
            'amount' => $total,
            'customer' => [
                'name' => $name !== '' ? $name : 'Pelanggan',
                'email' => $email,
                'phone' => $phone,
            ],
            'items' => [[
                'name' => 'Invoice #' . $invoice->getId(),
                'quantity' => 1,
                'price' => $total,
            ]],
            'callback_url' => SYSTEM_URL . 'ipn.php?' . http_build_query(['gateway_id' => $gateway->getId(), 'invoice_id' => $invoice->getId()]),
            'callback_api_key' => $this->callbackKey(),
        ];
        if ($selected !== 'qris') {
            $payload['channel_code'] = $selected;
            $payload['expiry_duration'] = max(3600, (int) ($this->config['expiry_duration'] ?? 86400));
        }

        $res = $this->request('POST', '/api/v1/user/payment/create', $payload);
        $data = $res['data'] ?? [];
        $paymentUrl = $data['payment_url'] ?? '';
        if (!is_string($paymentUrl) || !preg_match('#^https://#', $paymentUrl)) {
            $token = $data['payment_id'] ?? '';
            $paymentUrl = ($this->testMode() ? self::SANDBOX_PAY_URL : self::LIVE_PAY_URL) . rawurlencode((string) $token);
        }
        $safe = htmlspecialchars($paymentUrl, ENT_QUOTES);

        return '<p>Mengalihkan ke halaman pembayaran...</p><p><a href="' . $safe . '">Klik di sini bila tidak dialihkan</a></p>'
            . '<script>window.location.href=' . json_encode($paymentUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>';
    }

    private function renderMethodPicker(Invoice $invoice, array $channels): string
    {
        $html = '<form method="get"><p>Pilih metode pembayaran:</p>';
        foreach ($channels as $m) {
            $code = $m['payment_type'] === 'qris' ? 'qris' : (string) $m['channel_code'];
            $label = (string) ($m['name'] ?? $m['channel_name'] ?? strtoupper($code));
            $html .= '<p><button type="submit" name="komerce_method" value="' . htmlspecialchars($code, ENT_QUOTES) . '">'
                . htmlspecialchars($label, ENT_QUOTES) . '</button></p>';
        }

        return $html . '</form>';
    }

    /**
     * The signature is HMAC-SHA256 of the exact raw body, delivered in the X-Callback-Api-Key header.
     */
    public function authenticateJsonWebhook(array $data): void
    {
        $raw = $data['http_raw_post_data'] ?? '';
        $sig = $data['server']['HTTP_X_CALLBACK_API_KEY'] ?? '';
        if (!is_string($raw) || $raw === '' || !is_string($sig) || $sig === '') {
            throw new FOSSBilling\InformationException('Missing Komerce signature');
        }
        $valid = false;
        foreach ([$this->apiKey(), $this->callbackKey()] as $secret) {
            if (hash_equals(hash_hmac('sha256', $raw, $secret), strtolower($sig))) {
                $valid = true;
            }
        }
        if (!$valid) {
            throw new FOSSBilling\InformationException('Invalid Komerce signature');
        }
    }

    public function processTransaction(FOSSBilling\Api\Proxy $api_admin, int $id, array $data, int $gateway_id): void
    {
        $tx = $this->di['em']->getRepository(Transaction::class)->find($id);
        if (!$tx instanceof Transaction) {
            throw new FOSSBilling\Exception('Transaction not found');
        }

        $payload = json_decode((string) ($data['http_raw_post_data'] ?? ''), true);
        if (!is_array($payload)) {
            throw new Payment_Exception('Komerce callback data is missing.', [], 7032);
        }
        $paymentId = (string) ($payload['payment_id'] ?? $payload['data']['payment_id'] ?? '');
        if ($paymentId === '') {
            throw new Payment_Exception('Komerce payment_id is missing.', [], 7033);
        }

        // Idempotency: Komerce dapat mengirim callback berulang untuk
        // payment_id yang sama. payment_id hanya ada di body JSON (bukan
        // field txn_id), jadi dedupe generik ServiceTransaction tidak
        // menangkapnya — tanpa cek ini, callback ke-2 membuat Transaction
        // baru yang terlihat sebagai "invoice sudah lunas" dan memicu
        // refund/credit dobel ke saldo client.
        $duplicateTx = $this->di['em']->getRepository(Transaction::class)->findOneBy([
            'txnId' => $paymentId,
            'gateway' => $this->di['em']->getReference(PayGateway::class, $gateway_id),
        ]);
        if ($duplicateTx instanceof Transaction
            && $duplicateTx->getId() !== $tx->getId()
            && $duplicateTx->getStatus() === Transaction::STATUS_PROCESSED) {
            $tx->setTxnId($paymentId);
            $tx->setTxnStatus('PAID');
            $tx->setCurrency('IDR');
            $tx->setAmount('0');
            $tx->setType(Payment_Transaction::TXTYPE_PAYMENT);
            $tx->setStatus(Transaction::STATUS_PROCESSED);
            $tx->setNote(sprintf('Komerce %s: duplicate callback — transaction #%d already processed', $paymentId, $duplicateTx->getId()));
            $tx->setUpdatedAt(new DateTime());
            $this->di['em']->flush();

            return;
        }

        $invoice = $tx->getInvoice();
        if (!$invoice instanceof Invoice && !empty($data['get']['invoice_id'])) {
            $invoice = $this->di['em']->getRepository(Invoice::class)->find((int) $data['get']['invoice_id']);
            if ($invoice instanceof Invoice) {
                $tx->setInvoice($invoice);
            }
        }
        if (!$invoice instanceof Invoice) {
            throw new FOSSBilling\InformationException('Invoice not found');
        }

        // Never trust the callback body for settlement; confirm with the gateway directly.
        if (str_starts_with($paymentId, self::GOPAY_PREFIX)) {
            $qrisId = substr($paymentId, strlen(self::GOPAY_PREFIX));
            $info = $this->gopayRequest('/check-payment', ['qris_id' => $qrisId]);
            $status = match (strtoupper((string) ($info['status'] ?? ''))) {
                'PAID' => 'PAID',
                'PENDING' => 'PENDING',
                default => 'EXPIRED',
            };
            $gross = (float) ($info['total_amount'] ?? $info['amount'] ?? 0);
            $received = $gross;
            $isQris = true;
        } elseif (str_starts_with($paymentId, self::QRISLY_PREFIX)) {
            $res = $this->request('GET', '/api/v1/qrisly/payment-status/' . rawurlencode(substr($paymentId, strlen(self::QRISLY_PREFIX))));
            $info = $res['data'] ?? [];
            $status = match (strtolower((string) ($info['payment_status'] ?? ''))) {
                'paid' => 'PAID',
                'unpaid', 'pending' => 'PENDING',
                default => strtoupper((string) ($info['payment_status'] ?? '')),
            };
            // QRISLY reports only the amount paid by the customer (including its unique suffix).
            $gross = (float) ($info['amount'] ?? 0);
            $received = $gross;
            $isQris = true;
        } else {
            $res = $this->request('GET', '/api/v1/user/payment/status/' . rawurlencode($paymentId));
            $info = $res['data'] ?? [];
            $status = strtoupper((string) ($info['status'] ?? ''));
            // amount    = what the customer paid (invoice total + flat VA fee).
            // merchant_receives = what the merchant receives after the flat fee is deducted.
            // For this deployment the VA fee is a fixed surcharge passed to the customer,
            // so merchant_receives equals the invoice total exactly.
            // Validate and credit using merchant_receives; fall back to gross only if absent.
            $gross = (float) ($info['amount'] ?? 0);
            $received = is_numeric($info['merchant_receives'] ?? null) ? (float) $info['merchant_receives'] : $gross;
            $isQris = strtolower((string) ($info['payment_type'] ?? '')) === 'qris';
        }

        $tx->setTxnId($paymentId);
        $tx->setTxnStatus($status);
        $tx->setCurrency('IDR');
        $tx->setAmount((string) $received);
        $tx->setType(Payment_Transaction::TXTYPE_PAYMENT);

        if ($status !== 'PAID') {
            $tx->setStatus($status === 'PENDING' ? Transaction::STATUS_RECEIVED : Transaction::STATUS_PROCESSED);
            $tx->setUpdatedAt(new DateTime());
            $this->di['em']->flush();

            return;
        }

        $fresh = $this->di['em']->getRepository(Invoice::class)->find($invoice->getId());
        if ($fresh instanceof Invoice && $fresh->getStatus() === Invoice::STATUS_PAID) {
            // Invoice sudah lunas (mis. ter-cover saldo via auto-pay credits,
            // atau dibayar admin) — dana gateway ini adalah kelebihan bayar.
            // Kembalikan ke dompet client sebesar nominal invoice (dibatasi
            // nominal yang diterima gateway) agar tidak hangus.
            $invoiceService = $this->di['mod_service']('Invoice');
            $refundAmount = min(
                (float) $invoiceService->getTotalWithTax($fresh),
                max($received, 0.0)
            );
            if ($refundAmount > 0) {
                $client = $this->di['em']->getRepository(Client::class)->find($invoice->getClientId());
                if ($client !== null) {
                    $this->di['mod_service']('Client')->addFunds($client, $refundAmount, 'Komerce refund ' . $paymentId, [
                        'amount' => $refundAmount,
                        'description' => 'Komerce payment ' . $paymentId . ' untuk invoice yang sudah lunas — dikembalikan ke saldo',
                        'type' => 'transaction',
                        'rel_id' => $tx->getId(),
                    ]);
                    $tx->setNote(sprintf('Komerce %s: invoice already paid, %s credited back to client balance', $paymentId, number_format($refundAmount, 2, '.', '')));
                }
            }
            $tx->setStatus(Transaction::STATUS_PROCESSED);
            $tx->setUpdatedAt(new DateTime());
            $this->di['em']->flush();

            return;
        }

        $invoiceService = $this->di['mod_service']('Invoice');
        $expected = (float) $invoiceService->getTotalWithTax($invoice);
        $ratio = $expected > 0 ? $received / $expected : 0.0;
        $note = sprintf('Komerce %s: customer paid %s, merchant receives %s (invoice %s)', $paymentId, $gross, $received, $expected);
        $tx->setNote($note);

        try {
            if ($received <= 0 && $gross <= 0) {
                throw new FOSSBilling\Exception('Komerce did not report a payment amount for this transaction.');
            }
            if ($isQris) {
                if ($ratio < self::QRIS_MIN_RECEIVED_RATIO) {
                    throw new FOSSBilling\Exception('QRIS amount received is below the accepted tolerance. Expected :expected, merchant received :received.', [':expected' => number_format($expected, 2, '.', ''), ':received' => number_format($received, 2, '.', '')]);
                }
            } else {
                // VA fee is a flat surcharge paid by the customer on top of the invoice total,
                // so merchant_receives equals the invoice total exactly. Validate directly.
                // IDR payments are integer rupiah: a sub-rupiah invoice fraction can never be
                // settled by the gateway, so accept a gap below Rp 1 instead of failing forever.
                $underpayment = $expected - $received;
                $isSubRupiahGap = strtoupper((string) $invoice->getCurrency()) === 'IDR'
                    && $underpayment > 0
                    && $underpayment < 1.0;
                if (!$isSubRupiahGap) {
                    $invoiceService->validatePaymentAmount($received, $expected);
                }
            }
        } catch (FOSSBilling\Exception $e) {
            $tx->setStatus(Transaction::STATUS_ERROR);
            $tx->setError($e->getMessage());
            $tx->setUpdatedAt(new DateTime());
            $this->di['em']->flush();

            throw $e;
        }

        // Credit exactly the invoice total: the gateway fee is already covered by the customer.
        $credit = $expected;
        $client = $this->di['em']->getRepository(Client::class)->find($invoice->getClientId())
            ?? throw new FOSSBilling\InformationException('Client not found');
        $this->di['mod_service']('Client')->addFunds($client, $credit, 'Komerce payment ' . $paymentId, [
            'amount' => $credit,
            'description' => 'Komerce payment ' . $paymentId,
            'type' => 'transaction',
            'rel_id' => $tx->getId(),
        ]);

        if (!$invoiceService->isInvoiceTypeDeposit($invoice)) {
            if (!$invoice->isIssued()) {
                $invoiceService->issueInvoice($invoice, ['use_credits' => false]);
            }
            $invoiceService->payInvoiceWithCredits($invoice);
        } else {
            $invoiceService->markAsPaid($invoice);
        }

        $tx->setStatus(Transaction::STATUS_PROCESSED);
        $tx->setUpdatedAt(new DateTime());
        $this->di['em']->flush();
    }
}
