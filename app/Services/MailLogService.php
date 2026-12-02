<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2025 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Services;

use App\Configuration\AppConfig;
use App\Configuration\Config;

use App\Core\App;
use App\Core\Database\Row;

use App\Utils\Helper;
use App\Utils\ParserWarnings;

use App\Models\MailLog;

use App\Core\Database\MigrationStatus;
use App\Inventory\Migrations;

use App\Inventory\MailObject;
use App\Inventory\MailAttachment;

use Psr\Log\LoggerInterface;

use Twig\Environment;

use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpFoundation\Response;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;

use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\QueryException;

use App\Core\Exception\QueryTimeoutException;

use App\Core\Routing\RouteName;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use Symfony\Component\Console\Output\OutputInterface;

use DateTime;
use DateInterval;
use DateTimeImmutable;

use Exception;
use InvalidArgumentException;

/**
 * @phpstan-import-type SearchFilter from SearchFilters
 * @phpstan-type MailStats array{count: int, first: string|null, last: string|null, stored: int, notified: int, released: int, has_virus: int, action: array<string, int>}
 * @phpstan-type ReportRow array{total: int, total_size: int|null, total_stored: int, ...<string, string|null>}
 */
final class MailLogService
{
	private LoggerInterface $logger;
	private MigrationStatus $migrationStatus;

	public const int CLEANDB_CHUNK = 1000;

	private ?bool $is_admin = null;
	private ?string $username = null;
	private ?string $email = null;
	/** @var array<int, string>|null */
	private ?array $user_aliases = null;

	protected int $items_per_page;
	protected int $q_items_per_page;
	protected int $max_items;

	/** @param array{is_admin?: bool|null, username?: string|null, user_id?: int|null, email?: string|null, user_aliases?: array<int, string>}|null $userContext */
	public function __construct(?array $userContext = null) {
		$this->logger = App::fileLogger();
		$this->migrationStatus = App::migrationStatus();

		if (is_array($userContext) && !empty($userContext)) {
			$this->is_admin = $userContext['is_admin'] ?? null;
			$this->username = $userContext['username'] ?? null;
			$this->email = $userContext['email'] ?? null;
			$this->user_aliases = $userContext['user_aliases'] ?? null;
		}

		$this->items_per_page = Config::getIntOr('items_per_page', 50);
		$this->q_items_per_page = Config::getIntOr('q_items_per_page', 31);
		$this->max_items = Config::getIntOr('max_items', 10000);
	}

	/**
	 * @template TModel of \Illuminate\Database\Eloquent\Model
	 * @param Builder<TModel> $query
	 */
	public static function getSqlFromQuery(Builder $query): string {
		//return vsprintf(str_replace('?', '"%s"', $query->toSql()), $query->getBindings());
		return Helper::sqlWithBindings($query->toSql(), $query->getBindings());
	}

	/*
	 Mirrors applyUserScope()'s CLI exemption: $is_admin is null for a
	 service built with no user context, which is every cron.
	*/
	private function adminFieldsAllowed(): bool {
		/** @psalm-suppress RedundantCondition CLI_MODE is defined per entry point */
		if (defined('CLI_MODE') && CLI_MODE) {
			return true;
		}

		return (bool) $this->is_admin;
	}

	/**
	 * @param Builder<MailLog> $query
	 * @param array<array-key, SearchFilter> $filters
	 * @return Builder<MailLog>
	 */
	public function getQueryByFilters(Builder $query, array $filters): Builder {
		if (!empty($filters)) {
			$filters = SearchFilters::getFilterByName($filters, $this->adminFieldsAllowed());
		}

		if (!empty($filters)) {
			// Date filters, for filterByVirus(), filterByLocalSymbol() and filterByMapHit()
			$days = [];
			foreach ($filters as $filter) {
				if (($filter['filter'] ?? null) === 'created_day'
				    && array_key_exists('choice', $filter)
				) {
					$days[] = [$filter['choice'], $filter['value']];
				}
			}

			foreach ($filters as $filter) {
				if (array_key_exists('filter', $filter) &&
				    array_key_exists('choice', $filter) &&
					 $filter['filter'] !== ''
				) {
						$f = $filter['filter'];
						$c = $filter['choice'];
						$v = $filter['value'];

						if ($f === 'mail_recipients') {
							$this->filterByRecipient($query, $c, $v);

							continue; // not a mail_logs column
						}

						if ($f === 'headers' || $f === 'symbols') {
							$this->filterByMailLogData($query, $f, $c, $v);

							continue; // don't run $query->where('headers', ...) on mail_logs
						}

						if ($f === 'virus') {
							$this->filterByVirus($query, $c, $v, $days);

							continue; // mail_log_viruses, not a mail_logs column
						}

						if ($f === 'local_symbol') {
							$this->filterByLocalSymbol($query, $c, $v, $days);

							continue; // mail_log_symbol_hits, not a mail_logs column
						}

						if ($c === 'LIKE') {
							$v = "%{$v}%";
						}
						if ($c === 'NOT LIKE') {
							$v = "%{$v}%";
						}
						if ($f === 'notification_skipped') {
							$this->filterByNotificationSkipped($query, $c, $v);

							continue; // not a mail_logs column
						}
						if ($f === 'fuzzy_hit') {
							$this->filterByFuzzyHit($query, $c, $v);

							continue; // mail_log_fuzzy_hits, not a mail_logs column
						}
						if ($f === 'map_hit') {
							$this->filterByMapHit($query, $c, $v, $days);

							continue; // mail_log_symbol_hits, not a mail_logs column
						}
						$query->where($f, $c, $v);
					}
					/* support NULL/NOT NULL
					else {
						if ($c === 'is null') {
							$query->whereNull($f);
						}
						if ($c === 'is not null') {
							$query->whereNotNull($f);
						}
					}
					*/
			}
		}
		return $query;
	}

	// mail that is or was in quarantine (expired keeps mail_location)
	/**
	 * @param Builder<MailLog> $query
	 * @return Builder<MailLog>
	 */
	private function whereEverStored(Builder $query): Builder {
		// indexed generated column of the same expression, once migrated
		if ($this->migrationStatus->everStoredCompleted()) {
			return $query->where('ever_stored', 1);
		}

		return $query->where(function (Builder $q) {
			$q->where('mail_stored', 1)
				->orWhere(function (Builder $q) {
					$q->whereNotNull('mail_location')
						->where('mail_location', '<>', '0');
				});
		});
	}

	/*
	 The operator the three filters below put into raw SQL. $c is a
	 SearchFilters::getChoices() value (getFilterByName() drops any other
	 choice); the match makes that hold here too, whatever the caller, and
	 throws on anything else.
	*/
	private function rawOperator(string $c): string {
		return match ($c) {
			'=', '<>', '>', '>=', '<', '<=', 'LIKE', 'NOT LIKE', 'REGEXP', 'NOT REGEXP' => $c,
			default => throw new InvalidArgumentException('Unknown filter operator'),
		};
	}

	/*
	 The cron marks a skipped notification as notified NULL. = and <> against
	 0/1 use notified_index; any other operator compares the 0/1 expression.
	 $c is always a SearchFilters::getChoices() value.
	*/
	/** @param Builder<MailLog> $query */
	private function filterByNotificationSkipped(Builder $query, string $c, string $v): void {
		if (in_array($c, ['=', '<>'], true) && in_array($v, ['0', '1'], true)) {
			if (($c === '=') === ($v === '1')) {
				$query->whereNull('notified');
			} else {
				$query->whereNotNull('notified');
			}
			return;
		}

		// nosemgrep: rqwatch-raw-sql -- $c is a SearchFilters::getChoices() operator; value bound
		$query->whereRaw("(`notified` IS NULL) {$this->rawOperator($c)} ?", [$v]);
	}

	/*
	 Fuzzy hit: the mail hit a learned mail (mail_log_fuzzy_hits). = and <>
	 against 0/1 are EXISTS / NOT EXISTS on mail_log_id_index; any other
	 operator compares the EXISTS as 0/1. $c is always a
	 SearchFilters::getChoices() value.
	*/
	/** @param Builder<MailLog> $query */
	private function filterByFuzzyHit(Builder $query, string $c, string $v): void {
		$id = $query->qualifyColumn('id');
		$exists = fn (QueryBuilder $q): QueryBuilder => $q->selectRaw('1')
			->from(AppConfig::MAIL_LOG_FUZZY_HITS_TABLE . ' as fh')
			->whereColumn('fh.mail_log_id', $id);

		if (in_array($c, ['=', '<>'], true) && in_array($v, ['0', '1'], true)) {
			$query->whereExists($exists, 'and', ($c === '=') !== ($v === '1'));
			return;
		}

		$sub = $exists($query->getQuery()->newQuery());
		// nosemgrep: rqwatch-raw-sql -- $c is a SearchFilters::getChoices() operator; subquery bindings passed
		$query->whereRaw("(EXISTS ({$sub->toSql()})) {$this->rawOperator($c)} ?", [...$sub->getBindings(), $v]);
	}

	/*
	 Map hit: the mail has a hit that counts for a map, as in the Map hits
	 report - its symbol is linked to a map, or it is credited to an entry.
	 Nearly every hit is mapped, so a positive EXISTS materializes the whole
	 hits table; with a Date range a scalar subquery probes per mail instead
	 (52 ms vs 0.31-0.81 s measured), without one EXISTS stays cheaper for
	 the stats (1.1 s vs 2.8 s). = 0 is NOT EXISTS, probed per mail either way.
	 Any other operator compares the EXISTS as 0/1. $c is always a
	 SearchFilters::getChoices() value.
	*/
	/**
	 * @param Builder<MailLog> $query
	 * @param list<array{string, string}> $days
	 */
	private function filterByMapHit(Builder $query, string $c, string $v, array $days): void {
		$ids = [];
		$names = array_keys(MapService::mappedSymbolSet());
		if ($names !== []) {
			$ids = $query->getQuery()->newQuery()
				->from(AppConfig::SYMBOL_NAMES_TABLE)
				->whereIn('name', $names)
				->pluck('id')
				->all();
		}

		$id = $query->qualifyColumn('id');
		$hits = fn (QueryBuilder $q): QueryBuilder => $q->selectRaw('1')
			->from(AppConfig::MAIL_LOG_SYMBOL_HITS_TABLE . ' as sh')
			->whereColumn('sh.mail_log_id', $id)
			->where(function (QueryBuilder $q) use ($ids) {
				$q->whereRaw('`sh`.`entry_model` <> 0');
				if ($ids !== []) {
					$q->orWhereIntegerInRaw('sh.symbol_id', $ids);
				}
			});

		if (!in_array($c, ['=', '<>'], true) || !in_array($v, ['0', '1'], true)) {
			$sub = $hits($query->getQuery()->newQuery());
			// nosemgrep: rqwatch-raw-sql -- $c is a SearchFilters::getChoices() operator; subquery bindings passed
			$query->whereRaw("(EXISTS ({$sub->toSql()})) {$this->rawOperator($c)} ?", [...$sub->getBindings(), $v]);
			return;
		}

		if (($c === '=') !== ($v === '1')) {
			$query->whereExists($hits, 'and', true);
			return;
		}

		$ranged = array_filter($days, fn ($d) => in_array($d[0], ['=', '<', '<=', '>', '>='], true));
		if ($ranged === []) {
			$query->whereExists($hits);
			return;
		}

		$sub = $hits($query->getQuery()->newQuery())->limit(1);
		// nosemgrep: rqwatch-raw-sql -- subquery from toSql(), its bindings passed
		$query->whereRaw("({$sub->toSql()}) IS NOT NULL", $sub->getBindings());
	}

	/*
	 Recipients live in mail_log_recipients, so the filter runs against the
	 relation. mail_recipients is not a mail_logs column, so the caller's
	 continue is mandatory for every choice, including the ones with no
	 branch here - falling through to $query->where() would give 'Unknown column'.

	 MailRecipientsMigration is in Migrations::REQUIRED, so the relation is
	 guaranteed populated at boot.
	*/
	/** @param Builder<MailLog> $query */
	private function filterByRecipient(Builder $query, string $c, string $v): void {
		$negate = in_array($c, ['<>', '!=', 'NOT LIKE', 'NOT REGEXP'], true);

		$op = match ($c) {
			'<>', '!='   => '=',
			'NOT LIKE'   => 'LIKE',
			'NOT REGEXP' => 'REGEXP',
			default      => $c,
		};

		$email = strtolower(trim($v));
		if ($op === 'LIKE') {
			$email = "%{$email}%";
		}

		// non-admins match only their own addresses: no probing for co-recipients
		$own = ($this->adminFieldsAllowed() || $this->is_admin === null) ? null : $this->getUserRecipientEmails();
		$constrain = function (Builder $q) use ($op, $email, $own): void {
			$q->where('recipient_email', $op, $email);
			if ($own !== null) {
				$q->whereIn('recipient_email', $own);
			}
		};

		if ($negate) {
			$query->whereDoesntHave('recipients', $constrain);
		} else {
			$query->whereHas('recipients', $constrain);
		}
	}

	/*
	 headers and symbols live only on mail_log_data.
	 MAIL_LOG_DATA is in Migrations::REQUIRED, so the relation is
	 guaranteed populated at boot and needs no status check.

	 Negation goes through whereDoesntHave with the positive operator rather
	 than passing NOT LIKE into whereHas: the two differ for a mail with no
	 mail_log_data row, and "does not contain" should include it.

	 symbols is declared JSON, which MariaDB stores as
	 longtext COLLATE utf8mb4_bin, so an uncollated compare is case-sensitive
	 and 'bayes_spam' would never match BAYES_SPAM. Comparing in the table's
	 own collation fixes that without touching the needle - symbol options
	 carry mixed-case URLs and hostnames, so upper-casing the value would
	 break searching on those. On headers, which already takes the table
	 default, the override is a no-op.
	*/
	/** @param Builder<MailLog> $query */
	private function filterByMailLogData(Builder $query, string $f, string $c, string $v): void {
		$negate = in_array($c, ['<>', '!=', 'NOT LIKE', 'NOT REGEXP'], true);

		$op = match ($c) {
			'=', '<>', '!=' => 'LIKE',
			'NOT LIKE'      => 'LIKE',
			'NOT REGEXP'    => 'REGEXP',
			default         => $c,
		};

		$val = $v;
		if ($op === 'LIKE') {
			$val = "%{$val}%";
		}

		$col = DB::connection()->raw(
			// nosemgrep: rqwatch-raw-sql -- $f is 'headers' or 'symbols' (getQueryByFilters)
			'`' . AppConfig::MAIL_LOG_DATA_TABLE . '`.`' . $f . '`'
			. ' COLLATE ' . AppConfig::DB_COLLATION
		);

		if ($negate) {
			$query->whereDoesntHave('mailLogData', function ($q) use ($col, $op, $val) {
				$q->where($col, $op, $val);
			});
		} else {
			$query->whereHas('mailLogData', function ($q) use ($col, $op, $val) {
				$q->where($col, $op, $val);
			});
		}
	}

	/*
	 * Virus filter on mail_log_viruses, matching the virus report's key:
	 * the name, or the antivirus symbol when the name is empty. = stays
	 * utf8mb4_bin (exact, as in the report, and sargable on name_day_index);
	 * the other operators compare case-insensitively like every filter.
	 * Alias vf, not v: scopeVirusQuery() nests this inside a query on v.
	 * $days are the search's Date filters, repeated on vf.created_day (the
	 * mail's own day, so the result is the same): without them a contains
	 * plus Date search walked mail_logs PRIMARY, 712 ms vs 3 ms measured.
	 */
	/**
	 * @param Builder<MailLog> $query
	 * @param list<array{string, string}> $days
	 */
	private function filterByVirus(Builder $query, string $c, string $v, array $days): void {
		$negate = in_array($c, ['<>', '!=', 'NOT LIKE', 'NOT REGEXP'], true);

		$op = match ($c) {
			'<>', '!='   => '=',
			'NOT LIKE'   => 'LIKE',
			'NOT REGEXP' => 'REGEXP',
			default      => $c,
		};

		$val = $v;
		if ($op === 'LIKE') {
			$val = "%{$val}%";
		}

		$collate = $op === '=' ? '' : ' COLLATE ' . AppConfig::DB_COLLATION;
		// nosemgrep: rqwatch-raw-sql -- $collate is '' or the DB_COLLATION constant
		$name = DB::connection()->raw('`vf`.`name`' . $collate);
		// nosemgrep: rqwatch-raw-sql -- $collate is '' or the DB_COLLATION constant
		$av = DB::connection()->raw('`vf`.`av`' . $collate);
		$id = $query->qualifyColumn('id');

		$query->whereExists(function (QueryBuilder $q) use ($name, $av, $op, $val, $id, $days) {
			$q->selectRaw('1')
				->from(AppConfig::MAIL_LOG_VIRUSES_TABLE . ' as vf')
				->whereColumn('vf.mail_log_id', $id);
			$this->whereDays($q, 'vf.created_day', $days);
			$q->where(function (QueryBuilder $q) use ($name, $av, $op, $val) {
				$q->where($name, $op, $val)
					->orWhere(fn (QueryBuilder $q): QueryBuilder => $q->where('vf.name', '')->where($av, $op, $val));
			});
		}, 'and', $negate);
	}

	/*
	 * Local symbol filter on mail_log_symbol_hits (the symbols matching
	 * $local_symbol_patterns or linked to a map). The names are resolved to
	 * ids first (symbol_names is small) and inlined: with a join to
	 * symbol_names the optimizer cannot see how few hits match and walked
	 * mail_logs PRIMARY (contains + Date 567 ms; the ids 22 ms). = stays
	 * utf8mb4_bin, exact like rspamd's names; the other operators compare
	 * case-insensitively. $days as in filterByVirus().
	 */
	/**
	 * @param Builder<MailLog> $query
	 * @param list<array{string, string}> $days
	 */
	private function filterByLocalSymbol(Builder $query, string $c, string $v, array $days): void {
		$negate = in_array($c, ['<>', '!=', 'NOT LIKE', 'NOT REGEXP'], true);

		$op = match ($c) {
			'<>', '!='   => '=',
			'NOT LIKE'   => 'LIKE',
			'NOT REGEXP' => 'REGEXP',
			default      => $c,
		};

		$val = $v;
		if ($op === 'LIKE') {
			$val = "%{$val}%";
		}

		$collate = $op === '=' ? '' : ' COLLATE ' . AppConfig::DB_COLLATION;
		$ids = $query->getQuery()->newQuery()
			->from(AppConfig::SYMBOL_NAMES_TABLE)
			// nosemgrep: rqwatch-raw-sql -- $collate is '' or the DB_COLLATION constant
			->where(DB::connection()->raw('`name`' . $collate), $op, $val)
			->pluck('id')
			->all();

		if ($ids === []) {
			// no such symbol: no mail has it, every mail lacks it
			if (!$negate) {
				$query->whereRaw('0 = 1');
			}
			return;
		}

		$id = $query->qualifyColumn('id');
		$query->whereExists(function (QueryBuilder $q) use ($ids, $id, $days) {
			$q->selectRaw('1')
				->from(AppConfig::MAIL_LOG_SYMBOL_HITS_TABLE . ' as sh')
				->whereColumn('sh.mail_log_id', $id)
				->whereIntegerInRaw('sh.symbol_id', $ids);
			$this->whereDays($q, 'sh.created_day', $days);
		}, 'and', $negate);
	}

	/*
	 * The search's Date filters repeated on a child table's created_day,
	 * which is the mail's own day: the result is the same, the plan a
	 * range on the child's index.
	 */
	/** @param list<array{string, string}> $days choice and value of each Date filter */
	private function whereDays(QueryBuilder $q, string $column, array $days): void {
		foreach ($days as [$dc, $dv]) {
			if ($dc === 'LIKE' || $dc === 'NOT LIKE') {
				$dv = "%{$dv}%";
			}
			$q->where($column, $dc, $dv);
		}
	}

	/** @param Builder<MailLog> $query */
	public function cleanDb(Builder $query, int $batch): int {
		if ($batch < 1) {
			$batch = self::CLEANDB_CHUNK;
		}

		$deleted = 0;

		// Each pass deletes the rows it just selected, so the same query
		// yields the next set — no offset, no lastId. MailLog has no soft
		// deletes, so a deleted row cannot match again. Peak memory is
		// $batch ids however far behind the cleanup is.
		while (true) {
			$ids = (clone $query)->orderBy('id')->limit($batch)->pluck('id')->all();

			if (empty($ids)) {
				break;
			}

			// what Eloquent's delete() runs when no onDelete is set, typed
			$removed = MailLog::whereIn('id', $ids)->toBase()->delete();

			if ($removed < 1) {
				// nothing went away; stop rather than spin
				break;
			}

			$deleted += $removed;
		}

		return $deleted;
	}

	/** @return Builder<MailLog> */
	public function getCleanUpDb(
		?OutputInterface $cli_output = null,
		?string $server = null
	): Builder {
		$fields = ['id', 'qid'];

		/*
		$query = MailLog::select($fields)
					->orderBy('id', 'DESC');
		*/

		$days = (int) (Helper::env_string('DATABASE_DAYS') ?? 366);
		$cutoffDate = new DateTime();
		$cutoffDate->sub(new DateInterval("P{$days}D")); // Subtract days

		$query = MailLog::select($fields)
					->where('created_day', '<', $cutoffDate->format('Y-m-d'));

		if ($server === '') {
			throw new InvalidArgumentException('getCleanUpDb(): server set but is empty');
		}
		if ($server !== null) {
			$query = $query->where('server', $server);
		}

		$query = $this->applyUserScope($query);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$query_str = self::getSqlFromQuery($query);
			if ($cli_output) {
				$cli_output->writeln("<info>{$query_str}</info>",
					OutputInterface::VERBOSITY_VERBOSE);
			} else {
				$this->logger->info($query_str);
			}
		}

		return $query;
	}

	private function getMailLog(int $id): MailLog {
		$lf = "[MailLogService_getMailLog]";
		$fields = MailLog::SELECT_FIELDS;

		$query = MailLog::select($fields)
			->with($this->getMailLogSymbolsRelations())
			->where('id', $id);

		$query = $this->applyUserScope($query);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		$log = $query
			->first();

		if (!$log) {
			$err = "Mail with ID '{$id}' not found";
			Helper::debug_exception_warn("{$lf} $err");
			throw new InvalidArgumentException($err);
		}

		return $log;
	}

	public function findMailLog(int $id): MailLog {
		$lf = "[MailLogService_findMailLog]";

		$query = MailLog::with($this->getMailLogSymbolsRelations());

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		$log = $query
			->find($id);

		if (!$log) {
			$err = "Mail with ID '{$id}' not found";
			Helper::debug_exception_warn("{$lf} $err");
			throw new InvalidArgumentException($err);
		}

		return $log;
	}

	public function getQuarantinedMailLog(int $id): MailLog {
		$lf = "[MailLogService_getQuarantinedMailLog]";
		$fields = MailLog::SELECT_FIELDS;

		$query = MailLog::select($fields)
			->with($this->getMailLogSymbolsRelations())
			->where('id', $id)
			->where('mail_stored', 1);

		$query = $this->applyUserScope($query);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		$log = $query->first();

		if (!$log) {
			$err = "Mail with ID '{$id}' not found";
			Helper::debug_exception_warn("{$lf} {$err}");
			throw new InvalidArgumentException($err);
		}

		return $log;
	}

	/*
	 * One page of the mails in $ids (newest first, already capped at
	 * max_items), fetched by primary key. For lists resolved elsewhere, such
	 * as map hits; a non-admin keeps only the mails in their scope.
	 */
	/**
	 * @param list<int> $ids
	 * @return LengthAwarePaginator<int, MailLog>
	 */
	public function getPaginatedByIds(array $ids, string $url, int $page = 1): LengthAwarePaginator {
		try {
			if (!$this->is_admin && $ids !== []) {
				/** @var list<int> $ids */
				$ids = $this->applyUserScope(MailLog::select('id')->whereIn('id', $ids))
					->orderBy('id', 'DESC')->pluck('id')->all();
			}
			return $this->paginateIds($ids, $url, $page);
		} catch (Exception $e) {
			$this->logger->error("MailLogService_getPaginatedByIds Query error: " . $e->getMessage());
			Helper::failRequest("Query error");
		}
	}

	/**
	 * @param list<int> $ids
	 * @return LengthAwarePaginator<int, MailLog>
	 */
	private function paginateIds(array $ids, string $url, int $page): LengthAwarePaginator {
		// already capped by the caller's limit
		$total = count($ids);
		// below 1 is page 1, as paginate() reads 0: array_slice() counts a negative offset from the end
		$pageIds = array_slice(
			$ids,
			(max(1, $page) - 1) * $this->items_per_page,
			$this->items_per_page
		);

		if (empty($pageIds)) {
			/** @var Collection<int, MailLog> $itemsForPage */
			$itemsForPage = new Collection();
		} else {
			$query = MailLog::select(MailLog::SELECT_FIELDS)
				->with($this->getMailLogSymbolsRelations())
				->whereIn('id', $pageIds)
				->orderBy('id', 'DESC');

			if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
				$this->logger->info(self::getSqlFromQuery($query));
			}

			$itemsForPage = $query->get();
		}

		// we need to enforce the upper limit,
		// that's why the manual LengthAwarePaginator paginator
		$paginator = new LengthAwarePaginator(
			$itemsForPage,
			$total,
			$this->items_per_page,
			$page
		);

		return $paginator->withPath($url);
	}

	// rspamd actions in their order; others found in the data follow
	public const array SYMBOL_REPORT_ACTIONS = [
		'no action', 'greylist', 'add header', 'rewrite subject', 'soft reject', 'reject', 'discard',
	];

	/*
	 * Rspamd symbols of the newest max_items mails matching $filters (of the
	 * last 7 days when there are no filters), as [mails read, actions shown,
	 * rows, since]: per symbol, mails, mails per action and the average
	 * score; since is the first day read when there were no filters.
	 * $local: only the symbols Rqwatch records (local rules and mapped
	 * symbols, from mail_log_symbol_hits), otherwise every symbol, from
	 * mail_log_data.symbols.
	 * $informational keeps symbols that scored 0 in every mail; $sort is
	 * 'mails' or 'score' (absolute average). Reads mail_log_data.symbols of
	 * each mail, so the max_items cap bounds the cost.
	 */
	/**
	 * the symbols report's order by score: the largest average score either way first, then by name
	 * @param array{name: string, avg_score: float, ...} $a
	 * @param array{name: string, avg_score: float, ...} $b
	 */
	private static function bySymbolScore(array $a, array $b): int {
		return [abs($b['avg_score']), $a['name']] <=> [abs($a['avg_score']), $b['name']];
	}

	/**
	 * the symbols report's order by mails: the most mails first, then by name
	 * @param array{name: string, mails: int, ...} $a
	 * @param array{name: string, mails: int, ...} $b
	 */
	private static function bySymbolMails(array $a, array $b): int {
		return [$b['mails'], $a['name']] <=> [$a['mails'], $b['name']];
	}

	/**
	 * @param array<array-key, SearchFilter> $filters
	 * @return array{int, list<string>, list<array<string, mixed>>, string|null}
	 */
	public function getSymbolsReport(array $filters, bool $informational, string $sort, int $limit, bool $local = false): array {
		$idQuery = $this->applyUserScope(
			$this->getQueryByFilters(MailLog::select('id'), $filters)
		);
		$db = App::capsule()->getConnection();
		$since = null;
		if ($filters === []) {
			/** @var \stdClass $day a SELECT without FROM returns one row */
			$day = $db->selectOne('SELECT CURDATE() - INTERVAL 6 DAY AS d');
			$since = Row::string($day, 'd');
			$idQuery->where('created_day', '>=', $since);
		}
		$idQuery->orderBy('id', 'DESC')->limit($this->max_items);

		$ids = $idQuery->toBase();
		$idSql = $ids->toSql();
		$bindings = $ids->getBindings();

		/** @var \stdClass $count COUNT(*) returns one row */
		// nosemgrep: rqwatch-raw-sql -- subquery from toSql(), its bindings passed
		$count = $db->selectOne("SELECT COUNT(*) AS n FROM ({$idSql}) ids", $bindings);
		$mails = Row::int($count, 'n');

		if ($local) {
			// one row per mail and symbol: a hit credited to several entries has several rows
			$source = "(SELECT DISTINCT h.symbol_id, h.mail_log_id, h.score"
				. " FROM ({$idSql}) ids"
				. " JOIN " . AppConfig::MAIL_LOG_SYMBOL_HITS_TABLE . " h ON h.mail_log_id = ids.id) jt"
				. " JOIN " . AppConfig::SYMBOL_NAMES_TABLE . " sn ON sn.id = jt.symbol_id"
				. " JOIN " . AppConfig::MAIL_LOGS_TABLE . " ml ON ml.id = jt.mail_log_id";
			$name = 'sn.name';
		} else {
			$source = "({$idSql}) ids"
				. " JOIN " . AppConfig::MAIL_LOGS_TABLE . " ml ON ml.id = ids.id"
				. " JOIN " . AppConfig::MAIL_LOG_DATA_TABLE . " md ON md.mail_log_id = ml.id"
				. " CROSS JOIN JSON_TABLE(md.symbols, '$[*]' COLUMNS ("
				. "name VARCHAR(128) PATH '$.name', score DOUBLE PATH '$.score')) jt";
			$name = 'jt.name';
		}

		$cells = $db->select(
			// nosemgrep: rqwatch-raw-sql -- fixed aliases, constants and toSql(); bindings passed
			"SELECT {$name} AS name, ml.action, COUNT(*) AS mails,"
			. " SUM(COALESCE(jt.score, 0) <> 0) AS scored, SUM(COALESCE(jt.score, 0)) AS score"
			. " FROM {$source}"
			. " GROUP BY {$name}, ml.action",
			$bindings
		);

		$rows = [];
		$seen = [];
		foreach ($cells as $c) {
			// a symbol without a name, or a mail without an action, is grouped under ''
			$name = Row::nullableString($c, 'name') ?? '';
			$action = Row::nullableString($c, 'action') ?? '';
			$cellMails = Row::int($c, 'mails');
			$rows[$name] ??= ['name' => $name, 'mails' => 0, 'actions' => [], 'scored' => 0, 'score' => 0.0];
			$rows[$name]['mails'] += $cellMails;
			$rows[$name]['actions'][$action] = $cellMails;
			$rows[$name]['scored'] += Row::int($c, 'scored');
			$rows[$name]['score'] += Row::float($c, 'score');
			$seen[$action] = true;
		}

		if (!$informational) {
			$rows = array_filter($rows, fn ($r) => $r['scored'] > 0);
		}
		$finished = [];
		foreach ($rows as $r) {
			$finished[] = ['name' => $r['name'], 'mails' => $r['mails'], 'actions' => $r['actions'], 'avg_score' => $r['score'] / (float) $r['mails']];
		}
		$rows = $finished;

		if ($sort === 'score') {
			usort($rows, self::bySymbolScore(...));
		} else {
			usort($rows, self::bySymbolMails(...));
		}
		$rows = array_slice($rows, 0, $limit);

		$extra = array_diff(array_keys($seen), self::SYMBOL_REPORT_ACTIONS);
		sort($extra);
		$actions = array_merge(array_values(array_intersect(self::SYMBOL_REPORT_ACTIONS, array_keys($seen))), $extra);

		return [$mails, $actions, $rows, $since];
	}

	/*
	 * Antivirus names of the virus mails matching $filters, per
	 * VirusService::WINDOWS: the top $limit names of each window, and the
	 * scan failures (symbols ending in _FAIL, rspamd's default name)
	 */
	/**
	 * @param array<array-key, SearchFilter> $filters
	 * @return array{array<string, list<array{virus: string, engines: string, mails: int}>>, list<array{virus: string, engines: string, windows: array<string, int>}>}
	 */
	public function getVirusReport(array $filters, int $limit): array {
		$counts = [];
		foreach (VirusService::WINDOW_SQL as $window => $condition) {
			$counts[] = "COUNT(DISTINCT IF(v.created_day {$condition}, v.mail_log_id, NULL)) AS {$window}";
		}

		$query = App::capsule()->getConnection()
			->table(AppConfig::MAIL_LOG_VIRUSES_TABLE . ' as v')
			// nosemgrep: rqwatch-raw-sql -- built from VirusService::WINDOW_SQL constants
			->selectRaw("RIGHT(v.av, 5) = '_FAIL' AS fail, IF(v.name = '', v.av, v.name) AS virus,"
				. " GROUP_CONCAT(DISTINCT v.av ORDER BY v.av SEPARATOR ', ') AS engines, "
				. implode(', ', $counts))
			// nosemgrep: rqwatch-raw-sql -- VirusService::WINDOW_SQL constant
			->whereRaw('v.created_day ' . VirusService::WINDOW_SQL['month'])
			->groupBy('fail', 'virus');

		$this->scopeVirusQuery($query, $filters);

		$windows = array_fill_keys(array_keys(VirusService::WINDOWS), []);
		$failures = [];
		foreach ($query->get() as $r) {
			$row = ['virus' => Row::nullableString($r, 'virus') ?? '', 'engines' => Row::nullableString($r, 'engines') ?? ''];
			$counts = [];
			foreach (array_keys(VirusService::WINDOWS) as $window) {
				$counts[$window] = Row::int($r, $window);
			}
			/** @var array{today: int, yesterday: int, week: int, month: int} $counts every WINDOWS key, filled above */
			if (Row::nullableInt($r, 'fail') === 1) {
				$failures[] = $row + ['windows' => $counts];
				continue;
			}
			foreach ($counts as $window => $mails) {
				if ($mails > 0) {
					$windows[$window][] = $row + ['mails' => $mails];
				}
			}
		}

		foreach ($windows as &$rows) {
			usort($rows, fn (array $a, array $b) => [$b['mails'], $a['virus']] <=> [$a['mails'], $b['virus']]);
			$rows = array_slice($rows, 0, $limit);
		}
		unset($rows);
		usort($failures, fn ($a, $b) => [$b['windows']['month'], $a['virus']] <=> [$a['windows']['month'], $b['virus']]);

		return [$windows, $failures];
	}

	/*
	 * Ids of the mails behind one virus report count, newest first, capped at
	 * max_items: $virus is the report's key (the name, or the antivirus symbol
	 * when the name is empty), $fail the failures table
	 */
	/**
	 * @param array<array-key, SearchFilter> $filters
	 * @return list<int>
	 */
	public function getVirusMailIds(array $filters, string $virus, string $window, bool $fail): array {
		$query = App::capsule()->getConnection()
			->table(AppConfig::MAIL_LOG_VIRUSES_TABLE . ' as v')
			->distinct()
			->select('v.mail_log_id')
			// not IF(name = '', av, name) = ?, which cannot use name_day_index
			->where(function (QueryBuilder $q) use ($virus) {
				$q->where('v.name', $virus)
					->orWhere(fn (QueryBuilder $q): QueryBuilder => $q->where('v.name', '')->where('v.av', $virus));
			})
			// nosemgrep: rqwatch-raw-sql -- $window checked against VirusService::WINDOWS by the caller
			->whereRaw('v.created_day ' . VirusService::WINDOW_SQL[$window])
			->whereRaw("RIGHT(v.av, 5) " . ($fail ? '=' : '<>') . " '_FAIL'");

		$this->scopeVirusQuery($query, $filters);

		return array_values(Row::intValues($query->orderBy('v.mail_log_id', 'DESC')
			->limit($this->max_items)
			->pluck('mail_log_id')
			->all(), 'mail_log_id'));
	}

	/*
	 * The search (but its Date filters) and user scope on a mail_log_viruses
	 * query, unless an admin has no filters; nothing more in the subquery, or
	 * the optimizer drives from mail_logs
	 */
	/** @param array<array-key, SearchFilter> $filters */
	private function scopeVirusQuery(QueryBuilder $query, array $filters): void {
		$filters = VirusService::reportFilters($filters);
		if ($filters !== [] || !$this->is_admin) {
			$ids = $this->applyUserScope($this->getQueryByFilters(MailLog::select('id'), $filters));
			$query->whereIn('v.mail_log_id', $ids->toBase());
		}
	}

	// a query stopped by max_statement_time
	private static function isStatementTimeout(QueryException $e): bool {
		// the driver's error code, an int (or its digits)
		return in_array($e->errorInfo[1] ?? null, [1969, '1969'], true);
	}

	/**
	 * @param array<array-key, SearchFilter> $filters
	 * @return LengthAwarePaginator<int, MailLog>
	 */
	public function getPaginatedAll(
		array $filters,
		string $url,
		int $page = 1
	): LengthAwarePaginator {

		$lf = "MailLogService_getPaginatedAll";

		// Resolve the matching ids first, capped at max_items.
		//
		// With a small LIMIT and `order by id desc` MariaDB walks the PRIMARY
		// key backwards and stops once it has enough rows, skipping the sort.
		// When fewer rows match than the LIMIT asks for, that walk never
		// terminates early and scans the whole table. At max_items the
		// estimated walk cost always loses to a range scan on the filtered
		// columns, so the plan stays stable regardless of match count.
		$idQuery = $this->applyUserScope(
			$this->getQueryByFilters(MailLog::select('id'), $filters)
		)
			->orderBy('id', 'DESC')
			->limit($this->max_items);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($idQuery));
		}

		try {
			// pluck() goes through toBase(), so no eager loads fire here
			/** @var list<int> $ids */
			$ids = $idQuery->pluck('id')->all();

			$logs = $this->paginateIds($ids, $url, $page);
		} catch (QueryException $e) {
			if (self::isStatementTimeout($e)) {
				$this->logger->warning("{$lf} query stopped by max_statement_time: " . $e->getMessage());
				throw new QueryTimeoutException("The search took too long and was stopped", 0, $e);
			}
			$this->logger->error("{$lf} Query error: " . $e->getMessage());
			Helper::failRequest("Query error");
		} catch (Exception $e) {
			$this->logger->error("{$lf} Query error: " . $e->getMessage());
			Helper::failRequest("Query error");
		}

		return $logs;
	}

	/**
	 * One row per value of $field: the value under $field's own name, as
	 * the template and the day chart read it, then total, total_size (null
	 * when none of the mails has a size) and total_stored.
	 * @param array<array-key, SearchFilter> $filters
	 * @return list<ReportRow>
	 */
	public function getReports(
		array $filters,
		string $field,
		string $mode = 'count'
	): array {

		$lf = "MailLogService_getReports";

		/*
		 $field is interpolated into selectRaw() below, including the
		 default branch's "{$field} AS {$field}". The whitelist belongs here
		 and not only at the caller: this method is public, and a second
		 caller added without MailLogController's in_array() gate would be
		 an injection. Fail closed with no rows; the caller keeps its own
		 check because it owns the flash message and the redirect.
		*/
		if (!in_array($field, MailLog::REPORT_FIELDS, true)
		    || (!$this->adminFieldsAllowed() && in_array($field, MailLog::ADMIN_ONLY_FIELDS, true))
		) {
			$this->logger->error("{$lf} rejected field: {$field}");
			return [];
		}

		switch($field) {
			case 'mail_from_domain':
			case 'mime_from_domain':
			case 'mime_to_domain':
				$baseField = str_replace('_domain', '', $field);
				// nosemgrep: rqwatch-raw-sql -- $field checked against MailLog::REPORT_FIELDS above
				$query = MailLog::selectRaw("LOWER(TRIM(TRAILING '>' FROM SUBSTRING_INDEX({$baseField}, '@', -1))) AS {$field}, COUNT(*) AS total, SUM(size) as total_size, SUM(mail_stored) AS total_stored")
				                ->where($baseField, 'LIKE', '%@%')
				                ->groupBy($field);
				break;
			case 'mail_recipients':
				$query = MailLog::selectRaw("mlr.recipient_email AS mail_recipients, COUNT(*) AS total, SUM(size) as total_size, SUM(mail_stored) AS total_stored")
				                ->join(AppConfig::MAIL_LOG_RECIPIENTS_TABLE . ' as mlr', 'mlr.mail_log_id', '=', 'mail_logs.id')
				                ->groupBy('mlr.recipient_email');
				break;
			case 'mail_recipients_domain':
				$query = MailLog::selectRaw("LOWER(TRIM(TRAILING '>' FROM SUBSTRING_INDEX(mlr.recipient_email, '@', -1))) AS mail_recipients_domain, COUNT(*) AS total, SUM(size) as total_size, SUM(mail_stored) AS total_stored")
				                ->join(AppConfig::MAIL_LOG_RECIPIENTS_TABLE . ' as mlr', 'mlr.mail_log_id', '=', 'mail_logs.id')
				                ->where('mlr.recipient_email', 'LIKE', '%@%')
				                ->groupBy('mail_recipients_domain');
				break;
			case 'date':
				if ($mode === 'month') {
					// Ever stored: purging clears mail_stored but keeps mail_location,
					// so months past QUARANTINE_DAYS would otherwise read 0.
					$stored = $this->migrationStatus->everStoredCompleted()
						? 'ever_stored'
						: "(mail_stored = 1 OR mail_location IS NOT NULL AND mail_location <> '0')";
					$query = MailLog::selectRaw("DATE_FORMAT(MIN(created_day), '%Y-%m') AS date, COUNT(*) AS total, SUM(size) as total_size, SUM({$stored}) AS total_stored")
						->groupByRaw('EXTRACT(YEAR_MONTH FROM created_day)');
				} else {
					$query = MailLog::selectRaw("created_day AS date, COUNT(*) AS total, SUM(size) as total_size, SUM(mail_stored) AS total_stored")
						->groupBy('created_day');
				}
				break;
			default:
				//$fields = [ $field, DB::connection()->raw('count(*) as total') ];
				//$query = MailLog::select($fields);
				// nosemgrep: rqwatch-raw-sql -- $field checked against MailLog::REPORT_FIELDS above
				$query = MailLog::selectRaw("{$field} AS {$field}, COUNT(*) AS total, SUM(size) as total_size, SUM(mail_stored) AS total_stored")
				                ->groupBy($field);
				break;
		}

		$query = $this->getQueryByFilters($query, $filters);
		$query = $this->applyUserScope($query);

		// Both scopes: applyUserScope's whereExists is implied by the whereIn
		// below, but it materialises into the semi-join that keeps mlr cheap.
		if (in_array($field, ['mail_recipients', 'mail_recipients_domain'], true)) {
			$query = $this->applyRecipientScope($query);
		}

		if ($mode === 'volume') {
			$query->orderBy('total_size', 'DESC');
		} elseif ($mode === 'stored') {
			$query->orderBy('total_stored', 'DESC');
		} elseif ($field == 'date' && in_array($mode, ['day', 'month'], true)) {
			$query->orderByDesc('date');
		} else {
			$query->orderBy('total', 'DESC');
		}

		$query->limit(Config::getIntOr('top_reports', 30));

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		try {
			$result = $query->toBase()->get();
		} catch (Exception $e) {
			$this->logger->error("{$lf} Query error: " . $e->getMessage());
			Helper::failRequest("Query error");
		}

		// the base rows: every report field is text (a string cast, or an alias)
		$rows = [];
		foreach ($result as $r) {
			$rows[] = [
				$field => Row::nullableString($r, $field),
				'total' => Row::int($r, 'total'),
				'total_size' => Row::nullableInt($r, 'total_size'),
				'total_stored' => Row::int($r, 'total_stored'),
			];
		}
		return $rows;
	}

	/*
	 SearchForm now rejects an invalid REGEXP before it can be stored, which
	 removes the one trigger reachable from the form. This is the backstop
	 for the rest: a lock wait or deadlock during the stats query, a lost
	 connection, or a pattern this PCRE2 build accepts and the server's
	 rejects.

	 The body is a separate method so the catch covers every statement it
	 issues without re-indenting them. Returning zeroed stats would render
	 a page reporting no matches, indistinguishable from a search that
	 legitimately found none, so failure is null and the caller drops the
	 whole statistics block.

	 Null rather than failRequest() because search() persists the filter to
	 the session before this runs, and the only Remove links live in
	 search.twig — killing the response leaves the page failing on every
	 later visit. The stats are the sole query on that route, so degrading
	 them renders the filter list and its Remove links instead.
	*/
	/**
	 * @param array<array-key, SearchFilter> $filters
	 * @return MailStats|null
	 */
	public function getStats(array $filters): ?array {
		$lf = "MailLogService_getStats";

		try {
			return $this->collectStats($filters);
		} catch (QueryException $e) {
			if (self::isStatementTimeout($e)) {
				$this->logger->warning("{$lf} query stopped by max_statement_time: " . $e->getMessage());
				throw new QueryTimeoutException("Statistics took too long and were stopped", 0, $e);
			}
			$this->logger->error("{$lf} Query error: " . $e->getMessage());

			return null;
		} catch (Exception $e) {
			$this->logger->error("{$lf} Query error: " . $e->getMessage());
			return null;
		}
	}

	/**
	 * @param array<array-key, SearchFilter> $filters
	 * @return MailStats
	 */
	private function collectStats(array $filters): array {
		$fields = ['id'];

		$query = MailLog::select($fields);
		$query = $this->getQueryByFilters($query, $filters);
		$query = $this->applyUserScope($query);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		// Count and boundary ids in one pass; first/last are read by PK.
		/** @var \stdClass $agg an aggregate without GROUP BY always returns one row */
		$agg = (clone $query)->toBase()
			->select(DB::connection()->raw('COUNT(*) AS cnt, MIN(id) AS first_id, MAX(id) AS last_id'))
			->first();
		$stats = [];
		$stats['count'] = Row::int($agg, 'cnt');

		if (($stats['count']) > 0) {
			$firstId = Row::int($agg, 'first_id');
			$lastId = Row::int($agg, 'last_id');
			$dates = Row::stringValues(MailLog::query()->toBase()
				->whereIn('id', [$firstId, $lastId])
				->pluck('created_at', 'id')
				->all(), 'created_at');
			$stats['first'] = $dates[$firstId] ?? null;
			$stats['last'] = $dates[$lastId] ?? null;
			$stats['stored'] = (clone $query)->where('mail_stored', 1)->count();
			$stats['notified'] = (clone $query)->where('notified', 1)->count();
			$stats['released'] = (clone $query)->where('released', 1)->count();
			$stats['has_virus'] = (clone $query)->where('has_virus', 1)->count();

			// a mail without an action is counted under ''
			$stats['action'] = [];
			foreach ((clone $query)
				->selectRaw('action, COUNT(*) as cnt')
				->groupBy('action')
				->orderBy('cnt', 'DESC')
				->orderBy('action')
				->toBase()
				->get() as $row) {
				$stats['action'][Row::nullableString($row, 'action') ?? ''] = Row::int($row, 'cnt');
			}

			$stats['action'] = array_merge([
				'no action'       => 0,
				'add header'      => 0,
				'rewrite subject' => 0,
				'reject'          => 0,
				'discard'         => 0,
			], $stats['action']);

			return $stats;
		}

		return array(
			'count' => 0,
			'last' => null,
			'first' => null,
			'stored' => 0,
			'notified' => 0,
			'released' => 0,
			'has_virus' => 0,
			'action' => [
				'no action' => 0,
				'add header' => 0,
				'rewrite subject' => 0,
				'reject' => 0,
				'discard' => 0,
			],
		);
	}

	/** @return LengthAwarePaginator<int, MailLog> */
	public function getPaginatedDay(string $date, string $url, int $page = 1): LengthAwarePaginator {
		$fields = MailLog::SELECT_FIELDS;

		$query = MailLog::select($fields)
			->with($this->getMailLogSymbolsRelations())
			->select($fields);

		$query->where('created_day', $date);

		$query = $query
			->orderBy('id', 'DESC');

		$query = $this->applyUserScope($query);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		return $query
			->paginate($this->items_per_page, $fields, 'page', $page)
			->withPath($url);
	}

	/** @return LengthAwarePaginator<int, MailLog> */
	public function getPaginatedQuarantineDay(string $date, string $url, int $page = 1): LengthAwarePaginator {
		$fields = MailLog::SELECT_FIELDS;

		$query = MailLog::select($fields)
			->with($this->getMailLogSymbolsRelations());

		$query->where('created_day', $date);

		$query = $query
			->where('mail_stored', 1)
			->orderBy('id', 'DESC');

		$query = $this->applyUserScope($query);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		return $query
			->paginate($this->items_per_page, $fields, 'page', $page)
			->withPath($url);
	}

	/** @return LengthAwarePaginator<int, MailLog> */
	public function getPaginatedQuarantineMonth(?string $month, string $url, int $page = 1): LengthAwarePaginator {
		$fields = MailLog::SELECT_FIELDS;

		$month ??= (new DateTimeImmutable())->format('Y-m');
		$start = DateTimeImmutable::createFromFormat('!Y-m', $month);
		if ($start === false || $start->format('Y-m') !== $month) {
			throw new InvalidArgumentException("Invalid month '{$month}'");
		}
		$end = $start->modify('+1 month');

		$idQuery = MailLog::select('id')
			->where('created_day', '>=', $start->format('Y-m-d'))
			->where('created_day', '<', $end->format('Y-m-d'));

		// no ORDER BY or LIMIT: either makes MariaDB walk PRIMARY backwards; sorted in PHP
		$idQuery = $this->applyUserScope($this->whereEverStored($idQuery));

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($idQuery));
		}

		$ids = array_values(Row::intValues($idQuery->pluck('id')->all(), 'id'));
		rsort($ids, SORT_NUMERIC);
		// below 1 is page 1, as paginate() reads 0: array_slice() counts a negative offset from the end
		$pageIds = array_slice($ids, (max(1, $page) - 1) * $this->items_per_page, $this->items_per_page);

		/** @var Collection<int, MailLog> $items */
		$items = empty($pageIds)
			? new Collection()
			: MailLog::select($fields)
				->with($this->getMailLogSymbolsRelations())
				->whereIn('id', $pageIds)
				->orderBy('id', 'DESC')
				->get();

		return (new LengthAwarePaginator($items, count($ids), $this->items_per_page, $page))
			->withPath($url);
	}

	/** @return LengthAwarePaginator<int, MailLog> rows of day and cnt */
	public function getPaginatedQuarantine(string $url, int $page = 1): LengthAwarePaginator {
		$query = MailLog::selectRaw('created_day as day, COUNT(*) as cnt');

		$query = $query
			->where('mail_stored', 1)
			->groupByRaw('day')
			->orderByDesc('day')
			->limit((int)Helper::env_required('QUARANTINE_DAYS'));

		$query = $this->applyUserScope($query);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		// days
		return $query
			->paginate($this->q_items_per_page, ['day', 'cnt'], 'page', $page)
			->withPath($url);
	}

	/** @return LengthAwarePaginator<int, MailLog> rows of month and cnt */
	public function getPaginatedQuarantinePerMonth(string $url, int $page = 1): LengthAwarePaginator {
		$query = MailLog::selectRaw("DATE_FORMAT(created_day, '%Y-%m') AS month, COUNT(*) as cnt");

		$query = $this->whereEverStored($query)
			->groupByRaw('month')
			->orderByDesc('month');

		$query = $this->applyUserScope($query);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		// months
		$months = $query->get();

		return new LengthAwarePaginator(
			$months->forPage($page, $this->q_items_per_page)->values(),
			$months->count(),
			$this->q_items_per_page,
			$page,
			['path' => $url]
		);
	}

	/**
	 * Total mails per created_day in [$from, $to], user-scoped.
	 * Grouped on the raw column so created_day_index streams in order
	 * (no temporary table): 0.26 s vs 0.78 s for DATE_FORMAT grouping
	 * over the whole history (production, Oct 2026).
	 *
	 * @return array<string, int> 'Y-m-d' => total
	 */
	public function getDailyTotals(string $from, string $to): array {
		$query = MailLog::selectRaw('created_day AS day, COUNT(*) AS total')
			->whereBetween('created_day', [$from, $to])
			->groupBy('created_day');

		$query = $this->applyUserScope($query);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		$totals = [];
		foreach ($query->toBase()->get() as $row) {
			$totals[Row::string($row, 'day')] = Row::int($row, 'total');
		}

		return $totals;
	}

	public function detailById(int $id): MailLog {
		$lf = "[MailLogService_detailById]";
		$query = MailLog::with($this->getMailLogRelations())
			->where('id', $id);

		$query = $this->applyUserScope($query);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		$log = $query->first();

		if (!$log) {
			$err = "Mail with ID '{$id}' not found";
			Helper::debug_exception_warn("{$lf} {$err}");
			throw new InvalidArgumentException($err);
		}

		return $log;
	}

	public function detailByQid(string $qid): MailLog {
		$lf = "MailLogService_detailByQid";

		$query = MailLog::with($this->getMailLogRelations())
			->where('qid', $qid);

		$query = $this->applyUserScope($query);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		$log = $query->first();
		if (!$log) {
			$err = "Mail with QID '{$qid}' not found";
			Helper::debug_exception_warn("{$lf} {$err} by user: '" . (string) $this->username . "'");
			throw new InvalidArgumentException($err);
		}
		return $log;
	}

	/** @return array{log: MailLog, symbols: list<string>, virus_found: string|null, received: array<array-key, mixed>|null} */
	public function detail(string $type, string|int $value): array {
		$lf = "MailLogService_detail";

		$check = Helper::check_id_qid($type, $value);

		if ($check['error'] !== false) {
			$err = "Error: {$check['error']}";
			Helper::debug_exception_err("{$lf} {$err}");
			throw new InvalidArgumentException($err);
		}

		if ($check['id'] !== false) {
			// has applyUserScope
			// throws InvalidArgumentException if no mail found
			$log = $this->detailById($check['id']);
		}
		elseif ($check['qid'] !== false) {
			// has applyUserScope
			// throws InvalidArgumentException if no mail found
			$log = $this->detailByQid($check['qid']);
		}
		else {
			$err = "Unknown error";
			Helper::debug_exception_err("{$lf} {$err}");
			throw new InvalidArgumentException($err);
		}

		/*
		 Local, not $log->symbols = [] -- the accessor reads mail_log_data,
		 so a write to the model attribute is ignored on the next read
		*/
		$symbols = $log->symbols ?? [];

		// order symbols by score and show printable information only: all of it, without options, or none
		$shown = self::symbolsShownTo($this->adminFieldsAllowed());
		$ar = Helper::format_symbols($symbols, $log->score, $log->has_virus, $shown === 'all');

		/** @psalm-suppress RiskyTruthyFalsyComparison '' and '0' are no headers */
		if ($log->headers) {
			$received = Helper::extract_mail_relays($log->headers);
		} else {
			$received = null;
		}

		return array(
			'log' => $log,
			'symbols' => $shown === 'none' ? [] : $ar['symbols'],
			'virus_found' => $ar['virus_found'],
			'received' => $received,
		);
	}

	public function getMailObjectLocal(int $id): MailObject {
		$lf = "[MailLogService_getMailObjectLocal]";

		if (empty($id)) {
			$this->logger->error("{$lf} empty mail id");
			Helper::debug_exception_err("{$lf} empty mail id");
			throw new Exception("Error. Contact admin");
		}

		try {
			// has applyUserScope
			$ar = $this->detail('id', $id);
		} catch (InvalidArgumentException $e) {
			$err = "{$lf} Mail with ID '{$id}' not found";
			Helper::debug_exception_warn($err);
			throw new Exception($err);
		}

		$mailobject = new MailObject($ar);

		if (!$mailobject->isMailStored()) {
			$err = "{$lf} Mail with ID '{$id}' not stored";
			Helper::debug_exception_err($err);
			throw new Exception($err);
		}

		// only a regular file under QUARANTINE_DIR, whatever the row says
		$location = Helper::quarantinedFile((string) $mailobject->getMailLocation());
		if ($location === null) {
			$err = "{$lf} File '{$mailobject->getMailLocation()}' not found";
			Helper::debug_exception_err($err);
			throw new Exception($err);
		}

		$mailobject->setPath($location);
		$mailobject->setMessageBody();
		$mailobject->setAttached();
		$this->logParserWarnings($mailobject);

		return $mailobject;
	}

	// what the mail parsers warned of while reading a mail, with its id and qid (they would go to PHP's error log unattributed)
	private function logParserWarnings(MailObject $mailobject): void {
		$log = $mailobject->getMailLog();
		foreach ($mailobject->getParserWarnings() as $warning) {
			$this->logger->log(ParserWarnings::level($warning), "[MailLogService] mail {$log->id} (qid {$log->qid}): mail parser: {$warning}");
		}
	}

	public function getMailObjectViaApi(int $id, string $api_server): MailObject {
		$lf = "[MailLogService_getMailObjectViaApi]";

		if (empty($id)) {
			Helper::debug_exception_err("{$lf} empty mail id");
			throw new Exception("Error. Contact admin");
		}
		if (empty($api_server)) {
			Helper::debug_exception_err("{$lf} empty api server");
			throw new Exception("Error. Contact admin");
		}

		// get details from DB locally
		try {
			// has applyUserScope
			$ar = $this->detail('id', $id);
		} catch (InvalidArgumentException $e) {
			Helper::debug_exception_warn("{$lf} InvalidArgumentException for id {$id}: " . $e->getMessage());
			throw new Exception($e->getMessage());
		}

		$mailobject = new MailObject($ar);

		if (!$mailobject->isMailStored()) {
			Helper::debug_exception_err("{$lf} Mail with id {$id} is not stored");
			throw new Exception("Mail with id {$id} is not stored");
		}

		// get raw mail from remote API server
		$api_servers = Config::apiServers();

		$base = $api_servers[$api_server]['url'] ?? '';
		if (!array_key_exists($api_server, $api_servers) || $base === '') {
			Helper::debug_exception_err("{$lf} API server '{$api_server}' does not exist in API_SERVERS or has an empty url. Check config.local.php");
			throw new Exception("Error. Contact admin");
		}
		// XXX have not checked if it works with remote /subfolder in WEB_BASE
		$url = $base . Config::getRequiredString('GET_MAIL_API_PATH');

		// no redirects: a redirect can end on a page that answers 200
		$apiClient = new ApiClient(array_merge(
			$api_servers[$api_server]['options'] ?? [],
			['max_redirects' => 0]
		));

		$data = array(
			'id' => $id,
			'remote_user' => $this->email
		);

		$response = $apiClient->postWithAuth(
			$url,
			$data,
			Helper::env_required('MAIL_API_USER'),
			Helper::env_required('MAIL_API_PASS')
		);

		try {
			$statusCode = $response->getStatusCode();
			$mail_file = $response->getContent(false); // Don't throw on error status

			if ($statusCode === Response::HTTP_FORBIDDEN) {
				$this->logger->error("{$lf} wrong response code: {$statusCode} Forbidden, from API server '{$api_server}'. API server said: '" . mb_strimwidth($mail_file, 0, 200, '...') . "'");
				// our API returns this
				if ($mail_file == 'Permission denied') {
					$this->logger->warning("{$lf} Check local and remote MAIL_API_USER, MAIL_API_PASS, MAIL_API_ACL");
				} else {
					// apache returns full http response
					$this->logger->warning("{$lf} Check remote web server access control as well as local and remote MAIL_API_USER, MAIL_API_PASS, MAIL_API_ACL, API_ENABLE");
				}
				throw new Exception("Error. Contact admin");
			} elseif ($statusCode !== Response::HTTP_OK) {
				$this->logger->error("{$lf} wrong response code: {$statusCode} from API server '{$api_server}'. API server said: '" . mb_strimwidth($mail_file, 0, 200, '...') . "'");
				throw new Exception("Error. Contact admin");
			}
		// SSL/TLS problems
		} catch (TransportException $e) {
			Helper::debug_exception_err("{$lf} problem: " . $e->getMessage());
			throw new Exception("Error. Contact admin");
		} catch (Exception $e) {
			Helper::debug_exception_err("{$lf} problem: " . $e->getMessage());
			throw new Exception("Error. Contact admin");
		}

		$mailobject->setText($mail_file);
		$mailobject->setMessageBody();
		$mailobject->setAttached();
		$this->logParserWarnings($mailobject);
		return $mailobject;
	}

	public function getMailObject(int $id): MailObject {
		$lf = "[MailLogService_getMailObject]";

		if (empty($id)) {
			Helper::debug_exception_err("{$lf} empty mail id");
			throw new Exception("Error. Contact admin");
		}

		try {
			// has applyUserScope
			// throws if mail not found
			$maillog = $this->getMailLog($id);
		} catch (InvalidArgumentException $e) {
			$this->logger->warning("{$lf} " . $e->getMessage() . ". Mail does not exist or user does not have access to it" , ['email' => $this->email, 'is_admin' => $this->is_admin]);
			$err = $e->getMessage();
			Helper::debug_exception_err("$lf " . $err);
			throw new Exception($err);
		}

		if (!$maillog->mail_stored) {
			$err = "Mail with ID '{$id}' not stored";
			Helper::debug_exception_err("$lf " . $err);
			throw new Exception($err);
		}

		// Mail stored locally
		if (Helper::serverAlias() === $maillog->server) {
			try {
				// has applyUserScope
				$mailobject = $this->getMailObjectLocal($id);
			} catch (Exception $e) {
				$err = $e->getMessage();
				Helper::debug_exception_err("$lf " . $err);
				throw new Exception($err);
			}
		// Mail stored in remote server. Call their API
		} else {
			try {
				if (!Helper::mailApiCredentialsSet()) {
					$this->logger->warning("{$lf} MAIL_API_USER or MAIL_API_PASS not set or a published example value");
					throw new Exception("Error. Contact admin");
				}
				// has applyUserScope
				$mailobject = $this->getMailObjectViaApi($maillog->id, $maillog->server);
			} catch (Exception $e) {
				$err = $e->getMessage();
				Helper::debug_exception_err("{$lf} {$err}");
				throw new Exception($err);
			}
		}

		return $mailobject;
	}

	/** @param array<int, \PhpMimeMailParser\Attachment> $attached */
	public function getAttachment(array $attached, int $id): MailAttachment {
		$lf = "MailLogService_getAttachment";

		if (!isset($attached[$id])) {
			$err = "Attachment not found";
			Helper::debug_exception_err("{$lf} {$err}");
			throw new Exception("Attachment not found");
		}

		return new MailAttachment($attached[$id]);
	}

	/**
	 * @template TModel of \Illuminate\Database\Eloquent\Model
	 * @param Builder<TModel> $query
	 * @return Builder<TModel>
	 */
	protected function applyUserScope(Builder $query): Builder {
		/** @psalm-suppress RedundantCondition CLI_MODE is defined per entry point */
		if (defined('CLI_MODE') && CLI_MODE) {
			return $query;
		}
		/** @psalm-suppress RiskyTruthyFalsyComparison '0' counts as no email too: fail closed */
		if (empty($this->email)) {
			return $query->where('id', null);
		}
		if($this->is_admin) {
			return $query;
		}

		// Build list of allowed recipient emails: primary + aliases
		$emails = $this->getUserRecipientEmails();

		return $query->whereExists(function (QueryBuilder $q) use ($emails) {
			$q->selectRaw('1')
				->from(AppConfig::MAIL_LOG_RECIPIENTS_TABLE . ' as r')
				->whereColumn('r.mail_log_id', 'mail_logs.id')   // IMPORTANT: table name here
				->whereIn('r.recipient_email', $emails);
			});
	}

	/*
	 Per-recipient reports only: a non-admin sees rows for their own
	 addresses only, not for co-recipients of mails addressed to them.
	 Requires the mlr join, so the caller gates it on $field.
	*/
	/**
	 * @param Builder<MailLog> $query
	 * @return Builder<MailLog>
	 */
	protected function applyRecipientScope(Builder $query): Builder {
		/** @psalm-suppress RedundantCondition CLI_MODE is defined per entry point */
		if (defined('CLI_MODE') && CLI_MODE) {
			return $query;
		}
		/** @psalm-suppress RiskyTruthyFalsyComparison '0' counts as no email too: fail closed */
		if (empty($this->email)) {
			return $query->where('id', null);
		}
		if ($this->is_admin) {
			return $query;
		}

		return $query->whereIn('mlr.recipient_email', $this->getUserRecipientEmails());
	}

	// twig can be null, it will be created
	/** @param array<array-key, string> $release_to */
	public function releaseHtmlMail(array $release_to, MailLog $maillog, ?Environment $twig = null): ReleaseResult {
		if (!MailerService::isConfigured()) {
			$this->logger->error("[releaseHtmlMail] {$maillog->qid}: MAILER_DSN or MAILER_FROM is not set in .env");
			return new ReleaseResult();
		}

		// release means sending the stored original: refuse rather than send the notice without it
		if (!$maillog->mail_stored || $maillog->mail_location === null || !is_file($maillog->mail_location)) {
			$this->logger->error("[releaseHtmlMail] {$maillog->qid}: not in quarantine or file missing: " . ($maillog->mail_location ?? 'no location'));
			return new ReleaseResult();
		}

		$mailer = new MailerService($this->logger, $twig);
		$from = Helper::env_required('MAILER_FROM');
		$signature = Config::getString('mail_signature');
		$subject = Config::getRequiredString('release_mail_subject');

		$symbols = $maillog->symbols ?? [];

		$ar = Helper::format_symbols($symbols, $maillog->score, $maillog->has_virus);

		$vars = array(
			'created_at' => $maillog->created_at,
			'subject'    => $maillog->subject,
			'qid'        => $maillog->qid,
			'message_id' => $maillog->message_id,
			'score'      => $maillog->score,
			'has_virus'  => $maillog->has_virus,
			'virus_name' => $ar['virus_found'],
			'mime_from'  => $maillog->mime_from,
			/*
			 the mail's own To: header, as its pages show it, not its envelope
			 recipients: those may be BCC, and this service holds all of them
			 when ReleaseMailApi runs it (no user to narrow them to)
			*/
			'mime_to'    => $maillog->mime_to,
			'action'     => $maillog->action,
			'signature'  => $signature,
		);

		$text_part = Helper::getReleaseText($vars);

		// one address per entry; a comma-joined entry is still split
		$recipients = array_values(array_unique(array_filter(
			array_map('trim', explode(',', implode(',', $release_to)))
		)));
		if (empty($recipients)) {
			$this->logger->error("[releaseHtmlMail] {$maillog->qid}: no recipient");
			return new ReleaseResult();
		}

		/*
		 One mail per address: each sees only their own in its To: header.
		 In one mail to all, the recipients an admin releases a mail to would
		 see each other, those who were BCC on the original too.
		*/
		$sent = [];
		$failed = [];
		foreach ($recipients as $recipient) {
			$send_mail = $mailer->sendTemplatedEmail(
				from: $from,
				recipients: [$recipient],
				subject: $subject,
				template: 'mail/release.html.twig',
				text: $text_part,
				context: $vars,
				attachmentPath: $maillog->mail_location,
				attachmentName: 'Original Message.eml',
			);

			if ($send_mail) {
				$sent[] = $recipient;
			} else {
				$failed[] = $recipient;
			}
		}

		// released once any address got it
		if ($sent !== []) {
			$maillog->released = 1;
			$maillog->setAttribute('release_date', date("Y-m-d H:i:s"));
			$maillog->save();
		}

		if ($failed !== []) {
			$this->logger->error("[releaseHtmlMail] {$maillog->qid}: release failed for: " . implode(', ', $failed));
		}
		return new ReleaseResult($sent, $failed);
	}

	/** @param array<array-key, string> $release_to */
	public function releaseMailViaApi(array $release_to, int $id, string $api_server, string $remote_user): ReleaseResult {
		$lf = "[releaseMailViaApi]";

		if (empty($id)) {
			$this->logger->error("{$lf} empty mail id");
			return new ReleaseResult();
		}
		if (empty($api_server)) {
			$this->logger->error("{$lf} empty api server");
			return new ReleaseResult();
		}
		if (empty($release_to)) {
			$this->logger->error("{$lf} empty recipients");
			return new ReleaseResult();
		}
		if (empty($remote_user)) {
			$this->logger->error("{$lf} empty local user email");
			return new ReleaseResult();
		}

		if (!Helper::mailApiCredentialsSet()) {
			$this->logger->warning("{$lf} MAIL_API_USER or MAIL_API_PASS not set or a published example value");
			return new ReleaseResult();
		}

		$api_servers = Config::apiServers();

		$base = $api_servers[$api_server]['url'] ?? '';
		if (!array_key_exists($api_server, $api_servers) || $base === '') {
			$this->logger->error("{$lf} API server '{$api_server}' does not exist in API_SERVERS or has an empty url. Check config.local.php");
			return new ReleaseResult();
		}
		// XXX have not checked if it works with remote /subfolder in WEB_BASE
		$url = $base . Config::getRequiredString('RELEASE_MAIL_API_PATH');

		// no redirects: a redirect can end on a page that answers 200
		$apiClient = new ApiClient(array_merge(
			$api_servers[$api_server]['options'] ?? [],
			['max_redirects' => 0]
		));

		$data = array(
			'id' => $id,
			'email' => $release_to,
			'remote_user' => $remote_user,
		);

		$response = $apiClient->postWithAuth(
			$url,
			$data,
			Helper::env_required('MAIL_API_USER'),
			Helper::env_required('MAIL_API_PASS')
		);

		$asked = array_values(array_map('trim', $release_to));

		try {
			$statusCode = $response->getStatusCode();
			if ($statusCode === Response::HTTP_OK) {
				// only ReleaseMailApi's exact reply counts as success
				$body = trim($response->getContent(false));
				if ($body === 'Message Released') {
					return new ReleaseResult($asked);
				}
				$this->logger->error("{$lf} unexpected reply from API server '{$api_server}': 200 '" .
					mb_strimwidth($body, 0, 200, '...') . "'");
				return new ReleaseResult();
			} elseif ($statusCode === Response::HTTP_MULTI_STATUS) {
				// only some of the addresses got it
				return $this->partialRelease($asked, $response->getContent(false), $api_server);
			} elseif ($statusCode === Response::HTTP_FORBIDDEN) {
				$error_msg = $response->getContent(false); // Don't throw on error status
				$this->logger->error("{$lf} wrong response code: {$statusCode} Forbidden, from API server '{$api_server}'. API server said: '" . mb_strimwidth($error_msg, 0, 200, '...') . "'");
				// our API returns this
				if ($error_msg == 'Permission denied') {
					$this->logger->warning("{$lf} Check local and remote MAIL_API_USER, MAIL_API_PASS, MAIL_API_ACL");
				} else {
					// apache returns full http response
					$this->logger->warning("{$lf} Check remote web server access control as well as local and remote MAIL_API_USER, MAIL_API_PASS, MAIL_API_ACL, API_ENABLE");
				}
				return new ReleaseResult();
			} else {
				$error_msg = mb_strimwidth($response->getContent(false), 0, 200, '...'); // Don't throw on error status
				$this->logger->error("{$lf} wrong response code: {$statusCode} from API server '{$api_server}'. API server said: '{$error_msg}'");
				return new ReleaseResult();
			}
		// SSL/TLS problems
		} catch (TransportException $e) {
			$this->logger->error("{$lf} problem: " . $e->getMessage());
			return new ReleaseResult();
		}
	}

	/*
	 ReleaseMailApi's answer when the mail reached only some of the addresses:
	 {"sent": [...], "failed": [...]}. Only "sent" is read, and of it only the
	 addresses this node asked for: the page shows these lists, so an address
	 that was not asked for is never passed on. What else was asked for failed.
	*/
	/** @param list<string> $asked */
	private function partialRelease(array $asked, string $body, string $api_server): ReleaseResult {
		/** @var mixed $reply */
		$reply = json_decode($body, true);
		/** @var mixed $said */
		$said = is_array($reply) ? ($reply['sent'] ?? null) : null;
		$sent = is_array($said)
			? array_values(array_filter($asked, fn (string $address): bool => in_array($address, $said, true)))
			: [];

		if ($sent === []) {
			$this->logger->error("[releaseMailViaApi] unexpected reply from API server '{$api_server}': 207 '" .
				mb_strimwidth($body, 0, 200, '...') . "'");
			return new ReleaseResult();
		}

		return new ReleaseResult($sent, array_values(array_diff($asked, $sent)));
	}

	public function notifyHtmlMail(
		MailLog $maillog,
		UrlGeneratorInterface $urlGenerator,
		?Environment $twig = null
	): bool {

		$mailer = new MailerService($this->logger, $twig);
		$from = Helper::env_required('MAILER_FROM');
		$signature = Config::getString('mail_signature');
		$subject = Config::getRequiredString('notify_mail_subject');

		/*
		 One mail per recipient: each gets only their own address in the
		 body and (later) their own release link.
		*/
		$recipients = Row::stringValues($maillog->recipients->pluck('recipient_email')->all(), 'recipient_email');

		$recipients = array_values(array_unique(array_filter(array_map(
			'trim',
			$recipients))));

		if (empty($recipients)) {
			$this->logger->warning(
				"[notifyHtmlMail] no recipients for mail id {$maillog->id}"
			);
			return false;
		}

		$sent = 0;
		$failed = [];

		$detailurl = $urlGenerator->generate(
			RouteName::DETAIL->value,
			[ 'type' => 'id', 'value' => $maillog->id ],
			UrlGeneratorInterface::ABSOLUTE_URL
		);

		// Password-less links need the recipients relation, because the token
		// foreign key references mail_log_recipients. Decided once per mail.
		$tokenService = MailTokenService::isEnabled()
			? new MailTokenService()
			: null;

		foreach ($recipients as $recipient) {
			$url = $detailurl;
			$linkOneTime = false;

			if ($tokenService !== null) {
				$token = $tokenService->issueToken($maillog->id, $recipient);

				if ($token !== null) {
					// token in the fragment: never sent to the server or logged
					$url = $urlGenerator->generate(
						RouteName::TOKEN_LINK->value,
						[],
						UrlGeneratorInterface::ABSOLUTE_URL
					) . '#' . $token;
					$linkOneTime = MailTokenService::isOneTime();
				}
			}

			$vars = array(
				'created_at' => $maillog->created_at,
				'subject'    => $maillog->subject,
				'qid'        => $maillog->qid,
				'score'      => $maillog->score,
				'has_virus'  => $maillog->has_virus,
				'virus_name' => $maillog->virus_name,
				'mime_from'  => $maillog->mime_from,
				// the mail's own To: header, as in the release notice and on the pages
				'mime_to'    => $maillog->mime_to,
				'action'     => $maillog->action,
				'detailurl'  => $url,
				'link_one_time' => $linkOneTime,
				'signature'  => $signature,
			);

			$text_part = Helper::getNotifyText($vars);

			$send_mail = $mailer->sendTemplatedEmail(
				from: $from,
				//$recipients,
				recipients: [$recipient],
				subject: $subject,
				template: 'mail/notify.html.twig',
				text: $text_part,
				context: $vars,
			);

			if ($send_mail) {
				$sent++;
			} else {
				$failed[] = $recipient;
			}

		}

		if (!empty($failed)) {
			$this->logger->error(
				"[notifyHtmlMail] mail id {$maillog->id} notification failed for: "
				. implode(', ', $failed)
			);
		}

		if ($sent > 0) {
			/*
			 Deliberately the query builder, not $maillog->update().
			 update() is fill()->save() and save() writes the whole dirty
			 set, and these models carry virus_name and disabled_rcpt_to,
			 which are not columns.
			*/
			MailLog::whereKey($maillog->id)->update([
				'notified'    => 1,
				'notify_date' => date("Y-m-d H:i:s"),
			]);
			return true;
		}
		return false;
	}

	// one mail per admin address; admin_notified = 1 once any is sent
	/** @param list<string> $admins */
	public function notifyAdminHtmlMail(
		MailLog $maillog,
		UrlGeneratorInterface $urlGenerator,
		array $admins,
		?Environment $twig = null
	): bool {

		$mailer = new MailerService($this->logger, $twig);
		$from = Helper::env_required('MAILER_FROM');
		$subject = Config::getRequiredString('admin_notify_mail_subject');

		$recipients = Row::stringValues($maillog->recipients->pluck('recipient_email')->all(), 'recipient_email');

		$vars = array(
			'created_at' => $maillog->created_at,
			'server'     => $maillog->server,
			'mail_from'  => $maillog->mail_from,
			'mime_from'  => $maillog->mime_from,
			'mime_to'    => $maillog->mime_to,
			'rcpt_to'    => empty($recipients) ? '(none)' : implode(', ', $recipients),
			'subject'    => $maillog->subject,
			'qid'        => $maillog->qid,
			'score'      => $maillog->score,
			'has_virus'  => $maillog->has_virus,
			'virus_name' => $maillog->virus_name,
			'action'     => $maillog->action,
			'detailurl'  => $urlGenerator->generate(
				RouteName::DETAIL->value,
				[ 'type' => 'id', 'value' => $maillog->id ],
				UrlGeneratorInterface::ABSOLUTE_URL
			),
			'signature'  => Config::getString('mail_signature'),
		);

		$text_part = Helper::getAdminNotifyText($vars);

		$sent = 0;
		$failed = [];

		foreach ($admins as $admin) {
			if ($mailer->sendTemplatedEmail(
				from: $from,
				recipients: [$admin],
				subject: $subject,
				template: 'mail/notify_admin.html.twig',
				text: $text_part,
				context: $vars,
			)) {
				$sent++;
			} else {
				$failed[] = $admin;
			}
		}

		if (!empty($failed)) {
			$this->logger->error(
				"[notifyAdminHtmlMail] mail id {$maillog->id} admin notification failed for: "
				. implode(', ', $failed)
			);
		}

		if ($sent > 0) {
			// query builder: these models carry non-column attributes
			MailLog::whereKey($maillog->id)->update([
				'admin_notified'    => 1,
				'admin_notify_date' => date("Y-m-d H:i:s"),
			]);
			return true;
		}
		return false;
	}

	/*
	 Mails the cron decided never to notify. notified NULL takes them out of
	 notification_pending. Chunked to keep Galera write-sets small. A failure
	 leaves them pending, so the next run retries.
	*/
	/** @param array<array-key, int|string> $ids */
	public function markNotificationsSkipped(array $ids, string $column = 'notified'): int {
		if (!in_array($column, ['notified', 'admin_notified'], true)) {
			throw new InvalidArgumentException("Not a notification column: {$column}");
		}
		$ids = array_values(array_unique(array_map('intval', $ids)));
		$updated = 0;

		// an admin skip is dated: admin_notified NULL without a date was never enabled
		$values = [$column => null];
		if ($column === 'admin_notified') {
			$values['admin_notify_date'] = date("Y-m-d H:i:s");
		}

		try {
			foreach (array_chunk($ids, 1000) as $chunk) {
				$updated += MailLog::whereIn('id', $chunk)
					->where($column, 0)
					->update($values);
			}
		} catch (Exception $e) {
			$this->logger->error("Failed to mark skipped {$column}: " . $e->getMessage());
		}

		return $updated;
	}

	// returns mail_logs with notification pending
	/** @return Collection<int, MailLog> */
	public function getUnnotified(
		?OutputInterface $cli_output = null,
		?string $server = null
	): Collection {

		$fields = MailLog::SELECT_FIELDS;

		$query = MailLog::select($fields)
					->with($this->getMailLogSymbolsRelations())
					->where('notification_pending', 1);
					/*
					->orderBy('id', 'ASC')
					->where('mail_stored', 1)
					->where('notified', 0)
					->whereIn('action', ['discard', 'reject']); // undelivered
					*/

		if (($cutoffDate = self::notificationCutoff()) !== null) {
			$query->where('created_day', '>=', $cutoffDate);
		}

		if ($server !== null) {
			$query = $query->where('server', $server);
		}

		$query = $this->applyUserScope($query);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$query_str = self::getSqlFromQuery($query);
			if ($cli_output) {
				$cli_output->writeln("<info>{$query_str}</info>",
					OutputInterface::VERBOSITY_VERBOSE);
			} else {
				$this->logger->info($query_str);
			}
		}

		// logs
		return $query->get();
	}

	// first created_day still inside the notification_days window; null = no limit
	public static function notificationCutoff(): ?string {
		$days = Config::getInt('notification_days') ?? 0;
		if ($days < 1) {
			return null;
		}

		return (new DateTimeImmutable())
			->sub(new DateInterval("P{$days}D"))
			->format('Y-m-d');
	}

	// first created_day still inside the admin_notification_days window
	public static function adminNotificationCutoff(): string {
		$days = Config::getInt('admin_notification_days') ?? 0;
		if ($days < 1) {
			$days = 3;
		}

		return (new DateTimeImmutable())
			->sub(new DateInterval("P{$days}D"))
			->format('Y-m-d');
	}

	/*
	 Mails pending admin notification (admin_notified = 0) from the last
	 admin_notification_days days. admin_notified has no index, so the
	 day limit is what keeps this an index range scan on created_day.
	*/
	/** @return Collection<int, MailLog> */
	public function getAdminUnnotified(?string $server = null): Collection {
		$query = MailLog::select(MailLog::SELECT_FIELDS)
			->with($this->getMailLogSymbolsRelations())
			->where('admin_notified', 0)
			->where('created_day', '>=', self::adminNotificationCutoff());

		if ($server !== null) {
			$query->where('server', $server);
		}

		return $this->applyUserScope($query)->orderBy('id')->get();
	}

	/** @param Collection<int, MailLog> $logs */
	public function filterDisabledRecipients(Collection $logs, UserService $userService): void {
	 $logs->each(function ($log) use ($userService) {

		$emails = Row::stringValues($log->recipients->pluck('recipient_email')->all(), 'recipient_email');

		$emails = array_values(array_unique(array_filter(array_map(
			fn (string $e) => strtolower(trim($e)),
			$emails
		))));

		$enabled = [];
		$disabled = [];

		foreach ($emails as $email) {
			if ($userService->notificationsDisabledFor($email)) {
			    $disabled[] = $email;
			} else {
			    $enabled[] = $email;
			}
		}

		// Store disabled list for logging/debugging
		$log->disabled_rcpt_to = implode(', ', $disabled);

		// Narrow the relation to enabled recipients only
		// mail_recipients accessor reads it.
		$log->setRelation(
			'recipients',
			$log->recipients->filter(function ($r) use ($enabled) {
				return in_array(strtolower(trim($r->recipient_email)), $enabled, true);
			})->values()
		);
	 });
	}

	// returns mail_logs in quarantine before QUARANTINE_DAYS
	/** @return Collection<int, MailLog> */
	public function getQuarantine(
		?OutputInterface $cli_output = null,
		?string $server = null
	): Collection {

		$fields = MailLog::SELECT_FIELDS;

		$days = (int) (Helper::env_string('QUARANTINE_DAYS') ?? 366);
		$cutoffDate = new DateTime();
		$cutoffDate->sub(new DateInterval("P{$days}D")); // Subtract days

		$query = MailLog::with($this->getMailLogRecipientsRelation())
					->select($fields)
					->where('mail_stored', 1)
					->where('created_day', '<', $cutoffDate->format('Y-m-d'));

		if ($server !== null) {
			$query = $query->where('server', $server);
		}

		$query = $this->applyUserScope($query);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$query_str = self::getSqlFromQuery($query);
			if ($cli_output) {
				$cli_output->writeln("<info>{$query_str}</info>",
					OutputInterface::VERBOSITY_VERBOSE);
			} else {
				$this->logger->info($query_str);
			}
		}

		// logs
		return $query->get();
	}

	/**
	 * Deletes the quarantine directories of $mailLogs and sets mail_stored = 0
	 * on every row that no longer has its file: the row whose directory was
	 * deleted, and a row of this server whose directory is already gone (a
	 * reused queue ID could share one path between two rows before each mail
	 * got its own directory). A directory that exists but cannot be deleted
	 * keeps its row stored.
	 * @param Collection<int, MailLog> $mailLogs
	 */
	public function cleanQuarantine(
		Collection $mailLogs,
		?OutputInterface $cli_output = null
	): void {

		$ids = [];
		$local = Helper::serverAlias();
		foreach ($mailLogs as $mailLog) {
			$location = $mailLog->mail_location;
			/** @psalm-suppress RiskyTruthyFalsyComparison '' and '0' are no location; '0' would make dirname() '.' */
			if (!$location) {
				continue;
			}
			$dirPath = dirname($location);
			if (Helper::deleteDirectory($dirPath)) {
				$ids[] = $mailLog->id;
				$cli_output?->writeln("<info>Deleted {$mailLog->id} {$dirPath}</info>",
					OutputInterface::VERBOSITY_VERBOSE);
				$this->logger->info("[cleanQuarantine] Deleted mail {$mailLog->qid} from {$dirPath}");
			} elseif ($mailLog->server === $local && self::quarantineDirGone($dirPath)) {
				// other servers' directories are on their own disks: absent here is normal
				$ids[] = $mailLog->id;
				$cli_output?->writeln("<comment>Already gone {$mailLog->id} {$dirPath}, marking it not stored</comment>",
					OutputInterface::VERBOSITY_VERBOSE);
				$this->logger->warning("[cleanQuarantine] {$mailLog->qid} {$dirPath} is already gone, marking it not stored");
			} else {
				$cli_output?->writeln("<error>Not deleted {$mailLog->id} {$dirPath}, see the log</error>",
					OutputInterface::VERBOSITY_VERBOSE);
			}
		}

		// clear mail_stored in DB
		if ($ids) {
			MailLog::whereIn('id', $ids)->update(['mail_stored' => 0]);
			$deleted = 0;
			if (MailTokenService::isEnabled() && $this->migrationStatus->mailLogTokensCompleted()) {
				// quarantine files are gone, so any notification link for these
				// mails is dead: drop the token rows rather than leaving them
				// until the mail_logs row is deleted months later.
				$deleted = (new MailTokenService())->deleteTokensForMails($ids);
			}
			if ($cli_output) {
				$cnt = count($ids);
				$cli_output->writeln("<info>Setting mail_stored to 0 on {$cnt} entries</info>",
					OutputInterface::VERBOSITY_VERBOSE);

				if ($deleted > 0) {
					$cli_output->writeln("<info>Deleted {$deleted} notification token(s)</info>",
						OutputInterface::VERBOSITY_VERBOSE);
				}
			}
		}
	}

	/*
	 * A mail directory of this node that no longer exists: under
	 * QUARANTINE_DIR as the importer writes it (no ..), and that directory
	 * present and not empty, so an unmounted quarantine is not read as
	 * every mail being gone.
	 */
	private static function quarantineDirGone(string $dirPath): bool {
		$root = rtrim(Helper::env_string('QUARANTINE_DIR') ?? '', '/');
		if ($root === '' || !str_starts_with($dirPath, $root . '/') || str_contains($dirPath, '/../')) {
			return false;
		}
		$entries = @scandir($root);
		if ($entries === false || array_diff($entries, ['.', '..']) === []) {
			return false;
		}
		return !file_exists($dirPath) && !is_link($dirPath);
	}

	/*
	 Migrations are mandatory -- Kernel::verifyRequiredMigrations() refuses
	 to boot without them -- so both relations always exist and there is no
	 status conditional here.

	 Two tiers, because mail_log_data.headers is a longtext and only the
	 detail page renders it. Every other path constrains the eager load to
	 symbols, so a 50-row list page does not drag 50 header blobs. The
	 mail_log_id in the column list is the foreign key: omit it and Eloquent
	 cannot match the row back to its parent, and silently resolves the
	 relation to null on every row.
	*/
	/** @return list<string> */
	private function getMailLogRecipientsRelation(): array {
		return ['recipients'];
	}

	/** @return array<array-key, string|\Closure(Relation<*, *, *>): mixed> */
	public function getMailLogSymbolsRelations(): array {
		return [...$this->recipientsRelation(), 'mailLogData:mail_log_id,symbols'];
	}

	/** @return array<array-key, string|\Closure(Relation<*, *, *>): mixed> */
	public function getMailLogRelations(): array {
		return [...$this->recipientsRelation(), 'mailLogData'];
	}

	// non-admins see only their own envelope recipients, as in their mailbox
	/** @return array<array-key, string|\Closure(Relation<*, *, *>): mixed> */
	private function recipientsRelation(): array {
		// admins, CLI and system callers without user context (mail APIs) see all recipients
		if ($this->adminFieldsAllowed() || $this->is_admin === null) {
			return ['recipients'];
		}

		$emails = $this->getUserRecipientEmails();
		return ['recipients' => fn (Relation $q): mixed => $q->whereIn('recipient_email', $emails)];
	}

	/** @return array<int, string> */
	private function getUserRecipientEmails(): array {
			return array_filter(array_map(
				fn ($e) => strtolower(trim((string) $e)),
				array_merge([$this->email], $this->user_aliases ?? [])
			));
	}

	/*
	 What the viewer sees of a mail's Rspamd symbols: 'all', 'names' (names and
	 scores, no options) or 'none'. An option can name another recipient of the
	 mail, a BCC one too (FORGED_RECIPIENTS lists them), so only an admin always
	 sees them; a user as $show_user_rspamd_symbols says, and names when that is
	 unset or not one of the three (ConfigValidator reports it at boot).
	*/
	public static function symbolsShownTo(bool $is_admin): string {
		if ($is_admin) {
			return 'all';
		}

		return match (Config::getString('show_user_rspamd_symbols')) {
			'all' => 'all',
			'none' => 'none',
			default => 'names',
		};
	}

}
