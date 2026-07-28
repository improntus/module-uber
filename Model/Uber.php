<?php
/**
 * @author Improntus Dev Team
 * @copyright Copyright (c) 2024 Improntus (http://www.improntus.com)
 */

namespace Improntus\Uber\Model;

use Exception;
use Improntus\Uber\Api\Data\OrganizationInterface;
use Improntus\Uber\Api\Data\TokenInterface;
use Improntus\Uber\Api\OrganizationRepositoryInterface;
use Improntus\Uber\Helper\Data;
use Improntus\Uber\Model\ResourceModel\Token\CollectionFactory as TokenCollection;
use Improntus\Uber\Model\ResourceModel\TokenFactory as TokenModelFactory;
use Improntus\Uber\Model\Rest\Webservice;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\DataObject;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Locale\Resolver;

use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;

class Uber
{
    protected const SCOPE_TOKEN_ORGANIZATION = 'direct.organizations';

    protected const SCOPE_TOKEN_DELIVERIES = 'eats.deliveries';

    protected const TOKEN_EXPIRATION_DAYS = 30;

    protected const UBER_AUTH_ENDPOINT = 'https://login.uber.com/oauth/v2/token';

    /**
     * Response keys whose value must be redacted (at any depth) before a payload is logged.
     * Covers secrets plus dropoff / courier PII and proof-of-delivery blobs.
     *
     * @var string[]
     */
    private const RESPONSE_REDACT_KEYS = [
        'access_token',
        'tracking_url',
        'document',
        'image_url',
        'signature',
        'signer_name',
        'signer_relationship',
        'proof_of_delivery',
        'verification',
        'dropoff',
        'pickup',
        'courier',
        'point_of_contact',
        'dropoff_name',
        'dropoff_phone_number',
        'dropoff_address',
        'pickup_name',
        'pickup_phone_number',
        'pickup_address',
        'phone_number',
        'phone_details',
        'email',
    ];

    /**
     * @var Data $helper
     */
    protected Data $helper;

    /**
     * @var Resolver $store
     */
    protected Resolver $store;

    /**
     * @var Webservice $ws
     */
    protected Webservice $ws;

    /**
     * @var TokenCollection $tokenCollection
     */
    protected TokenCollection $tokenCollection;

    /**
     * @var TokenFactory $tokenFactory
     */
    protected TokenFactory $tokenFactory;

    /**
     * @var TimezoneInterface $timezone
     */
    protected TimezoneInterface $timezoneInterface;

    /**
     * @var DateTime $dateTime
     */
    protected DateTime $dateTime;

    /**
     * @var TokenModelFactory $tokenModelFactory
     */
    protected TokenModelFactory $tokenModelFactory;

    /**
     * @var SearchCriteriaBuilder $searchCriteriaBuilder
     */
    protected SearchCriteriaBuilder $searchCriteriaBuilder;

    /**
     * @var OrganizationRepositoryInterface $organizationRepository
     */
    protected OrganizationRepositoryInterface $organizationRepository;

    /**
     * @var EncryptorInterface $encryptor
     */
    protected EncryptorInterface $encryptor;

    /**
     * @param Data $helper
     * @param Webservice $ws
     * @param Resolver $storeInterface
     * @param TokenCollection $tokenCollection
     * @param TokenFactory $tokenFactory
     * @param TimezoneInterface $timezoneInterface
     * @param DateTime $dateTime
     * @param TokenModelFactory $tokenModelFactory
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param OrganizationRepositoryInterface $organizationRepository
     * @param EncryptorInterface $encryptor
     */
    public function __construct(
        Data $helper,
        Webservice $ws,
        Resolver $storeInterface,
        TokenCollection $tokenCollection,
        TokenFactory $tokenFactory,
        timezoneInterface $timezoneInterface,
        DateTime $dateTime,
        TokenModelFactory $tokenModelFactory,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        OrganizationRepositoryInterface $organizationRepository,
        EncryptorInterface $encryptor
    ) {
        $this->ws = $ws;
        $this->helper = $helper;
        $this->dateTime = $dateTime;
        $this->store = $storeInterface;
        $this->tokenFactory = $tokenFactory;
        $this->tokenCollection = $tokenCollection;
        $this->tokenModelFactory = $tokenModelFactory;
        $this->timezoneInterface = $timezoneInterface;
        $this->organizationRepository = $organizationRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->encryptor = $encryptor;
    }

    /**
     * createOrganization
     * @param $userData
     * @param int|null $storeId
     * @return mixed
     * @throws Exception
     */
    public function createOrganization($userData, int|null $storeId)
    {
        // Get Access Token
        $token = $this->getAccessToken($storeId, self::SCOPE_TOKEN_ORGANIZATION);

        // Has data?
        if ($token === null) {
            throw new Exception(__("An error occurred while validating/generating the token"));
        }

        // Prepare Request
        $requestData = [];

        // Add Header Credentials
        $requestData['headers'] = [
            "Content-Type" => "application/json",
            "Authorization" => "Bearer {$token->getToken()}",
        ];

        // Populate Info
        $body['info'] = [
            'name' => $userData['organization_name'],
            'billing_type' => $userData['billing_type'],
            'merchant_type' => $userData['merchant_type'],
        ];

        // Populate Address ONLY billing_type is BILLING_TYPE_DECENTRALIZED
        if ($userData['billing_type'] === 'BILLING_TYPE_DECENTRALIZED') {
            $body['info']['address'] = [
                'street1' => $userData['street'],
                'street2' => $userData['street2'],
                'city' => $userData['city'],
                'state' => $userData['state'],
                'zipcode' => $userData['postcode'],
                'country_iso2' => $userData['country'],
            ];
        }

        // Populate Point of Contact Info
        $body['info']['point_of_contact'] = [
            'email' => $userData['email'],
            'phone_details' => [
                'phone_number' => $userData['phone_number'],
                'country_code' => $userData['phone_country_code'],
                'subscriber_number' => $userData['phone_number'],
            ],
        ];

        // Populate Hierarchy Info
        $parentOrganizationId = $this->helper->getCustomerId($storeId);
        $body['hierarchy_info'] = [
            'parent_organization_id' => $parentOrganizationId,
        ];

        // Populate Options
        $onBoardingLocale = str_replace('_', '-', $this->store->getDefaultLocale()) ?? 'en-us';
        $body['options'] = [
            'onboarding_invite_type' => $userData['onboarding_type'],
            'locale' => $onBoardingLocale,
        ];

        // Add Body to RequestData
        $requestData['body'] = json_encode($body);

        // Get endpoint URL
        $createOrganizationEndpoint = $this->helper->buildRequestURL('direct/organizations');

        // Send Request
        $uberRequest = $this->ws->doRequest($createOrganizationEndpoint, $requestData, "POST");

        // Get Body / Content
        $responseBody = json_decode($uberRequest->getBody()->getContents(), true);

        // Opps...
        if ($uberRequest->getStatusCode() !== 200) {
            $this->helper->log(__("ERROR: Generate Uber Organization: %1", $this->sanitizeErrorBody($responseBody)));
            throw new Exception($responseBody['code']);
        }

        // Log Debug Mode
        $this->helper->logDebug("Uber Create Organization Request: " . json_encode($this->sanitizeRequestData($requestData)));
        $this->helper->logDebug("Uber Create Organization Response: " . json_encode($this->sanitizeResponse($responseBody)));

        // Return Data
        return $responseBody;
    }

    /**
     * @param array $shippingData
     * @param string $organizationId
     * @param int $storeId
     * @return mixed
     * @throws Exception
     */
    public function createShipping(array $shippingData, string $organizationId, int $storeId): mixed
    {
        // Get Access Token
        $token = $this->getAccessToken($storeId);

        // Has data?
        if ($token === null) {
            throw new Exception(__("An error occurred while validating/generating the token"));
        }

        // Prepare Request
        $requestData = [];

        // Add Header Credentials
        $requestData['headers'] = [
            "Content-Type" => "application/json",
            "Authorization" => "Bearer {$token->getToken()}",
        ];

        // Add Body to RequestData
        $requestData['body'] = json_encode($shippingData);

        // Get endpoint URL
        $createShippingEndpoint = $this->helper->buildRequestURL("customers/{$organizationId}/deliveries", $storeId);

        // Send Request
        $uberRequest = $this->ws->doRequest($createShippingEndpoint, $requestData, "POST");

        // Get Response
        $responseBody = $uberRequest->getBody()->getContents();

        // Opps...
        if ($uberRequest->getStatusCode() !== 200) {
            $error = json_decode($responseBody, true);

            // Write log (only code/message is logged - the full body may echo submitted PII)
            $this->helper->log("ERROR: Uber Shipping Create Request - CustomerID / OrganizationID: $organizationId");
            $this->helper->log("ERROR: Uber Shipping Create Request: " . json_encode($this->sanitizeRequestData($requestData)));
            $this->helper->log("ERROR: Uber Shipping Create Response: " . $this->sanitizeErrorBody($error));

            /**
             * If the error is invalid_params and metadata exists, return that message
             */
            if ((isset($error['code']) && $error['code'] === "invalid_params") && isset($error['metadata'])) {
                $metadataValues = array_values($error['metadata']);
                $exceptionMsg = $metadataValues[0] ?? $uberRequest->getReasonPhrase();
            } else {
                $exceptionMsg = $error['message'] ?? $error['code'] ?? $uberRequest->getReasonPhrase();
            }

            // Create Exception
            throw new Exception($exceptionMsg, $uberRequest->getStatusCode());
        }

        // Log Debug Mode
        $this->helper->logDebug("Uber Shipping Create Request - CustomerID / OrganizationID: $organizationId");
        $this->helper->logDebug("Uber Shipping Create Request: " . json_encode($this->sanitizeRequestData($requestData)));
        $this->helper->logDebug("Uber Shipping Create Response: " . json_encode($this->sanitizeResponse(json_decode($responseBody, true))));

        // Return Data
        return json_decode($responseBody, true);
    }

    /**
     * @param string $shippingId
     * @param string $organizationId
     * @param int $storeId
     * @return mixed
     * @throws Exception
     */
    public function getShipping(string $shippingId, string $organizationId, int $storeId): mixed
    {
        // Get Access Token
        $token = $this->getAccessToken($storeId);

        // Has data?
        if ($token === null) {
            throw new Exception(__("An error occurred while validating/generating the token"));
        }

        // Prepare Request
        $requestData = [];

        // Add Header Credentials
        $requestData['headers'] = [
            "Content-Type" => "application/json",
            "Authorization" => "Bearer {$token->getToken()}",
        ];

        // Get endpoint URL
        $getShippingEndpoint = $this->helper->buildRequestURL("customers/{$organizationId}/deliveries/{$shippingId}", $storeId);

        // Send Request
        $uberRequest = $this->ws->doRequest($getShippingEndpoint, $requestData, "POST");

        // Get Response
        $responseBody = $uberRequest->getBody()->getContents();

        // Opps...
        if ($uberRequest->getStatusCode() !== 200) {
            $error = json_decode($responseBody, true);

            // Write log (only code/message is logged - the full body may echo submitted PII)
            $this->helper->log("ERROR: Uber Shipping Get Request - CustomerID / OrganizationID: $organizationId");
            $this->helper->log("ERROR: Uber Shipping Get Request: " . json_encode($this->sanitizeRequestData($requestData)));
            $this->helper->log("ERROR: Uber Shipping Get Response: " . $this->sanitizeErrorBody($error));

            /**
             * If the error is invalid_params and metadata exists, return that message
             */
            if ((isset($error['code']) && $error['code'] === "invalid_params") && isset($error['metadata'])) {
                $metadataValues = array_values($error['metadata']);
                $exceptionMsg = $metadataValues[0] ?? $uberRequest->getReasonPhrase();
            } else {
                $exceptionMsg = $error['message'] ?? $error['code'] ?? $uberRequest->getReasonPhrase();
            }

            // Create Exception
            throw new Exception($exceptionMsg, $uberRequest->getStatusCode());
        }

        // Log Debug Mode
        $this->helper->logDebug("Uber Shipping Get Request - CustomerID / OrganizationID: $organizationId");
        $this->helper->logDebug("Uber Shipping Get Request: " . json_encode($this->sanitizeRequestData($requestData)));
        $this->helper->logDebug("Uber Shipping Get Response: " . json_encode($this->sanitizeResponse(json_decode($responseBody, true))));

        // Return Data
        return json_decode($responseBody, true);
    }

    /**
     * cancelShipping
     * @param string $shippingId
     * @param string $organizationId
     * @param int $storeId
     * @return mixed
     * @throws Exception
     */
    public function cancelShipping(string $shippingId, string $organizationId, int $storeId): mixed
    {
        // Get Access Token
        $token = $this->getAccessToken($storeId);

        // Has data?
        if ($token === null) {
            throw new Exception(__("An error occurred while validating/generating the token"));
        }

        // Prepare Request
        $requestData = [];

        // Add Header Credentials
        $requestData['headers'] = [
            "Authorization" => "Bearer {$token->getToken()}",
        ];

        // Get endpoint URL
        $createShippingEndpoint = $this->helper->buildRequestURL(
            "customers/{$organizationId}/deliveries/{$shippingId}/cancel",
            $storeId
        );

        // Send Request
        $uberRequest = $this->ws->doRequest($createShippingEndpoint, $requestData, "POST");

        // Get Response
        $responseBody = $uberRequest->getBody()->getContents();

        // Opps...
        if ($uberRequest->getStatusCode() !== 200) {
            $error = json_decode($responseBody, true);
            $this->helper->log("ERROR: Uber Shipping Cancel - CustomerID / OrganizationID:  $organizationId");
            $this->helper->log("ERROR: Uber Shipping Cancel Request: " . json_encode($this->sanitizeRequestData($requestData)));

            // Only code/message is logged - the full body may echo submitted PII
            $this->helper->log("ERROR: Uber Shipping Cancel Response: " . $this->sanitizeErrorBody($error));
            $exceptionMsg = $error['message'] ?? $error['code'] ?? $error['error'] ?? $uberRequest->getReasonPhrase();
            throw new Exception($exceptionMsg, $uberRequest->getStatusCode());
        }

        // Log Debug Mode
        $this->helper->logDebug("Uber Shipping Cancel - CustomerID / OrganizationID: $organizationId");
        $this->helper->logDebug("Uber Shipping Cancel Request: " . json_encode($this->sanitizeRequestData($requestData)));
        $this->helper->logDebug("Uber Shipping Cancel Response: " . json_encode($this->sanitizeResponse(json_decode($responseBody, true))));

        // Return Data
        return json_decode($responseBody, true);
    }

    /**
     * getEstimateShipping
     * @param array $shippingData
     * @param string $organizationId
     * @param int|null $storeId
     * @return mixed
     * @throws Exception
     */
    public function getEstimateShipping(array $shippingData, string $organizationId, int|null $storeId): mixed
    {
        // Get Access Token
        $token = $this->getAccessToken($storeId);

        // Has data?
        if ($token === null) {
            throw new Exception(__("An error occurred while validating/generating the token"));
        }

        // Prepare Request
        $requestData = [];

        // Add Header Credentials
        $requestData['headers'] = [
            "Content-Type" => "application/json",
            "Authorization" => "Bearer {$token->getToken()}",
        ];

        // Add Body to RequestData
        $requestData['body'] = json_encode($shippingData);

        // Get endpoint URL
        $shippingQuoteEndpoint = $this->helper->buildRequestURL("customers/{$organizationId}/delivery_quotes");

        // Send Request
        $uberRequest = $this->ws->doRequest($shippingQuoteEndpoint, $requestData, "POST");

        // Get Body / Content
        $responseBody = json_decode($uberRequest->getBody()->getContents(), true);

        // Opps...
        if ($uberRequest->getStatusCode() !== 200) {
            $this->helper->log("ERROR: Uber Delivery Quote CustomerID / OrganizationID: " . $organizationId);
            $this->helper->log("ERROR: Uber Delivery Quote Request: " . json_encode($this->sanitizeRequestData($requestData)));
            $this->helper->log("ERROR: Uber Delivery Quote Response: " . $this->sanitizeErrorBody($responseBody));
            throw new Exception($responseBody['message']);
        }

        // Log Debug Mode
        $this->helper->logDebug("Uber Delivery Quote CustomerID / OrganizationID: " . $organizationId);
        $this->helper->logDebug("Uber Delivery Quote Request: " . json_encode($this->sanitizeRequestData($requestData)));
        $this->helper->logDebug("Uber Delivery Quote Response: " . json_encode($this->sanitizeResponse($responseBody)));

        // Return Data
        return $responseBody;
    }

    /**
     * getProofOfDelivery
     *
     * @param string $shippingId
     * @param string $organizationId
     * @param int $storeId
     * @return mixed
     * @throws Exception
     */
    public function getProofOfDelivery(string $shippingId, string $organizationId, int $storeId): mixed
    {
        // Get Access Token
        $token = $this->getAccessToken($storeId);

        // Has data?
        if ($token === null) {
            throw new Exception(__("An error occurred while validating/generating the token"));
        }

        // Prepare Request
        $requestData = [];

        // Add Header Credentials
        $requestData['headers'] = [
            "Content-Type" => "application/json",
            "Authorization" => "Bearer {$token->getToken()}",
        ];

        // Add Body to RequestData
        $verificationType = $this->helper->getVerificationType($storeId) === 'signature_requirement' ? 'signature' : $this->helper->getVerificationType($storeId);
        $requestData['body'] = json_encode([
            "waypoint" => "dropoff",
            "type" => $verificationType,
        ]);

        // Get endpoint URL
        $shippingPOD = $this->helper->buildRequestURL(
            "customers/{$organizationId}/deliveries/{$shippingId}/proof-of-delivery"
        );

        // Send Request
        $uberRequest = $this->ws->doRequest($shippingPOD, $requestData, "POST");

        // Get Body / Content
        $responseBody = json_decode($uberRequest->getBody()->getContents(), true);

        // Opps...
        if ($uberRequest->getStatusCode() !== 200) {
            $this->helper->log("ERROR: Uber Proof Of Delivery CustomerID / OrganizationID: " . $organizationId);
            $this->helper->log("ERROR: Uber Proof Of Delivery Request: " . json_encode($this->sanitizeRequestData($requestData)));
            $this->helper->log("ERROR: Uber Proof Of Delivery Quote Response: " . $this->sanitizeErrorBody($responseBody));
            throw new Exception($responseBody['code'] ?? 'Desconocido');
        }

        // Log Debug Mode
        $this->helper->logDebug("Uber Proof Of Delivery CustomerID / OrganizationID: " . $organizationId);
        $this->helper->logDebug("Uber Proof Of Delivery Request: " . json_encode($this->sanitizeRequestData($requestData)));
        $this->helper->logDebug("Uber Proof Of Delivery Quote Response: " . json_encode($this->sanitizeResponse($responseBody)));

        // Return Data
        return $responseBody;
    }

    /**
     * getAccessToken
     * @param int|null $storeId
     * @param string $scope
     * @return Token|DataObject|null
     */
    public function getAccessToken(int|null $storeId = null, string $scope = self::SCOPE_TOKEN_DELIVERIES)
    {
        // Clear Collection
        $tokenCollection = $this->tokenCollection->create();

        // Get Token
        $tokenCollection->addFieldToFilter(TokenInterface::SCOPE, $scope);

        // Filter by StoreId?
        if ($storeId !== null) {
            $tokenCollection->addFieldToFilter(TokenInterface::STORE_ID, $storeId);
        }

        // Get Token & Validate
        $tokenData = $tokenCollection->getFirstItem();
        if ($tokenData->getId() === null || !$this->validateToken($tokenData)) {
            // Delete Current Access Token
            if ($tokenData->getId()) {
                try {
                    $tokenResourceModel = $this->tokenModelFactory->create();
                    $tokenResourceModel->delete($tokenData);
                } catch (\Exception $e) {
                    $this->helper->log("Uber Delete Expired Token ERROR: " . $e->getMessage());
                }
            }

            // Generate new Access Token
            $tokenData = $this->generateAccessToken($storeId, $scope);
        }

        /**
         * Decrypt the token at this single gateway so every Authorization-header consumer receives
         * the plaintext value. The token is persisted encrypted; the in-memory model is not saved
         * again after this point, so decrypting in place does not leak plaintext to the database.
         */
        if ($tokenData !== null && !empty($tokenData->getToken())) {
            $tokenData->setToken((string)$this->encryptor->decrypt((string)$tokenData->getToken()));
        }

        // Return
        return $tokenData;
    }

    /**
     * checkWarehouseClosest
     *
     * @param string $customerAddress
     * @param int|null $storeId
     * @return mixed
     * @throws Exception
     */
    public function checkWarehouseClosest(string $customerAddress, int|null $storeId = null)
    {
        // Get Access Token
        $token = $this->getAccessToken($storeId, self::SCOPE_TOKEN_ORGANIZATION);

        // Has data?
        if ($token === null) {
            throw new Exception(__("An error occurred while validating/generating the token"));
        }

        // Prepare Request
        $requestData = [];

        // Get Store Locale
        $storeLocale = $this->store->getDefaultLocale() ?? 'en_US';

        // Add Header Credentials
        $requestData['headers'] = [
            "Accept-Language" => $storeLocale,
            "Content-Type" => "application/json",
            "Authorization" => "Bearer {$token->getToken()}",
        ];

        // Get all Sub organizations associated to Store
        $suborganizations = $this->getStoreSuborganizations($storeId);

        // Add ROOT Organization
        $suborganizations[] = $this->helper->getCustomerId($storeId);

        /**
         * Now you must check in all sub-organizations if there is coverage for the address in question.
         */
        $storesAllowed = [];
        foreach ($suborganizations as $organizationId) {
            // Check is valid $organizationId
            if (empty($organizationId)) {
                continue;
            }

            // Validate the organization identifier before interpolating it into the request path
            if (!preg_match('/^[A-Za-z0-9\-]+$/', (string)$organizationId)) {
                $this->helper->log("ERROR: Uber Stores Closest - Invalid organization identifier");
                continue;
            }

            // Get endpoint URL (encode the shopper address before it reaches the query string)
            $getWarehouseClosestEndpoint = $this->helper->buildRequestURL(
                "direct/organizations/{$organizationId}/stores?address=" . rawurlencode($customerAddress)
            );

            // Send Request
            $uberRequest = $this->ws->doRequest($getWarehouseClosestEndpoint, $requestData, "GET");

            // Get Body / Content
            $responseBody = json_decode($uberRequest->getBody()->getContents(), true);

            // Request ERROR
            if ($uberRequest->getStatusCode() !== 200) {
                $this->helper->log("Uber Stores Closest Request: " . json_encode($this->sanitizeRequestData($requestData)));
                $this->helper->log(__("ERROR: Uber Stores Closest: %1", $this->sanitizeErrorBody($responseBody)));
                throw new Exception($responseBody['code'] ?? '');
            }

            // Add Stores
            if (!empty($responseBody['stores']) && is_array($responseBody['stores'])) {
                foreach ($responseBody['stores'] as $store) {
                    $storesAllowed['stores'][] = $store;
                }
            }
        }

        // Log Debug Mode
        $this->helper->logDebug("Uber Organization / Suborganizations: " . implode(", ", $suborganizations));
        $this->helper->logDebug("Uber Stores Closest Request: " . json_encode($this->sanitizeRequestData($requestData)));
        $this->helper->logDebug("Uber Stores Closest Response: " . json_encode($storesAllowed));

        // Return Data
        return $storesAllowed;
    }

    /**
     * Get Store Suborganizations
     *
     * @param int $storeId
     * @return array
     */
    public function getStoreSuborganizations(int $storeId)
    {
        $suborganizationsAllowed = [];
        $searchCriteria = $this->searchCriteriaBuilder->addFilter(OrganizationInterface::STORE_ID, $storeId)
            ->addFilter(OrganizationInterface::ACTIVE, 1)
            ->create();
        $suborganizationsRepository = $this->organizationRepository->getList($searchCriteria);
        if ($suborganizationsRepository->getTotalCount() > 0) {
            foreach ($suborganizationsRepository->getItems() as $suborganization) {
                $suborganizationsAllowed[] = $suborganization->getUberOrganizationId();
            }
        }
        return $suborganizationsAllowed;
    }

    /**
     * generateAccessToken
     *
     * Generate AccessToken Uber API
     * @param int|null $storeId
     * @param string $scope
     * @return Token|null
     */
    private function generateAccessToken(int|null $storeId = null, string $scope = self::SCOPE_TOKEN_DELIVERIES): ?Token
    {
        // Get CustomerId / ClientId
        $clientId = $this->helper->getClientId($storeId);

        // Get Client Secret
        $clientSecret = $this->helper->getClientSecret($storeId);

        // Prepare Request Data
        $requestData = [
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            'form_params' => [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'grant_type' => 'client_credentials',
                'scope' => $scope,
            ],
        ];

        // Send Request
        $uberRequest = $this->ws->doRequest(self::UBER_AUTH_ENDPOINT, $requestData, "POST");

        // Get Body / Content
        $responseBody = json_decode($uberRequest->getBody()->getContents(), true);

        // Request ERROR
        if ($uberRequest->getStatusCode() !== 200) {
            $this->helper->log("ERROR: Get AccessToken Request: " . json_encode($this->sanitizeRequestData($requestData)));
            $this->helper->log("Response: " . json_encode($this->sanitizeResponse($responseBody)));
            return null;
        }

        try {
            // Generate Expiration Date
            $storeCurrentDateTime = $this->timezoneInterface->date()->format('Y-m-d H:i:s');

            // Add Token Expiration Days to Current Date
            $tokenExpiration = $this->dateTime->date(
                'Y-m-d H:i:s',
                strtotime($storeCurrentDateTime . " +" . self::TOKEN_EXPIRATION_DAYS . " days")
            );

            // Save Token (encrypted at rest)
            $tokenModel = $this->tokenFactory->create();
            $tokenModel->setStoreId($storeId ?? 1)
                ->setExpirationDate($tokenExpiration)
                ->setToken($this->encryptor->encrypt($responseBody['access_token']))
                ->setScope($scope);
            $tokenResourceModel = $this->tokenModelFactory->create();
            $tokenResourceModel->save($tokenModel);

            // Log Debug Mode
            $this->helper->logDebug("Uber Generate Token Request: " . json_encode($this->sanitizeRequestData($requestData)));
            $this->helper->logDebug("Uber Generate Token Response: " . json_encode($this->sanitizeResponse($responseBody)));

            // Return
            return $tokenModel;
        } catch (\Exception $e) {
            $this->helper->log($e->getMessage());
            return null;
        }
    }

    /**
     * validateToken
     * @param $token
     * @return bool
     */
    private function validateToken($token): bool
    {
        /**
         * Invalidate any token whose stored value cannot be decrypted (e.g. legacy plaintext tokens
         * written before encryption-at-rest was introduced). Forcing regeneration keeps the flow
         * fail-safe and self-heals existing installations.
         */
        $storedToken = $token->getToken();
        try {
            if (empty($storedToken) || $this->encryptor->decrypt((string)$storedToken) === '') {
                return false;
            }
        } catch (\Throwable $e) {
            return false;
        }

        // Validate Expiration Date
        $tokenExpirationDate = $token->getExpirationDate();

        // Get Current Date
        $currentDateTime = $this->timezoneInterface->date()->format('Y-m-d H:i:s');

        // Validate Expiration
        if (strtotime($currentDateTime) >= strtotime($tokenExpirationDate)) {
            return false;
        }

        // Valid token
        return true;
    }

    /**
     * sanitizeRequestData
     *
     * Redact credentials and customer PII from request data before it is written to any log.
     * @param array $requestData
     * @return array
     */
    private function sanitizeRequestData(array $requestData): array
    {
        $sanitized = $requestData;

        // Authorization: Bearer <token>
        if (isset($sanitized['headers']['Authorization'])) {
            $sanitized['headers']['Authorization'] = '***REDACTED***';
        }

        // OAuth credentials
        if (isset($sanitized['form_params']) && is_array($sanitized['form_params'])) {
            foreach (['client_id', 'client_secret'] as $credentialKey) {
                if (isset($sanitized['form_params'][$credentialKey])) {
                    $sanitized['form_params'][$credentialKey] = '***REDACTED***';
                }
            }
        }

        // The body may carry customer PII (name / phone / address) - never log it verbatim
        if (isset($sanitized['body'])) {
            $sanitized['body'] = '***REDACTED***';
        }

        return $sanitized;
    }

    /**
     * sanitizeResponse
     *
     * Recursively redact secrets and customer/courier PII from a response payload before it is
     * written to any log. Strips access tokens, tracking URLs, dropoff / pickup / courier data,
     * verification and proof-of-delivery blobs at any nesting depth.
     * @param mixed $responseBody
     * @return mixed
     */
    private function sanitizeResponse(mixed $responseBody): mixed
    {
        if (!is_array($responseBody)) {
            return $responseBody;
        }

        foreach ($responseBody as $key => $value) {
            if (is_string($key) && in_array($key, self::RESPONSE_REDACT_KEYS, true)) {
                $responseBody[$key] = '***REDACTED***';
                continue;
            }
            if (is_array($value)) {
                $responseBody[$key] = $this->sanitizeResponse($value);
            }
        }

        return $responseBody;
    }

    /**
     * sanitizeErrorBody
     *
     * Reduce an Uber error payload to only its code / message for logging. The full body is never
     * logged because error responses (e.g. invalid_params metadata) can echo submitted PII.
     * @param mixed $error
     * @return string
     */
    private function sanitizeErrorBody(mixed $error): string
    {
        if (!is_array($error)) {
            return '***REDACTED***';
        }

        $safe = [];
        foreach (['code', 'message'] as $key) {
            if (isset($error[$key]) && is_scalar($error[$key])) {
                $safe[$key] = $error[$key];
            }
        }

        return $safe === [] ? '***REDACTED***' : (string)json_encode($safe);
    }
}
