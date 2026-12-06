<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TimeSister\Service;

use OCA\DAV\CalDAV\CalDavBackend;
use OCP\Calendar\ICalendarExport;
use OCP\Calendar\ICreateFromString;
use OCP\Calendar\IManager;

/**
 * Puts a person's time calendar from a team backup into their account: the
 * calendar `zeit-<uid>` is created when it is missing, every event of the
 * backup is written unless one with its UID is already there. Nothing is
 * changed or removed, so running it again adds nothing.
 */
final class CalendarRestorer {
	/** The title the Mac app gives a time calendar. */
	private const TITLE = 'TimeSister – ';

	public function __construct(
		private IManager $calendars,
	) {
	}

	/**
	 * @return array{uri:string,created:bool,written:int,present:int,failed:int}|null null when the account's calendar cannot be reached or created
	 */
	public function restore(string $uid, string $displayName, string $ics): ?array {
		$uri = 'zeit-' . $uid;
		$backend = $this->backend();
		$cal = $this->find($uid, $uri);
		$created = false;
		if ($cal === null) {
			if ($backend === null) {
				return null;
			}
			$backend->createCalendar('principals/users/' . $uid, $uri, ['{DAV:}displayname' => self::TITLE . ($displayName !== '' ? $displayName : $uid)]);
			$cal = $this->find($uid, $uri);
			if ($cal === null) {
				return null;
			}
			$created = true;
		}
		$out = ['uri' => $uri, 'created' => $created, 'written' => 0, 'present' => 0, 'failed' => 0];
		$id = (int)$cal->getKey();
		foreach (EntryRules::splitFeed($ics) as $eventUid => $object) {
			$name = self::objectName($eventUid);
			try {
				if ($backend !== null && $id > 0 && ($backend->getCalendarObject($id, $name) !== null || $backend->getCalendarObjectByUID('principals/users/' . $uid, $eventUid) !== null)) {
					$out['present']++;
					continue;
				}
				$cal->createFromString($name, $object);
				$out['written']++;
			} catch (\Throwable) {
				// An event that is already there under another name is a conflict for the server: not an error here.
				$out['failed']++;
			}
		}
		return $out;
	}

	/** The object's file name from the event's UID: safe characters as they are, anything else by its hash. */
	public static function objectName(string $eventUid): string {
		$safe = preg_match('/^[A-Za-z0-9._@-]{1,180}$/', $eventUid) === 1 ? $eventUid : sha1($eventUid);
		return $safe . '.ics';
	}

	private function find(string $uid, string $uri): (ICreateFromString&ICalendarExport)|null {
		foreach ($this->calendars->getCalendarsForPrincipal('principals/users/' . $uid, [$uri]) as $cal) {
			if ($cal instanceof ICreateFromString && $cal instanceof ICalendarExport && $cal->getUri() === $uri && !$cal->isDeleted()) {
				return $cal;
			}
		}
		return null;
	}

	private function backend(): ?CalDavBackend {
		try {
			return \OCP\Server::get(CalDavBackend::class);
		} catch (\Throwable) {
			return null;
		}
	}
}
