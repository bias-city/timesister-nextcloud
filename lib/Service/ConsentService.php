<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TimeSister\Service;

use OCA\TimeSister\Db\BackupConsent;
use OCA\TimeSister\Db\BackupConsentMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;

/**
 * Backup with the admin, per account and team. The time calendar of every
 * member counts as released to the Team Admin – it is the team's time book;
 * the row only records when a person read the notice.
 */
final class ConsentService {

	public function __construct(
		private BackupConsentMapper $consents,
		private ITimeFactory $time,
	) {
	}

	/** 403 without consent; the sentence is part of the API contract. */
	public static function refused(): ApiException {
		return ApiException::forbidden('The person has not agreed to backups with the Team Admin.');
	}

	/** @return array{consent:bool,since:?string,revoked_at:?string,notice:?string} */
	public static function present(?BackupConsent $c): array {
		return [
			'consent' => self::granted($c),
			'since' => $c === null ? null : Time::iso($c->getSince()),
			'revoked_at' => $c === null ? null : Time::iso($c->getRevokedAt()),
			'notice' => $c?->getNotice(),
		];
	}

	/** Always: a member's time calendar is released to the Team Admin without a switch of their own. */
	public static function granted(?BackupConsent $c): bool {
		return true;
	}

	/** @return array{consent:bool,since:?string,revoked_at:?string,notice:?string} */
	public function get(Membership $m): array {
		return self::present($this->consents->findOne($m->tenantId, $m->uid));
	}

	/**
	 * Only for the own account: the identifier comes from the login.
	 *
	 * @param array<string,mixed> $in
	 * @return array{consent:bool,since:?string,revoked_at:?string,notice:?string}
	 */
	public function set(Membership $m, array $in): array {
		$v = BackupRules::consentInput($in);
		$now = $this->time->getTime();
		for ($attempt = 1; ; $attempt++) {
			$found = $this->consents->findOne($m->tenantId, $m->uid);
			if (!$v['consent']) {
				return self::present($found); // the release cannot be withdrawn by a switch
			}
			$c = $found ?? new BackupConsent();
			if ($found === null) {
				$c->setTenantId($m->tenantId);
				$c->setUid($m->uid);
			}
			if ($c->getSince() === null) {
				$c->setConsent(1);
				$c->setSince($now);
				$c->setRevokedAt(null);
			}
			$c->setNotice($v['notice']);
			$c->setNoticeAt($now);
			try {
				$c = $found === null ? $this->consents->insert($c) : $this->consents->update($c);
				return self::present($c);
			} catch (DbException $e) {
				// Two requests at the same time: the second updates.
				if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION || $attempt >= 2) {
					throw $e;
				}
			}
		}
	}

	public function has(int $tenantId, string $uid): bool {
		return self::granted($this->consents->findOne($tenantId, $uid));
	}

	/** @throws ApiException 403 without consent */
	public function require(int $tenantId, string $uid): void {
		if (!$this->has($tenantId, $uid)) {
			throw self::refused();
		}
	}

	/** @return array<string,BackupConsent> uid → consent */
	public function byTenant(int $tenantId): array {
		return $this->consents->findByTenant($tenantId);
	}
}
