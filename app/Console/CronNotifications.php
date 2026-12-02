<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2025 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Console;

//use App\Console\RqwatchCliCommand;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
//use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Command\LockableTrait;

use App\Core\Routing\Routes;

use App\Configuration\Config;
use App\Core\App;
use App\Core\Database\Row;
use App\Utils\Helper;
use App\Services\MailLogService;
use App\Services\UserService;
use App\Services\MapService;
use App\Services\MailerService;
use App\Twig\ViewEnvironment;
use App\Models\MailLog;

use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Generator\UrlGenerator;
use RuntimeException;

#[AsCommand(
	name: 'cron:notifications',
	description: 'Notifications for stored mails',
	help: 'This command scans the Rqwatch database for new undelivered stored mails
and then sends notification mails to recipients.
',
)]
final class CronNotifications extends RqwatchCliCommand
{
	private string $app_name = "cron:notifications";

	use LockableTrait;

	#[\Override]
	protected function configure(): void {
		$this
			// ->setDescription('Notifications for stored mails')
			// ->addArgument('param', InputArgument::REQUIRED, 'Parameter for service')
			->addOption('local', 'l', InputOption::VALUE_NONE, 'Notifications for local server only')
			->addOption('mail', 'm', InputOption::VALUE_NONE, 'Send notification mails')
			->addOption('show', 's', InputOption::VALUE_NONE, 'Show pending notifications')
			->addOption('blacklisted', 'b', InputOption::VALUE_NONE, 'Send notifications for blacklisted mails')
			->addOption('blacklisted-any-score', 'B', InputOption::VALUE_NONE, 'Send notifications for blacklisted mails at any score (implies -b)')
		;
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		if (!$this->lock()) {
			$output->writeln('<comment>Already running in another process.</comment>');
			$this->fileLogger->warning("{$this->app_name} Already running in another process");
			return Command::FAILURE;
		}

		//$param = $input->getArgument('param');
		$send_mails = $this->flag($input, 'mail');
		$show_mails = $this->flag($input, 'show');
		$show_local_only = $this->flag($input, 'local');
		// blacklisted mail can score far above notification_score; -B lets it past that check
		$blacklisted_any_score = $this->flag($input, 'blacklisted-any-score');
		$send_blacklisted = $this->flag($input, 'blacklisted') || $blacklisted_any_score;

		$service = new MailLogService();

		// admin pass first: the user pass below returns early in several places
		$adminServer = $show_local_only ? Helper::serverAlias() : null;
		$adminFailed = $this->adminNotifications(
			$service, $output, $send_mails, $show_mails, $send_blacklisted, $blacklisted_any_score, $adminServer
		);

		// MailLog Collection
		$local = '';
		if ($show_local_only) {
			$server = Helper::serverAlias();
			$logs = $service->getUnnotified($output, $server);
			$local = " on server: {$server}";
		} else {
			$logs = $service->getUnnotified($output);
		}

		if (($count = count($logs)) < 1) {
			$output->writeln("<info>No entries found for notification{$local}</info>",
				OutputInterface::VERBOSITY_VERBOSE);
			$this->fileLogger->debug("{$this->app_name} No entries found for notification{$local}");
			$this->printRuntime($output);
			return $adminFailed > 0 ? Command::FAILURE : Command::SUCCESS;
		} else {
			$output->writeln("<info>{$count} entries found for notification{$local}</info>",
				OutputInterface::VERBOSITY_VERBOSE);
			$this->fileLogger->debug("{$this->app_name} {$count} entries found for notification{$local}");
		}

		// ids of mails that will never be notified
		$skippedIds = [];

		// identify empty mail_recipients. Just to track their id for debugging
		$removedLogs = $logs->filter(function ($log) {
			// if recipients are loaded, this catches true empties too
			$rcpt = trim($log->mail_recipients);
			return $rcpt === '' || $rcpt === 'unknown';
		});

		$skippedIds = array_merge($skippedIds, Row::intValues($removedLogs->pluck('id')->all(), 'id'));

		if (count($removedLogs) > 0) {
			// get the ids based on filter above
			$removedIds = Row::intValues($removedLogs->pluck('id')->all(), 'id');
			foreach ($removedIds as $id) {
				$output->writeln("<comment>Empty `mail_recipients` for id: {$id}</comment>, disabling notification{$local}",
					OutputInterface::VERBOSITY_VERBOSE);
				$this->fileLogger->debug("{$this->app_name} Empty `mail_recipients` for id: {$id}, disabling notification{$local}");
			}
		}
		// don't need these anymore
		unset($removedIds);
		unset($removedLogs);

		// filter out empty mail_recipients
		$logs = $logs->reject(function ($log) {
			$rcpt = trim($log->mail_recipients);
			return $rcpt === '' || $rcpt === 'unknown';
		});

		// identify blacklisted mails and remove them if send_blacklisted is not set
		// Just to track their id for debugging
		if (!$send_blacklisted) {
			$removedLogs = $logs->filter(function ($log) {
				return Helper::checkForBlacklist($log->symbols ?? []);
			});

			$skippedIds = array_merge($skippedIds, Row::intValues($removedLogs->pluck('id')->all(), 'id'));

			if (count($removedLogs) > 0) {
				// get the ids based on filter above
				$removedIds = Row::intValues($removedLogs->pluck('id')->all(), 'id');
				foreach ($removedIds as $id) {
					$output->writeln("<comment>Blacklisted mail with id: {$id}</comment>, disabling notification{$local}",
						OutputInterface::VERBOSITY_VERBOSE);
				}
			}
			// don't need these anymore
			unset($removedIds);
			unset($removedLogs);

			// filter out blacklisted mails
			$logs = $logs->reject(function ($log) {
				return Helper::checkForBlacklist($log->symbols ?? []);
			});
		}

		// mails whose antivirus symbol or virus name is in the virus skip map.
		// A read error stops the run: skips are final, a sent notification is not undone
		$virusPatterns = MapService::getVirusSkipPatterns();
		if ($virusPatterns === null) {
			$output->writeln("<error>Could not read the virus skip map{$local}</error>");
			$this->fileLogger->error("{$this->app_name} Could not read the virus skip map{$local}");
			$this->printRuntime($output);
			return Command::FAILURE;
		}

		if (!empty($virusPatterns)) {
			$matched = [];
			/**
			 * partition() always returns two collections: the matches, then the rest
			 * @var \Illuminate\Database\Eloquent\Collection<int, \App\Models\MailLog> $removedLogs
			 * @var \Illuminate\Database\Eloquent\Collection<int, \App\Models\MailLog> $logs
			 */
			[$removedLogs, $logs] = $logs->partition(function (MailLog $log) use ($virusPatterns, &$matched) {
				$pattern = Helper::virusSkipMatch($log->symbols ?? [], $virusPatterns);
				if ($pattern === null) {
					return false;
				}
				$matched[$log->id] = $pattern;
				return true;
			});

			$skippedIds = array_merge($skippedIds, Row::intValues($removedLogs->pluck('id')->all(), 'id'));

			foreach ($matched as $id => $pattern) {
				$output->writeln("<comment>Virus skip map entry '{$pattern}' matched id: {$id}</comment>, disabling notification{$local}",
					OutputInterface::VERBOSITY_VERBOSE);
				$this->fileLogger->debug("{$this->app_name} Virus skip map entry '{$pattern}' matched id: {$id}, disabling notification{$local}");
			}
			unset($removedLogs, $matched);
		}

		// Filter out logs for users with notifications disabled
		$userService = new UserService();
		$service->filterDisabledRecipients($logs, $userService);

		// Logs where everyone is disabled (or no recipients)
		$removedLogs = $logs->filter(function ($log) {
			$rcpt = trim($log->mail_recipients);
			return $rcpt === '' || $rcpt === 'unknown';
		});

		$skippedIds = array_merge($skippedIds, Row::intValues($removedLogs->pluck('id')->all(), 'id'));

		if ($removedLogs->isNotEmpty()) {
			foreach ($removedLogs as $log) {
				$disabledList = $log->disabled_rcpt_to ?? 'n/a';
				$output->writeln(
					"<comment>Notifications disabled for recipient: {$disabledList} (mail id: {$log->id})</comment>{$local}",
					OutputInterface::VERBOSITY_VERBOSE
				);
			}
		}

		$logs = $logs->reject(function ($log) {
			$rcpt = trim($log->mail_recipients);
			return $rcpt === '' || $rcpt === 'unknown';
		});

		unset($removedLogs);

		$notification_score = Config::getFloat('notification_score') ?? throw new RuntimeException('notification_score is not set in config');
		$overScore = fn (MailLog $log): bool => $log->score > $notification_score
			&& !($blacklisted_any_score && Helper::checkForBlacklist($log->symbols ?? []));

		// identify empty score > $notification_score
		$removedLogs = $logs->filter($overScore);

		$skippedIds = array_merge($skippedIds, Row::intValues($removedLogs->pluck('id')->all(), 'id'));

		if (count($removedLogs) > 0) {
			// get the ids based on filter above
			$removedIds = Row::intValues($removedLogs->pluck('id')->all(), 'id');
			foreach ($removedIds as $id) {
				$output->writeln("<comment>Score higher than {$notification_score} for id: {$id}</comment>, disabling notification{$local}",
					OutputInterface::VERBOSITY_VERBOSE);
				$this->fileLogger->debug("{$this->app_name} Score higher than {$notification_score} for id: {$id}, disabling notification{$local}");
			}
		}
		// don't need these anymore
		unset($removedIds);
		unset($removedLogs);

		// filter out mails with score > $notification_score
		$logs = $logs->reject($overScore);

		// skips are final, but only a sending run records them
		if ($send_mails && !empty($skippedIds)) {
			$skipped = $service->markNotificationsSkipped($skippedIds);
			$output->writeln("<info>{$skipped} entries marked as not to be notified{$local}</info>",
				OutputInterface::VERBOSITY_VERBOSE);
			$this->fileLogger->debug("{$this->app_name} {$skipped} entries marked as not to be notified{$local}");
		}
		unset($skippedIds);

		if (($count = count($logs)) < 1) {
			$output->writeln("<info>No entries remain for notification{$local}</info>",
				OutputInterface::VERBOSITY_VERBOSE);
			$this->fileLogger->debug("{$this->app_name} No entries remain for notification{$local}");
			$this->printRuntime($output);
			return $adminFailed > 0 ? Command::FAILURE : Command::SUCCESS;
		}

		$output->writeln("<info>{$count} entries remain with a valid recipient{$local}</info>",
			OutputInterface::VERBOSITY_VERBOSE);
		$this->fileLogger->info("{$this->app_name} {$count} entries remain with a valid recipient{$local}");

		// Ensure indexes are sequential after reject()
		$logs = $logs->values();

		if ($show_mails) {
			$output->writeln("<comment>Notifications pending{$local}:</comment>",
				OutputInterface::VERBOSITY_NORMAL);
			foreach ($logs as $log) {
				$output->writeln("QID: {$log->qid}, to: {$log->mail_recipients}",
					OutputInterface::VERBOSITY_NORMAL);
			}
		}

		if (!$send_mails) {
			$output->writeln("<info>Use -m to send notification mails{$local}</info>",
				OutputInterface::VERBOSITY_VERBOSE);
			$this->printRuntime($output);
			return $adminFailed > 0 ? Command::FAILURE : Command::SUCCESS;
		}

		// SEND NOTIFICATION MAILS
		$ar = [];
		foreach ($logs as $key => $log) {
			$ar[$key] = Helper::format_symbols(
				$log->symbols ?? [],
				$log->score,
				$log->has_virus
			);

			if ($ar[$key]['virus_found'] !== null) {
				$log->virus_name = $ar[$key]['virus_found'];
			}
		}

		//$logs_ar = $logs->toArray();

		// get detail link url
		$urlGenerator = $this->notificationUrlGenerator();
		// one for the run's mails: nothing of a mail stays in it
		$twig = ViewEnvironment::withoutRequest();

		$failed = 0;

		foreach ($logs as $log) {
			if (!MailerService::isConfigured()) {
				$output->writeln("<error>MAILER_DSN or MAILER_FROM is not set in .env{$local}</error>");
				$this->syslogLogger->error("MAILER_DSN or MAILER_FROM is not set in .env{$local}");
				return Command::FAILURE;
			}

			if (!$service->notifyHtmlMail($log, $urlGenerator, $twig)) {
				$failed++;
				// keep going: one bad recipient must not block every later mail
				$output->writeln("<error>Sending notification mail with QID: {$log->qid} to {$log->mail_recipients} failed{$local}</error>");
				$this->syslogLogger->error("Sending notification mail with QID: {$log->qid} to {$log->mail_recipients} failed{$local}");
			} else {
				$output->writeln("<info>Sent notification mail for QID: {$log->qid} to {$log->mail_recipients}{$local}</info>",
					OutputInterface::VERBOSITY_VERBOSE);
				$this->syslogLogger->info("Sent notification mail for QID: {$log->qid} to '{$log->mail_recipients}'{$local}");
			}
		}

		if ($failed > 0) {
			$output->writeln("<error>{$failed} notification mail(s) failed{$local}</error>");
			$this->syslogLogger->error("{$this->app_name} {$failed} notification mail(s) failed{$local}");
		}

		$this->printRuntime($output);

		if ($failed > 0 || $adminFailed > 0) {
			return Command::FAILURE;
		}
		return Command::SUCCESS;
	}


	// absolute links to the web UI for notification mails
	private function notificationUrlGenerator(): UrlGenerator {
		$routeConfig = Routes::load();

		$context = new RequestContext();
		$context->setHost(Helper::env_required('WEB_HOST_NOTIFICATIONS'));
		$context->setScheme(Helper::env_required('WEB_SCHEME'));
		$context->setBaseUrl(Helper::env_required('WEB_BASE'));

		return new UrlGenerator($routeConfig['routes'], $context);
	}

	/*
	 Admin notifications, independent of user settings: every pending mail
	 at or below notification_score that is not blacklisted (unless -b);
	 with -B blacklisted mail is sent at any score.
	 Returns the number of failed mails.
	*/
	private function adminNotifications(
		MailLogService $service,
		OutputInterface $output,
		bool $send_mails,
		bool $show_mails,
		bool $send_blacklisted,
		bool $blacklisted_any_score,
		?string $server
	): int {
		$admins = Helper::adminNotificationRcpt();

		if (empty($admins) || !App::migrationStatus()->adminNotifiedCompleted()) {
			return 0;
		}

		$local = $server !== null ? " on server: {$server}" : '';

		$logs = $service->getAdminUnnotified($server);

		if ($logs->isEmpty()) {
			$output->writeln("<info>No entries found for admin notification{$local}</info>",
				OutputInterface::VERBOSITY_VERBOSE);
			return 0;
		}

		$notification_score = Config::getFloat('notification_score') ?? throw new RuntimeException('notification_score is not set in config');

		$virusPatterns = MapService::getVirusSkipPatterns();
		if ($virusPatterns === null) {
			$output->writeln("<error>Could not read the virus skip map, no admin notifications sent{$local}</error>");
			$this->fileLogger->error("{$this->app_name} Could not read the virus skip map, no admin notifications sent{$local}");
			return 1;
		}

		/**
		 * partition() always returns two collections: the matches, then the rest
		 * @var \Illuminate\Database\Eloquent\Collection<int, \App\Models\MailLog> $skipped
		 * @var \Illuminate\Database\Eloquent\Collection<int, \App\Models\MailLog> $logs
		 */
		[$skipped, $logs] = $logs->partition(fn (MailLog $log) =>
			(!$send_blacklisted && Helper::checkForBlacklist($log->symbols ?? []))
			|| ($log->score > $notification_score
				&& !($blacklisted_any_score && Helper::checkForBlacklist($log->symbols ?? [])))
			|| (!empty($virusPatterns) && Helper::virusSkipMatch($log->symbols ?? [], $virusPatterns) !== null)
		);

		// skips are final, but only a sending run records them
		if ($send_mails && $skipped->isNotEmpty()) {
			$marked = $service->markNotificationsSkipped(Row::intValues($skipped->pluck('id')->all(), 'id'), 'admin_notified');
			$output->writeln("<info>{$marked} entries marked as not to be admin notified{$local}</info>",
				OutputInterface::VERBOSITY_VERBOSE);
			$this->fileLogger->info("{$this->app_name} {$marked} entries marked as not to be admin notified{$local}");
		}

		if ($logs->isEmpty()) {
			$output->writeln("<info>No entries remain for admin notification{$local}</info>",
				OutputInterface::VERBOSITY_VERBOSE);
			return 0;
		}

		if ($show_mails) {
			$output->writeln("<comment>Admin notifications pending{$local}:</comment>",
				OutputInterface::VERBOSITY_NORMAL);
			foreach ($logs as $log) {
				$output->writeln("QID: {$log->qid}, to: " . implode(', ', $admins),
					OutputInterface::VERBOSITY_NORMAL);
			}
		}

		if (!$send_mails) {
			return 0;
		}

		if (!MailerService::isConfigured()) {
			$output->writeln("<error>MAILER_DSN or MAILER_FROM is not set in .env{$local}</error>");
			$this->syslogLogger->error("MAILER_DSN or MAILER_FROM is not set in .env{$local}");
			return count($logs);
		}

		$urlGenerator = $this->notificationUrlGenerator();
		// one for the admins' mails: nothing of a mail stays in it
		$twig = ViewEnvironment::withoutRequest();
		$failed = 0;

		foreach ($logs as $log) {
			$ar = Helper::format_symbols($log->symbols ?? [], $log->score, $log->has_virus);
			if ($ar['virus_found'] !== null) {
				$log->virus_name = $ar['virus_found'];
			}

			if ($service->notifyAdminHtmlMail($log, $urlGenerator, $admins, $twig)) {
				$output->writeln("<info>Sent admin notification for QID: {$log->qid}{$local}</info>",
					OutputInterface::VERBOSITY_VERBOSE);
				$this->syslogLogger->info("Sent admin notification for QID: {$log->qid} to '" . implode(', ', $admins) . "'{$local}");
			} else {
				$failed++;
				$output->writeln("<error>Sending admin notification for QID: {$log->qid} failed{$local}</error>");
				$this->syslogLogger->error("Sending admin notification for QID: {$log->qid} failed{$local}");
			}
		}

		return $failed;
	}

}
