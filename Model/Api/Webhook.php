<?php

/**
 * @author Improntus Dev Team
 * @copyright Copyright (c) 2024 Improntus (http://www.improntus.com)
 */

namespace Improntus\Uber\Model\Api;

use Exception;
use Improntus\Uber\Api\OrderShipmentRepositoryInterface;
use Improntus\Uber\Api\WebhookInterface;
use Improntus\Uber\Helper\Data;
use Improntus\Uber\Model\EmailSender;
use Improntus\Uber\Model\Uber;
use Magento\Framework\Webapi\Rest\Request;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\OrderRepository;

class Webhook implements WebhookInterface
{

    /**
     * @var OrderRepository $orderRepository
     */
    protected OrderRepository $orderRepository;

    /**
     * @var OrderFactory $orderFactory
     */
    protected OrderFactory $orderFactory;

    /**
     * @var Data $helper
     */
    protected Data $helper;

    /**
     * @var Request $request
     */
    protected Request $request;

    /**
     * @var EmailSender $emailSender
     */
    protected EmailSender $emailSender;

    /**
     * @var Uber $uber
     */
    protected Uber $uber;

    /**
     * @var OrderShipmentRepositoryInterface $orderShipmentRepository
     */
    protected OrderShipmentRepositoryInterface $orderShipmentRepository;

    /**
     * @param Uber $uber
     * @param Data $helper
     * @param Request $request
     * @param EmailSender $emailSender
     * @param OrderFactory $orderFactory
     * @param OrderRepository $orderRepository
     * @param OrderShipmentRepositoryInterface $orderShipmentRepository
     */
    public function __construct(
        Uber                             $uber,
        Data                             $helper,
        Request                          $request,
        EmailSender                      $emailSender,
        OrderFactory                     $orderFactory,
        OrderRepository                  $orderRepository,
        OrderShipmentRepositoryInterface $orderShipmentRepository
    )
    {
        $this->uber = $uber;
        $this->helper = $helper;
        $this->request = $request;
        $this->emailSender = $emailSender;
        $this->orderFactory = $orderFactory;
        $this->orderRepository = $orderRepository;
        $this->orderShipmentRepository = $orderShipmentRepository;
    }

    /**
     * updateStatus
     *
     * @param mixed $data
     * @param mixed $kind
     * @param mixed $status
     * @param mixed $account_id
     * @param mixed $delivery_id
     * @param mixed $customer_id
     * @return array
     */
    public function updateStatus(
        mixed $data,
        mixed $kind,
        mixed $status,
        mixed $account_id,
        mixed $customer_id,
        mixed $delivery_id,
    ): array
    {

        try {
            /**
             * Pre-authentication phase. Every failure reached BEFORE a valid signature must return a
             * SINGLE opaque error so an unauthenticated caller cannot distinguish a missing id, a
             * non-existent shipment, or a bad signature (which would otherwise be an increment-id
             * existence oracle). The real reason is only recorded in the debug log, never returned.
             */
            try {
                if (!isset($data['external_id'])) {
                    throw new Exception(__('Missing External ID'));
                }
                $incrementId = $data['external_id'];

                /**
                 * Load the PERSISTED shipment row first. It is the only trusted source for the store
                 * scope (signing-key resolution) and for the delivery / customer identifiers. Never
                 * trust these values from the request body. This read is required to establish trust
                 * BEFORE any state mutation or external call is performed.
                 */
                $uberOrderShipment = $this->orderShipmentRepository->getByIncrementId($incrementId);
                $storeId = (int)$uberOrderShipment->getStoreId();

                /**
                 * Validate Webhook Signature BEFORE any state mutation, order lookup or cancelShipping()
                 */
                $this->validateHookSignature($storeId);
            } catch (Exception $preAuthException) {
                $this->helper->logDebug(
                    'Webhook pre-auth rejected: ' . $preAuthException->getMessage()
                );
                return [['error' => true, 'msg' => __('Invalid request')]];
            }

            /**
             * Has Enabled hooks integration? (resolved at the shipment store scope)
             */
            if (!$this->helper->isWebhooksEnabled($storeId) || !$this->helper->isModuleEnabled($storeId)) {
                return [["error" => false, "msg" => __("Integration Disabled")]];
            }

            $order = $this->getOrderData($incrementId);
            if ($order['orderId'] === null) {
                // The order associated with the shipment does not exist; cancel it using ONLY the
                // persisted shipment data (delivery id + configured customer id), never the request body.
                $persistedDeliveryId = $uberOrderShipment->getUberShippingId();
                $persistedCustomerId = $this->helper->getCustomerId($storeId);
                if ($persistedDeliveryId === null ||
                    in_array($uberOrderShipment->getStatus(), ['delivered', 'cancelled'], true)) {
                    throw new Exception(__('The order does not have active / in-progress shipments'));
                }
                // Cancel Uber Shipment
                $uberResponse = $this->uber->cancelShipping($persistedDeliveryId, $persistedCustomerId, $storeId);
                if (!isset($uberResponse['id'])) {
                    throw new Exception(__("Increment ID: $incrementId - Delivery ID: $persistedDeliveryId - Cannot cancel shipping order"));
                }
                throw new Exception(__("MISSING ORDER - Driver Call CANCELED - Increment ID: $incrementId - Delivery ID: $persistedDeliveryId - Cancellation ID: {$uberResponse['id']}"));
            }

            // Get Order
            $order = $this->orderRepository->get($order['orderId']);
            $orderStatus = $order->getStatus();

            // Get Tracking URL from Webhook
            $trackingUrl = $data['tracking_url'] ?: "";

            /**
             * Compare Current Status
             */
            if (in_array($status, array_keys(Data::UBER_ORDER_STATUS))) {

                /**
                 * Comment History
                 */
                $orderCommentHistory = __('Uber Notification') . '<br>';

                /**
                 * The states uber_pickup / uber_dropoff require the flag courier_imminent must be true
                 */
                $orderNewStatus = Data::UBER_ORDER_STATUS[$status];
                if (($status === 'dropoff' || $status === 'pickup') && $data['courier_imminent'] === true) {
                    /**
                     * Inset Driver Info in Order History
                     */
                    if ($status === 'pickup' && isset($data['courier'])) {
                        $orderCommentHistory .= $this->helper->getDriverAndEstimatedInfo($data);
                    }
                } else {
                    /**
                     * Determine action by Status
                     */
                    switch ($status) {
                        case 'dropoff':
                        case 'pickup':
                            // Ignore this event
                            return [["error" => false, "msg" => "ok"]];
                        case 'canceled':
                            // Add Cancellation Details
                            $cancellationDetail = $this->helper->getCancellationDescription($data['undeliverable_reason']);
                            $orderCommentHistory .= __('<b>Canceled shipment:</b> %1', $cancellationDetail) . '<br>';
                            break;
                        case 'delivered':
                            $orderCommentHistory .= $this->helper->getDeliveredDetails($data) . '<br>';
                            break;
                        default:
                            break;
                    }
                }

                /**
                 * Save Changes
                 */
                if (Data::UBER_ORDER_STATUS[$status] !== $orderStatus) {
                    // Add Change Status
                    $orderCommentHistory .= __('Delivery status has changed to <b>%1</b>', ucfirst($status));

                    // Update Order
                    $order->setStatus($orderNewStatus);
                    $order->addCommentToStatusHistory($orderCommentHistory);
                    $this->orderRepository->save($order);

                    //Update Uber Shipment Data
                    $orderShipment = $this->orderShipmentRepository->getByIncrementId($order->getIncrementId());
                    $orderShipment->setStatus($status);
                    switch ($status) {
                        case 'canceled':
                        case 'returned':
                            // Unset Shipping ID / Verification Data
                            $orderShipment->setUberShippingId(null);
                            $orderShipment->setVerification(null);
                            break;
                        case 'delivered':
                            // Save Dropoff Verification Data
                            $orderShipment->setVerification(json_encode($data['dropoff']['verification']));
                            break;
                        default:
                            break;
                    }
                    $this->orderShipmentRepository->save($orderShipment);
                }

                /**
                 * Send Email
                 */
                if($this->helper->getEnableEmailUpdate($order->getStoreId())){
                    $this->emailSender->sendEmail($order, $status, $trackingUrl);
                }
            }
        } catch (Exception $e) {
            $this->helper->log(__('Webhooks ERROR: %1', $e->getMessage()));
            return [['error' => true, 'msg' => $e->getMessage()]];
        }

        return [['error' => false, 'msg' => 'ok']];
    }

    /**
     * getOrderData
     *
     * Return OrderId from IncrementId
     * @param $incrementId
     * @return mixed
     */
    protected function getOrderData($incrementId): mixed
    {
        $orderModel = $this->orderFactory->create();
        $order = $orderModel->loadByIncrementId($incrementId);
        return [
            'orderId' => $order->getId(),
            'orderStore' => $order->getStoreId()
        ];
    }

    /**
     * validateHookSignature
     *
     * Check if the webhook is genuine or not
     * @param int $storeId
     * @throws Exception
     */
    private function validateHookSignature(int $storeId): void
    {
        $requestBody = $this->request->getContent();
        $magentoWebhookSignatureKey = $this->helper->getWebhookSignature($storeId);
        $uberWebhookSignature = $this->request->getHeader('X-Postmates-Signature') ?: null;

        // Fail closed: an empty OR missing signing key must NEVER authenticate a request.
        if (empty($magentoWebhookSignatureKey) || empty($uberWebhookSignature)) {
            throw new Exception(__('Missing Webhook Signature'));
        }

        // Compare Hashes using a constant-time comparison. Do NOT log the signing key.
        $hashGenerated = hash_hmac('sha256', $requestBody, $magentoWebhookSignatureKey);
        if (!hash_equals($hashGenerated, (string)$uberWebhookSignature)) {
            $this->helper->logDebug('Webhook Signature mismatch');
            throw new Exception(__('Webhook Signature Invalid'));
        }
    }
}
