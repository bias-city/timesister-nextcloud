<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TimeSister\Tests\Unit;

use OCA\TimeSister\Service\ApiException;
use OCA\TimeSister\Service\Json;
use OCA\TimeSister\Service\ProjectRules;
use OCA\TimeSister\Service\RecordValidator;
use PHPUnit\Framework\TestCase;

/** Quotes (0.16.0): status, codes, from_quote, team, currency and work package rates of a project record. */
class ProjectRulesTest extends TestCase {
	private static function obj(string $json): \stdClass {
		$o = Json::decode($json);
		self::assertInstanceOf(\stdClass::class, $o);
		return $o;
	}

	/** '' when fine, otherwise the status and the message. */
	private static function outcome(callable $fn): string {
		try {
			$fn();
		} catch (ApiException $e) {
			return $e->getStatus() . ' ' . $e->getText()->text();
		}
		return '';
	}

	/** @param array<string,mixed> $fields */
	private static function rec(array $fields): string {
		return (string)json_encode($fields);
	}

	private static function validate(string $json): string {
		return self::outcome(static fn () => ProjectRules::validate(self::obj($json)));
	}

	public function testStatus(): void {
		foreach (['draft', 'quoted', 'declined', 'active', 'running', 'paused', 'completed', 'archived', ' Quoted ', 'aktiv', 'archiviert', '', null] as $s) {
			$this->assertSame('', self::validate(self::rec(['id' => 'p', 'codes' => ['P'], 'status' => $s])), var_export($s, true));
		}
		$this->assertSame('', self::validate('{"id":"p","codes":["P"]}'));
		foreach (['offered', 'done', 7, true, []] as $s) {
			$this->assertStringStartsWith('422 Unknown project status. Allowed: draft, quoted, declined, active, running, paused, completed, archived.', self::validate(self::rec(['id' => 'p', 'codes' => ['P'], 'status' => $s])), var_export($s, true));
		}
	}

	/** A quote needs no code; from active on (also with no status) exactly one. */
	public function testCodesWhileAQuote(): void {
		foreach (['draft', 'quoted', 'declined', ' Draft '] as $s) {
			$this->assertSame('', self::validate(self::rec(['id' => 'p', 'status' => $s])), "$s without codes");
			$this->assertSame('', self::validate(self::rec(['id' => 'p', 'status' => $s, 'codes' => []])), "$s with codes []");
			$this->assertSame('', self::validate(self::rec(['id' => 'p', 'status' => $s, 'codes' => [''], 'subprojects' => []])), "$s with an empty code");
			$this->assertSame('', self::validate(self::rec(['id' => 'p', 'status' => $s, 'codes' => ['Q']])), "$s with one code");
			$this->assertSame('422 A project has exactly one code; parts go into “subprojects”.', self::validate(self::rec(['id' => 'p', 'status' => $s, 'codes' => ['Q', 'R']])), "$s with two codes");
		}
		foreach (['active', 'running', 'paused', 'completed', 'archived', 'aktiv', '', null] as $s) {
			$this->assertSame('422 An active project needs a code.', self::validate(self::rec(['id' => 'p', 'status' => $s])), var_export($s, true) . ' without codes');
			$this->assertSame('422 An active project needs a code.', self::validate(self::rec(['id' => 'p', 'status' => $s, 'codes' => []])), var_export($s, true) . ' with codes []');
			$this->assertSame('422 An active project needs a code.', self::validate(self::rec(['id' => 'p', 'status' => $s, 'codes' => ['', ' ']])), var_export($s, true) . ' with empty codes');
			$this->assertSame('', self::validate(self::rec(['id' => 'p', 'status' => $s, 'codes' => ['P']])), var_export($s, true) . ' with one code');
		}
		$this->assertSame('422 An active project needs a code.', self::validate('{"id":"p"}'), 'no status, no codes');
		$this->assertSame('422 An active project needs a code.', self::validate('{"id":"p","codes":"P"}'), 'codes not a list');
		$this->assertTrue(ProjectRules::isPreliminary('quoted'));
		$this->assertFalse(ProjectRules::isPreliminary('active'));
		$this->assertFalse(ProjectRules::isPreliminary(null));
		$this->assertFalse(ProjectRules::isPreliminary(''));
	}

	/** Set once a quote, kept in every status; only the shape is checked. */
	public function testFromQuote(): void {
		foreach ([true, false, null] as $v) {
			$this->assertSame('', self::validate(self::rec(['id' => 'p', 'status' => 'draft', 'from_quote' => $v])), var_export($v, true));
			$this->assertSame('', self::validate(self::rec(['id' => 'p', 'status' => 'active', 'codes' => ['P'], 'from_quote' => $v])), var_export($v, true) . ' active');
		}
		$this->assertSame('', self::validate('{"id":"p","status":"draft"}'), 'missing is fine');
		foreach (['true', 1, 0, [], 'yes'] as $v) {
			$this->assertSame('422 “from_quote” must be true, false or null.', self::validate(self::rec(['id' => 'p', 'status' => 'draft', 'from_quote' => $v])), var_export($v, true));
		}
		$d = self::obj('{"id":"p","status":"active","codes":["P"],"from_quote":true}');
		ProjectRules::validate($d);
		$this->assertTrue($d->from_quote, 'kept as it is');
	}

	/** The validated team as JSON, or the error. */
	private static function team(string $team): string {
		$d = self::obj('{"id":"p","status":"draft","team":' . $team . '}');
		$err = self::outcome(static fn () => ProjectRules::validate($d));
		return $err !== '' ? $err : (string)json_encode($d->team, JSON_UNESCAPED_UNICODE);
	}

	public function testTeamShapeAndDuplicates(): void {
		$this->assertSame('[{"user":"ann","role":"member"},{"user":"bob","role":"member"}]', self::team('["ann","bob","ann"]'), 'strings become members, duplicates removed');
		$d = self::obj('{"id":"p","status":"draft","team":null}');
		ProjectRules::validate($d);
		$this->assertNull($d->team);
		$this->assertSame('[]', self::team('[]'));
		foreach (['"ann"', '{"a":1}', '[7]', '[["ann"]]', '[true]', '[null]'] as $bad) {
			$this->assertSame('422 “team” must be a list of entries with “user” and “role”.', self::team($bad), $bad);
		}
		$many = array_map(static fn (int $i) => "u$i", range(1, 101));
		$this->assertSame('422 A team of a project holds at most 100 people.', self::validate(self::rec(['id' => 'p', 'status' => 'draft', 'team' => $many])));
		$this->assertSame('', self::validate(self::rec(['id' => 'p', 'status' => 'draft', 'team' => array_merge(array_slice($many, 0, 100), ['u1'])])), 'duplicates do not count');
	}

	/** Roles (0.16.0): member, sparring, support, qa; missing or null is member. */
	public function testTeamRoles(): void {
		$this->assertSame('[{"user":"ann","role":"qa"},{"user":"bob","role":"member"},{"user":"cid","role":"sparring"},{"user":"dan","role":"support"}]',
			self::team('[{"user":"ann","role":"qa"},{"user":"bob","role":"member"},{"user":"cid","role":"sparring"},{"user":"dan","role":"support"}]'));
		$this->assertSame('[{"user":"ann","role":"member"},{"user":"bob","role":"member"},{"user":"cid","role":"member"}]',
			self::team('[{"user":"ann"},{"user":"bob","role":null},"cid"]'), 'role missing or null, a string: member');
		$this->assertSame('[{"user":"ann","role":"qa"}]', self::team('[{"user":"ann","role":"qa","name":"Ann","hours":3}]'), 'other fields dropped');
		$this->assertSame('[{"user":"ann","role":"sparring"},{"user":"bob","role":"member"}]',
			self::team('[{"user":"ann","role":"sparring"},"bob","ann",{"user":"ann","role":"qa"}]'), 'the first entry of a user wins');
		foreach (['"lead"', '"addon"', '"QA"', '""', '7', '["qa"]'] as $role) {
			$this->assertSame('422 “role” in “team” is member, sparring, support or qa.', self::team('[{"user":"ann","role":' . $role . '}]'), $role);
		}
		foreach (['[{"role":"qa"}]', '[{"user":null}]', '[{"user":""}]', '[{"user":7}]', '[""]', '["' . str_repeat('a', 65) . '"]'] as $bad) {
			$this->assertSame('422 “user” in “team” must be a user ID.', self::team($bad), $bad);
		}
	}

	public function testTeamMembers(): void {
		$members = ['ann', 'bob'];
		$this->assertSame('', self::outcome(static fn () => ProjectRules::requireTeamMembers(self::obj('{"team":["ann","bob"]}'), $members)));
		$this->assertSame('', self::outcome(static fn () => ProjectRules::requireTeamMembers(self::obj('{"team":[{"user":"ann","role":"qa"},"bob"]}'), $members)));
		$this->assertSame('', self::outcome(static fn () => ProjectRules::requireTeamMembers(self::obj('{"id":"p"}'), $members)));
		$this->assertSame('', self::outcome(static fn () => ProjectRules::requireTeamMembers('not an object', $members)));
		$this->assertSame('', self::outcome(static fn () => ProjectRules::requireTeamMembers(self::obj('{"team":[7,{"role":"qa"},{"user":["x"]}]}'), $members)), 'a wrong shape is left to validate');
		$this->assertSame('422 Not members of this team: cid, dan.', self::outcome(static fn () => ProjectRules::requireTeamMembers(self::obj('{"team":["ann","cid","dan"]}'), $members)));
		$this->assertSame('422 Not members of this team: cid, dan.',
			self::outcome(static fn () => ProjectRules::requireTeamMembers(self::obj('{"team":[{"user":"cid","role":"support"},"ann",{"user":"dan"},"cid"]}'), $members)), 'objects and strings, each named once');
	}

	public function testCurrency(): void {
		$d = self::obj('{"id":"p","status":"draft","budgets":[{"currency":"chf"},{"currency":null},{}]}');
		ProjectRules::validate($d);
		$this->assertSame('CHF', $d->budgets[0]->currency, 'upper case');
		$this->assertNull($d->budgets[1]->currency);
		foreach (['"CH"', '"CHFR"', '"CH1"', '"€"', '7', '["CHF"]'] as $bad) {
			$this->assertSame('422 “currency” must be three letters, for example CHF.', self::validate('{"id":"p","status":"draft","budgets":[{"currency":' . $bad . '}]}'), $bad);
		}
	}

	/** 0.27.0: the project's currency – upper case; 0.51.0: the default for budgets without one, a budget's own stays. */
	public function testProjectCurrency(): void {
		$d = self::obj('{"id":"p","status":"draft","currency":"eur","budgets":[{"currency":"chf"},{"currency":null},{}]}');
		ProjectRules::validate($d);
		$this->assertSame('EUR', $d->currency, 'upper case');
		$this->assertSame(['CHF', 'EUR', 'EUR'], array_map(static fn ($b) => $b->currency, $d->budgets), 'own stays (upper case), missing takes the project\'s');
		$this->assertSame('422 “currency” must be three letters, for example CHF.', self::validate('{"id":"p","status":"draft","currency":"EUR","budgets":[{"currency":"Fr."}]}'), 'an invalid one is refused, not replaced');
		$d = self::obj('{"id":"p","status":"draft","currency":null,"budgets":[{"currency":"chf"}]}');
		ProjectRules::validate($d);
		$this->assertNull($d->currency);
		$this->assertSame('CHF', $d->budgets[0]->currency, 'without one on the project the budget keeps its own');
		foreach (['"CH"', '"CHFR"', '"CH1"', '"€"', '7', '["CHF"]'] as $bad) {
			$this->assertSame('422 “currency” must be three letters, for example CHF.', self::validate('{"id":"p","status":"draft","currency":' . $bad . '}'), $bad);
		}
	}

	/** 0.51.0: the capability `budget_currency` tells the client that a budget keeps its own currency. */
	public function testBudgetCurrencyCapability(): void {
		$apps = $this->createMock(\OCP\App\IAppManager::class);
		$apps->method('getAppVersion')->willReturn('0.51.0');
		$this->assertSame(1, (new \OCA\TimeSister\Capabilities($apps))->getCapabilities()['timesister']['budget_currency']);
	}

	/** 0.52.0 (`project_archive: 1`): the status before archiving travels with the project; only the shape is checked. */
	public function testStatusBeforeArchive(): void {
		foreach (['active', 'paused', 'completed', ' Running ', 'ruhend', null] as $v) {
			$this->assertSame('', self::validate(self::rec(['id' => 'p', 'codes' => ['P'], 'status' => 'archived', 'status_before_archive' => $v])), var_export($v, true));
		}
		$this->assertSame('', self::validate('{"id":"p","codes":["P"],"status":"archived"}'), 'missing is fine');
		foreach (['archived', 'Archiviert', '', 'done', 7, true, []] as $v) {
			$this->assertSame('422 Unknown project status. Allowed: draft, quoted, declined, active, running, paused, completed.',
				self::validate(self::rec(['id' => 'p', 'codes' => ['P'], 'status' => 'archived', 'status_before_archive' => $v])), var_export($v, true));
		}
		$d = self::obj('{"id":"p","codes":["P"],"status":"active","status_before_archive":"paused"}');
		ProjectRules::validate($d);
		$this->assertSame('paused', $d->status_before_archive, 'kept as it is, also after bringing it back');
		$apps = $this->createMock(\OCP\App\IAppManager::class);
		$this->assertSame(1, (new \OCA\TimeSister\Capabilities($apps))->getCapabilities()['timesister']['project_archive']);
	}

	public function testRates(): void {
		$this->assertSame('', self::validate('{"id":"p","status":"draft","budgets":[{"work_packages":[{"no":1,"rate":180},{"no":2,"rate":null},{"no":3}]}]}'));
		// Rates per person are the person's cost_rates now: a client's empty default passes, content is refused.
		$this->assertSame('', self::validate('{"id":"p","status":"draft","budgets":[{"rates":null,"rates_x":"ignored"}]}'));
		$this->assertSame('', self::validate('{"id":"p","status":"draft","budgets":[{"rates":{}}]}'), 'an empty object is fine');
		foreach (['{"ann":150}', '{"ann":-1}', '{"ann":"150"}', '[150]', '[]', '150', '"x"'] as $bad) {
			$this->assertSame('422 “rates” is no longer part of a budget; cost rates live on the person.', self::validate('{"id":"p","status":"draft","budgets":[{"rates":' . $bad . '}]}'), $bad);
		}
		foreach (['-0.5', '"180"', 'true', '[180]', '{"a":1}'] as $bad) {
			$this->assertSame('422 “rate” must be a number ≥ 0.', self::validate('{"id":"p","status":"draft","budgets":[{"work_packages":[{"no":1,"rate":' . $bad . '}]}]}'), $bad);
		}
		// The cost cap: null or a number ≥ 0.
		$this->assertSame('', self::validate('{"id":"p","status":"draft","budgets":[{"cap":12000},{"cap":0.5},{"cap":null}]}'));
		foreach (['-1', '"12000"', 'true', '[1]'] as $bad) {
			$this->assertSame('422 “cap” must be null or a number ≥ 0.', self::validate('{"id":"p","status":"draft","budgets":[{"cap":' . $bad . '}]}'), $bad);
		}
		// The planned invoice dates: days, each once.
		$this->assertSame('', self::validate('{"id":"p","status":"draft","budgets":[{"invoice_dates":["2026-12-31","2027-03-31"]},{"invoice_dates":null},{"invoice_dates":[]}]}'));
		foreach (['"2026-12-31"', '["2026-02-30"]', '["2026-12-31","2026-12-31"]', '[20261231]', '{"a":"2026-12-31"}'] as $bad) {
			$this->assertSame('422 “invoice_dates” must be a list of at most 200 days (YYYY-MM-DD), each once.', self::validate('{"id":"p","status":"draft","budgets":[{"invoice_dates":' . $bad . '}]}'), $bad);
		}
		// 0.24.1: progress a whole percent or null; addendum a bool or null.
		$this->assertSame('', self::validate('{"id":"p","status":"draft","budgets":[{"progress":0},{"progress":100},{"progress":45},{"progress":null},{}]}'));
		foreach (['-1', '101', '50.5', '"50"', 'true', '[50]'] as $bad) {
			$this->assertSame('422 “progress” must be null or a whole number from 0 to 100.', self::validate('{"id":"p","status":"draft","budgets":[{"progress":' . $bad . '}]}'), $bad);
		}
		$this->assertSame('', self::validate('{"id":"p","status":"draft","budgets":[{"work_packages":[{"no":1,"addendum":true},{"no":2,"addendum":false},{"no":3,"addendum":null},{"no":4}]}]}'));
		foreach (['1', '"yes"', '[]', '{}'] as $bad) {
			$this->assertSame('422 “addendum” must be true, false or null.', self::validate('{"id":"p","status":"draft","budgets":[{"work_packages":[{"no":1,"addendum":' . $bad . '}]}]}'), $bad);
		}
		// 0.25.0: budget_label text of 1 to 60 or null.
		$this->assertSame('', self::validate('{"id":"p","status":"draft","budget_label":"Phasen"}'));
		$this->assertSame('', self::validate('{"id":"p","status":"draft","budget_label":null}'));
		foreach (['""', '" "', '7', '"' . str_repeat('x', 61) . '"', '["Phasen"]'] as $bad) {
			$this->assertSame('422 “budget_label” must be text of 1 to 60 characters.', self::validate('{"id":"p","status":"draft","budget_label":' . $bad . '}'), $bad);
		}
		// Things the app does not compute with pass: budgets that are no objects.
		$this->assertSame('', self::validate('{"id":"p","status":"draft","budgets":"old","work_packages":7}'));
		$this->assertSame('', self::validate('{"id":"p","status":"draft","budgets":[7,"x",null,{"work_packages":"none"}]}'));
	}

	/** 0.26.3: a package with packages below has no hours of its own. */
	public function testParentHasNoHours(): void {
		$wp = static fn (string $hours): string => self::validate('{"id":"p","status":"draft","budgets":[{"work_packages":[{"no":"3","hours":' . $hours . '},{"no":"31","parent":"3","hours":[5,0]}]}]}');
		$this->assertSame('', $wp('[0,0]'));
		$this->assertSame('', $wp('[]'));
		$this->assertSame('', $wp('null'));
		$this->assertSame('422 A work package with packages below has no hours of its own – move them to a package below.', $wp('[0,18]'));
		// A leaf keeps its hours.
		$this->assertSame('', self::validate('{"id":"p","status":"draft","budgets":[{"work_packages":[{"no":"3","hours":[18]}]}]}'));
	}

	/** 0.27.0: a work package's progress, a whole percent 0–100 or null. */
	public function testWorkPackageProgress(): void {
		$wp = static fn (string $p): string => self::validate('{"id":"p","status":"draft","budgets":[{"work_packages":[{"no":"3","hours":[18],"progress":' . $p . '}]}]}');
		$this->assertSame('', $wp('40'));
		$this->assertSame('', $wp('null'));
		$this->assertStringContainsString('“progress”', $wp('101'));
		$this->assertStringContainsString('“progress”', $wp('12.5'));
	}

	/** 0.27.0: addenda – an order after the quote to a work package (hours) or a cost position (amount). */
	public function testAddenda(): void {
		$bud = static fn (string $addenda): string => self::validate('{"id":"p","status":"draft","budgets":[{"work_packages":[{"no":"3","hours":[18]}],"costs":[{"no":1,"name":"Druck","kind":"expense","rule":"receipts","cap":500}],"addenda":' . $addenda . '}]}');
		$this->assertSame('', $bud('null'));
		$this->assertSame('', $bud('[]'));
		$this->assertSame('', $bud('[{"no":1,"date":"2026-10-20","package":"3","hours":18,"status":"approved","title":"Abänderung","reference":"Mail"}]'));
		$this->assertSame('', $bud('[{"no":2,"date":"2026-10-20","cost":1,"amount":250}]'));
		$this->assertStringContainsString('“no”', $bud('[{"no":0,"date":"2026-10-20","package":"3","hours":1}]'));
		$this->assertStringContainsString('unique', $bud('[{"no":1,"date":"2026-10-20","package":"3","hours":1},{"no":1,"date":"2026-10-21","package":"3","hours":1}]'));
		$this->assertStringContainsString('“date”', $bud('[{"no":1,"date":"gestern","package":"3","hours":1}]'));
		$this->assertStringContainsString('“status”', $bud('[{"no":1,"date":"2026-10-20","package":"3","hours":1,"status":"maybe"}]'));
		$this->assertStringContainsString('exactly one', $bud('[{"no":1,"date":"2026-10-20","hours":1}]'));
		$this->assertStringContainsString('exactly one', $bud('[{"no":1,"date":"2026-10-20","package":"3","cost":1,"hours":1}]'));
		$this->assertStringContainsString('“package”', $bud('[{"no":1,"date":"2026-10-20","package":"9","hours":1}]'));
		// 0.33.0: a package addendum in money or in hours, exactly one.
		$this->assertSame('', $bud('[{"no":1,"date":"2026-10-20","package":"3","amount":5}]'));
		$this->assertStringContainsString('either “hours” ≥ 0 or “amount” ≥ 0', $bud('[{"no":1,"date":"2026-10-20","package":"3","amount":5,"hours":1}]'));
		$this->assertStringContainsString('either “hours” ≥ 0 or “amount” ≥ 0', $bud('[{"no":1,"date":"2026-10-20","package":"3"}]'));
		$this->assertStringContainsString('either “hours” ≥ 0 or “amount” ≥ 0', $bud('[{"no":1,"date":"2026-10-20","package":"3","amount":-5}]'));
		$this->assertStringContainsString('“cost”', $bud('[{"no":1,"date":"2026-10-20","cost":7,"amount":5}]'));
		$this->assertStringContainsString('“amount”', $bud('[{"no":1,"date":"2026-10-20","cost":1,"hours":5}]'));
		$this->assertStringContainsString('“title”', $bud('[{"no":1,"date":"2026-10-20","package":"3","hours":1,"title":"' . str_repeat('x', 201) . '"}]'));
	}

	/** 0.26.0: a work package's level (`parent`) and tags, instead of group and role. */
	public function testWorkPackageParentAndTags(): void {
		$wp = static fn (string $f): string => self::validate('{"id":"p","status":"draft","budgets":[{"work_packages":[{"no":"3"},{"no":"31",' . $f . '}]}]}');
		foreach (['"parent":"3"', '"parent":" 3 "', '"parent":null', '"tags":["Bauleitung","extern"]', '"tags":[]', '"tags":null', '"tags":["' . str_repeat('ä', 60) . '"]'] as $ok) {
			$this->assertSame('', $wp($ok), $ok);
		}
		$parent = '422 “parent” must be null or the “no” of another work package of the budget.';
		foreach (['"9"', '"31"', '""', '7', 'true', '["3"]'] as $bad) {
			$this->assertSame($parent, $wp('"parent":' . $bad), $bad);
		}
		$tags = '422 “tags” must be null or a list of at most 20 texts of 1 to 60 characters.';
		foreach (['"Bauleitung"', '[""]', '["a\u0007b"]', '[7]', '["' . str_repeat('x', 61) . '"]', json_encode(array_fill(0, 21, 'x'))] as $bad) {
			$this->assertSame($tags, $wp('"tags":' . $bad), $bad);
		}
		$o = self::obj('{"id":"p","status":"draft","budgets":[{"work_packages":[{"no":1},{"no":2,"parent":" 1 ","tags":["  Konzept "]}]}]}');
		ProjectRules::validate($o);
		$this->assertSame('{"id":"p","status":"draft","budgets":[{"work_packages":[{"no":1},{"no":2,"parent":"1","tags":["Konzept"]}]}]}', Json::encode($o), 'stored trimmed');
		// The same in a quote's budget.
		$this->assertSame($parent, self::outcome(static fn () => ProjectRules::checkBudget(self::obj('{"id":"b1","work_packages":[{"no":"1","parent":"x"}]}'))));
	}

	/** 0.25.1: the structured invoice plan beside `invoice_dates`. */
	public function testBillingPlan(): void {
		$bp = static fn (string $v): string => self::validate('{"id":"p","status":"draft","budgets":[{"invoice_dates":["2026-12-31"],"billing_plan":' . $v . '}]}');
		foreach (['null', '[]', '[{"date":"2026-12-31"}]',
			'[{"date":"2026-06-30","share":30,"title":"Vorprojekt"},{"date":"2026-12-31","share":70.5},{"date":"2027-03-31","amount":1200.5},{"date":"2027-06-30","amount":0,"share":null,"title":null},{"date":"2027-09-30","share":0},{"date":"2027-12-31","share":100,"title":""}]'] as $ok) {
			$this->assertSame('', $bp($ok), $ok);
		}
		$list = '422 “billing_plan” must be null or a list of at most 200 entries.';
		$many = json_encode(array_map(static fn (int $i) => ['date' => date('Y-m-d', 1767225600 + $i * 86400)], range(0, 200)));
		$this->assertSame('', $bp((string)json_encode(array_slice((array)json_decode((string)$many), 0, 200))), '200 entries');
		foreach (['{}', '"2026-12-31"', '7', '{"0":{"date":"2026-12-31"}}', (string)$many] as $bad) {
			$this->assertSame($list, $bp($bad), substr($bad, 0, 40));
		}
		$cases = [
			'["2026-12-31"]' => 'Entry 1 of “billing_plan” must be an object with “date”.',
			'[{"date":"2026-12-31"},null]' => 'Entry 2 of “billing_plan” must be an object with “date”.',
			'[{"date":"2026-12-31","note":"x"}]' => 'Entry 1 of “billing_plan” has an unknown field “note”; allowed are date, share, amount and title.',
			'[{"share":10}]' => 'Entry 1 of “billing_plan”: “date” must be a day (YYYY-MM-DD).',
			'[{"date":"2026-02-30"}]' => 'Entry 1 of “billing_plan”: “date” must be a day (YYYY-MM-DD).',
			'[{"date":"31.12.2026"}]' => 'Entry 1 of “billing_plan”: “date” must be a day (YYYY-MM-DD).',
			'[{"date":null}]' => 'Entry 1 of “billing_plan”: “date” must be a day (YYYY-MM-DD).',
			'[{"date":"2026-12-31"},{"date":"2026-12-31"}]' => '“billing_plan” has the date 2026-12-31 twice.',
			'[{"date":"2026-12-31","share":-1}]' => 'Entry 1 of “billing_plan”: “share” must be null or a number from 0 to 100.',
			'[{"date":"2026-12-31","share":100.01}]' => 'Entry 1 of “billing_plan”: “share” must be null or a number from 0 to 100.',
			'[{"date":"2026-12-31","share":"30"}]' => 'Entry 1 of “billing_plan”: “share” must be null or a number from 0 to 100.',
			'[{"date":"2026-12-31","amount":-0.5}]' => 'Entry 1 of “billing_plan”: “amount” must be null or a number ≥ 0.',
			'[{"date":"2026-12-31","amount":"1000"}]' => 'Entry 1 of “billing_plan”: “amount” must be null or a number ≥ 0.',
			'[{"date":"2026-12-31","amount":true}]' => 'Entry 1 of “billing_plan”: “amount” must be null or a number ≥ 0.',
			'[{"date":"2026-12-31","share":50,"amount":1000}]' => 'Entry 1 of “billing_plan”: set “share” or “amount”, not both.',
			'[{"date":"2026-12-31","title":7}]' => 'Entry 1 of “billing_plan”: “title” must be null or text of at most 200 characters without control characters.',
			'[{"date":"2026-12-31","title":"' . str_repeat('x', 201) . '"}]' => 'Entry 1 of “billing_plan”: “title” must be null or text of at most 200 characters without control characters.',
			'[{"date":"2026-12-31","title":"a\tb"}]' => 'Entry 1 of “billing_plan”: “title” must be null or text of at most 200 characters without control characters.',
		];
		foreach ($cases as $bad => $msg) {
			$this->assertSame('422 ' . $msg, $bp($bad), $bad);
		}
		// The same in a quote's budget; `invoice_dates` unchanged beside it.
		$this->assertSame('422 Entry 1 of “billing_plan”: set “share” or “amount”, not both.',
			self::outcome(static fn () => ProjectRules::checkBudget(self::obj('{"id":"b1","billing_plan":[{"date":"2026-12-31","share":1,"amount":1}]}'))));
		$this->assertSame('422 “invoice_dates” must be a list of at most 200 days (YYYY-MM-DD), each once.', $bp('null') === '' ? self::validate('{"id":"p","status":"draft","budgets":[{"invoice_dates":"x","billing_plan":[]}]}') : 'no');
	}

	/** The record validator runs the rules for projects only. */
	public function testViaRecordValidator(): void {
		$v = RecordValidator::validate('project', 'q1', self::obj('{"id":"q1","status":"draft","from_quote":true,"team":["ann",{"user":"ann","role":"qa"},{"user":"bob","role":"support","x":1}],"budgets":[{"currency":"chf","work_packages":[{"no":1,"rate":180}]}]}'));
		$this->assertSame('{"id":"q1","status":"draft","from_quote":true,"team":[{"user":"ann","role":"member"},{"user":"bob","role":"support"}],"budgets":[{"currency":"CHF","work_packages":[{"no":1,"rate":180}]}]}', $v['json']);
		$this->assertSame('422 An active project needs a code.',
			self::outcome(static fn () => RecordValidator::validate('project', 'q1', self::obj('{"id":"q1","status":"active","from_quote":true,"codes":[]}'))), 'set to active without a code');
		$this->assertSame('', self::outcome(static fn () => RecordValidator::validate('project', 'q1', self::obj('{"id":"q1","status":"active","from_quote":true,"codes":["Q1"]}'))), 'active with a code');
		$this->assertSame('422 Unknown project status. Allowed: draft, quoted, declined, active, running, paused, completed, archived.',
			self::outcome(static fn () => RecordValidator::validate('project', 'q1', self::obj('{"id":"q1","status":"offered"}'))));
		$this->assertSame('', self::outcome(static fn () => RecordValidator::validate('customer', 'k1', self::obj('{"id":"k1","status":"offered"}'))), 'customers are not checked');
	}

	/** 0.47.0: reference blocks on the budget, exactly one default, and the blocks packages, costs and addenda name. */
	public function testReferenceBlocks(): void {
		$line = '{"kind":"cost_center","title":" Cost center ","value":"4711"}';
		$blocks = '"reference_blocks":[{"id":"rb1","name":"Cost center 4711","default":true,"lines":[' . $line . ']},{"id":"rb2","name":"","lines":[{"title":"Order","value":"B-7"}]}]';
		$cost = '{"no":1,"name":"Travel","kind":"expense","rule":"flat","amount":100,"per":"budget","reference_block":"rb2"}';
		$b = self::obj('{"id":"b1",' . $blocks . ',"work_packages":[{"no":"1","reference_block":"rb2"},{"no":"2","reference_block":null},{"no":"3","reference_block":""}],'
			. '"costs":[' . $cost . '],"addenda":[{"no":1,"date":"2026-11-10","package":"1","hours":4,"reference_block":"rb1"}]}');
		$this->assertSame('', self::outcome(static fn () => ProjectRules::checkBudget($b)));
		$this->assertSame('Cost center', $b->reference_blocks[0]->lines[0]->title, 'stored trimmed');
		$this->assertSame('other', $b->reference_blocks[1]->lines[0]->kind, 'a line without kind is a free one');
		$this->assertSame('', self::outcome(static fn () => ProjectRules::checkBudget(self::obj('{"id":"b1","reference_blocks":[]}'))), 'no blocks, no default');
		$this->assertSame('', self::validate('{"status":"draft","budgets":[{"id":"b1",' . $blocks . '}]}'), 'through the project');
		// Exactly one default.
		$this->assertSame('422 Exactly one reference block of a budget is the default.',
			self::outcome(static fn () => ProjectRules::checkBudget(self::obj('{"id":"b1","reference_blocks":[{"id":"a","default":true,"lines":[' . $line . ']},{"id":"b","default":true,"lines":[' . $line . ']}]}'))));
		$this->assertSame('422 Exactly one reference block of a budget is the default.',
			self::outcome(static fn () => ProjectRules::checkBudget(self::obj('{"id":"b1","reference_blocks":[{"id":"a","lines":[' . $line . ']}]}'))));
		// The shape of a block.
		$this->assertSame('422 Reference block 2: “id” must be text of 1 to 40 characters, unique within the budget.',
			self::outcome(static fn () => ProjectRules::checkBudget(self::obj('{"id":"b1","reference_blocks":[{"id":"a","default":true,"lines":[' . $line . ']},{"id":"a","lines":[' . $line . ']}]}'))));
		$this->assertSame('422 Reference block 1: “lines” must be a list of 1 to 6 reference lines.',
			self::outcome(static fn () => ProjectRules::checkBudget(self::obj('{"id":"b1","reference_blocks":[{"id":"a","default":true,"lines":[]}]}'))));
		$this->assertSame('422 Reference block 1: “name” must be empty or text of at most 80 characters.',
			self::outcome(static fn () => ProjectRules::checkBudget(self::obj('{"id":"b1","reference_blocks":[{"id":"a","name":"' . str_repeat('x', 81) . '","default":true,"lines":[' . $line . ']}]}'))));
		$this->assertSame('422 Reference block 1: Reference line 1: “kind” must be one of cost_center, contract, order, leitweg, tender, project_ref, other.',
			self::outcome(static fn () => ProjectRules::checkBudget(self::obj('{"id":"b1","reference_blocks":[{"id":"a","default":true,"lines":[{"kind":"iban","title":"x","value":"y"}]}]}'))));
		$this->assertSame('422 Reference block 1: Reference line 1: “value” must be text of 1 to 120 characters.',
			self::outcome(static fn () => ProjectRules::checkBudget(self::obj('{"id":"b1","reference_blocks":[{"id":"a","default":true,"lines":[{"title":"x","value":"a\\u0007b"}]}]}'))));
		$eleven = implode(',', array_map(static fn (int $i): string => '{"id":"r' . $i . '","default":' . ($i === 0 ? 'true' : 'false') . ',"lines":[' . $line . ']}', range(0, 10)));
		$this->assertSame('422 “reference_blocks” must be null or a list of at most 10 reference blocks.',
			self::outcome(static fn () => ProjectRules::checkBudget(self::obj('{"id":"b1","reference_blocks":[' . $eleven . ']}'))));
		// A reference_block names a block of this budget.
		$e = null;
		try {
			ProjectRules::checkBudget(self::obj('{"id":"b1",' . $blocks . ',"work_packages":[{"no":"1","reference_block":"rb9"}]}'));
		} catch (ApiException $x) {
			$e = $x;
		}
		$this->assertNotNull($e);
		$this->assertSame('422 Work package 1: “reference_block” must be null or the “id” of a reference block of this budget.', $e->getStatus() . ' ' . $e->getText()->text());
		$this->assertSame('reference_block', $e->toData()['field'] ?? null);
		$this->assertSame('422 Cost position 1: “reference_block” must be null or the “id” of a reference block of this budget.',
			self::outcome(static fn () => ProjectRules::checkBudget(self::obj('{"id":"b1","costs":[' . str_replace('rb2', 'rb1', $cost) . ']}'))), 'no blocks: only null');
		$this->assertSame('422 Addendum 1: “reference_block” must be null or the “id” of a reference block of this budget.',
			self::outcome(static fn () => ProjectRules::checkBudget(self::obj('{"id":"b1",' . $blocks . ',"work_packages":[{"no":"1"}],"addenda":[{"no":1,"date":"2026-11-10","package":"1","hours":4,"reference_block":7}]}'))));
	}
}
