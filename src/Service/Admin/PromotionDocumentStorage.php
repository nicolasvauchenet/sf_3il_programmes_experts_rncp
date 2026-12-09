<?php

namespace App\Service\Admin;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;

final readonly class PromotionDocumentStorage
{
    /** Formats acceptés pour les documents de promotion. */
    public const EXTENSIONS = ['pdf', 'xlsx', 'pptx', 'html'];

    /**
     * Types MIME acceptés par extension. Un PPTX produit par un générateur (pptxgenjs, LibreOffice)
     * n'est pas toujours reconnu par libmagic : on accepte alors un ZIP générique, contrôlé dans store().
     */
    public const MIME_TYPES = [
        'pdf' => ['application/pdf'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
        'html' => ['text/html', 'text/plain'],
    ];

    public function __construct(#[Autowire('%kernel.project_dir%/data/documents')] private string $directory) {}

    public function store(File $file): string
    {
        $extension = strtolower(pathinfo($file->getPathname(), PATHINFO_EXTENSION));
        if ($file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
            $extension = strtolower($file->getClientOriginalExtension());
        }
        if (!in_array($extension, self::EXTENSIONS, true)) throw new \InvalidArgumentException('Format de document non autorisé.');
        if (in_array($extension, ['xlsx', 'pptx'], true) && file_get_contents($file->getPathname(), false, null, 0, 4) !== "PK") {
            throw new \InvalidArgumentException('Le fichier n’est pas un document Office valide.');
        }
        $name = bin2hex(random_bytes(16)) . '.' . $extension;
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->directory);
        $filesystem->copy($file->getPathname(), $this->path($name));
        return $name;
    }

    public function path(string $name): string
    {
        if (!preg_match('/^[a-f0-9]{32}\.(' . implode('|', self::EXTENSIONS) . ')$/D', $name)) throw new \InvalidArgumentException('Nom de stockage invalide.');
        return $this->directory . '/' . $name;
    }

    public function remove(string $name): void
    {
        if ($name !== '') (new Filesystem())->remove($this->path($name));
    }
}
