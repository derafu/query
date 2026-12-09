<?php

declare(strict_types=1);

/**
 * Derafu: Query - Expressive Path-Based Query Builder for PHP.
 *
 * Copyright (c) 2026 Esteban De La Fuente Rubio / Derafu <https://www.derafu.dev>
 * Licensed under the MIT License.
 * See LICENSE file for more details.
 */

namespace Derafu\TestsQuery\Integration\Bridge\DoctrineORM;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use Derafu\Query\Bridge\ApiPlatform\SortFilter;
use Derafu\TestsQuery\Integration\Bridge\DoctrineORM\Entity\Customer;
use Derafu\Translation\Exception\Logic\TranslatableInvalidArgumentException;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\QueryBuilder as DoctrineORMQueryBuilder;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The sort of a collection by several fields, on a real database (SQLite) with
 * the customers of the billing fixtures: the fields apply in the order the
 * request gives them, and what is not declared or not a direction is ignored.
 */
#[CoversClass(SortFilter::class)]
final class SortFilterTest extends TestCase
{
    private EntityManager $em;

    protected function setUp(): void
    {
        $config = ORMSetup::createConfig(false, null, new ArrayCachePool());
        $config->setMetadataDriverImpl(new AttributeDriver([__DIR__ . '/Entity']));
        $config->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $this->em = new EntityManager($connection, $config);
        $pdo = $connection->getNativeConnection();
        $this->assertInstanceOf(PDO::class, $pdo);
        foreach (['billing_schema.sql', 'billing_data.sql'] as $fixture) {
            $sql = file_get_contents(__DIR__ . '/../../../../fixtures/integration/' . $fixture);
            $this->assertIsString($sql);
            $pdo->exec($sql);
        }
    }

    /**
     * @return iterable<string, array{array<mixed>, list<int>}>
     */
    public static function sorts(): iterable
    {
        // The customers: 1 John Smith (person), 2 Acme Corp (company), 3 Jane Doe
        // (person), 4 Tech Solutions LLC (company), 5 Bob Wilson (person).
        yield 'the type decides and the name breaks the ties' => [['type' => 'asc', 'name' => 'desc'], [4, 2, 1, 3, 5]];
        yield 'the name decides' => [['name' => 'desc', 'type' => 'asc'], [4, 1, 3, 5, 2]];
        yield 'any case of the direction' => [['id' => 'DESC'], [5, 4, 3, 2, 1]];
        yield 'an undeclared field is ignored' => [['tax_id' => 'asc', 'id' => 'desc'], [5, 4, 3, 2, 1]];
        yield 'a direction that is not one is ignored' => [['name' => 'sideways', 'id' => 'desc'], [5, 4, 3, 2, 1]];
        yield 'a field that is not a name is ignored' => [[0 => 'asc', 'id' => 'desc'], [5, 4, 3, 2, 1]];
        yield 'a direction that is not text is ignored' => [['name' => ['desc'], 'id' => 'desc'], [5, 4, 3, 2, 1]];
    }

    /**
     * @param array<mixed> $sort
     * @param list<int> $ids
     */
    #[DataProvider('sorts')]
    public function testTheFieldsApplyInTheOrderOfTheRequest(array $sort, array $ids): void
    {
        $qb = $this->sorted($sort);

        $this->assertSame($ids, array_column($qb->getQuery()->getScalarResult(), 'id'));
    }

    public function testWithoutAMapNothingIsSorted(): void
    {
        foreach (['desc', null] as $value) {
            $qb = $this->builder();
            $parameter = (new QueryParameter(key: 'order', properties: ['id']))->setValue($value);
            (new SortFilter())->apply($qb, new QueryNameGenerator(), Customer::class, context: ['parameter' => $parameter]);

            $this->assertSame([], $qb->getDQLPart('orderBy'));
        }

        $qb = $this->builder();
        (new SortFilter())->apply($qb, new QueryNameGenerator(), Customer::class);
        $this->assertSame([], $qb->getDQLPart('orderBy'), 'Without a parameter.');
    }

    public function testADeclaredFieldThatIsNotAFieldOfTheResourceIsAConfigurationError(): void
    {
        $this->expectException(TranslatableInvalidArgumentException::class);
        $this->expectExceptionMessage('The sort field invoices is not a field of ' . Customer::class . '.');

        $this->sorted(['invoices' => 'asc'], ['invoices']);
    }

    public function testAParameterThatIsNotOneOfApiPlatformIsAnError(): void
    {
        $this->expectException(TranslatableInvalidArgumentException::class);

        (new SortFilter())->apply($this->builder(), new QueryNameGenerator(), Customer::class, context: ['parameter' => new stdClass()]);
    }

    public function testAResourceThatIsNotAClassIsAnError(): void
    {
        $this->expectException(TranslatableInvalidArgumentException::class);

        $parameter = (new QueryParameter(key: 'order', properties: ['id']))->setValue(['id' => 'asc']);
        (new SortFilter())->apply($this->builder(), new QueryNameGenerator(), 'NotAClass', context: ['parameter' => $parameter]);
    }

    public function testTheDocumentationHasOneParameterForEachDeclaredField(): void
    {
        $parameters = (new SortFilter())->getOpenApiParameters(new QueryParameter(key: 'sort', properties: ['name', 'type']));

        $this->assertSame(
            [['sort[name]', 'query', ['type' => 'string', 'enum' => ['asc', 'desc']]], ['sort[type]', 'query', ['type' => 'string', 'enum' => ['asc', 'desc']]]],
            array_map(static fn (OpenApiParameter $p): array => [$p->getName(), $p->getIn(), $p->getSchema()], $parameters),
        );
        $this->assertSame([], (new SortFilter())->getDescription(Customer::class));
    }

    public function testADeclaredFieldThatIsNotTextCannotBeDocumented(): void
    {
        $this->expectException(TranslatableInvalidArgumentException::class);

        (new SortFilter())->getOpenApiParameters((new QueryParameter(key: 'order'))->withProperties(['name', 7]));
    }

    /**
     * @param array<mixed> $sort
     * @param list<mixed> $declared
     */
    private function sorted(array $sort, array $declared = ['id', 'name', 'type']): DoctrineORMQueryBuilder
    {
        $qb = $this->builder();
        $parameter = (new QueryParameter(key: 'order'))->withProperties($declared)->setValue($sort);
        (new SortFilter())->apply($qb, new QueryNameGenerator(), Customer::class, context: ['parameter' => $parameter]);

        return $qb;
    }

    private function builder(): DoctrineORMQueryBuilder
    {
        return $this->em->createQueryBuilder()->select('c.id')->from(Customer::class, 'c');
    }
}
