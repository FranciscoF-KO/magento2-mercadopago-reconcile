<?php

declare(strict_types=1);

namespace KnownOnline\MercadoPagoReconcile\Model;

use Magento\Framework\HTTP\Client\CurlFactory;
use MercadoPago\AdbPayment\Gateway\Config\Config;

/**
 * Looks up, in Mercado Pago, the payments of an order by its external reference (the order increment id).
 */
class MpPayments
{
    public const STATE_APPROVED = PaymentStatusClassifier::STATE_APPROVED;
    public const STATE_IN_FLIGHT = PaymentStatusClassifier::STATE_IN_FLIGHT;
    public const STATE_NONE = PaymentStatusClassifier::STATE_NONE;

    private const SEARCH_URL = 'https://api.mercadopago.com/v1/payments/search';
    private const TIMEOUT_SECONDS = 20;

    /**
     * @param Config $config
     * @param CurlFactory $curlFactory
     */
    public function __construct(
        private readonly Config $config,
        private readonly CurlFactory $curlFactory
    ) {
    }

    /**
     * @param string $incrementId
     * @param int $storeId
     * @return array[] Mercado Pago payments with that reference (empty when there is none).
     * @throws \RuntimeException When there are no credentials or the API does not answer HTTP 200.
     */
    public function search(string $incrementId, int $storeId): array
    {
        $token = (string) $this->config->getMerchantGatewayClientSecret($storeId);
        if ($token === '') {
            throw new \RuntimeException('No Mercado Pago credentials for store ' . $storeId);
        }

        $curl = $this->curlFactory->create();
        $curl->setTimeout(self::TIMEOUT_SECONDS);
        $curl->addHeader('Authorization', 'Bearer ' . $token);
        $curl->get(self::SEARCH_URL . '?' . http_build_query([
            'sort' => 'date_created',
            'criteria' => 'desc',
            'limit' => 30,
            'external_reference' => $incrementId,
        ]));

        if ($curl->getStatus() !== 200) {
            throw new \RuntimeException('Mercado Pago answered HTTP ' . $curl->getStatus() . ' on payment search');
        }

        $data = json_decode($curl->getBody(), true);

        return is_array($data['results'] ?? null) ? $data['results'] : [];
    }

    /**
     * @param array[] $payments
     * @return string STATE_APPROVED, STATE_IN_FLIGHT or STATE_NONE
     */
    public function classify(array $payments): string
    {
        return PaymentStatusClassifier::classify($payments);
    }
}
