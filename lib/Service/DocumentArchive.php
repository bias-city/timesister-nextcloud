<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TimeSister\Service;

use OCA\TimeSister\Db\Tenant;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use Psr\Log\LoggerInterface;

/**
 * The filed accounting documents of a team (invoices, quotes, receipts,
 * expense reports, chain) in the backup and back: the files under
 * `<root>/Buchhaltung` of the backup owner travel as
 * `documents/<path in the owner's files>` and are written to the same path
 * with the new owner, so the paths in records and invoices still point to
 * them. Project folders hold the team's own files and stay out.
 */
final class DocumentArchive {
	public const PREFIX = 'documents/';
	/** What the documents may add to the backup; beyond that they stay out and the result says so. */
	public const MAX_TOTAL = 120 * 1024 * 1024;

	public function __construct(
		private IRootFolder $root,
		private TenantService $tenants,
		private DocumentFolder $folder,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Hands every document to `$put(path in the ZIP, content)`.
	 *
	 * @param callable(string,string):void $put
	 * @return array{folder:?string,files:int,bytes:int,left_out:int} `left_out`: files beyond the limits or unreadable
	 */
	public function export(Tenant $t, callable $put): array {
		$out = ['folder' => null, 'files' => 0, 'bytes' => 0, 'left_out' => 0];
		$owner = $this->tenants->backupOwner($t);
		if ($owner === null) {
			return $out;
		}
		$path = TeamTree::rootOf($t) . '/' . DocumentTree::ACCOUNTING;
		$out['folder'] = $path;
		try {
			$dir = $this->root->getUserFolder($owner)->get($path);
		} catch (NotFoundException) {
			return $out;
		}
		if (!$dir instanceof Folder) {
			return $out;
		}
		foreach ($this->files($dir, $path) as $rel => $file) {
			$size = (int)$file->getSize();
			$zipPath = self::PREFIX . $rel;
			if ($size > ZipRules::MAX_ENTRY || $out['bytes'] + $size > self::MAX_TOTAL || !ZipRules::isSafePath($zipPath)) {
				$out['left_out']++;
				continue;
			}
			try {
				$put($zipPath, $file->getContent());
				$out['files']++;
				$out['bytes'] += $size;
			} catch (\Throwable $e) {
				$this->logger->error('TimeSister: document not added to the backup', ['app' => 'timesister', 'exception' => $e]);
				$out['left_out']++;
			}
		}
		return $out;
	}

	/**
	 * Writes the documents of a backup into the owner's files. A file that
	 * is already there stays: the same content counts as present, another
	 * one is kept and counted.
	 *
	 * @param list<string> $paths the ZIP's entries under `documents/`
	 * @param callable(string):string $read
	 * @return array{owner:?string,written:int,present:int,kept_existing:int,failed:int}
	 */
	public function restore(Tenant $t, array $paths, callable $read): array {
		$out = ['owner' => null, 'written' => 0, 'present' => 0, 'kept_existing' => 0, 'failed' => 0];
		if ($paths === []) {
			return $out;
		}
		$owner = $this->tenants->backupOwner($t);
		$out['owner'] = $owner;
		if ($owner === null) {
			$out['failed'] = count($paths);
			return $out;
		}
		foreach ($paths as $zipPath) {
			$rel = substr($zipPath, strlen(self::PREFIX));
			$cut = strrpos($rel, '/');
			if (!ZipRules::isSafePath($rel) || $cut === false) {
				$out['failed']++;
				continue;
			}
			try {
				$content = $read($zipPath);
				$there = $this->folder->read($owner, $rel);
				if ($there !== null) {
					$out[hash('sha256', $there->getContent()) === hash('sha256', $content) ? 'present' : 'kept_existing']++;
					continue;
				}
				$this->folder->write($owner, substr($rel, 0, $cut), substr($rel, $cut + 1), $content);
				$out['written']++;
			} catch (\Throwable $e) {
				$this->logger->error('TimeSister: document of the backup not written', ['app' => 'timesister', 'exception' => $e]);
				$out['failed']++;
			}
		}
		return $out;
	}

	/**
	 * Every file below a folder, by its path in the owner's files.
	 *
	 * @return \Generator<string,File>
	 */
	private function files(Folder $dir, string $path): \Generator {
		foreach ($dir->getDirectoryListing() as $node) {
			$p = $path . '/' . $node->getName();
			if ($node instanceof Folder) {
				yield from $this->files($node, $p);
			} elseif ($node instanceof File) {
				yield $p => $node;
			}
		}
	}
}
