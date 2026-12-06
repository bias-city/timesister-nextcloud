<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TimeSister\Tests\Unit;

use OCA\TimeSister\Service\ApiException;
use OCA\TimeSister\Service\InvoiceRules;
use OCA\TimeSister\Service\IssueRules;
use OCA\TimeSister\Service\OfficeCostRules;
use OCA\TimeSister\Service\QrReferenceRules;
use OCA\TimeSister\Service\ReceiptRules;
use OCA\TimeSister\Service\RecordValidator;
use PHPUnit\Framework\TestCase;

/** Schema 2 of the office costs (bank accounts), payments with their source, the payment reference, the payout of receipts (0.40.0). */
class PaymentsTest extends TestCase {
	private static function code(callable $fn): string {
		try {
			$fn();
			return 'ok';
		} catch (ApiException $e) {
			return $e->getStatus() . ' ' . ($e->getRuleCode() ?? $e->getErrorCode()) . ($e->toData()['field'] ?? null ? ' ' . $e->toData()['field'] : '');
		}
	}

	private static function obj(string $json): mixed {
		return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
	}

	public function testOfficeCostsSchema2(): void {
		$two = self::obj('{"schema":2,"reserve":5000,"experience_off":["bank"],
			"costs":[{"id":"c-1","name":"Rent","amount":3000,"rhythm":"monthly","from":"2026-01-01","kind":"rent","account":"main"}],
			"accounts":[{"id":"main","name":"Main","role":"main","credit_limit":50000,"balances":[{"date":"2026-10-31","amount":1000,"source":"camt"}]},
			            {"id":"eur","name":"EUR","currency":"EUR","iban_fp":"' . str_repeat('f', 64) . '","role":"savings","balances":[]}]}');
		$this->assertSame('ok', self::code(fn () => RecordValidator::validate('setting', 'office_costs', $two)));
		$bad = static function (callable $f) use ($two): string {
			$x = json_decode(json_encode($two), false);
			$f($x);
			return self::code(fn () => OfficeCostRules::validate($x));
		};
		$this->assertSame('422 invalid accounts[1].role', $bad(fn ($x) => $x->accounts[1]->role = 'cash'));
		$this->assertSame('422 invalid accounts[1].id', $bad(fn ($x) => $x->accounts[1]->id = 'rules'));
		$this->assertSame('422 invalid accounts', $bad(fn ($x) => $x->accounts[1]->id = 'main'));
		$this->assertSame('422 invalid accounts[0].balances[0].source', $bad(fn ($x) => $x->accounts[0]->balances[0]->source = 'fax'));
		$this->assertSame('422 invalid experience_off', $bad(fn ($x) => $x->experience_off = ['coffee']));
		$this->assertSame('422 invalid', $bad(fn ($x) => $x->accounts[0]->iban = 'CH93'));
		// Schema 1 without accounts stays fine – until accounts are stored.
		$one = '{"schema":1,"costs":[],"balances":[{"date":"2026-10-01","amount":5}]}';
		$this->assertSame('ok', self::code(fn () => OfficeCostRules::checkSchema(self::obj($one), $one)));
		$this->assertSame('409 office_costs_schema', self::code(fn () => OfficeCostRules::checkSchema($two, $one)));
		$this->assertSame('ok', self::code(fn () => OfficeCostRules::checkSchema($two, json_encode($two))));
	}

	public function testPaymentsReferenceAndReceipts(): void {
		$d = self::obj('{"payments":[{"date":"2026-10-20","amount":700,"source":"camt","key":"main/R9"},{"date":"2026-10-21","amount":-700,"source":"camt","key":"main/R9","kind":"reversal"},{"date":"2026-10-22","amount":5,"kind":"writeoff"}]}');
		$this->assertSame('ok', self::code(fn () => InvoiceRules::checkPayments($d->payments)));
		$this->assertSame(5.0, InvoiceRules::paymentsSum($d));
		$this->assertTrue(InvoiceRules::fromBank($d));
		foreach (['[{"date":"2026-10-20","amount":-1}]', '[{"date":"2026-10-20","amount":1,"kind":"reversal"}]', '[{"date":"2026-10-20","amount":1,"source":"fax"}]'] as $p) {
			$this->assertSame('422 invalid', self::code(fn () => InvoiceRules::checkPayments(self::obj($p))), $p);
		}
		$this->assertSame(['source' => 'csv', 'key' => 'main/R1', 'kind' => 'reversal'], IssueRules::paymentFrom(self::obj('{"source":"csv","bank_key":"main/R1","payment_kind":"reversal"}')));
		$this->assertSame('422 invalid amount', self::code(fn () => IssueRules::paymentAmount(5, true)));
		$this->assertSame(-5.0, IssueRules::paymentAmount(-5, true));
		// RF: the examples of the norm, and as the Mac app computes it from counter and year.
		$this->assertTrue(QrReferenceRules::isCreditorReference('RF18 5390 0754 7034'));
		$this->assertFalse(QrReferenceRules::isCreditorReference('RF19539007547034'));
		$rf = QrReferenceRules::creditorReference(7, '2026-10-15', 'EUR');
		$this->assertTrue(QrReferenceRules::isCreditorReference((string)$rf));
		$this->assertStringEndsWith('72026', (string)$rf);
		$this->assertNull(QrReferenceRules::creditorReference(7, '2026-10-15', 'USD'));
		$this->assertSame('422 invalid reference', self::code(fn () => InvoiceRules::validate(self::obj('{"project":"d200","budget":"b1","status":"draft","reference":"RN-7"}'))));
		// A receipt's payment: the form, and only Team Admins change it.
		$before = self::obj('{"paid_on":"2026-10-20","bank_key":"main/D1","note":"x"}');
		$after = self::obj('{"paid_on":null,"note":"x"}');
		$this->assertSame([], ReceiptRules::changed($before, $after), 'the payment is no change of the receipt');
		ReceiptRules::keepPayment($before, $after);
		$this->assertSame(['2026-10-20', 'main/D1'], [$after->paid_on, $after->bank_key]);
	}
}
