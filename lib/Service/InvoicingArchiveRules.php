<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TimeSister\Service;

/**
 * `invoicing.json` of a team backup: the rows of the issued invoices, the
 * ledger, the billed hours and the counters as they stand in the tables, so
 * a move to another Nextcloud brings the invoicing back unchanged. Pure
 * rules: which columns travel, whether the file is sound and the chain
 * holds, and how accounts are rewritten.
 */
final class InvoicingArchiveRules {
	public const FILE = 'invoicing.json';
	public const VERSION = 1;

	/** Columns per table as they travel; `id` of an invoice only links ledger and hours to it. */
	public const INVOICE_COLUMNS = [
		'rkey', 'number', 'status', 'project', 'budget', 'customer', 'period_from', 'period_to', 'currency', 'vat',
		'issuer_json', 'customer_json', 'positions_json', 'greeting', 'body', 'footer', 'net', 'vat_amount', 'gross', 'hours',
		'issued_on', 'issued_by', 'due_on', 'paid_on', 'paid_by', 'reverses', 'reversed_by', 'credits', 'seq', 'prev_hash', 'hash',
		'document_state', 'created_at', 'modified_at', 'document_error', 'document_path', 'document_sha256', 'document_tries',
		'counter_no', 'qr_reference', 'xml_path', 'xml_sha256', 'external_json', 'vat_lines_json', 'pass_through', 'total',
		'layout_json', 'issue_seq', 'issue_prev_hash', 'issue_expires_at', 'documents_json', 'payment_days', 'kind', 'companion',
		'cost_center', 'references_json',
	];
	public const LEDGER_COLUMNS = ['seq', 'at', 'actor', 'action', 'invoice_id', 'number', 'payload', 'payload_hash', 'prev_hash', 'hash'];
	public const HOUR_COLUMNS = ['invoice_id', 'uid', 'event_uid', 'start', 'hours', 'rate', 'amount', 'code', 'category', 'level'];
	public const COUNTER_COLUMNS = ['name', 'last_no', 'modified_at'];

	/** Accounts in an invoice row; the ledger's `actor` is part of the chain and stays as it was. */
	private const INVOICE_UIDS = ['issued_by', 'paid_by'];

	/**
	 * The file's content from the tables' rows.
	 *
	 * @param list<array<string,mixed>> $invoices rows with `id`
	 * @param list<array<string,mixed>> $ledger
	 * @param list<array<string,mixed>> $hours
	 * @param list<array<string,mixed>> $counters
	 * @return array{version:int,invoices:list<array<string,mixed>>,ledger:list<array<string,mixed>>,hours:list<array<string,mixed>>,counters:list<array<string,mixed>>}
	 */
	public static function pack(array $invoices, array $ledger, array $hours, array $counters): array {
		return [
			'version' => self::VERSION,
			'invoices' => array_map(static fn (array $r): array => ['id' => (int)($r['id'] ?? 0)] + self::only($r, self::INVOICE_COLUMNS), $invoices),
			'ledger' => array_map(static fn (array $r): array => self::only($r, self::LEDGER_COLUMNS), $ledger),
			'hours' => array_map(static fn (array $r): array => self::only($r, self::HOUR_COLUMNS), $hours),
			'counters' => array_map(static fn (array $r): array => self::only($r, self::COUNTER_COLUMNS), $counters),
		];
	}

	/**
	 * The decoded file, checked: known version, rows as objects with scalar
	 * values, only known columns kept, invoices keyed by a positive `id`
	 * that ledger and hours point to.
	 *
	 * @return array{invoices:list<array<string,mixed>>,ledger:list<array<string,mixed>>,hours:list<array<string,mixed>>,counters:list<array<string,mixed>>}
	 */
	public static function check(mixed $data): array {
		if (!is_array($data) || ($data['version'] ?? null) !== self::VERSION) {
			throw self::bad();
		}
		$invoices = [];
		$ids = [];
		foreach (self::rows($data['invoices'] ?? null) as $r) {
			$id = $r['id'] ?? null;
			if (!is_int($id) || $id < 1 || isset($ids[$id]) || !is_string($r['rkey'] ?? null) || $r['rkey'] === '') {
				throw self::bad();
			}
			$ids[$id] = true;
			$invoices[] = ['id' => $id] + self::only($r, self::INVOICE_COLUMNS);
		}
		$ledger = [];
		foreach (self::rows($data['ledger'] ?? null) as $r) {
			$r = self::only($r, self::LEDGER_COLUMNS);
			foreach (['at', 'actor', 'action', 'number', 'payload_hash', 'prev_hash', 'hash'] as $f) {
				if (!is_string($r[$f] ?? null)) {
					throw self::bad();
				}
			}
			$r['seq'] = self::int($r['seq'] ?? null);
			$r['invoice_id'] = self::int($r['invoice_id'] ?? 0);
			if ($r['invoice_id'] !== 0 && !isset($ids[$r['invoice_id']])) {
				throw self::bad();
			}
			$ledger[] = $r;
		}
		usort($ledger, static fn (array $a, array $b): int => $a['seq'] <=> $b['seq']);
		$hours = [];
		foreach (self::rows($data['hours'] ?? null) as $r) {
			$r = self::only($r, self::HOUR_COLUMNS);
			$r['invoice_id'] = self::int($r['invoice_id'] ?? null);
			if (!isset($ids[$r['invoice_id']]) || !is_string($r['uid'] ?? null) || !is_string($r['event_uid'] ?? null)) {
				throw self::bad();
			}
			$hours[] = $r;
		}
		$counters = [];
		foreach (self::rows($data['counters'] ?? null) as $r) {
			$r = self::only($r, self::COUNTER_COLUMNS);
			if (!is_string($r['name'] ?? null) || $r['name'] === '') {
				throw self::bad();
			}
			$r['last_no'] = self::int($r['last_no'] ?? null);
			$r['modified_at'] = self::int($r['modified_at'] ?? 0);
			$counters[] = $r;
		}
		return ['invoices' => $invoices, 'ledger' => $ledger, 'hours' => $hours, 'counters' => $counters];
	}

	/**
	 * Does the ledger of the file hold as a chain? An empty one does.
	 *
	 * @param list<array<string,mixed>> $ledger from {@see check}
	 */
	public static function chainHolds(array $ledger): bool {
		$entries = [];
		foreach ($ledger as $r) {
			$payload = $r['payload'] ?? null;
			$entries[] = [
				'seq' => (int)$r['seq'], 'at' => (string)$r['at'], 'actor' => (string)$r['actor'], 'action' => (string)$r['action'],
				'number' => (string)$r['number'], 'payload' => is_string($payload) ? $payload : null,
				'payload_hash' => (string)$r['payload_hash'], 'prev_hash' => (string)$r['prev_hash'], 'hash' => (string)$r['hash'],
			];
		}
		return LedgerRules::verify($entries)['ok'];
	}

	/**
	 * Why the rows cannot go into the target, or null when they can: the
	 * target must have no invoicing of its own – a chain is never merged.
	 * `same`: the target already holds exactly this chain.
	 *
	 * @param list<array<string,mixed>> $ledger from {@see check}
	 */
	public static function obstacle(array $ledger, int $invoices, bool $chainHolds, int $targetLedger, int $targetInvoices, int $targetCounters, ?string $targetHead): ?string {
		if ($ledger === [] && $invoices === 0) {
			return 'empty';
		}
		if (!$chainHolds) {
			return 'chain_broken';
		}
		if ($targetLedger === 0 && $targetInvoices === 0 && $targetCounters === 0) {
			return null;
		}
		$head = $ledger === [] ? null : (string)$ledger[count($ledger) - 1]['hash'];
		return $head !== null && $head === $targetHead && $targetLedger === count($ledger) ? 'same' : 'target_has_invoicing';
	}

	/**
	 * Accounts rewritten for the target: who issued and settled an invoice,
	 * whose hours were billed. A person without an account keeps the old name.
	 *
	 * @param array{invoices:list<array<string,mixed>>,ledger:list<array<string,mixed>>,hours:list<array<string,mixed>>,counters:list<array<string,mixed>>} $data
	 * @param array<string,?string> $mapping
	 * @return array{invoices:list<array<string,mixed>>,ledger:list<array<string,mixed>>,hours:list<array<string,mixed>>,counters:list<array<string,mixed>>}
	 */
	public static function mapAccounts(array $data, array $mapping): array {
		foreach ($data['invoices'] as $i => $r) {
			foreach (self::INVOICE_UIDS as $f) {
				if (is_string($r[$f] ?? null) && $r[$f] !== '') {
					$data['invoices'][$i][$f] = ZipRules::keepUid($r[$f], $mapping);
				}
			}
		}
		foreach ($data['hours'] as $i => $r) {
			$data['hours'][$i]['uid'] = ZipRules::keepUid((string)$r['uid'], $mapping);
		}
		$data['invoices'] = array_values($data['invoices']);
		$data['hours'] = array_values($data['hours']);
		return $data;
	}

	/**
	 * @param array<array-key,mixed> $row
	 * @param list<string> $columns
	 * @return array<string,mixed>
	 */
	private static function only(array $row, array $columns): array {
		$out = [];
		foreach ($columns as $c) {
			if (array_key_exists($c, $row)) {
				$v = $row[$c];
				if ($v !== null && !is_scalar($v)) {
					throw self::bad();
				}
				$out[$c] = $v;
			}
		}
		return $out;
	}

	/** @return list<array<array-key,mixed>> */
	private static function rows(mixed $v): array {
		if ($v === null) {
			return [];
		}
		if (!is_array($v) || !array_is_list($v)) {
			throw self::bad();
		}
		foreach ($v as $r) {
			if (!is_array($r)) {
				throw self::bad();
			}
		}
		return $v;
	}

	private static function int(mixed $v): int {
		if (is_int($v)) {
			return $v;
		}
		if (is_string($v) && preg_match('/^-?\d{1,18}$/', $v) === 1) {
			return (int)$v;
		}
		throw self::bad();
	}

	private static function bad(): ApiException {
		return ApiException::invalid(Message::of('“{file}” in the backup is malformed.', ['file' => self::FILE]));
	}
}
