<?php
declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\AppInfo\Application;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs a Circles call as the circle's owner, or in a Circles super session,
 * and puts the signed-in user's own Circles session back afterwards (4.22.8).
 *
 * Why the owner. Circles checks its own rights on every circle change: an edit
 * or a config change needs an initiator who is an admin of the circle
 * (`CircleEdit::verify()`, `CircleConfig::verify()`, read on Circles 35.0.0).
 * TeamHub's rules are wider: a moderator may edit the description, an admin of
 * the governing team may edit a sub-team, and a Nextcloud administrator may
 * act on a team they are not in. TeamHub checks its own rule first; the call
 * then goes to Circles with the team's owner as initiator, which is what
 * Circles' own occ commands do (`CirclesManager::startOccSession('', …, $circleId)`).
 *
 * Why put the session back. `CirclesManager::stopSession()` clears the
 * current Circles user for the rest of the request. A later Circles call in
 * the same request that expects the signed-in user would then find none.
 */
class CirclesActingSession {

    public function __construct(
        private ContainerInterface $container,
        private IUserSession       $userSession,
        private LoggerInterface    $logger,
    ) {}

    /**
     * @template T
     * @param callable():T $call
     * @return T
     */
    public function asOwner(string $circleId, callable $call): mixed {
        $manager = $this->manager();
        try {
            $manager->startOccSession('', \OCA\Circles\Model\Member::TYPE_SINGLE, $circleId);
            return $call();
        } finally {
            $this->restore($manager);
        }
    }

    /**
     * A Circles super session, for the calls that demand one
     * (`CirclesManager::flagAsAppManaged()`).
     *
     * @template T
     * @param callable():T $call
     * @return T
     */
    public function asSuperSession(callable $call): mixed {
        $manager = $this->manager();
        try {
            $manager->startSuperSession();
            return $call();
        } finally {
            $this->restore($manager);
        }
    }

    /** Circles' internal circle service, for the edit calls CirclesManager does not expose. */
    public function circleService(): object {
        return $this->container->get(\OCA\Circles\Service\CircleService::class);
    }

    public function manager(): object {
        return $this->container->get(\OCA\Circles\CirclesManager::class);
    }

    private function restore(object $manager): void {
        $manager->stopSession();
        if ($this->userSession->getUser() === null) {
            return;
        }
        try {
            $manager->startSession();
        } catch (\Throwable $e) {
            // The call itself is done; a later Circles call in this request
            // starts its own session or reports its own error.
            $this->logger->debug('[TeamHub][CirclesActingSession] could not restore the user session', [
                'error' => $e->getMessage(), 'app' => Application::APP_ID,
            ]);
        }
    }
}
