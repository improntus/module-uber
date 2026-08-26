<?php
/**
 * @author Improntus Dev Team
 * @copyright Copyright (c) 2024 Improntus (http://www.improntus.com)
 */

declare(strict_types=1);

namespace Improntus\Uber\Model\Cache\Type;

use Magento\Framework\App\Cache\Type\FrontendPool;
use Magento\Framework\Cache\Frontend\Decorator\TagScope;

/**
 * Cache type for Uber Direct FindStores responses
 */
class Stores extends TagScope
{
    /**
     * @var string
     */
    public const TYPE_IDENTIFIER = 'uber_stores';

    /**
     * @var string
     */
    public const CACHE_TAG = 'UBER_STORES';

    /**
     * @param FrontendPool $cacheFrontendPool
     */
    public function __construct(FrontendPool $cacheFrontendPool)
    {
        parent::__construct($cacheFrontendPool->get(self::TYPE_IDENTIFIER), self::CACHE_TAG);
    }
}
