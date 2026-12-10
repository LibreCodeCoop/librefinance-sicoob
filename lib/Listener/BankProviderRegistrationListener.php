<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Listener;

use OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent;
use OCA\LibreFinanceSicoob\Provider\SicoobProvider;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/** @template-implements IEventListener<Event> */
final class BankProviderRegistrationListener implements IEventListener {
    public function handle(Event $event): void {
        if (!$event instanceof RegisterBankProvidersEvent) {
            return;
        }
        // No reader is configured by this app: every fetch fails closed until an
        // authorized synchronization worker supplies a scoped read-only reader.
        $event->register(new SicoobProvider(static fn() => null));
    }
}
