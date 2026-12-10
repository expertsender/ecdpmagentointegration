<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Service\Queue;

/**
 * Classifies an ECDP response (plan D9). Pure.
 */
class FailureClassifier
{
    public const SUCCESS = 'SUCCESS';
    public const ALREADY_EXISTS = 'ALREADY_EXISTS';
    public const PERMANENT = 'PERMANENT';
    public const TRANSIENT = 'TRANSIENT';

    /**
     * Mode string shared by orders and customers for a plain add.
     */
    public const MODE_ADD = 'Add';

    public const ALREADY_EXISTS_PATTERN = '/identifier already exists/i';

    /**
     * @param int $code HTTP status code
     * @param string $body complete response body
     * @param string $mode request mode (Add, AddOrReplace, AddOrUpdate)
     * @return string one of the class constants
     */
    public function classify(int $code, string $body, string $mode): string
    {
        if (201 === $code) {
            return self::SUCCESS;
        }

        if (400 === $code) {
            if (self::MODE_ADD === $mode && 1 === preg_match(self::ALREADY_EXISTS_PATTERN, $body)) {
                return self::ALREADY_EXISTS;
            }

            return self::PERMANENT;
        }

        if (413 === $code) {
            return self::PERMANENT;
        }

        // 401, 429, 5xx, other 4xx, 2xx other than 201, 3xx, 1xx and anything else (FR-030).
        return self::TRANSIENT;
    }
}
