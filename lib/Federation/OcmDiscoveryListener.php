<?php
declare(strict_types=1);

namespace OCA\TeamHub\Federation;

use OCA\TeamHub\Service\FederatedTeamService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\OCM\Events\LocalOCMDiscoveryEvent;

/**
 * Tells other servers, through this server's OCM discovery document, that
 * TeamHub here answers federated team calls (v4.22.16, DESIGN §2.325).
 *
 * Only while the administrator's *Teams from other servers* switch is on: a
 * server that does not federate teams does not advertise that it does. The
 * member's server asks for the capability by name, so a server without it
 * is refused there before any call is made.
 *
 * @template-implements IEventListener<LocalOCMDiscoveryEvent>
 */
class OcmDiscoveryListener implements IEventListener {

    public function __construct(
        private FederatedTeamService $federatedTeams,
    ) {
    }

    public function handle(Event $event): void {
        if (!$event instanceof LocalOCMDiscoveryEvent || !$this->federatedTeams->isEnabled()) {
            return;
        }
        $event->addCapability(OcmEndpointListener::CAPABILITY);
    }
}
