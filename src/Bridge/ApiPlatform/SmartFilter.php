<?php

declare(strict_types=1);

/**
 * Derafu: Query - Expressive Path-Based Query Builder for PHP.
 *
 * Copyright (c) 2025 Esteban De La Fuente Rubio / Derafu <https://www.derafu.dev>
 * Licensed under the MIT License.
 * See LICENSE file for more details.
 */

namespace Derafu\Query\Bridge\ApiPlatform;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use Derafu\Query\Bridge\Contract\QueryBuilderConditionApplierInterface;
use Derafu\Query\Bridge\Exception\UnsupportedOperatorException;
use Derafu\Query\Filter\Condition;
use Derafu\Query\Filter\Contract\CompositeExpressionParserInterface;
use Derafu\Query\Filter\Contract\FilterParserInterface;
use Derafu\Query\Filter\Contract\PathParserInterface;
use Derafu\Value\ValueType;
use Doctrine\ORM\QueryBuilder;
use Throwable;

/**
 * API Platform filter that accepts Derafu Query expressions as parameter values.
 *
 * A QueryParameter for a resource property supplies the path. Its value
 * contains an operator and a literal operand for a single condition.
 * The special property __derafu_smart_filter accepts a full expression.
 *
 * Example:
 *   #[QueryParameter(key: 'total', property: 'total', filter: SmartFilter::class)]
 *   #[QueryParameter(key: 'status', property: 'status', filter: SmartFilter::class)]
 *
 *   GET /api/products?price=>1000&status=in:paid,issued
 *
 * @link https://api-platform.com/docs/guides/create-a-custom-doctrine-filter/
 */
final class SmartFilter implements FilterInterface
{
    /**
     * @param QueryBuilderConditionApplierInterface $applier An applier compatible
     * with Doctrine ORM query builders.
     */
    public function __construct(
        private readonly CompositeExpressionParserInterface $compositeParser,
        private readonly QueryBuilderConditionApplierInterface $applier,
        private readonly PathParserInterface $pathParser,
        private readonly FilterParserInterface $filterParser,
        private readonly string $smartFilterProperty = '__derafu_smart_filter',
    ) {
    }

    /**
     * {@inheritDoc}
     *
     * Applies a literal condition for a declared property or a full expression
     * for the configured generic filter property.
     *
     * Invalid expressions and DQL-incompatible operators are skipped silently
     * so that one bad filter does not crash the entire collection endpoint.
     */
    public function apply(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = []
    ): void {
        $parameter = $context['parameter'] ?? null;
        if ($parameter === null) {
            return;
        }
        if (!$parameter instanceof Parameter) {
            throw ValueType::mismatch('parameter', Parameter::class, $parameter);
        }
        $property = $parameter->getProperty();
        $value = $parameter->getValue();

        if (
            !is_string($property)
            || $property === ''
            || !is_string($value)
            || $value === ''
        ) {
            return;
        }

        try {
            $condition = $property === $this->smartFilterProperty
                ? $this->compositeParser->parse($value)
                : new Condition(
                    $this->pathParser->parse(ltrim($property)),
                    $this->filterParser->parse(rtrim($value)),
                    literal: true
                );
            $this->applier->apply($queryBuilder, $condition);
        } catch (UnsupportedOperatorException) {
            // Operators requiring SQL functions (date:, b&, ilike:, …) are
            // not expressible in DQL — skip silently.
        } catch (Throwable) {
            // Malformed expressions are skipped silently.
        }
    }

    /**
     * {@inheritDoc}
     *
     * Documentation is handled by the QueryParameter attribute itself.
     */
    public function getDescription(string $resourceClass): array
    {
        return [];
    }
}
