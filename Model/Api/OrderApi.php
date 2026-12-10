<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Model\Api;

use ExpertSender\Ecdp\Model\Api\Dto\Order;
use ExpertSender\Ecdp\Model\Config;
use ExpertSender\Ecdp\Model\HttpClient;
use ExpertSender\Ecdp\Service\OrderPayloadBuilder;

class OrderApi extends EcdpApi
{
    protected const URL = 'orders';

    protected const MODE_ADD = 'Add';
    protected const MODE_ADD_OR_REPLACE = 'AddOrReplace';
    protected const MODE_REPLACE = 'Replace';

    public const ORDER_MODE_ADD = self::MODE_ADD;
    public const ORDER_MODE_ADD_OR_REPLACE = self::MODE_ADD_OR_REPLACE;

    /**
     * @var \ExpertSender\Ecdp\Service\OrderPayloadBuilder
     */
    protected $payloadBuilder;

    /**
     * @param \ExpertSender\Ecdp\Model\HttpClient $httpClient
     * @param \ExpertSender\Ecdp\Model\Config $config
     * @param \ExpertSender\Ecdp\Service\OrderPayloadBuilder $payloadBuilder
     */
    public function __construct(HttpClient $httpClient, Config $config, OrderPayloadBuilder $payloadBuilder)
    {
        parent::__construct($httpClient, $config);
        $this->payloadBuilder = $payloadBuilder;
    }

    /**
     * POST one order data element (FR-006).
     *
     * @param array $data the element built by OrderPayloadBuilder::build()
     * @param string $mode
     * @param int $storeId
     * @return \ExpertSender\Ecdp\Model\Api\ApiResponse
     * @throws \ExpertSender\Ecdp\Exception\TransportException
     */
    public function postOrderData(array $data, string $mode, int $storeId)
    {
        return $this->httpClient->makePost(
            $this->getUrl(self::URL),
            ['data' => [$data], 'mode' => $mode],
            $storeId
        );
    }

    /**
     * @param \ExpertSender\Ecdp\Model\Api\Dto\Order $order
     * @return \ExpertSender\Ecdp\Model\Api\ApiResponse
     */
    public function addOrder(Order $order)
    {
        return $this->postOrder($order, self::MODE_ADD);
    }

    /**
     * @param \ExpertSender\Ecdp\Model\Api\Dto\Order $order
     * @return \ExpertSender\Ecdp\Model\Api\ApiResponse
     */
    public function addOrReplaceOrder(Order $order)
    {
        return $this->postOrder($order, self::MODE_ADD_OR_REPLACE);
    }

    /**
     * @param \ExpertSender\Ecdp\Model\Api\Dto\Order $order
     * @param string $mode
     * @return \ExpertSender\Ecdp\Model\Api\ApiResponse
     */
    protected function postOrder(Order $order, string $mode)
    {
        return $this->postOrderData($this->payloadBuilder->build($order), $mode, (int) $order->getMagentoStoreId());
    }
}
