<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2025 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Api;

use App\Core\App;

use App\Services\MailLogService;
use App\Services\MailerService;
use App\Twig\ViewEnvironment;
use App\Utils\Helper;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

use InvalidArgumentException;

final class ReleaseMailApi extends RqwatchApi
{
	protected string $logPrefix = 'ReleaseMailApi';

	#[\Override]
	protected function getAllowedIps(): array {
		return array_values(array_filter(
			array_map('trim', explode(',', Helper::env_string('MAIL_API_ACL') ?? ''))
		));
	}

	#[\Override]
	protected function getAuthCredentials(): array {
		return [Helper::env_string('MAIL_API_USER'), Helper::env_string('MAIL_API_PASS')];
	}

	#[\Override]
	public function handle(): void {
		$post = $this->request->request->all();
		// remote_user may be empty: a web user without an e-mail
		$fields = $this->requireSingleValues($post, ['remote_user', 'id']);

		if (!array_key_exists('remote_user', $fields)) {
			$err_msg = "{$this->clientIp} requested ReleaseMailApi without a calling user email";
			$response_msg = "Missing Required info";
			$this->dropLogResponse(
				Response::HTTP_BAD_REQUEST, $response_msg,
				$err_msg, 'critical');
		}
		$remote_user = $fields['remote_user'];

		if (!array_key_exists('id', $fields)) {
			$err_msg = "{$remote_user} via {$this->clientIp} requested mail release without a mail id";
			$response_msg = "Missing Required info";
			$this->dropLogResponse(
				Response::HTTP_BAD_REQUEST, $response_msg,
				$err_msg, 'critical');
		}
		// digits only: intval() would read "5abc" as 5
		$id_param = $fields['id'];
		$id = ctype_digit($id_param) ? (int) $id_param : 0;

		if ($id <= 0) {
			$err_msg = "{$remote_user} via {$this->clientIp} requested mail release with invalid mail id '{$id_param}'";
			$response_msg = "Missing Required info";
			$this->dropLogResponse(
				Response::HTTP_BAD_REQUEST, $response_msg,
				$err_msg, 'critical');
		}

		if (!array_key_exists('email', $post)) {
			$err_msg = "{$remote_user} via {$this->clientIp} requested mail release of mail with id {$id} without a destination email";
			$response_msg = "Missing Required info";
			$this->dropLogResponse(
				Response::HTTP_BAD_REQUEST, $response_msg,
				$err_msg, 'critical');
		}

		$release_to = $post['email'];

		if (!is_array($release_to) || empty($release_to)) {
			$err_msg = "{$remote_user} via {$this->clientIp} requested mail release of mail with id {$id} with a non-array destination email";
			$response_msg = "Missing Required info";
			$this->dropLogResponse(
				Response::HTTP_BAD_REQUEST, $response_msg,
				$err_msg, 'critical');
		}

		// the addresses as validated
		$recipients = [];
		foreach ($release_to as $email) {
			if (!is_string($email) || filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false) {
				$err_msg = "{$remote_user} via {$this->clientIp} requested mail release of mail with id {$id} with an invalid destination email";
				$response_msg = "Invalid destination email";
				$this->dropLogResponse(
					Response::HTTP_BAD_REQUEST, $response_msg,
					$err_msg, 'critical');
			}
			$recipients[] = trim($email);
		}

		$service = new MailLogService();

		try {
			// findMailLog throws InvalidArgumentException when no mail found
			$maillog  = $service->findMailLog($id);
		} catch (InvalidArgumentException $e) {
			$err_msg = "{$remote_user} via {$this->clientIp} requested release of mail with id {$id} which does not exist";
			$response_msg = "Message not found";
			// not 404: the caller could not tell it from a missing API path
			$this->dropLogResponse(
				Response::HTTP_UNPROCESSABLE_ENTITY, $response_msg,
				$err_msg, 'warning');
		}

		if (!MailerService::isConfigured()) {
			$err_msg = "Message {$maillog->qid} release refused via API by {$this->clientIp}: MAILER_DSN or MAILER_FROM is not set in .env";
			$response_msg = "Mail release not configured";
			$this->dropLogResponse(
				Response::HTTP_SERVICE_UNAVAILABLE, $response_msg,
				$err_msg, 'error');
		}

		$result = $service->releaseHtmlMail($recipients, $maillog, ViewEnvironment::withoutRequest());

		if ($result->complete()) {
			$runtime = $this->getRuntime();
			$msg = "Message {$maillog->qid} released to '" .
				implode(', ', $recipients) .
				"' via {$this->logPrefix} from '{$remote_user}' by '{$this->clientIp}' | {$runtime}";

			$this->fileLogger->info($msg);
			$this->syslogLogger->info($msg);

			$response = new Response();
			$response->setContent('Message Released');
			$response->setCharset('UTF-8');
			$response->setStatusCode(Response::HTTP_OK);
			$response->prepare($this->request);
			$this->respond($response);
		}

		// only some of the addresses got it: the caller is told which
		if ($result->partial()) {
			$runtime = $this->getRuntime();
			$msg = "Message {$maillog->qid} released to '" . implode(', ', $result->sent) .
				"' but not to '" . implode(', ', $result->failed) .
				"' via {$this->logPrefix} from '{$remote_user}' by '{$this->clientIp}' | {$runtime}";

			$this->fileLogger->warning($msg);
			$this->syslogLogger->warning($msg);

			$this->respond(new JsonResponse(['sent' => $result->sent, 'failed' => $result->failed], Response::HTTP_MULTI_STATUS));
		}

		// we're here only if send mail failed
		$runtime = $this->getRuntime();
		$err_msg = "Message {$maillog->qid} failed to be released via API by {$this->clientIp} | {$runtime}";
		$response_msg = "Message Release Failed";
			$this->dropLogResponse(
				Response::HTTP_INTERNAL_SERVER_ERROR, $response_msg,
				$err_msg, 'error');
	}
}
