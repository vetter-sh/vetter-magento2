<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Plugin;

use Magento\Framework\App\FrontControllerInterface;
use Magento\Framework\App\RequestInterface;
use Vetter\Blocklist\Model\Guard;

/**
 * Runs before routing in every web area: storefront, admin, REST, SOAP and GraphQL.
 *
 * Declared with a very low sortOrder so it wraps the built-in full page cache
 * plugin: a listed address is refused before a cached page could be served.
 */
class FrontControllerPlugin
{
    /**
     * @var Guard
     */
    private $guard;

    /**
     * @param Guard $guard
     */
    public function __construct(Guard $guard)
    {
        $this->guard = $guard;
    }

    /**
     * Refuse listed addresses before the request is dispatched.
     *
     * @param FrontControllerInterface $subject
     * @param callable $proceed
     * @param RequestInterface $request
     * @return mixed
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundDispatch(FrontControllerInterface $subject, callable $proceed, RequestInterface $request)
    {
        try {
            $refused = $this->guard->check($request);
        } catch (\Throwable $e) {
            $refused = null; // fail open: never take the store down
        }
        return $refused ?? $proceed($request);
    }
}
