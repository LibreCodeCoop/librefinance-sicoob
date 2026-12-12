<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Listener;

use OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinanceSicoob\Provider\SicoobOAuthStatementReader;
use OCA\LibreFinanceSicoob\Provider\SicoobProvider;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/** @template-implements IEventListener<Event> */
final class BankProviderRegistrationListener implements IEventListener {
    public function handle(Event $event): void {
        if (!$event instanceof RegisterBankProvidersEvent) {
            return;
        }
        // Reader per authorized context from the scoped OAuth2/mTLS resolver, bound to the
        // operator-authorized providerAccountRef. Absent credentials, a null or foreign
        // account reference and invalid windows fail closed with core provider codes.
        $event->register(new SicoobProvider(
            static fn(BankConnectionContext $context) => SicoobOAuthStatementReader::forAuthorizedContext($context),
            true,
        ));
    }
}
