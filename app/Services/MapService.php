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

use App\Utils\FormHelper;
use App\Utils\Helper;

use App\Models\MapCombined;
use App\Models\MapCustom;
use App\Models\CustomMapConfig;
use App\Models\MapActivityLog;
use App\Models\User;

use App\Inventory\MapInventory;

use Psr\Log\LoggerInterface;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

use Closure;
use Exception;
use Throwable;
use RuntimeException;

final class MapService
{
	/** @var array<string, true>|null */
	private static ?array $mappedSymbolSet = null;

	private LoggerInterface $logger;
	private ?bool $is_admin = null;
	private ?string $username = null;
	private ?int $user_id = null;
	private ?string $email = null;
	/** @var array<int, string>|null */
	private ?array $user_aliases = null;

	private int $items_per_page;

	// the last change was saved, but its map file could not be written
	private bool $mapFileBehind = false;

	/** @param array{is_admin?: bool|null, username?: string|null, user_id?: int|null, email?: string|null, user_aliases?: array<int, string>}|null $userContext */
	public function __construct(?array $userContext = null) {
		$this->logger = App::fileLogger();

		if ($userContext !== null) {
			$this->is_admin = $userContext['is_admin'] ?? null;
			$this->username = $userContext['username'] ?? null;
			$this->user_id = $userContext['user_id'] ?? null;
			$this->email = $userContext['email'] ?? null;
			$this->user_aliases = $userContext['user_aliases'] ?? null;
		}

		$this->items_per_page = Config::getIntOr('items_per_page', 50);
	}

	/**
	 * @template TModel of \Illuminate\Database\Eloquent\Model
	 * @param Builder<TModel> $query
	 * @return Builder<TModel>
	 */
	protected function applyUserRcptToScope(Builder $query): Builder {
		/** @psalm-suppress RedundantCondition CLI_MODE is defined per entry point */
		if (defined('CLI_MODE') && CLI_MODE) {
			return $query;
		}

		// admin no restrictions
		if($this->is_admin) {
			return $query;
		}

		/** @psalm-suppress RiskyTruthyFalsyComparison '0' counts as no email too: fail closed */
		if (empty($this->email)) {
			return $query->where('id', null);
		}

		// own entries, plus entries created by an admin if USER_CAN_SEE_ADMIN_MAP_ENTRIES
		if (Config::getBool('USER_CAN_SEE_ADMIN_MAP_ENTRIES')) {
			$query = $query->where(function (Builder $q) {
				$q->where('user_id', $this->user_id)
					->orWhereIn('user_id', User::where('is_admin', 1)->select('id'));
			});
		} else {
			$query = $query->where('user_id', $this->user_id);
		}

		// user has no aliases
		if ($this->user_aliases === null || $this->user_aliases === []) {
			return $query->where('rcpt_to', $this->email);
		}

		// Combine primary email with mail aliases
		$emails = array_unique(array_filter(array_merge([$this->email], $this->user_aliases)));
		return $query->whereIn('rcpt_to', $emails);
	}

	/** @param Builder<MapCombined>|Builder<MapCustom>|Builder<CustomMapConfig> $query */
	public static function getSqlFromQuery(Builder $query): string {
		return Helper::sqlWithBindings($query->toSql(), $query->getBindings());
	}

	/**
	 * @param list<string> $map_fields
	 * @return Builder<MapCombined>
	 */
	public function getMapCombinedBasicQuery(string $map_name, array $map_fields = []): Builder {
		$select_fields = array_merge(MapCombined::SELECT_FIELDS, $map_fields);

		$query = MapCombined::select($select_fields)
								  ->where('map_name', $map_name)
								  ->orderBy('updated_at', 'DESC');

		foreach ($map_fields as $field) {
			$query = $query->whereNotNull($field);
		}

		return $query;
	}

	/**
	 * @param list<string> $map_fields
	 * @return Builder<MapCombined>
	 */
	public function getMapCombinedQuery(string $map_name, array $map_fields): Builder {
		$query = $this->getMapCombinedBasicQuery($map_name, $map_fields);

		$query = $query->with('user:id,username,email');

		$query = $this->applyUserRcptToScope($query);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}
		return $query;
	}

	/** @return Builder<MapCustom> */
	public function getMapCustomQuery(string $map_name): Builder {
		// query
		return MapCustom::select(MapCustom::SELECT_FIELDS)
								  ->where('map_name', $map_name)
								  ->orderBy('updated_at', 'DESC');
	}

	// one entry of a map; users get only their own (applyUserRcptToScope)
	public function findMapEntry(string $model, string $map_name, int $id): MapCombined|MapCustom|null {
		if ($model === 'MapCombined') {
			$query = MapCombined::where('map_name', $map_name)->whereKey($id);
			return $this->applyUserRcptToScope($query)->first();
		}

		if ($model === 'MapCustom' && $this->is_admin) {
			return MapCustom::where('map_name', $map_name)->whereKey($id)->first();
		}

		return null;
	}

	// non-admins: true once the user's own entries in this map reach
	// USER_MAP_MAX_ENTRIES (0 = unlimited)
	public function userMapQuotaReached(string $map_name): bool {
		$max = Config::getInt('USER_MAP_MAX_ENTRIES') ?? 0;
		/** @psalm-suppress RedundantCondition CLI_MODE is defined per entry point */
		if ($max <= 0 || $this->is_admin || (defined('CLI_MODE') && CLI_MODE)) {
			return false;
		}

		try {
			return MapCombined::where('map_name', $map_name)
				->where('user_id', $this->user_id)
				->count() >= $max;
		} catch (Throwable $e) {
			$this->logger->error("[userMapQuotaReached] " . $e->getMessage());
			return false;
		}
	}

	/** @return Collection<int, CustomMapConfig> */
	public static function getCustomMapConfigs(): Collection {
		$query = CustomMapConfig::select(CustomMapConfig::SELECT_FIELDS)
								  ->orderBy('map_name', 'ASC')
								  ->orderBy('updated_at', 'DESC');

		try {
			$maps = $query
				->get();
		} catch (Exception $e) {
			App::fileLogger()->error("Query error: " . $e->getMessage() . PHP_EOL);
			Helper::failRequest("Query error");
		}

		return $maps;
	}

	/** @return array{field_name: string, field_label: string} */
	public static function getCustomField(string $map_name): array {
		$query = CustomMapConfig::select('field_name', 'field_label')
								  ->where('map_name', $map_name)
								  ->toBase();

		try {
			$row = $query->first();
		} catch (Exception $e) {
			App::fileLogger()->error("Query error: " . $e->getMessage() . PHP_EOL);
			Helper::failRequest("Query error");
		}

		if (is_null($row)) {
			App::fileLogger()->error("getCustomField: no custom_map_config row for map '{$map_name}'");
			return ['field_name' => '', 'field_label' => ''];
		}

		return [
			'field_name' => Row::string($row, 'field_name'),
			'field_label' => Row::string($row, 'field_label'),
		];
	}

	// configured virus skip map, or null while disabled or not yet migrated
	public static function activeVirusSkipMap(): ?string {
		$map = trim(Config::getString('notification_skip_virus_map') ?? '');
		if ($map === '' || !App::migrationStatus()->virusSkipMapCompleted()) {
			return null;
		}
		return $map;
	}

	// the active virus skip map's definition cannot be edited or deleted
	public static function isProtectedMap(string $map_name): bool {
		$active = self::activeVirusSkipMap();
		return $active !== null && strcasecmp($active, trim($map_name)) === 0;
	}

	// map hit recording and reports, once the MAP_HITS migration has run
	public static function mapHitsEnabled(): bool {
		return App::migrationStatus()->mapHitsCompleted();
	}

	/*
	 * Rspamd symbols reading each map, as map name => list of symbols:
	 * $map_symbols for the built-in maps, the map definition for custom maps.
	 * Invalid config entries are logged and skipped.
	 */
	// keyed by map name: PHP keys a name of digits by an int, so a reader turns a key back into text
	/** @return array<array-key, list<string>> */
	public static function mapSymbols(): array {
		$maps = [];

		/** @var mixed $symbols checked below, as map name => list of symbol names */
		foreach (Config::getArray('map_symbols') ?? [] as $map => $symbols) {
			$list = array_values(array_filter((array) $symbols, fn ($s) => is_string($s) && self::validSymbol($s)));
			if (!is_string($map) || $list === [] || count($list) !== count((array) $symbols)) {
				App::fileLogger()->error("[MapService] invalid map_symbols entry " .
					(string) json_encode([$map => $symbols], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)
					. " in config: map name => list of symbol names");
			}
			if (is_string($map) && $list !== []) {
				$maps[$map] = $list;
			}
		}

		if (self::mapHitsEnabled()) {
			$custom = Row::stringValues(CustomMapConfig::whereNotNull('symbols')->pluck('symbols', 'map_name')->all(), 'symbols');
			foreach ($custom as $map => $symbols) {
				$list = array_values(array_filter(explode(',', $symbols), [self::class, 'validSymbol']));
				if ($list !== []) {
					$maps[$map] = $list;
				}
			}
		}

		return $maps;
	}

	// names of all symbols a map names, read once per process; [] on a query error
	/** @return array<string, true> */
	public static function mappedSymbolSet(): array {
		if (self::$mappedSymbolSet === null) {
			$set = [];
			try {
				foreach (self::mapSymbols() as $names) {
					foreach ($names as $name) {
						$set[$name] = true;
					}
				}
			} catch (Throwable $e) {
				App::fileLogger()->error("[MapService] cannot read map symbols: " . $e->getMessage());
			}
			self::$mappedSymbolSet = $set;
		}
		return self::$mappedSymbolSet;
	}

	// rspamd symbol name, as accepted by the custom map form
	public static function validSymbol(string $symbol): bool {
		return preg_match('/^[A-Za-z0-9_]{1,128}$/D', $symbol) === 1;
	}

	// a custom map's symbols are stored only once the migration has added the column
	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private static function prepareSymbols(array $data): array {
		if (!array_key_exists('symbols', $data)) {
			return $data;
		}
		if (!self::mapHitsEnabled()) {
			unset($data['symbols']);
			return $data;
		}

		// trimmed and deduplicated, case kept; null when none
		$symbols = array_values(array_unique(array_filter(
			array_map('trim', explode(',', FormHelper::optionalText($data['symbols'], 'symbols') ?? '')),
			fn ($s) => $s !== ''
		)));
		$data['symbols'] = $symbols === [] ? null : implode(',', $symbols);
		return $data;
	}

	// enabled patterns of the active virus skip map; [] when inactive, null on a query error
	/** @return list<string>|null */
	public static function getVirusSkipPatterns(): ?array {
		$map = self::activeVirusSkipMap();
		if ($map === null) {
			return [];
		}

		try {
			/** @var list<string> pattern is a NOT NULL text column */
			return MapCustom::where('map_name', $map)
				->where('disabled', 0)
				->pluck('pattern')
				->all();
		} catch (Throwable $e) {
			App::fileLogger()->error("[getVirusSkipPatterns] Query error: " . $e->getMessage());
			return null;
		}
	}

	/**
	 * @param list<string> $filter_maps
	 * @return LengthAwarePaginator<int, MapCombined>
	 */
	public function searchPaginatedMapCombined(
		int $page,
		string $url,
		array $filter_maps,
		string $search,
		?string $map_name
	): LengthAwarePaginator {

		$query = MapCombined::select('*')
								  ->with('user:id,username,email')
								  ->orderBy('updated_at', 'DESC');

		// filter maps
		if (!$this->is_admin && $filter_maps) {
			$query = $query->whereIn('map_name', $filter_maps);
		}

		$query = $this->applyUserRcptToScope($query);

		if ($map_name !== null && $map_name !== '') {
			$query = $query->where('map_name', $map_name);
		}

		$search = trim($search);
		if (!empty($search)) {
			$query->where(function (Builder $q) use ($search) {
				foreach (MapCombined::SEARCH_FIELDS as $field) {
					$q->orWhere($field, 'LIKE', "%{$search}%");
				}
			});
		}

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		try {
			$map_entries = $query
				->paginate($this->items_per_page, ['*'], 'page', $page)
				->withPath($url);
		} catch (Exception $e) {
			$this->logger->error("Query error: " . $e->getMessage() . PHP_EOL);
			Helper::failRequest("Query error");
		}

		return $map_entries;
	}

	/**
	 * @param list<string> $filter_maps
	 * @return LengthAwarePaginator<int, MapCombined>
	 */
	public function getPaginatedAllMapCombined(int $page, string $url, array $filter_maps): LengthAwarePaginator {
		$query = MapCombined::select('*')
								  ->with('user:id,username,email')
								  ->orderBy('updated_at', 'DESC');

		// filter maps
		if (!$this->is_admin && $filter_maps) {
			$query = $query->whereIn('map_name', $filter_maps);
		}

		$query = $this->applyUserRcptToScope($query);

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		try {
			$map_entries = $query
				->paginate($this->items_per_page, ['*'], 'page', $page)
				->withPath($url);
		} catch (Exception $e) {
			$this->logger->error("Query error: " . $e->getMessage() . PHP_EOL);
			Helper::failRequest("Query error");
		}

		return $map_entries;
	}

	/** @return LengthAwarePaginator<int, MapCustom> */
	public function searchPaginatedMapCustom(
		int $page,
		string $url,
		string $search,
		?string $map_name
	): LengthAwarePaginator {

		if ($map_name !== null && $map_name !== '') {
			$query = $this->getMapCustomQuery($map_name);
		} else {
			$query = MapCustom::select(MapCustom::SELECT_FIELDS);
		}

		$search = trim($search);
		if (!empty($search)) {
			$query = $query->where('pattern', 'LIKE', "%{$search}%")
								->orderBy('updated_at', 'DESC');
		}

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		try {
			$map_entries = $query
				->paginate($this->items_per_page, ['*'], 'page', $page)
				->withPath($url);
		} catch (Exception $e) {
			$this->logger->error("Query error: " . $e->getMessage() . PHP_EOL);
			Helper::failRequest("Query error");
		}

		return $map_entries;
	}

	/** @return LengthAwarePaginator<int, MapCustom> */
	public function getPaginatedAllMapCustom(int $page, string $url): LengthAwarePaginator {
		$query = MapCustom::select('*')
								  ->orderBy('updated_at', 'DESC');

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		try {
			$map_entries = $query
				->paginate($this->items_per_page, ['*'], 'page', $page)
				->withPath($url);
		} catch (Exception $e) {
			$this->logger->error("Query error: " . $e->getMessage() . PHP_EOL);
			Helper::failRequest("Query error");
		}

		return $map_entries;
	}

	/** @return LengthAwarePaginator<int, CustomMapConfig> */
	public function getPaginatedCustomMapConfigs(int $page, string $url): LengthAwarePaginator {
		$query = CustomMapConfig::select('*')
								  //->orderBy('map_name', 'ASC')
								  ->orderBy('updated_at', 'DESC');

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		try {
			$map_configs = $query
				->paginate($this->items_per_page, ['*'], 'page', $page)
				->withPath($url);
		} catch (Exception $e) {
			$this->logger->error("Query error: " . $e->getMessage() . PHP_EOL);
			Helper::failRequest("Query error");
		}

		return $map_configs;
	}

	/** @return LengthAwarePaginator<int, MapCustom> */
	public function getPaginatedMapCustom(string $map_name, int $page, string $url, bool $idle = false, ?int $entryId = null): LengthAwarePaginator {
		$query = $this->getMapCustomQuery($map_name);
		if ($entryId !== null) {
			$query->where('id', $entryId);
		}
		if ($idle && self::mapHitsEnabled()) {
			MapHitService::whereIdle($query, MapHitService::ENTRY_CUSTOM,
				AppConfig::MAPS_CUSTOM_TABLE, max(MapHitService::WINDOWS));
		}

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		try {
			$map = $query
				->paginate($this->items_per_page, ['*'], 'page', $page)
				->withPath($url);
		} catch (Exception $e) {
			$this->logger->error("Query error: " . $e->getMessage() . PHP_EOL);
			Helper::failRequest("Query error");
		}

		return $map;
	}

	/**
	 * @param list<string> $map_fields
	 * @return LengthAwarePaginator<int, MapCombined>
	 */
	public function getPaginatedMapCombined(string $map_name, array $map_fields, int $page, string $url, bool $idle = false, ?int $entryId = null): LengthAwarePaginator {
		$query = $this->getMapCombinedQuery($map_name, $map_fields);
		if ($entryId !== null) {
			$query->where('id', $entryId);
		}
		if ($idle && self::mapHitsEnabled()) {
			MapHitService::whereIdle($query, MapHitService::ENTRY_COMBINED,
				AppConfig::MAPS_COMBINED_TABLE, max(MapHitService::WINDOWS));
		}

		try {
			$map = $query
				->paginate($this->items_per_page, ['*'], 'page', $page)
				->withPath($url);
		} catch (Exception $e) {
			$this->logger->error("Query error: " . $e->getMessage() . PHP_EOL);
			Helper::failRequest("Query error");
		}

		return $map;
	}

	/**
	 * @param list<string> $map_fields
	 * @param array<string, string> $data the map fields' values
	 */
	public function mapEntryExists(string $model, string $map_name, array $map_fields, array $data): bool {
		if ($model === 'MapCombined') {
			$query = $this->getMapCombinedBasicQuery($map_name, $map_fields);
			foreach ($map_fields as $field) {
				$query = $query->where($field, $data[$field]);
			}
		} elseif ($model === 'MapCustom') {
			$query = $this->getMapCustomQuery($map_name);
			//$query = $query->where('pattern', $data[$map_fields[0]]);
			// handle multi line entries
			$values = array_unique(array_filter(array_map('trim', self::lines(trim($data[$map_fields[0]])))));
			$query = $query->whereIn('pattern', $values);
		} else {
			throw new RuntimeException("Unknown map model");
		}

		// XXX strtolower might break some maps???
		//$data = self::trimLower($data);

		/**
		 * A MapCombined or a MapCustom builder: neither tool binds TModel to that union.
		 * @var Builder<MapCombined>|Builder<MapCustom> $query
		 * @psalm-suppress InvalidArgument
		 */
		$query = $this->applyUserRcptToScope($query); // @phpstan-ignore argument.type (TModel cannot bind to a union of builders)

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		return $query->exists();
	}

	public function mapExists(string $map_name): bool {
		$map_configs = MapInventory::getMapConfigs();

		foreach ($map_configs as $map => $map_config) {
			if (strtolower(trim($map)) === strtolower(trim($map_name))) {
				return true;
			}
			// this name works as a link for management. deny
			if (strtolower(trim($map_name)) === 'manage_custom_maps') {
				return true;
			}
		}

		return false;
	}

	public static function delMapActivityLog(string $map_name): bool {
		$log = MapActivityLog::find($map_name);

		if (!$log) {
			return true;
		}
		if ($log->delete()) {
			return true;
		}
		return false;
	}

	// deletes entries from activity log if not found in config
	// delete map files if not found in config
	public function syncMaps(): void {
		// Get maps from config. Source of truth
		$configs = MapInventory::getMapConfigs();
		$validMapNames = array_keys($configs);

		// Get maps from activity logs (DB)
		$dbMapNames = Row::stringValues(MapActivityLog::pluck('map_name')->all(), 'map_name');

		// Add missing maps from config into activity log and create map file
		$missingInDb = array_diff($validMapNames, $dbMapNames);
		foreach ($missingInDb as $mapName) {
			$this->updateMapActivityLog($mapName, date("Y-m-d H:i:s"));
		}

		// Delete DB entries not in config
		$extraInDb = array_diff($dbMapNames, $validMapNames);
		if (!empty($extraInDb)) {
			MapActivityLog::whereIn('map_name', $extraInDb)->delete();
		}

		// Delete leftovers map files not in config
		$mapDir = rtrim(Config::getString('MAP_DIR') ?? '', DIRECTORY_SEPARATOR);
		if (!is_dir($mapDir)) {
			throw new RuntimeException("Map directory not found: {$mapDir}");
		}

		$files = glob($mapDir . DIRECTORY_SEPARATOR . '*.txt');
		if ($files === false) {
			throw new RuntimeException("Cannot list map directory: {$mapDir}");
		}
		foreach ($files as $filePath) {
			$fileName = pathinfo($filePath, PATHINFO_FILENAME); // map name
			if (!in_array($fileName, $validMapNames, true)) {
				unlink($filePath);
			}
		}
	}

	public function updateMapActivityLog(string $map_name, string $last_update): bool {
		$map_activity_log = MapActivityLog::firstOrNew(['map_name' => $map_name]);
		$map_activity_log->last_changed_at = $last_update;

		if ($map_activity_log->save()) {
			return true;
		}
		return false;
	}

	/*
	 Bump the activity log for several maps at once. Any caller that deletes
	 maps_combined rows directly must do this: cron:updatemapfiles only
	 rewrites a file whose Last-Modified header is older than last_changed_at.
	*/
	/** @param list<string> $map_names */
	public function updateMapActivityLogs(array $map_names): void {
		$last_update = date('Y-m-d H:i:s');

		foreach (array_unique($map_names) as $map_name) {
			if (!$this->updateMapActivityLog($map_name, $last_update)) {
				$this->logger->warning(
					"updateMapActivityLogs: cannot update MapActivityLog for '{$map_name}'"
				);
			}
		}
	}

	// Same charset CustomMapConfigForm enforces; built-in map names match it too
	/** @psalm-taint-escape file */
	private static function fileSafeMapName(string $map_name): ?string {
		return preg_match('/^[a-z0-9_\-]+$/D', $map_name) ? $map_name : null;
	}

	/** @param list<string>|null $map_fields */
	public function updateMapFile(
		string $model,
		string $map_name,
		string $last_update,
		?array $map_fields = null
	): bool {

		$map_dir = Config::getString('MAP_DIR') ?? '';

		if (!is_dir($map_dir) || !is_writable($map_dir)) {
			$this->logger->error("MAP_DIR not writable: {$map_dir}");
			return false;
		}

		// map_name becomes a file name below
		$safe_name = self::fileSafeMapName($map_name);
		if ($safe_name === null) {
			$this->logger->error("Invalid map name for map file: {$map_name}");
			return false;
		}
		$map_name = $safe_name;

		$tmpfile = tempnam($map_dir, "{$map_name}_");

		if ($tmpfile === false) {
			$this->logger->error("Cannot create tmpfile in MAP_DIR: {$map_dir}");
			return false;
		}

		// tempnam() falls back to the system's temporary directory, and names
		// the file by MAP_DIR's real path: compare with that, not $map_dir,
		// which may be (or be under) a symlink
		$real_dir = realpath($map_dir);
		if ($real_dir === false || !str_starts_with($tmpfile, rtrim($real_dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
			$this->logger->error("tmpfile created outside MAP_DIR: {$tmpfile}");
			@unlink($tmpfile);
			return false;
		}

		if (!$fp = fopen($tmpfile, "w")) {
			@unlink($tmpfile);
			return false;
		}

		/** @var int $lastModified $last_update is date('Y-m-d H:i:s') or a NOT NULL datetime column, so strtotime() cannot fail */
		$lastModified = strtotime($last_update);
		$header = '# Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastModified) . " GMT";
		$lines = [];
		array_unshift($lines, $header); // Add header at the top

		if ($model === 'MapCombined') {
			/** @var list<string> $map_fields every MapCombined caller passes its fields (the cron, and the MapCombined/$model callers in this class) */
			$query = $this->getMapCombinedBasicQuery($map_name, $map_fields);
			$query = $query->where('disabled', 0);
			try {
				$map_entries = $query->get();
			} catch (Exception $e) {
				$this->logger->error(
					"Query error building map {$map_name}: " . $e->getMessage()
				);
				fclose($fp);
				@unlink($tmpfile);
				return false;
			}
			foreach ($map_entries as $entry) {
				$values = array_map(fn (string $field): string => $entry->fieldValue($field) ?? '', $map_fields);
				// Skip the line if any value is empty
				if (in_array('', $values, true)) {
					continue;
				}
				$lines[] = implode('|', $values);
			}
		} elseif ($model === 'MapCustom') {
			$query = $this->getMapCustomQuery($map_name);
			$query = $query->where('disabled', 0);
			try {
				$map_entries = $query->get();
			} catch (Exception $e) {
				$this->logger->error(
					"Query error building map {$map_name}: " . $e->getMessage()
				);
				fclose($fp);
				@unlink($tmpfile);
				return false;
			}
			foreach ($map_entries as $entry) {
				// Skip if 'pattern' is empty: what empty() meant, '' and '0'
				$pattern = $entry->pattern;
				if ($pattern === '' || $pattern === '0') {
					continue;
				}
				$lines[] = trim($pattern . ' ' . ($entry->score ?? ''));
			}
		} else {
			$this->logger->error("Unknown model '{$model}' for map {$map_name}");
			fclose($fp);
			@unlink($tmpfile);
			return false;
		}

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		$contents = implode(PHP_EOL, $lines) . PHP_EOL;
		$expected = strlen($contents);
		$written  = fwrite($fp, $contents);

		if ($written === false || $written !== $expected || !fflush($fp)) {
			$this->logger->error(
				"Failed writing map {$map_name}: wrote " .
				var_export($written, true) . " of {$expected} bytes"
			);
			fclose($fp);
			@unlink($tmpfile);
			return false;
		}

		if (!fclose($fp)) {
			$this->logger->error("Failed closing map tmpfile for {$map_name}");
			@unlink($tmpfile);
			return false;
		}

		$map_file = rtrim($map_dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $map_name . ".txt";
		if (!rename($tmpfile, $map_file)) {
			unlink($tmpfile);
			return false;
		}

		chmod($map_file, Config::getInt('MAP_FILE_PERM') ?? throw new RuntimeException('MAP_FILE_PERM is not set in config'));
		// Set mtime
		touch($map_file, $lastModified);

		return true;
	}

	/**
	 * The map file after a change that is saved, its activity log updated. A
	 * file that cannot be written does not undo or fail the change: it is
	 * behind until cron:updatemapfiles writes it (the activity log is newer
	 * than the file), and mapFileBehind() tells the caller.
	 * @param list<string>|null $map_fields
	 */
	private function refreshMapFile(string $model, string $map_name, string $last_update, ?array $map_fields = null): void {
		$this->mapFileBehind = !$this->updateMapFile($model, $map_name, $last_update, $map_fields);
		if ($this->mapFileBehind) {
			$this->logger->error("Map file of '{$map_name}' not written: the change is saved, the file is behind until cron:updatemapfiles writes it");
		}
	}

	// whether the last change (add, update, delete, toggle) left its map file behind
	public function mapFileBehind(): bool {
		return $this->mapFileBehind;
	}

	/**
	 * A map's change with its activity log, in one transaction: both are
	 * saved, or neither. A change saved without its log would leave the map
	 * file behind with nothing to tell cron:updatemapfiles. $change makes the
	 * change; false from it means nothing changed, and the log is left alone.
	 * A query error, in the change or in the log, rolls both back and is
	 * thrown to the caller.
	 * @param Closure(): bool $change
	 * @return bool what $change returned
	 */
	private function withActivityLog(string $map_name, string $last_update, Closure $change): bool {
		return App::capsule()->connection()->transaction(function () use ($map_name, $last_update, $change): bool {
			if (!$change()) {
				return false;
			}
			if (!$this->updateMapActivityLog($map_name, $last_update)) {
				throw new RuntimeException("Activity log of map '{$map_name}' not saved");
			}
			return true;
		});
	}

	/** @return non-empty-list<string> the lines of $text, split at CRLF, CR or LF */
	private static function lines(string $text): array {
		return explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
	}

	/**
	 * @param array<string, string> $data
	 * @return array<string, string>
	 */
	private static function trimLower(array $data): array {
		// trim and strtolower entries
		return array_map(fn (string $value): string => strtolower(trim($value)), $data);
	}

	/**
	 * @param list<string> $map_fields
	 * @param array<string, string> $data the map fields' values
	 */
	public function addMapCombinedEntry(string $map_name, array $map_fields, array $data): bool {
		if (empty($data)) {
			$this->logger->error("Empty map data");
			return false;
		}

		/** @psalm-suppress RiskyTruthyFalsyComparison 0 is no user id too: fail closed */
		if (empty($this->user_id)) {
			$this->logger->warning("[addMapCombinedEntry] empty user_id");
			return false;
		}

		// XXX strtolower might break some maps???
		$data = self::trimLower($data);

		// applyUseScope
		if (!$this->is_admin && !defined('CLI_MODE') && in_array('rcpt_to', $map_fields)) {
			// what empty() meant: absent, '' and '0' are no rcpt_to
			$rcpt_to = $data['rcpt_to'] ?? '';
			if ($rcpt_to === '' || $rcpt_to === '0') {
				$this->logger->warning("[addMapCombinedEntry] Missing rcpt_to in data for user {$this->username}");
				return false;
			}
			$allowedRcptTo = $this->ownAddresses();
			if (!in_array($rcpt_to, $allowedRcptTo, true)) {
				$this->logger->warning("rcpt_to value '{$rcpt_to}' is not allowed for user {$this->username}");
				return false;
			}
		}

		// update map table in DB
		$data['map_name'] = $map_name;
		$data['user_id'] = $this->user_id;
		$mapcombined = new MapCombined();
		$mapcombined->fill($data);

		$last_update = date("Y-m-d H:i:s");

		try {
			// with the Activity log table in DB: both saved, or neither
			$success = $this->withActivityLog($map_name, $last_update, fn (): bool => $mapcombined->save());

			if (!$success) {
				// Insert did not throw an error, but still failed
				$this->logger->error("[addMapCombinedEntry] Query save failed");
				return false;
			}
		} catch (Throwable $e) {
			$this->logger->error("[addMapCombinedEntry] Query save error: " . $e->getMessage() . PHP_EOL);
			return false;
		}
		/*
		if (!$mapcombined->save()) {
			return false;
		}
		*/

		// update map file: one not written does not fail the saved change
		$this->refreshMapFile('MapCombined', $map_name, $last_update, $map_fields);

		return true;
	}

	/**
	 * $entry is the one the caller loaded (findMapEntry(), with the user's
	 * scope applied); $data its map fields' new values.
	 * @param list<string> $map_fields
	 * @param array<string, string> $data the map fields' values
	 */
	public function updateMapCombinedEntry(string $map_name, array $map_fields, MapCombined $entry, array $data): bool {
		if ($data === [] || $map_name !== $entry->map_name) {
			$this->logger->error("Empty or invalid map data");
			return false;
		}
		$id = $entry->id;

		/** @psalm-suppress RiskyTruthyFalsyComparison 0 is no user id too: fail closed */
		if (empty($this->user_id)) {
			$this->logger->warning("[updateMapCombinedEntry] empty user_id");
			return false;
		}

		// XXX strtolower might break some maps???
		$data = self::trimLower($data);

		// applyUseScope
		if (!$this->is_admin && !defined('CLI_MODE') && in_array('rcpt_to', $map_fields)) {
			// what empty() meant: absent, '' and '0' are no rcpt_to
			$rcpt_to = $data['rcpt_to'] ?? '';
			if ($rcpt_to === '' || $rcpt_to === '0') {
				$this->logger->warning("[updateMapCombinedEntry] Missing rcpt_to in data for user {$this->username}");
				return false;
			}
			$allowedRcptTo = $this->ownAddresses();
			if (!in_array($rcpt_to, $allowedRcptTo, true)) {
				$this->logger->warning("rcpt_to value '{$rcpt_to}' is not allowed for user {$this->username}");
				return false;
			}
		}

		if (!$this->is_admin && $this->user_id !== $entry->user_id) {
			$this->logger->warning("[updateMapCombinedEntry] {$this->username} tried to update map entry {$id} for map {$map_name} without permission");
			return false;
		}

		$new_data = [];
		foreach ($map_fields as $field) {
			$new_data[$field] = $data[$field];
		}
		if (empty($new_data)) {
			$this->logger->warning("[updateMapCombinedEntry] Empty new data");
			return false;
		}

		$last_update = date("Y-m-d H:i:s");

		try {
			// the old key, to detach its hits if the edit changes it
			$old = MapCombined::where('id', $id)->first($map_fields);
			if ($old === null) {
				$this->logger->warning("[updateMapCombinedEntry] map entry {$id} not found");
				return false;
			}

			// with the Activity log table in DB: both saved, or neither
			$this->withActivityLog($map_name, $last_update, function () use ($id, $new_data): bool {
				// update() counts changed rows, not matched ones: 0 when the values
				// and the second-resolution updated_at are unchanged (the same form
				// submitted twice in a second), which is not a failure
				MapCombined::where('id', $id)->update($new_data);
				return true;
			});
		} catch (Throwable $e) {
			$this->logger->error("[updateMapCombinedEntry] Query save error: " . $e->getMessage() . PHP_EOL);
			return false;
		}

		foreach ($map_fields as $field) {
			if (strtolower(trim($old->fieldValue($field) ?? '')) !== $new_data[$field]) {
				(new MapHitService())->detachEntry(MapHitService::ENTRY_COMBINED, $id);
				break;
			}
		}

		// update map file: one not written does not fail the saved change
		$this->refreshMapFile('MapCombined', $map_name, $last_update, $map_fields);

		return true;
	}

	public function addMapCustomEntry(string $map_name, string $pattern): bool {
		if (empty($pattern)) {
			$this->logger->error("Empty map pattern");
			return false;
		}

		/* one line textfield code
		$pattern = trim($pattern);

		// update map table in DB
		$mapcustom = new MapCustom();
		$data = array(
			'map_name' => $map_name,
			'pattern' => $pattern
		);

		$mapcustom->fill($data);
		if (!$mapcustom->save()) {
			return false;
		}
		*/

		// handle multiple lines
		// Remove empty lines and trim whitespace from each
		$values = array_filter(array_map('trim', self::lines(trim($pattern))));

		if (count($values) === 0) {
			return false;
		}

		$rows = [];
		foreach ($values as $value) {
			$disabled = 0;
			// If first character is #, insert as disabled entry
			if ($value[0] === '#') {
				$value = substr($value, 1); // remove #
				$disabled = 1;
			}
			$rows[] = [
				'map_name' => $map_name,
				'pattern'  => $value,
				'disabled'  => $disabled,
			];
		}

		$last_update = date("Y-m-d H:i:s");

		try {
			// with the Activity log table in DB: both saved, or neither
			$success = $this->withActivityLog($map_name, $last_update, fn (): bool => MapCustom::insert($rows));

			if (!$success) {
				// Insert did not throw an error, but still failed
				$this->logger->error("[addMapCustomEntry] Query insert failed");
				return false;
			}

		} catch (Throwable $e) {
			$this->logger->error("[addMapCustomEntry] Query insert error: " . $e->getMessage() . PHP_EOL);
			return false;
		}
		/*
		if (!MapCustom::insert($rows)) {
			return false;
		}
		*/

		// update map file: one not written does not fail the saved change
		$this->refreshMapFile('MapCustom', $map_name, $last_update);

		return true;
	}

	// $entry is the one the caller loaded (findMapEntry()); $pattern its new pattern, '#' first to disable it
	public function updateMapCustomEntry(string $map_name, MapCustom $entry, string $pattern): bool {
		if ($map_name !== $entry->map_name) {
			$this->logger->error("Empty or invalid map data");
			return false;
		}
		$id = $entry->id;

		$disabled = $entry->disabled;

		$value = $pattern;
		if (strlen($value) > 0) {
			// If first character is #, insert as disabled entry
			if($value[0] === '#') {
				$value = substr($value, 1); // remove #
				$disabled = 1;
			} else {
				$disabled = 0;
			}
		}

		$last_update = date("Y-m-d H:i:s");

		try {
			// the old key, to detach its hits if the edit changes it
			/** @var string|null $old the entry's pattern, null if it is gone */
			$old = MapCustom::where('id', $id)->value('pattern');
			if ($old === null) {
				$this->logger->warning("[updateMapCustomEntry] map entry {$id} not found");
				return false;
			}

			// with the Activity log table in DB: both saved, or neither
			$this->withActivityLog($map_name, $last_update, function () use ($id, $value, $disabled): bool {
				// update() counts changed rows, not matched ones: 0 when the values
				// and the second-resolution updated_at are unchanged (the same form
				// submitted twice in a second), which is not a failure
				MapCustom::where('id', $id)
				         ->update([
				            'pattern' => $value,
				            'disabled' => $disabled,
				         ]);
				return true;
			});

		} catch (Throwable $e) {
			$this->logger->error("[updateMapCustomEntry] Query update error: " . $e->getMessage() . PHP_EOL);
			return false;
		}

		if (MapHitService::customIdentity($old) !== MapHitService::customIdentity($value)) {
			(new MapHitService())->detachEntry(MapHitService::ENTRY_CUSTOM, $id);
		}

		// update map file: one not written does not fail the saved change
		$this->refreshMapFile('MapCustom', $map_name, $last_update);

		return true;
	}

	/** @param array{map_name: non-empty-string, field_name: non-empty-string, map_description: string, field_label: string, symbols?: string|null} $data the checked config values */
	public function addCustomMapConfig(array $data): bool {
		$map_name = $data['map_name'];

		$customMapConfig = new CustomMapConfig();

		$data = self::prepareSymbols($data);
		$customMapConfig->fill($data);

		$last_update = date("Y-m-d H:i:s");

		try {
			// with the Activity log table in DB: both saved, or neither
			if (!$this->withActivityLog($map_name, $last_update, fn (): bool => $customMapConfig->save())) {
				return false;
			}
		} catch (Throwable $e) {
			$this->logger->error("[addCustomMapConfig] Query insert error: " . $e->getMessage() . PHP_EOL);
			return false;
		}

		// update map file: one not written does not fail the saved change
		$this->refreshMapFile('MapCustom', $map_name, $last_update);

		return true;
	}

	/** @param array{map_name: non-empty-string, field_name: non-empty-string, map_description: string, field_label: string, symbols?: string|null} $data the checked config values */
	public function updateCustomMapConfig(int $id, array $data): bool {
		$map_name = $data['map_name'];

		$customMapConfig = CustomMapConfig::find($id);

		if (!$customMapConfig) {
			$this->logger->error("[updateCustomMapConfig] CustomMapConfig with id '{$id}' not found");
			return false;
		}

		$org_map_name = $customMapConfig->map_name;

		if (self::isProtectedMap($org_map_name)) {
			$this->logger->error("[updateCustomMapConfig] '{$org_map_name}' is the virus skip map, refusing edit");
			return false;
		}

		// Update custom_map_config
		$data = self::prepareSymbols($data);
		$customMapConfig->fill($data);

		$last_update = date("Y-m-d H:i:s");

		try {
			// the config, a rename's entries and the Activity log table in DB: all saved, or none
			$success = $this->withActivityLog($map_name, $last_update, function () use ($customMapConfig, $org_map_name, $map_name): bool {
				if (!$customMapConfig->save()) {
					return false;
				}

				// map_name change
				if ($org_map_name !== $map_name) {

					$this->logger->info("Map '{$org_map_name}' rename to '{$map_name}' requested. Updating MapCustom entries and MapActivityLog");
					// Update map_name in maps_custom entries
					MapCustom::where('map_name', $org_map_name)
					         ->update(['map_name' => $map_name]);

					// Delete old Activity log table in DB
					MapActivityLog::where('map_name', $org_map_name)->delete();

					// old map file will be deleted by syncMaps() from CronUpdateMapFiles
				}

				return true;
			});

			if (!$success) {
				// Update did not throw an error, but still failed
				$this->logger->error("[updateCustomMapConfig] Query update failed");
				return false;
			}
		} catch (Throwable $e) {
			$this->logger->error("[updateCustomMapConfig] Query update error: " . $e->getMessage() . PHP_EOL);
			return false;
		}

		// update map file: one not written does not fail the saved change
		$this->refreshMapFile('MapCustom', $map_name, $last_update);

		return true;
	}

	public function delCustomMap(int $id): bool {
		$custom_map = CustomMapConfig::find($id);
		if (is_null($custom_map)) {
			return false;
		}

		if (self::isProtectedMap($custom_map->map_name)) {
			$this->logger->error("[delCustomMap] '{$custom_map->map_name}' is the virus skip map, refusing delete");
			return false;
		}

		// delete map entries
		foreach ($custom_map->MapsCustom as $map_entry) {
			// delete map entry from db
			if (!$map_entry->delete()) {
				return false;
			}
		}

		// delete map from activity log
		if (!self::delMapActivityLog($custom_map->map_name)) {
			return false;
		}

		if (!$custom_map->delete()) {
			return false;
		}

		return true;
	}

	/** @param list<string> $map_fields */
	public function delMapEntry(string $model, string $map_name, array $map_fields, int $id): bool {
		if ($model === 'MapCombined') {
			$query = $this->getMapCombinedBasicQuery($map_name, $map_fields);
			$query = $this->applyUserRcptToScope($query);
			$query = $query->where('id', $id);

			/* XXX
		   if USER_CAN_SEE_ADMIN_MAP_ENTRIES is false
			applyUserRcptToScope() will limit the query and even if
			USER_CAN_DEL_ADMIN_MAP_ENTRIES is true,
			user will not be able to delete the entry
			*/
			if (!$this->is_admin && !Config::getBool('USER_CAN_DEL_ADMIN_MAP_ENTRIES')) {
				$query = $query->where('user_id', $this->user_id);
			}

		} elseif ($model === 'MapCustom' && $this->is_admin) {
			$query = $this->getMapCustomQuery($map_name);
			$query = $query->where('id', $id);
		} else {
			return false;
		}

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		$last_update = date("Y-m-d H:i:s");

		try {
			$map_entry = $query->first();

			// entry not found
			if (!$map_entry) {
				return false;
			}

			// delete map entry from db
			// with the Activity log table in DB: both saved, or neither
			if (!$this->withActivityLog($map_name, $last_update, fn (): bool => $map_entry->delete() === true)) {
				return false;
			}
		} catch (Throwable $e) {
			$this->logger->error("[delMapEntry] Query error: " . $e->getMessage());
			return false;
		}

		// update map file: one not written does not fail the saved change
		$this->refreshMapFile($model, $map_name, $last_update, $map_fields);

		return true;
	}

	/**
	 * @param list<string> $map_fields
	 * @return int|false the entries deleted, 0 when there were none; false when it failed
	 */
	public function delMapAllEntries(string $model, string $map_name, array $map_fields): int|false {

		if ($model === 'MapCombined') {
			$query = $this->getMapCombinedBasicQuery($map_name, $map_fields);
			$query = $this->applyUserRcptToScope($query);

			/* XXX
		   if USER_CAN_SEE_ADMIN_MAP_ENTRIES is false
			applyUserRcptToScope() will limit the query and even if
			USER_CAN_DEL_ADMIN_MAP_ENTRIES is true,
			user will not be able to delete the entry
			*/
			if (!$this->is_admin && !Config::getBool('USER_CAN_DEL_ADMIN_MAP_ENTRIES')) {
				$query = $query->where('user_id', $this->user_id);
			}

		} elseif ($model === 'MapCustom' && $this->is_admin) {
			$query = $this->getMapCustomQuery($map_name);
		} else {
			return false;
		}

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		$last_update = date("Y-m-d H:i:s");

		try {
			// delete all entries matched by the query
			// what Eloquent's delete() runs when no onDelete is set, typed
			// with the Activity log table in DB: both saved, or neither
			$deletedRows = 0;
			$deleted = $this->withActivityLog($map_name, $last_update, function () use ($query, &$deletedRows): bool {
				$deletedRows = $query->toBase()->delete();
				return $deletedRows > 0;
			});

			if (!$deleted) {
				return 0;
			}
		} catch (Throwable $e) {
			$this->logger->error("[delMapAllEntries] Query error: " . $e->getMessage());
			return false;
		}

		// update map file: one not written does not fail the saved change
		$this->refreshMapFile($model, $map_name, $last_update, $map_fields);

		return $deletedRows;
	}

	/** @param list<string> $map_fields */
	public function toggleMapEntry(string $model, string $map_name, array $map_fields, int $id): bool {
		if ($model === 'MapCombined') {
			$query = $this->getMapCombinedBasicQuery($map_name, $map_fields);
			$query = $this->applyUserRcptToScope($query);
			$query = $query->where('id', $id);

			/* XXX
		   if USER_CAN_SEE_ADMIN_MAP_ENTRIES is false
			applyUserRcptToScope() will limit the query and even if
			USER_CAN_DEL_ADMIN_MAP_ENTRIES is true,
			user will not be able to delete the entry
			*/
			if (!$this->is_admin && !Config::getBool('USER_CAN_DEL_ADMIN_MAP_ENTRIES')) {
				$query = $query->where('user_id', $this->user_id);
			}

		} elseif ($model === 'MapCustom' && $this->is_admin) {
			$query = $this->getMapCustomQuery($map_name);
			$query = $query->where('id', $id);
		} else {
			return false;
		}

		if (Helper::env_bool('DEBUG_SEARCH_SQL')) {
			$this->logger->info(self::getSqlFromQuery($query));
		}

		$last_update = date("Y-m-d H:i:s");

		try {
			/** @var MapCombined|MapCustom|null $map_entry */
			$map_entry = $query->first();

			// entry not found
			if (!$map_entry) {
				return false;
			}

			// toggle disabled field in db
			$map_entry->disabled = !$map_entry->disabled;
			// with the Activity log table in DB: both saved, or neither
			if (!$this->withActivityLog($map_name, $last_update, fn (): bool => $map_entry->save())) {
				return false;
			}
		} catch (Throwable $e) {
			$this->logger->error("[toggleMapEntry] Query error: " . $e->getMessage());
			return false;
		}

		// update map file: one not written does not fail the saved change
		$this->refreshMapFile($model, $map_name, $last_update, $map_fields);

		return true;
	}

	// the user's addresses as trimLower() leaves rcpt_to: a stored email may have capitals
	/** @return array<int, string> */
	private function ownAddresses(): array {
		return array_map(
			fn (string $address): string => strtolower(trim($address)),
			array_merge([(string) $this->email], $this->user_aliases ?? [])
		);
	}

}
