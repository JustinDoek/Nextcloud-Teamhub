<?php
declare(strict_types=1);

namespace OCA\TeamHub\Middleware;

use OCA\TeamHub\Attribute\LicenceFree;
use OCA\TeamHub\Attribute\RequiresLicence;
use OCA\TeamHub\Exception\LicenseGateException;
use OCA\TeamHub\Service\LicensedFeatures;
use OCA\TeamHub\Service\LicenseService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;

/**
 * Enforces `#[RequiresLicence]` (v4.21.9, `docs/licensing-model-2026-12.md`).
 *
 * Runs for every TeamHub route, and costs a reflection lookup on the ones
 * without the attribute. The licence is read only when a route carries it.
 * `LicenseService::getStatus()` is memoised per request, so a controller
 * that asks again pays nothing.
 */
class LicenceMiddleware extends Middleware {

    public function __construct(
        private LicensedFeatures $features,
        private LicenseService   $licenseService,
    ) {}

    public function beforeController($controller, $methodName): void {
        $gate = self::gateFor($controller, $methodName);
        if ($gate === null || $this->features->isLicensed()) {
            return;
        }
        throw new LicenseGateException(
            $this->licenseService->getEnforcementLevel(),
            $gate->feature . ' needs a TeamHub licence.',
        );
    }

    public function afterException($controller, $methodName, \Exception $exception): Response {
        if ($exception instanceof LicenseGateException && self::gateFor($controller, $methodName) !== null) {
            return new JSONResponse([
                'error'            => $exception->getMessage(),
                'licenseGate'      => true,
                'enforcementLevel' => $exception->getEnforcementLevel(),
            ], Http::STATUS_FORBIDDEN);
        }
        throw $exception;
    }

    /**
     * The gate on this route, or null. A method's own attribute wins over the
     * class's; `#[LicenceFree]` on the method lifts the class's.
     */
    public static function gateFor(object $controller, string $methodName): ?RequiresLicence {
        try {
            $method = new \ReflectionMethod($controller, $methodName);
        } catch (\ReflectionException) {
            return null;
        }
        if ($method->getAttributes(LicenceFree::class) !== []) {
            return null;
        }
        $own = $method->getAttributes(RequiresLicence::class);
        if ($own !== []) {
            return $own[0]->newInstance();
        }
        $class = (new \ReflectionClass($controller))->getAttributes(RequiresLicence::class);
        return $class !== [] ? $class[0]->newInstance() : null;
    }
}
