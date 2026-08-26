<?php
/**
 * @author Improntus Dev Team
 * @copyright Copyright (c) 2024 Improntus (http://www.improntus.com)
 */

declare(strict_types=1);

namespace Improntus\Uber\Model\Cache;

use Improntus\Uber\Helper\Data as UberHelper;
use Improntus\Uber\Model\Cache\Type\Stores as StoresCacheType;
use InvalidArgumentException;
use Magento\Framework\Serialize\SerializerInterface;

/**
 * Read/write access to the cached Uber Direct FindStores responses
 */
class StoresCache
{
    /**
     * @var string
     */
    private const CACHE_KEY_PREFIX = 'uber_find_stores';

    /**
     * @param StoresCacheType $cache
     * @param SerializerInterface $serializer
     * @param UberHelper $helper
     */
    public function __construct(
        private readonly StoresCacheType $cache,
        private readonly SerializerInterface $serializer,
        private readonly UberHelper $helper
    ) {
    }

    /**
     * Return the cached store list, or null when there is no usable entry
     *
     * An empty array is a valid cached value: it means Uber already answered
     * that no store covers this address.
     *
     * @param string $organizationId
     * @param string $address
     * @param int|null $storeId
     * @return array|null
     */
    public function load(string $organizationId, string $address, int|null $storeId = null): array|null
    {
        if (!$this->helper->isStoresCacheEnabled($storeId)) {
            return null;
        }

        $cachedData = $this->cache->load($this->buildCacheKey($organizationId, $address, $storeId));
        if ($cachedData === false) {
            return null;
        }

        try {
            $stores = $this->serializer->unserialize($cachedData);
        } catch (InvalidArgumentException $exception) {
            return null;
        }

        return is_array($stores) ? $stores : null;
    }

    /**
     * Persist a FindStores response, empty results included
     *
     * @param array $stores
     * @param string $organizationId
     * @param string $address
     * @param int|null $storeId
     * @return void
     */
    public function save(array $stores, string $organizationId, string $address, int|null $storeId = null): void
    {
        if (!$this->helper->isStoresCacheEnabled($storeId)) {
            return;
        }

        $this->cache->save(
            $this->serializer->serialize($stores),
            $this->buildCacheKey($organizationId, $address, $storeId),
            [StoresCacheType::CACHE_TAG],
            $this->helper->getStoresCacheLifetime($storeId)
        );
    }

    /**
     * Build the cache key for an organization/address pair
     *
     * The integration mode and the store are part of the key because both change
     * which Uber environment and root organization the address was resolved against.
     * The access token is deliberately excluded: it rotates without affecting the answer.
     *
     * @param string $organizationId
     * @param string $address
     * @param int|null $storeId
     * @return string
     */
    private function buildCacheKey(string $organizationId, string $address, int|null $storeId): string
    {
        $normalizedAddress = preg_replace('/\s+/', ' ', trim(mb_strtolower($address)));

        $keyParts = [
            $organizationId,
            $normalizedAddress ?? '',
            (string)($storeId ?? ''),
            $this->helper->getIntegrationMode($storeId) ? 'live' : 'sandbox',
        ];

        return self::CACHE_KEY_PREFIX . '_' . sha1(implode('|', $keyParts));
    }
}
