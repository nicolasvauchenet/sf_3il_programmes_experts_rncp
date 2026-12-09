<?php

namespace App\Service\Import;

use App\Dto\Import\ImportReport;
use App\Entity\Block;
use App\Entity\Chapter;
use App\Entity\Evaluation;
use App\Entity\Module;
use App\Entity\Project;
use App\Entity\Promotion;
use App\Entity\Skill;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ProjectImporter
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RelationSyncService    $relationSyncService,
        private CodeNormalizer         $codeNormalizer,
        private DetailSkillCodesResolver $detailSkillCodesResolver = new DetailSkillCodesResolver(),
    )
    {
    }

    /**
     * @param array<string, mixed> $structure
     * @param array<string, array<string, mixed>> $projectFiles
     * @param array<string, Block> $blocks
     * @param array<string, Module> $modules
     * @param array<string, Skill> $skills
     * @param array<string, Evaluation> $evaluations
     * @return array<string, Project>
     */
    public function import(
        array        $structure,
        array        $projectFiles,
        Promotion    $promotion,
        array        $blocks,
        array        $modules,
        array        $skills,
        array        $evaluations,
        ImportReport $report,
    ): array
    {
        $result = [];
        $frameworkCode = (string)($promotion->getFramework()?->getCode() ?? '');
        $listedCodes = [];

        foreach (($structure['projects'] ?? []) as $index => $row) {
            if (!is_array($row)) {
                continue;
            }

            $code = $this->codeNormalizer->normalize((string)($row['code'] ?? ''));
            if ($code !== '') {
                $listedCodes[$code] = true;
            }
            $blockCode = $this->codeNormalizer->normalizeBlockCode((string)($row['blockCode'] ?? $row['blocCode'] ?? ''));

            if ($code === '' || $blockCode === '' || !isset($blocks[$blockCode])) {
                continue;
            }

            /** @var Project|null $project */
            $project = $this->entityManager->getRepository(Project::class)->findOneBy([
                'promotion' => $promotion,
                'code' => $code,
            ]);

            $detail = $projectFiles[$code] ?? null;

            if ($detail === null) {
                if ($project instanceof Project) {
                    $this->removeProject($project);
                    $report->markDeleted('projects');
                }

                continue;
            }

            $isNew = !$project instanceof Project;

            if ($isNew) {
                $project = new Project();
                $project->setPromotion($promotion);
                $project->setCode($code);
                $this->entityManager->persist($project);
                $report->markCreated('projects');
            } else {
                $report->markUpdated('projects');
            }

            $project->setBlock($blocks[$blockCode]);
            $project->setTitle(trim((string)($row['title'] ?? $detail['meta']['title'] ?? $code)));
            $project->setDescription($this->extractNestedString($detail, ['description']));
            $project->setDurationDays($this->toNullableInt($detail['meta']['durationDays'] ?? null));
            $project->setDurationHours($this->toNullableInt($detail['meta']['durationHours'] ?? null));
            $project->setObjectives($this->extractNestedString($detail, ['objectives', 'description']));
            $project->setPrerequisites($this->extractNestedString($detail, ['prerequisites', 'description']));
            $project->setPosition($index + 1);

            $this->syncModules($project, (array)($row['modules'] ?? []), $modules);
            $this->syncSkills($project, $this->detailSkillCodesResolver->resolve($detail, $row), $skills, $frameworkCode, $blockCode);
            $this->syncEvaluations($project, (array)($row['evaluations'] ?? []), $evaluations);
            $this->syncChapters($project, $detail);

            $result[$code] = $project;
        }

        if (is_array($structure['projects'] ?? null)) {
            $this->removeUnlistedProjects($promotion, $listedCodes, $report);
        }

        return $result;
    }

    /**
     * Supprime les projets de la promotion qui ne figurent plus dans structure.json,
     * par exemple après la fusion de plusieurs projets en un seul.
     *
     * @param array<string, true> $listedCodes
     */
    private function removeUnlistedProjects(Promotion $promotion, array $listedCodes, ImportReport $report): void
    {
        foreach ($promotion->getProjects()->toArray() as $project) {
            if (isset($listedCodes[(string)$project->getCode()])) {
                continue;
            }

            $promotion->getProjects()->removeElement($project);
            $this->removeProject($project);
            $report->markDeleted('projects');
        }
    }

    private function removeProject(Project $project): void
    {
        foreach ($project->getChapters()->toArray() as $chapter) {
            $project->removeChapter($chapter);
            $this->entityManager->remove($chapter);
        }

        foreach ($project->getModules()->toArray() as $module) {
            $project->removeModule($module);
        }

        foreach ($project->getSkills()->toArray() as $skill) {
            $project->removeSkill($skill);
        }

        foreach ($project->getEvaluations()->toArray() as $evaluation) {
            $project->removeEvaluation($evaluation);
        }

        $this->entityManager->remove($project);
    }

    /**
     * @param array<int, string> $moduleCodes
     * @param array<string, Module> $moduleIndex
     */
    private function syncModules(Project $project, array $moduleCodes, array $moduleIndex): void
    {
        $targets = [];

        foreach ($moduleCodes as $moduleCode) {
            $moduleCode = $this->codeNormalizer->normalize((string)$moduleCode);

            if (isset($moduleIndex[$moduleCode])) {
                $targets[] = $moduleIndex[$moduleCode];
            }
        }

        $this->relationSyncService->sync(
            currentCollection: $project->getModules(),
            targetEntities: $targets,
            add: static fn(Module $module): Project => $project->addModule($module),
            remove: static fn(Module $module): Project => $project->removeModule($module),
        );
    }

    /**
     * @param array<int, string> $skillCodes
     * @param array<string, Skill> $skillIndex
     */
    private function syncSkills(
        Project $project,
        array   $skillCodes,
        array   $skillIndex,
        string  $frameworkCode,
        string  $blockCode,
    ): void
    {
        $targets = [];

        foreach ($skillCodes as $skillCode) {
            $normalizedSkillCode = $this->codeNormalizer->normalizeSkillCode(
                $frameworkCode,
                $blockCode,
                (string)$skillCode,
            );

            if ($normalizedSkillCode !== '' && isset($skillIndex[$normalizedSkillCode])) {
                $targets[] = $skillIndex[$normalizedSkillCode];
            }
        }

        $this->relationSyncService->sync(
            currentCollection: $project->getSkills(),
            targetEntities: $targets,
            add: static fn(Skill $skill): Project => $project->addSkill($skill),
            remove: static fn(Skill $skill): Project => $project->removeSkill($skill),
        );
    }

    /**
     * @param array<int, string> $evaluationCodes
     * @param array<string, Evaluation> $evaluationIndex
     */
    private function syncEvaluations(Project $project, array $evaluationCodes, array $evaluationIndex): void
    {
        $targets = [];

        foreach ($evaluationCodes as $evaluationCode) {
            $evaluationCode = $this->codeNormalizer->normalize((string)$evaluationCode);

            if (isset($evaluationIndex[$evaluationCode])) {
                $targets[] = $evaluationIndex[$evaluationCode];
            }
        }

        $this->relationSyncService->sync(
            currentCollection: $project->getEvaluations(),
            targetEntities: $targets,
            add: static fn(Evaluation $evaluation): Project => $project->addEvaluation($evaluation),
            remove: static fn(Evaluation $evaluation): Project => $project->removeEvaluation($evaluation),
        );
    }

    /**
     * @param array<string, mixed>|null $detail
     */
    private function syncChapters(Project $project, ?array $detail): void
    {
        $chapters = $detail['outline']['chapters'] ?? [];
        if (!is_array($chapters)) {
            $chapters = [];
        }

        foreach ($project->getChapters()->toArray() as $chapter) {
            $project->removeChapter($chapter);
            $this->entityManager->remove($chapter);
        }

        foreach ($chapters as $index => $row) {
            if (!is_array($row)) {
                continue;
            }

            $title = trim((string)($row['title'] ?? ''));
            if ($title === '') {
                continue;
            }

            $chapter = new Chapter();
            $chapter->setProject($project);
            $chapter->setModule(null);
            $chapter->setTitle($title);
            $chapter->setItems($this->normalizeStringArray($row['items'] ?? []));
            $chapter->setPosition($index + 1);

            $project->addChapter($chapter);
            $this->entityManager->persist($chapter);
        }
    }

    /**
     * @param array<string, mixed>|null $detail
     * @param array<int, string> $path
     */
    private function extractNestedString(?array $detail, array $path): ?string
    {
        if ($detail === null) {
            return null;
        }

        $current = $detail;

        foreach ($path as $key) {
            if (!is_array($current) || !array_key_exists($key, $current)) {
                return null;
            }

            $current = $current[$key];
        }

        $value = trim((string)$current);

        return $value !== '' ? $value : null;
    }

    /**
     * @param mixed $value
     */
    private function toNullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int)$value;
    }

    /**
     * @param mixed $value
     * @return array<int, string>
     */
    private function normalizeStringArray(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $result = [];

        foreach ($value as $item) {
            $item = trim((string)$item);

            if ($item !== '') {
                $result[] = $item;
            }
        }

        return $result;
    }
}
