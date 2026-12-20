<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service\OpenProject\Transport;

/**
 * How an API v3 request reaches OpenProject and a decoded body comes back
 * (v4.13.4).
 *
 * ## History
 *
 * Until 4.13.3 the only way was the official `integration_openproject`
 * app's `OpenProjectAPIService::request()` (DESIGN §2.120). 4.13.4 added
 * TeamHub's own transport beside it, because that app lagged a Nextcloud
 * major behind and refuses PATCH, so work packages could not be updated
 * through it (§2.188). 4.22.39 removed the official app's route: the two
 * offered different features to members of the same team (§2.331).
 * {@see DirectTransport} is the one implementation; the interface stays as
 * the seam the tests drive.
 *
 * ## The contract
 *
 * `request()` returns rather than throws: the decoded body on success, or
 * `['error' => string, 'statusCode' => ?int, 'message' => ?string]` on
 * failure. `OpenProjectClient::classifyError()` then turns that into an
 * `OpenProjectException` code, in one place, beside `OpenProjectMessages`.
 *
 * **A transport never throws for an HTTP-level failure.** It may throw only
 * for a programming error. Anything OpenProject or the network did wrong
 * comes back as the error array.
 *
 * One optional key travels on that array, read by `OpenProjectClient` and
 * by nothing else:
 *
 *  - `cause` — the `\Throwable` behind a transport failure, attached to the
 *    `OpenProjectException` as its `previous` so the Nextcloud log keeps
 *    the real stack. It is never read for its message and never shown to
 *    anyone.
 *
 * ## What a transport does not do
 *
 * It does not know about teams, projects, links, caches or the TeamHub
 * module gate. It does not build deep links. It does not decide whether the
 * *user* may see something — that is OpenProject's answer, carried in the
 * body. It is the wire and the credential, and nothing else.
 */
interface IOpenProjectTransport {

    /** TeamHub's own HTTP client and its own credentials. */
    public const ID_DIRECT = 'direct';

    /**
     * Which transport this is, for diagnostics and the capability envelope.
     * One of the `ID_*` constants.
     */
    public function id(): string;

    /**
     * Why this transport cannot be used on this instance, as an
     * `OpenProjectException` code — or null when it can.
     *
     * Deliberately *not* including TeamHub's module gate: that is the
     * client's question, asked once, above the transport. This answers only
     * "is the connection to OpenProject set up".
     *
     * Must be cheap: appconfig and class checks, never an HTTP request. It
     * is called on page loads.
     */
    public function unavailableCode(): ?string;

    /**
     * The OpenProject instance URL this transport talks to, without a
     * trailing slash, or '' when none is configured.
     *
     * **This is the only host that will ever be contacted or linked to.**
     * It is an administrator's input, never a user's.
     */
    public function getHost(): string;

    /** How users authenticate here: 'oauth2' or 'oidc'. */
    public function getAuthMethod(): string;

    /**
     * Has this user a credential this transport can use — as far as can be
     * told without an HTTP request. A `true` is a hint; `users/me` is the
     * proof, and the capability probe is what asks for it.
     */
    public function isUserConnected(string $userId): bool;

    /**
     * Can this transport send that HTTP method at all.
     *
     * Asked before a request is built, so the UI can hide an action the
     * transport cannot perform rather than offer one that fails.
     */
    public function supportsMethod(string $method): bool;

    /**
     * Send one request as `$userId` and return the decoded body, or the
     * error array described in the interface docblock.
     *
     * `$endpoint` is the path under `/api/v3/` — `projects/12`,
     * `work_packages`. For GET, `$params` is the query. For everything else
     * only `$params['body']` is read, and it is an already-encoded JSON
     * string, so `OpenProjectClient` encodes a body in one place.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function request(string $userId, string $endpoint, array $params, string $method): array;
}
