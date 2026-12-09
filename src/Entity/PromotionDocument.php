<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity]
class PromotionDocument
{
    /** Formats que le navigateur affiche lui-même : ils s'ouvrent dans un nouvel onglet, les autres se téléchargent. */
    public const BROWSER_EXTENSIONS = ['pdf', 'html'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Promotion::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Promotion $promotion;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank, Assert\Length(max: 255)]
    public string $label = '';

    #[ORM\Column(length: 255)]
    public string $filename = '';

    #[ORM\Column(length: 255)]
    public string $originalName = '';

    #[ORM\Column]
    #[Assert\PositiveOrZero]
    public int $position = 0;

    #[ORM\Column]
    public bool $visible = true;

    public function extension(): string
    {
        return strtolower(pathinfo($this->filename, PATHINFO_EXTENSION));
    }

    public function opensInBrowser(): bool
    {
        return in_array($this->extension(), self::BROWSER_EXTENSIONS, true);
    }
}
