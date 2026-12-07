<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tools\PHPStan;

use n5s\WpObservability\ServerTiming\ServerTimingEmitter;
use n5s\WpObservability\Spool\CronScheduler;
use n5s\WpObservability\Spool\FlushCommand;
use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Instanceof_;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Global_;
use PHPStan\Analyser\Scope;
use PHPStan\File\FileHelper;
use PHPStan\Node\FunctionCallableNode;
use PHPStan\Node\StaticMethodCallableNode;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Outside the adapter (the Collector and Hook namespaces, ServerTimingEmitter and the spool's two triggers,
 * CronScheduler and FlushCommand), forbids every
 * function or class declared in the WordPress stubs or in the WP-CLI packages, plus `global` statements
 * and $GLOBALS (WordPress globals cannot be attributed to a declaring file, so globals are banned
 * outright there). An allowlist: a new namespace knows no WordPress until it is added here.
 * WordPress constants are not declared by the stubs, so they cannot be detected this way; an
 * accepted gap.
 *
 * @implements Rule<Node>
 */
final readonly class DisallowedWordPressSymbolsRule implements Rule
{
    private const array ADAPTER_NAMESPACES = ['n5s\WpObservability\Collector', 'n5s\WpObservability\Hook'];

    private const array ADAPTER_CLASSES = [ServerTimingEmitter::class, CronScheduler::class, FlushCommand::class];

    /** Declaring-file fragments of the symbols only the adapter may use, with the family named in the messages. */
    private const array FAMILIES = [
        '/php-stubs/wordpress-stubs/' => 'WordPress',
        // Every package under vendor/wp-cli/ (WP-CLI, php-cli-tools, Mustache, Spyc), anchored on vendor/ so that
        // tests/fixtures/wp-cli/ never matches. No WP-CLI stubs: PHPStan resolves these symbols to their own files.
        '/vendor/wp-cli/' => 'WP-CLI',
    ];

    public function __construct(
        private ReflectionProvider $reflectionProvider,
        private FileHelper $fileHelper,
    ) {
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($this->isAdapter($scope)) {
            return [];
        }

        // PHPStan replaces first-class callables (get_option(...), WP_Post::get_instance(...)) with
        // its own nodes, so the FuncCall / StaticCall never reaches the rule.
        // @phpstan-ignore phpstanApi.instanceofAssumption, phpstanApi.instanceofAssumption (both nodes are @api; this rule takes every Node, so it cannot select them through getNodeType())
        if ($node instanceof FunctionCallableNode || $node instanceof StaticMethodCallableNode) {
            $node = $node->getOriginalNode();
        }

        if ($node instanceof Global_) {
            return [$this->error('A global statement is only allowed in the adapter.', 'global')];
        }
        if ($node instanceof Variable && $node->name === 'GLOBALS') {
            return [$this->error('$GLOBALS is only allowed in the adapter.', 'globals')];
        }
        if ($node instanceof FuncCall && $node->name instanceof Name) {
            return $this->functionErrors($node->name, $scope);
        }
        $class = match (true) {
            $node instanceof New_, $node instanceof StaticCall, $node instanceof StaticPropertyFetch, $node instanceof ClassConstFetch, $node instanceof Instanceof_ => $node->class,
            default => null,
        };

        return $class instanceof Name ? $this->classErrors($scope->resolveName($class)) : [];
    }

    private function isAdapter(Scope $scope): bool
    {
        $namespace = $scope->getNamespace();
        if ($namespace === null || \in_array($scope->getClassReflection()?->getName(), self::ADAPTER_CLASSES, true)) {
            return true;
        }
        foreach (self::ADAPTER_NAMESPACES as $adapter) {
            if ($namespace === $adapter || \str_starts_with($namespace, $adapter . '\\')) {
                return true;
            }
        }

        return false;
    }

    /** @return list<IdentifierRuleError> */
    private function functionErrors(Name $name, Scope $scope): array
    {
        if (!$this->reflectionProvider->hasFunction($name, $scope)) {
            return [];
        }
        $function = $this->reflectionProvider->getFunction($name, $scope);
        $family = $this->family($function->getFileName());

        return $family === null ? [] : [$this->error(\sprintf('%s function %s() is only allowed in the adapter.', $family, $function->getName()), 'function')];
    }

    /** @return list<IdentifierRuleError> */
    private function classErrors(string $name): array
    {
        if (!$this->reflectionProvider->hasClass($name)) {
            return [];
        }
        $family = $this->family($this->reflectionProvider->getClass($name)->getFileName());

        return $family === null ? [] : [$this->error(\sprintf('%s class %s is only allowed in the adapter.', $family, $name), 'class')];
    }

    /** "WordPress" or "WP-CLI" when the symbol is declared in one of their files, else null. */
    private function family(?string $file): ?string
    {
        if ($file === null) {
            return null;
        }
        // Composer's runtime autoloader names a class file vendor/composer/../wp-cli/…: resolved to vendor/wp-cli/….
        $file = $this->fileHelper->normalizePath($file, '/');
        foreach (self::FAMILIES as $fragment => $family) {
            if (\str_contains($file, $fragment)) {
                return $family;
            }
        }

        return null;
    }

    private function error(string $message, string $kind): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)->identifier('wpObservability.wordpressSymbol.' . $kind)->build();
    }
}
