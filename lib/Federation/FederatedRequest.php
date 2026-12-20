<?php
declare(strict_types=1);

namespace OCA\TeamHub\Federation;

use OCP\IRequest;

/**
 * The request a controller sees when {@see FederationGateway} runs it for a
 * member on another server (v4.22.16, DESIGN §2.325).
 *
 * The HTTP request on this server is the signed OCM call, whose body is the
 * envelope (`protocol`, `sender`, `teamId`, `method`, `path`, `query`,
 * `body`). A controller that reads `$this->request->getParam('subject')`
 * must see the call the member made, not the envelope, so this hands out the
 * forwarded method and parameters and leaves everything else to the real
 * request.
 *
 * There is no browser behind it: the CSRF and cookie checks pass because the
 * request was signed by the member's server, which core verified before the
 * gateway saw it; uploads and cookies are absent.
 */
final class FederatedRequest implements IRequest {

    /**
     * @param array<string, mixed> $params the forwarded query, body and URL parameters
     */
    public function __construct(
        private IRequest $inner,
        private string $method,
        private string $path,
        private array $params,
    ) {
    }

    public function getHeader(string $name): string {
        return $this->inner->getHeader($name);
    }

    public function getParam(string $key, $default = null) {
        return array_key_exists($key, $this->params) ? $this->params[$key] : $default;
    }

    public function getParams(): array {
        return $this->params;
    }

    public function getMethod(): string {
        return $this->method;
    }

    public function getUploadedFile(string $key) {
        return null;
    }

    public function getEnv(string $key) {
        return $this->inner->getEnv($key);
    }

    public function getCookie(string $key) {
        return null;
    }

    public function passesCSRFCheck(): bool {
        return true;
    }

    public function passesStrictCookieCheck(): bool {
        return true;
    }

    public function passesLaxCookieCheck(): bool {
        return true;
    }

    public function getId(): string {
        return $this->inner->getId();
    }

    public function getRemoteAddress(): string {
        return $this->inner->getRemoteAddress();
    }

    public function getServerProtocol(): string {
        return $this->inner->getServerProtocol();
    }

    public function getHttpProtocol(): string {
        return $this->inner->getHttpProtocol();
    }

    public function getRequestUri(): string {
        return $this->path;
    }

    public function getRawPathInfo(): string {
        return $this->path;
    }

    public function getPathInfo() {
        return $this->path;
    }

    public function getScriptName(): string {
        return $this->inner->getScriptName();
    }

    public function isUserAgent(array $agent): bool {
        return false;
    }

    public function getInsecureServerHost(): string {
        return $this->inner->getInsecureServerHost();
    }

    public function getServerHost(): string {
        return $this->inner->getServerHost();
    }

    public function throwDecodingExceptionIfAny(): void {
    }

    public function getFormat(): ?string {
        return 'json';
    }
}
