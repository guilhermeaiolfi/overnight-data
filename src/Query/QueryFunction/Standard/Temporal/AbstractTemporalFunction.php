<?php

declare(strict_types=1);

namespace ON\Data\Query\QueryFunction\Standard\Temporal;

use ON\Data\Query\QueryFunction\CompiledExpression;
use ON\Data\Query\QueryFunction\FunctionArgumentException;
use ON\Data\Query\QueryFunction\FunctionArguments;
use ON\Data\Query\QueryFunction\FunctionCompilationContextInterface;
use ON\Data\Query\QueryFunction\QueryFunctionInterface;
use ON\Data\Query\QueryFunction\UnsupportedQueryFunctionException;

/**
 * @internal
 */
abstract class AbstractTemporalFunction implements QueryFunctionInterface
{
	final public function compile(
		FunctionCompilationContextInterface $context,
		FunctionArguments $arguments,
	): CompiledExpression {
		if ($arguments->count() !== 1) {
			throw FunctionArgumentException::arity(static::class, 1, $arguments->count());
		}

		throw UnsupportedQueryFunctionException::forPlatform(static::class, $context->platform()->family());
	}

	abstract public function part(): TemporalPart;
}
