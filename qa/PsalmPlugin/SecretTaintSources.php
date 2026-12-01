<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

/*
 Taint sources for secrets, which must not reach a log line (the sinks:
 LOG_SINK in qa/gen-taint-stubs.php) or PHP's own output functions.

 Psalm has two taint kinds for them, neither part of "input":
 - system_secret: a setting of .env read under a name that says secret
   (Helper::env_string('DB_PASS')), and a config value read under one
 - user_secret: what code reads under a name that says credential: a
   variable ($password), a property ($user->password), an array key
   ($data['password']), a getter's key ($request->headers->get('Authorization'),
   Helper::server_string('PHP_AUTH_PW'))

 The names are those of the Opengrep rule rqwatch-log-secret
 (qa/opengrep.yml). That rule finds a name in the log call itself; here the
 value is followed from where it is read, through every function and
 method of rqwatch, to a log call anywhere.

 A source is each read of such an expression: the taint is put on the
 expression's type once Psalm has analysed it.

 Two more things are done here, on the way:
 - a session read gives no secret. Psalm keeps the session as one store
   with a place per key, but a read whose key it does not know
   (SessionManager::getString($session, $key)) gets every place: one secret
   put into the session (a token's hash) would make every value read from
   it a secret (the user's name). A secret read back is one by its key,
   as any getter's.
 - a logger's method named at run time ($logger->$level($message), as
   RqwatchApi::dropLogResponse() calls it) is a sink too: Psalm cannot
   find the stub's sinks for it.
*/

namespace Qa\PsalmPlugin;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class SecretTaintSources implements AfterExpressionAnalysisInterface
{
	// a name that says credential: as in rqwatch-log-secret
	private const string CREDENTIAL = '/^(\w*(?i:passw(or)?d(_hash)?|secrets?|token(_hash)?|dsn|api_?key|credentials?|authorization|session_?id)|(\w*_)?(?i:pass|pw)|\w*[a-z0-9]Pass)$/D';

	// a key of .env that holds a secret: as SecretRedactor reads them
	private const string ENV_SECRET = '/PASS|SECRET|DSN/i';

	private const int SECRETS = TaintKind::USER_SECRET | TaintKind::SYSTEM_SECRET;

	// App\Utils\Helper's readers of .env, and of $_SERVER
	private const array ENV_READERS = ['env_string', 'env_required'];
	private const array SERVER_READERS = ['server_string'];

	#[\Override]
	public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool {
		$codebase = $event->getCodebase();
		if ($codebase->taint_flow_graph === null) {
			return null;
		}

		$expr = $event->getExpr();
		$types = $event->getStatementsSource()->getNodeTypeProvider();
		$type = $types->getType($expr);
		if ($type === null) {
			return null;
		}
		$location = new CodeLocation($event->getStatementsSource(), $expr);

		$statements = $event->getStatementsSource();

		if ($expr instanceof MethodCall) {
			$receiver = $types->getType($expr->var);

			// a logger's method named at run time ($logger->$level(...)): the stub's sinks are not found for it
			if (!$expr->name instanceof Identifier && self::isA($codebase, $receiver, LoggerInterface::class)) {
				foreach ($expr->args as $arg) {
					$given = $arg instanceof Arg ? $types->getType($arg->value) : null;
					if ($given === null || $given->parent_nodes === []) {
						continue;
					}
					$sink = $codebase->addTaintSink('log call', new CodeLocation($statements, $arg), self::SECRETS);
					if ($sink === null) {
						continue;
					}
					foreach ($given->parent_nodes as $parent) {
						$codebase->addTaintPath($statements, $parent, $sink);
					}
				}
			}

			// what a session read gives is no secret, unless its key says so below
			if ($type->parent_nodes !== [] && $expr->name instanceof Identifier && strtolower($expr->name->name) === 'get'
				&& self::isA($codebase, $receiver, SessionInterface::class)
			) {
				$read = DataFlowNode::getForAssignment('session value', $location);
				foreach ($type->parent_nodes as $parent) {
					$codebase->addTaintPath($statements, $parent, $read, 'session-read', 0, self::SECRETS);
				}
				$type = $type->setParentNodes([$read->id => $read]);
				$types->setType($expr, $type);
			}
		}

		$source = self::source($expr);
		// a value known as the code is read (the names in a list of keys) is no secret
		if ($source === null || self::knownValue($type)) {
			return null;
		}

		$types->setType($expr, $codebase->addTaintSource($type, $source[1], $location, $source[0]));
		return null;
	}

	/** @param class-string $interface */
	private static function isA(Codebase $codebase, ?Union $type, string $interface): bool {
		foreach ($type?->getAtomicTypes() ?? [] as $atomic) {
			if ($atomic instanceof TNamedObject && $codebase->classOrInterfaceExists($atomic->value)
				&& (strtolower($atomic->value) === strtolower($interface)
					|| $codebase->classImplements($atomic->value, $interface)
					|| $codebase->interfaceExtends($atomic->value, $interface))
			) {
				return true;
			}
		}
		return false;
	}

	/** @return array{int, string}|null the taint kind and the source's name, null for an expression that is none */
	private static function source(Expr $expr): ?array {
		if ($expr instanceof Variable) {
			return is_string($expr->name) && $expr->name !== 'this' && self::credential($expr->name)
				? [TaintKind::USER_SECRET, 'secret $' . $expr->name] : null;
		}

		if ($expr instanceof PropertyFetch || $expr instanceof NullsafePropertyFetch) {
			return $expr->name instanceof Identifier && self::credential($expr->name->name)
				? [TaintKind::USER_SECRET, 'secret ->' . $expr->name->name] : null;
		}

		if ($expr instanceof ArrayDimFetch) {
			return $expr->dim instanceof String_ && self::credential($expr->dim->value)
				? [TaintKind::USER_SECRET, "secret ['{$expr->dim->value}']"] : null;
		}

		if ($expr instanceof MethodCall || $expr instanceof NullsafeMethodCall) {
			$key = self::firstArgument($expr->args);
			return $expr->name instanceof Identifier && str_starts_with(strtolower($expr->name->name), 'get')
				&& $key !== null && self::credential($key)
				? [TaintKind::USER_SECRET, "secret {$expr->name->name}('{$key}')"] : null;
		}

		if ($expr instanceof StaticCall && $expr->class instanceof Name && $expr->name instanceof Identifier) {
			$class = strtolower($expr->class->toString());
			$method = strtolower($expr->name->name);
			$key = self::firstArgument($expr->args);
			if ($key === null) {
				return null;
			}
			$helper = $class === 'helper' || $class === 'app\utils\helper';
			if ($helper && in_array($method, self::ENV_READERS, true) && preg_match(self::ENV_SECRET, $key) === 1) {
				return [TaintKind::SYSTEM_SECRET, ".env {$key}"];
			}
			if ($helper && in_array($method, self::SERVER_READERS, true) && self::credential($key)) {
				return [TaintKind::USER_SECRET, "secret \$_SERVER['{$key}']"];
			}
			if (($class === 'config' || $class === 'app\configuration\config') && str_starts_with($method, 'get') && self::credential($key)) {
				return [TaintKind::SYSTEM_SECRET, "config {$key}"];
			}
		}

		return null;
	}

	// whether every value of $type is in the code itself, or is not text: literals, numbers, booleans, null, arrays of them
	private static function knownValue(Union $type): bool {
		foreach ($type->getAtomicTypes() as $atomic) {
			if ($atomic instanceof TLiteralString || $atomic instanceof TInt || $atomic instanceof TFloat
				|| $atomic instanceof TBool || $atomic instanceof TNull
			) {
				continue;
			}
			if ($atomic instanceof TKeyedArray) {
				foreach ($atomic->properties as $property) {
					if (!self::knownValue($property)) {
						return false;
					}
				}
				if ($atomic->fallback_params !== null && !self::knownValue($atomic->fallback_params[1])) {
					return false;
				}
				continue;
			}
			if ($atomic instanceof TArray && self::knownValue($atomic->type_params[1])) {
				continue;
			}
			return false;
		}
		return true;
	}

	private static function credential(string $name): bool {
		return preg_match(self::CREDENTIAL, $name) === 1;
	}

	/**
	 * @param array<array-key, Node> $args
	 * @return ?string the first argument when it is a string literal
	 */
	private static function firstArgument(array $args): ?string {
		$first = $args[0] ?? null;
		return $first instanceof Arg && $first->value instanceof String_ ? $first->value->value : null;
	}
}
