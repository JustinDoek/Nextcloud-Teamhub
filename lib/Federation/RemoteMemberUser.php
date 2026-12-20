<?php
declare(strict_types=1);

namespace OCA\TeamHub\Federation;

use OCP\IImage;
use OCP\IUser;
use OCP\UserInterface;

/**
 * A member from another server, acting on this server for the length of one
 * signed federation request (v4.22.16, DESIGN §2.325).
 *
 * `FederationGateway` sets it with `IUserSession::setVolatileActiveUser()`,
 * runs one allowlisted controller method and restores the previous user. So
 * every module's own permission check runs unchanged, as this server's code,
 * against this person: that is how the owner maps a viewer from another
 * server onto a member of its team.
 *
 * The uid is the full cloud id (`alice@dev.example.org`), never the bare uid,
 * so it can never be mistaken for an account on this server.
 * `MemberService::getMemberLevelFromDb()` recognises it through
 * {@see remoteUserId()} and {@see instance()} and reads the member row that
 * carries that server; every other lookup filters on this server's own rows
 * and finds nothing, which refuses rather than grants.
 *
 * It has no backend, no home, no password and no email. Anything that would
 * write to an account answers false or does nothing.
 */
final class RemoteMemberUser implements IUser {

    public function __construct(
        private string $cloudId,
        private string $remoteUserId,
        private string $instance,
        private string $displayName,
    ) {
    }

    /** The uid on the member's own server. */
    public function remoteUserId(): string {
        return $this->remoteUserId;
    }

    /** The member's server, as Circles stores it in `circles_member.instance`. */
    public function instance(): string {
        return $this->instance;
    }

    public function getUID(): string {
        return $this->cloudId;
    }

    public function getDisplayName(): string {
        return $this->displayName !== '' ? $this->displayName : $this->cloudId;
    }

    public function setDisplayName(string $displayName): bool {
        return false;
    }

    public function getLastLogin(): int {
        return 0;
    }

    public function getFirstLogin(): int {
        return 0;
    }

    public function updateLastLoginTimestamp(): bool {
        return false;
    }

    public function delete(): bool {
        return false;
    }

    public function setPassword($password, $recoveryPassword = null): bool {
        return false;
    }

    public function getPasswordHash(): ?string {
        return null;
    }

    public function setPasswordHash(string $passwordHash): bool {
        return false;
    }

    public function getHome(): string {
        return '';
    }

    public function getBackendClassName(): string {
        return 'TeamHubRemoteMember';
    }

    public function getBackend(): ?UserInterface {
        return null;
    }

    public function canChangeAvatar(): bool {
        return false;
    }

    public function canChangePassword(): bool {
        return false;
    }

    public function canChangeDisplayName(): bool {
        return false;
    }

    public function canChangeEmail(): bool {
        return false;
    }

    public function canEditProperty(string $property): bool {
        return false;
    }

    public function isEnabled(): bool {
        return true;
    }

    public function setEnabled(bool $enabled = true): void {
    }

    public function getEMailAddress(): ?string {
        return null;
    }

    public function getSystemEMailAddress(): ?string {
        return null;
    }

    public function getPrimaryEMailAddress(): ?string {
        return null;
    }

    public function getAvatarImage($size): ?IImage {
        return null;
    }

    public function getCloudId() {
        return $this->cloudId;
    }

    public function setEMailAddress($mailAddress): void {
    }

    public function setSystemEMailAddress(string $mailAddress): void {
    }

    public function setPrimaryEMailAddress(string $mailAddress): void {
    }

    public function getQuota(): string {
        return '0 B';
    }

    public function getQuotaBytes(): int|float {
        return 0;
    }

    public function setQuota($quota): void {
    }

    public function getManagerUids(): array {
        return [];
    }

    public function setManagerUids(array $uids): void {
    }
}
