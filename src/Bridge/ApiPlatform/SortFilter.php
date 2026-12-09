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
use ApiPlatform\Metadata\OpenApiParameterFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use Derafu\Translation\Exception\Logic\TranslatableInvalidArgumentException as InvalidArgumentException;
use Derafu\Value\ValueType;
use Doctrine\ORM\QueryBuilder;
use SortDirection;

/**
 * API Platform filter that sorts a collection by several fields in the order
 * the request gives them.
 *
 * One QueryParameter takes the whole sort: its `properties` are the fields that
 * can be sorted, and its value is a map of field => direction (`asc` or `desc`,
 * in any case). The fields are applied in the order of that map, so the first
 * one decides and the next ones break the ties. API Platform's own SortFilter
 * applies the fields in the order they are declared instead.
 *
 * Fields that are not declared and directions that are not `asc` or `desc` are
 * ignored, as API Platform's filters do. A declared field that is not a field of
 * the resource is a configuration error.
 *
 * Example:
 *   #[QueryParameter(key: 'order', filter: new SortFilter(), properties: ['fecha', 'folio', 'total'])]
 *
 *   GET /api/documents?order[total]=desc&order[fecha]=asc
 */
final class SortFilter implements FilterInterface, OpenApiParameterFilterInterface
{
    /**
     * {@inheritDoc}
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

        $sort = $parameter->getValue();
        if (!is_array($sort)) {
            return;
        }

        if (!class_exists($resourceClass)) {
            throw ValueType::mismatch('resourceClass', 'class-string', $resourceClass);
        }

        $allowed = $parameter->getProperties() ?? [];
        $metadata = $queryBuilder->getEntityManager()->getClassMetadata($resourceClass);
        $alias = $queryBuilder->getRootAliases()[0];

        foreach ($sort as $field => $direction) {
            if (!is_string($field) || !in_array($field, $allowed, true) || !is_string($direction)) {
                continue;
            }
            $direction = match (strtolower($direction)) {
                'asc' => SortDirection::Ascending,
                'desc' => SortDirection::Descending,
                default => null,
            };
            if ($direction === null) {
                continue;
            }
            if (!$metadata->hasField($field)) {
                throw new InvalidArgumentException([
                    'The sort field {field} is not a field of {resource}.',
                    'field' => $field,
                    'resource' => $resourceClass,
                ]);
            }

            $queryBuilder->addOrderBy($alias . '.' . $field, $direction);
        }
    }

    /**
     * {@inheritDoc}
     *
     * One `key[field]` query parameter for each declared field.
     */
    public function getOpenApiParameters(Parameter $parameter): array
    {
        $key = $parameter->getKey() ?? 'order';
        $parameters = [];
        foreach ($parameter->getProperties() ?? [] as $field) {
            if (!is_string($field)) {
                throw ValueType::mismatch('properties', 'string', $field);
            }
            $parameters[] = new OpenApiParameter(
                name: $key . '[' . $field . ']',
                in: 'query',
                schema: ['type' => 'string', 'enum' => ['asc', 'desc']],
            );
        }

        return $parameters;
    }

    /**
     * {@inheritDoc}
     *
     * Documentation is given by getOpenApiParameters().
     */
    public function getDescription(string $resourceClass): array
    {
        return [];
    }
}
