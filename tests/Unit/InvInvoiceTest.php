<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TimeSister\Tests\Unit;

use OCA\TimeSister\Db\InvInvoice;
use PHPUnit\Framework\TestCase;

/** The invoice entity writes every NOT NULL column it was given, even a value equal to its default. */
final class InvInvoiceTest extends TestCase {
	public function testEmptyDueDayIsInserted(): void {
		// A reversal has no due day: '' is the default, the insert must still carry `due_on`.
		$row = new InvInvoice();
		$row->setDueOn('');
		$this->assertArrayHasKey('dueOn', $row->getUpdatedFields());
		$this->assertSame('', $row->getDueOn());
		$row = new InvInvoice();
		$row->setDueOn('2026-12-29');
		$this->assertSame('2026-12-29', $row->getDueOn());
		$this->assertArrayHasKey('dueOn', $row->getUpdatedFields());
	}
}
