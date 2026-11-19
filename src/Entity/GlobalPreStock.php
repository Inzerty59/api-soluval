<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Dernier état connu d'une pièce vis-à-vis du Portail Global PRE (app:globalpre:stock).
 * Garde la référence PRE et le véhicule PRE : nécessaires au déstockage une fois la pièce supprimée de `part`.
 * status : published | rejected | no_vehicle | no_reference | low_price.
 */
#[ORM\Entity]
#[ORM\Index(columns: ['status'], name: 'idx_global_pre_stock_status')]
class GlobalPreStock
{
    #[ORM\Id]
    #[ORM\Column]
    private ?int $externalId = null;

    #[ORM\Column(length: 12, nullable: true)]
    private ?string $preReference = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $preVehicleId = null;

    #[ORM\Column(length: 20)]
    private ?string $status = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $message = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $updatedAt = null;
}
