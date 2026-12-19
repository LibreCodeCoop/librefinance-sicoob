<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Listener;

use OCA\LibreFinance\Domain\Banking\Providers\BalanceProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PixProviderInterface;
use OCA\LibreFinanceSicoob\Provider\SicoobBalanceProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobChargeProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobOAuthStatementReader;
use OCA\LibreFinanceSicoob\Provider\SicoobPixProvider;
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
        $resolver = static fn(BankConnectionContext $context) => SicoobOAuthStatementReader::forAuthorizedContext($context);
        $statements = new SicoobProvider($resolver, true);
        // Pix (received list and refunds), the current balance and charges only where the installed
        // core offers those capabilities.
        if (!interface_exists(PixProviderInterface::class)) {
            $event->register($statements);
            return;
        }
        $pix = new SicoobPixProvider($statements, $resolver);
        if (!interface_exists(BalanceProviderInterface::class)) {
            $event->register($pix);
            return;
        }
        // Charges (Pix cob/cobv and boleto) on top of the balance capability, when the core offers them.
        $balance = new SicoobBalanceProvider($pix, $resolver);
        $event->register(interface_exists(ChargeProviderInterface::class) ? new SicoobChargeProvider($balance, $resolver) : $balance);
    }
}
