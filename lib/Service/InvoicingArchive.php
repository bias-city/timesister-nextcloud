<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TimeSister\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The invoicing of a team as rows for the backup and back (see
 * {@see InvoicingArchiveRules}): issued invoices, ledger, billed hours and
 * counters. Restoring writes them unchanged into a team that has none –
 * the ledger keeps its hashes, so the chain still verifies.
 */
final class InvoicingArchive {
	private const INVOICES = 'ts_inv_invoices';
	private const LEDGER = 'ts_inv_ledger';
	private const HOURS = 'ts_inv_hours';
	private const COUNTERS = 'ts_counters';

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * What goes into `invoicing.json`.
	 *
	 * @return array{version:int,invoices:list<array<string,mixed>>,ledger:list<array<string,mixed>>,hours:list<array<string,mixed>>,counters:list<array<string,mixed>>}
	 */
	public function rows(int $tid): array {
		return InvoicingArchiveRules::pack(
			$this->select(self::INVOICES, $tid, 'id'),
			$this->select(self::LEDGER, $tid, 'seq'),
			$this->select(self::HOURS, $tid, 'id'),
			$this->select(self::COUNTERS, $tid, 'name'),
		);
	}

	/**
	 * Writes the file's rows into the team, or says why not. Call inside the
	 * import's transaction.
	 *
	 * @param mixed $data the decoded `invoicing.json`; null when the backup has none
	 * @param array<string,?string> $mapping
	 * @return array{restored:bool,reason?:string,invoices:int,ledger:int,hours:int,counters:int}
	 */
	public function restore(int $tid, mixed $data, array $mapping): array {
		$none = ['restored' => false, 'invoices' => 0, 'ledger' => 0, 'hours' => 0, 'counters' => 0];
		if ($data === null) {
			return $none + ['reason' => 'not_in_backup'];
		}
		$d = InvoicingArchiveRules::check($data);
		$obstacle = InvoicingArchiveRules::obstacle(
			$d['ledger'],
			count($d['invoices']),
			InvoicingArchiveRules::chainHolds($d['ledger']),
			$this->count(self::LEDGER, $tid),
			$this->count(self::INVOICES, $tid),
			$this->count(self::COUNTERS, $tid),
			$this->head($tid),
		);
		if ($obstacle !== null) {
			return $none + ['reason' => $obstacle];
		}
		$d = InvoicingArchiveRules::mapAccounts($d, $mapping);
		$ids = [];
		foreach ($d['invoices'] as $r) {
			$old = (int)$r['id'];
			unset($r['id']);
			$ids[$old] = $this->insert(self::INVOICES, $tid, $r);
		}
		foreach ($d['ledger'] as $r) {
			$r['invoice_id'] = $r['invoice_id'] === 0 ? 0 : $ids[(int)$r['invoice_id']];
			$this->insert(self::LEDGER, $tid, $r);
		}
		foreach ($d['hours'] as $r) {
			$r['invoice_id'] = $ids[(int)$r['invoice_id']];
			$this->insert(self::HOURS, $tid, $r);
		}
		foreach ($d['counters'] as $r) {
			$this->insert(self::COUNTERS, $tid, $r);
		}
		return ['restored' => true, 'invoices' => count($d['invoices']), 'ledger' => count($d['ledger']),
			'hours' => count($d['hours']), 'counters' => count($d['counters'])];
	}

	/** @return list<array<string,mixed>> */
	private function select(string $table, int $tid, string $order): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($table)
			->where($qb->expr()->eq('tenant_id', $qb->createNamedParameter($tid, IQueryBuilder::PARAM_INT)))
			->orderBy($order, 'ASC');
		$res = $qb->executeQuery();
		$rows = [];
		while (($row = $res->fetch()) !== false) {
			/** @var array<string,mixed> $row */
			$rows[] = $row;
		}
		$res->closeCursor();
		return $rows;
	}

	private function count(string $table, int $tid): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($table)
			->where($qb->expr()->eq('tenant_id', $qb->createNamedParameter($tid, IQueryBuilder::PARAM_INT)));
		$res = $qb->executeQuery();
		$n = (int)$res->fetchOne();
		$res->closeCursor();
		return $n;
	}

	private function head(int $tid): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('hash')->from(self::LEDGER)
			->where($qb->expr()->eq('tenant_id', $qb->createNamedParameter($tid, IQueryBuilder::PARAM_INT)))
			->orderBy('seq', 'DESC')->setMaxResults(1);
		$res = $qb->executeQuery();
		$v = $res->fetchOne();
		$res->closeCursor();
		return $v === false ? null : (string)$v;
	}

	/**
	 * @param array<string,mixed> $row columns as {@see InvoicingArchiveRules} let them through
	 * @return int the new row's id
	 */
	private function insert(string $table, int $tid, array $row): int {
		$qb = $this->db->getQueryBuilder();
		$values = ['tenant_id' => $qb->createNamedParameter($tid, IQueryBuilder::PARAM_INT)];
		foreach ($row as $column => $v) {
			$values[$column] = match (true) {
				$v === null => $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL),
				is_int($v) => $qb->createNamedParameter($v, IQueryBuilder::PARAM_INT),
				is_bool($v) => $qb->createNamedParameter($v ? 1 : 0, IQueryBuilder::PARAM_INT),
				default => $qb->createNamedParameter((string)$v),
			};
		}
		$qb->insert($table)->values($values);
		$qb->executeStatement();
		return $qb->getLastInsertId();
	}
}
