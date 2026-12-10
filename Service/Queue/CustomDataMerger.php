<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Service\Queue;

/**
 * Merges custom data queued for one customer task row with newer custom data (FR-027).
 */
class CustomDataMerger
{
    public const CONSENTS_DATA = 'consentsData';
    public const CONSENTS = 'consents';
    public const MESSAGE_ID = 'messageId';

    /**
     * @param array|null $queued
     * @param array|null $incoming
     * @return array|null
     */
    public function merge(?array $queued, ?array $incoming): ?array
    {
        if (null === $incoming) {
            return $queued;
        }

        if (null === $queued) {
            return $incoming;
        }

        $result = $queued;

        foreach ($incoming as $key => $value) {
            if (self::CONSENTS_DATA === $key) {
                if (is_array($value)) {
                    $result[$key] = $this->mergeConsentsData(
                        isset($queued[$key]) && is_array($queued[$key]) ? $queued[$key] : [],
                        $value
                    );
                }
                continue;
            }

            if (null !== $value) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @param array $queued
     * @param array $incoming
     * @return array
     */
    protected function mergeConsentsData(array $queued, array $incoming): array
    {
        $result = $queued;

        foreach ($incoming as $key => $value) {
            if (self::CONSENTS === $key) {
                $queuedConsents = isset($queued[$key]) && is_array($queued[$key]) ? $queued[$key] : [];
                $result[$key] = is_array($value) ? array_replace($queuedConsents, $value) : $queuedConsents;
                continue;
            }

            if (null !== $value) {
                $result[$key] = $value;
            } elseif (!array_key_exists($key, $result)) {
                $result[$key] = null;
            }
        }

        return $result;
    }
}
