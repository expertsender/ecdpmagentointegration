<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Exception;

use Magento\Framework\Phrase;

/**
 * Failure while synchronising one queued task. The context is logged in full (FR-033).
 */
class SyncException extends EESException
{
    public const REASON_ENTITY_MISSING = 'entity_missing';
    public const REASON_MISSING_STATUS_MAPPING = 'missing_status_mapping';
    public const REASON_PAYLOAD_BUILD_FAILED = 'payload_build_failed';
    public const REASON_TRANSPORT_ERROR = 'transport_error';
    public const REASON_API_PERMANENT = 'api_permanent';
    public const REASON_API_TRANSIENT = 'api_transient';
    public const REASON_UNEXPECTED_ERROR = 'unexpected_error';

    /**
     * @var array
     */
    protected $context;

    /**
     * @param \Magento\Framework\Phrase $phrase
     * @param array $context reason, response_code, response_body, entity fields
     * @param \Exception|null $cause
     */
    public function __construct(Phrase $phrase, array $context = [], ?\Exception $cause = null)
    {
        $this->context = $context;
        parent::__construct($phrase, $cause);
    }

    /**
     * @return array
     */
    public function getContext(): array
    {
        return $this->context;
    }

    /**
     * @return string|null
     */
    public function getReason(): ?string
    {
        return isset($this->context['reason']) ? (string) $this->context['reason'] : null;
    }
}
