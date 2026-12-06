<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TimeSister\Service;

/**
 * The record `setting/office_costs` (0.27.0, controlling C5): the team's
 * fixed costs, account balances and minimum reserve for the cashflow of
 * the Mac app. Team Admins write and read it; Leads and members never
 * read it (see RecordRights). Pure.
 *
 * `costs[]` {id, name, amount, due_day 1–31, rhythm, from, to?, kind,
 * note?, month13? 1–12, percent? 0–100, account?}, `balances[]` {date,
 * amount, note?}, `reserve` (number ≥ 0 or null), `credit_limit` (number
 * ≥ 0 or null, since 0.35.0: the overdraft the bank grants), `schema`
 * (integer). Schema 2 (0.40.0): `accounts[]` {id, name,
 * currency?, iban_fp?, role, credit_limit?, balances[] {date, amount,
 * source, note?}} and `experience_off[]`; a stored record with accounts
 * takes no write without them ({@see checkSchema()}).
 */
final class OfficeCostRules {
	public const KEY = 'office_costs';
	public const RHYTHMS = ['monthly', 'quarterly', 'half_yearly', 'yearly', 'once'];
	public const KINDS = ['rent', 'insurance', 'licenses', 'salaries', 'social', 'vat', 'other'];
	public const COSTS_MAX = 200;
	public const BALANCES_MAX = 500;
	public const NAME_MAX = 120;
	public const NOTE_MAX = 500;
	public const ACCOUNTS_MAX = 20;
	public const ROLES = ['main', 'savings', 'vat', 'other'];
	/** The categories of `experience_off[]`. */
	public const CATEGORIES = ['receivables', 'other_in', 'salaries', 'social', 'rent', 'insurance', 'licenses', 'vat', 'costs', 'expenses', 'bank', 'other_out', 'internal'];
	/** An account ID (`accounts[].id`, `costs[].account`). */
	public const ACCOUNT_PATTERN = '/^(?!rules$|plan$)[a-z0-9][a-z0-9-]{0,31}$/';
	private const COST_FIELDS = ['id', 'name', 'amount', 'due_day', 'rhythm', 'from', 'to', 'kind', 'note', 'month13', 'percent', 'account'];
	private const BALANCE_FIELDS = ['date', 'amount', 'note', 'source'];
	private const ACCOUNT_FIELDS = ['id', 'name', 'currency', 'iban_fp', 'role', 'credit_limit', 'balances'];

	/** @throws ApiException 422 */
	public static function validate(\stdClass $data): void {
		foreach (get_object_vars($data) as $key => $value) {
			switch ($key) {
				case 'schema':
					if (!is_int($value)) {
						throw ApiException::invalid('“schema” must be an integer.');
					}
					break;
				case 'reserve':
				case 'credit_limit':
					if ($value !== null && (!self::isNumber($value) || $value < 0)) {
						throw ApiException::invalid(Message::of('“{field}” must be null or a number from 0.', ['field' => $key]));
					}
					break;
				case 'costs':
					self::checkList($key, $value, self::COSTS_MAX);
					foreach ($value as $i => $cost) {
						self::validateCost($cost, $i);
					}
					break;
				case 'balances':
					self::checkList($key, $value, self::BALANCES_MAX);
					foreach ($value as $i => $balance) {
						self::validateBalance($balance, "balances[$i]");
					}
					break;
				case 'accounts':
					self::checkList($key, $value, self::ACCOUNTS_MAX);
					$ids = [];
					foreach ($value as $i => $account) {
						$ids[] = self::validateAccount($account, $i);
					}
					if (count(array_unique($ids)) !== count($ids)) {
						throw ApiException::invalid('Every bank account ID once.')->field('accounts');
					}
					break;
				case 'payroll':
					self::validatePayroll($value);
					break;
				case 'experience_off':
					self::checkList($key, $value, count(self::CATEGORIES));
					foreach ($value as $c) {
						if (!in_array($c, self::CATEGORIES, true)) {
							throw ApiException::invalidField('experience_off');
						}
					}
					break;
				default:
					throw ApiException::invalid(Message::of('Unknown office costs field “{field}”.', ['field' => $key]));
			}
		}
	}

	/** `payroll`: null or the team's rule for salaries per person – deductions and contributions in percent, the month of the 13th salary, pay day and the day the social insurance is paid. */
	private static function validatePayroll(mixed $p): void {
		if ($p === null) {
			return;
		}
		if (!$p instanceof \stdClass) {
			throw ApiException::invalidField('payroll');
		}
		foreach (get_object_vars($p) as $k => $v) {
			$ok = match ($k) {
				'employee_percent', 'employer_percent' => self::isNumber($v) && $v >= 0 && $v <= 100,
				'month13' => is_int($v) && $v >= 1 && $v <= 12,
				'pay_day', 'social_day' => is_int($v) && $v >= 1 && $v <= 31,
				default => throw ApiException::invalid(Message::of('Unknown office costs field “{field}”.', ['field' => "payroll.$k"])),
			};
			if (!$ok) {
				throw ApiException::invalidField("payroll.$k");
			}
		}
	}

	private static function isNumber(mixed $v): bool {
		return (is_int($v) || is_float($v)) && is_finite((float)$v);
	}

	private static function checkList(string $field, mixed $value, int $max): void {
		if (!is_array($value) || !array_is_list($value) || count($value) > $max) {
			throw ApiException::invalid(Message::of('“{field}” must be a list of at most {limit} entries.', ['field' => $field, 'limit' => $max]));
		}
	}

	private static function checkText(string $field, mixed $v, int $max, bool $required): void {
		if ($v === null && !$required) {
			return;
		}
		if (!is_string($v) || ($required && trim($v) === '') || mb_strlen($v) > $max || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $v)) {
			throw ApiException::invalid(Message::of('“{field}” must be text of at most {max} characters.', ['field' => $field, 'max' => $max]));
		}
	}

	private static function checkDay(string $field, mixed $v, bool $required): void {
		if ($v === null && !$required) {
			return;
		}
		if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4))) {
			throw ApiException::invalid(Message::of('“{field}” must be a day in the format YYYY-MM-DD.', ['field' => $field]));
		}
	}

	private static function validateCost(mixed $c, int $i): void {
		$p = "costs[$i]";
		if (!($c instanceof \stdClass)) {
			throw ApiException::invalid(Message::of('“{field}” must be an object.', ['field' => $p]));
		}
		foreach (array_keys(get_object_vars($c)) as $k) {
			if (!in_array($k, self::COST_FIELDS, true)) {
				throw ApiException::invalid(Message::of('Unknown office costs field “{field}”.', ['field' => "$p.$k"]));
			}
		}
		self::checkText("$p.id", $c->id ?? null, 64, false);
		self::checkText("$p.name", $c->name ?? null, self::NAME_MAX, true);
		if (!self::isNumber($c->amount ?? null) || $c->amount < 0) {
			throw ApiException::invalid(Message::of('“{field}” must be null or a number from 0.', ['field' => "$p.amount"]));
		}
		$d = $c->due_day ?? 1;
		if (!is_int($d) || $d < 1 || $d > 31) {
			throw ApiException::invalid(Message::of('“{field}” must be an integer from {min} to {max}.', ['field' => "$p.due_day", 'min' => 1, 'max' => 31]));
		}
		if (!in_array($c->rhythm ?? null, self::RHYTHMS, true)) {
			throw ApiException::invalid(Message::of('“rhythm” of a cost line is one of {values}.', ['values' => implode(', ', self::RHYTHMS)]));
		}
		if (!in_array($c->kind ?? null, self::KINDS, true)) {
			throw ApiException::invalid(Message::of('“kind” of a cost line is one of {values}.', ['values' => implode(', ', self::KINDS)]));
		}
		self::checkDay("$p.from", $c->from ?? null, true);
		self::checkDay("$p.to", $c->to ?? null, false);
		if (isset($c->to) && $c->to < $c->from) {
			throw ApiException::invalid(Message::of('“{field}” must be a day on or after “from”.', ['field' => "$p.to"]));
		}
		self::checkText("$p.note", $c->note ?? null, self::NOTE_MAX, false);
		$m = $c->month13 ?? null;
		if ($m !== null && (!is_int($m) || $m < 1 || $m > 12)) {
			throw ApiException::invalid(Message::of('“{field}” must be null or an integer from {min} to {max}.', ['field' => "$p.month13", 'min' => 1, 'max' => 12]));
		}
		$pc = $c->percent ?? null;
		if ($pc !== null && (!self::isNumber($pc) || $pc < 0 || $pc > 100)) {
			throw ApiException::invalid(Message::of('“{field}” must be null or a number from 0 to 100.', ['field' => "$p.percent"]));
		}
		$a = $c->account ?? null;
		if ($a !== null && (!is_string($a) || preg_match(self::ACCOUNT_PATTERN, $a) !== 1)) {
			throw ApiException::invalidField("$p.account");
		}
	}

	/** One bank account of schema 2; returns its ID. */
	private static function validateAccount(mixed $a, int $i): string {
		$p = "accounts[$i]";
		if (!($a instanceof \stdClass)) {
			throw ApiException::invalid(Message::of('“{field}” must be an object.', ['field' => $p]));
		}
		foreach (array_keys(get_object_vars($a)) as $k) {
			if (!in_array($k, self::ACCOUNT_FIELDS, true)) {
				throw ApiException::invalid(Message::of('Unknown office costs field “{field}”.', ['field' => "$p.$k"]));
			}
		}
		$id = $a->id ?? null;
		if (!is_string($id) || preg_match(self::ACCOUNT_PATTERN, $id) !== 1) {
			throw ApiException::invalidField("$p.id");
		}
		self::checkText("$p.name", $a->name ?? null, self::NAME_MAX, false);
		$cur = $a->currency ?? null;
		if ($cur !== null && $cur !== '' && (!is_string($cur) || preg_match('/^[A-Z]{3}$/', $cur) !== 1)) {
			throw ApiException::invalidField("$p.currency");
		}
		$fp = $a->iban_fp ?? null;
		if ($fp !== null && (!is_string($fp) || preg_match('/^[0-9a-f]{64}$/', $fp) !== 1)) {
			throw ApiException::invalidField("$p.iban_fp");
		}
		if (!in_array($a->role ?? 'main', self::ROLES, true)) {
			throw ApiException::invalid(Message::of('“role” of a bank account is one of {values}.', ['values' => implode(', ', self::ROLES)]))->field("$p.role");
		}
		$l = $a->credit_limit ?? null;
		if ($l !== null && (!self::isNumber($l) || $l < 0)) {
			throw ApiException::invalid(Message::of('“{field}” must be null or a number from 0.', ['field' => "$p.credit_limit"]));
		}
		$balances = $a->balances ?? [];
		self::checkList("$p.balances", $balances, self::BALANCES_MAX);
		foreach ($balances as $j => $b) {
			self::validateBalance($b, "$p.balances[$j]");
		}
		return $id;
	}

	/**
	 * 0.40.0: once the stored record holds bank accounts (schema 2), a write
	 * without `accounts` (schema 1, an older Mac) would drop them – 409.
	 */
	public static function checkSchema(?\stdClass $stored, ?string $json): void {
		$accounts = $stored?->accounts ?? null;
		if (!is_array($accounts) || $accounts === [] || $json === null) {
			return;
		}
		$next = Json::decode($json);
		if (!($next instanceof \stdClass) || !property_exists($next, 'accounts')) {
			throw ApiException::conflict('The office costs hold bank accounts (schema 2); this app writes schema 1. Update the TimeSister app on the Mac.')->code(ErrorCode::OFFICE_COSTS_SCHEMA);
		}
	}

	private static function validateBalance(mixed $b, string $p): void {
		if (!($b instanceof \stdClass)) {
			throw ApiException::invalid(Message::of('“{field}” must be an object.', ['field' => $p]));
		}
		foreach (array_keys(get_object_vars($b)) as $k) {
			if (!in_array($k, self::BALANCE_FIELDS, true)) {
				throw ApiException::invalid(Message::of('Unknown office costs field “{field}”.', ['field' => "$p.$k"]));
			}
		}
		self::checkDay("$p.date", $b->date ?? null, true);
		if (!self::isNumber($b->amount ?? null)) {
			throw ApiException::invalid(Message::of('“{field}” must be a number.', ['field' => "$p.amount"]));
		}
		self::checkText("$p.note", $b->note ?? null, self::NOTE_MAX, false);
		if (!in_array($b->source ?? 'manual', InvoiceRules::SOURCES, true)) {
			throw ApiException::invalidField("$p.source");
		}
	}
}
