<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Import;

use App\Dto\Import\ImportReport;
use App\Entity\Framework;
use App\Service\Import\EnumResolver;
use App\Service\Import\FrameworkContextImporter;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

final class FrameworkContextImporterLevelTest extends TestCase
{
    public function testNewFrameworkGetsDefaultLevel(): void
    {
        $context = $this->importer(null)->import($this->structure(), new ImportReport());

        self::assertSame(6, $context->framework->getLevel());
    }

    public function testExistingLevelIsKeptWhenMetaHasNoLevel(): void
    {
        $existing = (new Framework())->setCode('RNCP39781')->setLevel(7);

        $context = $this->importer($existing)->import($this->structure(), new ImportReport());

        self::assertSame($existing, $context->framework);
        self::assertSame(7, $context->framework->getLevel());
    }

    public function testMetaLevelWins(): void
    {
        $existing = (new Framework())->setCode('RNCP39781')->setLevel(6);

        $context = $this->importer($existing)->import($this->structure(['level' => 7]), new ImportReport());

        self::assertSame(7, $context->framework->getLevel());
    }

    public function testInvalidMetaLevelIsIgnored(): void
    {
        $context = $this->importer(null)->import($this->structure(['level' => 'bac+5']), new ImportReport());

        self::assertSame(6, $context->framework->getLevel());
    }

    /**
     * @param array<string, mixed> $extraMeta
     * @return array<string, mixed>
     */
    private function structure(array $extraMeta = []): array
    {
        return ['meta' => [
            'rncpCode' => '39781',
            'programCode' => 'ERIS',
            'programTitle' => 'Expert Réseaux Infrastructures et Sécurité',
            'academicYear' => '2026-2027',
        ] + $extraMeta];
    }

    private function importer(?Framework $existing): FrameworkContextImporter
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturnCallback(
            static fn(array $criteria): ?object => isset($criteria['code']) ? $existing : null
        );

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);

        return new FrameworkContextImporter($entityManager, new EnumResolver());
    }
}
