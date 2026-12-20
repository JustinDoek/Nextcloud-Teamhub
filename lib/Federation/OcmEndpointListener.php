<?php
declare(strict_types=1);

namespace OCA\TeamHub\Federation;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\OCM\Events\OCMEndpointRequestEvent;

/**
 * Receives the signed calls another server's TeamHub makes to
 * `/ocm/teamhub/…` and answers them through {@see FederationGateway}
 * (v4.22.16, DESIGN §2.325). Core's OCM controller has already checked the
 * signature; `getRemote()` is the verified origin, or null when the call was
 * not signed, which the gateway refuses.
 *
 * @template-implements IEventListener<OCMEndpointRequestEvent>
 */
class OcmEndpointListener implements IEventListener {

    public const CAPABILITY = 'teamhub';

    public function __construct(
        private FederationGateway $gateway,
    ) {
    }

    public function handle(Event $event): void {
        if (!$event instanceof OCMEndpointRequestEvent || $event->getRequestedCapability() !== self::CAPABILITY) {
            return;
        }
        $event->setResponse($this->gateway->handle(
            $event->getUsedMethod(),
            $event->getPath(),
            $event->getPayload(),
            $event->getRemote(),
        ));
    }
}
