<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Services;

use App\Core\App;
use App\Core\Database\Row;

use App\Configuration\AppConfig;
use App\Configuration\Config;

use App\Models\MailLog;
use App\Models\MailLogFuzzy;
use App\Models\MailLogData;

use App\Utils\Helper;

use Psr\Log\LoggerInterface;

use Illuminate\Pagination\LengthAwarePaginator;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

use Symfony\Component\HttpFoundation\Response;

use App\Core\Exception\FuzzyError;
use App\Core\Exception\FuzzyException;

use RuntimeException;
use Throwable;

/*
 * Fuzzy learning of quarantined mail into the rspamd fuzzy storage.
 *
 * learnLocal()/unlearnLocal() run on the node that stores the mail and talk
 * to the rspamd controller in the mail's API_SERVERS entry ('fuzzy_url').
 * Callers on other nodes go through the owning node's API.
 */
final class FuzzyService
{
	// rspamd returns digests as 64 bytes, hex encoded
	private const string HASH_FORMAT = '/^[a-f0-9]{128}$/D';

	private const float TIMEOUT = 10.0;

	private const int DEFAULT_WEIGHT = 10;

	private LoggerInterface $logger;
	private LoggerInterface $syslogLogger;

	public function __construct() {
		$this->logger = App::fileLogger();
		$this->syslogLogger = App::syslogLogger();
	}

	public static function isEnabled(): bool {
		return Config::getBool('fuzzy_learn_enable') === true
			&& App::migrationStatus()->mailLogFuzzyCompleted();
	}

	// whether hits and last_hit_at exist to be shown
	public static function hitsEnabled(): bool {
		return App::migrationStatus()->mailLogFuzzyHitsCompleted();
	}

	// whether the mails behind the hits can be listed
	public static function hitMailsEnabled(): bool {
		return App::migrationStatus()->mailLogFuzzyHitsMailsCompleted();
	}

	// whether mail stored on $server can be learned
	public static function serverEnabled(?string $server): bool {
		$api_servers = Config::apiServers();

		return $server !== null
			&& ($api_servers[$server]['fuzzy_url'] ?? '') !== '';
	}

	/**
	 * The fuzzy lists of $fuzzy_learn_flags, keyed by flag:
	 * [flag => ['label' => ..., 'symbol' => ..., 'weight' => ...]].
	 * Invalid entries are logged and left out.
	 *
	 * @return array<int, array{label: string, symbol: string, weight: int}>
	 */
	public static function flags(): array {
		$flags = [];

		/** @var mixed $entry */
		foreach (Config::getArray('fuzzy_learn_flags') ?? [] as $flag => $entry) {
			/** @var mixed $label */
			$label = is_array($entry) ? ($entry['label'] ?? null) : null;
			/** @var mixed $symbol */
			$symbol = is_array($entry) ? ($entry['symbol'] ?? null) : null;
			/** @var mixed $weight */
			$weight = is_array($entry) ? ($entry['weight'] ?? self::DEFAULT_WEIGHT) : null;

			// label and symbol are text: a cast would turn an array into "Array"
			if (!(is_int($flag) && $flag >= 1 && $flag <= 255 && is_array($entry)
				&& is_string($label) && trim($label) !== ''
				&& ($symbol === null || is_string($symbol))
				&& is_int($weight) && $weight >= 1 && $weight <= 65535)) {
				App::fileLogger()->error("[FuzzyService] invalid fuzzy_learn_flags entry " .
					(string) json_encode([$flag => $entry], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . " in config: flag 1-255, label required and symbol as text, weight 1-65535");
				continue;
			}

			$flags[$flag] = [
				'label' => trim($label),
				'symbol' => trim($symbol ?? ''),
				'weight' => $weight,
			];
		}

		return $flags;
	}

	// list labels by rspamd symbol name (upper case), for showing hits in listings
	/** @return array<string, string> */
	public static function symbolLabels(): array {
		$labels = [];
		foreach (self::flags() as $entry) {
			if ($entry['symbol'] !== '') {
				$labels[strtoupper($entry['symbol'])] = $entry['label'];
			}
		}
		return $labels;
	}

	/**
	 * Learned records the stored mail $mailLogId hit on arrival: those holding
	 * a digest from its fuzzy_hashes. As [['id', 'mail_log_id', 'qid', 'flag']].
	 *
	 * @return list<array{id: int, mail_log_id: int|null, qid: string, flag: int}>
	 */
	public function matchedBy(int $mailLogId): array {
		/** @var mixed $hashes the raw column, read past the model's cast */
		$hashes = MailLogData::where('mail_log_id', $mailLogId)->value('fuzzy_hashes');
		if (is_string($hashes)) {
			/** @var mixed $hashes */
			$hashes = json_decode($hashes, true);
		}
		$hashes = self::digests((array) $hashes);
		if ($hashes === []) {
			return [];
		}

		$query = MailLogFuzzy::query()
			->where(function (Builder $q) use ($hashes) {
				foreach ($hashes as $hash) {
					$q->orWhereRaw('JSON_CONTAINS(hashes, JSON_QUOTE(?))', [$hash]);
				}
			})
			// not its own learn
			->where(fn (Builder $q) => $q->whereNull('mail_log_id')->orWhere('mail_log_id', '<>', $mailLogId));

		/** @var list<array{id: int, mail_log_id: int|null, qid: string, flag: int}> get() is 0-indexed and map() keeps the keys */
		return $query->orderBy('id')->get(['id', 'mail_log_id', 'qid', 'flag'])->toBase()
			->map(fn ($r) => [
				'id' => $r->id,
				'mail_log_id' => $r->mail_log_id,
				'qid' => (string) $r->qid,
				'flag' => $r->flag,
			])->all();
	}

	public function getByMailLogId(int $mailLogId): ?MailLogFuzzy {
		return MailLogFuzzy::where('mail_log_id', $mailLogId)->first();
	}

	// records unchanged for $days: no learn, hit or added weight, so rspamd has let their hashes expire
	/** @return Builder<MailLogFuzzy> */
	public function getExpired(int $days, ?string $server = null): Builder {
		$query = MailLogFuzzy::whereRaw('updated_at < NOW() - INTERVAL ? DAY', [$days]);
		if ($server !== null) {
			$query->where('api_server', $server);
		}
		return $query->orderBy('id');
	}

	// deletes the records only: their hashes are already gone from rspamd
	/** @param Builder<MailLogFuzzy> $query */
	public function purgeExpired(Builder $query): int {
		$deleted = 0;

		foreach ((clone $query)->get() as $row) {
			$since = "unchanged since {$row->updated_at}, " .
				($row->last_hit_at ? "last hit {$row->last_hit_at}" : "no hits");
			$row->delete();
			$deleted++;
			$this->logger->info("{$row->qid} fuzzy record purged ({$since}, server {$row->api_server})");
		}

		return $deleted;
	}

	/**
	 * Sorted as sortLearned() says: $search in the QID, learned by
	 * or server, or a hash prefix. Also the records sharing a digest with a QID
	 * match (its "Shared with").
	 *
	 * @param 'asc'|'desc' $dir
	 * @return LengthAwarePaginator<int, MailLogFuzzy>
	 */
	public function searchLearnedPaginated(string $search, string $url, int $page, int $perPage, string $sort = 'learned', string $dir = 'desc'): LengthAwarePaginator {
		$like = '%' . addcslashes($search, '%_\\') . '%';
		$table = AppConfig::MAIL_LOG_FUZZY_TABLE;

		$query = MailLogFuzzy::where(function ($q) use ($search, $like, $table) {
				$q->where('qid', 'like', $like)
					->orWhere('learned_by', 'like', $like)
					->orWhere('api_server', 'like', $like)
					->orWhereIn('id', function (QueryBuilder $sub) use ($like, $table) {
						$sub->selectRaw('o.id')
							// nosemgrep: rqwatch-raw-sql -- table name is an AppConfig constant
							->fromRaw("{$table} o, JSON_TABLE(o.hashes, '$[*]' COLUMNS (h VARCHAR(128) PATH '$')) oj, " .
								"{$table} m, JSON_TABLE(m.hashes, '$[*]' COLUMNS (h VARCHAR(128) PATH '$')) mj")
							->whereRaw('m.qid LIKE ? AND mj.h = oj.h', [$like]);
					});
				// hashes are 128 hex characters; symbol options show a 10 character prefix
				if (preg_match('/^[a-f0-9]{8,128}$/iD', $search)) {
					$q->orWhere('hashes', 'like', '%"' . strtolower($search) . '%');
				}
			});

		return self::sortLearned($query, $sort, $dir)
			->paginate($perPage, ['*'], 'page', $page)
			->withPath($url)
			->appends(($search !== '' ? ['q' => $search] : []) + self::sortQuery($sort, $dir));
	}

	// sorted as sortLearned() says; rows outlive their mail_logs row
	/**
	 * @param 'asc'|'desc' $dir
	 * @return LengthAwarePaginator<int, MailLogFuzzy>
	 */
	public function getLearnedPaginated(string $url, int $page, int $perPage, string $sort = 'learned', string $dir = 'desc'): LengthAwarePaginator {
		return self::sortLearned(MailLogFuzzy::query(), $sort, $dir)
			->paginate($perPage, ['*'], 'page', $page)
			->withPath($url)
			->appends(self::sortQuery($sort, $dir));
	}

	// the ?sort= and ?dir= of a learned list URL, the defaults (learned, desc) left out
	/** @return array<string, string> */
	public static function sortQuery(string $sort, string $dir): array {
		$query = [];
		if ($sort !== 'learned') {
			$query['sort'] = $sort;
		}
		if ($dir !== 'desc') {
			$query['dir'] = $dir;
		}
		return $query;
	}

	// 'count': by number of hits; 'last': by last hit, never hit last both ways; otherwise by learned
	/**
	 * @param Builder<MailLogFuzzy> $query
	 * @param 'asc'|'desc' $dir
	 * @return Builder<MailLogFuzzy>
	 */
	private static function sortLearned(Builder $query, string $sort, string $dir): Builder {
		return match ($sort) {
			'count' => $query->orderBy('hits', $dir)->orderByDesc('id'),
			'last' => $query->orderByRaw('last_hit_at IS NULL')->orderBy('last_hit_at', $dir)->orderByDesc('id'),
			default => $query->orderBy('id', $dir),
		};
	}

	// learn on this node, or through the API of the node that stores the mail
	public function learn(MailLog $maillog, int $flag, string $learnedBy, ?int $weight = null): void {
		$server = $maillog->server;

		$this->flagEntry($flag, (string) $maillog->qid);
		$this->checkWeight($weight);

		if (!self::serverEnabled($server)) {
			$this->logger->error("[FuzzyService_learn] {$maillog->qid} no fuzzy_url for API server '{$server}'. Check config.local.php");
			throw new FuzzyException("Fuzzy learning is not available for server '{$server}'", FuzzyError::Unavailable);
		}

		if ($server === Helper::serverAlias()) {
			$this->learnLocal($maillog, $flag, $learnedBy, $weight);
			return;
		}

		$this->callApi($server, 'learn', $maillog->id, $learnedBy, (string) $maillog->qid, $flag, $weight);
	}

	// unlearn by the same route learn() took: the mail's server
	public function unlearn(MailLogFuzzy $row, string $unlearnedBy): void {
		$server = $row->api_server;

		if ($server === Helper::serverAlias()) {
			$this->unlearnLocal($row, $unlearnedBy);
			return;
		}

		$this->callApi($server, 'unlearn', $row->id, $unlearnedBy, (string) $row->qid);
	}


	// add weight by the same route learn() took: the mail's server
	public function addWeight(MailLogFuzzy $row, int $weight, string $addedBy): void {
		$server = $row->api_server;

		$this->checkWeight($weight);

		if (!self::serverEnabled($server)) {
			$this->logger->error("[FuzzyService_addWeight] {$row->qid} no fuzzy_url for API server '{$server}'. Check config.local.php");
			throw new FuzzyException("Fuzzy learning is not available for server '{$server}'", FuzzyError::Unavailable);
		}

		if ($server === Helper::serverAlias()) {
			$this->addWeightLocal($row, $weight, $addedBy);
			return;
		}

		$this->callApi($server, 'boost', $row->id, $addedBy, (string) $row->qid, null, $weight);
	}

	// $weight overrides the list's weight from config
	public function learnLocal(MailLog $maillog, int $flag, string $learnedBy, ?int $weight = null): MailLogFuzzy {
		$lf = "[FuzzyService_learnLocal]";
		$qid = (string) $maillog->qid;

		if (!$maillog->mail_stored) {
			throw new FuzzyException("Mail {$qid} is not stored", FuzzyError::Conflict);
		}

		if ($this->getByMailLogId($maillog->id) !== null) {
			throw new FuzzyException("Mail {$qid} is already learned", FuzzyError::Conflict);
		}

		$entry = $this->flagEntry($flag, $qid);
		$this->checkWeight($weight);
		$weight ??= $entry['weight'];

		$hashes = $this->fuzzyAdd($maillog, $flag, $weight, $lf);

		try {
			// retries deadlocks, lock waits and Galera conflicts, not duplicate keys
			$row = App::capsule()
				->connection()
				->transaction(
					function () use ($maillog, $flag, $weight, $hashes, $learnedBy) {
						return MailLogFuzzy::create([
							'mail_log_id' => $maillog->id,
							'qid' => $maillog->qid,
							// the mail's server, so unlearn() routes the same way learn() did
							'api_server' => $maillog->server,
							'flag' => $flag,
							'weight' => $weight,
							'hashes' => array_values($hashes),
							'learned_by' => $learnedBy,
						]);
					},
					attempts: AppConfig::MAX_DEADLOCK_ATTEMPTS
				);
		} catch (Throwable $e) {
			$this->logger->error("{$lf} {$qid} learned but not recorded: " . $e->getMessage());
			$concurrent = null;
			try {
				// a concurrent learn of the same mail recorded these hashes: keep them
				$concurrent = $this->getByMailLogId($maillog->id) !== null;
				if (!$concurrent) {
					// rspamd deletes the whole key: keep digests other learned mails have
					$delete = array_values(array_diff($hashes, $this->hashesHeldByOthers($hashes)));
					$this->logger->error("{$lf} {$qid} rolling back unrecorded hashes: " .
						($delete === [] ? 'none' : implode(',', $delete)) . " (" . (count($hashes) - count($delete)) . " kept, shared)");
					if ($delete !== []) {
						$this->deleteHashes($maillog->server, $delete, $flag, $qid);
					}
				}
			} catch (Throwable $e2) {
				$this->logger->critical("{$lf} {$qid} learned but neither recorded nor rolled back, hashes " .
					implode(',', $hashes) . ": " . $e2->getMessage());
				throw new FuzzyException("Mail {$qid} was learned but not recorded; see the log", FuzzyError::Internal);
			}
			if ($concurrent) {
				throw new FuzzyException("Mail {$qid} is already learned", FuzzyError::Conflict);
			}
			throw new FuzzyException("Mail {$qid} could not be learned (database error)", FuzzyError::Internal);
		}

		$msg = "{$qid} learned as fuzzy '{$entry['label']}' (flag {$flag}, weight {$weight}, " .
			count($hashes) . " hashes) by '{$learnedBy}'";
		$this->logger->info($msg);
		$this->syslogLogger->info($msg);

		return $row;
	}

	// digests of $row that other learned mails also have
	/** @return list<string> */
	public function sharedHashes(MailLogFuzzy $row): array {
		return $this->hashesHeldByOthers(array_unique($row->hashes), $row->id);
	}

	// per row id: the other learned mails sharing any of its hashes, oldest first
	/**
	 * @param iterable<MailLogFuzzy> $rows
	 * @return array<int, list<array{id: int, qid: string|null, mail_log_id: int|null, flag: int}>> row id => others
	 */
	public function sharedWith(iterable $rows): array {
		$hashes = [];
		foreach ($rows as $row) {
			foreach ($row->hashes as $hash) {
				$hashes[$hash] = true;
			}
		}
		if ($hashes === []) {
			return [];
		}

		$table = AppConfig::MAIL_LOG_FUZZY_TABLE;
		$found = App::capsule()->getConnection()->select(
			// nosemgrep: rqwatch-raw-sql -- table name is an AppConfig constant; hashes bound
			"SELECT f.id, f.qid, f.mail_log_id, f.flag, j.h FROM {$table} f, " .
			"JSON_TABLE(f.hashes, '$[*]' COLUMNS (h VARCHAR(128) PATH '$')) j " .
			"WHERE j.h IN (" . implode(',', array_fill(0, count($hashes), '?')) . ")",
			array_keys($hashes)
		);

		$holders = [];
		foreach ($found as $r) {
			$id = Row::int($r, 'id');
			$holders[Row::string($r, 'h')][$id] = [
				'id' => $id,
				// mail_log_fuzzy.qid may be NULL
				'qid' => Row::nullableString($r, 'qid'),
				'mail_log_id' => Row::nullableInt($r, 'mail_log_id'),
				'flag' => Row::int($r, 'flag'),
			];
		}

		$shared = [];
		foreach ($rows as $row) {
			$others = [];
			foreach ($row->hashes as $hash) {
				$others += $holders[$hash] ?? [];
			}
			unset($others[$row->id]);
			if ($others !== []) {
				ksort($others);
				$shared[$row->id] = array_values($others);
			}
		}
		return $shared;
	}

	/**
	 * Count a hit on every learned mail holding one of $hashes, once per
	 * incoming mail $mailLogId, and link the two. $at is the incoming mail's
	 * created_at (null: now). Never throws: a failure here must not cost the import.
	 *
	 * @param array<array-key, mixed> $hashes the mail's fuzzy_hashes; non-digests are dropped
	 */
	public function recordHits(int $mailLogId, array $hashes, ?string $at, string $qid): void {
		try {
			$hashes = self::digests($hashes);
			if ($hashes === []) {
				return;
			}

			if (!App::migrationStatus()->mailLogFuzzyHitsCompleted()) {
				return;
			}

			$query = MailLogFuzzy::query();
			foreach ($hashes as $hash) {
				$query->orWhereRaw('JSON_CONTAINS(hashes, JSON_QUOTE(?))', [$hash]);
			}
			// read first: no write when only other storages matched
			$rows = $query->get(['id', 'qid']);
			if ($rows->isEmpty()) {
				return;
			}

			// never moves last_hit_at backwards, e.g. on a spool replay
			$ids = array_values(Row::intValues($rows->pluck('id')->all(), 'id'));
			App::capsule()->getConnection()->update(
				"UPDATE " . AppConfig::MAIL_LOG_FUZZY_TABLE . " SET hits = hits + 1, " .
				"last_hit_at = GREATEST(COALESCE(last_hit_at, COALESCE(?, NOW())), COALESCE(?, NOW())) " .
				"WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")",
				array_merge([$at, $at], $ids)
			);

			// ignores rows the MAIL_LOG_FUZZY_HITS_MAILS backfill wrote meanwhile
			if (App::migrationStatus()->mailLogFuzzyHitsMailsWritable()) {
				App::capsule()->getConnection()->table(AppConfig::MAIL_LOG_FUZZY_HITS_TABLE)->insertOrIgnore(
					array_map(fn (int $id) => ['fuzzy_id' => $id, 'mail_log_id' => $mailLogId], $ids)
				);
			}

			$msg = "{$qid} fuzzy hit on learned mail(s) " . $rows->pluck('qid')->implode(', ');
			$this->logger->info($msg);
			$this->syslogLogger->info($msg);
		} catch (Throwable $e) {
			$this->logger->error("[FuzzyService_recordHits] {$qid} could not record fuzzy hits: " . $e->getMessage());
		}
	}

	// the mails that hit learned mail $fuzzyId, newest first
	/** @return list<int> */
	public function getHitMailIds(int $fuzzyId, int $limit): array {
		return array_values(Row::intValues(App::capsule()->getConnection()->table(AppConfig::MAIL_LOG_FUZZY_HITS_TABLE)
			->where('fuzzy_id', $fuzzyId)
			->orderBy('mail_log_id', 'DESC')
			->limit($limit)
			->pluck('mail_log_id')
			->all(), 'mail_log_id'));
	}

	// the subset of $hashes held by learned mails other than $exceptId
	/**
	 * @param array<array-key, string> $hashes
	 * @return list<string>
	 */
	private function hashesHeldByOthers(array $hashes, ?int $exceptId = null): array {
		return array_values(array_filter($hashes, function ($hash) use ($exceptId): bool {
			$query = MailLogFuzzy::whereRaw('JSON_CONTAINS(hashes, JSON_QUOTE(?))', [$hash]);
			if ($exceptId !== null) {
				$query->whereKeyNot($exceptId);
			}
			return $query->exists();
		}));
	}

	/**
	 * Holders of $row's digests when none of them is in $row's list: rspamd
	 * keeps such a digest on unlearn, and with it $row's list slot, which only
	 * deleting the whole digest removes. As [['qid', 'flag']], empty if none.
	 *
	 * @return list<array{qid: string, flag: int}>
	 */
	public function orphanedSlotHolders(MailLogFuzzy $row): array {
		$hashes = array_values(array_unique($row->hashes));
		if ($hashes === []) {
			return [];
		}

		$table = AppConfig::MAIL_LOG_FUZZY_TABLE;
		$found = App::capsule()->getConnection()->select(
			// nosemgrep: rqwatch-raw-sql -- table name is an AppConfig constant; values bound
			"SELECT f.qid, f.flag, j.h FROM {$table} f, " .
			"JSON_TABLE(f.hashes, '$[*]' COLUMNS (h VARCHAR(128) PATH '$')) j " .
			"WHERE f.id <> ? AND j.h IN (" . implode(',', array_fill(0, count($hashes), '?')) . ")",
			array_merge([$row->id], $hashes)
		);

		$byHash = [];
		foreach ($found as $r) {
			// a NULL qid reads as '', as it always did
			$byHash[Row::string($r, 'h')][] = ['qid' => Row::nullableString($r, 'qid') ?? '', 'flag' => Row::int($r, 'flag')];
		}

		$holders = [];
		foreach ($byHash as $list) {
			// another holder in the same list keeps the slot legitimately
			if (!in_array($row->flag, array_column($list, 'flag'), true)) {
				foreach ($list as $h) {
					$holders[$h['qid']] = $h;
				}
			}
		}
		return array_values($holders);
	}

	public function unlearnLocal(MailLogFuzzy $row, string $unlearnedBy): void {
		$qid = (string) $row->qid;

		// a shared digest stays in rspamd until its last learned mail is unlearned
		$shared = $this->sharedHashes($row);
		$orphaned = $this->orphanedSlotHolders($row);
		$delete = array_values(array_diff($row->hashes, $shared));

		if ($delete !== []) {
			$this->deleteHashes($row->api_server, $delete, $row->flag, $qid);
		}
		$row->delete();

		$label = self::flags()[$row->flag]['label'] ?? "flag {$row->flag}";
		$kept = $shared !== [] ? ", kept " . count($shared) . " hash(es) shared with other learned mails" : '';
		$msg = "{$qid} unlearned from fuzzy '{$label}' (flag {$row->flag}, weight {$row->weight}){$kept} by '{$unlearnedBy}'";
		$this->logger->info($msg);
		$this->syslogLogger->info($msg);

		if ($orphaned !== []) {
			$this->logger->warning("{$qid} fuzzy '{$label}' slot stays active in rspamd: its hash is also learned in another list by " .
				implode(', ', array_column($orphaned, 'qid')));
		}
	}


	// re-add a learned mail with extra weight: rspamd adds to it, nothing is deleted
	public function addWeightLocal(MailLogFuzzy $row, int $weight, string $addedBy): void {
		$lf = "[FuzzyService_addWeightLocal]";
		$qid = (string) $row->qid;

		$this->checkWeight($weight);
		if ($row->weight + $weight > 65535) {
			throw new FuzzyException("Mail {$qid}: total weight would exceed 65535", FuzzyError::Conflict);
		}

		$maillog = $row->mailLog;
		if ($maillog === null || !$maillog->mail_stored) {
			throw new FuzzyException("Mail {$qid} is not stored", FuzzyError::Conflict);
		}

		$entry = $this->flagEntry($row->flag, $qid);
		$hashes = $this->fuzzyAdd($maillog, $row->flag, $weight, $lf);
		$merged = array_values(array_unique(array_merge($row->hashes, $hashes)));

		// rspamd cannot subtract: once added, this weight is kept even if recording fails
		try {
			$updated = App::capsule()
				->connection()
				->transaction(
					function () use ($row, $weight, $merged) {
						return MailLogFuzzy::whereKey($row->getKey())
							->increment('weight', $weight, ['hashes' => json_encode($merged)]);
					},
					attempts: AppConfig::MAX_DEADLOCK_ATTEMPTS
				);
		} catch (Throwable $e) {
			$this->logger->critical("{$lf} {$qid} weight {$weight} added in rspamd but not recorded: " . $e->getMessage());
			throw new FuzzyException("Mail {$qid}: weight added in rspamd but not recorded; see the log", FuzzyError::Internal);
		}

		if ($updated === 0) {
			$this->logger->critical("{$lf} {$qid} weight {$weight} added in rspamd but the fuzzy record is gone, hashes " .
				implode(',', $hashes));
			throw new FuzzyException("Mail {$qid} was unlearned meanwhile; see the log", FuzzyError::Conflict);
		}

		$msg = "{$qid} fuzzy '{$entry['label']}' (flag {$row->flag}) weight +{$weight}, now " .
			($row->weight + $weight) . ", by '{$addedBy}'";
		$this->logger->info($msg);
		$this->syslogLogger->info($msg);
	}

	/*
	 * POST to the fuzzy_mail API of another node. Throws with the remote
	 * error message, or one that names what went wrong.
	 */
	private function callApi(string $api_server, string $action, int $id, string $user, string $qid, ?int $flag = null, ?int $weight = null): void {
		$lf = "[FuzzyService_callApi]";
		$api_servers = Config::apiServers();
		$base = $api_servers[$api_server]['url'] ?? '';

		if ($base === '') {
			$this->logger->error("{$lf} API server '{$api_server}' does not exist in API_SERVERS or has an empty url. Check config.local.php");
			throw new FuzzyException("API server '{$api_server}' has no url in API_SERVERS", FuzzyError::Internal);
		}

		if (!Helper::mailApiCredentialsSet()) {
			$this->logger->warning("{$lf} MAIL_API_USER or MAIL_API_PASS not set or a published example value");
			throw new FuzzyException("MAIL_API_USER or MAIL_API_PASS not set or a published example value", FuzzyError::Internal);
		}

		// no redirects: a redirect can end on a page that answers 200
		$apiClient = new ApiClient(array_merge(
			$api_servers[$api_server]['options'] ?? [],
			['max_redirects' => 0]
		));

		try {
			$response = $apiClient->postWithAuth(
				$base . Config::getRequiredString('FUZZY_MAIL_API_PATH'),
				[
					'action' => $action,
					'id' => $id,
					'remote_user' => $user,
				] + ($flag !== null ? ['flag' => $flag] : [])
				  + ($weight !== null ? ['weight' => $weight] : []),
				Helper::env_required('MAIL_API_USER'),
				Helper::env_required('MAIL_API_PASS')
			);
			$code = $response->getStatusCode();
			$body = trim($response->getContent(false));
		} catch (Throwable $e) {
			$this->logger->error("{$lf} {$qid} {$action} via '{$api_server}' failed: " . $e->getMessage());
			throw new FuzzyException("API server '{$api_server}' is not reachable", FuzzyError::Upstream);
		}

		// only our API's exact reply counts as success
		if ($code === Response::HTTP_OK && $body === "Message {$action}ed") {
			return;
		}

		$this->logger->error("{$lf} {$qid} {$action} via '{$api_server}' returned {$code}: '" .
			mb_strimwidth($body, 0, 200, '...') . "'");

		if ($code === Response::HTTP_OK) {
			throw new FuzzyException("API server '{$api_server}' gave an unexpected reply ({$code})", FuzzyError::Upstream);
		}

		// our API answers in plain text; anything else is the web server
		if (in_array($code, [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN], true)) {
			$this->logger->warning("{$lf} Check remote web server access control as well as local and remote MAIL_API_USER, MAIL_API_PASS, MAIL_API_ACL, API_ENABLE");
			throw new FuzzyException("API server '{$api_server}' refused access ({$code})" .
				(($body !== '' && !str_contains($body, '<')) ? ": {$body}" : ''), FuzzyError::Internal);
		}

		if ($body === '' || str_contains($body, '<')) {
			throw new FuzzyException("API server '{$api_server}' gave an unexpected reply ({$code})", FuzzyError::Upstream);
		}

		throw new FuzzyException($body, FuzzyError::Upstream);
	}

	/** @param array<array-key, string> $hashes */
	private function deleteHashes(string $server, array $hashes, int $flag, string $qid): void {
		$this->call($server, '/fuzzydelhash', '', [
			'Flag' => (string) $flag,
			'Hash' => array_values($hashes),
		], $qid);
	}

	/**
	 * POST to the local rspamd controller. Returns the decoded JSON reply,
	 * throws on transport errors and non-200 replies.
	 *
	 * @param array<string, string|list<string>> $headers a list repeats the header (Hash)
	 * @return array<array-key, mixed>
	 */
	private function call(string $server, string $path, string $body, array $headers, string $qid): array {
		$lf = "[FuzzyService_call]";
		// the mail's server entry, as the web side checked; not our own alias
		$url = Config::apiServers()[$server]['fuzzy_url'] ?? '';

		if ($url === '') {
			$this->logger->error("{$lf} no fuzzy_url for API server '{$server}'. Check config.local.php");
			throw new FuzzyException("Fuzzy learning is not configured for '{$server}': no fuzzy_url", FuzzyError::Unavailable);
		}

		$password = Helper::env_string('RSPAMD_CONTROLLER_ENABLE_PASS') ?? '';
		if ($password !== '') {
			$headers['Password'] = $password;
		}

		try {
			$response = (new ApiClient())->postToRspamd(
				rtrim($url, '/') . $path, $body, $headers, self::TIMEOUT
			);
			$code = $response->getStatusCode();
			$content = $response->getContent(false);
		} catch (Throwable $e) {
			$this->logger->error("{$lf} {$qid} {$path} for '{$server}' failed: " . $e->getMessage());
			throw new FuzzyException("rspamd controller {$url} for '{$server}' is not reachable", FuzzyError::Upstream);
		}

		$reply = json_decode($content, true);

		if ($code !== Response::HTTP_OK || !is_array($reply)) {
			/** @var mixed $error */
			$error = is_array($reply) ? ($reply['error'] ?? null) : null;
			$err = is_string($error) ? $error : $content;
			$this->logger->error("{$lf} {$qid} {$path} for '{$server}' returned {$code}: '" .
				mb_strimwidth($err, 0, 200, '...') . "'");
			// rspamd's reply stays in the log: the message goes to an admin and,
			// through FuzzyMailApi, to the node that asked
			throw new FuzzyException($code === Response::HTTP_OK
				? "rspamd for '{$server}' gave an unexpected reply ({$code})"
				: "rspamd for '{$server}' refused the request ({$code})", FuzzyError::Upstream);
		}

		return $reply;
	}

	// /fuzzyadd the stored mail; returns the hashes rspamd reports
	/** @return array<array-key, string> */
	private function fuzzyAdd(MailLog $maillog, int $flag, int $weight, string $lf): array {
		$qid = (string) $maillog->qid;
		$location = (string) $maillog->mail_location;
		$file = Helper::quarantinedFile($location);
		$raw = $file === null ? false : file_get_contents($file);

		if ($raw === false || $raw === '') {
			$this->logger->error("{$lf} {$qid} file '{$location}' not readable");
			throw new FuzzyException("Mail {$qid} file not readable", FuzzyError::Internal);
		}

		$reply = $this->call($maillog->server, '/fuzzyadd', $raw, [
			'Flag' => (string) $flag,
			'Weight' => (string) $weight,
		], $qid);

		$hashes = self::replyHashes($reply['hashes'] ?? null);

		if ($hashes === null) {
			$this->logger->error("{$lf} {$qid} unexpected fuzzyadd reply: " . (string) json_encode($reply, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
			throw new FuzzyException("Unexpected reply from rspamd", FuzzyError::Upstream);
		}

		return $hashes;
	}

	/**
	 * The digests among $values: text in HASH_FORMAT, each once, in order.
	 * Anything else (not text, another format) is dropped.
	 * @param array<array-key, mixed> $values
	 * @return list<string>
	 */
	private static function digests(array $values): array {
		$digests = [];
		/** @var mixed $value */
		foreach ($values as $value) {
			if (!is_string($value)) {
				continue;
			}
			$match = preg_match(self::HASH_FORMAT, $value);
			if ($match === false) {
				throw new RuntimeException('preg_match() failed on a fuzzy digest: ' . preg_last_error_msg());
			}
			if ($match === 1) {
				$digests[] = $value;
			}
		}
		return array_values(array_unique($digests));
	}

	/**
	 * The hashes of a fuzzyadd reply, keys kept: every one text in
	 * HASH_FORMAT. Null for none, or for anything else among them.
	 * @return non-empty-array<array-key, string>|null
	 */
	private static function replyHashes(mixed $hashes): ?array {
		if (!is_array($hashes) || $hashes === []) {
			return null;
		}
		$valid = [];
		/** @var mixed $hash */
		foreach ($hashes as $key => $hash) {
			if (!is_string($hash) || preg_match(self::HASH_FORMAT, $hash) !== 1) {
				return null;
			}
			$valid[$key] = $hash;
		}
		return $valid;
	}

	private function checkWeight(?int $weight): void {
		if ($weight !== null && ($weight < 1 || $weight > 65535)) {
			throw new FuzzyException("Invalid weight {$weight}, must be 1-65535", FuzzyError::Conflict);
		}
	}

	// the configured list for $flag; refuses flags not in $fuzzy_learn_flags
	/** @return array{label: string, symbol: string, weight: int} */
	private function flagEntry(int $flag, string $qid): array {
		$flags = self::flags();

		if (!isset($flags[$flag])) {
			$alias = Helper::env_string('MY_API_SERVER_ALIAS') ?? '';
			$this->logger->error("[FuzzyService] {$qid} fuzzy flag {$flag} is not in fuzzy_learn_flags on '{$alias}'. Check config.local.php");
			throw new FuzzyException("Fuzzy flag {$flag} is not configured on '{$alias}'", FuzzyError::Unavailable);
		}

		return $flags[$flag];
	}

}
