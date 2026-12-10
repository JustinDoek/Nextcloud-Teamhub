<?php
declare(strict_types=1);

namespace OCA\TeamHub\Attribute;

/**
 * The route needs a TeamHub licence in force (v4.21.9). On a controller
 * class it covers every route of the class; `#[LicenceFree]` exempts one.
 *
 * `LicenceMiddleware` enforces it before the controller runs and answers
 * 403 `{ error, licenseGate: true, enforcementLevel }`, the shape
 * `ExceptionResponseTrait` gives a `LicenseGateException`, so the client
 * treats it like every other licence refusal.
 *
 * The licence only. A module the administrator switched off is the
 * controller's own business, as it was before.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class RequiresLicence {

    /** @param string $feature Named in the refusal, e.g. 'People'. */
    public function __construct(
        public readonly string $feature = 'This feature',
    ) {}
}
