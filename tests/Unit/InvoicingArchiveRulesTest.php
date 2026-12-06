<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TimeSister\Tests\Unit;

use OCA\TimeSister\Db\InvHour;
use OCA\TimeSister\Db\InvInvoice;
use OCA\TimeSister\Db\InvLedger;
use OCA\TimeSister\Service\ApiException;
use OCA\TimeSister\Service\InvoicingArchiveRules as R;
use OCA\TimeSister\Service\LedgerRules;
use PHPUnit\Framework\TestCase;

final class InvoicingArchiveRulesTest extends TestCase {
	/** @return list<array<string,mixed>> a chain of two entries for invoice 7 */
	private static function ledger(): array {
		$out = [];
		$prev = '';
		foreach ([[1, 'issued'], [2, 'paid']] as [$seq, $action]) {
			$payload = LedgerRules::canonical(['number' => '2026-0001', 'action' => $action]);
			$ph = LedgerRules::payloadHash($payload);
			$hash = LedgerRules::entryHash($seq, '2026-12-04T11:00:00Z', 'anna', $action, '2026-0001', $ph, $prev);
			$out[] = ['seq' => $seq, 'at' => '2026-12-04T11:00:00Z', 'actor' => 'anna', 'action' => $action, 'invoice_id' => 7,
				'number' => '2026-0001', 'payload' => $payload, 'payload_hash' => $ph, 'prev_hash' => $prev, 'hash' => $hash];
			$prev = $hash;
		}
		return $out;
	}

	/** @return array<string,mixed> */
	private static function file(): array {
		return R::pack(
			[['id' => 7, 'tenant_id' => 3, 'rkey' => 'inv-a', 'number' => '2026-0001', 'status' => 'paid', 'issued_by' => 'anna', 'paid_by' => 'anna', 'pdf_file_id' => 99]],
			self::ledger(),
			[['id' => 1, 'tenant_id' => 3, 'invoice_id' => 7, 'uid' => 'anna', 'event_uid' => 'e1', 'start' => '2026-12-02T13:00:00', 'hours' => '2.00', 'rate' => '150.00', 'amount' => '300.00', 'code' => 'D200', 'category' => null, 'level' => 'architektin']],
			[['id' => 1, 'tenant_id' => 3, 'name' => 'invoice:2026', 'last_no' => 1, 'modified_at' => 1796383911]],
		);
	}

	public function testPackKeepsOnlyTravellingColumns(): void {
		$f = self::file();
		$this->assertSame(R::VERSION, $f['version']);
		$this->assertSame(7, $f['invoices'][0]['id']);
		$this->assertArrayNotHasKey('tenant_id', $f['invoices'][0]);
		$this->assertArrayNotHasKey('pdf_file_id', $f['invoices'][0], 'file ids belong to the old server');
		$this->assertArrayNotHasKey('id', $f['hours'][0]);
		$this->assertSame(['name' => 'invoice:2026', 'last_no' => 1, 'modified_at' => 1796383911], $f['counters'][0]);
	}

	public function testCheckAcceptsWhatPackWroteAndTheChainHolds(): void {
		$d = R::check(json_decode(json_encode(self::file(), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR));
		$this->assertCount(1, $d['invoices']);
		$this->assertCount(2, $d['ledger']);
		$this->assertTrue(R::chainHolds($d['ledger']));
		$d['ledger'][1]['number'] = '2026-0002';
		$this->assertFalse(R::chainHolds($d['ledger']), 'a changed entry breaks the chain');
	}

	public function testCheckRefusesWhatDoesNotFit(): void {
		$cases = [];
		$cases['version'] = ['version' => 2] + self::file();
		$f = self::file();
		$f['hours'][0]['invoice_id'] = 8;
		$cases['hours of an unknown invoice'] = $f;
		$f = self::file();
		$f['ledger'][0]['invoice_id'] = 8;
		$cases['ledger entry of an unknown invoice'] = $f;
		$f = self::file();
		$f['invoices'][0]['positions_json'] = ['x'];
		$cases['a nested value'] = $f;
		$f = self::file();
		$f['invoices'][] = $f['invoices'][0];
		$cases['an invoice id twice'] = $f;
		foreach ($cases as $name => $case) {
			try {
				R::check($case);
				$this->fail($name . ' must be refused');
			} catch (ApiException $e) {
				$this->assertSame(422, $e->getStatus(), $name);
			}
		}
	}

	public function testObstacle(): void {
		$l = self::ledger();
		$head = $l[1]['hash'];
		$this->assertNull(R::obstacle($l, 1, true, 0, 0, 0, null), 'a team without invoicing takes it');
		$this->assertSame('empty', R::obstacle([], 0, true, 0, 0, 0, null));
		$this->assertSame('chain_broken', R::obstacle($l, 1, false, 0, 0, 0, null));
		$this->assertSame('same', R::obstacle($l, 1, true, 2, 1, 1, $head));
		$this->assertSame('target_has_invoicing', R::obstacle($l, 1, true, 1, 1, 1, 'other'));
		$this->assertSame('target_has_invoicing', R::obstacle($l, 1, true, 0, 0, 1, null), 'a counter alone is invoicing: numbers were given');
	}

	public function testMapAccountsLeavesTheChainAlone(): void {
		$d = R::mapAccounts(R::check(self::file()), ['anna' => 'aadler']);
		$this->assertSame('aadler', $d['invoices'][0]['issued_by']);
		$this->assertSame('aadler', $d['hours'][0]['uid']);
		$this->assertSame('anna', $d['ledger'][0]['actor'], 'the actor is hashed');
		$this->assertTrue(R::chainHolds($d['ledger']));
		$this->assertSame('anna', R::mapAccounts(R::check(self::file()), ['anna' => null])['hours'][0]['uid'], 'without an account the old name stays');
	}

	/** A column added to an entity must be added to the travelling columns (or left out on purpose here). */
	public function testEveryEntityColumnTravels(): void {
		$local = ['id', 'tenantId', 'pdfFileId', 'xmlFileId'];
		foreach ([[InvInvoice::class, R::INVOICE_COLUMNS], [InvLedger::class, R::LEDGER_COLUMNS], [InvHour::class, R::HOUR_COLUMNS]] as [$class, $columns]) {
			foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_PROTECTED) as $p) {
				if ($p->getDeclaringClass()->getName() !== $class || in_array($p->getName(), $local, true)) {
					continue;
				}
				$column = strtolower((string)preg_replace('/[A-Z]/', '_$0', $p->getName()));
				$this->assertContains($column, $columns, $class . '::$' . $p->getName());
			}
		}
	}
}
