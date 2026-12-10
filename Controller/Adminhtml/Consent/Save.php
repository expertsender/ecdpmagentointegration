<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Controller\Adminhtml\Consent;

use ExpertSender\Ecdp\Api\ConsentRepositoryInterface;
use ExpertSender\Ecdp\Api\Data\ConsentInterface;
use ExpertSender\Ecdp\Api\Data\ConsentInterfaceFactory;
use ExpertSender\Ecdp\Model\Consent\EcdpConsentValue;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

class Save extends Action
{
    public const ADMIN_RESOURCE = 'ExpertSender_Ecdp::consent_edit';

    /**
     * @var \ExpertSender\Ecdp\Api\Data\ConsentInterfaceFactory
     */
    protected $consentFactory;

    /**
     * @var \ExpertSender\Ecdp\Api\ConsentRepositoryInterface
     */
    protected $consentRepository;

    /**
     * @var \ExpertSender\Ecdp\Model\Consent\EcdpConsentValue
     */
    protected $ecdpConsentValue;

    /**
     * @param \ExpertSender\Ecdp\Api\Data\ConsentInterfaceFactory $consentFactory
     * @param \ExpertSender\Ecdp\Api\ConsentRepositoryInterface $consentRepository
     * @param \Magento\Backend\App\Action\Context $context
     * @param \ExpertSender\Ecdp\Model\Consent\EcdpConsentValue $ecdpConsentValue
     */
    public function __construct(
        Context $context,
        ConsentInterfaceFactory $consentFactory,
        ConsentRepositoryInterface $consentRepository,
        EcdpConsentValue $ecdpConsentValue
    ) {
        parent::__construct($context);
        $this->consentFactory = $consentFactory;
        $this->consentRepository = $consentRepository;
        $this->ecdpConsentValue = $ecdpConsentValue;
    }

    /**
     * {@inheritdoc}
     */
    public function execute()
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        $data = $this->getRequest()->getPostValue();

        if ($data) {
            $id = $this->getRequest()->getParam('id');

            if ($id) {
                try {
                    $consent = $this->consentRepository->get($id);
                } catch (NoSuchEntityException $ex) {
                    $this->messageManager->addErrorMessage(__('Consent no longer exists.'));

                    return $resultRedirect->setPath('*/*/');
                }
            } else {
                $consent = $this->consentFactory->create();
            }

            $storeId = isset($data[ConsentInterface::STORE]) && is_scalar($data[ConsentInterface::STORE])
                ? (int) $data[ConsentInterface::STORE]
                : (int) $this->getRequest()->getParam('store');
            $postedEcdpId = $data[ConsentInterface::ECDP_ID] ?? '';

            try {
                if (!is_scalar($postedEcdpId)) {
                    throw new LocalizedException(__('Choose a valid ExpertSender CDP consent.'));
                }

                list($ecdpId, $ecdpLabel) = $this->ecdpConsentValue->resolve(
                    (string) $postedEcdpId,
                    $storeId,
                    (int) $consent->getEcdpId(),
                    (string) $consent->getEcdpLabel()
                );
            } catch (LocalizedException $ex) {
                $this->messageManager->addErrorMessage($ex->getMessage());

                return $resultRedirect->setPath('*/*/edit', ['id' => $id]);
            }

            $data[ConsentInterface::ECDP_ID] = $ecdpId;
            $data[ConsentInterface::ECDP_LABEL] = $ecdpLabel;

            $consent->setData($data);

            try {
                $this->consentRepository->save($consent);
                $this->messageManager->addSuccessMessage(__('Consent has been saved.'));

                return $resultRedirect->setPath('*/*/');
            } catch (AlreadyExistsException $ex) {
                $this->messageManager->addErrorMessage(
                    __('Consent with this name or ExpertSender CDP ID already exists.')
                );
            } catch (LocalizedException $ex) {
                $this->messageManager->addErrorMessage($ex->getMessage());
            } catch (\Exception $ex) {
                $this->messageManager->addExceptionMessage(
                    $ex,
                    __('Something went wrong while saving consent.')
                );
            }

            return $resultRedirect->setPath('*/*/edit', ['id' => $id]);
        }

        return $resultRedirect->setPath('*/*/');
    }

    /**
     * {@inheritdoc}
     */
    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed(self::ADMIN_RESOURCE)
            && strtolower($this->getRequest()->getMethod()) === 'post';
    }
}
