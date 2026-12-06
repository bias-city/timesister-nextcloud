<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TimeSister\Tests\Unit;

use OCA\TimeSister\Capabilities;
use OCA\TimeSister\Db\Record;
use OCA\TimeSister\Db\RecordMapper;
use OCA\TimeSister\Service\AccessPolicy;
use OCA\TimeSister\Service\ApiException;
use OCA\TimeSister\Service\ErrorCode;
use OCA\TimeSister\Service\Json;
use OCA\TimeSister\Service\Membership;
use OCA\TimeSister\Service\QuoteRules;
use OCA\TimeSister\Service\RecordRights;
use OCA\TimeSister\Service\RecordValidator;
use OCA\TimeSister\Service\TenantService;
use OCA\TimeSister\Service\ZipRules;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;

/**
 * Quotes (0.16.0, `quotes: 2`): the record's content with its budget, who
 * reads and writes it (a Lead the quotes naming them or of a project they
 * lead, before and after the write), Members nothing.
 */
class QuoteRulesTest extends TestCase {
	private const KEY = 'q-1a2b3c4d';
	private const QUOTE = ['schema' => 1, 'name' => 'Harbour study', 'status' => 'quoted', 'customer' => 'kanton', 'project' => null,
		'number' => 'OF-2026-007', 'date' => '2026-10-14', 'valid_until' => '2026-11-30', 'accepted_on' => null, 'created_on' => '2026-10-14',
		'leads' => ['pblead'], 'contact' => 'Ms. Example', 'note' => null, 'pdf' => 'https://cloud.example.test/s/offerte.pdf',
		'budget' => ['id' => 'b-q1', 'name' => 'Study', 'currency' => 'CHF', 'cap' => 24000,
			'work_packages' => [['no' => 1, 'name' => 'Concept', 'hours' => 40, 'rate' => 180]]],
		'budget_id' => null, 'hours' => null, 'amount' => null, 'currency' => null, 'created_by' => 'pbadmin'];

	private static function data(array $over = [], array $drop = []): \stdClass {
		$d = array_diff_key(array_merge(self::QUOTE, $over), array_flip($drop));
		$v = Json::decode((string)json_encode($d));
		self::assertInstanceOf(\stdClass::class, $v);
		return $v;
	}

	/** Status and message of an ApiException, or `ok`. */
	private static function outcome(callable $fn): string {
		try {
			$fn();
		} catch (ApiException $e) {
			return $e->getStatus() . ' ' . $e->getMessage();
		}
		return 'ok';
	}

	/** The ApiException, or null when the call passes. */
	private static function outcomeException(callable $fn): ?ApiException {
		try {
			$fn();
		} catch (ApiException $e) {
			return $e;
		}
		return null;
	}

	private static function check(array $over = [], array $drop = [], string $key = self::KEY): string {
		return self::outcome(fn () => RecordValidator::validate('quote', $key, self::data($over, $drop)));
	}

	/** 20.11.2026: in the category model a set `mean_rate` is the fallback for packages without a level (the budget
	 *  computes with it); without one an amount still needs a level with a rate. */
	public function testIssueAcceptsMeanRateAsFallback(): void {
		$settings = Json::decode('{"currency":"CHF","fee_model":"category","levels":[{"id":"b","name":"Kategorie B","rates":[{"from":"2025-01-01","currency":"CHF","rate":197}]}]}');
		self::assertInstanceOf(\stdClass::class, $settings);
		$budget = ['id' => 'b-1', 'fee_model' => 'category', 'mean_rate' => 150, 'work_packages' => [['no' => '1', 'name' => 'Leitung', 'hours' => [40], 'amount' => [6000]]]];
		$d = self::data(['budgets' => [$budget]]);
		$this->assertSame('ok', self::outcome(fn () => QuoteRules::requireComplete($d, $settings, null, '2026-11-20')));
		$budget['mean_rate'] = null;
		$d = self::data(['budgets' => [$budget]]);
		$e = self::outcomeException(fn () => QuoteRules::requireComplete($d, $settings, null, '2026-11-20'));
		$this->assertSame([ErrorCode::AMOUNT_WITHOUT_RATE, 'level'], [$e?->getRuleCode(), $e?->getField()]);
		$budget['work_packages'][0]['level'] = 'b';
		$d = self::data(['budgets' => [$budget]]);
		$this->assertSame('ok', self::outcome(fn () => QuoteRules::requireComplete($d, $settings, null, '2026-11-20')));
	}

	/** 0.27.0 (controlling): the probability 0–100 and the reason when lost. */
	public function testProbabilityAndLostReason(): void {
		$this->assertSame('ok', self::check(['probability' => 60, 'lost_reason' => null]));
		$this->assertSame('ok', self::check(['probability' => null, 'lost_reason' => 'Price']));
		$this->assertSame('ok', self::check(['status' => 'declined', 'lost_reason' => 'Competition – cheaper']));
		$this->assertSame('422 “probability” must be null or an integer from 0 to 100.', self::check(['probability' => 101]));
		$this->assertSame('422 “probability” must be null or an integer from 0 to 100.', self::check(['probability' => 50.5]));
		$this->assertSame('422 “probability” must be null or an integer from 0 to 100.', self::check(['probability' => '60']));
		$this->assertSame('422 “lost_reason” must be text of at most 500 characters.', self::check(['lost_reason' => str_repeat('x', 501)]));
	}

	public function testKindAndKey(): void {
		$this->assertContains('quote', RecordValidator::KINDS);
		$this->assertContains('quote', RecordRights::PER_RECORD);
		$this->assertContains('quote', RecordRights::AGAINST_STORED);
		$this->assertSame('ok', self::check([], [], 'q-00ff99aa'));
		foreach (['q-1A2B3C4D', 'q-1a2b3c4', 'q-1a2b3c4d5', 'q-1a2b3c4g', 'Q-1a2b3c4d', 'quote-1a2b3c4d', 'q1a2b3c4d'] as $k) {
			$this->assertSame('422 The key of a quote is “q-” and 8 lowercase hex digits.', self::check([], [], $k), $k);
		}
		$this->assertSame('400 Invalid key. Allowed are 1–128 characters from A–Z, a–z, 0–9, spaces (not at the start or end) and @ . _ + - \'', self::check([], [], 'q-1a2b/3c4'), 'the general pattern first');
	}

	public function testValidStoredAsSent(): void {
		$r = RecordValidator::validate('quote', self::KEY, self::data(['extra' => ['kept' => true]]));
		$this->assertSame([], $r['accounts']);
		$this->assertStringContainsString('"extra":{"kept":true}', $r['json'], 'other fields pass, as for invoices');
		$this->assertStringContainsString('"work_packages":[{"no":1,"name":"Concept","hours":40,"rate":180}]', $r['json']);
		$this->assertSame('ok', self::check([], ['schema', 'customer', 'project', 'number', 'date', 'valid_until', 'accepted_on', 'created_on',
			'leads', 'contact', 'note', 'pdf', 'budget', 'budget_id', 'hours', 'amount', 'currency', 'created_by']), 'only name and status required');
		$this->assertSame('ok', self::check(['leads' => null, 'customer' => null, 'pdf' => null, 'budget' => null]));
		foreach (['draft', 'quoted', 'negotiation', 'verbal', 'declined'] as $s) {
			$this->assertSame('ok', self::check(['status' => $s]), $s);
		}
		$this->assertSame('ok', self::check(['status' => 'accepted', 'project' => 'd200', 'accepted_on' => '2026-10-20', 'budget_id' => 'b7',
			'hours' => 133.5, 'amount' => 24000, 'currency' => 'CHF']), 'accepted: frozen numbers');
		$r = RecordValidator::validate('quote', self::KEY, self::data(['hours' => 0, 'amount' => 0.0, 'currency' => 'chf']));
		$this->assertStringContainsString('"currency":"CHF"', $r['json'], 'currency upper case');
		$this->assertSame('ok', self::check(['project' => 'd200']), 'assigned to a project before acceptance');
		$this->assertSame('ok', self::check(['note' => "Line one\r\nLine two\twith tab"]));
		$this->assertSame('ok', self::check(['leads' => []]));
		$this->assertSame('ok', self::check(['leads' => array_map(static fn (int $i) => 'p' . $i, range(1, 20))]), '20 leads');
		$this->assertSame('ok', self::check(['leads' => [str_repeat('k', 128), 'pblead', 'unknown.account']]), 'person keys up to 128, unknown accounts allowed');
		$this->assertSame('ok', self::check(['name' => str_repeat('n', 200), 'contact' => str_repeat('c', 200), 'note' => str_repeat('x', 2000)]));
		foreach (['http://localhost:8081/s/abc', 'https://cloud.example.test/remote.php/dav/files/a/Offerte%20Hafen.pdf', 'HTTPS://Example.test/x.pdf',
			'https://bücher.example/x.pdf', 'https://e.test/' . str_repeat('p', 2000 - 15)] as $url) {
			$this->assertSame('ok', self::check(['pdf' => $url]), $url);
		}
	}

	/** 0.32.0 (E1): a draft may be unnamed; the issue and every other status need the name. */
	public function testDraftWithoutName(): void {
		$this->assertSame('ok', self::check(['status' => 'draft', 'name' => '']), 'empty on a draft');
		$this->assertSame('ok', self::check(['status' => 'draft', 'name' => null]), 'null on a draft');
		$this->assertSame('ok', self::check(['status' => 'draft'], ['name']), 'missing on a draft');
		$required = '422 A quote needs a name of 1 to 200 characters from the issue on; only a draft may be unnamed.';
		foreach (['quoted', 'negotiation', 'verbal', 'declined'] as $status) {
			$this->assertSame($required, self::check(['status' => $status, 'name' => '']), $status);
			$this->assertSame($required, self::check(['status' => $status], ['name']), $status . ' missing');
		}
		$this->assertSame($required, self::check(['status' => 'accepted', 'project' => 'd200', 'name' => null]));
		$e = self::outcomeException(fn () => RecordValidator::validate('quote', self::KEY, self::data(['name' => ''])));
		$this->assertSame(['quote_name_required', 'name'], [$e?->getRuleCode(), $e?->getField()]);
		$this->assertSame('422 “name” must be text of 1 to 200 characters.', self::check(['status' => 'draft', 'name' => 7]), 'a bad name on a draft is still a form error');
	}

	public function testInvalidFields(): void {
		$required = '422 A quote needs a name of 1 to 200 characters from the issue on; only a draft may be unnamed.';
		$this->assertSame($required, self::check([], ['name']), 'missing on a quoted quote');
		$this->assertSame($required, self::check(['name' => '']), 'empty on a quoted quote');
		foreach ([['name' => str_repeat('n', 201)], ['name' => "a\nb"], ['name' => 7]] as $i => $over) {
			$this->assertSame('422 “name” must be text of 1 to 200 characters.', self::check($over), (string)$i);
		}
		$status = '422 “status” of a quote is one of draft, quoted, negotiation, verbal, accepted, declined, withdrawn.';
		$this->assertSame($status, self::check([], ['status']));
		$this->assertSame($status, self::check(['status' => 'active']));
		$this->assertSame($status, self::check(['status' => 'Accepted']));
		foreach (['a/b', ' a', 7, '', str_repeat('k', 129)] as $bad) {
			$this->assertSame('422 “customer” must be null or the key of a customer.', self::check(['customer' => $bad]), var_export($bad, true));
			$this->assertSame('422 “project” must be null or the key of a project.', self::check(['project' => $bad]), var_export($bad, true));
		}
		$accepted = '422 An accepted quote needs “project”: the project that took over its budget.';
		$this->assertSame($accepted, self::check(['status' => 'accepted']));
		$this->assertSame($accepted, self::check(['status' => 'accepted'], ['project']));
		foreach (['', str_repeat('x', 65), 12, "OF\n1"] as $n) {
			$this->assertSame('422 “number” must be null or text of 1 to 64 characters.', self::check(['number' => $n]), var_export($n, true));
		}
		foreach (QuoteRules::DAYS as $f) {
			foreach (['14.10.2026', '2026-02-30', 20261014, ''] as $bad) {
				$this->assertSame("422 “{$f}” must be a day in the format YYYY-MM-DD.", self::check([$f => $bad]), $f . ' ' . var_export($bad, true));
			}
		}
		$leads = '422 “leads” must be a list of at most 20 account IDs or person keys.';
		foreach (['pblead', ['a' => 'pblead'], [''], [str_repeat('k', 129)], [7], ["pb\nlead"], array_map(static fn (int $i) => 'p' . $i, range(1, 21))] as $bad) {
			$this->assertSame($leads, self::check(['leads' => $bad]), json_encode($bad));
		}
		$this->assertSame('422 “contact” must be text of at most 200 characters.', self::check(['contact' => str_repeat('c', 201)]));
		$this->assertSame('422 “contact” must be text of at most 200 characters.', self::check(['contact' => "a\nb"]));
		$this->assertSame('422 “note” must be text of at most 2000 characters.', self::check(['note' => str_repeat('x', 2001)]));
		$this->assertSame('422 “note” must be text of at most 2000 characters.', self::check(['note' => "bell\x07"]));
		foreach (['ftp://e.test/x.pdf', 'javascript:alert(1)', '/s/offerte.pdf', 'https://', 'https:///x', 'https://a b', "https://e.test/\x07",
			'file:///etc/passwd', 'e.test/x.pdf', '', 7, 'https://e.test/' . str_repeat('p', 2000 - 14)] as $bad) {
			$this->assertSame('422 “pdf” must be null or an http:// or https:// address of at most 2000 characters.', self::check(['pdf' => $bad]), var_export($bad, true));
		}
		foreach (['422 “budget_id” must be null or text of 1 to 128 characters.' => ['', str_repeat('b', 129), 7, "b\n1"]] as $msg => $bads) {
			foreach ($bads as $bad) {
				$this->assertSame($msg, self::check(['budget_id' => $bad]), var_export($bad, true));
			}
		}
		foreach (['hours', 'amount'] as $f) {
			foreach ([-1, '12', true, [1]] as $bad) {
				$this->assertSame("422 “{$f}” must be null or a number ≥ 0.", self::check([$f => $bad]), $f . ' ' . var_export($bad, true));
			}
		}
		foreach (['CH', 'CHFR', 7] as $bad) {
			$this->assertSame('422 “currency” must be three letters, for example CHF.', self::check(['currency' => $bad]), var_export($bad, true));
		}
		$this->assertSame('422 “created_by” must be text of at most 64 characters.', self::check(['created_by' => str_repeat('x', 65)]));
		$this->assertSame('422 “schema” is invalid.', self::check(['schema' => '1']));
		$this->assertSame('422 “schema” is invalid.', self::check(['schema' => 1001]));
	}

	public function testBudgetAsForProjects(): void {
		$b = static fn (array $over = []): array => ['budget' => array_merge(self::QUOTE['budget'], $over)];
		$id = '422 “budget” must be null or an object with an “id” of 1 to 128 characters.';
		foreach (['b1', [1, 2], ['name' => 'no id']] as $bad) {
			$this->assertSame($id, self::check(['budget' => $bad]), json_encode($bad));
		}
		foreach (['', '  ', 7, null, str_repeat('b', 129), "b\n1"] as $bad) {
			$this->assertSame($id, self::check($b(['id' => $bad])), var_export($bad, true));
		}
		$this->assertSame('ok', self::check($b(['id' => str_repeat('b', 128)])));
		$r = RecordValidator::validate('quote', self::KEY, self::data($b(['currency' => 'eur'])));
		$this->assertStringContainsString('"currency":"EUR"', $r['json'], 'the budget’s currency upper case, as in a project');
		foreach (['CH', 'CHFR', 7] as $bad) {
			$this->assertSame('422 “currency” must be three letters, for example CHF.', self::check($b(['currency' => $bad])), var_export($bad, true));
		}
		$this->assertSame('ok', self::check($b(['cap' => null])));
		$this->assertSame('ok', self::check($b(['cap' => 0.5])));
		foreach ([-1, '12000', true] as $bad) {
			$this->assertSame('422 “cap” must be null or a number ≥ 0.', self::check($b(['cap' => $bad])), var_export($bad, true));
		}
		$this->assertSame('ok', self::check($b(['work_packages' => [['no' => 1, 'rate' => null], ['no' => 2], ['no' => 3, 'rate' => 0]]])));
		foreach ([-1, '180'] as $bad) {
			$this->assertSame('422 “rate” must be a number ≥ 0.', self::check($b(['work_packages' => [['no' => 1, 'rate' => $bad]]])), var_export($bad, true));
		}
		$this->assertSame('ok', self::check($b(['rates' => null])));
		$this->assertSame('ok', self::check($b(['rates' => new \stdClass()])), 'an empty object is a client’s default');
		$this->assertSame('422 “rates” is no longer part of a budget; cost rates live on the person.', self::check($b(['rates' => ['pbuser1' => 120]])));
	}

	/** 0.27.0 (`quotes: 3`): the subtree – `budgets`, `budget_ids`, `project_draft`, the new statuses. */
	public function testSubtree(): void {
		$b1 = self::QUOTE['budget'];
		$b2 = array_merge($b1, ['id' => 'b-q2', 'name' => 'Phase 2', 'currency' => 'eur']);
		$r = RecordValidator::validate('quote', self::KEY, self::data(['budget' => null, 'budgets' => [$b1, $b2],
			'project_draft' => ['code' => 'N400', 'name' => 'School house'], 'currency' => 'eur']));
		$this->assertStringContainsString('"budgets":[{"id":"b-q1"', $r['json']);
		$this->assertStringContainsString('"id":"b-q2","name":"Phase 2","currency":"EUR"', $r['json'], 'each budget checked as a project’s budget');
		$this->assertStringContainsString('"project_draft":{"code":"N400","name":"School house"}', $r['json'], 'the draft stored as sent');
		$this->assertSame('ok', self::check(['budgets' => null, 'budget_ids' => null, 'project_draft' => null]));
		$this->assertSame('ok', self::check(['budgets' => []]), 'an empty list passes – the client keeps at least one');
		// 0.47.0: a quote's budget is checked like a project's – reference blocks included.
		$rl = ['kind' => 'order', 'title' => 'Order', 'value' => 'B-7'];
		$this->assertSame('ok', self::check(['budgets' => [['id' => 'b1', 'reference_blocks' => [['id' => 'rb1', 'default' => true, 'lines' => [$rl]]]]]]));
		$this->assertSame('422 Exactly one reference block of a budget is the default.',
			self::check(['budgets' => [['id' => 'b1', 'reference_blocks' => [['id' => 'rb1', 'default' => true, 'lines' => [$rl]], ['id' => 'rb2', 'default' => true, 'lines' => [$rl]]]]]]));
		$this->assertSame('ok', self::check(['project' => null, 'project_draft' => ['name' => 'Only a name']]), 'the code may be missing');
		$this->assertSame('ok', self::check(['project' => null, 'project_draft' => ['code' => null, 'name' => 'Only a name']]));
		$this->assertSame('ok', self::check(['budget' => null, 'budgets' => array_map(static fn (int $i) => array_merge($b1, ['id' => 'b-' . $i]), range(1, 50))]), '50 budgets');
		$this->assertSame('ok', self::check(['status' => 'accepted', 'project' => 'd200', 'budget' => null, 'budget_ids' => ['b7', 'b8'], 'hours' => 60, 'amount' => 5500, 'currency' => 'EUR']), 'accepted: the ids in the project');
		$list = '422 “budgets” must be null or a list of at most 50 budgets.';
		foreach (['b1', ['id' => 'b1'], 7] as $bad) {
			$this->assertSame($list, self::check(['budgets' => $bad]), json_encode($bad));
		}
		$this->assertSame($list, self::check(['budgets' => array_map(static fn (int $i) => array_merge($b1, ['id' => 'b-' . $i]), range(1, 51))]), '51 budgets');
		$id = '422 “budgets” must be null or an object with an “id” of 1 to 128 characters.';
		$this->assertSame($id, self::check(['budgets' => [$b1, ['name' => 'no id']]]));
		$this->assertSame($id, self::check(['budgets' => [$b1, 'b2']]));
		$this->assertSame('422 “currency” must be three letters, for example CHF.', self::check(['budgets' => [$b1, array_merge($b2, ['currency' => 'EURO'])]]), 'the second budget’s content is checked');
		$this->assertSame('422 “budgets” must not hold the same “id” twice.', self::check(['budgets' => [$b1, $b1]]));
		$ids = '422 “budget_ids” must be null or a list of at most 50 budget ids of 1 to 128 characters.';
		foreach (['b7', ['b7', ''], ['b7', 7], [str_repeat('b', 129)], array_map('strval', range(1, 51))] as $bad) {
			$this->assertSame($ids, self::check(['budget_ids' => $bad]), json_encode($bad));
		}
		$draft = '422 “project_draft” must be null or an object with a “name” of 1 to 200 characters.';
		foreach (['N400', ['code' => 'N400'], ['name' => ''], ['name' => str_repeat('n', 201)], ['name' => "a\nb"], 7] as $bad) {
			$this->assertSame($draft, self::check(['project' => null, 'project_draft' => $bad]), json_encode($bad));
		}
		$code = '422 “project_draft.code” must be null or a code of 1 to 64 characters without spaces, # or dots.';
		foreach (['', 'N 400', '#N400', 'N400.1', str_repeat('N', 65), 7] as $bad) {
			$this->assertSame($code, self::check(['project' => null, 'project_draft' => ['code' => $bad, 'name' => 'X']]), var_export($bad, true));
		}
		$this->assertSame('422 A quote has either “project” or “project_draft”, not both.', self::check(['project' => 'd200', 'project_draft' => ['code' => 'N400', 'name' => 'X']]));
		$this->assertSame(6, (new Capabilities($this->createMock(IAppManager::class)))->getCapabilities()['timesister']['quotes']);
	}

	/** 0.52.0 (`quotes: 6`): one formatting for the issue and its preview – pattern, project key or draft code, customer key. */
	public function testFormatNumber(): void {
		$q = Json::decode('{"project":"d200","customer":"k1"}');
		$draft = Json::decode('{"project":null,"project_draft":{"code":"N410","name":"School"},"customer":"k1"}');
		$this->assertInstanceOf(\stdClass::class, $q);
		$this->assertInstanceOf(\stdClass::class, $draft);
		$this->assertSame('OF-2026-5', QuoteRules::formatNumber(null, $q, 5, 2026), 'default pattern');
		$s = Json::decode('{"quote_number":{"pattern":"{project}/{customer}-{yy}-{no:3}","per_year":true,"start":1}}');
		$this->assertInstanceOf(\stdClass::class, $s);
		$this->assertSame('d200/k1-26-012', QuoteRules::formatNumber($s, $q, 12, 2026));
		$this->assertSame('N410/k1-26-012', QuoteRules::formatNumber($s, $draft, 12, 2026), 'the draft code without a project');
	}

	/** 0.50.0 (`quotes: 5`): `withdrawn`, the day of the decision and the kind of loss. */
	public function testWithdrawn(): void {
		$this->assertSame('ok', self::check(['status' => 'withdrawn', 'decided_on' => '2026-11-18', 'lost_kind' => 'withdrawn', 'lost_reason' => 'Project stopped']));
		$this->assertSame('ok', self::check(['status' => 'declined', 'decided_on' => '2026-11-18', 'lost_kind' => 'withdrawn']), 'an older client’s withdrawn quote');
		$this->assertSame('ok', self::check(['status' => 'declined', 'lost_kind' => null]));
		$this->assertSame('422 “decided_on” must be a day in the format YYYY-MM-DD.', self::check(['decided_on' => '18.11.2026']));
		foreach (['lost', '', 7] as $bad) {
			$this->assertSame('422 “lost_kind” is null or one of declined, withdrawn.', self::check(['lost_kind' => $bad]), var_export($bad, true));
		}
	}

	public function testLimits(): void {
		$wp = static fn (int $n): array => ['budget' => array_merge(self::QUOTE['budget'],
			['work_packages' => array_map(static fn (int $i) => ['no' => $i, 'name' => str_repeat('w', 1000), 'rate' => 100], range(1, $n))])];
		$this->assertSame('ok', self::check($wp(400)), 'a large budget fits');
		$this->assertGreaterThan(RecordValidator::MAX_DATA_BYTES, strlen((string)json_encode($wp(400))), '… more than other kinds may hold');
		$this->assertSame('413 A quote may be at most 768 KB.', self::check($wp(800)));
	}

	public function testLeadRule(): void {
		$own = ['lea', 'p-lea'];
		$led = ['d200' => true];
		$named = self::data(['leads' => ['lea']]);
		$viaPerson = self::data(['leads' => ['p-lea']]);
		$ofProject = self::data(['leads' => [], 'project' => 'd200']);
		$accepted = self::data(['leads' => null, 'status' => 'accepted', 'project' => 'd200']);
		$other = self::data(['leads' => ['luca'], 'project' => 'x9']);
		$nobody = self::data(['leads' => null]);
		$this->assertTrue(QuoteRules::leadReads($named, $own, $led));
		$this->assertTrue(QuoteRules::leadReads($viaPerson, $own, $led), 'a person key in leads, as for a project');
		$this->assertTrue(QuoteRules::leadReads($ofProject, $own, $led));
		$this->assertFalse(QuoteRules::leadReads($other, $own, $led));
		$this->assertFalse(QuoteRules::leadReads($nobody, $own, $led));
		$this->assertFalse(QuoteRules::leadReads(null, $own, $led));

		$w = static fn (?\stdClass $before, ?\stdClass $after): string => self::outcome(fn () => QuoteRules::requireLeadWrite($before, $after, $own, $led));
		$this->assertSame('ok', $w(null, $named), 'create a quote naming themselves');
		$this->assertSame('ok', $w(null, $viaPerson));
		$this->assertSame('ok', $w($named, $named), 'change it');
		$this->assertSame('ok', $w($named, null), 'delete it');
		$this->assertSame('ok', $w($named, $ofProject), 'hand it to a project they lead');
		$this->assertSame('ok', $w($ofProject, $accepted), 'accept it on their project');
		$msg = '403 Only Team Admins and the quote’s or project’s Leads write quotes.';
		$this->assertSame($msg, $w(null, $other), 'create one for others');
		$this->assertSame($msg, $w(null, $nobody), 'create one naming nobody');
		$this->assertSame($msg, $w($named, $other), 'give it away: they would no longer read it');
		$this->assertSame($msg, $w($other, $named), 'take over one they do not read');
		$this->assertSame($msg, $w($other, null), 'delete one they do not read');
	}

	/**
	 * RecordRights with the active projects each account leads (as
	 * TenantService::leadOf would give them).
	 *
	 * @param array<string,list<string>> $led
	 */
	private static function rights(array $led): RecordRights {
		$team = (new \ReflectionClass(TenantService::class))->newInstanceWithoutConstructor();
		$byUid = [];
		foreach ($led as $uid => $keys) {
			$byUid[$uid] = array_map(static fn (string $k) => ['kind' => 'project', 'key' => $k, 'code' => null, 'name' => $k], $keys);
		}
		(new \ReflectionProperty(TenantService::class, 'leads'))->setValue($team, [1 => $byUid]);
		$records = (new \ReflectionClass(RecordMapper::class))->newInstanceWithoutConstructor();
		return new RecordRights(new AccessPolicy(), $team, $records);
	}

	private static function record(\stdClass $d, bool $tombstone = false): Record {
		$r = new Record();
		$r->setKind('quote');
		$r->setRkey(self::KEY);
		$r->setData(Json::encode($d));
		$r->setDeleted($tombstone ? 1 : 0);
		return $r;
	}

	public function testRightsPerRole(): void {
		$rights = self::rights(['lea' => ['d200'], 'luca' => ['x9']]);
		$admin = new Membership('petra', 1, 'admin');
		$lea = new Membership('lea', 1, 'lead');
		$luca = new Membership('luca', 1, 'lead');
		$mia = new Membership('mia', 1, 'user');
		$own = ['petra' => ['petra'], 'lea' => ['lea', 'p-lea'], 'luca' => ['luca'], 'mia' => ['mia']];
		$read = static fn (Membership $m, ?Record $r): bool => $rights->canRead($m, 'quote', self::KEY, [], $own[$m->uid], $r);
		$named = self::record(self::data(['leads' => ['lea', 'mia']]));

		$this->assertTrue($read($admin, $named));
		$this->assertTrue($read($admin, null), 'Team Admin: not there is 404, not 403');
		$this->assertTrue($read($lea, $named), 'named in leads');
		$this->assertTrue($read($lea, self::record(self::data(['leads' => ['p-lea']]))), 'named by their person key');
		$this->assertTrue($read($lea, self::record(self::data(['leads' => [], 'project' => 'd200']))), 'Lead of the assigned project');
		$this->assertTrue($read($lea, self::record(self::data(['leads' => ['lea']]), true)), 'also the tombstone, by its kept data');
		$this->assertFalse($read($lea, null), 'unknown key: 403, existence not revealed');
		$this->assertFalse($read($luca, $named), 'another Lead');
		$this->assertTrue($read($luca, self::record(self::data(['project' => 'x9']))), 'until it is assigned to their project');
		$this->assertFalse($read($mia, $named), 'a Member sees no quotes, even named in leads');

		$code = static function (callable $fn): string {
			try {
				$fn();
			} catch (ApiException $e) {
				return $e->getStatus() . ' ' . $e->getErrorCode();
			}
			return 'ok';
		};
		$this->assertSame('ok', $code(fn () => $rights->requireWrite($admin, 'quote', self::KEY)));
		$this->assertSame('ok', $code(fn () => $rights->requireWrite($lea, 'quote', self::KEY)), 'a Lead passes the first check');
		$this->assertSame('403 Only Team Admins and the quote’s or project’s Leads write quotes.', self::outcome(fn () => $rights->requireWrite($mia, 'quote', self::KEY)));

		$mine = Json::encode(self::data(['leads' => ['lea']]));
		$others = Json::encode(self::data(['leads' => ['luca']]));
		$this->assertSame('ok', $code(fn () => $rights->requireQuoteWrite($admin, null, $others, $own['petra'])), 'Team Admin writes any');
		$this->assertSame('ok', $code(fn () => $rights->requireQuoteWrite($admin, self::record(self::data(['leads' => ['luca']])), null, $own['petra'])));
		$this->assertSame('ok', $code(fn () => $rights->requireQuoteWrite($lea, null, $mine, $own['lea'])));
		$this->assertSame('ok', $code(fn () => $rights->requireQuoteWrite($lea, $named, null, $own['lea'])));
		$this->assertSame('403 forbidden', $code(fn () => $rights->requireQuoteWrite($lea, $named, $others, $own['lea'])), 'before yes, after no');
		$this->assertSame('403 forbidden', $code(fn () => $rights->requireQuoteWrite($luca, $named, $others, $own['luca'])), 'before no, after yes');
		$this->assertSame('403 forbidden', $code(fn () => $rights->requireQuoteWrite($lea, self::record(self::data(['leads' => ['luca']]), true), $mine, $own['lea'])), 'the tombstone of another’s quote');

		$w = static fn (string $kind): \stdClass => (object)['kind' => $kind, 'key' => 'k'];
		$this->assertTrue(RecordRights::perRecordOnly([$w('quote'), $w('invoice')]), 'a Lead batches quotes');
		$this->assertFalse(RecordRights::perRecordOnly([$w('quote'), $w('project')]));
	}

	/** 0.32.0: texts and attachments as written by the client; `issued` and `documents` are the server's. */
	public function testTextsAttachmentsAndIssued(): void {
		$this->assertSame('ok', self::check(['texts' => ['greeting' => 'Sehr geehrte Damen und Herren', 'intro' => "Gerne\nofferieren wir", 'closing' => null, 'footer' => 'Muster'], 'attachments' => "Honorarofferte\nTerminplan"]));
		$this->assertSame('ok', self::check(['texts' => null, 'attachments' => null]));
		$this->assertSame('422 “texts” must be null or an object with greeting, intro, closing, footer.', self::check(['texts' => 'x']));
		$this->assertSame('422 “texts” has an unknown field “subject”; allowed are greeting, intro, closing, footer.', self::check(['texts' => ['subject' => 'x']]));
		$this->assertSame('422 “texts.intro” must be text of at most 4000 characters.', self::check(['texts' => ['intro' => str_repeat('x', 4001)]]));
		$this->assertSame('422 “attachments” must be text of at most 2000 characters.', self::check(['attachments' => str_repeat('x', 2001)]));
		$this->assertSame('422 “issued” is set by the server when the quote is issued.', self::check(['issued' => 'x']));

		// The frozen copy on issue: the offered part, never the live negotiation.
		$d = (object)['status' => 'draft', 'currency' => 'chf', 'customer' => 'gemeinde-muster', 'project' => null, 'project_draft' => (object)['code' => 'N410', 'name' => 'Schulhaus'],
			'budgets' => [(object)['id' => 'b1', 'name' => 'Vorprojekt', 'currency' => 'CHF']], 'texts' => (object)['greeting' => 'Hi'], 'attachments' => 'Plan'];
		$i = QuoteRules::issuedCopy($d, '2026-10-29T13:05:00Z', 'pblead', 'OF-2026-012', '2026-10-29', '2026-12-15', 184.0, 33120.0, ['key' => 'gemeinde-muster', 'name' => 'Gemeinde Muster']);
		$this->assertSame('{"at":"2026-10-29T13:05:00Z","by":"pblead","number":"OF-2026-012","date":"2026-10-29","valid_until":"2026-12-15","currency":"chf","hours":184.0,"amount":33120.0,'
			. '"customer":{"key":"gemeinde-muster","name":"Gemeinde Muster"},"project":null,"project_draft":{"code":"N410","name":"Schulhaus"},'
			. '"budgets":[{"id":"b1","name":"Vorprojekt","currency":"CHF"}],"texts":{"greeting":"Hi"},"attachments":"Plan","references":null}', json_encode($i, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
		// 0.47.0: the reference lines the client sent with the issue, frozen as kind/title/value.
		$refs = QuoteRules::issueBody((object)['references' => [(object)['kind' => 'order', 'title' => ' Order ', 'value' => 'B-7', 'note' => 'x']]], 0)['references'];
		$j = QuoteRules::issuedCopy($d, '2026-10-29T13:05:00Z', 'pblead', 'OF-2026-012', '2026-10-29', null, null, null, ['key' => null, 'name' => null], $refs);
		$this->assertSame([['kind' => 'order', 'title' => 'Order', 'value' => 'B-7']], $j->references);
		$this->assertSame('422 “references” must be null or a list of at most 6 reference lines.',
			self::outcome(static fn () => QuoteRules::issueBody((object)['references' => array_fill(0, 7, (object)['title' => 'a', 'value' => 'b'])], 0)));
		$this->assertTrue(QuoteRules::isIssued((object)['number' => 'OF-1', 'issued' => $i]));
		$this->assertFalse(QuoteRules::isIssued((object)['number' => 'OF-1']));

		// A client's write keeps the server's fields; number and `issued` of an issued quote are frozen.
		$before = (object)['number' => 'OF-1', 'issued' => $i, 'documents' => [(object)['kind' => 'sent']], 'document' => (object)['path' => 'p']];
		$after = (object)['number' => 'OF-1', 'status' => 'negotiation', 'documents' => [], 'issued' => json_decode(json_encode($i))];
		QuoteRules::keepServerFields($before, $after);
		$this->assertSame(['sent'], array_map(static fn (\stdClass $x): string => $x->kind, $after->documents));
		$this->assertSame('p', $after->document->path);
		$this->assertSame('negotiation', $after->status);
		foreach ([
			[(object)['number' => 'OF-2', 'status' => 'quoted'], 'number'],
			[(object)['number' => 'OF-1', 'issued' => (object)['number' => 'OF-9']], 'issued'],
		] as [$bad, $field]) {
			try {
				QuoteRules::keepServerFields($before, $bad);
				$this->fail($field);
			} catch (ApiException $e) {
				$this->assertSame([409, 'quote_issued_frozen', $field], [$e->getStatus(), $e->getRuleCode(), $e->getField()]);
			}
		}
		try {
			QuoteRules::keepServerFields(null, (object)['issued' => (object)['number' => 'x']]);
			$this->fail('issued on a draft');
		} catch (ApiException $e) {
			$this->assertSame('quote_issued_frozen', $e->getRuleCode());
		}
		$fresh = (object)['number' => null, 'document' => (object)['path' => 'x'], 'documents' => [1]];
		QuoteRules::keepServerFields(null, $fresh);
		$this->assertFalse(property_exists($fresh, 'document') || property_exists($fresh, 'documents'), 'a new quote carries no server fields');

		// The request of the issue and the document kinds and names.
		$this->assertSame(['date' => '2026-10-29', 'valid_until' => '2026-12-15', 'hours' => 184.0, 'amount' => 33120.5, 'references' => null], QuoteRules::issueBody((object)['date' => '2026-10-29', 'valid_until' => '2026-12-15', 'hours' => 184, 'amount' => 33120.504], 0));
		$this->assertSame('1970-01-01', QuoteRules::issueBody(new \stdClass(), 0)['date']);
		$this->assertStringStartsWith('422', self::outcome(static fn () => QuoteRules::issueBody((object)['hours' => -1], 0)));
		$this->assertStringStartsWith('422', self::outcome(static fn () => QuoteRules::issueBody((object)['date' => 'today'], 0)));
		$this->assertSame('sent', QuoteRules::addedKind('sent'));
		$this->assertStringStartsWith('422', self::outcome(static fn () => QuoteRules::addedKind('timesister')));
		$this->assertSame('timesister', QuoteRules::readKind(null));
		$this->assertSame('signed', QuoteRules::readKind('signed'));
		$this->assertSame('2026-10-29_OF-2026-012_Gemeinde-Muster.pdf', QuoteRules::documentName('2026-10-29', 'OF-2026-012', 'Gemeinde Muster', 'timesister'));
		$this->assertSame('2026-10-29_OF-2026-012_Gemeinde-Muster_gesendet.pdf', QuoteRules::documentName('2026-10-29', 'OF-2026-012', 'Gemeinde Muster', 'sent'));
		$this->assertSame('2026-10-29_OF-2026-012_Gemeinde-Muster_unterschrieben.pdf', QuoteRules::documentName('2026-10-29', 'OF-2026-012', 'Gemeinde Muster', 'signed'));
		$this->assertSame(10, QuoteRules::DOCUMENTS_MAX);
		try {
			QuoteRules::requireLead(false, (object)['leads' => ['other']], ['me'], []);
			$this->fail('a Lead not named');
		} catch (ApiException $e) {
			$this->assertSame([403, 'quote_lead_only'], [$e->getStatus(), $e->getRuleCode()]);
		}
		QuoteRules::requireLead(false, (object)['leads' => ['me']], ['me'], []);
		QuoteRules::requireLead(true, null, [], []);
	}

	public function testNamesAny(): void {
		$raw = Json::encode(self::data(['leads' => ['p-lea', 'luca']]));
		$this->assertTrue(QuoteRules::namesAny($raw, ['p-lea' => true]));
		$this->assertFalse(QuoteRules::namesAny($raw, ['lea' => true]));
		$this->assertFalse(QuoteRules::namesAny(Json::encode(self::data(['leads' => null])), ['lea' => true]));
		$this->assertFalse(QuoteRules::namesAny(null, ['lea' => true]));
	}

	public function testCapabilityAndZip(): void {
		$cap = (new Capabilities($this->createMock(IAppManager::class)))->getCapabilities()['timesister'];
		$this->assertSame(6, $cap['quotes'], 'texts, attachments, issue since 0.32.0; withdrawn since 0.50.0; next-number since 0.52.0');
		$this->assertSame(1, $cap['quote_documents']);
		$mapped = ZipRules::mapData(self::data(), ['pblead' => 'lea', 'pbadmin' => 'petra']);
		$this->assertInstanceOf(\stdClass::class, $mapped);
		$this->assertSame(['lea'], $mapped->leads, 'a team ZIP moved to other accounts: the leads follow');
		$this->assertSame('petra', $mapped->created_by);
	}
}
