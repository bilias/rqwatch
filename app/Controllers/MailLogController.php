<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2025 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Controllers;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

use App\Core\App;
use App\Core\Database\Row;
use App\Core\SessionManager;

use App\Core\Routing\RouteName;
use App\Core\Routing\Router;
use App\Configuration\Config;
use App\Configuration\ConfigValidator;
use App\Utils\Helper;
use App\Utils\FormHelper;
use App\Services\SearchFilters;

use App\Charts\Chart;
use App\Charts\ChartBuilder;

use App\Forms\QidForm;
use App\Forms\SearchForm;
use App\Forms\MailReleaseForm;

use App\Models\MailLog;
use App\Models\MailLogFuzzy;
use App\Services\MailLogService;
use App\Services\FuzzyService;
use App\Services\UserService;
use App\Services\MapService;
use App\Services\VirusService;
use App\Services\MapHitService;
use App\Services\MailerService;

use App\Inventory\MapInventory;

use App\Core\Exception\QueryTimeoutException;

use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * @phpstan-import-type SearchFilter from SearchFilters
 * @phpstan-import-type MailStats from MailLogService
 */
final class MailLogController extends ViewController
{
	private ?MailLogService $mailLogService = null;

	private int $q_items_per_page;
	private string $quarantine_dir;
	private bool $subject_privacy;

	private ?string $searchResultsUrl = null;
	private ?string $dayLogsUrl = null;
	private ?string $quarantineUrl = null;
	private ?string $quarantinePerMonthUrl = null;
	private ?string $allUrl = null;

	public function __construct() {
		parent::__construct();

		$this->q_items_per_page = Config::getIntOr('q_items_per_page', 31);
		$this->subject_privacy = Config::getBool('subject_privacy') ?? false;
		$this->quarantine_dir = Helper::env_required('QUARANTINE_DIR');
	}

	private function getMailLogService(): MailLogService {
		if ($this->mailLogService === null) {
			$this->mailLogService = new MailLogService($this->getUserContext());
		}

		return $this->mailLogService;
	}

	private const INLINE_SAFE_TYPES = [
		'text/plain',
		'image/png',
		'image/jpeg',
		'image/gif',
		'image/webp',
	];

	// plain-text report parts, served as text/plain
	private const INLINE_AS_TEXT_TYPES = [
		'message/delivery-status',
		'text/rfc822-headers',
		'message/rfc822',
	];

	public function showAll(): Response {
		// enable form rendering support
		$this->twigFormView($this->request);

		// generate and handle qid form
		$qidform = QidForm::create($this->formFactory, $this->request);
		if ($response = QidForm::check_form($qidform, $this->urlGenerator, $this->is_admin)) {
			// form submitted and valid
			return $response;
		}

		// Get page from ?page=, default 1
		$page = $this->request->query->getInt('page', 1);

		$service = $this->getMailLogService();

		try {
			$logs = $service->getPaginatedAll(array(), $this->getAllUrl(), $page);
		} catch (QueryTimeoutException $e) {
			$this->flashbag->add('error', "The list of all mails took too long and was stopped. "
				. "Search with filters instead, for example a date.");
			return new RedirectResponse($this->getSearchUrl());
		}

		return new Response($this->twig->render('home_paginated.twig', [
			'qidform' => $qidform->createView(),
			'logs' => $logs,
			'totalRecords' => $logs->total(),
			'items_per_page' => $this->items_per_page,
			'max_items' => $this->max_items,
			'runtime' => $this->getRuntime(),
			'refresh_rate' => $this->refresh_rate,
			'subject_privacy' => $this->subject_privacy,
			'flashes' => $this->getFlashes(),
			'is_admin' => $this->is_admin,
			'current_route' => $this->request->getPathInfo(),
			'rspamd_stats' => $this->getRspamdStat(),
		]));
	}

	public function showResults(): Response {
		// enable form rendering support
		$this->twigFormView($this->request);

		// generate and handle qid form
		$qidform = QidForm::create($this->formFactory, $this->request);
		if ($response = QidForm::check_form($qidform, $this->urlGenerator, $this->is_admin)) {
			// form submitted and valid
			return $response;
		}

		$filters = $this->getFiltersFromSession();

		// merge GET filters
		$queryParams = [];
		foreach (MailLog::REPORT_DYN_FIELDS as $field) {
			$value = $this->request->query->get($field);
			// a query parameter is text; an array is refused by the request bag
			if (is_string($value)) {
				// we don't require create_day migration status here
				$key = array_search($field, SearchFilters::getFilters($this->is_admin), true);
				if ($key !== false) {
					$filters[] = [
						'filter' => $key,
						'choice' => 'is equal to',
						'value' => $value
					];
					$queryParams[$field] = $value;
				}
				// special case
				if ($field === 'date') {
					// Remove dual date from search (ie date > )
					// and date = from Reports -> Mails by Day
					// that comes back in results with ?date= query

					$filters = array_values(array_filter(
						$filters,
						static fn(array $filter): bool =>
							$filter['filter'] !== 'Date'
					));

					$filters[] = [
						'filter' => 'Date',
						'choice' => 'is equal to',
						'value' => $value
					];
					$queryParams[$field] = $value;
				}
			}
		}

		// ?since=Y-m-d: from that day on, as the symbols report links its
		// default window; listed first, as the report shows it
		$since = $this->request->query->getString('since');
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $since) && strtotime($since) !== false) {
			array_unshift($filters, [
				'filter' => 'Date',
				'choice' => 'is greater than or equal',
				'value' => $since
			]);
			$queryParams['since'] = $since;
		}

		// ?month=Y-m: that calendar month, from Reports -> Mails by Month;
		// replaces any Date filter, as ?date= does
		$month = $this->request->query->getString('month');
		if (preg_match('/^(\d{4})-(\d{2})$/D', $month, $m) && checkdate(
			(int) $m[2],
			1,
			(int) $m[1]
		)) {
			$filters = array_values(array_filter(
				$filters,
				static fn(array $filter): bool =>
					$filter['filter'] !== 'Date'
			));
			$filters[] = [
				'filter' => 'Date',
				'choice' => 'is greater than or equal',
				'value' => "{$month}-01"
			];
			$filters[] = [
				'filter' => 'Date',
				'choice' => 'is less than or equal',
				'value' => (new DateTimeImmutable("{$month}-01"))->format('Y-m-t')
			];
			$queryParams['month'] = $month;
		}

		// Get page from ?page=, default 1
		$page = $this->request->query->getInt('page', 1);

		$service = $this->getMailLogService();

		try {
			$logs = $service->getPaginatedAll($filters, $this->getSearchResultsUrl(), $page);
		} catch (QueryTimeoutException $e) {
			$this->flashbag->add('error', $e->getMessage()
				. ". Narrow it with more filters, for example a date.");
			return new RedirectResponse($this->getSearchUrl());
		}

		return new Response($this->twig->render('home_paginated.twig', [
			'qidform' => $qidform->createView(),
			'logs' => $logs,
			'totalRecords' => $logs->total(),
			'items_per_page' => $this->items_per_page,
			'max_items' => $this->max_items,
			'runtime' => $this->getRuntime(),
			'subject_privacy' => $this->subject_privacy,
			'flashes' => $this->getFlashes(),
			'is_admin' => $this->is_admin,
			'current_route' => $this->request->getPathInfo(),
			'rspamd_stats' => $this->getRspamdStat(),
			'queryParams' => $queryParams,
			'filters' => $filters,
		]));
	}

	public function showReports(string $field, string $mode = 'count'): Response {
		if (empty($field)
		    || !in_array($field, MailLog::REPORT_FIELDS, true)
		    || (!$this->is_admin && in_array($field, MailLog::ADMIN_ONLY_FIELDS, true))
		) {
			$this->flashbag->add('error', "Field '{$field}' does not exist");
			return new RedirectResponse($this->getSearchUrl());
		}

		// enable form rendering support
		$this->twigFormView($this->request);

		// generate and handle qid form
		$qidform = QidForm::create($this->formFactory, $this->request);
		if ($response = QidForm::check_form($qidform, $this->urlGenerator, $this->is_admin)) {
			// form submitted and valid
			return $response;
		}

		$filters = $this->getFiltersFromSession();

		if (!$this->mailReportsEnabled($filters)) {
			$this->flashbag->add('warning', "Mail Reports are disabled");
			return new RedirectResponse($this->getHomepageUrl());
		}

		$service = $this->getMailLogService();

		// has applyUserScope
		$logs = $service->getReports($filters, $field, $mode);

		$sum = ['count' => 0, 'size' => 0, 'stored' => 0];
		foreach ($logs as $log) {
			$sum['count'] += $log['total'];
			$sum['size'] += $log['total_size'] ?? 0;
			$sum['stored'] += $log['total_stored'];
		}

		// the rows are keyed by the field; none means nothing to show
		$field = $logs === [] ? null : $field;

		$show_host = $field === 'ip' && Config::getBool('dns_resolv') === true;
		if ($show_host) {
			foreach ($logs as $i => $log) {
				$logs[$i]['country'] = Helper::getCountry($log['ip'] ?? null);
			}
		}

		$chart = null;
		if ($field === 'date' && in_array($mode, ['day', 'month'], true)) {
			$param = $mode === 'month' ? 'month' : 'date';
			$chart = $this->createChart(
				fn(): Chart => ChartBuilder::createReportsDayChart($logs, fn(string $v): string => $this->getSearchResultsUrl() . "?{$param}=" . rawurlencode($v), $mode)
			);
		}

		return new Response($this->twig->render('reports.twig', [
			'qidform' => $qidform->createView(),
			'field' => $field,
			'show_host' => $show_host,
			'reportFields' => MailLog::REPORT_DYN_FIELDS,
			'mode' => $mode,
			'logs' => $logs,
			'sum' => $sum,
			'filters' => $filters,
			'max_items' => Config::getIntOr('top_reports', 30),
			'runtime' => $this->getRuntime(),
			'flashes' => $this->getFlashes(),
			'is_admin' => $this->is_admin,
			'current_route' => $this->request->getPathInfo(),
			'rspamd_stats' => $this->getRspamdStat(),
			'chart' => $chart,
			'show_charts' => $chart !== null,
		]));
	}

	/*
	 * Top rspamd symbols of the current search (admin): ?sort=score (average),
	 * ?info=1; ?local=1 for the symbols Rqwatch records only (map hits)
	 */
	public function showSymbolsReport(): Response {
		$this->twigFormView($this->request);

		$qidform = QidForm::create($this->formFactory, $this->request);
		if ($response = QidForm::check_form($qidform, $this->urlGenerator, $this->is_admin)) {
			return $response;
		}

		$filters = $this->getFiltersFromSession();

		if (!$this->mailReportsEnabled($filters)) {
			$this->flashbag->add('warning', "Mail Reports are disabled");
			return new RedirectResponse($this->getHomepageUrl());
		}

		$sort = $this->request->query->get('sort') === 'score' ? 'score' : 'mails';
		$informational = $this->request->query->get('info') === '1';
		$local = $this->request->query->get('local') === '1';
		$limit = Config::getIntOr('top_reports', 30);

		if ($local && !MapService::mapHitsEnabled()) {
			$this->flashbag->add('error', "Map hits need the map hits migration (db:migrate_map_hits)");
			return new RedirectResponse($this->getSearchUrl());
		}

		try {
			[$mails, $actions, $rows, $since] = $this->getMailLogService()
				->getSymbolsReport($filters, $informational, $sort, $limit, $local);
		} catch (Throwable $e) {
			$this->fileLogger->error("[MailLogController_showSymbolsReport] query error: " . $e->getMessage());
			$this->flashbag->add('error', "Symbols report query error. Check logs.");
			return new RedirectResponse($this->getSearchUrl());
		}

		return new Response($this->twig->render('symbols_report.twig', [
			'qidform' => $qidform->createView(),
			'rows' => $rows,
			'actions' => $actions,
			'mails' => $mails,
			'since' => $since,
			'local' => $local,
			'sort' => $sort,
			'informational' => $informational,
			'limit' => $limit,
			'filters' => $filters,
			'max_items' => $this->max_items,
			'runtime' => $this->getRuntime(),
			'flashes' => $this->getFlashes(),
			'is_admin' => $this->is_admin,
			'current_route' => $this->request->getPathInfo(),
			'rspamd_stats' => $this->getRspamdStat(),
		]));
	}

	// top antivirus names of the current search in each report window, and the scan failures
	public function showVirusReport(): Response {
		$this->twigFormView($this->request);

		$qidform = QidForm::create($this->formFactory, $this->request);
		if ($response = QidForm::check_form($qidform, $this->urlGenerator, $this->is_admin)) {
			return $response;
		}

		$filters = $this->getFiltersFromSession();

		if (!$this->mailReportsEnabled(VirusService::reportFilters($filters))) {
			$this->flashbag->add('warning', "Mail Reports are disabled");
			return new RedirectResponse($this->getHomepageUrl());
		}

		if (!VirusService::reportEnabled()) {
			$this->flashbag->add('error', "The virus report needs the mail log viruses migration (db:migrate_mail_log_viruses)");
			return new RedirectResponse($this->getSearchUrl());
		}

		$limit = Config::getIntOr('top_reports', 30);

		try {
			[$windows, $failures] = $this->getMailLogService()->getVirusReport($filters, $limit);
		} catch (Throwable $e) {
			$this->fileLogger->error("[MailLogController_showVirusReport] query error: " . $e->getMessage());
			$this->flashbag->add('error', "Virus report query error. Check logs.");
			return new RedirectResponse($this->getSearchUrl());
		}

		return new Response($this->twig->render('virus_report.twig', [
			'qidform' => $qidform->createView(),
			'windows' => $windows,
			'failures' => $failures,
			'labels' => VirusService::WINDOWS,
			'filters' => VirusService::markIgnoredFilters($filters),
			'limit' => $limit,
			'runtime' => $this->getRuntime(),
			'flashes' => $this->getFlashes(),
			'is_admin' => $this->is_admin,
			'current_route' => $this->request->getPathInfo(),
			'rspamd_stats' => $this->getRspamdStat(),
		]));
	}

	// the mails behind one virus report count: ?virus=, ?window= and ?fail=1 for a scan failure
	public function showVirusMails(): Response {
		$report = $this->url(RouteName::ADMIN_VIRUS_REPORT);

		$virus = $this->request->query->getString('virus');
		$window = $this->request->query->getString('window', 'month');
		$fail = $this->request->query->get('fail') === '1';
		if ($virus === '' || mb_strlen($virus) > 255 || !isset(VirusService::WINDOWS[$window])) {
			return new RedirectResponse($report);
		}

		$this->twigFormView($this->request);

		$qidform = QidForm::create($this->formFactory, $this->request);
		if ($response = QidForm::check_form($qidform, $this->urlGenerator, $this->is_admin)) {
			return $response;
		}

		$filters = $this->getFiltersFromSession();

		if (!$this->mailReportsEnabled(VirusService::reportFilters($filters)) || !VirusService::reportEnabled()) {
			return new RedirectResponse($report);
		}

		$service = $this->getMailLogService();

		try {
			$ids = $service->getVirusMailIds($filters, $virus, $window, $fail);
		} catch (Throwable $e) {
			$this->fileLogger->error("[MailLogController_showVirusMails] query error: " . $e->getMessage());
			$this->flashbag->add('error', "Virus report query error. Check logs.");
			return new RedirectResponse($report);
		}

		$page = $this->request->query->getInt('page', 1);
		$logs = $service->getPaginatedByIds($ids, $this->url(RouteName::ADMIN_VIRUS_REPORT_MAILS), $page);

		return new Response($this->twig->render('home_paginated.twig', [
			'qidform' => $qidform->createView(),
			'logs' => $logs,
			'filters' => array_merge(VirusService::markIgnoredFilters($filters), [
				['filter' => $fail ? 'Scan failure' : 'Virus', 'choice' => 'is equal to', 'value' => $virus],
				['filter' => 'Date', 'choice' => 'in', 'value' => VirusService::WINDOWS[$window]],
			]),
			'queryParams' => ['virus' => $virus, 'window' => $window] + ($fail ? ['fail' => '1'] : []),
			'totalRecords' => $logs->total(),
			'items_per_page' => $this->items_per_page,
			'max_items' => $this->max_items,
			'runtime' => $this->getRuntime(),
			'subject_privacy' => $this->subject_privacy,
			'flashes' => $this->getFlashes(),
			'is_admin' => $this->is_admin,
			'current_route' => $this->request->getPathInfo(),
			'rspamd_stats' => $this->getRspamdStat(),
		]));
	}

	public function showDay(?string $date = null): Response {
		if ($date === null) {
			$date = Helper::get_today();
		}

		// enable form rendering support
		$this->twigFormView($this->request);

		// generate and handle qid form
		$qidform = QidForm::create($this->formFactory, $this->request);
		if ($response = QidForm::check_form($qidform, $this->urlGenerator, $this->is_admin)) {
			// form submitted and valid
			return $response;
		}

		// Get page from ?page=, default 1
		$page = $this->request->query->getInt('page', 1);

		$service = $this->getMailLogService();

		$logs = $service->getPaginatedDay($date, $this->getDayLogsUrl(), $page);

		return new Response($this->twig->render('home_paginated.twig', [
			'qidform' => $qidform->createView(),
			'logs' => $logs,
			'totalRecords' => $logs->total(),
			'date' => $date,
			'items_per_page' => $this->items_per_page,
			'max_items' => $this->max_items,
			'refresh_rate' => $this->refresh_rate,
			'runtime' => $this->getRuntime(),
			'subject_privacy' => $this->subject_privacy,
			'flashes' => $this->getFlashes(),
			'is_admin' => $this->is_admin,
			'current_route' => $this->request->getPathInfo(),
			'rspamd_stats' => $this->getRspamdStat(),
		]));
	}

	public function showQuarantineDay(string $date): Response {
		// enable form rendering support
		$this->twigFormView($this->request);

		// generate and handle qid form
		$qidform = QidForm::create($this->formFactory, $this->request);
		if ($response = QidForm::check_form($qidform, $this->urlGenerator, $this->is_admin)) {
			// form submitted and valid
			return $response;
		}

		// Get page from ?page=, default 1
		$page = $this->request->query->getInt('page', 1);

		$service = $this->getMailLogService();

		$logs = $service->getPaginatedQuarantineDay(
			$date,
			$this->getQuarantineDayUrl($date),
			$page
		);

		return new Response($this->twig->render('home_paginated.twig', [
			'qidform' => $qidform->createView(),
			'logs' => $logs,
			'totalRecords' => $logs->total(),
			'date' => $date,
			'in_quarantine' => true,
			'items_per_page' => $this->items_per_page,
			'max_items' => $this->max_items,
			'runtime' => $this->getRuntime(),
			'subject_privacy' => $this->subject_privacy,
			'flashes' => $this->getFlashes(),
			'is_admin' => $this->is_admin,
			'current_route' => $this->request->getPathInfo(),
			'rspamd_stats' => $this->getRspamdStat(),
		]));
	}

	public function showQuarantineMonth(?string $month = null): Response {
		// enable form rendering support
		$this->twigFormView($this->request);

		// generate and handle qid form
		$qidform = QidForm::create($this->formFactory, $this->request);
		if ($response = QidForm::check_form($qidform, $this->urlGenerator, $this->is_admin)) {
			// form submitted and valid
			return $response;
		}

		// Get page from ?page=, default 1
		$page = $this->request->query->getInt('page', 1);

		$service = $this->getMailLogService();

		try {
			$logs = $service->getPaginatedQuarantineMonth(
				$month,
				$this->getQuarantineMonthUrl($month ?? date('Y-m')),
				$page
			);
		} catch (InvalidArgumentException $e) {
			$this->flashbag->add('error', $e->getMessage());
			return new RedirectResponse($this->getQuarantinePerMonthUrl());
		}

		return new Response($this->twig->render('home_paginated.twig', [
			'qidform' => $qidform->createView(),
			'logs' => $logs,
			'totalRecords' => $logs->total(),
			'date' => $month,
			'in_quarantine' => true,
			'items_per_page' => $this->items_per_page,
			'max_items' => $this->max_items,
			'runtime' => $this->getRuntime(),
			'subject_privacy' => $this->subject_privacy,
			'flashes' => $this->getFlashes(),
			'is_admin' => $this->is_admin,
			'current_route' => $this->request->getPathInfo(),
			'rspamd_stats' => $this->getRspamdStat(),
		]));
	}

	public function showQuarantine(): Response {
		// enable form rendering support
		$this->twigFormView($this->request);

		// generate and handle qid form
		$qidform = QidForm::create($this->formFactory, $this->request);
		if ($response = QidForm::check_form($qidform, $this->urlGenerator, $this->is_admin)) {
			// form submitted and valid
			return $response;
		}

		$service = $this->getMailLogService();

		// Get page from ?page=, default 1
		$page = $this->request->query->getInt('page', 1);

		$days = $service->getPaginatedQuarantine($this->getQuarantineUrl(), $page);
		$totalMailsInPage = 0;
		foreach ($days as $day) {
			$totalMailsInPage += $day->cnt;
		}

		$chart = null;

		if ($totalMailsInPage > 0) {
			$chart = $this->createChart(
				fn(): Chart => ChartBuilder::createQuarantineChart($days, $this->getQuarantineDayUrl(...), $this->getQuarantineDayTotals($service, $days))
			);
		}

		return new Response($this->twig->render('quarantine_paginated.twig', [
			'qidform' => $qidform->createView(),
			'days' => $days,
			'totalRecords' => $days->total(),
			'totalMailsInPage' => $totalMailsInPage,
			'items_per_page' => $this->q_items_per_page,
			'chart' => $chart,
			'show_charts' => $chart !== null,
			'runtime' => $this->getRuntime(),
			'flashes' => $this->getFlashes(),
			'is_admin' => $this->is_admin,
			'current_route' => $this->request->getPathInfo(),
			'rspamd_stats' => $this->getRspamdStat(),
			'quarantine_days' => (int) Helper::env_required('QUARANTINE_DAYS'),
		]));
	}

	public function showQuarantinePerMonth(): Response {
		// enable form rendering support
		$this->twigFormView($this->request);

		// generate and handle qid form
		$qidform = QidForm::create($this->formFactory, $this->request);
		if ($response = QidForm::check_form($qidform, $this->urlGenerator, $this->is_admin)) {
			// form submitted and valid
			return $response;
		}

		$service = $this->getMailLogService();

		// Get page from ?page=, default 1
		$page = $this->request->query->getInt('page', 1);

		$months = $service->getPaginatedQuarantinePerMonth($this->getQuarantinePerMonthUrl(), $page);
		$totalMailsInPage = 0;
		foreach ($months as $month) {
			$totalMailsInPage += $month->cnt;
		}

		$chart = null;

		if ($totalMailsInPage > 0) {
			$chart = $this->createChart(
				fn(): Chart => ChartBuilder::createQuarantinePerMonthChart($months, $this->getQuarantineMonthUrl(...), $this->getQuarantineMonthTotals($service, $months))
			);
		}

		return new Response($this->twig->render('quarantine_paginated_per_month.twig', [
			'qidform' => $qidform->createView(),
			'months' => $months,
			'totalRecords' => $months->total(),
			'totalMailsInPage' => $totalMailsInPage,
			'items_per_page' => $this->q_items_per_page,
			'chart' => $chart,
			'show_charts' => $chart !== null,
			'runtime' => $this->getRuntime(),
			'flashes' => $this->getFlashes(),
			'is_admin' => $this->is_admin,
			'current_route' => $this->request->getPathInfo(),
			'rspamd_stats' => $this->getRspamdStat(),
			'quarantine_days' => (int) Helper::env_required('QUARANTINE_DAYS'),
		]));
	}



	/**
	 * Admin row variables of the fuzzy partial for $log: learning state, and whether Learn or Add weight is offered.
	 *
	 * @return array{
	 *	fuzzy_enabled: bool,
	 *	fuzzy: MailLogFuzzy|null,
	 *	fuzzy_shared: list<array{id: int, qid: string|null, mail_log_id: int|null, flag: int}>,
	 *	fuzzy_matched: list<array{id: int, mail_log_id: int|null, qid: string, flag: int}>,
	 *	fuzzy_learnable: bool,
	 *	fuzzy_boostable: bool,
	 *	fuzzy_flags: array<int, array{label: string, symbol: string, weight: int}>,
	 *	fuzzy_hits: bool,
	 *	fuzzy_hit_mails: bool
	 * }
	 */
	private function fuzzyView(MailLog $log): array {
		$fuzzy_enabled = $this->is_admin && FuzzyService::isEnabled();
		$fuzzy_service = $fuzzy_enabled ? new FuzzyService() : null;
		$fuzzy = null;
		$fuzzy_shared = [];
		if ($fuzzy_service !== null) {
			$fuzzy = $fuzzy_service->getByMailLogId($log->id);
			if ($fuzzy !== null) {
				$fuzzy_shared = $fuzzy_service->sharedWith([$fuzzy])[$fuzzy->id] ?? [];
			}
		}
		$fuzzy_flags = $fuzzy_enabled ? FuzzyService::flags() : [];
		// there are flags only while fuzzy is enabled, and the template reads
		// this only for a mail that is not learned yet
		$fuzzy_learnable = $fuzzy_flags !== []
			&& $log->mail_stored
			&& FuzzyService::serverEnabled($log->server);

		$fuzzy_boostable = $fuzzy !== null && $fuzzy->weight < 65535
			&& $log->mail_stored
			&& FuzzyService::serverEnabled($log->server);

		return [
			'fuzzy_enabled' => $fuzzy_enabled,
			'fuzzy' => $fuzzy,
			'fuzzy_shared' => $fuzzy_shared,
			'fuzzy_matched' => $fuzzy_service !== null ? $fuzzy_service->matchedBy($log->id) : [],
			'fuzzy_learnable' => $fuzzy_learnable,
			'fuzzy_boostable' => $fuzzy_boostable,
			'fuzzy_flags' => $fuzzy_flags,
			'fuzzy_hits' => $fuzzy_enabled && FuzzyService::hitsEnabled(),
			'fuzzy_hit_mails' => $fuzzy_enabled && FuzzyService::hitMailsEnabled(),
		];
	}

	public function detail(string $type, string|int $value): Response {
		// enable form rendering support
		$this->twigFormView($this->request);

		// generate and handle qid form
		$qidform = QidForm::create($this->formFactory, $this->request);
		if ($response = QidForm::check_form($qidform, $this->urlGenerator, $this->is_admin)) {
			// form submitted and valid
			return $response;
		}

		$service = $this->getMailLogService();
		$error = null;

		try {
			$ar = $service->detail($type, $value);
		} catch (InvalidArgumentException $e) {
			$this->flashbag->add('error', $e->getMessage());
			return new RedirectResponse($this->getHomepageUrl());
		}

		$stripped_mail_location = null;

		/** @psalm-suppress RiskyTruthyFalsyComparison '' and '0' not valid: fail closed */
		if (!empty($ar['log']->mail_location)) {
			$stripped_mail_location = Helper::stripBasePath($this->quarantine_dir, $ar['log']->mail_location);
			// base not a prefix: don't expose the absolute path to non-admins
			if ($stripped_mail_location === $ar['log']->mail_location) {
				$stripped_mail_location = null;
			}
		}

		[$mailreleaseform_t, $mailreleaseform_disabled] = $this->releaseFormView($ar['log']);

		$ip_country = Helper::getCountry($ar['log']->ip);

		$map_configs = $this->getMapConfigsWithAddUrls($ar['log']);

		// pending or skipped mail:
		// true if no recipient would be notified with current settings
		$notifications_disabled = ($ar['log']->notification_pending || $ar['log']->notified === null)
			&& (new UserService())->notificationsDisabledForAll(
				Row::stringValues($ar['log']->recipients->pluck('recipient_email')->all(), 'recipient_email')
			);

		$blacklisted = Helper::checkForBlacklist($ar['log']->symbols ?? []);

		// virus skip map entry matching this mail; only mails with an antivirus symbol can match
		$virus_skip = $ar['log']->has_virus
			? Helper::virusSkipMatch($ar['log']->symbols ?? [], MapService::getVirusSkipPatterns() ?? [])
			: null;

		// past notification_days: the cron will not retry it. The template
		// reads this only for a notification that is still pending
		$notification_cutoff = MailLogService::notificationCutoff();
		$notified_expired = $notification_cutoff !== null
			&& $ar['log']->created_day->format('Y-m-d') < $notification_cutoff;

		// admin row: only once the admin_notified columns exist. Past
		// admin_notification_days: the template reads this only for that
		// row, and only for a mail the admin is not notified of yet
		$admin_notifications = App::migrationStatus()->adminNotifiedCompleted();
		$admin_notified_expired = $ar['log']->created_day->format('Y-m-d') < MailLogService::adminNotificationCutoff();

		// the symbols row: not for a user when $show_user_rspamd_symbols is 'none'
		$show_symbols = MailLogService::symbolsShownTo($this->is_admin) !== 'none';

		return new Response($this->twig->render('detail.twig', [
			'qidform' => $qidform->createView(),
			'mailreleaseform' => $mailreleaseform_t,
			'log' => $ar['log'],
			'notifications_disabled' => $notifications_disabled,
			'blacklisted' => $blacklisted,
			'virus_skip' => $virus_skip,
			'notified_expired' => $notified_expired,
			'admin_notifications' => $admin_notifications,
			'admin_notifications_enabled' => !empty(Helper::adminNotificationRcpt()),
			'admin_notified_expired' => $admin_notified_expired,
			...$this->fuzzyView($ar['log']),
			'ip_country' => $ip_country,
			'stripped_mail_location' => $stripped_mail_location,
			'error' => $error,
			'mailreleaseform_disabled' => $mailreleaseform_disabled,
			'symbols' => $ar['symbols'],
			'show_symbols' => $show_symbols,
			'symbol_links' => $show_symbols ? $this->symbolLinks($ar['log']->id) : [],
			'virus_found' => $ar['virus_found'],
			'relays' => $ar['received'],
			'map_configs' => $map_configs,
			'runtime' => $this->getRuntime(),
			'subject_privacy' => $this->subject_privacy,
			'flashes' => $this->getFlashes(),
			'is_admin' => $this->is_admin,
			'current_route' => $this->request->getPathInfo(),
			'rspamd_stats' => $this->getRspamdStat(),
		]));
	}

	/**
	 * Per symbol name, links to the maps a mail's recorded hit belongs to
	 * (maps naming the symbol, maps of the entries it was credited to) and to
	 * the credited entries; only maps and entries the viewer can see.
	 *
	 * @return array<string, list<array{label: string, url: string}>>
	 */
	private function symbolLinks(int $mailLogId): array {
		if (!MapService::mapHitsEnabled()) {
			return [];
		}

		try {
			$hitService = new MapHitService();
			$hits = $hitService->mailHits($mailLogId);
			if ($hits === []) {
				return [];
			}

			$available = MapInventory::getAvailableMapConfigs($this->getRole());
			$byName = [];
			foreach (MapService::mapSymbols() as $map => $names) {
				foreach ($names as $name) {
					$byName[$name][] = (string) $map;
				}
			}
			$entryMaps = $hitService->entryMaps(array_merge([], ...array_values($hits)));
			$mapService = new MapService($this->getUserContext());

			$links = [];
			foreach ($hits as $name => $entries) {
				$maps = $byName[$name] ?? [];
				$entryLinks = [];
				foreach ($entries as [$model, $id]) {
					$map = $entryMaps["{$model}:{$id}"] ?? null;
					if ($map === null || !isset($available[$map])) {
						continue;
					}
					$maps[] = $map;
					if (!$this->is_admin && $mapService->findMapEntry($available[$map]['model'], $map, $id) === null) {
						continue;
					}
					$entryLinks[] = [
						'label' => 'entry',
						'url' => $this->url($this->is_admin ? RouteName::ADMIN_MAP_SHOW : RouteName::MAP_SHOW, ['map' => $map])
							. '?' . http_build_query(['entry' => $id]),
					];
				}
				foreach (array_unique($maps) as $map) {
					if (isset($available[$map])) {
						$links[$name][] = [
							'label' => $available[$map]['description'],
							'url' => $this->url($this->is_admin ? RouteName::ADMIN_MAP_SHOW : RouteName::MAP_SHOW, ['map' => $map]),
						];
					}
				}
				foreach ($entryLinks as $link) {
					$links[$name][] = $link;
				}
			}
			return $links;
		} catch (Throwable $e) {
			$this->fileLogger->error("[MailLogController_symbolLinks] map hits query error: " . $e->getMessage());
			return [];
		}
	}

	public function releaseMail(int $id): RedirectResponse {
		$service = $this->getMailLogService();

		try {
			// has applyUserScope()
			$maillog = $service->getQuarantinedMailLog($id);
		} catch (InvalidArgumentException $e) {
			$this->syslogLogger->warning("{$this->email} tried to release mail with id: {$id}. Either mail does not exist or user does not have access to it.", ['email' => $this->email, 'is_admin' => $this->is_admin]);
			$this->flashbag->add('error', $e->getMessage());
			return new RedirectResponse($this->getHomepageUrl());
		}

		if (Helper::serverAlias() === $maillog->server && !MailerService::isConfigured()) {
			$this->fileLogger->error('MAILER_DSN or MAILER_FROM is not set in .env');
			$this->flashbag->add('error', "Mail cannot be released. Contact administrator");
			return $this->getDetailIdResponse($maillog->id);
		}

		$this->twigFormView($this->request);

		$form_data = array(
			'email' => $maillog->mail_recipients,
		);

		$mailreleaseform = MailReleaseForm::create($this->formFactory, $this->request, $form_data);

		// release form submitted
		if ($mailreleaseform->isSubmitted() && $mailreleaseform->isValid()) {
			$data = FormHelper::submittedData($mailreleaseform);

			if (empty($data['email'])) {
				$this->flashbag->add('error', "Original recipient address missing from mail");
				return $this->getDetailIdResponse($maillog->id);
			}

			if (empty($data['release']) && empty($data['release_alt'])) {
				$this->flashbag->add('error', "No recipient checked");
				return $this->getDetailIdResponse($maillog->id);
			}

			if (!empty($data['release']) && $data['email'] === 'unknown') {
				$this->flashbag->add('error', "Cannot release to unknown original recipient. Use alternate recipient");
				return $this->getDetailIdResponse($maillog->id);
			}

			// get all emails from user (primary + aliases)
			$emails = array_unique(array_filter(array_map('strtolower', array_merge([(string) $this->email], $this->user_aliases))));
			// split DB recipients into array
			$rcptToList = array_map(fn($e) => strtolower(trim($e)), explode(',', $maillog->mail_recipients));
			// split form's original recipients
			$formEmailList = array_map(fn($e) => strtolower(trim($e)), explode(',', FormHelper::text($data['email'], 'email')));

			if (
				 // none of user's emails match recipients
				 (count(array_intersect($emails, $rcptToList)) === 0
				  // DB rcpt_to differs from form
				  || $rcptToList !== $formEmailList)
				 && !$this->is_admin // admin bypass
			) {
				$this->fileLogger->error("Mail release failed", [
					'user' => $this->username,
					'user_mail' => $this->email,
					'qid' => $maillog->qid,
					'db_id' => $maillog->id,
					'rcpt_to' => $maillog->mail_recipients,
					'release_to' => $data['email'],
					'is_admin' => $this->is_admin,
				]);
				$this->syslogLogger->error("Mail release of {$maillog->qid} by " .
					(string) $this->email .
					" failed. Check rqwatch logs for details");

				$this->flashbag->add('error', "Wrong personal recipient address. Contact admin");
				return $this->getDetailIdResponse($maillog->id);
			}
			$release_to = [];

			// add original recipient checked
			if (!empty($data['release'])) {
				$release_to = array_merge($release_to, array_filter($rcptToList));
			}
			if (!empty($data['release_alt']) && empty($data['email_alt'])) {
				$this->flashbag->add('error', "Cannot release to empty alternate recipient");
				return $this->getDetailIdResponse($maillog->id);
			}
			if (empty($data['release_alt']) && !empty($data['email_alt'])) {
				$this->flashbag->add('error', "Alternate recipient checkbox not ticked");
				return $this->getDetailIdResponse($maillog->id);
			}
			if (!empty($data['release_alt'])) {
				$alt = Helper::parseEmailList(FormHelper::text($data['email_alt'], 'email_alt'));
				if ($alt === null) {
					$this->flashbag->add('error', "Invalid alternate recipient address");
					return $this->getDetailIdResponse($maillog->id);
				}

				// a user releases to a few addresses, not to a list; an admin as they see fit (null: users too)
				$max = Config::getInt('release_alt_max');
				if (!$this->is_admin && $max !== null && count($alt) > $max) {
					$this->fileLogger->warning("Mail release of {$maillog->qid} refused: " . count($alt) . " alternate recipients, at most {$max}", [
						'user' => $this->username,
						'user_mail' => $this->email,
					]);
					$this->flashbag->add('error', "Too many alternate recipients: at most {$max}");
					return $this->getDetailIdResponse($maillog->id);
				}
				$release_to = array_merge($release_to, $alt);
			}
			$release_to = array_values(array_unique($release_to));

			// Mail stored locally
			if (Helper::serverAlias() === $maillog->server) {
				$result = $service->releaseHtmlMail($release_to, $maillog, $this->twig);
			// Mail stored in remote server. Call their API
			} else {
				$result = $service->releaseMailViaApi(
				   $release_to,
					$maillog->id,
					$maillog->server,
					$this->email ?? ''
				);
			}

			if ($result->complete()) {
				// per-mail trail of who released it; a remote node also logs its own send
				$msg = "Message {$maillog->qid} released to '" . implode(', ', $release_to)
					. "' by '{$this->email}' from '" . Helper::remote_addr()
					. "' via web (sent by {$maillog->server})";
				$this->fileLogger->info($msg);
				$this->syslogLogger->info($msg);
				$this->flashbag->add('success',
					"Mail {$maillog->qid} released to " .
					implode(', ', $release_to));
				return $this->getDetailIdResponse($maillog->id);
			} elseif ($result->partial()) {
				// one mail per address, and the mail server refused some: both lists hold only addresses of $release_to
				$sent = implode(', ', $result->sent);
				$failed = implode(', ', $result->failed);
				$msg = "Message {$maillog->qid} released to '{$sent}' but not to '{$failed}' by '{$this->email}' from '"
					. Helper::remote_addr() . "' via web (sent by {$maillog->server})";
				$this->fileLogger->warning($msg);
				$this->syslogLogger->warning($msg);
				$this->flashbag->add('warning',
					"Mail {$maillog->qid} released to " . count($result->sent) . ' of ' . count($release_to)
					. " addresses: {$sent}. Failed for: {$failed}");
				return $this->getDetailIdResponse($maillog->id);
			} else {
				$this->flashbag->add('error', "Message failed to be released");
				$this->fileLogger->error("Message {$maillog->qid} failed to be released");
				return $this->getDetailIdResponse($maillog->id);
			}
		}

		// form empty or invalid
		$this->flashbag->add('error', "Invalid release mail data");
		return $this->getDetailIdResponse($maillog->id);
	}

	public function showMail(int $id): Response {
		// enable form rendering support
		$this->twigFormView($this->request);

		$service = $this->getMailLogService();

		try {
			// has applyUserScope
			$mailobject = $service->getMailObject($id);
		} catch (Exception $e) {
			$this->fileLogger->warning("showMail() problem: " . $e->getMessage());
			$this->flashbag->add('error', $this->is_admin ? $e->getMessage() : "Mail is not available");
			return new RedirectResponse($this->getHomepageUrl());
		}

		// the mail's own HTML: shown only as the srcdoc of mail.twig's sandboxed iframe, never in the page
		/**
		 * @psalm-taint-escape html
		 * @psalm-taint-escape has_quotes
		 */
		$htmlBody = Helper::normalizeToUtf8($mailobject->getHtmlBody());

		[$mailreleaseform, $mailreleaseform_disabled] = $this->releaseFormView($mailobject->getMailLog());

		$attached = $mailobject->getAttached();
		foreach ($attached as &$attach) {
			$attach['inline_safe'] = $this->isInlineSafeType($attach['filetype']);
		}
		unset($attach);

		//return new Response($this->twig->render('mail.twig', [
		$response = new Response($this->twig->render('mail.twig', [
			'textBody' => $mailobject->getTextBody(),
			// mailparse stopped reading: parts after its limits are not shown
			'parts_cut_off' => $mailobject->partsCutOff(),
			'htmlBody' => $htmlBody,
			'attached' => $attached,
			'log' => $mailobject->getMailLog(),
			'virus_found' => $mailobject->getVirusFound(),
			'symbols' => $mailobject->getSymbols(),
			'show_symbols' => MailLogService::symbolsShownTo($this->is_admin) !== 'none',
			...$this->fuzzyView($mailobject->getMailLog()),
			'mailreleaseform' => $mailreleaseform,
			'mailreleaseform_disabled' => $mailreleaseform_disabled,
			'is_admin' => $this->is_admin,
		]));
		// the HTML preview's srcdoc iframe inherits this page's policy: the
		// mail's inline styles are allowed here, and only here
		$response->headers->set('Content-Security-Policy', Router::contentSecurityPolicy(inlineStyles: true));
		return $response;
	}

	public function saveAttachment(int $id, int $attach_id): Response {
		$service = $this->getMailLogService();

		try {
			// has applyUserScope
			$mailobject = $service->getMailObject($id);
		} catch (Exception $e) {
			$this->fileLogger->warning("saveAttachment() problem: " . $e->getMessage());
			$this->flashbag->add('error', $this->is_admin ? $e->getMessage() : "Mail is not available");
			return new RedirectResponse($this->getHomepageUrl());
		}

		try {
			$attachment = $service->getAttachment($mailobject->getAttachments(), $attach_id);
		} catch (Exception $e) {
			$this->flashbag->add('warning', $e->getMessage());
			return new RedirectResponse($this->getHomepageUrl());
		}

		[$filename, $filenameFallback] = $this->attachmentNames($attachment->getFilename());

		$filetype = $this->downloadContentType($attachment->getFileType());
		$content = $attachment->getContent();
		$size = $attachment->getSize();

		$disposition = HeaderUtils::makeDisposition(
			HeaderUtils::DISPOSITION_ATTACHMENT,
			"$filename",
			"$filenameFallback"
		);

		// Create streamed response to output content and force download
		$response = new StreamedResponse(function () use ($content) {
			echo $content;
		});

		$response->headers->set('Content-Type', $filetype);
		$response->headers->set('Content-Disposition', $disposition);
		$response->headers->set('Content-Length', "$size");

		return $response;
	}

	public function openAttachment(int $id, int $attach_id): Response {
		$service = $this->getMailLogService();

		try {
			// has applyUserScope
			$mailobject = $service->getMailObject($id);
		} catch (Exception $e) {
			$this->fileLogger->warning("openAttachment() problem: " . $e->getMessage());
			$this->flashbag->add('error', $this->is_admin ? $e->getMessage() : "Mail is not available");
			return new RedirectResponse($this->getHomepageUrl());
		}

		try {
			$attachment = $service->getAttachment($mailobject->getAttachments(), $attach_id);
		} catch (Exception $e) {
			$this->flashbag->add('warning', $e->getMessage());
			return new RedirectResponse($this->getHomepageUrl());
		}

		[$filename, $filenameFallback] = $this->attachmentNames($attachment->getFilename());

		//$filetype = $attachment->getFileType();
		$filetype = $this->safeInlineContentType($attachment->getFileType());

		$content = $attachment->getContent();
		$size = $attachment->getSize();

		$disposition = HeaderUtils::makeDisposition(
			HeaderUtils::DISPOSITION_INLINE,
			"$filename",
			"$filenameFallback"
		);

		// Create streamed response to output content and force download
		$response = new StreamedResponse(function () use ($content) {
			echo $content;
		});

		$response->headers->set('Content-Type', $filetype);
		$response->headers->set('Content-Disposition', $disposition);
		$response->headers->set('Content-Length', "$size");

		return $response;
	}

	public function search(): Response {
		// enable form rendering support
		$this->twigFormView($this->request);

		// generate and handle qid form
		$qidform = QidForm::create($this->formFactory, $this->request);
		if ($response = QidForm::check_form($qidform, $this->urlGenerator, $this->is_admin)) {
			// form submitted and valid
			return $response;
		}

		// the filter just deleted (search_filter_del()), to edit and add again
		$deleted_filter = $this->flashbag->get('deleted_filter', []);
		$prefillData = $deleted_filter === [] ? [] : self::checkedFilter($deleted_filter, 'deleted_filter');

		$searchform = SearchForm::create(
			$this->formFactory,
			$this->request,
			$this->is_admin,
			$prefillData
		);

		if ($searchform->isSubmitted() && $searchform->isValid()) {
			$data = FormHelper::submittedData($searchform);

			$this->addFilterToSession([
				'filter' => FormHelper::text($data['filter'], 'filter'),
				'choice' => FormHelper::text($data['choice'], 'choice'),
				'value' => FormHelper::text($data['value'], 'value'),
			]);

			// back to a GET page: refresh or Back must not add the filter again
			return new RedirectResponse($this->getSearchUrl());
		}

		// show active filters
		$filters = $this->getFiltersFromSession();

		// get current stats
		$service = $this->getMailLogService();

		$configTTLData = $this->getRedisConfigTTLData();

		$stats = $this->getMailStats($service, $filters);

		$chart = null;
		if ($stats !== null && $stats['count'] > 0) {
			$chart = $this->createChart(fn(): Chart => ChartBuilder::createSearchChart($stats));
		}

		return new Response($this->twig->render('search.twig', [
			'qidform' => $qidform->createView(),
			'filters' => $filters,
			'stats'   => $stats,
			'chart'   => $chart,
			'show_charts' => $chart !== null,
			'show_reports' => $this->mailReportsEnabled($filters),
			'map_hits' => $this->is_admin && MapService::mapHitsEnabled(),
			'virus_report' => $this->is_admin && VirusService::reportEnabled(),
			'searchform' => $searchform->createView(),
			'runtime' => $this->getRuntime(),
			'flashes' => $this->getFlashes(),
			'is_admin' => $this->is_admin,
			'current_route' => $this->request->getPathInfo(),
			'rspamd_stats' => $this->getRspamdStat(),
			'redis_config_ttl' => $configTTLData['ttl_human'],
			'redis_config_expires_at' => $configTTLData['expires_at'],
			'dns_cache_count' => $this->is_admin ? Helper::count_dns_cache() : null,
			'database_cleanup' => Helper::env_string('DATABASE_DAYS'),
		]));
	}

	public function search_filter_add_day(): RedirectResponse {
		$today = date("Y-m-d");
		$today_filter = array(
			'filter' => 'Date',
			'choice' => 'is equal to',
			'value' => $today
		);

		$this->addFilterToSession($today_filter);

		// get back to search page
		return new RedirectResponse($this->getSearchUrl());
	}

	public function search_filter_add_week(): RedirectResponse {
		$last_7_days = (new DateTimeImmutable('-6 days'))->format('Y-m-d');
		$last_7_days_filter = array(
			'filter' => 'Date',
			'choice' => 'is greater than or equal',
			'value' => $last_7_days
		);

		$this->addFilterToSession($last_7_days_filter);

		// get back to search page
		return new RedirectResponse($this->getSearchUrl());
	}

	public function search_filter_add_month(): RedirectResponse {
		$last_31_days = (new DateTimeImmutable('-30 days'))->format('Y-m-d');
		$last_31_days_filter = array(
			'filter' => 'Date',
			'choice' => 'is greater than or equal',
			'value' => $last_31_days
		);

		$this->addFilterToSession($last_31_days_filter);

		// get back to search page
		return new RedirectResponse($this->getSearchUrl());
	}

	public function search_filter_del(?int $filter_id = null): RedirectResponse {

		// user asked to delete a specific filter number
		if ($filter_id !== null) {
			$filters = $this->getFiltersFromSession();

			if (!empty($filters)) {
				if (array_key_exists($filter_id, $filters)) {
					$this->flashbag->set('deleted_filter', $filters[$filter_id]);
					unset($filters[$filter_id]);
				}

				$this->saveFiltersToSession($filters);
			}
		} else {
			// if no filter_id (/del) delete all filters
			$this->saveFiltersToSession([]);
		}

		// get back to search page
		return new RedirectResponse($this->getSearchUrl());
	}

	private function getDetailIdResponse(int $id): RedirectResponse {
		if ($this->is_admin) {
			return new RedirectResponse($this->url(RouteName::ADMIN_DETAIL,
				[ 'type' => 'id', 'value' => $id ]));
		} else {
			return new RedirectResponse($this->url(RouteName::DETAIL,
				[ 'type' => 'id', 'value' => $id ]));
		}
	}

	private function getReleaseUrl(int $id): string {
		// mailrelease form calls releaseMail()
		if ($this->is_admin) {
			return $this->url(RouteName::ADMIN_RELEASEMAIL, ['id' => $id]);
		} else {
			return $this->url(RouteName::RELEASEMAIL, ['id' => $id]);
		}
	}

	/**
	 * @return array<string, array{model: 'MapCombined'|'MapCustom', description: string, fields: non-empty-list<non-empty-string>, access: list<string>, add_url: string}> map name => config, plus its add_url
	 */
	private function getMapConfigsWithAddUrls(MailLog $log): array {
		$configs = MapInventory::getAvailableMapConfigs($this->getRole());

		$address = $log->mimeFromAddress();
		$log->mime_from_normalized = $address === null ? null : mb_strtolower($address);

		// Map config field names to the model attribute holding the value.
		$fieldMap = [
			'mime_from' => 'mime_from_normalized',
			'rcpt_to'   => 'mail_recipients',
		];

		$route = $this->is_admin
			? RouteName::ADMIN_MAP_ADD_ENTRY
			: RouteName::MAP_ADD_ENTRY;

		$withUrls = [];
		foreach ($configs as $mapName => $cfg) {
			$queryParams = ['map' => $mapName, 'return-mail' => $log->id];

			foreach ($cfg['fields'] as $field) {
				$value = $log->textAttribute($fieldMap[$field] ?? $field);

				// what empty() meant: no value, '' and '0' add nothing
				if ($value !== null && $value !== '' && $value !== '0') {
					$queryParams[$field] = $value;
				}
			}
			$withUrls[$mapName] = $cfg + ['add_url' => $this->url($route, $queryParams)];
		}

		return $withUrls;
	}

	private function chartsEnabled(): bool {
		if (!Config::getBool('show_charts')) {
			return false;
		}

		if (!$this->is_admin && !Config::getBool('show_user_charts')) {
			return false;
		}

		return true;
	}

	// $builder's chart, or none while charts are off
	/** @param callable(): Chart $builder */
	private function createChart(callable $builder): ?Chart {
		if (!$this->chartsEnabled()) {
			return null;
		}

		return $builder();
	}

	// totals for the stored/total bar; 31 days, cheap whatever the table size
	/**
	 * @param iterable<MailLog> $days rows of day and cnt
	 * @return array<string, int> 'Y-m-d' => total
	 */
	private function getQuarantineDayTotals(MailLogService $service, iterable $days): array {
		$keys = [];
		foreach ($days as $day) {
			$keys[] = $day->day;
		}

		if ($keys === []) {
			return [];
		}

		return $service->getDailyTotals(min($keys), max($keys));
	}

	// totals for the stored/total bar; reads the whole history,
	// same cost class as unfiltered stats, so gated the same way
	/**
	 * @param iterable<MailLog> $months rows of month and cnt
	 * @return array<string, int> 'Y-m' => total
	 */
	private function getQuarantineMonthTotals(MailLogService $service, iterable $months): array {
		if (!$this->mailStatsEnabled([])) {
			return [];
		}

		$keys = [];
		foreach ($months as $month) {
			$keys[] = $month->month;
		}

		if ($keys === []) {
			return [];
		}

		$from = min($keys) . '-01';
		// a Y-m alone is the first of that month
		$to = (new DateTimeImmutable(max($keys)))->format('Y-m-t');

		$totals = [];
		foreach ($service->getDailyTotals($from, $to) as $day => $total) {
			$month = substr($day, 0, 7);
			$totals[$month] = ($totals[$month] ?? 0) + $total;
		}

		return $totals;
	}

	/** @param array<array-key, SearchFilter> $filters */
	private function mailReportsEnabled(array $filters): bool {
		if (!Config::getBool('show_mail_reports')) {
			return false;
		}

		if (!$this->is_admin && !Config::getBool('show_user_mail_reports')) {
			return false;
		}

		if (!empty($filters)) {
			return true;
		}

		if (!Config::getBool('show_unfiltered_mail_reports')) {
			return false;
		}

		if (!$this->is_admin && !Config::getBool('show_unfiltered_user_mail_reports')) {
			return false;
		}

		return true;
	}

	/** @param array<array-key, SearchFilter> $filters */
	private function mailStatsEnabled(array $filters): bool {
		if (!Config::getBool('show_mail_stats')) {
			return false;
		}

		if (!$this->is_admin && !Config::getBool('show_user_mail_stats')) {
			return false;
		}

		if (!empty($filters)) {
			return true;
		}

		if (!Config::getBool('show_unfiltered_mail_stats')) {
			return false;
		}

		if (!$this->is_admin && !Config::getBool('show_unfiltered_user_mail_stats')) {
			return false;
		}

		return true;
	}

	/**
	 * @param array<array-key, SearchFilter> $filters
	 * @return MailStats|null null when stats are off or failed
	 */
	private function getMailStats(MailLogService $service, array $filters): ?array {
		if ($this->mailStatsEnabled($filters)) {
			// has applyUserScope
			try {
				$stats = $service->getStats($filters);
			} catch (QueryTimeoutException $e) {
				$this->flashbag->add('error', "Statistics took too long and were stopped. "
					. "Narrow the search with more filters, for example a date.");
				return null;
			}

			if ($stats === null) {
				// distinguish a failed stats query from stats being
				// disabled: both render no block, only one is an error
				$this->flashbag->add('error',
					"Statistics unavailable - query error. Check the logs, and remove the filter if it persists.");
			}

			return $stats;
		}

		return null;
	}

	/**
	 * The search filters saveFiltersToSession() saved, each a filter, choice
	 * and value as text. Only rqwatch writes them, so anything else there is
	 * a bug or a damaged store, and fails naming the session key rather than
	 * reading as no filter (a search silently wider than asked).
	 * @return list<SearchFilter>
	 */
	private function getFiltersFromSession(): array {
		$filters = SessionManager::getString($this->session, 'filters');
		if ($filters === null || $filters === '') {
			return [];
		}
		/** @var mixed $decoded */
		$decoded = json_decode($filters, true);
		if (!is_array($decoded)) {
			throw new RuntimeException("Session value 'filters' is not a list of search filters");
		}

		$valid = [];
		/** @var mixed $filter */
		foreach ($decoded as $filter) {
			$valid[] = self::checkedFilter($filter, 'filters');
		}
		return $valid;
	}

	/**
	 * A search filter kept in the session under $key: filter, choice and
	 * value as text; anything else is a bug in what stored it
	 * @return SearchFilter
	 */
	private static function checkedFilter(mixed $filter, string $key): array {
		/** @var mixed $f */
		$f = is_array($filter) ? ($filter['filter'] ?? null) : null;
		/** @var mixed $c */
		$c = is_array($filter) ? ($filter['choice'] ?? null) : null;
		/** @var mixed $v */
		$v = is_array($filter) ? ($filter['value'] ?? null) : null;
		if (!is_string($f) || !is_string($c) || !is_string($v)) {
			throw new RuntimeException("Session value '{$key}' holds a filter that is not a filter, choice and value as text");
		}
		return ['filter' => $f, 'choice' => $c, 'value' => $v];
	}

	/** @param array<array-key, SearchFilter> $filters */
	private function saveFiltersToSession(array $filters): void {
		$this->session->set('filters', json_encode(array_values($filters)));
	}

	/**
	 * One more search filter for the session, unless it holds as many as
	 * $search_filters_max already: then the user is told and none is added.
	 * Unset, the limit is the most the page can list.
	 * @param SearchFilter $filter
	 */
	private function addFilterToSession(array $filter): void {
		$filters = $this->getFiltersFromSession();
		$max = Config::getInt('search_filters_max') ?? ConfigValidator::SEARCH_FILTERS_LIMIT;
		if (count($filters) >= $max) {
			$this->flashbag->add('error', "At most {$max} search filters: remove one to add another");
			return;
		}
		$filters[] = $filter;
		$this->saveFiltersToSession($filters);
	}

	// name for filename* (path separators replaced) and an ASCII-only fallback
	/** @return array{string, string} */
	private function attachmentNames(?string $name): array {
		$filename = str_replace(['/', '\\'], '_', (string) $name);
		$ext = pathinfo($filename, PATHINFO_EXTENSION);
		// non-cryptographic hash: only derives an ASCII fallback download filename
		// D: $ alone also matches before a final line break, which makeDisposition() refuses in the fallback
		$fallback = hash('xxh3', $filename) . (preg_match('/^[A-Za-z0-9]{1,10}$/D', $ext) ? ".{$ext}" : '');
		return [$filename, $fallback];
	}

	// release form of a quarantined mail for the detail and mail pages: [view or null, disabled]
	// it posts to releaseMail(), which re-checks access and recipients
	/**
	 * @psalm-return array{\Symfony\Component\Form\FormView<array<string, mixed>>|null, bool}
	 * @phpstan-return array{\Symfony\Component\Form\FormView|null, bool}
	 */
	private function releaseFormView(MailLog $log): array {
		$view = null;
		/** @psalm-suppress RiskyTruthyFalsyComparison '' and '0' not valid: fail closed */
		if ($log->mail_stored && !empty($log->mail_location)) {
			$form = MailReleaseForm::create(
				$this->formFactory,
				$this->request,
				['email' => $log->mail_recipients],
				['action' => $this->getReleaseUrl($log->id)]
			);
			$view = $form->createView();
		}

		// a remote mail is sent by its own node, which checks its own settings
		$disabled = Helper::serverAlias() === $log->server && !MailerService::isConfigured();
		if ($disabled) {
			$this->fileLogger->error('MAILER_DSN or MAILER_FROM is not set in .env');
		}

		return [$view, $disabled];
	}

	private function normalizeFileType(string $filetype): string {
		return strtolower(trim(explode(';', $filetype)[0]));
	}

	private function isInlineSafeType(string $filetype): bool {
		$normalized = $this->normalizeFileType($filetype);
		return in_array($normalized, self::INLINE_SAFE_TYPES, true)
			|| in_array($normalized, self::INLINE_AS_TEXT_TYPES, true);
	}

	/**
	 * The Content-Type an attachment opens in the browser with: one of the
	 * types listed above, or bytes. Never the mail's own text.
	 */
	private function safeInlineContentType(string $filetype): string {
		$normalized = $this->normalizeFileType($filetype);
		if (in_array($normalized, self::INLINE_AS_TEXT_TYPES, true)) {
			return 'text/plain; charset=utf-8';
		}
		return in_array($normalized, self::INLINE_SAFE_TYPES, true) ? $normalized : 'application/octet-stream';
	}

	/**
	 * The Content-Type an attachment downloads with: the mail's own when it
	 * is a plain type/subtype (RFC 6838 names), bytes otherwise. The mail's
	 * sender writes it: mailparse drops parameters, but keeps anything else
	 * (quoted text with blanks, <, :, control bytes).
	 */
	private function downloadContentType(string $filetype): string {
		$name = '[a-z0-9][a-z0-9!#$&^_.+-]{0,126}';
		return preg_match("~^{$name}/{$name}$~iD", $filetype) === 1 ? $filetype : 'application/octet-stream';
	}

	private function getSearchResultsUrl(): string {
		if ($this->searchResultsUrl === null) {
			$this->searchResultsUrl = $this->is_admin
				? $this->url(RouteName::ADMIN_SEARCH_RESULTS)
				: $this->url(RouteName::SEARCH_RESULTS);
		}

		return $this->searchResultsUrl;
	}

	private function getAllUrl(): string {
		if ($this->allUrl === null) {
			$this->allUrl = $this->is_admin
				? $this->url(RouteName::ADMIN_HOMEPAGE)
				: $this->url(RouteName::HOMEPAGE);
		}

		return $this->allUrl;
	}

	private function getDayLogsUrl(): string {
		if ($this->dayLogsUrl === null) {
			$this->dayLogsUrl = $this->is_admin
				? $this->url(RouteName::ADMIN_DAY_LOGS)
				: $this->url(RouteName::DAY_LOGS);
		}

		return $this->dayLogsUrl;
	}

	private function getQuarantineUrl(): string {
		if ($this->quarantineUrl === null) {
			$this->quarantineUrl = $this->is_admin
				? $this->url(RouteName::ADMIN_QUARANTINE)
				: $this->url(RouteName::QUARANTINE);
		}

		return $this->quarantineUrl;
	}

	private function getQuarantinePerMonthUrl(): string {
		if ($this->quarantinePerMonthUrl === null) {
			$this->quarantinePerMonthUrl = $this->is_admin
				? $this->url(RouteName::ADMIN_QUARANTINE_PER_MONTH)
				: $this->url(RouteName::QUARANTINE_PER_MONTH);
		}

		return $this->quarantinePerMonthUrl;
	}

	private function getQuarantineDayUrl(string $date): string {
		return $this->is_admin
			? $this->url(RouteName::ADMIN_QUARANTINE_DAY, ['date' => $date])
			: $this->url(RouteName::QUARANTINE_DAY, ['date' => $date]);
	}

	private function getQuarantineMonthUrl(string $month): string {
		return $this->is_admin
			? $this->url(RouteName::ADMIN_QUARANTINE_MONTH, ['month' => $month])
			: $this->url(RouteName::QUARANTINE_MONTH, ['month' => $month]);
	}

}
