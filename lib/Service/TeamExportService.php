<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TimeSister\Service;

use OCA\TimeSister\AppInfo\Application;
use OCA\TimeSister\Db\AbsenceMapper;
use OCA\TimeSister\Db\BackupConsentMapper;
use OCA\TimeSister\Db\ClientStatusMapper;
use OCA\TimeSister\Db\EntryMapper;
use OCA\TimeSister\Db\History;
use OCA\TimeSister\Db\HistoryMapper;
use OCA\TimeSister\Db\InvInvoice;
use OCA\TimeSister\Db\InvInvoiceMapper;
use OCA\TimeSister\Db\InvLedger;
use OCA\TimeSister\Db\InvLedgerMapper;
use OCA\TimeSister\Db\Record;
use OCA\TimeSister\Db\RecordMapper;
use OCA\TimeSister\Db\Tenant;
use OCA\TimeSister\Db\TimeCalendar;
use OCA\TimeSister\Db\TimeCalendarMapper;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;

/**
 * The team backup as a ZIP (0.10.0): team, members, consents,
 * every record with its history, status, absences, a fresh export of
 * every active member's time calendar, (0.16.0) the invoice template,
 * (0.17.0) the named time calendars with the cutoff – not the book of
 * entries itself, which is read again from the calendars, except (0.28.0)
 * the list entries of external persons, which live only in the book – and
 * (0.18.0) the invoice ledger and the frozen invoices, for reading only.
 * Layout in {@see ZipRules}.
 */
final class TeamExportService {
	public function __construct(
		private TenantService $tenants,
		private RecordMapper $records,
		private HistoryMapper $history,
		private BackupConsentMapper $consents,
		private AbsenceMapper $absences,
		private ClientStatusMapper $status,
		private CalendarExporter $exporter,
		private IAppManager $appManager,
		private ITempManager $temp,
		private IAppData $appData,
		private VisibleCopy $visible,
		private InvoiceTemplateStore $templates,
		private TimeCalendarMapper $timeCalendars,
		private InvInvoiceMapper $invoices,
		private InvLedgerMapper $ledger,
		private IssueService $issues,
		private ITimeFactory $time,
		private LoggerInterface $logger,
		private EntryMapper $entries,
		private InvoicingArchive $invoicing,
		private DocumentArchive $documents,
	) {
	}

	/** The PRODID of a list calendar in the backup. */
	private const LIST_PRODID = '-//TimeSister//List//EN';

	/**
	 * Writes the ZIP to a temporary file.
	 *
	 * @return array{path:string,name:string,size:int,calendars:list<string>,missing:list<string>,documents:array{folder:?string,files:int,bytes:int,left_out:int}} 0.43.0: which time calendars are in the ZIP, which exist but are not
	 */
	public function build(Tenant $t): array {
		$now = $this->time->getTime();
		$path = $this->temp->getTemporaryFile('.zip');
		if ($path === false) {
			throw new \RuntimeException('No temporary file for the ZIP archive.');
		}
		$zip = ZipFile::create($path);
		$files = [];
		$put = static function (string $p, string $content, array $extra = []) use ($zip, &$files): void {
			$zip->add($p, $content);
			$files[$p] = ZipRules::fileEntry($content, $extra);
		};
		$tid = $t->getId();
		$put(ZipRules::TEAM, Json::encode(self::toObject($this->team($t))));
		$put(ZipRules::STATUS, Json::encode(self::toObject($this->statusRows($tid))));
		$put(ZipRules::ABSENCES, Json::encode(self::toObject($this->absenceRows($tid))));
		foreach ($this->recordFiles($tid) as $p => $json) {
			$put($p, $json);
		}
		// 0.18.0: the ledger and the frozen invoices, for reading.
		$put(ZipRules::LEDGER, Json::encode(self::toObject(['entries' => array_map(static fn (InvLedger $e): array => $e->present(), $this->ledger->findAll($tid))])));
		$put(ZipRules::INVOICES, Json::encode(self::toObject(['invoices' => array_map(fn (InvInvoice $i): array => $this->issues->fixedOf($i), $this->invoices->findAll($tid))])));
		// The same as rows, so an import into a team without invoicing brings it back unchanged.
		$put(InvoicingArchiveRules::FILE, Json::encode(self::toObject($this->invoicing->rows($tid))));
		foreach ([[InvoiceTemplateStore::INVOICE, ZipRules::TEMPLATE, ZipRules::TEMPLATE_META],
			[InvoiceTemplateStore::QUOTE, ZipRules::QUOTE_TEMPLATE, ZipRules::QUOTE_TEMPLATE_META]] as [$kind, $file, $metaFile]) {
			$template = $this->template($tid, $kind);
			if ($template !== null) {
				$put($file, $template['content']);
				$put($metaFile, Json::encode(self::toObject($template['meta'])));
			}
		}
		// 0.43.0: which calendars are in the ZIP, and which exist but are not (too large, failed) - the note
		// before a deletion needs both; a member without a time calendar is neither.
		$calendars = [];
		$missing = [];
		foreach (array_map('strval', array_keys($this->tenants->memberRoles($tid))) as $uid) {
			$p = ZipRules::calendarPath($uid);
			$ics = $this->calendar($tid, $uid);
			if ($ics === null) {
				$files[$p] = ['missing' => true, 'uid' => $uid];
				if ($this->exporter->has($uid, $this->status->findOne($tid, $uid)?->getCalendarUrl())) {
					$missing[] = $uid;
				}
			} else {
				$put($p, $ics, ['uid' => $uid]);
				$calendars[] = $uid;
			}
		}
		// 0.43.0: the team's shared vacation calendar, as the app mirrored it.
		$vacation = $this->vacation($tid);
		if ($vacation !== null) {
			$put(ZipRules::VACATION, $vacation);
		}
		// 0.28.0: the hours of external persons from lists live only in the book - one file each.
		foreach ($this->entries->listUids($tid) as $uid) {
			$parts = $this->entries->icsBySource($tid, $uid, TimeCalendar::LIST);
			if ($parts !== []) {
				$put(ZipRules::listPath($uid), IcsJoiner::join($parts, self::LIST_PRODID), ['uid' => $uid, 'list' => true]);
			}
		}
		// The filed accounting documents (invoices, receipts …) of the backup owner.
		$documents = $this->documents->export($t, $put);
		$appVersion = $this->appManager->getAppVersion(Application::APP_ID);
		// 0.43.0: README.md explains the archive to a person or an AI without the app.
		$kinds = [];
		foreach ($this->records->findAll($tid) as $r) {
			if (!$r->isTombstone() && !RecordValidator::isRetired($r->getKind())) {
				$kinds[$r->getKind()] = ($kinds[$r->getKind()] ?? 0) + 1;
			}
		}
		$templateNames = array_values(array_filter([ZipRules::TEMPLATE, ZipRules::QUOTE_TEMPLATE], static fn (string $f): bool => isset($files[$f])));
		$put(ZipRules::README, ZipReadme::build([
			'name' => $t->getName(), 'slug' => $t->getSlug(), 'app_version' => $appVersion, 'api' => Application::API_VERSION,
			'taken_at' => Time::iso($now) ?? '', 'members' => count($this->tenants->memberRoles($tid)), 'kinds' => $kinds,
			'calendars' => count($calendars), 'lists' => count($this->entries->listUids($tid)), 'vacation' => $vacation !== null,
			'templates' => $templateNames, 'ledger' => count($this->ledger->findAll($tid)), 'invoices' => count($this->invoices->findAll($tid)),
		]));
		$manifest = ZipRules::manifest(
			['id' => $tid, 'name' => $t->getName(), 'slug' => $t->getSlug(), 'group' => $this->tenants->teamGroupOf($tid)],
			$appVersion,
			Application::API_VERSION,
			$now,
			$files,
		);
		$zip->add(ZipRules::MANIFEST, Json::encode(self::toObject($manifest)));
		$zip->close();
		$size = filesize($path);
		return ['path' => $path, 'name' => ZipRules::zipName($t->getSlug(), $now), 'size' => $size === false ? 0 : $size,
			'calendars' => $calendars, 'missing' => $missing, 'documents' => $documents];
	}

	/**
	 * Before an import into a team with content, and before deleting one
	 * (0.10.1): the ZIP protected in IAppData (`exports/t<id>/<name>`) and
	 * visible with the backup owner. The protected copy must succeed; the
	 * visible one may fail.
	 *
	 * @return array{protected:string,visible:?string}
	 */
	public function keepBeforeImport(Tenant $t): array {
		$built = $this->build($t);
		$content = (string)file_get_contents($built['path']);
		@unlink($built['path']);
		$name = $built['name'];
		$folder = self::folder(self::folder($this->appData, 'exports'), 't' . $t->getId());
		if ($folder->fileExists($name)) {
			$folder->getFile($name)->putContent($content);
		} else {
			$folder->newFile($name, $content);
		}
		$visible = null;
		$owner = $this->tenants->backupOwner($t);
		if ($owner !== null) {
			try {
				$visible = $this->visible->writeTeamFile($owner, $name, $content)['path'];
			} catch (\Exception $e) {
				$this->logger->warning('TimeSister: team backup for {team} not written to the backup owner', ['app' => 'timesister', 'team' => $t->getId(), 'exception' => $e]);
			}
		}
		return ['protected' => 'exports/t' . $t->getId() . '/' . $name, 'visible' => $visible];
	}

	private static function folder(IAppData|ISimpleFolder $parent, string $name): ISimpleFolder {
		try {
			return $parent->getFolder($name);
		} catch (NotFoundException) {
			return $parent->newFolder($name);
		}
	}

	/** @return array<string,mixed> */
	private function team(Tenant $t): array {
		$tid = $t->getId();
		$members = [];
		$all = $this->tenants->members($tid);
		foreach (array_map('strval', array_keys($all)) as $uid) {
			$members[] = $this->tenants->presentMember($tid, $uid, $all[$uid]);
		}
		$consents = [];
		foreach ($this->consents->findByTenant($tid) as $c) {
			$consents[] = ['uid' => $c->getUid(), 'consent' => $c->getConsent() === 1, 'since' => Time::iso($c->getSince()),
				'revoked_at' => Time::iso($c->getRevokedAt()), 'notice' => $c->getNotice(), 'notice_at' => Time::iso($c->getNoticeAt())];
		}
		$named = [];
		foreach ($this->timeCalendars->findByTenant($tid) as $row) {
			if ($row->getSource() === TimeCalendar::CALENDAR) {
				$named[] = ['uid' => $row->getUid(), 'calendar_uri' => (string)$row->getCalendarUri(), 'named_at' => Time::iso($row->getNamedAt())];
			}
		}
		// `settings.entries_since` comes with presentTeam.
		return $this->tenants->presentTeam($t) + [
			'revision' => $t->getRevision(),
			'created_at' => Time::iso($t->getCreatedAt()),
			'members' => $members,
			'consents' => $consents,
			'time_calendars' => $named,
		];
	}

	/** @return array<string,array<string,mixed>> uid → status */
	private function statusRows(int $tid): array {
		$out = [];
		foreach ($this->status->findByTenant($tid) as $s) {
			$weeks = $s->getJobWeeks();
			$out[$s->getUid()] = [
				'seen_at' => Time::iso($s->getSeenAt()),
				'app_version' => $s->getAppVersion(),
				'last_sync' => Time::iso($s->getLastSync()),
				'calendar_url' => $s->getCalendarUrl(),
				'job_weeks' => $weeks === null ? null : Json::decode($weeks),
				'job_weeks_at' => Time::iso($s->getJobWeeksAt()),
			];
		}
		return $out;
	}

	/** @return array<string,list<array{source_uid:string,kind:string,start:string,end:string}>> uid → absences */
	private function absenceRows(int $tid): array {
		$out = [];
		foreach ($this->absences->byTenant($tid) as $a) {
			$out[$a->getUid()][] = ['source_uid' => $a->getSourceUid(), 'kind' => $a->getKind(), 'start' => $a->getStart(), 'end' => $a->getEnd()];
		}
		return $out;
	}

	/** @return array<string,string> path → JSON of the record with its history */
	private function recordFiles(int $tid): array {
		$versions = [];
		foreach ($this->history->findByTenant($tid) as $h) {
			$versions[$h->getKind() . '/' . $h->getRkey()][] = self::version($h);
		}
		$out = [];
		foreach ($this->records->findAll($tid) as $r) {
			if (RecordValidator::isRetired($r->getKind())) {
				// Rows of a retired kind stay in the table, outside the archive.
				continue;
			}
			$raw = $r->getData();
			$row = [
				'kind' => $r->getKind(),
				'key' => $r->getRkey(),
				'version' => $r->getVersion(),
				'revision' => $r->getRevision(),
				'deleted' => $r->isTombstone(),
				'modified_by' => $r->getModifiedBy(),
				'modified_at' => Time::iso($r->getModifiedAt()),
				'data' => ($r->isTombstone() || $raw === null) ? null : Json::decode($raw),
				'accounts' => $r->accountList(),
				'account_deleted_at' => Time::iso($r->getAccountDeletedAt()),
				'history' => $versions[$r->getKind() . '/' . $r->getRkey()] ?? [],
			];
			$out[ZipRules::recordPath($r->getKind(), $r->getRkey())] = Json::encode(self::toObject($row));
		}
		return $out;
	}

	/** @return array<string,mixed> */
	private static function version(History $h): array {
		$raw = $h->getData();
		return [
			'version' => $h->getVersion(),
			'deleted' => $h->getDeleted() === 1,
			'modified_by' => $h->getModifiedBy(),
			'modified_at' => Time::iso($h->getModifiedAt()),
			'data' => ($h->getDeleted() === 1 || $raw === null) ? null : Json::decode($raw),
		];
	}

	/**
	 * A Word template (invoice or quote); a failure to read it leaves it out
	 * rather than failing the backup.
	 *
	 * @return ?array{meta:array{name:string,size:int,sha256:string,modified_at:string,modified_by:string},content:string}
	 */
	private function template(int $tid, string $kind): ?array {
		try {
			return $this->templates->get($tid, $kind);
		} catch (\Throwable $e) {
			$this->logger->warning('TimeSister: {kind} template of team {team} not in the team backup', ['app' => 'timesister', 'kind' => $kind, 'team' => $tid, 'exception' => $e]);
			return null;
		}
	}

	/** The time calendar as the weekly job exports it; null when missing or failing. */
	private function calendar(int $tid, string $uid): ?string {
		try {
			$url = $this->status->findOne($tid, $uid)?->getCalendarUrl();
			$ics = $this->exporter->export($uid, $url);
			if ($ics !== null && strlen($ics) > BackupRules::MAX_BYTES) {
				$this->logger->warning('TimeSister: calendar of {uid} larger than 20 MB, not in the team backup', ['app' => 'timesister', 'uid' => $uid]);
				return null;
			}
			return $ics;
		} catch (NotFoundException|\Throwable $e) {
			$this->logger->warning('TimeSister: calendar of {uid} not exported for the team backup', ['app' => 'timesister', 'uid' => $uid, 'exception' => $e]);
			return null;
		}
	}

	/** The team's vacation calendar as .ics (0.43.0), or null when none is configured or found. */
	private function vacation(int $tid): ?string {
		try {
			$r = $this->records->findOne($tid, 'setting', 'settings');
			$raw = $r?->getData();
			if ($r === null || $r->isTombstone() || $raw === null) {
				return null;
			}
			$vc = AbsenceRules::vacationCalendar(Json::decode($raw));
			return $vc === null ? null : $this->exporter->exportUri($vc['owner'], $vc['uri']);
		} catch (\Throwable $e) {
			$this->logger->warning('TimeSister: vacation calendar not exported for the team backup', ['app' => 'timesister', 'team' => $tid, 'exception' => $e]);
			return null;
		}
	}

	/** Associative arrays as objects, so `{}` never becomes `[]` in the JSON; lists stay lists. */
	public static function toObject(array $a): \stdClass {
		$o = new \stdClass();
		foreach ($a as $k => $v) {
			$o->{(string)$k} = self::convert($v);
		}
		return $o;
	}

	private static function convert(mixed $v): mixed {
		if (!is_array($v)) {
			return $v;
		}
		return array_is_list($v) ? array_map(static fn (mixed $e): mixed => self::convert($e), $v) : self::toObject($v);
	}
}
