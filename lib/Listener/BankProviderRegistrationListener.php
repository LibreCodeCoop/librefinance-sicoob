<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Listener;

use OCA\LibreFinance\Domain\Banking\Connector\BankConnector;
use OCA\LibreFinance\Domain\Banking\Providers\BankTimeZoneInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent;
use OCA\LibreFinanceSicoob\AppInfo\Application;
use OCA\LibreFinanceSicoob\Provider\SicoobConnector;
use OCA\LibreFinanceSicoob\Provider\SicoobOAuthStatementReader;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/** @template-implements IEventListener<RegisterBankProvidersEvent> */
final class BankProviderRegistrationListener implements IEventListener {
    public function __construct(private LoggerInterface $logger) {
    }

    public function handle(Event $event): void {
        if (!$event instanceof RegisterBankProvidersEvent) {
            return;
        }
        // The kit with bank calendars (core 0.18.74+): an older core gets no provider, and says so.
        if (!class_exists(BankConnector::class) || !is_subclass_of(BankConnector::class, BankTimeZoneInterface::class)) {
            // A core without the bank connector kit: register nothing rather than break the event.
            $this->logger->error('Sicoob connector needs a LibreFinance core with the bank connector kit (0.18.74 or later)', ['app' => Application::APP_ID]);
            return;
        }
        // Reader per authorized context from the scoped OAuth2/mTLS resolver, bound to the
        // operator-authorized providerAccountRef. Absent credentials, a null or foreign
        // account reference and invalid windows fail closed with core provider codes.
        $event->register(SicoobConnector::create(
            static fn (BankConnectionContext $context) => SicoobOAuthStatementReader::forAuthorizedContext($context)));
    }
}
