<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCA\TeamHub\Exception\LicensingRequestException;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Sends a quote request from Admin → TeamHub → License to the licensing
 * service (v4.14.12).
 *
 * The administrator supplies what a quotation is made out on: whether they
 * want a licence or support only, an e-mail address, the organisation's name,
 * country, address and VAT number, the seats they intend to license, and a
 * comment. This service adds the two things a
 * quotation is priced and bound on, which the administrator is not asked to
 * type: the instance UUID the key will be bound to, and the number of unique
 * team members today. They are added here, on the server, so the browser
 * cannot alter them and the form does not have to show them as fields.
 *
 * The receiver is `portal.doekworks.eu/api/quote-request`, beside the seat
 * report. It files the request in the same `enquiries` table the website's
 * `quote.php` writes to and mails sales, so a request from the app and one
 * from the website land in the same place. Contract:
 * `docs/licensing-requests-contract.md`.
 *
 * The organisation and its VAT number are asked since v4.22.51 (Justin,
 * 2026-12-19; until then only the country was): sales checks the number in
 * VIES before the quotation goes out, because the answer decides whether it
 * carries VAT. The app checks the number's format only and looks nothing up.
 */
class QuoteRequestService {

    public const REQUEST_URL = 'https://portal.doekworks.eu/api/quote-request';

    /** `occ config:app:set teamhub quote_request_url --value https://…` */
    private const CFG_URL_OVERRIDE = 'quote_request_url';

    public const KINDS       = ['licence', 'support'];
    /**
     * The support plan a licence quote asks for (v4.14.12). `none` is the
     * Included level every licence carries; `supported` and `priority` are
     * the paid plans on the website's pricing page. Support only has no plan
     * choice here: it is a plan already.
     */
    public const SUPPORT_PLANS = ['none', 'supported', 'priority'];
    public const MESSAGE_MAX = 2000;
    public const SEATS_MAX   = 100000;
    public const EMAIL_MAX   = 254;
    public const COMPANY_MAX = 255;
    public const ADDRESS_MAX = 500;
    /** Only for a country outside the EU; the patterns below bound the rest. */
    public const VAT_MAX     = 32;

    /**
     * The EU countries, whose VAT numbers VIES can check: the prefix VIES
     * uses and the format after it. Greece is the one whose prefix is not its
     * country code. Northern Ireland (XI) is in VIES too, but its country is
     * GB, where the number is optional and kept as typed.
     *
     * `EU_COUNTRY_CODES` in src/constants/countries.js lists the same
     * countries (tests/js/licenseQuoteForm.test.mjs compares them). The
     * website's quote form has its own copy of the formats, in
     * includes/organisation.php; change both together.
     */
    private const EU_VAT_FORMATS = [
        'AT' => ['AT', 'U\d{8}'],
        'BE' => ['BE', '[01]\d{9}'],
        'BG' => ['BG', '\d{9,10}'],
        'CY' => ['CY', '\d{8}[A-Z]'],
        'CZ' => ['CZ', '\d{8,10}'],
        'DE' => ['DE', '\d{9}'],
        'DK' => ['DK', '\d{8}'],
        'EE' => ['EE', '\d{9}'],
        'ES' => ['ES', '[A-Z0-9]\d{7}[A-Z0-9]'],
        'FI' => ['FI', '\d{8}'],
        'FR' => ['FR', '[A-Z0-9]{2}\d{9}'],
        'GR' => ['EL', '\d{9}'],
        'HR' => ['HR', '\d{11}'],
        'HU' => ['HU', '\d{8}'],
        'IE' => ['IE', '\d[A-Z0-9+*]\d{5}[A-Z]{1,2}'],
        'IT' => ['IT', '\d{11}'],
        'LT' => ['LT', '(?:\d{9}|\d{12})'],
        'LU' => ['LU', '\d{8}'],
        'LV' => ['LV', '\d{11}'],
        'MT' => ['MT', '\d{8}'],
        'NL' => ['NL', '\d{9}B\d{2}'],
        'PL' => ['PL', '\d{10}'],
        'PT' => ['PT', '\d{9}'],
        'RO' => ['RO', '\d{2,10}'],
        'SE' => ['SE', '\d{12}'],
        'SI' => ['SI', '\d{8}'],
        'SK' => ['SK', '\d{10}'],
    ];

    public function __construct(
        private IConfig               $config,
        private LicensingPortalClient $portal,
        private LicenseService        $licenseService,
        private TelemetryService      $telemetryService,
        private LoggerInterface       $logger,
    ) {}

    /**
     * Check and normalise what the administrator typed.
     *
     * Static and pure so every rule is pinned in a unit test. Returns the
     * cleaned fields, or the first failing field's name under `error`. The
     * receiver checks the same rules again; this copy exists so the
     * administrator is told in their own language, before anything leaves.
     *
     * Seats are required for a licence and dropped for support only, which
     * the website's pricing defines as "any size, no seat count". The support
     * plan likewise belongs to a licence only, and defaults to `none`.
     *
     * In the EU a VAT number is required unless the administrator says there
     * is none: an association or a small business may not have one, and must
     * still be able to ask. Elsewhere it is optional and `no_vat_number` is
     * always false, since nothing was asked.
     *
     * @return array{error: string}|array{kind: string, email: string, company: string, country: string, address: string, vat_number: string, no_vat_number: bool, seats: ?int, support_plan: ?string, message: string}
     */
    public static function validate(
        string $kind,
        string $email,
        string $country,
        mixed  $seats,
        string $message,
        string $supportPlan = 'none',
        string $company = '',
        string $address = '',
        string $vatNumber = '',
        bool   $noVatNumber = false,
    ): array {
        $kind = trim($kind);
        if (!in_array($kind, self::KINDS, true)) {
            return ['error' => 'kind'];
        }

        $email = self::cleanEmail($email);
        if ($email === null) {
            return ['error' => 'email'];
        }

        $company = trim((string)preg_replace('/\s+/u', ' ', $company));
        if ($company === '' || mb_strlen($company) > self::COMPANY_MAX) {
            return ['error' => 'company'];
        }

        $country = strtoupper(trim($country));
        if (!preg_match('/^[A-Z]{2}$/', $country)) {
            return ['error' => 'country'];
        }

        $address = trim(str_replace("\r\n", "\n", $address));
        if ($address === '' || mb_strlen($address) > self::ADDRESS_MAX) {
            return ['error' => 'address'];
        }

        $noVatNumber = $noVatNumber && isset(self::EU_VAT_FORMATS[$country]);
        $vatNumber   = $noVatNumber ? '' : self::cleanVatNumber($vatNumber, $country);
        if ($vatNumber === null) {
            return ['error' => 'vat_number'];
        }

        $seatCount = null;
        if ($kind === 'licence') {
            if (is_string($seats)) {
                $seats = trim($seats);
                $seats = ctype_digit($seats) ? (int)$seats : null;
            }
            if (!is_int($seats) || $seats < 1 || $seats > self::SEATS_MAX) {
                return ['error' => 'seats'];
            }
            $seatCount = $seats;
        }

        $plan = null;
        if ($kind === 'licence') {
            $plan = trim($supportPlan) === '' ? 'none' : trim($supportPlan);
            if (!in_array($plan, self::SUPPORT_PLANS, true)) {
                return ['error' => 'support_plan'];
            }
        }

        $message = self::cleanMessage($message);
        if ($message === null) {
            return ['error' => 'message'];
        }

        return [
            'kind'    => $kind,
            'email'   => $email,
            'company' => $company,
            'country' => $country,
            'address' => $address,
            'vat_number'    => $vatNumber,
            'no_vat_number' => $noVatNumber,
            'seats'   => $seatCount,
            'support_plan' => $plan,
            'message' => $message,
        ];
    }

    /** A trimmed address, or null when it is not one. Shared with the trial. */
    public static function cleanEmail(string $email): ?string {
        $email = trim($email);
        if ($email === '' || strlen($email) > self::EMAIL_MAX
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        return $email;
    }

    /**
     * A VAT number as VIES takes it, or null when it cannot be one.
     *
     * For an EU country: without spaces, dots, dashes or slashes, in capitals,
     * with the country prefix added when it was left off. An empty or misshapen
     * one is null; a Dutch Chamber of Commerce number, the usual mistake, has 8
     * digits and fails here. For any other country: trimmed, and '' is fine.
     */
    public static function cleanVatNumber(string $vatNumber, string $country): ?string {
        $format = self::EU_VAT_FORMATS[$country] ?? null;
        if ($format === null) {
            $vatNumber = trim((string)preg_replace('/\s+/u', ' ', $vatNumber));
            return mb_strlen($vatNumber) > self::VAT_MAX ? null : $vatNumber;
        }

        [$prefix, $pattern] = $format;
        $compact = strtoupper((string)preg_replace('#[\s.\-/]+#u', '', $vatNumber));
        // Greeks type either prefix; VIES knows only EL. Taken off before the
        // check, so an incomplete FR123456789 is not read as a number whose
        // own first two characters happen to be FR.
        $number = (string)preg_replace('/^(?:' . $prefix . '|' . $country . ')/', '', $compact);
        return preg_match('/^' . $pattern . '$/D', $number) ? $prefix . $number : null;
    }

    /** A trimmed comment with LF line ends, or null when too long. */
    public static function cleanMessage(string $message): ?string {
        $message = trim(str_replace("\r\n", "\n", $message));
        return mb_strlen($message) > self::MESSAGE_MAX ? null : $message;
    }

    /**
     * Send a validated request. Returns the reference the service filed it
     * under, which the License tab shows so the administrator can quote it.
     *
     * @param array{kind: string, email: string, company: string, country: string, address: string, vat_number: string, no_vat_number: bool, seats: ?int, support_plan: ?string, message: string} $fields
     * @return array{reference: string}
     * @throws LicensingRequestException
     */
    public function send(array $fields): array {
        $answer = $this->portal->post(
            $this->portal->url(self::REQUEST_URL, self::CFG_URL_OVERRIDE),
            $this->buildPayload($fields),
        );

        $ref = $answer['json']['reference'] ?? null;
        if (in_array($answer['code'], [200, 201], true) && is_string($ref) && $ref !== '') {
            return ['reference' => substr($ref, 0, 32)];
        }

        $failure = LicensingPortalClient::failureFor($answer);
        if ($failure->getReason() === 'rejected') {
            $this->logger->warning('[TeamHub][QuoteRequestService] The licensing service refused a field the app accepted: ' . $failure->getMessage(), [
                'app' => Application::APP_ID,
            ]);
        }
        throw $failure;
    }

    /**
     * The body that is posted. Public so the test can pin exactly what leaves
     * the instance: the administrator's own fields, the UUID, the member
     * count and two version strings. No user names, no team names.
     *
     * @param array{kind: string, email: string, company: string, country: string, address: string, vat_number: string, no_vat_number: bool, seats: ?int, support_plan: ?string, message: string} $fields
     */
    public function buildPayload(array $fields): array {
        return [
            'kind'        => $fields['kind'],
            'email'       => $fields['email'],
            'company'     => $fields['company'],
            'country'     => $fields['country'],
            'address'     => $fields['address'],
            'vat_number'  => $fields['vat_number'],
            'no_vat_number' => $fields['no_vat_number'],
            'seats'       => $fields['seats'],
            'support_plan' => $fields['support_plan'],
            'message'     => $fields['message'],
            'uuid'        => $this->licenseService->getInstanceUuid(),
            'members'     => $this->telemetryService->countUniqueTeamMembers(),
            'app_version' => $this->config->getAppValue(Application::APP_ID, 'installed_version', 'unknown'),
            'nc_version'  => (string)$this->config->getSystemValue('version', 'unknown'),
        ];
    }
}
