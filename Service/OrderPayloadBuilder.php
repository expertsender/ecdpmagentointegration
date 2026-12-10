<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Service;

use ExpertSender\Ecdp\Model\Api\Dto\Order;

/**
 * Builds the `data[0]` element of POST /orders and its canonical hash (plan D7).
 */
class OrderPayloadBuilder
{
    /**
     * List keys sorted by name, then value, before hashing (mapping order is not stable).
     */
    protected const ATTRIBUTE_LISTS = ['orderAttributes', 'productAttributes'];

    /**
     * @param \ExpertSender\Ecdp\Model\Api\Dto\Order $order
     * @return array exactly the element that is POSTed
     */
    public function build(Order $order): array
    {
        $customer = $order->getCustomer();
        $products = [];

        foreach ((array) $order->getProducts() as $product) {
            $productData = [
                'id' => $product->getId(),
                'name' => $product->getName(),
                'price' => $product->getPrice(),
                'quantity' => $product->getQuantity(),
                'returned' => $product->getReturned()
            ];

            // FR-007: optional keys are omitted, not sent as null.
            foreach ([
                'url' => $product->getUrl(),
                'imageUrl' => $product->getImageUrl(),
                'category' => $product->getCategory(),
                'productAttributes' => $product->getProductAttributes()
            ] as $key => $value) {
                if (null !== $value) {
                    $productData[$key] = $value;
                }
            }

            $products[] = $productData;
        }

        $data = [
            'id' => $order->getId(),
            'date' => $order->getDate(),
            'totalValue' => $order->getTotalValue(),
            'customer' => [
                'email' => $customer->getEmail(),
                'phone' => $customer->getPhone(),
                'crmId' => $customer->getCrmId()
            ],
            'products' => $products,
            'timeZone' => $order->getTimeZone(),
            'currency' => $order->getCurrency(),
            'returnsValue' => $order->getReturnsValue(),
            'orderAttributes' => $order->getOrderAttributes(),
            'status' => $order->getStatus()
        ];

        if (null !== $order->getWebsiteId()) {
            $data['websiteId'] = $order->getWebsiteId();
        }

        return $data;
    }

    /**
     * Deterministic hash of the data element (NFR-003). `mode` is not part of it (FR-011).
     *
     * @param array $data
     * @param int $storeId
     * @param string $target sha256(API key of the store) . '|' . ECDP base URL (plan D6)
     * @return string sha256 hex
     */
    public function hash(array $data, int $storeId, string $target): string
    {
        return hash(
            'sha256',
            json_encode($this->canonicalize($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            . '|' . $storeId . '|' . $target
        );
    }

    /**
     * @param mixed $value
     * @param string|null $key
     * @return mixed
     */
    protected function canonicalize($value, ?string $key = null)
    {
        if (is_float($value)) {
            return sprintf('%.4F', $value);
        }

        if (!is_array($value)) {
            return $value;
        }

        $result = [];

        foreach ($value as $childKey => $childValue) {
            $result[$childKey] = $this->canonicalize($childValue, is_string($childKey) ? $childKey : null);
        }

        if ($this->isList($result)) {
            if (null !== $key && in_array($key, self::ATTRIBUTE_LISTS, true)) {
                usort($result, function ($a, $b) {
                    return strcmp($this->sortKey($a), $this->sortKey($b));
                });
            }

            return $result;
        }

        ksort($result, SORT_STRING);

        return $result;
    }

    /**
     * @param mixed $attribute
     * @return string
     */
    protected function sortKey($attribute): string
    {
        if (!is_array($attribute)) {
            return (string) json_encode($attribute);
        }

        return json_encode(isset($attribute['name']) ? $attribute['name'] : null)
            . "\0" . json_encode(isset($attribute['value']) ? $attribute['value'] : null);
    }

    /**
     * @param array $value
     * @return bool
     */
    protected function isList(array $value): bool
    {
        return [] === $value || array_keys($value) === range(0, count($value) - 1);
    }
}
