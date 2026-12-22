<?php
/**
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace Vetter\Blocklist\Model;

use Magento\Framework\App\Area;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\HttpFactory as ResponseFactory;
use Magento\Framework\App\Response\HttpInterface;
use Magento\Framework\App\State;
use Magento\Backend\Model\Auth\Session as AdminSession;
use Magento\Framework\Escaper;

/**
 * Decides whether a request is refused and builds the 403 response.
 *
 * "Logins and forms": (a) login pages on any method (customer login, create
 * account, forgot/reset password, and the admin login screen) plus (b) every
 * request whose method is not GET, HEAD or OPTIONS, anywhere (storefront, admin,
 * REST, SOAP, GraphQL). "Whole site": every request.
 */
class Guard
{
    /** A list that could not be refreshed for this long stops blocking. */
    public const MAX_AGE = 604800;

    /** Refresh lazily when the stored list is older than this ... */
    public const LAZY_AFTER = 7200;

    /** ... at most once per this many seconds. */
    public const LAZY_INTERVAL = 300;

    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    private const LOGIN_PATH = '#(^|/)customer/account/(login|loginpost|create|createpost|forgotpassword'
        . '|forgotpasswordpost|createpassword|resetpasswordpost)(/|$)#i';

    /**
     * @var Config
     */
    private $config;

    /**
     * @var Storage
     */
    private $storage;

    /**
     * @var ClientIp
     */
    private $clientIp;

    /**
     * @var State
     */
    private $state;

    /**
     * @var ResponseFactory
     */
    private $responseFactory;

    /**
     * @var Escaper
     */
    private $escaper;

    /**
     * @var AdminSession
     */
    private $adminSession;

    /**
     * @var Updater
     */
    private $updater;

    /**
     * @var bool
     */
    private $lazyQueued = false;

    /**
     * @param Config $config
     * @param Storage $storage
     * @param ClientIp $clientIp
     * @param State $state
     * @param ResponseFactory $responseFactory
     * @param Escaper $escaper
     * @param AdminSession $adminSession Proxy (see etc/di.xml): loaded only when needed
     * @param Updater $updater Proxy (see etc/di.xml): loaded only for a lazy refresh
     */
    public function __construct(
        Config $config,
        Storage $storage,
        ClientIp $clientIp,
        State $state,
        ResponseFactory $responseFactory,
        Escaper $escaper,
        AdminSession $adminSession,
        Updater $updater
    ) {
        $this->config = $config;
        $this->storage = $storage;
        $this->clientIp = $clientIp;
        $this->state = $state;
        $this->responseFactory = $responseFactory;
        $this->escaper = $escaper;
        $this->adminSession = $adminSession;
        $this->updater = $updater;
    }

    /**
     * Return a 403 response when the request must be refused, null otherwise.
     *
     * @param RequestInterface $request
     * @return HttpInterface|null
     */
    public function check(RequestInterface $request): ?HttpInterface
    {
        if (!$this->config->isEnabled()) {
            return null;
        }
        $this->maybeQueueLazyRefresh();

        $area = $this->getArea();
        $adminOnly = false;
        if (!$this->config->isWholeSite() && !$this->isUnsafeMethod($request)) {
            if ($area === Area::AREA_ADMINHTML) {
                $adminOnly = true; // GET in admin: refuse only while the login screen is shown
            } elseif (!($area === Area::AREA_FRONTEND && $this->isLoginPage($request))) {
                return null;
            }
        }

        $ip = $this->clientIp->getClientIp();
        if (!$this->isListed($ip)) {
            return null;
        }
        if ($adminOnly && $this->isAdminLoggedIn()) {
            return null;
        }

        $this->storage->incrementCounter();
        return $this->buildResponse($ip);
    }

    /**
     * Is $ip refused by the current list (not local, not allowed, list fresh)?
     *
     * @param string $ip
     * @return bool
     */
    public function isListed(string $ip): bool
    {
        if (!VetterList::isIp($ip) || VetterList::isLocal($ip)) {
            return false;
        }
        if (time() - $this->storage->getLastGoodCheck() > self::MAX_AGE) {
            return false; // fail open: the list is too old to trust
        }
        if (!VetterList::contains($this->storage->getPacked(), $ip)) {
            return false;
        }
        return !$this->isAllowed($ip);
    }

    /**
     * Is $ip on the owner's allow list?
     *
     * @param string $ip
     * @return bool
     */
    public function isAllowed(string $ip): bool
    {
        $allow = $this->config->getAllowList();
        return trim($allow) !== '' && VetterList::contains(VetterList::packText($allow), $ip);
    }

    /**
     * Is $ip in the stored list at all (ignoring the allow list and age)?
     *
     * @param string $ip
     * @return bool
     */
    public function isInList(string $ip): bool
    {
        return VetterList::isIp($ip) && VetterList::contains($this->storage->getPacked(), $ip);
    }

    /**
     * Build the plain 403 page.
     *
     * @param string $ip
     * @return HttpInterface
     */
    private function buildResponse(string $ip): HttpInterface
    {
        $ipHtml = $this->escaper->escapeHtml($ip);
        $body = "<!DOCTYPE html>\n<html><head><meta charset=\"utf-8\"><title>Access denied</title>"
            . "<meta name=\"robots\" content=\"noindex\"></head><body>\n"
            . "<h1>Access denied</h1>\n"
            . '<p>Your IP address (' . $ipHtml . ') is on the Vetter blocklist used by this site.</p>' . "\n"
            . '<p>If you think this is a mistake, check it at <a href="https://vetter.sh">https://vetter.sh</a>'
            . ' and email <a href="mailto:delist@vetter.sh">delist@vetter.sh</a>.</p>' . "\n"
            . "</body></html>\n";

        $response = $this->responseFactory->create();
        $response->setHttpResponseCode(403);
        $response->setHeader('Content-Type', 'text/html; charset=utf-8', true);
        $response->setHeader('Cache-Control', 'no-store', true);
        $response->setHeader('X-Robots-Tag', 'noindex', true);
        $response->setHeader('X-Content-Type-Options', 'nosniff', true);
        $response->setBody($body);
        // Skips the page cache response plugin (no vary cookie, nothing cacheable).
        $response->setMetadata('NotCacheable', true);
        return $response;
    }

    /**
     * Is the request method anything other than GET, HEAD or OPTIONS?
     *
     * @param RequestInterface $request
     * @return bool
     */
    private function isUnsafeMethod(RequestInterface $request): bool
    {
        $method = method_exists($request, 'getMethod') ? strtoupper((string) $request->getMethod()) : 'GET';
        return !in_array($method, self::SAFE_METHODS, true);
    }

    /**
     * Customer login, create account and password pages.
     *
     * @param RequestInterface $request
     * @return bool
     */
    private function isLoginPage(RequestInterface $request): bool
    {
        $path = method_exists($request, 'getPathInfo') ? (string) $request->getPathInfo() : '';
        return $path !== '' && preg_match(self::LOGIN_PATH, $path) === 1;
    }

    /**
     * Is an admin user signed in? Loaded only for listed addresses in the admin area.
     *
     * @return bool
     */
    private function isAdminLoggedIn(): bool
    {
        try {
            return (bool) $this->adminSession->isLoggedIn();
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Current area code, '' when not set.
     *
     * @return string
     */
    private function getArea(): string
    {
        try {
            return (string) $this->state->getAreaCode();
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * When cron has not refreshed the list for 2 hours, refresh after the response is sent.
     *
     * @return void
     */
    private function maybeQueueLazyRefresh(): void
    {
        if ($this->lazyQueued || time() - $this->storage->getLastGoodCheck() < self::LAZY_AFTER) {
            return;
        }
        $this->lazyQueued = true;
        if (!$this->storage->claimLazySlot(self::LAZY_INTERVAL)) {
            return;
        }
        $updater = $this->updater;
        // Refresh after the response has been sent, so no visitor waits for the download.
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        register_shutdown_function(static function () use ($updater) {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            try {
                $updater->refresh();
            } catch (\Throwable $e) {
                return;
            }
        });
    }
}
