<?php
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 Generates qa/taint-stubs.phpstub: Psalm taint annotations for vendor
 classes. The list below is the security decision (which methods return
 attacker data, which arguments are executed as SQL, sent as HTML or
 written to the log);
 signatures and docblocks are copied from the installed vendor code.

 Run through qa/taint-stubs.sh (composer taint-stubs), which also runs
 after composer update; CI checks it with composer taint-stubs-check.
 It exits non-zero if a listed method or parameter no longer exists.
*/

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

const SOURCE = '@psalm-taint-source input';

// a log line: no secret goes into it, a user's (a password, a token) or the system's (.env)
const LOG_SINK = [
	'@psalm-taint-sink user_secret $message', '@psalm-taint-sink system_secret $message',
	'@psalm-taint-sink user_secret $context', '@psalm-taint-sink system_secret $context',
];

// class => [method => annotation, or a list of them]; a sink names its dangerous parameter
const TAINTS = [
	// request input
	'Symfony\Component\HttpFoundation\ParameterBag' => [
		'all' => SOURCE, 'get' => SOURCE, 'getString' => SOURCE,
	],
	'Symfony\Component\HttpFoundation\InputBag' => [
		'get' => SOURCE, 'getString' => SOURCE,
	],
	'Symfony\Component\HttpFoundation\HeaderBag' => [
		'all' => SOURCE, 'get' => SOURCE,
	],
	// request line, raw body and Host
	'Symfony\Component\HttpFoundation\Request' => [
		'getContent' => SOURCE, 'getRequestUri' => SOURCE, 'getPathInfo' => SOURCE,
		'getUri' => SOURCE, 'getQueryString' => SOURCE,
		'getHost' => SOURCE, 'getSchemeAndHttpHost' => SOURCE,
	],
	// session values are stored request data (e.g. login_redirect)
	'Symfony\Component\HttpFoundation\Session\SessionInterface' => [
		'get' => SOURCE,
	],
	'Symfony\Component\HttpFoundation\Session\Session' => [
		'get' => SOURCE,
	],
	'Symfony\Component\Form\FormInterface' => [
		'getData' => SOURCE,
	],
	// mail content is attacker-controlled
	'PhpMimeMailParser\Parser' => [
		'getMessageBody' => SOURCE, 'getHeader' => SOURCE, 'getRawHeader' => SOURCE,
		'getHeaders' => SOURCE, 'getHeadersRaw' => SOURCE, 'getAddresses' => SOURCE,
	],
	// attachment metadata; the content itself is served as a download by design
	'PhpMimeMailParser\Attachment' => [
		'getFilename' => SOURCE, 'getContentType' => SOURCE, 'getContentDisposition' => SOURCE,
		'getContentID' => SOURCE, 'getHeaders' => SOURCE,
	],
	// raw SQL strings (bindings are safe and not marked)
	'Illuminate\Database\Query\Builder' => [
		'selectRaw'   => '@psalm-taint-sink sql $expression',
		'fromRaw'     => '@psalm-taint-sink sql $expression',
		'whereRaw'    => '@psalm-taint-sink sql $sql',
		'orWhereRaw'  => '@psalm-taint-sink sql $sql',
		'groupByRaw'  => '@psalm-taint-sink sql $sql',
		'havingRaw'   => '@psalm-taint-sink sql $sql',
		'orHavingRaw' => '@psalm-taint-sink sql $sql',
		'orderByRaw'  => '@psalm-taint-sink sql $sql',
		'raw'         => '@psalm-taint-sink sql $value',
	],
	'Illuminate\Database\Connection' => [
		'select'                    => '@psalm-taint-sink sql $query',
		'selectOne'                 => '@psalm-taint-sink sql $query',
		'scalar'                    => '@psalm-taint-sink sql $query',
		'selectFromWriteConnection' => '@psalm-taint-sink sql $query',
		'cursor'                    => '@psalm-taint-sink sql $query',
		'insert'                    => '@psalm-taint-sink sql $query',
		'update'                    => '@psalm-taint-sink sql $query',
		'delete'                    => '@psalm-taint-sink sql $query',
		'statement'                 => '@psalm-taint-sink sql $query',
		'affectingStatement'        => '@psalm-taint-sink sql $query',
		'unprepared'                => '@psalm-taint-sink sql $query',
		'raw'                       => '@psalm-taint-sink sql $value',
	],
	// response body
	'Symfony\Component\HttpFoundation\Response' => [
		'__construct' => '@psalm-taint-sink html $content',
		'setContent'  => '@psalm-taint-sink html $content',
	],
	// redirect target (open redirect)
	'Symfony\Component\HttpFoundation\RedirectResponse' => [
		'__construct'  => '@psalm-taint-sink header $url',
		'setTargetUrl' => '@psalm-taint-sink header $url',
	],
	// Twig's url_encode filter: rawurlencode() of a string, http_build_query() of an array; what both remove
	'Twig\Extension\CoreExtension' => [
		'urlencode' => [
			'@psalm-taint-escape html', '@psalm-taint-escape has_quotes', '@psalm-taint-escape url_component',
			'@psalm-taint-escape header', '@psalm-taint-escape html_attribute', '@psalm-taint-escape url_scheme',
		],
	],
	// the loggers (LoggerFactory gives them out as this interface)
	'Psr\Log\LoggerInterface' => [
		'emergency' => LOG_SINK, 'alert' => LOG_SINK, 'critical' => LOG_SINK, 'error' => LOG_SINK,
		'warning' => LOG_SINK, 'notice' => LOG_SINK, 'info' => LOG_SINK, 'debug' => LOG_SINK,
		'log' => LOG_SINK,
	],
];

// Methods reached only through __call/__callStatic, which Psalm can't follow
const MAGIC = [
	'Illuminate\Database\Capsule\Manager' => [
		// DB::raw() -> Connection::raw()
		"\t\t/** @psalm-taint-sink sql \$value */\n\t\tpublic static function raw(\$value) {}",
	],
];

function fail(string $msg): never {
	fwrite(STDERR, "gen-taint-stubs: $msg\n");
	exit(1);
}

function defaultValue(ReflectionParameter $p): string {
	// null when the default is not a constant
	$c = $p->getDefaultValueConstantName();
	if ($c !== null) {
		return str_contains($c, '\\') || str_contains($c, '::') ? '\\' . ltrim($c, '\\') : $c;
	}
	/** @var mixed $v */
	$v = $p->getDefaultValue();
	return match (true) {
		$v === null  => 'null',
		$v === []    => '[]',
		is_bool($v)  => $v ? 'true' : 'false',
		default      => var_export($v, true),
	};
}

function typeString(?ReflectionType $t): string {
	if ($t === null) {
		return '';
	}
	// qualify class names; builtins and self/static stay as they are
	return preg_replace_callback('/[A-Za-z_\\\\][A-Za-z0-9_\\\\]*/', static function (array $m): string {
		$builtin = ['int', 'float', 'string', 'bool', 'array', 'callable', 'iterable', 'object',
			'mixed', 'void', 'null', 'never', 'false', 'true', 'self', 'static', 'parent'];
		return in_array(strtolower($m[0]), $builtin, true) ? $m[0] : '\\' . ltrim($m[0], '\\');
	}, (string) $t) ?? (string) $t;
}

function signature(ReflectionMethod $m): string {
	$params = [];
	foreach ($m->getParameters() as $p) {
		$s = typeString($p->getType());
		$s .= ($s !== '' ? ' ' : '') . ($p->isPassedByReference() ? '&' : '') . ($p->isVariadic() ? '...' : '') . '$' . $p->getName();
		if ($p->isDefaultValueAvailable()) {
			$s .= ' = ' . defaultValue($p);
		}
		$params[] = $s;
	}
	$ret = typeString($m->getReturnType());
	return 'public ' . ($m->isStatic() ? 'static ' : '') . 'function ' . $m->getName()
		. '(' . implode(', ', $params) . ')' . ($ret !== '' ? ": $ret" : '');
}

/**
 * original docblock with the taint annotations added before its closing line
 * @param non-empty-list<string> $annotations
 */
function docblock(ReflectionMethod $m, array $annotations): string {
	$added = implode("\n", array_map(static fn (string $annotation): string => "\t\t * $annotation", $annotations));
	$doc = $m->getDocComment();
	if ($doc === false) {
		return count($annotations) === 1 ? "\t\t/** $annotations[0] */" : "\t\t/**\n$added\n\t\t */";
	}
	$lines = array_map('trim', explode("\n", $doc));
	if (count($lines) === 1) {
		return "\t\t/** " . trim(substr($doc, 3, -2)) . "\n$added\n\t\t */";
	}
	array_pop($lines);
	$out = [];
	foreach ($lines as $i => $l) {
		$out[] = "\t\t" . ($i === 0 ? $l : ' ' . $l);
	}
	$out[] = $added;
	$out[] = "\t\t */";
	return implode("\n", $out);
}

/** @param ReflectionClass<object> $c */
function classHeader(ReflectionClass $c): string {
	$name = $c->getShortName();
	$ifaces = array_map(static fn (string $i): string => '\\' . $i, $c->getInterfaceNames());
	if ($c->isInterface()) {
		return "interface $name" . ($ifaces ? ' extends ' . implode(', ', $ifaces) : '');
	}
	$parent = $c->getParentClass();
	return ($c->isFinal() ? 'final ' : '') . ($c->isAbstract() ? 'abstract ' : '') . "class $name"
		. ($parent ? ' extends \\' . $parent->getName() : '')
		. ($ifaces ? ' implements ' . implode(', ', $ifaces) : '');
}

// `use` imports of the file declaring $c, so copied docblocks resolve
/**
 * @param ReflectionClass<object> $c
 * @return list<string>
 */
function imports(ReflectionClass $c): array {
	$src = (string) file_get_contents((string) $c->getFileName());
	$head = (preg_split('/^\s*(?:final\s+|abstract\s+)?(?:class|interface|trait)\s/m', $src, 2) ?: throw new \RuntimeException('preg_split() failed on ' . $c->getFileName()))[0];
	preg_match_all('/^use\s+([^;(]+);/m', $head, $m);
	return array_map('trim', $m[1]);
}

function indentDoc(string|false $doc, string $indent): string {
	if ($doc === false) {
		return '';
	}
	$lines = array_map('trim', explode("\n", $doc));
	$out = [];
	foreach ($lines as $i => $l) {
		$out[] = $indent . ($i === 0 ? $l : ' ' . $l);
	}
	return implode("\n", $out) . "\n";
}

$byNamespace = [];
$uses = [];

// typed copies: the literal constants would let the checkers resolve the
// per-class lookups below at analysis time and call them dead or missing
/** @var array<string, array<string, string|non-empty-list<string>>> $taints */
$taints = TAINTS;
/** @var array<string, list<string>> $magic */
$magic = MAGIC;

foreach ($taints as $class => $methods) {
	if (!class_exists($class) && !interface_exists($class)) {
		fail("class $class not found");
	}
	$rc = new ReflectionClass($class);
	foreach (imports($rc) as $u) {
		$uses[$rc->getNamespaceName()][$u] = true;
	}
	$body = [];
	foreach ($methods as $method => $annotation) {
		if (!$rc->hasMethod($method)) {
			fail("$class::$method() not found");
		}
		$rm = $rc->getMethod($method);
		if ($rm->getDeclaringClass()->getName() !== $class) {
			fail("$class::$method() is inherited from " . $rm->getDeclaringClass()->getName() . '; list it there');
		}
		$annotations = is_string($annotation) ? [$annotation] : $annotation;
		$names = array_map(static fn (ReflectionParameter $p): string => $p->getName(), $rm->getParameters());
		foreach ($annotations as $one) {
			if (preg_match('/^@psalm-taint-sink \w+ \$(\w+)$/D', $one, $m) && !in_array($m[1], $names, true)) {
				fail("$class::$method() has no parameter \$$m[1]");
			}
		}
		$body[] = docblock($rm, $annotations) . "\n\t\t" . signature($rm) . ($rc->isInterface() ? ';' : ' {}');
	}
	foreach ($magic[$class] ?? [] as $extra) {
		$body[] = $extra;
	}
	$byNamespace[$rc->getNamespaceName()][] = indentDoc($rc->getDocComment(), "\t") . "\t" . classHeader($rc) . " {\n" . implode("\n\n", $body) . "\n\t}";
}

foreach ($magic as $class => $extras) {
	if (isset($taints[$class])) {
		continue;
	}
	if (!class_exists($class)) {
		fail("class $class not found");
	}
	$rc = new ReflectionClass($class);
	$byNamespace[$rc->getNamespaceName()][] = "\t" . classHeader($rc) . " {\n" . implode("\n\n", $extras) . "\n\t}";
}

echo <<<'HEADER'
<?php
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis
 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/
// Generated by qa/gen-taint-stubs.php -- do not edit; edit the list there.

HEADER;
foreach ($byNamespace as $ns => $classes) {
	$use = '';
	foreach (array_keys($uses[$ns] ?? []) as $u) {
		$use .= "\tuse $u;\n";
	}
	echo "\nnamespace $ns {\n" . ($use !== '' ? "$use\n" : '') . implode("\n\n", $classes) . "\n}\n";
}
