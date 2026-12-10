<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Model\Consent;

use ExpertSender\Ecdp\Service\SettingsService;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

/**
 * Turns the posted consent form value into the ECDP consent id and label.
 *
 * The form posts the bare ECDP consent id (the value stored in ecdp_id, so the edit form preselects it).
 * Forms rendered before this change posted "<id>_<label>"; that is still accepted.
 */
class EcdpConsentValue
{
    /**
     * @var \ExpertSender\Ecdp\Service\SettingsService
     */
    protected $settingsService;

    /**
     * @var \Psr\Log\LoggerInterface
     */
    protected $logger;

    /**
     * @param \ExpertSender\Ecdp\Service\SettingsService $settingsService
     * @param \Psr\Log\LoggerInterface $logger
     */
    public function __construct(SettingsService $settingsService, LoggerInterface $logger)
    {
        $this->settingsService = $settingsService;
        $this->logger = $logger;
    }

    /**
     * The id must be a positive integer. When the ECDP consent list loads, the id must be on it and its label is
     * used. When ECDP cannot be reached, only an unchanged id is accepted (it keeps the stored label); a changed
     * id cannot be checked, so the admin is asked to retry instead of storing an id with a wrong or empty label.
     *
     * @param string $posted bare id, or legacy "<id>_<label>"
     * @param int $storeId
     * @param int $storedId ecdp_id the consent has now (0 for a new consent)
     * @param string $storedLabel ecdp_label the consent has now
     * @return array [int $ecdpId, string $ecdpLabel]
     * @throws \Magento\Framework\Exception\LocalizedException when the id is invalid, unknown to ECDP, or a
     *     changed id cannot be checked because ECDP is unavailable
     */
    public function resolve(string $posted, int $storeId, int $storedId = 0, string $storedLabel = ''): array
    {
        $parts = explode('_', trim($posted), 2);
        $ecdpId = ctype_digit($parts[0]) ? (int) $parts[0] : 0;

        if ($ecdpId < 1) {
            throw new LocalizedException(__('Choose a valid ExpertSender CDP consent.'));
        }

        try {
            $options = $this->settingsService->getCustomerConsentsOptions($storeId);
        } catch (\Exception $ex) {
            $this->logger->error(
                'ExpertSender ECDP consent list unavailable while saving a consent: ' . $ex->getMessage(),
                [
                    'ecdp_id' => $ecdpId,
                    'stored_ecdp_id' => $storedId,
                    'store_id' => $storeId,
                    'exception' => $ex,
                ]
            );

            if ($ecdpId === $storedId) {
                return [$ecdpId, $storedLabel];
            }

            throw new LocalizedException(
                __('ExpertSender CDP consents could not be loaded, so the consent was not saved. Try again later.')
            );
        }

        foreach ($options as $option) {
            if ((int) $option['value'] === $ecdpId) {
                return [$ecdpId, (string) $option['label']];
            }
        }

        throw new LocalizedException(
            __('ExpertSender CDP consent ID %1 does not exist for this store.', $ecdpId)
        );
    }
}
