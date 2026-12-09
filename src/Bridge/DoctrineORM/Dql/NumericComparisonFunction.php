<?php

declare(strict_types=1);

/**
 * Derafu: Query - Expressive Path-Based Query Builder for PHP.
 *
 * Copyright (c) 2025 Esteban De La Fuente Rubio / Derafu <https://www.derafu.dev>
 * Licensed under the MIT License.
 * See LICENSE file for more details.
 */

namespace Derafu\Query\Bridge\DoctrineORM\Dql;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * Compares a numeric operand as a number, without converting it to a PHP float.
 *
 * The operand is bound as text, so its original decimal representation reaches
 * the database intact. SQLite expressions have no column affinity, so the text
 * must be explicitly converted to NUMERIC; PostgreSQL also needs the cast to
 * accept decimal thresholds when the aggregate returns an integer. Other
 * platforms compare the operand as it is. SQLite's own numeric precision limits
 * still apply.
 *
 * @internal
 */
final class NumericComparisonFunction extends FunctionNode
{
    private Node|string $operand;

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->operand = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    public function getSql(SqlWalker $sqlWalker): string
    {
        $operand = $sqlWalker->walkArithmeticPrimary($this->operand);
        $platform = $sqlWalker->getConnection()->getDatabasePlatform();

        return $platform instanceof SQLitePlatform || $platform instanceof PostgreSQLPlatform
            ? 'CAST(' . $operand . ' AS NUMERIC)'
            : $operand;
    }
}
