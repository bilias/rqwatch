<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 Taint self-test probes (qa/taint-selftest.sh). Never loaded or run: only
 analysed, with qa/taint-selftest/psalm.xml. Each probe line ends with
 "// expect <IssueType>" (must be reported) or "// expect clean" (must not);
 the script fails on a missing or an extra taint issue. A template probe is
 reported on its render line here, not in the .twig file; but a sink that is
 a place in the template's markup (an href) is reported in the .twig file,
 on a line ending with "{# expect <IssueType> #}".
 Add a probe with every new source, flow rule, filter or escape.
*/

use App\Core\Routing\RouteName;
use App\Core\Routing\UrlBuilder;
use App\Models\MailLog;
use App\Models\User;
use App\Utils\Helper;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

function taintSelfTest(MailLog $log, Environment $twig, UrlGeneratorInterface $router): void {
	// MailTaintSources: property nodes, column reads, whole-model reads, collection flow
	echo $log->subject; // expect TaintedHtml
	echo $log->recipients->pluck('recipient_email')->all()[0]; // expect TaintedHtml
	echo $log->toArray()['subject'] ?? ''; // expect TaintedHtml
	echo MailLog::query()->value('subject'); // expect TaintedHtml
	echo MailLog::query()->value('qid'); // expect clean
	echo $log->recipients->count(); // expect clean

	// .env: Helper::env_string() reads the operator's settings; $_ENV itself is a source (Psalm 7.19)
	echo Helper::env_string('PROBE') ?? ''; // expect clean
	$env = $_ENV['PROBE'] ?? '';
	if (is_string($env)) {
		echo $env; // expect TaintedHtml
	}

	// redirects: a route's path with input only in its encoded query string; a raw target
	$to = $_GET['to'] ?? '';
	if (is_string($to)) {
		new RedirectResponse(UrlBuilder::withQuery($router, RouteName::HOMEPAGE, ['q' => $to])); // expect clean
		new RedirectResponse($to); // expect TaintedRedirect
	}

	// Twig: attribute to property node, autoescape, request input, is_safe filters' escapes
	new Response($twig->render('raw_subject.twig', ['log' => $log])); // expect TaintedHtml
	new Response($twig->render('escaped_subject.twig', ['log' => $log])); // expect clean
	new Response($twig->render('raw_input.twig', ['x' => $_GET['x']])); // expect TaintedHtml
	// control: reported only if the analyzer has RqwatchExtension (a template with an
	// unknown filter or function is skipped, which would leave the escape probes below
	// trivially clean); truncate() returns text, so the taint goes through (nf() returns
	// a number, which Psalm 7.19 lets carry no html taint)
	new Response($twig->render('extension_loaded.twig', ['x' => $_GET['x']])); // expect TaintedHtml
	new Response($twig->render('linkify.twig', ['x' => $_GET['x']])); // expect clean
	// control for linkify's url_scheme escape: an href escaped for HTML only
	$href = $_GET['x'] ?? '';
	if (is_string($href)) {
		echo '<a href="' . htmlspecialchars($href, ENT_QUOTES) . '">x</a>'; // expect TaintedUrlScheme
	}
	// Twig's url_encode filter (CoreExtension::urlencode in the stubs) at the start of an
	// href; its control, the same href without the filter, is reported in href_input.twig
	new Response($twig->render('url_encode.twig', ['x' => $_GET['x']])); // expect clean
	new Response($twig->render('href_input.twig', ['x' => $_GET['x']])); // expect clean
	new Response($twig->render('js_json.twig', ['x' => $_GET['x']])); // expect clean
	new Response($twig->render('mark_homoglyphs.twig', ['x' => $_GET['x']])); // expect clean
}

/** @param array<string, string> $data */
function secretSelfTest(LoggerInterface $logger, Request $request, SessionInterface $session, string $password, string $username, string $level, array $data, User $user): void {
	// SecretTaintSources, and the loggers as sinks (LOG_SINK): a name that says credential
	$logger->info("login of {$username}"); // expect clean
	$logger->info("login with {$password}"); // expect TaintedUserSecret
	$logger->error('x', ['p' => $data['password']]); // expect TaintedUserSecret
	$logger->error('x ' . $data['username']); // expect clean
	$logger->warning('x ' . (string) $user->password); // expect TaintedUserSecret
	$logger->warning('x ' . $user->username); // expect clean
	$logger->debug('x ' . ($request->headers->get('Authorization') ?? '')); // expect TaintedUserSecret
	$logger->debug('x ' . ($request->headers->get('User-Agent') ?? '')); // expect clean
	$logger->log('info', 'x ' . (Helper::server_string('PHP_AUTH_PW') ?? '')); // expect TaintedUserSecret
	$logger->notice('x ' . (Helper::server_string('REMOTE_ADDR') ?? '')); // expect clean

	// .env: a setting named as a secret is one; any other stays clean
	$logger->critical('x ' . (Helper::env_string('DB_PASS') ?? '')); // expect TaintedSystemSecret
	$logger->alert('x ' . Helper::env_required('REDIS_DSN')); // expect TaintedSystemSecret
	$logger->emergency('x ' . (Helper::env_string('DB_USER') ?? '')); // expect clean

	// followed where no name says it: a neutral variable, a function of the probes
	$neutral = trim($password);
	$logger->info($neutral); // expect TaintedUserSecret
	$logger->info(secretSelfTestPassThrough($password)); // expect TaintedUserSecret
	$logger->info(secretSelfTestMarked($password)); // expect TaintedUserSecret
	$logger->info('length ' . strlen($password)); // expect clean

	// a logger's method named at run time (RqwatchApi::dropLogResponse())
	$logger->$level("x {$password}"); // expect TaintedUserSecret
	$logger->$level("x {$username}"); // expect clean

	// the session: a secret stored in it does not make every value read from it one
	$session->set('held', $data['token_hash']);
	$logger->info('x ' . (is_string($held = $session->get($username)) ? $held : '')); // expect clean
	$logger->info('x ' . (is_string($held = $session->get('openidc_id_token')) ? $held : '')); // expect TaintedUserSecret
}

// a parameter given a secret is printed by a stack trace, unless it is marked
function secretSelfTestPassThrough(string $value): string { // expect TaintedStackTrace
	return "[{$value}]";
}

function secretSelfTestMarked(#[\SensitiveParameter] string $value): string { // expect clean
	return "[{$value}]";
}
