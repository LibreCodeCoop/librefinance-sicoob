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
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\PixProviderInterface;
use OCA\LibreFinanceSicoob\Provider\SicoobBalanceProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobChargeProvider;
use OCA\LibreFinanceSicoob\Provider\SicoobOAuthStatementReader;
use OCA\LibreFinanceSicoob\Provider\SicoobPixPaymentProvider;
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
        // Each optional core capability is a decorator on the previous one, registered only where the
        // installed core offers its interface, in the order the core gained them: Pix (received list
        // and refunds), current balance, charges and outgoing Pix. Exactly one object is registered and
        // it implements every capability interface of the chain it ends.
        if (!interface_exists(PixProviderInterface::class)) {
            $event->register($statements);
            return;
        }
        $pix = new SicoobPixProvider($statements, $resolver);
        if (!interface_exists(BalanceProviderInterface::class)) {
            $event->register($pix);
            return;
        }
        $balance = new SicoobBalanceProvider($pix, $resolver);
        if (!interface_exists(ChargeProviderInterface::class)) {
            $event->register($balance);
            return;
        }
        $charges = new SicoobChargeProvider($balance, $resolver);
        $event->register(interface_exists(OutboundPaymentProviderInterface::class)
            ? new SicoobPixPaymentProvider($charges, $resolver)
            : $charges);
    }
}
