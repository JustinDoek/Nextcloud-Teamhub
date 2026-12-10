<?php
declare(strict_types=1);

namespace OCA\TeamHub\Exception;

/**
 * A refused call of the Microsoft 365 import API (v4.21.12,
 * `docs/m365-backup-sync.md` § 6.3): a stable code a script can log, the
 * HTTP status it answers with, and an English message for the person
 * reading the log. The code is the contract; the message may change.
 */
class SyncRunException extends \RuntimeException {

    public function __construct(
        private string $errorCode,
        string $message,
        private int $httpStatus = 400,
    ) {
        parent::__construct($message);
    }

    public function getErrorCode(): string {
        return $this->errorCode;
    }

    public function getHttpStatus(): int {
        return $this->httpStatus;
    }
}
