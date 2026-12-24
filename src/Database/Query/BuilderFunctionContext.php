<?php

declare(strict_types=1);

namespace ON\Data\Database\Query;

use Closure;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\QueryFunction\CompiledExpression;
use ON\Data\Query\QueryFunction\FunctionCompilationContextInterface;
use ON\Database\Database;
use ON\Database\DatabasePlatformInterface;
use ON\Database\Query\Expression\ValueExpressionInterface as DatabaseExpression;
use ON\Database\Sql\SqlExpressionCompiler;

/** Keeps application-defined QueryFunction implementations independent of the builder. */
final readonly class BuilderFunctionContext implements FunctionCompilationContextInterface
{
	/** @param Closure(ValueExpressionInterface): DatabaseExpression $translate */
	public function __construct(private Database $database, private Closure $translate)
	{
	}

	public function platform(): DatabasePlatformInterface
	{
		return $this->database->connection();
	}

	public function compile(ValueExpressionInterface $expression): CompiledExpression
	{
		$compiler = new SqlExpressionCompiler($this->database->dialect());
		$fragment = $compiler->compileExpression(($this->translate)($expression));

		return $this->sql($fragment->sql(), $fragment->parameters());
	}

	public function sql(string $sql, array $parameters = []): CompiledExpression
	{
		return new CompiledExpression($sql, array_values($parameters));
	}

	public function quoteIdentifier(string $identifier): string
	{
		return $this->database->dialect()->quoteQualified(...explode('.', $identifier));
	}
}
