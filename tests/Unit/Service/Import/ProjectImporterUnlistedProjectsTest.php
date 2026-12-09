<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Import;

use App\Dto\Import\ImportReport;
use App\Entity\Block;
use App\Entity\Framework;
use App\Entity\Project;
use App\Entity\Promotion;
use App\Service\Import\CodeNormalizer;
use App\Service\Import\ProjectImporter;
use App\Service\Import\RelationSyncService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

final class ProjectImporterUnlistedProjectsTest extends TestCase
{
    public function testProjectsMissingFromStructureAreDeleted(): void
    {
        [$promotion, $block, $kept, $merged] = $this->promotionWithTwoProjects();

        $removed = [];
        $importer = new ProjectImporter($this->entityManager($kept, $removed), new RelationSyncService(), new CodeNormalizer());
        $report = new ImportReport();

        // structure.json liste le projet avec le suffixe PRJ, normalisé en PR.
        $structure = ['projects' => [['code' => 'RNCP39608-BC04-PRJ04', 'blockCode' => 'BC04', 'title' => 'Novaria Signal Program']]];
        $files = ['RNCP39608-BC04-PR04' => ['meta' => ['title' => 'Novaria Signal Program']]];

        $result = $importer->import($structure, $files, $promotion, ['BC04' => $block], [], [], [], $report);

        self::assertSame(['RNCP39608-BC04-PR04'], array_keys($result));
        self::assertSame([$merged], $removed);
        self::assertSame([$kept], array_values($promotion->getProjects()->toArray()));
        self::assertSame(['created' => 0, 'updated' => 1, 'deleted' => 1], $report->all()['projects']);
    }

    public function testNothingIsDeletedWhenStructureHasNoProjectList(): void
    {
        [$promotion, $block, $kept] = $this->promotionWithTwoProjects();

        $removed = [];
        $importer = new ProjectImporter($this->entityManager($kept, $removed), new RelationSyncService(), new CodeNormalizer());
        $report = new ImportReport();

        $importer->import([], [], $promotion, ['BC04' => $block], [], [], [], $report);

        self::assertSame([], $removed);
        self::assertCount(2, $promotion->getProjects());
        self::assertSame([], $report->all());
    }

    /**
     * @return array{Promotion, Block, Project, Project}
     */
    private function promotionWithTwoProjects(): array
    {
        $promotion = (new Promotion())->setFramework((new Framework())->setCode('RNCP39608'));
        $block = (new Block())->setCode('BC04');
        $kept = (new Project())->setCode('RNCP39608-BC04-PR04')->setBlock($block);
        $merged = (new Project())->setCode('RNCP39608-BC04-PR05')->setBlock($block);
        $promotion->addProject($kept);
        $promotion->addProject($merged);

        return [$promotion, $block, $kept, $merged];
    }

    /**
     * @param list<object> $removed
     */
    private function entityManager(Project $existing, array &$removed): EntityManagerInterface
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturnCallback(
            static fn(array $criteria): ?Project => $criteria['code'] === $existing->getCode() ? $existing : null
        );

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);
        $entityManager->method('remove')->willReturnCallback(static function (object $entity) use (&$removed): void {
            if ($entity instanceof Project) {
                $removed[] = $entity;
            }
        });

        return $entityManager;
    }
}
